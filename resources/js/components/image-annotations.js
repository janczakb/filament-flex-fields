import { loadCanvas } from '../media/canvas/load-sdk.js'

const disabledPanels = ['bookmarks', 'signatures']

function skipHiddenPanels(shadow, signal) {
    shadow?.addEventListener('keydown', event => {
        if (!['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) return
        const menu = event.target.closest?.('[role="menu"]')
        if (!menu?.querySelector('[data-key="bookmarks"], [data-key="signatures"]')) return
        const items = [...menu.querySelectorAll('[role="menuitemradio"]')]
            .filter(item => !disabledPanels.includes(item.dataset.key) && item.getAttribute('aria-disabled') !== 'true')
        if (!items.length) return
        const current = items.indexOf(shadow.activeElement)
        const next = {
            Home: 0,
            End: items.length - 1,
            ArrowDown: (current + 1) % items.length,
            ArrowUp: current > 0 ? current - 1 : items.length - 1,
        }[event.key]
        event.preventDefault()
        event.stopPropagation()
        items[next].focus()
    }, { capture: true, signal })
}

/** Filament owns the action and authorization. Canvas owns the complete viewer. */
export default function imageAnnotations(data) {
    const lifetime = new AbortController()
    let revision = data.revision
    let pending
    let conflict = false
    let replaced = false
    let viewer
    let themeObserver

    return {
        async init() {
            const action = (name, args) => this.$wire.mountAction(name, { ...args, ticket: data.ticket }, {
                schemaComponent: this.$root.dataset.fffAnnotations,
            })
            const source = data.mediaType === 'pdf'
                ? { kind: 'pdf', source: data.url, pdf: data.pdfOptions }
                : { kind: 'image', url: data.url }
            const { theme = 'auto', ...toolbar } = data.profile.toolbar ?? {}
            const currentTheme = () => theme === 'auto' ? (this.$el.closest('.dark') ? 'dark' : 'light') : theme

            this.$el.addEventListener('keydown', event => {
                if (event.key === 'Escape') event.stopPropagation()
            }, { signal: lifetime.signal })

            try {
                const { sdk, assetBaseUrl } = await loadCanvas(data.sdkStyleBaseUrl, lifetime.signal)
                lifetime.signal.throwIfAborted()
                const sidebarItems = sdk.annotationSidebarItems?.filter(item => !disabledPanels.includes(item))
                viewer = await sdk.mountCanvas(this.$refs.viewer, {
                    source,
                    assetBaseUrl,
                    ...(!sidebarItems ? { styleSheets: [this.$el.dataset.fffCanvasStyles] } : {}),
                    name: data.name,
                    profile: data.profile,
                    toolbar: {
                        ...toolbar,
                        items: (toolbar.items ?? sdk.annotationToolbarItems).filter(item => item !== 'print' && item !== 'download'),
                        tools: (toolbar.tools ?? data.profile.tools).filter(tool => tool !== 'signature'),
                        ...(sidebarItems ? { sidebarItems } : {}),
                    },
                    theme: currentTheme(),
                    annotations: data.shapes,
                    locale: data.locale,
                    signal: lifetime.signal,
                    preserveAnnotations: data.preservePdfAnnotations,
                    maxPdfOutputBytes: data.pdfEditorMaxBytes ?? undefined,
                    onClose: () => replaced ? this.$wire.unmountAction(false) : action('closeCanvas', {}),
                    saveAnnotations: async (shapes, signal) => {
                        if (conflict) throw new Error(data.labels.conflict)
                        const snapshot = JSON.stringify(shapes)
                        if (pending?.snapshot !== snapshot) pending = { snapshot, id: crypto.randomUUID() }
                        const result = await action('saveImageAnnotations', { shapes, revision, operation: pending.id })
                        signal.throwIfAborted()
                        if (!Number.isInteger(result?.revision)) {
                            conflict = !!result?.conflict
                            throw new Error(result?.error ?? data.labels.save_failed)
                        }
                        revision = result.revision
                        pending = undefined
                    },
                    pdfOperations: data.pdfEditorMaxBytes ? ['pages'] : [],
                    replacePdf: data.pdfEditorMaxBytes ? async ({ bytes, plan, sourcePages, signal }) => {
                        const blob = new Blob([bytes], { type: 'application/pdf' })
                        const pdf = await new Promise((resolve, reject) => {
                            const reader = new FileReader()
                            reader.onload = () => resolve(String(reader.result).split(',')[1])
                            reader.onerror = () => reject(reader.error)
                            reader.readAsDataURL(blob)
                        })
                        signal.throwIfAborted()
                        const result = await action('replaceEditedPdf', { pdf, pages: plan, sourcePages })
                        signal.throwIfAborted()
                        if (result?.saved !== true) throw new Error(result?.error ?? data.labels.pdf_editor_save_failed)
                        replaced = true
                    } : undefined,
                    closeAfterPdfReplacement: true,
                })
                lifetime.signal.throwIfAborted()
                if (!sidebarItems) skipHiddenPanels(viewer.element.shadowRoot, lifetime.signal)
                if (theme === 'auto') {
                    themeObserver = new MutationObserver(() => viewer?.setTheme(currentTheme()))
                    themeObserver.observe(this.$el.ownerDocument.documentElement, { attributes: true, attributeFilter: ['class'] })
                    viewer.setTheme(currentTheme())
                }
            } catch {
                if (lifetime.signal.aborted) return
                const message = document.createElement('p')
                message.role = 'status'
                message.textContent = data.labels[data.mediaType === 'pdf' ? 'pdf_failed' : 'image_failed']
                const close = document.createElement('button')
                close.type = 'button'
                close.textContent = data.labels.close
                close.onclick = () => action('closeCanvas', {})
                this.$refs.viewer.replaceChildren(message, close)
            }
        },

        destroy() {
            lifetime.abort()
            themeObserver?.disconnect()
            viewer?.destroy()
        },
    }
}
