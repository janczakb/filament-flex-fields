import { execFileSync } from 'node:child_process'

export function isStartupLivewireUpdate(request, url) {
    return request.method === 'POST' && /^\/livewire-[a-z0-9]+\/update$/.test(url.pathname)
}

export function forwardStartupLivewireRequest(request, response, { php, fixture, directory, cwd, origin, errors }) {
    const chunks = []
    let bytes = 0
    request.on('data', chunk => {
        bytes += chunk.length
        if (bytes > 2 * 1024 * 1024) {
            errors.push('Livewire fixture request exceeded its body limit.')
            request.destroy()
            return
        }
        chunks.push(chunk)
    })
    request.on('end', () => {
        try {
            const cookies = Object.fromEntries((request.headers.cookie ?? '').split(';')
                .filter(value => value.includes('=')).map(value => {
                    const separator = value.indexOf('=')
                    return [value.slice(0, separator).trim(), decodeURIComponent(value.slice(separator + 1))]
                }))
            const raw = execFileSync(php, [fixture, 'dynamic', directory, 'request'], {
                cwd, env: { ...process.env, FFF_STARTUP_ORIGIN: origin },
                input: JSON.stringify({
                    uri: new URL(request.url, origin).pathname,
                    body: Buffer.concat(chunks).toString('utf8'),
                    cookies,
                    fetchSite: request.headers['sec-fetch-site'] ?? '',
                    csrfToken: request.headers['x-csrf-token'] ?? '',
                    xsrfToken: request.headers['x-xsrf-token'] ?? '',
                }),
                encoding: 'utf8', timeout: 30000, maxBuffer: 8 * 1024 * 1024,
                stdio: ['pipe', 'pipe', 'inherit'],
            })
            const result = JSON.parse(raw)
            if (result.status !== 200) errors.push('Livewire fixture returned HTTP ' + result.status)
            response.writeHead(result.status, { 'Content-Type': 'application/json' })
            response.end(result.body)
        } catch (error) {
            errors.push('Livewire fixture request failed: ' + error.message)
            response.writeHead(500, { 'Content-Type': 'application/json' })
            response.end('{}')
        }
    })
}
