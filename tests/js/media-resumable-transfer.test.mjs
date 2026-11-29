import assert from 'node:assert/strict'
import { test } from 'node:test'
import { createResumableTransfer } from '../../resources/js/media/upload/resumable-transfer.js'
import { createTransferScheduler } from '../../resources/js/media/upload/transfer-scheduler.js'
import { requestUploadBytes } from '../../resources/js/media/upload/byte-request.js'

const flush = async () => { for (let i = 0; i < 20; i++) await Promise.resolve() }
const response = (status, values = {}) => ({ status, headers: new Headers({ 'Tus-Resumable': '1.0.0', ...values }) })
function server(file) {
    let offset = 0, bytes = '', deleted = false
    const calls = []
    return {
        calls,
        get offset() { return offset }, get bytes() { return bytes }, get deleted() { return deleted },
        async request(options) {
            calls.push(options)
            if (deleted) return response(410)
            if (options.method === 'HEAD') return response(200, { 'Upload-Offset': String(offset), 'Upload-Length': String(file.size) })
            if (options.method === 'DELETE') { deleted = true; return response(204) }
            assert.equal(options.method, 'PATCH')
            assert.equal(options.headers.get('Upload-Offset'), String(offset))
            assert.equal(options.headers.get('Tus-Resumable'), '1.0.0')
            assert.equal(options.headers.get('Content-Type'), 'application/offset+octet-stream')
            options.onProgress?.(options.body.size / 2)
            bytes += await options.body.text(); offset += options.body.size
            return response(204, { 'Upload-Offset': String(offset) })
        },
    }
}
function transfer(file, http, options = {}) {
    return createResumableTransfer({ file, url: '/uploads/test', chunkBytes: 3, retryBaseMs: 0,
        request: options => http.request(options), ...options })
}

test('streams sequential Blob slices with bounded memory, real progress, and authoritative completion', async () => {
    const file = new Blob(['abcdefgh']), http = server(file), progress = [], states = []
    file.arrayBuffer = () => assert.fail('Never read the whole File')
    const upload = transfer(file, http, { onProgress: value => progress.push(value), onState: value => states.push(value.status) })
    assert.equal(http.calls.length, 0)
    const done = await upload.start()
    assert.equal(done.status, 'completed'); assert.equal(done.confirmedBytes, 8); assert.equal(done.ratio, 1)
    assert.deepEqual(http.calls.map(call => call.method), ['HEAD', 'PATCH', 'PATCH', 'PATCH'])
    assert.deepEqual(http.calls.filter(call => call.body).map(call => call.body.size), [3, 3, 2])
    assert.equal(http.bytes, 'abcdefgh'); assert.deepEqual(states, ['uploading', 'completed'])
    assert.ok(progress.some(value => value.loaded > value.confirmedBytes)); assert.equal(progress.at(-1).confirmedBytes, 8)
    assert.deepEqual(await upload.start(), done)
})

test('loss of a PATCH acknowledgement resumes from HEAD without sending the committed bytes twice', async () => {
    const file = new Blob(['abcdef']), http = server(file)
    let lost = false
    const upload = transfer(file, http, { request: async options => {
        const result = await http.request(options)
        if (options.method === 'PATCH' && !lost) { lost = true; throw Error('Connection lost after server commit') }
        return result
    } })
    await upload.start()
    assert.equal(http.bytes, 'abcdef')
    assert.deepEqual(http.calls.map(call => call.method), ['HEAD', 'PATCH', 'HEAD', 'PATCH'])
    assert.deepEqual(http.calls.filter(call => call.method === 'PATCH').map(call => call.headers.get('Upload-Offset')), ['0', '3'])
})

test('pause aborts the current local request without deleting the session; resume reconciles before another chunk', async () => {
    const file = new Blob(['abcdef']), http = server(file)
    let release, paused = false
    const upload = transfer(file, http, { request: async options => {
        if (options.method === 'PATCH' && !paused) {
            paused = true
            await new Promise(resolve => { release = resolve })
        }
        return http.request(options)
    } })
    const original = upload.start(); await flush()
    assert.ok(release)
    upload.pause(); assert.equal(upload.snapshot().status, 'paused')
    release(); await original
    assert.equal(http.deleted, false)
    // The mock ignores abort and commits late. A real XHR is aborted, but HEAD must handle either outcome.
    await upload.resume()
    assert.equal(http.bytes, 'abcdef'); assert.equal(upload.snapshot().status, 'completed')
    assert.equal(http.calls.filter(call => call.method === 'HEAD').length, 2)
    assert.equal(http.calls.some(call => call.method === 'DELETE'), false)
})

test('late progress and completion cannot revive a disposed transfer or issue more requests', async () => {
    const file = new Blob(['abcdef']), http = server(file), progress = []
    let release, late
    const upload = transfer(file, http, { onProgress: value => progress.push(value), request: async options => {
        if (options.method === 'PATCH') { late = options; return new Promise(resolve => { release = resolve }) }
        return http.request(options)
    } })
    const pending = upload.start(); await flush()
    upload.dispose(); late.onProgress(3)
    release(response(204, { 'Upload-Offset': '3' })); await pending
    assert.equal(upload.snapshot().status, 'disposed'); assert.equal(upload.snapshot().confirmedBytes, 0)
    assert.equal(progress.length, 1); assert.equal(http.calls.length, 1)
    await assert.rejects(upload.resume(), { reason: 'owner_disposed' })
})

test('explicit cancellation performs DELETE and is idempotent', async () => {
    const file = new Blob(['abc']), http = server(file), upload = transfer(file, http)
    assert.equal((await upload.cancel()).status, 'cancelled')
    await upload.cancel(); assert.equal(http.calls.length, 1); assert.equal(http.deleted, true)
    await assert.rejects(upload.start(), { reason: 'upload_cancelled' })
})

test('each optional SHA256 digest covers only its bounded chunk', async () => {
    const file = new Blob(['abcdef']), http = server(file), checksums = []
    const upload = transfer(file, http, { checksum: true, request: async options => {
        if (options.method === 'PATCH') checksums.push(options.headers.get('Upload-Checksum'))
        return http.request(options)
    } })
    await upload.start()
    const digest = async text => `sha256 ${Buffer.from(await crypto.subtle.digest('SHA-256', new TextEncoder().encode(text))).toString('base64')}`
    assert.deepEqual(checksums, [await digest('abc'), await digest('def')])
})

test('offset conflicts reconcile server state before retry rather than blindly repeating PATCH', async () => {
    const file = new Blob(['abc']), http = server(file)
    let conflicted = false
    const upload = transfer(file, http, { request: options => {
        if (options.method === 'PATCH' && !conflicted) { conflicted = true; return response(409) }
        return http.request(options)
    } })
    await upload.start(); assert.equal(http.bytes, 'abc')
    assert.deepEqual(http.calls.map(call => call.method), ['HEAD', 'HEAD', 'PATCH'])
})

test('version expiry permission size and checksum errors are terminal without automatic retries', async () => {
    for (const [status, reason] of [[412, 'upload_version_unsupported'], [410, 'upload_session_expired'], [403, 'upload_forbidden'],
        [413, 'upload_size_rejected'], [460, 'upload_checksum_rejected']]) {
        let calls = 0
        const upload = createResumableTransfer({ file: new Blob(['abc']), url: '/upload', retryBaseMs: 0,
            request: async () => { calls++; return response(status) } })
        await assert.rejects(upload.start(), { reason })
        assert.equal(upload.snapshot().status, 'failed'); assert.equal(calls, 1)
        await assert.rejects(upload.resume(), { reason }); assert.equal(calls, 1)
    }
})

test('malformed or mismatched HEAD metadata cannot skip source bytes', async () => {
    for (const values of [{ 'Upload-Length': '3', 'Upload-Offset': '4' }, { 'Upload-Length': '4', 'Upload-Offset': '0' },
        { 'Upload-Length': '3', 'Upload-Offset': '-1' }, { 'Upload-Length': '3', 'Upload-Offset': '1e1' },
        { 'Upload-Length': '3', 'Upload-Offset': '9007199254740993' }, { 'Upload-Length': '3' },
        { 'Upload-Length': '3', 'Upload-Offset': '0', 'Tus-Resumable': '2.0.0' }]) {
        let calls = 0
        const upload = createResumableTransfer({ file: new Blob(['abc']), url: '/upload', request: async () => { calls++; return response(200, values) } })
        await assert.rejects(upload.start())
        assert.equal(calls, 1); assert.equal(upload.snapshot().confirmedBytes, 0)
    }
})

test('a PATCH success must acknowledge exactly the committed chunk length', async () => {
    const upload = createResumableTransfer({ file: new Blob(['abc']), url: '/upload', request: async ({ method }) => method === 'HEAD'
        ? response(200, { 'Upload-Length': '3', 'Upload-Offset': '0' }) : response(204, { 'Upload-Offset': '2' }) })
    await assert.rejects(upload.start(), { reason: 'upload_invalid_metadata' }); assert.equal(upload.snapshot().confirmedBytes, 0)
})

test('retry budgets are finite and every retry reads HEAD', async () => {
    let calls = 0
    const upload = createResumableTransfer({ file: new Blob(['abc']), url: '/upload', maxRetries: 2, retryBaseMs: 0,
        request: async ({ method }) => { assert.equal(method, 'HEAD'); calls++; return response(503) } })
    await assert.rejects(upload.start(), { reason: 'upload_request_failed' }); assert.equal(calls, 3)
})

test('shared scheduler bounds simultaneous requests without prequeueing every chunk', async () => {
    const scheduler = createTransferScheduler(2), file = new Blob(['abcdefghijkl']), gates = []
    let active = 0, maximum = 0
    const create = key => {
        const http = server(file)
        return transfer(file, http, { ownerKey: key, scheduler, request: async options => {
            active++; maximum = Math.max(maximum, active)
            await new Promise(resolve => gates.push(resolve))
            try { return await http.request(options) } finally { active-- }
        } })
    }
    const a = create('one'), b = create('two'), c = create('three')
    const pending = Promise.all([a.start(), b.start(), c.start()]); await flush()
    assert.equal(scheduler.snapshot().running, 2); assert.equal(scheduler.snapshot().queued, 1)
    for (let i = 0; i < 40; i++) { const ready = gates.splice(0); for (const release of ready) release(); await flush() }
    await pending; assert.equal(maximum, 2); await flush(); assert.equal(scheduler.snapshot().queued, 0)
})

test('invalid URL and unbounded resource configuration are rejected before any I/O', () => {
    const file = new Blob(['abc'])
    for (const values of [{ url: 'https://outside.test/session' }, { url: 'javascript:alert(1)' }, { chunkBytes: 8388609 },
        { chunkBytes: 0 }, { maxRetries: 99 }, { timeoutMs: 0 }, { file: { size: -1, slice() {} } }]) {
        assert.throws(() => createResumableTransfer({ file, url: '/upload', ...values }), { reason: 'upload_invalid_configuration' })
    }
})

test('the shared byte request rejects cross-origin application credentials without making a request', async () => {
    await assert.rejects(requestUploadBytes({ url: 'https://outside.test/upload', method: 'PATCH', headers: { Authorization: 'private' } }),
        { reason: 'byte_request_invalid_configuration' })
})

test('shared XHR forwards bounded timeout and real byte progress, then removes every handler', async () => {
    const original = globalThis.XMLHttpRequest, instances = [], progress = []
    class FakeXhr {
        upload = {}; status = 204; response = new Blob([])
        constructor() { instances.push(this) }
        open(...args) { this.opened = args }
        setRequestHeader() {}
        getAllResponseHeaders() { return 'Tus-Resumable: 1.0.0\r\nUpload-Offset: 3\r\n' }
        send(body) { this.body = body }
        abort() { this.aborted = true; this.onabort?.() }
    }
    globalThis.XMLHttpRequest = FakeXhr
    try {
        const body = new Blob(['abc']), controller = new AbortController()
        const pending = requestUploadBytes({ url: '/upload', method: 'PATCH', body, signal: controller.signal,
            timeoutMs: 3600000, onProgress: bytes => progress.push(bytes) })
        const xhr = instances[0]
        assert.equal(xhr.body, body); assert.equal(xhr.timeout, 3600000); assert.equal(xhr.withCredentials, false)
        xhr.upload.onprogress({ loaded: 2 }); xhr.onload()
        const result = await pending
        assert.equal(result.status, 204); assert.equal(result.headers.get('Upload-Offset'), '3'); assert.deepEqual(progress, [2])
        assert.equal(xhr.upload.onprogress, null); assert.equal(xhr.onload, null)
        controller.abort(); assert.equal(xhr.aborted, undefined)
        const abort = new AbortController()
        const interrupted = requestUploadBytes({ url: '/upload', method: 'PATCH', body, signal: abort.signal })
        abort.abort(); await assert.rejects(interrupted, { name: 'AbortError' })
        assert.equal(instances[1].aborted, true); assert.equal(instances[1].onabort, null)
    } finally { globalThis.XMLHttpRequest = original }
})

test('shared XHR aborts oversized response bodies and validates the final response size too', async () => {
    const original = globalThis.XMLHttpRequest, instances = []
    class FakeXhr {
        upload = {}; status = 200; response = new Blob(['x'.repeat(65537)])
        constructor() { instances.push(this) }
        open() {} setRequestHeader() {} send() {} getAllResponseHeaders() { return '' }
        abort() { this.aborted = true; this.onabort?.() }
    }
    globalThis.XMLHttpRequest = FakeXhr
    try {
        const first = requestUploadBytes({ url: '/upload', method: 'HEAD' })
        instances[0].onprogress({ loaded: 65537 })
        await assert.rejects(first, { reason: 'byte_request_response_too_large' }); assert.equal(instances[0].aborted, true)
        const second = requestUploadBytes({ url: '/upload', method: 'HEAD' })
        instances[1].onload(); await assert.rejects(second, { reason: 'byte_request_response_too_large' })
    } finally { globalThis.XMLHttpRequest = original }
})

test('explicit same-origin credential omission uses fetch because XHR cannot provide that guarantee', async () => {
    const originalXhr = globalThis.XMLHttpRequest, originalFetch = globalThis.fetch
    let options, cancelled = false
    globalThis.XMLHttpRequest = class { constructor() { assert.fail('XHR would send same-origin cookies') } }
    globalThis.fetch = async (_url, values) => { options = values; return { status: 204, headers: new Headers(), body: { cancel: async () => { cancelled = true } } } }
    try {
        const result = await requestUploadBytes({ url: '/upload', method: 'PUT', body: new Blob(['abc']), credentials: 'omit' })
        assert.equal(result.status, 204); assert.equal(options.credentials, 'omit'); assert.equal(options.redirect, 'error'); assert.equal(cancelled, true)
    } finally { globalThis.XMLHttpRequest = originalXhr; globalThis.fetch = originalFetch }
})

test('failed DELETE cleanup can be explicitly retried without restarting the upload', async () => {
    let calls = 0
    const upload = createResumableTransfer({ file: new Blob(['abc']), url: '/upload', request: async ({ method }) => {
        assert.equal(method, 'DELETE'); return response(++calls === 1 ? 503 : 204)
    } })
    await assert.rejects(upload.cancel(), { reason: 'upload_cleanup_failed' })
    assert.equal(upload.snapshot().status, 'cancelled')
    await upload.cancel(); assert.equal(calls, 2); assert.equal(upload.snapshot().error, null)
})
