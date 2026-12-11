import { beforeEach, describe, expect, it, vi } from 'vitest'
import { setupDraftScope, setupDraftKey, readSetupDraft, readActiveSetup, writeSetupDraft, removeSetupDraft, restoreSetupDraft, retainTabDraftsForScope, scrubSetupDraftStorage } from '@/pages/admin/helpers/matura/maturaSetupDraft'

function draft() {
    return { form: { name: 'Entwurf', exam_date: '2026-10-04', waiting_places: '', rooms: [
        { name: '', student_ids: [] as number[], manualText: '', classFilter: '', search: '' },
    ] }, completed: [true, false, false], activeStep: 1, roomIndex: 0 }
}

beforeEach(() => { window.sessionStorage.clear(); window.localStorage.clear(); retainTabDraftsForScope(null) })

describe('Matura draft storage', () => {
    it('separates user, school, year and new or edited sessions and rejects incomplete identity', () => {
        const scope = setupDraftScope(7, 8, 10)
        const key = setupDraftKey(scope)
        expect(writeSetupDraft(key, draft())).toBe(true)
        expect(writeSetupDraft(`${scope}:active`, { sessionId: null })).toBe(true)
        expect(readSetupDraft(key)).toEqual(draft())
        expect(readActiveSetup(scope)).toEqual({ sessionId: null })
        for (const otherScope of [setupDraftScope(9, 8, 10), setupDraftScope(7, 9, 10), setupDraftScope(7, 8, 11)]) {
            expect(readSetupDraft(setupDraftKey(otherScope))).toBeNull()
            expect(readActiveSetup(otherScope)).toBeNull()
        }
        expect(readSetupDraft(setupDraftKey(scope, 1))).toBeNull()
        expect(setupDraftScope(null, 8, 10)).toBeNull()
        expect(setupDraftScope(7, 8, null)).toBeNull()
    })

    it('ignores corrupted, incompatible and structurally invalid drafts', () => {
        const key = setupDraftKey(setupDraftScope(7, 8, 10))
        const records = [
            'invalid json', 'null',
            JSON.stringify({ version: 0, updatedAt: Date.now(), data: draft() }),
            JSON.stringify({ version: 1, updatedAt: 'invalid', data: draft() }),
            JSON.stringify({ version: 1, updatedAt: Date.now(), data: { ...draft(), form: { ...draft().form, rooms: [] } } }),
            JSON.stringify({ version: 1, updatedAt: Date.now(), data: { ...draft(), activeStep: 99 } }),
        ]
        for (const record of records) {
            window.sessionStorage.setItem(key, record)
            expect(readSetupDraft(key)).toBeNull()
        }
    })

    it('handles unavailable browser storage without crashing or pretending to persist', () => {
        const key = setupDraftKey(setupDraftScope(7, 8, 10))
        const write = vi.spyOn(window.sessionStorage, 'setItem').mockImplementation(() => { throw new Error('Storage unavailable') })
        const read = vi.spyOn(window.sessionStorage, 'getItem').mockImplementation(() => { throw new Error('Storage unavailable') })
        const localWrite = vi.spyOn(window.localStorage, 'setItem').mockImplementation(() => { throw new Error('Storage unavailable') })
        const localRead = vi.spyOn(window.localStorage, 'getItem').mockImplementation(() => { throw new Error('Storage unavailable') })
        try {
            expect(writeSetupDraft(key, draft())).toBe(false)
            expect(readSetupDraft(key)).toBeNull()
        } finally { write.mockRestore(); read.mockRestore(); localWrite.mockRestore(); localRead.mockRestore() }
    })

    it('migrates an old tab draft and resumes it in a new session without an expiry deadline', () => {
        const scope = setupDraftScope(7, 8, 10)
        const key = setupDraftKey(scope)
        const activeKey = `${scope}:active`
        const oldTimestamp = Date.now() - 60 * 24 * 60 * 60 * 1000
        const legacy = JSON.stringify({ version: 1, updatedAt: oldTimestamp, data: draft() })
        window.sessionStorage.setItem(key, legacy)
        window.sessionStorage.setItem(activeKey, JSON.stringify({ version: 1, updatedAt: oldTimestamp, data: { sessionId: null } }))
        expect(readActiveSetup(scope)).toEqual({ sessionId: null })
        expect(readSetupDraft(key)).toEqual({ ...draft(), structureOnly: true })
        expect(JSON.parse(window.localStorage.getItem(key)!)).toMatchObject({ version: 2, data: { form: { rooms: [{ name: '', classFilter: '' }] } } })
        expect(window.sessionStorage.getItem(key)).toBe(window.localStorage.getItem(key))
        window.sessionStorage.clear()
        expect(readSetupDraft(key)).toEqual({ ...draft(), structureOnly: true })
        expect(readActiveSetup(scope)).toEqual({ sessionId: null })
        window.sessionStorage.setItem(key, legacy)
        removeSetupDraft(activeKey)
        removeSetupDraft(key)
        expect(window.localStorage.getItem(key)).toBeNull()
        expect(window.sessionStorage.getItem(key)).toBeNull()
        expect(readActiveSetup(scope)).toBeNull()
    })

    it('preserves the latest valid draft when local and legacy tab copies differ', () => {
        const key = setupDraftKey(setupDraftScope(7, 8, 10))
        const timestamp = Date.now()
        const localDraft = { ...draft(), form: { ...draft().form, name: 'Neuere Eingaben' } }
        window.localStorage.setItem(key, JSON.stringify({ version: 1, updatedAt: timestamp, data: localDraft }))
        window.sessionStorage.setItem(key, JSON.stringify({ version: 1, updatedAt: timestamp - 1000, data: draft() }))
        expect(readSetupDraft(key)).toEqual({ ...localDraft, structureOnly: true })
        window.sessionStorage.setItem(key, JSON.stringify({ version: 1, updatedAt: timestamp + 1000, data: { ...draft(), activeStep: 99 } }))
        expect(readSetupDraft(key)).toEqual({ ...localDraft, structureOnly: true })
        const newerTabDraft = { ...draft(), form: { ...draft().form, name: 'Neuester Tab-Entwurf' } }
        window.sessionStorage.setItem(key, JSON.stringify({ version: 1, updatedAt: timestamp + 2000, data: newerTabDraft }))
        expect(readSetupDraft(key)).toEqual({ ...newerTabDraft, structureOnly: true })
        window.sessionStorage.clear()
        expect(readSetupDraft(key)).toEqual({ ...newerTabDraft, structureOnly: true })
    })

    it('keeps unsaved candidates and search terms in the current tab and persists only structure', () => {
        const scope = setupDraftScope(7, 8, 10)
        const key = setupDraftKey(scope, 20)
        const data = draft()
        data.form.rooms[0] = { ...data.form.rooms[0], name: 'Raum A', manualText: 'Synthetische Teilnehmerin', student_ids: [839124], search: 'Vertraulicher Suchbegriff' }
        expect(writeSetupDraft(key, data)).toBe(true)
        expect(readSetupDraft(key)).toEqual(data)
        const stored = JSON.parse(window.localStorage.getItem(key)!)
        expect(stored.data.form.rooms).toEqual([{ name: 'Raum A', classFilter: '' }])
        expect(window.sessionStorage.getItem(key)).toBeNull()
        retainTabDraftsForScope(setupDraftScope(9, 8, 10))
        expect(readSetupDraft(key)).toMatchObject({ structureOnly: true, form: { rooms: [{ name: 'Raum A', manualText: '', student_ids: [], search: '' }] } })
    })

    it('scrubs old copies for all Matura scopes, including inactive drafts, while preserving unrelated storage', () => {
        const data = draft()
        data.form.rooms[0] = { ...data.form.rooms[0], name: 'Raum B', manualText: 'Synthetischer Name', student_ids: [839124], search: 'Synthetische Suche' }
        const raw = JSON.stringify({ version: 1, updatedAt: 30, data })
        const localKey = setupDraftKey(setupDraftScope(7, 8, 10), 1)
        const tabKey = setupDraftKey(setupDraftScope(7, 8, 11), 2)
        const invalidKey = setupDraftKey(setupDraftScope(9, 9, 12))
        window.localStorage.setItem(localKey, raw)
        window.sessionStorage.setItem(tabKey, raw)
        window.localStorage.setItem(invalidKey, `${raw}invalid`)
        window.localStorage.setItem('another-feature', raw)
        scrubSetupDraftStorage()

        for (const [storage, key] of [[window.localStorage, localKey], [window.sessionStorage, tabKey]] as const) {
            expect(JSON.parse(storage.getItem(key)!).data.form.rooms).toEqual([{ name: 'Raum B', classFilter: '' }])
        }
        expect(window.localStorage.getItem(invalidKey)).toBeNull()
        expect(window.localStorage.getItem('another-feature')).toBe(raw)
    })

    it('uses the saved server assignments for matching rooms after a reload and requires review', () => {
        const key = setupDraftKey(setupDraftScope(7, 8, 10), 1)
        const base = draft()
        const data = {
            ...base,
            form: { ...base.form, rooms: [{ ...base.form.rooms[0], id: 21, name: 'Raum C' }] },
            completed: [true, true, true],
            activeStep: 2,
        }
        writeSetupDraft(key, data)
        retainTabDraftsForScope(null)

        const restored = restoreSetupDraft(readSetupDraft(key), [{ id: 16, class: '8A' }], [], [
            { matura_room_id: 21, import116_id: 16 },
            { matura_room_id: 21, import116_id: null, name: 'Gespeicherte Testperson' },
            { matura_room_id: 22, import116_id: null, name: 'Anderer Raum' },
        ])
        expect(restored).toMatchObject({
            completed: [true, false, false], activeStep: 1,
            form: { selected_classes: ['8A'], rooms: [{ id: 21, name: 'Raum C', student_ids: [16], manualText: 'Gespeicherte Testperson' }] },
        })
    })
})
