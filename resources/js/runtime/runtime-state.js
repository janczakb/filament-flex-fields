const RUNTIME_KEY = Symbol.for('janczakb.filament-flex-fields.runtime.abi-1')

const templateOwners = new WeakMap()

/** Template contents use an inert owner shared by templates from the same document. */
export function metadataDocument(node) {
    const owner = node?.nodeType === 9 ? node : node?.ownerDocument
    const host = globalThis.document
    if (owner && owner.defaultView === null && host?.defaultView) {
        if (!templateOwners.has(host)) {
            templateOwners.set(host, host.createElement('template').content.ownerDocument)
        }
        if (owner === templateOwners.get(host)) return host
    }
    return owner ?? host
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
