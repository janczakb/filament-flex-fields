const DEFAULT_LIMITS = Object.freeze({ maxSourceBytes: 268435456, maxSourcePixels: 64000000, maxOutputPixels: 16000000, maxDimension: 32768, maxHeaderBytes: 1048576, maxOutputBytes: 67108864 })
const failure = (code, message) => Object.assign(new Error(message), { code })
const active = signal => { if (signal?.aborted) throw new DOMException('Image preparation cancelled.', 'AbortError') }
const text = (bytes, start, count) => String.fromCharCode(...bytes.subarray(start, start + count))

function limitsFor(input = {}) {
    const limits = { ...DEFAULT_LIMITS, ...input }
    for (const value of Object.values(limits)) if (!Number.isSafeInteger(value) || value < 1) throw failure('image_limits', 'Invalid image preparation limits.')
    if (limits.maxHeaderBytes > 4194304 || limits.maxSourcePixels > 268435456 || limits.maxOutputPixels > 268435456 || limits.maxDimension > 65535) throw failure('image_limits', 'Image preparation limits exceed the supported budget.')
    return limits
}

function dimension(value) {
    if (value === null || value === undefined || value === '') return null
    const number = typeof value === 'string' && /^\d+$/.test(value) ? Number(value) : value
    if (!Number.isSafeInteger(number) || number < 1) throw failure('image_configuration', 'Image resize dimensions must be positive integers.')
    return number
}

function ratio(value) {
    if (value === null || value === undefined || value === '') return null
    let number = value
    if (typeof value === 'string') {
        const parts = value.split(':')
        if (parts.length > 2 || parts.some(part => !/^\d+(?:\.\d+)?$/.test(part.trim()))) throw failure('image_configuration', 'Invalid image crop ratio.')
        number = parts.length === 2 ? Number(parts[0]) / Number(parts[1]) : Number(parts[0])
    }
    if (typeof number !== 'number' || !Number.isFinite(number) || number < 0.0001 || number > 10000) throw failure('image_configuration', 'Invalid image crop ratio.')
    return number
}

export function hasAutomaticImageTransforms(config = {}) {
    return config.shouldTransformImage !== false && Boolean(config.automaticallyCropImagesAspectRatio || config.automaticallyResizeImagesWidth || config.automaticallyResizeImagesHeight)
}

/** Center crop followed by aspect-preserving cover/contain, or explicit force resize. */
export function imageTransformGeometry(width, height, config = {}, inputLimits = {}) {
    const limits = limitsFor(inputLimits)
    checkDimensions(width, height, limits.maxSourcePixels, limits.maxDimension)
    const cropRatio = ratio(config.automaticallyCropImagesAspectRatio)
    let sw = width, sh = height
    if (cropRatio !== null) {
        if (sw / sh > cropRatio) sw = sh * cropRatio
        else sh = sw / cropRatio
    }
    const targetWidth = dimension(config.automaticallyResizeImagesWidth)
    const targetHeight = dimension(config.automaticallyResizeImagesHeight)
    const mode = config.automaticallyResizeImagesMode ?? 'cover'
    if (!['cover', 'contain', 'force'].includes(mode)) throw failure('image_configuration', 'Unsupported image resize mode.')
    let outputWidth = sw, outputHeight = sh
    if (targetWidth !== null || targetHeight !== null) {
        // Native public resize semantics duplicate a missing dimension before cover/contain.
        // https://github.com/pqina/filepond-plugin-image-resize/blob/master/src/js/index.js
        const tw = targetWidth ?? targetHeight, th = targetHeight ?? targetWidth
        if (tw > limits.maxDimension || th > limits.maxDimension) throw failure('image_dimensions', 'Requested image dimensions exceed their limits.')
        if (mode === 'force') {
            outputWidth = config.shouldAutomaticallyUpscaleImagesWhenResizing === false ? Math.min(tw, sw) : tw
            outputHeight = config.shouldAutomaticallyUpscaleImagesWhenResizing === false ? Math.min(th, sh) : th
        } else {
            let scale = mode === 'cover' ? Math.max(tw / sw, th / sh) : Math.min(tw / sw, th / sh)
            if (config.shouldAutomaticallyUpscaleImagesWhenResizing === false) scale = Math.min(1, scale)
            outputWidth = sw * scale; outputHeight = sh * scale
        }
    }
    outputWidth = Math.max(1, Math.round(outputWidth)); outputHeight = Math.max(1, Math.round(outputHeight))
    checkDimensions(outputWidth, outputHeight, limits.maxOutputPixels, limits.maxDimension)
    return Object.freeze({ sx: (width - sw) / 2, sy: (height - sh) / 2, sw, sh, width: outputWidth, height: outputHeight })
}

function checkDimensions(width, height, pixels, maxDimension) {
    if (!Number.isSafeInteger(width) || !Number.isSafeInteger(height) || width < 1 || height < 1 || width > maxDimension || height > maxDimension || width * height > pixels) throw failure('image_dimensions', 'Image dimensions exceed their preparation limits.')
}

function exifOrientation(bytes, start, end) {
    if (end - start < 14 || text(bytes, start, 6) !== 'Exif\0\0') return null
    const tiff = start + 6, view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength)
    const order = text(bytes, tiff, 2), little = order === 'II'
    if ((!little && order !== 'MM') || view.getUint16(tiff + 2, little) !== 42) return null
    const directory = tiff + view.getUint32(tiff + 4, little)
    if (directory < tiff || directory + 2 > end) throw failure('image_header', 'Invalid EXIF directory.')
    const count = view.getUint16(directory, little)
    if (count > 256 || directory + 2 + count * 12 > end) throw failure('image_header', 'EXIF directory exceeds its inspection budget.')
    for (let index = 0; index < count; index++) {
        const item = directory + 2 + index * 12
        if (view.getUint16(item, little) === 0x112 && view.getUint16(item + 2, little) === 3 && view.getUint32(item + 4, little) === 1) {
            const value = view.getUint16(item + 8, little)
            if (value >= 1 && value <= 8) return { value, offset: item + 8, little }
        }
    }
    return null
}

async function probe(file, limits, signal) {
    active(signal)
    if (!(file instanceof Blob) || file.size < 1 || file.size > limits.maxSourceBytes) throw failure('image_size', 'Image source exceeds its preparation byte limit.')
    const bytes = new Uint8Array(await file.slice(0, Math.min(file.size, limits.maxHeaderBytes)).arrayBuffer())
    active(signal)
    const view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength)
    const invalid = () => failure('image_header', 'The image header is invalid or exceeds its inspection budget.')
    if (bytes.length >= 4 && bytes[0] === 0xff && bytes[1] === 0xd8) {
        let offset = 2, width = null, height = null, orientation = null
        const metadata = [], orientations = []
        for (let segments = 0; segments < 4096 && offset + 2 <= bytes.length; segments++) {
            if (bytes[offset] !== 0xff) throw invalid()
            while (offset < bytes.length && bytes[offset] === 0xff) offset++
            const marker = bytes[offset++]
            if (marker === 0xda || marker === 0xd9) break
            if (marker === 0x01 || (marker >= 0xd0 && marker <= 0xd7)) continue
            if (offset + 2 > bytes.length) throw invalid()
            const length = view.getUint16(offset), start = offset - 2, end = offset + length
            if (length < 2 || end > bytes.length) throw invalid()
            if ([0xc0, 0xc1, 0xc2, 0xc3, 0xc5, 0xc6, 0xc7, 0xc9, 0xca, 0xcb, 0xcd, 0xce, 0xcf].includes(marker)) {
                if (length < 8) throw invalid()
                height = view.getUint16(offset + 3); width = view.getUint16(offset + 5)
            }
            if ([0xe1, 0xe2, 0xed, 0xfe].includes(marker)) {
                metadata.push({ start, end })
                if (marker === 0xe1) {
                    const item = exifOrientation(bytes, offset + 2, end)
                    if (item) { orientations.push(item); orientation ??= item }
                }
            }
            offset = end
        }
        if (width === null || height === null) throw invalid()
        return { width, height, mime: 'image/jpeg', bytes, metadata, orientation, orientations, animated: false }
    }
    if (bytes.length >= 33 && text(bytes, 0, 8) === '\x89PNG\r\n\x1a\n' && text(bytes, 12, 4) === 'IHDR') {
        let animated = false, offset = 8, reachedData = false
        for (let chunks = 0; chunks < 4096 && offset + 12 <= bytes.length; chunks++) {
            const size = view.getUint32(offset), type = text(bytes, offset + 4, 4)
            if (type === 'acTL') animated = true
            if (type === 'IDAT' || type === 'IEND') { reachedData = true; break }
            const next = offset + size + 12
            if (!Number.isSafeInteger(next) || next > file.size || next <= offset) throw invalid()
            offset = next
        }
        if (!reachedData) throw invalid()
        return { width: view.getUint32(16), height: view.getUint32(20), mime: 'image/png', animated }
    }
    if (bytes.length >= 25 && text(bytes, 0, 4) === 'RIFF' && text(bytes, 8, 4) === 'WEBP') {
        const chunk = text(bytes, 12, 4)
        if (chunk === 'VP8X' && bytes.length >= 30) return { width: 1 + bytes[24] + bytes[25] * 256 + bytes[26] * 65536, height: 1 + bytes[27] + bytes[28] * 256 + bytes[29] * 65536, mime: 'image/webp', animated: Boolean(bytes[20] & 2) }
        if (chunk === 'VP8 ' && bytes.length >= 30 && text(bytes, 23, 3) === '\x9d\x01\x2a') return { width: view.getUint16(26, true) & 0x3fff, height: view.getUint16(28, true) & 0x3fff, mime: 'image/webp', animated: false }
        if (chunk === 'VP8L' && bytes[20] === 0x2f) {
            const bits = view.getUint32(21, true)
            return { width: (bits & 0x3fff) + 1, height: ((bits >>> 14) & 0x3fff) + 1, mime: 'image/webp', animated: false }
        }
        throw invalid()
    }
    if (bytes.length >= 10 && ['GIF87a', 'GIF89a'].includes(text(bytes, 0, 6))) return { width: view.getUint16(6, true), height: view.getUint16(8, true), mime: 'image/gif', animated: true }
    if (bytes.length >= 16 && text(bytes, 4, 4) === 'ftyp') {
        const brandsEnd = Math.min(view.getUint32(0), bytes.length)
        const brands = []
        for (let at = 8; at + 4 <= brandsEnd; at += 4) if (at !== 12) brands.push(text(bytes, at, 4))
        if (brands.includes('avif') || brands.includes('avis')) {
            let dimensions = null, quarterRotation = 0, boxes = 0
            const walk = (start, end, depth = 0) => {
                if (depth > 8) throw invalid()
                for (let at = start; at + 8 <= end;) {
                    if (++boxes > 4096) throw invalid()
                    let size = view.getUint32(at), head = 8
                    const kind = text(bytes, at + 4, 4)
                    if (size === 1) {
                        if (at + 16 > end || view.getUint32(at + 8) !== 0) throw invalid()
                        size = view.getUint32(at + 12); head = 16
                    }
                    if (size === 0) size = end - at
                    if (size < head || !Number.isSafeInteger(at + size)) throw invalid()
                    const stop = at + size
                    // Pixel data can exceed the bounded header. It need not be read.
                    if (stop > end) { if (kind === 'mdat') break; throw invalid() }
                    const body = at + head
                    if (kind === 'ispe' && stop - body >= 12 && dimensions === null) dimensions = { width: view.getUint32(body + 4), height: view.getUint32(body + 8) }
                    else if (kind === 'irot' && stop - body >= 1) quarterRotation = bytes[body] & 3
                    else if (['meta', 'iprp', 'ipco'].includes(kind)) walk(body + (kind === 'meta' ? 4 : 0), stop, depth + 1)
                    at = stop
                }
            }
            walk(0, bytes.length)
            if (!dimensions) throw invalid()
            if (quarterRotation % 2) [dimensions.width, dimensions.height] = [dimensions.height, dimensions.width]
            return { ...dimensions, mime: 'image/avif', animated: brands.includes('avis') }
        }
    }
    throw failure('image_format', 'Automatic raster transforms require a supported image header.')
}

function orientedDimensions(header, orient = true) {
    return orient && header.orientation?.value >= 5 ? { width: header.height, height: header.width } : { width: header.width, height: header.height }
}

function sourceForDecode(file, header) {
    if (!header.orientation || header.orientation.value === 1) return file
    const bytes = header.bytes.slice()
    for (const item of header.orientations) new DataView(bytes.buffer).setUint16(item.offset, 1, item.little)
    // Patch only a bounded header; the remaining original bytes stay Blob-backed.
    return new Blob([bytes, file.slice(bytes.length)], { type: header.mime })
}

async function decoded(file, header, { signal, decode = globalThis.createImageBitmap } = {}) {
    if (typeof decode !== 'function') throw failure('image_decode_unavailable', 'This browser does not provide the required image decoder.')
    let image = null
    const pending = Promise.resolve().then(() => decode(sourceForDecode(file, header), { imageOrientation: 'from-image' }))
    image = await pending
    try {
        active(signal)
        if (image?.width !== header.width || image?.height !== header.height) throw failure('image_orientation', 'The browser decoder did not honor the expected image orientation.')
        return image
    } catch (error) { image?.close?.(); throw error }
}

/** Used by the aspect-ratio editor gate. Decoded resources are always closed. */
export async function inspectUploadImageDimensions(file, { signal, maxPixels, limits: supplied = {}, decode } = {}) {
    const limits = limitsFor({ ...supplied, ...(maxPixels === undefined ? {} : { maxSourcePixels: maxPixels }) })
    const header = await probe(file, limits, signal)
    checkDimensions(header.width, header.height, limits.maxSourcePixels, limits.maxDimension)
    const image = await decoded(file, header, { signal, decode })
    try { return Object.freeze(orientedDimensions(header)) } finally { image.close?.() }
}

/** Raw JPEG axes -> oriented crop -> output; no full-size intermediate canvas. */
export function imageOrientationTransform(orientation, width, height, geometry) {
    const matrices = {
        1: [1, 0, 0, 1, 0, 0], 2: [-1, 0, 0, 1, width, 0],
        3: [-1, 0, 0, -1, width, height], 4: [1, 0, 0, -1, 0, height],
        5: [0, 1, 1, 0, 0, 0], 6: [0, 1, -1, 0, height, 0],
        7: [0, -1, -1, 0, height, width], 8: [0, -1, 1, 0, 0, width],
    }
    const matrix = matrices[orientation]
    if (!matrix) throw failure('image_orientation', 'Invalid image orientation.')
    const [a, b, c, d, e, f] = matrix, x = geometry.width / geometry.sw, y = geometry.height / geometry.sh
    return [a * x, b * y, c * x, d * y, (e - geometry.sx) * x, (f - geometry.sy) * y]
}

function canvasFor(width, height) {
    if (typeof OffscreenCanvas === 'function') return new OffscreenCanvas(width, height)
    if (!globalThis.document?.createElement) throw failure('image_canvas_unavailable', 'This browser does not provide an image canvas.')
    const canvas = document.createElement('canvas'); canvas.width = width; canvas.height = height
    return canvas
}

function encodeCanvas(canvas, mime, quality) {
    if (typeof canvas.convertToBlob === 'function') return canvas.convertToBlob({ type: mime, ...(quality === undefined ? {} : { quality }) })
    return new Promise((resolve, reject) => canvas.toBlob(blob => blob ? resolve(blob) : reject(failure('image_encode', 'The browser could not encode the prepared image.')), mime, quality))
}

function preservedJpeg(blob, header) {
    if (!header.metadata?.length) return blob
    const segments = header.metadata.map(({ start, end }) => {
        const segment = header.bytes.slice(start, end)
        for (const orientation of header.orientations) {
            if (orientation.offset >= start && orientation.offset + 2 <= end) new DataView(segment.buffer).setUint16(orientation.offset - start, 1, orientation.little)
        }
        return segment
    })
    return new Blob([new Uint8Array([0xff, 0xd8]), ...segments, blob.slice(2)], { type: 'image/jpeg' })
}

/** Optional and inert: callers lazy-import this module only for actual crop/resize or an explicit aspect gate. */
export async function transformUploadImage(file, config = {}, {
    signal, limits: supplied, decode, createCanvas = canvasFor, encode = encodeCanvas,
    outputMimeType, quality, animatedPolicy = 'preserve', metadataPolicy = 'preserve-jpeg',
} = {}) {
    active(signal)
    if (!hasAutomaticImageTransforms(config) || !file?.type?.startsWith('image/')) return file
    const limits = limitsFor(supplied)
    if (file.type === 'image/svg+xml') {
        const { transformSvgUpload } = await import('./svg-transforms.js')
        return transformSvgUpload(file, config, { signal, limits })
    }
    if (!['preserve', 'reject'].includes(animatedPolicy) || !['preserve-jpeg', 'strip'].includes(metadataPolicy)
        || (quality !== undefined && (typeof quality !== 'number' || !Number.isFinite(quality) || quality < 0 || quality > 1))) throw failure('image_configuration', 'Invalid image transformation policy.')
    const header = await probe(file, limits, signal)
    if (file.type !== header.mime) throw failure('image_format', 'The file type does not match its image header.')
    checkDimensions(header.width, header.height, limits.maxSourcePixels, limits.maxDimension)
    if (header.animated) {
        if (animatedPolicy === 'reject') throw failure('image_animated', 'Animated or potentially animated images require an animation-aware transform adapter.')
        return file
    }
    const size = orientedDimensions(header, config.shouldOrientImageFromExif !== false)
    const geometry = imageTransformGeometry(size.width, size.height, config, limits)
    const mime = outputMimeType ?? (header.mime === 'image/avif' ? 'image/png' : header.mime)
    if (!['image/jpeg', 'image/png', 'image/webp'].includes(mime)) throw failure('image_configuration', 'Unsupported image output type.')
    if (geometry.sx === 0 && geometry.sy === 0 && geometry.sw === size.width && geometry.sh === size.height
        && geometry.width === size.width && geometry.height === size.height && mime === header.mime
        && quality === undefined && metadataPolicy !== 'strip'
        && (config.shouldOrientImageFromExif === false || !header.orientation || header.orientation.value === 1)) return file
    let image = null, canvas = null
    try {
        image = await decoded(file, header, { signal, decode })
        active(signal)
        canvas = createCanvas(geometry.width, geometry.height)
        if (!canvas || canvas.width !== geometry.width || canvas.height !== geometry.height) throw failure('image_canvas', 'Unable to allocate the requested image canvas.')
        const context = canvas.getContext('2d')
        if (!context) throw failure('image_canvas', 'Unable to allocate the image drawing context.')
        context.imageSmoothingEnabled = true; context.imageSmoothingQuality = 'high'
        const orientation = config.shouldOrientImageFromExif === false ? 1 : (header.orientation?.value ?? 1)
        if (orientation === 1) context.drawImage(image, geometry.sx, geometry.sy, geometry.sw, geometry.sh, 0, 0, geometry.width, geometry.height)
        else {
            if (typeof context.setTransform !== 'function') throw failure('image_canvas', 'The image canvas cannot apply orientation.')
            context.setTransform(...imageOrientationTransform(orientation, header.width, header.height, geometry))
            context.drawImage(image, 0, 0)
        }
        active(signal)
        let blob = await encode(canvas, mime, quality)
        active(signal)
        if (!(blob instanceof Blob) || blob.size < 1 || blob.size > limits.maxOutputBytes || blob.type !== mime) throw failure('image_encode', 'The browser returned an invalid prepared image.')
        if (mime === 'image/jpeg' && metadataPolicy === 'preserve-jpeg' && header.mime === 'image/jpeg') blob = preservedJpeg(blob, header)
        if (blob.size > limits.maxOutputBytes) throw failure('image_encode', 'Prepared image metadata exceeds the output byte limit.')
        const actual = await probe(blob, { ...limits, maxSourceBytes: limits.maxOutputBytes }, signal)
        if (actual.mime !== mime || actual.width !== geometry.width || actual.height !== geometry.height || (actual.orientation && actual.orientation.value !== 1)) throw failure('image_encode', 'Prepared image dimensions or orientation are invalid.')
        const extension = { 'image/jpeg': 'jpg', 'image/png': 'png', 'image/webp': 'webp' }[mime]
        const originalName = typeof file.name === 'string' && file.name ? file.name : 'upload.' + extension
        const name = file.type === mime ? originalName : originalName.replace(/\.[^.]*$/, '') + '.' + extension
        return new File([blob], name, { type: mime, lastModified: file.lastModified ?? Date.now() })
    } finally {
        image?.close?.()
        if (canvas) { canvas.width = 0; canvas.height = 0 }
    }
}
