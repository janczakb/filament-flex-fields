import assert from 'node:assert/strict'
import { test } from 'node:test'
import { createProcessingStatusCoordinator, processingStatusCoordinator } from '../../resources/js/media/upload/processing-status-coordinator.js'
import { createProcessingPreviews } from '../../resources/js/file-upload/runtime/processing-previews.js'
import { createMediaOwner } from '../../resources/js/media/lifecycle/owner.js'

const flush = async () => { for (let i = 0; i < 30; i++) await Promise.resolve() }
function clock() {
    let time = 0, next = 0
    const tasks = new Map()
    return {
        now: () => time,
        setTimer: (run, delay) => { tasks.set(++next, { run, due: time + delay }); return next },
        clearTimer: id => tasks.delete(id),
        get size() { return tasks.size },
        async advance(milliseconds) {
            const until = time + milliseconds
            for (;;) {
                await flush()
                const task = [...tasks].sort((a, b) => a[1].due - b[1].due).find(([, task]) => task.due <= until)
                if (!task) break
                time = task[1].due; tasks.delete(task[0]); task[1].run()
            }
            time = until; await flush()
        },
    }
}
function visibleDocument() {
    const listeners = new Set()
    return { visibilityState: 'visible', addEventListener: (_, listener) => listeners.add(listener),
        removeEventListener: (_, listener) => listeners.delete(listener),
        get listeners() { return listeners.size },
        visibility(value) { this.visibilityState = value; for (const listener of listeners) listener() },
    }
}
function harness(request, options = {}) {
    const time = clock(), document = visibleDocument()
    const coordinator = createProcessingStatusCoordinator({ ...time, now: time.now, setTimer: time.setTimer,
        clearTimer: time.clearTimer, interval: 10, request, document, ...options })
    return { time, document, coordinator }
}
function subscribe(coordinator, key, receive, options = {}) {
    return coordinator.subscribe({ componentKey: key, pending: () => true, version: () => 'one', receive, ...options })
}

test('300 pending fields share three bounded calls; idle fields never poll and completion removes all timers', async () => {
    const calls = [], pending = new Set(Array.from({ length: 300 }, (_, i) => `form.file${i}`))
    const { time, document, coordinator } = harness(keys => {
        calls.push(keys)
        return Object.fromEntries(keys.map(key => [key, { files: [], error: null }]))
    })
    for (const key of pending) subscribe(coordinator, key, () => pending.delete(key), { pending: () => pending.has(key) }).schedule()
    subscribe(coordinator, 'form.idle', () => assert.fail('Idle must not receive'), { pending: () => false }).schedule()
    await time.advance(10)
    assert.deepEqual(calls.map(keys => keys.length), [100, 100, 100])
    assert.equal(pending.size, 0); assert.equal(time.size, 0); assert.equal(document.listeners, 0)
    await time.advance(60000); assert.equal(calls.length, 3)
})

test('subscriptions retain separate lifetimes even when one authorized schema key shares a request', async () => {
    let complete, requested, first = 0, second = 0
    const { time, coordinator } = harness(keys => { requested = keys; return new Promise(resolve => { complete = resolve }) })
    const a = subscribe(coordinator, 'form.same', () => first++)
    const b = subscribe(coordinator, 'form.same', () => second++)
    a.schedule(); b.schedule(); await time.advance(10)
    assert.deepEqual(requested, ['form.same'])
    a.dispose(); complete({ 'form.same': { files: {}, error: null } }); await flush()
    assert.equal(first, 0); assert.equal(second, 1)
    b.dispose(); assert.equal(time.size, 0)
})

test('hidden pages do not request statuses and become immediately eligible when visible', async () => {
    let calls = 0
    const { time, document, coordinator } = harness(() => { calls++; return { 'form.upload': { files: {}, error: null } } })
    const entry = subscribe(coordinator, 'form.upload', () => {})
    document.visibility('hidden'); entry.schedule()
    await time.advance(60000); assert.equal(calls, 0); assert.equal(time.size, 1)
    document.visibility('visible'); await time.advance(0); assert.equal(calls, 1)
    entry.dispose(); assert.equal(time.size, 0); assert.equal(document.listeners, 0)
})

test('revisions changed while waiting cannot receive stale ready URLs', async () => {
    let complete, revision = 1, received = 0
    const { time, coordinator } = harness(() => new Promise(resolve => { complete = resolve }))
    const entry = subscribe(coordinator, 'form.upload', () => received++, { version: () => revision })
    entry.schedule(); await time.advance(10); revision++
    complete({ 'form.upload': { files: { id: { url: '/old.webp', processingStatus: 'ready' } }, error: null } }); await flush()
    assert.equal(received, 0); entry.dispose(); assert.equal(time.size, 0)
})

test('transport timeout fences late responses and callback errors cannot break other fields', async () => {
    let complete, errors = [], received = 0
    const { time, coordinator } = harness(() => new Promise(resolve => { complete = resolve }), { timeout: 5 })
    const first = subscribe(coordinator, 'form.a', () => received++, { failed: error => errors.push(error.reason) })
    const second = subscribe(coordinator, 'form.b', () => received++, { failed: () => { throw Error('custom callback') } })
    first.schedule(); second.schedule(); await time.advance(15)
    assert.deepEqual(errors, ['processing_status_timeout'])
    complete({ 'form.a': { files: {}, error: null }, 'form.b': { files: {}, error: null } }); await flush()
    assert.equal(received, 0); first.dispose(); second.dispose(); assert.equal(time.size, 0)
})

test('one per-field budget failure leaves other authorized field results usable', async () => {
    const errors = [], received = []
    const { time, coordinator } = harness(() => ({ 'form.a': { files: null, error: 'status_budget_exceeded' },
        'form.b': { files: { id: { processingStatus: 'ready' } }, error: null } }))
    const a = subscribe(coordinator, 'form.a', () => assert.fail(), { failed: error => errors.push(error.reason) })
    const b = subscribe(coordinator, 'form.b', files => received.push(files))
    a.schedule(); b.schedule(); await time.advance(10)
    assert.deepEqual(errors, ['status_budget_exceeded']); assert.equal(received.length, 1)
    a.dispose(); b.dispose()
})

test('native Livewire owners and documents never share coordinators', () => {
    const document = visibleDocument(), owner = {}, other = {}
    const wire = { __instance: owner, callSchemaComponentMethod() {} }
    assert.equal(processingStatusCoordinator(wire, document), processingStatusCoordinator({ ...wire }, document))
    assert.notEqual(processingStatusCoordinator(wire, document), processingStatusCoordinator({ ...wire, __instance: other }, document))
    assert.notEqual(processingStatusCoordinator(wire, document), processingStatusCoordinator(wire, visibleDocument()))
})

test('processing presentation recovers from SSR snapshots, never changes state on transport errors, and fences replaced files', async () => {
    let complete, calls = 0
    const { time, coordinator } = harness(() => {
        if (++calls === 1) throw Error('offline')
        return new Promise(resolve => { complete = resolve })
    })
    const owner = createMediaOwner()
    let files = [{ id: 'stored:key', nativeKey: 'key', name: 'photo.jpg', bytes: 10,
        preview: '/source.jpg', processingStatus: 'processing', processingRevision: 'v1' }]
    const preview = createProcessingPreviews({ owner, initialFiles: files, coordinator, componentKey: 'form.upload',
        getFiles: () => files, refresh: update => { files = update } })
    preview.schedule(); await time.advance(10)
    assert.equal(files[0].processingStatus, 'processing'); assert.equal(preview.lastError, 'processing_status_unavailable')
    await time.advance(10)
    files = [{ ...files[0], processingRevision: 'v2', preview: '/replacement.jpg' }]
    complete({ 'form.upload': { files: { key: { url: 'https://site.test/old.webp', processingStatus: 'ready', processingRevision: 'v1' } }, error: null } })
    await flush(); assert.equal(files[0].preview, '/replacement.jpg'); assert.equal(files[0].processingStatus, 'processing')
    await time.advance(10)
    complete({ 'form.upload': { files: { key: { url: 'https://site.test/new.webp', processingStatus: 'ready', processingRevision: 'v2' } }, error: null } })
    await flush(); assert.equal(files[0].preview, 'https://site.test/new.webp'); assert.equal(files[0].processingStatus, 'ready')
    assert.equal(preview.lastError, null); assert.equal(time.size, 0)
    owner.dispose(); assert.equal(coordinator.snapshot().consumers, 0)
})

test('a disposed owner cannot apply an in-flight result and releases shared scheduling', async () => {
    let complete, refreshed = 0
    const { time, coordinator } = harness(() => new Promise(resolve => { complete = resolve }))
    const owner = createMediaOwner(), files = [{ id: 'one', nativeKey: 'key', processingStatus: 'queued' }]
    const preview = createProcessingPreviews({ owner, initialFiles: files, coordinator, componentKey: 'form.upload',
        getFiles: () => files, refresh: () => refreshed++ })
    preview.schedule(); await time.advance(10); owner.dispose()
    await flush(); assert.equal(time.size, 0)
    complete({ 'form.upload': { files: { key: { processingStatus: 'ready' } }, error: null } }); await flush()
    assert.equal(refreshed, 0); assert.equal(time.size, 0); assert.equal(coordinator.snapshot().consumers, 0)
})

test('timed-out native requests do not create another physical request until the original settles', async () => {
    let complete, calls = 0
    const { time, coordinator } = harness(() => { calls++; return new Promise(resolve => { complete = resolve }) }, { timeout: 5 })
    const entry = subscribe(coordinator, 'form.upload', () => {})
    entry.schedule(); await time.advance(1000)
    assert.equal(calls, 1); assert.equal(time.size, 0); assert.equal(coordinator.snapshot().transportPending, true)
    complete({ 'form.upload': { files: {}, error: null } }); await flush(); await time.advance(0)
    assert.equal(calls, 2)
    entry.dispose(); await flush(); assert.equal(time.size, 0)
    complete({ 'form.upload': { files: {}, error: null } }); await flush()
})
