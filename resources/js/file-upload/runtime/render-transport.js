import { materializeControlMetadata, resolveControlMetadata } from '../../runtime/alpine/control-configurations.js'

const prepared = new WeakSet()

/** Definitions contain immutable options only; native callbacks/state remain owner-local. */
export function resolveUploadRenderConfig(config, root, native = false, immutable = false) {
    if (!config?.renderConfigurationId) return config
    const { renderConfigurationId, ...local } = config
    const read = immutable ? resolveControlMetadata : materializeControlMetadata
    return { ...read(renderConfigurationId, native ? 'upload-transport' : 'upload-presentation', root), ...local }
}

/** Fill this field's inert row template before Alpine walks its x-for descendants. */
export function prepareUploadRow(root) {
    for (const container of root?.children ?? []) {
        if (!container.hasAttribute?.('data-fff-upload-row')) continue
        const id = container.getAttribute('data-fff-control-configuration-id')
        if (!id) continue
        const options = resolveControlMetadata(id, 'upload-row', container)
        if (typeof options.html !== 'string' || options.html.length > 60000
            || !options.html.replace(/<!--\[if (?:END)?BLOCK\]><!\[endif\]-->/g, '').trimStart().startsWith('<div')) {
            throw Error('Invalid upload row presentation.')
        }
        const template = [...container.children].find(child => child.tagName === 'TEMPLATE' && child.hasAttribute('x-for'))
        if (!template) throw Error('Upload row has no independent owner template.')
        if (prepared.has(template)) continue
        template.innerHTML = options.html
        prepared.add(template)
    }
}
