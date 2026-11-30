import { afterEach, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import axios from 'axios'
import CourseTable from '@/pages/admin/teaching/overview/components/CourseTable.vue'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useCourseStore } from '@/stores/admin/teaching/CourseStore'
import { clearWorkDropboxStates, workDropboxStates } from '@/helpers/workDropbox'
import WorkTitleEditor from '@/pages/admin/teaching/overview/components/WorkTitleEditor.vue'

vi.mock('vue-filepond/dist/vue-filepond.js', () => ({ default: () => ({
    name: 'FilePond', props: ['disabled'], emits: ['updatefiles'], template: '<div data-testid="filepond" />',
}) }))

afterEach(() => {
    clearWorkDropboxStates()
    sessionStorage.clear()
    vi.unstubAllGlobals()
    vi.restoreAllMocks()
})

it.each([false, true])('creates once and continues or retries a partial folder in the table: %s', async partial => {
    const pinia = createTestingPinia({ createSpy: vi.fn })
    useAdminStore(pinia).config = { user: { id: 7 }, roles: ['teacher'], selected_school: { id: 1 }, selected_schoolyear: { id: 2 } } as never
    const date = { id: 1, date: '2026-10-20' }
    useCourseStore(pinia).selected_course = {
        id: 20, title: 'Kurs', school_id: 1, schoolyear_id: 2, user_id: 7, students_info: [{ id: 12, user_id: 12 }], course_dates: [date],
        teacher_teaching_schema: { works: [{ short_name: 'SA', name: 'Schularbeit' }] },
    } as never
    const handshake = JSON.stringify({ schema_version: 1, module_id: 'a263b873-4f27-4167-90f0-7d94ea0f67fa' })
    const saved = { id: 42, teaching_course_id: 20, type: 'SA', title: 'Beispiel', groups: [], status: {}, automation_enabled: true,
        is_group_work: false, date_for_all_groups: date.date }
    const linkedState = { connected: true, module_link: { folder: { id: 'id:module' } }, link_preparation: { status: 'initialized' } }
    let finishCreate!: (value: unknown) => void
    let folderRetries = 0
    const post = vi.fn().mockImplementation((url, data) => {
        if (url === '/api/admin/teaching/course_works') return new Promise(resolve => { finishCreate = resolve })
        if (url === '/api/admin/teaching/course_works/module-preview') return Promise.resolve({ data: { can_link: true, proof: 'proof',
            candidate: { folder_path: '/Materialien/Beispiel' }, message: 'Online geprüft.' } })
        if (url === '/api/admin/teaching/course_works/42/dropbox/folder' && data.retry_preparation) {
            folderRetries++
            return Promise.resolve({ data: folderRetries === 1 ? {
                ...linkedState, link_preparation: { status: 'partial', message: 'Ordneranlage noch offen' },
            } : linkedState })
        }
        throw new Error(`Unexpected request: ${url}`)
    })
    vi.spyOn(axios, 'post').mockImplementation(post)
    vi.spyOn(axios, 'get').mockResolvedValue({ data: linkedState })
    vi.stubGlobal('axios', axios)
    const wrapper = mount(CourseTable, {
        props: { view: 'entries' },
        global: { plugins: [pinia], stubs: {
            'v-dialog': { props: ['modelValue'], template: '<section v-if="modelValue" role="dialog"><slot /></section>' },
            'v-btn': { props: ['disabled'], template: '<button :disabled="disabled"><slot /></button>' },
            'v-text-field': { props: ['modelValue', 'label'], emits: ['update:modelValue'],
                template: '<label>{{ label }}<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" /></label>' },
            ItsGridBox: { template: '<div><slot /></div>' }, WorkExerciseExport: true, WorkDeliveryStatus: true,
            WorkFolderStatus: true, WorkExerciseStatus: true, WorkEvaluationImport: true, WorkStudentDeadline: true,
            CourseStudentNotes: true, CourseStudentIndicators: true, CurriculumPdfPreview: true, ItsRichTextEditor: true,
            'v-tab': true, 'v-tabs': true, 'v-textarea': true, 'v-date-input': true, 'v-list-subheader': true,
            'v-divider': true, 'v-checkbox': true,
        } },
    })
    try {
        const vm = wrapper.vm as any
        vm.loadCourseTableData = vi.fn().mockResolvedValue(true)
        vm.openNewWorkDialog(date)
        await flushPromises()
        const form = wrapper.get('.course-table-date-work-form')
        const button = (label: string) => wrapper.findAll('button').find(item => item.text() === label)!
        const createRequests = () => post.mock.calls.filter(([url]) => url === '/api/admin/teaching/course_works')
        expect((form.element as HTMLElement).style.display).toBe('none')
        expect(button('Dropbox prüfen').attributes('disabled')).toBeDefined()
        wrapper.getComponent({ name: 'FilePond' }).vm.$emit('updatefiles', [{ file: {
            name: 'handshake.json', size: handshake.length, text: async () => handshake,
        } }])
        await flushPromises()
        expect(post).not.toHaveBeenCalled()
        await button('Dropbox prüfen').trigger('click')
        await flushPromises()
        expect(post).toHaveBeenCalledExactlyOnceWith('/api/admin/teaching/course_works/module-preview', {
            teaching_course_id: 20, filename: 'handshake.json', handshake,
        })
        expect(wrapper.text()).toContain('/Materialien/Beispiel')
        expect((form.element as HTMLElement).style.display).toBe('none')
        await button('Ordner bestätigen und weiter').trigger('click')
        expect((form.element as HTMLElement).style.display).toBe('')
        await button('SA - Schularbeit').trigger('click')
        await form.findAll('label').find(label => label.text().startsWith('Titel'))!.get('input').setValue('Beispiel')
        const create = button('Arbeit und Prüfungsordner anlegen')
        expect(create.attributes('disabled')).toBeUndefined()
        await create.trigger('click')
        await flushPromises()
        expect(create.attributes('disabled')).toBeDefined()
        await create.trigger('click')
        expect(createRequests()).toHaveLength(1)
        expect(createRequests()[0][1]).toMatchObject({
            title: 'Beispiel', teaching_course_id: 20, creation_request_id: expect.any(String),
            module_handshake: { handshake, filename: 'handshake.json', proof: 'proof' },
        })
        finishCreate({ data: { data: saved, ...(partial ? { module_preparation_message: 'Ordnerprüfung fehlgeschlagen' } : {}) } })
        await flushPromises()
        const titleEditor = wrapper.get('.course-table-work-header').getComponent(WorkTitleEditor)
        expect(titleEditor.props('canEdit')).toBe(true)
        expect(titleEditor.find('input').exists()).toBe(false)
        expect(createRequests()).toHaveLength(1)
        expect(post.mock.calls.filter(([url]) => url.endsWith('/dropbox/folder'))).toHaveLength(0)
        if (partial) {
            expect(wrapper.text()).toContain('Ordnerprüfung fehlgeschlagen')
            await button('Prüfungsordner erneut anlegen').trigger('click')
            await flushPromises()
            expect(wrapper.text()).toContain('Ordneranlage noch offen')
            await button('Prüfungsordner erneut anlegen').trigger('click')
            await flushPromises()
            expect(post.mock.calls.at(-1)?.slice(0, 2)).toEqual([
                '/api/admin/teaching/course_works/42/dropbox/folder', { retry_preparation: true },
            ])
            expect(createRequests()).toHaveLength(1)
            expect(workDropboxStates.get('7:20:42')?.module_link.folder.id).toBe('id:module')
            expect(wrapper.text()).not.toContain('Ordnerprüfung fehlgeschlagen')
            expect(wrapper.text()).not.toContain('Ordneranlage noch offen')
        }
        expect(button('Prüfungsordner erneut anlegen')).toBeUndefined()
        expect(wrapper.find('[data-testid="work-module-inline"]').exists()).toBe(false)
        expect(wrapper.findAll('button').some(button => button.text() === 'Verknüpfen und Prüfungsordner anlegen')).toBe(false)
        expect(vm.dateHandshakeNotice).toBe('')
    } finally { wrapper.unmount() }
})
