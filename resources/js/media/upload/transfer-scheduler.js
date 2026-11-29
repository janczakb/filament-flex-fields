import { getRuntimeState } from '../../runtime/runtime-state.js'

/** A page-wide byte-transfer budget, with round-robin field ownership. */
export function createTransferScheduler(limit = 4, maxQueued = 4096) {
    if (!Number.isInteger(limit) || limit < 1 || limit > 32 || !Number.isInteger(maxQueued) || maxQueued < 1 || maxQueued > 16384) throw Error('Invalid upload queue limits.')
    const queues = new Map(), active = new Map()
    let running = 0, queued = 0
    const aborted = () => new DOMException('Upload cancelled', 'AbortError')
    function drain() {
        while (running < limit) {
            const next = [...queues].find(([key, queue]) => queue.length && (active.get(key) ?? 0) < queue[0].parallel)
            if (!next) return
            const [key, queue] = next, job = queue.shift()
            queued--
            queues.delete(key)
            if (queue.length) queues.set(key, queue)
            job.signal?.removeEventListener('abort', job.cancel)
            if (job.signal?.aborted) { job.reject(aborted()); continue }
            running++; active.set(key, (active.get(key) ?? 0) + 1)
            Promise.resolve().then(() => {
                if (job.signal?.aborted) throw aborted()
                return job.run()
            }).then(job.resolve, job.reject).finally(() => {
                running--
                const remaining = (active.get(key) ?? 1) - 1
                if (remaining) active.set(key, remaining)
                else active.delete(key)
                drain()
            })
        }
    }
    return {
        schedule(key, run, { signal, parallel = 2 } = {}) {
            if (!Number.isInteger(parallel) || parallel < 1) return Promise.reject(Error('Invalid upload concurrency.'))
            if (signal?.aborted) return Promise.reject(aborted())
            if (queued >= maxQueued) return Promise.reject(Error('Upload queue capacity exceeded.'))
            return new Promise((resolve, reject) => {
                const job = { run, resolve, reject, signal, parallel: Math.max(1, Math.min(limit, parallel)), cancel: null }
                job.cancel = () => {
                    const queue = queues.get(key)
                    const index = queue?.indexOf(job) ?? -1
                    if (index < 0) return
                    queue.splice(index, 1); queued--
                    if (!queue.length) queues.delete(key)
                    reject(aborted())
                    drain()
                }
                signal?.addEventListener('abort', job.cancel, { once: true })
                const queue = queues.get(key) ?? []
                queue.push(job); queued++; queues.set(key, queue)
                drain()
            })
        },
        snapshot: () => ({ running, queued, owners: queues.size }),
    }
}

export function documentTransferScheduler(document) {
    const state = getRuntimeState()
    state.uploadTransferSchedulers ??= new WeakMap()
    let scheduler = state.uploadTransferSchedulers.get(document)
    if (!scheduler) { scheduler = createTransferScheduler(); state.uploadTransferSchedulers.set(document, scheduler) }
    return scheduler
}
