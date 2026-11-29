import { createMediaOwner } from '../../media/lifecycle/owner.js'
import { publishOwnerData } from '../../runtime/alpine/owner-data.js'
import { bindNativeUploadConfig } from './native-config.js'
import { resolveUploadRenderConfig } from './render-transport.js'

/** FLEX owns transfers; Livewire supplies its public temporary-upload API. */
export default function fileUploadTransport(config) {
    const owner = createMediaOwner()
    let native = null
    let initialization = null

    return {
        state: config.state, pond: null, error: null, isInitializing: false,
        init() {
            if (native) return Promise.resolve(native.init.call(this)).then(() => {
                owner.assertActive()
                this.$dispatch?.('register-file-pond', { component: this, pond: this.pond, ready: !!this.pond && !this.isInitializing })
            })
            initialization ??= (async () => {
                config = bindNativeUploadConfig(resolveUploadRenderConfig(config, this.$el, true, true), this.$wire)
                const module = await import('./livewire-transport.js')
                owner.assertActive()
                native = module.default(config)
                const additions = Object.fromEntries(Object.entries(native).filter(([key]) =>
                    !['state', 'init', 'destroy'].includes(key)))
                publishOwnerData(this, additions)
                await native.init.call(this)
                owner.assertActive()
                this.$dispatch?.('register-file-pond', { component: this, pond: this.pond, ready: !!this.pond && !this.isInitializing })
            })().catch(error => {
                initialization = null; this.isInitializing = false
                this.$dispatch?.('register-file-pond', { component: this, pond: null, ready: false, error: this.error })
                throw error
            })
            return initialization
        },
        destroy() {
            this.$dispatch?.('register-file-pond', { component: this, pond: null, ready: false })
            owner.dispose()
            native?.destroy.call(this)
        },
    }
}
