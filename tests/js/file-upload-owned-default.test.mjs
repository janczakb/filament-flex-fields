import assert from 'node:assert/strict'
import { test } from 'node:test'
import createTransport from '../../resources/js/file-upload/runtime/livewire-transport.js'
import { createTransferScheduler } from '../../resources/js/media/upload/transfer-scheduler.js'
import { createMediaOwner } from '../../resources/js/media/lifecycle/owner.js'
import { createPondSession } from '../../resources/js/media/upload/pond-session.js'
import { registerMediaSubmit } from '../../resources/js/media/upload/submit-barrier.js'

const tick = () => new Promise(resolve => setImmediate(resolve))
const deferred = () => { let resolve; const promise = new Promise(done => { resolve = done }); return { promise, resolve } }
function fixture(overrides = {}) {
    const uploads = [], removed = [], cancelled = [], watchers = [], formEvents = []
    const element = new EventTarget()
    element.ownerDocument = {}; element.closest = () => null
    const config = { state: {}, isMultiple: true, maxParallelUploads: 2, scheduler: createTransferScheduler(),
        uploadFailureMessage: 'Failed', getUploadedFilesUsing: async () => ({}),
        uploadUsing: (...args) => uploads.push(args), cancelUploadUsing: id => cancelled.push(id),
        deleteUploadedFileUsing: async id => removed.push(['stored', id]),
        removeUploadedFileUsing: async id => removed.push(['temporary', id]), ...overrides }
    const vm = createTransport(config)
    Object.assign(vm, { $el: element, $watch: (_name, callback) => { watchers.push(callback); return () => {} },
        dispatchFormEvent: name => formEvents.push(name) })
    return { vm, config, uploads, removed, cancelled, watchers, formEvents,
        async start() { await vm.init(); return vm.pond }, dispose: () => vm.destroy() }
}
function session(f, options = {}) {
    const owner = createMediaOwner()
    const pond = createPondSession({ owner, instantUpload: false, transportOnly: true, customInput: true, ...options })
    pond.register({ component: f.vm, pond: f.vm.pond, ready: true })
    return { owner, pond, dispose() { owner.dispose(); f.dispose() } }
}

test('a failed metadata initialization can be retried and publishes only one successful engine', async () => {
    let reads = 0
    const f = fixture({ getUploadedFilesUsing: async () => { if (++reads === 1) throw Error('offline'); return {} } })
    await assert.rejects(f.vm.init(), /offline/)
    assert.equal(f.vm.isInitializing, false); assert.equal(f.vm.pond, null)
    await Promise.all([f.vm.init(), f.vm.init()])
    assert.equal(reads, 2); assert.equal(f.vm.pond.kind, 'livewire'); assert.equal(f.watchers.length, 1)
    assert.equal(f.vm.isInitializing, false); f.dispose()
})

test('a stale metadata response cannot hide an upload admitted while that response was pending', async () => {
    let reads = 0
    const response = deferred()
    const f = fixture({ getUploadedFilesUsing: async () => ++reads === 1 ? {} : response.promise })
    const collection = await f.start(), owned = session(f, { instantUpload: true })
    f.vm.state = { saved: 'other.txt' }
    const refresh = f.watchers[0]()
    const item = await collection.addFile(new File(['bytes'], 'new.txt')); await tick()
    assert.equal(f.vm.activeUploads, 1)
    response.resolve({}); await refresh
    assert.equal(collection.getFiles().length, 1); assert.equal(collection.getFiles()[0], item)
    assert.equal(owned.pond.pending(), true)
    assert.equal(f.formEvents.at(-1), 'form-processing-started')
    f.uploads[0][2](f.uploads[0][0]); await tick()
    assert.equal(item.status, 5); assert.equal(f.formEvents.at(-1), 'form-processing-finished')
    owned.dispose()
})

test('manual Blobs survive a saved-state refresh but a genuine form reset clears them', async () => {
    let saved = { first: { name: 'first.pdf', type: 'application/pdf', size: 5 } }
    const f = fixture({ state: { first: 'first.pdf' }, shouldAppendFiles: true, getUploadedFilesUsing: async () => saved })
    const collection = await f.start(); collection.setOptions({ instantUpload: false })
    const manual = await collection.addFile(new File(['pending'], 'manual.pdf', { type: 'application/pdf' }))
    saved = { second: { name: 'second.pdf', type: 'application/pdf', size: 6 } }
    f.vm.state = { second: 'second.pdf' }; await f.watchers[0]()
    assert.ok(collection.getFiles().includes(manual)); assert.equal(manual.status, 2)
    assert.deepEqual(collection.getFiles().map(file => file.filename), ['second.pdf', 'manual.pdf'])
    saved = {}; f.vm.state = {}; await f.watchers[0]()
    assert.deepEqual(collection.getFiles(), []); assert.equal(f.uploads.length, 0)
    f.dispose()
})

test('a mixed invalid/valid batch retains valid files and the next valid admission clears old transport errors', async () => {
    const f = fixture({ acceptedFileTypes: ['application/pdf'] })
    await f.start(); const owned = session(f)
    await assert.rejects(owned.pond.selectFiles([new File(['bad'], 'bad.txt', { type: 'text/plain' }),
        new File(['ok'], 'good.pdf', { type: 'application/pdf' })]))
    assert.deepEqual(f.vm.pond.getFiles().map(file => file.filename), ['good.pdf'])
    f.vm.error = 'Earlier failure'
    await owned.pond.selectFiles([new File(['new'], 'new.pdf', { type: 'application/pdf' })])
    assert.equal(f.vm.error, null); assert.equal(f.uploads.length, 0)
    assert.deepEqual(f.vm.pond.getFiles().map(file => file.filename), ['new.pdf', 'good.pdf'])
    owned.dispose()
})

class TestForm extends EventTarget {
    attributes = new Map(); submissions = 0
    getAttribute(name) { return this.attributes.get(name) ?? null }
    setAttribute(name, value) { this.attributes.set(name, value) }
    removeAttribute(name) { this.attributes.delete(name) }
    requestSubmit() {
        const event = new Event('submit', { cancelable: true })
        this.dispatchEvent(event)
        if (!event.defaultPrevented) this.submissions++
        return event
    }
}

test('the form barrier sees asynchronous admission before files exist and waits for processing before submitting', async () => {
    const f = fixture(), gate = deferred(), form = new TestForm(), errors = []
    await f.start()
    const owned = session(f, { beforeAdd: () => gate.promise })
    registerMediaSubmit(form, { owner: owned.owner, pending: owned.pond.pending, persist: owned.pond.processPending,
        onError: error => errors.push(error) })
    const selected = owned.pond.selectFiles([new File(['abc'], 'manual.txt')])
    await tick()
    assert.equal(f.vm.pond.getFiles().length, 0); assert.equal(f.vm.pond.isAdmitting, true)
    assert.equal(owned.pond.pending(), true); assert.equal(f.formEvents.at(-1), 'form-processing-started')
    assert.equal(form.requestSubmit().defaultPrevented, true); assert.equal(form.submissions, 0)
    gate.resolve(true); await selected; await tick()
    assert.equal(f.uploads.length, 1); assert.equal(form.submissions, 0)
    f.uploads[0][2](f.uploads[0][0]); await tick(); await tick()
    assert.equal(form.submissions, 1); assert.deepEqual(errors, []); assert.equal(owned.pond.pending(), false)
    owned.dispose()
})

test('pure saved-key reorder keeps metadata and attachment identities without fetching fresh signed URLs', async () => {
    let reads = 0
    const index = { first: { name: 'one.pdf', size: 1, type: 'application/pdf', url: '/signed/one' },
        second: { name: 'two.pdf', size: 2, type: 'application/pdf', url: '/signed/two' } }
    const f = fixture({ state: { first: 'one.pdf', second: 'two.pdf' }, shouldAppendFiles: true,
        getUploadedFilesUsing: async () => { reads++; return index } })
    const collection = await f.start(), original = collection.getFiles()
    f.vm.state = { second: 'two.pdf', first: 'one.pdf' }; await f.watchers[0]()
    assert.equal(reads, 1)
    assert.deepEqual(collection.getFiles(), [original[1], original[0]])
    f.dispose()
})

test('owner disposal during asynchronous admission prevents a late add or transfer', async () => {
    const f = fixture(), gate = deferred()
    await f.start(); const owned = session(f, { instantUpload: true, beforeAdd: () => gate.promise })
    const selected = owned.pond.selectFiles([new File(['abc'], 'late.txt')])
    const result = selected.catch(error => error)
    await tick(); owned.dispose(); gate.resolve(true)
    assert.ok(await result instanceof Error); assert.equal(f.uploads.length, 0); assert.equal(f.vm.pond, null)
})

test('a reset during asynchronous admission fences the previous selection instead of resurrecting it', async () => {
    let saved = { initial: { name: 'initial.txt', size: 1, type: 'text/plain' } }
    const f = fixture({ state: { initial: 'initial.txt' }, getUploadedFilesUsing: async () => saved }), gate = deferred()
    await f.start(); const owned = session(f, { instantUpload: true, beforeAdd: () => gate.promise })
    const selected = owned.pond.selectFiles([new File(['abc'], 'late.txt')]).catch(() => {})
    await tick(); saved = {}; f.vm.state = {}; await f.watchers[0]()
    gate.resolve(true); await selected; await tick()
    assert.deepEqual(f.vm.pond.getFiles(), []); assert.equal(f.uploads.length, 0)
    owned.dispose()
})
