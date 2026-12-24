import { onMounted, onUnmounted, ref, shallowRef } from 'vue'
import workerPath from './databaseWorkshop.worker.js?worker&url'
import { openWorkshopStorage, readWorkshopSnapshot, saveWorkshopSnapshot } from './databaseWorkshopStorage'

function equalBytes(previous, next) {
    return previous?.length === next.length && previous.every((byte, index) => byte === next[index])
}

export function useDatabaseWorkshop(account) {
    const workspace = shallowRef({ objects: [], table: null })
    const queryResult = shallowRef(null)
    const bytes = shallowRef(null)
    const ready = ref(false)
    const busy = ref(false)
    const executing = ref(false)
    const error = ref('')
    const status = ref('')
    const unsaved = ref(false)
    let storage
    let revision = 0
    let worker
    let pending
    let closed = false
    let bootstrapWorker = false

    function stopWorker(message) {
        worker?.terminate()
        worker = undefined
        pending?.(message)
    }

    function workerRequest(request) {
        const moduleUrl = new URL(workerPath, import.meta.url)
        if (!worker) {
            bootstrapWorker = import.meta.env.DEV && moduleUrl.origin !== location.origin
            worker = new Worker(bootstrapWorker ? '/database-workshop-dev-worker.js' : moduleUrl, { type: 'module' })
        }
        return new Promise((resolve, reject) => {
            const timeout = setTimeout(() => stopWorker('Die Abfrage dauerte zu lange. Die Datenbank blieb beim vorherigen Stand.'), 15_000)
            function complete(result, reason) {
                clearTimeout(timeout)
                pending = undefined
                if (reason) reject(new Error(reason))
                else resolve(result)
            }
            pending = reason => complete(null, reason)
            worker.onmessage = ({ data }) => complete(data, data.error)
            worker.onerror = () => stopWorker('SQLite konnte im Browser nicht ausgeführt werden.')
            worker.onmessageerror = () => stopWorker('Das SQLite-Ergebnis konnte nicht übertragen werden.')
            try {
                worker.postMessage(bootstrapWorker ? { workshopModule: moduleUrl.href, request } : request)
                bootstrapWorker = false
            } catch {
                stopWorker('Die Abfrage konnte nicht an SQLite übergeben werden.')
            }
        })
    }

    async function reloadLatestWorkspace(table = workspace.value.table?.name) {
        const latest = await readWorkshopSnapshot(storage, account)
        const restored = latest.bytes ? (await workerRequest({ action: 'inspect', bytes: latest.bytes, table })).workspace
            : { objects: [], table: null }
        revision = latest.revision
        bytes.value = latest.bytes
        workspace.value = restored
        unsaved.value = false
        queryResult.value = null
    }

    async function removeFestivalExample() {
        let nextRevision
        try {
            nextRevision = await saveWorkshopSnapshot(storage, account, revision, null)
        } catch {
            error.value = 'Die Beispieldatenbank konnte nicht entfernt werden. Der gespeicherte Stand blieb erhalten.'
            return false
        }

        if (nextRevision === null) {
            await reloadLatestWorkspace()
            return true
        }

        revision = nextRevision
        bytes.value = null
        workspace.value = { objects: [], table: null }
        queryResult.value = null
        unsaved.value = false
        status.value = 'Die mitgelieferte Beispieldatenbank wurde entfernt.'
        return true
    }

    async function perform(action, input = {}, message = '') {
        if (busy.value || closed) return false
        busy.value = true
        executing.value = action === 'sql'
        error.value = ''
        status.value = ''
        if (executing.value) queryResult.value = null
        try {
            const response = await workerRequest({
                action, bytes: ['example', 'festival', 'reset', 'import'].includes(action) ? null : bytes.value,
                table: workspace.value.table?.name, offset: workspace.value.table?.offset ?? 0, ...input,
            })
            executing.value = false
            if (action === 'restore' && response.obsoleteFestivalExample) {
                if (!(await removeFestivalExample())) workspace.value = response.workspace
                return true
            }
            if (response.bytes && (!equalBytes(bytes.value, response.bytes) || unsaved.value)) {
                if (storage) {
                    let nextRevision
                    try {
                        nextRevision = await saveWorkshopSnapshot(storage, account, revision, response.bytes)
                    } catch {
                        unsaved.value = true
                    }
                    if (nextRevision === null) {
                        await reloadLatestWorkspace(input.table ?? workspace.value.table?.name)
                        throw new Error('Ein anderer Tab hat gespeichert. Der neuere Stand wurde geladen. Wiederhole deine Änderung hier.')
                    }
                    if (nextRevision) {
                        revision = nextRevision
                        unsaved.value = false
                    }
                } else unsaved.value = true
                bytes.value = response.bytes
            }
            workspace.value = response.workspace
            if (response.query && action === 'sql') queryResult.value = response.query
            if (['example', 'festival', 'import', 'reset'].includes(action)) queryResult.value = null
            status.value = message
            return true
        } catch (reason) {
            if (!closed) error.value = reason.message
            return false
        } finally {
            busy.value = false
            executing.value = false
        }
    }

    async function initialize() {
        if (account === null) {
            unsaved.value = true
            ready.value = true
            return
        }
        let festivalExampleChecked = false
        try {
            storage = await openWorkshopStorage()
            if (closed) {
                storage.close()
                return
            }
            const saved = await readWorkshopSnapshot(storage, account)
            bytes.value = saved.bytes
            revision = saved.revision
            festivalExampleChecked = saved.festivalExampleChecked === true
        } catch {
            storage?.close()
            storage = undefined
            unsaved.value = true
        }
        ready.value = !bytes.value || await perform(festivalExampleChecked ? 'inspect' : 'restore')
    }

    onMounted(initialize)
    onUnmounted(() => {
        closed = true
        stopWorker('Die Werkstatt wurde geschlossen.')
        storage?.close()
    })

    return { workspace, queryResult, bytes, ready, busy, executing, error, status, unsaved, perform, initialize,
        stop: () => stopWorker('Abfrage gestoppt. Die Datenbank blieb beim vorherigen Stand.') }
}
