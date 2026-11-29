import { processingStatusCoordinator } from '../../media/upload/processing-status-coordinator.js'

const pending = status => ['queued', 'processing', 'retrying'].includes(status)
const fileVersion = file => JSON.stringify([file.id, file.nativeKey, file.viewerKey,
    file.processingRevision ?? file.correlationId ?? null, file.bytes, file.type, file.name])
const safeUrl = value => {
    if (typeof value !== 'string' || !value || /[\x00-\x20\x7f]/.test(value)) return null
    try { return ['http:', 'https:'].includes(new URL(value, globalThis.location?.href).protocol) ? value : null }
    catch { return null }
}

/** Updates only this owner's presentation. No FilePond state writes or page render/poll. */
export function createProcessingPreviews({ owner, initialFiles = [], request, refresh, getFiles, coordinator, componentKey }) {
    const index = new Map(initialFiles.filter(file => file.nativeKey != null && file.processingStatus != null).map(file => [String(file.nativeKey), {
        version: fileVersion(file),
        url: file.preview, openUrl: file.openUrl, downloadUrl: file.downloadUrl, processingStatus: file.processingStatus, processingError: file.processingError,
    }]))
    let timer = null
    let inFlight = false
    let rounds = 0
    let lastError = null
    const version = () => JSON.stringify(getFiles().filter(file => !file.leaving && pending(file.processingStatus)).map(file => [fileVersion(file), file.processingStatus]))
    const subscription = coordinator?.subscribe({ componentKey,
        pending: () => !owner.disposed && getFiles().some(file => !file.leaving && pending(file.processingStatus)),
        version, receive: files => apply(files), failed: error => { if (!owner.disposed) lastError = error.reason },
    })
    owner.defer(() => { subscription?.dispose(); clearTimeout(timer); index.clear() })

    function decorate(files) {
        return files.map(file => {
            if (file.nativeKey == null) return file
            const update = index.get(String(file.nativeKey))
            if (!update || update.version !== fileVersion(file)) return file
            return { ...file, processingStatus: update.processingStatus, processingError: update.processingError,
                preview: file.preview && update.url ? update.url : file.preview,
                openUrl: update.openUrl, downloadUrl: update.downloadUrl }
        })
    }

    function schedule() {
        if (subscription) { subscription.schedule(); return }
        if (owner.disposed || timer !== null || inFlight || !getFiles().some(file => !file.leaving && pending(file.processingStatus))) return
        timer = setTimeout(() => { timer = null; void poll() }, Math.min(30000, 1500 * (1 + Math.floor(rounds / 20))))
    }

    async function poll() {
        if (owner.disposed || inFlight) return
        if (globalThis.document?.visibilityState === 'hidden') { schedule(); return }
        inFlight = true
        const before = version()
        try {
            const files = await request()
            if (owner.disposed || before !== version()) return
            apply(files)
        } catch { /* A transport failure is not an image conversion failure; retry with backoff. */ }
        finally { inFlight = false; rounds++; schedule() }
    }

    function apply(files) {
        if (owner.disposed) return
        const current = new Map(getFiles().filter(file => file.nativeKey != null).map(file => [String(file.nativeKey), file]))
        for (const [key, file] of Object.entries(files ?? {})) {
            const local = current.get(String(key))
            if (!file || typeof file !== 'object' || !local) continue
            const revision = file.processingRevision ?? file.correlationId
            const localRevision = local.processingRevision ?? local.correlationId
            if (revision != null && localRevision != null && revision !== localRevision) continue
            index.set(String(key), { version: fileVersion(local), url: safeUrl(file.url),
                openUrl: safeUrl(file.openableUrl), downloadUrl: safeUrl(file.downloadableUrl),
                processingStatus: file.processingStatus, processingError: file.processingError })
        }
        for (const key of index.keys()) if (!current.has(key)) index.delete(key)
        lastError = null
        refresh(decorate(getFiles()))
    }

    return { decorate, schedule, get lastError() { return lastError } }
}

export function bindProcessingPreviews(owner, vm, config) {
    return createProcessingPreviews({ owner, initialFiles: vm.files,
        coordinator: processingStatusCoordinator(vm.$wire, vm.$el?.ownerDocument ?? globalThis.document),
        componentKey: config.schemaComponentKey,
        getFiles: () => vm.files,
        request: () => vm.$wire.callSchemaComponentMethod(config.schemaComponentKey, 'getMediaProcessingFiles'),
        refresh: files => { if (!owner.disposed) vm.files = files },
    })
}
