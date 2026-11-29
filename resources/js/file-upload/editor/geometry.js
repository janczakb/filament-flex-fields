/** Cropper owns geometry only; FLEX owns the dialog, adjustments and upload lifecycle. */
export async function mountEditorGeometry(vm, config, current = () => true) {
    const { default: Cropper } = await import('cropperjs/dist/cropper.esm.js')
    if (!current() || !vm.isEditorOpen) return null
    return new Cropper(vm.$refs.editor, {
        aspectRatio: config.automaticallyOpenImageEditorForAspectRatio
            ?? Number(config.imageEditorViewportWidth ?? 360) / Number(config.imageEditorViewportHeight ?? 360),
        autoCropArea: 1, center: true, cropBoxResizable: true, guides: true,
        highlight: true, responsive: true, toggleDragModeOnDblclick: true,
        viewMode: Number(config.imageEditorMode ?? 1), wheelZoomRatio: .02,
        checkOrientation: config.shouldOrientImageFromExif !== false,
    })
}

export function roundedImageCanvas(source) {
    const canvas = document.createElement('canvas')
    canvas.width = source.width; canvas.height = source.height
    const context = canvas.getContext('2d')
    if (!context) throw Error('Image canvas is unavailable.')
    context.imageSmoothingEnabled = true
    context.drawImage(source, 0, 0)
    context.globalCompositeOperation = 'destination-in'
    context.beginPath()
    context.ellipse(canvas.width / 2, canvas.height / 2, canvas.width / 2, canvas.height / 2, 0, 0, 2 * Math.PI)
    context.fill()
    return canvas
}
