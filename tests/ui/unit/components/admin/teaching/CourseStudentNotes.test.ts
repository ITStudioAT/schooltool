import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { flushPromises, mount } from '@vue/test-utils'
import { defineComponent, nextTick, reactive } from 'vue'
import { createVuetify } from 'vuetify'
import { VBtn } from 'vuetify/components/VBtn'
import { VChip } from 'vuetify/components/VChip'
import { VTooltip } from 'vuetify/components/VTooltip'
import axios from 'axios'
import CourseStudentNotes from '@/pages/admin/teaching/overview/components/CourseStudentNotes.vue'
import CourseTable from '@/pages/admin/teaching/overview/components/CourseTable.vue'
import CourseStudentIndicators from '@/pages/admin/teaching/overview/components/CourseStudentIndicators.vue'
import { useCourseStore } from '@/stores/admin/teaching/CourseStore'
import { useCourseBehaviourEntryStore } from '@/stores/admin/teaching/CourseBehaviourEntryStore'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useCourseStudentCategoryEvaluationStore } from '@/stores/admin/teaching/CourseStudentCategoryEvaluationStore'

vi.mock('axios', () => ({ default: { get: vi.fn(), put: vi.fn() } }))

const ActivatorOnlyHoverDetails = defineComponent({
    setup(_, { slots }) {
        return () => slots.activator?.({ props: {} })
    },
})

function mountIndicators(options) {
    return mount(CourseStudentIndicators, {
        ...options,
        global: {
            ...options.global,
            stubs: { CourseStudentHoverDetails: ActivatorOnlyHoverDetails, ...options.global?.stubs },
        },
    })
}

function setupNotes(email = '') {
    const student = { id: 12, course_student_id: 71, user_id: 12, last_name: 'Test', first_name: 'Anna', email, comment: '<p>Bisher</p>', stars: [] }
    const course = { id: 18, students_info: [student], teacher_teaching_notifications: [{ short_name: 'E', name: 'Erinnerung' }] }
    const store = useCourseStore()
    store.selected_course = course as never
    store.courses = [course] as never
    const wrapper = mount(CourseStudentNotes, {
        props: { course: store.selected_course },
        global: { stubs: {
            ItsRichTextEditor: true,
            CourseStudentFiles: true,
            'v-textarea': true,
            'v-checkbox': {
                props: ['modelValue', 'label', 'disabled'],
                emits: ['update:modelValue'],
                template: '<label><input type="checkbox" :checked="modelValue" :disabled="disabled" @change="$emit(\'update:modelValue\', $event.target.checked)">{{ label }}</label>',
            },
        } },
    })
    const vm = wrapper.vm as any
    return { wrapper, vm, student, store }
}

describe('Course student quick notes', () => {
    afterEach(() => {
        vi.unstubAllGlobals()
    })

    it('shows the email below the name and copies it with one click', async () => {
        const writeText = vi.fn().mockResolvedValue(undefined)
        vi.stubGlobal('navigator', { clipboard: { writeText } })
        const { wrapper, vm, student } = setupNotes(' anna@example.test ')
        vm.open(student)
        await flushPromises()
        const emailButton = wrapper.get('[data-testid="student-notes-email"]')
        expect(emailButton.text()).toBe('anna@example.test')
        expect(emailButton.attributes('append-icon')).toBe('mdi-content-copy')
        expect(emailButton.element.previousElementSibling?.textContent).toBe('Test, Anna')
        await emailButton.trigger('click')
        await flushPromises()
        expect(writeText).toHaveBeenCalledExactlyOnceWith('anna@example.test')
        expect(wrapper.get('[role="status"]').text()).toBe('E-Mail-Adresse kopiert.')
        vm.close()
        expect(vm.emailCopyMessage).toBe('')
        wrapper.unmount()
    })

    it('omits the email control when the address is empty', async () => {
        const { wrapper, vm, student } = setupNotes('   ')
        vm.open(student)
        await flushPromises()
        expect(wrapper.find('[data-testid="student-notes-email"]').exists()).toBe(false)
        wrapper.unmount()
    })

    it('opens the files of the student whose name dialog is selected', async () => {
        const { wrapper, vm, student } = setupNotes()
        vm.open(student)
        await flushPromises()
        const button = wrapper.findAll('v-btn').find(item => item.text() === 'Zugehörige Dateien')
        expect(button).toBeDefined()
        await button!.trigger('click')
        const files = wrapper.getComponent({ name: 'CourseStudentFiles' })
        expect(files.props('courseId')).toBe(18)
        expect(files.props('student')).toMatchObject({ course_student_id: 71 })
        files.vm.$emit('close')
        await flushPromises()
        expect(wrapper.findComponent({ name: 'CourseStudentFiles' }).exists()).toBe(false)
        wrapper.unmount()
    })

    it('reports a clipboard failure without showing success', async () => {
        vi.stubGlobal('navigator', { clipboard: { writeText: vi.fn().mockRejectedValue(new Error('Denied')) } })
        const { wrapper, vm, student } = setupNotes('anna@example.test')
        vm.open(student)
        await flushPromises()
        await wrapper.get('[data-testid="student-notes-email"]').trigger('click')
        await flushPromises()
        expect(wrapper.get('[role="status"]').text()).toBe('E-Mail-Adresse konnte nicht kopiert werden.')
        wrapper.unmount()
    })

    it('removes only the selected star and updates the visible list', async () => {
        const { wrapper, vm, student, store } = setupNotes()
        const first = { id: 'first', comment: 'Hilfsbereit' }
        const second = { id: 'second', comment: 'Gute Leistung' }
        student.stars.push(first as never, second as never)
        const save = vi.spyOn(store, 'updateStudentMetadata').mockImplementation(async (courseId, studentId, changes) => {
            store.applyStudentMetadata(courseId, studentId, changes)
            return true
        })
        vm.open(student, 'star')
        await flushPromises()
        await wrapper.findAll('[aria-label="Stern entfernen"]')[0].trigger('click')
        await flushPromises()
        expect(save).toHaveBeenCalledWith(18, 12, { stars: [second] })
        expect(vm.student.stars).toEqual([second])
        expect(vm.isOpen).toBe(true)
        expect(wrapper.findAll('[aria-label="Stern entfernen"]')).toHaveLength(1)
        wrapper.unmount()
    })

    it('removes an existing reminder without saving the new reminder draft', async () => {
        const { wrapper, vm, student } = setupNotes()
        const behaviourStore = useCourseBehaviourEntryStore()
        const entry = { id: 55, teaching_course_id: 18, user_id: 12, kind: 'notification', description: 'Unterlagen' }
        behaviourStore.courseEntries = [entry] as never
        const remove = vi.spyOn(behaviourStore, 'destroy').mockImplementation(async () => {
            behaviourStore.courseEntries = []
            return true
        })
        vm.open(student, 'reminder')
        await flushPromises()
        vm.reminder.description = 'Neuer Entwurf'
        await wrapper.find('[aria-label="Erinnerung entfernen"]').trigger('click')
        await flushPromises()
        expect(remove).toHaveBeenCalledWith(55)
        expect(vm.reminders).toEqual([])
        expect(vm.reminder.description).toBe('Neuer Entwurf')
        expect(vm.isOpen).toBe(true)
        wrapper.unmount()
    })

    it('keeps a star after a failed removal and blocks duplicate requests', async () => {
        const { wrapper, vm, student, store } = setupNotes()
        student.stars.push({ id: 'first', comment: 'Hilfsbereit' } as never)
        let finish: (value: boolean) => void = () => {}
        const save = vi.spyOn(store, 'updateStudentMetadata').mockReturnValue(new Promise(resolve => { finish = resolve }))
        vm.open(student, 'star')
        const star = vm.student.stars[0]
        const pending = vm.removeEntry('star', star, 0)
        await vm.removeEntry('star', star, 0)
        expect(save).toHaveBeenCalledTimes(1)
        finish(false)
        await pending
        expect(vm.student.stars).toHaveLength(1)
        expect(vm.error).toContain('fehlgeschlagen')
        expect(vm.saving).toBe(false)
        wrapper.unmount()
    })

    beforeEach(() => {
        setActivePinia(createPinia())
        vi.clearAllMocks()
        vi.spyOn(useCourseBehaviourEntryStore(), 'indexByCourse').mockResolvedValue(true)
    })

    it('opens a student draft with all four actions without changing saved data', async () => {
        const { wrapper, vm, student } = setupNotes()
        vm.open(student)
        await flushPromises()
        expect(wrapper.text()).toContain('Kommentar')
        expect(wrapper.text()).toContain('Erinnerung')
        expect(wrapper.text()).toContain('Star')
        expect(wrapper.text()).toContain('Besondere Informationen')
        vm.comment = 'Entwurf'
        expect(student.comment).toBe('<p>Bisher</p>')
        vm.close()
        expect(vm.isOpen).toBe(false)
        wrapper.unmount()
    })

    it('saves comments through the course metadata action', async () => {
        const { wrapper, vm, student, store } = setupNotes()
        const save = vi.spyOn(store, 'updateStudentMetadata').mockResolvedValue(true)
        vm.open(student)
        vm.comment = '<p>Neuer Kommentar</p>'
        await vm.save()
        expect(save).toHaveBeenCalledWith(18, 12, { comment: '<p>Neuer Kommentar</p>' })
        expect(vm.isOpen).toBe(false)
        wrapper.unmount()
    })

    it('requires a star reason and preserves previous stars', async () => {
        const { wrapper, vm, student, store } = setupNotes()
        const prior = { id: 'prior', value: 1, comment: 'Hilfreich', date: '2026-09-01' }
        student.stars.push(prior as never)
        const save = vi.spyOn(store, 'updateStudentMetadata').mockResolvedValue(true)
        vm.open(student, 'star')
        vm.starReason = '   '
        await vm.save()
        expect(save).not.toHaveBeenCalled()
        vm.starReason = '  Gute Präsentation  '
        vm.starDate = '2026-09-05'
        await vm.save()
        expect(save).toHaveBeenCalledWith(18, 12, { stars: [prior, expect.objectContaining({ value: 1, comment: 'Gute Präsentation', date: '2026-09-05' })] })
        expect(vm.starReason).toBe('')
        expect(vm.isOpen).toBe(false)
        wrapper.unmount()
    })

    it.each(['', '14:30'])('records a reminder without a type and with optional time %s', async (dueTime) => {
        const { wrapper, vm, student } = setupNotes()
        const save = vi.spyOn(useCourseBehaviourEntryStore(), 'store').mockResolvedValue({ data: { id: 1 } })
        vm.open(student, 'reminder')
        await flushPromises()
        vm.reminder = { description: '  Unterlagen mitbringen  ', dueDate: '2026-09-10', dueTime }
        await vm.save()
        expect(save).toHaveBeenCalledWith(expect.objectContaining({ teaching_course_id: 18, user_id: 12, kind: 'notification', description: 'Unterlagen mitbringen', is_due: true, due_date: '2026-09-10', due_time: dueTime || null, is_done: false, done_date: null }))
        expect(save.mock.calls[0][0]).not.toHaveProperty('type')
        expect(axios.put).not.toHaveBeenCalled()
        expect(vm.reminder.description).toBe('')
        expect(vm.isOpen).toBe(false)
        wrapper.unmount()
    })

    it.each([
        [false, false], [true, false], [false, true], [true, true],
    ])('saves independent email choices for student %s and teacher %s', async (emailStudent, emailTeacher) => {
        const { wrapper, vm, student } = setupNotes()
        const save = vi.spyOn(useCourseBehaviourEntryStore(), 'store').mockResolvedValue({ data: { id: 1 } })
        vm.open(student, 'reminder')
        await flushPromises()
        expect(vm.reminder.emailStudent).toBe(false)
        expect(vm.reminder.emailTeacher).toBe(true)
        const checkboxes = wrapper.findAll('input[type="checkbox"]')
        expect(checkboxes).toHaveLength(2)
        vm.reminder.description = 'Unterlagen mitbringen'
        await checkboxes[0].setValue(emailStudent)
        await checkboxes[1].setValue(emailTeacher)
        await vm.save()
        expect(save).toHaveBeenCalledWith(expect.objectContaining({
            remind_student_by_email: emailStudent,
            remind_teacher_by_email: emailTeacher,
        }))
        wrapper.unmount()
    })

    it('requires an account but no configured reminder types', async () => {
        const { wrapper, vm, student } = setupNotes()
        vm.open({ ...student, id: 'import:45', user_id: null }, 'reminder')
        expect(vm.canSave).toBe(false)
        expect(vm.reminderUnavailable).toContain('Benutzerkonto')
        await wrapper.setProps({ course: { id: 18, students_info: [student], teacher_teaching_notifications: [] } })
        vm.open(student, 'reminder')
        await flushPromises()
        vm.reminder.description = 'Unterlagen mitbringen'
        expect(vm.canSave).toBe(true)
        expect(vm.reminderUnavailable).toBe('')
        expect(wrapper.html()).not.toContain('Art der Erinnerung')
        expect(wrapper.html()).toContain('Uhrzeit (optional)')
        wrapper.unmount()
    })

    it('requires reminder text and a date and preserves a failed draft', async () => {
        const { wrapper, vm, student } = setupNotes()
        const save = vi.spyOn(useCourseBehaviourEntryStore(), 'store').mockResolvedValue(false)
        vm.open(student, 'reminder')
        await flushPromises()
        vm.reminder = { description: '   ', dueDate: '2026-09-10', dueTime: '' }
        expect(vm.canSave).toBe(false)
        vm.reminder = { description: 'Unterlagen', dueDate: '', dueTime: '12:00' }
        expect(vm.canSave).toBe(false)
        vm.reminder.dueDate = '2026-09-10'
        await vm.save()
        expect(save).toHaveBeenCalledTimes(1)
        expect(vm.reminder).toEqual({ description: 'Unterlagen', dueDate: '2026-09-10', dueTime: '12:00' })
        expect(vm.error).toContain('fehlgeschlagen')
        expect(vm.isOpen).toBe(true)
        wrapper.unmount()
    })

    it('loads confidential notes only on demand and only caches their presence flag', async () => {
        const { wrapper, vm, student, store } = setupNotes()
        vi.mocked(axios.get).mockResolvedValue({ data: { data: { special_information: 'Vertraulicher Hinweis', has_special_information: true } } })
        vi.mocked(axios.put).mockResolvedValue({ data: { data: { has_special_information: true } } })
        vm.open(student)
        expect(axios.get).not.toHaveBeenCalled()
        await vm.selectSection('special')
        expect(axios.get).toHaveBeenCalledWith('/api/admin/teaching/courses/18/students/71/special-information')
        expect(vm.specialInformation).toBe('Vertraulicher Hinweis')
        vm.specialInformation = '  Neue Information  '
        await vm.save()
        expect(axios.put).toHaveBeenCalledWith('/api/admin/teaching/courses/18/students/71/special-information', { special_information: 'Neue Information' })
        expect(store.selected_course?.students_info[0].has_special_information).toBe(true)
        expect(JSON.stringify(store.$state)).not.toContain('Neue Information')
        expect(vm.isOpen).toBe(false)
        expect(vm.specialInformation).toBe('')
        wrapper.unmount()
    })

    it('clears the badge after the confidential field is emptied and saved', async () => {
        const { wrapper, vm, student, store } = setupNotes()
        vi.mocked(axios.get).mockResolvedValue({ data: { data: { special_information: 'Bisher' } } })
        vi.mocked(axios.put).mockResolvedValue({ data: { data: { has_special_information: false } } })
        vm.open(student)
        await vm.selectSection('special')
        vm.specialInformation = ''
        await vm.save()
        expect(store.selected_course?.students_info[0].has_special_information).toBe(false)
        wrapper.unmount()
    })

    it('does not overwrite confidential notes when loading failed', async () => {
        const { wrapper, vm, student } = setupNotes()
        vi.mocked(axios.get).mockRejectedValue(new Error('offline'))
        vm.open(student)
        await vm.selectSection('special')
        expect(vm.canSave).toBe(false)
        await vm.save()
        expect(axios.put).not.toHaveBeenCalled()
        expect(vm.error).toContain('geladen')
        wrapper.unmount()
    })

    it('ignores late confidential responses after changing students', async () => {
        const { wrapper, vm, student } = setupNotes()
        let resolve: any
        vi.mocked(axios.get).mockReturnValue(new Promise((done) => { resolve = done }))
        vm.open(student)
        const pending = vm.selectSection('special')
        vm.close()
        vm.open({ ...student, id: 99, course_student_id: 72 })
        resolve({ data: { data: { special_information: 'Belongs to previous student' } } })
        await pending
        expect(vm.specialInformation).toBe('')
        expect(vm.specialLoaded).toBe(false)
        wrapper.unmount()
    })

    it('retains a failed draft and prevents duplicate submissions', async () => {
        const { wrapper, vm, student, store } = setupNotes()
        let resolve: any
        const save = vi.spyOn(store, 'updateStudentMetadata').mockReturnValue(new Promise((done) => { resolve = done }))
        vm.open(student, 'star')
        vm.starReason = 'Hilft anderen'
        const pending = vm.save()
        await vm.save()
        expect(save).toHaveBeenCalledTimes(1)
        resolve(false)
        await pending
        expect(vm.starReason).toBe('Hilft anderen')
        expect(vm.error).toContain('fehlgeschlagen')
        expect(vm.isOpen).toBe(true)
        wrapper.unmount()
    })

    it('waits for existing reminders before allowing a new save', async () => {
        const { wrapper, vm, student } = setupNotes()
        let resolve: any
        vi.mocked(useCourseBehaviourEntryStore().indexByCourse).mockReturnValue(new Promise((done) => { resolve = done }))
        const save = vi.spyOn(useCourseBehaviourEntryStore(), 'store').mockResolvedValue(true)
        vm.open(student, 'reminder')
        vm.reminder.description = 'Nicht vergessen'
        expect(vm.reminderLoading).toBe(true)
        await vm.save()
        expect(save).not.toHaveBeenCalled()
        resolve(true)
        await flushPromises()
        expect(vm.canSave).toBe(true)
        wrapper.unmount()
    })
})

describe('Course student profile dialog (Register mode)', () => {
    beforeEach(() => {
        setActivePinia(createPinia())
        vi.clearAllMocks()
        vi.spyOn(useCourseBehaviourEntryStore(), 'indexByCourse').mockResolvedValue(true)
        vi.mocked(axios.get).mockResolvedValue({ data: { data: { course_id: 18, logins: [{ course_student_id: 71, login_at: '12.11.2026  08:15' }] } } })
    })

    afterEach(() => {
        vi.unstubAllGlobals()
    })

    function setupProfile(options: { student?: Record<string, unknown>, course?: Record<string, unknown>, attendanceVisible?: boolean, props?: Record<string, unknown> } = {}) {
        const student = {
            id: 12, course_student_id: 71, user_id: 12, last_name: 'Test', first_name: 'Anna',
            schoolclass: '6B', email: 'anna@example.test', birth_date: '2014-05-12', age: 12,
            sem_1_grade: '2', sem_2_grade: '1', comment: '<p>Bisher</p>', stars: [],
            ...options.student,
        }
        const course = {
            id: 18, title: 'Informatik', schoolyear_id: 3, students_info: [student],
            teaching_show_student_age: true, teaching_show_student_last_login: true,
            teacher_teaching_notifications: [],
            ...options.course,
        }
        useAdminStore().config = {
            user: { id: 99, teaching_show_attendance: options.attendanceVisible !== false },
            selected_schoolyear: { id: 3, from: '2026-09-01', until: '2027-08-31', sem_2_start: '2027-02-01' },
        } as never
        const store = useCourseStore()
        store.selected_course = course as never
        store.courses = [course] as never
        const wrapper = mount(CourseStudentNotes, {
            props: { course: store.selected_course, profileMode: true, canOpenPerformanceEntries: true, ...options.props },
            global: { stubs: { ItsRichTextEditor: true, CourseStudentFiles: true, 'v-textarea': true, 'v-text-field': true, 'v-checkbox': true } },
        })
        return { wrapper, vm: wrapper.vm as any, student, course, store }
    }

    it('opens the name overview with identity, email copy, status chip, main navigation and no save outside editors', async () => {
        const writeText = vi.fn().mockResolvedValue(undefined)
        vi.stubGlobal('navigator', { clipboard: { writeText } })
        vi.mocked(axios.get).mockResolvedValue({
            data: { data: { course_id: 18, logins: [
                { course_student_id: 99, login_at: '01.11.2026  07:00' },
                { course_student_id: 71, login_at: '12.11.2026  08:15' },
            ] } },
        })
        const trigger = document.createElement('button')
        document.body.appendChild(trigger)
        const { wrapper, vm, student } = setupProfile({
            props: { studentPresencePercentage: () => 92 },
        })
        try {
            vm.open(student, 'overview', trigger)
            await flushPromises()

            expect(wrapper.get('.student-notes-name').text()).toBe('Test, Anna')
            expect(wrapper.get('.student-notes-subtitle').text()).toBe('6B · Informatik')
            expect(wrapper.get('[data-testid="student-status-chip-active"]').text()).toBe('Aktiv')
            await wrapper.get('[data-testid="student-notes-email"]').trigger('click')
            await flushPromises()
            expect(writeText).toHaveBeenCalledWith('anna@example.test')

            expect(wrapper.get('[data-testid="student-profile-tab-overview"]').attributes('aria-pressed')).toBe('true')
            expect(wrapper.get('[data-testid="student-profile-tab-performance"]').attributes('aria-pressed')).toBe('false')
            const navigation = wrapper.get('nav[aria-label="Schülerdetails"]')
            expect(navigation.text()).not.toContain('Notizen')
            for (const section of ['comment', 'reminder', 'star', 'special']) {
                expect(navigation.get(`[data-testid="student-notes-section-${section}"]`).attributes('aria-pressed')).toBe('false')
            }
            expect(wrapper.text()).toContain('Kontakt und Konto')
            expect(wrapper.text()).toContain('Anwesenheit und Noten')
            expect(wrapper.get('[data-testid="student-profile-birth"]').text()).toContain('12.05.2014 · 12 Jahre')
            expect(wrapper.get('[data-testid="student-profile-attendance"]').text()).toContain('92 %')
            expect(wrapper.get('[data-testid="student-profile-last-login"]').text()).toContain('12.11.2026, 08:15')
            expect(wrapper.get('[data-testid="student-profile-last-login"]').text()).not.toContain('01.11.2026')
            expect(vi.mocked(axios.get).mock.calls[0][0]).toBe('/api/admin/teaching/courses/18/student-login-dates?course_student_id=71')
            expect(wrapper.findAll('v-btn').some(button => button.text() === 'Speichern')).toBe(false)
            expect(vi.mocked(axios.get).mock.calls.every(([url]) => !String(url).includes('special-information'))).toBe(true)

            await wrapper.get('[data-testid="student-profile-tab-performance"]').trigger('click')
            await flushPromises()
            expect(wrapper.get('[data-testid="student-profile-tab-performance"]').attributes('aria-pressed')).toBe('true')
            const performance = wrapper.getComponent({ name: 'CourseStudentPerformance' })
            expect(performance.props('hideEarlyWarnings')).toBe(true)
            expect(performance.props('student')).toMatchObject({ id: 12 })
            expect(wrapper.findAll('v-btn').some(button => button.text() === 'Speichern')).toBe(false)
            expect(vi.mocked(axios.get).mock.calls.filter(([url]) => String(url).includes('student-login-dates'))).toHaveLength(1)

            await navigation.get('[data-testid="student-notes-section-comment"]').trigger('click')
            await flushPromises()
            expect(navigation.get('[data-testid="student-notes-section-comment"]').attributes('aria-pressed')).toBe('true')
            expect(wrapper.findAll('v-btn').some(button => button.text() === 'Speichern')).toBe(true)
            expect(axios.get.mock.calls.every(([url]) => !String(url).includes('special-information'))).toBe(true)

            await navigation.get('[data-testid="student-notes-section-special"]').trigger('click')
            await flushPromises()
            expect(axios.get.mock.calls.some(([url]) => String(url).includes('/students/71/special-information'))).toBe(true)
        } finally {
            wrapper.unmount()
            trigger.remove()
        }
    })

    it('keeps classic open behavior and hidden profile navigation without the profileMode prop', async () => {
        const { wrapper, vm, student } = setupNotes()
        vm.open(student)
        await flushPromises()
        expect(wrapper.find('[data-testid="student-profile-tab-overview"]').exists()).toBe(false)
        expect(vm.section).toBe('comment')
        expect(wrapper.findAll('v-btn').some(button => button.text() === 'Speichern')).toBe(true)
        wrapper.unmount()
    })

    it('shows scoped guardians with an email copy button and marks existing special information', async () => {
        const writeText = vi.fn().mockResolvedValue(undefined)
        vi.stubGlobal('navigator', { clipboard: { writeText } })
        vi.mocked(axios.get).mockResolvedValueOnce({
            data: { data: { course_id: 18, students: [{ course_student_id: 71, guardians: [
                { name: 'Testkontakt', email: 'kontakt@example.test', phones: ['0123456'] },
            ] }] } },
        })
        const { wrapper, vm, student } = setupProfile({
            student: { has_special_information: true },
            props: { tableIdentityDetails: { birthDetails: false, lastLogin: false } },
        })
        try {
            vm.open(student, 'overview')
            await flushPromises()

            expect(wrapper.text()).not.toContain('Kursstatus')
            expect(wrapper.text()).not.toContain('Kontostatus')
            expect(wrapper.find('[data-testid="student-profile-birth"]').exists()).toBe(false)
            expect(wrapper.find('[data-testid="student-profile-last-login"]').exists()).toBe(false)
            const guardians = wrapper.get('section[aria-labelledby="student-profile-guardians-heading"]')
            expect(guardians.text()).toContain('Testkontakt')
            expect(guardians.text()).toContain('0123456')
            await guardians.get('[aria-label="E-Mail-Adresse kopieren: kontakt@example.test"]').trigger('click')
            expect(writeText).toHaveBeenCalledExactlyOnceWith('kontakt@example.test')
            expect(wrapper.get('[prepend-icon="mdi-shield-alert-outline"]').text()).toContain('Besondere Informationen vorhanden')
            expect(axios.get).toHaveBeenCalledExactlyOnceWith(
                '/api/admin/teaching/courses/18/student-login-dates?table_guardians=1&course_student_id=71',
            )
        } finally {
            wrapper.unmount()
        }
    })

    it('shows V4 birth, age and last login only from the scoped profile response', async () => {
        vi.mocked(axios.get).mockResolvedValueOnce({
            data: { data: { course_id: 18, students: [
                { course_student_id: 99, birth_date: '2009-11-30', age: 17, login_at: '29.12.2026  07:11', guardians: [{ name: 'Fremdkontakt', email: '', phones: [] }] },
                { course_student_id: 71, birth_date: '2013-07-21', age: 13, login_at: '03.12.2026  14:05', guardians: [{ name: 'Synthetikkontakt', email: '', phones: [] }] },
            ] } },
        })
        const { wrapper, vm, student } = setupProfile({
            student: { birth_date: '2014-05-12', age: 12 },
            course: { teaching_show_student_age: false, teaching_show_student_last_login: false },
            props: {
                tableIdentityDetails: {
                    birthDetails: true,
                    lastLogin: true,
                    byMembership: { 71: { birth_date: '2001-01-01', age: 25, login_at: '01.01.2020  00:00' } },
                },
            },
        })
        try {
            vm.open(student, 'overview')
            await flushPromises()

            expect(axios.get).toHaveBeenCalledExactlyOnceWith(
                '/api/admin/teaching/courses/18/student-login-dates?table_birth_details=1&table_last_login=1&table_guardians=1&course_student_id=71',
            )
            expect(wrapper.get('[data-testid="student-profile-birth"]').text()).toContain('21.07.2013 · 13 Jahre')
            expect(wrapper.get('[data-testid="student-profile-last-login"]').text()).toContain('03.12.2026, 14:05')
            expect(wrapper.text()).not.toContain('12.05.2014')
            expect(wrapper.text()).not.toContain('01.01.2020')
            expect(wrapper.text()).not.toContain('30.11.2009')
            expect(wrapper.text()).not.toContain('29.12.2026')
            expect(wrapper.get('section[aria-labelledby="student-profile-guardians-heading"]').text()).toContain('Synthetikkontakt')
            expect(wrapper.text()).not.toContain('Fremdkontakt')
        } finally {
            wrapper.unmount()
        }
    })

    it('keeps V4 identity rows empty of foreign values when the GET returns no authorized row for the membership', async () => {
        vi.mocked(axios.get).mockResolvedValueOnce({
            data: { data: { course_id: 18, students: [
                { course_student_id: 99, birth_date: '2009-11-30', age: 17, login_at: '29.12.2026  07:11', guardians: [{ name: 'Fremdkontakt', email: '', phones: [] }] },
            ] } },
        })
        const { wrapper, vm, student } = setupProfile({
            props: { tableIdentityDetails: { birthDetails: true, lastLogin: true } },
        })
        try {
            vm.open(student, 'overview')
            await flushPromises()

            expect(axios.get).toHaveBeenCalledExactlyOnceWith(
                '/api/admin/teaching/courses/18/student-login-dates?table_birth_details=1&table_last_login=1&table_guardians=1&course_student_id=71',
            )
            expect(vm.isOpen).toBe(true)
            expect(wrapper.get('[data-testid="student-profile-birth"]').text()).toContain('Keine Angabe')
            expect(wrapper.get('[data-testid="student-profile-birth"]').text()).not.toContain('12.05.2014')
            const lastLogin = wrapper.get('[data-testid="student-profile-last-login"]').text()
            expect(lastLogin).not.toContain('29.12.2026')
            expect(lastLogin).not.toContain('07:11')
            expect(wrapper.get('section[aria-labelledby="student-profile-guardians-heading"]').text()).not.toContain('Fremdkontakt')
        } finally {
            wrapper.unmount()
        }
    })

    it('ignores stale V4 identity detail responses when switching between memberships', async () => {
        let resolveFirst: (value: unknown) => void = () => {}
        vi.mocked(axios.get)
            .mockImplementationOnce(() => new Promise((resolve) => { resolveFirst = resolve }) as never)
            .mockResolvedValueOnce({
                data: { data: { course_id: 18, students: [{ course_student_id: 72, birth_date: '2012-09-18', age: 14, login_at: '13.11.2026  09:30', guardians: [{ name: 'Zweitkontakt', email: '', phones: [] }] }] } },
            } as never)
        const { wrapper, vm, student, course } = setupProfile({
            props: { tableIdentityDetails: { birthDetails: true, lastLogin: true } },
        })
        const second = { ...student, id: 99, course_student_id: 72, first_name: 'Ben' }
        course.students_info.push(second as never)
        try {
            vm.open(student, 'overview')
            await wrapper.vm.$nextTick()
            vm.open(second, 'overview')
            await flushPromises()

            resolveFirst({
                data: { data: { course_id: 18, students: [{ course_student_id: 71, birth_date: '2014-02-10', age: 12, login_at: '01.10.2026  10:00', guardians: [{ name: 'Erstkontakt', email: '', phones: [] }] }] } },
            })
            await flushPromises()

            expect(vi.mocked(axios.get).mock.calls.map(([url]) => url)).toEqual([
                '/api/admin/teaching/courses/18/student-login-dates?table_birth_details=1&table_last_login=1&table_guardians=1&course_student_id=71',
                '/api/admin/teaching/courses/18/student-login-dates?table_birth_details=1&table_last_login=1&table_guardians=1&course_student_id=72',
            ])
            expect(wrapper.get('[data-testid="student-profile-birth"]').text()).toContain('18.09.2012 · 14 Jahre')
            expect(wrapper.get('[data-testid="student-profile-last-login"]').text()).toContain('13.11.2026, 09:30')
            expect(wrapper.text()).not.toContain('10.02.2014')
            expect(wrapper.text()).not.toContain('01.10.2026')
            const guardians = wrapper.get('section[aria-labelledby="student-profile-guardians-heading"]').text()
            expect(guardians).toContain('Zweitkontakt')
            expect(guardians).not.toContain('Erstkontakt')
        } finally {
            wrapper.unmount()
        }
    })

    it('hides birth, last login and attendance without their flags and requests no login dates', async () => {
        const { wrapper, vm, student } = setupProfile({
            student: { birth_date: '2014-05-12', age: 12 },
            course: { teaching_show_student_age: false, teaching_show_student_last_login: false },
            attendanceVisible: false,
        })
        vm.open(student, 'overview')
        await flushPromises()
        expect(wrapper.find('[data-testid="student-profile-birth"]').exists()).toBe(false)
        expect(wrapper.find('[data-testid="student-profile-last-login"]').exists()).toBe(false)
        expect(wrapper.find('[data-testid="student-profile-attendance"]').exists()).toBe(false)
        expect(axios.get).not.toHaveBeenCalled()
        wrapper.unmount()
    })

    it('ignores stale last login responses when switching students', async () => {
        let resolveFirst: (value: unknown) => void = () => {}
        vi.mocked(axios.get)
            .mockImplementationOnce(() => new Promise((resolve) => { resolveFirst = resolve }) as never)
            .mockResolvedValueOnce({ data: { data: { course_id: 18, logins: [{ course_student_id: 72, login_at: '13.11.2026  09:30' }] } } } as never)
        const { wrapper, vm, student, course } = setupProfile()
        const second = { ...student, id: 99, course_student_id: 72, first_name: 'Ben' }
        course.students_info.push(second as never)
        vm.open(student, 'overview')
        await wrapper.vm.$nextTick()
        vm.open(second, 'overview')
        await flushPromises()
        resolveFirst({ data: { data: { course_id: 18, logins: [{ course_student_id: 71, login_at: '01.10.2026  10:00' }] } } })
        await flushPromises()
        const text = wrapper.get('[data-testid="student-profile-last-login"]').text()
        expect(text).toContain('13.11.2026, 09:30')
        expect(text).not.toContain('01.10.2026')
        wrapper.unmount()
    })

    it('shows inactive, canceled and imported states without leaking or failing on missing values', async () => {
        const inactive = setupProfile({ student: { is_active: false } })
        inactive.vm.open(inactive.student, 'overview')
        await flushPromises()
        expect(inactive.wrapper.get('[data-testid="student-status-chip-inactive"]').text()).toBe('Konto inaktiv')
        expect(inactive.wrapper.text()).toContain('Konto inaktiv')
        inactive.wrapper.unmount()

        const canceled = setupProfile({ student: { canceled_at: '2026-11-02T10:00:00' } })
        canceled.vm.open(canceled.student, 'overview')
        await flushPromises()
        expect(canceled.wrapper.get('[data-testid="student-status-chip-canceled"]').text()).toBe('Storniert')
        expect(canceled.wrapper.text()).not.toContain('Kursstatus')
        canceled.wrapper.unmount()

        vi.mocked(axios.get).mockClear()
        const imported = setupProfile({
            student: { id: 'import:45', user_id: null, import116_id: 45, course_student_id: null, birth_date: null, sem_1_grade: '', sem_2_grade: '' },
        })
        imported.vm.open(imported.student, 'overview')
        await flushPromises()
        expect(imported.wrapper.get('[data-testid="student-status-chip-no-account"]').text()).toContain('Importiert')
        expect(imported.wrapper.get('[data-testid="student-profile-birth"]').text()).toContain('Keine Angabe')
        expect(imported.wrapper.get('[data-testid="student-profile-last-login"]').text()).toContain('Keine Kurszugehörigkeit')
        expect(imported.wrapper.text()).toContain('Keine Noten eingetragen.')
        expect(axios.get).not.toHaveBeenCalled()
        imported.wrapper.unmount()
    })

    it('renders early warnings only once, restricts entry editing in attendance mode and emits scoped entry requests', async () => {
        const warningEntry = { id: 501, type: 'FW', user_id: 12, teaching_course_id: 18, date: '2026-10-01' }
        const profilePerformance = {
            entries: [warningEntry], behaviourEntries: [], works: [], evaluations: [], gradingReport: null,
            loading: false, loadFailed: false,
        }
        const editable = setupProfile({ props: { profilePerformance } })
        editable.vm.open(editable.student, 'overview')
        await flushPromises()
        expect(editable.wrapper.findAll('.student-early-warning')).toHaveLength(1)
        expect(editable.wrapper.getComponent({ name: 'CourseStudentEarlyWarnings' }).props('editable')).toBe(true)
        await editable.wrapper.get('button.student-early-warning-title').trigger('click')
        expect(editable.wrapper.emitted('open-performance-entry')?.[0]).toEqual([
            expect.objectContaining({ id: 12 }),
            { source: 'assessment', id: 501 },
            editable.vm.openTrigger,
        ])
        await editable.vm.selectMainTab('performance')
        expect(editable.wrapper.find('.student-early-warnings').exists()).toBe(false)
        expect(editable.wrapper.getComponent({ name: 'CourseStudentPerformance' }).props('hideEarlyWarnings')).toBe(true)
        editable.wrapper.unmount()

        const attendanceMode = setupProfile({ props: { profilePerformance, canOpenPerformanceEntries: false } })
        attendanceMode.vm.open(attendanceMode.student, 'overview')
        await flushPromises()
        expect(attendanceMode.wrapper.getComponent({ name: 'CourseStudentEarlyWarnings' }).props('editable')).toBe(false)
        expect(attendanceMode.wrapper.find('button.student-early-warning-title').exists()).toBe(false)
        await attendanceMode.vm.selectMainTab('performance')
        expect(attendanceMode.wrapper.getComponent({ name: 'CourseStudentPerformance' }).props('openEntry')).toBeNull()
        attendanceMode.wrapper.unmount()
    })

    it('passes the original trigger and profile tab when starting an undated entry', async () => {
        const trigger = document.createElement('button')
        document.body.appendChild(trigger)
        const { wrapper, vm, student, store } = setupProfile({ props: { allowUndatedEntry: true } })
        const save = vi.spyOn(store, 'updateStudentMetadata').mockResolvedValue(true)
        try {
            vm.open(student, 'performance', trigger)
            await flushPromises()
            const newEntryButton = wrapper.findAll('v-btn').find(button => button.text() === 'Neuer Eintrag')
            expect(newEntryButton).toBeDefined()
            await newEntryButton!.trigger('click')
            await flushPromises()
            expect(wrapper.emitted('create-undated-entry')?.[0]).toEqual([
                expect.objectContaining({ id: 12, course_student_id: 71 }),
                trigger,
                'performance',
            ])
            expect(vm.isOpen).toBe(false)
            expect(save).not.toHaveBeenCalled()

            const secondTrigger = document.createElement('button')
            document.body.appendChild(secondTrigger)
            try {
                vm.open(student, 'overview', secondTrigger)
                await flushPromises()
                vm.close()
                vm.restoreFocus()
                expect(document.activeElement).toBe(secondTrigger)
            } finally {
                secondTrigger.remove()
            }
        } finally {
            wrapper.unmount()
            trigger.remove()
        }
    })
})

describe('CourseTable student profile performance handoff', () => {
    const methods = (CourseTable as any).methods
    const computed = (CourseTable as any).computed

    beforeEach(() => {
        setActivePinia(createPinia())
        vi.clearAllMocks()
    })

    function makeTableContext(course: Record<string, unknown>) {
        const context = reactive<Record<string, any>>({
            selected_course: course,
            entryStore: { courseEntries: [] },
            behaviourEntryStore: { courseEntries: [] },
            courseWorks: [],
            courseTableDataLoading: false,
            courseTableDataErrorId: null,
            config: { selected_schoolyear: { id: 3 } },
            worksVisible: true,
            uses_entry_areas_for_grading_schema: false,
            tableView: 'entries',
            entryTransfer: null,
            entrySaving: false,
            profileEvaluations: [],
            profileEvaluationsCourseId: null,
            profileGradingReport: null,
            profileGradingReportKey: null,
            profileGradingReportInputs: null,
            profilePerformanceLoading: false,
            profilePerformanceLoadFailed: false,
            profilePerformanceJob: null,
            profilePerformanceRequestId: 0,
            assignmentGradingReport: null,
            loadCourseTableData: vi.fn().mockResolvedValue(true),
            $refs: { studentNotes: { open: vi.fn(), closeForEntryDialog: vi.fn() } },
            $nextTick: nextTick,
            $el: { querySelectorAll: vi.fn(() => []) },
            isStudentCanceled: methods.isStudentCanceled,
            registeredStudentUserId: methods.registeredStudentUserId,
            openEntryDialog: vi.fn(),
            openStandaloneCellEntry: vi.fn(),
        })
        context.hasCurrentProfileGradingReport = () => methods.hasCurrentProfileGradingReport.call(context)
        context.ensureStudentProfilePerformance = () => methods.ensureStudentProfilePerformance.call(context)
        context.findStudentProfilePerformanceEntry = (student: unknown, ref: unknown) =>
            methods.findStudentProfilePerformanceEntry.call(context, student, ref)
        context.studentProfileFocusTrigger = (studentId: unknown) =>
            methods.studentProfileFocusTrigger.call(context, studentId)
        context.openStudentProfilePerformanceEntry = (student: unknown, ref: unknown) =>
            methods.openStudentProfilePerformanceEntry.call(context, student, ref)
        Object.defineProperty(context, 'studentProfilePerformance', {
            get: () => computed.studentProfilePerformance.call(context),
        })
        return context
    }

    it('scopes in-flight deduplication by course and keeps local category snapshots isolated on A to B races', async () => {
        const courseA = { id: 18, students_info: [] }
        const courseB = { id: 19, students_info: [] }
        const ctx = makeTableContext(courseA)
        let resolveA: (value: unknown) => void = () => {}
        let resolveB: (value: unknown) => void = () => {}
        vi.mocked(axios.get).mockImplementation((url) => {
            if (String(url).includes('course_id=18')) {
                return new Promise((resolve) => { resolveA = resolve }) as never
            }
            return new Promise((resolve) => { resolveB = resolve }) as never
        })

        const categoryStore = useCourseStudentCategoryEvaluationStore()
        categoryStore.evaluations = [{ id: 'global-other-course' }] as never

        const promiseA = ctx.ensureStudentProfilePerformance()
        await flushPromises()
        ctx.selected_course = courseB
        const promiseB = ctx.ensureStudentProfilePerformance()
        expect(promiseB).not.toBe(promiseA)
        await flushPromises()

        resolveA({ data: { data: [{ id: 1, teaching_course_id: 18, user_id: 12, value: 'A' }] } })
        await promiseA
        // B is still loading: A's late completion/finally must not clear B's job or loading flag or write A's categories.
        expect(ctx.profilePerformanceJob).not.toBeNull()
        expect(ctx.profilePerformanceLoading).toBe(true)
        expect(ctx.profileEvaluations).toEqual([])
        expect(ctx.ensureStudentProfilePerformance()).toBe(promiseB)

        resolveB({ data: { data: [{ id: 2, teaching_course_id: 19, user_id: 22, value: 'B' }] } })
        await promiseB
        expect(ctx.profileEvaluations).toEqual([{ id: 2, teaching_course_id: 19, user_id: 22, value: 'B' }])
        expect(ctx.profilePerformanceJob).toBeNull()
        expect(ctx.profilePerformanceLoading).toBe(false)
        expect(ctx.studentProfilePerformance.evaluations).toEqual(ctx.profileEvaluations)

        ctx.selected_course = courseA
        expect(ctx.studentProfilePerformance.evaluations).toEqual([])
        expect(categoryStore.evaluations).toEqual([{ id: 'global-other-course' }])
    })

    it('closes the profile only on a fresh student/course/entry match and focuses that student row', async () => {
        const studentA = { id: 12, user_id: 12 }
        const studentB = { id: 13, user_id: 13 }
        const entryB = { id: 51, teaching_course_id: 18, user_id: 13, grade: '2' }
        const ctx = makeTableContext({ id: 18, students_info: [studentA, studentB] })
        ctx.entryStore.courseEntries = [entryB]
        ctx.openEntryDialog.mockImplementation((student: unknown, date: unknown, trigger: unknown) => {
            ctx.entryDialog = { open: true, student, courseDate: date, trigger }
        })
        const thA = { isConnected: true, getAttribute: () => '12' }
        const thB = { isConnected: true, getAttribute: () => '13' }
        ctx.$el.querySelectorAll = vi.fn(() => [thA, thB])

        // Source belongs to another person: never close the open profile.
        ctx.openStudentProfilePerformanceEntry({ ...studentA, user_id: 999 }, { source: 'assessment', id: 51 })
        await nextTick()
        expect(ctx.$refs.studentNotes.closeForEntryDialog).not.toHaveBeenCalled()
        expect(ctx.openEntryDialog).not.toHaveBeenCalled()

        // Valid initially, but invalidated before the scheduled nextTick: profile stays open.
        ctx.openStudentProfilePerformanceEntry(studentB, { source: 'assessment', id: 51 })
        expect(ctx.$refs.studentNotes.closeForEntryDialog).not.toHaveBeenCalled()
        ctx.tableView = 'attendance'
        await nextTick()
        expect(ctx.$refs.studentNotes.closeForEntryDialog).not.toHaveBeenCalled()
        expect(ctx.openEntryDialog).not.toHaveBeenCalled()

        // Still valid at execution time: closes and opens via existing table entry path with student B's focus cell.
        ctx.tableView = 'entries'
        ctx.openStudentProfilePerformanceEntry(studentB, { source: 'assessment', id: 51 })
        await nextTick()
        expect(ctx.$refs.studentNotes.closeForEntryDialog).toHaveBeenCalledTimes(1)
        expect(ctx.openEntryDialog).toHaveBeenCalledWith(studentB, null, thB)
        expect(ctx.openStandaloneCellEntry).toHaveBeenCalledWith({ entry: entryB, source: 'assessment' })
    })

    it('skips and never serves a stale fallback grading report when hidden or entries changed', async () => {
        const ctx = makeTableContext({ id: 18, schoolyear_id: 3, students_info: [] })
        ctx.worksVisible = false
        ctx.uses_entry_areas_for_grading_schema = true
        ctx.selected_course.teaching_entry_area = { id: 5 }
        vi.mocked(axios.get).mockResolvedValue({ data: { data: [] } } as never)

        await ctx.ensureStudentProfilePerformance()
        expect(vi.mocked(axios.get).mock.calls.every(([url]) => !String(url).includes('/evaluations'))).toBe(true)

        const inputs = { entries: ctx.entryStore.courseEntries, behaviourEntries: ctx.behaviourEntryStore.courseEntries, works: ctx.courseWorks }
        ctx.profileGradingReport = { course_id: 18, schoolyear_id: 3 }
        ctx.profileGradingReportKey = '18:3'
        ctx.profileGradingReportInputs = inputs
        expect(ctx.studentProfilePerformance.gradingReport).toBeNull()

        ctx.worksVisible = true
        expect(ctx.studentProfilePerformance.gradingReport).toBe(ctx.profileGradingReport)
        ctx.entryStore.courseEntries = [{ id: 99, teaching_course_id: 18 }]
        expect(ctx.studentProfilePerformance.gradingReport).toBeNull()
    })
})

describe('Student indicator symbols', () => {
    beforeEach(() => setActivePinia(createPinia()))

    it('reveals the complete normal comment on hover and focus while confidential information stays click-only', async () => {
        vi.stubGlobal('visualViewport', Object.assign(new EventTarget(), { width: 1024, height: 768, offsetLeft: 0, offsetTop: 0, scale: 1 }))
        vi.mocked(axios.get).mockClear()
        const wrapper = mountIndicators({
            attachTo: document.body,
            props: { courseId: 18, student: {
                comment: '<p>Erster Absatz &amp; Details</p><p>Zweiter Absatz<br>Letzte Zeile</p><script>BAD_SCRIPT</script>',
                has_special_information: true, special_information: 'CONFIDENTIAL_ONLY_AFTER_CLICK',
            } },
            global: {
                plugins: [createVuetify({ components: { VTooltip, VBtn } })],
                components: { 'v-tooltip': VTooltip, 'v-btn': VBtn },
                stubs: { CourseStudentHoverDetails: false, 'v-tooltip': false, 'v-btn': false, VTooltip: false, VBtn: false },
            },
        })
        const waitForTooltip = async () => {
            await new Promise(resolve => setTimeout(resolve, 350))
            await flushPromises()
        }
        try {
            await flushPromises()
            expect(document.querySelector('[role="tooltip"]')).toBeNull()
            const comment = wrapper.get('[aria-label="Kommentar vorhanden"]')
            expect(comment.element.tagName).toBe('BUTTON')
            await comment.trigger('mouseenter')
            await waitForTooltip()
            const tooltip = document.querySelector('.v-overlay--active[role="tooltip"]')
            expect(tooltip?.textContent).toContain('Erster Absatz & Details\nZweiter Absatz\nLetzte Zeile')
            expect(tooltip?.textContent).not.toContain('BAD_SCRIPT')
            expect(document.body.textContent).not.toContain('CONFIDENTIAL_ONLY_AFTER_CLICK')
            await comment.trigger('mouseleave')
            tooltip?.querySelector('.v-overlay__content')?.dispatchEvent(new MouseEvent('mouseenter'))
            await waitForTooltip()
            expect(tooltip?.classList.contains('v-overlay--active')).toBe(true)
            tooltip?.querySelector('.v-overlay__content')?.dispatchEvent(new MouseEvent('mouseleave'))
            await waitForTooltip()
            ;(comment.element as HTMLElement).focus()
            await waitForTooltip()
            expect(document.activeElement).toBe(comment.element)
            expect(document.querySelector('.v-overlay--active[role="tooltip"]')?.textContent).toContain('Letzte Zeile')
            ;(document.querySelector('.v-overlay--active [aria-label="Detailfenster schließen"]') as HTMLButtonElement).click()
            await waitForTooltip()
            expect(document.querySelector('.v-overlay--active[role="tooltip"]')).toBeNull()
            expect(document.activeElement).toBe(comment.element)
            ;(comment.element as HTMLElement).blur()
            const special = wrapper.get('[aria-label="Vertrauliche besondere Informationen vorhanden"]')
            await special.trigger('mouseenter')
            await waitForTooltip()
            expect(document.querySelector('.v-overlay--active[role="tooltip"]')).toBeNull()
            expect(axios.get).not.toHaveBeenCalled()
            await special.trigger('click')
            await comment.trigger('click')
            expect(wrapper.emitted('select')).toEqual([['special'], ['comment']])
            expect(document.body.textContent).not.toContain('CONFIDENTIAL_ONLY_AFTER_CLICK')
        } finally {
            wrapper.unmount()
            document.querySelectorAll('.v-overlay-container').forEach(container => container.remove())
            vi.unstubAllGlobals()
        }
    })

    it('lists all supplied stars with dates and comments on hover and keeps the close action dismissed', async () => {
        vi.stubGlobal('visualViewport', Object.assign(new EventTarget(), { width: 1024, height: 768, offsetLeft: 0, offsetTop: 0, scale: 1 }))
        const wrapper = mountIndicators({
            attachTo: document.body,
            props: { courseId: 18, starsOnly: true, showEmptyStars: true, student: {
                stars: [
                    ...Array.from({ length: 35 }, (_, index) => ({ id: String(index), date: '2026-09-05', comment: `Sternkommentar ${index + 1}` })),
                    { id: 'undated', date: null, comment: 'Stern ohne Datumsangabe' },
                ],
            } },
            global: {
                plugins: [createVuetify({ components: { VTooltip, VChip } })],
                components: { 'v-tooltip': VTooltip, 'v-chip': VChip },
                stubs: { CourseStudentHoverDetails: false, 'v-tooltip': false, 'v-chip': false, VTooltip: false, VChip: false },
            },
        })
        const waitForTooltip = async () => {
            await new Promise(resolve => setTimeout(resolve, 320))
            await flushPromises()
        }
        try {
            await flushPromises()
            const stars = wrapper.get('[aria-label="36 Sterne für besondere Leistungen"]')
            expect(stars.attributes('title')).toBeUndefined()
            expect(document.querySelector('[role="tooltip"]')).toBeNull()
            await stars.trigger('mouseenter')
            await waitForTooltip()
            const tooltip = document.querySelector('.v-overlay--active[role="tooltip"]')
            expect(tooltip?.querySelectorAll('.student-star-detail')).toHaveLength(36)
            expect(tooltip?.textContent).toContain('05.09.2026')
            expect(tooltip?.textContent).toContain('Sternkommentar 35')
            expect(tooltip?.textContent).toContain('Datum nicht angegeben')
            expect(tooltip?.querySelector('[role="region"]')?.getAttribute('tabindex')).toBe('0')
            ;(tooltip?.querySelector('[aria-label="Detailfenster schließen"]') as HTMLButtonElement).click()
            await waitForTooltip()
            expect(document.querySelector('.v-overlay--active[role="tooltip"]')).toBeNull()
            expect(document.activeElement).toBe(stars.element)
            expect(wrapper.emitted('select')).toBeUndefined()
            ;(stars.element as HTMLElement).blur()
            ;(stars.element as HTMLElement).focus()
            await waitForTooltip()
            expect(document.querySelector('.v-overlay--active[role="tooltip"]')?.textContent).toContain('Sternkommentar 35')
            await wrapper.setProps({ student: { stars: [] } })
            expect(document.querySelector('.v-overlay--active[role="tooltip"]')?.textContent).toContain('Keine Sterne im ausgewählten Zeitraum.')
            expect(document.querySelector('.v-overlay--active[role="tooltip"]')?.textContent).not.toContain('Sternkommentar')
            await wrapper.get('[aria-label="0 Sterne für besondere Leistungen"]').trigger('click')
            expect(wrapper.emitted('select')).toEqual([['star']])
        } finally {
            wrapper.unmount()
            document.querySelectorAll('.v-overlay-container').forEach(container => container.remove())
            vi.unstubAllGlobals()
        }
    })

    it('can show zero stars for the selected overview period without restoring other stars', async () => {
        const wrapper = mountIndicators({ props: { courseId: 18, starsOnly: true, showEmptyStars: true, student: { stars: [] } } })
        expect(wrapper.get('v-chip').text()).toBe('0')
        expect(wrapper.get('v-chip').attributes('aria-label')).toBe('0 Sterne für besondere Leistungen')
        expect(wrapper.get('v-icon').attributes('icon')).toBe('mdi-star-outline')
        await wrapper.get('v-chip').trigger('click')
        expect(wrapper.emitted('select')).toEqual([['star']])
        await wrapper.setProps({ student: { stars: [{ id: 'included', comment: 'Aktueller Stern' }] } })
        expect(wrapper.get('v-chip').attributes('aria-label')).toBe('1 Sterne für besondere Leistungen')
        expect(wrapper.get('v-icon').attributes('icon')).toBe('mdi-star')
        wrapper.unmount()
    })

    it('counts only safely dated reminders inside the selected schoolyear when year scope is supplied', () => {
        useCourseBehaviourEntryStore().courseEntries = ['2025-08-31', '2026-09-01', null, '2026-01-01'].map((date, id) => ({
            id, date, teaching_course_id: 18, user_id: 12, kind: 'notification', done_date: null,
        })) as never
        const wrapper = mountIndicators({ props: {
            student: { id: 12, user_id: 12 }, courseId: 18, activeSemester: 3,
            schoolyear: { id: 3, from: '2025-09-01', until: '2026-08-31' },
        } })
        expect(wrapper.get('v-btn').attributes('aria-label')).toBe('1 offene Erinnerung')
        wrapper.unmount()
    })

    it.each([1, 2, 3])('limits the reminder counter to semester %s including undated reminders', (activeSemester) => {
        useCourseBehaviourEntryStore().courseEntries = ['2026-02-08', '2026-02-09', null].map((date, id) => ({
            id, date, teaching_course_id: 18, user_id: 12, kind: 'notification', done_date: null,
        })) as never
        const wrapper = mountIndicators({ props: {
            student: { id: 12, user_id: 12 }, courseId: 18, activeSemester, semesterTwoStartDate: '2026-02-09',
        } })
        expect(wrapper.get('v-btn').attributes('aria-label')).toBe(`${activeSemester === 3 ? 3 : 2} offene Erinnerungen`)
        wrapper.unmount()
    })

    it('shows counts and generic labels, never the confidential content', async () => {
        useCourseBehaviourEntryStore().courseEntries = [
            { id: 1, teaching_course_id: 18, user_id: 12, kind: 'notification', done_date: null },
            { id: 2, teaching_course_id: 18, user_id: 12, kind: 'notification', done_date: '2026-09-01' },
            { id: 3, teaching_course_id: 19, user_id: 12, kind: 'notification', done_date: null },
            { id: 4, teaching_course_id: 18, user_id: 99, kind: 'notification', done_date: null },
        ] as never
        const wrapper = mountIndicators({ props: { courseId: 18, student: { id: 12, user_id: 12, stars: [{ id: '1' }, { id: '2' }], comment: '<p>Kommentar</p>', has_special_information: true, special_information: 'SECRET' } } })
        expect(wrapper.findAll('v-btn')).toHaveLength(3)
        expect(wrapper.html()).not.toContain('mdi-star')
        expect(wrapper.html()).toContain('1 offene Erinnerung')
        expect(wrapper.html()).not.toContain('SECRET')
        await wrapper.find('[aria-label="Vertrauliche besondere Informationen vorhanden"]').trigger('click')
        expect(wrapper.emitted('select')).toEqual([['special']])
        wrapper.unmount()
    })

    it('does not show empty indicators', () => {
        const wrapper = mountIndicators({ props: { courseId: 18, student: { stars: [], comment: '<p>&nbsp;</p>', has_special_information: false } } })
        expect(wrapper.findAll('v-btn')).toHaveLength(0)
        wrapper.unmount()
    })

    it('groups all stars in one clickable badge in the name row', async () => {
        const wrapper = mountIndicators({ props: {
            courseId: 18, starsOnly: true,
            student: { stars: [{ id: '1', comment: 'Hilfsbereit' }, { id: '2', comment: 'Gute Leistung' }], comment: 'Notiz' },
        } })
        expect(wrapper.findAll('v-chip')).toHaveLength(1)
        expect(wrapper.find('v-chip').findAll('v-icon')).toHaveLength(2)
        expect(wrapper.findAll('v-btn')).toHaveLength(0)
        expect(wrapper.find('v-chip').attributes('title')).toBeUndefined()
        await wrapper.find('v-chip').trigger('click')
        expect(wrapper.emitted('select')).toEqual([['star']])
        await wrapper.setProps({ student: { stars: [{ id: '1', comment: 'Hilfsbereit' }] } })
        expect(wrapper.findAll('v-chip')).toHaveLength(1)
        expect(wrapper.find('v-chip').findAll('v-icon')).toHaveLength(1)
        await wrapper.setProps({ student: { stars: [] } })
        expect(wrapper.findAll('v-chip')).toHaveLength(0)
        wrapper.unmount()
    })
})
