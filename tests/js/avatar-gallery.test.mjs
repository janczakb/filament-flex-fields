import assert from 'node:assert/strict'
import { test } from 'node:test'
import { createAvatarGallery, avatarPayloadBlob } from '../../resources/js/file-upload/presentation/avatar-gallery.js'
import { createMediaOwner } from '../../resources/js/media/lifecycle/owner.js'
import createEditorTransport from '../../resources/js/file-upload/editor/transport.js'

test('replacing a completed avatar holds native reconciliation through upload completion', async () => {
    const original = { fileKey: 'old', isStored: false, editorial: null }
    const field = createEditorTransport({ state: { old: 'livewire-file:original' }, captureImageEditorFileUsing: async () => original })
    const previous = { id: 'prior', origin: 1, serverId: 'old' }
    field.pond = { async addFile(file, options) {
        assert.equal(field.shouldUpdateState, false)
        assert.equal(options.metadata.fffEditorReplacement, original)
        return { id: 'incoming' }
    } }

    assert.equal(await field.replaceAvatar(new File(['avatar'], 'avatar.png'), previous, async id => {
        assert.equal(id, 'incoming')
        assert.equal(field.shouldUpdateState, false)
        field.state = { new: 'livewire-file:replacement' }
    }), true)
    assert.equal(field.shouldUpdateState, true)
    assert.equal(field.lastState, JSON.stringify(field.state))
})

test('failed avatar replacement restores the previous file from the authoritative state', async () => {
    const original = { fileKey: 'old', isStored: false, editorial: null }
    const field = createEditorTransport({ state: { old: 'livewire-file:original' }, captureImageEditorFileUsing: async () => original })
    const previous = { id: 'prior', origin: 1, serverId: 'old' }
    field.pond = { addFile: async () => ({ id: 'incoming' }), getFile: () => null }
    field.getFiles = async () => [previous]

    await assert.rejects(field.replaceAvatar(new File(['avatar'], 'avatar.png'), previous, async () => { throw new Error('Upload failed') }), /Upload failed/)
    assert.deepEqual(field.pond.files, [previous])
    assert.equal(field.shouldUpdateState, true)
    assert.equal(field.state.old, 'livewire-file:original')
})

test('failed avatar transfers keep the retryable draft and preserve the previous association until explicit discard', async () => {
    const original = { fileKey: 'old', isStored: false, editorial: null }
    const field = createEditorTransport({ state: { old: 'livewire-file:original' }, captureImageEditorFileUsing: async () => original })
    const previous = { id: 'prior', origin: 1, serverId: 'old' }
    const draft = { id: 'incoming', status: 6 }
    let current = [draft]
    field.pond = {
        addFile: async () => draft, getFile: id => current.find(file => file.id === id), getFiles: () => current,
        async removeFile(id) { assert.equal(id, draft.id); assert.equal(field.shouldUpdateState, false); current = [] },
    }
    field.getFiles = async () => [previous]
    await assert.rejects(field.replaceAvatar(new File(['avatar'], 'avatar.png'), previous, async () => {
        throw Object.assign(new Error('Connection lost'), { reason: 'upload_failed' })
    }), /Connection lost/)
    assert.deepEqual(current, [draft])
    assert.equal(field.pond.files, undefined)
    assert.equal(field.state.old, 'livewire-file:original')
    await field.discardAvatar(draft)
    assert.deepEqual(field.pond.files, [previous])
    assert.equal(field.state.old, 'livewire-file:original')
    assert.equal(field.shouldUpdateState, true)
})

test('avatar payload decoding preserves image bytes and rejects unbounded or unexpected formats', async () => {
    const blob = avatarPayloadBlob({ type: 'image/png', base64: btoa('image') }, 5)
    assert.equal(await blob.text(), 'image')
    assert.throws(() => avatarPayloadBlob({ type: 'text/html', base64: btoa('image') }, 5))
    assert.throws(() => avatarPayloadBlob({ type: 'image/png', base64: btoa('too large') }, 5))
})

test('gallery defers provider reads to visibility and never applies a late selection after closing', async () => {
    const previousDocument = globalThis.document
    const previousObserver = globalThis.IntersectionObserver
    let observer, requests = [], finishSelection, selected = [], closed = 0
    const origin = { isConnected: true, focus() {} }
    const rowElement = { dataset: { collection: 'team', galleryKind: 'row' } }
    const tileElement = { dataset: { collection: 'team', galleryKind: 'tile', avatar: 'one' } }
    globalThis.document = { activeElement: origin }
    globalThis.IntersectionObserver = class {
        constructor(callback) { this.callback = callback; observer = this }
        observe() {}
        disconnect() { this.disconnected = true }
        emit(target, isIntersecting = true) { this.callback([{ target, isIntersecting }]) }
    }
    const parentOwner = createMediaOwner()
    try {
        const vm = createAvatarGallery({
            config: { collections: [{ id: 'team', label: 'Team' }], maxCachedImages: 12, maxItemsPerCollection: 48, previewMaxBytes: 1024, labels: {} },
            parentOwner, onClose: () => closed++, onSelect: file => selected.push(file),
            request: async (method, args) => {
                requests.push({ method, args })
                if (method === 'getAvatarGalleryPage') return { items: [{ id: 'one', label: 'One', token: 'proof' }], nextCursor: null }
                if (method === 'getAvatarGalleryPreviews') return { one: { type: 'image/png', base64: btoa('image') } }
                return new Promise(resolve => { finishSelection = resolve })
            },
        })
        vm.$nextTick = callback => callback()
        vm.$refs = { galleryClose: { focus() {} }, galleryDialog: { showModal() { this.open = true }, close() { this.open = false } },
            galleryScroll: { querySelectorAll: () => [rowElement, tileElement] } }
        vm.init()
        assert.equal(requests.length, 0)
        observer.emit(rowElement)
        await new Promise(resolve => setImmediate(resolve))
        assert.deepEqual(requests.map(request => request.method), ['getAvatarGalleryPage'])
        observer.emit(tileElement)
        await new Promise(resolve => setImmediate(resolve))
        assert.equal(requests[1].method, 'getAvatarGalleryPreviews')
        assert.deepEqual(requests[1].args.items, [{ id: 'one', token: 'proof' }])
        assert.ok(vm.rows[0].items[0].url.startsWith('blob:'))
        vm.choose(vm.rows[0], vm.rows[0].items[0])
        const confirmation = vm.confirm()
        vm.close()
        finishSelection({ name: 'avatar.png', type: 'image/png', base64: btoa('image') })
        await confirmation
        assert.equal(closed, 1)
        assert.deepEqual(selected, [])
        assert.equal(observer.disconnected, true)
        parentOwner.dispose()
    } finally {
        parentOwner.dispose()
        globalThis.document = previousDocument
        globalThis.IntersectionObserver = previousObserver
    }
})

test('removing the field closes an open gallery and retires observers', () => {
    const previousDocument = globalThis.document, previousObserver = globalThis.IntersectionObserver
    let disconnected = 0, closes = 0
    globalThis.document = { activeElement: null }
    globalThis.IntersectionObserver = class { observe() {} disconnect() { disconnected++ } }
    const parentOwner = createMediaOwner()
    try {
        const vm = createAvatarGallery({ config: { collections: [], labels: {} }, parentOwner, request: () => assert.fail('No provider call expected'), onClose() {}, onSelect() {} })
        vm.$nextTick = callback => callback()
        vm.$refs = { galleryClose: { focus() {} }, galleryDialog: { open: false, showModal() { this.open = true }, close() { closes++; this.open = false } }, galleryScroll: { querySelectorAll: () => [] } }
        vm.init()
        parentOwner.dispose()
        assert.equal(disconnected, 1)
        assert.equal(closes, 1)
    } finally {
        parentOwner.dispose()
        globalThis.document = previousDocument
        globalThis.IntersectionObserver = previousObserver
    }
})

function galleryPreviewFixture() {
    const saved = { document: globalThis.document, observer: globalThis.IntersectionObserver }
    let observer
    const requests = []
    const rowElement = { dataset: { collection: 'team', galleryKind: 'row' } }
    const tileElement = { dataset: { collection: 'team', galleryKind: 'tile', avatar: 'one' } }
    globalThis.document = { activeElement: null }
    globalThis.IntersectionObserver = class {
        constructor(callback) { this.callback = callback; observer = this }
        observe() {}
        disconnect() { this.disconnected = true }
        emit(target, isIntersecting = true) { this.callback([{ target, isIntersecting }]) }
    }
    const parentOwner = createMediaOwner()
    const vm = createAvatarGallery({
        config: { collections: [{ id: 'team', label: 'Team' }], maxCachedImages: 12, maxItemsPerCollection: 48, previewMaxBytes: 1024, labels: {} },
        parentOwner, onClose() {}, onSelect() {},
        request: async (method, args) => {
            requests.push({ method, args })
            if (method === 'getAvatarGalleryPage') return { items: [{ id: 'one', label: 'One', token: 'proof' }], nextCursor: null }
            return { one: { url: 'https://example.test/avatar.png' } }
        },
    })
    vm.$nextTick = callback => callback()
    vm.$refs = { galleryClose: { focus() {} }, galleryDialog: { showModal() { this.open = true }, close() { this.open = false } },
        galleryScroll: { querySelectorAll: () => [rowElement, tileElement] } }
    return {
        vm, requests, parentOwner,
        async preview() {
            vm.init()
            observer.emit(rowElement)
            await new Promise(resolve => setImmediate(resolve))
            observer.emit(tileElement)
            await new Promise(resolve => setImmediate(resolve))
            return vm.rows[0].items[0]
        },
        cleanup() {
            parentOwner.dispose()
            globalThis.document = saved.document
            globalThis.IntersectionObserver = saved.observer
        },
    }
}

test('gallery keeps its skeleton until the actual image finishes decoding', async () => {
    const fixture = galleryPreviewFixture()
    try {
        const item = await fixture.preview()
        assert.equal(item.ready, false)
        let finishDecode
        const image = { naturalWidth: 128, getAttribute: () => item.url, decode: () => new Promise(resolve => { finishDecode = resolve }) }
        const loaded = fixture.vm.imageLoaded(fixture.vm.rows[0], item, image)
        assert.equal(item.ready, false)
        finishDecode()
        await loaded
        assert.equal(item.ready, true)
        assert.equal(item.error, false)
        assert.equal(fixture.requests.length, 2)
    } finally { fixture.cleanup() }
})

test('gallery retires failed preview URLs and retries only the selected tile', async () => {
    const fixture = galleryPreviewFixture()
    try {
        const item = await fixture.preview()
        const image = { naturalWidth: 0, getAttribute: () => item.url, decode: async () => { throw new Error('Corrupt preview') } }
        await fixture.vm.imageLoaded(fixture.vm.rows[0], item, image)
        assert.equal(item.ready, false)
        assert.equal(item.error, true)
        assert.equal(item.url, null)
        fixture.vm.retryItem(fixture.vm.rows[0], item)
        await new Promise(resolve => setImmediate(resolve))
        assert.equal(item.error, false)
        assert.equal(item.ready, false)
        assert.equal(item.url, 'https://example.test/avatar.png')
        assert.deepEqual(fixture.requests[2].args.items, [{ id: 'one', token: 'proof' }])
    } finally { fixture.cleanup() }
})

test('gallery ignores decoding completion after its owner closes or its source changes', async () => {
    const fixture = galleryPreviewFixture()
    try {
        const item = await fixture.preview()
        let finishDecode
        const original = item.url
        const image = { naturalWidth: 128, getAttribute: () => original, decode: () => new Promise(resolve => { finishDecode = resolve }) }
        const staleLoad = fixture.vm.imageLoaded(fixture.vm.rows[0], item, image)
        item.url = 'https://example.test/replacement.png'
        finishDecode()
        await staleLoad
        assert.equal(item.ready, false)
        const closedLoad = fixture.vm.imageLoaded(fixture.vm.rows[0], item, { ...image, getAttribute: () => item.url })
        fixture.parentOwner.dispose()
        finishDecode()
        await closedLoad
        assert.equal(item.ready, false)
        assert.equal(item.error, false)
    } finally { fixture.cleanup() }
})

test('300 configured but unopened galleries perform no provider reads or observer work', () => {
    let calls = 0
    const parentOwner = createMediaOwner()
    const galleries = Array.from({ length: 300 }, () => createAvatarGallery({
        config: { collections: [{ id: 'team', label: 'Team' }], labels: {} },
        parentOwner, request: () => { calls++; throw new Error('Closed gallery requested data') }, onClose() {}, onSelect() {},
    }))
    assert.equal(calls, 0)
    assert.ok(galleries.every(gallery => gallery.rows[0].items.length === 0))
    parentOwner.dispose()
})
