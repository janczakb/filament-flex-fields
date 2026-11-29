const failed = (reason, retryable = true) => Object.assign(new Error('Upload request could not finish.'), { reason, retryable })
const aborted = () => new DOMException('Upload request cancelled.', 'AbortError')

/** Bounded byte transport only. Callers validate HTTP/protocol responses themselves. */
export function requestUploadBytes({ url, method, headers = {}, body = null, signal, onProgress,
    timeoutMs = 30000, credentials = 'same-origin', allowCrossOrigin = false } = {}) {
    let target, normalizedHeaders
    try {
        const base = globalThis.location?.href ?? 'http://localhost/'
        target = new URL(url, base)
        const sameOrigin = target.origin === new URL(base).origin
        if (typeof url !== 'string' || url.length > 8192 || /[\x00-\x20\x7f]/.test(url)
            || target.username || target.password || target.hash
            || !['http:', 'https:'].includes(target.protocol)
            || (!sameOrigin && (!allowCrossOrigin || target.protocol !== 'https:' || credentials !== 'omit'))
            || !['same-origin', 'omit'].includes(credentials)
            || !['HEAD', 'PATCH', 'DELETE', 'PUT', 'OPTIONS'].includes(method)
            || !Number.isInteger(timeoutMs) || timeoutMs < 1 || timeoutMs > 3600000) throw Error()
        normalizedHeaders = new Headers(headers)
    } catch { return Promise.reject(failed('byte_request_invalid_configuration', false)) }
    if (signal?.aborted) return Promise.reject(aborted())
    // XHR cannot omit cookies on a same-origin request. Fetch preserves that explicit guarantee.
    const sameOrigin = target.origin === new URL(globalThis.location?.href ?? 'http://localhost/').origin
    if (typeof globalThis.XMLHttpRequest !== 'function' || (credentials === 'omit' && sameOrigin)) {
        return fetchBytes({ url: target.href, method, headers: normalizedHeaders, body, signal, onProgress, timeoutMs, credentials })
    }
    return new Promise((resolve, reject) => {
        const xhr = new XMLHttpRequest()
        let settled = false
        const settle = (error, result) => {
            if (settled) return
            settled = true; signal?.removeEventListener('abort', cancel)
            xhr.onload = xhr.onerror = xhr.onabort = xhr.ontimeout = xhr.onprogress = null
            if (xhr.upload) xhr.upload.onprogress = null
            error ? reject(error) : resolve(result)
        }
        const cancel = () => { xhr.abort(); settle(aborted()) }
        try {
            xhr.open(method, target.href, true)
            xhr.timeout = timeoutMs; xhr.withCredentials = false; xhr.responseType = 'blob'
            for (const [key, value] of normalizedHeaders) xhr.setRequestHeader(key, value)
            if (xhr.upload) xhr.upload.onprogress = event => {
                if (!settled && !signal?.aborted) try { onProgress?.(event.loaded) } catch { /* Presentation cannot break transport. */ }
            }
            xhr.onload = () => {
                try {
                    if ((xhr.response?.size ?? 0) > 65536) { settle(failed('byte_request_response_too_large', false)); return }
                    const responseHeaders = new Headers()
                    for (const line of xhr.getAllResponseHeaders().split(/\r?\n/)) {
                        const colon = line.indexOf(':')
                        if (colon > 0) responseHeaders.append(line.slice(0, colon).trim(), line.slice(colon + 1).trim())
                    }
                    settle(null, { status: xhr.status, headers: responseHeaders })
                } catch { settle(failed('byte_request_invalid_response', false)) }
            }
            xhr.onerror = () => settle(failed('byte_request_network'))
            xhr.ontimeout = () => settle(failed('byte_request_timeout'))
            xhr.onabort = () => settle(aborted())
            xhr.onprogress = event => {
                if (event.loaded <= 65536) return
                settle(failed('byte_request_response_too_large', false)); xhr.abort()
            }
            signal?.addEventListener('abort', cancel, { once: true })
            if (signal?.aborted) { cancel(); return }
            xhr.send(body)
        } catch { settle(failed('byte_request_invalid_configuration', false)) }
    })
}

async function fetchBytes({ url, method, headers, body, signal, onProgress, timeoutMs, credentials }) {
    const controller = new AbortController()
    let timedOut = false
    const cancel = () => controller.abort()
    const timeout = setTimeout(() => { timedOut = true; controller.abort() }, timeoutMs)
    signal?.addEventListener('abort', cancel, { once: true })
    if (signal?.aborted) cancel()
    try {
        const response = await fetch(url, { method, headers, body, signal: controller.signal, credentials, redirect: 'error', cache: 'no-store' })
        if (controller.signal.aborted) throw aborted()
        try { onProgress?.(body?.size ?? 0) } catch { /* Presentation cannot break transport. */ }
        await response.body?.cancel()
        return { status: response.status, headers: response.headers }
    } catch (error) {
        if (signal?.aborted) throw aborted()
        if (timedOut) throw failed('byte_request_timeout')
        if (error?.reason) throw error
        throw failed('byte_request_network')
    } finally { clearTimeout(timeout); signal?.removeEventListener('abort', cancel) }
}
