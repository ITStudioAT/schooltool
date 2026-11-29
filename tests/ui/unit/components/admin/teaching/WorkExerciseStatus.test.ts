import { expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import WorkExerciseStatus from '@/pages/admin/teaching/overview/components/WorkExerciseStatus.vue'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { workDropboxStates } from '@/helpers/workDropbox'

const work = { id: 65, teaching_course_id: 2 }
it('opens creation from the missing LF icon with mouse and keyboard without claiming an existing folder', async () => {
    const recheck = vi.fn()
    const wrapper = render('missing', { canCreate: true, recheck })
    try {
        const icon = wrapper.get('[role="button"]')
        await icon.trigger('click')
        await icon.trigger('keydown', { key: 'Enter' })
        await icon.trigger('keydown', { key: ' ' })
        expect(wrapper.emitted('create')).toHaveLength(3)
        expect(recheck).not.toHaveBeenCalled()
        expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
        await wrapper.setProps({ disabled: true })
        await wrapper.get('[aria-disabled="true"]').trigger('click')
        expect(wrapper.emitted('create')).toHaveLength(3)
    } finally { wrapper.unmount() }
})

it('does not offer creation from an unchecked or foreign LF state', async () => {
    const wrapper = render('missing', { canCreate: true, state: { userId: 99, status: 'missing' } })
    try {
        expect(wrapper.find('[role="button"]').exists()).toBe(false)
        expect(wrapper.emitted('create')).toBeUndefined()
    } finally { wrapper.unmount() }
})
const state = { userId: 7, workId: 65, courseId: 2, date: '2026-10-20', assignmentStatus: 'ready', folder: { id: 'id:exercise', name: 'Bestätigter Ordner', path: '/Materialien/Prüfung' } }
function render(status = 'checking', props = {}, stubExercisePdf = true) {
    return mount(WorkExerciseStatus, { props: { work, date: state.date, state: { ...state, status }, ...props }, global: {
        plugins: [createTestingPinia({ createSpy: vi.fn, initialState: { AdminAdminStore: { config: { user: { id: 7 } } } } })],
        stubs: {
            'v-dialog': { name: 'VDialog', props: { persistent: Boolean }, template: '<section role="dialog"><slot /></section>' },
            'v-btn': { template: '<button><slot /></button>' },
            WorkExercisePdf: stubExercisePdf && { name: 'WorkExercisePdf', props: { work: Object, date: String, section: String },
                template: '<button>{{ section }} (PDF)</button>' },
        },
    } })
}

it.each([
    ['Angaben', 'LF_Word.pdf'],
    ['Bewertungskriterien', 'Beurteilung.pdf'],
])('downloads the prepared %s from its dialog button without closing the dialog', async (section, filename) => {
    const preparedState = { ...state, status: 'found', preparation: { status: 'ready',
        components: { aufgabenblatt: { points: 35 }, multiple_choice: { included: false } },
        total_points: 35, document_sections: ['Angaben', 'Bewertungskriterien'] } }
    let finish!: (response: unknown) => void
    const get = vi.fn(() => new Promise(resolve => { finish = resolve }))
    vi.stubGlobal('axios', { get })
    const createObjectURL = vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:schooltool-pdf')
    const download = vi.fn()
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function (this: HTMLAnchorElement) {
        download(this.download, this.href)
    })
    const wrapper = render('found', { state: preparedState }, false)
    try {
        await wrapper.get('[role="button"]').trigger('click')
        const dialog = wrapper.get('[role="dialog"]')
        await dialog.findAll('button').find(button => button.text() === `${section} (PDF)`)!.trigger('click')
        expect(get).toHaveBeenCalledExactlyOnceWith(expect.stringContaining('/folders'), expect.objectContaining({
            params: { contents: 1, exercise: 1, section, date: state.date, download_prepared: 1 }, responseType: 'blob',
        }))

        await wrapper.setProps({ state: { ...preparedState, folder: { ...preparedState.folder } } })
        expect(wrapper.get('[role="dialog"]').exists()).toBe(true)
        finish({ data: new Blob(['%PDF-1.7'], { type: 'application/pdf' }),
            headers: { 'content-disposition': `attachment; filename*=utf-8''${filename}` } })
        await flushPromises()
        expect(download).toHaveBeenCalledExactlyOnceWith(filename, 'blob:schooltool-pdf')
        expect(wrapper.get('[role="dialog"]').exists()).toBe(true)
    } finally { wrapper.unmount(); click.mockRestore(); createObjectURL.mockRestore(); vi.unstubAllGlobals() }
})

it('keeps the prepared LF dialog open and shows the server error when a PDF cannot be downloaded', async () => {
    const get = vi.fn().mockRejectedValue({ response: { data: new Blob([JSON.stringify({ message: 'Die PDF fehlt.' })],
        { type: 'application/json' }) } })
    vi.stubGlobal('axios', { get })
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click')
    const wrapper = render('found', { state: { ...state, status: 'found', preparation: { status: 'ready',
        components: { aufgabenblatt: { points: 35 }, multiple_choice: { included: false } }, total_points: 35 } } }, false)
    try {
        await wrapper.get('[role="button"]').trigger('click')
        await wrapper.get('[role="dialog"]').findAll('button').find(button => button.text() === 'Angaben (PDF)')!.trigger('click')
        await flushPromises()
        expect(wrapper.get('[role="dialog"]').get('[role="alert"]').text()).toBe('Die PDF fehlt.')
        expect(click).not.toHaveBeenCalled()
    } finally { wrapper.unmount(); click.mockRestore(); vi.unstubAllGlobals() }
})

it('shows the saved title inside the confirmed assessment dialog', async () => {
    const wrapper = render('found', { work: { ...work, title: 'Bisheriger Titel' } })
    try {
        await wrapper.get('[role="button"]').trigger('click')
        expect(wrapper.get('[role="dialog"]').text()).toContain('Bisheriger Titel')
    } finally { wrapper.unmount() }
})

it('keeps a confirmed assessment accessible when grades already exist', async () => {
    const wrapper = render('found', { work: { ...work, title: 'Prüfung', groups: [{ grade: '1' }] } })
    try {
        await wrapper.get('[role="button"]').trigger('click')
        expect(wrapper.get('[role="dialog"]').text()).toContain('Prüfung')
    } finally { wrapper.unmount() }
})

it('lets a reopened assessment retry a pending deletion after explicit confirmation', async () => {
    const result = { type: 'result', data: { deleted: true } }
    const remove = vi.fn().mockResolvedValue({ data: `${JSON.stringify(result)}\n` })
    vi.stubGlobal('axios', { delete: remove })
    workDropboxStates.set('7:2:65', { module_link: { folder: { id: 'id:module' } } })
    const wrapper = render('found', { canCreate: true, work: { ...work, type: 'A5' },
        state: { ...state, status: 'found', deletionPending: true } })
    try {
        await wrapper.get('[role="button"]').trigger('click')
        const dialog = wrapper.get('[role="dialog"]')
        expect(dialog.text()).toContain('Die LF-Löschung ist noch nicht bestätigt.')
        expect(dialog.find('[aria-label="Prüfungsunterlagen"]').exists()).toBe(false)
        const press = (label: string) => dialog.findAll('button').find(button => button.text() === label)!.trigger('click')
        await press('Leistungsfeststellung löschen')
        expect(remove).not.toHaveBeenCalled()
        await press('Löschen bestätigen')
        await flushPromises()
        expect(remove).toHaveBeenCalledExactlyOnceWith(expect.stringContaining('/exercise'),
            expect.objectContaining({ data: { folder_id: state.folder.id, date: state.date } }))
    } finally { wrapper.unmount() }
})

it('shows a prepared exercise, its available documents and the saved order without rechecking or recreating it', async () => {
    const preparation = { status: 'ready', components: { aufgabenblatt: { included: true, points: 35 },
        multiple_choice: { included: false, points: null } }, total_points: 35, document_sections: ['Angaben', 'Musterlösungen'] }
    const recheck = vi.fn().mockResolvedValue(undefined)
    const get = vi.fn().mockResolvedValue({ data: { run: { state: 'completed', date: state.date,
        generation: { deadline: { date: '2026-10-21', time: '15:30' }, participants: [{ name: 'Anna Beispiel' }, { name: 'Ben Test' }], points: 35 },
        result: { participants_count: 2, folder: { path: '/Gespeicherter Prüfungsordner' } } } } })
    let finish!: (response: unknown) => void
    let notify!: (event: unknown) => void
    const remove = vi.fn((_url, options) => {
        notify = options.onDownloadProgress
        return new Promise(resolve => { finish = resolve })
    })
    vi.stubGlobal('axios', { get, delete: remove })
    workDropboxStates.set('7:2:65', { module_link: { folder: { id: 'id:module' } } })
    const wrapper = render('found', { canCreate: true, recheck, work: { ...work, type: 'A5' },
        course: { id: 2, teaching_entry_area: { entry_definitions: [{ category: 'Benotung', short_name: 'A5', maximum_points: 5 }] } },
        state: { ...state, status: 'found', assignmentStatus: 'unknown', preparation } })
    try {
        expect(wrapper.get('v-icon').attributes('color')).toBe('success')
        expect(wrapper.get('v-icon').attributes('aria-label')).toBe('Leistungsfeststellung vorbereitet')
        await wrapper.get('[role="button"]').trigger('click')
        expect(recheck).not.toHaveBeenCalled()
        expect(get).not.toHaveBeenCalled()
        const dialog = wrapper.get('[role="dialog"]')
        for (const value of ['Leistungsfeststellung vorbereitet', 'Prüfungspunkte gesamt', 'Nicht einbezogen']) {
            expect(dialog.text()).toContain(value)
        }
        expect(dialog.get('[role="img"]').findAll('span').map(item => item.text())).toEqual(['35 Punkte', '↓', '5 Punkte'])
        expect(dialog.text()).toContain('Angaben (PDF)')
        expect(dialog.text()).toContain('Musterlösungen (PDF)')
        expect(dialog.text()).not.toContain('Bewertungskriterien (PDF)')
        expect(dialog.text().indexOf('/Materialien/Prüfung')).toBeGreaterThan(dialog.text().indexOf('Musterlösungen (PDF)'))
        expect(dialog.text()).not.toContain('Leistungsfeststellung erstellen')
        const press = (label: string) => wrapper.get('[role="dialog"]').findAll('button').find(button => button.text() === label)!.trigger('click')
        await press('Erstellungsauftrag anzeigen')
        await flushPromises()
        expect(dialog.text()).toContain('Erstellungsauftrag · Ohne Titel')
        expect(dialog.text()).toContain('Anlage abgeschlossen')
        expect(dialog.text()).toContain('2 Kandidat:innen')
        expect(dialog.text()).toContain('Anna Beispiel')
        expect(dialog.text()).toContain('Ben Test')
        expect(dialog.text()).toContain('21.10.2026, 15:30 Uhr')
        expect(dialog.text()).toContain('35 Punkte')
        expect(dialog.text()).toContain('/Gespeicherter Prüfungsordner')
        expect(dialog.text()).not.toContain('Leistungsfeststellung löschen')
        expect(get).toHaveBeenCalledExactlyOnceWith(expect.stringContaining('/exercise-run'),
            expect.objectContaining({ params: { date: state.date } }))
        await press('Zurück zur Leistungsfeststellung')
        await press('Leistungsfeststellung löschen')
        expect(dialog.text()).toContain('Prüfungsordner, Verknüpfung und Arbeit bleiben erhalten.')
        expect(remove).not.toHaveBeenCalled()
        await press('Löschen bestätigen')
        expect(remove).toHaveBeenCalledExactlyOnceWith(expect.stringContaining('/exercise'),
            expect.objectContaining({ params: { stream_progress: 1 }, data: { folder_id: state.folder.id, date: state.date } }))
        const steps = ['exercise_delete_check', 'exercise_delete_contents', 'exercise_delete_reset', 'exercise_delete_verify']
        const active = { state: 'running', steps, completed: [steps[0]], active: steps[1], detail: '1 von 3 Einträgen gelöscht' }
        const chunk = `${JSON.stringify({ type: 'progress', data: active })}\n`
        notify({ event: { target: { responseText: chunk } } })
        await flushPromises()
        const progress = dialog.get('[aria-label="Fortschritt der Löschung"]')
        expect(progress.text()).toContain('Unterlagen und Kandidatenordner löschen')
        expect(progress.text()).toContain('1 von 3 Einträgen gelöscht')
        expect(progress.text()).toContain('Wird ausgeführt')
        expect(wrapper.emitted('deleted')).toBeUndefined()
        const failed = { ...active, state: 'failed' }
        const failure = [{ type: 'progress', data: failed }, { type: 'error', data: { status: 422, body: { message: 'Dropbox nicht erreichbar.' } } }]
        finish({ data: chunk + failure.map(event => JSON.stringify(event)).join('\n') + '\n' })
        await flushPromises()
        expect(progress.text()).toContain('Nicht abgeschlossen')
        expect(dialog.text()).toContain('Dropbox nicht erreichbar.')
        expect(wrapper.emitted('deleted')).toBeUndefined()

        await press('Löschen erneut versuchen')
        const done = { state: 'done', steps, completed: steps, active: null }
        finish({ data: JSON.stringify({ type: 'result', data: { deleted: true, progress: done } }) + '\n' })
        await flushPromises()
        expect(progress.text()).toContain('Löschung abgeschlossen')
        expect(dialog.text()).toContain('Prüfungsordner, Verknüpfung und Arbeit sind erhalten.')
        expect(wrapper.emitted('deleted')).toBeUndefined()
        await press('Schließen')
        expect(wrapper.emitted('deleted')).toHaveLength(1)
        expect(wrapper.emitted('create')).toBeUndefined()
    } finally { wrapper.unmount(); workDropboxStates.delete('7:2:65'); vi.unstubAllGlobals() }
})

it('shows both point scales when known and leaves only the assessment total when the work scale is missing', async () => {
    const preparation = { status: 'ready', components: { aufgabenblatt: { included: true, points: 30 },
        multiple_choice: { included: true, points: 10 } }, total_points: 40 }
    const course = { id: 2, teaching_entry_area: { entry_definitions: [{ category: 'Benotung', short_name: 'A5', maximum_points: 40 }] } }
    const wrapper = render('found', { work: { ...work, type: 'A5' }, course,
        state: { ...state, status: 'found', preparation } })
    try {
        await wrapper.get('[role="button"]').trigger('click')
        const dialog = wrapper.get('[role="dialog"]')
        expect(dialog.get('[role="img"]').findAll('span').map(item => item.text())).toEqual(['40 Punkte', '↓', '40 Punkte'])
        await wrapper.setProps({ course: { ...course, teaching_entry_area: { entry_definitions: [
            { category: 'Benotung', short_name: 'A5', maximum_points: 35 },
        ] } } })
        expect(dialog.get('[role="img"]').findAll('span').map(item => item.text())).toEqual(['40 Punkte', '↓', '35 Punkte'])
        await wrapper.setProps({ course: { ...course, teaching_entry_area: { entry_definitions: [] } } })
        expect(dialog.find('[role="img"]').exists()).toBe(false)
        expect(info(wrapper)['Prüfungspunkte gesamt']).toBe('40 Punkte')
    } finally { wrapper.unmount() }
})

it.each([
    ['current test', { [state.date]: { work_id: 65, test_id: 42 } }, '2', '7 Punkte'],
    ['different date', { '2026-10-21': { work_id: 65, test_id: 42 } }, 'Nicht einbezogen', '5 Punkte'],
    ['other work', { [state.date]: { work_id: 66, test_id: 42 } }, 'Nicht einbezogen', '5 Punkte'],
])('uses the applicable current MC binding with older Dropbox points (%s)', async (_case, bindings, mc, total) => {
    const preparation = { status: 'ready', components: { aufgabenblatt: { included: true, points: 5 },
        multiple_choice: { included: false, points: null } }, total_points: 5 }
    const course = { id: 2, teaching_entry_area: { entry_definitions: [{ category: 'Benotung', short_name: 'A5', maximum_points: 5 }] } }
    const wrapper = render('found', { work: { ...work, type: 'A5', status: { multiple_choice_tests: bindings },
        multiple_choice_test_details: { 42: { title: 'Fiktiver MC-Test', points: 2 } } }, course,
        state: { ...state, status: 'found', preparation } })
    try {
        await wrapper.get('[role="button"]').trigger('click')
        expect(info(wrapper)['Prüfungspunkte Aufgabenblatt']).toBe('5')
        expect(info(wrapper)['Prüfungspunkte MC']).toBe(mc)
        expect(wrapper.get('[role="dialog"]').get('[role="img"]').findAll('span').map(item => item.text())).toEqual([total, '↓', '5 Punkte'])
        expect(preparation.total_points).toBe(5)
    } finally { wrapper.unmount() }
})

it('does not open a confirmed exercise when its recheck becomes unknown', async () => {
    let wrapper: ReturnType<typeof render>
    const recheck = vi.fn(async () => wrapper.setProps({ state: { ...state, status: 'unknown' } }))
    wrapper = render('found', { canCreate: true, recheck })
    try {
        await wrapper.get('[role="button"]').trigger('click')
        expect(recheck).toHaveBeenCalledOnce()
        expect(wrapper.emitted('create')).toBeUndefined()
        expect(wrapper.get('v-icon').attributes('color')).toBe('grey')
    } finally { wrapper.unmount() }
})

it('blocks the exercise dialog while folder-dependent actions are disabled', async () => {
    const wrapper = render('found', { disabled: true })
    try {
        expect(wrapper.get('[aria-disabled="true"]').attributes('role')).toBeUndefined()
        await wrapper.get('[aria-disabled="true"]').trigger('click')
        expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
        await wrapper.setProps({ disabled: false })
        await wrapper.get('[role="button"]').trigger('click')
        expect(wrapper.find('[role="dialog"]').exists()).toBe(true)
    } finally { wrapper.unmount() }
})

it('does not claim an assignment exists when only its folder is confirmed', async () => {
    const wrapper = render('found', { state: { ...state, status: 'found', assignmentStatus: 'missing' } })
    try {
        expect(wrapper.get('v-icon').attributes('color')).toBe('warning')
        await wrapper.get('[role="button"]').trigger('click')
        expect(wrapper.get('[role="dialog"]').text()).toContain('Aufgabenstellung ist noch nicht bestätigt')
    } finally { wrapper.unmount() }
})

it('does not show a missing exercise warning for an existing imported work', () => {
    const wrapper = render('missing', { work: { ...work, status: { folder_imported_at: '2026-10-13T12:54:00Z' } } })
    expect(wrapper.find('[role="img"]').exists()).toBe(false)
    wrapper.unmount()
})

it('does not show a missing exercise warning when only the server confirms an older import', () => {
    workDropboxStates.set('7:2:65', { has_import: true })
    const wrapper = render('missing')
    try {
        expect(wrapper.find('[role="img"]').exists()).toBe(false)
    } finally { wrapper.unmount(); workDropboxStates.delete('7:2:65') }
})

it('keeps the existing assignment accessible after importing results and linking its historical folder', async () => {
    workDropboxStates.set('7:2:65', { has_import: true, folder: { id: 'id:old', name: 'Originalordner' } })
    const wrapper = render('missing', { work: { ...work, title: 'Dateimanagement', status: {
        assessment_json_packages: [{ exercise_id: 'old' }], assessment_json_imports: [{ student_id: 101 }],
    } } })
    try {
        expect(wrapper.get('[role="img"]').attributes('color')).toBe('success')
        await wrapper.get('[role="button"]').trigger('click')
        expect(wrapper.get('[role="dialog"]').text()).toContain('Bestehende Leistungsfeststellung')
        expect(wrapper.get('[role="dialog"]').text()).toContain('Originalordner')
        expect(wrapper.get('[role="dialog"]').text()).not.toContain('Prüfungsordner bestätigt')
        expect(wrapper.findAllComponents({ name: 'WorkExercisePdf' })).toHaveLength(2)
        expect(wrapper.findAll('button').some(button => button.text() === 'Leistungsfeststellungsordner öffnen')).toBe(false)
    } finally { wrapper.unmount(); workDropboxStates.delete('7:2:65') }
})

it('uses the confirmed exercise folder for a work with existing results', async () => {
    const wrapper = render('found', { work: { ...work, status: {
        assessment_json_packages: [{ exercise_id: 'existing' }], assessment_json_imports: [{ student_id: 101 }],
    } } })
    try {
        await wrapper.get('[role="button"]').trigger('click')
        expect(wrapper.get('[role="dialog"]').text()).toContain('/Materialien/Prüfung')
        expect(wrapper.get('[role="dialog"]').text()).toContain('Angaben (PDF)')
    } finally { wrapper.unmount() }
})

it.each([['found', 'success', 'erstellt: Bestätigter Ordner'], ['missing', 'error', 'noch nicht erstellt'],
    ['checking', 'grey', 'wird geprüft'], ['unknown', 'grey', 'konnte nicht geprüft']])('distinguishes %s without another lookup', (status, color, label) => {
    const wrapper = render(status)
    expect(wrapper.get('v-icon').attributes('color')).toBe(color)
    expect(wrapper.get('v-icon').attributes('aria-label')).toContain(label)
    expect(wrapper.text()).toBe('mdi-clipboard-text-outline')
    expect(wrapper.find('button').exists()).toBe(false)
    wrapper.unmount()
})

const course = {
    id: 2, title: 'DGB · Gruppe 1', classes: ['3B'],
    teaching_entry_area: { entry_definitions: [{ category: 'Benotung', short_name: 'A5', name: 'Auftrag', maximum_points: 5 }] },
    students_info: [
        { id: 1, user_id: 101 }, { id: 2, user_id: 102 }, { id: 3, user_id: 103, canceled_at: '2026-10-01' },
        { id: 4, user_id: 104, deleted_at: '2026-10-01' }, { id: 5, user_id: 105 },
    ],
}
const savedWork = {
    ...work, title: 'E-Mails', type: 'A5', is_group_work: false,
    date_for_all_groups: '2026-10-19', finish_until_date: '2026-10-23', finish_until_time: null,
    description: 'PDF erstellen und per E-Mail abgeben.',
    groups: [{ name: 'Gruppe 1', date: state.date, student_ids: [101, 102, 103, 104] },
        { name: 'Gruppe 2', date: '2026-10-21', student_ids: [105] }],
}

function info(wrapper: ReturnType<typeof render>) {
    const terms = wrapper.findAll('dt')
    const values = wrapper.findAll('dd')
    return Object.fromEntries(terms.map((term, index) => [term.text(), values[index].text()]))
}

it('opens the completed LF as persistent read-only information for the selected date', async () => {
    const wrapper = render('found', { work: savedWork, course })
    await wrapper.get('[role="button"]').trigger('click')

    expect(wrapper.getComponent({ name: 'VDialog' }).props('persistent')).toBe(true)
    expect(info(wrapper)).toMatchObject({ Titel: 'E-Mails', Typ: 'A5 · Auftrag', Kurs: 'DGB · Gruppe 1', Klasse: '3B',
        Durchführung: '20.10.2026', Arbeitsform: 'Einzelarbeit',
        'Teilnehmer:innen aktuell': '2', 'Maximale Punkte': '5', 'Endgültige Abgabefrist': '23.10.2026' })
    expect(wrapper.text()).toContain('/Materialien/Prüfung')
    expect(wrapper.text()).toContain(savedWork.description)
    expect(info(wrapper).Prüfungsgruppe).toBeUndefined()
    expect(wrapper.find('input, textarea, [contenteditable="true"]').exists()).toBe(false)
    expect(wrapper.findAllComponents({ name: 'WorkExercisePdf' }).map(component => component.props('section')))
        .toEqual(['Angaben', 'Bewertungskriterien'])
    expect(wrapper.text()).toContain('Angaben (PDF)')
    expect(wrapper.text()).toContain('Bewertungskriterien (PDF)')
    expect(wrapper.text()).not.toContain('Ordner und Dateien anzeigen')
    await wrapper.findAll('button').find(button => button.text() === 'Schließen')!.trigger('click')
    expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
    wrapper.unmount()
})

it('shows the MC tests for the selected date and all groups, without mixing in other dates', async () => {
    const wrapper = render('found', { course, work: { ...savedWork, multiple_choice_test_titles: {
        11: 'E-Mails Gruppe 1', 12: 'Gemeinsamer Test', 13: 'E-Mails Gruppe 2',
    }, status: { multiple_choice_tests: {
        '2026-10-20': { work_id: 65, test_id: 11 }, all: { work_id: 65, test_id: 12 },
        '2026-10-21': { work_id: 65, test_id: 13 },
    } } } })
    try {
        await wrapper.get('[role="button"]').trigger('click')
        expect(info(wrapper)['MC-Tests']).toBe('E-Mails Gruppe 1, Gemeinsamer Test')
        expect(wrapper.get('[role="dialog"]').text()).not.toContain('E-Mails Gruppe 2')
    } finally { wrapper.unmount() }
})

it('shows the same test once and does not invent a title for an unverified work binding', async () => {
    const wrapper = render('found', { course, work: { ...savedWork, status: { multiple_choice_tests: {
        '2026-10-20': { work_id: 65, test_id: 11 }, all: { work_id: 65, test_id: 11 },
    } } } })
    try {
        await wrapper.get('[role="button"]').trigger('click')
        expect(info(wrapper)['MC-Test']).toBe('Nr. 11')
        await wrapper.setProps({ work: { ...savedWork, status: { multiple_choice_tests: { '2026-10-20': { work_id: 66, test_id: 11 } } } } })
        expect(info(wrapper)['MC-Test']).toBeUndefined()
    } finally { wrapper.unmount() }
})

it('also shows a linked MC test in the historical exercise dialog', async () => {
    workDropboxStates.set('7:2:65', { has_import: true })
    const wrapper = render('missing', { work: { ...savedWork, multiple_choice_test_titles: { 11: 'MC E-Mails' }, status: {
        assessment_json_packages: [{ exercise_id: 'old' }], assessment_json_imports: [{ student_id: 101 }],
        multiple_choice_tests: { '2026-10-20': { work_id: 65, test_id: 11 } },
    } } })
    try {
        await wrapper.get('[role="button"]').trigger('click')
        expect(info(wrapper)['MC-Test']).toBe('MC E-Mails')
    } finally { wrapper.unmount(); workDropboxStates.delete('7:2:65') }
})

it.each(['missing', 'checking', 'unknown'])('does not open an information dialog for %s LF status', async status => {
    const wrapper = render(status)
    await wrapper.get('span').trigger('click')
    expect(wrapper.find('[role="button"]').exists()).toBe(false)
    expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
    wrapper.unmount()
})

it.each(['enter', 'space'])('opens with the %s key and closes when the confirmed context changes', async key => {
    const wrapper = render('found')
    await wrapper.get('[role="button"]').trigger(`keydown.${key}`)
    expect(wrapper.find('[role="dialog"]').exists()).toBe(true)
    await wrapper.setProps({ date: '2026-10-21' })
    expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
    wrapper.unmount()
})

it('shows saved deadline times and uses active course members when no groups exist', async () => {
    const wrapper = render('found', { course, work: { ...savedWork, groups: [], finish_until_time: '00:00:00',
        communicated_deadline: { date: '2026-10-22', time: '15:45:00' } } })
    await wrapper.get('[role="button"]').trigger('click')
    expect(info(wrapper)).toMatchObject({ 'Teilnehmer:innen aktuell': '3', 'Endgültige Abgabefrist': '23.10.2026, 00:00 Uhr' })
    wrapper.unmount()
})

it.each([true, false])('excludes inactive accounts from participant counts with groups: %s', async grouped => {
    const roster = { ...course, students_info: [
        { id: 1, user_id: 101, is_active: false },
        { id: 2, user_id: 102, is_active: null },
        { id: 3, user_id: null, resolved_user_id: 103, is_active: true },
    ] }
    const wrapper = render('found', { course: roster, work: { ...savedWork,
        groups: grouped ? [{ date: state.date, student_ids: [101, 102, 103] }] : [] } })
    try {
        await wrapper.get('[role="button"]').trigger('click')
        expect(info(wrapper)['Teilnehmer:innen aktuell']).toBe('2')
    } finally { wrapper.unmount() }
})

it('never mixes another course or missing date assignment into the LF information', async () => {
    const wrapper = render('found', { course: { ...course, id: 3 }, work: savedWork })
    await wrapper.get('[role="button"]').trigger('click')
    expect(info(wrapper)).toMatchObject({ Kurs: 'Nicht angegeben', 'Teilnehmer:innen aktuell': 'Nicht bestätigt' })
    expect(info(wrapper)['Maximale Punkte']).toBeUndefined()
    await wrapper.setProps({ course, work: { ...savedWork, groups: [{ date: '2026-10-21', student_ids: [105] }] } })
    await wrapper.get('[role="button"]').trigger('click')
    expect(info(wrapper)['Teilnehmer:innen aktuell']).toBe('Nicht bestätigt')
    wrapper.unmount()
})

it('keeps previous work, date and account results neutral', async () => {
    const wrapper = render('found')
    await wrapper.setProps({ work: { ...work, id: 66 } })
    expect(wrapper.get('v-icon').attributes('color')).toBe('grey')
    await wrapper.setProps({ work, date: '2026-10-21' })
    expect(wrapper.get('v-icon').attributes('color')).toBe('grey')
    await wrapper.setProps({ date: state.date })
    expect(wrapper.get('v-icon').attributes('color')).toBe('success')
    useAdminStore().config.user.id = 8
    await wrapper.vm.$nextTick()
    expect(wrapper.get('v-icon').attributes('color')).toBe('grey')
    wrapper.unmount()
})
