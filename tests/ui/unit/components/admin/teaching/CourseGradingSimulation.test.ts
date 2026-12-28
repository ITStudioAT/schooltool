import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { defineComponent } from 'vue'
import { createPinia, setActivePinia } from 'pinia'
import CourseGradingSimulation from '@/pages/admin/teaching/settings/components/CourseGradingSimulation.vue'
import { loadCourseGradingReport } from '@/helpers/courseGradingReport'
import { compareCourseGrading } from '@/helpers/courseGradingComparison'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useCourseStore } from '@/stores/admin/teaching/CourseStore'

vi.mock('@/helpers/courseGradingReport', () => ({
    loadCourseGradingReport: vi.fn(),
}))
vi.mock('@/helpers/courseGradingComparison', () => ({
    compareCourseGrading: vi.fn(),
}))

const CourseSelectStub = defineComponent({
    props: {
        modelValue: { type: [Number, String], default: null },
        items: { type: Array, default: () => [] },
        disabled: { type: Boolean, default: false },
    },
    emits: ['update:modelValue'],
    template: `
        <select class="course-select-native" :value="modelValue ?? ''" :disabled="disabled"
            @change="$emit('update:modelValue', items.find(item => String(item.value) === $event.target.value)?.value ?? null)">
            <option value=""></option>
            <option v-for="item in items" :key="item.value" :value="item.value">{{ item.label }}</option>
        </select>
    `,
})

const ButtonStub = defineComponent({
    props: {
        disabled: { type: Boolean, default: false },
        loading: { type: Boolean, default: false },
    },
    emits: ['click'],
    template: '<button type="button" :disabled="disabled || loading" @click="$emit(\'click\')"><slot /></button>',
})

const areas = [
    { id: 10, name: 'Unterstufe' },
    { id: 20, name: 'Oberstufe' },
]
const entries = [
    { id: 1, teaching_entry_area_id: 20, category: 'Benotung', name: 'Mitarbeit' },
    { id: 2, teaching_entry_area_id: 10, category: 'Benotung', name: 'Test' },
]
const baseCourses = [
    { id: 101, title: 'Mathematik 7', user_id: 7, school_id: 3, schoolyear_id: 11, teaching_entry_area_id: 20 },
    { id: 102, title: 'Physik 7', user_id: 7, school_id: 3, schoolyear_id: 11, teaching_entry_area_id: 10 },
    { id: 103, title: 'Fremder Kurs', user_id: 99, school_id: 3, schoolyear_id: 11, teaching_entry_area_id: 10 },
    { id: 104, title: 'Ohne Bereich', user_id: 7, school_id: 3, schoolyear_id: 11, teaching_entry_area_id: 999 },
    { id: 105, title: 'Anderes Jahr', user_id: 7, school_id: 3, schoolyear_id: 12, teaching_entry_area_id: 20 },
]

let wrappers: Array<{ unmount: () => void }> = []

function mountSimulation(options: { courses?: Array<Record<string, unknown>>, indexResult?: boolean } = {}) {
    const courseStore = useCourseStore()
    const indexMock = vi.spyOn(courseStore, 'index').mockImplementation(async () => {
        if (options.indexResult === false) return false
        courseStore.courses = options.courses ?? baseCourses
        return true
    })
    const detailsMock = vi.spyOn(courseStore, 'loadCourseDetails').mockImplementation(async (courseId) => ({
        id: courseId,
        students: [
            { course_student_id: 501, first_name: 'Ada', last_name: 'Beispiel' },
            { course_student_id: 502, first_name: 'Bela', last_name: 'Muster' },
        ],
    } as any))

    const wrapper = mount(CourseGradingSimulation, {
        props: { areas, entries },
        global: {
            stubs: {
                'v-select': CourseSelectStub,
                'v-btn': ButtonStub,
                'v-alert': { template: '<div class="v-alert"><slot /></div>' },
                'v-progress-linear': { template: '<div class="v-progress" />' },
                'v-icon': { template: '<span class="v-icon" />' },
            },
        },
    })
    wrappers.push(wrapper)
    return { wrapper, indexMock, detailsMock }
}

async function selectCourse(wrapper: any, courseId: number) {
    await wrapper.get('select.course-select-native').setValue(String(courseId))
    await flushPromises()
}

function deferred<T>() {
    let resolve!: (value: T) => void
    const promise = new Promise<T>((done) => { resolve = done })
    return { promise, resolve }
}

beforeEach(() => {
    setActivePinia(createPinia())
    const adminStore = useAdminStore()
    adminStore.config = {
        user: { id: 7 },
        selected_school: { id: 3 },
        selected_schoolyear: { id: 11 },
    } as any
    vi.mocked(loadCourseGradingReport).mockReset()
    vi.mocked(compareCourseGrading).mockReset()
})

afterEach(() => {
    for (const wrapper of wrappers) wrapper.unmount()
    wrappers = []
    vi.restoreAllMocks()
})

describe('CourseGradingSimulation', () => {
    it('excludes scenario reports and shows exactly one overall grade per model without exam labels', async () => {
        const assessment = { value: 'work:301', label: 'Klassenarbeit Dezimalzahlen' }
        const students = [{ course_student_id: 501 }, { course_student_id: 502 }]
        const scenarioStudents = [{ course_student_id: 501, semesters: [] }]
        const report = {
            course_id: 101,
            schoolyear_id: 11,
            students,
            assessment_options: [assessment],
            without_assessment: { value: assessment.value, students: scenarioStudents },
        }
        vi.mocked(loadCourseGradingReport).mockResolvedValue(report as any)
        vi.mocked(compareCourseGrading).mockReturnValue([
            {
                courseStudentId: 501,
                previous: { grade: 2, calculationValue: 2.4, percentage: 78, periods: [], issues: [] },
                proposed: { grade: 3, calculationValue: 2.8, percentage: 66, periods: [], issues: [] },
            },
            {
                courseStudentId: 502,
                previous: { grade: null, calculationValue: null, percentage: null, periods: [], issues: [] },
                proposed: { grade: 1, calculationValue: 1.2, percentage: 91, periods: [], issues: [] },
            },
        ] as any)
        const { wrapper, detailsMock } = mountSimulation()
        await flushPromises()
        await selectCourse(wrapper, 101)
        await wrapper.get('.simulation-start-button').trigger('click')
        await flushPromises()

        expect(loadCourseGradingReport).toHaveBeenCalledTimes(1)
        expect(loadCourseGradingReport).toHaveBeenCalledWith(101, 11, expect.any(AbortSignal), {})
        expect(detailsMock).toHaveBeenCalledTimes(1)
        expect(compareCourseGrading).toHaveBeenCalledTimes(1)
        expect(compareCourseGrading).toHaveBeenCalledWith(report, areas[1], [entries[0]])

        expect(wrapper.find('.simulation-assessment-select').exists()).toBe(false)
        expect(wrapper.find('.simulation-assessment-controls').exists()).toBe(false)
        expect(wrapper.find('.simulation-impact').exists()).toBe(false)
        expect(wrapper.find('.simulation-impact-scenario').exists()).toBe(false)
        expect(wrapper.find('.simulation-impact-grade-value').exists()).toBe(false)
        expect(wrapper.text()).not.toContain('Mit Prüfung')
        expect(wrapper.text()).not.toContain('Ohne Prüfung')
        expect(wrapper.text()).not.toContain('Prüfung für den Vergleich')
        expect(wrapper.text()).not.toContain('Prüfungsvergleich')
        expect(wrapper.text()).not.toContain('Rechenweg mit Prüfung')
        expect(wrapper.text()).not.toContain('Rechenweg der Grundnote')

        const cards = wrapper.findAll('.simulation-student-card')
        expect(cards).toHaveLength(2)
        for (const card of cards) {
            const cells = card.findAll('.simulation-model-cell')
            expect(cells).toHaveLength(2)
            for (const cell of cells) {
                expect(cell.findAll('.simulation-grade-value')).toHaveLength(1)
                expect(cell.findAll('.simulation-metric-label').map((label) => label.text())).toEqual([
                    'Gesamtnote', 'Punktequote',
                ])
            }
        }
        const firstCells = cards[0].findAll('.simulation-model-cell')
        expect(firstCells[0].get('.simulation-grade-value').text()).toBe('2')
        expect(firstCells[0].text()).toContain('Rechenwert 2,4')
        expect(firstCells[0].get('.simulation-percentage-value').text()).toBe('78 %')
        expect(firstCells[1].get('.simulation-grade-value').text()).toBe('3')
        expect(firstCells[1].get('.simulation-percentage-value').text()).toBe('66 %')
        expect(cards[1].findAll('.simulation-model-cell')[0].get('.simulation-grade-value').text()).toBe('–')
        expect(cards[1].findAll('.simulation-model-cell')[0].text()).toContain('Keine Note')
    })

    it('shows an existing exam decision only for the student and model that have it', async () => {
        const examDecision = 'Prüfungstabelle: Gesamtnote 3 + Prüfungsnote 2 → Gesamtnote 2. Die Prüfung wird nicht gewichtet.'
        const report = { course_id: 101, schoolyear_id: 11, students: [{ course_student_id: 501 }, { course_student_id: 502 }] }
        vi.mocked(loadCourseGradingReport).mockResolvedValue(report as any)
        vi.mocked(compareCourseGrading).mockReturnValue([
            {
                courseStudentId: 501,
                previous: {
                    grade: 3, calculationValue: 2.8, percentage: 74,
                    calculation: 'Rechenweg ohne Entscheidung',
                    periods: [{ label: 'Schuljahr', grade: 3, percentage: 74, details: ['Mitarbeit: Note 3'], issues: [] }],
                    issues: [],
                },
                proposed: {
                    grade: 2, calculationValue: 2.3, percentage: 79, examDecision,
                    periods: [{ label: 'Schuljahr', grade: 2, percentage: 79, details: ['Mitarbeit: Note 2'], issues: [] }],
                    issues: [],
                },
            },
            {
                courseStudentId: 502,
                previous: { grade: 4, percentage: 51, periods: [], issues: [] },
                proposed: { grade: 4, percentage: 55, periods: [], issues: [] },
            },
        ] as any)
        const { wrapper } = mountSimulation()
        await flushPromises()
        await selectCourse(wrapper, 101)
        await wrapper.get('.simulation-start-button').trigger('click')
        await flushPromises()

        const cards = wrapper.findAll('.simulation-student-card')
        expect(cards).toHaveLength(2)
        const firstCells = cards[0].findAll('.simulation-model-cell')
        expect(firstCells[0].text()).not.toContain(examDecision)
        expect(firstCells[1].text()).toContain(examDecision)
        expect(firstCells[1].findAll('.simulation-detail-row').map((row) => row.text())).toEqual([
            examDecision,
            'Mitarbeit: Note 2',
        ])
        expect(cards[1].text()).not.toContain(examDecision)
        expect(wrapper.findAll('.simulation-detail-row').filter((row) => row.text() === examDecision)).toHaveLength(1)
        expect(firstCells[0].text()).toContain('Rechenweg ohne Entscheidung')
        expect(firstCells[0].get('.simulation-percentage-value').text()).toBe('74 %')
    })

    it('offers only own comparable courses across entry areas and starts only after explicit selection', async () => {
        const { wrapper, indexMock } = mountSimulation()
        await flushPromises()

        expect(indexMock).toHaveBeenCalledTimes(1)
        const startButton = wrapper.get('.simulation-start-button')
        expect(startButton.attributes('disabled')).toBeDefined()
        expect(wrapper.text()).toContain('Simulation')
        expect(wrapper.text()).toContain('Vergleicht beide Modelle mit denselben Leistungen. Es wird nichts gespeichert.')

        const options = wrapper.findAll('select.course-select-native option').map((option) => option.text())
        expect(options.some((label) => label.includes('Mathematik 7') && label.includes('Oberstufe'))).toBe(true)
        expect(options.some((label) => label.includes('Physik 7') && label.includes('Unterstufe'))).toBe(true)
        expect(options.join(' ')).not.toContain('Fremder Kurs')
        expect(options.join(' ')).not.toContain('Ohne Bereich')
        expect(options.join(' ')).not.toContain('Anderes Jahr')

        expect(loadCourseGradingReport).not.toHaveBeenCalled()
        expect(compareCourseGrading).not.toHaveBeenCalled()
        expect(wrapper.find('.simulation-student-card').exists()).toBe(false)
    })

    it('loads on Start only, uses the course entry area and renders direct comparison details and percentages', async () => {
        const report = { course_id: 101, schoolyear_id: 11, students: [{ course_student_id: 501 }, { course_student_id: 502 }] }
        vi.mocked(loadCourseGradingReport).mockResolvedValue(report as any)
        vi.mocked(compareCourseGrading).mockReturnValue([
            {
                courseStudentId: 501,
                previous: {
                    grade: 2,
                    percentage: 86.666666,
                    periods: [{ label: 'Schuljahr', grade: 2, percentage: 86.666666, details: ['Mitarbeit: 2'], issues: [] }],
                    issues: [],
                },
                proposed: {
                    grade: 3,
                    percentage: 90.256,
                    periods: [{ label: 'Schuljahr', grade: 3, percentage: 90.256, details: ['Teilnote A: Note 3'], issues: [] }],
                    issues: [],
                },
            },
            {
                courseStudentId: 502,
                previous: { grade: null, percentage: 0, periods: [], issues: ['Bisher keine Gesamtnote'] },
                proposed: { grade: 4, percentage: null, periods: [], issues: [] },
            },
        ] as any)

        const { wrapper, detailsMock } = mountSimulation()
        await flushPromises()
        await selectCourse(wrapper, 101)

        expect(wrapper.get('.simulation-start-button').attributes('disabled')).toBeUndefined()
        expect(loadCourseGradingReport).not.toHaveBeenCalled()

        await wrapper.get('.simulation-start-button').trigger('click')
        await flushPromises()

        expect(loadCourseGradingReport).toHaveBeenCalledTimes(1)
        expect(loadCourseGradingReport).toHaveBeenCalledWith(101, 11, expect.any(AbortSignal), {})
        expect(detailsMock).toHaveBeenCalledWith(101)
        expect(compareCourseGrading).toHaveBeenCalledWith(report, areas[1], [entries[0]])

        expect(wrapper.get('#course-grading-simulation-title').text()).toBe('Simulation')
        const explanations = wrapper.findAll('.simulation-percentage-explanation')
        expect(explanations).toHaveLength(1)
        expect(explanations[0].text()).toBe(
            'Punktequote: erreichte geteilt durch mögliche Punkte. Direkt erfasste Noten können die Gesamtnote ändern, zählen aber nicht zur Punktequote.',
        )

        const cards = wrapper.findAll('.simulation-student-card')
        expect(cards).toHaveLength(2)
        expect(cards[0].get('h4').text()).toBe('Ada Beispiel')
        expect(cards[1].get('h4').text()).toBe('Bela Muster')

        const firstCells = cards[0].findAll('.simulation-model-cell')
        expect(firstCells).toHaveLength(2)
        expect(firstCells[0].text()).toContain('Bisherige Berechnung')
        expect(firstCells[0].get('.simulation-grade-value').text()).toBe('2')
        expect(firstCells[0].get('.simulation-percentage-value').text()).toBe('86,67 %')
        expect(firstCells[1].text()).toContain('Berechnung neu')
        expect(firstCells[1].get('.simulation-grade-value').text()).toBe('3')
        expect(firstCells[1].get('.simulation-percentage-value').text()).toBe('90,26 %')

        // Details are rendered directly without disclosure widgets or clicks.
        expect(wrapper.find('details').exists()).toBe(false)
        expect(wrapper.find('summary').exists()).toBe(false)
        expect(firstCells[1].findAll('.simulation-detail-row').map((row) => row.text())).toEqual(['Teilnote A: Note 3'])
        // Single school year: overall grade is not repeated in a period header, and no period quote is duplicated.
        expect(firstCells[0].find('.simulation-period-header').exists()).toBe(false)
        expect(firstCells[0].text()).not.toContain('Schuljahr')

        const secondCells = cards[1].findAll('.simulation-model-cell')
        expect(secondCells[0].get('.simulation-grade-value').text()).toBe('–')
        expect(secondCells[0].text()).toContain('Keine Note')
        expect(secondCells[0].get('.simulation-percentage-value').text()).toBe('0 %')
        expect(secondCells[0].text()).toContain('Bisher keine Gesamtnote')
        expect(secondCells[0].findAll('.simulation-issue-row').map((row) => row.text())).toEqual(['Bisher keine Gesamtnote'])
        expect(secondCells[1].get('.simulation-grade-value').text()).toBe('4')
        expect(secondCells[1].get('.simulation-percentage-value').text()).toBe('—')
        expect(secondCells[1].get('.simulation-percentage-value').text()).not.toContain('0')
    })

    it('shows semester titles, grades and percentages in period headers only for multiple semesters', async () => {
        vi.mocked(loadCourseGradingReport).mockResolvedValue({
            course_id: 101, schoolyear_id: 11, students: [{ course_student_id: 501 }],
        } as any)
        vi.mocked(compareCourseGrading).mockReturnValue([
            {
                courseStudentId: 501,
                previous: {
                    grade: 3,
                    percentage: 61.25,
                    periods: [
                        {
                            label: '1. Semester',
                            grade: 2,
                            percentage: 78,
                            details: ['Schularbeit: 78 / 100 Punkte'],
                            issues: [],
                        },
                        {
                            label: '2. Semester',
                            grade: 4,
                            percentage: null,
                            details: ['Mitarbeit: ohne Punktequote'],
                            issues: ['Zeitraum unvollständig'],
                        },
                    ],
                    issues: [],
                },
                proposed: {
                    grade: 3,
                    percentage: 0,
                    periods: [
                        { label: '1. Semester', grade: 2, percentage: 70.125, details: ['Teilnote A: Note 2'], issues: [] },
                        { label: '2. Semester', grade: 4, percentage: 0, details: ['Teilnote A: Note 4'], issues: [] },
                    ],
                    issues: [],
                },
            },
        ] as any)

        const { wrapper } = mountSimulation()
        await flushPromises()
        await selectCourse(wrapper, 101)
        await wrapper.get('.simulation-start-button').trigger('click')
        await flushPromises()

        const cells = wrapper.get('.simulation-student-card').findAll('.simulation-model-cell')
        expect(cells).toHaveLength(2)

        const previousHeaders = cells[0].findAll('.simulation-period-header')
        expect(previousHeaders).toHaveLength(2)
        expect(previousHeaders[0].text()).toContain('1. Semester')
        expect(previousHeaders[0].text()).toContain('Note 2')
        expect(previousHeaders[0].text()).toContain('78 %')
        expect(previousHeaders[1].text()).toContain('2. Semester')
        expect(previousHeaders[1].text()).toContain('Note 4')
        expect(previousHeaders[1].text()).toContain('Punktequote —')

        // All period details and issues are visible immediately without clicking.
        expect(cells[0].findAll('.simulation-detail-row').map((row) => row.text())).toEqual([
            'Schularbeit: 78 / 100 Punkte',
            'Mitarbeit: ohne Punktequote',
        ])
        expect(cells[0].find('.simulation-issue-row').text()).toContain('Zeitraum unvollständig')
        expect(cells[1].get('.simulation-percentage-value').text()).toBe('0 %')
        const proposedHeaders = cells[1].findAll('.simulation-period-header')
        expect(proposedHeaders[0].text()).toContain('70,13 %')
        expect(proposedHeaders[1].text()).toContain('0 %')
        expect(cells[1].findAll('.simulation-detail-row')).toHaveLength(2)
        expect(wrapper.findAll('ul')).toHaveLength(0)
        expect(wrapper.findAll('.simulation-percentage-explanation')).toHaveLength(1)
    })

    it('clears results on course change and discards stale in-flight responses', async () => {
        const pendingReport = deferred<unknown>()
        vi.mocked(loadCourseGradingReport).mockReturnValue(pendingReport.promise as any)
        vi.mocked(compareCourseGrading).mockReturnValue([
            {
                courseStudentId: 501,
                previous: { grade: 1, periods: [], issues: [] },
                proposed: { grade: 2, periods: [], issues: [] },
            },
        ] as any)

        const { wrapper, detailsMock } = mountSimulation()
        await flushPromises()
        await selectCourse(wrapper, 101)
        await wrapper.get('.simulation-start-button').trigger('click')
        await flushPromises()

        await selectCourse(wrapper, 102)
        pendingReport.resolve({ course_id: 101, schoolyear_id: 11, students: [{ course_student_id: 501 }] })
        await flushPromises()

        expect(wrapper.find('.simulation-student-card').exists()).toBe(false)
        expect(compareCourseGrading).not.toHaveBeenCalled()
        expect(detailsMock).toHaveBeenCalledTimes(1)

        vi.mocked(loadCourseGradingReport).mockResolvedValue({ course_id: 101, schoolyear_id: 11, students: [] } as any)
        await selectCourse(wrapper, 101)
        await wrapper.get('.simulation-start-button').trigger('click')
        await flushPromises()
        expect(wrapper.findAll('.simulation-student-card')).toHaveLength(1)

        await selectCourse(wrapper, 102)
        expect(wrapper.find('.simulation-student-card').exists()).toBe(false)
    })

    it('handles errors, empty results and context changes without keeping stale output', async () => {
        vi.mocked(loadCourseGradingReport).mockRejectedValueOnce(new Error('offline'))
        const { wrapper, indexMock } = mountSimulation()
        await flushPromises()
        await selectCourse(wrapper, 101)
        await wrapper.get('.simulation-start-button').trigger('click')
        await flushPromises()

        expect(wrapper.get('[role="alert"]').text()).toContain('Simulation')
        expect(wrapper.find('.simulation-student-card').exists()).toBe(false)

        vi.mocked(loadCourseGradingReport).mockResolvedValue({ course_id: 101, schoolyear_id: 11, students: [] } as any)
        vi.mocked(compareCourseGrading).mockReturnValue([])
        await wrapper.get('.simulation-start-button').trigger('click')
        await flushPromises()
        expect(wrapper.text()).toContain('keine Schülerdaten')
        expect(wrapper.find('[role="alert"]').exists()).toBe(false)

        const adminStore = useAdminStore()
        adminStore.config = {
            ...(adminStore.config as object),
            selected_schoolyear: { id: 12 },
        } as any
        await flushPromises()

        expect(indexMock).toHaveBeenCalledTimes(2)
        expect((wrapper.get('select.course-select-native').element as HTMLSelectElement).value).toBe('')
        expect(wrapper.text()).not.toContain('keine Schülerdaten')
    })

    it('shows an error and keeps Start disabled when course loading fails or has no comparable courses', async () => {
        const { wrapper, indexMock } = mountSimulation({ indexResult: false })
        await flushPromises()
        expect(wrapper.get('[role="alert"]').text()).toContain('Kurse')
        expect(wrapper.get('.simulation-start-button').attributes('disabled')).toBeDefined()

        const retryButton = wrapper.get('.simulation-retry-courses')
        expect(retryButton.text()).toContain('Kurse erneut laden')
        indexMock.mockImplementationOnce(async () => {
            useCourseStore().courses = baseCourses
            return true
        })
        await retryButton.trigger('click')
        await flushPromises()

        expect(indexMock).toHaveBeenCalledTimes(2)
        expect(wrapper.find('[role="alert"]').exists()).toBe(false)
        expect(wrapper.findAll('select.course-select-native option').length).toBeGreaterThan(2)

        wrapper.unmount()
        wrappers = []
        const emptyMount = mountSimulation({ courses: baseCourses.filter((course) => course.id === 103) })
        await flushPromises()
        expect(emptyMount.wrapper.text()).toContain('Keine vergleichbaren eigenen Kurse')
        expect(emptyMount.wrapper.get('.simulation-start-button').attributes('disabled')).toBeDefined()
    })

    it('does not load with incomplete context and requires exact user, school and year matches', async () => {
        const adminStore = useAdminStore()
        adminStore.config = { user: { id: 7 }, selected_school: { id: 3 }, selected_schoolyear: null } as any
        const { wrapper, indexMock } = mountSimulation({
            courses: [
                ...baseCourses,
                { id: 106, title: 'Ohne user_id', school_id: 3, schoolyear_id: 11, teaching_entry_area_id: 20 },
                { id: 107, title: 'Ohne school_id', user_id: 7, schoolyear_id: 11, teaching_entry_area_id: 20 },
            ],
        })
        await flushPromises()

        expect(indexMock).not.toHaveBeenCalled()
        expect(wrapper.get('select.course-select-native').attributes('disabled')).toBeDefined()
        expect(wrapper.get('.simulation-start-button').attributes('disabled')).toBeDefined()

        adminStore.config = {
            user: { id: 7 },
            selected_school: { id: 3 },
            selected_schoolyear: { id: 11 },
        } as any
        await flushPromises()

        expect(indexMock).toHaveBeenCalledTimes(1)
        const optionLabels = wrapper.findAll('select.course-select-native option').map((option) => option.text()).join(' ')
        expect(optionLabels).not.toContain('Ohne user_id')
        expect(optionLabels).not.toContain('Ohne school_id')

        adminStore.config = { ...adminStore.config, user: { id: 7 }, selected_school: null } as any
        await flushPromises()
        expect(indexMock).toHaveBeenCalledTimes(1)
        expect(wrapper.findAll('select.course-select-native option')).toHaveLength(1)
    })

    it('distinguishes duplicate course titles by classes when available', async () => {
        const { wrapper } = mountSimulation({
            courses: [
                { ...baseCourses[0], title: 'Mathematik', classes: ['7a'] },
                { ...baseCourses[1], title: 'Mathematik', classes: ['7b', '7c'] },
            ],
        })
        await flushPromises()

        const labels = wrapper.findAll('select.course-select-native option').map((option) => option.text())
        expect(labels).toContain('Mathematik (7a) · Oberstufe')
        expect(labels).toContain('Mathematik (7b, 7c) · Unterstufe')
    })

    it('rejects details for another course or another entry area before comparing', async () => {
        vi.mocked(loadCourseGradingReport).mockResolvedValue({ course_id: 101, schoolyear_id: 11, students: [{ course_student_id: 501 }] } as any)
        const { wrapper, detailsMock } = mountSimulation()
        await flushPromises()
        await selectCourse(wrapper, 101)

        detailsMock.mockResolvedValueOnce({ id: 999, teaching_entry_area_id: 20, students: [] } as any)
        await wrapper.get('.simulation-start-button').trigger('click')
        await flushPromises()
        expect(compareCourseGrading).not.toHaveBeenCalled()
        expect(wrapper.find('.simulation-student-card').exists()).toBe(false)
        expect(wrapper.get('[role="alert"]').text()).toContain('Simulation')

        detailsMock.mockResolvedValueOnce({
            id: 101,
            teaching_entry_area_id: 10,
            teaching_entry_area: { id: 10 },
            students: [],
        } as any)
        await wrapper.get('.simulation-start-button').trigger('click')
        await flushPromises()
        expect(compareCourseGrading).not.toHaveBeenCalled()
        expect(wrapper.find('.simulation-student-card').exists()).toBe(false)
        expect(wrapper.get('[role="alert"]').text()).toContain('Simulation')
    })
})
