/** Queued, uploading and failed rows reserve slots until removed; single files retain replacement. */
export function canAddUploadFiles(config,files) {
    if (config.isDisabled) return false
    if (!config.isMultiple || config.maxFiles == null) return true
    return files.filter(file=>!file.leaving).length < config.maxFiles
}
