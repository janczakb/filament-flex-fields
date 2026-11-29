const releases = new Map()
const latestBase = 'https://cdn.jsdelivr.net/npm/@useflex/canvas@latest/dist/browser/'
const latestMetadata = 'https://data.jsdelivr.com/v1/packages/npm/@useflex/canvas/resolved?specifier=latest'

/** Resolve the current tag before mounting; the workspace then uses one concrete release. */
export async function resolveCanvasRelease(base, fetcher = globalThis.fetch) {
    const url = new URL(base, globalThis.location?.href)
    if (!url.pathname.endsWith('/')) url.pathname += '/'
    if (url.href !== latestBase) return url.href
    const response = await fetcher(latestMetadata, { credentials: 'omit', cache: 'no-cache', signal: AbortSignal.timeout(15000) })
    if (!response.ok) throw new Error('Canvas release is unavailable.')
    const { version } = await response.json()
    if (typeof version !== 'string' || !/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/.test(version)) throw new Error('Invalid Canvas release.')
    return latestBase.replace('@latest/', `@${version}/`)
}

/** Shared imports contain code only; documents, saves and workers belong to each mounted owner. */
export function loadCanvas(base, signal) {
    signal.throwIfAborted()
    let flight = releases.get(base)
    if (!flight) {
        flight = resolveCanvasRelease(base).then(async assetBaseUrl => {
            const sdk = await import(assetBaseUrl + 'index.js')
            if (typeof sdk.mountCanvas !== 'function') throw new Error('Invalid Canvas module.')
            return { sdk, assetBaseUrl }
        })
        releases.set(base, flight)
        const release = () => { if (releases.get(base) === flight) releases.delete(base) }
        flight.then(release, release)
    }
    return new Promise((resolve, reject) => {
        const abort = () => { clearTimeout(timeout); reject(signal.reason) }
        const timeout = setTimeout(() => {
            if (releases.get(base) === flight) releases.delete(base)
            signal.removeEventListener('abort', abort)
            reject(new Error('Canvas loading timed out.'))
        }, 30000)
        signal.addEventListener('abort', abort, { once: true })
        flight.then(value => { signal.throwIfAborted(); return value }).then(resolve, reject).finally(() => {
            clearTimeout(timeout); signal.removeEventListener('abort', abort)
        })
    })
}
