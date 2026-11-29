import test from 'node:test'
import assert from 'node:assert/strict'
import { resolveCanvasRelease, loadCanvas } from '../../resources/js/media/canvas/load-sdk.js'
import { fileMenuActions } from '../../resources/js/file-upload/presentation/file-menu.js'

test('latest resolves to one concrete release and preserves custom asset roots', async () => {
    let calls = 0
    const base = await resolveCanvasRelease('https://cdn.jsdelivr.net/npm/@useflex/canvas@latest/dist/browser/', async (url, options) => {
        calls++; assert.ok(url.endsWith('specifier=latest')); assert.equal(options.credentials, 'omit')
        return { ok: true, json: async () => ({ version: '0.2.3' }) }
    })
    assert.equal(base, 'https://cdn.jsdelivr.net/npm/@useflex/canvas@0.2.3/dist/browser/')
    assert.equal(await resolveCanvasRelease('https://example.com/canvas/browser', () => { throw Error('Unexpected request') }), 'https://example.com/canvas/browser/')
    assert.equal(calls, 1)
})

test('metadata failures and invalid versions never fall back to a mismatched release', async () => {
    for (const response of [{ ok: false }, { ok: true, json: async () => ({ version: '../other' }) }]) {
        await assert.rejects(resolveCanvasRelease('https://cdn.jsdelivr.net/npm/@useflex/canvas@latest/dist/browser/', async () => response))
    }
})

test('aborted owners cannot start imports', () => {
    const owner = new AbortController(); owner.abort()
    assert.throws(() => loadCanvas('https://example.com/canvas/', owner.signal), { name: 'AbortError' })
})

test('PDF annotations are available without an image thumbnail and remain disabled for unsupported files', () => {
    const config = { hasImageAnnotations: true, isDeletable: false }
    const context = { canEditImage: false, queuePaused: false }
    assert.deepEqual(fileMenuActions({ complete: true, type: 'application/pdf' }, config, context), ['annotate'])
    assert.deepEqual(fileMenuActions({ complete: true, type: 'text/plain' }, config, context), [])
    assert.deepEqual(fileMenuActions({ complete: true, type: 'application/pdf' }, { ...config, isDisabled: true }, context), [])
})
