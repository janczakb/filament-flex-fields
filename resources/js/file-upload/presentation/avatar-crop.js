import { publishOwnerData } from '../../runtime/alpine/owner-data.js'
import { isStaticRaster } from './local-thumbnails.js'
const cropFraction = 184 / 248
const minZoom = 1
const maxZoom = 3
// Samples of Motion’s smooth spring (visualDuration .4, bounce 0).
// The 750 ms tail reaches rest without truncating its 400 ms visual duration.
const layoutEasing = 'linear(0, 0.043181, 0.140153, 0.257527, 0.376361, 0.486698, 0.584023, 0.667006, 0.736071, 0.792523, 0.838022, 0.874285, 0.902924, 0.925369, 0.942848, 0.956383, 0.966815, 0.974821, 0.980943, 0.98561, 0.989156, 0.991843, 0.993875, 0.995408, 0.996563, 0.997431, 0.998082, 0.998569, 0.998934, 1, 1)'
const clamp = (value, min, max) => Math.min(max, Math.max(min, value))

export function createAvatarCrop({ owner, config, upload }) {
    const pointers = new Map()
    const motions = new Set()
    let image, file, gesture, pendingPreviousId, pendingHandoff, revision = 0
    owner.defer(() => { for (const motion of motions) motion.cancel() })

    function animate(element, frames, duration = 750, easing = layoutEasing) {
        if (!element?.animate) return
        const motion = element.animate(frames, { duration, easing, fill: 'backwards' })
        motions.add(motion)
        void motion.finished.then(() => motions.delete(motion), () => motions.delete(motion))
        return motion
    }

    function visualCopy(element) {
        const layer = element.cloneNode(true)
        const originals = [element, ...element.querySelectorAll('*')]
        for (const [index, node] of [layer, ...layer.querySelectorAll('*')].entries()) {
            if (originals[index].getAnimations().length) {
                const style = getComputedStyle(originals[index])
                Object.assign(node.style, { opacity: style.opacity, filter: style.filter })
            }
            for (const { name } of [...node.attributes]) {
                if (name === 'id' || name.startsWith('x-') || name.startsWith('wire:')) node.removeAttribute(name)
            }
        }
        layer.inert = true
        layer.setAttribute('aria-hidden', 'true')
        return layer
    }

    function captureLayer(layout, element) {
        const bounds = element.getBoundingClientRect()
        const parent = layout.getBoundingClientRect()
        // The outgoing copy is decorative and never initializes Alpine.
        const layer = visualCopy(element)
        Object.assign(layer.style, {
            position: 'absolute', inset: 'auto', left: `${bounds.left - parent.left}px`, top: `${bounds.top - parent.top}px`,
            width: `${bounds.width}px`, height: `${bounds.height}px`, pointerEvents: 'none',
        })
        layout.prepend(layer)
        return { layer, bounds }
    }

    function switchLayout(vm, mode, { saved = false } = {}) {
        const layout = vm.$refs.avatarLayout
        if (!layout || layout.dataset.avatarMode === mode) return
        const opening = mode === 'crop'
        const reduceMotion = matchMedia('(prefers-reduced-motion: reduce)').matches
        if (reduceMotion || !layout.animate) {
            layout.dataset.avatarMode = mode
            return
        }

        const stage = vm.$refs.avatarCropStage
        const from = opening ? vm.$refs.avatarPhoto : saved ? vm.$refs.avatarCropCircle : stage
        const fromControls = opening ? vm.$refs.avatarRestControls : vm.$refs.avatarCropControls
        const toControls = opening ? vm.$refs.avatarCropControls : vm.$refs.avatarRestControls
        const previous = from.getBoundingClientRect()
        const previousHeight = layout.getBoundingClientRect().height
        const outgoing = captureLayer(layout, fromControls)
        let leavingStage
        if (saved) {
            leavingStage = captureLayer(layout, vm.$refs.avatarCropMatte).layer
            leavingStage.style.borderRadius = getComputedStyle(stage).borderRadius
            const url = owner.objectUrl(leavingStage, file)
            leavingStage.querySelector('img').src = url
        } else if (!opening && file) {
            leavingStage = captureLayer(layout, stage).layer
            const url = owner.objectUrl(leavingStage, file)
            for (const photo of leavingStage.querySelectorAll('img')) photo.src = url
            for (const className of ['avatar-crop-circle', 'avatar-crop-photo-layer']) {
                const selector = `.fff-flex-file-upload__${className}`
                leavingStage.querySelector(selector).style.transform = getComputedStyle(stage.querySelector(selector)).transform
            }
        }
        for (const motion of motions) motion.cancel()
        motions.clear()

        // All photo layers share the stage transform. Scaling only the circle
        // would leave a full-size second image behind it during the transition.
        layout.dataset.avatarMode = mode
        const destination = opening ? stage : saved ? vm.$refs.avatarPhoto.parentElement : vm.$refs.avatarPhoto
        const current = destination.getBoundingClientRect()
        const controls = toControls.getBoundingClientRect()
        const height = layout.getBoundingClientRect().height
        if (previousHeight && height && Math.abs(previousHeight - height) > 1) {
            animate(layout, [
                { height: `${previousHeight}px`, clipPath: 'inset(-8px)' },
                { height: `${height}px`, clipPath: 'inset(-8px)' },
            ])
        }

        const scale = previous.width / current.width
        const x = previous.left + previous.width / 2 - current.left - current.width / 2
        const y = previous.top + previous.height / 2 - current.top - current.height / 2
        const expandedMask = 1 / cropFraction
        if (opening) {
            animate(stage, [{ transform: `translate(${x}px, ${y}px) scale(${scale})` }, { transform: 'none' }])
            // Both copies of the image have identical visual bounds in every
            // frame, while the circular mask changes from full to inset.
            for (const layer of [vm.$refs.avatarCropCircle, vm.$refs.avatarCropBackdropPhoto]) {
                animate(layer, [{ transform: `scale(${expandedMask})` }, { transform: 'none' }])
            }
            animate(vm.$refs.avatarCropMatte, [{ opacity: 0 }, { opacity: 1 }], 240, 'ease-out')
            const previousPhoto = visualCopy(vm.$refs.avatarPhoto)
            Object.assign(previousPhoto.style, { position: 'absolute', inset: '0', width: '100%', height: '100%', pointerEvents: 'none' })
            const previousIcons = vm.$refs.avatarPhoto.querySelectorAll('svg')
            for (const [index, icon] of [...previousPhoto.querySelectorAll('svg')].entries()) {
                const size = parseFloat(getComputedStyle(previousIcons[index]).width)
                const width = vm.$refs.avatarCropCircle.clientWidth
                Object.assign(icon.style, { width: `${size * width / previous.width}px`, height: `${size * width / previous.width}px` })
            }
            vm.$refs.avatarCropCircle.append(previousPhoto)
            animate(vm.$refs.avatarCropCircle.firstElementChild, [{ opacity: 0 }, { opacity: 1 }], 160, 'ease-out')
            const fade = animate(previousPhoto, [{ opacity: 1 }, { opacity: 0 }], 160, 'ease-out')
            const removePrevious = () => previousPhoto.remove()
            void fade.finished.then(removePrevious, removePrevious)
        } else if (saved) {
            // The live uploader carries the exact saved crop and its progress
            // ring from the first frame. Only the dimmed crop stage exits.
            animate(destination, [{ transform: `translate(${x}px, ${y}px) scale(${scale})` }, { transform: 'none' }])
            const photo = vm.$refs.avatarPhoto
            const inset = Number.parseFloat(getComputedStyle(photo).scale)
            if (inset > 0 && inset < 1) animate(photo, [{ transform: `scale(${1 / inset})` }, { transform: 'none' }])
            const matte = leavingStage.getBoundingClientRect()
            const matteScale = current.width / matte.width
            const finish = animate(leavingStage, [
                { opacity: 1, transform: 'none' },
                { opacity: 0, offset: .28 },
                { opacity: 0, transform: `translate(${current.left - matte.left}px, ${current.top - matte.top}px) scale(${matteScale})` },
            ])
            leavingStage.style.transformOrigin = 'top left'
            const clean = () => { leavingStage.remove(); owner.releaseUrl(leavingStage) }
            void finish.finished.then(clean, clean)
        } else if (leavingStage) {
            // Keep one moving photo visible through the return. The real
            // avatar takes over after the outgoing crop reaches its position.
            animate(leavingStage, [{ transform: 'none' },
                { transform: `translate(${-x}px, ${-y}px) scale(${1 / scale})` }])
            const circle = leavingStage.querySelector('.fff-flex-file-upload__avatar-crop-circle')
            const backdrop = leavingStage.querySelector('.fff-flex-file-upload__avatar-crop-photo-layer')
            for (const layer of [circle, backdrop]) animate(layer, [{ transform: layer.style.transform }, { transform: `scale(${expandedMask})` }])
            animate(leavingStage.querySelector('.fff-flex-file-upload__avatar-crop-overflow'), [{ opacity: 1 }, { opacity: 0 }], 300)
            animate(destination, [{ opacity: 0 }, { opacity: 0, offset: .75 }, { opacity: 1 }])
            const finish = animate(leavingStage, [{ opacity: 1 }, { opacity: 1, offset: .75 }, { opacity: 0 }])
            const clean = () => { leavingStage.remove(); owner.releaseUrl(leavingStage) }
            void finish.finished.then(clean, clean)
        }

        const sideX = outgoing.bounds.left - controls.left
        const sideY = outgoing.bounds.top - controls.top
        const outgoingMove = saved ? animate(outgoing.layer, [{ transform: 'none' },
            { transform: `translate(${-sideX}px, ${-sideY}px)` }]) : null
        animate(toControls, [{ transform: `translate(${sideX}px, ${sideY}px)` }, { transform: 'none' }])
        animate(toControls, [{ opacity: 0 }, { opacity: 0, offset: .5 }, { opacity: 1 }], 240, 'ease-out')
        const leave = animate(outgoing.layer, [{ opacity: 1, filter: 'none' },
            { opacity: 0, filter: 'blur(2px)' }], 90, 'ease-in')
        const removeOutgoing = () => { outgoingMove?.cancel(); outgoing.layer.remove() }
        void leave.finished.then(removeOutgoing, removeOutgoing)
    }

    return {
        avatarCrop: null,
        avatarCropMounted: false,
        avatarCropBusy: false,
        avatarCropLoading: false,
        avatarPendingPreview: null,
        avatarSubmitting: false,
        syncAvatarPendingPreview(current) {
            const pending = this.avatarPendingPreview
            const url = current?.preview
            if (!pending || !url || url === pendingHandoff || current.pondId === pendingPreviousId || current.loading) return
            pendingHandoff = url
            const next = new Image()
            next.src = url
            // FilePond can publish a URL before the browser can paint it.
            // Keep the saved crop visible until its replacement is decoded.
            void next.decode().then(() => {
                if (owner.disposed || this.avatarPendingPreview !== pending) return
                if (this.files[0]?.preview === url) this.clearAvatarPendingPreview()
                else this.syncAvatarPendingPreview(this.files[0])
            }, () => {}).finally(() => { if (pendingHandoff === url) pendingHandoff = null })
        },
        clearAvatarPendingPreview() {
            pendingPreviousId = pendingHandoff = null
            this.avatarPendingPreview = null
            owner.releaseUrl('avatar-crop-output')
        },
        async openAvatarCrop(selected) {
            const intent = ++revision
            this.avatarCropLoading = true
            this.actionError = null
            try {
                if (!(await isStaticRaster(selected))) {
                    if (!owner.disposed && intent === revision) await upload([selected])
                    return
                }
                owner.assertActive()
                if (intent !== revision) return
                const url = owner.objectUrl('avatar-crop', selected)
                const decoded = new Image()
                decoded.src = url
                await decoded.decode()
                owner.assertActive()
                if (intent !== revision) return
                const { naturalWidth: width, naturalHeight: height } = decoded
                if (!width || !height || width * height > config.previewThumbnailMaxPixels) throw new Error(this.$refs.avatarLayout.dataset.invalid)
                if (!this.avatarCropMounted) {
                    this.avatarCropMounted = true
                    await this.$nextTick()
                    owner.assertActive()
                    if (intent !== revision) return
                }
                image = decoded
                file = selected
                this.avatarCrop = { url, width, height, x: 0, y: 0, zoom: minZoom }
                switchLayout(this, 'crop')
                this.$nextTick(() => {
                    if (owner.disposed || intent !== revision) return
                    this.$refs.avatarCropStage?.focus({ preventScroll: true })
                })
            } catch (error) {
                if (!owner.disposed && intent === revision) {
                    owner.releaseUrl('avatar-crop')
                    this.actionError = this.$refs.avatarLayout.dataset.invalid
                }
            } finally {
                if (!owner.disposed && intent === revision) this.avatarCropLoading = false
            }
        },
        avatarCropStyle() {
            const crop = this.avatarCrop
            if (!crop) return {}
            const side = Math.min(crop.width, crop.height)
            return {
                '--fff-avatar-image-width': `${100 * crop.width / side}%`,
                transform: `translate(${-50 + crop.x * side / crop.width * 100}%, ${-50 + crop.y * side / crop.height * 100}%) scale(${crop.zoom})`,
            }
        },
        moveAvatarCrop(x, y, zoom) {
            const crop = this.avatarCrop
            if (!crop || this.avatarCropBusy) return
            const side = Math.min(crop.width, crop.height)
            const boundX = (crop.width / side * zoom - 1) / 2
            const boundY = (crop.height / side * zoom - 1) / 2
            Object.assign(crop, { x: clamp(x, -boundX, boundX), y: clamp(y, -boundY, boundY), zoom })
        },
        setAvatarZoom(value, anchorX = 0, anchorY = 0) {
            const crop = this.avatarCrop
            if (!crop) return
            const zoom = clamp(Number(value), minZoom, maxZoom)
            const ratio = zoom / crop.zoom
            this.moveAvatarCrop(anchorX + (crop.x - anchorX) * ratio, anchorY + (crop.y - anchorY) * ratio, zoom)
        },
        avatarCropWheel(event) {
            if (!this.avatarCrop) return
            const stage = event.currentTarget.getBoundingClientRect()
            const side = stage.width * cropFraction
            const multiplier = event.deltaMode === 1 ? 16 : event.deltaMode === 2 ? stage.height : 1
            this.setAvatarZoom(this.avatarCrop.zoom * Math.exp(-event.deltaY * multiplier * .002),
                (event.clientX - stage.left - stage.width / 2) / side, (event.clientY - stage.top - stage.height / 2) / side)
        },
        avatarCropPointer(event, phase) {
            if (!this.avatarCrop || this.avatarCropBusy) return
            const stage = event.currentTarget
            const crop = this.avatarCrop
            if (phase === 'down') {
                if (event.button !== 0 || pointers.size >= 2) return
                stage.setPointerCapture(event.pointerId)
                pointers.set(event.pointerId, [event.clientX, event.clientY])
            } else if (phase === 'move') {
                if (!pointers.has(event.pointerId)) return
                pointers.set(event.pointerId, [event.clientX, event.clientY])
            } else {
                pointers.delete(event.pointerId)
            }
            const points = [...pointers.values()]
            if (!points.length) { gesture = null; return }
            const [first, second = first] = points
            const center = [(first[0] + second[0]) / 2, (first[1] + second[1]) / 2]
            const distance = Math.hypot(first[0] - second[0], first[1] - second[1])
            if (phase !== 'move' || !gesture) {
                gesture = { center, distance, bounds: stage.getBoundingClientRect() }
                return
            }
            const { bounds } = gesture
            const side = bounds.width * cropFraction
            if (!side) return
            const zoom = distance > 0 && gesture.distance > 0 ? clamp(crop.zoom * distance / gesture.distance, minZoom, maxZoom) : crop.zoom
            const ratio = zoom / crop.zoom
            const left = bounds.left + bounds.width / 2
            const top = bounds.top + bounds.height / 2
            this.moveAvatarCrop((center[0] - left) / side + (crop.x - (gesture.center[0] - left) / side) * ratio,
                (center[1] - top) / side + (crop.y - (gesture.center[1] - top) / side) * ratio, zoom)
            gesture = { center, distance, bounds }
        },
        avatarCropKey(event) {
            if (event.target !== event.currentTarget) return
            const crop = this.avatarCrop
            if (!crop) return
            const step = event.shiftKey ? .1 : .02
            const arrows = { ArrowLeft: [-step, 0], ArrowRight: [step, 0], ArrowUp: [0, -step], ArrowDown: [0, step] }
            if (arrows[event.key]) this.moveAvatarCrop(crop.x + arrows[event.key][0], crop.y + arrows[event.key][1], crop.zoom)
            else if (event.key === '+' || event.key === '=') this.setAvatarZoom(crop.zoom + .1)
            else if (event.key === '-') this.setAvatarZoom(crop.zoom - .1)
            else if (event.key === '0') this.moveAvatarCrop(0, 0, minZoom)
            else if (event.key === 'Enter') void this.saveAvatarCrop()
            else return
            event.preventDefault()
            event.stopPropagation()
        },
        closeAvatarCrop({ saved = false } = {}) {
            if (!this.avatarCrop) return
            ++revision
            this.avatarCrop = null
            switchLayout(this, 'rest', { saved })
            owner.releaseUrl('avatar-crop')
            image = file = gesture = null
            pointers.clear()
            this.$nextTick(() => {
                if (owner.disposed || this.avatarCrop) return
                const browse = this.$refs.avatarBrowse
                const target = !browse?.disabled && browse?.getClientRects().length ? browse : this.$refs.avatarLayout
                target?.focus({ preventScroll: true })
            })
        },
        async saveAvatarCrop() {
            if (!this.avatarCrop || this.avatarCropBusy) return
            const intent = revision
            const crop = this.avatarCrop
            let submitted = false
            let preparedPreview = false
            this.avatarCropBusy = true
            this.actionError = null
            try {
                const side = Math.min(crop.width, crop.height) / crop.zoom
                const canvas = document.createElement('canvas')
                canvas.width = canvas.height = Math.min(2048, Math.max(1, Math.floor(side)))
                const context = canvas.getContext('2d')
                if (!context) throw new Error(this.$refs.avatarCropStage.dataset.invalid)
                context.imageSmoothingQuality = 'high'
                context.drawImage(image, (crop.width - side) / 2 - crop.x * side, (crop.height - side) / 2 - crop.y * side,
                    side, side, 0, 0, canvas.width, canvas.height)
                // Browsers decode AVIF but do not expose an AVIF canvas encoder.
                // Preserve the crop's pixels and alpha in PNG for native storage.
                const outputType = file.type === 'image/avif' ? 'image/png' : file.type
                const outputName = outputType === file.type ? file.name : file.name.replace(/\.[^.]*$/, '') + '.png'
                const blob = await new Promise(resolve => canvas.toBlob(resolve, outputType, .92))
                canvas.width = canvas.height = 0
                owner.assertActive()
                if (intent !== revision) return
                if (!blob || blob.type !== outputType || blob.size > config.maxBytes) throw new Error(this.$refs.avatarCropStage.dataset.invalid)
                const result = new File([blob], outputName, { type: blob.type, lastModified: file.lastModified })
                pendingPreviousId = this.files[0]?.pondId
                this.avatarPendingPreview = owner.objectUrl('avatar-crop-output', result)
                preparedPreview = true
                const preview = new Image()
                preview.src = this.avatarPendingPreview
                await preview.decode()
                owner.assertActive()
                if (intent !== revision) return
                this.avatarSubmitting = config.instantUpload !== false
                // Measure the upload controls after Alpine has applied the
                // new state, while their row is still hidden by the cropper.
                await this.$nextTick()
                owner.assertActive()
                if (intent !== revision) return
                this.closeAvatarCrop({ saved: true })
                submitted = true
                if (await upload([result]) === false) this.clearAvatarPendingPreview()
            } catch (error) {
                if (!owner.disposed && (submitted || intent === revision)) {
                    this.actionError = submitted && this.files[0]?.failed ? null : this.sourceError(error, this.$refs.avatarCropStage.dataset.invalid)
                    if (preparedPreview && !this.files[0]?.failed) this.clearAvatarPendingPreview()
                }
            } finally {
                if (!owner.disposed) {
                    this.avatarCropBusy = false
                    this.avatarSubmitting = false
                }
            }
        },
    }
}

export async function prepareAvatarCrop(field, owner, config, upload, file) {
    const accept = field.$refs.flexPicker.accept.split(',').map(type => type.trim()).filter(Boolean)
    if (accept.length && !accept.some(type => type === file.type || (type.endsWith('/*') && file.type.startsWith(type.slice(0, -1)))
        || (type.startsWith('.') && file.name.toLowerCase().endsWith(type.toLowerCase())))) {
        await upload([file])
        return
    }
    if (!field.openAvatarCrop) publishOwnerData(field, createAvatarCrop({ owner, config, upload }))
    await field.openAvatarCrop(file)
}
