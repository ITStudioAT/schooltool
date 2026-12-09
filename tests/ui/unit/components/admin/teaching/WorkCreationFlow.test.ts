import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import axios from 'axios'
import { useAdminStore } from '@/stores/admin/AdminStore'
import CourseWorks from '@/pages/admin/teaching/overview/components/CourseWorks.vue'
import CourseTable from '@/pages/admin/teaching/overview/components/CourseTable.vue'

const draft = () => ({ id: null, teaching_course_id: 20, type: 'SA', title: 'Beispiel', automation_enabled: true,
    groups: [], is_group_work: false, is_random_groups: false, date_for_all_groups: '2026-10-20',
    finish_until_date: '2026-10-20', finish_until_time: null, description: '', status: {} })
const saved = { ...draft(), id: 42 }

beforeEach(() => {
    sessionStorage.clear()
    setActivePinia(createPinia())
    useAdminStore().config = { user: { id: 7 } } as never
})
afterEach(() => { sessionStorage.clear(); vi.unstubAllGlobals(); vi.restoreAllMocks() })

function worksContext(automatic: boolean | null = true) {
    return {
        config: { user: { id: 7 } }, selected_course: { id: 20 }, work_form: { ...draft(), automation_enabled: automatic },
        hasSelectedWorkType: true, is_saving: false, is_deleting_work: false,
        creationReady: automatic !== null, handshakePendingCreation: null,
        courseWorkStore: { update: vi.fn().mockResolvedValue({ data: saved }) },
        buildIndividualGroups: vi.fn().mockReturnValue([]), normalizeDateString: (value: unknown) => value,
        refreshWorks: vi.fn().mockResolvedValue(true), courseWorks: [], semesterCount: 1,
        filteredCourseWorks: [saved], editWork: vi.fn(), abortEdit: vi.fn(),
        $nextTick: vi.fn().mockResolvedValue(undefined),
        $refs: { moduleLink: { openLink: vi.fn() }, creationLink: { openLink: vi.fn().mockResolvedValue(undefined) } },
    } as any
}

function tableContext(automatic: boolean | null = true) {
    const ctx = {
        selected_course: { id: 20 }, workDialog: { courseDate: { date: '2026-10-20' }, open: true },
        workDialogForm: { ...draft(), automation_enabled: automatic }, workSaving: false,
        dateCreationReady: automatic !== null, dateHandshakePendingCreation: null,
        courseWorkStore: { update: vi.fn().mockResolvedValue({ data: saved }) },
        courseWorkGradeInputModeForType: vi.fn().mockReturnValue('free'),
        courseWorkGroupsForGradeInputMode: (groups: unknown[]) => groups, normalizeDateKey: (value: unknown) => value,
        applySavedCourseWork: vi.fn(), loadCourseTableData: vi.fn().mockResolvedValue(true), cancelDateWorkForm: vi.fn(),
        startEditingDateWork: vi.fn(work => { ctx.workDialogForm = { ...work } }),
        $nextTick: vi.fn().mockResolvedValue(undefined),
        $refs: { moduleLink: { openLink: vi.fn() }, creationLink: { openLink: vi.fn().mockResolvedValue(undefined) } },
    } as any
    Object.defineProperty(ctx, 'canSaveDateWork', { get: () => ctx.workDialogForm.id !== null || ctx.dateCreationReady })
    return ctx
}

describe.each([
    { name: 'Arbeitenübersicht', make: worksContext, save: (ctx: any) => (CourseWorks as any).methods.saveWork.call(ctx),
        form: 'work_form', edit: 'editWork', refresh: 'refreshWorks', ready: 'creationReady', opensManualWork: false },
    { name: 'Kursspalte', make: tableContext, save: (ctx: any) => (CourseTable as any).methods.saveDateWork.call(ctx),
        form: 'workDialogForm', edit: 'startEditingDateWork', refresh: 'loadCourseTableData', ready: 'dateCreationReady', opensManualWork: true },
])('$name: Arbeit anlegen', ({ make, save, form, edit, refresh, ready, opensManualWork }) => {
    it('opens the saved automatic work before selecting a learning module', async () => {
        const post = vi.spyOn(axios, 'post').mockResolvedValue({ data: { data: saved } })
        vi.stubGlobal('axios', axios)
        const ctx = make()
        await save(ctx)
        expect(post).toHaveBeenCalledOnce()
        expect(post).toHaveBeenCalledWith('/api/admin/teaching/course_works', expect.objectContaining({
            title: 'Beispiel', teaching_course_id: 20, creation_request_id: expect.any(String), automation_enabled: true,
        }))
        expect(post.mock.calls[0][1]).not.toHaveProperty('module_handshake')
        expect(ctx.$refs.moduleLink.openLink).not.toHaveBeenCalled()
        expect(ctx.$refs.creationLink.openLink).not.toHaveBeenCalled()
        expect(ctx[edit]).toHaveBeenCalledExactlyOnceWith(saved)
        expect(ctx[form].id).toBe(42)
    })

    it('does not create a second work when the button is clicked twice while saving', async () => {
        let finish!: (value: unknown) => void
        const post = vi.spyOn(axios, 'post').mockImplementation(() => new Promise(resolve => { finish = resolve }))
        vi.stubGlobal('axios', axios)
        const ctx = make()
        const first = save(ctx)
        const second = save(ctx)
        expect(post).toHaveBeenCalledOnce()
        finish({ data: { data: saved } })
        await Promise.all([first, second])
        expect(post).toHaveBeenCalledOnce()
        expect(ctx[edit]).toHaveBeenCalledExactlyOnceWith(saved)
        expect(ctx[form].id).toBe(42)
    })

    it.each([true, false])('retries an uncertain creation with exactly the original request and assessment mode %s', async automatic => {
        const savedWork = { ...saved, automation_enabled: automatic }
        const post = vi.spyOn(axios, 'post').mockRejectedValueOnce(new Error('Antwort verloren')).mockResolvedValueOnce({ data: { data: savedWork } })
        vi.stubGlobal('axios', axios)
        const ctx = make(automatic)
        await save(ctx)
        expect(ctx[form].id).toBeNull()
        expect(ctx[edit]).not.toHaveBeenCalled()
        expect(ctx.$refs.creationLink.openLink).not.toHaveBeenCalled()
        await save(ctx)
        expect(post).toHaveBeenCalledTimes(2)
        expect(post.mock.calls[1][1]).toEqual(post.mock.calls[0][1])
        expect(post.mock.calls[1][1].creation_request_id).toBe(post.mock.calls[0][1].creation_request_id)
        expect(post.mock.calls[1][1].automation_enabled).toBe(automatic)
        if (automatic || opensManualWork) expect(ctx[edit]).toHaveBeenCalledExactlyOnceWith(savedWork)
        else expect(ctx[edit]).not.toHaveBeenCalled()
    })

    it('retains the saved identity if refreshing fails', async () => {
        const post = vi.spyOn(axios, 'post').mockResolvedValue({ data: { data: saved } })
        vi.stubGlobal('axios', axios)
        const ctx = make()
        ctx[refresh].mockResolvedValueOnce(false)
        await save(ctx)
        expect(ctx[form].id).toBe(42)
        expect(ctx[edit].mock.invocationCallOrder[0]).toBeLessThan(ctx[refresh].mock.invocationCallOrder[0])
        await save(ctx)
        expect(ctx.courseWorkStore.update).toHaveBeenCalledOnce()
        expect(post).toHaveBeenCalledOnce()
    })

    it('reports a saved link accurately while a folder retry is pending and after postponing it', () => {
        const ctx = make()
        ctx[form].id = saved.id
        const component = form === 'work_form' ? CourseWorks : CourseTable
        const savedMethod = form === 'work_form' ? 'handshakeLinkSaved' : 'dateHandshakeLinkSaved'
        const deferMethod = form === 'work_form' ? 'deferHandshakeLink' : 'deferDateHandshakeLink'
        const notice = form === 'work_form' ? 'handshakeNotice' : 'dateHandshakeNotice'
        ;(component as any).methods[savedMethod].call(ctx, saved)
        expect(ctx[notice]).toContain('Lernmodul ist verknüpft')
        expect(ctx[notice]).toContain('Prüfungsordner ist noch nicht bestätigt')
        ;(component as any).methods[deferMethod].call(ctx, true)
        expect(ctx[notice]).toContain('Lernmodul ist verknüpft')
        expect(ctx[notice]).not.toContain('noch nicht verknüpft')
    })

    it('requires ready settings and saves a manual work without requesting a module', async () => {
        const post = vi.spyOn(axios, 'post').mockResolvedValue({ data: { data: { ...saved, automation_enabled: false } } })
        vi.stubGlobal('axios', axios)
        const ctx = make(null)
        await save(ctx)
        expect(post).not.toHaveBeenCalled()
        ctx[ready] = true
        ctx[form].automation_enabled = false
        await save(ctx)
        expect(post).toHaveBeenCalledExactlyOnceWith('/api/admin/teaching/course_works', expect.objectContaining({
            automation_enabled: false, creation_request_id: expect.any(String),
        }))
        expect(post.mock.calls[0][1]).not.toHaveProperty('module_handshake')
        expect(ctx.$refs.creationLink.openLink).not.toHaveBeenCalled()
    })

    it.each([
        { label: 'ohne Leistungsfeststellung', status: {} },
        { label: 'mit Leistungsfeststellung', status: { folder_imported_at: '2026-10-20T10:00:00Z' } },
    ])('does not send an existing title with ordinary changes: $label', async ({ status }) => {
        const ctx = make(null)
        ctx[form].id = 42
        ctx[form].title = 'Nicht über das allgemeine Speichern ändern'
        ctx[form].status = status
        await save(ctx)
        expect(ctx.courseWorkStore.update).toHaveBeenCalledOnce()
        expect(ctx.courseWorkStore.update.mock.calls[0][0]).not.toHaveProperty('title')
    })
})
