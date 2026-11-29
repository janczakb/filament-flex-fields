import { documentTransferScheduler } from './transfer-scheduler.js'
import { requestUploadBytes } from './byte-request.js'

const fail = (code, message, cause) => Object.assign(new Error(message, { cause }), { code })
const stopped = () => new DOMException('Upload stopped.', 'AbortError')
const safe = (callback, value) => { try { callback?.(value) } catch { /* Presentation cannot change transport state. */ } }

function wait(ms, signal) {
    return new Promise((resolve, reject) => {
        if (signal.aborted) { reject(stopped()); return }
        const abort = () => { clearTimeout(timer); reject(stopped()) }
        const timer = setTimeout(() => { signal.removeEventListener('abort', abort); resolve() }, ms)
        signal.addEventListener('abort', abort, { once: true })
    })
}

function abortable(promise, signal) {
    return new Promise((resolve, reject) => {
        if (signal.aborted) { reject(stopped()); return }
        const abort = () => reject(stopped())
        signal.addEventListener('abort', abort, { once: true })
        Promise.resolve(promise).then(resolve, reject).finally(() => signal.removeEventListener('abort', abort))
    })
}

/**
 * One File and one server-authorized session. The caller supplies authenticated server callbacks.
 * Inert until start(); no reload/localStorage identity restoration or permanent media acceptance.
 */
export function createMultipartTransfer({
    file, server, scheduler, document = globalThis.document, ownerKey = {}, parallel = 3,
    maxRetries = 3, request = requestUploadBytes, sleep = wait, now = Date.now, random = Math.random,
    crypto = globalThis.crypto, maxChecksumBytes = 16777216, partRequestTimeoutMs = 120000, onProgress, onState,
}) {
    if (!(file instanceof Blob) || !Number.isSafeInteger(file.size) || file.size < 1
        || !Number.isInteger(parallel) || parallel < 1 || parallel > 8
        || !Number.isInteger(maxRetries) || maxRetries < 0 || maxRetries > 5
        || !Number.isInteger(partRequestTimeoutMs) || partRequestTimeoutMs < 1000 || partRequestTimeoutMs > 3600000
        || !Number.isInteger(maxChecksumBytes) || maxChecksumBytes < 1 || maxChecksumBytes > 67108864
        || !['start', 'reconcile', 'signParts', 'complete', 'abort'].every(method => typeof server?.[method] === 'function')
        || typeof request !== 'function') throw fail('configuration', 'Invalid multipart transport configuration.')
    const budget = scheduler ?? documentTransferScheduler(document)
    if (typeof budget?.schedule !== 'function') throw fail('configuration', 'A shared transfer scheduler is required.')
    let state = 'idle', session = null, creation = null, flight = null, controller = null, generation = 0
    let disposed = false, cancelled = false, error = null, result = null, cleanup = null
    const confirmed = new Map(), transferring = new Map()

    function snapshot() {
        const confirmedBytes = state === 'completed' ? file.size : [...confirmed.values()].reduce((sum, bytes) => sum + bytes, 0)
        const pending = [...transferring].reduce((sum, [number, bytes]) => sum + (confirmed.has(number) ? 0 : bytes), 0)
        const loaded = Math.min(file.size, confirmedBytes + pending)
        return Object.freeze({ status: state, sessionId: session?.id ?? null, loaded, confirmedBytes, total: file.size, ratio: loaded / file.size, error, result })
    }
    function progress() { safe(onProgress, snapshot()) }
    function status(value) { state = value; safe(onState, snapshot()) }
    function active(epoch, signal) {
        if (epoch !== generation || signal.aborted || disposed || cancelled) throw stopped()
    }
    function bytesFor(number) { return Math.min(session.partBytes, file.size - (number - 1) * session.partBytes) }
    function validateSession(value) {
        if (!value || typeof value.id !== 'string' || !/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/i.test(value.id)
            || value.bytes !== file.size || !Number.isSafeInteger(value.partBytes) || value.partBytes < 5242880 || value.partBytes > 5368709120
            || !Number.isInteger(value.partCount) || value.partCount < 1 || value.partCount > 10000
            || value.partCount !== Math.ceil(file.size / value.partBytes)
            || ![null, undefined, 'sha256'].includes(value.checksum)
            || (value.checksum === 'sha256' && (Math.min(file.size, value.partBytes) > maxChecksumBytes || !crypto?.subtle?.digest))) {
            throw fail('session_response', 'The server returned an unsupported multipart session.')
        }
        // Keep only public transport geometry and the authorized opaque identity.
        return Object.freeze({ id: value.id, bytes: value.bytes, partBytes: value.partBytes, partCount: value.partCount, checksum: value.checksum ?? null })
    }
    async function cleanupSession() {
        if (!session) return
        if (!cleanup) cleanup = Promise.resolve().then(() => server.abort({ id: session.id })).catch(cause => { cleanup = null; throw cause })
        await cleanup
    }
    async function ensureSession(signal) {
        if (signal.aborted) throw stopped()
        if (!creation) {
            creation = Promise.resolve().then(() => server.start({ name: typeof file.name === 'string' ? file.name : 'upload.bin', bytes: file.size, signal }))
                .then(value => {
                    session = validateSession(value)
                    if (cancelled || disposed) void cleanupSession().catch(() => {})
                    return session
                }).catch(cause => { creation = null; throw cause })
        }
        await abortable(creation, signal)
    }
    function adopt(response) {
        if (!response || !['uploading', 'completing', 'completed', 'staged', 'accepted', 'aborted', 'aborting', 'expired', 'failed'].includes(response.status) || !Array.isArray(response.parts) || response.parts.length > session.partCount) throw fail('progress_response', 'Invalid multipart progress response.')
        const next = new Map()
        for (const part of response.parts) {
            if (!Number.isInteger(part?.number) || part.number < 1 || part.number > session.partCount || next.has(part.number) || part.bytes !== bytesFor(part.number)) {
                throw fail('progress_response', 'Storage progress does not match this upload.')
            }
            next.set(part.number, part.bytes)
        }
        confirmed.clear()
        for (const pair of next) confirmed.set(...pair)
        progress()
        if (['aborted', 'aborting', 'expired', 'failed'].includes(response.status)) throw fail('session_unavailable', 'The upload session is no longer writable.')
        return response
    }
    async function reconcile(epoch, signal) {
        const response = await abortable(server.reconcile({ id: session.id, signal }), signal)
        active(epoch, signal)
        return adopt(response)
    }
    async function checksum(body, epoch, signal) {
        if (!session.checksum) return null
        const buffer = await body.arrayBuffer()
        active(epoch, signal)
        const digest = new Uint8Array(await crypto.subtle.digest('SHA-256', buffer))
        active(epoch, signal)
        if (digest.length !== 32) throw fail('checksum_response', 'Invalid checksum implementation.')
        let binary = ''
        for (const byte of digest) binary += String.fromCharCode(byte)
        return btoa(binary)
    }
    function validateSignature(value, number) {
        const signed = Array.isArray(value) && value.length === 1 ? value[0] : null
        let url
        try { url = new URL(signed?.url) } catch { throw fail('signature_response', 'Invalid signed storage URL.') }
        if (signed.number !== number || signed.bytes !== bytesFor(number) || signed.method !== 'PUT'
            || url.protocol !== 'https:' || url.username || url.password
            || !Number.isFinite(Date.parse(signed.expiresAt)) || Date.parse(signed.expiresAt) <= now()
            || !signed.headers || typeof signed.headers !== 'object' || Array.isArray(signed.headers)
            || Object.entries(signed.headers).some(([key, value]) => typeof value !== 'string' || /[\r\n]/.test(value)
                || !/^(content-type|x-amz-[a-z0-9-]+)$/i.test(key))) {
            throw fail('signature_response', 'Invalid signed storage part.')
        }
        return signed
    }
    async function part(number, epoch, signal) {
        const body = file.slice((number - 1) * session.partBytes, Math.min(number * session.partBytes, file.size))
        if (body.size !== bytesFor(number)) throw fail('source_changed', 'The upload source has changed.')
        const digest = await checksum(body, epoch, signal)
        for (let attempt = 0; attempt <= maxRetries; attempt++) {
            active(epoch, signal)
            if (confirmed.has(number)) return
            try {
                await budget.schedule(ownerKey, async () => {
                    active(epoch, signal)
                    const signed = validateSignature(await abortable(server.signParts({ id: session.id, numbers: [number], checksums: digest ? { [number]: digest } : {}, signal }), signal), number)
                    active(epoch, signal)
                    const response = await abortable(request({ url: signed.url, method: 'PUT', headers: signed.headers, body, signal, credentials: 'omit', allowCrossOrigin: true, timeoutMs: partRequestTimeoutMs, onProgress: loaded => {
                        if (epoch !== generation || signal.aborted || disposed || cancelled) return
                        transferring.set(number, Math.min(body.size, Math.max(0, Number(loaded) || 0)))
                        progress()
                    } }), signal)
                    if (response && (response.status < 200 || response.status >= 300)) throw Object.assign(fail('part_http', 'Storage rejected an upload part.'), { status: response.status })
                }, { signal, parallel })
                active(epoch, signal)
                // A successful PUT is not the authority used on resume or final completion.
                confirmed.set(number, body.size)
                transferring.delete(number)
                progress()
                return
            } catch (cause) {
                active(epoch, signal)
                transferring.delete(number)
                const response = await reconcile(epoch, signal)
                if (confirmed.has(number)) return
                if (['completed', 'staged', 'accepted', 'completing'].includes(response.status)) throw fail('session_changed', 'Storage is already finalizing this upload.')
                const statusCode = Number(cause?.status)
                if (attempt >= maxRetries || (statusCode >= 400 && statusCode < 500 && ![403, 408, 409, 429].includes(statusCode))) throw cause
                await abortable(sleep(Math.min(5000, 300 * (2 ** attempt)) * (0.75 + Math.min(1, Math.max(0, random())) * 0.5), signal), signal)
            }
        }
    }
    async function execute(epoch, signal) {
        await ensureSession(signal)
        active(epoch, signal)
        const current = await reconcile(epoch, signal)
        if (['completed', 'staged', 'accepted'].includes(current.status)) { result = current; status('completed'); return result }
        if (current.status !== 'completing') {
            let cursor = 1
            let firstError = null
            const workers = Array.from({ length: Math.min(parallel, session.partCount) }, async () => {
                while (cursor <= session.partCount) {
                    active(epoch, signal)
                    const number = cursor++
                    if (!confirmed.has(number)) await part(number, epoch, signal)
                }
            })
            const outcomes = await Promise.allSettled(workers.map(promise => promise.catch(cause => { firstError ??= cause; controller.abort(); throw cause })))
            const rejected = outcomes.find(outcome => outcome.status === 'rejected')
            if (rejected) throw firstError ?? rejected.reason
        }
        active(epoch, signal)
        status('completing')
        active(epoch, signal)
        const completed = await abortable(server.complete({ id: session.id, signal }), signal)
        active(epoch, signal)
        if (!['completed', 'staged', 'accepted'].includes(completed?.status)) throw fail('completion_pending', 'Storage completion has not been confirmed.')
        result = completed
        status('completed')
        return result
    }
    function start() {
        if (disposed || cancelled) return Promise.reject(fail('disposed', 'This upload cannot be restarted.'))
        if (flight) return flight
        if (state === 'completed') return Promise.resolve(result)
        error = null
        const epoch = ++generation
        controller = new AbortController()
        const signal = controller.signal
        status('uploading')
        flight = execute(epoch, signal).catch(cause => {
            if (epoch === generation && !disposed && !cancelled) { error = cause; status('failed') }
            throw cause
        }).finally(() => { if (epoch === generation) { transferring.clear(); progress() }; flight = null })
        return flight
    }
    function pause() {
        if (!['uploading', 'completing'].includes(state)) return
        generation++
        controller?.abort()
        transferring.clear()
        status('paused')
        progress()
    }
    async function resume() {
        if (flight) { try { await flight } catch { /* Paused generations intentionally reject. */ } }
        return start()
    }
    async function cancel() {
        cancelled = true
        generation++
        controller?.abort()
        transferring.clear()
        status('cancelled')
        try { await cleanupSession() } catch (cause) { error = cause; status('cancelled'); throw cause }
    }
    function dispose() {
        if (disposed) return
        disposed = true
        void cancel().catch(() => {})
    }
    return { start, resume, pause, cancel, dispose, snapshot }
}
