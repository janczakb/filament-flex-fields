const RUNTIME_KEY = Symbol.for('janczakb.filament-flex-fields.runtime.abi-1')

/** Native template contents have an inert about:blank owner document until
 * Livewire/Alpine adopts them. Browsing documents keep their own metadata scope.
 */
export function metadataDocument(node) {
    const owner = node?.nodeType === 9 ? node : node?.ownerDocument
    if (owner && owner.defaultView === null && owner.URL === 'about:blank'
        && owner.baseURI === 'about:blank' && globalThis.document?.defaultView) {
        return globalThis.document
    }
    return owner ?? globalThis.document
}

/** Compatibility bridge while legacy IIFE entrypoints migrate to one ESM graph. */
export function getRuntimeState() {
    globalThis[RUNTIME_KEY] ??= {
        preparedModules: new Set(),
        imports: new Map(),
        factories: new Map(),
        registeredNames: new Set(),
        alpine: null,
        alpineListenerPending: false,
        gate: null,
        fallbackStore: null,
    }

    // Existing bundles may have initialized the transitional ABI before this entry.
    globalThis[RUNTIME_KEY].preparedModules ??= new Set()
    return globalThis[RUNTIME_KEY]
}
