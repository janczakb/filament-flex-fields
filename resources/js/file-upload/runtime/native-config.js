/** Bind compact server settings to this field's Livewire owner once. */
export function bindNativeUploadConfig(config, wire) {
    if (!config.schemaComponentKey || !config.statePath) return config
    const { schemaComponentKey: key, statePath } = config
    let initial = config.initialIndex
    const call = (method, args) => wire.callSchemaComponentMethod(key, method, args)

    return {
        cancelUploadUsing: fileKey => wire.cancelUpload(`${statePath}.${fileKey}`),
        deleteUploadedFileUsing: fileKey => call('deleteUploadedFile', { fileKey }),
        removeUploadedFileUsing: fileKey => call('removeUploadedFile', { fileKey }),
        reorderUploadedFilesUsing: fileKeys => call('reorderUploadedFiles', { fileKeys }),
        getUploadedFilesUsing: async () => {
            if (initial !== null && initial !== undefined) {
                const files = initial
                initial = null
                return files
            }
            return globalThis.Livewire.fireAction(wire.__instance, 'callSchemaComponentMethod', [key, 'getUploadedFiles'], { async: true })
        },
        uploadUsing: (fileKey, file, success, error, progress, cancelled) => wire.upload(
            `${statePath}.${fileKey}`, file, () => success(fileKey), error,
            event => progress(true, event.detail.progress, 100),
            cancelled,
        ),
        getImageEditorSourceUsing: fileKey => call('getImageEditorSource', { fileKey }),
        captureImageEditorFileUsing: fileKey => call('captureImageEditorFile', { fileKey }),
        completeImageEditorReplacementUsing: (fileKey, replacedKey, metadata) => call('completeImageEditorReplacement', { fileKey, replacedKey, metadata }),
        reconcileImageEditorReplacementUsing: (fileKey, replacedKey) => call('reconcileImageEditorReplacement', { fileKey, replacedKey }),
        ...config,
    }
}
