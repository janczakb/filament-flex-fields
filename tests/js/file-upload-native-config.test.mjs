import assert from 'node:assert/strict'
import { test } from 'node:test'
import { bindNativeUploadConfig } from '../../resources/js/file-upload/runtime/native-config.js'

test('compact upload settings consume authorized SSR files once, then refresh asynchronously through their schema owner', async t => {
    const calls = []
    const previous = globalThis.Livewire
    globalThis.Livewire = { fireAction: (...args) => { calls.push(args); return ['refreshed'] } }
    t.after(() => { globalThis.Livewire = previous })
    const wire = { __instance: { id: 'first-form' } }
    const first = bindNativeUploadConfig({ schemaComponentKey: 'first', statePath: 'data.first', initialIndex: {} }, wire)
    const second = bindNativeUploadConfig({ schemaComponentKey: 'second', statePath: 'data.second', initialIndex: { old: { name: 'old.pdf' } } }, wire)
    assert.deepEqual(await first.getUploadedFilesUsing(), {})
    assert.deepEqual(await second.getUploadedFilesUsing(), { old: { name: 'old.pdf' } })
    assert.equal(calls.length, 0)
    assert.deepEqual(await first.getUploadedFilesUsing(), ['refreshed'])
    assert.deepEqual(calls, [[wire.__instance, 'callSchemaComponentMethod', ['first', 'getUploadedFiles'], { async: true }]])
})

test('upload, cancellation and progress keep the field state path and native callback arguments', () => {
    const calls = [], success = [], progress = []
    const failed = () => {}
    const file = new File(['pdf'], 'file.pdf')
    const wire = { upload: (...args) => calls.push(args), cancelUpload: path => calls.push(path) }
    const config = bindNativeUploadConfig({ schemaComponentKey: 'files', statePath: 'data.files' }, wire)
    config.uploadUsing('id', file, key => success.push(key), failed, (...args) => progress.push(args))
    assert.equal(calls[0][0], 'data.files.id')
    assert.equal(calls[0][1], file)
    assert.equal(calls[0][3], failed)
    calls[0][2]()
    calls[0][4]({ detail: { progress: 42 } })
    assert.deepEqual(success, ['id'])
    assert.deepEqual(progress, [[true, 42, 100]])
    config.cancelUploadUsing('id')
    assert.equal(calls[1], 'data.files.id')
})

test('image replacement, removal and ordering remain authorized against each configured field', async () => {
    const calls = []
    const wire = { callSchemaComponentMethod: async (...args) => calls.push(args) }
    const first = bindNativeUploadConfig({ schemaComponentKey: 'first', statePath: 'data.first' }, wire)
    const second = bindNativeUploadConfig({ schemaComponentKey: 'second', statePath: 'data.second' }, wire)
    await first.deleteUploadedFileUsing('a')
    await second.removeUploadedFileUsing('b')
    await first.reorderUploadedFilesUsing(['c', 'a'])
    await second.captureImageEditorFileUsing('old')
    await second.completeImageEditorReplacementUsing('new', 'old', { caption: 'caption' })
    await second.reconcileImageEditorReplacementUsing('new', 'old')
    assert.deepEqual(calls, [
        ['first', 'deleteUploadedFile', { fileKey: 'a' }],
        ['second', 'removeUploadedFile', { fileKey: 'b' }],
        ['first', 'reorderUploadedFiles', { fileKeys: ['c', 'a'] }],
        ['second', 'captureImageEditorFile', { fileKey: 'old' }],
        ['second', 'completeImageEditorReplacement', { fileKey: 'new', replacedKey: 'old', metadata: { caption: 'caption' } }],
        ['second', 'reconcileImageEditorReplacement', { fileKey: 'new', replacedKey: 'old' }],
    ])
})

test('programmatic transports retain custom callback functions and existing configuration', () => {
    const uploadUsing = () => {}
    const config = { uploadUsing, state: { existing: true } }
    assert.equal(bindNativeUploadConfig(config), config)
    const compact = { ...config, schemaComponentKey: 'files', statePath: 'data.files' }
    assert.equal(bindNativeUploadConfig(compact, {}).uploadUsing, uploadUsing)
    assert.equal(bindNativeUploadConfig(compact, {}).state, config.state)
})
