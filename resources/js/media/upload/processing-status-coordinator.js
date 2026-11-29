import { getRuntimeState } from '../../runtime/runtime-state.js'

const identity = key => typeof key === 'string' && key.length > 0 && key.length <= 2048 && !/[\x00-\x1f\x7f]/.test(key)
const failure = reason => Object.assign(Error('Media processing status is unavailable.'), { reason })

/** Shared request scheduling only. Each subscription retains its own version and presentation. */
export function createProcessingStatusCoordinator({ request, document, interval = 1500, maxBatch = 100, maxConsumers = 4096,
    timeout = 30000, now = () => Date.now(), setTimer = setTimeout, clearTimer = clearTimeout } = {}) {
    if (typeof request !== 'function' || !Number.isInteger(maxBatch) || maxBatch < 1 || maxBatch > 100
        || !Number.isInteger(maxConsumers) || maxConsumers < 1 || maxConsumers > 4096
        || !Number.isFinite(interval) || interval < 1 || interval > 30000
        || !Number.isFinite(timeout) || timeout < 1 || timeout > 120000) throw failure('invalid_configuration')
    const consumers = new Map()
    let timer = null, timerDue = null, inFlight = false, transportPending = false, cancelWait = null, visibilityListening = false
    const needsUpdate = entry => {
        if (!consumers.has(entry.token)) return false
        try { return entry.pending() === true } catch { return false }
    }
    const active = () => [...consumers.values()].filter(needsUpdate)
    const delay = rounds => Math.min(30000, interval * (1 + Math.floor(rounds / 20)))
    const stopTimer = () => { if (timer !== null) clearTimer(timer); timer = timerDue = null }
    const setVisibility = enabled => {
        if (visibilityListening === enabled) return
        visibilityListening = enabled
        if (enabled) document?.addEventListener?.('visibilitychange', visibilityChanged)
        else document?.removeEventListener?.('visibilitychange', visibilityChanged)
    }
    function visibilityChanged() {
        stopTimer()
        if (document?.visibilityState !== 'hidden') for (const entry of active()) entry.due = now()
        schedule()
    }
    function schedule() {
        const entries = active()
        setVisibility(entries.length > 0)
        if (!entries.length) { stopTimer(); cancelWait?.(); return }
        if (inFlight || transportPending) return
        const due = document?.visibilityState === 'hidden' ? now() + 30000 : Math.min(...entries.map(entry => entry.due))
        if (timer !== null && timerDue <= due) return
        stopTimer(); timerDue = due
        timer = setTimer(() => { timer = timerDue = null; void poll() }, Math.max(0, due - now()))
    }
    function boundedRequest(keys) {
        return new Promise((resolve, reject) => {
            let settled = false, deadline
            const settle = (error, result) => {
                if (settled) return
                settled = true; clearTimer(deadline); cancelWait = null
                error ? reject(error) : resolve(result)
            }
            cancelWait = () => settle(failure('processing_status_cancelled'))
            deadline = setTimer(() => settle(failure('processing_status_timeout')), timeout)
            transportPending = true
            // Native Livewire requests cannot be aborted independently. Never stack another
            // transport request behind a timed-out or disposed subscriber's pending request.
            Promise.resolve().then(() => settled ? null : request(keys)).then(
                result => { transportPending = false; settle(null, result); schedule() },
                error => { transportPending = false; settle(error); schedule() },
            )
        })
    }
    async function poll() {
        if (inFlight) return
        if (document?.visibilityState === 'hidden') { schedule(); return }
        const entries = active().filter(entry => entry.due <= now())
        if (!entries.length) { schedule(); return }
        inFlight = true
        try {
            const groups = new Map()
            for (const entry of entries) {
                try {
                    const group = groups.get(entry.componentKey) ?? []
                    group.push({ entry, version: entry.version() }); groups.set(entry.componentKey, group)
                } catch { entry.due = now() + delay(++entry.rounds) }
            }
            const keys = [...groups.keys()]
            for (let offset = 0; offset < keys.length; offset += maxBatch) {
                const batch = keys.slice(offset, offset + maxBatch).filter(key => groups.get(key).some(({ entry }) => needsUpdate(entry)))
                if (!batch.length) continue
                if (transportPending) break
                let result, error
                try { result = await boundedRequest(batch) } catch (failed) { error = failed }
                for (const key of batch) for (const { entry, version } of groups.get(key)) {
                    if (!consumers.has(entry.token)) continue
                    entry.rounds++; entry.due = now() + delay(entry.rounds)
                    try {
                        if (!needsUpdate(entry) || entry.version() !== version) continue
                        const payload = result?.[key]
                        const reason = error?.reason ?? (error ? 'processing_status_unavailable' : payload?.error)
                        if (reason || !payload || !payload.files || typeof payload.files !== 'object') {
                            entry.failed?.(failure(reason ?? 'processing_status_unavailable'))
                        } else entry.receive(payload.files)
                    } catch { /* One custom subscriber cannot stop another field's authorized status. */ }
                }
            }
        } finally { inFlight = false; schedule() }
    }
    return {
        subscribe({ componentKey, pending, version, receive, failed }) {
            if (!identity(componentKey) || typeof pending !== 'function' || typeof version !== 'function'
                || typeof receive !== 'function' || consumers.size >= maxConsumers) throw failure('processing_status_budget_exceeded')
            const entry = { token: {}, componentKey, pending, version, receive, failed, rounds: 0, due: now() + interval }
            consumers.set(entry.token, entry)
            let removed = false
            return {
                schedule,
                dispose() { if (removed) return; removed = true; consumers.delete(entry.token); schedule() },
            }
        },
        snapshot: () => ({ consumers: consumers.size, scheduled: timer !== null, inFlight, transportPending }),
    }
}

/** A native Livewire owner never shares authorization or schema keys with another component. */
export function processingStatusCoordinator(wire, document) {
    const owner = wire?.__instance ?? wire
    if (!document || !owner || !['object', 'function'].includes(typeof owner)) throw failure('invalid_configuration')
    const state = getRuntimeState()
    state.mediaProcessingCoordinators ??= new WeakMap()
    let owners = state.mediaProcessingCoordinators.get(document)
    if (!owners) { owners = new WeakMap(); state.mediaProcessingCoordinators.set(document, owners) }
    let coordinator = owners.get(owner)
    if (!coordinator) {
        coordinator = createProcessingStatusCoordinator({ document,
            request: componentKeys => wire.callSchemaComponentMethod(componentKeys[0], 'getMediaProcessingBatch', { componentKeys }),
        })
        owners.set(owner, coordinator)
    }
    return coordinator
}
