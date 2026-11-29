import createFileUpload from '../file-upload/runtime/controller.js'
import { prepareUploadRow, resolveUploadRenderConfig } from '../file-upload/runtime/render-transport.js'

export default function flexFileUpload(config, root) {
    let failure
    try { config = resolveUploadRenderConfig(config, root, false, true) } catch (error) { failure = error }
    const runtime = createFileUpload(config)
    const initialize = runtime.init
    runtime.init = function () {
        if (failure) throw failure
        prepareUploadRow(this.$el)
        return initialize.call(this)
    }
    return runtime
}
