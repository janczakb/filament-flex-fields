import { createMediaOwner } from '../media/lifecycle/owner.js'

export default function aiImageEditor({ source, labels, models = {}, workspace, discardUrl, csrfToken, canAccept = false }) {
    const owner = createMediaOwner()
    let root
    let wire
    let discardStarted = false
    const referenceUrls = new Set()
    const discardWorkspace = () => {
        if (discardStarted || !workspace || !discardUrl) return
        discardStarted = true
        // Independent of Livewire's queue: a slow generation cannot prevent cancellation.
        void fetch(discardUrl, { method: 'POST', credentials: 'same-origin', keepalive: true,
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
            body: JSON.stringify({ workspace }),
        }).catch(() => {})
    }

    const promptInput = () => root?.querySelector('.fff-ai-image__composer textarea.fff-flex-textarea__textarea')

    return {
        versions: source ? [{ ...source, id: 'original', ratio: 1 }] : [],
        selected: 'original',
        models,
        canAccept,
        model: Object.keys(models)[0] || '',
        aspect: Object.values(models)[0]?.preserveAspect ? 'original' : 'auto',
        quality: Object.keys(Object.values(models)[0]?.qualities || {})[0] || 'auto',
        count: 1,
        referenceRows: [],
        uploadingReference: false,
        get profile() { return this.models[this.model] },
        get referenceLimitReached() { return this.referenceRows.length >= (this.profile?.maxReferences || 0) },
        get referenceButtonLabel() { return labels.references || '' },
        referenceLimitMessage() { return (labels.referenceLimit || '').replace(':max', this.profile?.maxReferences || 0) },
        modelOptions() { return Object.entries(this.models).map(([value, profile]) => ({ value, label: profile.label })) },
        ratioOptions() {
            return [{ value: 'auto', label: labels.modelDefault }, ...(this.profile?.preserveAspect ? [{ value: 'original', label: labels.originalAspect }] : []),
                ...(this.profile?.ratios || []).map(value => ({ value, label: value }))]
        },
        qualityOptions() { return [{ value: 'auto', label: labels.modelDefault }, ...Object.entries(this.profile?.qualities || {}).map(([value, label]) => ({ value, label }))] },
        countOptions() { return (this.profile?.counts || [1]).map(value => ({ value: String(value), label: String(value) })) },
        setModel(value) {
            this.model = value
            this.aspect = this.profile?.preserveAspect ? 'original' : 'auto'
            this.quality = Object.keys(this.profile?.qualities || {})[0] || 'auto'
            this.count = this.profile?.counts[0] || 1
        },
        async addReferences(files) {
            const selected = Array.from(files || [])
            const path = root?.dataset.fffImageReferenceState
            if (!path || this.generating || this.applying || this.uploadingReference || !selected.length) return
            if (this.referenceRows.length + selected.length > (this.profile?.maxReferences || 0)
                || selected.some(file => file.size > 10 * 1024 * 1024 || !['image/jpeg', 'image/png', 'image/webp'].includes(file.type))) {
                this.error = this.referenceLimitMessage()
                return
            }
            if ([...this.referenceRows, ...selected].reduce((bytes, file) => bytes + (file.size || 0), 0) > 32 * 1024 * 1024) {
                this.error = labels.referenceTotal
                return
            }
            this.uploadingReference = true
            this.error = ''
            const previews = selected.map(file => {
                const url = URL.createObjectURL(file)
                referenceUrls.add(url)
                return { name: file.name, url, size: file.size }
            })
            try {
                const filenames = await new Promise((resolve, reject) => wire.uploadMultiple(path, selected, resolve, reject))
                if (owner.disposed || this.closing) return
                if (!Array.isArray(filenames) || filenames.length !== previews.length) throw new Error('Invalid upload result')
                const admitted = await wire.mountAction('admitImageReferences', { model: this.model, workspace }, { schemaComponent: root.dataset.fffImageWorkspace })
                if (owner.disposed || this.closing) return
                if (!admitted?.admitted) {
                    await Promise.allSettled(filenames.map(filename => new Promise((resolve, reject) => wire.removeUpload(path, filename, resolve, reject))))
                    this.error = admitted?.error || this.referenceLimitMessage()
                    throw new Error('Reference admission failed')
                }
                this.referenceRows.push(...previews.map((preview, index) => ({ ...preview, filename: filenames[index] })))
            } catch {
                for (const preview of previews) { URL.revokeObjectURL(preview.url); referenceUrls.delete(preview.url) }
                if (!owner.disposed && !this.error) this.error = labels.referenceFailed
            } finally {
                if (!owner.disposed) this.uploadingReference = false
                const input = root?.querySelector('[data-fff-image-reference-input]')
                if (input) input.value = ''
            }
        },
        async removeReference(filename) {
            if (this.generating || this.applying || this.uploadingReference) return
            this.uploadingReference = true
            try {
                await new Promise((resolve, reject) => wire.removeUpload(root.dataset.fffImageReferenceState, filename, resolve, reject))
                const item = this.referenceRows.find(reference => reference.filename === filename)
                if (item) { URL.revokeObjectURL(item.url); referenceUrls.delete(item.url) }
                this.referenceRows = this.referenceRows.filter(reference => reference.filename !== filename)
            } catch {
                if (!owner.disposed) this.error = labels.referenceFailed
            } finally {
                if (!owner.disposed) this.uploadingReference = false
            }
        },
        showHistory: true,
        generating: false,
        applying: false,
        closing: false,
        error: '',
        init() {
            root = this.$el
            wire = this.$wire
            const pageExit = () => discardWorkspace()
            window.addEventListener('pagehide', pageExit)
            owner.defer(() => window.removeEventListener('pagehide', pageExit))
            const windowElement = root.closest('.fff-ai-image-window')
            const modal = windowElement?.closest('.fi-modal')
            if (!windowElement || !modal) return

            windowElement.setAttribute('data-fff-ai-entering', '')
            modal.style.removeProperty('visibility')
            modal.style.removeProperty('pointer-events')
            const reveal = () => {
                if (owner.disposed || this.closing || !modal.classList.contains('fi-modal-open')
                    || modal.classList.contains('fff-flex-fields-assets-pending')) return
                observer.disconnect()
                windowElement.removeAttribute('data-fff-ai-entering')
                windowElement.style.removeProperty('opacity')
                if (!windowElement.animate || matchMedia('(prefers-reduced-motion: reduce)').matches) return
                const entrance = windowElement.animate([
                    { opacity: 0, transform: 'translateY(8px)' },
                    { opacity: 1, transform: 'translateY(0)' },
                ], { duration: 180, easing: 'cubic-bezier(.22, 1, .36, 1)' })
                const release = owner.defer(() => entrance.cancel())
                void entrance.finished.then(release, release)
            }
            const observer = new MutationObserver(reveal)
            owner.defer(() => observer.disconnect())
            observer.observe(modal, { attributes: true, attributeFilter: ['class', 'style'] })
            reveal()
        },
        get currentImage() {
            const version = this.versions.find(version => version.id === this.selected)
            return version?.failed ? version.baseImage || this.versions[0] : version
        },
        get previewVersions() {
            return this.versions.filter(version => !version.failed)
        },
        get history() {
            return this.versions.filter(version => version.id !== 'original')
        },
        setRatio(image) {
            if (image.naturalWidth && image.naturalHeight && this.currentImage) {
                this.currentImage.ratio = image.naturalWidth / image.naturalHeight
            }
        },
        editPrompt(value, focus = false) {
            const textarea = promptInput()
            if (!textarea) return
            textarea.value = value
            textarea.dispatchEvent(new Event('input', { bubbles: true }))
            if (focus) textarea.focus({ preventScroll: true })
        },
        retryVersion(version) {
            if (this.generating || this.applying || this.closing || !version?.failed) return
            if (!this.models[version.model] || version.referenceNames.some(filename => !this.referenceRows.some(reference => reference.filename === filename))) {
                version.errorMessage = labels.referenceExpired
                return
            }
            this.setModel(version.model)
            this.aspect = version.options.aspect
            this.quality = version.options.quality
            this.count = version.options.count
            this.editPrompt(version.prompt)
            return this.submitEdit(version)
        },
        deleteVersion(version) {
            if (!version?.failed || this.applying) return
            this.versions = this.versions.filter(item => item.id !== version.id)
            if (this.selected === version.id) this.selected = version.baseImage?.id || 'original'
        },
        async submitEdit(retry = null) {
            const schemaComponent = root?.dataset.fffImageWorkspace
            const textarea = promptInput()
            const prompt = textarea?.value.trim()
            if (owner.disposed || this.closing || this.generating || this.applying || this.uploadingReference || !prompt || !schemaComponent) return

            if (this.referenceRows.length > (this.profile?.maxReferences || 0)) {
                this.error = this.referenceLimitMessage()
                return
            }
            const requestId = crypto.randomUUID()
            const original = this.versions[0]
            const versionId = retry?.id || requestId
            const options = { aspect: this.aspect, quality: this.quality, count: this.count }
            const referenceNames = retry?.referenceNames || this.referenceRows.map(reference => reference.filename)
            const baseImage = retry?.baseImage || (this.currentImage?.pending ? this.currentImage.baseImage : this.currentImage) || original
            const sourceToken = retry ? retry.sourceToken : baseImage.token || null
            const pending = { id: versionId, prompt, pending: true, ratio: this.currentImage?.ratio || original.ratio,
                name: labels.generating, model: this.model, options, referenceNames, sourceToken, baseImage }
            const retained = this.history.slice(-11)
            if (baseImage.id !== 'original' && !retained.some(version => version.id === baseImage.id)) retained.unshift(baseImage)
            this.versions = retry ? this.versions.map(version => version.id === versionId ? pending : version)
                : [...this.versions.slice(0, 1), ...retained, pending]
            this.selected = versionId
            this.generating = true
            this.showHistory = true
            this.error = ''
            this.editPrompt('', true)
            this.$nextTick(() => {
                const history = root?.querySelector('.fff-ai-image__history')
                if (!owner.disposed && history) history.scrollTop = history.scrollHeight
            })

            try {
                let result = await this.$wire.mountAction('performImageEdit', { prompt, workspace, requestId, model: this.model, options, referenceNames, sourceToken }, { schemaComponent })
                owner.assertActive()
                if (this.closing) return
                if (result?.task) {
                    result = await this.waitForQueuedEdit(result.task, pending, schemaComponent)
                    if (owner.disposed || this.closing) return
                }
                if (!result?.images?.length) {
                    pending.failed = true
                    pending.errorMessage = result?.error || labels.failed
                    return
                }

                // Keep the shimmer alive until the selected result is actually decodable.
                const decoded = await Promise.allSettled(result.images.map(async (image, index) => {
                    const preview = new Image()
                    preview.src = image.url
                    await preview.decode()
                    return {
                        ...image, prompt, baseImage, id: index === 0 ? versionId : `${versionId}-${index}`,
                        ratio: preview.naturalWidth / preview.naturalHeight,
                    }
                }))
                owner.assertActive()
                const variants = decoded.flatMap(entry => entry.status === 'fulfilled' ? [entry.value] : [])
                if (!variants.length) {
                    pending.failed = true
                    pending.errorMessage = labels.failed
                    return
                }
                this.versions = [...this.versions.filter(version => version.id !== versionId), ...variants]
                if (this.selected === versionId) this.selected = variants[0].id
            } catch {
                if (!owner.disposed) { pending.failed = true; pending.errorMessage = labels.failed }
            } finally {
                if (!owner.disposed) {
                    if (pending.failed) {
                        this.versions = this.versions.map(version => version.id === versionId
                            ? { ...pending, pending: false, name: labels.generationFailed } : version)
                        if (this.selected === versionId) this.selected = baseImage.id
                        this.showHistory = true
                    }
                    this.generating = false
                }
            }
        },
        async waitForQueuedEdit(task, pending, schemaComponent) {
            const deadline = Date.now() + 25 * 60 * 1000
            while (!owner.disposed && !this.closing && Date.now() < deadline) {
                const result = await wire.mountAction('pollImageEdit', { workspace, task }, { schemaComponent })
                if (owner.disposed || this.closing) return null
                if (result?.images || result?.error) return result
                const name = result?.status === 'queued' ? labels.queued : labels.generating
                if (pending.name !== name) {
                    pending.name = name
                    this.versions = this.versions.map(version => version.id === pending.id ? { ...version, name } : version)
                }
                await new Promise(resolve => {
                    const done = () => { clearTimeout(timer); owner.signal.removeEventListener('abort', done); resolve() }
                    const timer = setTimeout(done, 1500)
                    owner.signal.addEventListener('abort', done, { once: true })
                })
            }
            return { error: labels.uncertain }
        },
        async acceptEdit() {
            const schemaComponent = root?.dataset.fffImageWorkspace
            const token = this.currentImage?.token
            if (owner.disposed || this.closing || this.applying || this.generating || !token || !schemaComponent) return

            this.applying = true
            this.error = ''
            try {
                const result = await this.$wire.mountAction('applyImageEdit', { token, workspace }, { schemaComponent })
                owner.assertActive()
                if (!result?.applied) {
                    this.error = result?.error || labels.applyFailed
                    return
                }
                this.applying = false
                await this.closeWorkspace()
            } catch {
                if (!owner.disposed) this.error = labels.applyFailed
            } finally {
                if (!owner.disposed) this.applying = false
            }
        },
        async closeWorkspace() {
            if (owner.disposed || this.closing || this.applying) return

            const windowElement = root?.closest('.fff-ai-image-window')
            const modal = windowElement?.closest('[data-fi-modal-id]')
            if (!modal) return
            this.closing = true
            discardWorkspace()
            root.dataset.fffImageClosing = 'true'
            const backdrop = modal.querySelector('.fi-modal-close-overlay')
            const animations = []
            try {
                if (windowElement.animate && !matchMedia('(prefers-reduced-motion: reduce)').matches) {
                    for (const element of [windowElement, backdrop].filter(Boolean)) {
                        const exit = element.animate([
                            { opacity: getComputedStyle(element).opacity },
                            { opacity: 0 },
                        ], { duration: 150, easing: 'ease-out', fill: 'forwards' })
                        animations.push(exit)
                        owner.defer(() => exit.cancel())
                    }
                    await Promise.all(animations.map(animation => animation.finished.catch(() => {})))
                }
                if (owner.disposed) return
                // Keep ownership during the fade. Native deactivation releases
                // CSS immediately, so it starts only after both surfaces fade.
                modal.style.visibility = 'hidden'
                modal.style.pointerEvents = 'none'
                this.$dispatch('close-modal', { id: modal.dataset.fiModalId })
            } catch {
                for (const animation of animations) animation.cancel()
                if (!owner.disposed) {
                    delete root.dataset.fffImageClosing
                    this.closing = false
                }
            }
        },
        destroy() {
            discardWorkspace()
            for (const url of referenceUrls) URL.revokeObjectURL(url)
            referenceUrls.clear()
            owner.dispose()
            root = null
        },
    }
}
