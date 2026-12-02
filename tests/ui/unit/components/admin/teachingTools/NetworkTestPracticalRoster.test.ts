import { mount } from '@vue/test-utils'
import { expect, it } from 'vitest'
import NetworkTestPracticalRoster from '@/pages/admin/teachingTools/NetworkTestPracticalRoster.vue'

it('distinguishes a stored non-submission result from a missing evaluation', () => {
    const roster = mount(NetworkTestPracticalRoster, {
        props: {
            showList: true,
            testId: 42,
            maximumPoints: 30,
            questionPoints: { device: 3, additional: 2 },
            statuses: { missing: { label: 'Keine Abgabe' } },
            items: [
                { id: 1, student_name: 'Fiktiv A', status: 'missing', attempt_id: null,
                    assessment: { total_minor: 0, practice_minor: null, question_minor: null, non_submission: true } },
                { id: 2, student_name: 'Fiktiv B', status: 'missing', attempt_id: null },
            ],
        },
    })
    try {
        const [assessed, open] = roster.findAll('li')
        expect(assessed.text()).toContain('Kriterium')
        expect(assessed.text()).toContain('Nicht abgegeben')
        expect(assessed.text()).toContain('Erreicht')
        expect(assessed.findAll('.text-body-2').map(value => value.text())).toContain('0')
        expect(open.text()).toContain('Punkte offen')
        expect(open.findAll('.text-body-2').map(value => value.text())).not.toContain('0')
    } finally { roster.unmount() }
})
