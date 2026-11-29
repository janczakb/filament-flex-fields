import assert from 'node:assert/strict'
import { test } from 'node:test'
import { webcrypto } from 'node:crypto'
import { createMultipartTransfer } from '../../resources/js/media/upload/multipart-transfer.js'
import { createTransferScheduler } from '../../resources/js/media/upload/transfer-scheduler.js'

const PART = 5242880
const ID = '12345678-1234-4234-8234-123456789abc'
const tick = () => new Promise(resolve => setImmediate(resolve))
const deferred = () => { let resolve, reject; const promise = new Promise((a, b) => { resolve = a; reject = b }); return { promise, resolve, reject } }

function fixture(options = {}) {
    const size = options.size ?? PART + 2
    const file = new File([new Uint8Array(size)], 'example.bin')
    Object.defineProperty(file, 'arrayBuffer', { value() { throw Error('The entire source must not be buffered.') } })
    let now = Date.now(), creates = 0, signatures = 0, aborts = 0, completes = 0
    const received = new Map(), puts = [], signals = [], states = [], progress = [], sleeps = []
    const server = {
        async start(input) { creates++; assert.deepEqual(Object.keys(input).sort(), ['bytes', 'name', 'signal']); return { id: ID, bytes: file.size, partBytes: PART, partCount: Math.ceil(file.size / PART), checksum: options.checksum ?? null } },
        async reconcile(input) { assert.deepEqual(Object.keys(input).sort(), ['id', 'signal']); return { status: 'uploading', parts: [...received].map(([number, bytes]) => ({ number, bytes })) } },
        async signParts(input) {
            signatures++
            assert.deepEqual(Object.keys(input).sort(), ['checksums', 'id', 'numbers', 'signal'])
            const number = input.numbers[0]
            return [{ number, bytes: Math.min(PART, file.size - (number - 1) * PART), method: 'PUT', url: `https://storage.example/part/${number}?signature=${signatures}`, headers: {}, expiresAt: new Date(now + 300000).toISOString() }]
        },
        async complete(input) { completes++; assert.deepEqual(Object.keys(input).sort(), ['id', 'signal']); return { status: 'completed', id: ID } },
        async abort(input) { aborts++; assert.deepEqual(input, { id: ID }); return { status: 'aborted' } },
        ...options.server,
    }
    const request = async config => {
        assert.equal(config.method, 'PUT')
        assert.equal(config.credentials, 'omit')
        assert.equal(config.allowCrossOrigin, true)
        assert.ok(config.body instanceof Blob)
        const number = Number(new URL(config.url).pathname.split('/').at(-1))
        signals.push(config.signal)
        puts.push({ number, config })
        if (options.put) return options.put({ number, config, received, puts })
        config.onProgress(config.body.size)
        received.set(number, config.body.size)
        return { status: 200 }
    }
    const transfer = createMultipartTransfer({ file, server, request, crypto: webcrypto, scheduler: options.scheduler ?? createTransferScheduler(4),
        sleep: async ms => sleeps.push(ms), now: () => now, random: () => 0.5,
        onState: value => states.push(value), onProgress: value => progress.push(value), ...options.transport })
    return { transfer, file, server, received, puts, states, progress, sleeps, signals,
        counts: () => ({ creates, signatures, aborts, completes }), advance: value => { now += value } }
}

test('stays inert until requested, slices bytes and completes through the authorized server', async () => {
    const f = fixture()
    assert.equal(f.counts().creates, 0)
    assert.equal(f.transfer.snapshot().status, 'idle')
    await f.transfer.start()
    assert.deepEqual(f.puts.map(p => p.config.body.size), [PART, 2])
    assert.equal(f.transfer.snapshot().status, 'completed')
    assert.equal(f.transfer.snapshot().loaded, PART + 2)
    assert.equal(f.counts().completes, 1)
    await f.transfer.start()
    assert.equal(f.counts().creates, 1)
    assert.equal(f.counts().completes, 1)
})

test('shares bounded concurrency across separate uploader owners without queueing every part', async () => {
    const scheduler = createTransferScheduler(2)
    let active = 0, high = 0
    const put = async ({ number, config, received }) => {
        active++; high = Math.max(high, active)
        await tick()
        assert.ok(scheduler.snapshot().queued <= 4)
        received.set(number, config.body.size)
        active--
        return { status: 200 }
    }
    const a = fixture({ size: PART * 4, scheduler, put, transport: { parallel: 3 } })
    const b = fixture({ size: PART * 3, scheduler, put, transport: { parallel: 3 } })
    await Promise.all([a.transfer.start(), b.transfer.start()])
    assert.equal(high, 2)
    assert.equal(a.puts.length + b.puts.length, 7)
})

test('reconciles an uncertain PUT before retrying and skips a part already stored', async () => {
    const f = fixture({ put: async ({ number, config, received }) => {
        received.set(number, config.body.size)
        throw Error('connection dropped after storage accepted the bytes')
    } })
    await f.transfer.start()
    assert.equal(f.puts.length, 2)
    assert.equal(f.sleeps.length, 0)
    assert.equal(f.counts().completes, 1)
})

test('renews an expired storage signature and backs off before retrying only the missing part', async () => {
    const attempts = new Map()
    const f = fixture({ put: async ({ number, config, received }) => {
        attempts.set(number, (attempts.get(number) ?? 0) + 1)
        if (number === 1 && attempts.get(number) === 1) return { status: 403 }
        received.set(number, config.body.size)
        return { status: 200 }
    } })
    await f.transfer.start()
    assert.equal(attempts.get(1), 2)
    assert.equal(attempts.get(2), 1)
    assert.equal(f.counts().signatures, 3)
    assert.deepEqual(f.sleeps, [300])
    assert.notEqual(f.puts[0].config.url, f.puts.at(-1).config.url)
})

test('pauses active requests and resumes the same File and session from authoritative progress', async () => {
    const first = deferred()
    const f = fixture({ put: async ({ number, config, received, puts }) => {
        if (puts.length <= 2) return first.promise
        received.set(number, config.body.size)
        return { status: 200 }
    } })
    const running = f.transfer.start()
    const settled = running.catch(error => error)
    await tick()
    f.transfer.pause()
    assert.equal(f.transfer.snapshot().status, 'paused')
    assert.ok(f.signals.every(signal => signal.aborted))
    await settled
    f.received.set(1, PART)
    await f.transfer.resume()
    assert.equal(f.counts().creates, 1)
    assert.equal(f.puts.at(-1).number, 2)
    assert.equal(f.transfer.snapshot().status, 'completed')
    first.resolve({ status: 200 })
    await tick()
    assert.equal(f.transfer.snapshot().status, 'completed')
})

test('pause during session creation caches one pending creation and does not start another upload', async () => {
    const creation = deferred()
    let calls = 0
    const f = fixture({ server: { start: async () => { calls++; return creation.promise } } })
    const initial = f.transfer.start().catch(error => error)
    await tick()
    f.transfer.pause()
    await initial
    const resumed = f.transfer.resume()
    await tick()
    assert.equal(calls, 1)
    creation.resolve({ id: ID, bytes: f.file.size, partBytes: PART, partCount: 2 })
    await resumed
    assert.equal(f.transfer.snapshot().status, 'completed')
})

test('cancel fences a late session response and asks the server to abort it exactly once', async () => {
    const creation = deferred()
    const f = fixture({ server: { start: async () => creation.promise } })
    const initial = f.transfer.start().catch(error => error)
    await tick()
    await f.transfer.cancel()
    creation.resolve({ id: ID, bytes: f.file.size, partBytes: PART, partCount: 2 })
    await initial
    await tick()
    assert.equal(f.counts().aborts, 1)
    assert.equal(f.puts.length, 0)
    assert.equal(f.counts().completes, 0)
    await assert.rejects(f.transfer.resume(), { code: 'disposed' })
})

test('cancel stops requests and ignores progress and completion from an old generation', async () => {
    const pending = deferred()
    const f = fixture({ put: async () => pending.promise })
    const initial = f.transfer.start().catch(error => error)
    await tick()
    await f.transfer.cancel()
    for (const put of f.puts) put.config.onProgress(PART)
    pending.resolve({ status: 200 })
    await initial
    assert.equal(f.transfer.snapshot().status, 'cancelled')
    assert.equal(f.transfer.snapshot().loaded, 0)
    assert.equal(f.counts().completes, 0)
    assert.equal(f.counts().aborts, 1)
})

test('retries are bounded and preserve the original transfer failure instead of a sibling abort', async () => {
    const f = fixture({ put: async ({ number }) => {
        if (number === 2) throw Object.assign(Error('actual storage failure'), { status: 503 })
        await tick()
        return { status: 200 }
    }, transport: { maxRetries: 1 } })
    await assert.rejects(f.transfer.start(), /actual storage failure/)
    assert.equal(f.transfer.snapshot().status, 'failed')
    assert.equal(f.puts.filter(put => put.number === 2).length, 2)
    assert.equal(f.counts().completes, 0)
})

test('rejects forged signed headers and insecure URLs before any direct storage request', async () => {
    for (const change of [{ headers: { Authorization: 'secret' } }, { headers: { 'X-CSRF-TOKEN': 'secret' } }, { url: 'http://storage.example' }]) {
        const f = fixture({ size: 2, server: { signParts: async () => [{ number: 1, bytes: 2, method: 'PUT', url: 'https://storage.example', headers: {}, expiresAt: new Date(Date.now() + 10000).toISOString(), ...change }] }, transport: { maxRetries: 0 } })
        await assert.rejects(f.transfer.start(), { code: 'signature_response' })
        assert.equal(f.puts.length, 0)
    }
})

test('detects malformed authoritative progress rather than trusting a client offset or skipping bytes', async () => {
    const f = fixture({ server: { reconcile: async () => ({ status: 'uploading', parts: [{ number: 1, bytes: PART - 1 }] }) } })
    await assert.rejects(f.transfer.start(), { code: 'progress_response' })
    assert.equal(f.puts.length, 0)
})

test('buffers SHA256 only for a bounded slice and sends it to the signer', async () => {
    let checksum
    const f = fixture({ size: 2, checksum: 'sha256', server: { signParts: async input => {
        checksum = input.checksums[1]
        return [{ number: 1, bytes: 2, method: 'PUT', url: 'https://storage.example/part/1', headers: { 'x-amz-checksum-sha256': checksum }, expiresAt: new Date(Date.now() + 10000).toISOString() }]
    } } })
    await f.transfer.start()
    assert.equal(checksum, Buffer.from(await webcrypto.subtle.digest('SHA-256', new Uint8Array(2))).toString('base64'))
    const rejected = fixture({ size: PART + 2, checksum: 'sha256', transport: { maxChecksumBytes: PART - 1 } })
    await assert.rejects(rejected.transfer.start(), { code: 'session_response' })
    assert.equal(rejected.puts.length, 0)
})

test('does not call an unconfirmed completion done and resumes an existing completion intent without PUTs', async () => {
    const f = fixture({ server: { complete: async () => ({ status: 'completing' }) } })
    await assert.rejects(f.transfer.start(), { code: 'completion_pending' })
    assert.equal(f.transfer.snapshot().status, 'failed')
    const count = f.puts.length
    f.server.reconcile = async () => ({ status: 'completing', parts: [] })
    f.server.complete = async () => ({ status: 'completed' })
    await f.transfer.resume()
    assert.equal(f.puts.length, count)
    assert.equal(f.transfer.snapshot().loaded, f.file.size)
})

test('a completed authoritative session needs neither PUT nor another completion request', async () => {
    const f = fixture({ server: { reconcile: async () => ({ status: 'completed', parts: [] }) } })
    await f.transfer.start()
    assert.equal(f.puts.length, 0)
    assert.equal(f.counts().completes, 0)
    assert.equal(f.transfer.snapshot().ratio, 1)
})

test('reports abort failure and allows retrying cleanup without resurrecting the upload', async () => {
    let attempts = 0
    const f = fixture({ server: { abort: async () => { if (++attempts === 1) throw Error('cleanup unavailable') } } })
    await f.transfer.start()
    await assert.rejects(f.transfer.cancel(), /cleanup unavailable/)
    assert.equal(f.transfer.snapshot().status, 'cancelled')
    assert.match(f.transfer.snapshot().error.message, /cleanup unavailable/)
    await f.transfer.cancel()
    assert.equal(attempts, 2)
})
