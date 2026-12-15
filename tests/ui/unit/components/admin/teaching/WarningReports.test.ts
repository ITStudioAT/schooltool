import axios from 'axios'
import { flushPromises, mount } from '@vue/test-utils'
import { expect, it, vi } from 'vitest'
import WarningReports from '@/pages/admin/teaching/reports/WarningReports.vue'

it('lists every visible course and distinguishes confirmed, unconfirmed, and unavailable warning evidence', async () => {
    const scope = { school_id: 1, schoolyear_id: 2 }
    const student = (id: number, lastName: string, grade: string | null, extra = {}) => ({
        course_student_id: id, user_id: id + 20, last_name: lastName, first_name: 'Test', schoolclass: '3B', sem_2_grade: grade, ...extra,
    })
    const course = {
        ...scope, id: 21, title: 'Mathematik', classes: ['3B'], semester_count: 2,
        students: [
            student(1, 'Versandt', '5'),
            student(2, 'Erfasst', null),
            student(3, 'Bestanden', 'Genügend'),
            student(4, 'Abgemeldet', '5', { canceled_at: '2027-03-01' }),
            student(5, 'Ohne Beurteilung', null),
            student(6, 'Ohne Beleg', 'Nicht genügend'),
        ],
    }
    const emptyCourse = { ...scope, id: 22, title: 'Informatik', classes: ['3B'], semester_count: 1, students: [] }
    const foreignCourse = { ...scope, schoolyear_id: 3, id: 23, title: 'Anderes Schuljahr' }
    const result = (courseStudentId: number, value: number, status = 'complete') => ({
        course_student_id: courseStudentId, semesters: [{ semester: 2, result: value, status }],
    })
    const warning = (userId: number, type: string, date: string) => ({
        user_id: userId, teaching_course_id: course.id, type, date, has_sokrates_pdf: true,
    })
    const api = '/api/admin/teaching'
    const get = vi.spyOn(axios, 'get').mockImplementation(async (url) => {
        switch (url) {
            case `${api}/courses`: return { data: { data: [course, emptyCourse, foreignCourse] } }
            case `${api}/courses/21`: return { data: { data: course } }
            case `${api}/courses/22`: return { data: { data: emptyCourse } }
            case `${api}/courses/21/evaluations?semester=2`:
                return { data: { data: { ...scope, course_id: 21, students: [result(2, 4.5), result(3, 5), result(5, 5, 'incomplete')] } } }
            case `${api}/courses/22/evaluations?semester=2`:
                return { data: { data: { ...scope, course_id: 22, students: [] } } }
            case `${api}/course_student_entries?course_id=21`:
                return { data: { data: [warning(21, 'FW', '2027-03-01'), warning(22, 'FW', '2026-12-01'), warning(26, 'LA', '2027-03-15')] } }
            case `${api}/courses/21/students/1/warnings/mahnungen`:
                return { data: [{ date: '2027-03-01', name: 'edu.FLOW-Versandbestätigung-2027-03-01.pdf' }] }
            case `${api}/courses/21/students/2/warnings/mahnungen`: throw new Error('Nicht verfügbar')
            case `${api}/courses/21/students/6/warnings/mahnungen`:
                return { data: [{ date: '2026-04-04', name: 'edu.FLOW-Versandbestätigung-2026-04-04.pdf' }] }
            default: throw new Error(`Unexpected request ${url}`)
        }
    })
    const wrapper = mount(WarningReports, {
        props: {
            schoolId: 1,
            schoolyear: { id: 2, name: '2026/27', from: '2026-09-01', until: '2027-08-31', sem_2_start: '2027-02-15' },
            semester: 2,
        },
        global: {
            stubs: {
                'v-card': { template: '<article><slot /></article>' }, 'v-card-item': { template: '<div><slot /></div>' },
                'v-card-text': { template: '<div><slot /></div>' }, 'v-col': { template: '<div><slot /></div>' },
                'v-table': { template: '<table><slot /></table>' }, 'v-btn': true, 'v-alert': true, 'v-progress-linear': true,
            },
        },
    })

    try {
        await flushPromises()
        const rows = wrapper.findAll('tbody tr')
        expect(rows).toHaveLength(3)
        const [recorded, noEvidence, sent] = rows.map(row => row.text())
        expect(recorded).toContain('Erfasst am 01.12.2026')
        expect(recorded).toContain('Eingetragen am 01.12.2026')
        expect(recorded).toContain('Nicht prüfbar')
        expect(noEvidence).toContain('Kein Eintrag')
        expect(noEvidence).toContain('Ohne Beleg')
        expect(sent).toContain('Versand belegt am 01.03.2027')
        expect(wrapper.text()).toContain('Ohne auswertbare Beurteilung: 1')
        expect(wrapper.findAll('h2').map(title => title.text())).toEqual(['Informatik', 'Mathematik'])
    } finally {
        wrapper.unmount()
        get.mockRestore()
    }
})
