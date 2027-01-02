import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { createHash, webcrypto } from 'node:crypto'
import { assessmentWrongQuestions } from '@/helpers/assessmentDeductions'
import { scheduledWorkIconColor, workDeadlineExpired } from '@/helpers/date'
import { assessmentTimeText, assessmentCompletionText, currentAssessmentRecord } from '@/helpers/workAssessmentTimes'
import WorkDispatchStatus from '@/pages/admin/teaching/overview/components/WorkDispatchStatus.vue'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createTestingPinia } from '@pinia/testing'
import { DOMWrapper, flushPromises, mount } from '@vue/test-utils'
import { createVuetify } from 'vuetify'
import { VBtn } from 'vuetify/components/VBtn'
import { VBtnToggle } from 'vuetify/components/VBtnToggle'
import { VIcon } from 'vuetify/components/VIcon'
import { VDialog } from 'vuetify/components/VDialog'
import { VMenu } from 'vuetify/components/VMenu'
import { VAutocomplete } from 'vuetify/components/VAutocomplete'
import { VChip } from 'vuetify/components/VChip'
import { VTextField } from 'vuetify/components/VTextField'
import { VTooltip } from 'vuetify/components/VTooltip'
import { VList, VListItem } from 'vuetify/components/VList'
import axios from 'axios'
import CourseTable from '@/pages/admin/teaching/overview/components/CourseTable.vue'
import { studentLoginDates } from '@/actions/App/Http/Controllers/Admin/Teaching/TeachingCourseController'
import CourseStudentPerformance from '@/pages/admin/teaching/overview/components/CourseStudentPerformance.vue'
import WorkExerciseExport from '@/pages/admin/teaching/overview/components/WorkExerciseExport.vue'
import { useCourseStore } from '@/stores/admin/teaching/CourseStore'
import { useCourseDateStore } from '@/stores/admin/teaching/CourseDateStore'
import { useCurriculumStore } from '@/stores/admin/teaching/CurriculumStore'
import { useCourseWorkStore } from '@/stores/admin/teaching/CourseWorkStore'
import { useCourseStudentEntryStore } from '@/stores/admin/teaching/CourseStudentEntryStore'
import { useSchoolHourStore } from '@/stores/admin/teaching/SchoolHourStore'
import { useTeachingStore } from '@/stores/admin/teaching/TeachingStore'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useNotificationStore } from '@/stores/spa/NotificationStore'
import { clearWorkDropboxStates, confirmCreatedWorkExercise, loadWorkExercise, workDropboxBinding, workDropboxStates } from '@/helpers/workDropbox'
import { hasFixedSignScale, hasUnlistedGradeValue, teachingSignScaleItems } from '@/helpers/teachingSignScale'

vi.mock('vue-filepond/dist/vue-filepond.esm.js', () => ({ default: () => ({
    name: 'FilePond', props: ['disabled'], emits: ['updatefiles'], template: '<div />',
}) }))

const { openModuleLink } = vi.hoisted(() => ({ openModuleLink: vi.fn() }))
vi.mock('@/pages/admin/teaching/overview/components/WorkDropboxLink.vue', () => ({ default: {
    name: 'WorkDropboxLink', props: ['courseId'], template: '<div />', methods: { openLink: openModuleLink },
} }))
vi.mock('@/pages/admin/teaching/overview/components/WorkStudentDistribution.vue', () => ({ default: {
    name: 'WorkStudentDistribution', props: ['work', 'available', 'disabled'], template: '<slot name="activator" :active="false" :available="available" :open="() => {}" />',
} }))
vi.mock('@/pages/admin/teaching/overview/components/WorkSubmissionMethod.vue', () => ({
    default: { name: 'WorkSubmissionMethod', props: { standalone: Boolean }, template: '<span />' },
}))
vi.mock('@/pages/admin/teaching/overview/components/WorkQueueProgress.vue', () => ({ default: { template: '<span />' } }))

vi.mock('@/pages/admin/teaching/overview/components/WorkAssignmentMail.vue', () => ({ default: { template: '<span />' } }))

function workCardTooltip(card: DOMWrapper<Element>) {
    return card.get('v-tooltip').attributes('text')
}

describe('CourseTable manual work completion', () => {
    it('hides curriculum assignments and content when curricula are disabled', () => {
        const computed = (CourseTable as any).computed
        const context = {
            config: { user: { teaching_curricula_enabled: true } },
            selected_course: { curricula_enabled: false, teaching_curriculum_id: 12 },
            curriculaEnabled: false,
        }

        expect(computed.curriculaEnabled.call(context)).toBe(false)
        expect(computed.assignedCurriculumId.call(context)).toBe(null)
        expect((CourseTable as any).methods.curriculumContentForCourseDate.call(context, {
            adopted_materials: [{ title: 'Thema: Einheit' }],
        })).toEqual([])
    })

    it('updates only the saved deadline in the open work draft', () => {
        const methods = (CourseTable as any).methods
        const context: any = { workDialogForm: { id: 65, title: 'Ungespeicherter Titel', finish_until_date: '2026-10-20', finish_until_time: null },
            applySavedCourseWork: vi.fn().mockReturnValue(true) }
        const response = { data: { id: 65, finish_until_date: '2026-10-25', finish_until_time: '13:30' } }
        methods.applyExerciseDeadline.call(context, response)
        expect(context.applySavedCourseWork).toHaveBeenCalledWith(response)
        expect(context.workDialogForm).toEqual({ id: 65, title: 'Ungespeicherter Titel', finish_until_date: '2026-10-25', finish_until_time: '13:30' })
    })

    it('checks the overview before offering creation and reuses the confirmed result', async () => {
        clearWorkDropboxStates()
        let finish: (value: unknown) => void = () => {}
        const status = vi.fn().mockImplementation(() => new Promise(resolve => { finish = resolve }))
        vi.stubGlobal('axios', { get: status, post: status })
        const { wrapper, works, first } = mountCompletionTable()
        try {
            useAdminStore().config = { user: { id: 7 } } as never
            works.courseWorks = [{ ...first, status: {} }] as never
            await flushPromises()
            const card = wrapper.get('.course-table-work-summary')
            expect(card.get('[aria-label="Nächste Aktion: Wird geprüft …"]').text()).toBe('Wird geprüft …')
            workDropboxStates.set('7:18:66', { module_link: { folder: { id: 'id:other' } } })
            await flushPromises()
            expect(card.text()).not.toContain('LF erstellen')
            const checked = { connected: true, folder: null, module_link: { folder: { id: 'id:module' } },
                exercise: { status: 'found', checked_at: '2026-10-12T12:00:00Z', folder: { id: 'id:exercise', name: 'LF' } } }
            finish({ data: checked })
            await flushPromises()
            expect(card.get('[aria-label="Nächste Aktion: Im Schülerportal bereitstellen"]').text()).toContain('Im Schülerportal bereitstellen')
            expect(card.text()).not.toContain('Stand:')
            expect(workCardTooltip(card)).toContain('Stand:')
            status.mockResolvedValueOnce({ data: { ...checked, exercise: { ...checked.exercise, email_preparation: { status: 'ready' } } } })
            await loadWorkExercise('7:18:65', first, first.date_for_all_groups, true)
            await flushPromises()
            expect(card.get('[aria-label="Nächste Aktion: Im Schülerportal bereitstellen"]').text()).toContain('Im Schülerportal bereitstellen')
            status.mockResolvedValueOnce({ data: { ...checked, exercise: { ...checked.exercise, email_preparation: { status: 'unknown' } } } })
            await loadWorkExercise('7:18:65', first, first.date_for_all_groups, true)
            await flushPromises()
            expect(card.get('[aria-label="Nächste Aktion: Im Schülerportal bereitstellen"]').text()).toContain('Im Schülerportal bereitstellen')
            status.mockResolvedValueOnce({ data: { ...checked, exercise: { status: 'missing' } } })
            await loadWorkExercise('7:18:65', first, first.date_for_all_groups, true)
            await flushPromises()
            expect(card.get('[aria-label="Nächste Aktion: LF erstellen"]').text()).toContain('LF erstellen')
        } finally { wrapper.unmount(); clearWorkDropboxStates(); vi.unstubAllGlobals() }
    })

    it('keeps existing work progress without adding preparation actions or exercise checks', async () => {
        clearWorkDropboxStates()
        const get = vi.fn().mockResolvedValue({ data: { connected: true, folder: null, module_link: null } })
        vi.stubGlobal('axios', { get })
        const { wrapper, works, first } = mountCompletionTable()
        const savedStatus = JSON.stringify(first.status)
        try {
            useAdminStore().config = { user: { id: 7 } } as never
            works.courseWorks = [first] as never
            await flushPromises()
            const card = wrapper.get('.course-table-work-summary')
            expect(card.text()).toContain('Erste Arbeit')
            expect(card.find('.course-table-work-summary-next-action').exists()).toBe(false)
            expect(card.find('[aria-label="Kein Ordner mit dieser Arbeit verknüpft"]').exists()).toBe(false)
            expect(get.mock.calls.some(([, options]) => options?.params?.include_exercise === 1 && options.params.stored_only !== 1)).toBe(false)
            expect(JSON.stringify(works.courseWorks[0].status)).toBe(savedStatus)
        } finally { wrapper.unmount(); clearWorkDropboxStates(); vi.unstubAllGlobals() }
    })

    it('shows the single pending provision action in the dated summary for a stored mail draft', async () => {
        clearWorkDropboxStates()
        const get = vi.fn().mockResolvedValue({ data: { connected: true, module_link: { folder: { id: 'id:module' } },
            exercise: { status: 'unknown' } } })
        vi.stubGlobal('axios', { get })
        const { wrapper, works, first, date } = mountCompletionTable()
        try {
            useAdminStore().config = { user: { id: 7 } } as never
            works.courseWorks = [{ ...first, status: { provision_method: { channel: 'email' },
                assignment_mail: { batches: { [date.date]: { state: 'draft', transport: 'postmark' } } },
            } }] as never
            await flushPromises()
            const summary = wrapper.get('.course-table-work-summary')
            const indicators = summary.findAll('.course-table-work-summary-next-action')
            expect(indicators.map(status => status.text())).toEqual(['Bereitstellungsweg'])
            expect(indicators[0].classes()).toContain('text-orange-darken-2')
            expect(get.mock.calls.some(([, options]) => options?.params?.include_exercise)).toBe(false)
        } finally { wrapper.unmount(); clearWorkDropboxStates(); vi.unstubAllGlobals() }
    })

    it('places the games row between works and curriculum in the course table', async () => {
        const { wrapper, courses, date } = mountCompletionTable()
        try {
            await flushPromises()
            const rows = wrapper.findAll('tbody > tr')
            const games = rows.findIndex(row => row.classes().includes('course-games-row'))
            const curriculum = rows.findIndex(row => row.classes().includes('course-table-curriculum-row'))
            expect(games).toBeGreaterThan(0)
            expect(curriculum).toBe(games + 1)
            expect(rows[games - 1].text()).toContain('Arbeiten')
            wrapper.getComponent({ name: 'CourseGamesRow' }).vm.$emit('games-updated', { id: date.id, games: ['networks'] })
            await flushPromises()
            expect(courses.selected_course.course_dates[0]).toEqual({ ...date, games: ['networks'] })
        } finally { wrapper.unmount() }
    })

    it.each([false, true])('hides and restores work entries and the requested table rows (V4 %s)', async (v4Layout) => {
        const { wrapper, courses, date } = mountCompletionTable(false, true)
        const worksRow = () => wrapper.find('.course-table-work-row')
        const gamesRow = () => wrapper.find('.course-games-row')
        const preferences = { teaching_show_works: true, teaching_show_games: true }
        try {
            courses.selected_course.course_dates = [{ ...date, games: ['networks'] }] as never
            courses.selected_course.students_info = [{ id: 21, user_id: 21, last_name: 'Beispiel' }] as never
            await wrapper.setProps({ v4Layout })
            await flushPromises()
            const entries = useCourseStudentEntryStore()
            entries.courseEntries = [
                { id: 1, user_id: 21, date: date.date, type: 'A5', grade: '4.5', source: 'course_work', teaching_course_work_id: 65 },
                { id: 2, user_id: 21, date: date.date, type: 'MA', grade: '+', source: 'manual' },
            ] as never
            await flushPromises()
            const cell = () => wrapper.get('.course-table-entry-cell')
            expect(worksRow().text()).toContain('Erste Arbeit')
            expect(worksRow().isVisible()).toBe(true)
            expect(gamesRow().text()).toContain('Netzwerke')
            expect(cell().text()).toContain('A5')
            expect(cell().text()).toMatch(/4[.,]5/)
            expect(cell().text()).toContain('MA')
            await cell().trigger('click')
            const workEntryCard = () => wrapper.find('[data-testid="course-table-cell-entry-card-assessment-1"]')
            expect(workEntryCard().text()).toContain('Aus Arbeit')

            useAdminStore().config = { user: { ...preferences, teaching_show_works: false } } as never
            await flushPromises()
            expect(worksRow().exists()).toBe(false)
            expect(gamesRow().exists()).toBe(true)
            expect(cell().text()).not.toContain('A5')
            expect(cell().text()).not.toMatch(/4[.,]5/)
            expect(cell().text()).toContain('MA')
            expect(workEntryCard().exists()).toBe(false)
            expect(wrapper.find('[data-testid="course-table-cell-entry-card-assessment-2"]').exists()).toBe(true)
            expect(entries.courseEntries).toHaveLength(2)

            useAdminStore().config = { user: { ...preferences, teaching_show_games: false } } as never
            await flushPromises()
            expect(worksRow().exists()).toBe(true)
            expect(gamesRow().exists()).toBe(false)

            useAdminStore().config = { user: { teaching_show_works: false, teaching_show_games: false } } as never
            await flushPromises()
            expect(worksRow().exists()).toBe(false)
            expect(gamesRow().exists()).toBe(false)

            useAdminStore().config = { user: preferences } as never
            await flushPromises()
            expect(worksRow().text()).toContain('Erste Arbeit')
            expect(cell().text()).toContain('A5')
            expect(worksRow().find('[aria-label$="neue Arbeit anlegen"]').exists()).toBe(!v4Layout)
            expect(gamesRow().text()).toContain('Netzwerke')
            expect(gamesRow().find('.course-game-add').exists()).toBe(!v4Layout)
            expect(worksRow().find('.course-date-cell-action').exists()).toBe(v4Layout)
            expect(gamesRow().find('.course-date-cell-action').exists()).toBe(v4Layout)
        } finally { wrapper.unmount() }
    })

    it('shows only the first curriculum entry and opens the complete date selection', async () => {
        const { wrapper, courses, date } = mountCompletionTable(false, true)
        const firstTitle = 'Netzwerkgrundlagen und -geräte'
        const otherTitle = 'Vorstellung, Richtlinien, Inhalt, Beurteilung'
        const adoptedMaterials = [
            { id: 21, title: `Grundlagen: ${firstTitle}` },
            { id: 10, title: 'Grundlagen: Fehlersuche' },
        ]
        const dialogSelector = '[data-testid="course-table-curriculum-dialog"]'
        try {
            courses.selected_course.course_dates = [
                { id: 3, date: '2026-10-19', adopted_materials: adoptedMaterials },
                { ...date, adopted_materials: [{ id: 22, title: 'Grundlagen: Verantwortung , Datenschutz und Sicherheit' }] },
                { id: 2, date: '2026-10-05', adopted_materials: [] },
                { id: 4, date: '2026-10-26', adopted_materials: [{ id: 23, title: otherTitle }, adoptedMaterials[0]] },
            ] as never
            await flushPromises()

            const buttons = wrapper.findAll<HTMLButtonElement>('.course-table-curriculum-row td button')
            const summaries = buttons.map(button =>
                button.get('.course-table-curriculum-content, .course-table-curriculum-empty').text().replace(/\s+/gu, ' '),
            )
            expect(summaries).toEqual(['—', 'Verantwortung, Datenschutz und Sicherheit', `${firstTitle}…`, `${otherTitle}…`])
            expect(buttons[2].attributes('aria-label')).toContain('Curriculum-Details öffnen')
            expect(buttons[2].attributes('aria-haspopup')).toBe('dialog')
            expect(wrapper.find(dialogSelector).exists()).toBe(false)

            await buttons[2].get('.course-table-curriculum-content-more').trigger('click')
            const dialog = wrapper.get(dialogSelector)
            const linkedEntries = dialog.get('[data-testid="course-table-old-curriculum-links"]').findAll('v-list-item')
            expect(linkedEntries.map(entry => entry.attributes('title'))).toEqual(adoptedMaterials.map(material => material.title))
            await dialog.findAll('button').find(button => button.text() === 'Schließen')!.trigger('click')
            expect(wrapper.find(dialogSelector).exists()).toBe(false)
            expect(courses.selected_course.course_dates[0].adopted_materials).toEqual(adoptedMaterials)
        } finally { wrapper.unmount() }
    })

    it.each(['entries', 'attendance'])('labels every column of the highlighted date and refreshes at midnight in the %s view', async (view) => {
        vi.useFakeTimers()
        vi.setSystemTime(new Date('2026-10-07T21:59:59Z'))
        const { wrapper, courses } = mountCompletionTable()
        try {
            await wrapper.setProps({ view })
            courses.selected_course.course_dates = [
                { id: 3, date: '2026-10-14', hours: [3] },
                { id: 2, date: '2026-10-07', hours: [5, 6] },
                { id: 1, date: '2026-10-07', hours: [1, 2] },
            ] as never
            await flushPromises()
            const currentHeaders = () => wrapper.findAll('thead th[aria-current="date"]')
            expect(currentHeaders()).toHaveLength(2)
            expect(currentHeaders().every(header => header.text().includes('Heute'))).toBe(true)

            vi.setSystemTime(new Date('2026-10-07T22:00:00Z'))
            ;(wrapper.vm as any).refreshDeadlineClock()
            await flushPromises()
            expect(currentHeaders()).toHaveLength(1)
            expect(currentHeaders()[0].find('.course-table-date-current-label').exists()).toBe(false)
            expect(currentHeaders()[0].get('.d-sr-only').text()).toBe('Nächster Unterrichtstag')
            expect(currentHeaders()[0].text()).toContain('14.10.')
            if (view === 'entries') {
                const gamesCells = wrapper.get('.course-games-row').findAll('td')
                expect(gamesCells.map(cell => cell.classes().includes('course-table-column--current'))).toEqual([false, false, true])
            }

            courses.selected_course.course_dates = [{ id: 1, date: '2026-10-07' }, { id: 2, date: null }] as never
            await flushPromises()
            expect(currentHeaders()).toHaveLength(0)
            expect(wrapper.find('.course-table-date-current-label').exists()).toBe(false)
        } finally { wrapper.unmount(); vi.useRealTimers() }
    })

    function stubVisualViewportForMenus() {
        vi.stubGlobal('visualViewport', Object.assign(new EventTarget(), {
            width: 1024, height: 768, offsetLeft: 0, offsetTop: 0, scale: 1,
        }))
    }

    function activeDateMenu() {
        return new DOMWrapper(document.body).get('.v-overlay--active .course-table-date-actions-menu')
    }

    it('keeps separate existing lesson rows visible by default in V4 with simplified headers, tooltips, and dialog details', async () => {
        const { wrapper, courses } = mountCompletionTable(false, true)
        courses.selected_course.students_info = [
            { id: 21, user_id: 51, last_name: 'Beispiel A' },
            { id: 22, user_id: 52, last_name: 'Beispiel B' },
        ] as never
        courses.selected_course.course_dates = [{
            id: 11, date: '2026-10-12', hours: [5], content: '<p>Synthetischer Stoff</p>',
            adopted_materials: [{ id: 3, title: 'Thema: Verknüpfter Titel' }],
        }] as never
        useSchoolHourStore().school_hours = [{ hour: 5, from: '11:35:00', until: '12:25:00' }] as never

        try {
            await wrapper.setProps({ v4Layout: true })
            await flushPromises()

            const header = wrapper.get('th[data-course-date-key="course-date-11"]')
            expect(wrapper.find('[data-testid="course-table-lesson-details-toggle"]').exists()).toBe(false)
            expect(wrapper.find('[data-testid="course-table-open-students"]').exists()).toBe(false)
            expect(wrapper.find('[data-testid="course-table-open-works"]').exists()).toBe(false)

            const rowClasses = wrapper.findAll('tbody > tr').map(row => row.element.className)
            const workIndex = rowClasses.findIndex(name => name.includes('course-table-work-row'))
            const gamesIndex = rowClasses.findIndex(name => name.includes('course-games-row'))
            const curriculumIndex = rowClasses.findIndex(name => name.includes('course-table-curriculum-row'))
            const contentIndex = rowClasses.findIndex(name => name.includes('course-table-content-row'))
            const studentIndex = rowClasses.findIndex(name => name.includes('course-table-row'))
            expect(workIndex).toBeGreaterThan(-1)
            expect(gamesIndex).toBe(workIndex + 1)
            expect(curriculumIndex).toBe(gamesIndex + 1)
            expect(contentIndex).toBe(curriculumIndex + 1)
            expect(studentIndex).toBe(contentIndex + 1)
            expect(wrapper.get('.course-table-work-row').isVisible()).toBe(true)
            expect(wrapper.get('.course-games-row').isVisible()).toBe(true)
            expect(wrapper.get('.course-table-curriculum-row').isVisible()).toBe(true)
            expect(wrapper.get('.course-table-content-row').isVisible()).toBe(true)
            expect(wrapper.get('.course-games-row').element.hasAttribute('hidden')).toBe(false)
            expect(wrapper.getComponent({ name: 'CourseGamesRow' }).props('detailsVisible')).toBeUndefined()
            expect(wrapper.get('.course-table-content-row').text()).toContain('Synthetischer Stoff')
            expect(wrapper.get('.course-table-work-label').text()).toBe('Arbeiten')
            expect(wrapper.get('th.course-table-student-col .course-table-header-label').text()).toBe('2 Schüler:innen')

            expect(header.get('.course-table-date-title').text()).toBe('Mo, 12.10.')
            expect(header.find('.course-table-date-hours').exists()).toBe(false)
            expect(header.find('.course-table-date-time').exists()).toBe(false)
            expect(header.find('.course-table-date-attendance-actions').exists()).toBe(false)
            expect(header.get('.course-table-date-actions-trigger').text()).toContain('Terminaktionen')
            expect(header.find('v-tooltip').attributes('text')).toContain('11:35–12:25')
            expect(header.find('v-tooltip').attributes('text')).toContain('5. Stunde')

            await header.get('[data-testid="course-date-cancellation-11"]').trigger('click')
            expect((wrapper.vm as any).cancellationDialog.open).toBe(true)
            const details = wrapper.get('[data-testid="course-date-cancellation-details"]')
            expect(details.isVisible()).toBe(true)
            expect(details.text()).toContain('5. Stunde · 11:35–12:25')
            ;(wrapper.vm as any).cancellationDialog.open = false
            await flushPromises()
            expect(wrapper.emitted('open-panel')).toBeUndefined()

            await wrapper.setProps({ v4Layout: false })
            await flushPromises()
            expect(header.get('.course-table-date-hours').text()).toContain('5. Stunde')
            expect(header.get('.course-table-date-time').text()).toBe('11:35–12:25')
            expect(header.find('v-tooltip').exists()).toBe(false)
            expect(header.find('.course-table-date-actions-trigger').exists()).toBe(false)
            expect(wrapper.find('[data-testid="course-date-cancellation-details"]').exists()).toBe(false)
        } finally {
            wrapper.unmount()
        }
    })

    it('switches views via Terminaktionen at the exact same-day unit, restores its menu focus, and hides items when unavailable', async () => {
        stubVisualViewportForMenus()
        const { wrapper, courses } = mountCompletionTable(true)
        const menuButton = (id: number) => wrapper.get(`th[data-course-date-key="course-date-${id}"] .course-table-date-actions-trigger`)
        const activeMenu = () => new DOMWrapper(document.body).get('.v-overlay--active .course-table-date-actions-menu')
        const activeViewItems = () => activeMenu().findAll('.course-table-menu-view-item')
        const closeMenu = async (id: number) => {
            await (wrapper.vm as any).setCourseDateMenuOpen((courses.selected_course.course_dates as any[]).find(d => d.id === id), false)
            await flushPromises()
        }

        try {
            courses.selected_course.course_dates = [
                { id: 1, date: '2026-10-12' },
                { id: 8, date: '2026-10-19' },
                { id: 9, date: '2026-10-19' },
            ] as never
            await flushPromises()
            expect(wrapper.find('th[data-course-date-key="course-date-9"] .course-table-date-actions-trigger').exists()).toBe(false)

            await wrapper.setProps({ v4Layout: true })
            await flushPromises()
            expect(wrapper.find('[role="group"][aria-label^="Kursansicht für"]').exists()).toBe(false)
            expect(wrapper.findAll('.course-table-date-actions-trigger')).toHaveLength(3)

            const scroll = wrapper.get('.course-table-scroll').element as HTMLElement
            Object.defineProperty(scroll, 'clientWidth', { value: 330 })
            Object.defineProperty(wrapper.get('.course-table-student-col').element, 'offsetWidth', { value: 130 })
            Object.defineProperties(wrapper.get('th[data-course-date-key="course-date-8"]').element, { offsetLeft: { value: 500 }, offsetWidth: { value: 90 } })
            Object.defineProperties(wrapper.get('th[data-course-date-key="course-date-9"]').element, { offsetLeft: { value: 800 }, offsetWidth: { value: 90 } })

            await wrapper.setProps({ viewSwitchDisabled: true })
            await menuButton(9).trigger('click')
            await flushPromises()
            expect(activeViewItems()).toHaveLength(2)
            expect(activeViewItems().every(item => (item.element as HTMLButtonElement).disabled)).toBe(true)
            ;(activeViewItems()[1].element as HTMLButtonElement).click()
            await flushPromises()
            expect(wrapper.emitted('change-view')).toBeUndefined()
            await closeMenu(9)
            await new Promise(resolve => setTimeout(resolve, 60))

            await wrapper.setProps({ viewSwitchDisabled: false })
            await menuButton(9).trigger('click')
            await flushPromises()
            expect(activeViewItems()).toHaveLength(2)
            expect(activeMenu().get('.course-table-menu-view-entries').attributes('aria-pressed')).toBe('true')
            expect(activeMenu().get('.course-table-menu-view-attendance').attributes('aria-pressed')).toBe('false')

            await activeMenu().get('.course-table-menu-view-attendance').trigger('click')
            await flushPromises()
            expect((wrapper.vm as any).tableView).toBe('attendance')
            expect(document.activeElement).toBe(menuButton(9).element)
            expect(scroll.scrollLeft).toBe(615)

            await new Promise(resolve => setTimeout(resolve, 60))
            await menuButton(9).trigger('click')
            await flushPromises()
            await activeMenu().get('.course-table-menu-view-entries').trigger('click')
            await flushPromises()
            expect((wrapper.vm as any).tableView).toBe('entries')
            expect(document.activeElement).toBe(menuButton(9).element)
            expect(scroll.scrollLeft).toBe(615)

            courses.selected_course.course_dates.unshift({ id: 2, date: '2026-10-05' } as never)
            scroll.scrollLeft = 0
            await flushPromises()
            expect(scroll.scrollLeft).toBe(615)

            useAdminStore().config = { user: { teaching_show_attendance: false } } as never
            await flushPromises()
            expect((wrapper.vm as any).tableView).toBe('entries')
            await new Promise(resolve => setTimeout(resolve, 60))
            await menuButton(9).trigger('click')
            await flushPromises()
            expect(activeMenu().findAll('.course-table-menu-view-item')).toHaveLength(0)
            expect(activeMenu().text()).toContain('Entfall bearbeiten')
        } finally {
            ;(wrapper.vm as any).openCourseDateMenuKey = null
            await flushPromises()
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('keeps V4 Terminaktionen focused on the date and opens curriculum and content from their cells', async () => {
        stubVisualViewportForMenus()
        const { wrapper, courses } = mountCompletionTable(true, true)
        courses.selected_course.students_info = [{ id: 10, last_name: 'Beispiel' }] as never
        courses.selected_course.course_dates = [
            { id: 21, date: '2026-10-13', hours: [5] },
            { id: 22, date: '2026-10-14', hours: [5, 6], status: ['free'], free_reason: 'Ferien' },
        ] as never
        useSchoolHourStore().school_hours = [
            { hour: 5, from: '11:35:00', until: '12:25:00' },
            { hour: 6, from: '12:30:00', until: '13:20:00' },
        ] as never
        const vm = wrapper.vm as any
        const dates = () => (courses.selected_course.course_dates as any[])
        const openDateMenu = async (courseDate: { id?: number; date: string }) => {
            const expectedKey = vm.courseDateScrollKey(courseDate)
            const activator = wrapper.get(`th[data-course-date-key="${expectedKey}"] .course-table-date-actions-trigger`)
            if (activator.attributes('aria-expanded') !== 'true') {
                await activator.trigger('keydown', { key: 'ArrowDown' })
            }
            await flushPromises()
            expect(vm.openCourseDateMenuKey).toBe(expectedKey)
        }

        try {
            await wrapper.setProps({ v4Layout: true })
            await flushPromises()

            // Activator renders a labeled menu button and opens the menu.
            const activator = wrapper.get('th[data-course-date-key="course-date-21"] .course-table-date-actions-trigger')
            expect(activator.text()).toContain('Terminaktionen')
            await activator.trigger('click')
            await flushPromises()
            expect(activator.attributes('aria-expanded')).toBe('true')
            const menu = activeDateMenu()
            expect(menu.findAll('.course-table-menu-details > div').map(row => row.text()))
                .toEqual(['5. Stunde · 11:35–12:25'])
            expect(menu.findAll('button').map(button => button.text().replace('(ausgewählt)', '').trim()))
                .toEqual(['Tabelle', 'Anwesenheiten', 'Entfall bearbeiten'])

            await menu.get('.course-table-menu-cancellation').trigger('click')
            await flushPromises()
            expect(vm.cancellationDialog.open).toBe(true)
            expect(vm.cancellationDialog.courseDate.id).toBe(21)
            expect(wrapper.get('[data-testid="course-date-cancellation-details"]').text()).toContain('11:35–12:25')
            vm.cancellationDialog.open = false
            await flushPromises()

            await wrapper.get('.course-table-curriculum-cell-button').trigger('click')
            expect(wrapper.emitted('manage-curriculum')).toHaveLength(1)
            await wrapper.get('.course-table-content-cell').trigger('click')
            await flushPromises()
            expect(vm.contentDialog.open).toBe(true)
            expect(vm.contentDialog.courseDate.id).toBe(21)
            vm.closeContentDialog()
            await flushPromises()

            await wrapper.get('[data-testid="course-date-cancellation-21"]').trigger('click')
            expect(vm.cancellationDialog.open).toBe(true)
            vm.cancellationDialog.open = false
            await flushPromises()

            await openDateMenu(dates()[1])
            expect(activeDateMenu().findAll('.course-table-menu-details > div').map(row => row.text()))
                .toEqual(['5. Stunde · 11:35–12:25 (entfällt)', '6. Stunde · 12:30–13:20 (entfällt)', 'Ferien'])
        } finally {
            vm.openCourseDateMenuKey = null
            await flushPromises()
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('moves the three bulk attendance actions into the V4 Terminaktionen menu with existing confirmation dialogs', async () => {
        stubVisualViewportForMenus()
        const { wrapper, courses } = mountCompletionTable(true, true)
        courses.selected_course.students_info = [{ id: 10, last_name: 'Beispiel' }] as never
        courses.selected_course.course_dates = [
            { id: 31, date: '2026-10-13', hours: [2], attendance: {} },
            { id: 32, date: '2026-10-14', hours: [2], status: ['free'] },
        ] as never
        const vm = wrapper.vm as any
        const openDateMenu = async (id: number) => {
            const activator = wrapper.get(`[data-testid="course-date-actions-${id}"]`)
            const expectedKey = vm.courseDateScrollKey({ id })
            if (activator.attributes('aria-expanded') !== 'true') {
                await activator.trigger('keydown', { key: 'ArrowDown' })
            }
            await flushPromises()
            expect(vm.openCourseDateMenuKey).toBe(expectedKey)
        }

        try {
            await wrapper.setProps({ v4Layout: true, view: 'attendance' })
            await flushPromises()
            expect(vm.tableView).toBe('attendance')
            expect(wrapper.find('.course-table-date-attendance-actions').exists()).toBe(false)
            expect(wrapper.find('[data-testid="course-table-lesson-row"]').exists()).toBe(false)

            await openDateMenu(31)
            expect(activeDateMenu().find('.course-table-menu-view-attendance').attributes('aria-pressed')).toBe('true')
            expect(activeDateMenu().find('.course-table-menu-new-work').exists()).toBe(false)
            expect(activeDateMenu().findAll('.course-table-menu-bulk-present, .course-table-menu-bulk-absent, .course-table-menu-bulk-reset')).toHaveLength(3)

            for (const [selector, expectedPresent] of [
                ['.course-table-menu-bulk-present', true],
                ['.course-table-menu-bulk-absent', false],
                ['.course-table-menu-bulk-reset', null],
            ] as const) {
                await openDateMenu(31)
                await activeDateMenu().get(selector).trigger('click')
                await flushPromises()
                expect(vm.bulkAttendanceDialog.open).toBe(true)
                expect(vm.bulkAttendanceDialog.present).toBe(expectedPresent)
                expect(vm.bulkAttendanceDialog.courseDate.id).toBe(31)
                expect(vm.openCourseDateMenuKey).toBeNull()
                expect(wrapper.text()).toContain(expectedPresent === null ? 'Anwesenheitsspalte zurücksetzen' : 'Anwesenheit setzen')
                vm.closeBulkAttendanceDialog()
                await flushPromises()
            }

            await openDateMenu(32)
            expect(activeDateMenu().find('.course-table-menu-bulk-present').exists()).toBe(false)
            expect(activeDateMenu().find('.course-table-menu-cancellation').exists()).toBe(true)
        } finally {
            vm.openCourseDateMenuKey = null
            await flushPromises()
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('shows explicit text warnings for incomplete past lessons in the V4 header while keeping Anw. offen and Entfallen visible', async () => {
        const { wrapper, courses } = mountCompletionTable()
        courses.selected_course.students_info = [{ id: 10, last_name: 'Beispiel' }] as never
        courses.selected_course.course_dates = [
            { id: 41, date: '2026-10-12', hours: [2], content: '', attendance_checked: true },
            { id: 42, date: '2026-10-12', hours: [2], content: '<p>Stoff</p>', attendance_checked: false },
            { id: 43, date: '2026-10-19', hours: [2], status: ['entfaellt'] },
        ] as never

        try {
            await wrapper.setProps({ v4Layout: true })
            await wrapper.setData({ deadlineNow: Date.parse('2026-10-14T10:00:00Z') })
            await flushPromises()

            const header41 = wrapper.get('th[data-course-date-key="course-date-41"]')
            expect(header41.get('.course-table-date-warning-note').text()).toBe('Stoff fehlt')
            expect(header41.attributes('aria-description')).toContain('Stoff fehlt')
            expect(header41.get('.course-table-date-attendance-summary').text()).toContain('1/1')

            const header42 = wrapper.get('th[data-course-date-key="course-date-42"]')
            expect(header42.get('.course-table-date-attendance-summary').text()).toContain('Anw. offen')

            const header43 = wrapper.get('th[data-course-date-key="course-date-43"]')
            expect(header43.get('.course-table-date-attendance-summary').text()).toContain('Entfallen')

            await wrapper.setProps({ v4Layout: false })
            expect(wrapper.find('.course-table-date-warning-note').exists()).toBe(false)
            expect(wrapper.findAll('th.course-table-date-col--warning')).toHaveLength(2)
        } finally {
            wrapper.unmount()
        }
    })

    it('keeps the V4 table counts and semester controls without a PDF action', async () => {
        const { wrapper } = mountCompletionTable()
        try {
            await wrapper.setProps({ v4Layout: true })
            await flushPromises()

            expect(wrapper.findComponent({ name: 'ItsGridBox' }).exists()).toBe(false)
            expect(wrapper.find('.course-table-heading').exists()).toBe(false)
            expect(wrapper.findAll('.v-chip').some(chip => chip.text().includes('Schüler:innen') || chip.text().includes('Termine'))).toBe(false)

            const dateCount = wrapper.get('[data-testid="course-table-date-count"]')
            expect(dateCount.text()).toBe(`${(wrapper.vm as any).sortedCourseDates.length} Termine`)
            expect(wrapper.findAll('th.course-table-student-col .course-table-header-label')).toHaveLength(1)
            expect(wrapper.get('th.course-table-student-col .course-table-header-label').text()).toContain('Schüler:innen')

            const period = wrapper.get('[data-testid="course-table-semester-selection"]')
            expect(period.find('[data-testid="course-table-overview-pdf-button"]').exists()).toBe(false)
            const buttons = period.get('[role="group"][aria-label="Zeitraum"]').findAll('button')
            expect(buttons.map(button => button.text())).toEqual(['1. Semester', '2. Semester', 'Beide Semester'])
            expect(period.element.compareDocumentPosition(wrapper.get('[data-testid="course-table"]').element) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()

            await wrapper.setProps({ v4Layout: false })
            expect(wrapper.get('[data-testid="course-table-overview-pdf-button"]').classes()).toContain('v-btn--variant-flat')
        } finally {
            wrapper.unmount()
        }
    })

    it('renders the full semester labels and emits the chosen semester', async () => {
        const { wrapper } = mountCompletionTable()
        try {
            const buttons = wrapper.get('[data-testid="course-table-semester-selection"] [role="group"]').findAll('button')
            expect(buttons.map(button => button.text())).toEqual(['1. Semester', '2. Semester', 'Beide Semester'])

            for (const [index, semester] of [1, 2, 3].entries()) {
                await buttons[index].trigger('click')
                expect(wrapper.emitted('update:activeSemester')?.at(-1)).toEqual([semester])
                await wrapper.setProps({ activeSemester: semester })
            }
        } finally { wrapper.unmount() }
    })

    it.each([
        {
            scenario: 'today',
            courseDates: [
                { id: 41, date: '2026-10-05' },
                { id: 42, date: '2026-10-12' },
                { id: 43, date: '2026-10-19' },
            ],
            targetId: 42,
            label: 'Zum heutigen Termin',
        },
        {
            scenario: 'next upcoming date',
            courseDates: [
                { id: 41, date: '2026-10-05' },
                { id: 42, date: '2026-10-11' },
                { id: 43, date: '2026-10-19' },
                { id: 44, date: '2026-10-26' },
            ],
            targetId: 43,
            label: 'Zum nächsten Termin',
        },
    ])('jumps to the marked $scenario column with the existing scroll geometry and focuses its header', async ({ courseDates, targetId, label }) => {
        const { wrapper, courses } = mountCompletionTable(true)
        courses.selected_course.course_dates = courseDates as never
        try {
            await wrapper.setData({ deadlineNow: Date.parse('2026-10-12T10:00:00Z') })
            await flushPromises()
            expect(wrapper.get('thead th[aria-current="date"]').attributes('data-course-date-key'))
                .toBe(`course-date-${targetId}`)

            const button = wrapper.get('[data-testid="course-table-jump-to-date"]')
            expect(button.text()).toBe(label)

            const scroll = wrapper.get('.course-table-scroll').element as HTMLElement
            Object.defineProperty(scroll, 'clientWidth', { value: 330 })
            Object.defineProperty(wrapper.get('.course-table-student-col').element, 'offsetWidth', { value: 130 })
            const column = wrapper.get(`th[data-course-date-key="course-date-${targetId}"]`).element as HTMLElement
            Object.defineProperties(column, { offsetLeft: { value: 760 }, offsetWidth: { value: 90 } })
            scroll.scrollLeft = 0

            await button.trigger('click')
            expect(scroll.scrollLeft).toBe(575)
            expect(document.activeElement).toBe(column)
        } finally { wrapper.unmount() }
    })

    it.each([
        {
            scenario: 'only past dates exist',
            courseDates: [{ id: 41, date: '2026-10-05' }, { id: 42, date: '2026-10-11' }],
            props: {},
        },
        {
            scenario: 'upcoming dates lie outside the active semester',
            courseDates: [{ id: 41, date: '2026-10-05' }, { id: 43, date: '2026-11-02' }],
            props: { activeSemester: 1, semesterTwoStartDate: '2026-11-01' },
        },
        {
            scenario: 'upcoming dates are all free and therefore unmarked',
            courseDates: [{ id: 41, date: '2026-10-05' }, { id: 43, date: '2026-10-19', status: ['free'] }],
            props: {},
        },
    ])('hides the jump-to-date button when no term is marked: $scenario', async ({ courseDates, props }) => {
        const { wrapper, courses } = mountCompletionTable()
        courses.selected_course.course_dates = courseDates as never
        try {
            await wrapper.setProps(props)
            await wrapper.setData({ deadlineNow: Date.parse('2026-10-12T10:00:00Z') })
            expect(wrapper.find('thead th[aria-current="date"]').exists()).toBe(false)
            expect(wrapper.find('[data-testid="course-table-jump-to-date"]').exists()).toBe(false)
        } finally { wrapper.unmount() }
    })

    function mountCompletionTable(attachToBody = false, renderActionButtons = false, renderTooltips = false, renderCreationFields = false, extraStubs: Record<string, unknown> = {}) {
        const pinia = createTestingPinia({ createSpy: vi.fn, stubActions: action => !['setCompletion', 'updateNetworkTestSummary'].includes(action) })
        const date = { id: 1, date: '2026-10-12' }
        const courses = useCourseStore(pinia)
        courses.selected_course = { id: 18, students_info: [], course_dates: [date],
            teaching_entry_area: { id: 1, entry_definitions: [{ category: 'Benotung', short_name: 'A5', name: 'Auftrag', properties_mode: 'points', maximum_points: 5 }] } } as never
        const works = useCourseWorkStore(pinia)
        const first = { id: 65, teaching_course_id: 18, title: 'Erste Arbeit', type: 'A5',
            date_for_all_groups: date.date, groups: [], status: { dispatch_logs: [{ sha256: 'a'.repeat(64) }], custom: 'bewahren' } }
        const second = { ...first, id: 66, title: 'Zweite Arbeit', status: { custom: 'zweite' } }
        works.courseWorks = [first, second] as never
        const creationTextField = {
            props: ['modelValue', 'label'],
            emits: ['update:modelValue'],
            template: '<input :aria-label="label" :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
        }
        const wrapper = mount(CourseTable, { ...(attachToBody ? { attachTo: document.body } : {}), props: {
            view: 'entries',
            onChangeView: (view: string) => wrapper.setProps({ view }),
        }, global: {
            plugins: [pinia, createVuetify({ components: { VBtn, VBtnToggle, VMenu, VTextField, ...(renderTooltips ? { VTooltip } : {}) } })],
            components: {
                'v-btn': VBtn, 'v-btn-toggle': VBtnToggle, 'v-menu': VMenu,
                ...(renderActionButtons ? { 'v-text-field': VTextField } : {}),
                ...(renderTooltips ? { 'v-tooltip': VTooltip } : {}),
            }, stubs: {
                ItsGridBox: { template: '<div><slot /></div>' }, WorkEvaluationImport: true,
                WorkImportActions: true, WorkAiExport: true, WorkEvaluationPdf: true, WorkDropboxSource: true,
                CourseStudentNotes: true, CourseStudentIndicators: true, CurriculumPdfPreview: true, ItsRichTextEditor: true,
                'v-btn': renderActionButtons ? { template: '<button><slot /></button>' } : false, VBtn: false,
                'v-menu': false, VMenu: false,
                ...(renderActionButtons ? { 'v-text-field': false, VTextField: false } : {}),
                ...(renderCreationFields ? { 'v-text-field': creationTextField, VTextField: creationTextField } : {}),
                ...(renderTooltips ? { 'v-tooltip': false, VTooltip: false } : {}),
                'v-btn-toggle': false, VBtnToggle: false, 'v-tab': true, 'v-textarea': true,
                'v-tabs': { name: 'DateWorkTabs', emits: ['update:modelValue'], template: '<div />' },
                'v-date-input': renderActionButtons ? { name: 'DeadlineDateInput', template: '<div />' } : true,
                'v-list-subheader': true, 'v-divider': true, 'v-checkbox': true, 'v-switch': true,
                'v-dialog': { props: ['modelValue'], template: '<div><slot name="activator" :props="{}" /><slot v-if="modelValue" /></div>' },
                ...extraStubs,
            },
        } })
        return { wrapper, works, courses, date, first, second }
    }

    it('shows all warning types only in the student row and keeps other lesson and undated entries accessible', async () => {
        const { wrapper, courses, date } = mountCompletionTable(false, true, true)
        const student = { id: 21, user_id: 51, last_name: 'Beispiel' }
        courses.selected_course = {
            ...courses.selected_course,
            schoolyear_id: 3,
            semester_count: 2,
            students_info: [student, { id: 22, user_id: 53, last_name: 'Zielperson' }],
            course_dates: [date, { id: 2, date: '2026-10-13', status: ['free'] }],
        } as never
        useAdminStore().config = { selected_schoolyear: { id: 3, from: '2026-09-01', until: '2027-08-31' } } as never
        const entries = useCourseStudentEntryStore()
        const entry = { user_id: 51, teaching_course_id: 18 }
        vi.mocked(entries.indexTableData).mockResolvedValue({ data: [
            { ...entry, id: 1, date: date.date, type: 'FW' },
            { ...entry, id: 2, date: '2026-10-11', type: 'LA' },
            { ...entry, id: 3, date: '2026-10-13', type: 'LV' },
            { ...entry, id: 4, date: '2027-02-01', type: 'NB' },
            { ...entry, id: 5, date: '2026-10-14', type: 'FW', source: 'course_work' },
            { ...entry, id: 6, date: '2026-10-14', type: 'FW', teaching_course_id: 99 },
            { ...entry, id: 7, date: '2026-10-14', type: 'FW', user_id: 52 },
            { ...entry, id: 8, date: '2025-11-18', type: 'FW' },
            { ...entry, id: 9, date: date.date, type: 'M' },
        ] } as never)

        try {
            await wrapper.setProps({ activeSemester: 1, semesterTwoStartDate: '2027-02-01' })
            await (wrapper.vm as any).loadCourseTableData(18, true)
            await flushPromises()
            const cell = wrapper.get('.course-table-entry-cell--interactive')
            expect(cell.text()).toContain('M')
            expect(cell.text()).not.toContain('FW')
            const badge = wrapper.get('th[scope="row"] button.course-table-early-warning')
            expect(badge.text()).toContain('Frühwarnungen (3)')
            await badge.trigger('click')
            const cards = () => wrapper.get('[data-testid="course-table-cell-entry-list"]').findAll('[data-testid^="course-table-cell-entry-card-"]')
            expect(cards().map(card => card.attributes('data-testid'))).toEqual([
                'course-table-cell-entry-card-assessment-4', 'course-table-cell-entry-card-assessment-1', 'course-table-cell-entry-card-assessment-2',
            ])
            expect(cards().map(card => card.text())).toEqual([
                expect.stringContaining('01.02.2027'), expect.stringContaining('12.10.2026'), expect.stringContaining('11.10.2026'),
            ])
            await wrapper.findAll('button').find(button => button.text() === 'Schließen')!.trigger('click')
            await cell.trigger('click')
            expect(cards().map(card => card.attributes('data-testid'))).toEqual(['course-table-cell-entry-card-assessment-9'])
            await wrapper.findAll('button').find(button => button.text() === 'Schließen')!.trigger('click')
            const entriesBadge = wrapper.get('.course-table-entries-without-column')
            expect(entriesBadge.text()).toBe('Einträge')
            await entriesBadge.trigger('click')
            expect(cards().map(card => card.attributes('data-testid'))).toEqual(['course-table-cell-entry-card-assessment-3'])
            expect(cards()[0].text()).toContain('13.10.2026')
            await wrapper.setProps({ activeSemester: 2 })
            expect(badge.text()).toContain('Frühwarnungen (3)')
            await badge.trigger('click')
            await wrapper.get('[data-testid="course-table-transfer-entry-assessment-4"]').trigger('click')
            expect(wrapper.get('[data-testid="course-table-transfer-bar"]').text()).toContain('Schüler:innen am Anfang ihrer Zeilen')
            await wrapper.get('th input[aria-label="Frühwarnung für Zielperson übernehmen"]').setValue(true)
            vi.mocked(entries.transfer).mockResolvedValue({ data: [{ ...entry, user_id: 53, id: 10, type: 'NB', date: '2027-02-01' }] } as never)
            await wrapper.get('[data-testid="course-table-transfer-confirm"]').trigger('click')
            await flushPromises()
            expect(entries.transfer).toHaveBeenCalledExactlyOnceWith(4, { user_ids: ['53'] }, 'assessment')
            expect(wrapper.findAll('th[scope="row"] button.course-table-early-warning')).toHaveLength(2)
            await wrapper.setProps({ view: 'attendance' })
            await badge.trigger('click')
            expect(wrapper.get('[data-testid="course-table-cell-entry-card-assessment-4"]').text()).toContain('01.02.2027')
        } finally {
            wrapper.unmount()
        }
    })

    it('summarizes behaviour by short code and Weitere per entry at student names within course, semester and schoolyear scope', async () => {
        const { wrapper, courses, date } = mountCompletionTable(false, true, true)
        courses.uses_entry_areas_for_grading_schema = true
        courses.selected_course = {
            ...courses.selected_course,
            schoolyear_id: 3,
            semester_count: 2,
            students_info: [
                { id: 21, user_id: 51, last_name: 'Alpha' },
                { id: 22, user_id: 52, last_name: 'Beta' },
            ],
            course_dates: [date, { id: 2, date: '2026-10-19' }],
            teacher_teaching_behaviour: [
                { short_name: 'E', name: 'Ermutigung' },
                { short_name: 'M', name: 'Mahnung im Unterricht' },
            ],
            teaching_entry_area: {
                id: 1,
                entry_definitions: [
                    { short_name: 'A5', category: 'Benotung', name: 'Auftrag' },
                    { short_name: 'V', category: 'Verhalten', name: 'Verhaltensziel' },
                    { short_name: 'E', category: 'Verhalten', name: 'Ermutigung' },
                    { short_name: 'Info', category: 'Weitere', name: 'Information an Eltern' },
                    { short_name: 'N', category: 'Weitere', name: 'Notiz' },
                    { short_name: 'FW', category: 'Weitere', name: 'Frühwarnung Mahnung' },
                ],
            },
        } as never
        useAdminStore().config = {
            selected_schoolyear: { id: 3, from: '2026-09-01', until: '2027-08-31' },
        } as never

        const entries = useCourseStudentEntryStore()
        vi.mocked(entries.indexTableData).mockResolvedValue({
            data: [
                { id: 101, user_id: 51, teaching_course_id: 18, date: '2026-10-12', type: 'V' },
                { id: 102, user_id: 51, teaching_course_id: 18, date: '2026-10-12', type: 'E' },
                { id: 103, user_id: 51, teaching_course_id: 18, date: '2026-10-19', type: 'Info' },
                { id: 104, user_id: 51, teaching_course_id: 18, date: null, type: 'Info' },
                { id: 105, user_id: 51, teaching_course_id: 18, date: '2026-10-12', type: 'A5', grade: '2' },
                { id: 106, user_id: 51, teaching_course_id: 18, date: '2026-10-12', type: 'FW' },
                { id: 107, user_id: 51, teaching_course_id: 18, date: '2027-03-05', type: 'N' },
                { id: 108, user_id: 51, teaching_course_id: 99, date: '2026-10-12', type: 'Info' },
                { id: 109, user_id: 52, teaching_course_id: 18, date: '2026-10-12', type: 'Info' },
                { id: 110, user_id: 999, teaching_course_id: 18, date: '2026-10-12', type: 'E' },
                { id: 111, user_id: 51, teaching_course_id: 18, date: '2026-10-20', type: 'A5', source: 'course_work', teaching_course_work_id: 65 },
            ],
            behaviour_entries: [
                { id: 201, user_id: 51, teaching_course_id: 18, date: '2026-10-12', type: 'E' },
                { id: 202, user_id: 51, teaching_course_id: 18, date: '2026-10-12', type: 'E', kind: 'behaviour' },
                { id: 203, user_id: 51, teaching_course_id: 18, date: '2026-10-12', type: 'M' },
                { id: 204, user_id: 51, teaching_course_id: 18, date: '2026-10-12', type: 'E', kind: 'notification' },
                { id: 205, user_id: 51, teaching_course_id: 18, date: '2026-10-12', type: 'M', kind: 'reminder' },
                { id: 206, user_id: 51, teaching_course_id: 18, date: '2025-11-10', type: 'M' },
                { id: 207, user_id: 52, teaching_course_id: 18, date: '2026-10-12', type: 'M' },
            ],
        } as never)

        const summaryLabels = (row: DOMWrapper<Element>) =>
            row.findAll('[data-testid="course-table-entry-summary"] .course-table-entry-summary-item')
                .map(item => item.text())

        try {
            await wrapper.setProps({ activeSemester: 1, semesterTwoStartDate: '2027-02-01' })
            await flushPromises()
            await (wrapper.vm as any).loadCourseTableData(18, true)
            await flushPromises()

            const rows = () => wrapper.findAll('tbody > tr.course-table-row')
            expect(rows()).toHaveLength(2)
            expect(summaryLabels(rows()[0])).toEqual(['E ×3', 'M', 'V', 'Info', 'Info'])
            expect(summaryLabels(rows()[1])).toEqual(['M', 'Info'])
            const summaryText = rows()[0].get('[data-testid="course-table-entry-summary"]').text()
            expect(summaryText).not.toContain('Ermutigung')
            expect(summaryText).not.toContain('Information an Eltern')
            expect(summaryText).not.toContain('Verhaltensziel')

            const firstCellBadges = rows()[0].findAll('.course-table-entry-cell')[0].get('[data-testid="course-table-entry-cell-badges"]').text()
            expect(firstCellBadges).toContain('A5')
            expect(firstCellBadges).toContain('V')
            expect(firstCellBadges).toContain('E')
            expect(firstCellBadges).not.toContain('FW')
            expect(rows()[0].get('button.course-table-early-warning').text()).toContain('Frühwarnungen (1)')

            const undatedBadge = rows()[0].get('.course-table-entries-without-column')
            expect(undatedBadge.text()).toBe('Einträge')
            await undatedBadge.trigger('click')
            const cards = wrapper.get('[data-testid="course-table-cell-entry-list"]').findAll('[data-testid^="course-table-cell-entry-card-"]')
            expect(cards.map(card => card.attributes('data-testid'))).toEqual(['course-table-cell-entry-card-assessment-104'])
            await wrapper.findAll('button').find(button => button.text() === 'Schließen')!.trigger('click')

            const loadCalls = vi.mocked(entries.indexTableData).mock.calls.length
            await wrapper.setProps({ activeSemester: 2 })
            await flushPromises()
            expect(summaryLabels(rows()[0])).toEqual(['Info', 'N'])
            expect(rows()[1].find('[data-testid="course-table-entry-summary"]').exists()).toBe(false)
            expect(vi.mocked(entries.indexTableData).mock.calls).toHaveLength(loadCalls)

            await wrapper.setProps({ view: 'attendance' })
            await flushPromises()
            expect(wrapper.find('[data-testid="course-table-entry-summary"]').exists()).toBe(false)
        } finally {
            wrapper.unmount()
        }
    })

    it('shows only the shared assessment progress in each student cell for the selected semester', async () => {
        const { wrapper, courses } = mountCompletionTable()
        const studentRows = [
            { id: 21, user_id: 51, last_name: 'Beispiel A' },
            { id: 22, user_id: 52, last_name: 'Beispiel B' },
            { id: 23, user_id: 53, last_name: 'Beispiel C' },
        ]
        const part = (sum: number | null) => ({
            id: 7, name: 'Leistungsfeststellungen', status: sum === null ? 'empty' : 'complete',
            trace: { method: 'sum_percent', sum, maximum: 100 },
        })
        const gradingReport = {
            course_id: 18, schoolyear_id: 3, semester_count: 2,
            students: studentRows.map((student, index) => ({
                user_id: student.user_id,
                semesters: [
                    { semester: 1, parts: [part([35, 92, null][index]), { ...part(12), id: 8, name: 'Andere Punkte' }] },
                    { semester: 2, parts: [part(75)] },
                ],
            })),
        }
        const get = vi.spyOn(axios, 'get').mockResolvedValue({ data: { data: gradingReport } })
        const schoolyear = { id: 3 }
        useAdminStore().config = { selected_schoolyear: schoolyear } as never
        vi.mocked(useCourseStudentEntryStore().indexTableData).mockResolvedValue({ data: [] } as never)
        const course = { ...courses.selected_course, schoolyear_id: 3, students_info: studentRows }
        courses.uses_entry_areas_for_grading_schema = true
        courses.selected_course = course as never
        try {
            await wrapper.setProps({ activeSemester: 1 })
            await flushPromises()

            expect(get).toHaveBeenCalledWith(expect.stringMatching(/18.*semester=3/), expect.any(Object))
            const studentCells = () => wrapper.findAll('.course-table-student-cell')
            const progress = studentCells().map(cell => cell.findAll('.assignment-progress'))
            expect(progress.map(bars => bars.map(bar => bar.attributes('title')))).toEqual([
                ['Leistungsfeststellungen: 35 %'], ['Leistungsfeststellungen: 92 %'], ['Leistungsfeststellungen: Keine Bewertung'],
            ])
            expect(progress[0][0].get('.assignment-progress-label').text()).toBe('35 %')
            expect(progress[0][0].get('v-progress-linear').attributes('aria-label')).toBe('Leistungsfeststellungen')
            expect(progress[2][0].find('.assignment-progress-fill').exists()).toBe(false)
            expect(progress[2][0].get('v-progress-linear').attributes('aria-hidden')).toBe('true')
            const fillStyle = progress[0][0].get('.assignment-progress-fill').attributes('style')
            const boundaryStyles = progress[0][0].findAll('.assignment-grade-boundary').map(marker => marker.attributes('style'))

            await wrapper.setProps({ activeSemester: 2 })
            expect(studentCells().map(cell => cell.get('.assignment-progress').attributes('title')))
                .toEqual(Array(3).fill('Leistungsfeststellungen: 75 %'))
            expect(get.mock.calls.filter(([url]) => url.endsWith('/evaluations?semester=3'))).toHaveLength(1)

            useTeachingStore().settings = { teaching_calculations_enabled: false } as never
            await flushPromises()
            expect(wrapper.find('.assignment-progress').exists()).toBe(false)

            const card = mount(CourseStudentPerformance, {
                props: { course, schoolyear, student: studentRows[0], activeSemester: 1, gradingReport },
            })
            try {
                expect(fillStyle).toBe(card.get('.assignment-progress-fill').attributes('style'))
                const cardProgress = card.get('.assignment-progress')
                expect(boundaryStyles).toEqual(cardProgress.findAll('.assignment-grade-boundary').map(marker => marker.attributes('style')))
            } finally {
                card.unmount()
            }
        } finally {
            wrapper.unmount()
            get.mockRestore()
        }
    })

    it.each([
        { content: '<p><br></p>', attendance: { s_10: false }, expected: 'Stoff fehlt' },
        { content: '<p>Teststoff</p>', attendance: {}, expected: 'Anwesenheit ist offen' },
        { content: '', attendance: {}, expected: 'Stoff fehlt und Anwesenheit ist offen' },
        { content: '<p>Teststoff</p>', attendance: { s_10: false }, expected: '' },
    ])('flags only the open parts of a past lesson: $expected', async ({ content, attendance, expected }) => {
        const { wrapper, courses, date } = mountCompletionTable()
        courses.selected_course = {
            ...courses.selected_course, students_info: [{ id: 10, last_name: 'Beispiel' }],
            course_dates: [{ ...date, hours: [2], content, attendance_checked: false, attendance }],
        } as never

        try {
            await wrapper.setData({ deadlineNow: Date.parse('2026-10-13T10:00:00Z') })

            const label = wrapper.get('th.course-table-work-label')
            const description = expected ? `Vergangene Unterrichtstermine: ${expected}` : undefined
            expect(label.attributes('aria-description')).toBe(description)
            expect(label.attributes('title')).toBe(description)
            expect(label.text()).toBe('Arbeiten')
            const dateHeader = wrapper.get('thead .course-table-date-col')
            expect(dateHeader.attributes('aria-description')).toBe(expected || undefined)
            expect(dateHeader.classes().includes('course-table-date-col--warning')).toBe(Boolean(expected))
        } finally {
            wrapper.unmount()
        }
    })

    it('marks each affected date and leaves a documented date with open manual work unmarked', async () => {
        const { wrapper, courses, works, first, date } = mountCompletionTable()
        const missingContent = { ...date, hours: [2], attendance_checked: true }
        const openAttendance = { id: 2, date: '2026-10-19', hours: [2], content: 'Teststoff' }
        const documented = { id: 3, date: '2026-10-26', hours: [2], content: 'Teststoff', attendance_checked: true }
        const next = { id: 4, date: '2026-11-09', hours: [2] }
        courses.selected_course = {
            ...courses.selected_course, students_info: [{ id: 10, last_name: 'Beispiel' }],
            course_dates: [missingContent, openAttendance, documented, next],
        } as never
        works.courseWorks = [{ ...first, date_for_all_groups: documented.date,
            automation_enabled: false, status: { completion_override: false } }] as never

        try {
            await wrapper.setData({ deadlineNow: Date.parse('2026-11-02T10:00:00Z') })
            const dateHeaders = () => wrapper.findAll('thead .course-table-date-col')
            expect(wrapper.get('[aria-label="Status: Manuell offen"]').text()).toBe('Manuell offen')
            expect(wrapper.get('.course-table-work-label').attributes('aria-description'))
                .toBe('Vergangene Unterrichtstermine: Stoff fehlt und Anwesenheit ist offen')
            expect(dateHeaders().map(header => header.attributes('aria-description')))
                .toEqual(['Stoff fehlt', 'Anwesenheit ist offen', undefined, undefined])
            expect(dateHeaders().map(header => header.classes().includes('course-table-date-col--warning')))
                .toEqual([true, true, false, false])
            expect(dateHeaders()[3].attributes('aria-current')).toBe('date')
            expect(dateHeaders()[3].get('.d-sr-only').text()).toBe('Nächster Unterrichtstag')

            await wrapper.setProps({ view: 'attendance' })
            expect(wrapper.find('.course-table-work-label').exists()).toBe(false)
            expect(wrapper.find('thead .course-table-date-col--warning').exists()).toBe(false)
        } finally {
            wrapper.unmount()
        }
    })

    it('ignores future, running, free and fully cancelled dates and uses the visible semester', async () => {
        const { wrapper, courses } = mountCompletionTable()
        useSchoolHourStore().school_hours = [
            { hour: 2, from: '09:00:00', until: '09:50:00' },
            { hour: 3, from: '10:00:00', until: '10:50:00' },
            { hour: 4, from: '11:00:00', until: '11:50:00' },
        ] as never
        courses.selected_course = {
            ...courses.selected_course, students_info: [{ id: 10, last_name: 'Beispiel' }],
            course_dates: [
                { id: 1, date: '2026-10-26', hours: [2], status: ['free'], free_reason: 'Feiertag' },
                { id: 2, date: '2026-10-27', hours: [2], status: ['free'], free_reason: 'Ferien' },
                { id: 3, date: '2026-10-28', hours: [2], cancelled_hours: [2] },
                { id: 4, date: '2026-10-29', hours: [2], status: ['entfaellt'] },
                { id: 5, date: '2026-10-30', hours: [2], content: 'Teststoff', attendance_checked: true },
                { id: 6, date: '2026-11-02', hours: [2, 3, 4], cancelled_hours: [4] },
                { id: 7, date: '2026-11-03', hours: [2] },
            ],
        } as never

        try {
            await wrapper.setProps({ activeSemester: 1, semesterTwoStartDate: '2026-11-01' })
            await wrapper.setData({ deadlineNow: Date.parse('2026-11-02T09:30:00Z') })

            const warning = () => wrapper.get('th.course-table-work-label').attributes('aria-description')
            const markedDates = () => wrapper.findAll('thead .course-table-date-col--warning')
            expect(warning()).toBeUndefined()
            expect(markedDates()).toHaveLength(0)

            await wrapper.setProps({ activeSemester: 2 })
            expect(warning()).toBeUndefined()

            await wrapper.setData({ deadlineNow: Date.parse('2026-11-02T09:50:00Z') })
            expect(warning()).toContain('Stoff fehlt und Anwesenheit ist offen')
            expect(markedDates()).toHaveLength(1)
            expect(markedDates()[0].get('.course-table-date-title').text()).toContain('2.11.')

            await wrapper.setProps({ activeSemester: 1 })
            expect(warning()).toBeUndefined()
            expect(markedDates()).toHaveLength(0)
        } finally {
            wrapper.unmount()
        }
    })

    function gradingGear(workflow: DOMWrapper<Element>) {
        return workflow.get<HTMLButtonElement>('button[aria-label^="Bewertung verwalten"], button[aria-label^="Bewertung ansehen"]')
    }

    it('saves a dated manual work from assessment choice with the contextual deadline', async () => {
        const { wrapper, courses, date } = mountCompletionTable(false, true, false, true)
        useAdminStore().config = { user: { id: 7 } } as never
        courses.uses_entry_areas_for_grading_schema = true
        const work = { id: 81, title: 'Fiktive Arbeit', type: 'A5', teaching_course_id: 18, groups: [],
            date_for_all_groups: date.date, finish_until_date: date.date, automation_enabled: false }
        const post = vi.spyOn(axios, 'post').mockResolvedValue({ data: { data: work } })
        vi.stubGlobal('axios', { get: vi.fn().mockResolvedValue({ data: { connected: false } }), post })
        const vm = wrapper.vm as any
        vm.loadCourseTableData = vi.fn().mockResolvedValue(true)
        const button = (text: string) => wrapper.findAll('button').find(item => item.text() === text && item.isVisible())!
        const titleInput = () => wrapper.get('input[aria-label="Titel"]')
        try {
            await wrapper.get('[aria-label$=": neue Arbeit anlegen"]').trigger('click')
            expect(wrapper.text()).toContain('1. Typ und Titel')
            await button('A5 - Auftrag').trigger('click')
            await titleInput().setValue(work.title)
            await button('Weiter').trigger('click')
            expect(wrapper.text()).toContain('2. Einstellungen der Arbeit')
            await button('Zurück zu Typ und Titel').trigger('click')
            expect(titleInput().element.value).toBe(work.title)
            expect(button('A5 - Auftrag').attributes('aria-pressed')).toBe('true')
            await button('Weiter').trigger('click')
            expect(button('Manuelle Beurteilung').attributes('aria-pressed')).toBe('true')
            await wrapper.get('input[value="portal"]').setValue(true)
            expect(button('Ohne Online-Test fortfahren')).toBeUndefined()
            expect(wrapper.findComponent({ name: 'FilePond' }).exists()).toBe(false)
            expect(post).not.toHaveBeenCalled()
            await button('Speichern').trigger('click')
            await flushPromises()
            expect(post).toHaveBeenCalledExactlyOnceWith('/api/admin/teaching/course_works', expect.objectContaining({
                title: work.title, type: work.type, automation_enabled: false,
                date_for_all_groups: date.date, finish_until_date: date.date,
                submission_method: { channel: 'portal', email: null },
            }))
            expect(post.mock.calls[0][1]).not.toHaveProperty('module_handshake')
            expect(post.mock.calls[0][1]).not.toHaveProperty('test_selection')
            vm.openExistingWorkDialog(date, work)
            await flushPromises()
            expect(vm.workDialogForm).toMatchObject({ id: 81, automation_enabled: false, finish_until_date: date.date })
            expect(wrapper.find('[aria-label="Ablauf der Arbeit"]').exists()).toBe(false)
            expect(wrapper.getComponent({ name: 'WorkSubmissionMethod' }).props('standalone')).toBe(true)
        } finally { wrapper.unmount(); post.mockRestore(); vi.unstubAllGlobals() }
    })
    it('keeps work details out of the compact card and opens its own tooltip on hover and keyboard focus', async () => {
        vi.stubGlobal('visualViewport', Object.assign(new EventTarget(), {
            width: 1024, height: 768, offsetLeft: 0, offsetTop: 0, scale: 1,
        }))
        const { wrapper, works, first } = mountCompletionTable(true, false, true)
        try {
            works.courseWorks = [{ ...first, description: 'Hinweise zur Arbeit',
                finish_until_date: '2026-10-20', finish_until_time: '16:00',
                status: { student_distribution: { prepared_at: '2026-10-12T10:00:00Z' } } }] as never
            await flushPromises()
            const card = wrapper.get('.course-table-work-summary')
            expect(card.text()).toContain(first.title).not.toContain('Abgabefrist').not.toContain('Schülerbereich')
            expect(card.attributes('aria-describedby')).toMatch(/^v-tooltip-/)
            const otherControl = document.createElement('button')
            wrapper.element.prepend(otherControl)
            const tooltipIsOpen = () => document.getElementById(card.attributes('aria-describedby'))
                ?.classList.contains('v-overlay--active')
            ;(card.element as HTMLElement).focus()
            await vi.waitFor(() => {
                const tooltip = document.getElementById(card.attributes('aria-describedby'))
                expect(tooltip?.classList.contains('v-overlay--active')).toBe(true)
                expect(tooltip?.textContent).toContain('Abgabefrist: 20.10. 16:00')
                expect(tooltip?.textContent).toContain('Schülerbereich: vorbereitet')
                expect(tooltip?.textContent).toContain('Hinweise zur Arbeit')
            })
            otherControl.focus()
            await vi.waitFor(() => expect(tooltipIsOpen()).toBe(false))
            await card.trigger('mouseenter')
            await vi.waitFor(() => expect(tooltipIsOpen()).toBe(true))
            await card.trigger('mouseleave')
            await vi.waitFor(() => expect(tooltipIsOpen()).toBe(false))
        } finally { wrapper.unmount(); vi.unstubAllGlobals() }
    })

    async function startManualGrading(wrapper: ReturnType<typeof mountCompletionTable>['wrapper'], tab = 'students') {
        wrapper.getComponent({ name: 'DateWorkTabs' }).vm.$emit('update:modelValue', tab)
        await flushPromises()
    }

    it('shows the surname as text and opens student details from the row header', async () => {
        const open = vi.fn()
        const { wrapper, courses } = mountCompletionTable(false, false, false, false, {
            CourseStudentNotes: { template: '<div />', methods: { open } },
        })
        const student = { id: 901, user_id: 12, first_name: 'Ada', last_name: 'Test' }
        courses.selected_course.students_info = [student] as never
        try {
            await flushPromises()
            const header = wrapper.get('th[scope="row"][aria-haspopup="dialog"]')
            const surname = header.get('.course-table-student-name')

            expect(surname.text()).toBe('Test')
            expect(surname.element.closest('button, [role="button"]')).toBeNull()
            expect(header.attributes('tabindex')).toBe('0')
            await surname.trigger('click')
            await header.trigger('keydown', { key: 'Enter' })
            await header.trigger('keydown', { key: ' ' })

            expect(open.mock.calls).toEqual(Array.from({ length: 3 }, () => [student, 'overview', header.element]))
        } finally { wrapper.unmount() }
    })

    it('toggles the performance bar and allowed contact or birth details in the V4 student column', async () => {
        const get = vi.spyOn(axios, 'get').mockImplementation(async (url) => String(url).includes('student-login-dates')
            ? { data: { data: { course_id: 18, students: [{ course_student_id: 501, birth_date: '2010-03-15', age: 16 }] } } }
            : { data: { data: {} } }) as never
        const { wrapper, courses } = mountCompletionTable(false, false, false, false, { CourseStudentPerformance: true })
        const student = {
            id: 901, user_id: 12, course_student_id: 501, last_name: 'Beispiel', email: 'person@example.test',
            birth_date: '1999-01-01', age: 27,
        }
        courses.selected_course.students_info = [
            student,
            { id: 902, user_id: 13, last_name: 'Platzhalter', email: 'placeholder@example.test', email_is_placeholder: true },
        ] as never
        useAdminStore().config = { selected_schoolyear: { id: 3 } } as never

        try {
            await wrapper.setProps({ v4Layout: true })
            ;(wrapper.vm as any).assignmentGradingReport = { course_id: 18 }
            await flushPromises()
            const toggle = (label: string) => wrapper.get(`thead button[aria-label="${label}"]`)
            const progress = () => wrapper.findAllComponents({ name: 'CourseStudentPerformance' })
            const row = () => wrapper.get('th[data-course-student-id="901"]')
            const extraDetails = () => row().findAll('.course-table-student-extra').map(line => line.text())
            const birth = toggle('Geburtsdatum und Alter')
            expect(birth.attributes('disabled')).toBeUndefined()
            expect(birth.attributes('aria-pressed')).toBe('false')
            expect(extraDetails()).toEqual([])
            expect(progress()).toHaveLength(2)

            await toggle('Leistungsbalken').trigger('click')
            expect(progress()).toHaveLength(0)
            await toggle('Leistungsbalken').trigger('click')
            expect(progress()).toHaveLength(2)

            await toggle('E-Mail-Adressen').trigger('click')
            expect(extraDetails()).toEqual(['person@example.test'])
            expect(wrapper.text()).not.toContain('placeholder@example.test')
            await toggle('E-Mail-Adressen').trigger('click')
            expect(extraDetails()).toEqual([])

            // Course flags must not block the table toggle or pull birth_date from the generic store.
            courses.selected_course.teaching_show_student_age = false
            await flushPromises()
            await birth.trigger('click')
            await flushPromises()
            expect(birth.attributes('aria-pressed')).toBe('true')
            expect(extraDetails()).toEqual(['15.03.2010 · 16 Jahre'])
            courses.selected_course.teaching_show_student_age = true
            await flushPromises()
            expect(birth.attributes('aria-pressed')).toBe('true')
            expect(extraDetails()).toEqual(['15.03.2010 · 16 Jahre'])
            await birth.trigger('click')
            expect(birth.attributes('aria-pressed')).toBe('false')
            expect(extraDetails()).toEqual([])
        } finally { wrapper.unmount(); get.mockRestore() }
    })

    it('toggles last login independently of course flags, maps by course_student_id and persists booleans only', async () => {
        const storageKey = 'teaching:student-column-display:4242'
        localStorage.removeItem(storageKey)
        const get = vi.spyOn(axios, 'get').mockImplementation(async (url) => String(url).includes('student-login-dates')
            ? {
                data: {
                    data: {
                        course_id: 18,
                        students: [
                            { course_student_id: 71, birth_date: '2011-05-06', age: 15, login_at: '14.10.2026, 07:45 Uhr' },
                            { course_student_id: 501, birth_date: '2000-01-01', age: 26, login_at: 'WRONG-ROW-ID' },
                            { course_student_id: 601, birth_date: '1999-09-09', age: 27, login_at: 'WRONG-USER-ID' },
                        ],
                    },
                },
            }
            : { data: { data: {} } }) as never
        const { wrapper, courses } = mountCompletionTable(false, false, false, false, {
            CourseStudentPerformance: true,
            CourseStudentNotes: { name: 'CourseStudentNotes', props: ['tableIdentityDetails', 'course'], template: '<div />', methods: { open() {} } },
        })
        courses.selected_course.teaching_show_student_age = false
        courses.selected_course.teaching_show_student_last_login = false
        courses.selected_course.students_info = [{
            id: 501, user_id: 601, course_student_id: 71, last_name: 'Beispiel',
            birth_date: '1980-02-02', age: 46, login_at: 'STORE-LOGIN',
        }] as never
        useAdminStore().config = { user: { id: 4242 }, selected_schoolyear: { id: 3 } } as never

        try {
            await wrapper.setProps({ v4Layout: true })
            await flushPromises()
            const loginCalls = () => get.mock.calls.filter(([url]) => String(url).includes('student-login-dates'))
            const toggle = (label: string) => wrapper.get(`thead button[aria-label="${label}"]`)
            const row = () => wrapper.get('th[data-course-student-id="501"]')
            const extraDetails = () => row().findAll('.course-table-student-extra').map(line => line.text())
            const notesDetails = () => wrapper.getComponent({ name: 'CourseStudentNotes' }).props('tableIdentityDetails') as any

            const birth = toggle('Geburtsdatum und Alter')
            const lastLogin = toggle('Letzte Anmeldung')
            expect(birth.attributes('disabled')).toBeUndefined()
            expect(lastLogin.element.tagName).toBe('BUTTON')
            expect(lastLogin.attributes('aria-pressed')).toBe('false')
            expect(lastLogin.attributes('title')).toBeTruthy()
            expect(loginCalls()).toHaveLength(0)

            await lastLogin.trigger('click')
            await flushPromises()
            expect(lastLogin.attributes('aria-pressed')).toBe('true')
            expect(birth.attributes('aria-pressed')).toBe('false')
            expect(loginCalls().at(-1)?.[0]).toBe(studentLoginDates.url(18, {
                query: { table_birth_details: 0, table_last_login: 1 },
            }))
            expect(extraDetails()).toEqual(['Letzte Anmeldung: 14.10.2026, 07:45 Uhr'])
            expect(wrapper.text()).not.toContain('STORE-LOGIN')
            expect(notesDetails()).toEqual({ birthDetails: true, lastLogin: true })

            await birth.trigger('click')
            await flushPromises()
            expect(loginCalls().at(-1)?.[0]).toBe(studentLoginDates.url(18, {
                query: { table_birth_details: 1, table_last_login: 1 },
            }))
            expect(extraDetails()).toEqual(['06.05.2011 · 15 Jahre', 'Letzte Anmeldung: 14.10.2026, 07:45 Uhr'])
            expect(extraDetails().join(' ')).not.toContain('WRONG-')
            expect(notesDetails()).not.toHaveProperty('byMembership')

            const savedRaw = localStorage.getItem(storageKey)!
            const saved = JSON.parse(savedRaw)
            expect(saved).toEqual({ progress: true, email: false, birthDetails: true, lastLogin: true })
            expect(Object.values(saved).every(value => typeof value === 'boolean')).toBe(true)
            expect(savedRaw).not.toContain('2011-05-06')
            expect(savedRaw).not.toContain('07:45')
        } finally {
            wrapper.unmount()
            get.mockRestore()
            localStorage.removeItem(storageKey)
        }
    })

    it('restores only boolean toggles per account and requests nothing outside V4 or when all sensitive toggles are off', async () => {
        const storageKey = 'teaching:student-column-display:4243'
        localStorage.setItem(storageKey, JSON.stringify({
            progress: false, email: true, birthDetails: 'yes', lastLogin: true, extra: 'nicht-uebernehmen',
        }))
        const get = vi.spyOn(axios, 'get').mockResolvedValue({ data: { data: { course_id: 18, students: [] } } } as never)
        const { wrapper, courses } = mountCompletionTable(false, false, false, false, { CourseStudentPerformance: true })
        courses.selected_course.students_info = [{ id: 501, user_id: 601, course_student_id: 71, last_name: 'Beispiel' }] as never
        useAdminStore().config = { user: { id: 4243 }, selected_schoolyear: { id: 3 } } as never

        try {
            await flushPromises()
            const loginCalls = () => get.mock.calls.filter(([url]) => String(url).includes('student-login-dates'))
            expect(loginCalls()).toHaveLength(0)
            expect(wrapper.find('thead button[aria-label="Letzte Anmeldung"]').exists()).toBe(false)
            expect((wrapper.vm as any).studentColumnDisplay).toEqual({
                progress: false, email: true, birthDetails: false, lastLogin: true,
            })

            await wrapper.setProps({ v4Layout: true })
            await flushPromises()
            expect(loginCalls()).toHaveLength(1)
            expect(loginCalls()[0][0]).toBe(studentLoginDates.url(18, {
                query: { table_birth_details: 0, table_last_login: 1 },
            }))

            await wrapper.get('thead button[aria-label="Letzte Anmeldung"]').trigger('click')
            await flushPromises()
            expect(loginCalls()).toHaveLength(1)
            expect((wrapper.vm as any).studentColumnDisplay.lastLogin).toBe(false)
            expect(JSON.parse(localStorage.getItem(storageKey)!)).toEqual({
                progress: false, email: true, birthDetails: false, lastLogin: false,
            })
        } finally {
            wrapper.unmount()
            get.mockRestore()
            localStorage.removeItem(storageKey)
        }
    })

    it('returns to the same student and profile tab after cancelling a new entry', async () => {
        const open = vi.fn()
        const { wrapper, courses } = mountCompletionTable(true, true, false, false, {
            CourseStudentNotes: {
                name: 'CourseStudentNotes',
                emits: ['create-undated-entry'],
                template: '<div />',
                methods: { open },
            },
        })
        const student = { id: 501, user_id: 601, course_student_id: 71, last_name: 'Beispiel' }
        courses.uses_entry_areas_for_grading_schema = true
        courses.selected_course.students_info = [student] as never

        try {
            await wrapper.setProps({ v4Layout: true })
            await flushPromises()
            const cell = wrapper.get('th[data-course-student-id="501"]')
            wrapper.getComponent({ name: 'CourseStudentNotes' }).vm.$emit('create-undated-entry', student, cell.element, 'performance')
            await flushPromises()

            const form = wrapper.get('[data-testid="course-table-cell-entry-form"]')
            const cancel = form.findAll('button').find((button) => button.text() === 'Abbrechen')
            expect(cancel).toBeDefined()
            await cancel!.trigger('click')
            expect(open).not.toHaveBeenCalled()
            const table = wrapper.vm as any
            table.restoreEntryDialogFocus()

            expect(open).toHaveBeenCalledExactlyOnceWith(student, 'performance', cell.element)
        } finally {
            wrapper.unmount()
        }
    })

    it('clears stale identity rows immediately and ignores late, mismatched or failed responses', async () => {
        type Deferred = { url: string, resolve: (value: unknown) => void, reject: (reason: unknown) => void }
        const pending: Deferred[] = []
        const get = vi.spyOn(axios, 'get').mockImplementation((url) => {
            if (String(url).includes('student-login-dates')) {
                return new Promise((resolve, reject) => pending.push({ url: String(url), resolve, reject }))
            }
            return Promise.resolve({ data: { data: {} } })
        }) as never
        const { wrapper, courses } = mountCompletionTable(false, false, false, false, {
            CourseStudentNotes: { name: 'CourseStudentNotes', props: ['tableIdentityDetails', 'course'], template: '<div />', methods: { open() {} } },
        })
        courses.selected_course.students_info = [{ id: 501, user_id: 601, course_student_id: 71, last_name: 'Beispiel' }] as never
        useAdminStore().config = { user: { id: 4250 }, selected_schoolyear: { id: 3 } } as never
        const response = (birthDate: string, courseId = 18) => ({
            data: { data: { course_id: courseId, students: [{ course_student_id: 71, birth_date: birthDate, age: 16, login_at: '15.10.2026, 09:00' }] } },
        })
        const extraDetails = () => wrapper.get('th[data-course-student-id="501"]').findAll('.course-table-student-extra').map(line => line.text())
        const notesDetails = () => wrapper.getComponent({ name: 'CourseStudentNotes' }).props('tableIdentityDetails') as any
        const toggle = (label: string) => wrapper.get(`thead button[aria-label="${label}"]`)
        let disposed = false

        try {
            await wrapper.setProps({ v4Layout: true })
            await flushPromises()

            expect(notesDetails()).toEqual({ birthDetails: true, lastLogin: true })

            // Off and on again: the first request becomes stale before the second resolves.
            await toggle('Geburtsdatum und Alter').trigger('click')
            await toggle('Geburtsdatum und Alter').trigger('click')
            await toggle('Geburtsdatum und Alter').trigger('click')
            await flushPromises()
            expect(pending).toHaveLength(2)
            pending[1].resolve(response('2010-03-15'))
            await flushPromises()
            expect(extraDetails()).toEqual(['15.03.2010 · 16 Jahre'])

            pending[0].resolve(response('1990-01-01'))
            await flushPromises()
            expect(extraDetails()).toEqual(['15.03.2010 · 16 Jahre'])

            // Changing requested fields removes old results before the next response arrives.
            await toggle('Letzte Anmeldung').trigger('click')
            await flushPromises()
            expect(pending).toHaveLength(3)
            expect(extraDetails()).toEqual([])
            expect(notesDetails()).toEqual({ birthDetails: true, lastLogin: true })

            // Disabling one field invalidates the combined response and ignores it when it arrives late.
            await toggle('Letzte Anmeldung').trigger('click')
            await flushPromises()
            expect(pending).toHaveLength(4)
            pending[2].resolve(response('2010-03-15'))
            await flushPromises()
            expect(extraDetails()).toEqual([])
            pending[3].resolve(response('2012-04-20'))
            await flushPromises()
            expect(extraDetails()).toEqual(['20.04.2012 · 16 Jahre'])

            // Course switch clears rows immediately and rejects mismatched course payloads.
            courses.selected_course = { ...courses.selected_course, id: 19 } as never
            await flushPromises()
            expect(extraDetails()).toEqual([])
            expect(notesDetails()).toEqual({ birthDetails: true, lastLogin: true })
            const course19Call = pending.find(call => call.url.includes('/courses/19/'))!
            course19Call.resolve(response('2013-07-08', 18))
            await flushPromises()
            expect(extraDetails()).toEqual([])

            // Account switch clears rows and toggles reset to that account's defaults.
            useAdminStore().config = { user: { id: 4251 }, selected_schoolyear: { id: 3 } } as never
            await flushPromises()
            expect(extraDetails()).toEqual([])
            expect(notesDetails()).toEqual({ birthDetails: true, lastLogin: true })

            // Unauthorized response renders no placeholder.
            await toggle('Letzte Anmeldung').trigger('click')
            await flushPromises()
            const unauthorized = pending.at(-1)!
            expect(unauthorized).toBeDefined()
            unauthorized.reject({ response: { status: 403 } })
            await flushPromises()
            expect(extraDetails()).toEqual([])

            // Unmount with an in-flight request ignores the late resolution.
            const beforeUnmountCount = pending.length
            await toggle('Geburtsdatum und Alter').trigger('click')
            await flushPromises()
            expect(pending.length).toBe(beforeUnmountCount + 1)
            const afterUnmount = pending[beforeUnmountCount]
            wrapper.unmount()
            disposed = true
            afterUnmount.resolve(response('2014-08-09', 19))
            await flushPromises()
        } finally {
            if (!disposed) wrapper.unmount()
            get.mockRestore()
            localStorage.removeItem('teaching:student-column-display:4250')
            localStorage.removeItem('teaching:student-column-display:4251')
        }
    })

    describe('horizontal mouse navigation', () => {
        async function mountScrollableCourseTable(view: string) {
            const { wrapper, courses, date } = mountCompletionTable()
            const student = { id: 901, user_id: 12, first_name: 'Ada', last_name: 'Test' }
            courses.selected_course.students_info = [student] as never
            await wrapper.setProps({ view })
            await flushPromises()

            const scroll = wrapper.get('.course-table-scroll').element as HTMLElement
            const capturePointer = vi.fn()
            Object.defineProperties(scroll, {
                clientWidth: { value: 400 },
                scrollWidth: { value: 1200 },
                setPointerCapture: { value: capturePointer },
            })
            return { wrapper, scroll, capturePointer, student, date, cell: wrapper.get('.course-table-entry-cell').element }
        }

        function pointer(target: Element, type: string, options: PointerEventInit = {}) {
            target.dispatchEvent(new PointerEvent(type, {
                bubbles: true, cancelable: true, pointerId: 1, pointerType: 'mouse', buttons: 1,
                clientX: 150, clientY: 80, ...options,
            }))
        }

        function mouseClick(target: Element) {
            return target.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, detail: 1 }))
        }

        it.each([
            ['entries', 'openEntryDialog'],
            ['attendance', 'toggleStudentAttendance'],
        ])('scrolls with a horizontal drag and preserves ordinary cell clicks in the %s view', async (view, cellAction) => {
            const { wrapper, scroll, capturePointer, student, date, cell } = await mountScrollableCourseTable(view)
            const activateCell = vi.spyOn(wrapper.vm as any, cellAction).mockImplementation(() => {})
            try {
                pointer(cell, 'pointerdown')
                pointer(cell, 'pointermove', { clientX: 149 })
                expect(scroll.scrollLeft).toBe(0)
                expect(capturePointer).not.toHaveBeenCalled()
                pointer(cell, 'pointerup', { buttons: 0 })
                expect(mouseClick(cell)).toBe(true)
                expect(activateCell).toHaveBeenCalledExactlyOnceWith(student, date)

                pointer(cell, 'pointerdown')
                pointer(cell, 'pointermove', { clientX: 148, clientY: 82 })
                expect(scroll.scrollLeft).toBe(0)
                pointer(cell, 'pointermove', { clientX: 148, clientY: 81 })
                expect(scroll.scrollLeft).toBe(2)
                expect(capturePointer).toHaveBeenCalledExactlyOnceWith(1)
                pointer(cell, 'pointermove', { clientX: 95, clientY: 84 })
                expect(scroll.scrollLeft).toBe(55)
                expect(capturePointer).toHaveBeenCalledExactlyOnceWith(1)
                pointer(scroll, 'pointerup', { clientX: 95, buttons: 0 })
                pointer(scroll, 'lostpointercapture', { buttons: 0 })
                expect(mouseClick(cell)).toBe(false)
                expect(activateCell).toHaveBeenCalledTimes(1)
                pointer(cell, 'pointermove', { clientX: 40 })
                expect(scroll.scrollLeft).toBe(55)

                pointer(cell, 'pointerdown')
                pointer(cell, 'pointerup', { buttons: 0 })
                expect(mouseClick(cell)).toBe(true)
                expect(activateCell).toHaveBeenCalledTimes(2)
            } finally { wrapper.unmount() }
        })

        it('scrolls from curriculum cells and their row header, but only opens details from a date cell', async () => {
            const { wrapper, scroll, date } = await mountScrollableCourseTable('entries')
            const details = wrapper.get('.course-table-curriculum-cell-button').element
            const label = wrapper.get('.course-table-curriculum-label').element
            const openDetails = vi.spyOn(wrapper.vm as any, 'openCurriculumDialog').mockImplementation(() => {})
            try {
                for (const element of [details, label]) {
                    scroll.scrollLeft = 80
                    pointer(element.querySelector('span')!, 'pointerdown')
                    pointer(element, 'pointermove', { clientX: 120 })
                    expect(scroll.scrollLeft).toBe(110)
                    pointer(scroll, 'pointermove', { clientX: 160 })
                    expect(scroll.scrollLeft).toBe(70)
                    pointer(scroll, 'pointerup', { buttons: 0 })
                    expect(mouseClick(element)).toBe(false)
                }
                expect(openDetails).not.toHaveBeenCalled()
                expect(wrapper.emitted('manage-curriculum')).toBeUndefined()

                expect(mouseClick(details)).toBe(true)
                expect(openDetails).toHaveBeenCalledExactlyOnceWith(date, details)
                expect(label.textContent).toContain('Curriculum')
                expect(label.querySelector('button')).toBeNull()
                expect(mouseClick(label)).toBe(true)
                expect(wrapper.emitted('manage-curriculum')).toBeUndefined()
            } finally { wrapper.unmount() }
        })

        it.each(['pointercancel', 'lostpointercapture'])('ends a drag on %s and allows a fresh gesture', async (endEvent) => {
            const { wrapper, scroll, cell } = await mountScrollableCourseTable('entries')
            try {
                pointer(cell, 'pointerdown')
                pointer(cell, 'pointermove', { clientX: 120 })
                expect(scroll.scrollLeft).toBe(30)
                pointer(scroll, endEvent, { buttons: 0 })
                pointer(cell, 'pointermove', { clientX: 70 })
                expect(scroll.scrollLeft).toBe(30)

                pointer(cell, 'pointerdown')
                pointer(cell, 'pointermove', { clientX: 165 })
                expect(scroll.scrollLeft).toBe(15)
            } finally { wrapper.unmount() }
        })

        it('keeps vertical gestures, touch, and date and work controls outside horizontal dragging', async () => {
            const { wrapper, scroll, capturePointer, date, cell } = await mountScrollableCourseTable('entries')
            const dateButton = wrapper.get(`[data-testid="course-date-cancellation-${date.id}"]`).element
            const workButton = wrapper.get('.course-table-work-summary').element
            const openDate = vi.spyOn(wrapper.vm as any, 'openCancellationDialog').mockImplementation(() => {})
            const openWork = vi.spyOn(wrapper.vm as any, 'openExistingWorkDialog').mockImplementation(() => {})
            try {
                pointer(cell, 'pointerdown')
                pointer(cell, 'pointermove', { clientX: 148, clientY: 95 })
                pointer(cell, 'pointermove', { clientX: 90, clientY: 98 })
                pointer(cell, 'pointerup', { buttons: 0 })
                pointer(cell, 'pointerdown', { pointerType: 'touch' })
                pointer(cell, 'pointermove', { pointerType: 'touch', clientX: 80 })
                pointer(cell, 'pointerup', { pointerType: 'touch', buttons: 0 })

                for (const button of [dateButton, workButton]) {
                    pointer(button, 'pointerdown')
                    pointer(button, 'pointermove', { clientX: 80 })
                    pointer(button, 'pointerup', { buttons: 0 })
                    expect(mouseClick(button)).toBe(true)
                }
                expect(scroll.scrollLeft).toBe(0)
                expect(capturePointer).not.toHaveBeenCalled()
                expect(openDate).toHaveBeenCalledExactlyOnceWith(date)
                expect(openWork).toHaveBeenCalledTimes(1)
            } finally { wrapper.unmount() }
        })
    })

    it('keeps the deadline draft and retries against the current saved deadline without closing the work', async () => {
        const { wrapper, works, courses, date, first } = mountCompletionTable(false, true)
        const work = { ...first, finish_until_date: '2026-10-22', finish_until_time: '12:00' }
        courses.uses_entry_areas_for_grading_schema = true
        works.courseWorks = [work] as never
        vi.mocked(works.update).mockImplementationOnce(async (_payload, onConflict) => {
            onConflict({ date: '2026-10-23', time: '13:00' })
            return false
        }).mockResolvedValueOnce({ data: {
            ...work, finish_until_date: '2026-10-21', finish_until_time: '15:30',
        } })
        try {
            const vm = wrapper.vm as any
            vi.spyOn(vm, 'loadCourseTableData').mockResolvedValue(undefined)
            vm.openExistingWorkDialog(date, work)
            await flushPromises()
            const deadline = wrapper.getComponent({ name: 'WorkFinalDeadline' })
            expect(deadline.text()).toContain('22.10.2026 · 12:00 Uhr')
            await deadline.get('[aria-label="Endgültige Abgabefrist bearbeiten"]').trigger('click')
            await deadline.getComponent({ name: 'DeadlineDateInput' }).vm.$emit('update:modelValue', '2026-10-21')
            await deadline.getComponent({ name: 'WorkTimeInput' }).vm.$emit('update:modelValue', '15:30')
            await deadline.findAll('button').find(button => button.text() === 'Übernehmen')!.trigger('click')
            expect(deadline.text()).toContain('Zum Speichern vorgemerkt')
            expect(works.update).not.toHaveBeenCalled()
            const save = wrapper.findAll('button').find(button => button.text() === 'Speichern')!
            await save.trigger('click')
            await flushPromises()
            expect(works.update).toHaveBeenCalledWith(expect.objectContaining({
                id: work.id, finish_until_date: '2026-10-21', finish_until_time: '15:30',
                expected_final_deadline: { date: '2026-10-22', time: '12:00' },
            }), expect.any(Function))
            expect(vm.workDialog.open).toBe(true)
            expect(deadline.text()).toContain('21.10.2026 · 15:30 Uhr')
            expect(deadline.get('[role="alert"]').text()).toContain('23.10.2026 um 13:00 Uhr')
            await save.trigger('click')
            await flushPromises()
            expect(works.update).toHaveBeenNthCalledWith(2, expect.objectContaining({
                id: work.id, finish_until_date: '2026-10-21', finish_until_time: '15:30',
                expected_final_deadline: { date: '2026-10-23', time: '13:00' },
            }), expect.any(Function))
            expect(vm.workDialog.open).toBe(false)
        } finally { wrapper.unmount() }
    })

    it('keeps the live status check available for a paused work without the Postmark test button', async () => {
        const { wrapper, works, date, first } = mountCompletionTable(false, true)
        const work = { ...first, local_task_copy: true, automation_enabled: true, groups: [{ student_ids: [12] }],
            status: { student_distribution: { prepared_at: '2026-10-12T10:00:00Z', student_ids: [12] } } }
        const get = vi.fn().mockResolvedValue({ data: { connected: false } })
        const post = vi.fn().mockResolvedValue({ data: { connected: false, saved_work: work, workflow_checked_at: '2026-10-12T12:00:00Z' } })
        vi.stubGlobal('axios', { get, post })
        try {
            useAdminStore().config = { user: { id: 7, email: 'guenther.kron@cdgym.at' } } as never
            works.courseWorks = [work] as never
            ;(wrapper.vm as any).openExistingWorkDialog(date, work)
            await flushPromises()
            const form = wrapper.get('.course-table-date-work-form')
            const actions = form.get('[aria-label="Ablauf der Arbeit"]')
            const check = actions.findAll('header button, header v-btn').find(button => button.text() === 'Gesamtstatus prüfen')!
            expect(check.isVisible()).toBe(true)
            expect(check.attributes('disabled')).toBeUndefined()
            expect(actions.text()).toContain('Kontext kopieren')
            expect(form.findAll('button, v-btn').some(button => button.text() === 'Test')).toBe(false)
            await check.trigger('click')
            await flushPromises()
            expect(post).toHaveBeenCalledExactlyOnceWith(expect.stringContaining('/dropbox/refresh'),
                expect.objectContaining({ status_only: true, overall: true, refresh_collection: true, date: date.date }), expect.any(Object))
            expect(form.get('[data-testid="work-dialog-last-check"]').text()).not.toContain('Kein belegter Zeitpunkt')
        } finally { wrapper.unmount(); clearWorkDropboxStates(); vi.unstubAllGlobals() }
    })

    it('keeps the work dialog open during LF checks and allows closing afterwards', async () => {
        const { wrapper, date, first } = mountCompletionTable()
        const vm = wrapper.vm as any
        try {
            vm.openExistingWorkDialog(date, first)
            await flushPromises()
            const child = wrapper.get('[aria-label="Ablauf der Arbeit"]').findComponent(WorkExerciseExport)
            expect(child.exists()).toBe(true)
            child.vm.$emit('busy', true)
            await flushPromises()
            vm.closeWorkDialog()
            vm.cancelDateWorkForm(true)
            expect(vm.workDialog.open).toBe(true)
            expect(vm.workDialogForm.id).toBe(first.id)
            child.vm.$emit('busy', false)
            await flushPromises()
            vm.closeWorkDialog()
            expect(vm.workDialog.open).toBe(false)
        } finally { wrapper.unmount() }
    })

    it.each([
        { state: 'prepared', distribution: { prepared_at: '2026-10-31T10:00:00Z', published_at: null }, label: 'vorbereitet', automatic: true },
        { state: 'prepared manual work', distribution: { prepared_at: '2026-10-31T10:00:00Z' }, label: 'vorbereitet', automatic: false },
        { state: 'published', distribution: { prepared_at: '2026-10-31T10:00:00Z', published_at: '2026-10-31T11:00:00Z' }, label: 'freigegeben', automatic: true },
        { state: 'paused after publication', distribution: { published_at: '2026-10-31T11:00:00Z', withdrawn_at: '2026-10-31T12:00:00Z' }, label: 'pausiert', automatic: true },
        { state: 'not prepared', distribution: undefined, label: '', automatic: true },
        { state: 'empty preparation date', distribution: { prepared_at: null, published_at: null }, label: '', automatic: true },
    ])('shows the saved student-area status in the work tooltip: $state', async ({ distribution, label, automatic }) => {
        const { wrapper, works, first } = mountCompletionTable()
        try {
            works.courseWorks = [{ ...first, status: { automation_enabled: automatic, student_distribution: distribution,
                multiple_choice_tests: { all: { test_id: 4, paused_at: '2026-10-31T10:00:00Z' } } } }] as never
            await flushPromises()
            const card = wrapper.get('.course-table-work-summary')
            expect(card.text()).toContain(first.title)
            expect(card.text()).not.toContain('Schülerbereich')
            const portalDetails = workCardTooltip(card).split('\n').filter(line => line.startsWith('Schülerbereich:'))
            expect(portalDetails).toEqual(label ? [`Schülerbereich: ${label}`] : [])
        } finally { wrapper.unmount() }
    })

    it('updates the student-area status when a saved work is released, paused and released again', async () => {
        const { wrapper, works, first } = mountCompletionTable()
        try {
            works.courseWorks = [{ ...first, status: { student_distribution: { prepared_at: '2026-10-31T10:00:00Z', published_at: null } } }] as never
            await flushPromises()
            const tooltip = () => workCardTooltip(wrapper.get('.course-table-work-summary'))
            expect(tooltip()).toContain('Schülerbereich: vorbereitet')
            const distribution = (works.courseWorks[0] as any).status.student_distribution
            distribution.published_at = '2026-10-31T11:00:00Z'
            await flushPromises()
            expect(tooltip()).toContain('Schülerbereich: freigegeben')
            distribution.withdrawn_at = '2026-10-31T12:00:00Z'
            await flushPromises()
            expect(tooltip()).toContain('Schülerbereich: pausiert')
            distribution.withdrawn_at = null
            await flushPromises()
            expect(tooltip()).toContain('Schülerbereich: freigegeben')
        } finally { wrapper.unmount() }
    })

    it('shows the closed upload and opens manual grading when the portal deadline passes without files', async () => {
        vi.useFakeTimers({ toFake: ['Date'] })
        const deadline = '2026-11-26'
        const beforeDeadline = Date.parse(`${deadline}T11:29:59Z`)
        const afterDeadline = Date.parse(`${deadline}T11:30:01Z`)
        vi.setSystemTime(beforeDeadline)
        const { wrapper, works, courses, date, first } = mountCompletionTable(true, true)
        const published = {
            submission_method: { channel: 'portal' },
            student_distribution: { published_at: `${date.date}T09:00:00Z`, student_ids: [12] },
        }
        const portalWork = { ...first, finish_until_date: deadline, finish_until_time: '12:30',
            groups: [{ student_ids: [12] }], status: published }
        vi.stubGlobal('axios', { get: vi.fn().mockResolvedValue({ data: { connected: false } }) })
        try {
            courses.selected_course.students_info = [{ id: 901, user_id: 12, first_name: 'Ada', last_name: 'Test' }] as never
            works.courseWorks = [portalWork] as never
            await wrapper.setData({ deadlineNow: beforeDeadline })
            const card = () => wrapper.get('.course-table-work-summary')
            expect(workCardTooltip(card())).toContain('Schülerbereich: freigegeben')
            expect(card().get('[aria-label^="Nächste Aktion:"]').text()).toBe('Abgeben')

            await wrapper.setData({ deadlineNow: afterDeadline })
            expect(workCardTooltip(card())).toContain('Abgabe geschlossen')
            expect(card().get('[aria-label^="Nächste Aktion:"]').text()).toBe('Bewerten')

            vi.setSystemTime(afterDeadline)
            await card().trigger('click')
            await flushPromises()
            const workflow = wrapper.get('[aria-label="Ablauf der Arbeit"]')
            expect(workflow.get('[data-testid="work-detail-progress"]').text()).toBe('0 von 1 beurteilt')
            const grading = workflow.get<HTMLButtonElement>('[data-primary="true"] button')
            expect(grading.attributes('aria-label')).toBe('Bewertung verwalten')
            expect(grading.element.disabled).toBe(false)
            await startManualGrading(wrapper)
            expect((wrapper.vm as any).workDialogTab).toBe('students')
        } finally { wrapper.unmount(); vi.unstubAllGlobals(); vi.useRealTimers() }
    })

    it.each([true, false])('advances from the Dropbox target action to the copy and grading for this date: %s', async linked => {
        clearWorkDropboxStates()
        const { wrapper, works, courses, date, first } = mountCompletionTable(true, true)
        const get = vi.fn((_url, options) => options?.params?.include_exercise
            ? new Promise(() => {}) : Promise.resolve({ data: { connected: true, module_link: { folder: { id: 'id:module' } } } }))
        vi.stubGlobal('axios', { get })
        try {
            useAdminStore().config = { user: { id: 7 } } as never
            courses.selected_course.students_info = [{ id: 901, user_id: 12, first_name: 'Ada', last_name: 'Test' }] as never
            const ids = Array.from({ length: 17 }, (_, index) => index + 12)
            const work = { ...first, automation_enabled: true, groups: ids.map(id => ({ student_ids: [id] })),
                assessment_run: { state: 'completed', date: '2026-11-09' },
                portal_copy_progress: linked ? { [date.date]: { linked: true, folder_id: null, complete: false } } : [],
                status: { submission_method: { channel: 'portal' },
                    portal_submissions: ids.slice(0, 7).map(id => ({ id: 'original-'+id, student_id: id })),
                    student_distribution: { published_at: `${date.date}T08:00:00Z`, student_ids: ids, ended_at: `${date.date}T10:00:00Z` },
                },
            }
            works.courseWorks = [work] as never
            await flushPromises()
            const label = linked ? 'Dropbox-Prüfungsordner prüfen' : 'Dropbox-Prüfungsordner verknüpfen'
            const card = wrapper.get('.course-table-work-summary')
            expect(card.text()).toContain(linked ? 'Ordner prüfen' : 'Ordner verknüpfen')
            await card.trigger('click')
            await flushPromises()
            const phase = wrapper.get('[aria-label="Ablauf der Arbeit"] .work-phase--next-copy')
            expect(phase.get('.work-phase__title').text()).toBe('Abgeben')
            expect(phase.get('[data-primary="true"] button').text()).toBe(label)
            expect(phase.isVisible()).toBe(true)
            await phase.get('[data-primary="true"] button').trigger('click')
            expect(openModuleLink).toHaveBeenLastCalledWith(expect.objectContaining({ id: work.id }), null, false, false, date.date)
            const confirmed = { ...work, portal_copy_progress: { [date.date]: { linked: true, folder_id: 'id:exam', complete: false } } }
            wrapper.getComponent({ name: 'WorkDropboxLink' }).vm.$emit('portal-target-saved', confirmed)
            await flushPromises()
            expect(card.text()).toContain('Abgaben in Dropbox kopieren')
            expect(phase.get('[data-primary="true"] button').text()).toBe('Abgaben in Dropbox kopieren')
            works.courseWorks = [{ ...confirmed, portal_copy_progress: { [date.date]: { linked: true, folder_id: 'id:exam', complete: true } } }] as never
            await flushPromises()
            expect(card.get('[aria-label^="Nächste Aktion:"]').text()).toBe('Bewerten')
        } finally { wrapper.unmount(); clearWorkDropboxStates(); vi.unstubAllGlobals() }
    })

    it('opens a closed portal submission directly with the confirmed primary grading action', async () => {
        clearWorkDropboxStates()
        const { wrapper, works, courses, date, first } = mountCompletionTable(true, true)
        const connection = { connected: true, module_link: { folder: { id: 'id:module' } } }
        const proof = { ...connection, exercise: { status: 'found', assignment_status: 'ready',
            checked_at: '2026-10-12T11:00:00Z', folder: { id: 'id:exercise', name: 'Fiktive Prüfung' } } }
        const checks: Array<(result: unknown) => void> = []
        const get = vi.fn((_url, options) => options?.params?.include_exercise
            ? new Promise(resolve => { checks.push(resolve) }) : Promise.resolve({ data: connection }))
        vi.stubGlobal('axios', { get })
        const workflow = () => wrapper.get('[aria-label="Ablauf der Arbeit"]')
        const loading = () => workflow().findAll('[role="status"]').find(element => element.text() === 'Arbeitsstatus wird geladen …')
        const manual = () => gradingGear(workflow())
        const primary = () => workflow().get('[data-primary="true"] button')
        try {
            useAdminStore().config = { user: { id: 7 } } as never
            courses.selected_course.students_info = [{ id: 901, user_id: 12, first_name: 'Ada', last_name: 'Test' }] as never
            works.courseWorks = [{ ...first, groups: [{ student_ids: [12] }], status: {
                submission_method: { channel: 'portal' },
                student_distribution: { published_at: `${date.date}T08:00:00Z`, student_ids: [12], ended_at: `${date.date}T10:00:00Z` },
            } }] as never
            await flushPromises()
            await wrapper.get('.course-table-work-summary').trigger('click')

            expect(checks).toHaveLength(1)
            expect(loading()?.isVisible()).toBe(true)
            expect(manual().isVisible()).toBe(false)
            checks[0]({ data: proof })
            await flushPromises()
            expect(loading()).toBeUndefined()
            expect(primary().isVisible()).toBe(true)
            expect(primary().text()).toBe('Bewertungskontext kopieren')
            expect(workflow().get('.work-phase__details--results summary').text()).toBe('Sichtbarkeit der Bewertungen')
            expect(workflow().findAll('button').find(button => button.text() === 'Beurteilungen importieren')?.isVisible()).toBe(true)

            await startManualGrading(wrapper)
            await wrapper.findAll('button').find(button => button.text() === 'Abbrechen')!.trigger('click')
            await flushPromises()
            expect(checks).toHaveLength(2)
            expect(loading()).toBeUndefined()
            expect(primary().text()).toBe('Bewertungskontext kopieren')

            ;(wrapper.vm as any).closeWorkDialog()
            await flushPromises()
            await wrapper.get('.course-table-work-summary').trigger('click')
            expect(loading()).toBeUndefined()
            expect(primary().text()).toBe('Bewertungskontext kopieren')
            checks[1]({ data: proof })
            await flushPromises()
        } finally { wrapper.unmount(); clearWorkDropboxStates(); vi.unstubAllGlobals() }
    })

    it.each(['missing', 'unchecked', 'failed'])('ignores the previous appointment and exits loading when the current status is %s', async (outcome) => {
        clearWorkDropboxStates()
        const { wrapper, works, courses, date, first } = mountCompletionTable(false, true)
        const otherDate = { id: 2, date: '2026-10-13' }
        const connection = { connected: true, module_link: { folder: { id: 'id:module' } } }
        const checks = new Map<string, { resolve: (value: unknown) => void, reject: (error: Error) => void }>()
        vi.stubGlobal('axios', { get: vi.fn((_url, options) => options?.params?.include_exercise
            ? new Promise((resolve, reject) => { checks.set(options.params.date, { resolve, reject }) })
            : Promise.resolve({ data: connection })) })
        const workflow = () => wrapper.get('[aria-label="Ablauf der Arbeit"]')
        const loading = () => workflow().findAll('[role="status"]').find(element => element.text() === 'Arbeitsstatus wird geladen …')
        try {
            useAdminStore().config = { user: { id: 7 } } as never
            courses.selected_course.course_dates = [date, otherDate] as never
            courses.selected_course.students_info = [
                { id: 901, user_id: 12, first_name: 'Ada', last_name: 'Test' },
                { id: 902, user_id: 13, first_name: 'Bea', last_name: 'Test' },
            ] as never
            const work = { ...first, date_for_all_groups: null, is_group_work: true,
                groups: [{ date: date.date, student_ids: [12] }, { date: otherDate.date, student_ids: [13] }],
                status: { submission_method: { channel: 'portal' },
                    student_distribution: { published_at: `${date.date}T08:00:00Z`, student_ids: [12, 13],
                        ended_at: `${date.date}T10:00:00Z` } } }
            works.courseWorks = [work] as never
            await flushPromises()
            const cards = wrapper.findAll('.course-table-work-summary')
            expect(cards).toHaveLength(2)
            await cards[0].trigger('click')
            expect(loading()?.isVisible()).toBe(true)
            ;(wrapper.vm as any).closeWorkDialog()
            await flushPromises()
            await cards[1].trigger('click')
            expect(loading()?.isVisible()).toBe(true)

            checks.get(date.date)!.resolve({ data: { ...connection, exercise: { status: 'found', assignment_status: 'ready',
                checked_at: '2026-10-12T11:00:00Z', folder: { id: 'id:exercise', name: 'Erster Termin' } } } })
            await flushPromises()
            expect(loading()?.isVisible()).toBe(true)

            const current = checks.get(otherDate.date)!
            if (outcome === 'failed') current.reject(new Error('Offline'))
            else current.resolve({ data: outcome === 'missing' ? { connected: false, exercise: { status: 'missing' } }
                : { ...connection, exercise: { status: 'unknown', checked_at: null } } })
            await flushPromises()
            expect(loading()).toBeUndefined()
            expect(gradingGear(workflow()).isVisible()).toBe(true)
            expect(workflow().text()).not.toContain('Erster Termin')
            expect((wrapper.vm as any).workDialogAssessment).toMatchObject({
                date: otherDate.date, status: outcome === 'failed' ? 'unknown' : outcome,
            })
        } finally { wrapper.unmount(); clearWorkDropboxStates(); vi.unstubAllGlobals() }
    })

    function mountManualGradingWork(isGroupWork = false) {
        const table = mountCompletionTable(false, true)
        const { courses, date, first, works, second } = table
        courses.uses_entry_areas_for_grading_schema = true
        courses.selected_course.students_info = [{ id: 901, user_id: 12, first_name: 'Ada', last_name: 'Test' }] as never
        const definition = courses.selected_course.teaching_entry_area!.entry_definitions[0]
        definition.has_properties = true
        const work = { ...first, automation_enabled: false, is_group_work: isGroupWork, finish_until_date: date.date,
            groups: [{ date: date.date, student_ids: [12], use_individual_grades: true,
                grades: [{ student_id: 12, grade: '' }] }],
        }
        works.courseWorks = [work, second] as never
        return { ...table, work }
    }

    it.each([false, true])('shows the grade visibility action beside manual grading in the date dialog (visible: %s)', async visible => {
        const { wrapper, works, work } = mountManualGradingWork()
        works.courseWorks = [{ ...work, status: { ...work.status, grade_visibility: { visible } } }] as never
        try {
            await flushPromises()
            await wrapper.get('.course-table-work-summary').trigger('click')
            await flushPromises()
            const visibility = wrapper.get('.grade-visibility')
            expect(visibility.element.closest('details')).toBeNull()
            expect(visibility.get('button').text()).toBe(visible ? 'Freigabe zurückziehen' : 'Bewertungen freigeben')
            expect(visibility.element.parentElement?.parentElement?.textContent).toContain('Beurteilungen erfassen')
        } finally { wrapper.unmount() }
    })

    it.each(['students', 'groups'])('returns from %s grading without saving and keeps other work edits', async (gradingTab) => {
        const { wrapper, works, date, work } = mountManualGradingWork(gradingTab === 'groups')
        const editGrades = () => wrapper.findAll('button').find(button => button.text() === 'Beurteilungen erfassen')!
        const gradeInput = () => wrapper.get<HTMLInputElement>('input[inputmode="decimal"]')
        try {
            await flushPromises()
            await wrapper.get(`.course-table-work-summary[aria-label="${work.title}: Arbeit öffnen"]`).trigger('click')
            const vm = wrapper.vm as any
            vm.applyWorkDialogFinalDeadline({ date: date.date, time: '15:30' })
            expect(wrapper.find('[aria-label="Ablauf der Arbeit"]').exists()).toBe(false)
            expect(wrapper.text()).not.toContain('Gesamtstatus prüfen')
            expect(wrapper.get('.grade-visibility').element.closest('details')).toBeNull()
            expect(wrapper.findAll('summary').some(summary => summary.text() === 'Kursmitteilung')).toBe(true)
            await editGrades().trigger('click')

            expect(wrapper.get(`[data-testid="course-table-work-${gradingTab}-panel"]`).isVisible()).toBe(true)
            if (gradingTab === 'groups') await wrapper.get('[data-testid="course-table-work-group-card-0"]').trigger('click')
            await gradeInput().setValue('4.5')
            expect(gradeInput().element.value).toBe('4.5')
            if (gradingTab === 'groups') {
                await wrapper.findAll('button').find(button => button.text() === 'Schließen')!.trigger('click')
            }
            await wrapper.findAll('button').find(button => button.text() === 'Abbrechen')!.trigger('click')

            expect(editGrades().isVisible()).toBe(true)
            expect(vm.workDialog.courseDate.id).toBe(date.id)
            expect(vm.savedWorkDialogWork.id).toBe(work.id)
            expect(vm.workDialogForm.finish_until_time).toBe('15:30')
            expect(works.update).not.toHaveBeenCalled()
            await editGrades().trigger('click')
            if (gradingTab === 'groups') await wrapper.get('[data-testid="course-table-work-group-card-0"]').trigger('click')
            expect(gradeInput().element.value).toBe('')
        } finally { wrapper.unmount() }
    })

    it('keeps a failed grading draft and returns to the same work after saving it on retry', async () => {
        const { wrapper, works, date, work, second } = mountManualGradingWork()
        const savedGroup = { ...work.groups[0], grades: [{ student_id: 12, grade: '4.5' }] }
        const savedWork = { ...work, groups: [savedGroup] }
        vi.mocked(works.update).mockResolvedValueOnce(false).mockResolvedValueOnce({ data: savedWork })
        const editGrades = () => wrapper.findAll('button').find(button => button.text() === 'Beurteilungen erfassen')!
        const gradeInput = () => wrapper.get<HTMLInputElement>('input[inputmode="decimal"]')
        const save = () => wrapper.findAll('button').find(button => button.text() === 'Speichern')!
        try {
            await flushPromises()
            await wrapper.get(`.course-table-work-summary[aria-label="${work.title}: Arbeit öffnen"]`).trigger('click')
            const vm = wrapper.vm as any
            vi.mocked(vm.entryStore.indexTableData).mockResolvedValueOnce({ data: [], course_works: [savedWork, second] })
            await startManualGrading(wrapper)
            await gradeInput().setValue('4.5')
            await save().trigger('click')
            await flushPromises()

            expect(gradeInput().isVisible()).toBe(true)
            expect(gradeInput().element.value).toBe('4.5')
            expect(works.courseWorks.find(item => item.id === work.id)).toEqual(work)

            await save().trigger('click')
            await flushPromises()

            expect(works.update).toHaveBeenCalledTimes(2)
            expect(works.update).toHaveBeenLastCalledWith(expect.objectContaining({
                id: work.id, teaching_course_id: work.teaching_course_id, groups: [expect.objectContaining(savedGroup)],
            }))
            expect(editGrades().isVisible()).toBe(true)
            expect(wrapper.find('[aria-label="Ablauf der Arbeit"]').exists()).toBe(false)
            expect(vm.workDialog.courseDate.id).toBe(date.id)
            expect(vm.savedWorkDialogWork.id).toBe(work.id)
            expect(works.courseWorks.find(item => item.id === second.id)).toEqual(second)
            await startManualGrading(wrapper)
            expect(gradeInput().element.value).toBe('4.5')
        } finally { wrapper.unmount() }
    })

    it('controls a linked network test and opens separate submission and practical reviews from the matching work phases', async () => {
        const { wrapper, works, work, second } = mountManualGradingWork()
        const test = { id: 81, title: 'Netzwerkprüfung', status: 'waiting', start_mode: 'manual', duration_minutes: 25,
            points: { build: 30, device: 5, additional: 0 } }
        const current = { ...work, automation_enabled: true, network_test: test }
        const running = {
            ...test, status: 'running', work_id: work.id, course_id: work.teaching_course_id,
            starts_at: new Date(Date.now() - 1_000).toISOString(), ends_at: new Date(Date.now() + 25 * 60_000).toISOString(),
            server_time: new Date().toISOString(), clock_version: 0,
        }
        const paused = { ...running, status: 'paused', ends_at: null, remaining_seconds: 1200, clock_version: 1 }
        const resumed = { ...running, clock_version: 2 }
        const ended = { ...resumed, status: 'ended', stopped_at: running.server_time, ends_at: running.server_time, clock_version: 3 }
        const post = vi.spyOn(axios, 'post')
            .mockResolvedValueOnce({ data: running }).mockResolvedValueOnce({ data: paused })
            .mockResolvedValueOnce({ data: resumed }).mockResolvedValueOnce({ data: ended })
        const get = vi.spyOn(axios, 'get').mockImplementation(async url => {
            if (url.endsWith('/participants')) return { data: [
                { id: 12, student_name: 'Auer Ada', status: 'submitted', attempt_id: 44 },
                { id: 13, student_name: 'Muster Cem', status: 'missing', attempt_id: null },
            ] }
            if (url.endsWith('/text-prompt')) return { data: {
                exercise_id: 'network-test:81:65:18', exercise: { title: 'Netzwerkprüfung' },
                maximum_minor: 3500, rubric: [{ criterion: 'Praxis', maximum_minor: 3000 }, { criterion: 'Fragen zu Geräten', maximum_minor: 500 }],
                people: [
                    { person: 'Person 1', participant_id: 'person-a', source_key: 'a'.repeat(64), practical: null },
                    { person: 'Person 2', participant_id: 'person-b', source_key: 'b'.repeat(64), practical: null },
                ],
            } }
            if (url.endsWith('/practical')) return { data: { room_plan: 1, room_plan_state: null } }
            return { data: url.endsWith('/attempts') ? [] : { connected: false } }
        })
        const previousAxios = window.axios
        window.axios = axios
        works.courseWorks = [current, second] as never
        const openWork = () => wrapper.get(`.course-table-work-summary[aria-label="${work.title}: Arbeit öffnen"]`).trigger('click')
        const workflow = () => wrapper.get('[aria-label="Ablauf der Arbeit"]')
        const stage = (index: number) => workflow().findAll('article')[index]
        const button = (label: string, region = workflow()) => region.findAll('button').find(item => item.text() === label)
        try {
            await flushPromises()
            const card = wrapper.get(`.course-table-work-summary[aria-label="${work.title}: Arbeit öffnen"]`)
            const modeIcon = card.get('.course-table-work-summary-meta v-icon')
            expect(modeIcon.attributes('icon')).toBe('mdi-monitor')
            expect(modeIcon.attributes('aria-label')).toBe('Online-Test aus Unterricht Tools')
            expect(workCardTooltip(card)).toContain('Online-Test aus Unterricht Tools')
            await openWork()
            expect(workflow().findAll('.work-phase__title').map(heading => heading.text()))
                .toEqual(['Vorbereiten', 'Bereitstellen', 'Abgeben', 'Bewerten'])
            expect(stage(0).text()).toContain('35 Punkte').not.toContain('Lernmodul').not.toContain('Netzwerktests öffnen')
            expect(workflow().text()).not.toContain('Leistungsfeststellung erstellen').not.toContain('Gesamtstatus prüfen')
            expect(stage(1).get('.work-phase__status').text()).toBe('Schülerbereich · 25 Minuten · Manueller Start')
            expect(stage(1).text()).toContain('Wartet auf manuellen Start')
            expect(stage(1).find('[icon="mdi-check-bold"]').exists()).toBe(false)
            await button('Test starten', stage(1))!.trigger('click')
            expect(post).not.toHaveBeenCalled()
            await button('Jetzt starten')!.trigger('click')
            await flushPromises()
            const testUrl = '/api/admin/teaching-tools/tests/networks/exams/81'
            expect(post).toHaveBeenCalledExactlyOnceWith(testUrl + '/start')
            expect(works.courseWorks[0].network_test.status).toBe('running')
            ;(wrapper.vm as any).cancelDateWorkForm(true)
            await openWork()
            expect(button('Test starten')).toBeUndefined()
            expect(stage(1).text()).toContain('Läuft')
            await button('Test pausieren', stage(1))!.trigger('click')
            await flushPromises()
            expect(post).toHaveBeenLastCalledWith(testUrl + '/pause', { clock_version: 0 })
            expect(stage(1).text()).toContain('Restzeit 20:00')
            await button('Test fortsetzen', stage(1))!.trigger('click')
            await flushPromises()
            expect(post).toHaveBeenLastCalledWith(testUrl + '/resume', { clock_version: 1 })
            await button('Test beenden', stage(1))!.trigger('click')
            expect(post).toHaveBeenCalledTimes(3)
            await button('Endgültig beenden')!.trigger('click')
            await flushPromises()
            expect(post).toHaveBeenLastCalledWith(testUrl + '/stop')
            expect(stage(1).text()).not.toContain('Beendet')
            expect(stage(1).text().match(/Manueller Start/g)).toHaveLength(1)
            expect(stage(1).find('[icon="mdi-check-bold"]').exists()).toBe(true)
            const submissionsGear = stage(2).get('button[aria-label="Abgaben anzeigen"]')
            expect(submissionsGear.text()).not.toContain('Abgaben anzeigen')
            await submissionsGear.trigger('click')
            await flushPromises()
            expect(get).toHaveBeenCalledWith(testUrl + '/participants')
            expect(workflow().text()).toContain('Abgaben zu „Netzwerkprüfung“').toContain('Auer Ada')
            await workflow().get('.network-submissions__roster li:nth-child(2) button').trigger('click')
            await flushPromises()
            expect(workflow().text()).toContain('Für diese Person liegt keine Abgabe vor.')
            await button('Zurück zur Liste')!.trigger('click')
            expect(workflow().text()).toContain('Auer Ada').toContain('Muster Cem')
            await button('Schließen')!.trigger('click')
            expect(stage(2).find('.work-phase__icon--closed').exists()).toBe(true)
            expect(stage(2).find('[aria-label="Portalabgabe wieder öffnen"]').exists()).toBe(true)
            expect(stage(1).find('[aria-label="Portalabgabe wieder öffnen"]').exists()).toBe(false)
            expect(stage(3).get('h4').text()).toContain('Nächster Schritt')
            expect(stage(3).classes()).toContain('work-phase--next-assessment')
            expect(stage(3).text()).toContain('Bewertungskontext kopieren')
                .not.toContain('Netzwerk bauen').not.toContain('Textaufgaben').not.toContain('Beurteilungen erfassen')
            expect(button('Beurteilungen importieren', stage(3))?.attributes('disabled')).toBeUndefined()
            get.mockClear()
            await stage(3).get('button[aria-label="Praxis auswerten"]').trigger('click')
            await flushPromises()
            expect(get).toHaveBeenCalledWith(testUrl + '/participants')
            expect(workflow().text()).toContain('Praktische Auswertung zu „Netzwerkprüfung“')
                .toContain('Punkte je Schüler:in').toContain('Maximal 30 Punkte')
            const scoringRows = workflow().findAll('.network-practical-roster li')
            expect(scoringRows).toHaveLength(2)
            expect(scoringRows[0].text()).toContain('Auer Ada').toContain('Punkte offen')
                .toContain('Fragenpunkte').toContain('max. 5 Punkte').toContain('Noch nicht ausgewertet')
            expect(scoringRows[1].text()).toContain('Muster Cem').toContain('max. 5 Punkte').toContain('Noch nicht ausgewertet')
            await button('Schließen')!.trigger('click')
            const savedClipboard = Object.getOwnPropertyDescriptor(navigator, 'clipboard')
            const writeText = vi.fn().mockResolvedValue(undefined)
            const savedCrypto = Object.getOwnPropertyDescriptor(globalThis, 'crypto')
            Object.defineProperty(globalThis, 'crypto', { configurable: true, value: webcrypto })
            Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText } })
            try {
                await button('Bewertungskontext kopieren', stage(3))!.trigger('click')
                await vi.waitFor(() => expect(writeText).toHaveBeenCalledTimes(1))
                await flushPromises()
                expect(get).toHaveBeenLastCalledWith(testUrl + '/text-prompt', expect.objectContaining({ params: { assessment: 1 }, signal: expect.any(AbortSignal) }))
                expect(writeText.mock.calls[0][0]).toContain('Schooltool-Bewertungen.json').toContain('Person 1').toContain('Person 2')
                    .not.toContain('Auer Ada').not.toContain('Muster Cem').not.toContain('source_key')
                expect(stage(3).text()).toContain('Bewertungskontext kopiert.')
                expect(workflow().find('textarea[aria-label="KI-Prompt zum Kopieren"]').exists()).toBe(false)
                expect(workflow().text()).not.toContain('KI-Prompt für Textaufgaben zu „Netzwerkprüfung“')
            } finally {
                if (savedClipboard) Object.defineProperty(navigator, 'clipboard', savedClipboard)
                else Reflect.deleteProperty(navigator, 'clipboard')
                if (savedCrypto) Object.defineProperty(globalThis, 'crypto', savedCrypto)
                else Reflect.deleteProperty(globalThis, 'crypto')
            }
        } finally {
            window.axios = previousAxios
            post.mockRestore()
            get.mockRestore()
            wrapper.unmount()
        }
    })

    it('shows result actions directly from the first saved assessment through complete grading', async () => {
        const { wrapper, works, courses, date, first } = mountCompletionTable(true, true)
        const roster = [12, 13].map(id => ({ id: id + 900, user_id: id, first_name: 'Test', last_name: String(id) }))
        const work = { ...first, groups: [{ student_ids: [12, 13, 14] }], status: {
            submission_method: { channel: 'portal' },
            grade_visibility: { visible: false },
            student_distribution: { published_at: `${date.date}T08:00:00Z`, ended_at: `${date.date}T10:00:00Z`, student_ids: [12, 13, 14] },
        } }
        const result = (studentId: number) => {
            const participant = `user:${studentId}`
            const checksum = 'a'.repeat(64)
            return { student_id: studentId, exercise_id: 'test-exercise', participant_id: participant, record_checksum: checksum,
                record: { participant_id: participant, record_checksum: checksum, submission_state: 'received',
                    evaluation_state: 'complete', evaluation_completed_at: `${date.date}T11:00:00Z` } }
        }
        const imported = (studentIds: number[]) => ({ ...work,
            groups: [{ ...work.groups[0], points: studentIds.map(student_id => ({ student_id, points: student_id === 12 ? 4.5 : 0 })) }],
            status: { ...work.status, assessment_json_imports: studentIds.map(result),
                assessment_json_packages: [{ exercise_id: 'test-exercise', package_checksum: 'b'.repeat(64), imported_at: `${date.date}T12:00:00Z` }] },
        })
        const card = () => wrapper.get('[aria-label="Bewertung"]').element.closest('.work-phase')!
        const copy = () => [...card().querySelectorAll('button')].find(button => button.textContent?.trim() === 'Bewertungskontext kopieren')!
        const progress = () => wrapper.get('[data-testid="work-detail-progress"]').text()
        const resultActions = () => card().querySelector('.work-phase__details--results')!
        const summary = () => wrapper.get('.course-table-work-summary')
        const folder = { id: 'id:exercise', name: 'Fiktive Prüfung' }
        vi.stubGlobal('axios', { get: vi.fn().mockResolvedValue({ data: { connected: true, module_link: { folder: { id: 'id:module' } },
            exercise: { status: 'found', folder, assignment_status: 'ready', preparation: { status: 'ready' } },
        } }) })
        try {
            useAdminStore().config = { user: { id: 7 } } as never
            courses.selected_course.students_info = roster as never
            works.courseWorks = [work] as never
            await flushPromises()
            await wrapper.get('.course-table-work-summary').trigger('click')
            await flushPromises()
            expect(progress()).toBe('0 von 2 beurteilt')
            expect(copy().closest('[data-primary="true"]')).toBeTruthy()
            expect(resultActions().tagName).toBe('DETAILS')
            expect(resultActions().hasAttribute('open')).toBe(false)
            expect(summary().get('[aria-label="Nächste Aktion: Bewerten"]').exists()).toBe(true)

            const importer = wrapper.getComponent({ name: 'WorkEvaluationImport' })
            importer.vm.$emit('imported', imported([12]))
            await flushPromises()
            expect(progress()).toBe('1 von 2 beurteilt')
            expect(card().textContent).toContain('Nächster Schritt')
            expect(card().textContent).not.toContain('Erledigt')
            expect(copy().closest('[data-primary="true"]')).toBeTruthy()
            expect(summary().find('[aria-label="Status: Bewertet"]').exists()).toBe(false)
            expect(resultActions().tagName).toBe('SECTION')
            expect(resultActions().querySelector('summary')).toBeNull()
            expect(resultActions().querySelector('h5')).toBeNull()
            expect(resultActions().getAttribute('aria-label')).toBe('Sichtbarkeit der Bewertungen')
            expect(card().querySelector('[aria-label="Verständigung"]')).toBeNull()

            const incomplete = imported([12])
            const openResult = result(13)
            incomplete.status.assessment_json_imports.push({ ...openResult,
                record: { ...openResult.record, evaluation_state: 'open' } })
            importer.vm.$emit('imported', incomplete)
            await flushPromises()
            expect(progress()).toBe('1 von 2 beurteilt')
            expect(card().textContent).not.toContain('Erledigt')
            expect(summary().find('[aria-label="Status: Bewertet"]').exists()).toBe(false)

            const complete = imported([12, 13])
            const courseRefresh = Promise.withResolvers()
            vi.mocked(courses.loadCourseDetails).mockReturnValueOnce(courseRefresh.promise as never)
            importer.vm.$emit('imported', complete)
            await wrapper.vm.$nextTick()
            expect(wrapper.find('[data-testid="work-detail-progress"]').exists()).toBe(false)
            expect(card().classList.contains('work-phase--complete')).toBe(true)
            expect(card().textContent).not.toContain('Erledigt')
            expect(card().textContent).not.toContain('2 von 2 beurteilt')
            expect(card().textContent).not.toContain('Nächster Schritt')
            const viewedAssessment = gradingGear(wrapper.get('[aria-label="Ablauf der Arbeit"]'))
            expect(viewedAssessment.attributes('aria-label')).toBe('Bewertung ansehen')
            const heading = viewedAssessment.element.closest('.work-phase__heading-row')
            expect(heading?.querySelector('.work-phase__title')?.nextElementSibling?.textContent?.trim()).toBe('12.10.2026 um 13:00 Uhr')
            expect(copy().disabled).toBe(false)
            expect(copy().closest('[data-primary="true"]')).toBeNull()
            expect(resultActions().tagName).toBe('SECTION')
            expect(resultActions().querySelector('summary')).toBeNull()
            expect(summary().get('[aria-label="Nächste Aktion: Ergebnisse übernehmen"]').text()).toBe('Ergebnisse übernehmen')
            expect(summary().find('[aria-label="Status: Bewertet"]').exists()).toBe(false)
            expect(summary().find('[aria-label="Nächste Aktion: Bewerten"]').exists()).toBe(false)

            courseRefresh.resolve(courses.selected_course)
            await flushPromises()
            ;(wrapper.vm as any).closeWorkDialog()
            await wrapper.get('.course-table-work-summary').trigger('click')
            await flushPromises()
            expect(card().classList.contains('work-phase--complete')).toBe(true)
            expect(copy().closest('[data-primary="true"]')).toBeNull()
            expect(summary().get('[aria-label="Nächste Aktion: Ergebnisse übernehmen"]').text()).toBe('Ergebnisse übernehmen')
            const releaseDue = { ...complete, status: { ...complete.status,
                publication_completed: true, grade_visibility: { visible: false } } }
            works.courseWorks = [releaseDue] as never
            await flushPromises()
            expect(summary().get('[aria-label="Nächste Aktion: Ergebnisse freigeben"]').text()).toBe('Ergebnisse freigeben')
            expect(summary().find('[aria-label="Status: Bewertet"]').exists()).toBe(false)
            expect(card().textContent).not.toContain('Übernahme ansehen')

            works.courseWorks = [{ ...releaseDue, status: { ...releaseDue.status, grade_visibility: { visible: true } } }] as never
            await flushPromises()
            expect(summary().find('[aria-label="Nächste Aktion: Ergebnisse freigeben"]').exists()).toBe(false)
            expect(summary().get('[aria-label="Nächste Aktion: Schüler:innen informieren"]').text()).toBe('Schüler:innen informieren')
            expect(summary().find('[aria-label="Status: Bewertet"]').exists()).toBe(false)
        } finally {
            wrapper.unmount()
            clearWorkDropboxStates()
            vi.unstubAllGlobals()
        }
    })

    it('shows an ended portal release and a later personal reopening on the same card', async () => {
        const { wrapper, works, date, first } = mountCompletionTable()
        const endedAt = '2026-10-12T10:00:00Z'
        const ended = { ...first, groups: [{ student_ids: [12] }], status: {
            submission_method: { channel: 'portal' },
            student_distribution: { published_at: '2026-10-12T08:00:00Z', student_ids: [12], ended_at: endedAt },
        } }
        try {
            works.courseWorks = [ended] as never
            await wrapper.setData({ deadlineNow: Date.parse('2026-10-12T10:30:00Z') })
            const card = () => wrapper.get('.course-table-work-summary')
            expect(workCardTooltip(card())).toContain('Abgabe geschlossen')
            expect(card().get('[aria-label^="Nächste Aktion:"]').text()).toBe('Bewerten')

            works.courseWorks = [{ ...ended, status: { ...ended.status, portal_submission_reopenings: [
                { student_id: 12, date: date.date, release_ended_at: endedAt, ends_at: '2026-10-12T11:00:00+00:00' },
            ] } }] as never
            await flushPromises()
            expect(workCardTooltip(card())).toContain('Schülerbereich: Upload wieder geöffnet')
            expect(card().get('[aria-label^="Nächste Aktion:"]').text()).toBe('Abgeben')
        } finally { wrapper.unmount() }
    })

    it('unlocks the provision choice when the folder is found and only enables portal management with a verified assignment', async () => {
        clearWorkDropboxStates()
        const { wrapper, works, first } = mountCompletionTable(false, true)
        try {
            useAdminStore().config = { user: { id: 7 } } as never
            workDropboxStates.set('7:18:65', { connected: true, module_link: null, folder: null })
            works.courseWorks = [{ ...first, status: { automation_enabled: true } }] as never
            await flushPromises()
            await wrapper.get('.course-table-work-summary-title').trigger('click')

            const statuses = wrapper.get('[aria-label="Ablauf der Arbeit"]')
            const provisionChoice = () => statuses.findComponent({ name: 'WorkProvisionMethod' })
            const portalAvailable = () => provisionChoice().props('portalAvailable')
            expect(statuses.getComponent({ name: 'WorkExerciseStatus' }).props('disabled')).toBe(true)
            expect(provisionChoice().exists()).toBe(false)

            workDropboxStates.set('7:18:65', { connected: true, module_link: { folder: { id: 'id:module' } } })
            await flushPromises()
            expect(statuses.getComponent({ name: 'WorkExerciseStatus' }).props('disabled')).toBe(false)
            expect(provisionChoice().exists()).toBe(false)

            ;(wrapper.vm as any).workDialogExerciseStatus = { status: 'found', userId: 7, workId: 65, courseId: 18,
                date: '2026-10-12', assignmentStatus: 'missing', folder: { id: 'id:exercise', name: 'Leistungsfeststellung' } }
            await flushPromises()
            expect(portalAvailable()).toBe(false)
            expect(statuses.getComponent({ name: 'WorkDeliveryStatus' }).props('exerciseReady')).toBe(false)
            ;(wrapper.vm as any).workDialogExerciseStatus.assignmentStatus = 'ready'
            await flushPromises()
            expect(portalAvailable()).toBe(true)
            expect(statuses.getComponent({ name: 'WorkDeliveryStatus' }).props('exerciseReady')).toBe(true)
            ;(wrapper.vm as any).workDialogExerciseStatus.assignmentStatus = 'unknown'
            ;(wrapper.vm as any).workDialogExerciseStatus.preparation = { status: 'ready' }
            await flushPromises()
            expect(portalAvailable()).toBe(true)
            expect(statuses.getComponent({ name: 'WorkDeliveryStatus' }).props('exerciseReady')).toBe(true)
            ;(wrapper.vm as any).workDialogExerciseStatus.status = 'unknown'
            await flushPromises()
            expect(provisionChoice().exists()).toBe(false)
            expect(statuses.getComponent({ name: 'WorkDeliveryStatus' }).props('exerciseReady')).toBe(false)
        } finally { wrapper.unmount(); clearWorkDropboxStates() }
    })

    it('opens the saved LF from the preparation header and the connection separately without rechecking Dropbox', async () => {
        clearWorkDropboxStates()
        const preparation = { status: 'ready', components: { aufgabenblatt: { points: 35 },
            multiple_choice: { included: false, points: null } }, total_points: 35 }
        const get = vi.fn().mockResolvedValue({ data: { connected: true, link_version: 'a'.repeat(64),
            module_link: { folder: { id: 'id:module', name: 'Fiktives Modul', path: '/Fiktiv/Modul' } },
            exercise: { status: 'found', folder: { id: 'id:exercise', name: 'Prüfung' }, preparation } } })
        const post = vi.fn()
        vi.stubGlobal('axios', { get, post })
        const { wrapper, works, first } = mountCompletionTable(false, true)
        try {
            useAdminStore().config = { user: { id: 7 } } as never
            works.courseWorks = [{ ...first, status: {} }] as never
            await flushPromises()
            await wrapper.get('.course-table-work-summary-title').trigger('click')
            await flushPromises()
            const form = wrapper.get('.course-table-date-work-form')
            expect(form.find('[aria-label="Leistungsfeststellungsordner öffnen"]').exists()).toBe(false)
            expect(form.text()).not.toContain('Erstellungsauftrag anzeigen')
            const manageSelector = 'button[aria-label="Leistungsfeststellung verwalten"]'
            expect(form.findAll(manageSelector)).toHaveLength(1)
            const manage = form.get('.work-phase__heading-row').get(manageSelector)
            const openConnection = form.get('button[aria-label="Verbindung verwalten"]')
            await openConnection.trigger('click')
            const connection = form.get('.folder-browser-card')
            expect(connection.text()).toContain('Lernmodulordner · Erste Arbeit')
            expect(connection.get('[aria-label="Dropbox-Ordnerpfad"]').text()).toBe('/Fiktiv/Modul')
            await connection.findAll('button').find(button => button.text() === 'Schließen')!.trigger('click')
            await manage.trigger('click')
            await flushPromises()
            expect(form.text()).toContain('Leistungsfeststellung vorbereitet · Erste Arbeit')
            expect(post).not.toHaveBeenCalled()
        } finally { wrapper.unmount(); clearWorkDropboxStates(); vi.unstubAllGlobals() }
    })

    it('updates the LF facts and enables the next step as soon as creation is confirmed', async () => {
        clearWorkDropboxStates()
        const missing = { connected: true, module_link: { folder: { id: 'id:module' } }, exercise: { status: 'missing' } }
        const post = vi.fn().mockResolvedValue({ data: missing })
        vi.stubGlobal('axios', { get: vi.fn().mockResolvedValue({ data: missing }), post })
        const { wrapper, works, courses, first, date } = mountCompletionTable()
        try {
            useAdminStore().config = { user: { id: 7 } } as never
            courses.selected_course.teaching_entry_area.entry_definitions[0].maximum_points = 35
            const work = { ...first, status: { multiple_choice_tests: { [date.date]: { work_id: first.id, test_id: 4 } } },
                multiple_choice_test_titles: { 4: 'MC Word' },
                multiple_choice_test_details: { 4: { title: 'MC Word', points: 5, question_count: 10, duration_seconds: 480 } } }
            works.courseWorks = [work] as never
            await flushPromises()
            expect(wrapper.get('[aria-label="Nächste Aktion: LF erstellen"]').exists()).toBe(true)
            await wrapper.get('.course-table-work-summary-title').trigger('click')
            await flushPromises()

            const form = wrapper.get('.course-table-date-work-form')
            const facts = form.get('section[aria-label="Prüfungsdetails"]')
            expect(facts.element.closest('details, .work-phase__body')).toBeNull()
            const delivery = form.getComponent({ name: 'WorkDeliveryStatus' })
            expect(form.get('[aria-label="Ablauf der Arbeit"]').text()).toContain('Noch nicht erstellt')
            expect(delivery.props('exerciseReady')).toBe(false)

            let finishCheck: (value: unknown) => void = () => {}
            post.mockImplementationOnce(() => new Promise(resolve => { finishCheck = resolve }))
            const key = '7:18:65'
            const olderCheck = loadWorkExercise(key, work, date.date, true, null, false, null, null, true)
            const folder = { id: 'id:exercise', name: 'Prüfung', path: '/Materialien/Lernmodul/Leistungsfeststellungen/Prüfung' }
            const preparation = { status: 'ready', components: { aufgabenblatt: { included: true, points: 35 },
                multiple_choice: { included: false, points: null } }, total_points: 35 }
            confirmCreatedWorkExercise(key, work, date.date, workDropboxBinding(missing), folder, preparation)
            await flushPromises()
            expect(form.get('.work-phase__folder-name').text()).toBe(folder.name)
            const fact = (label: string) => facts.findAll('dl > div').find(item => item.find('dt').text() === label)!
            expect(fact('Aufgabenblatt').text()).toContain('35 Punkte')
            expect(fact('Multiple-Choice-Test').findAll('dd').map(detail => detail.text())).toEqual(['5 Punkte', '10 Fr./8 min.'])
            expect(facts.text()).not.toContain('MC Word')
            expect(fact('Gesamtpunkte').text()).toContain('40 Punkte')
            expect(fact('Schooltool').text()).toContain('35 Punkte')
            expect(facts.element.lastElementChild?.textContent?.trim()).toBe(`Prüfungsordner${folder.path}`)
            expect(wrapper.get('[aria-label="Nächste Aktion: Bereitstellungsweg"]').classes()).toContain('text-orange-darken-2')
            expect(delivery.props('disabled')).toBe(false)
            expect(delivery.props('exerciseReady')).toBe(true)

            finishCheck({ data: missing })
            await olderCheck
            await flushPromises()
            expect(wrapper.find('[aria-label="Nächste Aktion: LF erstellen"]').exists()).toBe(false)
            expect(delivery.props('disabled')).toBe(false)
        } finally { wrapper.unmount(); clearWorkDropboxStates(); vi.unstubAllGlobals() }
    })

    it('loads verified points and the portal path in the date work form without a stored folder check', async () => {
        const get = vi.fn().mockResolvedValue({ data: { connected: true, exercise: { status: 'unknown', email_dispatch: null } } })
        vi.stubGlobal('axios', { get })
        const { wrapper, works, first, date } = mountCompletionTable()
        try {
            useAdminStore().config = { user: { id: 7 } } as never
            works.courseWorks = [{ ...first, assessment_run: { date: date.date, state: 'completed', assignment_points: 35 },
                multiple_choice_test_details: { 4: { points: 5 } },
                status: { student_distribution: { published_at: `${date.date}T10:00:00Z`, student_ids: [12] },
                    submission_method: { channel: 'portal' }, multiple_choice_tests: { [date.date]: { work_id: first.id, test_id: 4 } } },
            }] as never
            await flushPromises()
            await wrapper.get('.course-table-work-summary-title').trigger('click')
            await flushPromises()
            const summary = wrapper.get('.course-table-date-work-form [aria-label="Prüfungsdetails"]')
            expect(summary.text()).toContain('Gesamtpunkte40 Punkte')
            expect(summary.get('.work-assessment-ways').findAll('dd').map(value => value.text()))
                .toEqual(['Im Schülerbereich', 'Datei-Upload'])
        } finally { wrapper.unmount(); clearWorkDropboxStates(); vi.unstubAllGlobals() }
    })

    it.each([
        ['card', '.course-table-work-summary', 'click'],
        ['title', '.course-table-work-summary-title', 'click'],
        ['LF status label', '[aria-label="Nächste Aktion: LF erstellen"]', 'click'],
        ['keyboard', '.course-table-work-summary', 'keydown'],
        ['LF status keyboard', '[aria-label="Nächste Aktion: LF erstellen"]', 'keydown'],
    ])('opens only the work from its %s', async (_label, selector, event) => {
        clearWorkDropboxStates()
        const status = vi.fn().mockResolvedValue({ data: { connected: true, module_link: { folder: { id: 'id:module' } }, exercise: { status: 'missing', checked_at: '2026-10-12T12:00:00Z' } } })
        const templateCheck = vi.fn().mockResolvedValue({ data: { assessment_points: 35 } })
        const post = vi.fn().mockImplementation(status)
        const get = vi.fn((url, options) => options?.params?.mc_selection === 'template_points'
            ? templateCheck(url, options) : status(url, options))
        vi.stubGlobal('axios', { get, post })
        const { wrapper, works, first } = mountCompletionTable(event === 'keydown')
        try {
            useAdminStore().config = { user: { id: 7 } } as never
            works.courseWorks = [{ ...first, status: {} }] as never
            await flushPromises()
            if (event === 'keydown' && selector === '.course-table-work-summary') {
                ;(wrapper.get(selector).element as HTMLElement).focus()
                expect(document.activeElement).toBe(wrapper.get(selector).element)
            }
            await wrapper.get(selector).trigger(event, event === 'keydown' ? { key: 'Enter' } : {})
            await flushPromises()
            expect((wrapper.vm as any).workDialogForm.id).toBe(first.id)
            expect(wrapper.getComponent(WorkExerciseExport).text()).not.toContain('Prüfungsvorlage, Kandidaten und Zielordner prüfen')
            expect(templateCheck).not.toHaveBeenCalled()
            expect(get.mock.calls.some(([url]) => url.endsWith('/exercise-options'))).toBe(false)
            expect(get.mock.calls.some(([, options]) => options?.params?.stored_only === 1)).toBe(true)
            expect(post).not.toHaveBeenCalled()
            ;(wrapper.vm as any).closeWorkDialog()
            await flushPromises()
            await wrapper.get(selector).trigger(event, event === 'keydown' ? { key: 'Enter' } : {})
            await flushPromises()
            expect((wrapper.vm as any).workDialogForm.id).toBe(first.id)
            expect(wrapper.getComponent(WorkExerciseExport).text()).not.toContain('Prüfungsvorlage, Kandidaten und Zielordner prüfen')
            expect(templateCheck).not.toHaveBeenCalled()
            expect(get.mock.calls.some(([url]) => url.endsWith('/exercise-options'))).toBe(false)
            expect(post).not.toHaveBeenCalled()
        } finally { wrapper.unmount(); clearWorkDropboxStates(); vi.unstubAllGlobals() }
    })

    it('opens LF creation once from its labelled action', async () => {
        clearWorkDropboxStates()
        const status = vi.fn().mockResolvedValue({ data: { connected: true, module_link: { folder: { id: 'id:module' } }, exercise: { status: 'missing' } } })
        const templateCheck = vi.fn().mockResolvedValue({ data: { assessment_points: 35 } })
        const post = vi.fn().mockImplementation(status)
        vi.stubGlobal('axios', { get: vi.fn((url, options) => {
            if (url.endsWith('/exercise-run')) return Promise.resolve({ data: { run: null } })
            if (options?.params?.mc_selection === 'template_points') return templateCheck(url, options)
            if (options?.params?.mc_selection === 'current') return Promise.resolve({ data: { linked_test_id: null } })
            return status(url, options)
        }), post })
        const { wrapper, works, first } = mountCompletionTable(false, true)
        try {
            useAdminStore().config = { user: { id: 7 } } as never
            works.courseWorks = [{ ...first, status: {} }] as never
            await flushPromises()
            await wrapper.get('.course-table-work-summary-title').trigger('click')
            await flushPromises()
            expect(templateCheck).not.toHaveBeenCalled()
            expect(post).not.toHaveBeenCalled()
            const form = wrapper.get('.course-table-date-work-form')
            const creation = form.findAll('[aria-label="Leistungsfeststellung erstellen"]')
            expect(creation).toHaveLength(1)
            await creation[0].trigger('click')
            await flushPromises()
            const dialog = form.getComponent({ name: 'WorkExerciseExport' })
            expect(dialog.text()).toContain('Prüfungsvorlage, Kandidaten und Zielordner prüfen')
            expect(templateCheck).toHaveBeenCalledOnce()
            expect(post).not.toHaveBeenCalled()
            expect((dialog.get('input[aria-label="Multiple-Choice-Teil: Nein"]').element as HTMLInputElement).checked).toBe(true)
            expect(dialog.find('input[aria-label="Fragenanzahl"]').exists()).toBe(false)
        } finally { wrapper.unmount(); clearWorkDropboxStates(); vi.unstubAllGlobals() }
    })

    it.each(['click', 'Enter', ' '])('opens only the work from the LF status on the card with %s', async activation => {
        clearWorkDropboxStates()
        const status = vi.fn().mockResolvedValue({ data: { connected: true, module_link: { folder: { id: 'id:module' } }, exercise: { status: 'missing' } } })
        const post = vi.fn().mockImplementation(status)
        const templateCheck = vi.fn().mockResolvedValue({ data: { assessment_points: 35 } })
        vi.stubGlobal('axios', { get: vi.fn((url, options) => {
            if (options?.params?.mc_selection === 'template_points') return templateCheck(url, options)
            if (options?.params?.mc_selection === 'current') return Promise.resolve({ data: { linked_test_id: null } })
            return status(url, options)
        }), post })
        const { wrapper, works, first } = mountCompletionTable()
        try {
            useAdminStore().config = { user: { id: 7 } } as never
            works.courseWorks = [{ ...first, status: {} }] as never
            await flushPromises()
            const action = wrapper.get('[aria-label="Nächste Aktion: LF erstellen"]')
            if (activation === 'click') await action.trigger('click')
            else await action.trigger('keydown', { key: activation })
            await flushPromises()
            expect((wrapper.vm as any).workDialogForm.id).toBe(first.id)
            expect(wrapper.getComponent(WorkExerciseExport).text()).not.toContain('Prüfungsvorlage, Kandidaten und Zielordner prüfen')
            expect(templateCheck).not.toHaveBeenCalled()
            expect(post).not.toHaveBeenCalled()
        } finally { wrapper.unmount(); clearWorkDropboxStates(); vi.unstubAllGlobals() }
    })

    it('offers deletion for the saved work and preserves the draft when confirmation is canceled', async () => {
        const { wrapper, works, first } = mountCompletionTable()
        const vm = wrapper.vm as any
        try {
            await wrapper.get('.course-table-work-summary-title').trigger('click')
            vm.workDialogForm.title = 'Noch nicht gespeicherter Titel'
            await wrapper.get('[data-testid="work-dialog-delete"]').trigger('click')

            const confirmation = wrapper.get('[data-testid="work-delete-confirmation"]')
            expect(confirmation.text()).toContain(first.title)
            expect(confirmation.text()).toContain('Prüfungsordner in Dropbox und Online-MC-Tests')
            expect(confirmation.text()).toContain('Sind Zuordnungen unklar oder gemeinsam genutzt oder kann Dropbox vor Beginn nicht geprüft werden, wird die Arbeit gelöscht und die Prüfungsordner und MC-Tests bleiben erhalten.')
            expect(confirmation.text()).not.toContain('Noch nicht gespeicherter Titel')
            expect(works.destroy).not.toHaveBeenCalled()

            await confirmation.get('[data-testid="work-delete-cancel"]').trigger('click')

            expect(wrapper.find('[data-testid="work-delete-confirmation"]').exists()).toBe(false)
            expect(vm.workDialog.open).toBe(true)
            expect(vm.workDialogForm.title).toBe('Noch nicht gespeicherter Titel')
            expect(works.destroy).not.toHaveBeenCalled()

            vm.closeWorkDialog()
            await wrapper.get('.course-table-work-empty-icon').trigger('click')
            expect(wrapper.find('[data-testid="work-dialog-delete"]').exists()).toBe(false)
        } finally { wrapper.unmount() }
    })

    it.each([true, false])('deletes once and closes the directly opened work only after success: %s', async deleted => {
        const { wrapper, works, first, second } = mountCompletionTable()
        const vm = wrapper.vm as any
        let finishDeletion: (value: boolean) => void = () => {}
        vi.mocked(works.destroy).mockReturnValue(new Promise(resolve => { finishDeletion = resolve }))
        const reload = vi.spyOn(vm, 'loadCourseTableData').mockResolvedValue(true)
        try {
            await wrapper.get('.course-table-work-summary-title').trigger('click')
            await wrapper.get('[data-testid="work-dialog-delete"]').trigger('click')
            await wrapper.get('[data-testid="work-delete-confirm"]').trigger('click')
            await wrapper.get('[data-testid="work-delete-confirm"]').trigger('click')

            expect(works.destroy).toHaveBeenCalledExactlyOnceWith(first.id, expect.any(Function))
            expect(wrapper.get('[data-testid="work-delete-cancel"]').attributes('disabled')).toBeDefined()
            const report = vi.mocked(works.destroy).mock.calls[0][1] as (progress: unknown) => void
            report({ state: 'running', active: 'delete_folders', completed: ['delete_check'], skipped: [],
                steps: ['delete_check', 'delete_folders', 'delete_mc_files', 'delete_records'] })
            await flushPromises()
            expect(wrapper.get('[aria-label="Fortschritt der Löschung"]').text()).toContain('Prüfungsordner entfernen')
            expect(wrapper.get('[aria-label="Fortschritt der Löschung"]').text()).toContain('Wird ausgeführt')

            finishDeletion(deleted)
            await flushPromises()

            expect(vm.workDialog.open).toBe(!deleted)
            expect(wrapper.find('[data-testid="work-delete-confirmation"]').exists()).toBe(!deleted)
            expect(vm.workDeleting).toBe(false)
            if (deleted) {
                expect(vm.workDialogForm.id).toBeNull()
                expect(reload).toHaveBeenCalledExactlyOnceWith(18, true)
            } else {
                expect(vm.workDialogForm.id).toBe(first.id)
                expect(reload).not.toHaveBeenCalled()
                expect(wrapper.get('[aria-label="Fortschritt der Löschung"]').text()).toContain('Löschung unterbrochen')
            }
            expect(works.courseWorks.find(work => work.id === second.id)?.title).toBe(second.title)
        } finally { wrapper.unmount() }
    })

    it('opens the clicked work directly and keeps the plus action separate for mouse and keyboard', async () => {
        const { wrapper, date, first, second } = mountCompletionTable()
        const vm = wrapper.vm as any
        const creating = vi.spyOn(vm, 'startCreatingDateWork')
        const opening = vi.spyOn(vm, 'openWorkDialog')
        try {
            await flushPromises()
            const cards = wrapper.findAll('.course-table-work-summary')
            await cards[1].get('.course-table-work-summary-title').trigger('click')
            expect(vm.workDialogForm.id).toBe(second.id)
            expect(vm.workDialog.courseDate.id).toBe(date.id)
            expect(vm.workDialogFormOpen).toBe(true)
            expect(vm.savedWorkDialogWork?.id).toBe(second.id)
            expect(wrapper.findComponent({ name: 'WorkContextCopy' }).exists()).toBe(true)
            expect(wrapper.get('[aria-label="Ablauf der Arbeit"]').findAll('.work-phase__title').map(row => row.text())).toEqual([
                'Vorbereiten', 'Bereitstellen', 'Abgeben', 'Bewerten',
            ])
            expect(opening).toHaveBeenCalledTimes(1)
            expect(creating).not.toHaveBeenCalled()

            vm.cancelDateWorkForm(true)
            expect(vm.workDialog.open).toBe(false)
            await cards[0].trigger('keydown', { key: 'Enter' })
            expect(vm.workDialogForm.id).toBe(first.id)
            expect(opening).toHaveBeenCalledTimes(2)
            expect(creating).not.toHaveBeenCalled()

            vm.closeWorkDialog()
            await wrapper.get('.course-table-work-empty-icon').trigger('click')
            expect(vm.workDialogForm.id).toBeNull()
            expect(vm.workDialogForm.title).toBe('')
            expect(vm.workDialogForm.date_for_all_groups).toBe(date.date)
            expect(vm.workDialogForm.teaching_course_id).toBe(18)
            expect(creating).toHaveBeenCalledTimes(1)
            expect(opening).toHaveBeenCalledTimes(2)

            expect(wrapper.text()).toContain('1. Typ und Titel')
            expect(wrapper.find('[role="group"][aria-label="Beurteilungsart"]').exists()).toBe(false)
            expect(vm.workDialogForm.automation_enabled).toBeNull()

            vm.closeWorkDialog()
            await wrapper.get('.course-table-work-empty-icon').trigger('keydown', { key: ' ' })
            expect(creating).toHaveBeenCalledTimes(2)
            expect(opening).toHaveBeenCalledTimes(2)
            expect(first.title).toBe('Erste Arbeit')
            expect(second.title).toBe('Zweite Arbeit')
        } finally { wrapper.unmount() }
    })

    it('opens the V4 date overview and adds another work for the same date', async () => {
        const { wrapper, courses, date } = mountCompletionTable(false, true)
        const nextDate = { id: 2, date: '2026-10-19' }
        try {
            courses.selected_course.course_dates = [date, nextDate] as never
            await wrapper.setProps({ v4Layout: true })
            await flushPromises()
            const cells = wrapper.findAll('.course-table-work-cell')
            const vm = wrapper.vm as any
            const openDate = (index: number) => cells[index].get('.course-date-cell-action').trigger('click')

            const filledCellAction = cells[0].get('button[aria-label^="Arbeiten am"]')
            expect(filledCellAction.find('.course-date-cell-action__more').exists()).toBe(false)
            await cells[0].get('.course-table-work-summary-title').trigger('click')
            expect(vm.workDialog.courseDate.id).toBe(date.id)
            expect(wrapper.findAll('.course-table-date-work-item')).toHaveLength(2)
            expect(vm.workDialogFormOpen).toBe(false)
            await wrapper.findAll('button').find(button => button.text() === 'Arbeit hinzufügen')!.trigger('click')
            expect(vm.workDialogForm.date_for_all_groups).toBe(date.date)

            vm.closeWorkDialog()
            await cells[0].trigger('click')
            expect(wrapper.findAll('.course-table-date-work-item')).toHaveLength(2)
            expect(vm.workDialogFormOpen).toBe(false)

            vm.closeWorkDialog()
            await openDate(1)
            expect(vm.workDialog.courseDate.id).toBe(nextDate.id)
            expect(wrapper.findAll('.course-table-date-work-item')).toHaveLength(0)
            await wrapper.findAll('button').find(button => button.text() === 'Arbeit hinzufügen')!.trigger('click')
            expect(vm.workDialogForm.date_for_all_groups).toBe(nextDate.date)
        } finally { wrapper.unmount() }
    })

    it('saves an entry from the V4 student dialog without assigning a date and hides date-bound warnings', async () => {
        const { wrapper, courses } = mountCompletionTable(false, true, false, true)
        const student = { id: 21, user_id: 42, course_student_id: 21, last_name: 'Beispiel' }
        try {
            courses.uses_entry_areas_for_grading_schema = true
            courses.selected_course.students_info = [student] as never
            courses.selected_course.teaching_entry_area.entry_definitions.push(
                { category: 'Weitere', short_name: 'FW', name: 'Frühwarnung' } as never,
            )
            const store = useCourseStudentEntryStore()
            vi.mocked(store.store).mockResolvedValue({ data: { id: 101, user_id: 42, teaching_course_id: 18 } } as never)
            await wrapper.setProps({ v4Layout: true })
            await flushPromises()
            const vm = wrapper.vm as any
            const trigger = document.createElement('button')
            wrapper.getComponent({ name: 'CourseStudentNotes' }).vm.$emit('create-undated-entry', student, trigger)
            await flushPromises()
            const form = wrapper.get('[data-testid="course-table-cell-entry-form"]')
            expect(form.text()).toContain('A5')
            expect(form.text()).not.toContain('Frühwarnung')
            expect(form.find('input[type="date"]').exists()).toBe(false)
            vm.selectCellEntryType('A5')
            vm.entryForm.grade = '4'
            vm.entryForm.description = 'Beispiel'
            await vm.saveCellEntry()
            expect(store.store).toHaveBeenCalledWith(expect.objectContaining({
                teaching_course_id: 18, user_id: 42, date: null, type: 'A5', description: 'Beispiel',
            }))
            expect(vm.entryDialog.open).toBe(false)
        } finally { wrapper.unmount() }
    })

    it('replaces the dated work workflow with creation progress until the module is linked', async () => {
        clearWorkDropboxStates()
        const get = vi.fn().mockResolvedValue({ data: { connected: true, module_link: null } })
        vi.stubGlobal('axios', { get, post: vi.fn() })
        const { wrapper, works, date, first } = mountCompletionTable(false, true)
        const vm = wrapper.vm as any
        const work = { ...first, status: {}, automation_enabled: true }
        try {
            useAdminStore().config = { user: { id: 7 } } as never
            works.courseWorks = [work] as never
            vm.openExistingWorkDialog(date, work)
            await flushPromises()
            const form = wrapper.get('.course-table-date-work-form')
            expect(form.find('[aria-label="Ablauf der Arbeit"]').exists()).toBe(true)

            vm.dateHandshakeAwaitingLink = true
            await flushPromises()
            expect(form.get('[aria-label="Fortschritt beim Anlegen"]').text()).toContain('Arbeit speichernErledigt')
            expect(form.find('[aria-label="Ablauf der Arbeit"]').exists()).toBe(false)
            expect(form.text()).not.toContain('Kontext kopieren')

            vm.dateHandshakeLinked(work)
            await flushPromises()
            expect(form.find('[aria-label="Fortschritt beim Anlegen"]').exists()).toBe(false)
            expect(form.get('[aria-label="Ablauf der Arbeit"]').text()).toContain('Kontext kopieren')
        } finally { wrapper.unmount(); clearWorkDropboxStates(); vi.unstubAllGlobals() }
    })

    it.each([true, false])('returns to the calling table only after a successful save: %s', async saved => {
        const methods = (CourseTable as any).methods
        const savedWork = { id: 65, finish_until_date: '2026-10-14', finish_until_time: '16:45' }
        const update = vi.fn().mockResolvedValue(saved ? { data: savedWork } : null)
        const context: any = {
            ...methods,
            selected_course: { id: 18 },
            canSaveDateWork: true,
            workDialog: { courseDate: { id: 1, date: '2026-10-12' }, open: true },
            workDialogForm: { id: 65, type: 'A5', title: 'Arbeit', groups: [], finish_until_date: '2026-10-14', finish_until_time: '16:45' },
            workDialogDirect: true, workDialogFormOpen: true,
            courseWorkStore: { update }, courseWorkGradeInputModeForType: () => 'grade',
            courseWorkGroupsForGradeInputMode: groups => groups,
            closeRandomGroupsDialog: vi.fn(), applySavedCourseWork: vi.fn(), loadCourseTableData: vi.fn(),
        }

        await methods.saveDateWork.call(context)

        expect(context.workDialog.open).toBe(!saved)
        expect(context.workDialogFormOpen).toBe(!saved)
        expect(update.mock.calls[0][0].finish_until_date).toBe('2026-10-14')
        expect(update.mock.calls[0][0].finish_until_time).toBe('16:45')
        if (saved) {
            expect(context.applySavedCourseWork).toHaveBeenCalledExactlyOnceWith({ data: savedWork })
            expect(context.applySavedCourseWork).toHaveBeenCalledBefore(context.loadCourseTableData)
        } else {
            expect(context.workDialogForm.id).toBe(65)
            expect(context.applySavedCourseWork).not.toHaveBeenCalled()
        }
    })

    it.each([
        { enabled: true, icon: 'mdi-brain', label: 'Automatische Beurteilung', nextIcon: 'mdi-account-check-outline', nextLabel: 'Manuelle Beurteilung' },
        { enabled: false, icon: 'mdi-account-check-outline', label: 'Manuelle Beurteilung', nextIcon: 'mdi-brain', nextLabel: 'Automatische Beurteilung' },
    ])('shows one mode icon, follows saved mode changes and keeps direct opening: $label', async ({ enabled, icon, label, nextIcon, nextLabel }) => {
        const { wrapper, works, first } = mountCompletionTable()
        try {
            useAdminStore().config = { user: { id: 7 } } as never
            workDropboxStates.set('7:18:65', { folder: null, suggested_folder: { id: 'id:suggestion' } })
            works.courseWorks = [{ ...first, status: { automation_enabled: enabled }, groups: [{ student_ids: [12], grade: '', grades: [], points: [], comments: [] }] }] as never
            await flushPromises()
            const card = wrapper.get('.course-table-work-summary')
            expect(card.text()).toContain('Erste Arbeit')
            expect(card.text()).not.toContain('Noch kein Ordner verbunden.').not.toContain(label)
            expect(card.get('.course-table-work-summary-meta').findAll('v-icon')).toHaveLength(2)
            expect(card.findComponent({ name: 'WorkFolderStatus' }).exists()).toBe(false)
            expect(card.get('v-icon').attributes('icon')).toBe(icon)
            expect(card.get('v-icon').attributes('aria-label')).toBe(label)
            expect(card.findAll('[data-work-status], [data-submission-state]')).toHaveLength(0)

            ;(works.courseWorks[0] as any).status.automation_enabled = !enabled
            await flushPromises()
            expect(card.get('v-icon').attributes('icon')).toBe(nextIcon)
            expect(card.get('v-icon').attributes('title')).toBe(nextLabel)
            expect(card.text()).not.toContain(nextLabel)
            expect(card.get('.course-table-work-summary-meta').findAll('v-icon')).toHaveLength(2)
            expect(card.findComponent({ name: 'WorkFolderStatus' }).exists()).toBe(false)

            await card.get('v-icon').trigger('click')
            expect((wrapper.vm as any).workDialogForm.id).toBe(first.id)
            ;(wrapper.vm as any).closeWorkDialog()

            workDropboxStates.set('7:18:65', { folder: { id: 'id:saved', name: 'Ordner' } })
            await flushPromises()
            expect(card.text()).not.toContain('Noch kein Ordner verbunden.')
            expect(card.findAll('[data-work-status]')).toHaveLength(0)
            expect(card.findComponent({ name: 'WorkFolderStatus' }).exists()).toBe(false)
        } finally { wrapper.unmount(); clearWorkDropboxStates() }
    })

    it.each([true, false])('shows the saved manual status in place of an automatic next action: %s', async completed => {
        const { wrapper, works, courses, first } = mountCompletionTable()
        try {
            courses.selected_course.students_info = [{ id: 901, user_id: 12 }] as never
            works.courseWorks = [{ ...first, automation_enabled: false,
                status: { completion_override: completed, student_distribution: { prepared_at: '2026-10-31T10:00:00Z' } },
                groups: [{ student_ids: [12], use_individual_grades: true, points: [{ student_id: 12, points: completed ? '' : 3 }] }] }] as never
            await flushPromises()
            const card = wrapper.get('.course-table-work-summary')
            const status = card.get('.course-table-work-summary-next-action')
            expect(status.text()).toBe(completed ? 'Manuell erledigt' : 'Manuell offen')
            expect(status.attributes('aria-label')).toBe(`Status: ${status.text()}`)
            expect(card.get('.course-table-work-summary-meta v-icon').attributes('title'))
                .toBe(status.text())
            expect(workCardTooltip(card).includes('Schülerbereich: vorbereitet')).toBe(!completed)
            expect(card.find('[aria-label^="Nächste Aktion:"]').exists()).toBe(false)
        } finally { wrapper.unmount() }
    })

    it('keeps manual work open even when all points are saved', async () => {
        const { wrapper, works, courses, first, date } = mountCompletionTable()
        try {
            courses.selected_course.students_info = [{ id: 901, user_id: 12 }, { id: 902, user_id: 13 }] as never
            works.courseWorks = [{ ...first, automation_enabled: false, status: {}, is_group_work: false,
                groups: [{ student_ids: [12, 13], use_individual_grades: true, points: [{ student_id: 12, points: 3 }, { student_id: 13, points: '' }] }] }] as never
            await flushPromises()
            const completionIcon = () => wrapper.get('.course-table-work-summary-meta v-icon')
            expect(completionIcon().attributes('icon')).toBe('mdi-account-check-outline')
            expect(completionIcon().attributes('color')).not.toBe('success')
            expect(completionIcon().attributes('title')).toBe('Manuell offen')
            expect(wrapper.get('[aria-label="Status: Manuell offen"]').text()).toBe('Manuell offen')
            ;(works.courseWorks[0] as any).groups[0].points[1].points = 0
            await flushPromises()
            expect(completionIcon().attributes('icon')).toBe('mdi-account-check-outline')
            expect(completionIcon().attributes('color')).not.toBe('success')
            expect(completionIcon().attributes('title')).toBe('Manuell offen')
            const card = wrapper.get('.course-table-work-summary')
            expect(card.text()).toContain('Manuell offen')
            expect(card.text()).not.toContain('Schüler:innen informieren')
            const vm = wrapper.vm as any
            const completionToggle = () => wrapper.findAllComponents(VBtn).find(button => button.attributes('data-testid') === 'work-completion-toggle-65')!
            vm.openWorkDialog(date)
            await flushPromises()
            expect(completionToggle().props('icon')).toBe('mdi-account-check-outline')
            vm.startEditingDateWork(works.courseWorks[0])
            await flushPromises()
            expect(completionToggle().text()).toContain('Als erledigt markieren')
            ;(works.courseWorks[0] as any).automation_enabled = true
            await flushPromises()
            expect(completionIcon().attributes('icon')).toBe('mdi-brain')
            expect(completionToggle().text()).toContain('Als erledigt markieren')
            expect(card.find('[aria-label="Status: Manuell offen"]').exists()).toBe(false)
        } finally { wrapper.unmount() }
    })

    it('toggles only the chosen work from the list and the editor and updates the overview', async () => {
        const { wrapper, works, date, first, second } = mountCompletionTable()
        const manual = { ...second, status: { ...second.status, automation_enabled: false } }
        works.courseWorks = [first, manual] as never
        const card = () => wrapper.get('.course-table-work-summary[aria-label="Zweite Arbeit: Arbeit öffnen"]')
        let resolveSave: (value: unknown) => void = () => {}
        const put = vi.fn().mockImplementationOnce(() => new Promise(resolve => { resolveSave = resolve }))
            .mockResolvedValueOnce({ data: { data: { ...manual, status: { ...manual.status, completion_override: false } } } })
        vi.stubGlobal('axios', { get: vi.fn().mockResolvedValue({ data: { connected: false } }), put })
        try {
            await flushPromises()
            expect(card().text()).toContain('Manuell offen')
            const vm = wrapper.vm as any
            vm.openWorkDialog(date)
            await flushPromises()
            await wrapper.get('[data-testid="work-completion-toggle-66"]').trigger('click')
            const receivedLog = [{ sha256: 'b'.repeat(64) }]
            ;(works.courseWorks as any[]).find(work => work.id === 66).status.dispatch_logs = receivedLog
            resolveSave({ data: { data: { ...manual, status: { ...manual.status, completion_override: true } } } })
            await flushPromises()
            expect(put).toHaveBeenNthCalledWith(1, '/api/admin/teaching/course_works/66', { completion_override: true })
            expect(vm.workDialogFormOpen).toBe(false)
            expect((works.courseWorks as any[]).find(work => work.id === 65)).toEqual(first)
            const saved = (works.courseWorks as any[]).find(work => work.id === 66)
            expect(saved.status).toEqual({ ...manual.status, dispatch_logs: receivedLog, completion_override: true })
            expect(wrapper.get('[data-testid="work-completion-toggle-66"]').attributes('aria-pressed')).toBe('true')
            expect(card().text()).toContain('Manuell erledigt')
            vm.startEditingDateWork(saved)
            await flushPromises()
            const button = wrapper.get('[data-testid="work-completion-toggle-66"]')
            expect(button.text()).toBe('Als offen markieren')
            await button.trigger('click')
            await flushPromises()
            expect(put).toHaveBeenNthCalledWith(2, '/api/admin/teaching/course_works/66', { completion_override: false })
            expect((works.courseWorks as any[]).find(work => work.id === 66).status.completion_override).toBe(false)
            expect(button.text()).toBe('Als erledigt markieren')
            expect(card().text()).toContain('Manuell offen')
        } finally { wrapper.unmount(); vi.unstubAllGlobals() }
    })

    it('shows loaded manual completion for an older automatic work and restores the pending step when reopened', async () => {
        const { wrapper, works, date, first } = mountCompletionTable()
        const status = { completion_override: true, evaluation_completed: true, publication_completed: true,
            dispatch_notifications: [{ student_id: 12, purpose: 'results', sent_at: '2026-10-02T10:00:00Z' }] }
        const work = { ...first, title: 'E-Mails', automation_enabled: true, status,
            groups: [{ student_ids: [12], points: [{ student_id: 12, points: 4.5 }] }] }
        works.courseWorks = [work] as never
        const put = vi.fn().mockResolvedValue({ data: { data: { ...work, status: { ...status, completion_override: false } } } })
        vi.stubGlobal('axios', { get: vi.fn().mockResolvedValue({ data: { connected: false } }), put })
        try {
            await flushPromises()
            const card = wrapper.get('.course-table-work-summary')
            expect(card.text().match(/ABGESCHLOSSEN/g)).toHaveLength(1)
            expect(card.text()).not.toContain('Schüler:innen informieren')
            ;(wrapper.vm as any).openExistingWorkDialog(date, work)
            await flushPromises()
            const button = wrapper.get('[data-testid="work-completion-toggle-65"]')
            expect(button.text()).toBe('Als offen markieren')
            expect(button.element.parentElement?.textContent).toContain('ABGESCHLOSSEN')
            await button.trigger('click')
            await flushPromises()
            expect(put).toHaveBeenCalledExactlyOnceWith('/api/admin/teaching/course_works/65', { completion_override: false })
            expect(card.get('[aria-label="Nächste Aktion: Schüler:innen informieren"]').text()).toContain('Schüler:innen informieren')
            expect(card.text()).not.toContain('ABGESCHLOSSEN')
            expect(button.element.parentElement?.textContent).not.toContain('ABGESCHLOSSEN')
            expect(works.courseWorks[0].status.dispatch_notifications).toEqual(status.dispatch_notifications)
        } finally { wrapper.unmount(); vi.unstubAllGlobals() }
    })

    it('disables completion while saving, ignores duplicate clicks and keeps the prior state on a failed save', async () => {
        const { wrapper, works, date, first } = mountCompletionTable()
        let rejectSave: (error: unknown) => void = () => {}
        const put = vi.fn().mockImplementationOnce(() => new Promise((_, reject) => { rejectSave = reject }))
        vi.stubGlobal('axios', { get: vi.fn().mockResolvedValue({ data: { connected: false } }), put })
        try {
            await flushPromises()
            const vm = wrapper.vm as any
            vm.openWorkDialog(date)
            await flushPromises()
            await wrapper.get('[data-testid="work-completion-toggle-65"]').trigger('click')
            expect(wrapper.get('[data-testid="work-completion-toggle-65"]').attributes('disabled')).toBeDefined()
            await wrapper.get('[data-testid="work-completion-toggle-66"]').trigger('click')
            expect(put).toHaveBeenCalledTimes(1)
            rejectSave({ response: { data: { message: 'Markierung konnte nicht gespeichert werden.' } } })
            await flushPromises()
            expect(wrapper.findAll('[role="alert"]').map(alert => alert.text())).toContain('Markierung konnte nicht gespeichert werden.')
            expect((works.courseWorks as any[]).find(work => work.id === 65).status).toEqual(first.status)
            expect(wrapper.get('[data-testid="work-completion-toggle-65"]').attributes('aria-pressed')).toBe('false')
            expect(wrapper.get('[data-testid="work-completion-toggle-65"]').attributes('disabled')).toBeUndefined()
        } finally { wrapper.unmount(); vi.unstubAllGlobals() }
    })

    it('does not apply an old completion response after switching courses', async () => {
        const { wrapper, works, courses, date, first } = mountCompletionTable()
        let resolveSave: (value: unknown) => void = () => {}
        const put = vi.fn().mockImplementationOnce(() => new Promise(resolve => { resolveSave = resolve }))
        vi.stubGlobal('axios', { get: vi.fn().mockResolvedValue({ data: { connected: false } }), put })
        try {
            await flushPromises()
            const vm = wrapper.vm as any
            vm.openWorkDialog(date)
            await flushPromises()
            await wrapper.get('[data-testid="work-completion-toggle-65"]').trigger('click')
            courses.selected_course = { id: 19, course_dates: [], students_info: [] } as never
            works.courseWorks = []
            resolveSave({ data: { data: { ...first, status: { ...first.status, completion_override: true } } } })
            await flushPromises()
            expect(works.courseWorks).toEqual([])
            expect(works.completionSavingId).toBeNull()
        } finally { wrapper.unmount(); vi.unstubAllGlobals() }
    })

    it.each([
        { isGroupWork: false, tab: 'students' },
        { isGroupWork: true, tab: 'groups' },
    ])('renders fixed sign scale chips for individual/group work and retains historical grades (isGroupWork: $isGroupWork)', async ({ isGroupWork, tab }) => {
        const { wrapper, works, courses, date, first } = mountCompletionTable(false, true)
        courses.uses_entry_areas_for_grading_schema = true
        courses.selected_course.students_info = [{ id: 901, user_id: 12, first_name: 'Ada', last_name: 'Test' }] as never
        courses.selected_course.teaching_entry_area.entry_definitions = [{
            category: 'Benotung', short_name: 'A5', name: 'Auftrag', has_properties: true,
            properties_mode: 'plus_minus', sign_scale: [],
        }] as never
        const work = { ...first, automation_enabled: false, is_group_work: isGroupWork, finish_until_date: date.date,
            groups: [{ date: date.date, student_ids: [12], use_individual_grades: true,
                grades: [{ student_id: 12, grade: '++' }] }] }
        works.courseWorks = [work] as never
        try {
            await flushPromises()
            await wrapper.get(`.course-table-work-summary[aria-label="${work.title}: Arbeit öffnen"]`).trigger('click')
            await flushPromises()
            await startManualGrading(wrapper, tab)
            if (isGroupWork) await wrapper.get('[data-testid="course-table-work-group-card-0"]').trigger('click')
            await flushPromises()

            const unlistedTestId = isGroupWork
                ? 'course-table-group-work-unlisted-grade-12'
                : 'course-table-individual-work-unlisted-grade-12'
            const unlistedChip = wrapper.get(`[data-testid="${unlistedTestId}"]`)
            expect(unlistedChip.text()).toContain('++')

            const choiceField = unlistedChip.element.parentElement!
            expect(choiceField.querySelectorAll('input')).toHaveLength(0)
            const optionLabels = [...choiceField.querySelectorAll('v-chip')]
                .filter((chip) => chip !== unlistedChip.element)
                .map((chip) => chip.textContent?.trim())
            expect(optionLabels).toEqual(['+', '-'])
            expect(optionLabels).not.toContain('0')
            expect(optionLabels).not.toContain('~')
            expect(optionLabels).not.toContain('++')

            const save = wrapper.findAll('button').find((button) => button.text() === 'Speichern')!
            await save.trigger('click')
            await flushPromises()
            expect(works.update).toHaveBeenCalledWith(expect.objectContaining({
                groups: [expect.objectContaining({
                    grades: [expect.objectContaining({ student_id: 12, grade: '++' })],
                })],
            }))
            works.update.mockClear()

            const minusChip = [...choiceField.querySelectorAll('v-chip')].find((chip) => chip.textContent?.trim() === '-')!
            minusChip.dispatchEvent(new Event('click'))
            await flushPromises()
            expect(wrapper.find(`[data-testid="${unlistedTestId}"]`).exists()).toBe(false)
            expect((wrapper.vm as any).workDialogForm.groups[0].grades).toEqual([{ student_id: 12, grade: '-' }])
            expect((wrapper.vm as any).workDialogForm.groups[0].grades[0].grade.charCodeAt(0)).toBe(45)
        } finally { wrapper.unmount() }
    })

    it('keeps the legacy text input for individual work grading when sign_scale is null', async () => {
        const { wrapper, works, courses, date, first } = mountCompletionTable(false, true)
        courses.uses_entry_areas_for_grading_schema = true
        courses.selected_course.students_info = [{ id: 901, user_id: 12, first_name: 'Ada', last_name: 'Test' }] as never
        courses.selected_course.teaching_entry_area.entry_definitions = [{
            category: 'Benotung', short_name: 'A5', name: 'Auftrag', has_properties: true,
            properties_mode: 'plus_minus', sign_scale: null,
        }] as never
        const work = { ...first, automation_enabled: false, finish_until_date: date.date,
            groups: [{ date: date.date, student_ids: [12], grades: [{ student_id: 12, grade: '' }] }] }
        works.courseWorks = [work] as never
        try {
            await flushPromises()
            await wrapper.get(`.course-table-work-summary[aria-label="${work.title}: Arbeit öffnen"]`).trigger('click')
            await flushPromises()
            await startManualGrading(wrapper, 'students')
            const panel = wrapper.get('[data-testid="course-table-work-students-panel"]')
            expect(panel.find('.course-table-work-grade-choice-field').exists()).toBe(false)
            const input = panel.get('input[inputmode="decimal"], input')
            expect(input.exists()).toBe(true)
        } finally { wrapper.unmount() }
    })
})

describe('CourseTable date column hover', () => {
    async function mountHoverTable() {
        const pinia = createTestingPinia({ createSpy: vi.fn })
        const dates = [
            { id: 1, date: '2026-10-12' },
            { id: 2, date: '2026-10-13', status: ['free'], free_reason: 'Schulfrei' },
            { id: 3, date: '2026-10-14' },
        ]
        const courses = useCourseStore(pinia)
        courses.selected_course = {
            id: 18,
            students_info: [
                { id: 21, user_id: 21, first_name: 'Ada', last_name: 'Alpha' },
                { id: 22, user_id: 22, first_name: 'Ben', last_name: 'Beta' },
            ],
            course_dates: dates,
            teaching_entry_area: { id: 1, entry_definitions: [] },
        } as never
        const gamesGet = vi.spyOn(axios, 'get').mockResolvedValue({ data: { sessions: [] } })
        const wrapper = mount(CourseTable, {
            props: { view: 'entries' },
            global: {
                plugins: [pinia],
                stubs: {
                    ItsGridBox: { template: '<div><slot /></div>' },
                    WorkEvaluationImport: true, WorkImportActions: true, WorkAiExport: true,
                    WorkEvaluationPdf: true, WorkDropboxSource: true,
                    CourseStudentNotes: true, CourseStudentIndicators: true, CurriculumPdfPreview: true, ItsRichTextEditor: true,
                    'v-tab': true, 'v-tabs': true, 'v-textarea': true, 'v-date-input': true,
                    'v-list-subheader': true, 'v-divider': true, 'v-checkbox': true, 'v-switch': true,
                    'v-dialog': { props: ['modelValue'], template: '<div v-if="modelValue"><slot /></div>' },
                },
            },
        })
        await flushPromises()
        return { wrapper, gamesGet }
    }

    function hoverPointer(target: Element, pointerType = 'mouse', clientY = 0) {
        target.dispatchEvent(new PointerEvent('pointerover', { bubbles: true, cancelable: true, pointerType, clientY }))
    }

    function highlightedColumns(wrapper: ReturnType<typeof mount>) {
        return wrapper.findAll('.course-table-column--hovered')
    }

    function isColumnMarked(wrapper: ReturnType<typeof mount>, dateKey: string) {
        return wrapper.get(`th[data-course-date-key="${dateKey}"]`).classes().includes('course-table-column--hovered')
    }

    it('marks one date column from header through games and free cells, switches cleanly, and ignores sticky, touch, colspan and nested cells', async () => {
        const { wrapper, gamesGet } = await mountHoverTable()
        try {
            const studentRows = wrapper.findAll('tr.course-table-row')
            const secondRowDates = studentRows[1].findAll('td')
            // Second student row skips the rowspan free-date cell: cellIndex 2 belongs to date 3 here.
            hoverPointer(secondRowDates[1].element)
            await flushPromises()
            expect(isColumnMarked(wrapper, 'course-date-3')).toBe(true)
            expect(isColumnMarked(wrapper, 'course-date-1')).toBe(false)
            expect(isColumnMarked(wrapper, 'course-date-2')).toBe(false)
            expect(wrapper.get('.course-table-work-row').findAll('td')[2].classes()).toContain('course-table-column--hovered')
            expect(wrapper.get('.course-games-row').findAll('td')[2].classes()).toContain('course-table-column--hovered')
            expect(secondRowDates[1].classes()).toContain('course-table-column--hovered')
            expect(secondRowDates[0].classes()).not.toContain('course-table-column--hovered')
            expect(wrapper.find('.course-table-entry-cell--free-reason').classes()).not.toContain('course-table-column--hovered')

            // Switch to the free date via the games row and keep the free column marked end to end.
            hoverPointer(wrapper.get('.course-games-row').findAll('td')[1].get('.course-game-add').element)
            await flushPromises()
            expect(isColumnMarked(wrapper, 'course-date-2')).toBe(true)
            expect(isColumnMarked(wrapper, 'course-date-3')).toBe(false)
            expect(wrapper.get('.course-table-entry-cell--free-reason').classes()).toContain('course-table-column--hovered')
            expect(wrapper.get('.course-table-work-row').findAll('td')[1].classes()).toContain('course-table-column--hovered')
            expect(wrapper.get('.course-games-row').findAll('td')[1].classes()).toContain('course-table-column--hovered')
            expect(secondRowDates[1].classes()).not.toContain('course-table-column--hovered')

            // Header hover marks its date column as well.
            hoverPointer(wrapper.get('th[data-course-date-key="course-date-1"] .course-table-date-title').element)
            await flushPromises()
            expect(isColumnMarked(wrapper, 'course-date-1')).toBe(true)
            expect(isColumnMarked(wrapper, 'course-date-2')).toBe(false)

            // Sticky first column never highlights a date column.
            hoverPointer(wrapper.findAll('th.course-table-student-cell')[1].element)
            await flushPromises()
            expect(highlightedColumns(wrapper)).toHaveLength(0)

            // Touch pointers do not start a column highlight.
            hoverPointer(wrapper.get('th[data-course-date-key="course-date-3"]').element, 'touch')
            await flushPromises()
            expect(highlightedColumns(wrapper)).toHaveLength(0)

            // Leaving the table clears the highlight.
            hoverPointer(wrapper.get('th[data-course-date-key="course-date-1"]').element)
            await flushPromises()
            expect(isColumnMarked(wrapper, 'course-date-1')).toBe(true)
            wrapper.get('table.course-table').element.dispatchEvent(new PointerEvent('pointerleave', { pointerType: 'mouse' }))
            await flushPromises()
            expect(highlightedColumns(wrapper)).toHaveLength(0)

            // Colspan-only rows are ignored and clear an active highlight.
            hoverPointer(wrapper.get('th[data-course-date-key="course-date-1"]').element)
            await flushPromises()
            const tbody = wrapper.find('table.course-table > tbody').element
            const extraRow = document.createElement('tr')
            const colspanCell = document.createElement('td')
            colspanCell.colSpan = 4
            extraRow.appendChild(colspanCell)
            tbody.appendChild(extraRow)
            try {
                hoverPointer(colspanCell)
                await flushPromises()
                expect(highlightedColumns(wrapper)).toHaveLength(0)
            } finally { extraRow.remove() }

            // Cells of a nested table are ignored.
            const hostCell = wrapper.get('th[data-course-date-key="course-date-1"]').element
            const nestedTable = document.createElement('table')
            const nestedBody = document.createElement('tbody')
            const nestedRow = document.createElement('tr')
            const nestedCell = document.createElement('td')
            nestedCell.className = 'course-table-entry-cell'
            nestedRow.appendChild(nestedCell)
            nestedBody.appendChild(nestedRow)
            nestedTable.appendChild(nestedBody)
            hostCell.appendChild(nestedTable)
            try {
                hoverPointer(nestedCell)
                await flushPromises()
                expect(highlightedColumns(wrapper)).toHaveLength(0)
            } finally { nestedTable.remove() }
        } finally {
            wrapper.unmount()
            gamesGet.mockRestore()
        }
    })

    it('clears the column highlight when a horizontal drag starts', async () => {
        const { wrapper, gamesGet } = await mountHoverTable()
        try {
            const scroll = wrapper.get('.course-table-scroll').element as HTMLElement
            Object.defineProperties(scroll, {
                clientWidth: { value: 400 },
                scrollWidth: { value: 1200 },
                setPointerCapture: { value: vi.fn() },
            })
            const cell = wrapper.get('.course-table-entry-cell--interactive').element
            hoverPointer(cell)
            await flushPromises()
            expect(highlightedColumns(wrapper).length).toBeGreaterThan(0)

            cell.dispatchEvent(new PointerEvent('pointerdown', {
                bubbles: true, cancelable: true, pointerId: 1, pointerType: 'mouse', button: 0, buttons: 1, clientX: 150, clientY: 80,
            }))
            scroll.dispatchEvent(new PointerEvent('pointermove', {
                bubbles: true, cancelable: true, pointerId: 1, pointerType: 'mouse', buttons: 1, clientX: 120, clientY: 80,
            }))
            await flushPromises()
            expect(scroll.scrollLeft).toBe(30)
            expect(highlightedColumns(wrapper)).toHaveLength(0)
            scroll.dispatchEvent(new PointerEvent('pointerup', {
                bubbles: true, pointerId: 1, pointerType: 'mouse', buttons: 0, clientX: 120, clientY: 80,
            }))
        } finally {
            wrapper.unmount()
            gamesGet.mockRestore()
        }
    })

    it('draws the row hover only as a positioned band across the free rowspan cell and clears on leave, touch and drag', async () => {
        const { wrapper, gamesGet } = await mountHoverTable()
        try {
            const table = wrapper.get('table.course-table').element
            const studentRows = wrapper.findAll('tr.course-table-row')
            const row0 = studentRows[0].element
            const row1 = studentRows[1].element
            const freeCellWrapper = wrapper.get('.course-table-entry-cell--free-reason')
            const freeCell = freeCellWrapper.element as HTMLElement

            // Synthetic geometry: row 0 is 70px high, row 1 is 140px high below it.
            const mockRect = (top: number, height: number) => ({ top, height, bottom: top + height, left: 0, right: 80, width: 80, x: 0, y: top, toJSON: () => ({}) }) as DOMRect
            vi.spyOn(row0, 'getBoundingClientRect').mockReturnValue(mockRect(200, 70))
            vi.spyOn(row1, 'getBoundingClientRect').mockReturnValue(mockRect(270, 140))
            vi.spyOn(freeCell, 'getBoundingClientRect').mockReturnValue(mockRect(200, 210))

            // Direct normal cell in row 1 highlights row 1 and positions only its slice on the free cell.
            hoverPointer(studentRows[1].findAll('td')[1].element, 'mouse', 300)
            await flushPromises()
            expect(row1.classList.contains('course-table-row--hover')).toBe(true)
            expect(row0.classList.contains('course-table-row--hover')).toBe(false)
            expect(freeCell.style.getPropertyValue('--course-table-free-band-display')).toBe('block')
            expect(freeCell.style.getPropertyValue('--course-table-free-band-top')).toBe('70px')
            expect(freeCell.style.getPropertyValue('--course-table-free-band-height')).toBe('140px')
            expect(freeCellWrapper.classes()).toContain('course-table-entry-cell--free')
            expect(freeCellWrapper.get('.course-table-free-reason').text()).toBe('Schulfrei')
            // Column hover works alongside the row band.
            expect(isColumnMarked(wrapper, 'course-date-3')).toBe(true)

            // Moving over the rowspan cell at a deeper Y must not light up row 0.
            hoverPointer(freeCellWrapper.get('.course-table-free-reason').element, 'mouse', 350)
            await flushPromises()
            expect(row1.classList.contains('course-table-row--hover')).toBe(true)
            expect(row0.classList.contains('course-table-row--hover')).toBe(false)
            expect(row0.classList.contains('course-table-row--suppress-hover')).toBe(true)
            expect(freeCell.style.getPropertyValue('--course-table-free-band-top')).toBe('70px')
            expect(freeCell.style.getPropertyValue('--course-table-free-band-height')).toBe('140px')

            // Pointermove inside the rowspan cell tracks row boundaries without pointerover.
            freeCell.dispatchEvent(new PointerEvent('pointermove', {
                bubbles: true, cancelable: true, pointerType: 'mouse', clientY: 230,
            }))
            await flushPromises()
            expect(row0.classList.contains('course-table-row--hover')).toBe(true)
            expect(row1.classList.contains('course-table-row--hover')).toBe(false)
            expect(freeCell.style.getPropertyValue('--course-table-free-band-top')).toBe('0px')
            expect(freeCell.style.getPropertyValue('--course-table-free-band-height')).toBe('70px')

            // Touch pointermove clears the band immediately.
            freeCell.dispatchEvent(new PointerEvent('pointermove', {
                bubbles: true, cancelable: true, pointerType: 'touch', clientY: 350,
            }))
            await flushPromises()
            expect(row0.classList.contains('course-table-row--hover')).toBe(false)
            expect(freeCell.style.getPropertyValue('--course-table-free-band-display')).toBe('')

            // Leaving the table clears both band and column hover.
            hoverPointer(freeCell, 'mouse', 350)
            await flushPromises()
            expect(freeCell.style.getPropertyValue('--course-table-free-band-display')).toBe('block')
            table.dispatchEvent(new PointerEvent('pointerleave', { pointerType: 'mouse' }))
            await flushPromises()
            expect(freeCell.style.getPropertyValue('--course-table-free-band-display')).toBe('')
            expect(row0.classList.contains('course-table-row--suppress-hover')).toBe(false)
            expect(wrapper.findAll('.course-table-row--hover')).toHaveLength(0)
            expect(highlightedColumns(wrapper)).toHaveLength(0)

            // Horizontal drag start clears an active row band.
            hoverPointer(studentRows[1].findAll('td')[0].element, 'mouse', 300)
            await flushPromises()
            expect(freeCell.style.getPropertyValue('--course-table-free-band-display')).toBe('block')
            const scroll = wrapper.get('.course-table-scroll').element as HTMLElement
            Object.defineProperties(scroll, {
                clientWidth: { value: 400 },
                scrollWidth: { value: 1200 },
                setPointerCapture: { value: vi.fn() },
            })
            studentRows[1].findAll('td')[0].element.dispatchEvent(new PointerEvent('pointerdown', {
                bubbles: true, cancelable: true, pointerId: 1, pointerType: 'mouse', button: 0, buttons: 1, clientX: 150, clientY: 300,
            }))
            scroll.dispatchEvent(new PointerEvent('pointermove', {
                bubbles: true, cancelable: true, pointerId: 1, pointerType: 'mouse', buttons: 1, clientX: 120, clientY: 300,
            }))
            await flushPromises()
            expect(freeCell.style.getPropertyValue('--course-table-free-band-display')).toBe('')
            expect(wrapper.findAll('.course-table-row--hover')).toHaveLength(0)
        } finally {
            wrapper.unmount()
            gamesGet.mockRestore()
        }
    })
})

describe('CourseTable personal work feedback', () => {
    it.each(['imported', 'manual', 'missing PDF'])('keeps the personal PDF and editable grading while treating %s feedback appropriately', async feedback => {
        const pinia = createTestingPinia({ createSpy: vi.fn })
        const date = { id: 1, date: '2026-10-02' }
        const student = { id: 999, user_id: 12, first_name: 'Ada', last_name: 'Alpha' }
        const importedComment = 'Ausführliche importierte Rückmeldung mit Kriterien und Einzelbegründungen.'
        const comment = feedback === 'manual' ? 'Manuell ergänzte persönliche Rückmeldung.' : importedComment
        const pdf = { student_id: 12, origin: 'evaluation_import', name: 'Auswertung_Alpha.pdf', sha256: 'b'.repeat(64) }
        const work = { id: 65, teaching_course_id: 18, title: 'E-Mails', type: 'A5', date_for_all_groups: date.date,
            is_group_work: false, groups: [{ student_ids: [12], points: [{ student_id: 12, points: 4.5 }],
                grades: [{ student_id: 12, grade: '4.5' }], comments: [{ student_id: 12, comment }] }],
            status: { assessment_json_imports: [{ student_id: 12, record: { comment: importedComment } }],
                evaluation_pdfs: feedback === 'missing PDF' ? [] : [pdf] } }
        useCourseStore(pinia).selected_course = { id: 18, students_info: [student], course_dates: [date] } as never
        const works = useCourseWorkStore(pinia)
        const wrapper = mount(CourseTable, { props: { view: 'entries' }, global: {
            plugins: [pinia], stubs: {
                ItsGridBox: { template: '<div><slot /></div>' }, WorkEvaluationImport: true, WorkAiExport: true,
                CourseStudentNotes: true, CourseStudentIndicators: true, CurriculumPdfPreview: true, ItsRichTextEditor: true,
                'v-tab': true, 'v-tabs': true, 'v-textarea': true, 'v-date-input': true,
                'v-list-subheader': true, 'v-divider': true, 'v-checkbox': true,
                'v-dialog': { props: ['modelValue'], template: '<div v-if="modelValue"><slot /></div>' },
            },
        } })
        try {
            await flushPromises()
            works.courseWorks = [work] as never
            useCourseStudentEntryStore(pinia).courseEntries = [{ id: 77, user_id: 12, date: date.date,
                type: 'A5', source: 'course_work', teaching_course_work_id: 65, grade: '4.5' }] as never
            await flushPromises()
            await wrapper.get('.course-table-entry-cell').trigger('click')
            await flushPromises()
            const card = wrapper.get('[data-testid="course-table-cell-entry-card-assessment-77"]')
            expect(card.get('.course-table-cell-entry-main-grade').text()).toBe('4.5')
            if (feedback === 'imported') {
                expect(card.find('.course-table-cell-entry-list-comment').exists()).toBe(false)
                expect(card.text()).not.toContain(importedComment)
            } else {
                expect(card.get('.course-table-cell-entry-list-comment').text()).toContain(comment)
            }
            if (feedback !== 'missing PDF') {
                expect(card.get('[href]').attributes('href')).toBe(`/api/admin/teaching/course_works/65/evaluations/${pdf.sha256}?inline=1`)
                expect(card.get('[href]').text()).toBe('Auswertung (PDF)')
            }
            await card.trigger('click')
            const editor = card.get('[data-testid="course-table-cell-work-comment-assessment-77"]')
            expect(editor.attributes('model-value')).toBe(comment)
            expect(card.find('[data-testid="course-table-cell-work-save-assessment-77"]').exists()).toBe(true)
            expect(works.courseWorks[0].groups[0].comments[0].comment).toBe(comment)
        } finally { wrapper.unmount() }
    })
})

describe('CourseTable hourly cancellation dialog', () => {
    it.each([
        ['2026-10-11', '2026-10-12T10:00:00Z', 'error'],
        ['2026-10-12', '2026-10-12T10:00:00Z', 'error'],
        ['2026-10-13', '2026-10-12T10:00:00Z', 'orange'],
        ['2026-10-13T00:00:00.000Z', '2026-10-12T10:00:00Z', 'orange'],
        ['2026-10-13', '2026-10-12T22:30:00Z', 'error'],
        ['2026-10-14', '2026-10-12T22:30:00Z', 'orange'],
        ['2026-02-30', '2026-02-01T10:00:00Z', 'error'],
        [null, '2026-10-12T10:00:00Z', 'error'],
    ])('colors the scheduled work day %s at %s in Vienna', (date, now, color) => {
        expect(scheduledWorkIconColor(date, new Date(now as string))).toBe(color)
    })

    function mountCancellationTable(cancelledHours: number[] = []) {
        const pinia = createTestingPinia({ createSpy: vi.fn })
        const date = { id: 1, date: '2026-10-12', hours: [5, 6], status: [], cancelled_hours: cancelledHours }
        const courses = useCourseStore(pinia)
        courses.selected_course = { id: 18, students_info: [], course_dates: [date] } as never
        courses.courses = [{ id: 18, course_dates: [{ ...date }] }] as never
        useSchoolHourStore(pinia).school_hours = [
            { hour: 5, from: '11:35:00', until: '12:25:00' },
            { hour: 6, from: '12:30:00', until: '13:20:00' },
        ] as never
        const dates = useCourseDateStore(pinia)
        const wrapper = mount(CourseTable, { props: { view: 'attendance' }, global: {
            plugins: [pinia], stubs: {
                ItsGridBox: { template: '<div><slot /></div>' }, CourseStudentNotes: true, CourseStudentIndicators: true,
                WorkEvaluationImport: true, CurriculumPdfPreview: true, ItsRichTextEditor: true,
                'v-tab': true, 'v-tabs': true, 'v-textarea': true, 'v-date-input': true, 'v-list-subheader': true,
                'v-divider': true, 'v-card-subtitle': true,
                'v-dialog': { props: ['modelValue', 'persistent'], template: '<div v-if="modelValue"><slot /></div>' },
                'v-checkbox': { props: ['modelValue', 'value', 'label', 'disabled'], emits: ['update:modelValue'],
                    template: `<label><input type="checkbox" :disabled="disabled" :checked="modelValue.includes(value)"
                        @change="$emit('update:modelValue', $event.target.checked ? [...modelValue, value] : modelValue.filter(hour => hour !== value))">{{ label }}</label>` },
            },
        } })
        return { wrapper, dates, courses, date }
    }

    it.each([[17, [5]], [24, [5, 6]], [428, [6]]])('offers WebUntis in the normal browser for course %s', async (courseId, hours) => {
        vi.stubGlobal('location', new URL(`http://localhost:8000/admin/teaching?panel=table&course=${courseId}`))
        let confirmTransfer = () => {}
        const post = vi.mocked(axios.post).mockImplementationOnce(() => new Promise(resolve => {
            confirmTransfer = () => resolve({ data: { ok: true } })
        }))
        const { wrapper, courses, dates, date } = mountCancellationTable()
        const table = wrapper.vm as { openContentDialog: (lesson: unknown) => void }
        const lesson = { ...date, hours, content: '<p>Entwurf</p>' }
        const saved = { ...lesson, content: '<p>Synthetischer Stoff</p>' }
        courses.selected_course = {
            id: courseId, school_id: 1, title: 'Beispielkurs', details_loaded: true, course_dates: [lesson],
        } as never
        vi.mocked(dates.update).mockResolvedValue(saved)
        vi.mocked(courses.index).mockImplementation(async () => {
            courses.selected_course = { ...courses.selected_course, details_loaded: false }
            return true
        })
        const notice = useNotificationStore()

        try {
            table.openContentDialog(lesson)
            await flushPromises()
            const dialog = wrapper.get('[data-testid="course-table-content-dialog"]')
            const actions = dialog.findAll('v-card-actions v-btn')
            expect(actions.map(action => action.text())).toEqual(['Abbrechen', 'Speichern', 'Speichern + Webuntis'])
            expect(actions[2].attributes('disabled')).toBe('false')
            await actions[2].trigger('click')
            await flushPromises()

            expect(dates.update).toHaveBeenCalledExactlyOnceWith({
                id: lesson.id, date: lesson.date, content: lesson.content,
            })
            expect(post).toHaveBeenCalledExactlyOnceWith(
                `/admin/teaching/course-dates/${lesson.id}/webuntis-stoff`, { savedContent: saved.content },
            )
            expect(courses.index).not.toHaveBeenCalled()
            expect(courses.selected_course?.details_loaded).toBe(true)
            expect(courses.selected_course?.course_dates[0].content).toBe(saved.content)
            expect(dialog.get('[role="status"]').text()).toContain('WebUntis wird aktualisiert.')
            expect(notice.notify).not.toHaveBeenCalled()

            confirmTransfer()
            await flushPromises()

            expect(wrapper.find('[data-testid="course-table-content-dialog"]').exists()).toBe(false)
            expect(notice.notify).toHaveBeenCalledExactlyOnceWith({
                type: 'success', message: 'Stoff in Schooltool und WebUntis gespeichert.',
            })
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it.each([
        { state: 'saved', edited: false },
        { state: 'saved', edited: true },
        { state: 'failed', edited: false },
    ])('hands off the queued WebUntis transfer and reports its confirmed result (%o)', async ({ state, edited }) => {
        vi.stubGlobal('location', new URL('https://schooltool.test/admin/teaching?panel=table&course=18'))
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })
        const { wrapper, dates, date } = mountCancellationTable()
        const table = wrapper.vm as unknown as {
            openContentDialog: (lesson: unknown) => void
            contentDialog: { content: string }
        }
        const notice = useNotificationStore()
        const operation = { id: 'synthetic-transfer', state: 'checking', message: 'Die WebUntis-Anmeldung wird geprüft.' }
        const statusUrl = `/admin/teaching/course-dates/${date.id}/webuntis-stoff`
        let status: Record<string, string> = { state: 'idle' }
        const get = vi.mocked(axios.get).mockImplementation(async (url) => ({ data: url === statusUrl ? status : null }))
        const post = vi.mocked(axios.post).mockResolvedValueOnce({ data: operation })
        const lesson = { ...date, content: '<p>Beispielstoff</p>' }
        vi.mocked(dates.update).mockResolvedValue(lesson)
        let detached = false

        try {
            table.openContentDialog(lesson)
            await flushPromises()
            const dialog = wrapper.get('[data-testid="course-table-content-dialog"]')
            status = operation
            await dialog.findAll('v-card-actions v-btn')[2].trigger('click')
            await flushPromises()
            expect(dialog.get('[role="status"]').text()).toContain(operation.message)
            expect(dialog.findAll('v-card-actions v-btn')[2].attributes('loading')).toBe('true')
            expect(notice.notify).not.toHaveBeenCalled()

            if (edited) table.contentDialog.content = '<p>Neuer ungespeicherter Text</p>'
            status = { ...operation, state: 'queued', message: 'Die Stoffübertragung ist eingereiht.' }
            await vi.advanceTimersByTimeAsync(1500)
            await flushPromises()

            expect(wrapper.find('[data-testid="course-table-content-dialog"]').exists()).toBe(edited)
            if (edited) {
                expect(notice.notify).not.toHaveBeenCalled()
            } else {
                expect(notice.notify).toHaveBeenCalledExactlyOnceWith({
                    type: 'info', message: 'In Schooltool gespeichert. WebUntis-Übertragung eingereiht.',
                })
                wrapper.unmount()
                detached = true
            }

            status = { ...operation, state, message: state === 'saved'
                ? 'Stoff in Schooltool und WebUntis gespeichert.' : 'WebUntis meldet einen Fehler.' }
            await vi.advanceTimersByTimeAsync(3000)
            await flushPromises()

            expect(notice.notify).toHaveBeenLastCalledWith(state === 'saved'
                ? { type: 'success', message: status.message }
                : { type: 'warning', message: 'In Schooltool gespeichert. WebUntis meldet einen Fehler.' })
            expect(notice.notify).toHaveBeenCalledTimes(edited ? 1 : 2)
            if (edited) expect(table.contentDialog.content).toBe('<p>Neuer ungespeicherter Text</p>')
        } finally {
            if (!detached) wrapper.unmount()
            get.mockReset()
            post.mockReset()
            vi.useRealTimers()
            vi.unstubAllGlobals()
        }
    })

    it('shows configured lesson start and end times in the date header and refreshes when times load', async () => {
        const { wrapper, courses } = mountCancellationTable([5])
        const date = (courses.selected_course as any).course_dates[0]
        try {
            await flushPromises()
            const header = wrapper.get('[data-testid="course-date-cancellation-1"]')
            expect(header.get('.course-table-date-hours').text()).toBe('5., 6.')
            expect(header.get('.course-table-date-time').text()).toBe('11:35–13:20')

            date.hours = [6, 5, 6]
            await flushPromises()
            expect(header.get('.course-table-date-time').text()).toBe('11:35–13:20')

            useSchoolHourStore().school_hours = [{ hour: 5, from: '11:35:00', until: '12:25:00' }] as never
            await flushPromises()
            expect(header.find('.course-table-date-time').exists()).toBe(false)

            useSchoolHourStore().school_hours = [
                { hour: 5, from: '11:40:00', until: '12:30:00' },
                { hour: 6, from: '12:35:00', until: '13:25:00' },
            ] as never
            await flushPromises()
            expect(header.get('.course-table-date-time').text()).toBe('11:40–13:25')

            date.hours = [5]
            await flushPromises()
            expect(header.get('.course-table-date-hours').text()).toBe('5. Stunde')
            expect(header.get('.course-table-date-time').text()).toBe('11:40–12:30')

            date.hours = []
            await flushPromises()
            expect(header.find('.course-table-date-time').exists()).toBe(false)
        } finally { wrapper.unmount() }
    })

    it('shows the compact date and rounded attendance per student in both views', async () => {
        const { wrapper, courses } = mountCancellationTable()
        courses.selected_course = {
            id: 18,
            students_info: [
                ...Array.from({ length: 14 }, (_, index) => ({ id: index + 10, last_name: `Test ${index}` })),
                { id: 30, last_name: 'Abgemeldet', canceled_at: '2026-09-30' },
            ],
            course_dates: [
                { id: 1, date: '2026-09-15', hours: [10], attendance_checked: true,
                    attendance: { s_10: false, s_30: true, s_99: true } },
                { id: 2, date: '2026-09-15', hours: [11], attendance_checked: false, attendance: { s_10: false, s_11: true } },
                { id: 3, date: '2026-09-16', status: ['free'], attendance_checked: true },
                { id: 4, date: '2026-09-22', hours: [2], attendance_checked: true },
            ],
        } as never
        useSchoolHourStore().school_hours = [{ hour: 2, from: '08:40:00', until: '09:30:00' }] as never

        try {
            await wrapper.setData({ deadlineNow: Date.parse('2026-10-02T22:00:00Z') })
            await flushPromises()
            const dateHeaders = () => wrapper.findAll('.course-table-title-row th[data-course-date-key]')
            const studentHeader = wrapper.get('th[data-course-student-id="10"]')
            const studentPercentage = () => studentHeader.find('[title="Anwesenheit im gewählten Zeitraum"]')
            expect(studentPercentage().text()).toBe('33 %')

            const trigger = dateHeaders()[0].get('button[aria-label="Unterrichtsentfall bearbeiten"]')
            expect(trigger.get('.course-table-date-title').text()).toBe('Di, 15.9.')
            expect(trigger.get('.course-table-date-hours').text()).toBe('10. Stunde')
            expect(dateHeaders()[0].get('.course-table-date-attendance-summary [aria-hidden="true"]').text()).toBe('13/14')
            expect(dateHeaders()[0].get('.course-table-date-attendance-summary .d-sr-only').text()).toBe('13 von 14 anwesend')
            expect(dateHeaders()[1].get('.course-table-date-attendance-summary [aria-hidden="true"]').text()).toBe('Anw. offen')
            expect(dateHeaders()[2].find('.course-table-date-attendance-summary').exists()).toBe(false)
            const referenceCell = dateHeaders()[3]
            expect(referenceCell.get('.course-table-date-title').text()).toBe('Di, 22.9.')
            expect(referenceCell.get('.course-table-date-hours').text()).toBe('2. Stunde')
            expect(referenceCell.get('.course-table-date-time').text()).toBe('08:40–09:30')
            expect(referenceCell.get('.course-table-date-attendance-summary [aria-hidden="true"]').text()).toBe('14/14')
            expect(referenceCell.find('.course-table-date-completed').exists()).toBe(false)

            await wrapper.setProps({ view: 'entries' })
            expect(studentPercentage().text()).toBe('33 %')
            expect(dateHeaders()[0].get('.course-table-date-attendance-summary [aria-hidden="true"]').text()).toBe('13/14')

            useAdminStore().config = { user: { teaching_show_attendance: false } } as never
            await flushPromises()
            expect(studentPercentage().exists()).toBe(false)
            expect(wrapper.findAll('.course-table-date-attendance-summary')).toHaveLength(0)
        } finally {
            wrapper.unmount()
        }
    })

    it('shows open attendance from the start of the lesson date in Vienna and keeps available future counts', async () => {
        const { wrapper, courses } = mountCancellationTable()
        courses.selected_course = {
            id: 18,
            students_info: [{ id: 10, last_name: 'Test' }],
            course_dates: [
                { id: 1, date: '2026-10-02', attendance_checked: false },
                { id: 2, date: '2026-10-03', attendance_checked: false },
                { id: 3, date: '2026-10-03', attendance_checked: false, attendance: { s_10: true } },
            ],
        } as never

        try {
            const attendanceLabel = (id: number) => wrapper.find(
                `[data-course-date-key="course-date-${id}"] .course-table-date-attendance-summary [aria-hidden="true"]`,
            )
            await wrapper.setData({ deadlineNow: Date.parse('2026-10-02T21:59:59Z') })
            expect(attendanceLabel(1).text()).toBe('Anw. offen')
            expect(attendanceLabel(2).exists()).toBe(false)
            expect(attendanceLabel(3).text()).toBe('1/1')

            await wrapper.setData({ deadlineNow: Date.parse('2026-10-02T22:00:00Z') })
            expect(attendanceLabel(1).text()).toBe('Anw. offen')
            expect(attendanceLabel(2).text()).toBe('Anw. offen')
            expect(attendanceLabel(3).text()).toBe('1/1')
        } finally {
            wrapper.unmount()
        }
    })

    it('marks a documented past lesson with complete saved attendance in current and legacy formats', async () => {
        const { wrapper, courses } = mountCancellationTable()
        const students = Array.from({ length: 14 }, (_, index) => ({ id: index + 10, last_name: `Test ${index}` }))
        const lesson = { date: '2026-09-22', hours: [2], content: '<p>Gespeicherter Teststoff</p>' }
        const legacyAttendance = students.map(student => `att:s_${student.id}:1`)
        courses.selected_course = {
            id: 18,
            students_info: students,
            course_dates: [
                { ...lesson, id: 1, attendance_checked: false,
                    attendance: Object.fromEntries(students.map(student => [`s_${student.id}`, true])) },
                { ...lesson, id: 2, status: legacyAttendance },
                { ...lesson, id: 3, status: [...legacyAttendance.slice(0, -1), 'att:23:unknown'] },
                { ...lesson, id: 4, attendance_checked: false, attendance: {}, attendance_counts: { present: 14, absent: 0 } },
            ],
        } as never
        useSchoolHourStore().school_hours = [{ hour: 2, from: '08:40:00', until: '09:30:00' }] as never

        try {
            const dateHeaders = () => wrapper.findAll('.course-table-title-row th[data-course-date-key]')
            const label = (index: number) => dateHeaders()[index]
                .get('.course-table-date-attendance-summary [aria-hidden="true"]').text()
            const completed = (index: number) => dateHeaders()[index]
                .find('[role="img"][aria-label="Unterricht dokumentiert, Anwesenheit geprüft"]').exists()
            await wrapper.setData({ deadlineNow: Date.parse('2026-09-23T12:00:00Z') })
            await wrapper.setProps({ view: 'entries' })

            expect(dateHeaders()[0].get('.course-table-date-title').text()).toBe('Di, 22.9.')
            expect(dateHeaders()[0].get('.course-table-date-hours').text()).toBe('2. Stunde')
            expect(dateHeaders()[0].get('.course-table-date-time').text()).toBe('08:40–09:30')
            expect(wrapper.findAll('.course-table-content-cell')[0].text()).toContain('Gespeicherter Teststoff')
            expect([completed(0), completed(1), completed(2), completed(3)]).toEqual([true, true, false, false])
            expect([label(0), label(1), label(2), label(3)]).toEqual(['14/14', '14/14', 'Anw. offen', 'Anw. offen'])
        } finally {
            wrapper.unmount()
        }
    })

    it('marks future holidays and fully cancelled dates independently of attendance and content', async () => {
        const { wrapper, courses } = mountCancellationTable()
        courses.selected_course = {
            id: 18,
            students_info: [{ id: 10, last_name: 'Test' }],
            course_dates: [
                { id: 1, date: '2026-10-26', hours: [2], status: ['free'], free_reason: 'Ferien' },
                { id: 2, date: '2026-10-27', hours: [2], status: ['entfaellt'], cancelled_hours: [2] },
                { id: 3, date: '2026-10-28', hours: [2, 3], cancelled_hours: [2] },
                { id: 4, date: '2026-10-29', hours: [], free_reason: 'Ferien' },
            ],
        } as never

        try {
            await wrapper.setData({ deadlineNow: Date.parse('2026-10-23T12:00:00Z') })
            const completedDates = () => wrapper.findAll('.course-table-title-row .course-table-date-completed')
                .map(marker => [marker.element.closest('th')?.dataset.courseDateKey, marker.attributes('aria-label')])
            const expected = [['course-date-1', 'Unterrichtsfrei'], ['course-date-2', 'Unterricht entfällt']]
            expect(completedDates()).toEqual(expected)
            const webUntisDates = wrapper.findAll('.course-table-title-row [aria-label^="WebUntis · Anwesenheit:"]')
                .map(marker => marker.element.closest('th')?.dataset.courseDateKey)
            expect(webUntisDates).toEqual([])
            const attendanceLabels = wrapper.findAll('.course-table-date-attendance-summary [aria-hidden="true"]')
            expect(attendanceLabels.map(label => [label.element.closest('th')?.dataset.courseDateKey, label.text()]))
                .toEqual([['course-date-2', '-']])

            useAdminStore().config = { user: { teaching_show_attendance: false } } as never
            await flushPromises()
            expect(completedDates()).toEqual(expected)
        } finally {
            wrapper.unmount()
        }
    })

    it('shows the saved WebUntis attendance in the column header and the saved topic in the Stoff cell', async () => {
        const { wrapper, courses, date } = mountCancellationTable()
        courses.selected_course = {
            id: 18,
            students_info: [{ id: 10, last_name: 'Test' }],
            course_dates: [{
                ...date,
                attendance_checked: true,
                webuntis_topic_status: 'entered',
                webuntis_attendance_status: 'missing',
                webuntis_checked_at: '2026-10-12T15:00:00Z',
            }],
        } as never

        try {
            await wrapper.setData({ deadlineNow: Date.parse('2026-10-12T12:00:00Z') })
            await flushPromises()
            const dateHeader = wrapper.get('th[data-course-date-key="course-date-1"]')
            const attendanceLine = dateHeader.get('.course-table-date-attendance-line')
            expect(attendanceLine.get('.course-table-date-attendance-summary').text()).toContain('1/1')
            expect(attendanceLine.find('[role="img"][aria-label^="WebUntis · Anwesenheit: offen"]').exists()).toBe(true)
            expect(wrapper.find('.course-table-content-cell').exists()).toBe(false)

            await wrapper.setProps({ view: 'entries' })
            expect(wrapper.get('.course-table-content-cell').find('[role="img"][aria-label^="WebUntis · Stoff: eingetragen"]').exists())
                .toBe(true)
            expect(wrapper.find('[role="img"][aria-label^="WebUntis · Anwesenheit:"]').exists()).toBe(false)
        } finally {
            wrapper.unmount()
        }
    })

    it.each(['entries', 'attendance'] as const)('shows no WebUntis status for tomorrow in %s until midnight in Vienna', async (view) => {
        const { wrapper, courses, date } = mountCancellationTable()
        courses.selected_course = {
            id: 18,
            students_info: [{ id: 10, last_name: 'Test' }],
            course_dates: [{
                ...date,
                webuntis_topic_status: 'entered',
                webuntis_attendance_status: 'entered',
            }],
        } as never

        try {
            await wrapper.setProps({ view })
            await wrapper.setData({ deadlineNow: Date.parse('2026-10-11T21:59:59Z') })
            const icon = () => wrapper.find('[role="img"][aria-label^="WebUntis ·"]')
            expect(icon().exists()).toBe(false)

            await wrapper.setData({ deadlineNow: Date.parse('2026-10-11T22:00:00Z') })
            expect(icon().attributes('aria-label')).toContain(view === 'entries' ? 'Stoff: eingetragen' : 'Anwesenheit: eingetragen')
        } finally {
            wrapper.unmount()
        }
    })

    it('shows Entfallen in V4 only for whole cancelled or free dates, including their reason', async () => {
        const { wrapper, courses } = mountCancellationTable()
        try {
            courses.selected_course = {
                id: 18,
                students_info: [{ id: 10, last_name: 'Test' }],
                course_dates: [
                    { id: 1, date: '2026-10-19', hours: [5], attendance_checked: true },
                    { id: 2, date: '2026-10-20', hours: [5], status: ['entfaellt'], attendance_checked: true },
                    { id: 3, date: '2026-10-26', hours: [5], status: ['free'], free_reason: 'Ferien' },
                    { id: 4, date: '2026-10-27', hours: [5, 6], cancelled_hours: [5], attendance_checked: true },
                    { id: 5, date: '2026-10-28', hours: [5] },
                ],
            } as never
            await wrapper.setData({ deadlineNow: Date.parse('2026-10-23T12:00:00Z') })
            await wrapper.setProps({ v4Layout: true, view: 'entries' })
            const labels = () => wrapper.findAll('.course-table-date-attendance-summary [aria-hidden="true"]')
                .map(label => [label.element.closest('th')?.dataset.courseDateKey, label.text()])
            expect(labels()).toEqual([
                ['course-date-1', '1/1'], ['course-date-2', 'Entfallen'],
                ['course-date-3', 'Entfallen'], ['course-date-4', '1/1'],
            ])
            expect(wrapper.get('[data-course-date-key="course-date-3"] .course-table-date-attendance-summary')
                .attributes('title')).toBe('Entfallen – Ferien')

            useAdminStore().config = { user: { teaching_show_attendance: false } } as never
            await flushPromises()
            expect(labels()).toEqual([['course-date-2', 'Entfallen'], ['course-date-3', 'Entfallen']])
        } finally {
            wrapper.unmount()
        }
    })

    it('shows the accessible completion check for regular documented, checked dates after midnight in Vienna', async () => {
        const { wrapper, courses } = mountCancellationTable()
        const content = '<p>Beispielstoff</p>'
        courses.selected_course = {
            id: 18,
            students_info: [{ id: 10, last_name: 'Test' }],
            course_dates: [
                { id: 1, date: '2026-10-01', content, attendance_checked: false, attendance: {}, status: ['att_checked:1'] },
                { id: 2, date: '2026-10-01', content: '<p>&nbsp;</p>', attendance_checked: true },
                { id: 3, date: '2026-10-01', content, attendance_checked: true, attendance: { s_10: null } },
                { id: 4, date: '2026-10-02', content, status: ['att_checked:1'] },
                { id: 5, date: '2026-10-03', content, attendance_checked: true },
            ],
        } as never

        try {
            const completionMarkers = () => wrapper.findAll('[role="img"][aria-label="Unterricht dokumentiert, Anwesenheit geprüft"]')
            await wrapper.setData({ deadlineNow: Date.parse('2026-10-02T21:59:59Z') })
            expect(completionMarkers()).toHaveLength(0)
            expect(wrapper.get('[data-course-date-key="course-date-1"] .course-table-date-attendance-summary [aria-hidden="true"]').text())
                .toBe('Anw. offen')

            await wrapper.setData({ deadlineNow: Date.parse('2026-10-02T22:00:00Z') })
            expect(completionMarkers()).toHaveLength(1)
            expect(completionMarkers()[0].element.closest('th')?.dataset.courseDateKey).toBe('course-date-4')
            expect(completionMarkers()[0].attributes('icon')).toBe('mdi-check')
        } finally {
            wrapper.unmount()
        }
    })

    it.each([[[5]], [[6]], [[5, 6]]])('saves only the selected cancelled hours %j and updates the overview', async (hours) => {
        const { wrapper, dates, courses, date } = mountCancellationTable()
        try {
            await flushPromises()
            await wrapper.get('[data-testid="course-date-cancellation-1"]').trigger('click')
            expect(wrapper.get('[data-testid="course-date-cancellation-dialog"]').text()).toContain('11:35–12:25').toContain('12:30–13:20')
            for (const hour of hours) await wrapper.get(`[data-testid="cancelled-hour-${hour}"] input`).setValue(true)
            expect(date.cancelled_hours).toEqual([])
            vi.mocked(dates.updateStatus).mockResolvedValue({ ...date, cancelled_hours: hours, status: hours.length === 2 ? ['entfaellt'] : [] } as never)
            await wrapper.get('[data-testid="course-date-cancellation-save"]').trigger('click')
            await flushPromises()
            expect(dates.updateStatus).toHaveBeenCalledWith(1, { cancelled_hours: hours })
            expect((courses.selected_course as any).course_dates[0].cancelled_hours).toEqual(hours)
            expect((courses.courses[0] as any).course_dates[0].cancelled_hours).toEqual(hours)
            expect(wrapper.find('[data-testid="course-date-cancellation-dialog"]').exists()).toBe(false)
        } finally { wrapper.unmount() }
    })

    it('shows the saved selection and discards changes on cancel without writing', async () => {
        const { wrapper, dates, date } = mountCancellationTable([5])
        try {
            await flushPromises()
            await wrapper.get('[data-testid="course-date-cancellation-1"]').trigger('click')
            expect((wrapper.get('[data-testid="cancelled-hour-5"] input').element as HTMLInputElement).checked).toBe(true)
            await wrapper.get('[data-testid="cancelled-hour-6"] input').setValue(true)
            const cancel = wrapper.findAll('v-btn').find((button) => button.text() === 'Abbrechen')!
            await cancel.trigger('click')
            expect(dates.updateStatus).not.toHaveBeenCalled()
            expect(date.cancelled_hours).toEqual([5])
            await wrapper.get('[data-testid="course-date-cancellation-1"]').trigger('click')
            expect((wrapper.get('[data-testid="cancelled-hour-6"] input').element as HTMLInputElement).checked).toBe(false)
        } finally { wrapper.unmount() }
    })

    it('keeps the selection open when saving fails', async () => {
        const { wrapper, dates } = mountCancellationTable()
        try {
            await flushPromises()
            await wrapper.get('[data-testid="course-date-cancellation-1"]').trigger('click')
            await wrapper.get('[data-testid="cancelled-hour-5"] input').setValue(true)
            vi.mocked(dates.updateStatus).mockResolvedValue(false)
            await wrapper.get('[data-testid="course-date-cancellation-save"]').trigger('click')
            await flushPromises()
            expect(wrapper.get('[role="alert"]').text()).toContain('nicht gespeichert')
            expect((wrapper.get('[data-testid="cancelled-hour-5"] input').element as HTMLInputElement).checked).toBe(true)
        } finally { wrapper.unmount() }
    })
})

describe('CourseTable evaluation PDF links', () => {
    it('shows only pending personal evaluations and suppresses shared submission and dispatch icons', async () => {
        const pinia = createTestingPinia({ createSpy: vi.fn })
        const date = { id: 1, date: '2026-10-06' }
        useCourseStore(pinia).selected_course = { id: 18,
            students_info: [{ id: 999, user_id: 12 }, { id: 998, user_id: 13 }], course_dates: [date] } as never
        const log = { origin: 'dispatch_import', purpose: 'tasks', sha256: 'b'.repeat(64) }
        const work = { id: 65, teaching_course_id: 18, type: 'A5', title: 'Abgabe', date_for_all_groups: date.date,
            is_group_work: true, groups: [{ student_ids: [12, 13], date: date.date, grade: '0' }], status: {
                dispatch_logs: [log], dispatch_notifications: [{ student_id: 12, origin: 'dispatch_import',
                    purpose: 'tasks', log_sha256: log.sha256, sent_at: '2026-10-01T10:00:00Z' }],
                assessment_json_imports: [{ student_id: 12, exercise_id: 'exercise-65', participant_id: 'person-12',
                    record_checksum: 'a'.repeat(64), record: { participant_id: 'person-12', record_checksum: 'a'.repeat(64),
                        submission_state: 'received', evaluation_state: 'open', total_minor: null } }],
            } }
        const wrapper = mount(CourseTable, { props: { view: 'entries' }, global: { plugins: [pinia], stubs: {
            WorkEvaluationImport: true, ItsGridBox: { template: '<div><slot /></div>' },
            CourseStudentNotes: true, CourseStudentIndicators: true, CurriculumPdfPreview: true, ItsRichTextEditor: true,
            'v-tab': true, 'v-tabs': true, 'v-textarea': true, 'v-date-input': true,
            'v-list-subheader': true, 'v-divider': true, 'v-checkbox': true,
        } } })
        try {
            await flushPromises()
            useCourseWorkStore(pinia).courseWorks = [work] as never
            useCourseStudentEntryStore(pinia).courseEntries = [12, 13].map(userId => ({
                id: userId, user_id: userId, date: date.date, type: 'A5', source: 'course_work',
                teaching_course_work_id: 65, grade: 'NA',
            })) as never
            await flushPromises()
            const cells = wrapper.findAll('.course-table-entry-cell')
            expect(cells).toHaveLength(2)
            const received = cells.find(cell => cell.find('[data-work-status="evaluation"]').exists())!
            expect(received.get('[data-work-status="evaluation"]').attributes('color')).toBe('orange-darken-2')
            expect(received.text()).toContain('Bewertung noch offen')
            expect(received.findAll('[icon="mdi-file-send-outline"]')).toHaveLength(0)
            expect(received.findAll('[data-work-status], [data-submission-state]').map(icon =>
                icon.attributes('data-work-status') || 'download')).toEqual(['evaluation'])
            expect(cells.flatMap(cell => cell.findAll('[data-submission-state]'))).toHaveLength(0)
            expect(wrapper.find('.course-table-work-summary [data-workflow-stage="collection"]').exists()).toBe(false)
            expect(received.findAll('v-tooltip')).toHaveLength(1)
            expect(received.findAll('[aria-label][title]')).toHaveLength(0)
            useCourseWorkStore(pinia).courseWorks = [{ ...work, status: { ...work.status, assessment_json_imports: [] } }] as never
            await flushPromises()
            expect(wrapper.findAll('[data-submission-state="received"]')).toHaveLength(0)
            expect(received.findAll('[icon="mdi-file-send-outline"]')).toHaveLength(0)
        } finally { wrapper.unmount() }
    })
    it.each([
        ['2026-07-01', '12:00', '2026-07-01T10:00:00Z', false],
        ['2026-07-01', '12:00', '2026-07-01T10:00:01Z', true],
        ['2026-12-01', '12:00', '2026-12-01T10:59:59Z', false],
        ['2026-12-01', '12:00', '2026-12-01T11:00:01Z', true],
        ['2026-10-25', '02:30', '2026-10-25T00:45:00Z', false],
        ['2026-10-25', '02:30', '2026-10-25T01:30:01Z', true],
        ['2026-03-29', '02:30', '2026-03-29T02:00:00Z', false],
        ['2026-07-01', null, '2026-07-01T21:59:59Z', false],
        ['2026-07-01', null, '2026-07-01T22:00:00Z', true],
        ['2026-02-30', '12:00', '2026-03-01T12:00:00Z', false],
        [null, '12:00', '2026-07-01T12:00:00Z', false],
        ['2026-07-01', '25:00', '2026-07-01T12:00:00Z', false],
    ])('checks Vienna deadline %s %s at %s without inventing missing times', (date, time, now, expired) => {
        expect(workDeadlineExpired({ finish_until_date: date, finish_until_time: time }, Date.parse(now as string))).toBe(expired)
    })

    it('refreshes the actual card when the deadline passes and never infers a submission review from receipts or dispatch', async () => {
        vi.useFakeTimers({ toFake: ['Date', 'setInterval', 'clearInterval'] })
        vi.setSystemTime(new Date('2026-10-07T09:59:59Z'))
        const pinia = createTestingPinia({ createSpy: vi.fn })
        const date = { id: 1, date: '2026-10-06' }
        useCourseStore(pinia).selected_course = { id: 18, students_info: [{ id: 999, user_id: 12 }], course_dates: [date] } as never
        const work = { id: 65, teaching_course_id: 18, type: 'A5', title: 'E-Mail', date_for_all_groups: date.date,
            finish_until_date: '2026-10-07', finish_until_time: '12:00', is_group_work: false,
            groups: [{ student_ids: [12], points: [{ student_id: 12, points: 5 }] }],
            status: { assessment_json_imports: [{ student_id: 12, record: { evaluation_state: 'complete', email_collected_at: '2026-10-07T10:01:00Z' } }],
                folder_imported_at: '2026-10-07T10:02:00Z' } }
        const wrapper = mount(CourseTable, { props: { view: 'entries' }, global: { plugins: [pinia], stubs: { WorkEvaluationImport: true, ItsGridBox: { template: '<div><slot /></div>' }, CourseStudentNotes: true, CourseStudentIndicators: true, CurriculumPdfPreview: true, ItsRichTextEditor: true, 'v-tab': true, 'v-tabs': true, 'v-textarea': true, 'v-date-input': true, 'v-list-subheader': true, 'v-divider': true, 'v-checkbox': true } } })
        try {
            await flushPromises()
            useCourseWorkStore(pinia).courseWorks = [work] as never
            await flushPromises()
            expect(wrapper.get('.course-table-work-summary').text()).not.toContain('abgelaufen')
            vi.advanceTimersByTime(15000)
            await wrapper.vm.$nextTick()
            const card = wrapper.get('.course-table-work-summary')
            expect(card.text()).not.toContain('Abgabefrist').not.toContain('Beurteilung abgeschlossen')
            expect(workCardTooltip(card)).toContain('Abgabefrist: 07.10. 12:00 (abgelaufen)')
            expect(card.text()).not.toContain('Arbeit abgeschlossen')
            expect(workCardTooltip(card)).not.toContain('Abgabeprüfung nicht bestätigt').not.toContain('Abgabeprüfung abgeschlossen')
            useCourseWorkStore(pinia).courseWorks = [{ ...work, submission_check_status: { complete: true, checked_at: '2026-10-07T10:00:01Z', student_ids: [12], deadline_date: '2026-10-07', deadline_time: '12:00' } }] as never
            await flushPromises()
            expect(workCardTooltip(card)).toContain('Abgabeprüfung abgeschlossen').not.toContain('Arbeit abgeschlossen')
            useCourseWorkStore(pinia).courseWorks = [{ ...work, submission_check_status: { complete: true, student_ids: [12], deadline_date: '2026-10-07', deadline_time: '12:01' } }] as never
            await flushPromises()
            expect(workCardTooltip(card)).not.toContain('Abgabeprüfung abgeschlossen')
            useCourseWorkStore(pinia).courseWorks = [{ ...work, submission_check_status: { complete: true, student_ids: [12, 99], deadline_date: '2026-10-07', deadline_time: '12:00' } }] as never
            await flushPromises()
            expect(workCardTooltip(card)).not.toContain('Abgabeprüfung abgeschlossen')
            useCourseWorkStore(pinia).courseWorks = [{ ...work, submission_check_status: { complete: true, checked_at: '2026-10-07T10:00:01Z', student_ids: [12], deadline_date: '2026-10-07', deadline_time: '12:00' }, status: { assessment_json_imports: [{ student_id: 12, record: { evaluation_state: 'open' } }] } }] as never
            await flushPromises()
            expect(workCardTooltip(card)).not.toContain('Beurteilung abgeschlossen')
            expect(workCardTooltip(card)).toContain('Abgabeprüfung abgeschlossen').not.toContain('Arbeit abgeschlossen')
        } finally { wrapper.unmount(); vi.useRealTimers() }
    })

    it('outlines todays Vienna date or the next future date across the full column', () => {
        const methods = (CourseTable as any).methods
        const dates = [{ id: 1, date: '2026-10-06' }, { id: 2, date: '2026-10-07' }, { id: 3, date: '2026-10-14' }]
        const context: any = { sortedCourseDates: dates, normalizeDateKey: methods.normalizeDateKey,
            dateKey: methods.dateKey, isFreeCourseDate: methods.isFreeCourseDate }
        expect(methods.targetOutlinedCourseDate.call(context, new Date('2026-10-06T22:30:00Z'))).toEqual(dates[1])
        expect(methods.targetOutlinedCourseDate.call(context, new Date('2026-10-08T10:00:00Z'))).toEqual(dates[2])
        expect(methods.targetOutlinedCourseDate.call({ ...context, sortedCourseDates: [dates[0], dates[2]] }, new Date('2026-10-07T10:00:00Z'))).toEqual(dates[2])
        expect(methods.targetOutlinedCourseDate.call(context, new Date('2026-10-01T10:00:00Z'))).toEqual(dates[0])
        expect(methods.targetOutlinedCourseDate.call(context, new Date('2026-10-15T10:00:00Z'))).toBeNull()
        expect(methods.targetOutlinedCourseDate.call({ ...context, sortedCourseDates: [] }, new Date('2026-10-08T10:00:00Z'))).toBeNull()
        context.outlinedCourseDateKey = dates[1].date
        context.courseDateColumnMarkingColor = () => 'red'
        expect(methods.courseDateColumnMarkingClass.call(context, dates[1])).toBe('course-table-column--marked-red course-table-column--current')
        expect(methods.courseDateColumnMarkingClass.call(context, dates[0])).toBe('course-table-column--marked-red')
    })

    it.each([
        { now: '2026-10-06T21:59:59Z', expectedId: 6 },
        { now: '2026-10-06T22:00:00Z', expectedId: 7 },
        { now: '2026-12-06T22:59:59Z', expectedId: 16 },
        { now: '2026-12-06T23:00:00Z', expectedId: 17 },
    ])('selects the nearest teaching date in either date order at Vienna midnight: $now', ({ now, expectedId }) => {
        const methods = (CourseTable as any).methods
        const dates = [
            { id: 6, date: '2026-10-06T12:00:00' }, { id: 7, date: '2026-10-07' },
            { id: 16, date: '2026-12-06' }, { id: 17, date: '2026-12-07' },
        ]
        const context = { sortedCourseDates: dates, normalizeDateKey: methods.normalizeDateKey,
            dateKey: methods.dateKey, isFreeCourseDate: methods.isFreeCourseDate }

        expect(methods.targetOutlinedCourseDate.call(context, new Date(now))?.id).toBe(expectedId)
        expect(methods.targetOutlinedCourseDate.call({ ...context, sortedCourseDates: [...dates].reverse() }, new Date(now))?.id).toBe(expectedId)
        expect(context.sortedCourseDates).toEqual(dates)
    })

    it('skips free, fully cancelled and invalid dates when choosing the next teaching day', () => {
        const methods = (CourseTable as any).methods
        const nextDate = { id: 4, date: '2026-10-14', hours: [1, 2] }
        const context = { sortedCourseDates: [
            { id: 1, date: '2026-10-07', status: ['free'] },
            { id: 2, date: '2026-10-08', status: ['entfaellt'] },
            { id: 3, date: 'invalid' }, nextDate,
        ], normalizeDateKey: methods.normalizeDateKey, dateKey: methods.dateKey, isFreeCourseDate: methods.isFreeCourseDate }

        expect(methods.targetOutlinedCourseDate.call(context, new Date('2026-10-07T10:00:00Z'))).toEqual(nextDate)
        expect(methods.targetOutlinedCourseDate.call({ ...context, sortedCourseDates: context.sortedCourseDates.slice(0, 3) }, new Date('2026-10-07T10:00:00Z'))).toBeNull()
    })

    it('shows collected and completed times beside independent dispatch rows in Vienna summer and winter time', async () => {
        expect(assessmentTimeText('2026-07-01T22:30:00Z')).toBe('02.07.2026, 00:30 Uhr')
        expect(assessmentTimeText('2026-12-01T22:30:00.123456Z')).toBe('01.12.2026, 23:30 Uhr')
        expect(assessmentTimeText(null)).toBe('Zeitpunkt unbekannt')
        expect(assessmentCompletionText('2026-07-01T22:30:00Z', 'open')).toBe('noch offen')
        expect(assessmentCompletionText(null, 'partial')).toBe('noch nicht abgeschlossen (teilweise beurteilt)')
        const old = { evaluation_state: 'complete', evaluation_completed_at: '2026-07-01T22:30:00Z' }
        const work = { id: 65, status: { assessment_json_imports: [{ student_id: 12, record: {
            evaluation_state: 'open', email_collected_at: '2026-07-01T22:30:00Z', evaluation_completed_at: null,
        }, history: [{ record: old }] }, { student_id: 99, record: old }] } }
        expect(currentAssessmentRecord(work, 12)?.evaluation_state).toBe('open')
        const wrapper = mount(WorkDispatchStatus, { props: { work, studentId: 12, showResultTime: true }, global: { stubs: { 'v-icon': true } } })
        expect(wrapper.text()).toContain('Kein bestätigter Aufgabenversand.')
        expect(wrapper.text()).toContain('Keine bestätigte Ergebnisbenachrichtigung.')
        expect(wrapper.text()).toContain('Abgabe eingesammelt: 02.07.2026, 00:30 Uhr')
        expect(wrapper.text()).toContain('Beurteilung abgeschlossen: noch offen')
        expect(wrapper.text()).not.toContain('Beurteilung abgeschlossen: 02.07.')
        await wrapper.setProps({ compact: true })
        expect(wrapper.text()).not.toContain('Abgabe eingesammelt')
        wrapper.unmount()
    })
    it('extracts only verified incorrect question rows and rejects incomplete or unrelated PDF text', () => {
        expect(assessmentWrongQuestions('Multiple-Choice-Korrektur Ergebnis: 8 richtig; 2 falsch. 8 · Katalog 40 Fehler 10 · Katalog 37 Fehler')).toEqual([8, 10])
        expect(assessmentWrongQuestions('Multiple-Choice-Korrektur Ergebnis: 2 falsch. 8 · Katalog 40 Fehler')).toBeNull()
        expect(assessmentWrongQuestions('Katalog 40 Frage 8')).toBeNull()
    })

    it('reads the matching personal PDF once and shares exact MC questions between list and hover without changing comments', async () => {
        const methods = (CourseTable as any).methods
        const bytes = new TextEncoder().encode('owned fake PDF')
        const sha256 = createHash('sha256').update(bytes).digest('hex')
        const get = vi.spyOn(axios, 'get').mockResolvedValue({ data: bytes.buffer })
        const destroy = vi.fn()
        const getDocument = vi.fn().mockReturnValue({ promise: Promise.resolve({ numPages: 1, destroy,
            getPage: vi.fn().mockResolvedValue({ getTextContent: vi.fn().mockResolvedValue({ items: [{ str: 'Multiple-Choice-Korrektur Ergebnis: 8 richtig; 2 falsch. 8 · Katalog 40 Fehler 10 · Katalog 37 Fehler' }] }) }) }) })
        vi.doMock('pdfjs-dist', () => ({ getDocument, GlobalWorkerOptions: {} }))
        vi.stubGlobal('crypto', webcrypto)
        const comment = 'Multiple-Choice-PDF: 1,6 / 2,0 Punkte. Falsche Antworten unten erläutert.'
        const work = { id: 65, status: { evaluation_pdfs: [{ student_id: 12, origin: 'evaluation_import', sha256 }] } }
        const ctx: any = { ...methods, assessmentQuestionDetails: {}, assessmentQuestionRequests: {}, registeredEntryStudentId: 12,
            courseWorkForCellEntry: () => work, courseWorkEntryStudentComment: () => comment, courseWorkEntryStudentGrade: () => '1.6' }
        try {
            await ctx.loadAssessmentQuestionDetails(work, 12)
            await ctx.loadAssessmentQuestionDetails(work, 12)
            expect(get).toHaveBeenCalledTimes(1)
            expect(get.mock.calls[0][0]).toContain(`/65/evaluations/${sha256}`)
            expect(ctx.cellEntryListComment({ source: 'course_work' })).toBe('Multiple-Choice-PDF −0,40 Punkte: Fragen 8, 10 falsch')
            expect(ctx.compactWorkAssessmentComment(work, 12, comment, '1.6')).toBe(ctx.cellEntryListComment({ source: 'course_work' }))
            expect(ctx.compactWorkAssessmentComment(work, 99, comment, '1.6')).not.toContain('Fragen 8, 10')
            await ctx.loadAssessmentQuestionDetails({ ...work, status: { evaluation_pdfs: [{ student_id: 12, origin: 'evaluation_import', sha256: 'b'.repeat(64) }] } }, 12)
            expect(getDocument).toHaveBeenCalledTimes(1)
            expect(destroy).toHaveBeenCalledTimes(1)
            expect(ctx.courseWorkEntryStudentComment()).toBe(comment)
        } finally { get.mockRestore(); vi.doUnmock('pdfjs-dist'); vi.unstubAllGlobals() }
    })

    it('shows the last successful import in work tooltips and distinguishes older imports from no import', async () => {
        const pinia = createTestingPinia({ createSpy: vi.fn })
        const date = { id: 1, date: '2026-10-06' }
        useCourseStore(pinia).selected_course = { id: 18, students_info: [{ id: 999, user_id: 12, first_name: 'Ada', last_name: 'Alpha' }], course_dates: [date] } as never
        const statuses = [
            { folder_imported_at: '2026-10-06T06:30:00Z', folder_import_sources: { 'beurteilungen/test.md': 'hash' } },
            { folder_import_sources: { 'beurteilungen/test.md': 'hash' } },
            {},
        ]
        const works = statuses.map((status, index) => ({
            id: 65 + index, teaching_course_id: 18, type: 'A5', title: `E-Mail ${index + 1}`,
            date_for_all_groups: date.date, is_group_work: false, groups: [{ student_ids: [12] }], status,
        }))
        const wrapper = mount(CourseTable, { props: { view: 'entries' }, global: { plugins: [pinia], stubs: { WorkEvaluationImport: true, ItsGridBox: { template: '<div><slot /></div>' }, CourseStudentNotes: true, CourseStudentIndicators: true, CurriculumPdfPreview: true, ItsRichTextEditor: true, 'v-tab': true, 'v-tabs': true, 'v-textarea': true, 'v-date-input': true, 'v-list-subheader': true, 'v-divider': true, 'v-checkbox': true } } })
        try {
            await flushPromises()
            useCourseWorkStore(pinia).courseWorks = works as never
            await flushPromises()
            const cards = wrapper.findAll('.course-table-work-summary')
            expect(cards).toHaveLength(3)
            expect(cards[0].text()).not.toContain('08:30')
            expect(workCardTooltip(cards[0])).toContain('Zuletzt importiert: 06.10.2026 um 08:30 Uhr')
            expect(workCardTooltip(cards[1])).toContain('Datum unbekannt')
            expect(workCardTooltip(cards[2])).not.toContain('importiert')
            expect(cards[0].get('.course-table-work-summary-count span').text()).toBe('0/1')
            useCourseWorkStore(pinia).courseWorks = [{ ...works[0], groups: [{ student_ids: [12], points: [{ student_id: 12, points: 0 }] }] }] as never
            await flushPromises()
            expect(wrapper.get('.course-table-work-summary-count span').text()).toBe('1')
            expect(wrapper.find('.course-table-work-summary-progress').exists()).toBe(false)
        } finally { wrapper.unmount() }
    })

    it('counts current active expected students and completed saved grades independently of import receipts', () => {
        const methods = (CourseTable as any).methods
        const ctx = { ...methods, sortedSelectedStudents: [{ id: 999, user_id: 12 }, { id: 998, user_id: 13 }, { id: 997, user_id: 14 }] }
        const work = { is_group_work: false, status: { assessment_json_imports: [{ student_id: 14, record: { evaluation_state: 'complete' } }] }, groups: [
            { student_ids: [12, 13, 90], grades: [{ student_id: 12, grade: '4.75' }, { student_id: 13, grade: 'NA' }, { student_id: 90, grade: '5' }] },
        ] }
        expect(ctx.workCompletionCounts(work)).toEqual({ completed: 1, open: 2 })
        expect(ctx.workCompletionCounts({ is_group_work: false, groups: [] })).toEqual({ completed: 0, open: 3 })
        expect(ctx.workCompletionCounts({ is_group_work: true, groups: [{ student_ids: [12, 13], grade: '2' }] })).toEqual({ completed: 2, open: 0 })
        expect(ctx.workCompletionCounts({ is_group_work: true, groups: [{ student_ids: [12, 13], grade: '2', use_individual_grades: true, grades: { 12: '1', 13: '' } }] })).toEqual({ completed: 1, open: 1 })
    })

    it('shows shared states with the count and folder link in work card headers and omits matching student symbols after import', async () => {
        const pinia = createTestingPinia({ createSpy: vi.fn })
        const date = { id: 1, date: '2026-10-02' }
        useCourseStore(pinia).selected_course = { id: 18, students_info: [{ id: 999, user_id: 12, first_name: 'Ada', last_name: 'Alpha' }], course_dates: [date] } as never
        const logs = ['tasks', 'results'].map((purpose, index) => ({ purpose, origin: 'dispatch_import', sha256: String(index).repeat(64) }))
        const notice = (purpose: string, studentId: number | null = 12) => ({ purpose, student_id: studentId, origin: 'dispatch_import', sent_at: '2026-10-04T00:15:39Z', log_sha256: logs.find(log => log.purpose === purpose)!.sha256 })
        const works = [[], ['tasks'], ['results'], ['tasks', 'results'], [], []].map((purposes, index) => ({
            id: 65 + index, teaching_course_id: 18, type: 'EM', title: `E-Mails ${index + 1}`,
            date_for_all_groups: date.date, finish_until_date: date.date, is_group_work: false, groups: [{ student_ids: [12] }],
            status: { dispatch_logs: logs, dispatch_notifications: purposes.map(purpose => notice(purpose)), dispatch_attempts: [] as any[] },
        }))
        works[4].status.dispatch_attempts = [{ ...notice('tasks'), mode: 'test' }]
        works[5].status.dispatch_notifications = [notice('results', null)]
        useAdminStore(pinia).config = { user: { id: 7 } } as never
        works.forEach(work => workDropboxStates.set(`7:18:${work.id}`, { folder: { id: `id:folder-${work.id}`, name: work.title } }))
        const wrapper = mount(CourseTable, { props: { view: 'entries' }, global: { plugins: [pinia], stubs: { WorkEvaluationImport: true, ItsGridBox: { template: '<div><slot /></div>' }, CourseStudentNotes: true, CourseStudentIndicators: true, CurriculumPdfPreview: true, ItsRichTextEditor: true, 'v-tab': true, 'v-tabs': true, 'v-textarea': true, 'v-date-input': true, 'v-list-subheader': true, 'v-divider': true, 'v-checkbox': true } } })
        try {
            await flushPromises()
            useCourseWorkStore(pinia).courseWorks = works as never
            useCourseStudentEntryStore(pinia).courseEntries = works.map(work => ({
                id: work.id, user_id: 12, date: date.date, type: work.type, source: 'course_work',
                teaching_course_work_id: work.id, grade: 'NA',
            })) as never
            await flushPromises()
            for (const card of wrapper.findAll('.course-table-work-summary')) {
                const header = card.get('.course-table-work-summary-meta')
                expect(header.get('.course-table-work-summary-count').attributes('aria-label')).toMatch(/^(1 Schüler:innen|0 von 1 Leistungen erledigt; 1 offen\.)$/)
                expect(header.findComponent({ name: 'WorkFolderStatus' }).exists()).toBe(false)
                expect(header.findComponent(WorkDispatchStatus).exists()).toBe(false)
                expect(card.findAll('[data-workflow-stage], [data-work-status], [data-submission-state]')).toHaveLength(0)
            }
            expect(wrapper.findAll('.course-table-work-summary')).toHaveLength(6)
            const studentStatuses = wrapper.findAll('.course-table-entry-cell-performance [data-work-status="tasks"]')
            expect(studentStatuses).toHaveLength(0)
            await (wrapper.vm as any).evaluationImported({ ...works[0], status: { ...works[0].status, dispatch_notifications: [notice('tasks'), notice('results')] } })
            await flushPromises()
            expect(wrapper.findAll('.course-table-work-summary-meta').every(header => !header.findComponent(WorkDispatchStatus).exists())).toBe(true)
            expect(wrapper.findAll('.course-table-entry-cell-performance [data-work-status="tasks"]')).toHaveLength(0)
            useCourseWorkStore(pinia).courseWorks = works.map(work => ({ ...work, automation_enabled: false })) as never
            await flushPromises()
            expect(wrapper.findAll('.course-table-work-summary').map(card => card.get('[aria-label^="Status: Manuell"]').text()))
                .toEqual(Array(6).fill('Manuell offen'))
            expect(wrapper.findAll('.course-table-work-summary-meta').every(header => !header.findComponent({ name: 'WorkFolderStatus' }).exists())).toBe(true)
            expect(wrapper.findAll('.course-table-entry-cell-performance [data-work-status]')).toHaveLength(0)
            expect(wrapper.findAll('.course-table-entry-cell-performance')).toHaveLength(6)
            useCourseWorkStore(pinia).courseWorks = works as never
            await flushPromises()
            expect(wrapper.findAll('.course-table-entry-cell-performance [data-work-status="tasks"]')).toHaveLength(0)
        } finally { wrapper.unmount() }
    })

    it('shows the overall report in the work dialog and only the selected student report in the entry dialog', async () => {
        const pinia = createTestingPinia({ createSpy: vi.fn })
        clearWorkDropboxStates()
        useAdminStore(pinia).config = { user: { id: 7 } } as never
        workDropboxStates.set('7:18:65', { module_link: { folder: { id: 'id:module' } }, folder: null, can_quick_import: false })
        const courseDate = { id: 1, date: '2026-10-02' }
        const student = { id: 999, user_id: 12, first_name: 'Ada', last_name: 'Alpha' }
        useCourseStore(pinia).selected_course = {
            id: 18, students_info: [student], course_dates: [courseDate],
        } as never
        const overall = { student_id: null, name: 'Gesamtübersicht.pdf', sha256: 'a'.repeat(64), origin: 'evaluation_import' }
        const personal = { student_id: 12, name: 'Beurteilung_Alpha_Ada.pdf', sha256: 'b'.repeat(64), origin: 'evaluation_import' }
        const foreign = { ...personal, student_id: 13, sha256: 'c'.repeat(64) }
        const dispatchLog = { name: 'Versandprotokoll.txt', sha256: 'e'.repeat(64), origin: 'dispatch_import' }
        const taskLog = { ...dispatchLog, sha256: 'f'.repeat(64), purpose: 'tasks' }
        const openImport = vi.fn()
        const work = {
            id: 65, teaching_course_id: '18', title: 'Übung: E-Mails', type: 'EM',
            date_for_all_groups: courseDate.date, finish_until_date: courseDate.date,
            is_group_work: false, groups: [{ student_ids: [12], points: 4.5 }],
            status: {
                evaluation_pdfs: [overall, personal, foreign], dispatch_logs: [dispatchLog, taskLog],
                dispatch_notifications: [{ student_id: 12, origin: 'dispatch_import', sent_at: '2026-10-04T00:15:39Z', log_sha256: dispatchLog.sha256 }],
                dispatch_attempts: [{ student_id: 12, origin: 'dispatch_import', sent_at: '2026-10-02T15:02:40Z', log_sha256: taskLog.sha256, purpose: 'tasks', mode: 'test' }],
            },
        }
        const wrapper = mount(CourseTable, {
            props: { view: 'entries' },
            global: {
                plugins: [pinia],
                stubs: {
                    WorkEvaluationImport: { template: '<div />', methods: { openImport } },
                    'v-tab': true, 'v-tabs': true,
                    'v-textarea': true, 'v-date-input': true, 'v-list-subheader': true,
                    'v-divider': true, 'v-checkbox': true,
                    CourseStudentNotes: true, CourseStudentIndicators: true,
                    ItsRichTextEditor: true, CurriculumPdfPreview: true,
                    ItsGridBox: { template: '<div><slot /></div>' },
                },
            },
        })
        try {
            await flushPromises()
            const vm = wrapper.vm as any
            const workStore = useCourseWorkStore(pinia)
            workStore.courseWorks = [work] as never
            useCourseStudentEntryStore(pinia).courseEntries = [{
                id: 77, user_id: 12, date: courseDate.date, type: 'EM',
                source: 'course_work', teaching_course_work_id: 65, grade: '4.5',
            }] as never
            await flushPromises()
            const cell = wrapper.get('.course-table-entry-cell')
            expect(cell.findAll('v-tooltip')).toHaveLength(1)
            expect(cell.findAll('.course-table-entry-cell-badge[title]')).toHaveLength(0)
            expect(cell.findAll('[aria-label][title]')).toHaveLength(0)
            vm.openWorkDialog(courseDate)
            await flushPromises()
            expect(wrapper.get('[href]').attributes('href')).toContain(overall.sha256)
            const card = wrapper.get('.course-table-date-work-item')
            expect(card.findAll('v-btn').filter(button => button.text() === 'Leistungsfeststellung erstellen')).toHaveLength(0)
            expect(card.get('[data-testid="work-detail-progress"]').text()).toContain('0 erledigt · 1 offen')
            expect(card.get('[aria-label="Mindestens eine Ergebnis-E-Mail versandt"]').exists()).toBe(true)
            expect(card.get('[aria-label="Aufgabenversand: lokaler Mailpit-Test am 02.10.2026 um 17:02 Uhr."]').exists()).toBe(true)
            workDropboxStates.set('7:18:65', { folder: null, can_quick_import: false })
            await flushPromises()
            const imports = card.findAll('v-btn').filter(button => button.text() === 'Verknüpfen')
            expect(imports).toHaveLength(0)
            expect(openImport).not.toHaveBeenCalled()
            expect(vm.workDialogFormOpen).toBe(false)
            expect(card.findAll('[href]').some(link => link.attributes('href').includes('/dispatch/'))).toBe(false)
            expect(card.text()).not.toContain('Download Aufgabenversand')
            expect(card.text()).not.toContain('Download Ergebnisbenachrichtigung')
            expect(card.text()).toContain('Ergebnisbenachrichtigung zuletzt versandt am 04.10.2026 um 02:15 Uhr.')
            vm.startEditingDateWork(work)
            await flushPromises()
            const form = wrapper.get('.course-table-date-work-form')
            expect(form.get('[data-testid="work-detail-progress"]').text()).toContain('0 von 1 beurteilt')
            expect(form.find('[data-testid="work-dialog-last-collection"]').exists()).toBe(false)
            expect(form.find('[data-testid="work-dialog-last-evaluation"]').exists()).toBe(false)
            workStore.courseWorks = [{ ...work, collection_run: { origin: 'dropbox_collection_run', work_id: 65, course_id: 18,
                sha256: 'e'.repeat(64), completed_at: '2026-10-24T13:46:16Z', stored_at: '2026-10-24T13:48:22Z' }, status: { ...work.status,
                assessment_json_imports: [{ student_id: 12, exercise_id: 'exercise', participant_id: 'user:12', record_checksum: 'a'.repeat(64),
                    record: { participant_id: 'user:12', record_checksum: 'a'.repeat(64), evaluation_state: 'complete', evaluation_completed_at: '2026-10-25T12:30:00Z' } }] } }] as never
            await flushPromises()
            expect(form.get('[data-testid="work-dialog-last-collection"]').text()).toBe('Zuletzt eingesammelt: 24.10.2026 um 15:46 Uhr')
            expect(form.get('[data-testid="work-dialog-last-evaluation"]').text()).toBe('25.10.2026 um 13:30 Uhr')
            const exportComponent = form.getComponent(WorkExerciseExport)
            exportComponent.vm.$emit('progress-checked', { checkKey: '7:18:65', checkedAt: '2027-01-02T13:15:00Z', completed: true })
            await flushPromises()
            expect(form.get('[data-testid="work-dialog-last-check"]').text()).toBe('Zuletzt geprüft: 02.01.2027 um 14:15 Uhr')
            exportComponent.vm.$emit('progress-checked', { checkKey: '7:18:65', checkedAt: '2027-01-02T14:15:00Z', completed: false })
            await flushPromises()
            expect(form.get('[data-testid="work-dialog-last-check"]').text()).toContain('Prüfung nicht abgeschlossen')
            exportComponent.vm.$emit('progress-checked', { checkKey: '7:18:999', checkedAt: '2028-01-02T14:15:00Z', completed: true })
            await flushPromises()
            expect(form.get('[data-testid="work-dialog-last-check"]').text()).not.toContain('2028')
            expect(form.findAll('v-btn').filter(button => button.text() === 'Verknüpfen')).toHaveLength(0)
            const actions = form.get('[aria-label="Ablauf der Arbeit"]')
            expect(actions.findAll('v-btn').map(button => button.text())).toEqual(expect.arrayContaining(['Ordner verknüpfen', 'Kontext kopieren', 'Gesamtstatus prüfen']))
            const workflow = form.getComponent({ name: 'WorkWorkflowOverview' })
            vm.workSaving = true
            await flushPromises()
            expect(workflow.props('disabled')).toBe(true)
            vm.workSaving = false
            await flushPromises()
            expect(workflow.props('disabled')).toBe(false)
            const workflowRow = (name: string) => actions.get(`[aria-label="${name}"]`)
            expect(workflowRow('Bereitstellung').get('[href]').attributes('href')).toContain(`/dispatch/${taskLog.sha256}`)
            const assessmentHeading = actions.get('[data-testid="work-dialog-last-evaluation"]').element.closest('.work-phase__heading-row')
            const evaluationPdf = actions.get('[aria-label="Gesamtauswertung (PDF)"]')
            expect(evaluationPdf.element.nextElementSibling?.querySelector('[aria-haspopup="dialog"]')?.getAttribute('aria-label')).toBe('Bewertung verwalten')
            expect(evaluationPdf.element.closest('.work-phase__heading-row')).toBe(assessmentHeading)
            expect(evaluationPdf.text()).toBe('')
            expect(evaluationPdf.attributes('href')).toBe(`/api/admin/teaching/course_works/65/evaluations/${overall.sha256}?inline=1`)
            expect(actions.text()).not.toContain('Verständigung und Versandbelege')
            expect(form.findAll('[href]').some(link => link.attributes('href').includes(foreign.sha256))).toBe(false)

            vm.closeWorkDialog()
            vm.openEntryDialog(student, courseDate)
            await flushPromises()
            const entry = wrapper.get('[data-testid="course-table-cell-entry-card-assessment-77"]')
            expect(entry.text()).toContain('Ergebnisbenachrichtigung versandt am 04.10.2026 um 02:15 Uhr.')
            expect(entry.findAll('[href]')).toHaveLength(1)
            expect(entry.get('[href]').text()).toBe('Auswertung (PDF)')
            expect(entry.get('[href]').attributes('href')).toBe(`/api/admin/teaching/course_works/65/evaluations/${personal.sha256}?inline=1`)
            vm.toggleCellEntry(vm.cellEntries[0])
            await flushPromises()
            expect(entry.findAll('[href]')).toHaveLength(2)
            expect(entry.get('.course-table-cell-work-entry [href]').attributes('href')).toContain(personal.sha256)

            const replacement = { ...personal, sha256: 'd'.repeat(64) }
            workStore.courseWorks = [{ ...work, status: { evaluation_pdfs: [overall, foreign, replacement] } }] as never
            await flushPromises()
            expect(entry.get('[href]').attributes('href')).toContain(replacement.sha256)

            workStore.courseWorks = [{ ...work, status: { evaluation_pdfs: [overall, foreign] } }] as never
            await flushPromises()
            expect(entry.find('[href]').exists()).toBe(false)
            vm.closeEntryDialog()
            vm.openWorkDialog(courseDate)
            await flushPromises()
            expect(wrapper.get('.course-table-date-work-item').find('[aria-label="Mindestens eine Ergebnis-E-Mail versandt"]').exists()).toBe(false)
        } finally {
            wrapper.unmount()
            clearWorkDropboxStates()
        }
    })
})

describe('CourseTable evaluation import', () => {
    it('keeps distinct works of the same type separate so their individual dispatch state cannot be confused', () => {
        const methods = (CourseTable as any).methods
        const entries = [
            { uid: 'assessment-1', type: 'EM', source: 'course_work', teaching_course_work_id: 65, grade: '4.5' },
            { uid: 'assessment-2', type: 'EM', source: 'course_work', teaching_course_work_id: 66, grade: '3' },
        ]
        const context = { ...methods, performanceEntriesForCell: () => entries, courseWorkStudentComment: () => '' }
        const chips = methods.compactPerformanceEntriesForCell.call(context, { id: 12 }, { date: '2026-10-02' })
        expect(chips.map(entry => entry.teaching_course_work_id)).toEqual([65, 66])
        expect(chips.map(entry => entry.effective_grade)).toEqual(['4.5', '3'])
    })

    it('opens an import when the API work and selected course use different ID representations', () => {
        const savedWork = { id: 12, teaching_course_id: '2' }
        const openImport = vi.fn()
        const ctx = {
            courseWorks: [savedWork], selected_course: { id: 2 },
            $refs: { evaluationImport: { openImport } },
        }
        ;(CourseTable as any).methods.openImport.call(ctx, { id: '12' })
        expect(openImport).toHaveBeenCalledWith(savedWork)
    })

    it('imports the saved selected work and refreshes table values and the open editor', async () => {
        const savedWork = { id: 12, teaching_course_id: 2, title: 'Saved' }
        const openImport = vi.fn()
        const ctx: any = {
            courseWorks: [savedWork], selected_course: { id: 2 },
            $refs: { evaluationImport: { openImport } },
            workDialogForm: { id: 12 }, applySavedCourseWork: vi.fn(),
            courseStore: { loadCourseDetails: vi.fn().mockResolvedValue({ id: 2 }) },
            loadCourseTableData: vi.fn(), resetCourseWorkEntryDrafts: vi.fn(), startEditingDateWork: vi.fn(),
        }
        const methods = (CourseTable as any).methods
        methods.openImport.call(ctx, { ...savedWork, title: 'Unsaved' })
        expect(openImport).toHaveBeenCalledWith(savedWork)
        methods.openImport.call(ctx, { id: 99 })
        expect(openImport).toHaveBeenCalledTimes(1)
        const importedWork = { ...savedWork, groups: [{ points: 4.5 }] }
        await methods.evaluationImported.call(ctx, importedWork)
        expect(ctx.applySavedCourseWork).toHaveBeenCalledWith({ data: importedWork })
        expect(ctx.courseStore.loadCourseDetails).toHaveBeenCalledWith(2, { force: true })
        expect(ctx.loadCourseTableData).toHaveBeenCalledWith(2, true)
        expect(ctx.resetCourseWorkEntryDrafts).toHaveBeenCalled()
        expect(ctx.startEditingDateWork).toHaveBeenCalledWith(importedWork)
    })

    it.each([false, true])('shows thirteen open participants immediately after import for group mode %s', async isGroupWork => {
        const pinia = createTestingPinia({ createSpy: vi.fn })
        const courseStore = useCourseStore(pinia)
        const workStore = useCourseWorkStore(pinia)
        const date = { id: 1, date: '2026-10-13' }
        const students = Array.from({ length: 13 }, (_, index) => ({ id: 100 + index, user_id: 100 + index, first_name: 'Student', last_name: String(index + 1) }))
        courseStore.selected_course = { id: 28, students_info: students.slice(0, 12), course_dates: [date] } as never
        const work = { id: 72, teaching_course_id: 28, type: 'A5', title: 'Aufgaben', date_for_all_groups: date.date,
            is_group_work: isGroupWork, groups: students.slice(0, 12).map(student => ({ student_ids: [student.user_id] })), status: {} }
        const wrapper = mount(CourseTable, { props: { view: 'entries' }, global: { plugins: [pinia], stubs: {
            WorkEvaluationImport: true, ItsGridBox: { template: '<div><slot /></div>' }, CourseStudentNotes: true,
            CourseStudentIndicators: true, CurriculumPdfPreview: true, ItsRichTextEditor: true, 'v-tab': true, 'v-tabs': true,
            'v-textarea': true, 'v-date-input': true, 'v-list-subheader': true, 'v-divider': true, 'v-checkbox': true,
        } } })
        try {
            await flushPromises()
            workStore.courseWorks = [work] as never
            await flushPromises()
            expect(wrapper.get('.course-table-work-summary-count').text()).toBe('12')
            vi.mocked(courseStore.loadCourseDetails).mockImplementation(async () => {
                courseStore.selected_course = { ...courseStore.selected_course, students_info: students } as never
                return courseStore.selected_course
            })
            ;(wrapper.vm as any).loadCourseTableData = vi.fn().mockResolvedValue(true)
            await (wrapper.vm as any).evaluationImported({ ...work,
                status: { folder_imported_at: '2026-10-13T08:00:00Z' },
                groups: students.map(student => ({ student_ids: [student.user_id] })) })
            await flushPromises()
            expect(wrapper.get('.course-table-work-summary-count span').text()).toBe('0/13')
            expect(courseStore.selected_course?.students_info).toHaveLength(13)
            expect(courseStore.loadCourseDetails).toHaveBeenCalledWith(28, { force: true })
        } finally { wrapper.unmount() }
    })
})

describe('CourseTable fixed sign scale configuration', () => {
    it('keeps legacy plus_minus configuration when sign_scale is null or missing', () => {
        expect(hasFixedSignScale({ category: 'Benotung', properties_mode: 'plus_minus' })).toBe(false)
        expect(hasFixedSignScale({ category: 'Benotung', properties_mode: 'plus_minus', sign_scale: null })).toBe(false)
        expect(hasFixedSignScale({ category: 'Benotung', properties_mode: 'plus', sign_scale: [] })).toBe(false)
        expect(hasFixedSignScale({ category: 'Verhalten', has_properties: true, properties_mode: 'plus_minus', sign_scale: [] })).toBe(false)
        expect(hasFixedSignScale({ category: 'Benotung', has_properties: false, properties_mode: 'plus_minus', sign_scale: [] })).toBe(false)

        const methods = (CourseTable as any).methods
        for (const definition of [
            { category: 'Benotung', short_name: 'M', has_properties: true, properties_mode: 'plus_minus' },
            { category: 'Benotung', short_name: 'M', has_properties: true, properties_mode: 'plus_minus', sign_scale: null },
        ]) {
            const context = {
                uses_entry_areas_for_grading_schema: true,
                selected_course: { teaching_entry_area: { id: 1, entry_definitions: [definition] } },
            }
            expect(methods.courseWorkGradeConfigurationForType.call(context, 'M')).toEqual({ items: [], mode: 'plus_minus' })
        }
    })

    it('orders freely named grades by their configured values, including the limits', () => {
        expect(teachingSignScaleItems([]).map((item) => item.value)).toEqual(['+', '-'])
        expect(teachingSignScaleItems(null).map((item) => item.value)).toEqual(['+', '-'])

        const items = teachingSignScaleItems([
            { property: '0', evaluation: 0 },
            { property: '-', evaluation: -1 },
            { property: '~', evaluation: 0.5 },
            { property: '+', evaluation: 1 },
            { property: '2-', evaluation: -2 },
            { property: '--', evaluation: -1.5 },
            { property: '++', evaluation: 1.5 },
            { property: '2+', evaluation: 2 },
            { property: 'NA', evaluation: 99 },
            { property: 'VL', evaluation: 98 },
            { property: 'F', evaluation: -99 },
            { property: '−0,5', evaluation: -0.5 },
            { property: 'kaputt', evaluation: 'keine-zahl' },
        ])
        expect(items.map((item) => item.value)).toEqual(['2+', '++', '+', '~', '0', '−0,5', '-', '--', '2-'])
        expect(items.at(-3)).toEqual({ title: '-', value: '-' })
        expect(items.at(-3)!.value.charCodeAt(0)).toBe(45)
        expect(teachingSignScaleItems([{ property: '~', evaluation: 0.5 }]).map((item) => item.value)).toEqual(['+', '~', '-'])
    })

    it('detects unlisted historical grades without flagging listed or special grades', () => {
        const items = teachingSignScaleItems([{ property: '~', evaluation: 0.5 }])
        const specials = [{ value: 'NA' }, { value: 'VL' }]
        expect(hasUnlistedGradeValue('', items, specials)).toBe(false)
        expect(hasUnlistedGradeValue('+', items, specials)).toBe(false)
        expect(hasUnlistedGradeValue('-', items, specials)).toBe(false)
        expect(hasUnlistedGradeValue('−', items, specials)).toBe(true)
        expect(hasUnlistedGradeValue('NA', items, specials)).toBe(false)
        expect(hasUnlistedGradeValue('++', items, specials)).toBe(true)
        expect(hasUnlistedGradeValue('0', items, specials)).toBe(true)
    })

    it('resolves fixed sign scale for single entries, work grading and cell work entries', () => {
        const methods = (CourseTable as any).methods
        const definition = {
            category: 'Benotung',
            short_name: 'M',
            has_properties: true,
            properties_mode: 'plus_minus',
            sign_scale: [{ property: '~', evaluation: 0.5 }],
        }
        const work = { id: 65, type: 'M' }
        const context = {
            uses_entry_areas_for_grading_schema: true,
            selected_course: { teaching_entry_area: { id: 1, entry_definitions: [definition] } },
            courseWorkForCellEntry: () => work,
            courseWorkGradeConfigurationForType: methods.courseWorkGradeConfigurationForType,
            courseWorkGradeInputModeForType: methods.courseWorkGradeInputModeForType,
            specialGradeItemsForType: methods.specialGradeItemsForType,
        }
        const expectedItems = [{ title: '+', value: '+' }, { title: '~', value: '~' }, { title: '-', value: '-' }]
        expect(methods.courseWorkGradeConfigurationForType.call(context, 'M')).toEqual({ items: expectedItems, mode: 'fixed' })
        expect(methods.courseWorkGradeInputModeForType.call(context, 'M')).toBe('fixed')
        expect(methods.courseWorkEntryGradeItems.call(context, { teaching_course_work_id: 65 })).toEqual(expectedItems)
        expect(methods.courseWorkEntryGradeInputMode.call(context, { teaching_course_work_id: 65 })).toBe('fixed')
        expect(methods.gradeInputValidation.call(context, '++', 'fixed', 'M')).toBe(true)
        expect(methods.gradeInputValidation.call(context, '-', 'fixed', 'M')).toBe(true)
        expect(methods.gradeInputValidation.call(context, 'NA', 'fixed', 'M')).toBe(true)
    })

    it('saves an unchanged historical work-cell grade and an ASCII minus selection', async () => {
        const methods = (CourseTable as any).methods
        for (const grade of ['++', '-']) {
            const update = vi.fn().mockResolvedValue({ data: {} })
            const definition = {
                category: 'Benotung', short_name: 'M', has_properties: true,
                properties_mode: 'plus_minus', sign_scale: [],
            }
            const work = {
                id: 65, teaching_course_id: 18, type: 'M',
                groups: [{ student_ids: [10], grade: null, use_individual_grades: true, grades: [{ student_id: 10, grade }] }],
            }
            const context: any = {
                ...methods,
                courseWorkEntrySavingUid: null,
                registeredEntryStudentId: 10,
                config: { user: { id: 7 } },
                courseWorks: [work],
                selected_course: {
                    id: 18,
                    teaching_entry_area: { id: 1, entry_definitions: [definition] },
                },
                uses_entry_areas_for_grading_schema: true,
                courseWorksStore: null,
                courseWorkStore: { update },
                courseWorkForCellEntry: methods.courseWorkForCellEntry,
                courseWorkGroupIndexForStudent: methods.courseWorkGroupIndexForStudent,
                courseWorkGroupForCellEntry: methods.courseWorkGroupForCellEntry,
                courseWorkEntryDrafts: { 'assessment-31': { comment: '', grade, originalComment: '', originalGrade: grade } },
                cellEntries: [{ uid: 'assessment-31', source: 'course_work', teaching_course_work_id: 65 }],
                loadCourseTableData: vi.fn().mockResolvedValue(true),
                applySavedCourseWork: vi.fn(),
                $emit: vi.fn(),
            }
            context.courseWorkGradeInputModeForType = methods.courseWorkGradeInputModeForType.bind(context)
            context.courseWorkEntryGradeInputMode = methods.courseWorkEntryGradeInputMode.bind(context)
            await methods.saveCourseWorkCellEntry.call(context, { uid: 'assessment-31', teaching_course_work_id: 65, source: 'course_work' })
            expect(update).toHaveBeenCalledTimes(1)
            expect(update.mock.calls[0][0].groups[0].grades).toEqual([{ student_id: 10, grade }])
        }
    })
})

describe('CourseTable sign properties', () => {
    it('requires and saves a per-work maximum for the enabled Nur-Plus type', async () => {
        const methods = (CourseTable as any).methods
        const computed = (CourseTable as any).computed
        const pinia = createTestingPinia({ createSpy: vi.fn })
        useAdminStore(pinia).config = { user: { id: 7 } } as never
        const post = vi.spyOn(axios, 'post').mockResolvedValue({ data: { data: { id: 12, automation_enabled: false } } })
        const ctx: any = { ...methods, canSaveDateWork: true, courseWorks: [],
            courseWorkGradeInputModeForType: () => 'plus',
            cancelDateWorkForm: vi.fn(), loadCourseTableData: vi.fn(),
            selected_course: { id: 20, teaching_entry_area: { entry_definitions: [{ category: 'Benotung', short_name: 'A', properties_mode: 'plus', allows_maximum_plus: true }] } },
            workDialog: { courseDate: { date: '2026-09-14' } },
            workDialogForm: { type: 'A', maximum_plus: null, groups: [], automation_enabled: false } }
        try {
            expect(computed.dateWorkRequiresMaximumPlus.call(ctx)).toBe(true)
            for (const maximum of [null, '', '0', '-1', '1,5', '1.5', true, 'Infinity']) {
                ctx.workDialogForm.maximum_plus = maximum
                expect(computed.dateWorkMaximumPlusError.call(ctx)).toContain('positive ganze Zahl')
                await methods.saveDateWork.call(ctx)
                expect(post).not.toHaveBeenCalled()
            }
            ctx.workDialogForm.maximum_plus = '8'
            expect(computed.dateWorkMaximumPlusError.call(ctx)).toBe('')
            await methods.saveDateWork.call(ctx)
            expect(post).toHaveBeenCalledExactlyOnceWith('/api/admin/teaching/course_works', expect.objectContaining({ maximum_plus: 8 }))
            ctx.selected_course.teaching_entry_area.entry_definitions[0].allows_maximum_plus = false
            expect(computed.dateWorkRequiresMaximumPlus.call(ctx)).toBe(false)
            expect(computed.dateWorkMaximumPlusError.call(ctx)).toBe('')
        } finally { post.mockRestore() }
    })

    it('normalizes group and individual points without changing special codes or the original draft', () => {
        const methods = (CourseTable as any).methods
        const groups = [{ grade: '12,5', grades: [{ student_id: 1, grade: '6,25' }, { student_id: 2, grade: 'NA' }] }]
        expect(methods.courseWorkGroupsForGradeInputMode.call(methods, groups, 'points')).toEqual([
            { grade: '12.5', grades: [{ student_id: 1, grade: '6.25' }, { student_id: 2, grade: 'NA' }] },
        ])
        expect(groups[0].grade).toBe('12,5')
        expect(methods.courseWorkGroupsForGradeInputMode.call(methods, groups, 'free')).toBe(groups)
    })

    it.each([
        ['0', true], ['12,5', true], ['12.5', true], ['6,25', true],
        ['12.51', false], ['-1', false], ['Infinity', false], ['NaN', false],
        ['1,2,3', false], ['Text', false], ['1e1', false],
    ])('validates points %s against the configured decimal maximum', (value, valid) => {
        const methods = (CourseTable as any).methods
        const context = { ...methods, maximumPointsForType: () => 12.5 }
        expect(context.gradeInputValidation(value, 'points', 'M') === true).toBe(valid)
    })

    it.each(['fixed', 'free', 'plus', 'plus_minus', 'points'])('offers and validates selected specials for %s', (mode) => {
        const methods = (CourseTable as any).methods
        const definition: any = { category: 'Benotung', short_name: 'M', has_properties: true, properties_mode: mode }
        const context = {
            ...methods, uses_entry_areas_for_grading_schema: true,
            selected_course: { teaching_entry_area: { id: 1, entry_definitions: [definition] } },
        }
        expect(context.specialGradeItemsForType('M').map((item) => item.value)).toEqual(['NA', 'VL', 'F'])
        for (const code of ['NA', 'VL', 'F']) expect(context.gradeInputValidation(code, mode, 'M')).toBe(true)
        definition.enabled_special_properties = ['VL']
        expect(context.specialGradeItemsForType('M').map((item) => item.value)).toEqual(['VL'])
        expect(context.gradeInputValidation('VL', mode, 'M')).toBe(true)
        expect(context.gradeInputValidation('NA', mode, 'M')).not.toBe(true)
        expect(context.gradeInputValidation('F', mode, 'M')).not.toBe(true)
        definition.enabled_special_properties = []
        expect(context.specialGradeItemsForType('M')).toEqual([])
        expect(context.gradeInputValidation('VL', mode, 'M')).not.toBe(true)
    })

    it('renders special choices next to manual, group, individual and work-cell inputs', () => {
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/overview/components/CourseTable.vue'), 'utf8')
        expect(source.match(/v-for="item in specialGradeItemsForType\(entryForm.type\)"/g)).toHaveLength(2)
        expect(source.match(/v-for="item in specialGradeItemsForType\(workDialogForm.type\)"/g)).toHaveLength(2)
        expect(source).toContain('v-for="item in specialGradeItemsForType(courseWorkForCellEntry(entry)?.type)"')
    })

    it('blocks invalid signs in manual entry saving', () => {
        const component = CourseTable as any
        const context = {
            ...component.methods,
            availableEntryTypes: [{ value: 'M' }],
            entryForm: { type: 'M', grade: '+-' },
            availableEntryGradeInputMode: 'plus_minus',
            registeredEntryStudentId: 10,
            entrySaving: false,
        }
        expect(component.computed.canSaveCellEntry.call(context)).toBe(false)
        context.entryForm.grade = '---'
        expect(component.computed.canSaveCellEntry.call(context)).toBe(true)
    })

    it.each([false, true])('blocks invalid work grades with individual grading %s', async (individual) => {
        const methods = (CourseTable as any).methods
        const store = vi.fn()
        const context = {
            ...methods,
            canSaveDateWork: true,
            courseWorkGradeInputModeForType: () => 'plus',
            workDialogForm: {
                type: 'M',
                groups: [{ use_individual_grades: individual, grade: '--', grades: [{ student_id: 10, grade: '--' }] }],
            },
            courseWorkStore: { store },
        }
        await methods.saveDateWork.call(context)
        expect(store).not.toHaveBeenCalled()
    })

    it.each([
        ['plus', '+++', true],
        ['plus', '---', false],
        ['plus_minus', '---', true],
        ['plus_minus', '+++', true],
        ['plus_minus', '0', true],
        ['plus_minus', '~', true],
        ['plus_minus', '~~', false],
        ['plus_minus', '+-', false],
        ['plus_minus', '2', false],
        ['plus', '+'.repeat(50), true],
        ['plus', '+'.repeat(51), false],
    ])('validates %s value %s', (mode, grade, valid) => {
        const methods = (CourseTable as any).methods
        expect(methods.gradeInputValidation.call(methods, grade, mode) === true).toBe(valid)
    })

    it.each(['plus', 'plus_minus'])('preserves the %s property mode for course evaluations', (mode) => {
        const methods = (CourseTable as any).methods
        const context = {
            uses_entry_areas_for_grading_schema: true,
            selected_course: { teaching_entry_area: { id: 1, entry_definitions: [
                { category: 'Benotung', short_name: 'M', has_properties: true, properties_mode: mode },
            ] } },
        }
        expect(methods.courseWorkGradeConfigurationForType.call(context, 'M')).toEqual({ items: [], mode })
    })
})

vi.mock('axios', () => ({
    default: {
        get: vi.fn(),
        delete: vi.fn(),
        post: vi.fn(),
        put: vi.fn(),
    },
}))

describe('CourseTable', () => {
    beforeEach(() => {
        vi.clearAllMocks()
    })

    it('indexes curriculum plans across both semesters in the selected course without duplicate materials', () => {
        const earlier = { id: 1, date: '2026-09-14', adopted_materials: [{ title: 'Grundlagen: Einheit' }, { title: ' Grundlagen: Einheit ' }] }
        const later = { id: 2, date: '2027-04-12', adopted_materials: [{ title: 'Grundlagen: Einheit' }, { title: 'Vertiefung: Einheit' }] }
        const dates = [later, earlier, { id: 3, date: '2026-10-01' }]
        const context = { selected_course: { course_dates: dates }, sortedCourseDates: [earlier] }
        const indexPlans = (CourseTable as any).computed.curriculumPlannedDatesByTitle
        const plans = indexPlans.call(context)

        expect(plans.get('Grundlagen: Einheit')).toEqual([earlier, later])
        expect(plans.get('Vertiefung: Einheit')).toEqual([later])
        expect(dates[0]).toBe(later)
        const lookupContext = { curriculumPlannedDatesByTitle: plans, curriculumUnitTitle: (CourseTable as any).methods.curriculumUnitTitle }
        expect((CourseTable as any).methods.curriculumUnitPlannedDates.call(lookupContext, { title: 'Ungeplant' }, { title: 'Einheit' })).toEqual([])

        context.selected_course = { course_dates: [] }
        expect(indexPlans.call(context).size).toBe(0)
    })

    it('reads curriculum file visibility only from the current date and matching document', () => {
        const context = { curriculumDialog: { courseDate: { adopted_materials: [
            { attachments: [{ source_teaching_curriculum_document_id: 6, student_visible: true }] },
        ] } } }
        const isVisible = (CourseTable as any).methods.curriculumFileIsStudentVisible

        expect(isVisible.call(context, { id: 6 })).toBe(true)
        expect(isVisible.call(context, { id: 7 })).toBe(false)
        context.curriculumDialog.courseDate.adopted_materials = []
        expect(isVisible.call(context, { id: 6 })).toBe(false)
    })

    it.each([true, false])('saves explicit curriculum file visibility %s and refreshes the date', async (visible) => {
        const updatedDate = { id: 42, adopted_materials: [] }
        vi.mocked(axios.put).mockResolvedValue({ data: { data: updatedDate } })
        const context = {
            curriculumDialog: { courseDate: { id: 42 } },
            curriculumUnitActionKey: null,
            curriculumFileError: '',
            isCurriculumUnitLinkedToDialogDate: () => true,
            applyCurriculumDialogCourseDate: vi.fn(),
        }

        await (CourseTable as any).methods.setCurriculumFileVisibility.call(context, { id: 6 }, visible, {}, {})

        expect(axios.put).toHaveBeenCalledWith('/api/admin/teaching/course_dates/42/curriculum-files/6/visibility', { student_visible: visible })
        expect(context.applyCurriculumDialogCourseDate).toHaveBeenCalledWith(updatedDate)
        expect(context.curriculumUnitActionKey).toBeNull()
    })

    it('allows sharing a file before its unit is linked to the date', async () => {
        const updatedDate = { id: 42, adopted_materials: [{ id: 8, title: 'Unit' }] }
        vi.mocked(axios.put).mockResolvedValue({ data: { data: updatedDate } })
        const context = {
            curriculumDialog: { courseDate: { id: 42 } },
            curriculumUnitActionKey: null,
            isCurriculumUnitLinkedToDialogDate: () => false,
            applyCurriculumDialogCourseDate: vi.fn(),
        }

        await (CourseTable as any).methods.setCurriculumFileVisibility.call(context, { id: 6 }, true, {}, {})

        expect(axios.put).toHaveBeenCalledWith('/api/admin/teaching/course_dates/42/curriculum-files/6/visibility', { student_visible: true })
        expect(context.applyCurriculumDialogCourseDate).toHaveBeenCalledWith(updatedDate)
    })

    it('keeps saved visibility when publishing fails and displays the error', async () => {
        vi.mocked(axios.put).mockRejectedValue({ response: { data: { message: 'Datei nicht gefunden.' } } })
        const context = {
            curriculumDialog: { courseDate: { id: 42 } },
            curriculumUnitActionKey: null,
            curriculumFileError: '',
            isCurriculumUnitLinkedToDialogDate: () => true,
            applyCurriculumDialogCourseDate: vi.fn(),
        }

        await (CourseTable as any).methods.setCurriculumFileVisibility.call(context, { id: 6 }, true, {}, {})

        expect(context.applyCurriculumDialogCourseDate).not.toHaveBeenCalled()
        expect(context.curriculumFileError).toBe('Datei nicht gefunden.')
        expect(context.curriculumUnitActionKey).toBeNull()
    })

    it('sorts course date rows by date', () => {
        const ctx = {
            selected_course: {
                course_dates: [
                    { id: 3, date: '2026-03-12' },
                    { id: 1, date: '2026-01-08' },
                    { id: 2, date: '2026-01-08' },
                ],
            },
        }

        const rows = (CourseTable as any).computed.sortedCourseDates.call(ctx)

        expect(rows.map((row: { id: number }) => row.id)).toEqual([1, 2, 3])
    })

    it('filters course dates by the selected semester', () => {
        const computed = (CourseTable as any).computed
        const courseDates = [
            { id: 1, date: '2026-01-08' },
            { id: 2, date: '2026-02-09' },
            { id: 3, date: '2026-06-12' },
        ]
        const context = {
            selected_course: { course_dates: courseDates },
            activeSemester: 1,
            semesterTwoStartDate: '2026-02-09',
        }

        expect(computed.sortedCourseDates.call(context).map((courseDate: { id: number }) => courseDate.id))
            .toEqual([1])

        context.activeSemester = 2
        expect(computed.sortedCourseDates.call(context).map((courseDate: { id: number }) => courseDate.id))
            .toEqual([2, 3])

        context.activeSemester = 3
        expect(computed.sortedCourseDates.call(context).map((courseDate: { id: number }) => courseDate.id))
            .toEqual([1, 2, 3])
    })

    it('filters a single-grading-period course by the school semester in V4', () => {
        const sortedCourseDates = (CourseTable as any).computed.sortedCourseDates
        const firstDate = { id: 1, date: '2026-02-08' }
        const semesterStart = { id: 2, date: '2026-02-09' }
        const context = {
            selected_course: { semester_count: 1, course_dates: [firstDate, semesterStart] },
            activeSemester: 2,
            semesterTwoStartDate: '2026-02-09',
        }

        expect(sortedCourseDates.call({ ...context, v4Layout: true })).toEqual([semesterStart])
        expect(sortedCourseDates.call({ ...context, v4Layout: false })).toEqual([firstDate, semesterStart])
    })

    it('keeps the course-date scroll signature stable when attendance changes', () => {
        const computed = (CourseTable as any).computed
        const methods = (CourseTable as any).methods
        const context = {
            selected_course: { id: 6 },
            sortedCourseDates: [
                { id: 232, date: '2026-07-10', attendance: {} },
                { id: 233, date: '2026-07-12', attendance: { 10: false } },
            ],
            dateKey: methods.dateKey,
            normalizeDateKey: methods.normalizeDateKey,
        }

        const initialSignature = computed.courseDateScrollSignature.call(context)
        context.sortedCourseDates = [
            { id: 232, date: '2026-07-10', attendance: {} },
            { id: 233, date: '2026-07-12', attendance: {} },
        ]

        expect(computed.courseDateScrollSignature.call(context)).toBe(initialSignature)

        context.sortedCourseDates.push({ id: 234, date: '2026-07-14', attendance: {} })

        expect(computed.courseDateScrollSignature.call(context)).not.toBe(initialSignature)
    })

    it('opens assignment management from a date cell when no curriculum is assigned', async () => {
        const emit = vi.fn()
        await (CourseTable as any).methods.openCurriculumDialog.call({ assignedCurriculumId: null, $emit: emit }, { id: 2 })
        expect(emit).toHaveBeenCalledWith('manage-curriculum')
    })

    it('shows the assigned curriculum title with a fallback for unassigned courses', () => {
        const assignedCurriculumTitle = (CourseTable as any).computed.assignedCurriculumTitle

        expect(assignedCurriculumTitle.call({
            selected_course: { teaching_curriculum: { id: 3, title: 'DGB 1' } },
        })).toBe('DGB 1')
        expect(assignedCurriculumTitle.call({
            selected_course: { teaching_curriculum: null },
        })).toBe('Curriculum')
        expect(assignedCurriculumTitle.call({ selected_course: null })).toBe('Curriculum')
    })

    it('resolves the selected courses curriculum assignment', () => {
        const computed = (CourseTable as any).computed

        expect(computed.assignedCurriculumId.call({
            selected_course: { teaching_curriculum_id: 3 },
        })).toBe(3)
        expect(computed.assignedCurriculumId.call({
            selected_course: { teaching_curriculum: { id: 3 } },
        })).toBe(3)
        expect(computed.assignedCurriculumId.call({
            selected_course: { teaching_curriculum_id: null, teaching_curriculum: null },
        })).toBeNull()
        expect(computed.hasAssignedCurriculum.call({ assignedCurriculumId: 3 })).toBe(true)
        expect(computed.hasAssignedCurriculum.call({ assignedCurriculumId: null })).toBe(false)
    })

    it('returns unique assigned curriculum content for each course date', () => {
        const methods = (CourseTable as any).methods

        expect(methods.curriculumContentForCourseDate({
            adopted_materials: [
                { title: 'Schreibübungen: Schreibübungen' },
                { title: 'Einleitung/Überblick: Einleitung/Überblick' },
                { title: 'Schreibübungen: Schreibübungen' },
                { title: 'Grundlagen: Operatoren: erweiterte Suche' },
                { title: '  ' },
                null,
            ],
        })).toEqual([
            'Schreibübungen',
            'Einleitung/Überblick',
            'Operatoren: erweiterte Suche',
        ])
        expect(methods.curriculumContentForCourseDate({ adopted_materials: null })).toEqual([])
    })

    it('normalizes every curriculum theme and unit for the persistent dialog', () => {
        const computed = (CourseTable as any).computed

        expect(computed.curriculumDialogTopics.call({
            curriculumDialog: {
                curriculum: {
                    topics: [
                        {
                            id: 'topic-1',
                            title: 'Grundlagen',
                            materials: [{ id: 10, title: 'Themenmaterial' }],
                            units: [
                                {
                                    id: 'unit-1',
                                    title: 'Office 365',
                                    is_exam: false,
                                    materials: [
                                        { id: 10, title: 'Themenmaterial' },
                                        { id: 11, title: 'Einheitenmaterial' },
                                    ],
                                },
                                { id: 'unit-2', title: 'Prüfung', is_exam: true },
                            ],
                        },
                        { id: 'topic-2', title: 'Reserve', units: [] },
                    ],
                },
            },
        })).toEqual([
            {
                key: 'topic-1',
                title: 'Grundlagen',
                units: [
                    {
                        isExam: false,
                        key: 'unit-1',
                        files: [],
                        materials: [
                            { id: 10, title: 'Themenmaterial' },
                            { id: 11, title: 'Einheitenmaterial' },
                        ],
                        title: 'Office 365',
                    },
                    {
                        isExam: true,
                        key: 'unit-2',
                        files: [],
                        materials: [{ id: 10, title: 'Themenmaterial' }],
                        title: 'Prüfung',
                    },
                ],
            },
            { key: 'topic-2', title: 'Reserve', units: [] },
        ])
    })

    it('renders scoped attachments for linked and available curriculum units without changing links', async () => {
        vi.stubGlobal('visualViewport', Object.assign(new EventTarget(), { width: 1280, height: 800, offsetLeft: 0, offsetTop: 0, scale: 1 }))
        const pinia = createTestingPinia({ createSpy: vi.fn })
        const courseDate = {
            id: 1, date: '2026-09-14',
            adopted_materials: [{ id: 9, title: 'Grundlagen: Verknüpft' }],
            attachments: [{ id: 99, name: 'Nur-am-Termin.pdf' }],
        }
        useCourseStore(pinia).selected_course = {
            id: 18, teaching_curriculum_id: 3, students_info: [], course_dates: [courseDate, {
                id: 2, date: '2027-04-12', hours: [2],
                adopted_materials: [{ id: 10, title: 'Grundlagen: Verfügbar' }, { id: 11, title: 'Grundlagen: Verfügbar' }],
            }],
        } as never
        const makeFile = (id, name, mimeType) => ({
            id, name, mime_type: mimeType,
            preview_url: `/protected/unit-files/${id}/preview`,
            download_url: `/protected/unit-files/${id}/download`,
        })
        const files = [makeFile(1, 'Übung.pdf', 'application/pdf'), makeFile(2, 'Bild.png', 'image/png')]
        const availableFile = makeFile(3, 'Aufgabe.docx', 'application/msword')
        const downloadOnlyFile = { ...makeFile(4, 'Archiv.zip', 'application/zip'), preview_url: null }
        const show = vi.mocked(useCurriculumStore(pinia).show).mockResolvedValue({
            id: 3, title: 'Curriculum',
            topics: [{ id: 'topic', title: 'Grundlagen', units: [
                { id: 'linked', title: 'Verknüpft', is_exam: true },
                { id: 'available', title: 'Verfügbar', is_exam: true },
                { id: 'empty', title: 'Ohne Dateien' },
            ] }],
            unit_files: { topic: { linked: files, available: [availableFile, downloadOnlyFile] } },
        } as never)
        const wrapper = mount(CourseTable, {
            attachTo: document.body,
            props: { view: 'attendance' },
            global: {
                plugins: [pinia, createVuetify({ components: { VBtn, VIcon, VDialog, VList, VListItem } })],
                components: { 'v-btn': VBtn, 'v-icon': VIcon, 'v-dialog': VDialog, 'v-list': VList, 'v-list-item': VListItem, 'v-tooltip': VTooltip },
                stubs: {
                    WorkEvaluationImport: true,
                    'v-btn': false, VBtn: false, 'v-icon': false, VIcon: false,
                    'v-dialog': false, VDialog: false, 'v-list': false, VList: false,
                    'v-list-item': false, VListItem: false,
                    'v-tooltip': false, VTooltip: false,
                    'v-autocomplete': true, 'v-checkbox': true, 'v-date-input': true,
                    'v-divider': true, 'v-list-subheader': true, 'v-tab': true,
                    'v-tabs': true, 'v-textarea': true, CourseStudentNotes: true,
                    CourseStudentIndicators: true, ItsGridBox: { template: '<div><slot /></div>' },
                },
            },
        })

        try {
            await flushPromises()
            await (wrapper.vm as any).openCurriculumDialog(courseDate)
            await flushPromises()
            const dialog = new DOMWrapper(document.querySelector('.v-overlay--active')!)
            const rows = dialog.findAll('.v-list-item')
            expect(rows).toHaveLength(3)
            const visibilitySwitch = rows[0].get('[data-testid="curriculum-file-visibility-1"]')
            expect(visibilitySwitch.attributes('role')).toBe('switch')
            expect(visibilitySwitch.attributes('aria-checked')).toBe('false')
            expect(visibilitySwitch.attributes('disabled')).toBeUndefined()
            expect(visibilitySwitch.text()).toBe('Verborgen')
            const setVisibility = vi.spyOn(wrapper.vm as any, 'setCurriculumFileVisibility').mockResolvedValue(undefined)
            await visibilitySwitch.trigger('click')
            expect(setVisibility).toHaveBeenCalledWith(expect.objectContaining({ id: 1 }), true)
            setVisibility.mockRestore()
            expect(rows[1].find('[role="switch"]').exists()).toBe(false)
            expect(rows[1].find('button[title="Aufgabe.docx herunterladen"]').exists()).toBe(false)
            const archive = rows[1].get('button[title="Archiv.zip – Herunterladen"]')
            expect(archive.text()).toBe('Archiv.zip')
            expect(rows[0].get('[data-testid="curriculum-unit-planning"]').text()).toContain('An diesem Termin verknüpft')
            expect(rows[1].get('[data-testid="curriculum-unit-planning"]').text()).toContain('Bereits im Kurs zugeordnet')
            for (const row of rows.slice(0, 2)) {
                expect(row.classes()).toContain('course-table-curriculum-dialog-unit--planned')
            }
            expect(rows[0].get('.course-table-curriculum-planned-date--current').text()).toContain('dieser Termin')
            expect(rows[1].findAll('.course-table-curriculum-planned-date')).toHaveLength(1)
            expect(rows[1].get('.course-table-curriculum-planned-date').text()).toContain('12.04.')
            expect(rows[1].get('.course-table-curriculum-planned-date').text()).toContain('2. Std')
            expect(rows[1].find('.course-table-curriculum-planned-date--current').exists()).toBe(false)
            expect(rows[2].text()).toContain('Noch nicht geplant')
            expect(rows[2].classes()).not.toContain('course-table-curriculum-dialog-unit--planned')
            expect(dialog.text()).not.toContain('Anhänge')
            expect(dialog.find('.mdi-circle-small').exists()).toBe(false)
            for (const row of rows.slice(0, 2)) {
                expect(row.get('.mdi-file-document-edit-outline').classes()).toContain('text-error')
                expect(row.get('.course-table-curriculum-unit-title').classes()).toContain('text-error')
                expect(row.find('.v-list-item__prepend').exists()).toBe(false)
                expect(row.get('.mdi-file-document-edit-outline').attributes('aria-label')).toBe('Prüfung')
                expect(row.text()).not.toContain('Prüfung')
            }
            expect(rows[2].find('.mdi-file-document-edit-outline').exists()).toBe(false)
            expect(rows[2].get('.course-table-curriculum-unit-title').classes()).not.toContain('text-error')
            expect(rows[2].text()).not.toContain('Prüfung')
            expect(rows[0].text()).toContain('Übung.pdf')
            expect(rows[0].text()).toContain('Bild.png')
            expect(rows[0].text()).toContain('Lösen')
            expect(rows[0].get('.v-list-item__append .v-btn').classes()).toContain('v-btn--size-x-small')
            expect(rows[0].get('.v-list-item__append .v-btn').classes()).toContain('course-table-curriculum-unit-action')
            expect(rows[1].text()).toContain('Aufgabe.docx')
            expect(rows[0].find('button[aria-label="Verknüpfen"]').exists()).toBe(false)
            for (const row of rows.slice(1)) {
                const link = row.get('button[aria-label="Verknüpfen"]')
                expect(link.text()).toBe('')
                expect(link.find('.mdi-link-variant').exists()).toBe(true)
            }
            expect(dialog.findAll('.course-table-curriculum-dialog-unit + .course-table-curriculum-dialog-unit')).toHaveLength(2)
            expect(rows[2].find('.course-table-curriculum-files').exists()).toBe(false)
            expect(rows[2].find('a').exists()).toBe(false)
            expect(dialog.text()).not.toContain('Nur-am-Termin.pdf')
            expect(rows[0].find('.mdi-file-pdf-box').exists()).toBe(true)
            expect(rows[0].find('.mdi-file-image-outline').exists()).toBe(true)
            expect(rows[1].find('.mdi-file-document-outline').exists()).toBe(true)
            expect(rows[0].find('.course-table-curriculum-file-name').element.tagName).toBe('BUTTON')
            expect(rows[0].find('a').exists()).toBe(false)
            const openFile = vi.spyOn(wrapper.vm as any, 'openCurriculumFile').mockResolvedValue(undefined)
            await rows[0].get('.course-table-curriculum-file-name').trigger('click')
            expect(openFile).toHaveBeenLastCalledWith(files[0], true)
            await rows[0].get('button[title="Übung.pdf herunterladen"]').trigger('click')
            expect(openFile).toHaveBeenLastCalledWith(files[0])
            await rows[1].get('button[title="Aufgabe.docx – Vorschau"]').trigger('click')
            expect(openFile).toHaveBeenLastCalledWith(availableFile, true)
            await archive.trigger('click')
            expect(openFile).toHaveBeenLastCalledWith(downloadOnlyFile, false)

            ;(wrapper.vm as any).curriculumFilePreview = { file: availableFile, isPdf: false, url: 'about:blank' }
            await flushPromises()
            const previewFrame = new DOMWrapper(document.querySelector('iframe.course-table-file-preview')!)
            expect(previewFrame.attributes()).toMatchObject({ sandbox: '', referrerpolicy: 'no-referrer', src: 'about:blank' })
            const preview = new DOMWrapper(previewFrame.element.closest('[role="dialog"]')!)
            const downloadButton = () => preview.findAll('button').find(button => button.text() === 'Herunterladen')
            expect(downloadButton()).toBeDefined()
            await downloadButton()!.trigger('click')
            expect(openFile).toHaveBeenLastCalledWith(availableFile)
            ;(wrapper.vm as any).curriculumFilePreview.file = { ...availableFile, download_url: null }
            await flushPromises()
            expect(downloadButton()).toBeUndefined()
            ;(wrapper.vm as any).closeCurriculumFilePreview()
            openFile.mockRestore()
            expect(show).toHaveBeenCalledExactlyOnceWith(3)
            expect(axios.post).not.toHaveBeenCalled()
            expect(axios.delete).not.toHaveBeenCalled()
            expect(courseDate.adopted_materials).toEqual([{ id: 9, title: 'Grundlagen: Verknüpft' }])
            expect(dialog.get('[data-testid="curriculum-dialog-date"]').text()).toMatch(/Montag.*14\.9\.2026/)
            expect(dialog.findAll('[data-testid="curriculum-dialog-date"]')).toHaveLength(1)
            const plannedCourseDate = useCourseStore(pinia).selected_course.course_dates[1]
            plannedCourseDate.adopted_materials = []
            await flushPromises()
            expect(rows[1].text()).toContain('Noch nicht geplant')
            expect(rows[1].find('.course-table-curriculum-planned-date').exists()).toBe(false)
            expect(rows[1].classes()).not.toContain('course-table-curriculum-dialog-unit--planned')
            plannedCourseDate.adopted_materials = [{ id: 10, title: 'Grundlagen: Verfügbar' }]
            await flushPromises()
            expect(rows[1].findAll('.course-table-curriculum-planned-date')).toHaveLength(1)
            expect(rows[1].classes()).toContain('course-table-curriculum-dialog-unit--planned')
            ;(wrapper.vm as any).curriculumDialog.courseDate = { ...plannedCourseDate, date: '2026-09-21' }
            ;(wrapper.vm as any).curriculumDialog.curriculum.topics.push({ id: 'next', title: 'Nächstes Kapitel', units: [] })
            await flushPromises()
            expect(dialog.get('[data-testid="curriculum-dialog-date"]').text()).toMatch(/Montag.*21\.9\.2026/)
            expect(rows[0].find('[role="switch"]').exists()).toBe(false)
            expect(rows[0].find('button[title="Übung.pdf herunterladen"]').exists()).toBe(false)
            expect(rows[1].get('[data-testid="curriculum-file-visibility-3"]').text()).toBe('Verborgen')
            expect(rows[1].find('button[title="Aufgabe.docx herunterladen"]').exists()).toBe(true)
            expect(rows[1].find('button[title="Archiv.zip – Herunterladen"]').exists()).toBe(true)
            const chapters = dialog.findAll('section.course-table-curriculum-chapter')
            expect(chapters).toHaveLength(2)
            expect(chapters[0].attributes('aria-label')).toBe('Grundlagen')
            expect(chapters[0].findAll('.course-table-curriculum-dialog-unit')).toHaveLength(3)
            expect(chapters[0].findAll('.course-table-curriculum-file')).toHaveLength(4)
            expect(chapters[1].attributes('aria-label')).toBe('Nächstes Kapitel')
            expect(chapters[1].text()).toContain('Keine Einheiten')
            expect(chapters[1].find('.course-table-curriculum-dialog-unit').exists()).toBe(false)
            ;(wrapper.vm as any).curriculumDialog.courseDate.adopted_materials = [{ id: 12, title: 'Alter Inhalt' }]
            await flushPromises()
            const legacyChapter = dialog.get('[data-testid="course-table-old-curriculum-links"] section')
            expect(legacyChapter.classes()).toContain('course-table-curriculum-chapter')
            expect(legacyChapter.text()).toContain('Alter Inhalt')
            expect(chapters[0].text()).not.toContain('Alter Inhalt')
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('opens an explanation through the current dated curriculum assignment', async () => {
        const open = vi.spyOn(window, 'open').mockImplementation(() => null)
        const file = { id: 6, explanation_key: 'decimal-to-hexadecimal', preview_url: '/learning-materials/curriculum/6' }
        const context = { curriculumFilePending: null, curriculumDialog: { courseDate: { adopted_materials: [{ attachments: [{ source_teaching_curriculum_document_id: 6, preview_url: '/learning-materials/teaching/81' }] }] } } }
        try {
            await (CourseTable as any).methods.openCurriculumFile.call(context, file, true)
            expect(open).toHaveBeenCalledWith('/learning-materials/teaching/81', '_blank', 'noopener')
            expect(axios.get).not.toHaveBeenCalled()
        } finally {
            open.mockRestore()
        }
    })

    it.each([[false, 'application/pdf'], [true, 'application/pdf'], [true, 'text/html']])('fetches curriculum file bytes with session credentials before opening a local blob (preview=%s, type=%s)', async (preview, contentType) => {
        const originalCreateObjectURL = URL.createObjectURL
        const originalRevokeObjectURL = URL.revokeObjectURL
        const createdBlobs: Blob[] = []
        URL.createObjectURL = vi.fn((blob) => { createdBlobs.push(blob); return 'blob:curriculum-file' })
        URL.revokeObjectURL = vi.fn()
        const opened: { href: string, download: string, target: string }[] = []
        const anchorClick = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function () {
            opened.push({ href: this.href, download: this.download, target: this.target })
        })
        const timeout = vi.spyOn(window, 'setTimeout').mockImplementation((callback: any) => { callback(); return 1 })
        const body = contentType === 'text/html' ? '<p>Word-Vorschau</p>' : '%PDF-1.7 file bytes'
        const blob = new Blob([body], { type: contentType })
        vi.mocked(axios.get).mockResolvedValue({ data: blob, headers: { 'content-type': contentType } })
        const file = { id: 6, name: contentType === 'text/html' ? 'Aufgabe.docx' : 'Übung.pdf', mime_type: contentType === 'text/html' ? 'application/msword' : 'application/pdf', download_url: '/files/6/download', preview_url: '/files/6/preview' }
        const context = { curriculumFilePending: null, curriculumFileError: '', curriculumFilePreview: null,
            closeCurriculumFilePreview: (CourseTable as any).methods.closeCurriculumFilePreview }

        try {
            await (CourseTable as any).methods.openCurriculumFile.call(context, file, preview)
            expect(axios.get).toHaveBeenCalledExactlyOnceWith(new URL(preview ? file.preview_url : file.download_url, window.location.origin).href, {
                responseType: 'blob', withCredentials: true,
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            })
            expect(await createdBlobs[0].text()).toBe(body)
            expect(createdBlobs[0].type).toBe(contentType)
            expect(opened).toEqual(preview ? [] : [{ href: 'blob:curriculum-file', download: 'Übung.pdf', target: '' }])
            if (preview) {
                expect(context.curriculumFilePreview).toEqual({ file, isPdf: contentType === 'application/pdf', url: 'blob:curriculum-file' })
                context.closeCurriculumFilePreview()
            }
            expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:curriculum-file')
            expect(context).toMatchObject({ curriculumFilePending: null, curriculumFileError: '', curriculumFilePreview: null })
        } finally {
            anchorClick.mockRestore()
            timeout.mockRestore()
            URL.createObjectURL = originalCreateObjectURL
            URL.revokeObjectURL = originalRevokeObjectURL
        }
    })

    it.each([[401, false], [403, false], [401, true], [403, true]])('keeps failed file actions in the dialog without navigation (%s, preview=%s)', async (status, preview) => {
        const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})
        const context = { curriculumFilePending: null, curriculumFileError: '' }
        const beforeUrl = window.location.href
        vi.mocked(axios.get).mockRejectedValue({ response: { status, data: new Blob(['{}']) } })
        try {
            await (CourseTable as any).methods.openCurriculumFile.call(context, {
                id: 6, download_url: '/files/6/download', preview_url: '/files/6/preview',
            }, preview)
            expect(click).not.toHaveBeenCalled()
            expect(window.location.href).toBe(beforeUrl)
            expect(context.curriculumFilePending).toBeNull()
            expect(context.curriculumFileError).toBe(status === 401
                ? 'Die Sitzung ist abgelaufen. Bitte erneut anmelden.' : 'Keine Berechtigung für diese Datei.')
        } finally {
            click.mockRestore()
        }
    })

    it('rejects foreign attachment origins before sending session credentials', async () => {
        const context = { curriculumFilePending: null, curriculumFileError: '' }
        await (CourseTable as any).methods.openCurriculumFile.call(context, { id: 6, download_url: 'https://foreign.example/file' })
        expect(axios.get).not.toHaveBeenCalled()
        expect(context.curriculumFileError).toBe('Die Datei konnte nicht heruntergeladen werden.')
    })

    it('lists old curriculum links separately and groups duplicate material titles', () => {
        const methods = (CourseTable as any).methods
        const titles = (CourseTable as any).computed.unmatchedCurriculumTitles.call({
            curriculumDialogTopics: [{ title: 'Current', units: [{ title: 'Unit' }] }],
            curriculumUnitTitle: methods.curriculumUnitTitle,
            curriculumDialog: { courseDate: { adopted_materials: [
                { id: 1, title: 'Old: Unit' },
                { id: 2, title: 'Old: Unit' },
                { id: 3, title: 'Current: Unit' },
            ] } },
        })
        expect(titles).toEqual(['Old: Unit'])
    })

    it('opens existing links even when the course has no assigned curriculum', async () => {
        const courseDate = { id: 318, adopted_materials: [{ id: 7, title: 'Old: Unit' }] }
        const scrollCurriculumDialogToLinkedUnit = vi.fn()
        const context = {
            assignedCurriculumId: null,
            curriculumDialogRequestId: 0,
            curriculumDialog: {},
            scrollCurriculumDialogToLinkedUnit,
        }
        await (CourseTable as any).methods.openCurriculumDialog.call(context, courseDate)
        expect(context.curriculumDialog).toEqual({ courseDate, curriculum: null, loading: false, open: true })
        expect(scrollCurriculumDialogToLinkedUnit).toHaveBeenCalledExactlyOnceWith(1)
    })

    it('unlinks an old curriculum entry without a matching current unit', async () => {
        const methods = (CourseTable as any).methods
        vi.mocked(axios.delete).mockResolvedValue({ data: null })
        const remainingMaterial = { id: 9, title: 'Current: Unit' }
        const applyCurriculumDialogCourseDate = vi.fn()
        const context = {
            curriculumDialog: { courseDate: { id: 318, adopted_materials: [
                { id: 7, title: 'Old: Unit' }, { id: 8, title: 'Old: Unit' }, remainingMaterial,
            ] } },
            curriculumUnitActionKey: null,
            curriculumUnitAdoptedMaterials: methods.curriculumUnitAdoptedMaterials,
            curriculumUnitTitle: methods.curriculumUnitTitle,
            curriculumDialogUnitActionKey: methods.curriculumDialogUnitActionKey,
            applyCurriculumDialogCourseDate,
        }
        await methods.unlinkCurriculumUnit.call(context, {}, { title: 'Old: Unit' })
        expect(axios.delete).toHaveBeenCalledTimes(2)
        expect(axios.delete).toHaveBeenNthCalledWith(1, '/api/admin/teaching/course_date_materials/7')
        expect(axios.delete).toHaveBeenNthCalledWith(2, '/api/admin/teaching/course_date_materials/8')
        expect(applyCurriculumDialogCourseDate).toHaveBeenCalledWith({ id: 318, adopted_materials: [remainingMaterial] })
    })

    it('loads the assigned curriculum when a Curriculum cell opens its dialog', async () => {
        const methods = (CourseTable as any).methods
        const curriculum = { id: 3, title: 'DGB 1', topics: [] }
        const courseDate = {
            id: 318,
            date: '2026-09-14',
            adopted_materials: [{ title: 'Grundlagen: Office 365' }],
        }
        const show = vi.fn().mockResolvedValue(curriculum)
        const scrollCurriculumDialogToLinkedUnit = vi.fn()
        const context = {
            assignedCurriculumId: 3,
            curriculumDialog: { courseDate: null, curriculum: null, loading: false, open: false },
            curriculumDialogRequestId: 0,
            curriculumStore: { show },
            scrollCurriculumDialogToLinkedUnit,
        }

        await methods.openCurriculumDialog.call(context, courseDate)

        expect(show).toHaveBeenCalledWith(3)
        expect(scrollCurriculumDialogToLinkedUnit).toHaveBeenCalledExactlyOnceWith(1)
        expect(context.curriculumDialog).toEqual({
            courseDate,
            curriculum,
            loading: false,
            open: true,
        })
    })

    it('scrolls to the first linked curriculum row after rendering and ignores an obsolete opening', async () => {
        const scroll = (CourseTable as any).methods.scrollCurriculumDialogToLinkedUnit
        const content = document.createElement('div')
        const list = document.createElement('div')
        const earlierPlan = document.createElement('div')
        const firstLink = document.createElement('div')
        const secondLink = document.createElement('div')
        earlierPlan.className = 'course-table-curriculum-dialog-unit--planned'
        firstLink.className = secondLink.className = 'course-table-curriculum-dialog-unit--linked'
        Object.defineProperties(list, { offsetTop: { value: 16 }, offsetParent: { value: content } })
        Object.defineProperties(firstLink, { offsetTop: { value: 200 }, offsetParent: { value: list } })
        Object.defineProperties(secondLink, { offsetTop: { value: 300 }, offsetParent: { value: list } })
        const context = {
            $nextTick: async () => {},
            $refs: { curriculumDialogContent: { $el: content } },
            curriculumDialogRequestId: 1,
            curriculumDialog: { open: true },
        }

        const opening = scroll.call(context, 1)
        list.append(earlierPlan, firstLink, secondLink)
        content.append(list)
        await opening
        expect(content.scrollTop).toBe(216)

        const obsoleteOpening = scroll.call(context, 1)
        context.curriculumDialogRequestId++
        content.scrollTop = 100
        await obsoleteOpening
        expect(content.scrollTop).toBe(100)

        list.replaceChildren(earlierPlan)
        await scroll.call(context, 2)
        expect(content.scrollTop).toBe(0)
    })

    it('closes and clears the Curriculum dialog', () => {
        const methods = (CourseTable as any).methods
        const context = {
            curriculumDialog: { courseDate: { id: 318 }, curriculum: { id: 3 }, loading: true, open: true },
            curriculumDialogRequestId: 4,
        }

        methods.closeCurriculumDialog.call(context)

        expect(context.curriculumDialogRequestId).toBe(5)
        expect(context.curriculumDialog).toEqual({ courseDate: null, curriculum: null, loading: false, open: false })
    })

    it('marks only curriculum units linked with the clicked date', () => {
        const methods = (CourseTable as any).methods
        const context = {
            curriculumDialog: {
                courseDate: {
                    adopted_materials: [
                        { title: 'Grundlagen: Office 365' },
                        { title: 'Schreibübungen: Schreibübungen' },
                    ],
                },
            },
            curriculumUnitAdoptedMaterials: methods.curriculumUnitAdoptedMaterials,
            curriculumUnitTitle: methods.curriculumUnitTitle,
        }

        expect(methods.isCurriculumUnitLinkedToDialogDate.call(
            context,
            { title: 'Grundlagen' },
            { title: 'Office 365' },
        )).toBe(true)
        expect(methods.isCurriculumUnitLinkedToDialogDate.call(
            context,
            { title: 'Anderes Thema' },
            { title: 'Office 365' },
        )).toBe(false)
        expect(methods.isCurriculumUnitLinkedToDialogDate.call(
            context,
            { title: 'Grundlagen' },
            { title: 'E-Mails' },
        )).toBe(false)
    })

    it('links an unlinked curriculum unit with its material cards', async () => {
        const methods = (CourseTable as any).methods
        const updatedCourseDate = {
            id: 318,
            adopted_materials: [{ id: 7, title: 'Grundlagen: Office 365' }],
        }
        vi.mocked(axios.post).mockResolvedValueOnce({
            data: {
                adopted_materials: [{ id: 7 }],
                data: updatedCourseDate,
            },
        })
        const applyCurriculumDialogCourseDate = vi.fn()
        const context = {
            applyCurriculumDialogCourseDate,
            curriculumDialog: { courseDate: { id: 318, adopted_materials: [] } },
            curriculumDialogUnitActionKey: methods.curriculumDialogUnitActionKey,
            curriculumUnitActionKey: null,
            curriculumUnitTitle: methods.curriculumUnitTitle,
            isCurriculumUnitLinkedToDialogDate: () => false,
        }
        const topic = { key: 'topic-1', title: 'Grundlagen' }
        const unit = {
            key: 'unit-1',
            title: 'Office 365',
            materials: [{ id: 11 }, { id: 11 }, { id: 12 }],
        }

        await methods.linkCurriculumUnit.call(context, topic, unit)

        expect(axios.post).toHaveBeenCalledWith(
            '/api/admin/teaching/course_dates/318/adopt-curriculum-content',
            {
                content: 'Grundlagen: Office 365',
                material_card_ids: [11, 12],
            },
        )
        expect(applyCurriculumDialogCourseDate).toHaveBeenCalledWith(updatedCourseDate)
        expect(context.curriculumUnitActionKey).toBeNull()
    })

    it('unlinks every adopted material belonging to the selected curriculum unit', async () => {
        const methods = (CourseTable as any).methods
        const refreshedCourseDate = { id: 318, adopted_materials: [] }
        const index = vi.fn().mockResolvedValue(true)
        const applyCurriculumDialogCourseDate = vi.fn()
        vi.mocked(axios.delete).mockResolvedValue({ data: null })
        const context = {
            applyCurriculumDialogCourseDate,
            curriculumDialog: { courseDate: { id: 318, adopted_materials: [] } },
            curriculumDialogUnitActionKey: methods.curriculumDialogUnitActionKey,
            curriculumUnitActionKey: null,
            curriculumUnitAdoptedMaterials: () => [{ id: 7 }, { id: 8 }],
            courseDateStore: { courseDates: [refreshedCourseDate], index },
            selected_course: { id: 18 },
        }

        await methods.unlinkCurriculumUnit.call(
            context,
            { key: 'topic-1', title: 'Grundlagen' },
            { key: 'unit-1', title: 'Office 365' },
        )

        expect(axios.delete).toHaveBeenCalledTimes(2)
        expect(axios.delete).toHaveBeenNthCalledWith(1, '/api/admin/teaching/course_date_materials/7')
        expect(axios.delete).toHaveBeenNthCalledWith(2, '/api/admin/teaching/course_date_materials/8')
        expect(index).toHaveBeenCalledWith(18)
        expect(applyCurriculumDialogCourseDate).toHaveBeenCalledWith(refreshedCourseDate)
        expect(context.curriculumUnitActionKey).toBeNull()
    })

    it('sorts active students by selected student sort mode', () => {
        const methods = (CourseTable as any).methods
        const ctx: Record<string, unknown> = {
            selected_course: {
                students_info: [
                    { id: 1, last_name: 'Zeller', first_name: 'Max', schoolclass: '2A', canceled_at: null },
                    { id: 2, last_name: 'Berger', first_name: 'Anna', schoolclass: '1B', canceled_at: null },
                    { id: 3, last_name: 'Adler', first_name: 'Eva', schoolclass: '1A', canceled_at: '2026-04-01 10:00:00' },
                    { id: 4, last_name: 'Mayer', first_name: 'Lina', schoolclass: '1A', deleted_at: '2026-04-01 10:00:00' },
                ],
            },
            students_sort_mode: 'class_last_name',
            isStudentCanceled: methods.isStudentCanceled,
            compareStudentsBySelectedSort: methods.compareStudentsBySelectedSort,
            studentClassValue: methods.studentClassValue,
        }

        const rows = (CourseTable as any).computed.sortedSelectedStudents.call(ctx)

        expect(rows.map((row: { id: number }) => row.id)).toEqual([2, 1])
    })

    it('shows last name first and moves first name, sex sign, and class to the second row', () => {
        const methods = (CourseTable as any).methods
        const ctx = {
            normalizedStudentSex: methods.normalizedStudentSex,
        }
        const student = {
            last_name: 'Ahlgrimm',
            first_name: 'Paul',
            sex: 'm',
            schoolclass: '2B',
        }

        expect(methods.studentLastName.call(ctx, student)).toBe('Ahlgrimm')
        expect(methods.studentFirstName.call(ctx, student)).toBe('Paul')
        expect(methods.studentSexIcon.call(ctx, student)).toBe('mdi-gender-male')
        expect(methods.studentSexColor.call(ctx, student)).toBe('blue')
        expect(methods.studentClassValue.call(ctx, student)).toBe('2B')
    })

    it('shows the saved student comment as safe plain text', () => {
        const methods = (CourseTable as any).methods

        expect(methods.studentComment.call({}, {
            comment: '<p>Sehr aufmerksam</p><p>Benötigt mehr Übung.</p>',
        })).toBe('Sehr aufmerksam Benötigt mehr Übung.')
        expect(methods.studentComment.call({}, { comment: '<p><br></p>' })).toBe('')
        expect(methods.studentComment.call({}, { comment: null })).toBe('')
    })

    it('builds populated student details for the hover information panel', () => {
        const methods = (CourseTable as any).methods
        const ctx = {
            normalizedStudentSex: methods.normalizedStudentSex,
            studentClassValue: methods.studentClassValue,
            studentSexTitle: methods.studentSexTitle,
        }

        expect(methods.studentTooltipDetails.call(ctx, {
            schoolclass: '2B',
            sex: 'm',
            email: 'paul@example.test',
            phone: '0123 456789',
            sem_1_grade: '2',
            sem_2_grade: '',
            behaviour_grade: 'A',
        })).toEqual([
            { label: 'Klasse', value: '2B' },
            { label: 'Geschlecht', value: 'männlich' },
            { label: 'E-Mail', value: 'paul@example.test' },
            { label: 'Telefon', value: '0123 456789' },
            { label: '1. Semester', value: '2' },
            { label: 'Verhalten gesamt', value: 'A' },
        ])
        expect(methods.studentTooltipDetails.call(ctx, {
            email: 'placeholder@example.test',
            email_is_placeholder: true,
        })).toEqual([])
    })

    it('keeps the compact weekday and date labels used in dialogs', () => {
        const methods = (CourseTable as any).methods
        const ctx = {
            getWeekdayShort: methods.getWeekdayShort,
            formatDateShort: methods.formatDateShort,
        }
        const courseDate = { date: '2026-03-02' }

        expect(methods.courseDateWeekday.call(ctx, courseDate)).toBe('Mo')
        expect(methods.courseDateDateLabel.call(ctx, courseDate)).toBe('02.03.')
    })

    it('detects free and cancelled course dates for green non-instruction columns', () => {
        const methods = (CourseTable as any).methods

        expect(methods.isFreeCourseDate.call({}, { status: ['free'] })).toBe(true)
        expect(methods.isFreeCourseDate.call({}, { status: ['entfaellt'] })).toBe(true)
        expect(methods.isFreeCourseDate.call({}, { status: [] })).toBe(false)
        expect(methods.freeCourseDateReason.call({}, { free_reason: 'Herbstferien' })).toBe('Herbstferien')
        expect(methods.freeCourseDateReason.call({}, { free_reason: '' })).toBe('Frei')
        expect(methods.freeCourseDateReason.call({}, { status: ['entfaellt'] })).toBe('Entfällt')
    })

    it('uses the student free-date background across the complete date column', () => {
        const source = readFileSync(
            resolve(process.cwd(), 'resources/js/pages/admin/teaching/overview/components/CourseTable.vue'),
            'utf8',
        )

        expect(source).toMatch(/--course-table-free-cell-background:\s*[^;]+;/u)
        expect(source.match(/background: var\(--course-table-free-cell-background\);/gu)).toHaveLength(5)
        expect(source).not.toContain('background: linear-gradient(180deg, #ecfdf3 0%, #dcfce7 100%);')
    })

    it('shows works at their corresponding dates including group-specific dates', () => {
        const methods = (CourseTable as any).methods
        const ctx: Record<string, any> = {
            sortedSelectedStudents: [{ id: 1 }, { id: 2 }, { id: 3 }],
            courseWorks: [
                {
                    id: 1,
                    type: 'GA',
                    title: 'Projekt',
                    is_group_work: true,
                    date_for_all_groups: '2026-05-10',
                    groups: [
                        { date: '2026-05-16', student_ids: [1, 2] },
                        { date: '2026-05-17', student_ids: [3, 4] },
                        { date: '2026-05-16T00:00:00.000000Z', student_ids: [5, 6] },
                    ],
                },
                {
                    id: 2,
                    type: 'SA',
                    title: 'Schularbeit',
                    is_group_work: false,
                    date_for_all_groups: '2026-05-16',
                    groups: [],
                },
            ],
        }
        Object.assign(ctx, methods)

        const assignments = methods.courseWorksForDate.call(ctx, { date: '2026-05-16' })

        expect(assignments.map((assignment: Record<string, any>) => assignment.label)).toEqual([
            'GA: Projekt (Gr. 1, 3)',
            'SA: Schularbeit (Einzelarbeit)',
        ])
        expect(assignments.map((assignment: Record<string, any>) => assignment.scope)).toEqual([
            'Gr. 1, 3',
            'Einzelarbeit',
        ])
        expect(assignments.map((assignment: Record<string, any>) => assignment.affectedStudentCount)).toEqual([4, 3])
        expect(methods.courseWorksForDate.call(ctx, { date: '2026-05-18' })).toEqual([])
    })

    it('shows a multi-day work exclusively at its start without a timeline', () => {
        const methods = (CourseTable as any).methods
        const work = {
            id: 12,
            type: 'SA',
            title: 'Schularbeit',
            is_group_work: false,
            date_for_all_groups: '2026-05-16',
            finish_until_date: '2026-05-20',
            groups: [],
        }
        const ctx: Record<string, any> = {
            courseWorks: [work],
            sortedCourseDates: [
                { date: '2026-05-16' },
                { date: '2026-05-18' },
                { date: '2026-05-20' },
            ],
            sortedSelectedStudents: [{ id: 1 }, { id: 2 }],
        }
        Object.assign(ctx, methods)

        expect(methods.courseWorksForDate.call(ctx, { date: '2026-05-16' }))
            .toMatchObject([{ id: 12, affectedStudentCount: 2 }])
        expect(methods.courseWorksForDate.call(ctx, { date: '2026-05-18' })).toEqual([])
        expect(methods.courseWorksForDate.call(ctx, { date: '2026-05-20' })).toEqual([])
        expect(methods.courseWorkTimelinesForDate.call(ctx, { date: '2026-05-16' }))
            .toEqual([])
        expect(methods.courseWorkTimelinesForDate.call(ctx, { date: '2026-05-18' }))
            .toEqual([])
        expect(methods.courseWorkTimelinesForDate.call(ctx, { date: '2026-05-20' }))
            .toEqual([])
    })

    it('keeps timeline markers in the vertical lane of their destination card', () => {
        const computed = (CourseTable as any).computed
        const methods = (CourseTable as any).methods
        const project = {
            id: 15,
            date_for_all_groups: '2026-10-05',
            finish_until_date: '2026-10-12',
            groups: [],
            is_group_work: true,
            title: 'Projekt Zusammenarbeit',
            type: 'A',
        }
        const writingExercise = {
            id: 16,
            date_for_all_groups: '2026-09-21',
            finish_until_date: '2026-10-12',
            groups: [],
            is_group_work: false,
            title: 'Schreibübungen bis Lektion 40',
            type: 'TW',
        }
        const ctx: Record<string, any> = {
            courseWorks: [project, writingExercise],
            sortedCourseDates: [
                { date: '2026-09-21' },
                { date: '2026-10-05' },
                { date: '2026-10-12' },
            ],
            sortedSelectedStudents: [],
        }
        Object.assign(ctx, methods)
        ctx.courseWorkTimelineDestinationIndexes = computed.courseWorkTimelineDestinationIndexes.call(ctx)

        expect([...ctx.courseWorkTimelineDestinationIndexes.entries()]).toEqual([
            ['16', 0],
            ['15', 0],
        ])
        expect(methods.courseWorkTimelinesForDate.call(ctx, { date: '2026-09-21' }))
            .toEqual([])
        expect(methods.courseWorkTimelinesForDate.call(ctx, { date: '2026-10-05' }))
            .toEqual([])
    })

    it('shows a work timeline only while its start or finish cell is active', () => {
        const methods = (CourseTable as any).methods
        const ctx: Record<string, any> = {
            courseWorks: [{
                id: 12,
                date_for_all_groups: '2026-05-16',
                finish_until_date: '2026-05-20',
            }],
            hoveredCourseWorkTimelineKeys: [],
            sortedCourseDates: [
                { date: '2026-05-16' },
                { date: '2026-05-18' },
                { date: '2026-05-20' },
            ],
        }
        Object.assign(ctx, methods)

        methods.activateCourseWorkTimelinesForDate.call(ctx, { date: '2026-05-16' })
        expect(ctx.hoveredCourseWorkTimelineKeys).toEqual(['work-timeline-12'])
        expect(methods.isCourseWorkTimelineVisible.call(ctx, { key: 'work-timeline-12' })).toBe(true)

        methods.activateCourseWorkTimelinesForDate.call(ctx, { date: '2026-05-18' })
        expect(ctx.hoveredCourseWorkTimelineKeys).toEqual([])

        methods.activateCourseWorkTimelinesForDate.call(ctx, { date: '2026-05-20' })
        expect(ctx.hoveredCourseWorkTimelineKeys).toEqual(['work-timeline-12'])

        methods.clearHoveredCourseWorkTimelines.call(ctx)
        expect(ctx.hoveredCourseWorkTimelineKeys).toEqual([])
    })

    it('keeps a work at its start when its later finish date has no table cell', () => {
        const methods = (CourseTable as any).methods
        const ctx: Record<string, any> = {
            courseWorks: [{
                id: 12,
                type: 'SA',
                is_group_work: false,
                date_for_all_groups: '2026-05-16',
                finish_until_date: '2026-05-19',
                groups: [],
            }],
            sortedCourseDates: [
                { date: '2026-05-16' },
                { date: '2026-05-20' },
            ],
            sortedSelectedStudents: [],
        }
        Object.assign(ctx, methods)

        expect(methods.courseWorksForDate.call(ctx, { date: '2026-05-16' })).toHaveLength(1)
        expect(methods.courseWorkTimelinesForDate.call(ctx, { date: '2026-05-16' })).toEqual([])
    })

    it('renders the arrow one date cell before the finish work', () => {
        const source = readFileSync(
            resolve(process.cwd(), 'resources/js/pages/admin/teaching/overview/components/CourseTable.vue'),
            'utf8',
        )

        expect(source).toContain('class="course-table-work-timelines"')
        expect(source).toContain('class="course-table-work-timeline-card"')
        expect(source).toContain(':style="{ gridRow: timeline.destinationIndex + 1 }"')
        expect(source).toContain("'course-table-work-timeline-card--group': timeline.work.is_group_work")
        expect(source).not.toContain('class="course-table-work-timeline-dot"')
        expect(source).toContain('class="course-table-work-timeline-line"')
        expect(source).toContain('class="course-table-work-timeline-arrow"')
        expect(source).toContain("'course-table-work-timeline--arrow': timeline.isArrow")
        expect(source).toContain("'course-table-work-timeline--visible': isCourseWorkTimelineVisible(timeline)")
        expect(source).toContain('@mouseenter="activateCourseWorkTimelinesForDate(courseDate)"')
        expect(source).toContain('@mouseleave="clearHoveredCourseWorkTimelines"')
        expect(source).toContain('height: 2px;')
        expect(source).toContain('opacity: 0;')
        expect(source).toContain('.course-table-work-timeline--visible .course-table-work-timeline-line,')
        expect(source).toContain('.course-table-work-timeline--visible .course-table-work-timeline-arrow')
        const markerStylesStart = source.indexOf('.course-table-work-timeline-card {')
        const markerStylesEnd = source.indexOf('}', markerStylesStart)

        expect(markerStylesStart).toBeGreaterThan(-1)
        expect(source.slice(markerStylesStart, markerStylesEnd)).toContain('width: 12px;')
        expect(source.slice(markerStylesStart, markerStylesEnd)).not.toContain('opacity:')
        expect(source).toContain('.course-table-work-timeline--start .course-table-work-timeline-line')
        expect(source).not.toContain('.course-table-work-timeline--finish .course-table-work-timeline-line')
    })

    it('aligns the timeline arrow with the work entry height', () => {
        const source = readFileSync(
            resolve(process.cwd(), 'resources/js/pages/admin/teaching/overview/components/CourseTable.vue'),
            'utf8',
        )

        expect(source).toContain('.course-table-work-timelines {')
        const timelineStylesStart = source.indexOf('.course-table-work-timelines {')
        const timelineStylesEnd = source.indexOf('}', timelineStylesStart)

        expect(source.slice(timelineStylesStart, timelineStylesEnd)).toContain('top: 30px;')
        expect(source.slice(timelineStylesStart, timelineStylesEnd)).not.toContain('bottom:')
        expect(source).toContain('position: absolute;')
        expect(source).toContain('left: 50%;')
        expect(source).toContain('translate: -50% 0;')
        expect(source).toMatch(/\.course-table-work-timelines \{[\s\S]*display: grid;[\s\S]*grid-auto-rows: var\(--course-table-work-card-height\);[\s\S]*row-gap: 3px;/u)
        expect(source).toMatch(/\.course-table-work-timeline \{[\s\S]*height: var\(--course-table-work-card-height\);/u)
        expect(source).toMatch(/\.course-table-work-summary \{[\s\S]*height: var\(--course-table-work-card-height\);/u)
    })

    it('keeps the add-work icon before existing works', () => {
        const source = readFileSync(
            resolve(process.cwd(), 'resources/js/pages/admin/teaching/overview/components/CourseTable.vue'),
            'utf8',
        )
        const workListStart = source.indexOf('class="course-table-work-list"')
        const addIconPosition = source.indexOf('class="course-table-work-empty-icon"', workListStart)
        const existingWorksPosition = source.indexOf('v-for="work in workSummariesForDate(courseDate)"', workListStart)

        expect(workListStart).toBeGreaterThan(-1)
        expect(addIconPosition).toBeGreaterThan(workListStart)
        expect(existingWorksPosition).toBeGreaterThan(addIconPosition)
        expect(source.slice(workListStart, addIconPosition)).not.toContain('v-if="!courseWorksForDate(courseDate).length"')
        expect(source).toContain('@click.stop="openNewWorkDialog(courseDate)"')
        expect(source).toContain("'course-table-work-list--has-work': courseWorksForDate(courseDate).length > 0")
        expect(source).toContain('.course-table-work-list--has-work {')
        expect(source).toContain('padding-top: 30px;')
    })

    it('labels work assigned to all groups as group work', () => {
        const methods = (CourseTable as any).methods
        const ctx: Record<string, any> = {}
        Object.assign(ctx, methods)

        const assignment = methods.groupWorkAssignmentForDate.call(ctx, {
            id: 3,
            type: 'TW',
            title: 'Schreibübungen',
            is_group_work: true,
            date_for_all_groups: '2026-05-16',
            groups: [
                { date: '2026-05-16', student_ids: [1, 2] },
                { date: '2026-05-16', student_ids: [3, 4] },
            ],
        }, '2026-05-16')

        expect(assignment.label).toBe('TW: Schreibübungen (Gruppenarbeit)')
        expect(assignment.scope).toBe('Gruppenarbeit')
        expect(assignment.affectedStudentCount).toBe(4)
    })

    it('marks a complete date column with the configured work type color', () => {
        const methods = (CourseTable as any).methods
        const context = {
            tableView: 'entries',
            uses_entry_areas_for_grading_schema: true,
            selected_course: {
                teaching_entry_area: {
                    entry_definitions: [
                        {
                            short_name: 'PÜ',
                            category: 'Benotung',
                            has_table_marking: true,
                            table_marking_color: 'red',
                        },
                        {
                            short_name: 'TW',
                            category: 'Benotung',
                            has_table_marking: false,
                            table_marking_color: null,
                        },
                    ],
                },
            },
            courseWorksForDate: vi.fn().mockReturnValue([{ work: { type: 'PÜ' } }]),
            courseDateColumnMarkingColor: methods.courseDateColumnMarkingColor,
        }

        expect(methods.courseDateColumnMarkingColor.call(context, { date: '2026-10-12' })).toBe('red')
        expect(methods.courseDateColumnMarkingClass.call(context, { date: '2026-10-12' }))
            .toBe('course-table-column--marked-red')

        context.courseWorksForDate.mockReturnValue([{ work: { type: 'TW' } }])
        expect(methods.courseDateColumnMarkingColor.call(context, { date: '2026-09-21' })).toBeNull()

        context.tableView = 'attendance'
        context.courseWorksForDate.mockReturnValue([{ work: { type: 'PÜ' } }])
        expect(methods.courseDateColumnMarkingColor.call(context, { date: '2026-10-12' })).toBe('red')
        expect(methods.courseDateColumnMarkingClass.call(context, { date: '2026-10-12' }))
            .toBe('course-table-column--marked-red')
    })

    it('opens the persistent work dialog for the selected date', () => {
        const methods = (CourseTable as any).methods
        const courseDate = { id: 7, date: '2026-05-16' }
        const ctx = {
            workDialog: {
                courseDate: null,
                open: false,
            },
            cancelDateWorkForm: vi.fn(),
            courseWorksForDate: vi.fn().mockReturnValue([{ id: 12 }]),
            startCreatingDateWork: vi.fn(),
        }

        methods.openWorkDialog.call(ctx, courseDate)

        expect(ctx.cancelDateWorkForm).toHaveBeenCalledTimes(1)
        expect(ctx.workDialog).toEqual({ courseDate, open: true })
        expect(ctx.startCreatingDateWork).not.toHaveBeenCalled()
    })

    it('opens an empty date directly in the new-work form', () => {
        const methods = (CourseTable as any).methods
        const courseDate = { id: 7, date: '2026-05-16' }
        const ctx = {
            workDialog: {
                courseDate: null,
                open: false,
            },
            cancelDateWorkForm: vi.fn(),
            courseWorksForDate: vi.fn().mockReturnValue([]),
            startCreatingDateWork: vi.fn(),
        }

        methods.openWorkDialog.call(ctx, courseDate)

        expect(ctx.workDialog).toEqual({ courseDate, open: true })
        expect(ctx.startCreatingDateWork).toHaveBeenCalledTimes(1)
    })

    it('opens the source work from a student cell entry', () => {
        const methods = (CourseTable as any).methods
        const entry = { teaching_course_work_id: 12, uid: 'course-work-12' }
        const work = { id: 12, title: 'Testarbeit' }
        const courseDate = { id: 7, date: '2026-05-16' }
        const ctx = {
            courseWorkEntrySavingUid: null,
            entryDialog: { courseDate, open: true, student: { id: 22 } },
            courseWorkForCellEntry: vi.fn().mockReturnValue(work),
            closeEntryDialog: vi.fn(),
            openWorkDialog: vi.fn(),
            startEditingDateWork: vi.fn(),
        }

        methods.openCourseWorkFromCellEntry.call(ctx, entry)

        expect(ctx.closeEntryDialog).toHaveBeenCalledTimes(1)
        expect(ctx.openWorkDialog).toHaveBeenCalledWith(courseDate)
        expect(ctx.startEditingDateWork).toHaveBeenCalledWith(work)
    })

    it('opens the new-work form directly when the add icon is used', () => {
        const methods = (CourseTable as any).methods
        const courseDate = { id: 7, date: '2026-05-16' }
        const ctx = {
            workDialog: {
                courseDate: null,
                open: false,
            },
            cancelDateWorkForm: vi.fn(),
            startCreatingDateWork: vi.fn(),
        }

        methods.openNewWorkDialog.call(ctx, courseDate)

        expect(ctx.cancelDateWorkForm).toHaveBeenCalledTimes(1)
        expect(ctx.workDialog).toEqual({ courseDate, open: true })
        expect(ctx.startCreatingDateWork).toHaveBeenCalledTimes(1)
    })

    it('opens the content editor with the selected course date content and cancels it', () => {
        const methods = (CourseTable as any).methods
        const courseDate = { id: 7, date: '2026-05-16', content: '<p>Bruchrechnen</p>' }
        const ctx = {
            contentDialog: {
                content: '',
                courseDate: null,
                open: false,
            },
            contentSaving: false,
            courseDateScrollKey: methods.courseDateScrollKey,
        }

        methods.openContentDialog.call(ctx, courseDate)

        expect(ctx.contentDialog).toEqual({ content: '<p>Bruchrechnen</p>', courseDate, open: true })
        expect(methods.isContentDialogCellSelected.call(ctx, courseDate)).toBe(true)

        methods.closeContentDialog.call(ctx)

        expect(ctx.contentDialog).toEqual({ content: '', courseDate: null, open: false })
    })

    it('moves the content editor between dates and saves changed content first', async () => {
        const methods = (CourseTable as any).methods
        const previousCourseDate = { id: 7, date: '2026-05-09', content: '<p>Vorheriger</p>' }
        const currentCourseDate = { id: 8, date: '2026-05-16', content: '<p>Gespeichert</p>' }
        const nextCourseDate = { id: 9, date: '2026-05-23', content: '<p>Nächster</p>' }
        const ctx: Record<string, any> = {
            contentDialog: {
                content: '<p>Geändert</p>',
                courseDate: currentCourseDate,
                open: true,
            },
            contentDialogCourseDateIndex: 1,
            contentSaving: false,
            openContentDialog: methods.openContentDialog,
            saveContentDialog: vi.fn().mockResolvedValue(true),
            sortedCourseDates: [previousCourseDate, currentCourseDate, nextCourseDate],
        }

        await methods.navigateContentDialogDate.call(ctx, 1)

        expect(ctx.saveContentDialog).toHaveBeenCalledWith(false)
        expect(ctx.contentDialog).toEqual({
            content: '<p>Nächster</p>',
            courseDate: nextCourseDate,
            open: true,
        })

        ctx.contentDialogCourseDateIndex = 2
        await methods.navigateContentDialogDate.call(ctx, -1)

        expect(ctx.saveContentDialog).toHaveBeenCalledTimes(1)
        expect(ctx.contentDialog.courseDate).toBe(currentCourseDate)
    })

    it('detects the previous and next content-editor dates', () => {
        const computed = (CourseTable as any).computed
        const methods = (CourseTable as any).methods
        const courseDates = [
            { id: 7, date: '2026-05-09' },
            { id: 8, date: '2026-05-16' },
            { id: 9, date: '2026-05-23' },
        ]
        const ctx: Record<string, any> = {
            contentDialog: { courseDate: courseDates[1], open: true },
            courseDateScrollKey: methods.courseDateScrollKey,
            sortedCourseDates: courseDates,
        }

        ctx.contentDialogCourseDateIndex = computed.contentDialogCourseDateIndex.call(ctx)

        expect(ctx.contentDialogCourseDateIndex).toBe(1)
        expect(computed.hasPreviousContentDialogDate.call(ctx)).toBe(true)
        expect(computed.hasNextContentDialogDate.call(ctx)).toBe(true)

        ctx.contentDialogCourseDateIndex = 0
        expect(computed.hasPreviousContentDialogDate.call(ctx)).toBe(false)

        ctx.contentDialogCourseDateIndex = 2
        expect(computed.hasNextContentDialogDate.call(ctx)).toBe(false)
    })

    it('copies the linked curriculum content into the Stoff draft', () => {
        const computed = (CourseTable as any).computed
        const methods = (CourseTable as any).methods
        const courseDate = {
            adopted_materials: [
                { title: 'Brüche: Addieren & Subtrahieren' },
                { title: 'Geometrie: Winkel < 90°' },
            ],
        }
        const curriculumContext = {
            contentDialog: { courseDate },
            curriculumContentForCourseDate: methods.curriculumContentForCourseDate,
        }
        const curriculumContent = computed.contentDialogCurriculumContent.call(curriculumContext)
        const ctx: Record<string, any> = {
            contentDialog: {
                content: '<p>Vorhandener Stoff</p>',
                courseDate,
                open: true,
            },
            contentDialogCurriculumContent: curriculumContent,
            contentSaving: false,
            escapeCourseContentText: methods.escapeCourseContentText,
        }

        methods.applyCurriculumContentToContentDialog.call(ctx)

        expect(curriculumContent).toEqual(['Addieren & Subtrahieren', 'Winkel < 90°'])
        expect(ctx.contentDialog.content).toBe(
            '<p>Vorhandener Stoff</p><p>Addieren &amp; Subtrahieren</p><p>Winkel &lt; 90°</p>',
        )
    })

    it('creates a safe plain-text preview from rich Termin content', () => {
        const courseDateContentPreview = (CourseTable as any).methods.courseDateContentPreview

        expect(courseDateContentPreview({
            content: '<p>Erste Zeile &amp; Text</p><p>Zweite <strong>Zeile</strong></p>',
        })).toBe('Erste Zeile & Text Zweite Zeile')
        expect(courseDateContentPreview({ content: null })).toBe('')
    })

    it('preserves supported rich-text formatting and removes unsafe tooltip markup', () => {
        const courseDateFormattedContent = (CourseTable as any).methods.courseDateFormattedContent

        expect(courseDateFormattedContent({
            content: '<h2>Übersicht</h2><p><strong>Fett</strong> und <u>unterstrichen</u></p>'
                + '<script>alert(1)</script><span onclick="alert(2)"><em>Kursiv</em></span>',
        })).toBe('<h2>Übersicht</h2><p><strong>Fett</strong> und <u>unterstrichen</u></p><em>Kursiv</em>')
    })

    it('saves edited course date content and refreshes the selected course', async () => {
        const methods = (CourseTable as any).methods
        const courseDate = { id: 7, date: '2026-05-16', content: null }
        const ctx = {
            contentDialog: {
                content: '<p>Bruchrechnen</p>',
                courseDate,
                open: true,
            },
            contentSaving: false,
            courseDateStore: {
                update: vi.fn().mockResolvedValue({ data: { ...courseDate, content: '<p>Bruchrechnen</p>' } }),
            },
            courseStore: {
                index: vi.fn().mockResolvedValue(true),
            },
            closeContentDialog: vi.fn(),
        }

        expect(await methods.saveContentDialog.call(ctx)).toBe(true)

        expect(ctx.courseDateStore.update).toHaveBeenCalledWith({
            id: 7,
            date: '2026-05-16',
            content: '<p>Bruchrechnen</p>',
        })
        expect(ctx.courseStore.index).toHaveBeenCalledTimes(1)
        expect(ctx.closeContentDialog).toHaveBeenCalledTimes(1)
        expect(ctx.contentSaving).toBe(false)
    })

    it('sends confirmed Schooltool content and retries only WebUntis after an external failure', async () => {
        const methods = (CourseTable as any).methods
        const courseDate = { id: 7, date: '2026-05-16', hours: [2], content: null }
        const draft = '<p>Teil 1 &amp; 2<br>Neue Zeile</p><p><strong>Zweiter Absatz</strong></p>'
        const saved = { ...courseDate, content: draft }
        const transfer = vi.mocked(axios.post)
            .mockResolvedValueOnce({ data: { ok: false, message: 'Bitte anmelden.' } })
            .mockResolvedValueOnce({ data: { ok: true } })
        const ctx = {
            contentDialog: { content: draft, courseDate, open: true, webUntisError: '' },
            contentSaving: false,
            showWebUntisContentAction: true,
            isFreeCourseDate: methods.isFreeCourseDate,
            selected_course: { id: 123, school_id: 456, title: 'Beispielkurs', course_dates: [saved] },
            courseDateStore: { update: vi.fn().mockResolvedValue(saved) },
            courseStore: { index: vi.fn() },
            applyUpdatedCourseDate: vi.fn(),
            notificationStore: { notify: vi.fn() },
            closeContentDialog: vi.fn(),
        }

        try {
            expect(await methods.saveContentDialog.call(ctx, true, true)).toBe(false)
            expect(ctx.contentDialog.webUntisError).toContain('In Schooltool gespeichert. Bitte anmelden.')
            expect(ctx.closeContentDialog).not.toHaveBeenCalled()
            expect(transfer).toHaveBeenCalledExactlyOnceWith(
                '/admin/teaching/course-dates/7/webuntis-stoff', { savedContent: draft },
            )

            expect(await methods.saveContentDialog.call(ctx, true, true)).toBe(true)
            expect(ctx.courseDateStore.update).toHaveBeenCalledTimes(1)
            expect(ctx.applyUpdatedCourseDate).toHaveBeenCalledExactlyOnceWith(saved, true)
            expect(transfer).toHaveBeenCalledTimes(2)
            expect(ctx.closeContentDialog).toHaveBeenCalledTimes(1)
        } finally {
            transfer.mockReset()
        }
    })

    it('does not send anything to WebUntis when Schooltool refuses the save or confirms a different date', async () => {
        const methods = (CourseTable as any).methods
        const draft = '<p>Neuer Stoff</p>'
        const courseDate = { id: 7, date: '2026-05-16', content: '<p>Anderer Stoff</p>' }
        const transfer = vi.mocked(axios.post)
        const ctx = {
            contentDialog: { content: draft, courseDate, open: true, webUntisError: '' },
            contentSaving: false,
            showWebUntisContentAction: true,
            selected_course: { id: 123, school_id: 456, course_dates: [courseDate] },
            courseDateStore: {
                update: vi.fn().mockResolvedValueOnce(false)
                    .mockResolvedValueOnce({ ...courseDate, date: '2026-05-17', content: draft }),
            },
            courseStore: { index: vi.fn().mockResolvedValue(true) },
            closeContentDialog: vi.fn(),
        }

        try {
            expect(await methods.saveContentDialog.call(ctx, true, true)).toBe(false)
            expect(ctx.courseStore.index).not.toHaveBeenCalled()
            expect(await methods.saveContentDialog.call(ctx, true, true)).toBe(false)

            expect(transfer).not.toHaveBeenCalled()
            expect(ctx.closeContentDialog).not.toHaveBeenCalled()
            expect(ctx.contentDialog.webUntisError).toContain('konnte nicht bestätigt werden')
        } finally {
            transfer.mockReset()
        }
    })

    it('changes the work date from the dialog header', () => {
        const methods = (CourseTable as any).methods
        const matchingCourseDate = { id: 8, date: '2026-05-23' }
        const ctx: Record<string, any> = {
            sortedCourseDates: [
                { id: 7, date: '2026-05-16' },
                matchingCourseDate,
            ],
            workDialog: {
                courseDate: { id: 7, date: '2026-05-16' },
                open: true,
            },
            workDialogDateEditing: true,
            workDialogForm: {
                date_for_all_groups: '2026-05-16',
                groups: [
                    { date: '2026-05-16', student_ids: [1, 2] },
                    { date: '2026-05-17', student_ids: [3, 4] },
                ],
            },
            dateKey: methods.dateKey,
            normalizeDateKey: methods.normalizeDateKey,
        }

        methods.applyWorkDialogDate.call(ctx, new Date(2026, 4, 23))

        expect(ctx.workDialogForm.date_for_all_groups).toBe('2026-05-23')
        expect(ctx.workDialogForm.groups.map((group: { date: string }) => group.date)).toEqual([
            '2026-05-23',
            '2026-05-23',
        ])
        expect(ctx.workDialog.courseDate).toBe(matchingCourseDate)
        expect(ctx.workDialogDateEditing).toBe(false)
    })

    it('opens date editing when the editable date chip is activated', () => {
        const methods = (CourseTable as any).methods
        const ctx = {
            workDialogDateEditing: false,
            workDialogFormOpen: true,
            workSaving: false,
        }

        methods.beginWorkDialogDateEditing.call(ctx)

        expect(ctx.workDialogDateEditing).toBe(true)
    })

    it('calculates and labels the calendar days between work dates', () => {
        const methods = (CourseTable as any).methods
        const computed = (CourseTable as any).computed
        const dateContext = {
            dateKey: methods.dateKey,
            normalizeDateKey: methods.normalizeDateKey,
        }
        const durationContext = {
            workDialogFormOpen: true,
            workDialogForm: {
                date_for_all_groups: '2026-03-28',
                finish_until_date: '2026-03-30',
            },
            calendarDaysBetween: (startDate: string, finishDate: string) => (
                methods.calendarDaysBetween.call(dateContext, startDate, finishDate)
            ),
        }

        expect(methods.calendarDaysBetween.call(dateContext, '2026-03-28', '2026-03-30')).toBe(2)
        expect(computed.workDialogDurationDays.call(durationContext)).toBe(2)
        expect(computed.workDialogDurationLabel.call({ workDialogDurationDays: 0 })).toBe('0 Tage')
        expect(computed.workDialogDurationLabel.call({ workDialogDurationDays: 1 })).toBe('1 Tag')
        expect(computed.workDialogDurationLabel.call({ workDialogDurationDays: 2 })).toBe('2 Tage')

        const workContext = {
            calendarDaysBetween: (startDate: string, finishDate: string) => (
                methods.calendarDaysBetween.call(dateContext, startDate, finishDate)
            ),
        }

        expect(methods.courseWorkDurationLabel.call(workContext, {
            date_for_all_groups: '2026-03-28',
            finish_until_date: '2026-04-04',
        })).toBe('7 Tage')
    })

    it('edits only the selected work-group date', () => {
        const methods = (CourseTable as any).methods
        const ctx: Record<string, any> = {
            dateKey: methods.dateKey,
            normalizeDateKey: methods.normalizeDateKey,
            workDialogGroupDateEditingIndex: null,
            workDialogGroupDateMenuOpen: false,
            workDialogGroups: [
                { date: '2026-05-16', student_ids: [1, 2] },
                { date: '2026-05-17', student_ids: [3, 4] },
            ],
            workSaving: false,
        }

        methods.beginWorkDialogGroupDateEditing.call(ctx, 1)
        expect(ctx.workDialogGroupDateEditingIndex).toBe(1)
        expect(ctx.workDialogGroupDateMenuOpen).toBe(true)

        methods.applyWorkDialogGroupDate.call(ctx, 1, new Date(2026, 4, 23))
        expect(ctx.workDialogGroups.map((group: { date: string }) => group.date)).toEqual([
            '2026-05-16',
            '2026-05-23',
        ])
        expect(ctx.workDialogGroupDateEditingIndex).toBeNull()
        expect(ctx.workDialogGroupDateMenuOpen).toBe(false)
    })

    it('closes group-date editing when its calendar is dismissed', () => {
        const methods = (CourseTable as any).methods
        const ctx = {
            workDialogGroupDateEditingIndex: 1,
            workDialogGroupDateMenuOpen: true,
        }

        methods.handleWorkDialogGroupDateMenu.call(ctx, false)

        expect(ctx.workDialogGroupDateEditingIndex).toBeNull()
        expect(ctx.workDialogGroupDateMenuOpen).toBe(false)
    })

    it('identifies course dates for highlighting in the work date picker', () => {
        const methods = (CourseTable as any).methods
        const workDialogCourseDateKeys = (CourseTable as any).computed.workDialogCourseDateKeys

        expect(workDialogCourseDateKeys.call({
            sortedCourseDates: [
                { date: '2026-05-16' },
                { date: '2026-05-23T00:00:00.000000Z' },
                { date: null },
            ],
            dateKey: methods.dateKey,
            normalizeDateKey: methods.normalizeDateKey,
        })).toEqual(['2026-05-16', '2026-05-23'])
    })

    it('uses grading entries from the area assigned to the course as work types', () => {
        const availableWorkTypes = (CourseTable as any).computed.availableWorkTypes
        const items = availableWorkTypes.call({
            selected_course: {
                teaching_entry_area: {
                    id: 15,
                    entry_definitions: [
                        { short_name: 'A', name: 'Auftrag', category: 'Benotung' },
                        { short_name: 'P', name: 'Prüfung', category: 'Benotung' },
                        { short_name: 'E', name: 'Ermahnung', category: 'Verhalten' },
                    ],
                },
            },
            selectedTeachingSchema: {
                works: [{ short_name: 'SA', name: 'Schularbeit' }],
            },
            uses_entry_areas_for_grading_schema: true,
        })

        expect(items).toEqual([
            { title: 'A - Auftrag', value: 'A' },
            { title: 'P - Prüfung', value: 'P' },
        ])
    })

    it('keeps assessment badge text neutral when the work type marks the column background', () => {
        const cellEntryColor = (CourseTable as any).methods.cellEntryColor

        expect(cellEntryColor.call({}, { kind: 'assessment', type: 'MA' })).toBeNull()
        expect(cellEntryColor.call({}, { kind: 'assessment', type: 'A' })).toBeNull()
        expect(cellEntryColor.call({}, { kind: 'assessment', type: 'X' })).toBeNull()
        expect(cellEntryColor.call({}, { kind: 'notification', type: 'MA' })).toBe('secondary')
    })

    it('colors an entry red while its email confirmation is missing', () => {
        const cellEntryColor = (CourseTable as any).methods.cellEntryColor

        expect(cellEntryColor.call({}, {
            has_pending_notification_confirmation: true,
            kind: 'assessment',
            type: 'V',
        })).toBe('error')
        expect(cellEntryColor.call({
            entryDefinitionCategory: () => 'Verhalten',
        }, {
            has_pending_notification_confirmation: false,
            kind: 'assessment',
            type: 'V',
        })).toBe('warning')
    })

    it('keeps legacy schema work types before school year 2026/27', () => {
        const availableWorkTypes = (CourseTable as any).computed.availableWorkTypes
        const items = availableWorkTypes.call({
            selected_course: {
                teaching_entry_area: {
                    id: 15,
                    entry_definitions: [{ short_name: 'A', name: 'Auftrag', category: 'Benotung' }],
                },
            },
            selectedTeachingSchema: {
                works: [{ short_name: 'SA', name: 'Schularbeit' }],
            },
            uses_entry_areas_for_grading_schema: false,
        })

        expect(items).toEqual([{ title: 'SA - Schularbeit', value: 'SA' }])
    })

    it('uses the assigned entry area for manual assessment types and grades', () => {
        const methods = (CourseTable as any).methods
        const availableEntryTypes = (CourseTable as any).computed.availableEntryTypes
        const availableEntryTypeGroups = (CourseTable as any).computed.availableEntryTypeGroups
        const availableEntryGrades = (CourseTable as any).computed.availableEntryGrades
        const context: any = {
            availableWorkTypes: [{ title: 'TW - Tageswiederholung', value: 'TW' }],
            courseWorkGradeConfigurationForType: methods.courseWorkGradeConfigurationForType,
            entryForm: { kind: 'assessment', type: 'TW' },
            selectedEntryTypeCategory: 'Benotung',
            selected_course: {
                teaching_entry_area: {
                    id: 15,
                    entry_definitions: [
                        {
                            short_name: 'TW',
                            name: 'Tageswiederholung',
                            category: 'Benotung',
                            has_properties: true,
                            properties_mode: 'fixed',
                            fixed_properties: ['+', '0', 'F'],
                        },
                        { short_name: 'V', name: 'Verwarnung', category: 'Verhalten' },
                        { short_name: 'M', name: 'Mitteilung', category: 'Weitere' },
                    ],
                },
            },
            selectedTeachingSchema: {
                works: [
                    { short_name: 'MA', name: 'Mitarbeit', grades: [{ grade: '+' }] },
                    { short_name: 'SA', name: 'Schularbeit', grades: [{ grade: '1' }] },
                ],
            },
            uses_entry_areas_for_grading_schema: true,
        }

        context.availableEntryTypeGroups = availableEntryTypeGroups.call(context)

        expect(context.availableEntryTypeGroups).toEqual([
            {
                category: 'Benotung',
                items: [{ title: 'TW - Tageswiederholung', value: 'TW' }],
            },
            {
                category: 'Verhalten',
                items: [{ title: 'V - Verwarnung', value: 'V' }],
            },
            {
                category: 'Weitere',
                items: [{ title: 'M - Mitteilung', value: 'M' }],
            },
        ])
        expect(availableEntryTypes.call(context)).toEqual([
            { title: 'TW - Tageswiederholung', value: 'TW' },
            { title: 'V - Verwarnung', value: 'V' },
            { title: 'M - Mitteilung', value: 'M' },
        ])
        expect(availableEntryGrades.call(context)).toEqual([
            { title: '+', value: '+' },
            { title: '0', value: '0' },
        ])
        expect(methods.specialGradeItemsForType.call(context, 'TW').map((item) => item.value)).toEqual(['NA', 'VL', 'F'])
    })

    it('styles entry type categories as separate color-coded cards', () => {
        const methods = (CourseTable as any).methods
        const source = readFileSync(
            resolve(process.cwd(), 'resources/js/pages/admin/teaching/overview/components/CourseTable.vue'),
            'utf8',
        )

        expect(methods.entryTypeCategoryColor('Benotung')).toBe('primary')
        expect(methods.entryTypeCategoryColor('Verhalten')).toBe('warning')
        expect(methods.entryTypeCategoryColor('Weitere')).toBe('error')
        expect(source).toContain(':data-category="group.category"')
        expect(source).toContain(':color="entryTypeCategoryColor(group.category)"')
        expect(source).toContain(".course-table-entry-type-row[data-category='Benotung']")
        expect(source).toContain(".course-table-entry-type-row[data-category='Verhalten']")
        expect(source).toContain(".course-table-entry-type-row[data-category='Weitere']")
        expect(source).toContain('background: rgba(var(--v-theme-error), 0.065);')
        expect(source.replace(/\r\n/g, '\n')).toContain('border-color: rgba(var(--v-theme-error), 0.3);\n    color: rgb(var(--v-theme-error));')
        expect(source).toContain('color: rgb(var(--v-theme-error));')
        expect(source).toContain('border-left-width: 4px;')
        expect(source).toContain('border-radius: 10px;')
    })

    it('shows only the selected entry type category until the type is deselected', () => {
        const visibleEntryTypeGroups = (CourseTable as any).computed.visibleEntryTypeGroups
        const groups = [
            { category: 'Benotung', items: [{ title: 'MA', value: 'MA' }] },
            { category: 'Verhalten', items: [{ title: 'V', value: 'V' }] },
            { category: 'Weitere', items: [{ title: 'M', value: 'M' }] },
        ]
        const context: any = {
            availableEntryTypeGroups: groups,
            entryForm: { type: 'MA' },
            selectedEntryTypeCategory: 'Benotung',
        }

        expect(visibleEntryTypeGroups.call(context)).toEqual([groups[0]])

        context.entryForm.type = ''
        context.selectedEntryTypeCategory = null

        expect(visibleEntryTypeGroups.call(context)).toEqual(groups)
    })

    it('offers the configured grades for the selected work type', () => {
        const methods = (CourseTable as any).methods
        const availableWorkGradeItems = (CourseTable as any).computed.availableWorkGradeItems
        const items = availableWorkGradeItems.call({
            courseWorkGradeConfigurationForType: methods.courseWorkGradeConfigurationForType,
            selected_course: {},
            selectedTeachingSchema: {
                works: [{
                    short_name: 'SA',
                    grades: [
                        { grade: '1', name: 'Sehr gut' },
                        { grade: '2', name: 'Gut' },
                    ],
                }],
            },
            uses_entry_areas_for_grading_schema: false,
            workDialogForm: { type: 'SA' },
        })

        expect(items).toEqual([
            { title: '1 (Sehr gut)', value: '1' },
            { title: '2 (Gut)', value: '2' },
        ])
    })

    it('uses fixed, free, and disabled grading properties from the assigned entry area', () => {
        const methods = (CourseTable as any).methods
        const ctx = {
            selected_course: {
                teaching_entry_area: {
                    id: 15,
                    entry_definitions: [
                        {
                            short_name: 'TW',
                            category: 'Benotung',
                            has_properties: true,
                            properties_mode: 'fixed',
                            fixed_properties: ['++++', '++', '+'],
                        },
                        {
                            short_name: 'PR',
                            category: 'Benotung',
                            has_properties: true,
                            properties_mode: 'free',
                            fixed_properties: [],
                        },
                        {
                            short_name: 'KO',
                            category: 'Benotung',
                            has_properties: false,
                            properties_mode: 'free',
                            fixed_properties: [],
                        },
                    ],
                },
            },
            selectedTeachingSchema: {
                works: [{ short_name: 'TW', grades: [{ grade: 'legacy' }] }],
            },
            uses_entry_areas_for_grading_schema: true,
        }

        expect(methods.courseWorkGradeConfigurationForType.call(ctx, 'TW')).toEqual({
            items: [
                { title: '++++', value: '++++' },
                { title: '++', value: '++' },
                { title: '+', value: '+' },
            ],
            mode: 'fixed',
        })
        expect(methods.courseWorkGradeConfigurationForType.call(ctx, 'PR')).toEqual({
            items: [],
            mode: 'free',
        })
        expect(methods.courseWorkGradeConfigurationForType.call(ctx, 'KO')).toEqual({
            items: [],
            mode: 'none',
        })
    })

    it('uses the saved work type to resolve the grade control in the cell dialog', () => {
        const methods = (CourseTable as any).methods
        const entry = { teaching_course_work_id: 31 }
        const ctx = {
            courseWorkForCellEntry: vi.fn().mockReturnValue({ type: 'TW' }),
            courseWorkGradeConfigurationForType: vi.fn().mockReturnValue({
                items: [{ title: '++++', value: '++++' }],
                mode: 'fixed',
            }),
            courseWorkGradeInputModeForType: methods.courseWorkGradeInputModeForType,
        }

        expect(methods.courseWorkEntryGradeItems.call(ctx, entry)).toEqual([
            { title: '++++', value: '++++' },
        ])
        expect(methods.courseWorkEntryGradeInputMode.call(ctx, entry)).toBe('fixed')
    })

    it('removes stale grades when a work type has no grading properties', () => {
        const methods = (CourseTable as any).methods
        const groups = [{
            comment: 'Weiterhin erhalten',
            grade: '2',
            grades: [{ student_id: 10, grade: '2' }],
            student_ids: [10],
        }]

        expect(methods.courseWorkGroupsForGradeInputMode.call({}, groups, 'none')).toEqual([{
            comment: 'Weiterhin erhalten',
            grade: null,
            grades: [],
            student_ids: [10],
        }])
        expect(methods.courseWorkGroupsForGradeInputMode.call({}, groups, 'free')).toBe(groups)
    })

    it('toggles a fixed work grade when its chip is clicked again', () => {
        const methods = (CourseTable as any).methods

        expect(methods.toggledCourseWorkGrade.call({}, '', '++++')).toBe('++++')
        expect(methods.toggledCourseWorkGrade.call({}, '++++', '++++')).toBe('')
        expect(methods.toggledCourseWorkGrade.call({}, '++', '++++')).toBe('++++')
    })

    it('creates a work for the date selected in the dialog', async () => {
        const methods = (CourseTable as any).methods
        useAdminStore().config = { user: { id: 7 } } as never
        const post = vi.spyOn(axios, 'post').mockResolvedValue({ data: { data: { id: 12, automation_enabled: false } } })
        const cancelDateWorkForm = vi.fn()
        const loadCourseTableData = vi.fn().mockResolvedValue(true)
        const ctx = {
            applySavedCourseWork: methods.applySavedCourseWork,
            canSaveDateWork: true,
            courseWorks: [],
            courseWorkGradeInputModeForType: vi.fn().mockReturnValue('free'),
            courseWorkGroupsForGradeInputMode: methods.courseWorkGroupsForGradeInputMode,
            cancelDateWorkForm,
            startEditingDateWork: vi.fn(),
            loadCourseTableData,
            selected_course: { id: 20 },
            workDialog: { courseDate: { date: '2026-05-16' }, open: true },
            workDialogForm: {
                automation_enabled: false,
                date_for_all_groups: '',
                description: 'Kapitel 4',
                finish_until_date: new Date(2026, 4, 20),
                finish_until_time: '14:30',
                groups: [],
                group_size: null,
                id: null,
                is_group_work: false,
                is_random_groups: false,
                status: [],
                teaching_course_id: 20,
                title: 'Schularbeit',
                type: 'SA',
            },
            workSaving: false,
            dateKey: methods.dateKey,
            normalizeDateKey: methods.normalizeDateKey,
        }

        try {
            await methods.saveDateWork.call(ctx)
            expect(post).toHaveBeenCalledExactlyOnceWith('/api/admin/teaching/course_works', {
                automation_enabled: false,
                creation_request_id: expect.any(String),
                date_for_all_groups: '2026-05-16',
                description: 'Kapitel 4',
                finish_until_date: '2026-05-20',
                finish_until_time: '14:30',
                groups: [],
                group_size: null,
                id: null,
                is_group_work: false,
                is_random_groups: false,
                status: [],
                teaching_course_id: 20,
                title: 'Schularbeit',
                type: 'SA',
            })
        } finally { post.mockRestore() }
        expect(cancelDateWorkForm).not.toHaveBeenCalled()
        expect(ctx.startEditingDateWork).toHaveBeenCalledWith({ id: 12, automation_enabled: false })
        expect(loadCourseTableData).toHaveBeenCalledWith(20, true)
        expect(ctx.courseWorks).toEqual([{ id: 12, automation_enabled: false }])
        expect(ctx.workSaving).toBe(false)
    })

    it('defaults the finish-until date to the selected dialog date', () => {
        const methods = (CourseTable as any).methods
        const ctx = {
            dateKey: methods.dateKey,
            normalizeDateKey: methods.normalizeDateKey,
            selected_course: { id: 20 },
            workDialog: { courseDate: { date: '2026-05-16' }, open: true },
        }

        const form = methods.emptyDateWorkForm.call(ctx)

        expect(form.date_for_all_groups).toBe('2026-05-16')
        expect(form.finish_until_date).toBe('2026-05-16')
    })

    it('normalizes the finish-until date when a work is opened for editing', () => {
        const methods = (CourseTable as any).methods
        const ctx: Record<string, any> = {
            cloneDateWorkGroups: methods.cloneDateWorkGroups,
            emptyDateWorkForm: vi.fn().mockReturnValue({ groups: [] }),
            isGeneratedEmptyIndividualWorkGroups: vi.fn().mockReturnValue(false),
            normalizeDateKey: methods.normalizeDateKey,
            dateKey: methods.dateKey,
            workDialogForm: {},
        }

        methods.startEditingDateWork.call(ctx, {
            id: 12,
            date_for_all_groups: '2026-05-16',
            finish_until_date: '2026-05-20T00:00:00.000000Z',
            finish_until_time: '16:45',
            groups: [],
            is_group_work: false,
            status: [],
            title: 'Schularbeit',
            type: 'SA',
        })

        expect(ctx.workDialogForm.finish_until_date).toBe('2026-05-20')
        expect(ctx.workDialogForm.finish_until_time).toBe('16:45')
    })

    it.each(['manual', 'random'])('saves selected %s groups for a points-based work before grading', async (creation) => {
        const methods = (CourseTable as any).methods
        const update = vi.fn().mockResolvedValue({ data: { id: 65 } })
        const ctx = {
            ...methods,
            canSaveDateWork: true,
            selected_course: { id: 18 },
            sortedSelectedStudents: [{ id: 12, user_id: 12 }, { id: 13, user_id: 13 }],
            courseWorkGradeInputModeForType: () => 'points',
            courseWorkStore: { update },
            applySavedCourseWork: vi.fn(),
            loadCourseTableData: vi.fn().mockResolvedValue(true),
            cancelDateWorkForm: vi.fn(),
            workDialog: { courseDate: { date: '2026-10-16' }, open: true },
            workDialogForm: {
                id: 65, type: 'A5', title: 'Erster Podcast', is_group_work: true,
                date_for_all_groups: '2026-10-16', groups: [],
            },
            workSaving: false,
        }

        if (creation === 'manual') {
            ctx.addWorkDialogGroup()
            ;(ctx.workDialogForm.groups as any[])[0].student_ids = [12, 13]
        } else {
            ctx.generateRandomWorkDialogGroups(2)
        }
        const draft = structuredClone(ctx.workDialogForm)

        await ctx.saveDateWork()

        expect(update).toHaveBeenCalledWith(expect.objectContaining({
            id: 65,
            groups: [expect.objectContaining({
                student_ids: expect.arrayContaining([12, 13]),
                date: '2026-10-16', grades: [], comments: [], points: [],
            })],
        }))
        expect(ctx.loadCourseTableData).toHaveBeenCalledWith(18, true)
        expect(ctx.cancelDateWorkForm).toHaveBeenCalledOnce()
        expect(ctx.workDialogForm).toEqual(draft)
        expect(ctx.workSaving).toBe(false)
    })

    it('updates a work while preserving its group assignments', async () => {
        const methods = (CourseTable as any).methods
        const update = vi.fn().mockResolvedValue({ data: { id: 12 } })
        const loadCourseTableData = vi.fn().mockResolvedValue(true)
        const groups = [{ date: '2026-05-16', student_ids: [1, 2], grade: '2' }]
        const ctx = {
            applySavedCourseWork: methods.applySavedCourseWork,
            canSaveDateWork: true,
            courseWorks: [{ id: 12, title: 'Alt' }],
            courseWorkGradeInputModeForType: vi.fn().mockReturnValue('free'),
            courseWorkGroupsForGradeInputMode: methods.courseWorkGroupsForGradeInputMode,
            courseWorkStore: { update },
            cancelDateWorkForm: vi.fn(),
            loadCourseTableData,
            selected_course: { id: 20 },
            workDialog: { courseDate: { date: '2026-05-16' }, open: true },
            workDialogForm: {
                date_for_all_groups: '2026-05-16',
                description: 'Überarbeitet',
                groups,
                group_size: 2,
                id: 12,
                is_group_work: true,
                is_random_groups: false,
                status: [],
                teaching_course_id: 20,
                title: 'Projekt',
                type: 'GA',
            },
            workSaving: false,
            dateKey: methods.dateKey,
            normalizeDateKey: methods.normalizeDateKey,
        }

        await methods.saveDateWork.call(ctx)

        expect(update).toHaveBeenCalledWith(expect.objectContaining({
            id: 12,
            date_for_all_groups: '2026-05-16',
            description: 'Überarbeitet',
            groups,
            is_group_work: true,
            type: 'GA',
        }))
        expect(update.mock.calls[0][0]).not.toHaveProperty('title')
        expect(loadCourseTableData).toHaveBeenCalledWith(20, true)
        expect(ctx.courseWorks).toEqual([{ id: 12 }])
    })

    it('persists changing a group work to an individual work', async () => {
        const methods = (CourseTable as any).methods
        const update = vi.fn().mockResolvedValue({ data: { id: 12 } })
        const loadCourseTableData = vi.fn().mockResolvedValue(true)
        const groups = [{ date: '2026-05-16', student_ids: [1, 2], grade: '2' }]
        const ctx = {
            applySavedCourseWork: methods.applySavedCourseWork,
            canSaveDateWork: true,
            courseWorks: [{ id: 12, title: 'Alt' }],
            courseWorkGradeInputModeForType: vi.fn().mockReturnValue('free'),
            courseWorkGroupsForGradeInputMode: methods.courseWorkGroupsForGradeInputMode,
            courseWorkStore: { update },
            cancelDateWorkForm: vi.fn(),
            loadCourseTableData,
            selected_course: { id: 20 },
            workDialog: { courseDate: { date: '2026-05-16' }, open: true },
            workDialogForm: {
                date_for_all_groups: '2026-05-16',
                description: 'Überarbeitet',
                groups,
                group_size: 2,
                id: 12,
                is_group_work: false,
                is_random_groups: false,
                status: [],
                teaching_course_id: 20,
                title: 'Projekt',
                type: 'GA',
            },
            workSaving: false,
            dateKey: methods.dateKey,
            normalizeDateKey: methods.normalizeDateKey,
        }

        await methods.saveDateWork.call(ctx)

        expect(update).toHaveBeenCalledWith(expect.objectContaining({
            groups,
            id: 12,
            is_group_work: false,
        }))
        expect(loadCourseTableData).toHaveBeenCalledWith(20, true)
    })

    it('persists only the chosen type and keeps the draft open after a failed save', async () => {
        const methods = (CourseTable as any).methods
        const update = vi.spyOn(axios, 'put')
            .mockRejectedValueOnce({ response: { data: { message: 'Typ nicht verfügbar.' } } })
            .mockResolvedValueOnce({ data: { data: { id: 12, type: 'P' } } })
        const ctx = {
            selected_course: { id: 18 },
            workDialogForm: { id: 12, type: 'A', description: 'Ungespeicherter Entwurf' },
            workMetadataInitialValue: 'A',
            workMetadataError: '',
            workDialogTypeDraft: 'P',
            workDialogTypeEditing: true,
            canConfirmDateWorkType: true,
            applySavedCourseWork: vi.fn(),
            loadCourseTableData: vi.fn(),
            saveDateWorkMetadata: methods.saveDateWorkMetadata,
            cancelDateWorkTypeEditing: methods.cancelDateWorkTypeEditing,
        }

        try {
            await methods.confirmDateWorkTypeEditing.call(ctx)
            expect(ctx.workDialogForm.type).toBe('A')
            expect(ctx.workMetadataError).toBe('Typ nicht verfügbar.')
            expect(ctx.workDialogTypeEditing).toBe(true)

            await methods.confirmDateWorkTypeEditing.call(ctx)
            expect(update).toHaveBeenLastCalledWith('/api/admin/teaching/course_works/12', { type: 'P', expected_type: 'A' })
            expect(ctx.workDialogForm).toMatchObject({ type: 'P', description: 'Ungespeicherter Entwurf' })
            expect(ctx.workDialogTypeEditing).toBe(false)
        } finally {
            update.mockRestore()
        }
    })

    it('discards the staged type when type editing is cancelled', () => {
        const methods = (CourseTable as any).methods
        const ctx = {
            workDialogForm: { id: 12, type: 'A' },
            workDialogTypeDraft: 'P',
            workDialogTypeEditing: true,
        }

        methods.cancelDateWorkTypeEditing.call(ctx)

        expect(ctx.workDialogForm.type).toBe('A')
        expect(ctx.workDialogTypeDraft).toBe('')
        expect(ctx.workDialogTypeEditing).toBe(false)
    })

    it('uses the returned groups and settings when the Arbeitsform is saved', async () => {
        const methods = (CourseTable as any).methods
        const groups = [{ student_ids: [31] }]
        const update = vi.spyOn(axios, 'put').mockResolvedValue({
            data: { data: { id: 12, is_group_work: false, groups, is_random_groups: false, group_size: null } },
        })
        const ctx = {
            selected_course: { id: 18 },
            canConfirmDateWorkMode: true,
            workDialogForm: { id: 12, is_group_work: true, group_size: 3, is_random_groups: true },
            workMetadataInitialValue: true,
            workDialogModeDraft: false,
            workDialogModeEditing: true,
            applySavedCourseWork: vi.fn(),
            loadCourseTableData: vi.fn(),
            cloneDateWorkGroups: methods.cloneDateWorkGroups,
            saveDateWorkMetadata: methods.saveDateWorkMetadata,
            cancelDateWorkModeEditing: methods.cancelDateWorkModeEditing,
        }

        try {
            await methods.confirmDateWorkModeEditing.call(ctx)
            expect(update).toHaveBeenCalledExactlyOnceWith('/api/admin/teaching/course_works/12',
                { is_group_work: false, expected_is_group_work: true })
            expect(ctx.workDialogForm).toMatchObject({ is_group_work: false, group_size: null, is_random_groups: false, groups })
            expect(ctx.workDialogModeEditing).toBe(false)
        } finally {
            update.mockRestore()
        }
    })

    it('discards the staged Arbeitsform when editing is cancelled', () => {
        const methods = (CourseTable as any).methods
        const ctx = {
            workDialogForm: { is_group_work: false },
            workDialogModeDraft: true,
            workDialogModeEditing: true,
        }

        methods.cancelDateWorkModeEditing.call(ctx)

        expect(ctx.workDialogForm.is_group_work).toBe(false)
        expect(ctx.workDialogModeDraft).toBe(false)
        expect(ctx.workDialogModeEditing).toBe(false)
    })

    it('resolves group member names from registered and imported student ids', () => {
        const methods = (CourseTable as any).methods
        const ctx = {
            sortedSelectedStudents: [
                { id: 2098, user_id: 1488, first_name: 'Anna', last_name: 'Muster' },
                { id: 2099, user_id: 1489, first_name: 'Ben', last_name: 'Beispiel' },
            ],
            registeredStudentUserId: methods.registeredStudentUserId,
            studentName: methods.studentName,
            workGroupStudentName: methods.workGroupStudentName,
        }

        expect(methods.workGroupStudentNames.call(ctx, { student_ids: [1488, 2099, 9999] })).toEqual([
            'Muster, Anna',
            'Beispiel, Ben',
            'Schüler:in #9999',
        ])
    })

    it('shows each member assessment beside the name without filling missing individual grades from a group grade', async () => {
        const pinia = createTestingPinia({ createSpy: vi.fn })
        useCourseStore(pinia).selected_course = { id: 18, course_dates: [], students_info: [
            { id: 999, user_id: 12, first_name: 'Ada', last_name: 'Alpha' },
            { id: 998, user_id: 13, first_name: 'Ben', last_name: 'Beta' },
            { id: 997, user_id: 14, first_name: 'Cora', last_name: 'Gamma' },
            { id: 996, user_id: 15, first_name: 'Dora', last_name: 'Delta' },
        ] } as never
        const wrapper = mount(CourseTable, { props: { view: 'entries' }, global: {
            plugins: [pinia], stubs: { WorkEvaluationImport: true, WorkContextCopy: true,
                ItsGridBox: { template: '<div><slot /></div>' }, CourseStudentNotes: true, CourseStudentIndicators: true,
                CurriculumPdfPreview: true, ItsRichTextEditor: true, 'v-tab': true, 'v-tabs': true, 'v-textarea': true,
                'v-date-input': true, 'v-list-subheader': true, 'v-divider': true, 'v-checkbox': true,
            },
        } })
        try {
            await flushPromises()
            const vm = wrapper.vm as any
            const work = { id: 65, teaching_course_id: 18, type: 'A5', is_group_work: true, groups: [
                { name: 'Einzelbeurteilungen', student_ids: [12, 13, 14], grade: '5', use_individual_grades: true,
                    grades: [{ student_id: '12', grade: 0 }, { student_id: 13, grade: 'NA' }] },
                { name: 'Gemeinsame Beurteilung', student_ids: [15], grade: '2', grades: [] },
            ] }
            useCourseWorkStore(pinia).courseWorks = [work] as never
            vm.startEditingDateWork(work)
            vm.workDialogTab = 'groups'
            await flushPromises()

            const groupsPanel = wrapper.get('[data-testid="course-table-work-groups-panel"]')
            const pdfButton = groupsPanel.get('[href="/api/admin/teaching/course_works/65/groups-pdf"]')
            expect(pdfButton.text()).toContain('Gruppenübersicht als PDF')
            const members = wrapper.get('[data-testid="course-table-work-group-card-0"]').findAll('.course-table-work-group-student-chip')
            expect(members.map(member => member.text().replace(/\s+/g, ' ').trim())).toEqual(['Alpha, Ada · 0', 'Beta, Ben · NA', 'Gamma, Cora'])
            expect(wrapper.get('[data-testid="course-table-work-group-card-1"]').get('.course-table-work-group-student-chip').text()).toContain('Delta, Dora')
            expect(wrapper.get('[data-testid="course-table-work-group-card-1"]').get('[aria-label="Leistung: 2"]').exists()).toBe(true)

            vm.workDialogForm.groups[0].grades = { 12: { grade: '1.5' }, 13: '' }
            await flushPromises()
            expect(members[0].get('[aria-label="Leistung: 1.5"]').exists()).toBe(true)
            expect(members[1].find('[aria-label^="Leistung:"]').exists()).toBe(false)
            expect(vm.workGroupOverviewStudentGrade(vm.workDialogForm.groups[0], 15)).toBe('')
        } finally { wrapper.unmount() }
    })

    it('recognizes empty per-student bookkeeping records as generated individual-work groups', () => {
        const methods = (CourseTable as any).methods
        const groups = [1488, 1489, 1490].map((studentId) => ({
            student_ids: [studentId],
            date: '2026-09-14',
            name: null,
            comment: null,
            grade: null,
            grades: [{ student_id: studentId, grade: '' }],
            comments: [{ student_id: studentId, comment: '' }],
            points: [],
        }))

        expect(methods.isGeneratedEmptyIndividualWorkGroups.call({}, groups)).toBe(true)
    })

    it('preserves genuine groups and individual-work records containing assessment data', () => {
        const methods = (CourseTable as any).methods

        expect(methods.isGeneratedEmptyIndividualWorkGroups.call({}, [
            { student_ids: [1488, 1489], name: 'Recherche' },
            { student_ids: [1490, 1491], name: 'Präsentation' },
        ])).toBe(false)
        expect(methods.isGeneratedEmptyIndividualWorkGroups.call({}, [
            {
                student_ids: [1488],
                grades: [{ student_id: 1488, grade: '2' }],
                comments: [{ student_id: 1488, comment: '' }],
                points: [],
            },
            {
                student_ids: [1489],
                grades: [{ student_id: 1489, grade: '' }],
                comments: [{ student_id: 1489, comment: '' }],
                points: [],
            },
        ])).toBe(false)
    })

    it('removes generated individual-work groups when an affected group work is opened', () => {
        const methods = (CourseTable as any).methods
        const generatedGroups = [1488, 1489].map((studentId) => ({
            student_ids: [studentId],
            grades: [{ student_id: studentId, grade: '' }],
            comments: [{ student_id: studentId, comment: '' }],
            points: [],
        }))
        const ctx: Record<string, any> = {
            dateKey: methods.dateKey,
            cloneDateWorkGroups: methods.cloneDateWorkGroups,
            emptyDateWorkForm: vi.fn().mockReturnValue({ groups: [] }),
            isGeneratedEmptyIndividualWorkGroups: methods.isGeneratedEmptyIndividualWorkGroups,
            normalizeDateKey: methods.normalizeDateKey,
            workDialogForm: {},
            workDialogFormOpen: false,
            workDialogTab: 'groups',
            workDialogTypeDraft: 'P',
            workDialogTypeEditing: true,
        }

        methods.startEditingDateWork.call(ctx, {
            id: 56,
            date_for_all_groups: '2026-09-14',
            groups: generatedGroups,
            is_group_work: true,
            status: [],
            title: 'Erstellen einer Idee',
            type: 'A',
        })

        expect(ctx.workDialogForm.groups).toEqual([])
        expect(ctx.workDialogFormOpen).toBe(true)
    })

    it('discards group membership changes when work editing is cancelled', () => {
        const methods = (CourseTable as any).methods
        const work = {
            id: 56,
            date_for_all_groups: '2026-09-14',
            groups: [
                {
                    student_ids: [1488],
                    grades: [{ student_id: 1488, grade: '2' }],
                    comments: [],
                    points: [],
                },
                {
                    student_ids: [1489],
                    grades: [{ student_id: 1489, grade: '1' }],
                    comments: [],
                    points: [],
                },
            ],
            is_group_work: true,
            status: [],
            title: 'Projekt',
            type: 'A',
        }
        const ctx: Record<string, any> = {
            cloneDateWorkGroups: methods.cloneDateWorkGroups,
            closeRandomGroupsDialog: vi.fn(),
            dateKey: methods.dateKey,
            emptyDateWorkForm: vi.fn().mockReturnValue({ groups: [] }),
            isGeneratedEmptyIndividualWorkGroups: vi.fn().mockReturnValue(false),
            normalizeDateKey: methods.normalizeDateKey,
            workDialogForm: {},
            workDialogFormOpen: false,
            workDialogGroupDetails: { groupIndex: null, open: false },
            workDialogTab: 'work',
            workDialogTypeDraft: '',
            workDialogTypeEditing: false,
        }

        methods.startEditingDateWork.call(ctx, work)
        ctx.workDialogGroups = ctx.workDialogForm.groups
        methods.moveWorkGroupStudentToGroup.call(ctx, 0, 1, 1488)
        methods.cancelDateWorkForm.call(ctx)

        expect(work.groups).toEqual([
            {
                student_ids: [1488],
                grades: [{ student_id: 1488, grade: '2' }],
                comments: [],
                points: [],
            },
            {
                student_ids: [1489],
                grades: [{ student_id: 1489, grade: '1' }],
                comments: [],
                points: [],
            },
        ])
        expect(ctx.workDialogForm.groups).toEqual([])
    })

    it('removes generated individual-work groups when switching to group work', () => {
        const watcher = (CourseTable as any).watch['workDialogForm.is_group_work']
        const methods = (CourseTable as any).methods
        const ctx = {
            isGeneratedEmptyIndividualWorkGroups: vi.fn().mockReturnValue(true),
            workDialogForm: { groups: [{ student_ids: [1488] }, { student_ids: [1489] }] },
            workDialogTab: 'work',
        }

        watcher.call(ctx, true, false)

        expect(ctx.isGeneratedEmptyIndividualWorkGroups).toHaveBeenCalledTimes(1)
        expect(ctx.workDialogForm.groups).toEqual([])
        expect(methods.isGeneratedEmptyIndividualWorkGroups).toBeTypeOf('function')
    })

    it('resets a tab that is unavailable after changing the work mode', () => {
        const watcher = (CourseTable as any).watch['workDialogForm.is_group_work']
        const ctx = {
            isGeneratedEmptyIndividualWorkGroups: vi.fn().mockReturnValue(false),
            workDialogForm: { groups: [] },
            workDialogTab: 'students',
        }

        watcher.call(ctx, true, false)
        expect(ctx.workDialogTab).toBe('work')

        ctx.workDialogTab = 'groups'
        watcher.call(ctx, false, true)
        expect(ctx.workDialogTab).toBe('work')
    })

    it('opens the random-group size dialog with the saved size or a default of two', () => {
        const methods = (CourseTable as any).methods
        const ctx = {
            maxRandomGroupSize: 29,
            randomGroupsDialog: { groupSize: 2, open: false },
            workDialogForm: { group_size: 4 },
        }

        methods.openRandomGroupsDialog.call(ctx)

        expect(ctx.randomGroupsDialog).toEqual({ groupSize: 4, open: true })

        ctx.workDialogForm.group_size = null
        methods.openRandomGroupsDialog.call(ctx)

        expect(ctx.randomGroupsDialog).toEqual({ groupSize: 2, open: true })
    })

    it('stores a valid random-group size and generates the groups', () => {
        const methods = (CourseTable as any).methods
        const ctx = {
            canConfirmRandomGroupSize: true,
            closeRandomGroupsDialog: vi.fn(),
            generateRandomWorkDialogGroups: vi.fn(),
            randomGroupsDialog: { groupSize: 3, open: true },
            workDialogForm: {
                group_size: null,
                groups: [],
                is_random_groups: false,
            },
        }

        methods.confirmRandomGroupSize.call(ctx)

        expect(ctx.workDialogForm).toEqual({
            group_size: 3,
            groups: [],
            is_random_groups: true,
        })
        expect(ctx.generateRandomWorkDialogGroups).toHaveBeenCalledWith(3)
        expect(ctx.closeRandomGroupsDialog).toHaveBeenCalledTimes(1)
    })

    it('creates editable random groups containing every active course student exactly once', () => {
        const methods = (CourseTable as any).methods
        const random = vi.spyOn(Math, 'random').mockReturnValue(0)
        const ctx = {
            randomGroupSizes: methods.randomGroupSizes,
            registeredStudentUserId: methods.registeredStudentUserId,
            sortedSelectedStudents: [
                { id: 101, user_id: 1 },
                { id: 102, user_id: 2 },
                { id: 103, user_id: 3 },
                { id: 104, user_id: 4 },
                { id: 105, user_id: 5 },
            ],
            workDialogForm: {
                date_for_all_groups: '2026-09-14',
                groups: [{ student_ids: [999] }],
            },
        }

        try {
            methods.generateRandomWorkDialogGroups.call(ctx, 2)
        } finally {
            random.mockRestore()
        }

        expect(ctx.workDialogForm.groups.map((group: Record<string, any>) => group.student_ids.length)).toEqual([3, 2])
        expect(ctx.workDialogForm.groups.flatMap((group: Record<string, any>) => group.student_ids).sort()).toEqual([1, 2, 3, 4, 5])
        expect(ctx.workDialogForm.groups).toEqual(expect.arrayContaining([
            expect.objectContaining({
                _is_new: true,
                date: '2026-09-14',
            }),
        ]))
    })

    it('renders work tabs without a clipping window around generated group cards', () => {
        const source = readFileSync(
            resolve('resources/js/pages/admin/teaching/overview/components/CourseTable.vue'),
            'utf8',
        )

        expect(source).not.toContain('<v-window')
        expect(source).not.toContain('<v-window-item')
        expect(source).toContain('<div v-show="workDialogTab === \'work\'">')
        expect(source).toContain('v-show="workDialogTab === \'groups\'"')
    })

    it('accepts only whole random-group sizes up to the active course roster size', () => {
        const canConfirmRandomGroupSize = (CourseTable as any).computed.canConfirmRandomGroupSize

        expect(canConfirmRandomGroupSize.call({ maxRandomGroupSize: 29, randomGroupsDialog: { groupSize: 2 } })).toBe(true)
        expect(canConfirmRandomGroupSize.call({ maxRandomGroupSize: 29, randomGroupsDialog: { groupSize: 29 } })).toBe(true)
        expect(canConfirmRandomGroupSize.call({ maxRandomGroupSize: 29, randomGroupsDialog: { groupSize: 1 } })).toBe(false)
        expect(canConfirmRandomGroupSize.call({ maxRandomGroupSize: 29, randomGroupsDialog: { groupSize: 2.5 } })).toBe(false)
        expect(canConfirmRandomGroupSize.call({ maxRandomGroupSize: 29, randomGroupsDialog: { groupSize: 30 } })).toBe(false)
    })

    it('previews the generated group sizes for the active course roster', () => {
        const computed = (CourseTable as any).computed
        const methods = (CourseTable as any).methods
        const ctx = {
            canConfirmRandomGroupSize: true,
            maxRandomGroupSize: 29,
            randomGroupSizes: methods.randomGroupSizes,
            randomGroupsDialog: { groupSize: 5 },
        }

        expect(methods.randomGroupSizes.call({}, 29, 5)).toEqual([5, 5, 5, 5, 5, 4])
        expect(computed.randomGroupSizePreview.call(ctx)).toBe('5 | 5 | 5 | 5 | 5 | 4')
    })

    it('previews the same no-singleton remainder rule used for random generation', () => {
        const methods = (CourseTable as any).methods

        expect(methods.randomGroupSizes.call({}, 11, 5)).toEqual([6, 5])
    })

    it('shows the saved random-group configuration only while editing a configured work', () => {
        const hasSavedRandomGroupConfiguration = (CourseTable as any).computed.hasSavedRandomGroupConfiguration

        expect(hasSavedRandomGroupConfiguration.call({
            workDialogForm: { id: 56, group_size: 5, is_random_groups: true },
        })).toBe(true)
        expect(hasSavedRandomGroupConfiguration.call({
            workDialogForm: { id: null, group_size: 5, is_random_groups: true },
        })).toBe(false)
        expect(hasSavedRandomGroupConfiguration.call({
            workDialogForm: { id: 56, group_size: 5, is_random_groups: false },
        })).toBe(false)
    })

    it('detects whether course students remain unassigned to a work group', () => {
        const unassignedWorkGroupStudents = (CourseTable as any).computed.unassignedWorkGroupStudents
        const hasUnassignedWorkGroupStudents = (CourseTable as any).computed.hasUnassignedWorkGroupStudents
        const registeredStudentUserId = (CourseTable as any).methods.registeredStudentUserId
        const studentName = (CourseTable as any).methods.studentName
        const sortedSelectedStudents = [
            { id: 2098, user_id: 1488, first_name: 'Anna', last_name: 'Muster' },
            { id: 2099, user_id: 1489, first_name: 'Ben', last_name: 'Beispiel' },
        ]

        const unassignedStudents = unassignedWorkGroupStudents.call({
            registeredStudentUserId,
            sortedSelectedStudents,
            studentName,
            workDialogGroups: [{ student_ids: [1488] }],
        })

        expect(unassignedStudents).toEqual([{ title: 'Beispiel, Ben', value: 1489 }])
        expect(hasUnassignedWorkGroupStudents.call({ unassignedWorkGroupStudents: unassignedStudents })).toBe(true)
        expect(hasUnassignedWorkGroupStudents.call({
            unassignedWorkGroupStudents: [],
        })).toBe(false)
    })

    it('adds an empty group using the work date', () => {
        const methods = (CourseTable as any).methods
        const ctx = {
            workDialogForm: {
                date_for_all_groups: '2026-05-16',
                groups: [],
            },
        }

        methods.addWorkDialogGroup.call(ctx)

        expect(ctx.workDialogForm.groups).toEqual([{
            _is_new: true,
            student_ids: [],
            date: '2026-05-16',
            comment: '',
            grade: '',
            grades: [],
            comments: [],
            points: [],
            use_individual_grades: false,
        }])
    })

    it('offers only students not assigned to another group', () => {
        const methods = (CourseTable as any).methods
        const ctx = {
            workDialogGroups: [
                { student_ids: [1488] },
                { _is_new: true, student_ids: [1489] },
            ],
            sortedSelectedStudents: [
                { id: 2098, user_id: 1488, first_name: 'Anna', last_name: 'Muster' },
                { id: 2099, user_id: 1489, first_name: 'Ben', last_name: 'Beispiel' },
                { id: 2100, user_id: 1490, first_name: 'Clara', last_name: 'Demo' },
            ],
            registeredStudentUserId: methods.registeredStudentUserId,
            studentName: methods.studentName,
        }

        expect(methods.workGroupStudentItems.call(ctx, 1)).toEqual([
            { title: 'Beispiel, Ben', value: 1489 },
            { title: 'Demo, Clara', value: 1490 },
        ])
    })

    it('formats the current member count for each work group', () => {
        const workGroupMemberCountTitle = (CourseTable as any).methods.workGroupMemberCountTitle

        expect(workGroupMemberCountTitle.call({}, { student_ids: [1488] })).toBe('1 Mitglied')
        expect(workGroupMemberCountTitle.call({}, { student_ids: [1488, 1489, 1490] })).toBe('3 Mitglieder')
        expect(workGroupMemberCountTitle.call({}, {})).toBe('0 Mitglieder')
    })

    it('opens and closes the selected work group details', () => {
        const methods = (CourseTable as any).methods
        const ctx = {
            workDialogGroups: [{ student_ids: [1488] }],
            workDialogGroupDetails: { groupIndex: null, open: false },
            workSaving: false,
        }

        methods.openWorkDialogGroupDetails.call(ctx, 0)
        expect(ctx.workDialogGroupDetails).toEqual({ groupIndex: 0, open: true })

        methods.closeWorkDialogGroupDetails.call(ctx)
        expect(ctx.workDialogGroupDetails).toEqual({ groupIndex: null, open: false })
    })

    it('shows every group student with their grade and comment and switches safely to individual grading', () => {
        const methods = (CourseTable as any).methods
        const group = {
            student_ids: [1488, 1489],
            grade: '2',
            grades: [],
            comments: [{ student_id: 1488, comment: 'Sauber' }],
            use_individual_grades: false,
        }
        const ctx = {
            registeredStudentUserId: methods.registeredStudentUserId,
            sortedSelectedStudents: [
                { id: 2098, user_id: 1488, first_name: 'Anna', last_name: 'Muster' },
                { id: 2099, user_id: 1489, first_name: 'Ben', last_name: 'Beispiel' },
            ],
            studentName: methods.studentName,
            workDialogGroups: [group],
            workGroupStudentComment: methods.workGroupStudentComment,
            workGroupStudentGrade: methods.workGroupStudentGrade,
            workGroupStudentName: methods.workGroupStudentName,
        }

        expect(methods.workGroupGradeRows.call(ctx, group)).toEqual([
            { comment: 'Sauber', grade: '2', studentId: 1488, studentName: 'Muster, Anna' },
            { comment: '', grade: '2', studentId: 1489, studentName: 'Beispiel, Ben' },
        ])

        methods.setWorkGroupStudentComment.call(ctx, 0, 1489, 'Mehr Details')
        methods.setWorkGroupStudentGrade.call(ctx, 0, 1489, '1')

        expect(group).toMatchObject({
            grade: '',
            grades: [
                { student_id: 1488, grade: '2' },
                { student_id: 1489, grade: '1' },
            ],
            comments: [
                { student_id: 1488, comment: 'Sauber' },
                { student_id: 1489, comment: 'Mehr Details' },
            ],
            use_individual_grades: true,
        })
    })

    it('builds individual-work grading rows for every active course student', () => {
        const computed = (CourseTable as any).computed
        const methods = (CourseTable as any).methods
        const ctx = {
            registeredStudentUserId: methods.registeredStudentUserId,
            sortedSelectedStudents: [
                { id: 2098, user_id: 1488, first_name: 'Anna', last_name: 'Muster' },
                { id: 2099, user_id: 1489, first_name: 'Ben', last_name: 'Beispiel' },
            ],
            studentName: methods.studentName,
            workDialogGroups: [{
                student_ids: [1488],
                grades: [{ student_id: 1488, grade: '2' }],
                comments: [{ student_id: 1488, comment: 'Sehr sauber' }],
            }],
            workGroupStudentComment: methods.workGroupStudentComment,
            workGroupStudentGrade: methods.workGroupStudentGrade,
        }

        expect(computed.individualWorkGradeRows.call(ctx)).toEqual([
            { comment: 'Sehr sauber', grade: '2', studentId: 1488, studentName: 'Muster, Anna' },
            { comment: '', grade: '', studentId: 1489, studentName: 'Beispiel, Ben' },
        ])
    })

    it('creates a missing individual-work group when its comment or grade changes', () => {
        const methods = (CourseTable as any).methods
        const groups: Array<Record<string, any>> = []
        const ctx = {
            ensureIndividualWorkStudentGroup: methods.ensureIndividualWorkStudentGroup,
            setWorkGroupStudentComment: methods.setWorkGroupStudentComment,
            setWorkGroupStudentGrade: methods.setWorkGroupStudentGrade,
            workDialogForm: {
                date_for_all_groups: '2026-09-21',
                groups,
            },
            workDialogGroups: groups,
            workGroupStudentComment: methods.workGroupStudentComment,
            workGroupStudentGrade: methods.workGroupStudentGrade,
        }

        methods.setIndividualWorkStudentComment.call(ctx, 1488, 'Gut erklärt')
        methods.setIndividualWorkStudentGrade.call(ctx, 1488, '1')

        expect(groups).toEqual([expect.objectContaining({
            student_ids: [1488],
            date: '2026-09-21',
            grade: '',
            grades: [{ student_id: 1488, grade: '1' }],
            comments: [{ student_id: 1488, comment: 'Gut erklärt' }],
            points: [],
            use_individual_grades: true,
        })])
    })

    it('moves a student and individual values between work groups', () => {
        const moveWorkGroupStudentToGroup = (CourseTable as any).methods.moveWorkGroupStudentToGroup
        const workDialogGroups = [
            {
                student_ids: [1488, 1489],
                grades: [{ student_id: 1488, grade: '2' }, { student_id: 1489, grade: '1' }],
                comments: [{ student_id: 1488, comment: 'Gut' }],
                points: [{ student_id: 1488, points: 18 }],
            },
            {
                student_ids: [1490],
                grades: [{ student_id: 1490, grade: '3' }],
                comments: [],
                points: [],
            },
        ]

        expect(moveWorkGroupStudentToGroup.call({ workDialogGroups }, 0, 1, 1488)).toBe(true)
        expect(workDialogGroups[0]).toMatchObject({
            student_ids: [1489],
            grades: [{ student_id: 1489, grade: '1' }],
            comments: [],
            points: [],
        })
        expect(workDialogGroups[1]).toMatchObject({
            student_ids: [1490, 1488],
            grades: [{ student_id: 1490, grade: '3' }, { student_id: 1488, grade: '2' }],
            comments: [{ student_id: 1488, comment: 'Gut' }],
            points: [{ student_id: 1488, points: 18 }],
        })
    })

    it('assigns an unassigned student to a work group', () => {
        const assignUnassignedWorkGroupStudent = (CourseTable as any).methods.assignUnassignedWorkGroupStudent
        const workDialogGroups = [{ student_ids: [1488] }]

        expect(assignUnassignedWorkGroupStudent.call({
            unassignedWorkGroupStudents: [{ title: 'Beispiel, Ben', value: 1489 }],
            workDialogGroups,
        }, 0, 1489)).toBe(true)
        expect(workDialogGroups[0].student_ids).toEqual([1488, 1489])
    })

    it('adds an unassigned student in group details and saves without changing existing assessments', async () => {
        const pinia = createTestingPinia({ createSpy: vi.fn })
        useCourseStore(pinia).selected_course = { id: 18, course_dates: [], students_info: [
            { id: 12, user_id: 12, first_name: 'Ada', last_name: 'Alpha' },
            { id: 13, user_id: 13, first_name: 'Ben', last_name: 'Beta' },
            { id: 14, user_id: 14, first_name: 'Cora', last_name: 'Gamma' },
        ] } as never
        const wrapper = mount(CourseTable, { props: { view: 'entries' }, global: {
            plugins: [pinia], stubs: {
                'v-dialog': { props: ['modelValue'], template: '<div v-if="modelValue"><slot /></div>' },
                'v-autocomplete': { props: ['items', 'modelValue', 'disabled'], template: '<div />' },
                WorkEvaluationImport: true, ItsGridBox: { template: '<div><slot /></div>' },
                CourseStudentNotes: true, CourseStudentIndicators: true, CurriculumPdfPreview: true,
                ItsRichTextEditor: true, 'v-tab': true, 'v-tabs': true, 'v-textarea': true, 'v-date-input': true,
                'v-list-subheader': true, 'v-divider': true, 'v-checkbox': true,
            },
        } })
        const work = { id: 65, teaching_course_id: 18, type: 'A5', is_group_work: true, groups: [
            { id: 1, name: 'Recherche', student_ids: [12], comment: 'Gruppenkommentar', grade: '',
                use_individual_grades: true, grades: [{ student_id: 12, grade: '2' }],
                comments: [{ student_id: 12, comment: 'Gut' }], points: [] },
            { id: 2, name: 'Präsentation', student_ids: [14], comment: 'Erhalten', grade: '1',
                grades: [], comments: [], points: [] },
        ] }
        const original = structuredClone(work)
        try {
            const vm = wrapper.vm as any
            vm.workDialog.open = true
            vm.startEditingDateWork(work)
            vm.workDialogTab = 'groups'
            await flushPromises()
            expect(wrapper.text()).toContain('Ziehe einen Namen auf die gewünschte Gruppe.')
            await wrapper.get('[data-testid="course-table-work-group-card-0"]').trigger('click')

            const selection = wrapper.getComponent('[data-testid="work-group-add-student"]')
            expect(selection.props('items')).toEqual([{ title: 'Beta, Ben', value: 13 }])
            selection.vm.$emit('update:modelValue', 13)
            await flushPromises()

            expect(selection.props('items')).toEqual([])
            expect(wrapper.text()).not.toContain('Ziehe einen Namen auf die gewünschte Gruppe.')
            expect(work).toEqual(original)
            const update = vi.fn().mockResolvedValue({ data: { id: 65 } })
            const methods = (CourseTable as any).methods
            const context = {
                ...methods, canSaveDateWork: true, selected_course: { id: 18 },
                courseWorkGradeInputModeForType: () => 'free', courseWorkStore: { update },
                applySavedCourseWork: vi.fn(), loadCourseTableData: vi.fn(), cancelDateWorkForm: vi.fn(),
                workDialog: { courseDate: null }, workDialogForm: vm.workDialogForm, workSaving: false,
            }
            await context.saveDateWork()

            expect(update).toHaveBeenCalledWith(expect.objectContaining({ groups: [
                expect.objectContaining({ ...original.groups[0], student_ids: [12, 13] }),
                expect.objectContaining(original.groups[1]),
            ] }))
        } finally { wrapper.unmount() }
    })

    it('removes a student and their individual values from a work group', () => {
        const removeWorkGroupStudent = (CourseTable as any).methods.removeWorkGroupStudent
        const workDialogGroups = [{
            student_ids: [1488, 1489],
            grades: [{ student_id: 1488, grade: '2' }, { student_id: 1489, grade: '1' }],
            comments: [{ student_id: 1488, comment: 'Gut' }],
            points: [{ student_id: 1488, points: 18 }],
        }]

        expect(removeWorkGroupStudent.call({ workDialogGroups, workSaving: false }, 0, 1488)).toBe(true)
        expect(workDialogGroups[0]).toMatchObject({
            student_ids: [1489],
            grades: [{ student_id: 1489, grade: '1' }],
            comments: [],
            points: [],
        })
    })

    it('prevents saving while a new group has no students', () => {
        const canSaveDateWork = (CourseTable as any).computed.canSaveDateWork

        expect(canSaveDateWork.call({
            availableWorkTypes: [{ value: 'A' }],
            workDialogForm: { is_group_work: true, type: 'A' },
            workDialogGroups: [{ _is_new: true, student_ids: [] }],
            workDialogModeEditing: false,
            workDialogTypeEditing: false,
            workSaving: false,
        })).toBe(false)
    })

    it('renders and removes a selected student chip in a new group with the installed autocomplete slot contract', async () => {
        const pinia = createTestingPinia({ createSpy: vi.fn })
        useCourseStore(pinia).selected_course = { id: 18, title: 'Test', students_info: [
            { id: 12, user_id: 12, first_name: 'Ada', last_name: 'Alpha' },
        ], course_dates: [] } as never
        const wrapper = mount(CourseTable, { props: { view: 'entries' }, global: {
            plugins: [pinia, createVuetify({ components: { VAutocomplete, VChip, VTextField } })],
            components: { 'v-autocomplete': VAutocomplete, 'v-chip': VChip, 'v-text-field': VTextField }, stubs: {
                'v-autocomplete': false, VAutocomplete: false, 'v-chip': false, VChip: false,
                'v-text-field': false, VTextField: false,
                'v-dialog': { props: ['modelValue'], template: '<div v-if="modelValue"><slot /></div>' },
                WorkEvaluationImport: true, ItsGridBox: { template: '<div><slot /></div>' },
                CourseStudentNotes: true, CourseStudentIndicators: true, CurriculumPdfPreview: true,
                ItsRichTextEditor: true, 'v-tab': true, 'v-tabs': true, 'v-textarea': true, 'v-date-input': true,
                'v-list-subheader': true, 'v-divider': true, 'v-checkbox': true,
            },
        } })
        try {
            await flushPromises()
            const vm = wrapper.vm as any
            vm.workDialog.open = true
            vm.workDialogFormOpen = true
            vm.workDialogTab = 'groups'
            vm.workDialogForm = { ...vm.emptyDateWorkForm(), is_group_work: true, type: 'A', groups: [{ _is_new: true, student_ids: [12] }] }
            await flushPromises()
            const chip = wrapper.get('.course-table-work-group-student-chip')
            expect(chip.text()).toContain('Alpha, Ada')
            await chip.get('.v-chip__close').trigger('click')
            expect(vm.workDialogForm.groups[0].student_ids).toEqual([])
        } finally { wrapper.unmount() }
    })

    it('removes a work from the date dialog after confirmation', async () => {
        const methods = (CourseTable as any).methods
        const destroy = vi.fn().mockResolvedValue(true)
        const loadCourseTableData = vi.fn().mockResolvedValue(true)
        const cancelDateWorkForm = vi.fn()
        const work = { id: 12, title: 'Schularbeit' }
        const ctx = {
            courseWorkStore: { destroy },
            deleteWorkDialog: { open: true, work },
            loadCourseTableData,
            selected_course: { id: 20 },
            cancelDateWorkForm,
            workDeleting: false,
            workDialogForm: { id: 12 },
        }

        await methods.confirmDeleteDateWork.call(ctx)

        expect(destroy).toHaveBeenCalledWith(12, expect.any(Function))
        expect(loadCourseTableData).toHaveBeenCalledWith(20, true)
        expect(cancelDateWorkForm).toHaveBeenCalledTimes(1)
        expect(ctx.deleteWorkDialog).toEqual({ open: false, work: null })
        expect(ctx.workDeleting).toBe(false)
    })

    it('enables attendance markers for non-free dates including future dates', () => {
        const methods = (CourseTable as any).methods
        const ctx = {
            isFreeCourseDate: methods.isFreeCourseDate,
        }

        expect(methods.isAttendanceToggleable.call(ctx, { id: 1, date: '2026-03-10', status: [] })).toBe(true)
        expect(methods.isAttendanceToggleable.call(ctx, { id: 2, date: '2026-03-09', status: [] })).toBe(true)
        expect(methods.isAttendanceToggleable.call(ctx, { id: 3, date: '2026-03-11', status: [] })).toBe(true)
        expect(methods.isAttendanceToggleable.call(ctx, { id: 4, date: '2026-03-10', status: ['free'] })).toBe(false)
        expect(methods.isAttendanceToggleable.call(ctx, { id: 5, date: '2026-03-10', status: ['entfaellt'] })).toBe(false)
    })

    it('accepts a fixed table view from the parent panel', () => {
        const viewProp = (CourseTable as any).props.view
        const activeSemesterProp = (CourseTable as any).props.activeSemester

        expect(viewProp.default).toBe('entries')
        expect(viewProp.validator('entries')).toBe(true)
        expect(viewProp.validator('attendance')).toBe(true)
        expect(viewProp.validator('plain')).toBe(false)
        expect(activeSemesterProp.default).toBe(3)
        expect(activeSemesterProp.validator(1)).toBe(true)
        expect(activeSemesterProp.validator(3)).toBe(true)
        expect(activeSemesterProp.validator(4)).toBe(false)
    })

    it('loads, caches, and force-refreshes all entries table data for the selected course', async () => {
        const methods = (CourseTable as any).methods
        const indexTableData = vi.fn()
            .mockResolvedValueOnce({
                data: [{ id: 1 }],
                behaviour_entries: [{ id: 2 }],
                course_works: [{ id: 3 }],
            })
            .mockResolvedValueOnce({
                data: [{ id: 4 }],
                behaviour_entries: [{ id: 5 }],
                course_works: [{ id: 6 }],
            })
        const ctx = {
            selected_course: { id: 16 },
            entryStore: { indexTableData, courseEntries: [] },
            behaviourEntryStore: { courseEntries: [] },
            courseWorkStore: { courseWorks: [] },
            courseTableDataCourseId: null,
            courseTableDataRequestCourseId: null,
            courseTableDataRequestPromise: null,
        }

        expect(await methods.loadCourseTableData.call(ctx, 16)).toBe(true)
        expect(await methods.loadCourseTableData.call(ctx, 16)).toBe(true)

        expect(indexTableData).toHaveBeenCalledTimes(1)
        expect(ctx.entryStore.courseEntries).toEqual([{ id: 1 }])
        expect(ctx.behaviourEntryStore.courseEntries).toEqual([{ id: 2 }])
        expect(ctx.courseWorkStore.courseWorks).toEqual([{ id: 3 }])

        expect(await methods.loadCourseTableData.call(ctx, 16, true)).toBe(true)
        expect(indexTableData).toHaveBeenCalledTimes(2)
        expect(ctx.entryStore.courseEntries).toEqual([{ id: 4 }])
        expect(ctx.behaviourEntryStore.courseEntries).toEqual([{ id: 5 }])
        expect(ctx.courseWorkStore.courseWorks).toEqual([{ id: 6 }])
    })

    it('restores the table view from the parent panel', () => {
        const methods = (CourseTable as any).methods
        const ctx = {
            tableView: 'attendance',
        }

        methods.restoreTableView.call(ctx, 'entries')
        expect(ctx.tableView).toBe('entries')

        methods.restoreTableView.call(ctx, 'attendance')
        expect(ctx.tableView).toBe('attendance')

        methods.restoreTableView.call(ctx, undefined)
        expect(ctx.tableView).toBe('entries')
    })

    it('opens a persistent bulk attendance dialog from an eligible date header', () => {
        const methods = (CourseTable as any).methods
        const ctx = {
            bulkAttendanceDialog: {
                courseDate: null,
                open: false,
                present: true,
            },
            isAttendanceToggleable: () => true,
        }
        const courseDate = { id: 7, date: '2026-03-09', status: [] }

        methods.openBulkAttendanceDialog.call(ctx, courseDate, false)

        expect(ctx.bulkAttendanceDialog).toEqual({
            courseDate,
            open: true,
            present: false,
        })
    })

    it('opens and closes the cell entry dialog for a student and course date', () => {
        const methods = (CourseTable as any).methods
        const student = { id: 10, first_name: 'Anna', last_name: 'Berger' }
        const courseDate = { id: 7, date: '2026-03-09' }
        const ctx = {
            tableView: 'entries',
            entrySaving: false,
            courseWorkEntrySavingUid: null,
            courseWorkEntryDrafts: {},
            entryDialog: {
                courseDate: null,
                open: false,
                student: null,
            },
            entryForm: {
                description: 'Alt',
                grade: '2',
                type: 'T',
            },
            entryFormOpen: true,
            cancelNewCellEntry() {
                methods.cancelNewCellEntry.call(this)
            },
            resetCourseWorkEntryDrafts: vi.fn(),
        }

        methods.openEntryDialog.call(ctx, student, courseDate)

        expect(ctx.entryDialog).toEqual({
            courseDate,
            open: true,
            student,
        })

        methods.closeEntryDialog.call(ctx)

        expect(ctx.entryDialog).toEqual({
            courseDate: null,
            open: false,
            student: null,
        })
        expect(ctx.entryFormOpen).toBe(false)
    })

    it('does not open the entry dialog while attendance is selected', () => {
        const methods = (CourseTable as any).methods
        const ctx = {
            tableView: 'attendance',
            entryDialog: {
                courseDate: null,
                open: false,
                student: null,
            },
        }

        methods.openEntryDialog.call(ctx, { id: 10 }, { id: 7 })

        expect(ctx.entryDialog.open).toBe(false)
    })

    it('shows start, finish, and duration only on the linked work entry card', () => {
        const methods = (CourseTable as any).methods
        const work = {
            date_for_all_groups: '2026-10-10',
            finish_until_date: '2026-10-12',
            finish_until_time: '14:30',
            id: 16,
            title: 'Projektarbeit',
        }
        const entry = { date: '2026-10-12', teaching_course_work_id: 16 }
        const methodContext = {
            compactCourseDateTitle: ({ date }: { date: string }) => date,
            courseWorkDurationLabel: vi.fn().mockReturnValue('3 Tage'),
            courseWorkForCellEntry: vi.fn().mockReturnValue(work),
            courseWorkGroupForCellEntry: vi.fn().mockReturnValue({ date: '2026-10-09' }),
            dateKey: methods.dateKey,
            normalizeDateKey: methods.normalizeDateKey,
        }
        const period = methods.courseWorkEntryPeriod.call(methodContext, entry)

        expect(period).toEqual({
            durationLabel: '3 Tage',
            finishDateTitle: '2026-10-12 · 14:30',
            isSameDate: false,
            startDateTitle: '2026-10-09',
        })
        expect(methodContext.courseWorkDurationLabel).toHaveBeenCalledWith({
            date_for_all_groups: '2026-10-09',
            finish_until_date: '2026-10-12',
        })
    })

    it('combines matching work start and finish dates without a zero-day duration', () => {
        const methods = (CourseTable as any).methods
        const work = {
            date_for_all_groups: '2026-10-05',
            finish_until_date: '2026-10-05',
            id: 16,
        }
        const methodContext = {
            compactCourseDateTitle: ({ date }: { date: string }) => date,
            courseWorkDurationLabel: vi.fn().mockReturnValue('0 Tage'),
            courseWorkForCellEntry: vi.fn().mockReturnValue(work),
            courseWorkGroupForCellEntry: vi.fn().mockReturnValue(null),
            dateKey: methods.dateKey,
            normalizeDateKey: methods.normalizeDateKey,
        }

        expect(methods.courseWorkEntryPeriod.call(methodContext, {
            date: '2026-10-05',
            teaching_course_work_id: 16,
        })).toEqual({
            durationLabel: '',
            finishDateTitle: '2026-10-05',
            isSameDate: true,
            startDateTitle: '2026-10-05',
        })
        expect(methodContext.courseWorkDurationLabel).not.toHaveBeenCalled()
    })

    it('shows all assessment, behaviour, and notification entries for the selected cell only', () => {
        const methods = (CourseTable as any).methods
        const ctx = {
            entryStore: {
                courseEntries: [
                    { id: 1, user_id: 10, date: '2026-03-09', type: 'T', grade: '2' },
                    { id: 2, user_id: 10, date: '2026-03-09T08:00:00', type: 'M', grade: '+' },
                    { id: 3, user_id: 11, date: '2026-03-09', type: 'T', grade: '1' },
                    { id: 4, user_id: 10, date: '2026-03-10', type: 'T', grade: '3' },
                ],
            },
            behaviourEntryStore: {
                courseEntries: [
                    { id: 5, user_id: 10, date: '2026-03-09', kind: 'behaviour', type: 'V' },
                    { id: 6, user_id: 10, date: '2026-03-09', kind: 'notification', type: 'I' },
                    { id: 7, user_id: 11, date: '2026-03-09', kind: 'behaviour', type: 'V' },
                ],
            },
            registeredStudentUserId: methods.registeredStudentUserId,
            normalizeDateKey: methods.normalizeDateKey,
            dateKey: methods.dateKey,
            studentCellEntryDateKey: methods.studentCellEntryDateKey,
        }

        const entries = methods.entriesForCell.call(ctx, { id: 10, user_id: 10 }, { date: '2026-03-09' })

        expect(entries.map((entry: { uid: string }) => entry.uid)).toEqual([
            'assessment-2',
            'assessment-1',
            'behaviour-5',
            'behaviour-6',
        ])
    })

    it('shows legacy work-derived student entries on the start date despite their stored end date', () => {
        const methods = (CourseTable as any).methods
        const workEntry = {
            id: 1,
            date: '2026-03-10',
            source: 'course_work',
            teaching_course_work_id: 12,
            type: 'A',
            user_id: 10,
        }
        const work = {
            id: 12,
            date_for_all_groups: '2026-03-09',
            finish_until_date: '2026-03-10',
        }
        const context = {
            behaviourEntryStore: { courseEntries: [] },
            courseWorks: [work],
            entryStore: { courseEntries: [workEntry] },
            sortedCourseDates: [{ date: '2026-03-09' }, { date: '2026-03-10' }],
            courseWorkForCellEntry: methods.courseWorkForCellEntry,
            courseWorkGroupForCellEntry: vi.fn().mockReturnValue(null),
            dateKey: methods.dateKey,
            normalizeDateKey: methods.normalizeDateKey,
            registeredStudentUserId: methods.registeredStudentUserId,
            studentCellEntryDateKey: methods.studentCellEntryDateKey,
        }

        expect(methods.entriesForCell.call(context, { user_id: 10 }, { date: '2026-03-10' })).toEqual([])
        expect(methods.entriesForCell.call(context, { user_id: 10 }, { date: '2026-03-09' }))
            .toEqual([expect.objectContaining({ id: 1, uid: 'assessment-1' })])

        work.finish_until_date = null

        expect(methods.entriesForCell.call(context, { user_id: 10 }, { date: '2026-03-09' }))
            .toEqual([expect.objectContaining({ id: 1, uid: 'assessment-1' })])
        expect(context.courseWorkGroupForCellEntry).toHaveBeenCalledWith(workEntry, 10)
    })

    it('separates behaviour and other entries from performance entries in table cells', () => {
        const methods = (CourseTable as any).methods
        const entries = [
            { uid: 'assessment-1', kind: 'assessment', type: 'A' },
            { uid: 'behaviour-2', kind: 'behaviour' },
            { uid: 'behaviour-3', kind: 'notification' },
            { uid: 'assessment-4', kind: 'assessment', type: 'V' },
            { uid: 'assessment-5', kind: 'assessment', type: 'W' },
        ]
        const ctx = {
            entryDefinitionCategory: vi.fn((entry: { type: 'A' | 'V' | 'W' }) => (
                { A: 'Benotung', V: 'Verhalten', W: 'Weitere' }
            )[entry.type]),
            entriesForCell: vi.fn().mockReturnValue(entries),
        }

        expect(methods.supplementaryEntriesForCell.call(ctx, { id: 10 }, { id: 7 }))
            .toEqual([entries[1], entries[2], entries[3], entries[4]])
        expect(methods.performanceEntriesForCell.call(ctx, { id: 10 }, { id: 7 }))
            .toEqual([entries[0]])
    })

    it('keeps work hover summaries short, including when a work record is unavailable', () => {
        const methods = (CourseTable as any).methods
        const workEntry = {
            uid: 'assessment-1',
            kind: 'assessment',
            source: 'course_work',
            type: 'TW',
            description: 'Ausführliche Kriterien und Rückmeldung\n'.repeat(20),
        }
        const unlinkedWorkEntry = { ...workEntry, uid: 'assessment-3', grade: '0' }
        const behaviourEntry = {
            uid: 'behaviour-2',
            kind: 'behaviour',
            type: 'V',
            description: 'Ruhig mitgearbeitet',
        }
        const ctx = {
            cellEntryKindLabel: methods.cellEntryKindLabel,
            cellEntryTypeLabel: vi.fn((entry) => entry.type),
            courseWorkForCellEntry: vi.fn((entry) => entry === workEntry ? {
                title: 'Schreibübungen bis Lektion 40',
                description: 'Bitte sehr genau arbeiten!',
            } : null),
            courseWorkStudentComment: vi.fn().mockReturnValue(workEntry.description),
            courseWorkStudentGrade: vi.fn().mockReturnValue('+'),
            entriesForCell: vi.fn().mockReturnValue([workEntry, behaviourEntry, unlinkedWorkEntry]),
            registeredStudentUserId: methods.registeredStudentUserId,
        }

        expect(methods.cellEntryHoverItems.call(ctx, { id: 10 }, { id: 7 })).toEqual([
            {
                comment: '',
                isWork: true,
                grade: '+',
                kind: 'Bewertung',
                status: undefined,
                title: 'Schreibübungen bis Lektion 40',
                type: 'TW',
                uid: 'assessment-1',
            },
            {
                comment: 'Ruhig mitgearbeitet',
                isWork: false,
                grade: '',
                kind: 'Verhalten',
                status: undefined,
                title: '',
                type: 'V',
                uid: 'behaviour-2',
            },
            {
                comment: '',
                isWork: true,
                grade: '0',
                kind: 'Bewertung',
                status: undefined,
                title: '',
                type: 'TW',
                uid: 'assessment-3',
            },
        ])
        expect(ctx.courseWorkStudentComment).not.toHaveBeenCalled()
    })

    it('compacts performance entries with the same type into one cell chip', () => {
        const methods = (CourseTable as any).methods
        const entries = [
            { uid: 'assessment-1', kind: 'assessment', type: 'MA', grade: '-', description: 'Aktiv mitgearbeitet' },
            { uid: 'assessment-2', kind: 'assessment', type: 'MA', grade: '+', description: 'Aktiv mitgearbeitet' },
            { uid: 'assessment-3', kind: 'assessment', type: 'MA', effective_grade: '+' },
            { uid: 'assessment-4', kind: 'assessment', type: 'SA', grade: '2', source: 'course_work' },
        ]
        const ctx = {
            courseWorkStudentComment: vi.fn().mockReturnValue('Super gemacht'),
            performanceEntriesForCell: vi.fn().mockReturnValue(entries),
            registeredStudentUserId: methods.registeredStudentUserId,
            sortedCompactEntryGrades: methods.sortedCompactEntryGrades,
        }

        const compactEntries = methods.compactPerformanceEntriesForCell.call(ctx, { id: 10 }, { id: 7 })

        expect(compactEntries).toHaveLength(2)
        expect(compactEntries.map((entry: Record<string, unknown>) => methods.compactCellEntryLabel.call({}, entry)))
            .toEqual(['MA: +, -', 'SA: 2'])
        expect(compactEntries.map((entry: Record<string, unknown>) => entry.description))
            .toEqual(['Aktiv mitgearbeitet', 'Super gemacht'])
    })

    it('builds compact labels for entries rendered inside table cells', () => {
        const methods = (CourseTable as any).methods

        expect(methods.compactCellEntryLabel.call({}, {
            kind: 'assessment',
            type: 'T',
            effective_grade: '2',
        })).toBe('T: 2')
        expect(methods.compactCellEntryLabel.call({}, {
            kind: 'assessment',
            type: 'M',
            grade: '+',
        })).toBe('M: +')
        expect(methods.compactCellEntryLabel.call({}, {
            kind: 'assessment',
            type: 'TW',
        })).toBe('TW: NA')
        expect(methods.compactCellEntryType.call({}, {
            type: 'TW',
        })).toBe('TW')
        expect(methods.compactCellEntryGrade.call({}, {
            effective_grade: '',
            grade: '',
        })).toBe('')
        expect(methods.compactCellEntryLabel.call({}, {
            kind: 'behaviour',
            type: 'V',
        })).toBe('V')
        expect(methods.compactCellEntryLabel.call({}, {
            kind: 'notification',
            type: 'I',
        })).toBe('I')
    })

    it('omits NA for entry types without properties', () => {
        const methods = (CourseTable as any).methods
        const context = {
            entryTypeHasProperties: methods.entryTypeHasProperties,
            selected_course: {
                teaching_entry_area: {
                    id: 15,
                    entry_definitions: [
                        { short_name: 'E', has_properties: false },
                        { short_name: 'MA', has_properties: true },
                    ],
                },
            },
            uses_entry_areas_for_grading_schema: true,
        }

        expect(methods.compactCellEntryLabel.call(context, {
            kind: 'assessment',
            type: 'E',
        })).toBe('E')
        expect(methods.compactCellEntryLabel.call(context, {
            kind: 'assessment',
            type: 'MA',
        })).toBe('MA: NA')
    })

    it('shows an open property chip only for grading entries that expect a property', () => {
        const methods = (CourseTable as any).methods
        const context = {
            entryDefinitionCategory: vi.fn((entry: { type: string }) => ({
                E: 'Verhalten',
                MA: 'Benotung',
                X: 'Benotung',
            })[entry.type]),
            entryTypeHasProperties: vi.fn((entry: { type: string }) => entry.type !== 'X'),
        }

        expect(methods.entryExpectsProperty.call(context, { kind: 'assessment', type: 'MA' })).toBe(true)
        expect(methods.entryExpectsProperty.call(context, { kind: 'assessment', type: 'E' })).toBe(false)
        expect(methods.entryExpectsProperty.call(context, { kind: 'assessment', type: 'X' })).toBe(false)
        expect(methods.entryExpectsProperty.call(context, { kind: 'behaviour', type: 'MA' })).toBe(false)
    })

    it('shows available comments in the entry card list', () => {
        const methods = (CourseTable as any).methods
        const context = {
            compactWorkAssessmentComment: methods.compactWorkAssessmentComment,
            courseWorkEntryStudentComment: vi.fn().mockReturnValue('  Sehr gute Ausarbeitung  '),
        }

        expect(methods.cellEntryListComment.call(context, {
            description: '  Gute Mitarbeit  ',
            source: 'manual',
        })).toBe('Gute Mitarbeit')
        expect(methods.cellEntryListComment.call(context, {
            source: 'course_work',
        })).toBe('Sehr gute Ausarbeitung')
        expect(methods.cellEntryListComment.call(context, {})).toBe('')
    })

    it('shows only exact deductions beneath the entry period while retaining the full work comment', () => {
        const methods = (CourseTable as any).methods
        const criteria = [
            { criterion: 'Multiple-Choice-PDF', maximum_minor: 200, earned_minor: 200, reason: 'Alles richtig.' },
            { criterion: 'Betreff', maximum_minor: 50, earned_minor: 50, reason: 'Passender Betreff.' },
            { criterion: 'Anrede', maximum_minor: 50, earned_minor: 40, reason: 'Höfliche Anrede vorhanden; nach dem Beistrich muss die Fortsetzung klein beginnen (0,2 + 0,1 + 0,1). Dieser Fehler wird nicht nochmals abgezogen.' },
            { criterion: 'Nachrichtentext', maximum_minor: 100, earned_minor: 75, reason: 'Aufgabe klar genannt. Fehler: „ihnen“ statt „Ihnen“ und „sie“ statt „Sie“ (Sprache 0,25). Link-Abzug getrennt.' },
            { criterion: 'Verabschiedung', maximum_minor: 50, earned_minor: 50, reason: 'Passende Grußformel.' },
            { criterion: 'Signatur', maximum_minor: 50, earned_minor: 0, reason: 'Name und Schule enthalten; Klasse fehlt. Keine Teilpunkte vereinbart.' },
        ]
        const adjustments = [{ label: 'Anhang', amount_minor: -50, reason: 'PDF-Anhang verlangt; E-Mail enthält stattdessen einen SharePoint-Link. Datei zugänglich.' }]
        const comment = 'Ausführlicher Bewertungskommentar bleibt gespeichert.'
        const record = { comment, evaluation_state: 'complete', total_minor: 365, criteria, adjustments }
        const work = { status: { assessment_json_imports: [{ student_id: 12, record }] } }
        const ctx = { compactWorkAssessmentComment: methods.compactWorkAssessmentComment, registeredEntryStudentId: 12, courseWorkForCellEntry: () => work,
            courseWorkEntryStudentComment: () => comment, courseWorkEntryStudentGrade: () => '3.65' }
        expect(methods.cellEntryListComment.call(ctx, { source: 'course_work' })).toBe([
            'Anrede −0,10: nach dem Beistrich muss die Fortsetzung klein beginnen',
            'Nachrichtentext −0,25: Fehler: „ihnen“ statt „Ihnen“ und „sie“ statt „Sie“',
            'Signatur −0,50: Klasse fehlt',
            'Anhang −0,50: E-Mail enthält stattdessen einen SharePoint-Link',
        ].join('\n'))
        expect(record.comment).toBe(comment)
        expect(record.criteria).toHaveLength(6)
        expect(methods.cellEntryListComment.call({ ...ctx, courseWorkEntryStudentGrade: () => '4' }, { source: 'course_work' })).toBe(comment)
        expect(methods.cellEntryListComment.call({ ...ctx, registeredEntryStudentId: 99 }, { source: 'course_work' })).toBe(comment)
    })

    it('compacts existing numeric assessment comments without a receipt and preserves unrecognized or partial text', () => {
        const methods = (CourseTable as any).methods
        const comment = 'Betreff: 0,5 / 0,5 Punkte. Passend.\nSignatur: 0,0 / 0,5 Punkte. Name enthalten; Klasse fehlt.\nAnhang: -0,5 Punkte. Link statt PDF.'
        const ctx = { compactWorkAssessmentComment: methods.compactWorkAssessmentComment, courseWorkEntryStudentComment: () => comment, courseWorkEntryStudentGrade: () => '0' }
        expect(methods.cellEntryListComment.call(ctx, { source: 'course_work' })).toBe('Signatur −0,50: Klasse fehlt\nAnhang −0,50: Link statt PDF')
        expect(methods.cellEntryListComment.call({ ...ctx, courseWorkEntryStudentComment: () => 'Betreff: 0,5 / 0,5 Punkte. Passend.', courseWorkEntryStudentGrade: () => '0.5' }, { source: 'course_work' })).toBe('')
        expect(methods.cellEntryListComment.call({ ...ctx, courseWorkEntryStudentComment: () => 'Noch offen: Punkte nicht abschließend geprüft.' }, { source: 'course_work' })).toBe('Noch offen: Punkte nicht abschließend geprüft.')
        const record = { comment, evaluation_state: 'partial', total_minor: null, criteria: [], adjustments: [] }
        expect(methods.cellEntryListComment.call({ ...ctx, registeredEntryStudentId: 12,
            courseWorkForCellEntry: () => ({ status: { assessment_json_imports: [{ student_id: 12, record }] } }) }, { source: 'course_work' })).toBe(comment)
    })

    function mountStudentEntryDialog(definitions: unknown[], initialStudentEntry = null, fromStudents = true) {
        const pinia = createTestingPinia({ createSpy: vi.fn })
        const courses = useCourseStore(pinia)
        const student = { id: 17, user_id: 38, first_name: 'Ada', last_name: 'Beispiel', schoolclass: '3Z' }
        const courseDate = { id: 1, date: '2026-10-19', hours: [2] }
        courses.uses_entry_areas_for_grading_schema = true
        courses.selected_course = {
            id: 18, school_id: 3, title: 'DGB - 3Z - 1', classes: ['3Z'], students_info: [student], course_dates: [courseDate],
            teaching_entry_area: { id: 1, entry_definitions: definitions },
            teacher_teaching_behaviour: [{ short_name: 'V', name: 'Verhalten' }],
        } as never
        useCourseDateStore(pinia).selected_courseDate = courseDate as never
        const entries = useCourseStudentEntryStore(pinia)

        const wrapper = mount(CourseTable, {
            props: fromStudents ? { entryCreationStudent: student, initialStudentEntry } : {},
            global: {
                plugins: [pinia, createVuetify()],
                stubs: {
                    'v-dialog': { props: ['modelValue'], template: '<div><slot v-if="modelValue" /></div>' },
                    'v-btn': { template: '<button><slot /></button>' },
                    'v-text-field': {
                        props: ['modelValue'],
                        emits: ['update:modelValue'],
                        template: '<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)">',
                    },
                    'v-divider': true,
                    'v-textarea': true,
                    'v-checkbox': {
                        props: ['label', 'modelValue'],
                        emits: ['update:modelValue'],
                        template: '<label><input type="checkbox" :aria-label="label" :checked="modelValue" @change="$emit(\'update:modelValue\', $event.target.checked)">{{ label }}<slot name="label" /></label>',
                    },
                    'v-list-subheader': true,
                    'v-list-item-title': true,
                    'v-date-input': true,
                    'v-tabs': true,
                    'v-tab': true,
                    'v-switch': true,
                    ItsRichTextEditor: true,
                    ItsGridBox: { template: '<div><slot /></div>' },
                    CourseStudentIndicators: true,
                    CourseStudentNotes: true,
                },
            },
        })
        return { wrapper, entries, student, courseDate }
    }

    it('saves an entry from the student overview for the chosen person and date', async () => {
        const { wrapper, entries } = mountStudentEntryDialog([{ category: 'Benotung', short_name: 'M', name: 'Mitarbeit' }])
        vi.mocked(entries.store).mockResolvedValue({ data: { id: 12 } } as never)

        try {
            await flushPromises()
            expect(wrapper.get('[data-testid="course-table-entry-dialog-meta"]').text()).toContain('Beispiel, Ada')
            const form = wrapper.get('[data-testid="course-table-cell-entry-form"]')
            const date = form.get('input[type="date"]')
            const buttons = form.findAll('button')
            const save = buttons.find(button => button.text() === 'Speichern')!
            await buttons.find(button => button.text() === 'M - Mitarbeit')!.trigger('click')
            await date.setValue('')
            expect(save.attributes()).toHaveProperty('disabled')
            await date.setValue('2026-10-19')
            await save.trigger('click')
            await flushPromises()

            expect(entries.indexTableData).not.toHaveBeenCalled()
            expect(entries.store).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({
                teaching_course_id: 18, user_id: 38, date: '2026-10-19', type: 'M',
            }))
            expect(wrapper.emitted('entry-created')).toHaveLength(1)
        } finally {
            wrapper.unmount()
        }
    })

    it.each([
        ['FW', 'Mahnung'],
        ['LA', 'Leistungsabfall'],
        ['NB', 'Nicht beurteilt'],
    ])('records %s for the selected lesson date and displays it only by the student name', async (type, name) => {
        const { wrapper, entries, student, courseDate } = mountStudentEntryDialog([
            { category: 'Weitere', short_name: type, name, sokrates_early_warning: `Frühwarnung: ${name}` },
            { category: 'Benotung', short_name: 'M', name: 'Mitarbeit' },
        ], null, false)
        const get = vi.spyOn(axios, 'get').mockResolvedValue({ data: { data: [] } })
        const writeText = vi.fn().mockResolvedValue(undefined)
        vi.stubGlobal('navigator', { clipboard: { writeText } })
        vi.mocked(entries.indexTableData).mockResolvedValue({ data: [] } as never)
        vi.mocked(entries.store).mockImplementation(async (payload) => {
            const saved = { id: 45, ...payload }
            entries.courseEntries = [saved] as never
            return { data: saved } as never
        })
        const button = (text: string) => wrapper.findAll('button').find(candidate => candidate.text() === text)!
        const badge = () => wrapper.find('th[scope="row"] button.course-table-early-warning')

        try {
            await (wrapper.vm as any).loadCourseTableData(18, true)
            await flushPromises()
            expect(badge().exists()).toBe(false)
            const cell = wrapper.get('.course-table-entry-cell--interactive')
            await cell.trigger('click')
            await wrapper.get('[data-testid="course-table-cell-add-entry"]').trigger('click')
            const form = wrapper.get('[data-testid="course-table-cell-entry-form"]')
            expect(form.text()).toContain('M - Mitarbeit')
            expect(wrapper.get('[data-testid="course-table-entry-dialog-meta"]').text()).toContain('Termin')
            await button(`${type} - ${name}`).trigger('click')
            await flushPromises()
            expect(form.find('input[type="date"]').exists()).toBe(false)
            await button('KI-Auftrag kopieren').trigger('click')
            await flushPromises()
            expect(writeText).toHaveBeenCalledWith(expect.stringContaining(`Ablagedatum für put-pdf: ${courseDate.date}`))
            await button('Speichern').trigger('click')
            await flushPromises()

            expect(entries.store).toHaveBeenCalledExactlyOnceWith({
                teaching_course_id: 18, user_id: student.user_id, type, date: courseDate.date, grade: null, description: null,
            })
            expect(badge().text()).toContain('Frühwarnungen (1)')
            expect(cell.text()).not.toContain(type)
            const details = wrapper.get('[data-testid="course-table-cell-entry-card-assessment-45"]')
            expect(details.text()).toContain('19.10.2026')
            expect(wrapper.get('[data-testid="course-table-entry-dialog-meta"]').text()).not.toContain('Termin')
        } finally { get.mockRestore(); vi.unstubAllGlobals(); wrapper.unmount() }
    })

    it.each([
        ['FW', 'Frühwarnung', 'Frühwarnung: Mahnung', true],
        ['V', 'Vereinbarung', null, false],
    ])('offers configured notifications for %s after saving and confirming required PDFs', async (type, name, sokrates, fromStudents) => {
        const definition = { category: 'Weitere', short_name: type, name, sokrates_early_warning: sokrates,
            eduflow_info: true, has_notifications: true, notification_recipients: ['parents'] }
        const { wrapper, entries, student, courseDate } = mountStudentEntryDialog([definition], null, fromStudents)
        const saved = { id: 12, user_id: student.user_id, teaching_course_id: 18, type, date: courseDate.date }
        vi.mocked(entries.store).mockResolvedValueOnce(false)
            .mockResolvedValueOnce({ data: {} } as never)
            .mockImplementationOnce(async () => {
                entries.courseEntries = [saved] as never
                return { data: saved } as never
            })
        vi.mocked(entries.notificationRecipients).mockResolvedValue([
            { key: 'parent', group_label: 'Eltern', recipient_label: 'Beispiel', available: true },
        ] as never)
        const notifications = () => wrapper.find('[data-testid="course-table-entry-notifications-12"]')
        const eduflow = () => wrapper.find('input[aria-label="edu.FLOW"]')
        const form = () => wrapper.get('[data-testid="course-table-cell-entry-form"]')
        const findButton = (text: string) => wrapper.findAll('button').find(button => button.text() === text)!
        const createdBeforePdf = { created_at: '2026-10-19T13:05:00Z' }
        const pdfStatus = sokrates ? vi.spyOn(axios, 'get')
            .mockResolvedValueOnce({ data: { data: [] } })
            .mockResolvedValueOnce({ data: { ready: false, ...createdBeforePdf } }) : null

        try {
            await flushPromises()
            if (!fromStudents) {
                ;(wrapper.vm as any).openEntryDialog(student, courseDate)
                await flushPromises()
                await wrapper.get('[data-testid="course-table-cell-add-entry"]').trigger('click')
            } else {
                await form().get('input[type="date"]').setValue(courseDate.date)
            }
            await findButton(`${type} - ${name}`).trigger('click')
            expect(eduflow().exists()).toBe(false)
            expect(findButton('Per E-Mail informieren')).toBeUndefined()
            expect(entries.previewNotificationRecipients).not.toHaveBeenCalled()

            for (let attempt = 0; attempt < 2; attempt++) {
                await findButton('Speichern').trigger('click')
                await flushPromises()
                expect(form().exists()).toBe(true)
                expect(eduflow().exists()).toBe(false)
                expect(notifications().exists()).toBe(false)
                expect(entries.notificationRecipients).not.toHaveBeenCalled()
                expect(wrapper.emitted('entry-created')).toBeUndefined()
            }

            await findButton('Speichern').trigger('click')
            await flushPromises()
            expect(wrapper.find('[data-testid="course-table-cell-entry-form"]').exists()).toBe(false)
            if (pdfStatus) {
                expect(wrapper.get('[data-testid="course-table-waiting-for-warning-pdf"]').text()).toContain('Warten auf PDF-Datei')
                expect(findButton('edu.FLOW-Auftrag kopieren')).toBeUndefined()
                expect(wrapper.text()).toMatch(/Angelegt am.*15:05 Uhr/)
                expect(notifications().exists()).toBe(false)
                expect(eduflow().exists()).toBe(false)
                expect(findButton('Per E-Mail informieren')).toBeUndefined()
                expect(entries.notificationRecipients).not.toHaveBeenCalled()
                pdfStatus.mockResolvedValueOnce({ data: {
                    ready: true,
                    ...createdBeforePdf,
                    eduflow_recipients: [
                        { key: 'p', recipient_type: 'parents', recipient_label: 'Elternteil Beispiel', email: 'eltern@example.test' },
                        { key: 'k', recipient_type: 'class_teacher', recipient_label: 'KV Beispiel', email: 'kv@example.test' },
                        { key: 's', recipient_type: 'student', recipient_label: 'Ada Beispiel', email: 'ada@example.test' },
                    ],
                } })
                await findButton('PDF-Status prüfen').trigger('click')
                await flushPromises()
                expect(wrapper.find('[data-testid="course-table-waiting-for-warning-pdf"]').exists()).toBe(false)
            }
            expect(eduflow().element.checked).toBe(true)
            expect(entries.store).toHaveBeenLastCalledWith({
                teaching_course_id: 18, user_id: 38, type, date: courseDate.date, grade: null, description: null,
            })
            expect(entries.sendNotifications).not.toHaveBeenCalled()

            if (sokrates) {
                expect(notifications().text()).toContain('Beide Eltern · Kenntnisnahme')
                expect(notifications().text()).toContain('eltern@example.test')
                expect(notifications().text()).toContain('kv@example.test')
                expect(notifications().text()).toContain('ada@example.test')
                expect(notifications().findAll('input[type="checkbox"]')).toHaveLength(1)
                expect(findButton('Per E-Mail informieren')).toBeUndefined()
                expect(entries.notificationRecipients).not.toHaveBeenCalled()
                expect(wrapper.text()).toContain('Original-PDF herunterladen')
                const writeText = vi.fn().mockResolvedValue(undefined)
                vi.stubGlobal('navigator', { clipboard: { writeText } })
                try {
                    await findButton('edu.FLOW-Auftrag kopieren').trigger('click')
                    await flushPromises()
                    expect(writeText).toHaveBeenCalledExactlyOnceWith(expect.stringContaining('Verwende den Chat „edu.FLOW“'))
                    expect(writeText.mock.calls[0][0]).toContain('/12/sokrates-pdf')
                    expect(writeText.mock.calls[0][0]).toContain('eltern@example.test')
                    expect(writeText.mock.calls[0][0]).toContain('warte auf meine ausdrückliche Versandfreigabe')
                } finally {
                    vi.unstubAllGlobals()
                }
            } else {
                expect(notifications().exists()).toBe(true)
                expect(findButton('Per E-Mail informieren').attributes('disabled')).toBeUndefined()
                expect(entries.notificationRecipients).toHaveBeenCalledExactlyOnceWith(12)
                vi.mocked(entries.sendNotifications).mockResolvedValue([
                    { key: 'parent', informed_at: '2026-10-19T10:00:00Z' },
                ] as never)
                await findButton('Per E-Mail informieren').trigger('click')
                await flushPromises()
                expect(entries.sendNotifications).toHaveBeenCalledExactlyOnceWith(12, ['parent'])
                expect(notifications().text()).toContain('Informiert:')
            }

            await eduflow().setValue(false)
            expect(findButton('edu.FLOW-Auftrag kopieren')).toBeUndefined()
            vi.mocked(entries.update).mockResolvedValue({ data: { ...saved, eduflow_info: false } } as never)
            await findButton('Speichern').trigger('click')
            await flushPromises()
            expect(entries.update).toHaveBeenCalledWith(expect.objectContaining({ id: 12, eduflow_info: false }))
            expect(entries.sendNotifications).toHaveBeenCalledTimes(sokrates ? 0 : 1)
        } finally {
            pdfStatus?.mockRestore()
            wrapper.unmount()
        }
    })

    it.each([
        ['assessment', { type: 'FW', description: 'Gespeicherte Frühwarnung', eduflow_info: false }, true],
        ['assessment', { type: 'FW', description: 'Aus einer Arbeit', source: 'course_work' }, false],
        ['behaviour', { type: 'V', kind: 'behaviour', description: 'Gespeicherter Verhaltenseintrag' }, true],
        ['evaluation', { category_name: 'Teamarbeit', semester: 1, value: 'Gut' }, false],
    ])('opens a saved %s record with its normal edit access', async (source, fields, editable) => {
        const entry = { id: 21, user_id: 38, teaching_course_id: 18, date: '2026-10-19', ...fields }
        const { wrapper, entries } = mountStudentEntryDialog([
            { category: 'Weitere', short_name: 'FW', name: 'Frühwarnung', eduflow_info: true },
        ], { entry, source })
        const hasEduflow = source === 'assessment' && editable
        try {
            await flushPromises()
            expect(wrapper.find('[data-testid="course-table-cell-entry-form"]').exists()).toBe(false)
            expect(wrapper.find(`[data-testid="course-table-cell-entry-edit-form-${source}-21"]`).exists()).toBe(editable)
            if (source === 'evaluation') {
                expect(wrapper.get('[data-testid="course-table-category-evaluation"]').text()).toContain('Teamarbeit')
            } else {
                expect(wrapper.get(`[data-testid="course-table-cell-entry-card-${source}-21"]`).text())
                    .toContain(editable ? fields.description : 'Aus Arbeit')
            }
            expect(wrapper.find('input[aria-label="edu.FLOW"]').exists()).toBe(hasEduflow)
            if (hasEduflow) expect(wrapper.get('input[aria-label="edu.FLOW"]').element.checked).toBe(false)
            expect(entries.store).not.toHaveBeenCalled()
            expect(entries.sendNotifications).not.toHaveBeenCalled()
        } finally { wrapper.unmount() }
    })

    it.each(['+', '0', '~'])('saves and reopens a new sign entry %s for the selected student and date', async (grade) => {
        const methods = (CourseTable as any).methods
        const store = vi.fn().mockResolvedValue({ data: { id: 12 } })
        const ctx = {
            canSaveCellEntry: true,
            entrySaving: false,
            entryStore: { store },
            selected_course: { id: 20 },
            selectedEntryTypeCategory: 'Benotung',
            registeredEntryStudentId: 10,
            entryDialog: { courseDate: { date: '2026-03-09' } },
            entryForm: {
                description: 'Gute Mitarbeit',
                grade,
                type: 'M',
            },
            entryFormOpen: true,
            normalizeDateKey: methods.normalizeDateKey,
            dateKey: methods.dateKey,
            cancelNewCellEntry() {
                methods.cancelNewCellEntry.call(this)
            },
        }

        await methods.saveCellEntry.call(ctx)

        expect(store).toHaveBeenCalledWith({
            teaching_course_id: 20,
            user_id: 10,
            type: 'M',
            grade,
            date: '2026-03-09',
            description: 'Gute Mitarbeit',
        })
        expect(ctx.entryFormOpen).toBe(false)
        expect(ctx.entrySaving).toBe(false)
        const reloaded: any = { canModifyCellEntry: methods.canModifyCellEntry }
        methods.startEditingCellEntry.call(reloaded, { id: 12, kind: 'assessment', type: 'M', grade, uid: 'entry-12' })
        expect(reloaded.entryForm.grade).toBe(grade)
    })

    it('does not send email as a side effect of creating an entry', async () => {
        const methods = (CourseTable as any).methods
        const store = vi.fn().mockResolvedValue({ data: { id: 12 } })
        const sendNotifications = vi.fn().mockResolvedValue([
            { key: 'class-head', informed_at: '2026-03-09T10:00:00+00:00' },
            { key: 'mother', informed_at: '2026-03-09T10:00:00+00:00' },
        ])
        const ctx = {
            canSaveCellEntry: true,
            entryNotificationLoading: false,
            entrySaving: false,
            entryStore: { sendNotifications, store },
            selected_course: { id: 20 },
            selectedEntryNotificationRecipientKeys: ['class-head', 'mother'],
            selectedEntryTypeCategory: 'Verhalten',
            registeredEntryStudentId: 10,
            entryDialog: { courseDate: { date: '2026-03-09' } },
            entryForm: {
                description: 'Bitte informieren',
                grade: '',
                id: null,
                type: 'V',
            },
            normalizeDateKey: methods.normalizeDateKey,
            dateKey: methods.dateKey,
            cancelNewCellEntry: vi.fn(),
            selectedCellEntryUid: null,
        }

        await methods.saveCellEntry.call(ctx)

        expect(store).toHaveBeenCalledWith({
            teaching_course_id: 20,
            user_id: 10,
            type: 'V',
            grade: null,
            date: '2026-03-09',
            description: 'Bitte informieren',
        })
        expect(sendNotifications).not.toHaveBeenCalled()
        expect(ctx.cancelNewCellEntry).toHaveBeenCalledTimes(1)
        expect(ctx.entrySaving).toBe(false)
    })

    it('opens manual entries for editing and keeps work-derived entries read-only', () => {
        const methods = (CourseTable as any).methods
        const ctx = {
            entryForm: {},
            entryFormOpen: false,
            canModifyCellEntry: methods.canModifyCellEntry,
        }
        const manualEntry = {
            id: 12,
            uid: 'assessment-12',
            kind: 'assessment',
            type: 'M',
            grade: '+',
            description: 'Gute Mitarbeit',
        }

        methods.startEditingCellEntry.call(ctx, manualEntry)

        expect(ctx.entryForm).toEqual({
            description: 'Gute Mitarbeit',
            doneDate: null,
            eduflowInfo: null,
            grade: '+',
            id: 12,
            kind: 'assessment',
            dueDate: null,
            sokratesPdf: null,
            type: 'M',
            uid: 'assessment-12',
        })
        expect(ctx.entryFormOpen).toBe(true)

        ctx.entryFormOpen = false
        methods.startEditingCellEntry.call(ctx, { ...manualEntry, source: 'course_work' })
        expect(ctx.entryFormOpen).toBe(false)
    })

    it('does not change the type of an existing entry', () => {
        const methods = (CourseTable as any).methods
        const ctx = { entryForm: { grade: '+', id: 12, type: 'M' } }

        methods.selectCellEntryType.call(ctx, 'P')

        expect(ctx.entryForm).toEqual({ grade: '+', id: 12, type: 'M' })
    })

    it('selects entry cards and opens manual entries in edit mode', () => {
        const methods = (CourseTable as any).methods
        const manualEntry = {
            id: 12,
            uid: 'assessment-12',
            kind: 'assessment',
            type: 'M',
        }
        const workEntry = {
            id: 13,
            uid: 'assessment-13',
            kind: 'assessment',
            source: 'course_work',
            type: 'TW',
        }
        const context: Record<string, any> = {
            cancelNewCellEntry: vi.fn(),
            canModifyCellEntry: methods.canModifyCellEntry,
            cellEntries: [manualEntry, workEntry],
            selectedCellEntryUid: null,
            startEditingCellEntry: vi.fn(),
        }

        methods.selectCellEntry.call(context, manualEntry)

        expect(context.selectedCellEntryUid).toBe(manualEntry.uid)
        expect(context.cancelNewCellEntry).toHaveBeenCalledTimes(1)
        expect(context.startEditingCellEntry).toHaveBeenCalledWith(manualEntry)
        expect(methods.isCellEntryExpanded.call(context, manualEntry)).toBe(true)
        expect(methods.isCellEntryExpanded.call(context, workEntry)).toBe(false)

        methods.selectCellEntry.call(context, workEntry)

        expect(context.selectedCellEntryUid).toBe(workEntry.uid)
        expect(context.startEditingCellEntry).toHaveBeenCalledTimes(1)
        expect(methods.isCellEntryExpanded.call(context, workEntry)).toBe(true)
    })

    it('shows only the selected entry while it is open', () => {
        const computed = (CourseTable as any).computed
        const firstEntry = { uid: 'assessment-12' }
        const secondEntry = { uid: 'behaviour-13' }
        const context = {
            cellEntries: [firstEntry, secondEntry],
            selectedCellEntryUid: null,
        }

        expect(computed.visibleCellEntries.call(context)).toEqual([firstEntry, secondEntry])

        context.selectedCellEntryUid = secondEntry.uid

        expect(computed.visibleCellEntries.call(context)).toEqual([secondEntry])

        context.selectedCellEntryUid = 'missing-entry'

        expect(computed.visibleCellEntries.call(context)).toEqual([firstEntry, secondEntry])
    })

    it('keeps entries collapsed until their card is selected', () => {
        const methods = (CourseTable as any).methods
        const entry = { uid: 'assessment-12' }

        expect(methods.isCellEntryExpanded.call({
            cellEntries: [entry],
            selectedCellEntryUid: null,
        }, entry)).toBe(false)
    })

    it('opens and closes an entry from its card', () => {
        const methods = (CourseTable as any).methods
        const entry = { uid: 'assessment-12' }
        const context = {
            cancelNewCellEntry: vi.fn(),
            entryForm: { uid: entry.uid },
            selectedCellEntryUid: entry.uid,
            selectCellEntry: vi.fn(),
        }

        methods.toggleCellEntry.call(context, entry)

        expect(context.cancelNewCellEntry).toHaveBeenCalledTimes(1)
        expect(context.selectedCellEntryUid).toBeNull()

        methods.toggleCellEntry.call(context, entry)

        expect(context.selectCellEntry).toHaveBeenCalledWith(entry)
    })

    it('makes the complete entry card interactive without propagating editor clicks', async () => {
        const source = (await import('node:fs/promises').then((fs) =>
            fs.readFile('resources/js/pages/admin/teaching/overview/components/CourseTable.vue', 'utf8')
        )).replace(/\r\n/g, '\n')

        expect(source).toContain(':data-testid="`course-table-cell-entry-card-${entry.uid}`"\n                                :aria-expanded="entryDialog.withoutColumn ? undefined : isCellEntryExpanded(entry)"')
        expect(source).toContain('v-for="entry in visibleCellEntries"')
        expect(source).toContain(':role="entryDialog.withoutColumn || isCellEntryExpanded(entry) ? undefined : \'button\'"')
        expect(source).toContain(':tabindex="entryDialog.withoutColumn || isCellEntryExpanded(entry) ? undefined : 0"\n                                @click="toggleCellEntry(entry)"')
        expect(source).toContain('class="course-table-cell-entry-summary d-flex align-center flex-wrap ga-2">')
        expect(source).not.toContain("isCellEntryExpanded(entry) ? 'mdi-chevron-up' : 'mdi-chevron-down'")
        expect(source).toContain(':data-testid="`course-table-cell-work-entry-${entry.uid}`"\n                                    @click.stop>')
        expect(source).toContain(':data-testid="`course-table-cell-entry-edit-form-${entry.uid}`"\n                                    @click.stop>')
        expect(source).toContain('.course-table-cell-entry--selectable,\n.course-table-cell-entry--selected .course-table-cell-entry-summary {')
        expect(source).toContain('.course-table-cell-entry:focus-visible {')
    })

    it('shows complete work details for a work-derived cell entry', () => {
        const methods = (CourseTable as any).methods
        const entry = { teaching_course_work_id: 31, uid: 'assessment-90' }
        const work = {
            id: 31,
            date_for_all_groups: '2026-09-21',
            description: 'Kapitel 1 bis 4',
            is_group_work: true,
            title: 'Teamprojekt',
            type: 'TW',
            groups: [{
                name: 'Recherche',
                student_ids: [10, 11],
                date: '2026-09-22',
                comments: [
                    { student_id: 10, comment: 'Super gemacht' },
                    { student_id: 11, comment: 'Gute Zusammenarbeit' },
                ],
                grades: [{ student_id: 11, grade: '2' }],
            }],
        }
        const ctx = {
            courseWorks: [work],
            registeredEntryStudentId: 10,
            courseWorkForCellEntry: methods.courseWorkForCellEntry,
            courseWorkGroupIndexForStudent: methods.courseWorkGroupIndexForStudent,
            courseWorkGroupForCellEntry: methods.courseWorkGroupForCellEntry,
            courseWorkStudentComment: methods.courseWorkStudentComment,
            courseWorkStudentGrade: methods.courseWorkStudentGrade,
            compactCourseDateTitle: vi.fn().mockReturnValue('Di., 22.09.'),
            workGroupStudentName: vi.fn().mockReturnValue('Huber, Mia'),
            workGroupStudentComment: methods.workGroupStudentComment,
            workGroupStudentGrade: methods.workGroupStudentGrade,
        }

        expect(methods.courseWorkForCellEntry.call(ctx, entry)).toBe(work)
        expect(methods.courseWorkEntryDateTitle.call(ctx, entry)).toBe('Di., 22.09.')
        expect(methods.courseWorkEntryModeTitle.call(ctx, entry)).toBe('Gruppenarbeit')
        expect(methods.courseWorkEntryAssignmentTitle.call(ctx, entry)).toBe('Recherche · 2 Mitglieder')
        expect(methods.courseWorkEntryOtherGroupMembers.call(ctx, entry)).toEqual([
            {
                comment: 'Gute Zusammenarbeit',
                grade: '2',
                id: '11',
                name: 'Huber, Mia',
            },
        ])

        expect(methods.courseWorkStudentComment.call(ctx, entry, 10)).toBe('Super gemacht')

        work.is_group_work = false
        expect(methods.courseWorkEntryModeTitle.call(ctx, entry)).toBe('Einzelarbeit')
        expect(methods.courseWorkEntryAssignmentTitle.call(ctx, entry)).toBe('')
        expect(methods.courseWorkEntryOtherGroupMembers.call(ctx, entry)).toEqual([])
    })

    it('updates one student evaluation while preserving the other group members values', () => {
        const methods = (CourseTable as any).methods
        const ctx = {
            cloneDateWorkGroups: methods.cloneDateWorkGroups,
            courseWorkGroupIndexForStudent: methods.courseWorkGroupIndexForStudent,
            registeredEntryStudentId: 10,
            workGroupStudentComment: methods.workGroupStudentComment,
            workGroupStudentGrade: methods.workGroupStudentGrade,
        }
        const work = {
            id: 31,
            date_for_all_groups: '2026-09-21',
            is_group_work: true,
            groups: [{
                student_ids: [10, 11],
                date: '2026-09-21',
                comment: 'Gemeinsamer Kommentar',
                grade: '2',
                comments: [],
                grades: [],
                points: [],
            }],
        }

        const updatedWork = methods.courseWorkWithStudentEvaluation.call(ctx, work, 10, {
            comment: 'Individueller Kommentar',
            grade: '1',
        })

        expect(updatedWork.groups[0]).toMatchObject({
            grade: null,
            grades: [
                { student_id: 10, grade: '1' },
                { student_id: 11, grade: '2' },
            ],
            comments: [
                { student_id: 10, comment: 'Individueller Kommentar' },
                { student_id: 11, comment: 'Gemeinsamer Kommentar' },
            ],
            use_individual_grades: true,
        })
        expect(work.groups[0].grade).toBe('2')
    })

    it('saves a work-derived evaluation through the work and refreshes the table data', async () => {
        const methods = (CourseTable as any).methods
        const entry = { teaching_course_work_id: 31, uid: 'assessment-90' }
        const work = { id: 31 }
        const updatedWork = { id: 31, groups: [] }
        const response = { data: updatedWork }
        const update = vi.fn().mockResolvedValue(response)
        const applySavedCourseWork = vi.fn()
        const loadCourseTableData = vi.fn().mockResolvedValue(true)
        const resetCourseWorkEntryDrafts = vi.fn()
        const ctx = {
            applySavedCourseWork,
            courseWorkEntryDraft: vi.fn().mockReturnValue({ comment: 'Gut', grade: '1' }),
            courseWorkEntryGradeInputMode: vi.fn().mockReturnValue('none'),
            courseWorkEntrySavingUid: null,
            courseWorkForCellEntry: vi.fn().mockReturnValue(work),
            courseWorkWithStudentEvaluation: vi.fn().mockReturnValue(updatedWork),
            courseWorkStore: { update },
            loadCourseTableData,
            registeredEntryStudentId: 10,
            resetCourseWorkEntryDrafts,
            selected_course: { id: 16 },
            selectedCellEntryUid: entry.uid,
        }

        await methods.saveCourseWorkCellEntry.call(ctx, entry)

        expect(ctx.courseWorkWithStudentEvaluation).toHaveBeenCalledWith(work, 10, {
            comment: 'Gut',
            grade: '',
        })
        expect(update).toHaveBeenCalledWith(updatedWork)
        expect(applySavedCourseWork).toHaveBeenCalledWith(response)
        expect(loadCourseTableData).toHaveBeenCalledWith(16, true)
        expect(resetCourseWorkEntryDrafts).toHaveBeenCalledTimes(1)
        expect(ctx.courseWorkEntrySavingUid).toBeNull()
        expect(ctx.selectedCellEntryUid).toBeNull()
    })

    it('updates an assessment entry in the selected cell', async () => {
        const methods = (CourseTable as any).methods
        const update = vi.fn().mockResolvedValue({ data: { id: 12 } })
        const ctx = {
            canSaveCellEntry: true,
            entrySaving: false,
            entryStore: { update },
            entryCanUseEduflow: () => false,
            selectedEntryTypeCategory: 'Benotung',
            entryDialog: { courseDate: { date: '2026-03-09' } },
            entryForm: {
                description: 'Verbessert',
                doneDate: null,
                grade: '2',
                id: 12,
                kind: 'assessment',
                dueDate: null,
                type: 'T',
                uid: 'assessment-12',
            },
            normalizeDateKey: methods.normalizeDateKey,
            dateKey: methods.dateKey,
            cancelNewCellEntry: vi.fn(),
            selectedCellEntryUid: 'assessment-12',
        }

        await methods.saveCellEntry.call(ctx)

        expect(update).toHaveBeenCalledWith({
            id: 12,
            type: 'T',
            grade: '2',
            date: '2026-03-09',
            description: 'Verbessert',
        })
        expect(ctx.cancelNewCellEntry).toHaveBeenCalledTimes(1)
        expect(ctx.selectedCellEntryUid).toBeNull()
        expect(ctx.entrySaving).toBe(false)
    })

    it('updates behaviour entries without clearing their due and done dates', async () => {
        const methods = (CourseTable as any).methods
        const update = vi.fn().mockResolvedValue({ data: { id: 7 } })
        const ctx = {
            canSaveCellEntry: true,
            entrySaving: false,
            behaviourEntryStore: { update },
            entryDialog: { courseDate: { date: '2026-03-09' } },
            entryForm: {
                description: 'Erledigt',
                doneDate: '2026-03-11',
                grade: '',
                id: 7,
                kind: 'notification',
                dueDate: '2026-03-10',
                type: 'I',
                uid: 'behaviour-7',
            },
            normalizeDateKey: methods.normalizeDateKey,
            dateKey: methods.dateKey,
            cancelNewCellEntry: vi.fn(),
        }

        await methods.saveCellEntry.call(ctx)

        expect(update).toHaveBeenCalledWith({
            id: 7,
            kind: 'notification',
            type: 'I',
            date: '2026-03-09',
            description: 'Erledigt',
            is_due: true,
            due_date: '2026-03-10',
            is_done: true,
            done_date: '2026-03-11',
        })
        expect(ctx.cancelNewCellEntry).toHaveBeenCalledTimes(1)
    })

    it('deletes entries through the store matching their kind', async () => {
        const methods = (CourseTable as any).methods
        const destroyAssessment = vi.fn().mockResolvedValue(true)
        const destroyBehaviour = vi.fn().mockResolvedValue(true)
        const ctx = {
            deleteEntryDialog: {
                entry: { id: 12, uid: 'assessment-12', kind: 'assessment' },
                open: true,
            },
            entryDeleting: false,
            entryForm: { uid: null },
            entryStore: { destroy: destroyAssessment },
            behaviourEntryStore: { destroy: destroyBehaviour },
            canModifyCellEntry: methods.canModifyCellEntry,
            cancelNewCellEntry: vi.fn(),
        }

        await methods.confirmDeleteCellEntry.call(ctx)

        expect(destroyAssessment).toHaveBeenCalledWith(12)
        expect(ctx.deleteEntryDialog.open).toBe(false)

        ctx.deleteEntryDialog = {
            entry: { id: 7, uid: 'behaviour-7', kind: 'behaviour' },
            open: true,
        }
        await methods.confirmDeleteCellEntry.call(ctx)

        expect(destroyBehaviour).toHaveBeenCalledWith(7)
        expect(ctx.entryDeleting).toBe(false)
    })

    it('keeps the entry dialog target cell selected while the dialog is open', () => {
        const methods = (CourseTable as any).methods
        const ctx = {
            entryDialog: {
                courseDate: { id: 7 },
                open: true,
                student: { id: 10 },
            },
        }

        expect(methods.isEntryDialogCellSelected.call(ctx, { id: 10 }, { id: 7 })).toBe(true)
        expect(methods.isEntryDialogCellSelected.call(ctx, { id: 11 }, { id: 7 })).toBe(false)
        expect(methods.isEntryDialogCellSelected.call(ctx, { id: 10 }, { id: 8 })).toBe(false)

        ctx.entryDialog.open = false
        expect(methods.isEntryDialogCellSelected.call(ctx, { id: 10 }, { id: 7 })).toBe(false)
    })

    it('builds explicit bulk attendance maps and clears only on reset', () => {
        const methods = (CourseTable as any).methods
        const ctx = {
            sortedSelectedStudents: [
                { id: 10 },
                { id: 11 },
                { id: null },
            ],
        }

        expect(methods.bulkAttendanceMap.call(ctx, true)).toEqual({ 10: true, 11: true })
        expect(methods.bulkAttendanceMap.call(ctx, null)).toEqual({})
        expect(methods.bulkAttendanceMap.call(ctx, false)).toEqual({
            10: false,
            11: false,
        })
    })

    it('confirms and persists bulk attendance for one day', async () => {
        const methods = (CourseTable as any).methods
        const updateStatus = vi.fn().mockResolvedValue({
            id: 7,
            date: '2026-03-09',
            status: [],
            attendance: { 10: false, 11: false },
        })
        const courseDate = { id: 7, date: '2026-03-09', status: [], attendance: {} }
        const ctx: Record<string, unknown> = {
            bulkAttendanceDialog: {
                courseDate,
                open: true,
                present: false,
            },
            bulkAttendanceSaving: false,
            courseDateStore: { updateStatus },
            selected_course: {
                id: 20,
                course_dates: [courseDate],
            },
            selected_courseDate: null,
            sortedSelectedStudents: [
                { id: 10 },
                { id: 11 },
            ],
            applyUpdatedCourseDate: methods.applyUpdatedCourseDate,
            bulkAttendanceMap: methods.bulkAttendanceMap,
            getAttendanceMap: methods.getAttendanceMap,
            sanitizeAttendanceMap: methods.sanitizeAttendanceMap,
            isAttendancePresentValue: methods.isAttendancePresentValue,
            isAttendanceChecked: methods.isAttendanceChecked,
        }

        await methods.confirmBulkAttendance.call(ctx)

        expect(updateStatus).toHaveBeenCalledWith(7, {
            attendance: { 10: false, 11: false },
            attendance_checked: false,
        })
        expect((ctx.selected_course as any).course_dates[0].attendance).toEqual({ 10: false, 11: false })
        expect(ctx.bulkAttendanceDialog).toEqual({
            courseDate: null,
            open: false,
            present: true,
        })
        expect(ctx.bulkAttendanceSaving).toBe(false)
    })

    it('retains explicit presence and absence in normalized attendance maps', () => {
        const methods = (CourseTable as any).methods
        const ctx = {
            getAttendanceMap: methods.getAttendanceMap,
            sanitizeAttendanceMap: methods.sanitizeAttendanceMap,
            isAttendancePresentValue: methods.isAttendancePresentValue,
        }

        const attendance = methods.getAttendanceMap.call(ctx, {
            attendance: {
                10: false,
                11: true,
                s_12: '0',
            },
        })

        expect(attendance).toEqual({ 10: false, 11: true, 12: false })
        expect(methods.isStudentPresentForCourseDate.call(ctx, { id: 10 }, { attendance })).toBe(false)
        expect(methods.isStudentPresentForCourseDate.call(ctx, { id: 11 }, { attendance })).toBe(true)
    })

    it('calculates student presence percentages from eligible course dates', () => {
        const methods = (CourseTable as any).methods
        const ctx = {
            sortedCourseDates: [
                { id: 1, attendance: {}, attendance_checked: true },
                { id: 2, attendance: { 10: false } },
                { id: 3, attendance: {}, attendance_checked: true },
                { id: 4, attendance: { 10: false } },
                { id: 5, attendance: {}, attendance_checked: false },
            ],
            isAttendanceToggleable: (courseDate: { id: number }) => courseDate.id !== 4,
            isStudentPresentForCourseDate(student: { id: number }, courseDate: Record<string, unknown>) {
                return methods.isStudentPresentForCourseDate.call(this, student, courseDate)
            },
            studentAttendanceState: methods.studentAttendanceState,
            isAttendanceChecked: methods.isAttendanceChecked,
            getAttendanceMap: methods.getAttendanceMap,
            sanitizeAttendanceMap: methods.sanitizeAttendanceMap,
            isAttendancePresentValue: methods.isAttendancePresentValue,
        }

        expect(methods.studentPresencePercentage.call(ctx, { id: 10 })).toBe(67)
    })

    it.each([
        [{ attendance: {}, attendance_checked: false }, null],
        [{ attendance: { s_10: false }, attendance_checked: false }, false],
        [{ attendance: { s_11: false }, attendance_checked: false }, null],
        [{ attendance: {}, attendance_checked: true }, true],
        [{ attendance: { s_10: false }, attendance_checked: true }, false],
        [{ status: ['att_checked:1'] }, true],
        [{ status: ['att:10:0'] }, false],
        [{ attendance: [], attendance_checked: false, status: ['att:10:0', 'att_checked:1'] }, null],
        [{ attendance: { s_10: true }, attendance_checked: false }, true],
        [{ attendance: { s_10: null }, attendance_checked: true }, null],
        [{ status: ['att:10:null', 'att_checked:1'] }, null],
    ])('only displays explicit absence or whole-date confirmed presence: %j', (courseDate, expected) => {
        const methods = (CourseTable as any).methods
        expect(methods.studentAttendanceState.call(methods, { id: 10 }, courseDate)).toBe(expected)
    })

    it('returns to blank and excludes reset or unchecked attendance from the percentage', () => {
        const methods = (CourseTable as any).methods
        const courseDate = { id: 1, attendance: {} as Record<string, boolean>, attendance_checked: false }
        const ctx = { ...methods, sortedCourseDates: [courseDate], isAttendanceToggleable: () => true }
        const student = { id: 10 }

        expect(ctx.studentPresencePercentage(student)).toBeNull()
        courseDate.attendance.s_10 = false
        expect(ctx.studentAttendanceState(student, courseDate)).toBe(false)
        expect(ctx.studentPresencePercentage(student)).toBe(0)
        delete courseDate.attendance.s_10
        expect(ctx.studentAttendanceState(student, courseDate)).toBeNull()
        expect(ctx.studentPresencePercentage(student)).toBeNull()
        courseDate.attendance_checked = true
        expect(ctx.studentAttendanceState(student, courseDate)).toBe(true)
        expect(ctx.studentPresencePercentage(student)).toBe(100)
        courseDate.attendance_checked = false
        expect(ctx.studentAttendanceState(student, courseDate)).toBeNull()
        expect(ctx.studentPresencePercentage(student)).toBeNull()
    })

    it('supports persisted cell cycles, keyboard input and a persistent scoped reset dialog in the rendered matrix', async () => {
        vi.stubGlobal('visualViewport', Object.assign(new EventTarget(), { width: 1280, height: 800, offsetLeft: 0, offsetTop: 0, scale: 1 }))
        const pinia = createTestingPinia({ createSpy: vi.fn })
        const store = useCourseStore(pinia)
        store.selected_course = {
            id: 18,
            title: 'Testkurs',
            students_info: [{ id: 10, first_name: 'Anna', last_name: 'Test' }],
            course_dates: [
                { id: 1, date: '2026-09-14', attendance: {}, attendance_checked: false },
                { id: 2, date: '2026-09-21', attendance: { s_10: false }, attendance_checked: false },
                { id: 3, date: '2026-09-28', attendance: {}, attendance_checked: true },
            ],
        } as never
        const wrapper = mount(CourseTable, {
            attachTo: document.body,
            props: { view: 'attendance' },
            global: {
                plugins: [pinia, createVuetify({ components: { VBtn, VIcon, VDialog } })],
                components: { 'v-btn': VBtn, 'v-icon': VIcon, 'v-dialog': VDialog },
                stubs: {
                    WorkEvaluationImport: true,
                    'v-btn': false,
                    VBtn: false,
                    'v-icon': false,
                    VIcon: false,
                    'v-dialog': false,
                    VDialog: false,
                    'v-autocomplete': true,
                    'v-checkbox': true,
                    'v-date-input': true,
                    'v-divider': true,
                    'v-list-subheader': true,
                    'v-tab': true,
                    'v-tabs': true,
                    'v-textarea': true,
                    CourseStudentNotes: true,
                    CourseStudentIndicators: true,
                    ItsGridBox: { template: '<div><slot /></div>' },
                },
            },
        })

        try {
            await flushPromises()
            const cells = () => wrapper.findAll('.course-table-attendance-marker')
            expect(cells()).toHaveLength(3)
            expect(cells()[0].text()).toBe('')
            expect(cells()[0].find('.v-icon').exists()).toBe(false)
            expect(cells()[0].find('button').exists()).toBe(false)
            expect(cells()[1].find('.mdi-close').exists()).toBe(true)
            expect(cells()[2].find('.mdi-check').exists()).toBe(true)

            store.selected_course.course_dates[0].attendance_checked = true
            await flushPromises()
            expect(cells()[0].find('.mdi-check').exists()).toBe(true)

            store.selected_course.course_dates[0].attendance_checked = false
            store.selected_course.course_dates[1].attendance = {}
            await flushPromises()
            expect(cells()[0].find('.v-icon').exists()).toBe(false)
            expect(cells()[1].find('.v-icon').exists()).toBe(false)
            expect(cells()[2].find('.mdi-check').exists()).toBe(true)

            const updateStatus = vi.mocked(useCourseDateStore(pinia).updateStatus)
            updateStatus.mockImplementation(async (dateId) => JSON.parse(JSON.stringify(
                store.selected_course.course_dates.find((date) => date.id === dateId),
            )))
            const tableCells = () => wrapper.findAll('.course-table-row .course-table-entry-cell')

            await tableCells()[0].trigger('click')
            await flushPromises()
            expect(updateStatus).toHaveBeenCalledTimes(1)
            expect(updateStatus).toHaveBeenLastCalledWith(1, expect.objectContaining({ attendance_state: false, toggle_student_id: 10 }))
            expect(cells()[0].find('.mdi-close').exists()).toBe(true)

            await cells()[0].get('.mdi-close').trigger('click')
            await flushPromises()
            expect(updateStatus).toHaveBeenCalledTimes(2)
            expect(updateStatus).toHaveBeenLastCalledWith(1, expect.objectContaining({ attendance_state: true }))
            expect(cells()[0].find('.mdi-check').exists()).toBe(true)

            await tableCells()[0].trigger('click')
            await flushPromises()
            expect(updateStatus).toHaveBeenCalledTimes(3)
            expect(updateStatus).toHaveBeenLastCalledWith(1, expect.objectContaining({ attendance_state: null }))
            store.selected_course = JSON.parse(JSON.stringify(store.selected_course))
            store.selected_course.course_dates[0].attendance_checked = true
            await flushPromises()
            expect(cells()[0].find('.v-icon').exists()).toBe(false)

            await tableCells()[0].trigger('keydown', { key: 'Enter' })
            await flushPromises()
            await tableCells()[0].trigger('keydown', { key: ' ' })
            await flushPromises()
            expect(updateStatus).toHaveBeenCalledTimes(5)
            expect(cells()[0].find('.mdi-check').exists()).toBe(true)

            let finishSaving: (value: unknown) => void
            updateStatus.mockImplementationOnce(() => new Promise((resolve) => { finishSaving = resolve }))
            await tableCells()[0].trigger('click')
            await tableCells()[0].trigger('click')
            expect(updateStatus).toHaveBeenCalledTimes(6)
            expect(tableCells()[0].attributes('aria-disabled')).toBe('true')
            finishSaving(false)
            await flushPromises()
            expect(cells()[0].find('.mdi-check').exists()).toBe(true)

            updateStatus.mockClear()
            store.selected_course.course_dates[0].status = ['pruefung']
            const otherDates = JSON.stringify(store.selected_course.course_dates.slice(1))
            const reset = wrapper.findAll('.course-table-date-attendance-action')[2]
            await reset.trigger('click')
            await flushPromises()
            const dialog = wrapper.findAllComponents(VDialog).find((item) => item.props('modelValue') === true)!
            expect(dialog.props('persistent')).toBe(true)
            expect(dialog.props('modelValue')).toBe(true)
            const dialogContent = () => new DOMWrapper(document.querySelector('.v-overlay--active')!)
            await vi.waitFor(() => expect(dialogContent().text()).toContain('14.09.'))
            expect(dialogContent().text()).toContain('Nur die Anwesenheitseinträge')
            expect(updateStatus).not.toHaveBeenCalled()
            window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
            await dialogContent().get('.v-overlay__scrim').trigger('click')
            await flushPromises()
            expect(dialog.props('modelValue')).toBe(true)
            const dialogButton = (label: string) => dialogContent().findAll('button').find((button) => button.text() === label)!
            await dialogButton('Abbrechen').trigger('click')
            await flushPromises()
            expect(dialog.props('modelValue')).toBe(false)
            expect(updateStatus).not.toHaveBeenCalled()

            await reset.trigger('click')
            await flushPromises()
            updateStatus.mockImplementationOnce(() => new Promise((resolve) => { finishSaving = resolve }))
            await dialogButton('Zurücksetzen').trigger('click')
            await dialogButton('Zurücksetzen').trigger('click')
            expect(updateStatus).toHaveBeenCalledTimes(1)
            expect(updateStatus).toHaveBeenCalledWith(1, { attendance: {}, attendance_checked: false })
            finishSaving(JSON.parse(JSON.stringify(store.selected_course.course_dates[0])))
            await flushPromises()
            store.selected_course = JSON.parse(JSON.stringify(store.selected_course))
            await flushPromises()
            expect(dialog.props('modelValue')).toBe(false)
            expect(cells()[0].find('.v-icon').exists()).toBe(false)
            expect(store.selected_course.course_dates[0].attendance_checked).toBe(false)
            expect(store.selected_course.course_dates[0].status).toEqual(['pruefung'])
            expect(JSON.stringify(store.selected_course.course_dates.slice(1))).toBe(otherDates)

            store.selected_course.course_dates[0].attendance = { s_10: true }
            store.selected_course.course_dates[0].attendance_checked = true
            await reset.trigger('click')
            await flushPromises()
            updateStatus.mockResolvedValueOnce(false)
            await dialogButton('Zurücksetzen').trigger('click')
            await flushPromises()
            expect(dialog.props('modelValue')).toBe(true)
            expect(store.selected_course.course_dates[0].attendance).toEqual({ s_10: true })
            expect(store.selected_course.course_dates[0].attendance_checked).toBe(true)
            await dialogButton('Abbrechen').trigger('click')
            store.selected_course.course_dates[0].attendance = {}
            store.selected_course.course_dates[0].attendance_checked = false

            store.selected_course.course_dates[1].attendance = { s_10: false }
            await wrapper.setProps({ view: 'entries' })
            await flushPromises()
            const entryCells = wrapper.findAll('.course-table-row .course-table-entry-cell')
            expect(entryCells[0].find('.course-table-entry-cell-attendance-marker').exists()).toBe(false)
            expect(entryCells[1].find('.course-table-entry-cell-attendance-marker.mdi-close').exists()).toBe(true)
            expect(entryCells[2].find('.course-table-entry-cell-attendance-marker.mdi-check').exists()).toBe(true)
            expect(entryCells[2].get('.course-table-entry-cell-attendance-marker').classes()).toContain('text-success')
            const savedDates = JSON.stringify(store.selected_course.course_dates)
            const updateCount = updateStatus.mock.calls.length
            const adminStore = useAdminStore(pinia)
            adminStore.config = { ...adminStore.config, user: { ...adminStore.config?.user, teaching_show_attendance: false } } as any
            await flushPromises()
            expect(wrapper.findAll('.course-table-entry-cell-attendance-marker')).toHaveLength(0)
            await wrapper.setProps({ view: 'attendance' })
            expect((wrapper.vm as any).tableView).toBe('entries')
            expect(updateStatus).toHaveBeenCalledTimes(updateCount)
            expect(JSON.stringify(store.selected_course.course_dates)).toBe(savedDates)
            ;(adminStore.config as any).user.teaching_show_attendance = true
            await flushPromises()
            expect(wrapper.findAll('.course-table-entry-cell-attendance-marker')).toHaveLength(2)
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('does not calculate a presence percentage without eligible course dates', () => {
        const methods = (CourseTable as any).methods
        const ctx = {
            sortedCourseDates: [{ id: 1, attendance: {} }],
            isAttendanceToggleable: () => false,
        }

        expect(methods.studentPresencePercentage.call(ctx, { id: 10 })).toBeNull()
    })

    it.each([false, true])('inverts an existing %s marker before clearing it and keeps cells independent across reloads', async (initial) => {
        const pinia = createTestingPinia({ createSpy: vi.fn })
        const store = useCourseStore(pinia)
        store.selected_course = {
            id: 18, title: 'Testkurs',
            students_info: [{ id: 10, first_name: 'Anna', last_name: 'Test' }, { id: 11, first_name: 'Ben', last_name: 'Test' }],
            course_dates: [{ id: 1, date: '2026-09-14', attendance: { 10: initial, 11: initial }, attendance_checked: false },
                { id: 2, date: '2026-09-21', attendance: { 10: initial }, attendance_checked: false }],
        } as never
        const wrapper = mount(CourseTable, { props: { view: 'attendance' }, global: {
            plugins: [pinia, createVuetify({ components: { VBtn, VIcon, VDialog } })],
            components: { 'v-btn': VBtn, 'v-icon': VIcon, 'v-dialog': VDialog }, stubs: {
            'v-btn': false, VBtn: false, 'v-icon': false, VIcon: false, 'v-dialog': false, VDialog: false,
            'v-divider': true, 'v-list-subheader': true, 'v-autocomplete': true, 'v-checkbox': true,
            'v-date-input': true, 'v-tab': true, 'v-tabs': true, 'v-textarea': true,
            WorkEvaluationImport: true, CourseStudentNotes: true, CourseStudentIndicators: true,
            ItsGridBox: { template: '<div><slot /></div>' },
        } } })
        const updateStatus = vi.mocked(useCourseDateStore(pinia).updateStatus)
        updateStatus.mockImplementation(async (dateId) => JSON.parse(JSON.stringify(
            store.selected_course.course_dates.find((date) => date.id === dateId),
        )))
        const click = async (studentId, dateId) => {
            const vm = wrapper.vm as any
            await vm.toggleStudentAttendance({ id: studentId }, store.selected_course.course_dates.find((date) => date.id === dateId))
            await flushPromises()
        }
        const state = (studentId, dateId) => (store.selected_course.course_dates.find((date) => date.id === dateId) as any).attendance[studentId]
        try {
            await flushPromises()
            await wrapper.findAll('.course-table-row .course-table-entry-cell')[0].trigger('click')
            await flushPromises()
            expect(state(10, 1)).toBe(!initial)
            expect(updateStatus).toHaveBeenLastCalledWith(1, expect.objectContaining({ attendance_state: !initial }))
            await click(11, 1)
            await click(10, 2)
            expect(state(11, 1)).toBe(!initial)
            expect(state(10, 2)).toBe(!initial)
            updateStatus.mockResolvedValueOnce(false)
            await click(10, 1)
            expect(state(10, 1)).toBe(!initial)
            await click(10, 1)
            expect(state(10, 1)).toBeNull()
            expect(state(11, 1)).toBe(!initial)
            await click(11, 1)
            expect(state(11, 1)).toBeNull()
            store.selected_course = JSON.parse(JSON.stringify(store.selected_course))
            await flushPromises()
            await click(10, 2)
            expect(state(10, 2)).toBe(initial)
            await click(10, 2)
            expect(state(10, 2)).toBeNull()
            await (wrapper.vm as any).toggleStudentAttendance({ id: 10 }, store.selected_course.course_dates[1], true)
            await click(10, 2)
            expect(state(10, 2)).toBe(false)
            store.selected_course.course_dates = JSON.parse(JSON.stringify(store.selected_course.course_dates))
            await flushPromises()
            await click(10, 2)
            expect(state(10, 2)).toBe(true)
            updateStatus.mockRejectedValueOnce(new Error('Test network error'))
            await expect((wrapper.vm as any).toggleStudentAttendance({ id: 10 }, store.selected_course.course_dates[1])).rejects.toThrow('Test network error')
            expect(state(10, 2)).toBe(true)
            await click(10, 2)
            expect(state(10, 2)).toBeNull()
            await click(10, 1)
            expect(state(10, 1)).toBe(false)
            await click(10, 1)
            expect(state(10, 1)).toBe(true)
            await click(10, 1)
            expect(state(10, 1)).toBeNull()
        } finally { wrapper.unmount() }
    })

    it('toggles and persists attendance for an eligible table cell', async () => {
        const methods = (CourseTable as any).methods
        const updateStatus = vi.fn().mockResolvedValue({
            id: 7,
            date: '2026-03-09',
            status: [],
            attendance: { 2098: false },
        })
        const entryDialogCourseDate = { id: 7, date: '2026-03-09', status: [], attendance: {} }
        const ctx: Record<string, unknown> = {
            courseDateStore: { updateStatus },
            entryDialog: {
                courseDate: entryDialogCourseDate,
                open: true,
                student: { id: 2098 },
            },
            savingAttendanceCells: {},
            selected_course: {
                id: 20,
                course_dates: [
                    entryDialogCourseDate,
                ],
            },
            selected_courseDate: null,
            isAttendanceToggleable: () => true,
            isAttendanceCellSaving: () => false,
            attendanceCellKey: methods.attendanceCellKey,
            getAttendanceMap: methods.getAttendanceMap,
            sanitizeAttendanceMap: methods.sanitizeAttendanceMap,
            isAttendancePresentValue: methods.isAttendancePresentValue,
            isAttendanceChecked: methods.isAttendanceChecked,
            applyUpdatedCourseDate: methods.applyUpdatedCourseDate,
        }

        await methods.toggleStudentAttendance.call(ctx, { id: 2098 }, { id: 7, date: '2026-03-09', status: [], attendance: {} })

        expect(updateStatus).toHaveBeenCalledWith(7, {
            toggle_student_id: 2098,
            attendance_state: false,
        })
        expect((ctx.selected_course as any).course_dates[0].attendance).toEqual({ 2098: false })
        expect((ctx.entryDialog as any).courseDate.attendance).toEqual({ 2098: false })
        expect(ctx.savingAttendanceCells).toEqual({})
    })

    it('sets each exact attendance state from the entry dialog', async () => {
        const methods = (CourseTable as any).methods
        const toggleStudentAttendance = vi.fn().mockResolvedValue(undefined)
        const student = { id: 2098 }
        const courseDate = { id: 7, attendance: {} }
        const ctx = {
            entryDialog: { student, courseDate },
            isStudentPresentForCourseDate: vi.fn().mockReturnValue(true),
            toggleStudentAttendance,
        }

        await methods.setEntryDialogAttendance.call(ctx, true)
        expect(toggleStudentAttendance).toHaveBeenLastCalledWith(student, courseDate, true)

        await methods.setEntryDialogAttendance.call(ctx, false)
        expect(toggleStudentAttendance).toHaveBeenLastCalledWith(student, courseDate, false)
        await methods.setEntryDialogAttendance.call(ctx, null)
        expect(toggleStudentAttendance).toHaveBeenLastCalledWith(student, courseDate, null)
    })

    it('targets today, the next upcoming date, or the last date for initial horizontal scrolling', () => {
        const methods = (CourseTable as any).methods
        const ctx: Record<string, unknown> = {
            sortedCourseDates: [
                { id: 1, date: '2026-03-02' },
                { id: 2, date: '2026-03-09' },
                { id: 3, date: '2026-03-16' },
            ],
            normalizeDateKey: methods.normalizeDateKey,
            dateKey: methods.dateKey,
        }

        expect(methods.targetInitialScrollCourseDate.call(ctx, new Date(2026, 2, 9))).toEqual({ id: 2, date: '2026-03-09' })
        expect(methods.targetInitialScrollCourseDate.call(ctx, new Date(2026, 2, 10))).toEqual({ id: 3, date: '2026-03-16' })
        expect(methods.targetInitialScrollCourseDate.call(ctx, new Date(2026, 2, 20))).toEqual({ id: 3, date: '2026-03-16' })
    })

    it('centers the initial date in the visible area beside the fixed student column on a narrow table', () => {
        const methods = (CourseTable as any).methods
        const targetColumn = { dataset: { courseDateKey: 'course-date-1' }, offsetLeft: 120, offsetWidth: 620 }
        const scrollContainer = { clientWidth: 328, scrollLeft: 0, querySelectorAll: () => [targetColumn], querySelector: () => ({ offsetWidth: 120 }) }
        const context = {
            $nextTick: (callback: () => void) => callback(),
            $refs: { courseTableScroll: scrollContainer },
            targetInitialScrollCourseDate: () => ({ id: 1 }),
            courseDateScrollKey: methods.courseDateScrollKey,
            scrollToCourseDateColumn: methods.scrollToCourseDateColumn,
        }
        methods.scrollToInitialCourseDate.call(context)
        expect(scrollContainer.scrollLeft).toBe(206)
    })

    it('opens the course overview pdf in a new tab', () => {
        const methods = (CourseTable as any).methods
        const open = vi.spyOn(window, 'open').mockImplementation(() => null)
        const context = {
            selected_course: { id: 16 },
        }

        methods.openCourseOverviewPdf.call(context)

        expect(open).toHaveBeenCalledWith(
            '/api/admin/teaching/courses/16/overview_pdf',
            '_blank',
            'noopener',
        )

        const source = readFileSync(
            resolve('resources/js/pages/admin/teaching/overview/components/CourseTable.vue'),
            'utf8',
        )

        expect(source).toContain('data-testid="course-table-overview-pdf-button"')
        expect(source).toContain('title="Kursübersicht als PDF öffnen"')
        expect(source).toContain('data-testid="course-table-date-count"')
        expect(source.indexOf('data-testid="course-table-overview-pdf-button"'))
            .toBeGreaterThan(source.indexOf('<v-btn-toggle v-model="selectedSemester"'))
        expect(source).toContain("import { courseOverviewPdf }")
        expect(source).toContain('@click="openCourseOverviewPdf"')

        open.mockRestore()
    })

    it('renders a designed matrix with date columns and student rows', () => {
        const source = readFileSync(
            resolve('resources/js/pages/admin/teaching/overview/components/CourseTable.vue'),
            'utf8',
        )

        expect(source).toContain('data-testid="course-table"')
        expect(source).toContain('ref="courseTableScroll"')
        expect(source).not.toContain('data-testid="course-table-view-card"')
        expect(source).not.toContain('class="course-table-view-tabs"')
        expect(source).not.toContain('@update:model-value="changeTableView"')
        expect(source).not.toContain('ItsGridBox')
        expect(source).not.toContain('course-table-heading')
        expect(source).not.toContain('#header-actions')
        expect(source).toContain('data-testid="course-table-date-count"')
        expect(source).toContain('data-testid="course-table-semester-selection"')
        expect(source).toContain('class="w-100 course-table-panel"')
        expect(source).toContain('<v-btn-toggle v-model="selectedSemester" mandatory')
        expect(source).toContain('position: sticky;')
        expect(source).toContain('class="course-table-title-row"')
        expect(source).toContain('class="course-table-work-row"')
        expect(source).toContain('class="course-table-work-label-content"')
        expect(source).toContain('<span>Arbeiten</span>')
        expect(source).not.toContain("v-if=\"tableView === 'entries' && hasAssignedCurriculum\"")
        expect(source).toContain('class="course-table-curriculum-row"')
        expect(source).toContain('<span>{{ assignedCurriculumTitle }}</span>')
        expect(source).toMatch(/<span>Curriculum<\/span>\s*<template v-if="hasAssignedCurriculum">\s*<br>\s*<span>\{\{ assignedCurriculumTitle \}\}<\/span>/u)
        expect(source).toContain('<v-dialog v-if="curriculaEnabled" v-model="curriculumDialog.open" persistent scrollable max-width="720"')
        expect(source).toContain('data-testid="course-table-curriculum-dialog"')
        expect(source).toContain('v-for="topic in curriculumDialogTopics"')
        expect(source).toContain('v-for="unit in topic.units"')
        expect(source).toContain("'course-table-curriculum-dialog-unit--linked': isCurriculumUnitLinkedToDialogDate(topic, unit)")
        expect(source).toContain('@click.stop="unlinkCurriculumUnit(topic, unit)"')
        expect(source).toMatch(/v-if="isCurriculumUnitLinkedToDialogDate\(topic, unit\)"\s+color="error"\s+density="compact"\s+prepend-icon="mdi-link-variant-off"\s+size="x-small"\s+variant="tonal"/u)
        expect(source).toContain('@click.stop="unlinkCurriculumUnit({}, { title })"')
        expect(source).toContain('v-for="title in unmatchedCurriculumTitles"')
        expect(source).toMatch(/<v-btn color="error" density="compact" prepend-icon="mdi-link-variant-off"\s+size="x-small" variant="tonal" class="course-table-curriculum-unit-action"/u)
        expect(source).toContain('@click.stop="linkCurriculumUnit(topic, unit)"')
        expect(source).toContain('Lösen')
        expect(source).toContain('Verknüpfen')
        expect(source).toContain(':deep(.course-table-curriculum-dialog-unit)')
        expect(source).toMatch(/:deep\(\.course-table-curriculum-dialog-unit \.course-table-curriculum-unit-action\)\s*\{\s*min-height: 44px;/u)
        expect(source).toContain('@click="closeCurriculumDialog"')
        expect(source).toContain('class="course-table-content-row"')
        expect(source).toContain('class="course-table-content-label-content"')
        expect(source).toContain('<span>Stoff</span>')
        expect(source.indexOf('class="course-table-work-row"')).toBeLessThan(source.indexOf('class="course-table-curriculum-row"'))
        expect(source.indexOf('class="course-table-curriculum-row"')).toBeLessThan(source.indexOf('class="course-table-content-row"'))
        expect(source.indexOf('class="course-table-content-row"')).toBeLessThan(source.indexOf('class="course-table-row"'))
        expect(source).toContain('@click="openContentDialog(courseDate)"')
        expect(source).toContain('@keydown.enter.prevent="openContentDialog(courseDate)"')
        expect(source).toContain('@keydown.space.prevent="openContentDialog(courseDate)"')
        expect(source).toContain('class="course-table-content-cell-preview"')
        expect(source).toContain('{{ courseDateContentPreview(courseDate) }}')
        expect(source).toContain('v-if="courseDateContentPreview(courseDate)"')
        expect(source).toContain('content-class="course-table-student-tooltip"')
        expect(source).toContain('{{ compactCourseDateTitle(courseDate) }}')
        expect(source).toContain('<span>Inhalt</span>')
        expect(source).toContain('class="course-table-content-tooltip-html"')
        expect(source).toContain('v-html="courseDateFormattedContent(courseDate)"')
        expect(source).toContain('padding: 0 5px;')
        expect(source).toContain('<v-dialog v-model="contentDialog.open" persistent max-width="720">')
        expect(source).toContain('data-testid="course-table-content-dialog"')
        expect(source).toContain('data-testid="course-table-content-dialog-curriculum"')
        expect(source).toContain('data-testid="course-table-content-dialog-previous-date"')
        expect(source).toContain('@click="navigateContentDialogDate(-1)"')
        expect(source).toContain('data-testid="course-table-content-dialog-next-date"')
        expect(source).toContain('@click="navigateContentDialogDate(1)"')
        expect(source).toMatch(/<v-btn\s+color="deep-purple"\s+data-testid="course-table-content-dialog-curriculum-apply"\s+prepend-icon="mdi-content-copy"\s+size="default"/u)
        expect(source).toContain('v-for="content in contentDialogCurriculumContent"')
        expect(source).toContain('In Stoff übernehmen')
        expect(source).toContain('@click="applyCurriculumContentToContentDialog"')
        expect(source).toContain('<ItsRichTextEditor v-model="contentDialog.content" :disabled="contentSaving" />')
        expect(source).toContain('@click="saveContentDialog()"')
        expect(source).not.toContain('Die Inhaltsverwaltung wird hier später ergänzt.')
        expect(source).toContain('mdi-plus-circle-outline')
        expect(source).toContain('v-for="work in workSummariesForDate(courseDate)"')
        expect(source).toContain('class="course-table-work-summary"')
        expect(source).toContain('<span class="course-table-work-summary-title">')
        expect(source).toContain('{{ work.work.title || work.label }}')
        expect(source).toMatch(/\.course-table-work-summary-title \{[\s\S]*font-weight: 400;/u)
        expect(source).toContain('@click="openWorkDateCell(courseDate, $event)"')
        expect(source).toContain('@keydown.enter.self.prevent="openWorkDialog(courseDate)"')
        expect(source).toContain('<v-dialog v-model="workDialog.open" v-if="worksVisible" persistent max-width="720"')
        expect(source).not.toContain('data-testid="course-table-date-create-work"')
        expect(source).not.toContain('course-table-date-edit-work-${assignment.id}')
        expect(source).toContain('course-table-date-delete-work-${assignment.id}')
        expect(source).toContain('class="course-table-date-work-item cursor-pointer"')
        expect(source).toContain(':data-testid="`course-table-date-work-mode-${assignment.work.id}`"')
        expect(source).toContain("assignment.isGroupWork ? 'deep-purple' : 'primary'")
        expect(source).toContain("assignment.isGroupWork ? 'mdi-account-group' : 'mdi-account-outline'")
        expect(source).toContain("{{ assignment.isGroupWork ? 'Gruppenarbeit' : 'Einzelarbeit' }}")
        expect(source).toContain("v-if=\"assignment.isGroupWork && assignment.scope !== 'Gruppenarbeit'\"")
        expect(source).toContain('@click="startEditingDateWork(assignment.work)"')
        expect(source).toContain('@keydown.enter.self.prevent="startEditingDateWork(assignment.work)"')
        expect(source).toContain('@keydown.space.self.prevent="startEditingDateWork(assignment.work)"')
        expect(source).toContain('@click.stop="openDeleteWorkDialog(assignment.work)"')
        expect(source).toContain('<v-dialog v-model="deleteWorkDialog.open" persistent max-width="460">')
        expect(source).toContain('<section v-if="!workDialogFormOpen">')
        expect(source).toContain('<v-card-actions v-if="!workDialogFormOpen">')
        expect(source).toContain('v-model="workDialogTab"')
        expect(source).toContain(':disabled="workDialogTypeEditing || workDialogModeEditing"')
        expect(source).toContain('<v-tab value="work">Arbeit</v-tab>')
        expect(source).toContain('<v-tab v-if="!workDialogForm.is_group_work" value="students">Schüler:innen</v-tab>')
        expect(source).toContain('<v-tab v-if="workDialogForm.is_group_work" value="groups">Gruppen</v-tab>')
        expect(source).toContain('class="course-table-work-tab-panels"')
        expect(source).toContain('<div v-show="workDialogTab === \'work\'">')
        expect(source).toContain('data-testid="course-table-work-students-panel"')
        expect(source).toContain('v-show="workDialogTab === \'students\'"')
        expect(source).toContain('v-for="row in individualWorkGradeRows"')
        expect(source).toContain('setIndividualWorkStudentComment(row.studentId, $event)')
        expect(source).toContain('v-for="item in availableWorkGradeItems"')
        expect(source).toContain('toggledCourseWorkGrade(row.grade, item.value)')
        expect(source).toContain('v-if="workDialogForm.is_group_work"')
        expect(source).toContain('v-show="workDialogTab === \'groups\'"')
        expect(source).toContain('v-for="(group, groupIndex) in workDialogGroups"')
        expect(source).toContain('v-for="student in unassignedWorkGroupStudents"')
        expect(source).toContain('>Nicht zugeordnet</strong>')
        expect(source).toContain('@dragstart="startUnassignedWorkGroupStudentDrag($event, student.value)"')
        expect(source.indexOf('>Nicht zugeordnet</strong>')).toBeLessThan(source.indexOf('v-for="(group, groupIndex) in workDialogGroups"'))
        expect(source).toContain('{{ workGroupMemberCountTitle(group) }}')
        expect(source).toContain('workDialogGroupDateEditingIndex === groupIndex')
        expect(source).toContain('v-model:menu="workDialogGroupDateMenuOpen"')
        expect(source).toContain('@click.stop="beginWorkDialogGroupDateEditing(groupIndex)"')
        expect(source).toContain('@update:menu="handleWorkDialogGroupDateMenu"')
        expect(source).toContain('@update:model-value="applyWorkDialogGroupDate(groupIndex, $event)"')
        expect(source).toContain('label="Gruppendatum"')
        expect(source).toContain('prepend-icon="mdi-calendar-edit"')
        expect(source).toContain('v-for="(studentNameValue, studentIndex) in workGroupStudentNames(group)"')
        expect(source).toContain('class="pa-3 course-table-work-group-card cursor-pointer"')
        expect(source).toContain('@click="openWorkDialogGroupDetails(groupIndex)"')
        expect(source).toContain("'course-table-work-group-card--drop-target':")
        expect(source).toContain('@drop.prevent="dropWorkGroupStudent(groupIndex)"')
        expect(source).toContain('class="course-table-work-group-student-chip"')
        expect(source).toContain('@dragstart="startWorkGroupStudentDrag($event, groupIndex, group.student_ids[studentIndex])"')
        expect(source).toContain('@dragstart.stop="startWorkGroupStudentDrag($event, groupIndex, internalItem.value)"')
        expect(source).toContain('@click:close="removeWorkGroupStudent(groupIndex, group.student_ids[studentIndex])"')
        expect(source).toContain('@click:close="removeWorkGroupStudent(groupIndex, internalItem.value)"')
        expect(source).toContain('@click="addWorkDialogGroup"')
        expect(source).toContain('v-model="group.student_ids"')
        expect(source).toContain(':items="workGroupStudentItems(groupIndex)"')
        expect(source).toContain('@click.stop="removeWorkDialogGroup(groupIndex)"')
        expect(source).toContain('<v-dialog v-model="workDialogGroupDetails.open" persistent max-width="720">')
        expect(source).toContain('v-model="workDialogGroupDetailsGroup.comment"')
        expect(source).toContain('label="Beschreibung"')
        expect(source).toContain('v-for="row in workGroupGradeRows(workDialogGroupDetailsGroup)"')
        expect(source).toContain("v-if=\"availableWorkGradeInputMode === 'fixed'\"")
        expect(source).toContain("['free', 'plus', 'plus_minus', 'points'].includes(availableWorkGradeInputMode)")
        expect(source).toContain('Keine Bewertung vorgesehen.')
        expect(source).toContain('toggledCourseWorkGrade(row.grade, item.value)')
        expect(source).toContain('label="Kommentar"')
        expect(source).toContain('setWorkGroupStudentComment(workDialogGroupDetails.groupIndex, row.studentId, $event)')
        expect(source.indexOf(
            'setWorkGroupStudentComment(workDialogGroupDetails.groupIndex, row.studentId, $event)',
        )).toBeLessThan(source.indexOf(
            'setWorkGroupStudentGrade(',
        ))
        expect(source).toContain(
            'grid-template-columns: minmax(0, 1fr) minmax(240px, 2fr) minmax(100px, 130px);',
        )
        expect(source).toContain('data-testid="course-table-date-random-groups"')
        expect(source).not.toContain('data-testid="course-table-date-edit-random-groups"')
        expect(source).toContain('prepend-icon="mdi-shuffle-variant"')
        expect(source).toContain('v-if="hasSavedRandomGroupConfiguration"')
        expect(source).toContain('{{ workDialogForm.group_size }} Mitglieder pro Gruppe')
        expect(source).not.toContain('title="Zufällige Gruppen bearbeiten"')
        expect(source).toContain('@click="openRandomGroupsDialog"')
        expect(source).toContain('v-if="hasUnassignedWorkGroupStudents"')
        expect(source).toContain('>Alles Ok</span>')
        expect(source).toContain('v-model="randomGroupsDialog.open"')
        expect(source).toContain('v-model.number="randomGroupsDialog.groupSize"')
        expect(source).toContain('label="Mitglieder pro Gruppe"')
        expect(source).toContain(':max="maxRandomGroupSize"')
        expect(source).toContain('höchstens ${maxRandomGroupSize} Mitglieder')
        expect(source).toContain('Gruppengrößen:')
        expect(source).toContain('{{ randomGroupSizePreview }}')
        expect(source).toContain('this.generateRandomWorkDialogGroups(groupSize)')
        expect(source).toContain('Erstellen')
        expect(source).toContain('Zufällige Gruppen')
        expect(source).toContain('Neue Gruppe')
        expect(source).toContain('Für diese Gruppenarbeit sind noch keine Gruppen definiert.')
        expect(source).not.toContain("{{ workDialogForm.id ? 'Arbeit bearbeiten' : 'Neue Arbeit erstellen' }}")
        expect(source).toContain(':disabled="assessmentLocked || workSaving || workDialogTypeEditing || workDialogModeEditing"')
        expect(source).toContain('data-testid="course-table-date-create-work-mode"')
        expect(source).toContain('v-model="workDialogForm.is_group_work"')
        expect(source).toContain('<v-btn :value="false">Einzelarbeit</v-btn>')
        expect(source).toContain('<v-btn :value="true">Gruppenarbeit</v-btn>')
        expect(source).toContain('data-testid="course-table-date-edit-work-date"')
        expect(source).toContain('@click="beginWorkDialogDateEditing"')
        expect(source).toContain('@keydown.enter.prevent="beginWorkDialogDateEditing"')
        expect(source).not.toContain('title="Datum ändern"')
        expect(source).toContain('data-testid="course-table-date-work-date-input"')
        expect(source).toContain('@update:model-value="applyWorkDialogDate"')
        expect(source).toContain('<template #day="{ item, props }">')
        expect(source).toContain("workDialogCourseDateKeys.includes(item.isoDate) ? 'primary' : props.color")
        expect(source).toContain('<WorkFinalDeadline v-if="workDialogFormOpen"')
        expect(source).toContain('@change="applyWorkDialogFinalDeadline"')
        expect(source).toContain('data-testid="course-table-date-work-duration"')
        expect(source).toContain('prepend-icon="mdi-timer-sand"')
        expect(source).toContain('{{ workDialogDurationLabel }}')
        expect(source).toContain(':data-testid="`course-table-date-work-start-${assignment.work.id}`"')
        expect(source).toContain('v-if="assignment.work.date_for_all_groups"')
        expect(source).toContain('{{ compactCourseDateTitle({ date: assignment.work.date_for_all_groups }) }}')
        expect(source).toContain(':data-testid="`course-table-date-work-duration-${assignment.work.id}`"')
        expect(source).toContain('{{ courseWorkDurationLabel(assignment.work) }}')
        const workDialogTitleEnd = source.indexOf('</v-card-title>', source.indexOf('<v-dialog v-model="workDialog.open"'))
        expect(source.indexOf('<WorkFinalDeadline v-if="workDialogFormOpen"')).toBeLessThan(workDialogTitleEnd)
        expect(source).toContain('@click="saveDateWork"')
        expect(source).toContain('@click="confirmDeleteDateWork"')
        expect(source.indexOf('class="course-table-title-row"')).toBeLessThan(source.indexOf('class="course-table-work-row"'))
        expect(source.indexOf('class="course-table-work-row"')).toBeLessThan(source.indexOf('v-for="(student, studentIndex) in sortedSelectedStudents"'))
        expect(source).toContain('class="course-table-date-attendance-actions"')
        expect(source).toContain('class="course-table-date-attendance-action"')
        expect(source).toContain('@click.stop="openBulkAttendanceDialog(courseDate, true)"')
        expect(source).toContain('@click.stop="openBulkAttendanceDialog(courseDate, false)"')
        expect(source).toContain('<v-dialog v-model="bulkAttendanceDialog.open" persistent max-width="460">')
        expect(source).toContain('@click="confirmBulkAttendance"')
        expect(source).toContain(':data-course-date-key="courseDateScrollKey(courseDate)"')
        expect(source).toContain('class="course-table-student-col"')
        expect(source).toContain('{{ sortedSelectedStudents.length }} Schüler:innen')
        expect(source).toContain('class="course-table-date-col"')
        expect(source).toContain("'course-table-date-col--free': isFreeCourseDate(courseDate)")
        expect(source).toContain('v-else-if="studentIndex === 0"')
        expect(source).toContain(':rowspan="sortedSelectedStudents.length"')
        expect(source).toContain('class="course-table-free-reason"')
        expect(source).toContain('.course-table thead th.course-table-date-col--free,')
        expect(source).toContain('vertical-align: top;')
        expect(source).toContain('top: 8px;')
        expect(source).toContain('writing-mode: vertical-rl;')
        expect(source).toContain('text-orientation: mixed;')
        expect(source).toContain('font-size: 1.24rem;')
        expect(source).toContain('letter-spacing: 0.08em;')
        expect(source.replace(/\r\n/g, '\n')).toContain('.course-table-entry-cell--free-reason {\n    overflow: hidden;')
        expect(source).toContain('width: 88px;')
        expect(source).toContain('position: absolute;')
        expect(source).toContain('max-height: calc(100% - 16px);')
        expect(source).not.toContain('transform: rotate(90deg);')
        expect(source).toContain('v-for="courseDate in sortedCourseDates"')
        expect(source).toContain('v-for="(student, studentIndex) in sortedSelectedStudents"')
        expect(source).toContain("'course-table-entry-cell--interactive': true")
        expect(source).toContain("'course-table-entry-cell--absent': tableView === 'entries' && studentAttendanceState(student, courseDate) === false")
        expect(source).toContain('.course-table-entry-cell--absent {')
        expect(source).toContain("v-if=\"attendanceVisible && tableView === 'entries' && studentAttendanceState(student, courseDate) !== null\"")
        expect(source).toContain('class="course-table-entry-cell-attendance-marker"')
        expect(source).toContain(":aria-label=\"studentAttendanceState(student, courseDate) ? 'Anwesend' : 'Abwesend'\"")
        expect(source).toContain('.course-table-entry-cell-attendance-marker {')
        expect(source).toMatch(/\.course-table-entry-cell\s*\{[^}]*position:\s*relative;/)
        expect(source).toContain('right: 3px;')
        expect(source).toContain('top: 3px;')
        expect(source).not.toContain('background: rgba(var(--v-theme-error), 0.14) !important;')
        expect(source).toContain('data-testid="course-table-entry-cell-badges"')
        expect(source).toContain("v-if=\"tableView === 'entries' && entriesForCell(student, courseDate).length\"")
        expect(source).toContain('data-testid="course-table-entry-cell-supplementary-row"')
        expect(source).toContain('v-for="entry in supplementaryEntriesForCell(student, courseDate)"')
        expect(source).toContain('data-testid="course-table-entry-cell-performance-row"')
        expect(source).toContain('v-for="entry in compactPerformanceEntriesForCell(student, courseDate)"')
        expect(source).toContain('{{ compactCellEntryType(entry) }}<template v-if="entryTypeHasProperties(entry)">:&nbsp;')
        expect(source).toContain("'font-weight-bold': compactCellEntryGrade(entry)")
        expect(source).toContain("'course-table-entry-cell-grade--missing': !compactCellEntryGrade(entry)")
        expect(source).toContain("{{ compactCellEntryGrade(entry) || 'N/A' }}")
        expect(source).toContain('v-if="entryExpectsProperty(entry)"')
        expect(source).not.toContain("{{ compactCellEntryGrade(entry) || 'NA' }}")
        expect(source).toMatch(/\.course-table-entry-cell-badge \{[\s\S]*font-weight: 400;/u)
        expect(source).toMatch(/\.course-table-entry-cell-grade--missing \{[^}]*font-weight: 400;/u)
        expect(source).not.toContain('class="course-table-entry-cell-comment"')
        expect(source).not.toContain('{{ entry.description }}')
        expect(source).toContain('content-class="course-table-entry-tooltip"')
        expect(source).toContain('v-for="detail in cellEntryHoverItems(student, courseDate)"')
        expect(source).toContain("{{ detail.isWork ? 'Bewertung' : 'Note' }}: {{ detail.grade }}")
        expect(source).toContain('{{ detail.comment }}')
        expect(source.indexOf('data-testid="course-table-entry-cell-supplementary-row"'))
            .toBeLessThan(source.indexOf('data-testid="course-table-entry-cell-performance-row"'))
        expect(source).not.toContain('{{ compactCellEntryLabel(entry) }}')
        expect(source).toContain("'course-table-entry-cell--selected': isEntryDialogCellSelected(student, courseDate)")
        expect(source).toContain('<v-tooltip')
        expect(source).toContain('activator="parent"')
        expect(source).toContain('content-class="course-table-work-tooltip"')
        expect(source).toContain('class="course-table-work-summary-count"')
        expect(source).toContain('Keine Arbeit eingetragen. Klicken, um eine Arbeit anzulegen.')
        expect(source).toContain('@click="activateStudentCell(student, courseDate)"')
        expect(source).toContain('@keydown.enter.self.prevent="activateStudentCell(student, courseDate)"')
        expect(source).toContain('@keydown.space.self.prevent="activateStudentCell(student, courseDate)"')
        expect(source).toContain('<v-dialog v-model="entryDialog.open" persistent max-width="860"')
        expect(source).toContain('data-testid="course-table-entry-dialog-meta"')
        expect(source).toContain('<strong>Schüler:in:</strong> {{ studentName(entryDialog.student) }}')
        expect(source).toContain('<strong>Termin:</strong> {{ compactCourseDateTitle(entryDialog.courseDate) }}')
        expect(source).toContain('aria-label="Anwesenheit auswählen"')
        expect(source).toContain('data-testid="course-table-entry-attendance-status"')
        expect(source).toContain("? 'anwesend'")
        expect(source).toContain(": 'abwesend' }}")
        expect(source).toContain('<span class="text-caption text-medium-emphasis mr-1">Ändern:</span>')
        expect(source).toContain("? 'flat' : 'outlined'")
        expect(source).toContain('v-if="studentAttendanceState(entryDialog.student, entryDialog.courseDate) !== null"')
        expect(source).toContain('v-else-if="studentAttendanceState(student, courseDate) !== null"')
        expect(source).toContain('@click="setEntryDialogAttendance(true)"')
        expect(source).toContain('@click="setEntryDialogAttendance(false)"')
        expect(source).not.toContain('data-testid="course-table-cell-entry-work-periods"')
        expect(source).toContain('course-table-cell-entry-work-period-${entry.uid}')
        expect(source).toContain("v-if=\"entry.source === 'course_work' && courseWorkEntryPeriod(entry)\"")
        expect(source).toContain("courseWorkForCellEntry(entry).is_group_work ? 'deep-purple' : 'primary'")
        expect(source).toContain("courseWorkForCellEntry(entry).is_group_work ? 'mdi-account-group' : 'mdi-account-outline'")
        expect(source).toContain('{{ courseWorkEntryModeTitle(entry) }}')
        expect(source).toContain('<strong>Beginn/Abgabefrist:</strong> {{ courseWorkEntryPeriod(entry).finishDateTitle }}')
        expect(source).toContain('<strong>Beginn:</strong> {{ courseWorkEntryPeriod(entry).startDateTitle }}')
        expect(source).toContain('<strong>Abgabefrist:</strong> {{ courseWorkEntryPeriod(entry).finishDateTitle }}')
        expect(source).toContain('<strong>Dauer:</strong> {{ courseWorkEntryPeriod(entry).durationLabel }}')
        expect(source).toContain('data-testid="course-table-cell-entry-list"')
        expect(source).toContain('course-table-cell-work-entry-${entry.uid}')
        expect(source).toContain('course-table-cell-work-comment-${entry.uid}')
        expect(source).toContain('course-table-cell-work-grade-${entry.uid}')
        expect(source).toContain('course-table-cell-work-save-${entry.uid}')
        expect(source).toContain('course-table-cell-work-open-${entry.uid}')
        expect(source).toContain("v-if=\"courseWorkEntryGradeInputMode(entry) === 'fixed'\"")
        expect(source).toContain("['free', 'plus', 'plus_minus', 'points'].includes(courseWorkEntryGradeInputMode(entry))")
        expect(source).toContain('Für diesen Eintragstyp ist keine Bewertung vorgesehen.')
        expect(source).toContain('Weitere Gruppenmitglieder')
        expect(source).toContain('v-for="member in courseWorkEntryOtherGroupMembers(entry)"')
        expect(source).toContain('content-class="course-table-group-member-tooltip"')
        expect(source).toContain('<template #activator="{ props }">')
        expect(source).toContain('v-bind="props"')
        expect(source).toContain('{{ member.name }}')
        expect(source).toContain("{{ member.grade || 'Keine Note' }}")
        expect(source).toContain("{{ member.comment || 'Kein Kommentar' }}")
        expect(source).toContain("updateCourseWorkEntryDraft(entry, 'comment', $event)")
        expect(source).toContain('v-for="item in courseWorkEntryGradeItems(entry)"')
        expect(source).toContain('toggledCourseWorkGrade(courseWorkEntryDraft(entry).grade, item.value)')
        expect(source).toContain('@click="saveCourseWorkCellEntry(entry)"')
        expect(source).toContain('@click="openCourseWorkFromCellEntry(entry)"')
        expect(source).not.toContain('course-table-cell-edit-entry-${entry.uid}')
        expect(source).toContain('course-table-cell-delete-entry-${entry.uid}')
        expect(source).toContain('@click.stop="openDeleteEntryDialog(entry)"')
        expect(source.indexOf('course-table-cell-delete-entry-${entry.uid}')).toBeGreaterThan(
            source.indexOf('course-table-cell-entry-card-${entry.uid}'),
        )
        expect(source.indexOf('course-table-cell-delete-entry-${entry.uid}')).toBeLessThan(
            source.indexOf('course-table-cell-entry-edit-form-${entry.uid}'),
        )
        expect(source).toContain(':disabled="!canModifyCellEntry(entry) || entryDeleting"')
        expect(source).toContain('Einträge aus Arbeiten können nur über die Arbeit gelöscht werden.')
        expect(source).toContain('course-table-cell-entry-card-${entry.uid}')
        expect(source).toContain('course-table-cell-entry-edit-form-${entry.uid}')
        expect(source).toContain('data-testid="course-table-cell-entry-edit-type"')
        expect(source).toContain('<v-chip size="small" :color="cellEntryColor(entry)" variant="tonal">')
        expect(source.match(/@click="selectCellEntryType\(item.value\)"/gu)).toHaveLength(1)
        expect(source).toContain('mdi-comment-text-outline')
        expect(source).toContain('.course-table-cell-entry-list-comment {')
        expect(source).toContain("'course-table-cell-entry--selected': selectedCellEntryUid === entry.uid")
        expect(source).toContain('@click="toggleCellEntry(entry)"')
        expect(source).toContain('@keydown.enter.self.prevent="toggleCellEntry(entry)"')
        expect(source).toContain('v-if="isCellEntryExpanded(entry) && entry.source === \'course_work\'')
        expect(source).toContain('v-if="entryFormOpen && entryForm.uid === entry.uid"')
        expect(source).toContain('In dieser Zelle sind noch keine Einträge vorhanden.')
        expect(source).toContain('data-testid="course-table-cell-add-entry"')
        expect(source).toContain('v-if="!entryFormOpen && !selectedCellEntryUid"')
        expect(source).toContain('Neuen Eintrag hinzufügen')
        expect(source).toContain('data-testid="course-table-cell-entry-form"')
        expect(source).toContain('<v-card-actions v-if="!entryFormOpen && !selectedCellEntryUid">')
        expect(source).toContain('<v-dialog v-model="deleteEntryDialog.open" persistent max-width="460">')
        expect(source).toContain('@click="confirmDeleteCellEntry"')
        expect(source).toContain('.course-table-entry-cell--interactive:hover,')
        expect(source).toContain('.course-table-entry-cell--selected {')
        expect(source).toContain('class="course-table-attendance-marker"')
        expect(source).toContain("v-if=\"tableView === 'attendance' && isAttendanceToggleable(courseDate)\"")
        expect(source).toContain('@click="activateStudentCell(student, courseDate)"')
        expect(source).toContain('@click.stop="openBulkAttendanceDialog(courseDate, null)"')
        expect(source).toContain('font-weight: 500;')
        expect(source).toContain('class="course-table-student-subline"')
        expect(source).toContain('studentSexIcon(student)')
        expect(source).toContain('studentFirstName(student)')
        expect(source).toContain('class="course-table-student-class"')
        expect(source).toContain('<CourseStudentIndicators :student="student" :course-id="selected_course.id"')
        expect(source).toContain('<CourseStudentIndicators :student="student" :course-id="selected_course.id" stars-only')
        expect(source).toContain('class="course-table-name-badges d-inline-flex align-center ga-1 flex-nowrap"')
        expect(source).toMatch(/\.course-table-name-badges \{\s*flex: 0 0 auto;\s*white-space: nowrap;/u)
        expect(source).not.toContain('class="course-table-student-comment"')
        expect(source).toContain('{{ studentComment(student) }}')
        expect(source).toContain('content-class="course-table-student-tooltip"')
        expect(source).toContain('v-for="detail in studentTooltipDetails(student)"')
        expect(source).toContain('{{ studentName(student) }}')
        expect(source).toContain('Keine weiteren Angaben.')
        expect(source).toContain('class="course-table-presence-percentage"')
        expect(source).toContain('studentPresencePercentage(student)')
        expect(source).toContain('justify-content: space-between;')
        expect(source).toContain('text-align: right;')
        expect(source).toContain('class="course-table-date-title"')
        expect(source).toContain('text-align: center;')
        expect(source).toContain('table-layout: auto;')
        expect(source).toContain('white-space: nowrap;')
        expect(source).toContain('.course-table-row:nth-child(even) td,')
        expect(source).toContain('padding: 8px 7px;')
        expect(source).toContain('width: 88px;')
        expect(source).toContain('scrollContainer.scrollLeft = Math.max(')
        expect(source).not.toContain('studentEmailText(student)')
        expect(source).not.toContain('Sem 1:')
        expect(source).not.toContain('course-table-entry-placeholder')
        expect(source).not.toMatch(/\.course-table-entry-cell\s*\{[^}]*\n\s*height:\s*(?:38|72)px;/u)
        expect(source).not.toContain('courseDateStatusItems')
        expect(source).not.toContain('course-table-date-statuses')
        expect(source).not.toContain('emptyCellTitle')
        expect(source).not.toContain('width: 230px;')
        expect(source).not.toContain('width: 190px;')
        expect(source).not.toContain('course-table-section-title')
    })

    it('opens work editing through the work card without a separate pencil action', async () => {
        const source = await import('node:fs/promises').then((fs) =>
            fs.readFile('resources/js/pages/admin/teaching/overview/components/CourseTable.vue', 'utf8')
        )

        expect(source).toContain('@click="startEditingDateWork(assignment.work)"')
        expect(source).toContain('{{ assignment.scope }}')
        expect(source).not.toContain('class="text-caption text-medium-emphasis mt-1">{{ assignment.label }}')
        expect(source).not.toContain('course-table-date-edit-work-${assignment.id}')
        expect(source).toContain('course-table-date-delete-work-${assignment.id}')
    })

    it('counts one fixed student column plus one column per course date', () => {
        const ctx = {
            sortedCourseDates: [
                { id: 1 },
                { id: 2 },
                { id: 3 },
            ],
        }

        expect((CourseTable as any).computed.tableColumnCount.call(ctx)).toBe(4)
    })

    it('recognizes configured notifications only for saved manual entries', () => {
        const methods = (CourseTable as any).methods
        const ctx = {
            selected_course: {
                teaching_entry_area: {
                    entry_definitions: [{
                        short_name: 'V',
                        has_notifications: true,
                        notification_recipients: ['class_teacher', 'parents', 'student'],
                    }],
                },
            },
            entryDefinition: methods.entryDefinition,
            canModifyCellEntry: methods.canModifyCellEntry,
        }

        const entry = { id: 17, kind: 'assessment', type: 'V' }
        expect(methods.entryHasNotificationWorkflow.call(ctx, entry)).toBe(true)
        expect(methods.entryHasNotificationWorkflow.call(ctx, { ...entry, id: null })).toBe(false)
        expect(methods.entryHasNotificationWorkflow.call(ctx, { ...entry, source: 'course_work' })).toBe(false)
        expect(methods.entryHasNotificationWorkflow.call(ctx, { ...entry, type: 'M' })).toBe(false)
    })

    it('shows the student warning only while an email confirmation is pending', async () => {
        const methods = (CourseTable as any).methods
        const ctx = {
            entryStore: {
                courseEntries: [
                    { user_id: 27, has_pending_notification_confirmation: true },
                    { user_id: 28, has_pending_notification_confirmation: false },
                ],
            },
            registeredStudentUserId: (student: { user_id: number }) => student.user_id,
        }

        expect(methods.studentHasPendingNotificationConfirmation.call(ctx, { user_id: 27 })).toBe(true)
        expect(methods.studentHasPendingNotificationConfirmation.call(ctx, { user_id: 28 })).toBe(false)
        expect(methods.studentHasPendingNotificationConfirmation.call(ctx, { user_id: 29 })).toBe(false)

        const source = await import('node:fs/promises').then((fs) =>
            fs.readFile('resources/js/pages/admin/teaching/overview/components/CourseTable.vue', 'utf8')
        )

        expect(source).toContain('v-if="studentHasPendingNotificationConfirmation(student)"')
        expect(source).toContain('class="course-table-student-confirmation-warning"')
        expect(source).toContain('E-Mail-Bestätigung ausständig')
    })

    it('selects all available notification recipients after loading them', async () => {
        const methods = (CourseTable as any).methods
        const recipients = [
            { key: 'class-head', available: true },
            { key: 'mother', available: true },
            { key: 'formerly-available', available: false, informed_at: '2026-03-09T10:00:00+00:00' },
            { key: 'missing', available: false },
        ]
        const ctx: any = {
            entryForm: { id: 42 },
            entryHasNotificationWorkflow: vi.fn().mockReturnValue(true),
            entryNotificationAllowed: vi.fn().mockReturnValue(true),
            entryNotificationLoading: false,
            entryNotificationRequestId: 0,
            entryNotificationRecipients: [],
            selectedEntryNotificationRecipientKeys: [],
            entryStore: {
                notificationRecipients: vi.fn().mockResolvedValue(recipients),
            },
        }

        await methods.loadEntryNotificationRecipients.call(ctx, { id: 42 })

        expect(ctx.entryNotificationRecipients).toEqual(recipients)
        expect(ctx.selectedEntryNotificationRecipientKeys).toEqual(['class-head', 'mother', 'formerly-available'])
        expect(ctx.entryNotificationLoading).toBe(false)
    })

    it('renders notification email and timestamp controls in an entry form', async () => {
        const source = await import('node:fs/promises').then((fs) =>
            fs.readFile('resources/js/pages/admin/teaching/overview/components/CourseTable.vue', 'utf8')
        )

        expect(source).toContain('v-if="entryHasNotificationWorkflow(entry)"')
        expect(source).toContain('v-model="selectedEntryNotificationRecipientKeys"')
        expect(source).toContain(':disabled="!recipient.available || Boolean(recipient.informed_at) || entryNotificationSending"')
        expect(source).toContain('Alle verfügbaren Personen sind standardmäßig ausgewählt.')
        expect(source).toContain('Informiert: {{ formatNotificationDateTime(recipient.informed_at) }}')
        expect(source).toContain('E-Mail-Bild abgerufen: {{ formatNotificationDateTime(recipient.opened_at) }}')
        expect(source).toContain('{{ notificationConfirmationLabel(recipient) }}:')
        expect(source).toContain('Per E-Mail informieren')
        expect(source).toContain('Manuell bestätigen')
        expect(source).toContain('@click="confirmEntryNotificationManually(entry, recipient)"')
    })

    it('confirms a sent notification manually and refreshes recipient statuses', async () => {
        const methods = (CourseTable as any).methods
        const recipients = [{
            available: true,
            confirmed_at: '2026-10-20T15:05:00+00:00',
            key: 'mother',
            notification_id: 91,
        }]
        const ctx: any = {
            entryForm: { id: 42 },
            entryNotificationConfirmingId: null,
            entryNotificationAllowed: vi.fn().mockReturnValue(true),
            entryNotificationRecipients: [],
            entryStore: {
                confirmNotification: vi.fn().mockResolvedValue(recipients),
            },
            selectedEntryNotificationRecipientKeys: [],
        }

        await methods.confirmEntryNotificationManually.call(ctx, { id: 42 }, {
            confirmed_at: null,
            notification_id: 91,
        })

        expect(ctx.entryStore.confirmNotification).toHaveBeenCalledWith(42, 91)
        expect(ctx.entryNotificationRecipients).toEqual(recipients)
        expect(ctx.selectedEntryNotificationRecipientKeys).toEqual(['mother'])
        expect(ctx.entryNotificationConfirmingId).toBeNull()
    })

    it('describes how and by whom a notification was confirmed', () => {
        const confirmationLabel = (CourseTable as any).methods.notificationConfirmationLabel

        expect(confirmationLabel({
            confirmation_method: 'manual',
            confirmed_by: 'Anna Admin',
        })).toBe('Manuell bestätigt von Anna Admin')
        expect(confirmationLabel({
            confirmation_method: 'email',
            confirmed_by: 'Maria Muster',
        })).toBe('Über einen älteren E-Mail-Link bestätigt')
        expect(confirmationLabel({
            confirmation_method: 'account',
            confirmed_by: 'Maria Muster',
        })).toBe('Nach Anmeldung bestätigt von Maria Muster')
        expect(confirmationLabel({ confirmation_method: null })).toBe('Bestätigt (Art nicht erfasst)')
    })

    it('keeps legacy text input for single entries when sign_scale is null or missing', async () => {
        for (const signScale of [null, undefined]) {
            const definition: any = { category: 'Benotung', short_name: 'M', name: 'Mitarbeit', has_properties: true, properties_mode: 'plus_minus' }
            if (signScale !== undefined) definition.sign_scale = signScale
            const { wrapper } = mountStudentEntryDialog([definition])
            try {
                await flushPromises()
                const form = wrapper.get('[data-testid="course-table-cell-entry-form"]')
                await form.findAll('button').find((button) => button.text() === 'M - Mitarbeit')!.trigger('click')

                expect(wrapper.find('[data-testid="course-table-new-entry-grades"]').exists()).toBe(false)
                expect(wrapper.find('[data-testid="course-table-new-entry-special-grades"]').exists()).toBe(false)
                expect((wrapper.vm as any).availableEntryGradeInputMode).toBe('plus_minus')
                const valueInput = form.get('input:not([type="date"])')
                await valueInput.setValue('++')
                expect((wrapper.vm as any).entryForm.grade).toBe('++')
                await valueInput.setValue('~')
                expect((wrapper.vm as any).entryForm.grade).toBe('~')
            } finally { wrapper.unmount() }
        }
    })

    it.each([
        { signScale: [], expected: ['+', '-'] },
        { signScale: [{ property: '~', evaluation: 0.5 }], expected: ['+', '~', '-'] },
        { signScale: [{ property: '0', evaluation: 0 }, { property: '~', evaluation: 0.5 }], expected: ['+', '~', '0', '-'] },
        { signScale: [{ property: '2+', evaluation: 2 }, { property: '++', evaluation: 0.5 }, { property: '--', evaluation: -2 }],
            expected: ['2+', '+', '++', '-', '--'] },
    ])('renders only configured fixed sign scale buttons for new single entries ($expected)', async ({ signScale, expected }) => {
        const { wrapper, entries } = mountStudentEntryDialog([
            { category: 'Benotung', short_name: 'M', name: 'Mitarbeit', has_properties: true, properties_mode: 'plus_minus', sign_scale: signScale },
        ])
        vi.mocked(entries.store).mockResolvedValue({ data: { id: 99, type: 'M' } } as never)
        try {
            await flushPromises()
            const form = wrapper.get('[data-testid="course-table-cell-entry-form"]')
            await form.findAll('button').find((button) => button.text() === 'M - Mitarbeit')!.trigger('click')

            const options = wrapper.get('[data-testid="course-table-new-entry-grades"]')
            expect(options.findAll('button').map((button) => button.text())).toEqual(expected)
            expect(form.findAll('input')).toHaveLength(1)
            expect(form.find('input[type="date"]').exists()).toBe(true)

            const specialGrades = wrapper.get('[data-testid="course-table-new-entry-special-grades"]')
            expect(specialGrades.findAll('v-chip').map((chip) => chip.text())).toEqual([
                'NA · Nicht angetreten',
                'VL · Vorgetäuschte Leistung',
                'F · Gefehlt',
            ])

            const minusButton = options.findAll('button').find((button) => button.text() === '-')!
            await minusButton.trigger('click')
            expect((wrapper.vm as any).entryForm.grade).toBe('-')
            expect((wrapper.vm as any).entryForm.grade.charCodeAt(0)).toBe(45)

            await form.findAll('button').find((button) => button.text() === 'Speichern')!.trigger('click')
            await flushPromises()
            expect(entries.store).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ type: 'M', grade: '-' }))
        } finally { wrapper.unmount() }
    })

    it('offers enabled special grades separately from fixed sign scale for new entries', async () => {
        const { wrapper, entries } = mountStudentEntryDialog([
            { category: 'Benotung', short_name: 'M', name: 'Mitarbeit', has_properties: true,
                properties_mode: 'plus_minus', sign_scale: [] },
        ])
        vi.mocked(entries.store).mockResolvedValue({ data: { id: 100, type: 'M' } } as never)
        try {
            await flushPromises()
            const form = wrapper.get('[data-testid="course-table-cell-entry-form"]')
            await form.findAll('button').find((button) => button.text() === 'M - Mitarbeit')!.trigger('click')

            const specialGrades = wrapper.get('[data-testid="course-table-new-entry-special-grades"]')
            expect(specialGrades.findAll('v-chip').map((chip) => chip.text())).toEqual([
                'NA · Nicht angetreten',
                'VL · Vorgetäuschte Leistung',
                'F · Gefehlt',
            ])
            expect(wrapper.get('[data-testid="course-table-new-entry-grades"]').text()).not.toContain('NA')

            await specialGrades.findAll('v-chip')[0].trigger('click')
            expect((wrapper.vm as any).entryForm.grade).toBe('NA')
            await form.findAll('button').find((button) => button.text() === 'Speichern')!.trigger('click')
            await flushPromises()
            expect(entries.store).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ type: 'M', grade: 'NA' }))
        } finally { wrapper.unmount() }
    })

    it('shows a historical unlisted grade when editing, keeps it on save, and replaces it on selection', async () => {
        const entry = { id: 21, user_id: 38, teaching_course_id: 18, date: '2026-10-19', type: 'M', grade: '++', description: 'Bestand' }
        const definition = { category: 'Benotung', short_name: 'M', name: 'Mitarbeit', has_properties: true, properties_mode: 'plus_minus', sign_scale: [{ property: '~', evaluation: 0.5 }] }
        const { wrapper, entries } = mountStudentEntryDialog([definition], { entry, source: 'assessment' })
        vi.mocked(entries.update).mockResolvedValue({ data: { ...entry } } as never)
        try {
            await flushPromises()
            const editForm = wrapper.get(`[data-testid="course-table-cell-entry-edit-form-assessment-21"]`)
            const options = wrapper.get('[data-testid="course-table-edit-entry-grades"]')
            expect(options.findAll('button').map((button) => button.text())).toEqual(['+', '~', '-'])
            expect(editForm.findAll('input')).toHaveLength(0)
            const unlisted = wrapper.get('[data-testid="course-table-entry-unlisted-grade"]')
            expect(unlisted.text()).toContain('++')

            await editForm.findAll('button').find((button) => button.text() === 'Speichern')!.trigger('click')
            await flushPromises()
            expect(entries.update).toHaveBeenCalledWith(expect.objectContaining({ id: 21, grade: '++' }))
        } finally { wrapper.unmount() }

        const reopened = mountStudentEntryDialog([definition], { entry, source: 'assessment' })
        try {
            await flushPromises()
            expect(reopened.wrapper.find('[data-testid="course-table-entry-unlisted-grade"]').exists()).toBe(true)
            const options = reopened.wrapper.get('[data-testid="course-table-edit-entry-grades"]')
            await options.findAll('button').find((button) => button.text() === '-')!.trigger('click')
            await flushPromises()
            expect((reopened.wrapper.vm as any).entryForm.grade).toBe('-')
            expect(reopened.wrapper.find('[data-testid="course-table-entry-unlisted-grade"]').exists()).toBe(false)
        } finally { reopened.wrapper.unmount() }
    })

    it('renders fixed sign scale choices for a course work entry in the cell dialog', async () => {
        const definition = { category: 'Benotung', short_name: 'M', name: 'Mitarbeit', has_properties: true, properties_mode: 'plus_minus', sign_scale: [] }
        const work = {
            id: 65, teaching_course_id: 18, title: 'Plusminusarbeit', type: 'M', is_group_work: false, date_for_all_groups: '2026-10-19',
            groups: [{ student_ids: [38], grade: null, use_individual_grades: true, grades: [{ student_id: 38, grade: '++' }] }],
        }
        const workEntry = {
            id: 31, user_id: 38, teaching_course_id: 18, date: '2026-10-19', type: 'M', grade: '++',
            source: 'course_work', teaching_course_work_id: 65,
        }
        const { wrapper, entries } = mountStudentEntryDialog([definition], { entry: workEntry, source: 'assessment' })
        const works = useCourseWorkStore()
        works.courseWorks = [work] as never
        works.update = vi.fn().mockResolvedValue({ data: { ...work } }) as never
        entries.courseEntries = [workEntry] as never
        ;(wrapper.vm as any).loadCourseTableData = vi.fn().mockResolvedValue(true)
        try {
            await flushPromises()
            ;(wrapper.vm as any).openStandaloneCellEntry({ entry: workEntry, source: 'assessment' })
            await flushPromises()

            const gradeBox = wrapper.get('[data-testid="course-table-cell-work-grade-assessment-31"]')
            expect(gradeBox.find('input').exists()).toBe(false)
            const optionChips = gradeBox.findAll('v-chip').filter((chip) => chip.attributes('data-testid') !== 'course-table-cell-work-unlisted-grade-assessment-31')
            expect(optionChips.map((chip) => chip.text())).toEqual(['+', '-'])
            expect(wrapper.get('[data-testid="course-table-cell-work-unlisted-grade-assessment-31"]').text()).toContain('++')

            await optionChips.find((chip) => chip.text() === '-')!.trigger('click')
            await flushPromises()
            expect(wrapper.find('[data-testid="course-table-cell-work-unlisted-grade-assessment-31"]').exists()).toBe(false)

            await wrapper.get('[data-testid="course-table-cell-work-save-assessment-31"]').trigger('click')
            await flushPromises()
            expect(works.update).toHaveBeenCalledWith(expect.objectContaining({
                groups: [expect.objectContaining({ grades: [{ student_id: 38, grade: '-' }] })],
            }))
        } finally { wrapper.unmount() }
    })

    it('wraps long sign-scale labels with full accessible names without changing normal grade buttons', async () => {
        const longProperty = 'Sehr lange eigene Zwischenstufe mit 48 Zeichen X'.slice(0, 48)
        const signScaleLabel = teachingSignScaleItems([{ property: longProperty, evaluation: 0.5 }])
            .find((item) => item.value === longProperty)!.value
        const { wrapper } = mountStudentEntryDialog([
            { category: 'Benotung', short_name: 'M', name: 'Mitarbeit', has_properties: true, properties_mode: 'plus_minus',
                sign_scale: [{ property: longProperty, evaluation: 0.5 }] },
            { category: 'Benotung', short_name: 'F', name: 'Feste Noten', has_properties: true, properties_mode: 'fixed',
                fixed_properties: ['1', '2'] },
        ])
        try {
            await flushPromises()
            const form = wrapper.get('[data-testid="course-table-cell-entry-form"]')
            await form.findAll('button').find((button) => button.text() === 'M - Mitarbeit')!.trigger('click')
            const signOptions = wrapper.get('[data-testid="course-table-new-entry-grades"]').findAll('button')
            const longButton = signOptions.find((button) => button.text() === signScaleLabel)!
            expect(longProperty.length).toBeGreaterThan(40)
            expect(longButton.classes()).toContain('course-table-sign-scale-option')
            expect(longButton.attributes('title')).toBe(longProperty)
            expect(longButton.attributes('aria-label') ?? longButton.text()).toBe(longProperty)

            await form.findAll('button').find((button) => button.text() === 'F - Feste Noten')!.trigger('click')
            const normalButtons = wrapper.get('[data-testid="course-table-new-entry-grades"]').findAll('button')
            expect(normalButtons.map((button) => button.text())).toEqual(['1', '2'])
            expect(normalButtons.every((button) => !button.classes().includes('course-table-sign-scale-option'))).toBe(true)
            expect(normalButtons.every((button) => button.attributes('title') === undefined)).toBe(true)
        } finally { wrapper.unmount() }
    })
})
