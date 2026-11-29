import { createTransferScheduler, documentTransferScheduler } from './transfer-scheduler.js'
import { requestUploadBytes } from './byte-request.js'

const failed = (reason, retryable = false, status) => Object.assign(new Error('Resumable upload could not finish.'), { reason, retryable, status })
const aborted = () => new DOMException('Upload interrupted.', 'AbortError')
const VERSION = '1.0.0'

/** One immutable File/Blob and one already-authorized session URL. No creation or reload identity inference. */
export function createResumableTransfer({ file, url, headers = {}, chunkBytes = 4194304, maxRetries = 3,
    retryBaseMs = 250, timeoutMs = 30000, checksum = false, onProgress, onState,
    request = requestUploadBytes, scheduler, ownerKey = Symbol('upload') } = {}) {
    let target
    try {
        const base = globalThis.location?.href ?? 'http://localhost/'
        target = new URL(url, base)
        if (typeof url !== 'string' || !url || url.length > 8192 || /[\x00-\x20\x7f]/.test(url)
            || target.origin !== new URL(base).origin || target.username || target.password || target.hash
            || !['http:', 'https:'].includes(target.protocol)
            || !file || !Number.isSafeInteger(file.size) || file.size < 0 || typeof file.slice !== 'function'
            || !Number.isInteger(chunkBytes) || chunkBytes < 1 || chunkBytes > 8388608
            || !Number.isInteger(maxRetries) || maxRetries < 0 || maxRetries > 8
            || !Number.isInteger(retryBaseMs) || retryBaseMs < 0 || retryBaseMs > 10000
            || !Number.isInteger(timeoutMs) || timeoutMs < 1 || timeoutMs > 120000
            || typeof checksum !== 'boolean' || typeof request !== 'function'
            || (checksum && !globalThis.crypto?.subtle)) throw Error()
    } catch { throw failed('upload_invalid_configuration') }
    scheduler ??= globalThis.document ? documentTransferScheduler(globalThis.document) : createTransferScheduler()
    if (typeof scheduler?.schedule !== 'function') throw failed('upload_invalid_configuration')
    const total = file.size
    let status = 'idle', confirmedBytes = 0, loaded = 0, error = null, revision = 0, disposed = false
    let controller = null, running = null, cancelling = null
    const snapshot = () => Object.freeze({ status, loaded, confirmedBytes, total, ratio: total ? loaded / total : status === 'completed' ? 1 : 0, error: error?.reason ?? null })
    const emit = callback => { if (!disposed) try { callback?.(snapshot()) } catch { /* Presentation is isolated from byte transfer. */ } }
    const state = value => { status = value; emit(onState) }
    const assertCurrent = (token, signal) => { if (disposed || token !== revision || signal.aborted) throw aborted() }

    function requestHeaders(method, extra = {}) {
        try {
            const result = new Headers(typeof headers === 'function' ? headers({ method }) : headers)
            for (const [key, value] of Object.entries({ 'Tus-Resumable': VERSION, ...extra })) result.set(key, value)
            return result
        } catch { throw failed('upload_invalid_headers') }
    }
    async function send(method, token, signal, body = null, extra = {}, chunkStart = confirmedBytes) {
        return scheduler.schedule(ownerKey, async () => {
            assertCurrent(token, signal)
            const response = await request({ url: target.href, method, headers: requestHeaders(method, extra), body,
                signal, timeoutMs, credentials: 'same-origin', allowCrossOrigin: false,
                onProgress: bytes => {
                    if (disposed || token !== revision || signal.aborted || method !== 'PATCH' || !Number.isFinite(bytes)) return
                    loaded = Math.max(confirmedBytes, Math.min(total, chunkStart + Math.max(0, Math.min(body.size, bytes))))
                    emit(onProgress)
                },
            })
            assertCurrent(token, signal)
            if (!response || !Number.isInteger(response.status) || typeof response.headers?.get !== 'function') throw failed('upload_invalid_response')
            return response
        }, { signal, parallel: 2 })
    }
    function check(response, expected) {
        if (response.status !== expected) {
            const reason = ({ 401: 'upload_forbidden', 403: 'upload_forbidden', 404: 'upload_session_unavailable', 410: 'upload_session_expired',
                412: 'upload_version_unsupported', 413: 'upload_size_rejected', 415: 'upload_type_rejected', 460: 'upload_checksum_rejected', 409: 'upload_offset_conflict' })[response.status]
            throw failed(reason ?? 'upload_request_failed', response.status === 409 || response.status === 429 || response.status >= 500, response.status)
        }
        if (response.headers.get('Tus-Resumable') !== VERSION) throw failed('upload_invalid_protocol')
    }
    function integer(response, name) {
        const raw = response.headers.get(name)
        if (typeof raw !== 'string' || raw.length > 16 || !/^(0|[1-9][0-9]*)$/.test(raw) || !Number.isSafeInteger(Number(raw))) throw failed('upload_invalid_metadata')
        return Number(raw)
    }
    async function reconcile(token, signal) {
        const response = await send('HEAD', token, signal)
        check(response, response.status === 204 ? 204 : 200)
        const size = integer(response, 'Upload-Length'), offset = integer(response, 'Upload-Offset')
        if (size !== total || offset > total || offset < confirmedBytes) throw failed('upload_source_mismatch')
        confirmedBytes = loaded = offset; emit(onProgress)
    }
    function wait(milliseconds, signal) {
        return new Promise((resolve, reject) => {
            const cancel = () => { clearTimeout(timer); signal.removeEventListener('abort', cancel); reject(aborted()) }
            const timer = setTimeout(() => { signal.removeEventListener('abort', cancel); resolve() }, milliseconds)
            signal.addEventListener('abort', cancel, { once: true })
            if (signal.aborted) cancel()
        })
    }
    async function transfer(token, signal) {
        let retries = 0
        try {
            for (;;) {
                try {
                    // A lost PATCH response is ambiguous: only HEAD determines what the server committed.
                    await reconcile(token, signal)
                    while (confirmedBytes < total) {
                        assertCurrent(token, signal)
                        const offset = confirmedBytes, length = Math.min(chunkBytes, total - offset)
                        const chunk = file.slice(offset, offset + length)
                        if (!chunk || chunk.size !== length || (checksum && typeof chunk.arrayBuffer !== 'function')) throw failed('upload_source_mismatch')
                        const extra = { 'Content-Type': 'application/offset+octet-stream', 'Upload-Offset': String(offset) }
                        if (checksum) {
                            const digest = await globalThis.crypto.subtle.digest('SHA-256', await chunk.arrayBuffer())
                            assertCurrent(token, signal)
                            extra['Upload-Checksum'] = `sha256 ${btoa(String.fromCharCode(...new Uint8Array(digest)))}`
                        }
                        const response = await send('PATCH', token, signal, chunk, extra, offset)
                        check(response, 204)
                        if (integer(response, 'Upload-Offset') !== offset + length) throw failed('upload_invalid_metadata')
                        confirmedBytes = loaded = offset + length; retries = 0; emit(onProgress)
                    }
                    state('completed')
                    return snapshot()
                } catch (caught) {
                    assertCurrent(token, signal)
                    const failure = caught?.reason ? caught : failed('upload_network_error', true)
                    if (!failure.retryable || retries >= maxRetries) throw failure
                    loaded = confirmedBytes; emit(onProgress)
                    retries++
                    await wait(Math.min(10000, retryBaseMs * (2 ** (retries - 1))), signal)
                }
            }
        } catch (caught) {
            if (disposed || token !== revision || signal.aborted) return snapshot()
            error = caught?.reason ? caught : failed('upload_network_error', true)
            loaded = confirmedBytes; state('failed')
            throw error
        } finally { if (token === revision) { controller = null; running = null } }
    }
    function start() {
        if (disposed) return Promise.reject(failed('owner_disposed'))
        if (status === 'cancelled') return Promise.reject(failed('upload_cancelled'))
        if (status === 'completed') return Promise.resolve(snapshot())
        if (running && status === 'uploading') return running
        if (status === 'failed' && error?.retryable === false) return Promise.reject(error)
        error = null; controller = new AbortController()
        const token = ++revision, signal = controller.signal
        state('uploading')
        running = transfer(token, signal)
        return running
    }
    function pause() {
        if (disposed || status !== 'uploading') return snapshot()
        revision++; controller?.abort(); controller = null; running = null
        loaded = confirmedBytes; state('paused')
        return snapshot()
    }
    function cancel() {
        if (disposed) return Promise.reject(failed('owner_disposed'))
        if (cancelling) return cancelling
        if (status === 'cancelled' && error?.reason !== 'upload_cleanup_failed') return Promise.resolve(snapshot())
        revision++; controller?.abort(); controller = new AbortController(); running = null
        const token = revision, signal = controller.signal
        loaded = confirmedBytes; error = null; state('cancelled')
        cancelling = (async () => {
            try {
                const response = await send('DELETE', token, signal)
                if (![404, 410].includes(response.status)) check(response, 204)
                return snapshot()
            } catch (caught) {
                if (disposed || token !== revision || signal.aborted) return snapshot()
                error = failed('upload_cleanup_failed', true); emit(onState)
                throw error
            } finally { if (token === revision) controller = null; cancelling = null }
        })()
        return cancelling
    }
    function dispose() {
        if (disposed) return
        disposed = true; revision++; controller?.abort(); controller = null; running = null
        loaded = confirmedBytes; status = 'disposed'
    }
    return { start, resume: start, pause, cancel, dispose, snapshot }
}
