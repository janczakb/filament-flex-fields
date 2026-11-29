import assert from 'node:assert/strict'
import { test } from 'node:test'
import createTransport from '../../resources/js/file-upload/runtime/livewire-transport.js'
import { createTransferScheduler } from '../../resources/js/media/upload/transfer-scheduler.js'

const tick = () => new Promise(resolve => setImmediate(resolve))
function fixture(overrides = {}) {
    const uploads = [], removed = [], cancelled = [], watchers = []
    const config = { state: {}, isMultiple: true, maxParallelUploads: 2, scheduler: createTransferScheduler(),
        uploadFailureMessage: 'Failed', getUploadedFilesUsing: async () => ({}),
        uploadUsing: (...args) => uploads.push(args), cancelUploadUsing: id => cancelled.push(id),
        deleteUploadedFileUsing: async id => removed.push(['stored', id]),
        removeUploadedFileUsing: async id => removed.push(['temporary', id]), ...overrides }
    const vm = createTransport(config)
    Object.assign(vm, { $el: { ownerDocument: {}, closest: () => null }, $watch: (_name, callback) => { watchers.push(callback); return () => {} } })
    return { vm, config, uploads, removed, cancelled, watchers,
        async start() { await vm.init(); return vm.pond },
        dispose: () => vm.destroy() }
}

test('an empty uploader becomes ready without any file engine DOM, upload or metadata fetch repetition', async () => {
    let reads = 0
    const f = fixture({ getUploadedFilesUsing: async () => { reads++; return {} } })
    const collection = await f.start()
    assert.equal(collection.kind, 'livewire')
    assert.equal(f.vm.isInitializing, false)
    assert.deepEqual(collection.getFiles(), [])
    await f.vm.init()
    assert.equal(reads, 1)
    assert.equal(f.uploads.length, 0)
    f.dispose()
})

test('stored files retain distinct authorized keys even if previews are shared or absent', async () => {
    const f = fixture({ shouldAppendFiles: true, getUploadedFilesUsing: async () => ({
        first: { name: 'one.png', type: 'image/png', size: 20, url: '/preview', downloadableUrl: '/one' },
        second: { name: 'two.png', type: 'image/png', size: 30, url: '/preview', downloadableUrl: '/two' },
        third: { name: 'three.pdf', type: 'application/pdf', size: 40, url: null },
    }) })
    const collection = await f.start(), files = collection.getFiles()
    assert.equal(new Set(files.map(file => file.source)).size, 3)
    assert.equal(files[0].previewUrl, '/preview')
    assert.equal(files[1].getMetadata('downloadableUrl'), '/two')
    await collection.removeFile(files[1].id)
    assert.deepEqual(f.removed, [['stored', 'second']])
    assert.equal(f.uploads.length, 0)
    f.dispose()
})

test('transfer uses authoritative callbacks and progress without changing file bytes', async () => {
    const f = fixture(), collection = await f.start(), progress = [], completed = []
    collection.on('processfileprogress', (_file, fraction) => progress.push(fraction))
    collection.on('processfile', (error, file) => completed.push([error, file.serverId]))
    const file = new File(['same bytes'], 'document.pdf', { type: 'application/pdf' })
    const item = await collection.addFile(file)
    await tick()
    assert.equal(f.uploads.length, 1)
    assert.equal(f.uploads[0][1], file)
    f.uploads[0][4](true, 42, 100)
    f.vm.state = { [f.uploads[0][0]]: 'livewire-file:owned-file' }
    f.uploads[0][2](f.uploads[0][0])
    await tick()
    assert.equal(item.status, 5)
    assert.equal(f.vm.activeUploads, 0)
    assert.deepEqual(progress, [.42])
    assert.deepEqual(completed, [[null, f.uploads[0][0]]])
    assert.equal(f.vm.lastState, JSON.stringify(f.vm.state))
    f.dispose()
})

test('failed uploads retain the source for an explicit retry with a new temporary key', async () => {
    const f = fixture(), collection = await f.start()
    const item = await collection.addFile(new File(['bytes'], 'file.txt'))
    await tick(); f.uploads[0][3](); await tick()
    assert.equal(item.status, 6)
    const retry = collection.processFile(item.id)
    await tick()
    assert.notEqual(f.uploads[0][0], f.uploads[1][0])
    f.uploads[1][2](f.uploads[1][0]); await retry
    assert.equal(item.status, 5)
    f.dispose()
})

test('cancellation settles the request once and ignores a late completion', async () => {
    const f = fixture(), collection = await f.start(), completed = []
    collection.on('processfile', (_error, file) => completed.push(file.serverId))
    const item = await collection.addFile(new File(['bytes'], 'file.txt'))
    await tick(); await item.abortProcessing()
    assert.equal(item.status, 2)
    assert.deepEqual(f.cancelled, [f.uploads[0][0]])
    f.uploads[0][2]('late-key')
    assert.equal(item.serverId, null)
    assert.deepEqual(completed, [])
    assert.equal(f.vm.activeUploads, 0)
    f.dispose()
})

test('page concurrency is bounded across fields and queued cancellation never starts a transfer', async () => {
    const scheduler = createTransferScheduler(1)
    const a = fixture({ scheduler }), b = fixture({ scheduler })
    const ca = await a.start(), cb = await b.start()
    const one = await ca.addFile(new File(['a'], 'one.txt'))
    const two = await cb.addFile(new File(['b'], 'two.txt'))
    await tick()
    assert.equal(a.uploads.length + b.uploads.length, 1)
    await two.abortProcessing()
    a.uploads[0][2](a.uploads[0][0]); await tick()
    assert.equal(one.status, 5)
    assert.equal(b.uploads.length, 0)
    assert.deepEqual(scheduler.snapshot(), { running: 0, queued: 0, owners: 0 })
    a.dispose(); b.dispose()
})

test('owner destruction cancels only its own request and prevents late updates', async () => {
    const scheduler = createTransferScheduler(2)
    const a = fixture({ scheduler }), b = fixture({ scheduler })
    const ca = await a.start(), cb = await b.start()
    await ca.addFile(new File(['a'], 'a.txt'))
    const second = await cb.addFile(new File(['b'], 'b.txt'))
    await tick(); a.dispose()
    assert.equal(a.cancelled.length, 1)
    assert.equal(b.cancelled.length, 0)
    b.uploads[0][2](b.uploads[0][0]); await tick()
    assert.equal(second.status, 5)
    b.dispose()
})

test('limits and admission run before transfer, with disabled fields rejecting mutation', async () => {
    const f = fixture({ acceptedFileTypes: ['application/pdf'], maxSize: '1KB', minSize: '0.001KB', maxFiles: 1 })
    const collection = await f.start()
    await assert.rejects(collection.addFile(new File(['text'], 'bad.txt', { type: 'text/plain' })))
    await assert.rejects(collection.addFile(new File([new Uint8Array(2048)], 'big.pdf', { type: 'application/pdf' })))
    collection.setOptions({ instantUpload: false })
    await collection.addFile(new File(['ok'], 'ok.pdf', { type: 'application/pdf' }))
    await assert.rejects(collection.addFile(new File(['more'], 'more.pdf', { type: 'application/pdf' })))
    assert.equal(f.uploads.length, 0)
    collection.setOptions({ disabled: true })
    await assert.rejects(collection.removeFile(collection.getFiles()[0].id))
    f.dispose()
})

test('external saved-state changes refresh only their owner and equal snapshots do not refetch', async () => {
    let reads = 0
    const f = fixture({ getUploadedFilesUsing: async () => { reads++; return reads === 1 ? {} : { saved: { name: 'saved.pdf', type: 'application/pdf', size: 5 } } } })
    const collection = await f.start()
    await f.watchers[0](); assert.equal(reads, 1)
    f.vm.state = { saved: 'documents/saved.pdf' }
    await f.watchers[0]()
    assert.equal(reads, 2)
    assert.equal(collection.getFiles()[0].filename, 'saved.pdf')
    f.dispose()
})

test('stored metadata refresh keeps attachment identity and updates authorized URLs', async () => {
    let second = false
    const f = fixture({ getUploadedFilesUsing: async () => ({ saved: { name: second ? 'renamed.webp' : 'old.png', type: second ? 'image/webp' : 'image/png', size: second ? 20 : 10, url: second ? '/new' : '/old', downloadableUrl: second ? '/download-new' : '/download-old' } }) })
    const collection = await f.start(), original = collection.getFiles()[0]
    second = true
    await f.vm.getFiles()
    const refreshed = collection.getFiles()[0]
    assert.equal(refreshed, original)
    assert.equal(refreshed.filename, 'renamed.webp')
    assert.equal(refreshed.fileSize, 20)
    assert.equal(refreshed.previewUrl, '/new')
    assert.equal(refreshed.getMetadata('downloadableUrl'), '/download-new')
    assert.equal(f.uploads.length, 0)
    f.dispose()
})

test('queue rejection becomes a retryable file error instead of leaving an upload queued forever', async () => {
    const scheduler = createTransferScheduler(1, 1)
    const a = fixture({ scheduler }), b = fixture({ scheduler }), c = fixture({ scheduler })
    const ca = await a.start(), cb = await b.start(), cc = await c.start()
    await ca.addFile(new File(['a'], 'a.txt'))
    await cb.addFile(new File(['b'], 'b.txt'))
    const rejected = await cc.addFile(new File(['c'], 'c.txt'))
    await tick()
    assert.equal(rejected.status, 6)
    assert.equal(c.vm.error, 'Failed')
    assert.equal(c.uploads.length, 0)
    a.uploads[0][2](a.uploads[0][0]); await tick()
    b.uploads[0][2](b.uploads[0][0]); await tick()
    const retry = cc.processFile(rejected.id)
    await tick(); c.uploads[0][2](c.uploads[0][0]); await retry
    assert.equal(rejected.status, 5)
    a.dispose(); b.dispose(); c.dispose()
})

test('the scheduler rotates field ownership and releases cancelled queued owners', async () => {
    const scheduler = createTransferScheduler(1), order = [], releases = []
    const run = name => () => new Promise(resolve => { order.push(name); releases.push(resolve) })
    const first = scheduler.schedule('a', run('a1'))
    const second = scheduler.schedule('a', run('a2'))
    const third = scheduler.schedule('b', run('b1'))
    const fourth = scheduler.schedule('a', run('a3'))
    await tick(); releases.shift()(); await tick()
    releases.shift()(); await tick()
    releases.shift()(); await tick()
    releases.shift()(); await Promise.all([first, second, third, fourth]); await tick()
    assert.deepEqual(order, ['a1', 'a2', 'b1', 'a3'])
    assert.deepEqual(scheduler.snapshot(), { running: 0, queued: 0, owners: 0 })
})
