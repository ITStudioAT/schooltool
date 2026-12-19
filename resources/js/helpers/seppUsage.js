import { studentClick, teacherClick } from '@/actions/App/Http/Controllers/Admin/StudentsTimetables/SeppUsageController'

const activeVisits = new WeakSet()

export function createUuid() {
    if (typeof globalThis.crypto?.randomUUID === 'function') {
        return globalThis.crypto.randomUUID()
    }

    const randomValues = new Uint8Array(16)
    if (typeof globalThis.crypto?.getRandomValues === 'function') {
        globalThis.crypto.getRandomValues(randomValues)
    } else {
        randomValues.forEach((_, index) => {
            randomValues[index] = Math.floor(Math.random() * 256)
        })
    }
    randomValues[6] = (randomValues[6] & 0x0f) | 0x40
    randomValues[8] = (randomValues[8] & 0x3f) | 0x80
    const hexadecimal = [...randomValues].map(value => value.toString(16).padStart(2, '0')).join('')

    return [
        hexadecimal.slice(0, 8),
        hexadecimal.slice(8, 12),
        hexadecimal.slice(12, 16),
        hexadecimal.slice(16, 20),
        hexadecimal.slice(20),
    ].join('-')
}

export async function recordSeppClick(context, action) {
    try {
        const endpoint = context === 'teacher' ? teacherClick : studentClick
        await axios.post(endpoint.url(), { action, request_id: createUuid() })
    } catch {
        // A statistics request must never interrupt planning.
    }
}

export function recordSeppEntry(router, context) {
    if (!router || activeVisits.has(router)) return

    const prefix = context === 'teacher' ? '/admin/students-timetables' : '/students-timetables'
    activeVisits.add(router)
    const unsubscribe = router.afterEach?.((to, from, failure) => {
        if (failure || to.path === prefix || to.path.startsWith(`${prefix}/`)) return

        activeVisits.delete(router)
        unsubscribe()
    })
    void recordSeppClick(context, 'entry')
}
