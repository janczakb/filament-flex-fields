import { publishOwnerData } from '../../runtime/alpine/owner-data.js'
import { createMediaOwner } from '../../media/lifecycle/owner.js'
import { resolveControlMetadata } from '../../runtime/alpine/control-configurations.js'

const preparedTemplates = new WeakSet()

/** A closed field retains one inert placeholder; its own modal mounts only on intent. */
export function prepareAvatarGalleryTemplate(root) {
    const container = root?.querySelector?.('[data-fff-avatar-gallery]')
    const id = container?.getAttribute('data-fff-control-configuration-id')
    const template = container?.querySelector('template[x-if="avatarGallery"]')
    if (!id || preparedTemplates.has(template)) return
    if (!template) throw Error('Avatar gallery has no independent owner template.')
    const options = resolveControlMetadata(id, 'upload-gallery', container)
    if (typeof options.html !== 'string' || options.html.length > 60000
        || !options.html.replace(/<!--[\s\S]*?-->/g, '').trimStart().startsWith('<div x-data="avatarGallery">')) {
        throw Error('Invalid avatar gallery presentation.')
    }
    template.innerHTML = options.html
    preparedTemplates.add(template)
}

export function avatarPayloadBlob(payload, maxBytes) {
    if (!payload || typeof payload.base64 !== 'string' || payload.base64.length > Math.ceil(maxBytes / 3) * 4
        || !['image/svg+xml', 'image/png', 'image/jpeg', 'image/webp', 'image/gif', 'image/avif'].includes(payload.type)) {
        throw new Error('Invalid avatar payload')
    }
    const decoded = atob(payload.base64)
    if (!decoded.length || decoded.length > maxBytes) throw new Error('Invalid avatar size')
    return new Blob([Uint8Array.from(decoded, value => value.charCodeAt(0))], { type: payload.type })
}

export async function avatarSelectionFile(payload, size, maxBytes, owner) {
    const blob = avatarPayloadBlob(payload, maxBytes)
    if (blob.type !== 'image/svg+xml') return new File([blob], payload.name, { type: blob.type })
    const key = Symbol('avatar-rasterization')
    const image = new Image()
    try {
        image.src = owner.objectUrl(key, blob)
        await image.decode()
        owner.assertActive()
        const canvas = document.createElement('canvas')
        const edge = Math.max(image.naturalWidth, image.naturalHeight)
        if (!edge) throw new Error('Invalid avatar dimensions')
        canvas.width = Math.max(1, Math.round(size * image.naturalWidth / edge))
        canvas.height = Math.max(1, Math.round(size * image.naturalHeight / edge))
        const context = canvas.getContext('2d')
        if (!context) throw new Error('Canvas unavailable')
        context.drawImage(image, 0, 0, canvas.width, canvas.height)
        const png = await new Promise(resolve => canvas.toBlob(resolve, 'image/png'))
        owner.assertActive()
        if (!png || png.size > maxBytes) throw new Error('Avatar exceeds upload limit')
        return new File([png], payload.name.replace(/\.svg$/i, '') + '.png', { type: 'image/png' })
    } finally {
        image.src = ''
        owner.releaseUrl(key)
    }
}

/** One open dialog owns its observers, preview queue, URLs and in-flight results. */
export function createAvatarGallery({ config, request, parentOwner, onClose, onSelect }) {
    const owner = createMediaOwner()
    const cache = new Map()
    const visible = new Set()
    const pending = new Set()
    let observer, vm, running = false, origin
    const releaseParent = parentOwner.defer(() => owner.dispose())
    owner.defer(() => releaseParent())

    const keyFor = (row, item) => `${row.id}:${item.id}`
    function trimCache() {
        while (cache.size > config.maxCachedImages) {
            const candidate = [...cache.keys()].find(key => !visible.has(key))
            if (candidate === undefined) break // Visible tiles are the active working set, not expendable cache.
            const entry = cache.get(candidate)
            entry.item.url = null
            entry.item.ready = false
            owner.releaseUrl(candidate)
            cache.delete(candidate)
        }
    }
    function remember(row, item, url) {
        const key = keyFor(row, item)
        cache.delete(key)
        cache.set(key, { row, item, url })
        item.ready = false
        item.url = url
        trimCache()
    }

    async function drain() {
        if (running || owner.disposed) return
        running = true
        try {
            while (pending.size && !owner.disposed) {
                const first = pending.values().next().value
                const batch = [...pending].filter(entry => entry.row.id === first.row.id).slice(0, 8)
                batch.forEach(entry => pending.delete(entry))
                const active = batch.filter(({ row, item }) => visible.has(keyFor(row, item)) && !item.url)
                if (!active.length) continue
                for (const { item } of active) item.loading = true
                try {
                    const images = await request('getAvatarGalleryPreviews', { collection: first.row.id,
                        items: active.map(({ item }) => ({ id: item.id, token: item.token })) })
                    owner.assertActive()
                    for (const { row, item } of active) {
                        const payload = images[item.id]
                        if (!payload) { item.error = true; continue }
                        const url = payload.url || owner.objectUrl(keyFor(row, item), avatarPayloadBlob(payload, config.previewMaxBytes))
                        remember(row, item, url)
                    }
                } catch {
                    if (!owner.disposed) for (const { item } of active) item.error = true
                } finally {
                    if (!owner.disposed) for (const { item } of active) item.loading = false
                }
            }
        } finally { running = false }
    }

    function enqueue(row, item) {
        if (owner.disposed || item.disabled || item.loading || item.url || item.error) return
        if (![...pending].some(entry => entry.item === item)) pending.add({ row, item })
        // Batch all intersection entries from this frame into one bounded request.
        queueMicrotask(() => { if (!owner.disposed) void drain() })
    }

    return {
        rows: config.collections.map(collection => ({ ...collection, items: [], nextCursor: null, loaded: false, loading: false, error: false, atStart: true, atEnd: true })),
        labels: config.labels, options: config, selected: null, selecting: false, error: null,
        init() {
            vm = this
            origin = document.activeElement
            this.$nextTick(() => {
                if (owner.disposed) return
                this.$refs.galleryDialog.showModal()
                this.$refs.galleryClose.focus({ preventScroll: true })
                observer = new IntersectionObserver(entries => {
                    for (const { target, isIntersecting } of entries) {
                        const row = this.rows.find(row => row.id === target.dataset.collection)
                        if (!row) continue
                        if (target.dataset.galleryKind === 'row') {
                            if (isIntersecting && !row.loaded && !row.loading && !row.error) void this.loadRow(row)
                        } else if (target.dataset.galleryKind === 'more') {
                            if (isIntersecting && row.nextCursor && !row.loading && !row.error) void this.loadRow(row)
                        } else {
                            const item = row.items.find(item => item.id === target.dataset.avatar)
                            if (!item) continue
                            const key = keyFor(row, item)
                            if (isIntersecting) { visible.add(key); enqueue(row, item) }
                            else { visible.delete(key); trimCache() }
                        }
                    }
                }, { root: this.$refs.galleryScroll, threshold: .01 })
                for (const element of this.$refs.galleryScroll.querySelectorAll('[data-gallery-kind]')) observer.observe(element)
                if (typeof window !== 'undefined') owner.listen(window, 'resize', () => this.measureRows())
            })
            owner.defer(() => {
                observer?.disconnect()
                pending.clear(); visible.clear(); cache.clear()
                const dialog = vm?.$refs?.galleryDialog
                if (dialog?.open) dialog.close()
            })
        },
        observe(element) { this.$nextTick(() => { if (!owner.disposed) observer?.observe(element) }) },
        rowScrolled(row, element) {
            const position = Math.abs(element.scrollLeft)
            row.atStart = position < 2
            row.atEnd = position + element.clientWidth >= element.scrollWidth - 2
        },
        measureRows() {
            for (const element of this.$refs.galleryScroll.querySelectorAll('[data-gallery-row]')) {
                const row = this.rows.find(row => row.id === element.dataset.collection)
                if (row) this.rowScrolled(row, element)
            }
        },
        async loadRow(row) {
            if (row.loading || owner.disposed || (row.loaded && !row.nextCursor) || row.items.length >= config.maxItemsPerCollection) return
            row.loading = true; row.error = false
            try {
                const page = await request('getAvatarGalleryPage', { collection: row.id, cursor: row.nextCursor })
                owner.assertActive()
                const existing = new Set(row.items.map(item => item.id))
                const newItems = page.items.filter(item => !existing.has(item.id)).slice(0, config.maxItemsPerCollection - row.items.length)
                row.items.push(...newItems.map(item => ({ ...item, url: null, ready: false, error: false, loading: false })))
                row.nextCursor = newItems.length && row.items.length < config.maxItemsPerCollection && page.nextCursor !== row.nextCursor ? page.nextCursor : null
                row.loaded = true
                this.$nextTick(() => {
                    if (owner.disposed) return
                    for (const element of this.$refs.galleryScroll.querySelectorAll('[data-gallery-kind]')) observer?.observe(element)
                    this.measureRows()
                })
            } catch { if (!owner.disposed) row.error = true }
            finally { if (!owner.disposed) row.loading = false }
        },
        async imageLoaded(row, item, image) {
            const url = item.url
            if (!url || owner.disposed || image.getAttribute('src') !== url) return
            try {
                if (typeof image.decode === 'function') await image.decode()
                if (owner.disposed || item.url !== url || image.getAttribute('src') !== url) return
                if (!image.naturalWidth) throw new Error('Invalid avatar preview')
                item.ready = true
            } catch {
                if (!owner.disposed && item.url === url && image.getAttribute('src') === url) this.imageFailed(row, item, image)
            }
        },
        imageFailed(row, item, image) {
            if (owner.disposed || !item.url || image.getAttribute('src') !== item.url) return
            cache.delete(keyFor(row, item))
            owner.releaseUrl(keyFor(row, item))
            item.url = null; item.ready = false; item.error = true; item.loading = false
        },
        retryItem(row, item) { item.error = false; item.ready = false; enqueue(row, item) },
        choose(row, item) {
            if (item.disabled || this.selecting) return
            this.selected = { collection: row.id, id: item.id, token: item.token, label: item.label }
            this.error = null
            if (!config.confirmSelection) void this.confirm()
        },
        async confirm() {
            if (!this.selected || this.selecting || owner.disposed) return
            const selected = { ...this.selected }
            this.selecting = true; this.error = null
            try {
                const payload = await request('getAvatarGallerySelection', { collection: selected.collection, id: selected.id, token: selected.token })
                owner.assertActive()
                const file = await avatarSelectionFile(payload, config.imageSize, config.maxBytes, owner)
                owner.assertActive()
                this.close()
                if (!parentOwner.disposed) await onSelect(file, config.cropOnSelect)
            } catch {
                if (!owner.disposed) { this.error = this.labels.error; this.selecting = false }
            }
        },
        scrollRow(row, direction) {
            const element = [...this.$refs.galleryScroll.querySelectorAll('[data-gallery-row]')].find(element => element.dataset.collection === row.id)
            if (!element) return
            if (direction > 0 && row.atEnd && row.nextCursor) {
                void this.loadRow(row)
                return
            }
            const step = config.fullScreen ? 100 : element.clientWidth * .85
            element.scrollBy({ left: direction * step * (getComputedStyle(element).direction === 'rtl' ? -1 : 1),
                behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth' })
        },
        goTo(row) {
            const section = [...this.$refs.galleryScroll.querySelectorAll('[data-gallery-kind="row"]')].find(element => element.dataset.collection === row.id)
            section?.scrollIntoView({ behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth', block: 'start' })
        },
        tileKey(event) {
            if (!['ArrowRight', 'ArrowLeft', 'Home', 'End'].includes(event.key)) return
            const buttons = [...event.currentTarget.parentElement.querySelectorAll('[data-avatar]:not(:disabled)')]
            const current = buttons.indexOf(event.currentTarget)
            const reverse = getComputedStyle(event.currentTarget).direction === 'rtl'
            const offset = (event.key === 'ArrowRight' ? 1 : -1) * (reverse ? -1 : 1)
            const index = event.key === 'Home' ? 0 : event.key === 'End' ? buttons.length - 1 : Math.max(0, Math.min(buttons.length - 1, current + offset))
            event.preventDefault(); buttons[index]?.focus()
        },
        close() {
            if (owner.disposed) return
            owner.dispose()
            onClose()
            if (origin?.isConnected) origin.focus({ preventScroll: true })
        },
        destroy() { owner.dispose() },
    }
}

export function mountAvatarGallery(field, owner, config, upload) {
    if (field.avatarCrop || field.avatarCropLoading || field.avatarCropBusy || field.files[0]?.failed || field.files[0]?.paused || field.avatarIsUploading() || !field.canAddFiles()) return
    prepareAvatarGalleryTemplate(field.$el?.closest?.('[data-fff-upload-config]') ?? field.$el)
    const options = { ...config.avatarGallery, maxBytes: config.maxBytes }
    const avatarGallery = createAvatarGallery({
        config: options,
        parentOwner: owner,
        request: (method, args) => field.$wire.callSchemaComponentMethod(config.schemaComponentKey, method, args),
        onClose: () => { field.avatarGallery = null },
        onSelect: async (file, crop) => {
            try {
                if (crop) await field.receiveSelectedFiles([file])
                else await upload([file])
            } catch (error) {
                if (!owner.disposed) field.actionError = field.sourceError(error, options.labels.error)
            }
        },
    })
    publishOwnerData(field, { avatarGallery })
}
