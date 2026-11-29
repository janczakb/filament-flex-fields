import test from 'node:test'
import assert from 'node:assert/strict'
import aiImageEditor from '../../resources/js/components/ai-image-editor.js'

const models = {
    openai: { label: 'OpenAI', maxReferences: 3, ratios: ['1:1', '3:2'], qualities: { low: 'Low', high: 'High' }, counts: [1, 4], preserveAspect: false },
    single: { label: 'Single input', maxReferences: 0, ratios: [], qualities: {}, counts: [1], preserveAspect: true },
}
function create(wire = {}) {
    const textarea = { value: 'Edit this image', dispatchEvent() {}, focus() {} }
    const root = { dataset: { fffImageWorkspace: 'workspace', fffImageReferenceState: 'mountedActions.0.data.imageReferences' }, closest: () => null, querySelector: () => textarea }
    const editor = aiImageEditor({ models: structuredClone(models), source: { name: 'original', url: '/source.png' }, workspace: 'private-token', discardUrl: '/discard', csrfToken: 'csrf',
        labels: { references: 'References', referenceTotal: 'Total limit', modelDefault: 'Auto', originalAspect: 'Follow source', referenceLimit: 'Limit', referenceFailed: 'Failed', failed: 'Failed', generating: 'Generating' } })
    Object.assign(editor, { $wire: wire, $el: root, $refs: {}, $nextTick: fn => fn() })
    globalThis.window = new EventTarget()
    editor.init()
    return editor
}

test('capability changes reset incompatible options without silently dropping reference images', () => {
    const editor = create()
    editor.aspect = '3:2'
    editor.quality = 'high'
    editor.count = 4
    editor.referenceRows = [{ filename: 'one.png' }]
    editor.setModel('single')
    assert.equal(editor.aspect, 'original')
    assert.equal(editor.quality, 'auto')
    assert.equal(editor.count, 1)
    assert.equal(editor.referenceRows.length, 1)
    assert.deepEqual(editor.ratioOptions().map(option => option.value), ['auto', 'original'])
    assert.equal(editor.profile.maxReferences, 0)
})

test('does not submit references to a model that does not support them', async () => {
    let calls = 0
    const editor = create({ mountAction() { calls++ } })
    editor.setModel('single')
    editor.referenceRows = [{ filename: 'one.png' }]
    await editor.submitEdit()
    assert.equal(calls, 0)
    assert.equal(editor.error, 'Limit')
})

test('rejects unsupported and oversized reference images before starting uploads', async () => {
    let uploads = 0
    const editor = create({ uploadMultiple() { uploads++ } })
    await editor.addReferences([{ size: 1, type: 'image/svg+xml' }])
    await editor.addReferences([{ size: 11 * 1024 * 1024, type: 'image/png' }])
    assert.equal(uploads, 0)
    assert.equal(editor.error, 'Limit')
})

test('closes the server workspace once on disposal, independently of pending Livewire actions', async () => {
    const previous = globalThis.fetch
    const calls = []
    globalThis.fetch = async (...arguments_) => { calls.push(arguments_); return { ok: true } }
    try {
        const editor = create()
        editor.destroy()
        editor.destroy()
        assert.equal(calls.length, 1)
        assert.equal(calls[0][0], '/discard')
        assert.deepEqual(JSON.parse(calls[0][1].body), { workspace: 'private-token' })
        assert.equal(calls[0][1].keepalive, true)
    } finally { globalThis.fetch = previous }
})

test('failed generations keep their card and exact retry settings; delete restores the original', async () => {
    const requests = []
    const editor = create({ async mountAction(name, arguments_) { requests.push(arguments_); return { error: 'Provider quota reached' } } })
    await editor.submitEdit()
    assert.equal(editor.versions.length, 2)
    const failed = editor.history.at(-1)
    assert.equal(editor.currentImage.id, 'original')
    assert.equal(editor.previewVersions.length, 1)
    assert.equal(editor.showHistory, true)
    assert.equal(failed.failed, true)
    assert.equal(failed.pending, false)
    assert.equal(failed.errorMessage, 'Provider quota reached')
    assert.equal(editor.error, '')
    editor.setModel('single')
    await editor.retryVersion(failed)
    assert.equal(editor.model, 'openai')
    assert.equal(requests.length, 2)
    assert.notEqual(requests[0].requestId, requests[1].requestId)
    assert.deepEqual(requests[0].options, requests[1].options)
    assert.equal(editor.versions.length, 2)
    editor.deleteVersion(editor.history.at(-1))
    assert.equal(editor.versions.length, 1)
    assert.equal(editor.selected, 'original')
})

test('keeps a plain attachment label and blocks uploads at the limit', async () => {
    let uploads = 0
    const editor = create({ uploadMultiple() { uploads++ } })
    editor.referenceRows = [1, 2, 3].map(id => ({ filename: String(id), size: 1 }))
    assert.equal(editor.referenceButtonLabel, 'References')
    assert.equal(editor.referenceLimitReached, true)
    await editor.addReferences([new File(['image'], 'another.png', { type: 'image/png' })])
    assert.equal(uploads, 0)
    editor.referenceRows.pop()
    assert.equal(editor.referenceLimitReached, false)
})

test('admits new references on the server before displaying them and removes rejected uploads', async () => {
    const removed = []
    const editor = create({
        uploadMultiple(path, files, success) { success(['new-reference']) },
        async mountAction(name) { assert.equal(name, 'admitImageReferences'); return { error: 'Reference limit exceeded' } },
        removeUpload(path, filename, success) { removed.push(filename); success() },
    })
    await editor.addReferences([new File(['image'], 'reference.png', { type: 'image/png' })])
    assert.equal(editor.referenceRows.length, 0)
    assert.equal(editor.error, 'Reference limit exceeded')
    assert.deepEqual(removed, ['new-reference'])
    assert.equal(editor.uploadingReference, false)
})

test('rejects a combined reference payload over the byte limit before uploading', async () => {
    let uploads = 0
    const editor = create({ uploadMultiple() { uploads++ } })
    editor.models.openai.maxReferences = 13
    await editor.addReferences(Array.from({length: 4}, () => ({ size: 10 * 1024 * 1024, type: 'image/png' })))
    assert.equal(uploads, 0)
    assert.equal(editor.error, 'Total limit')
})

test('queued generation polls into the same pending tile and decodes its completed result', async () => {
    const previous = globalThis.Image
    globalThis.Image = class { naturalWidth = 100; naturalHeight = 100; async decode() {} }
    try {
        const calls = []
        const editor = create({ async mountAction(name, arguments_) {
            calls.push(name)
            if (name === 'performImageEdit') return { task: arguments_.requestId, status: 'queued' }
            assert.equal(name, 'pollImageEdit')
            return { status: 'complete', images: [{ name: 'Edited', url: '/private-result', token: 'candidate' }] }
        } })
        await editor.submitEdit()
        assert.deepEqual(calls, ['performImageEdit', 'pollImageEdit'])
        assert.equal(editor.versions.length, 2)
        assert.equal(editor.currentImage.token, 'candidate')
        assert.equal(editor.generating, false)
    } finally { globalThis.Image = previous }
})


test('a failed edit restores the selected successful version and retries from its exact source', async () => {
    const requests = []
    const editor = create({ async mountAction(name, args) { requests.push(args); return { error: 'Quota' } } })
    const previous = { id: 'accepted-preview', name: 'Previous', url: '/previous.png', token: 'previous-token', ratio: 1.5 }
    editor.versions.push(previous)
    editor.selected = previous.id
    await editor.submitEdit()
    assert.equal(editor.currentImage.url, '/previous.png')
    assert.equal(editor.currentImage.token, 'previous-token')
    const failed = editor.history.at(-1)
    assert.equal(failed.failed, true)
    assert.equal(failed.baseImage.id, previous.id)
    editor.selected = 'original'
    await editor.retryVersion(failed)
    assert.equal(requests[1].sourceToken, 'previous-token')
    assert.equal(editor.currentImage.url, '/previous.png')
})

test('retrying a failure from the original never substitutes a currently selected generated source', async () => {
    const requests = []
    const editor = create({ async mountAction(name, args) { requests.push(args); return { error: 'Quota' } } })
    await editor.submitEdit()
    const failed = editor.history.at(-1)
    editor.versions.push({ id: 'other', token: 'other-token', url: '/other.png' })
    editor.selected = 'other'
    await editor.retryVersion(failed)
    assert.equal(requests[1].sourceToken, null)
    assert.equal(editor.currentImage.id, 'original')
})

test('a network failure restores the image and reveals history even when it was hidden', async () => {
    const editor = create({ async mountAction() { throw new Error('Offline') } })
    editor.showHistory = false
    await editor.submitEdit()
    assert.equal(editor.currentImage.url, '/source.png')
    assert.equal(editor.history.at(-1).failed, true)
    assert.equal(editor.showHistory, true)
    assert.equal(editor.generating, false)
})
