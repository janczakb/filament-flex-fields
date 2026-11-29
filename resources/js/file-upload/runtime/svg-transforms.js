import { imageTransformGeometry } from './image-transforms.js'

const fail = () => Object.assign(Error('The SVG cannot be safely prepared.'), { code: 'image_format' })
const active = signal => { if (signal?.aborted) throw new DOMException('Image preparation cancelled.', 'AbortError') }

/** Keep vector output for explicit SVG crop/resize; no DOM insertion or remote resource loading. */
export async function transformSvgUpload(file, config, { signal, limits = {}, parser = globalThis.DOMParser, serializer = globalThis.XMLSerializer } = {}) {
    active(signal)
    if (file.size > Math.min(limits.maxHeaderBytes ?? 1048576, 4194304) || !parser || !serializer) throw fail()
    const text = await file.text()
    active(signal)
    if (/<!DOCTYPE|<!ENTITY|<\?xml-stylesheet/i.test(text)) throw fail()
    const document = new parser().parseFromString(text, 'image/svg+xml')
    const root = document.documentElement
    if (root?.localName !== 'svg' || root.namespaceURI !== 'http://www.w3.org/2000/svg' || document.querySelector('parsererror')) throw fail()
    const nodes = [root, ...root.querySelectorAll('*')]
    if (nodes.length > 10000) throw fail()
    for (const node of nodes) {
        if (['script', 'foreignobject', 'iframe', 'object', 'embed'].includes(node.localName.toLowerCase())) throw fail()
        for (const attribute of node.attributes) {
            if (/^on/i.test(attribute.localName)) throw fail()
            if (attribute.localName === 'href' && !attribute.value.trim().startsWith('#')) throw fail()
        }
        const css = node.localName === 'style' ? node.textContent : node.getAttribute('style') ?? ''
        if (/@import|url\(\s*['"]?(?!#)/i.test(css)) throw fail()
        for (const name of ['fill', 'stroke', 'filter', 'mask', 'clip-path', 'marker-start', 'marker-end', 'marker-mid']) {
            const value = node.getAttribute(name) ?? ''
            if (/url\(\s*['"]?(?!#)/i.test(value)) throw fail()
        }
    }
    const viewBox = (root.getAttribute('viewBox') ?? '').trim().split(/[\s,]+/).map(Number)
    const number = name => {
        const value = root.getAttribute(name)
        return value && /^\d+(?:\.\d+)?(?:px)?$/.test(value.trim()) ? Number.parseFloat(value) : null
    }
    const width = number('width') ?? (viewBox.length === 4 ? viewBox[2] : null)
    const height = number('height') ?? (viewBox.length === 4 ? viewBox[3] : null)
    const geometry = imageTransformGeometry(width, height, config, limits)
    const outer = document.createElementNS(root.namespaceURI, 'svg')
    outer.setAttribute('width', String(geometry.width)); outer.setAttribute('height', String(geometry.height))
    outer.setAttribute('viewBox', `0 0 ${geometry.width} ${geometry.height}`)
    outer.setAttribute('overflow', 'hidden')
    const x = geometry.width / geometry.sw, y = geometry.height / geometry.sh
    if (!root.hasAttribute('viewBox')) root.setAttribute('viewBox', `0 0 ${width} ${height}`)
    root.setAttribute('x', String(-geometry.sx * x)); root.setAttribute('y', String(-geometry.sy * y))
    root.setAttribute('width', String(width * x)); root.setAttribute('height', String(height * y))
    // The geometry has already selected output scaling; force must also stretch vector axes.
    if (config.automaticallyResizeImagesMode === 'force') root.setAttribute('preserveAspectRatio', 'none')
    document.replaceChild(outer, root); outer.append(root)
    const output = new serializer().serializeToString(document)
    active(signal)
    if (new Blob([output]).size > Math.min(limits.maxOutputBytes ?? 67108864, limits.maxSourceBytes ?? 268435456)) throw fail()
    return new File([output], file.name ?? 'image.svg', { type: 'image/svg+xml', lastModified: file.lastModified ?? Date.now() })
}
