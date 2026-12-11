/** Track current requests across Livewire navigation, whose original load state stays reached. */
export function trackNativeRequests(page, { timeout = 20000 } = {}) {
    const pending = new Map(), waiters = new Set()
    const started = request => pending.set(request, null)
    const received = response => {
        const request = response.request()
        if (pending.has(request)) pending.set(request, response.status())
    }
    const settled = request => {
        pending.delete(request)
        for (const check of [...waiters]) check()
    }
    page.on('request', started)
    page.on('response', received)
    page.on('requestfinished', settled)
    page.on('requestfailed', settled)
    return {
        async drain() {
            await page.waitForLoadState('load')
            if (!pending.size) return
            await new Promise((resolve, reject) => {
                let timer
                const cleanup = () => { clearTimeout(timer); waiters.delete(check) }
                const check = () => { if (!pending.size) { cleanup(); resolve() } }
                waiters.add(check)
                timer = setTimeout(() => {
                    cleanup()
                    const details = [...pending].map(([request, status]) =>
                        `${request.method()} ${request.url()} (${status === null ? 'waiting for response headers' : `HTTP ${status}, waiting for body completion`})`)
                    reject(new Error('Native fixture requests did not settle: ' + details.join(', ')))
                }, timeout)
                check()
            })
        },
        dispose() {
            page.off('request', started)
            page.off('response', received)
            page.off('requestfinished', settled)
            page.off('requestfailed', settled)
        },
    }
}
