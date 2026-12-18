import axios from 'axios'
import { flushPromises, mount } from '@vue/test-utils'
import { expect, it, vi } from 'vitest'
import { individualResults, pointsProgress, semesterGradeDetails } from '@/pages/admin/teaching/reports/warningPerformance'
import WarningReports from '@/pages/admin/teaching/reports/WarningReports.vue'

function mountReport() {
    return mount(WarningReports, {
        props: {
            schoolId: 1,
            schoolyear: { id: 2, name: '2026/27', from: '2026-09-01', until: '2027-08-31', sem_2_start: '2027-02-15' },
            semester: 2,
        },
        global: {
            stubs: {
                'v-card': { template: '<article><slot /></article>' }, 'v-card-item': { template: '<div><slot /></div>' },
                'v-card-text': { template: '<div><slot /></div>' }, 'v-col': { template: '<div><slot /></div>' },
                'v-btn': { template: '<button><slot /></button>' }, 'v-chip': { template: '<span><slot /></span>' },
                'v-alert': true, 'v-progress-linear': true,
            },
        },
    })
}

it('runs on demand and shows each negative or previously warned student once, with their evidence', async () => {
    const scope = { school_id: 1, schoolyear_id: 2 }
    const student = (id: number, lastName: string, grade: string | null, extra = {}) => ({
        course_student_id: id, user_id: id + 20, last_name: lastName, first_name: 'Test', schoolclass: '3B', sem_2_grade: grade, ...extra,
    })
    const course = {
        ...scope, teaching_entry_area: { entry_definitions: [{ short_name: 'FW', sokrates_early_warning: 'Frühwarnung: Mahnung' }] }, id: 21, title: 'Mathematik', classes: ['3B'], semester_count: 2,
        students: [
            student(1, 'Versandt', '5'),
            student(2, 'Erfasst', null),
            student(3, 'Bestanden', 'Genügend'),
            student(4, 'Abgemeldet', '5', { canceled_at: '2027-03-01' }),
            student(5, 'Ohne Beurteilung', null),
            student(6, 'Ohne Beleg', 'Nicht genügend'),
            student(7, 'Verbessert', '3', { user_id: null, resolved_user_id: 27 }),
            student(8, 'Neu', null),
            student(9, 'Vorjahr', '3'),
        ],
    }
    const emptyCourse = { ...scope, id: 22, title: 'Informatik', classes: ['3B'], semester_count: 1, students: [] }
    const failedCourse = { ...scope, id: 24, title: 'Auswertung fehlt', students: [] }
    const foreignCourse = { ...scope, schoolyear_id: 3, id: 23, title: 'Anderes Schuljahr' }
    const warningOnlyCourse = { ...course, id: 25, title: 'Physik', students: [student(10, 'Vorhanden', '2')] }
    const result = (courseStudentId: number, value: number, status = 'complete', exact = String(value)) => ({
        course_student_id: courseStudentId, semesters: [{ semester: 2, result: value, status, result_exact: exact,
            parts: [{ name: 'Übungen', status: 'complete', trace: { method: 'overall_points', sum: 3, maximum: 10, points_adjustment: { status: 'complete', adjusted: 4 } },
                config: { overall_points_grade_thresholds: { 4: 6 } }, types: [{ name: 'Test', config: { properties_mode: 'points', maximum_points: 10 },
                    entries: [{ id: 101, date: '2027-03-10', status: 'included', numeric_value: 3, raw_value: '3' },
                        { id: 102, date: '2027-03-11', status: 'incomplete', numeric_value: null, raw_value: null }] }] }] }],
    })
    const warning = (userId: number, type: string, date: string) => ({
        user_id: userId, teaching_course_id: course.id, type, date, has_sokrates_pdf: true,
    })
    const api = '/api/admin/teaching'
    let newlyRecorded = false
    const get = vi.spyOn(axios, 'get').mockImplementation(async (url) => {
        switch (url) {
            case `${api}/courses`: return { data: { data: [course, emptyCourse, foreignCourse, failedCourse, warningOnlyCourse] } }
            case `${api}/courses/24`: return { data: { data: failedCourse } }
            case `${api}/courses/21`: return { data: { data: course } }
            case `${api}/courses/22`: return { data: { data: emptyCourse } }
            case `${api}/courses/25`: return { data: { data: warningOnlyCourse } }
            case `${api}/courses/21/evaluations?semester=2`:
                return { data: { data: { ...scope, course_id: 21, students: [
                    result(2, 4.5, 'complete', '9/2'), result(3, 5), result(5, 5, 'incomplete'),
                    result(6, 4.499999), result(7, 3), result(8, 5), result(9, 3),
                ] } } }
            case `${api}/courses/22/evaluations?semester=2`:
                return { data: { data: { ...scope, course_id: 22, students: [] } } }
            case `${api}/courses/25/evaluations?semester=2`:
                return { data: { data: { ...scope, course_id: 25, students: [result(10, 2)] } } }
            case `${api}/course_student_entries?course_id=25&include_work_labels=1`:
                return { data: { data: [{ ...warning(30, 'FW', '2027-03-01'), teaching_course_id: 25 }] } }
            case `${api}/course_student_entries?course_id=21&include_work_labels=1`:
                return { data: { data: [warning(21, 'FW', '2027-03-01'), warning(22, 'FW', '2026-12-01'),
                    warning(24, 'FW', '2027-03-01'), warning(26, 'LA', '2027-03-15'), warning(27, 'FW', '2026-11-15'),
                    warning(29, 'FW', '2026-04-04'), ...(newlyRecorded ? [warning(28, 'FW', '2027-03-20')] : []),
                    { ...warning(22, 'T', '2027-03-10'), id: 101, grade: '3', teaching_course_work: { title: 'Synthetische Rechenaufgabe' } },
                    { ...warning(22, 'T', '2027-03-11'), id: 102, grade: null }] } }
            case `${api}/courses/21/students/1/warnings/mahnungen`:
                return { data: [{ date: '2027-03-01', name: 'edu.FLOW-Versandbestätigung-2027-03-01.pdf' }] }
            case `${api}/courses/21/students/2/warnings/mahnungen`: throw new Error('Nicht verfügbar')
            case `${api}/courses/21/students/3/warnings/mahnungen`:
            case `${api}/courses/21/students/7/warnings/mahnungen`:
            case `${api}/courses/25/students/10/warnings/mahnungen`:
            case `${api}/courses/21/students/8/warnings/mahnungen`: return { data: [] }
            case `${api}/courses/21/students/6/warnings/mahnungen`:
                return { data: [{ date: '2026-04-04', name: 'edu.FLOW-Versandbestätigung-2026-04-04.pdf' }] }
            default: throw new Error(`Unexpected request ${url}`)
        }
    })
    const wrapper = mountReport()

    try {
        const runButton = () => wrapper.get('header button')
        await flushPromises()
        expect(runButton().text()).toBe('Mahnungen auswerten')
        expect(wrapper.find('table').exists()).toBe(false)
        expect(get).not.toHaveBeenCalled()

        await runButton().trigger('click')
        await flushPromises()
        const rows = wrapper.findAll('tbody tr')
        expect(rows.map(row => row.get('th').text().split(' ')[0])).toEqual([
            'Bestanden', 'Erfasst', 'Neu', 'Ohne', 'Verbessert', 'Versandt', 'Vorhanden',
        ])
        const [projectedWithEnteredGrade, recordedRow, newRow, noEvidenceRow, improvedRow, sentRow] = rows
        const recorded = recordedRow.text()
        const noEvidence = noEvidenceRow.text()
        expect(projectedWithEnteredGrade.get('input').element.disabled).toBe(true)
        expect(newRow.get('input').element.disabled).toBe(false)
        expect(newRow.get('th').text()).not.toContain('GEMAHNT')
        expect(recordedRow.get('th').text()).toContain('GEMAHNT')
        expect(improvedRow.get('th').text()).toContain('GEMAHNT')
        expect(improvedRow.text()).toContain('Eintragsdatum 15.11.2026')
        expect(improvedRow.get('input').element.disabled).toBe(true)
        expect(rows[6].get('th').text()).toContain('GEMAHNT')
        expect(recorded).toContain('Eintragsdatum 01.12.2026')
        expect(recorded).toContain('Original zur Mahnung vom 01.12.2026')
        expect(recorded).toContain('Nicht prüfbar')
        expect(wrapper.text()).not.toMatch(/Prozentpunkte bis positiv|Abstand zu positiv|Positiver Bereich erreicht/)
        expect(recorded).toContain('40 %')
        expect(recorded).toContain('Synthetische Rechenaufgabe · 3 / 10 Punkte · 30 %')
        expect(recorded).toContain('Bewertung offen')
        expect(recordedRow.findAll('.grade-list dd').map(value => value.text())).toEqual(['4,5', '5 nach aktuellem Stand', 'Offen'])
        expect(noEvidenceRow.findAll('.grade-list dd').map(value => value.text())).toEqual(['Unter 4,5', '4 nach aktuellem Stand', 'Nicht genügend'])
        expect(sentRow.findAll('.grade-list dd').map(value => value.text())).toEqual(['Nicht berechenbar', 'Offen', '5'])
        expect(recordedRow.get('input').element.disabled).toBe(true)
        expect(noEvidence).toContain('Kein Eintrag')
        expect(noEvidence).toContain('Ohne Beleg')
        expect(sentRow.text()).toContain('Versandbeleg zur Mahnung vom 01.03.2027')
        expect(wrapper.text()).toContain('Ohne auswertbare Beurteilung: 1')
        expect(wrapper.findAll('h2').map(title => title.text())).toEqual(['Auswertung fehlt', 'Mathematik', 'Physik'])
        expect(wrapper.text()).toContain('Semesterauswertung nicht verfügbar.')

        newlyRecorded = true
        expect(runButton().text()).toBe('Mahnungen erneut auswerten')
        await runButton().trigger('click')
        await flushPromises()
        const refreshedRow = wrapper.findAll('tbody tr').find(row => row.get('th').text().startsWith('Neu'))!
        expect(refreshedRow.get('th').text()).toContain('GEMAHNT')
        expect(refreshedRow.text()).toContain('Eintragsdatum 20.03.2027')

        let finishPreviousRun!: () => void
        get.mockImplementationOnce(() => new Promise(resolve => {
            finishPreviousRun = () => resolve({ data: { data: [course] } })
        }))
        await runButton().trigger('click')
        const signal = get.mock.calls.at(-1)?.[1]?.signal
        const requestsBeforeFilterChange = get.mock.calls.length
        await wrapper.setProps({ semester: 1 })
        expect(signal?.aborted).toBe(true)
        finishPreviousRun()
        await flushPromises()
        expect(get).toHaveBeenCalledTimes(requestsBeforeFilterChange)
        expect(wrapper.find('table').exists()).toBe(false)
        expect(runButton().text()).toBe('Mahnungen auswerten')
    } finally {
        wrapper.unmount()
        get.mockRestore()
    }
})

it('shows which courses are finished while another course is still checking evidence', async () => {
    const api = '/api/admin/teaching'
    function course(id: number, title: string, schoolclass: string) {
        return {
            id, title, classes: [schoolclass], school_id: 1, schoolyear_id: 2, semester_count: 2,
            students: [{ course_student_id: id, user_id: id, last_name: title, first_name: 'Test', schoolclass, sem_2_grade: '5' }],
        }
    }

    const first = course(21, 'Informatik', '2A')
    const last = course(22, 'Mathematik', '3B')
    const slowEvaluation = `${api}/courses/22/evaluations?semester=2`
    const slowEvidence = `${api}/courses/22/students/22/warnings/mahnungen`
    const receipt = { date: '2027-03-01', name: 'edu.FLOW-Versandbestätigung-2027-03-01.pdf' }
    let finishEvaluation!: () => void
    let finishEvidence!: () => void
    const get = vi.spyOn(axios, 'get').mockImplementation(async (url) => {
        switch (url) {
            case `${api}/courses`: return { data: { data: [last, first] } }
            case `${api}/courses/21`: return { data: { data: first } }
            case `${api}/courses/22`: return { data: { data: last } }
            case `${api}/courses/21/evaluations?semester=2`:
                return { data: { data: { course_id: 21, schoolyear_id: 2, students: [] } } }
            case slowEvaluation:
                return new Promise(resolve => {
                    finishEvaluation = () => resolve({ data: { data: { course_id: 22, schoolyear_id: 2, students: [] } } })
                })
            case `${api}/course_student_entries?course_id=21&include_work_labels=1`:
            case `${api}/course_student_entries?course_id=22&include_work_labels=1`:
                return { data: { data: [] } }
            case `${api}/courses/21/students/21/warnings/mahnungen`: return { data: [] }
            case slowEvidence:
                return new Promise(resolve => {
                    finishEvidence = () => resolve({ data: [receipt] })
                })
            default: throw new Error(`Unexpected request ${url}`)
        }
    })
    const wrapper = mountReport()

    try {
        const progress = () => wrapper.get('ul[aria-label="Fortschritt je Kurs"]').findAll('li').map(item => item.text())
        await wrapper.get('button').trigger('click')
        await flushPromises()

        expect(wrapper.get('[role="status"]').text()).toBe('0 von 2 Kursen bearbeitet')
        expect(wrapper.find('[aria-label="Fortschritt der Mahnungsauswertung"]').exists()).toBe(true)
        expect(progress()).toEqual([
            expect.stringMatching(/Informatik.*2A.*Wartet auf Belegprüfung/),
            expect.stringMatching(/Mathematik.*3B.*Noten und Einträge werden geprüft/),
        ])
        expect(get.mock.calls.map(([url]) => url)).not.toContain(slowEvidence)

        finishEvaluation()
        await flushPromises()

        expect(wrapper.get('[role="status"]').text()).toBe('1 von 2 Kursen bearbeitet')
        expect(progress()).toEqual([
            expect.stringMatching(/Informatik.*2A.*Bearbeitet/),
            expect.stringMatching(/Mathematik.*3B.*Belege werden geprüft/),
        ])
        expect(wrapper.find('table').exists()).toBe(false)

        finishEvidence()
        await flushPromises()

        expect(wrapper.find('[role="status"]').exists()).toBe(false)
        expect(wrapper.findAll('h2').map(title => title.text())).toEqual(['Informatik', 'Mathematik'])
        expect(wrapper.text()).toContain('Versandbeleg zur Mahnung vom 01.03.2027')
        const urls = get.mock.calls.map(([url]) => url)
        expect(new Set(urls).size).toBe(urls.length)
    } finally {
        wrapper.unmount()
        get.mockRestore()
    }
})

it('keeps individual points and earned percentages separate from a grade or an incomplete aggregate', () => {
    const part = (method: string, sum: number, maximum: number, other = {}) =>
        ({ name: method, status: 'complete', trace: { method, sum, maximum }, ...other })
    const progress = pointsProgress({ parts: [
        part('sum_percent', 0, 20), part('sum_percent', 10, 20), part('overall_points', 3, 10),
        part('sum_percent', 2, 0), part('sum_percent', 3, 10, { status: 'incomplete' }), part('standard_grade_mean', 2, 5),
    ] })
    expect(progress.map(row => row.percent)).toEqual([0, 50, 30, null, null])
    const student = { user_id: 3 }
    const course = { id: 8, semester_count: 2, teacher_teaching_schema: { works: [{ short_name: 'SA', name: 'Schularbeit' }] } }
    const entry = { id: 10, user_id: 3, teaching_course_id: 8, type: 'SA', date: '2026-11-15', grade: '4' }
    const year = { from: '2026-09-01', until: '2027-08-31', sem_2_start: '2027-02-01' }
    expect(individualResults(student, course, [entry, { ...entry, date: '2027-04-04' }, { ...entry, user_id: 4 }], 1, year))
        .toEqual([{ id: 10, date: '2026-11-15', name: 'Schularbeit', result: '4' }])
})

it('keeps the exact result separate from the grade supplied by a structured assessment', () => {
    const trace = { rounding: 'half_up' }
    expect(semesterGradeDetails({ result: 5, result_exact: '47/10', trace }, 5)).toEqual({
        calculated: '4,7', sameGrade: false,
    })
    expect(semesterGradeDetails({ result: 5, result_exact: '5', trace }, 5)).toMatchObject({
        calculated: '5', sameGrade: true,
    })
    expect(semesterGradeDetails({ result: 5, trace }, 5)).toEqual({
        calculated: null, sameGrade: false,
    })
})
