const closeDuration = 480
const noticeDuration = 2600

export function createAvatarFeedback(owner, field) {
    let timer
    owner.defer(() => clearTimeout(timer))

    field.avatarRingPhase = () => {
        const file = field.files[0]
        if (file?.failed) return 'failed'
        if (field.avatarSettled !== null && field.avatarSettled === file?.pondId) return 'settling'
        if (field.avatarIsUploading()) return file?.progressVisible ? 'progress' : 'waiting'
        return 'idle'
    }

    function show(notice) {
        clearTimeout(timer)
        field.avatarNotice = notice
        timer = setTimeout(() => { field.avatarNotice = field.avatarSettled = null }, noticeDuration)
    }

    return {
        async discard(file, component) {
            if (component.discardAvatar) await component.discardAvatar(file)
            else await component.pond.removeFile(file.id, { revert: true })
            if (!owner.disposed) field.clearAvatarPendingPreview?.()
        },
        async upload(files, pond) {
            field.avatarSubmitting = true
            try {
                const added = await pond.selectFiles(files)
                if (!added?.[0]) return false
                await pond.whenProcessed(added[0].id)
            } catch (error) {
                if (['upload_cancelled', 'upload_removed'].includes(error.reason)) return false
                throw error
            } finally { if (!owner.disposed) field.avatarSubmitting = false }
        },
        reset() {
            clearTimeout(timer)
            field.avatarNotice = field.avatarSettled = null
        },
        updated(file) {
            if (matchMedia('(prefers-reduced-motion: reduce)').matches) {
                show('updated')
                return
            }
            clearTimeout(timer)
            field.avatarNotice = null
            field.avatarSettled = file.pondId
            timer = setTimeout(() => show('updated'), closeDuration)
        },
        removed() {
            field.avatarSettled = null
            show('removed')
        },
    }
}
