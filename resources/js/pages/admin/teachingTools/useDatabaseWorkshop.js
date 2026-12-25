import { onMounted, onUnmounted, ref, shallowRef } from 'vue'
import workerPath from './databaseWorkshop.worker.js?worker&url'
import { openWorkshopStorage, readWorkshopSnapshot, saveWorkshopSnapshot } from './databaseWorkshopStorage'

const defaultDatabaseName = 'Datenbank-Werkstatt'
const revisionConflictMessage = 'Ein anderer Tab hat gespeichert. Der neuere Stand wurde geladen. Wiederhole deine Änderung hier.'

function equalBytes(previous, next) {
    return previous?.length === next.length && previous.every((byte, index) => byte === next[index])
}

function identifierKey(name) {
    return name.replace(/[A-Z]/g, character => character.toLowerCase())
}

const maxSavedQueries = 32
const maxQueryNameLength = 80
const maxQuerySqlLength = 200_000

function queryNameKey(name) {
    return name.toLowerCase()
}

function nextSavedQueriesFor(savedQueries, action, { query, previousName, queryName } = {}) {
    if (action === 'deleteQuery') {
        const targetName = typeof queryName === 'string' ? queryName.trim() : ''
        if (!targetName) throw new Error('Gib den Namen der zu löschenden Abfrage an.')
        const targetKey = queryNameKey(targetName)
        if (!savedQueries.some(item => queryNameKey(item.name) === targetKey)) {
            throw new Error('Diese Abfrage ist nicht gespeichert. Vielleicht wurde sie bereits gelöscht.')
        }
        return savedQueries.filter(item => queryNameKey(item.name) !== targetKey)
    }

    const name = typeof query?.name === 'string' ? query.name.trim() : ''
    if (!name) throw new Error('Gib der Abfrage einen Namen.')
    if (name.length > maxQueryNameLength) {
        throw new Error(`Der Name der Abfrage darf höchstens ${maxQueryNameLength} Zeichen lang sein.`)
    }
    const sql = query?.sql
    if (typeof sql !== 'string' || !sql.trim()) throw new Error('Gib eine SQL-Abfrage ein, die gespeichert werden soll.')
    if (sql.length > maxQuerySqlLength) {
        throw new Error(`Das SQL der Abfrage ist zu lang (höchstens ${maxQuerySqlLength} Zeichen).`)
    }

    let previousIndex = -1
    if (previousName !== undefined) {
        const oldName = typeof previousName === 'string' ? previousName.trim() : ''
        previousIndex = oldName ? savedQueries.findIndex(item => queryNameKey(item.name) === queryNameKey(oldName)) : -1
        if (previousIndex === -1) {
            throw new Error('Die zu bearbeitende Abfrage wurde nicht gefunden. Sie wurde möglicherweise umbenannt oder gelöscht.')
        }
    }

    const key = queryNameKey(name)
    if (savedQueries.some((item, index) => index !== previousIndex && queryNameKey(item.name) === key)) {
        throw new Error(`Eine Abfrage namens „${name}“ ist bereits gespeichert. Wähle einen anderen Namen.`)
    }
    if (previousIndex === -1 && savedQueries.length >= maxSavedQueries) {
        throw new Error(`Es können höchstens ${maxSavedQueries} benannte Abfragen gespeichert werden. Lösche zuerst eine andere Abfrage.`)
    }

    const entry = { name, sql }
    if (previousIndex === -1) return [...savedQueries, entry]
    return savedQueries.map((item, index) => index === previousIndex ? entry : item)
}

export function useDatabaseWorkshop(account) {
    const workspace = shallowRef({ objects: [], table: null })
    const queryResult = shallowRef(null)
    const bytes = shallowRef(null)
    const draftTables = shallowRef([])
    const savedQueries = shallowRef([])
    const databaseName = ref('')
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
        draftTables.value = latest.bytes ? latest.draftTables ?? [] : []
        savedQueries.value = latest.bytes ? latest.savedQueries ?? [] : []
        databaseName.value = latest.bytes ? latest.name ?? defaultDatabaseName : ''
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

        clearWorkspace(nextRevision)
        status.value = 'Die mitgelieferte Beispieldatenbank wurde entfernt.'
        return true
    }

    function clearWorkspace(nextRevision) {
        revision = nextRevision
        bytes.value = null
        draftTables.value = []
        savedQueries.value = []
        databaseName.value = ''
        workspace.value = { objects: [], table: null }
        queryResult.value = null
        unsaved.value = false
    }

    async function deleteDatabase() {
        if (busy.value || closed || !bytes.value) return false
        busy.value = true
        error.value = ''
        status.value = ''
        try {
            const nextRevision = storage ? await saveWorkshopSnapshot(storage, account, revision, null) : revision
            if (nextRevision === null) {
                await reloadLatestWorkspace()
                error.value = revisionConflictMessage
                return false
            }
            clearWorkspace(nextRevision)
            ready.value = true
            status.value = 'Datenbank gelöscht.'
            return true
        } catch {
            if (!closed) error.value = 'Die Datenbank konnte nicht gelöscht werden. Der bisherige Stand blieb erhalten.'
            return false
        } finally {
            busy.value = false
        }
    }

    async function perform(action, { name, ...input } = {}, message = '') {
        if (busy.value || closed || (action === 'reset' && (bytes.value || !name))) return false
        const nextName = name ?? databaseName.value
        busy.value = true
        executing.value = action === 'sql'
        error.value = ''
        status.value = ''
        if (executing.value) queryResult.value = null
        try {
            const replacingDatabase = ['example', 'festival', 'reset', 'import'].includes(action)
            const changingDraft = action === 'reserveTable' || action === 'discardTable'
            const changingQuery = action === 'saveQuery' || action === 'deleteQuery'
            const localOnly = action === 'discardTable' || changingQuery
            if (changingDraft && !bytes.value) return false
            if (changingQuery && !bytes.value) {
                throw new Error('Öffne oder erstelle zuerst eine Datenbank, um benannte Abfragen zu verwalten.')
            }
            if (action === 'reserveTable' && draftTables.value.some(table => identifierKey(table) === identifierKey(input.table))) {
                throw new Error('Diesen Tabellennamen gibt es in der Werkstatt bereits.')
            }
            if (action === 'discardTable' && !draftTables.value.includes(input.table)) return false
            const response = localOnly ? { workspace: workspace.value } : await workerRequest({
                action: action === 'reserveTable' ? 'checkTableName' : action,
                bytes: replacingDatabase ? null : bytes.value,
                table: workspace.value.table?.name, offset: workspace.value.table?.offset ?? 0, ...input,
            })
            executing.value = false
            if (action === 'restore' && response.obsoleteFestivalExample) {
                if (!(await removeFestivalExample())) workspace.value = response.workspace
                return true
            }
            let nextDraftTables = draftTables.value
            if (action === 'reserveTable') nextDraftTables = [...nextDraftTables, input.table]
            else if (action === 'discardTable') nextDraftTables = nextDraftTables.filter(table => table !== input.table)
            else if (replacingDatabase && nextDraftTables.length) nextDraftTables = []
            else if (response.bytes && nextDraftTables.length) {
                const materialized = new Set(response.workspace.objects.map(object => identifierKey(object.name)))
                if (nextDraftTables.some(table => materialized.has(identifierKey(table)))) {
                    nextDraftTables = nextDraftTables.filter(table => !materialized.has(identifierKey(table)))
                }
            }
            let nextSavedQueries = savedQueries.value
            if (changingQuery) nextSavedQueries = nextSavedQueriesFor(savedQueries.value, action, input)
            else if (replacingDatabase && nextSavedQueries.length) nextSavedQueries = []
            const nextBytes = response.bytes ?? bytes.value
            const changedDatabase = response.bytes
                && (!equalBytes(bytes.value, response.bytes) || nextName !== databaseName.value || unsaved.value)
            if (changedDatabase || nextDraftTables !== draftTables.value || nextSavedQueries !== savedQueries.value) {
                if (storage) {
                    let nextRevision
                    try {
                        nextRevision = await saveWorkshopSnapshot(
                            storage, account, revision, nextBytes, nextName, nextDraftTables, nextSavedQueries)
                    } catch {
                        unsaved.value = true
                    }
                    if (nextRevision === null) {
                        await reloadLatestWorkspace(input.table ?? workspace.value.table?.name)
                        throw new Error(revisionConflictMessage)
                    }
                    if (nextRevision) {
                        revision = nextRevision
                        unsaved.value = false
                    }
                } else unsaved.value = true
                bytes.value = nextBytes
                draftTables.value = nextDraftTables
                savedQueries.value = nextSavedQueries
                databaseName.value = nextName
            }
            if (!changingDraft && !changingQuery) workspace.value = response.workspace
            if (response.query && action === 'sql') queryResult.value = response.query
            if (replacingDatabase) queryResult.value = null
            status.value = message || (action === 'saveQuery' ? 'Abfrage gespeichert.'
                : action === 'deleteQuery' ? 'Abfrage gelöscht.' : '')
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
            draftTables.value = saved.bytes ? saved.draftTables ?? [] : []
            savedQueries.value = saved.bytes ? saved.savedQueries ?? [] : []
            databaseName.value = saved.bytes ? saved.name ?? defaultDatabaseName : ''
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

    return { workspace, queryResult, bytes, databaseName, draftTables, savedQueries, ready, busy, executing, error, status, unsaved,
        perform, initialize, deleteDatabase,
        stop: () => stopWorker('Abfrage gestoppt. Die Datenbank blieb beim vorherigen Stand.') }
}
