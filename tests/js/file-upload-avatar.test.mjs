import assert from 'node:assert/strict'
import { test } from 'node:test'
import { createAvatarCrop } from '../../resources/js/file-upload/presentation/avatar-crop.js'
import { createAvatarFeedback } from '../../resources/js/file-upload/presentation/avatar-feedback.js'
import { isStaticRaster } from '../../resources/js/file-upload/presentation/local-thumbnails.js'
import { createMediaOwner } from '../../resources/js/media/lifecycle/owner.js'

test('static AVIF images can be cropped while animated and malformed AVIF remain intact', async () => {
    const avif = new Uint8Array(24)
    new DataView(avif.buffer).setUint32(0, avif.length)
    avif.set(new TextEncoder().encode('ftypavif'), 4)
    avif.set(new TextEncoder().encode('mif1avif'), 16)
    assert.equal(await isStaticRaster(new Blob([avif], { type: 'image/avif' })), true)
    avif.set(new TextEncoder().encode('avis'), 20)
    assert.equal(await isStaticRaster(new Blob([avif], { type: 'image/avif' })), false)
    new DataView(avif.buffer).setUint32(0, 65540)
    assert.equal(await isStaticRaster(new Blob([avif], { type: 'image/avif' })), false)
})

function feedbackFixture(t, reduced = false) {
    t.mock.timers.enable({ apis: ['setTimeout'] })
    const previous = globalThis.matchMedia
    globalThis.matchMedia = () => ({ matches: reduced })
    const owner = createMediaOwner()
    t.after(() => { owner.dispose(); globalThis.matchMedia = previous })
    const field = { files: [], avatarSettled: null, avatarNotice: null, avatarSubmitting: false,
        avatarIsUploading() { return this.avatarSubmitting || !!this.files[0]?.uploading } }
    return { owner, field, feedback: createAvatarFeedback(owner, field) }
}

test('avatar stays in its uploading state through native file loading and completes with an expiring success notice', async t => {
    const { field, feedback } = feedbackFixture(t)
    let finish
    const complete = new Promise(resolve => { finish = resolve })
    const pond = { selectFiles: async () => [{ id: 'first' }], whenProcessed: () => complete }
    const uploading = feedback.upload([new File(['photo'], 'avatar.jpg')], pond)
    assert.equal(field.avatarRingPhase(), 'waiting')
    await Promise.resolve()
    assert.equal(field.avatarRingPhase(), 'waiting')
    field.files = [{ pondId: 'first', uploading: true, progressVisible: true }]
    assert.equal(field.avatarRingPhase(), 'progress')
    field.files = [{ pondId: 'first', uploaded: true }]
    feedback.updated(field.files[0])
    finish()
    await uploading
    assert.equal(field.avatarSubmitting, false)
    assert.equal(field.avatarRingPhase(), 'settling')
    t.mock.timers.tick(479)
    assert.equal(field.avatarNotice, null)
    t.mock.timers.tick(1)
    assert.equal(field.avatarNotice, 'updated')
    t.mock.timers.tick(2599)
    assert.equal(field.avatarNotice, 'updated')
    t.mock.timers.tick(1)
    assert.equal(field.avatarNotice, null)
    assert.equal(field.avatarRingPhase(), 'idle')
})

test('avatar feedback belongs to one field and old success timers cannot clear a newer operation', t => {
    const { owner, field, feedback } = feedbackFixture(t)
    const other = { files: [], avatarSettled: null, avatarNotice: null, avatarIsUploading: () => false }
    const second = createAvatarFeedback(owner, other)
    feedback.updated({ pondId: 'first' })
    t.mock.timers.tick(480)
    second.removed()
    t.mock.timers.tick(1000)
    feedback.reset()
    feedback.updated({ pondId: 'replacement' })
    t.mock.timers.tick(480)
    t.mock.timers.tick(1120)
    assert.equal(other.avatarNotice, null)
    assert.equal(field.avatarNotice, 'updated')
    assert.equal(field.avatarSettled, 'replacement')
    owner.dispose()
    t.mock.timers.tick(5000)
    assert.equal(field.avatarNotice, 'updated')
})

test('reduced motion skips the settle ring and still restores the default avatar hint', t => {
    const { field, feedback } = feedbackFixture(t, true)
    feedback.updated({ pondId: 'first' })
    assert.equal(field.avatarSettled, null)
    assert.equal(field.avatarNotice, 'updated')
    t.mock.timers.tick(2600)
    assert.equal(field.avatarNotice, null)
})

test('cancelled avatar uploads release the uploading state and native failures remain visible', async t => {
    const { field, feedback } = feedbackFixture(t)
    const pond = { selectFiles: async () => [{ id: 'first' }], whenProcessed: async () => { throw { reason: 'upload_cancelled' } } }
    assert.equal(await feedback.upload([], pond), false)
    assert.equal(field.avatarSubmitting, false)
    const failure = Object.assign(new Error('Connection lost'), { reason: 'upload_failed' })
    pond.whenProcessed = async () => { throw failure }
    await assert.rejects(feedback.upload([], pond), failure)
    field.files = [{ failed: true }]
    assert.equal(field.avatarRingPhase(), 'failed')
    assert.equal(field.avatarSubmitting, false)
})

test('avatar crop bounds prevent exposed image edges while zoom and keyboard controls remain usable', () => {
    const owner = createMediaOwner()
    try {
        const vm = createAvatarCrop({ owner, config: {}, upload() {} })
        vm.avatarCrop = { width: 400, height: 200, x: 0, y: 0, zoom: 1 }
        vm.moveAvatarCrop(10, 10, 1)
        assert.equal(vm.avatarCrop.x, .5)
        assert.equal(vm.avatarCrop.y, 0)
        vm.setAvatarZoom(100)
        assert.equal(vm.avatarCrop.zoom, 3)
        const position = vm.avatarCrop.x
        vm.avatarCropBusy = true
        vm.moveAvatarCrop(-10, -10, 3)
        assert.equal(vm.avatarCrop.x, position)
        vm.avatarCropBusy = false
        let prevented = 0
        vm.avatarCropKey({ key: '0', preventDefault() { prevented++ }, stopPropagation() {} })
        assert.equal(vm.avatarCrop.zoom, 1)
        assert.equal(vm.avatarCrop.x, 0)
        assert.equal(vm.avatarCrop.y, 0)
        assert.equal(prevented, 1)
    } finally { owner.dispose() }
})

test('animated avatar input retains the original file instead of flattening it through the cropper', async () => {
    const owner = createMediaOwner()
    const uploads = []
    try {
        const vm = createAvatarCrop({ owner, config: {}, upload: files => uploads.push(files) })
        const file = new File(['GIF89a'], 'animated.gif', { type: 'image/gif' })
        await vm.openAvatarCrop(file)
        assert.equal(vm.avatarCrop, null)
        assert.equal(vm.avatarCropLoading, false)
        assert.deepEqual(uploads, [[file]])
    } finally { owner.dispose() }
})

test('avatar crop mounts its workspace on first valid intent before changing the rest layout', async () => {
    const previousImage = globalThis.Image, previousMatchMedia = globalThis.matchMedia
    globalThis.Image = class { naturalWidth = 400; naturalHeight = 200; async decode() {} }
    globalThis.matchMedia = () => ({ matches: true })
    const owner = createMediaOwner()
    try {
        const vm = createAvatarCrop({ owner, config: { previewThumbnailMaxPixels: 16000000 }, upload() {} })
        const layout = { dataset: { avatarMode: 'rest', invalid: 'Invalid avatar' }, focus() {} }
        let mounts = 0
        vm.$refs = { avatarLayout: layout }
        vm.$nextTick = callback => Promise.resolve().then(() => {
            if (!vm.$refs.avatarCropStage) {
                assert.equal(vm.avatarCropMounted, true)
                assert.equal(vm.avatarCrop, null)
                assert.equal(layout.dataset.avatarMode, 'rest')
                vm.$refs.avatarCropStage = { focus() {} }
                mounts++
            }
            callback?.()
        })
        assert.equal(vm.avatarCropMounted, false)
        await vm.openAvatarCrop(new File(['photo'], 'photo.jpg', { type: 'image/jpeg' }))
        assert.equal(vm.avatarCropMounted, true)
        assert.equal(layout.dataset.avatarMode, 'crop')
        assert.equal(vm.avatarCrop.width, 400)
        assert.equal(mounts, 1)
        vm.closeAvatarCrop()
        assert.equal(layout.dataset.avatarMode, 'rest')
        await vm.openAvatarCrop(new File(['other photo'], 'replacement.jpg', { type: 'image/jpeg' }))
        assert.equal(mounts, 1)
    } finally {
        owner.dispose()
        globalThis.Image = previousImage
        globalThis.matchMedia = previousMatchMedia
    }
})

test('invalid avatars report the translated error without mounting a crop workspace', async () => {
    const previousImage = globalThis.Image
    globalThis.Image = class { async decode() { throw new Error('Decode rejected') } }
    const owner = createMediaOwner()
    try {
        const vm = createAvatarCrop({ owner, config: {}, upload() {} })
        vm.$refs = { avatarLayout: { dataset: { invalid: 'Translated invalid image' } } }
        vm.$nextTick = () => assert.fail('Invalid images should not mount crop UI')
        await vm.openAvatarCrop(new File(['invalid'], 'invalid.jpg', { type: 'image/jpeg' }))
        assert.equal(vm.avatarCropMounted, false)
        assert.equal(vm.avatarCrop, null)
        assert.equal(vm.actionError, 'Translated invalid image')
        assert.equal(vm.avatarCropLoading, false)
    } finally { owner.dispose(); globalThis.Image = previousImage }
})
