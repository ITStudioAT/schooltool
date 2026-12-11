const draftKeyPattern = /^schooltool:matura-setup:v1:[1-9]\d*:[1-9]\d*:[1-9]\d*:(?:new|active|[1-9]\d*)$/
const stores = ['localStorage', 'sessionStorage']
const tabDrafts = new Map()

export function setupDraftScope(userId, schoolId, schoolyearId) {
    const ids = [userId, schoolId, schoolyearId].map(Number)
    return ids.every((id) => Number.isSafeInteger(id) && id > 0)
        ? `schooltool:matura-setup:v1:${ids.join(':')}` : null
}

export function setupDraftKey(scope, sessionId = null) {
    return scope ? `${scope}:${sessionId ?? 'new'}` : null
}

function safeDraft(key, data, version) {
    if (key.endsWith(':active')) {
        return data && (data.sessionId === null || (Number.isSafeInteger(data.sessionId) && data.sessionId > 0))
            ? { sessionId: data.sessionId } : null
    }
    const candidate = version === 1 ? data : withEmptyAssignments(data)
    if (!isSetupDraft(candidate)) return null
    const { name, exam_date, exam_start_time, exam_end_time, selected_classes, waiting_places, toilet_places } = candidate.form
    return {
        form: {
            name, exam_date, exam_start_time, exam_end_time, selected_classes, waiting_places, toilet_places,
            rooms: candidate.form.rooms.map((room) => ({
                ...(Number.isSafeInteger(room.id) && room.id > 0 ? { id: room.id } : {}),
                name: room.name,
                classFilter: room.classFilter,
            })),
        },
        completed: candidate.completed,
        activeStep: candidate.activeStep,
        roomIndex: candidate.roomIndex,
        ...(candidate.basicsOnly ? { basicsOnly: true } : {}),
    }
}

function withEmptyAssignments(data) {
    if (!Array.isArray(data?.form?.rooms)) return null
    return {
        ...data,
        form: {
            ...data.form,
            rooms: data.form.rooms.map((room) => room && {
                ...room, student_ids: [], manualText: '', search: '', classFilter: room.classFilter ?? '',
            }),
        },
    }
}

function scrubStoredDraft(storage, key) {
    let raw
    try { raw = storage.getItem(key) } catch { return null }
    if (raw === null) return null
    let record = null
    try {
        const stored = raw.length <= 1024 * 1024 ? JSON.parse(raw) : null
        if ([1, 2].includes(stored?.version) && Number.isFinite(stored.updatedAt) && stored.updatedAt >= 0) {
            const data = safeDraft(key, stored.data, stored.version)
            if (data) {
                const sanitized = JSON.stringify({ version: 2, updatedAt: stored.updatedAt, data })
                record = { raw: sanitized, data, updatedAt: stored.updatedAt }
                if (sanitized !== raw) storage.setItem(key, sanitized)
            }
        }
    } catch { /* An invalid or unwritable old draft must not stay in durable storage. */ }
    if (!record || (record.raw !== raw && !storedMatches(storage, key, record.raw))) {
        try { storage.removeItem(key) } catch { /* Storage may be unavailable. */ }
    }
    return record
}

function storedMatches(storage, key, expected) {
    try { return storage.getItem(key) === expected } catch { return false }
}

export function scrubSetupDraftStorage() {
    for (const storageName of stores) {
        try {
            const storage = window[storageName]
            const keys = Array.from({ length: storage.length }, (_, index) => storage.key(index))
            for (const key of keys.filter((candidate) => draftKeyPattern.test(candidate))) scrubStoredDraft(storage, key)
        } catch { /* Storage may be unavailable. */ }
    }
}

export function retainTabDraftsForScope(scope) {
    for (const key of tabDrafts.keys()) {
        if (!scope || !key.startsWith(`${scope}:`)) tabDrafts.delete(key)
    }
}

function readStored(key) {
    if (!draftKeyPattern.test(key)) return null
    const records = stores.map((storageName) => {
        try {
            const record = scrubStoredDraft(window[storageName], key)
            return record && { ...record, storageName }
        } catch { return null }
    }).filter(Boolean).sort((first, second) => second.updatedAt - first.updatedAt)
    const record = records[0]
    if (!record) return null
    if (record.storageName === 'sessionStorage') {
        try { window.localStorage.setItem(key, record.raw) } catch { /* Keep the safe tab fallback. */ }
    }
    return record
}

export function writeSetupDraft(key, data) {
    if (!draftKeyPattern.test(key)) return false
    const structure = safeDraft(key, data, 1)
    if (!structure) return false
    const raw = JSON.stringify({ version: 2, updatedAt: Date.now(), data: structure })
    if (!key.endsWith(':active') && !data.structureOnly) tabDrafts.set(key, { raw, data: JSON.parse(JSON.stringify(data)) })
    else tabDrafts.delete(key)
    try {
        window.localStorage.setItem(key, raw)
        return true
    } catch {
        try { window.sessionStorage.setItem(key, raw) } catch { /* Keep working when browser storage is unavailable. */ }
        return false
    }
}

export function removeSetupDraft(key) {
    if (!key) return
    tabDrafts.delete(key)
    for (const storageName of stores) {
        try { window[storageName].removeItem(key) } catch { /* Storage may be unavailable. */ }
    }
}

export function readActiveSetup(scope) {
    const active = readStored(scope ? `${scope}:active` : null)?.data
    if (!active) return null
    return readSetupDraft(setupDraftKey(scope, active.sessionId)) ? active : null
}

export function readSetupDraft(key) {
    const record = readStored(key)
    const currentTab = tabDrafts.get(key)
    if (record && currentTab?.raw === record.raw) return JSON.parse(JSON.stringify(currentTab.data))
    tabDrafts.delete(key)
    if (!record || key.endsWith(':active')) return null
    return { ...withEmptyAssignments(record.data), structureOnly: true }
}

function isSetupDraft(data) {
    const form = data?.form
    if (!form || typeof form.name !== 'string' || form.name.length > 160
        || typeof form.exam_date !== 'string' || form.exam_date.length > 32
        || [form.exam_start_time, form.exam_end_time].some((value) => value !== undefined && (typeof value !== 'string' || !/^(?:\d{2}:\d{2})?$/.test(value)))
        || (data.basicsOnly !== undefined && typeof data.basicsOnly !== 'boolean')
        || !['number', 'string'].includes(typeof form.waiting_places)
        || (form.toilet_places !== undefined && !['number', 'string'].includes(typeof form.toilet_places))
        || (form.selected_classes !== undefined && (!Array.isArray(form.selected_classes) || form.selected_classes.length > 500 || !form.selected_classes.every((item) => typeof item === 'string' && item.length <= 100)))
        || !Array.isArray(form.rooms) || form.rooms.length < 1 || form.rooms.length > 40
        || !Array.isArray(data.completed) || data.completed.length !== 3 || !data.completed.every((value) => typeof value === 'boolean')
        || !(data.activeStep === null || (Number.isInteger(data.activeStep) && data.activeStep >= 0 && data.activeStep <= 2))
        || !Number.isInteger(data.roomIndex) || data.roomIndex < 0 || data.roomIndex >= form.rooms.length) return null
    if (form.rooms.some((room) => !room || typeof room.name !== 'string' || room.name.length > 80
        || !Array.isArray(room.student_ids) || room.student_ids.length > 10000
        || !room.student_ids.every((id) => Number.isSafeInteger(id) && id > 0)
        || typeof room.manualText !== 'string' || room.manualText.length > 40000
        || typeof room.classFilter !== 'string' || room.classFilter.length > 100
        || typeof room.search !== 'string' || room.search.length > 200
        || (room.adjustStudents !== undefined && typeof room.adjustStudents !== 'boolean'))) return null
    return true
}

export function selectedSetupClasses(form, roster, retainedClasses = []) {
    const availableClasses = new Set([...roster.map((student) => student.class).filter(Boolean), ...retainedClasses])
    if (form.selected_classes) return [...new Set(form.selected_classes)].filter((item) => availableClasses.has(item))
    const ids = new Set(form.rooms.flatMap((room) => room.student_ids))
    return [...new Set(roster.filter((student) => ids.has(student.id)).map((student) => student.class).filter(Boolean))]
}

export function restoreSetupDraft(data, roster, retainedClasses = [], existingStudents = []) {
    const savedStudentIds = new Set(existingStudents.map((student) => student.import116_id).filter(Boolean))
    const fallbackClasses = [...new Set([...retainedClasses, ...roster.filter((student) => savedStudentIds.has(student.id)).map((student) => student.class).filter(Boolean)])]
    const form = data.structureOnly && data.form.selected_classes === undefined
        ? { ...data.form, selected_classes: fallbackClasses } : data.form
    const selectedClasses = selectedSetupClasses(form, roster, retainedClasses)
    const availableIds = new Set(roster.filter((student) => selectedClasses.includes(student.class)).map((student) => student.id))
    const assignedIds = new Set()
    let removedStudents = false
    const rooms = data.form.rooms.map((room) => {
        const savedStudents = data.structureOnly && room.id ? existingStudents.filter((student) => student.matura_room_id === room.id) : null
        const studentIds = savedStudents ? savedStudents.filter((student) => student.import116_id).map((student) => student.import116_id) : room.student_ids
        const manualText = savedStudents ? savedStudents.filter((student) => !student.import116_id).map((student) => student.name).join('\n') : room.manualText
        return { ...room, manualText, student_ids: studentIds.filter((id) => {
            if (!availableIds.has(id) || assignedIds.has(id)) { removedStudents = true; return false }
            assignedIds.add(id)
            return true
        }) }
    })
    const classesChanged = data.form.selected_classes?.some((item) => !selectedClasses.includes(item)) ?? false
    const basicsValid = !classesChanged && Boolean(data.form.name.trim()) && /^\d{4}-\d{2}-\d{2}$/.test(data.form.exam_date)
        && !Number.isNaN(Date.parse(data.form.exam_date))
        && new Date(data.form.exam_date).toISOString().slice(0, 10) === data.form.exam_date
    const roomsValid = !removedStudents && rooms.every((room) => {
        const names = room.manualText.split('\n').map((name) => name.trim()).filter(Boolean)
        return room.name.trim() && room.student_ids.length <= 500 && rooms.filter((other) => other.name.trim() === room.name.trim()).length === 1
            && names.length <= 200 && names.every((name) => name.length <= 180)
    })
    const toiletPlaces = data.form.toilet_places ?? 1
    const waitingValid = Number.isInteger(data.form.waiting_places) && data.form.waiting_places >= 0 && data.form.waiting_places <= 10
        && Number.isInteger(toiletPlaces) && toiletPlaces >= 1 && toiletPlaces <= 10
    const completed = [data.completed[0] && basicsValid, false, false]
    completed[1] = completed[0] && data.completed[1] && roomsValid && !data.structureOnly
    completed[2] = completed[1] && data.completed[2] && waitingValid
    let activeStep = data.activeStep
    if ((removedStudents || data.structureOnly) && completed[0]) activeStep = 1
    if (activeStep !== null && !completed.slice(0, activeStep).every(Boolean)) activeStep = completed.findIndex((value) => !value)
    return { form: { ...data.form, selected_classes: selectedClasses, rooms }, completed, activeStep, roomIndex: data.roomIndex, removedStudents }
}
