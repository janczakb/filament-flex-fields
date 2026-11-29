import assert from 'node:assert/strict'
import { test } from 'node:test'
import { createHash } from 'node:crypto'
import { prepareUploadRow, resolveUploadRenderConfig } from '../../resources/js/file-upload/runtime/render-transport.js'

function fragment(component, options) {
    const raw = JSON.stringify({ format: 1, kind: 'control-configuration', component, options })
    const id = createHash('sha256').update(raw).digest('hex')
    const definition = { content: { textContent: raw } }
    const document = { nodeType: 9, querySelectorAll: selector => selector.includes(id) ? [definition] : [] }
    const root = { ownerDocument: document, getRootNode: () => document }
    return { root, id, document }
}

test('shared upload settings produce independent mutable configurations and retain local attachment identities', () => {
    const { root, id } = fragment('upload-presentation', { isDisabled: false, labels: { action: 'Upload' }, maxFiles: 5 })
    const firstFiles = [{ nativeKey: 'one', name: 'private-one.pdf' }]
    const first = resolveUploadRenderConfig({ renderConfigurationId: id, schemaComponentKey: 'first', initialFiles: firstFiles }, root)
    const second = resolveUploadRenderConfig({ renderConfigurationId: id, schemaComponentKey: 'second', initialFiles: [] }, root)
    first.labels.action = 'Custom'
    assert.equal(second.labels.action, 'Upload')
    assert.equal(first.initialFiles, firstFiles)
    assert.deepEqual(second.initialFiles, [])
    assert.equal(second.schemaComponentKey, 'second')
    assert.equal(first.maxFiles, 5)
})

test('native transport keeps its entangled state local and rejects presentation definitions', () => {
    const { root, id } = fragment('upload-transport', { acceptedFileTypes: ['application/pdf'], maxFiles: 1 })
    const state = { interceptor: true }
    const first = resolveUploadRenderConfig({ renderConfigurationId: id, state, statePath: 'data.first' }, root, true)
    first.acceptedFileTypes.push('image/png')
    const second = resolveUploadRenderConfig({ renderConfigurationId: id, statePath: 'data.second' }, root, true)
    assert.equal(first.state, state)
    assert.deepEqual(second.acceptedFileTypes, ['application/pdf'])
    assert.throws(() => resolveUploadRenderConfig({ renderConfigurationId: id }, root), /mismatched/)
})

test('each field owns its inert row template and repeated initialization preserves that template', () => {
    const { document, id } = fragment('upload-row', { html: '<!--[if BLOCK]><![endif]--><div class="row"><span x-text="file.name"></span></div><!--[if ENDBLOCK]><![endif]-->' })
    const template = () => ({ tagName: 'TEMPLATE', hasAttribute: name => name === 'x-for', innerHTML: '' })
    const first = template(), second = template()
    const container = node => ({ children: [node], ownerDocument: document, getRootNode: () => document,
        hasAttribute: name => name === 'data-fff-upload-row', getAttribute: () => id })
    prepareUploadRow({ children: [container(first)] })
    prepareUploadRow({ children: [container(second)] })
    assert.equal(first.innerHTML, second.innerHTML)
    first.innerHTML = 'owner-local mounted template'
    prepareUploadRow({ children: [container(first)] })
    assert.equal(first.innerHTML, 'owner-local mounted template')
    assert.match(second.innerHTML, /file.name/)
})

test('inline custom rendering is unchanged and missing or malformed references fail closed', () => {
    const config = { schemaComponentKey: 'custom', initialFiles: [] }
    assert.equal(resolveUploadRenderConfig(config), config)
    prepareUploadRow({ children: [] })
    const { root, id } = fragment('upload-presentation', { maxFiles: 2 })
    assert.throws(() => resolveUploadRenderConfig({ renderConfigurationId: id.replace(/^./, 'z') }, root), /Invalid/)
    assert.throws(() => resolveUploadRenderConfig({ renderConfigurationId: id }, { ...root, ownerDocument: undefined }), /Invalid/)
    const invalid = fragment('upload-row', { html: '<script>bad()</script>' })
    const container = { ...invalid.root, children: [], hasAttribute: () => true, getAttribute: () => invalid.id }
    assert.throws(() => prepareUploadRow({ children: [container] }), /Invalid upload row/)
})

test('internal runtime shares frozen declarations without sharing state or owner-local envelopes', () => {
    const { root, id } = fragment('upload-presentation', { labels: { action: 'Upload' }, fileTypes: ['image/png'] })
    const files = [], state = { one: true }
    const first = resolveUploadRenderConfig({ renderConfigurationId: id, initialFiles: files, state }, root, false, true)
    const second = resolveUploadRenderConfig({ renderConfigurationId: id, initialFiles: [] }, root, false, true)
    assert.equal(first.labels, second.labels)
    assert.equal(Object.isFrozen(first.labels), true)
    assert.throws(() => first.labels.action = 'Changed', TypeError)
    assert.equal(first.initialFiles, files)
    assert.equal(first.state, state)
    first.maxFiles = 3
    assert.equal(second.maxFiles, undefined)
    assert.notEqual(first.initialFiles, second.initialFiles)
})

test('a closed gallery materializes the shared presentation only at its own first intent', async () => {
    const { prepareAvatarGalleryTemplate } = await import('../../resources/js/file-upload/presentation/avatar-gallery.js')
    const { document, id } = fragment('upload-gallery', { html: '<div x-data="avatarGallery"><template x-teleport="body"><dialog></dialog></template></div>' })
    const template = () => ({ innerHTML: '' })
    const container = child => ({ ownerDocument: document, getRootNode: () => document, getAttribute: () => id, querySelector: () => child })
    const first = template(), second = template()
    prepareAvatarGalleryTemplate({ querySelector: () => container(first) })
    assert.match(first.innerHTML, /x-data="avatarGallery"/)
    assert.equal(second.innerHTML, '')
    first.innerHTML = 'owner-local initialized template'
    prepareAvatarGalleryTemplate({ querySelector: () => container(first) })
    assert.equal(first.innerHTML, 'owner-local initialized template')
    prepareAvatarGalleryTemplate({ querySelector: () => container(second) })
    assert.match(second.innerHTML, /x-data="avatarGallery"/)
    const invalid = fragment('upload-gallery', { html: '<script>unexpected()</script>' })
    assert.throws(() => prepareAvatarGalleryTemplate({ querySelector: () => ({ ...invalid.root, getAttribute: () => invalid.id, querySelector: () => ({ innerHTML: '' }) }) }), /Invalid avatar gallery/)
})

test('gallery declarations may be shared immutably while open dialog rows and selections remain independent', async () => {
    const { createAvatarGallery } = await import('../../resources/js/file-upload/presentation/avatar-gallery.js')
    const { createMediaOwner } = await import('../../resources/js/media/lifecycle/owner.js')
    const { root, id } = fragment('upload-presentation', { avatarGallery: { collections: [{ id: 'team', label: 'Team' }], labels: { title: 'Choose' } } })
    const first = resolveUploadRenderConfig({ renderConfigurationId: id, schemaComponentKey: 'first' }, root, false, true)
    const second = resolveUploadRenderConfig({ renderConfigurationId: id, schemaComponentKey: 'second' }, root, false, true)
    assert.equal(first.avatarGallery, second.avatarGallery)
    assert.equal(Object.isFrozen(first.avatarGallery.collections), true)
    assert.throws(() => first.avatarGallery.labels.title = 'Changed', TypeError)
    const parentOwner = createMediaOwner()
    try {
        const options = config => ({ config: config.avatarGallery, parentOwner, request() {}, onClose() {}, onSelect() {} })
        const firstDialog = createAvatarGallery(options(first)), secondDialog = createAvatarGallery(options(second))
        firstDialog.rows[0].items.push({ id: 'first-only' })
        firstDialog.selected = { id: 'first-only' }
        assert.deepEqual(secondDialog.rows[0].items, [])
        assert.equal(secondDialog.selected, null)
        assert.notEqual(firstDialog.rows[0], secondDialog.rows[0])
    } finally { parentOwner.dispose() }
})
