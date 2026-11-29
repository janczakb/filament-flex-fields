import { documentTransferScheduler } from '../../media/upload/transfer-scheduler.js'

/** No FilePond DOM or library. Livewire remains the temporary upload authority. */
export default function livewireUploadTransport(config) {
    let vm, disposed = false, items = [], admission = Promise.resolve(), generation = 0, initialization = null, admissionEpoch = 0
    let scheduler, unwatch = () => {}, stopPaste = () => {}, sequence = 0, geometryRevision = 0, geometry = null, admissions = 0
    const events = new Map(), pending = new Map()
    const key = {}, options = {
        allowMultiple: !!config.isMultiple, disabled: !!config.isDisabled,
        instantUpload: true, itemInsertLocation: config.shouldAppendFiles ? 'after' : 'before',
    }
    const isAiDraft = value => typeof value === 'string' && value.startsWith('livewire-file:') && value.includes(':fff-ai-')
    const failure = () => Error(config.uploadFailureMessage ?? 'Upload failed')
    const assertActive = () => { if (disposed) throw new DOMException('Upload disposed', 'AbortError') }
    const emit = (name, ...args) => {
        if (disposed) return
        for (const callback of [...events.get(name) ?? []]) callback(...args)
    }
    const itemById = id => items.find(item => item.id === id || item === id)
    const finishState = () => {
        if (!vm.activeUploads) {
            vm.shouldUpdateState = true
            vm.lastState = JSON.stringify(vm.state)
        }
    }
    const server = {
        process(_field, file, metadata, load, error, progress, abort) {
            const fileKey = (metadata.fffEditorReplacement?.fileKey ? 'fff-editor-' : '') + crypto.randomUUID()
            let finished = false
            vm.activeUploads++; vm.shouldUpdateState = false
            const settle = callback => (...args) => {
                if (finished) return
                finished = true; vm.activeUploads--; finishState()
                callback(...args)
            }
            const succeeded = settle(load), failed = settle(error), cancelled = settle(abort)
            try { config.uploadUsing(fileKey, file, () => succeeded(fileKey), failed, progress, cancelled) }
            catch (error) { failed(error) }
            return { abort() {
                if (finished) return
                cancelled()
                try { Promise.resolve(config.cancelUploadUsing(fileKey)).catch(() => {}) } catch { /* Local cancellation still settles. */ }
            } }
        },
    }
    options.server = server

    function createItem(source, metadata = {}, stored = null) {
        const file = stored ? { name: stored.name, type: stored.type, size: stored.size } : source
        const item = { id: `fff-${++sequence}`, source, file, origin: stored ? 3 : 1, status: 2,
            serverId: null, previewUrl: stored?.url ?? null,
            filename: file.name, fileType: file.type, fileSize: file.size,
            getMetadata: name => name === undefined ? { ...metadata } : metadata[name],
            setMetadata(name, value) { metadata[name] = value },
            abortProcessing: () => cancel(item),
        }
        return item
    }

    function validate(file) {
        if (!(file instanceof Blob)) throw failure()
        const bytes = value => value == null ? null : Number.parseFloat(value) * 1024
        const max = bytes(config.maxSize), min = bytes(config.minSize)
        if ((max != null && file.size > max) || (min != null && file.size < min)) throw failure()
        const allowed = config.acceptedFileTypes ?? []
        const extension = file.name?.split('.').pop()?.toLowerCase() ?? ''
        const mime = config.mimeTypeMap?.[extension] || file.type
        if (allowed.length && !allowed.some(type => type === mime || type === `.${extension}`
            || (type.endsWith('/*') && mime?.startsWith(type.slice(0, -1))))) throw failure()
    }

    async function addFile(file, { metadata = {} } = {}) {
        const epoch = admissionEpoch
        const assertAdmission = () => { assertActive(); if (epoch !== admissionEpoch) throw new DOMException('Selection reset', 'AbortError') }
        admissions++
        emit('updatefiles', [...items])
        const add = admission.catch(() => {}).then(async () => {
            assertAdmission()
            if (options.disabled) throw failure()
            validate(file)
            const item = createItem(file, { ...metadata })
            if (options.beforeAddFile && !await options.beforeAddFile(item)) return null
            assertAdmission()
            if (config.automaticallyOpenImageEditorForAspectRatio && file.type?.startsWith('image/')) {
                const { inspectUploadImageDimensions } = await import('./image-transforms.js')
                const size = await inspectUploadImageDimensions(file, { maxPixels: config.imageEditorMaxPixels ?? 16000000 })
                assertAdmission()
                if (Math.abs(size.width / size.height - Number(config.automaticallyOpenImageEditorForAspectRatio)) > .01) {
                    vm.isEditorOpenedForAspectRatio = true
                    await vm.loadEditor(file)
                    return null
                }
            }
            assertAdmission()
            const maximum = options.allowMultiple ? config.maxFiles : 1
            if (maximum != null && items.length >= maximum) {
                if (options.allowMultiple) throw failure()
                await removeFile(items[0].id, { revert: true })
            }
            assertAdmission()
            if (options.itemInsertLocation === 'before') items.unshift(item)
            else items.push(item)
            vm.error = null
            emit('addfilestart', item); emit('addfile', null, item); emit('updatefiles', [...items])
            if (options.instantUpload) void processFile(item.id).catch(() => {})
            return item
        })
        admission = add.finally(() => { admissions--; emit('updatefiles', [...items]) })
        return admission
    }

    async function addFiles(files) {
        const results = await Promise.allSettled(files.map(file => addFile(file)))
        const added = results.filter(result => result.status === 'fulfilled' && result.value).map(result => result.value)
        if (options.itemInsertLocation === 'before') {
            const retained = added.filter(file => items.includes(file))
            items = [...retained, ...items.filter(file => !retained.includes(file))]
            emit('updatefiles', [...items])
        }
        const rejected = results.find(result => result.status === 'rejected')
        if (rejected) throw rejected.reason
        return added
    }

    function processFile(id) {
        const item = itemById(id)
        if (!item || options.disabled || disposed) return Promise.reject(failure())
        if (item.origin === 3 || item.status === 5) return Promise.resolve(item)
        if (pending.has(item.id)) return pending.get(item.id).promise
        const controller = new AbortController()
        const operation = { controller, request: null, settle: null, promise: null }
        item.status = 9
        const task = scheduler.schedule(key, async () => {
            let input = item.file
            if (input.type?.startsWith('image/') && config.shouldTransformImage !== false
                && (config.automaticallyCropImagesAspectRatio || config.automaticallyResizeImagesWidth || config.automaticallyResizeImagesHeight)) {
                const { transformUploadImage } = await import('./image-transforms.js')
                input = await transformUploadImage(input, config, { signal: controller.signal, limits: {
                    maxSourcePixels: config.imageEditorMaxPixels ?? 16000000,
                    maxOutputPixels: config.imageEditorMaxOutputPixels ?? 16000000,
                } })
                validate(input)
            }
            return new Promise((resolve, reject) => {
            if (controller.signal.aborted || disposed) { reject(new DOMException('Upload cancelled', 'AbortError')); return }
            let settled = false
            operation.settle = (error, result) => {
                if (settled) return
                settled = true
                if (error) reject(error)
                else resolve(result)
            }
            item.status = 3; emit('processfilestart', item)
            try {
                operation.request = options.server.process('', input, item.getMetadata(), serverId => {
                    if (controller.signal.aborted || disposed) return
                    item.serverId = serverId; item.status = 5
                    emit('processfile', null, item)
                    operation.settle(null, item)
                }, () => {
                    if (controller.signal.aborted || disposed) return
                    item.status = 6; vm.error = config.uploadFailureMessage
                    emit('error', { main: config.uploadFailureMessage, sub: '' }, item)
                    emit('processfile', failure(), item)
                    operation.settle(failure())
                }, (computable, loaded, total) => {
                    if (!controller.signal.aborted && !disposed && computable && total > 0) emit('processfileprogress', item, Math.max(0, Math.min(1, loaded / total)))
                }, () => { cancel(item) })
                if (controller.signal.aborted) operation.request?.abort()
            } catch (error) {
                item.status = 6; emit('processfile', error, item); operation.settle(error)
            }
            })
        }, { signal: controller.signal, parallel: config.maxParallelUploads ?? 2 })
        operation.promise = task.catch(error => {
            if (!disposed && !controller.signal.aborted && item.status !== 6) {
                item.status = 6; vm.error = config.uploadFailureMessage
                emit('error', { main: vm.error, sub: '' }, item)
                emit('processfile', failure(), item)
            }
            throw error
        }).finally(() => { if (pending.get(item.id) === operation) pending.delete(item.id) })
        pending.set(item.id, operation)
        emit('updatefiles', [...items])
        return operation.promise
    }

    async function cancel(item) {
        const operation = pending.get(item.id)
        if (!operation || operation.controller.signal.aborted) return
        operation.controller.abort()
        item.status = 2
        operation.request?.abort()
        operation.settle?.(new DOMException('Upload cancelled', 'AbortError'))
        await operation.promise.catch(() => {})
        emit('processfileabort', item)
    }

    async function removeFile(id, { revert = false } = {}) {
        const item = itemById(id)
        if (!item) return
        if (options.disabled) throw failure()
        await cancel(item)
        assertActive()
        if (item.origin === 3) {
            const fileKey = vm.uploadedFileIndex[item.source]
            if (isAiDraft(vm.state?.[fileKey])) await config.removeUploadedFileUsing(fileKey)
            else await config.deleteUploadedFileUsing(fileKey)
        }
        else if (revert && item.serverId) await config.removeUploadedFileUsing(item.serverId)
        assertActive()
        items = items.filter(candidate => candidate !== item)
        emit('removefile', null, item); emit('updatefiles', [...items])
    }

    async function setFiles(sources) {
        assertActive()
        const existing = new Map(items.map(item => [item.source, item]))
        const keep = new Set(sources.map(source => source?.source ?? source))
        for (const item of [...items]) if (!keep.has(item.source)) await removeFile(item.id, { revert: true })
        for (const source of sources) {
            const value = source?.source ?? source
            if (existing.has(value)) continue
            if (source?.options?.type === 'local') items.push(createItem(value, source.options.metadata, source.options.file))
            else {
                try { await addFile(value, { metadata: source?.options?.metadata }) }
                catch (error) {
                    if (disposed) throw error
                    vm.error = config.uploadFailureMessage
                    emit('error', { main: vm.error, sub: '' })
                }
            }
        }
        items.sort((a, b) => [...keep].indexOf(a.source) - [...keep].indexOf(b.source))
        emit('updatefiles', [...items])
    }

    const collection = new Proxy({
        kind: 'livewire', getFiles: () => [...items], getFile: itemById,
        addFile, addFiles, removeFile, processFile,
        get isAdmitting() { return admissions > 0 },
        async whenAdmitted() { let pending; do { pending = admission; await pending.catch(() => {}) } while (pending !== admission); assertActive() },
        on(name, callback) { const listeners = events.get(name) ?? new Set(); listeners.add(callback); events.set(name, listeners) },
        off(name, callback) { const listeners = events.get(name); listeners?.delete(callback); if (!listeners?.size) events.delete(name) },
        setOptions(values) { Object.assign(options, values) },
        moveFile(id, index) { const item = itemById(id); if (!item || options.disabled) return; items = items.filter(value => value !== item); items.splice(index, 0, item) },
    }, {
        get(target, property) { if (property === 'files') return items.map(item => item.source); return property in target ? target[property] : options[property] },
        set(target, property, value) {
            if (property === 'files') void setFiles(value).catch(() => { if (!disposed) { vm.error = config.uploadFailureMessage; emit('error', { main: vm.error, sub: '' }) } })
            else options[property] = value
            return true
        },
    })

    return {
        state: config.state, pond: null, error: null, isInitializing: false, isDestroyed: false,
        activeUploads: 0, shouldUpdateState: true, lastState: null, fileKeyIndex: {}, uploadedFileIndex: {},
        async initEditor() {
            const revision = ++geometryRevision
            geometry ??= await import('../editor/geometry.js')
            if (disposed || revision !== geometryRevision || !this.isEditorOpen) return
            const editor = await geometry.mountEditorGeometry(this, config, () => !disposed && revision === geometryRevision)
            if (disposed || revision !== geometryRevision) { editor?.destroy(); return }
            this.editor = editor
        },
        destroyEditor() { ++geometryRevision; this.editor?.destroy(); this.editor = null },
        closeEditor() { this.destroyEditor(); this.isEditorOpen = false; this.isEditorOpenedForAspectRatio = false; this.editingFile = {} },
        getRoundedCanvas(source) { if (!geometry) throw failure(); return geometry.roundedImageCanvas(source) },
        init() {
            if (this.pond) return Promise.resolve()
            if (initialization) return initialization
            vm = this
            initialization = (async () => {
            vm.isInitializing = true
            scheduler = config.scheduler ?? documentTransferScheduler(vm.$el.ownerDocument)
            options.element = vm.$el
            await this.getFiles()
            assertActive()
            vm.pond = collection; vm.lastState = JSON.stringify(vm.state)
            const stop = vm.$watch('state', async () => {
                if (disposed || vm.state === undefined) return
                const next = JSON.stringify(vm.state)
                const reset = next !== vm.lastState && Object.keys(vm.state ?? {}).length === 0
                if (!vm.shouldUpdateState && !reset) return
                const temporary = Object.values(vm.state ?? {}).filter(value => typeof value === 'string' && value.startsWith('livewire-file:'))
                if (temporary.length && !temporary.some(isAiDraft)) { vm.lastState = null; return }
                if (next === vm.lastState) return
                const previous = JSON.parse(vm.lastState ?? '{}') ?? {}
                vm.lastState = next
                const keys = Object.keys(vm.state ?? {})
                if (keys.length && keys.length === Object.keys(previous).length
                    && keys.length === Object.keys(vm.fileKeyIndex).length
                    && keys.every(key => previous[key] === vm.state[key] && vm.fileKeyIndex[key])) {
                    vm.fileKeyIndex = Object.fromEntries(keys.map(key => [key, vm.fileKeyIndex[key]]))
                    const order = config.shouldAppendFiles ? keys : [...keys].reverse()
                    const saved = items.filter(item => item.origin === 3).sort((a, b) => order.indexOf(vm.uploadedFileIndex[a.source]) - order.indexOf(vm.uploadedFileIndex[b.source]))
                    const local = items.filter(item => item.origin !== 3)
                    items = options.itemInsertLocation === 'before' ? [...local, ...saved] : [...saved, ...local]
                    emit('updatefiles', [...items])
                    return
                }
                try {
                    if (Object.keys(vm.state ?? {}).length === 0) {
                        admissionEpoch++
                        // A genuine reset clears local manual files as well as restored files.
                        for (const item of [...items]) await cancel(item)
                        assertActive()
                        items = []
                    }
                    await vm.getFiles(); emit('updatefiles', [...items])
                }
                catch { if (!disposed) vm.error = config.uploadFailureMessage }
            })
            if (typeof stop === 'function') unwatch = stop
            if (config.isPasteable && !config.isDisabled) {
                const root = vm.$el.closest('[data-fff-upload-config]')
                const paste = event => {
                    const files = [...event.clipboardData?.files ?? []]
                    if (!files.length || disposed || options.disabled) return
                    event.preventDefault()
                    void collection.addFiles(files).catch(() => { if (!disposed) { vm.error = config.uploadFailureMessage; emit('error', { main: vm.error, sub: '' }) } })
                }
                root?.addEventListener('paste', paste)
                stopPaste = () => root?.removeEventListener('paste', paste)
            }
            })().finally(() => { initialization = null; vm.isInitializing = false })
            return initialization
        },
        async getFiles() {
            const current = ++generation
            const index = await config.getUploadedFilesUsing()
            assertActive()
            if (current !== generation) return []
            vm.fileKeyIndex = index ?? {}; vm.uploadedFileIndex = {}
            const next = []
            for (const [fileKey, file] of Object.entries(index ?? {})) {
                if (!file) continue
                const source = `fff-stored:${fileKey}`
                vm.uploadedFileIndex[source] = fileKey
                next.push({ source, options: { type: 'local', file, metadata: { openableUrl: file.openableUrl, downloadableUrl: file.downloadableUrl } } })
            }
            if (!config.shouldAppendFiles) next.reverse()
            const bySource = new Map(items.map(item => [item.source, item]))
            const hasEditedDraft = Object.values(vm.state ?? {}).some(isAiDraft)
            const localByKey = hasEditedDraft
                ? new Map(items.filter(item => item.origin !== 3 && item.serverId).map(item => [item.serverId, item]))
                : null
            const unsaved = items.filter(item => item.origin !== 3 && (!item.serverId
                || (!index?.[item.serverId] && (!hasEditedDraft || item.status !== 5 || Object.hasOwn(index, item.serverId)))))
            const stored = next.map(entry => {
                const local = localByKey?.get(vm.uploadedFileIndex[entry.source])
                if (local) return local
                const current = bySource.get(entry.source)
                if (!current) return createItem(entry.source, entry.options.metadata, entry.options.file)
                const file = entry.options.file
                // The stable attachment key survives a conversion or metadata edit.
                // Refresh its authorized presentation without resetting item identity.
                current.file = { name: file.name, type: file.type, size: file.size }
                current.filename = file.name; current.fileType = file.type; current.fileSize = file.size
                current.previewUrl = file.url ?? null
                for (const [name, value] of Object.entries(entry.options.metadata)) current.setMetadata(name, value)
                return current
            })
            items = options.itemInsertLocation === 'before' ? [...unsaved, ...stored] : [...stored, ...unsaved]
            return next
        },
        dispatchFormEvent(name, detail) { this.$el.closest('form')?.dispatchEvent(new CustomEvent(name, { bubbles: true, composed: true, detail })) },
        destroy() {
            disposed = true; generation++; admissionEpoch++; unwatch(); stopPaste()
            this.destroyEditor()
            for (const operation of pending.values()) {
                operation.controller.abort(); operation.request?.abort(); operation.settle?.(new DOMException('Upload disposed', 'AbortError'))
            }
            events.clear(); items = []; this.pond = null; this.isDestroyed = true
        },
    }
}
