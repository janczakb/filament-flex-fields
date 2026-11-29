import assert from 'node:assert/strict'
import { test } from 'node:test'
import { hasAutomaticImageTransforms, imageTransformGeometry, imageOrientationTransform, inspectUploadImageDimensions, transformUploadImage } from '../../resources/js/file-upload/runtime/image-transforms.js'

const config = { automaticallyResizeImagesWidth: 200, automaticallyResizeImagesHeight: 200, automaticallyResizeImagesMode: 'contain' }
function png(width = 800, height = 400, animated = false) {
    const bytes = new Uint8Array(animated ? 65 : 45), view = new DataView(bytes.buffer)
    bytes.set([137, 80, 78, 71, 13, 10, 26, 10]); view.setUint32(8, 13); bytes.set(Buffer.from('IHDR'), 12)
    view.setUint32(16, width); view.setUint32(20, height)
    if (animated) { view.setUint32(33, 8); bytes.set(Buffer.from('acTL'), 37); bytes.set(Buffer.from('IDAT'), 57) }
    else bytes.set(Buffer.from('IDAT'), 37)
    return new File([bytes], 'photo.png', { type: 'image/png', lastModified: 123 })
}
function jpeg(width = 800, height = 400, orientation = 1, metadata = true) {
    const segments = [Buffer.from([0xff, 0xd8])]
    if (metadata) {
        const exif = Buffer.alloc(36)
        exif.set([0xff, 0xe1, 0, 34]); exif.write('Exif\0\0', 4, 'binary'); exif.write('II', 10)
        exif.writeUInt16LE(42, 12); exif.writeUInt32LE(8, 14); exif.writeUInt16LE(1, 18)
        exif.writeUInt16LE(0x112, 20); exif.writeUInt16LE(3, 22); exif.writeUInt32LE(1, 24); exif.writeUInt16LE(orientation, 28)
        segments.push(exif)
        const icc = Buffer.from('ICC_PROFILE\0example-color-profile', 'binary')
        const xmp = Buffer.from('http://ns.adobe.com/xap/1.0/\0example-xmp', 'binary')
        const iptc = Buffer.from('Photoshop 3.0\0example-iptc', 'binary')
        for (const [marker, payload] of [[0xe2, icc], [0xe1, xmp], [0xed, iptc]]) {
            const head = Buffer.from([0xff, marker, 0, 0]); head.writeUInt16BE(payload.length + 2, 2); segments.push(head, payload)
        }
    }
    const sof = Buffer.from([0xff, 0xc0, 0, 17, 8, 0, 0, 0, 0, 3, 1, 17, 0, 2, 17, 0, 3, 17, 0])
    sof.writeUInt16BE(height, 5); sof.writeUInt16BE(width, 7)
    segments.push(sof, Buffer.from([0xff, 0xda]))
    return new File(segments, 'photo.jpg', { type: 'image/jpeg', lastModified: 123 })
}
function webp(width = 800, height = 400, animated = false) {
    const bytes = Buffer.alloc(30)
    bytes.write('RIFF', 0); bytes.writeUInt32LE(22, 4); bytes.write('WEBPVP8X', 8); bytes.writeUInt32LE(10, 16); bytes[20] = animated ? 2 : 0
    bytes.writeUIntLE(width - 1, 24, 3); bytes.writeUIntLE(height - 1, 27, 3)
    return new File([bytes], 'photo.webp', { type: 'image/webp' })
}
function fixture(file = png(), options = {}) {
    let closes = 0, canvas = null, decodes = 0, draw = null, input = null, matrix = null
    const api = {
        decode: async source => { decodes++; input = source; return { width: options.width ?? 800, height: options.height ?? 400, close() { closes++ } } },
        createCanvas(width, height) {
            const context = { drawImage(...args) { draw = args }, setTransform(...args) { matrix = args } }
            canvas = { width, height, getContext: () => context }
            return canvas
        },
        encode: async (target, mime) => mime === 'image/jpeg' ? jpeg(target.width, target.height, 1, false) : mime === 'image/webp' ? webp(target.width, target.height) : png(target.width, target.height),
        ...options.api,
    }
    return { file, api, metrics: () => ({ closes, canvas, decodes, draw, input, matrix }) }
}

test('no active crop/resize preserves the exact original Blob and never allocates a decoder or canvas', async () => {
    const f = fixture()
    assert.equal(hasAutomaticImageTransforms({ shouldOrientImageFromExif: true }), false)
    assert.equal(hasAutomaticImageTransforms(config), true)
    assert.equal(await transformUploadImage(f.file, {}, f.api), f.file)
    assert.equal(await transformUploadImage(f.file, { ...config, shouldTransformImage: false }, f.api), f.file)
    assert.equal(f.metrics().decodes, 0)
})

test('crop is centered and cover/contain/force follow documented distinct resize semantics', () => {
    assert.deepEqual(imageTransformGeometry(800, 400, { automaticallyCropImagesAspectRatio: '1:1' }), { sx: 200, sy: 0, sw: 400, sh: 400, width: 400, height: 400 })
    assert.deepEqual(imageTransformGeometry(800, 400, { ...config, automaticallyResizeImagesMode: 'cover' }), { sx: 0, sy: 0, sw: 800, sh: 400, width: 400, height: 200 })
    assert.equal(imageTransformGeometry(800, 400, config).width, 200)
    assert.equal(imageTransformGeometry(800, 400, config).height, 100)
    assert.equal(imageTransformGeometry(800, 400, { ...config, automaticallyResizeImagesMode: 'force' }).height, 200)
    assert.equal(imageTransformGeometry(800, 400, { automaticallyResizeImagesWidth: 200 }).width, 400)
    assert.equal(imageTransformGeometry(800, 400, { automaticallyResizeImagesHeight: 200 }).height, 200)
})

test('crop and resize compose while no-upscale applies to every resize mode', () => {
    const crop = imageTransformGeometry(800, 400, { ...config, automaticallyCropImagesAspectRatio: '16:9' })
    assert.equal(crop.width, 200); assert.equal(crop.height, 113)
    for (const mode of ['cover', 'contain', 'force']) {
        const result = imageTransformGeometry(80, 40, { ...config, automaticallyResizeImagesMode: mode, shouldAutomaticallyUpscaleImagesWhenResizing: false })
        assert.equal(result.width, 80); assert.equal(result.height, 40)
    }
    assert.throws(() => imageTransformGeometry(800, 400, { ...config, automaticallyCropImagesAspectRatio: '1:0' }), { code: 'image_configuration' })
    assert.throws(() => imageTransformGeometry(800, 400, { ...config, automaticallyResizeImagesMode: 'bad' }), { code: 'image_configuration' })
    assert.throws(() => imageTransformGeometry(800, 400, { automaticallyResizeImagesWidth: -1 }), { code: 'image_configuration' })
})

test('transforms actual canvas geometry and releases its bitmap and backing canvas', async () => {
    const f = fixture()
    const output = await transformUploadImage(f.file, config, f.api)
    assert.equal(output.type, 'image/png'); assert.equal(output.name, 'photo.png'); assert.equal(output.lastModified, 123)
    assert.deepEqual(f.metrics().draw.slice(1), [0, 0, 800, 400, 0, 0, 200, 100])
    assert.equal(f.metrics().closes, 1); assert.equal(f.metrics().canvas.width, 0); assert.equal(f.metrics().canvas.height, 0)
})

test('rejects oversized source headers before image decode and output budgets before canvas allocation', async () => {
    const f = fixture(png(40000, 40000))
    await assert.rejects(transformUploadImage(f.file, config, f.api), { code: 'image_dimensions' })
    assert.equal(f.metrics().decodes, 0)
    const out = fixture()
    await assert.rejects(transformUploadImage(out.file, { automaticallyResizeImagesWidth: 32768, automaticallyResizeImagesHeight: 32768, automaticallyResizeImagesMode: 'force' }, out.api), { code: 'image_dimensions' })
    assert.equal(out.metrics().canvas, null)
})

test('keeps GIF/APNG/animated WebP unchanged rather than flattening them to a frame', async () => {
    const gif = new File([Buffer.from('GIF89a\x20\0\x10\0', 'binary')], 'animated.gif', { type: 'image/gif' })
    for (const file of [gif, png(800, 400, true), webp(800, 400, true)]) {
        const f = fixture(file)
        assert.equal(await transformUploadImage(file, config, f.api), file)
        assert.equal(f.metrics().decodes, 0)
        await assert.rejects(transformUploadImage(file, config, { ...f.api, animatedPolicy: 'reject' }), { code: 'image_animated' })
    }
})

test('bakes EXIF orientation exactly once and preserves bounded JPEG EXIF, XMP, ICC and IPTC segments', async () => {
    const f = fixture(jpeg(800, 400, 6))
    const output = await transformUploadImage(f.file, config, f.api)
    const bytes = Buffer.from(await output.arrayBuffer())
    assert.ok(bytes.includes(Buffer.from('example-color-profile'))); assert.ok(bytes.includes(Buffer.from('example-xmp'))); assert.ok(bytes.includes(Buffer.from('example-iptc')))
    assert.equal(bytes.readUInt16LE(30), 1)
    const dimensions = await inspectUploadImageDimensions(output, { decode: async () => ({ width: 100, height: 200, close() {} }) })
    assert.deepEqual(dimensions, { width: 100, height: 200 })
    assert.equal(f.metrics().closes, 1)
})

test('orient-from-EXIF false patches only the bounded source header for raw-axis transforms', async () => {
    const f = fixture(jpeg(800, 400, 6))
    await transformUploadImage(f.file, { ...config, shouldOrientImageFromExif: false }, f.api)
    const input = Buffer.from(await f.metrics().input.arrayBuffer())
    const original = Buffer.from(await f.file.arrayBuffer())
    assert.equal(input.readUInt16LE(30), 1); assert.equal(original.readUInt16LE(30), 6)
    assert.deepEqual(f.metrics().draw.slice(1), [0, 0, 800, 400, 0, 0, 200, 100])
})

test('supports explicit metadata stripping and format conversion without mislabeling browser fallback output', async () => {
    const f = fixture(jpeg())
    const output = await transformUploadImage(f.file, config, { ...f.api, metadataPolicy: 'strip' })
    assert.equal(Buffer.from(await output.arrayBuffer()).includes(Buffer.from('example-color-profile')), false)
    const other = fixture()
    const converted = await transformUploadImage(other.file, config, { ...other.api, outputMimeType: 'image/jpeg' })
    assert.equal(converted.type, 'image/jpeg'); assert.equal(converted.name, 'photo.jpg')
    const wrong = fixture(png(), { api: { encode: async () => new Blob(['oops'], { type: 'image/png' }) } })
    await assert.rejects(transformUploadImage(wrong.file, config, { ...wrong.api, outputMimeType: 'image/jpeg' }), { code: 'image_encode' })
    assert.equal(wrong.metrics().closes, 1); assert.equal(wrong.metrics().canvas.width, 0)
})

test('rejects invalid source types, malformed headers, oversized metadata and bad canvas outputs', async () => {
    const spoof = new File([await png().arrayBuffer()], 'spoof.jpg', { type: 'image/jpeg' })
    await assert.rejects(transformUploadImage(spoof, config, fixture().api), { code: 'image_format' })
    const bad = new File([new Uint8Array([255, 216, 255, 225, 255, 255])], 'bad.jpg', { type: 'image/jpeg' })
    await assert.rejects(transformUploadImage(bad, config, fixture().api), { code: 'image_header' })
    const unsupported = new File(['<svg/>'], 'image.svg', { type: 'image/svg+xml' })
    await assert.rejects(transformUploadImage(unsupported, config, fixture().api), { code: 'image_format' })
    const wrong = fixture(png(), { api: { encode: async () => png(10, 10) } })
    await assert.rejects(transformUploadImage(wrong.file, config, wrong.api), { code: 'image_encode' })
    assert.equal(wrong.metrics().closes, 1)
})

test('cancellation before decode prevents allocation and late decode or encode results are discarded', async () => {
    const aborted = new AbortController(); aborted.abort()
    const f = fixture()
    await assert.rejects(transformUploadImage(f.file, config, { ...f.api, signal: aborted.signal }), { name: 'AbortError' })
    assert.equal(f.metrics().decodes, 0)
    const controller = new AbortController()
    let release, closes = 0
    const pending = transformUploadImage(png(), config, { ...fixture().api, signal: controller.signal, decode: () => new Promise(resolve => { release = resolve }) })
    await new Promise(resolve => setImmediate(resolve))
    controller.abort(); release({ width: 800, height: 400, close() { closes++ } })
    await assert.rejects(pending, { name: 'AbortError' }); assert.equal(closes, 1)
    const encodeController = new AbortController()
    const encoded = fixture(png(), { api: { encode: async () => { encodeController.abort(); return png(200, 100) } } })
    await assert.rejects(transformUploadImage(encoded.file, config, { ...encoded.api, signal: encodeController.signal }), { name: 'AbortError' })
    assert.equal(encoded.metrics().closes, 1); assert.equal(encoded.metrics().canvas.width, 0)
})

test('aspect-ratio inspection validates decoded dimensions and always closes the bitmap', async () => {
    let closes = 0
    assert.deepEqual(await inspectUploadImageDimensions(jpeg(800, 400, 6), { decode: async () => ({ width: 800, height: 400, close() { closes++ } }) }), { width: 400, height: 800 })
    await assert.rejects(inspectUploadImageDimensions(png(), { maxPixels: 100, decode: async () => assert.fail('decode must not run') }), { code: 'image_dimensions' })
    await assert.rejects(inspectUploadImageDimensions(png(), { decode: async () => ({ width: 1, height: 1, close() { closes++ } }) }), { code: 'image_orientation' })
    assert.equal(closes, 2)
})


test('all eight EXIF orientations map source corners through the output affine transform', () => {
    const expected = {
        1: [[0, 0], [800, 400]], 2: [[800, 0], [0, 400]],
        3: [[800, 400], [0, 0]], 4: [[0, 400], [800, 0]],
        5: [[0, 0], [400, 800]], 6: [[400, 0], [0, 800]],
        7: [[400, 800], [0, 0]], 8: [[0, 800], [400, 0]],
    }
    for (let orientation = 1; orientation <= 8; orientation++) {
        const w = orientation >= 5 ? 400 : 800, h = orientation >= 5 ? 800 : 400
        const geometry = { sx: 0, sy: 0, sw: w, sh: h, width: w, height: h }
        const [a, b, c, d, e, f] = imageOrientationTransform(orientation, 800, 400, geometry)
        const point = (x, y) => [a * x + c * y + e, b * x + d * y + f].map(value => value === 0 ? 0 : value)
        assert.deepEqual([point(0, 0), point(800, 400)], expected[orientation])
    }
    const crop = imageTransformGeometry(400, 800, { automaticallyCropImagesAspectRatio: '1:1', automaticallyResizeImagesWidth: 200, automaticallyResizeImagesHeight: 200 })
    assert.deepEqual(imageOrientationTransform(6, 800, 400, crop), [0, .5, -.5, 0, 200, -100])
})

test('a no-upscale no-op preserves original bytes instead of decoding and recompressing', async () => {
    const f = fixture(png(80, 40))
    assert.equal(await transformUploadImage(f.file, { ...config, shouldAutomaticallyUpscaleImagesWhenResizing: false }, f.api), f.file)
    assert.equal(f.metrics().decodes, 0)
})

test('AVIF inspects bounded image properties and uses an available PNG encoder for transforms', async () => {
    const box = (kind, ...parts) => {
        const body = Buffer.concat(parts), head = Buffer.alloc(8)
        head.writeUInt32BE(8 + body.length); head.write(kind, 4)
        return Buffer.concat([head, body])
    }
    const dimensions = Buffer.alloc(12); dimensions.writeUInt32BE(800, 4); dimensions.writeUInt32BE(400, 8)
    const brand = Buffer.concat([Buffer.from('avif'), Buffer.alloc(4), Buffer.from('mif1avif')])
    const bytes = Buffer.concat([box('ftyp', brand), box('meta', Buffer.alloc(4), box('iprp', box('ipco', box('ispe', dimensions))))])
    const file = new File([bytes], 'image.avif', { type: 'image/avif' })
    const f = fixture(file)
    const output = await transformUploadImage(file, config, f.api)
    assert.equal(output.type, 'image/png')
    assert.equal(output.name, 'image.png')
    assert.deepEqual(await inspectUploadImageDimensions(file, { decode: f.api.decode }), { width: 800, height: 400 })
    const tooLarge = new File([bytes.subarray(0, 30)], 'broken.avif', { type: 'image/avif' })
    await assert.rejects(transformUploadImage(tooLarge, config, f.api), { code: 'image_header' })
})
