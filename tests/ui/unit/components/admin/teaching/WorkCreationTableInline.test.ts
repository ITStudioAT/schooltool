import { afterEach, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import axios from 'axios'
import CourseTable from '@/pages/admin/teaching/overview/components/CourseTable.vue'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useCourseStore } from '@/stores/admin/teaching/CourseStore'
import { useCourseStudentEntryStore } from '@/stores/admin/teaching/CourseStudentEntryStore'
import { clearWorkDropboxStates, workDropboxStates } from '@/helpers/workDropbox'
import WorkTitleEditor from '@/pages/admin/teaching/overview/components/WorkTitleEditor.vue'

vi.mock('vue-filepond/dist/vue-filepond.esm.js', () => ({ default: () => ({
    name: 'FilePond', props: ['disabled'], emits: ['updatefiles'], template: '<div data-testid="filepond" />',
}) }))

afterEach(() => {
    clearWorkDropboxStates()
    sessionStorage.clear()
    vi.unstubAllGlobals()
    vi.restoreAllMocks()
})

it('uses the saved automatic workflow to choose and link the learning module after one creation', async () => {
    const pinia = createTestingPinia({ createSpy: vi.fn })
    useAdminStore(pinia).config = { user: { id: 7 }, roles: ['teacher'], selected_school: { id: 1 }, selected_schoolyear: { id: 2 } } as never
    const date = { id: 1, date: '2026-10-20' }
    useCourseStore(pinia).selected_course = {
        id: 20, title: 'Kurs', school_id: 1, schoolyear_id: 2, user_id: 7, students_info: [{ id: 12, user_id: 12 }], course_dates: [date],
        teacher_teaching_schema: { works: [{ short_name: 'SA', name: 'Schularbeit' }] },
    } as never
    const handshake = JSON.stringify({ schema_version: 1, module_id: 'a263b873-4f27-4167-90f0-7d94ea0f67fa' })
    const saved = { id: 42, teaching_course_id: 20, type: 'SA', title: 'Beispiel', groups: [], status: {}, automation_enabled: true,
        is_group_work: false, date_for_all_groups: date.date, finish_until_date: date.date,
        submission_method: { channel: 'portal', email: null } }
    let persisted = false
    vi.mocked(useCourseStudentEntryStore(pinia).indexTableData).mockImplementation(async () => ({
        data: [], behaviour_entries: [], course_works: persisted ? [saved] : [],
    }))
    const linkedState = { connected: true, module_link: { folder: { id: 'id:module' } }, link_preparation: { status: 'initialized' } }
    let dropboxState = { connected: true }
    let finishCreate!: (value: unknown) => void
    const checkedModule = { can_link: true, proof: 'proof', candidate: { folder_path: '/Materialien/Beispiel' } }
    const moduleUrl = '/api/admin/teaching/course_works/42/dropbox/folder'
    const post = vi.fn().mockImplementation((url, data) => {
        if (url === '/api/admin/teaching/course_works') return new Promise(resolve => { finishCreate = resolve })
        if (url === moduleUrl && data.resolve) return Promise.resolve({ data: checkedModule })
        if (url === moduleUrl) {
            dropboxState = linkedState
            return Promise.resolve({ data: dropboxState })
        }
        throw new Error('Unexpected request: ' + url)
    })
    vi.spyOn(axios, 'post').mockImplementation(post)
    vi.spyOn(axios, 'get').mockImplementation(async () => ({ data: dropboxState }))
    vi.stubGlobal('axios', axios)
    const wrapper = mount(CourseTable, {
        props: { view: 'entries' },
        global: { plugins: [pinia], stubs: {
            'v-dialog': { props: ['modelValue'], template: '<section v-if="modelValue" role="dialog"><slot /></section>' },
            'v-btn': { props: ['disabled'], template: '<button :disabled="disabled"><slot /></button>' },
            'v-text-field': { props: ['modelValue', 'label'], emits: ['update:modelValue'],
                template: '<label>{{ label }}<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" /></label>' },
            ItsGridBox: { template: '<div><slot /></div>' }, WorkExerciseExport: true,
            WorkFolderStatus: true, WorkExerciseStatus: true, WorkEvaluationImport: true, WorkStudentDeadline: true,
            CourseStudentNotes: true, CourseStudentIndicators: true, CurriculumPdfPreview: true, ItsRichTextEditor: true,
            'v-tab': true, 'v-tabs': true, 'v-textarea': true, 'v-date-input': true, 'v-list-subheader': true,
            'v-divider': true, 'v-checkbox': true,
        } },
    })
    try {
        const vm = wrapper.vm as any
        await wrapper.get('[aria-label$=": neue Arbeit anlegen"]').trigger('click')
        await flushPromises()
        const form = wrapper.get('.course-table-date-work-form')
        const findButton = (label: string) => wrapper.findAll('button').find(item => item.text() === label && item.isVisible())
        const button = (label: string) => findButton(label)!
        const createRequests = () => post.mock.calls.filter(([url]) => url === '/api/admin/teaching/course_works')
        expect((form.element as HTMLElement).style.display).toBe('none')
        expect(wrapper.text()).toContain('1. Typ und Titel')
        expect(findButton('Dropbox prüfen')).toBeUndefined()
        expect(button('Weiter').attributes('disabled')).toBeDefined()
        await button('SA - Schularbeit').trigger('click')
        expect(button('Weiter').attributes('disabled')).toBeDefined()
        const titleInput = () => wrapper.findAll('label').find(label => label.text().startsWith('Titel'))!.get('input')
        await titleInput().setValue('   ')
        expect(button('Weiter').attributes('disabled')).toBeDefined()
        await titleInput().setValue('Beispiel')
        await button('Weiter').trigger('click')
        expect(wrapper.text()).toContain('2. Einstellungen der Arbeit')
        const assessment = wrapper.get('[aria-label="Beurteilungsart"]')
        expect(assessment.text()).toContain('Manuelle Beurteilung')
        expect(assessment.text()).toContain('Automatische Beurteilung')
        expect(findButton('Ohne Online-Test fortfahren')).toBeUndefined()
        expect(wrapper.findComponent({ name: 'FilePond' }).exists()).toBe(false)
        await button('Zurück zu Typ und Titel').trigger('click')
        expect(button('SA - Schularbeit').attributes('aria-pressed')).toBe('true')
        expect(titleInput().element.value).toBe('Beispiel')
        await button('Weiter').trigger('click')
        expect(post).not.toHaveBeenCalled()

        const automatic = button('Automatische Beurteilung')
        await automatic.trigger('click')
        expect(automatic.attributes('aria-pressed')).toBe('true')
        await wrapper.get('input[value="portal"]').setValue(true)
        expect(post).not.toHaveBeenCalled()
        const save = button('Speichern')
        await save.trigger('click')
        await flushPromises()
        expect(save.attributes('disabled')).toBeDefined()
        await save.trigger('click')
        expect(createRequests()).toHaveLength(1)
        expect(createRequests()[0][1]).toMatchObject({
            title: saved.title, type: saved.type, teaching_course_id: saved.teaching_course_id,
            automation_enabled: true, finish_until_date: date.date, creation_request_id: expect.any(String),
            submission_method: saved.submission_method,
        })
        expect(createRequests()[0][1]).not.toHaveProperty('module_handshake')
        expect(wrapper.find('[aria-label="Ablauf der Arbeit"]').exists()).toBe(false)
        persisted = true
        finishCreate({ data: { data: saved } })
        await flushPromises()

        const workflow = () => wrapper.get('[aria-label="Ablauf der Arbeit"]')
        const titleEditor = () => wrapper.get('.course-table-work-header').getComponent(WorkTitleEditor)
        const choose = () => workflow().findAll('button').find(item => item.text() === 'Lernmodul auswählen')!
        expect(workflow().text()).toContain('Vorbereiten')
        expect(titleEditor().props()).toMatchObject({ title: saved.title, canEdit: true })
        expect(choose().element.disabled).toBe(false)
        expect(wrapper.findComponent({ name: 'FilePond' }).exists()).toBe(false)

        await choose().trigger('click')
        await flushPromises()
        const picker = () => wrapper.getComponent({ name: 'FilePond' })
        expect(picker().props('disabled')).toBe(false)
        picker().vm.$emit('updatefiles', [{ file: { name: 'andere.json', size: handshake.length, text: async () => handshake } }])
        await flushPromises()
        expect(post).toHaveBeenCalledOnce()
        picker().vm.$emit('updatefiles', [{ file: { name: 'handshake.json', size: handshake.length, text: async () => handshake } }])
        await flushPromises()
        expect(post.mock.calls.at(-1)?.slice(0, 2)).toEqual([
            moduleUrl, { handshake, filename: 'handshake.json', resolve: true },
        ])
        expect(wrapper.get('[data-testid="module-folder-path"]').text()).toBe('/Materialien/Beispiel')
        await button('Verknüpfen und Prüfungsordner anlegen').trigger('click')
        await flushPromises()
        expect(post.mock.calls.at(-1)?.slice(0, 2)).toEqual([
            moduleUrl, { handshake, filename: 'handshake.json', proof: 'proof' },
        ])
        expect(workDropboxStates.get('7:20:42')?.module_link.folder.id).toBe('id:module')
        vm.closeWorkDialog()
        await flushPromises()
        await wrapper.get('.course-table-work-summary').trigger('click')
        await flushPromises()
        expect(workflow().text()).toContain('Vorbereiten')
        expect(vm.workDialogForm).toMatchObject({ id: 42, automation_enabled: true, finish_until_date: date.date })
        expect(createRequests()).toHaveLength(1)
    } finally { wrapper.unmount() }
})
