import { describe, expect, it } from 'vitest'
import { compareCourseGrading } from '@/helpers/courseGradingComparison'

const areaId = 12
const definitions = [
    { id: 1, teaching_entry_area_id: areaId, category: 'Benotung', name: 'Test', maximum_points: 100,
        properties_mode: 'points' },
    { id: 2, teaching_entry_area_id: areaId, category: 'Benotung', name: 'Mitarbeit', properties_mode: 'plus_minus',
        sign_scale: [{ property: '++', evaluation: 1.5 }] },
    { id: 3, teaching_entry_area_id: areaId, category: 'Benotung', name: 'Mündliche Prüfung' },
    { id: 4, teaching_entry_area_id: areaId, category: 'Benotung', name: 'Projekt' },
]

type Evaluation = { result: number | null; status: string }
type EvaluationIssue = { code: string; message: string }

function type(id: number, ...values: string[]) {
    return {
        id,
        name: definitions.find((definition) => definition.id === id)?.name,
        entries: values.map((value) => ({ raw_value: value, status: value === 'NA' ? 'ignored' : 'included' })),
    }
}

function semester(number: number, types: ReturnType<typeof type>[], unassignedTypes: ReturnType<typeof type>[] = []) {
    const evaluation: Evaluation = { result: 3.4, status: 'complete' }
    return { semester: number, ...evaluation, issues: [] as EvaluationIssue[], excluded_entries: [],
        parts: [{ name: 'Altes Modell', types, result: 3.4 }], unassigned_types: unassignedTypes }
}

function report(semesters: ReturnType<typeof semester>[], studentId = 101) {
    const year: Evaluation = { status: 'complete', result: 3.4 }
    return { semester_count: semesters.length, students: [
        { course_student_id: studentId, year, semesters },
    ] }
}

const pointsDraft = { id: 'points', name: 'Schriftlich', mode: 'at_50', entry_definition_ids: [1] }
const examDraft = { id: 'exam', name: 'Umbenannte Prüfung', mode: 'direct_grade', entry_definition_ids: [50], weight: 999 }
const examDefinitions = [...definitions, {
    id: 50, teaching_entry_area_id: areaId, category: 'Benotung', name: 'Prüfung', properties_mode: 'grades',
}]

function examType(...grades: string[]) {
    return { ...type(50, ...grades), name: 'Prüfung' }
}

describe('course grading comparison', () => {
    it.each([
        { points: '0', expected: [4, 4, 4, 5, 5] },
        { points: '24.999', expected: [4, 4, 4, 5, 5] },
        { points: '25', expected: [3, 4, 4, 4, 5] },
        { points: '55', expected: [3, 3, 3, 4, 4] },
        { points: '70', expected: [2, 2, 3, 3, 4] },
        { points: '80', expected: [1, 2, 2, 3, 3] },
        { points: '90', expected: [1, 1, 2, 2, 2] },
    ])('uses the entire examination row at $points points without weighting the examination', ({ points, expected }) => {
        const area = { id: areaId, partial_note_drafts: [pointsDraft, examDraft] }

        const students = [1, 2, 3, 4, 5].map((examGrade) => {
            const period = semester(1, [type(1, points), examType(String(examGrade))])
            return compareCourseGrading(report([period]), area, examDefinitions)[0]
        })

        expect(students.map((student) => student.proposed.grade)).toEqual(expected)
        const [student] = students
        expect(student.previous.grade).toBe(3)
        expect(student.proposed.examDecision).toContain('Prüfungsnote 1')
        expect(student.proposed.periods[0].calculation).not.toContain('Gewicht 999')
        expect(student.proposed.periods[0].calculation).toContain('Grundnote')
        expect(student.proposed.periods[0].details.join(' ')).not.toContain('keiner neuen Teilnote zugeordnet')
    })

    it('does not count the examination in an existing group or when no examination grade is recorded', () => {
        const area = { id: areaId, partial_note_drafts: [
            pointsDraft, examDraft,
            { id: 'existing', name: 'Bestehende Gruppe', mode: 'draft_group', member_ids: ['points', 'exam'] },
        ] }

        const [withExam] = compareCourseGrading(report([semester(1, [type(1, '55'), examType('1')])]), area, examDefinitions)
        const [withoutExam] = compareCourseGrading(report([semester(1, [type(1, '55'), examType()])]), area, examDefinitions)

        expect(withExam.proposed.grade).toBe(3)
        expect(withExam.proposed.periods[0].details).toContain('Bestehende Gruppe: gewichteter Rechenwert 4')
        expect(withoutExam.proposed.grade).toBe(4)
        expect(withoutExam.proposed.examDecision).toBeUndefined()
        expect(withoutExam.proposed.periods[0].calculation).toContain('Gesamtnote')
        expect(JSON.stringify(withoutExam)).not.toContain('Prüfung')
    })

    it('does not apply the table to an ordinary grade just because the draft is named Prüfung', () => {
        const area = { id: areaId, partial_note_drafts: [
            pointsDraft, { ...examDraft, name: 'Prüfung', entry_definition_ids: [3] },
        ] }

        const [student] = compareCourseGrading(report([semester(1, [type(1, '55'), type(3, '1')])]), area, definitions)

        expect(student.proposed.grade).toBe(1)
        expect(student.proposed.examDecision).toBeUndefined()
    })

    it('does not pick an examination grade when multiple grades or no base grade are available', () => {
        const area = { id: areaId, partial_note_drafts: [pointsDraft, examDraft] }
        const scenarios = [[type(1, '40'), examType('1', '3')], [examType('1')]]

        const results = scenarios.map((types) => compareCourseGrading(report([semester(1, types)]), area, examDefinitions)[0])

        expect(results.map(({ proposed }) => proposed.grade)).toEqual([null, null])
        expect(results[0].proposed.issues[0]).toContain('genau eine gültige Prüfungsnote')
        expect(results[1].proposed.issues[0]).toContain('Grundnote')
    })

    it('does not guess which kind of failing grade a course without points has', () => {
        const area = { id: areaId, partial_note_drafts: [
            { id: 'base', name: 'Mündlich', mode: 'direct_grade', entry_definition_ids: [3] }, examDraft,
        ] }

        const students = ['1', '2'].map((examGrade) =>
            compareCourseGrading(report([semester(1, [type(3, '5'), examType(examGrade)])]), area, examDefinitions)[0],
        )

        expect(students[0].proposed.grade).toBeNull()
        expect(students[0].proposed.issues[0]).toContain('Unterscheidung der beiden Fünferstufen')
        expect(students[1].proposed.grade).toBe(4)
    })

    it('applies one examination after the two semesters have been combined', () => {
        const area = { id: areaId, semester_1_weight: 50, semester_2_weight: 50,
            partial_note_drafts: [pointsDraft, examDraft] }
        const current = report([semester(1, [type(1, '55')]), semester(2, [type(1, '55'), examType('1')])])

        const [student] = compareCourseGrading(current, area, examDefinitions)

        expect(student.proposed.periods.map(({ grade }) => grade)).toEqual([4, 4])
        expect(student.proposed.grade).toBe(3)
        expect(student.proposed.calculation).toContain('Jahresgrundnote')
    })

    it('does not show an empty, ignored or unassessed examination as an explanation', () => {
        const area = { id: areaId, partial_note_drafts: [pointsDraft, examDraft] }
        const period = {
            ...semester(1, [type(1, '55'), examType('', 'NA')]),
            excluded_entries: [{
                work_title: 'Sommertermin', type_name: 'Prüfung',
                issues: [{ code: 'unprocessed_work', message: 'Noch nicht bewertet' }],
            }, {
                work_title: 'Projektmappe', type_name: 'Auftrag',
                issues: [{ code: 'unprocessed_work', message: 'Noch nicht bewertet' }],
            }],
        }

        const [student] = compareCourseGrading(report([period]), area, examDefinitions)

        expect(student.proposed.grade).toBe(4)
        expect(student.previous.periods[0].issues).toEqual(['„Projektmappe“ ist noch nicht bewertet und zählt nicht zur Note.'])
        expect(JSON.stringify(student)).not.toContain('Prüfung')
    })

    it('shows the old applied 2:1 and new 70:30 weights even when both total grades round to 5', () => {
        const area = { id: areaId, partial_note_drafts: [
            { ...pointsDraft, name: 'Aufträge', weight: 70 },
            { id: 'exam', name: 'Prüfung', mode: 'direct_grade', entry_definition_ids: [3], weight: 30 },
        ] }
        const period = {
            ...semester(1, [type(1, '4.5', '0', '0'), type(3, '4')]),
            result: 5, result_exact: '14/3', trace: { contributors: [
                { name: 'Basisgruppe', value_exact: '5', weight_exact: '2' },
                { name: 'Prüfung', value_exact: '4', weight_exact: '1' },
            ] },
        }
        const withExam = report([period])
        Object.assign(withExam.students[0].year, { result: 5, result_exact: '14/3' })
        const fivePointDefinitions = definitions.map((definition) => definition.id === 1
            ? { ...definition, maximum_points: 5 } : definition)

        const [student] = compareCourseGrading(withExam, area, fivePointDefinitions)
        const [withoutExam] = compareCourseGrading(report([semester(1, [type(1, '4.5', '0', '0')])]), area, fivePointDefinitions)

        expect(student.previous.periods[0].calculation).toBe(
            'Gesamtnote: Basisgruppe 5 × rund 66,67 % (Gewicht 2) + Prüfung 4 × rund 33,33 % (Gewicht 1) = rund 4,67 → Note 5',
        )
        expect(student.proposed.periods[0].calculation).toBe(
            'Gesamtnote: Aufträge 5 × 70 % (Gewicht 70) + Prüfung 4 × 30 % (Gewicht 30) = 4,7 → Note 5',
        )
        expect(student.proposed.grade).toBe(withoutExam.proposed.grade)
        expect(student.proposed.calculationValue).toBe(4.7)
        expect(withoutExam.proposed.calculationValue).toBe(5)
        expect(student.proposed.percentage).toBe(30)
        expect(withoutExam.proposed.percentage).toBe(30)
    })

    it('identifies an unassessed work without suggesting that a recorded exam grade is missing', () => {
        const period = {
            ...semester(1, [type(3, '4')]),
            excluded_entries: [{
                work_title: 'Übungsauftrag', type_name: 'Mündliche Prüfung', date: '2027-01-19',
                issues: [{ code: 'unprocessed_work', message: 'Für diesen Eintrag liegt noch keine Bewertung vor.' }],
            }, {
                type_name: 'Auftrag', date: '2027-01-20',
                issues: [{ code: 'unprocessed_work', message: 'Für diesen Eintrag liegt noch keine Bewertung vor.' }],
            }],
        }

        const [student] = compareCourseGrading(report([period]), { id: areaId }, definitions)

        expect(student.previous.periods[0].details).toContain('Mündliche Prüfung: 4')
        expect(student.previous.periods[0].issues).toEqual([
            '„Übungsauftrag“ ist noch nicht bewertet und zählt nicht zur Note.',
            'Ein Eintrag der Leistungsart „Auftrag“ vom 20.01.2027 ist noch nicht bewertet und zählt nicht zur Note.',
        ])
    })

    it('keeps the existing report and recalculates both assigned and previously unassigned course performances', () => {
        const area = { id: areaId, partial_note_drafts: [
            pointsDraft,
            { id: 'adjustment', name: 'Bonus', mode: 'sign_adjust', entry_definition_ids: [2],
                target_partial_note_id: 'points', adjustment_method: 'earned_points_percent', adjustment_percent: 10 },
        ] }
        const current = report([semester(1, [type(1, '80'), type(2, '++', 'NA')], [type(4, '2')])])

        const [student] = compareCourseGrading(current, area, definitions)

        expect(student.courseStudentId).toBe(101)
        expect(student.previous.grade).toBe(3)
        expect(student.previous.periods[0].details).toContain('Test: 80')
        expect(student.proposed.grade).toBe(1)
        expect(student.proposed.periods[0].details).toContain(
            'Schriftlich: Vorher: 80 / 100 Punkte (80 %) → Nachher: 95 / 100 Punkte (95 %) · Änderung: +15 Punkte durch Bonus · Note 1',
        )
        expect(student.previous.percentage).toBe(80)
        expect(student.proposed.percentage).toBe(95)
        expect(student.proposed.periods[0].details).toContain('Projekt: 2 (keiner neuen Teilnote zugeordnet)')
        expect(current.students[0].year.result).toBe(3.4)
    })

    it.each([
        ['at_50', ['50'], 4],
        ['over_50', ['50'], 5],
        ['over_50', ['50.0001'], 4],
        ['at_50', ['100', '0'], 4],
    ])('applies %s to the exact ratio with values %j', (mode, values, expected) => {
        const area = { id: areaId, partial_note_drafts: [{ ...pointsDraft, mode }] }

        const [student] = compareCourseGrading(report([semester(1, [type(1, ...values)])]), area, definitions)

        expect(student.proposed.grade).toBe(expected)
    })

    it.each(['custom_points', 'custom_percent'])('uses saved %s thresholds rather than the preset scale', (mode) => {
        const area = { id: areaId, partial_note_drafts: [
            { ...pointsDraft, mode, thresholds: { 1: 75, 2: 60, 3: 40, 4: 20 } },
        ] }

        const [student] = compareCourseGrading(report([semester(1, [], [type(1, '75')])]), area, definitions)

        expect(student.proposed.grade).toBe(1)
    })

    it('weights groups, direct grades and semesters without rounding intermediary values', () => {
        const area = { id: areaId, semester_1_weight: 75, semester_2_weight: 25, partial_note_drafts: [
            pointsDraft,
            { id: 'balance', name: 'Mitarbeit', mode: 'sign_grade', entry_definition_ids: [2], weight: 3,
                thresholds: { 1: 3, 2: 1, 3: 0, 4: -1 } },
            { id: 'direct', name: 'Mündlich', mode: 'direct_grade', entry_definition_ids: [3] },
            { id: 'group', name: 'Fachleistung', mode: 'draft_group', member_ids: ['points', 'balance'], weight: 3 },
        ] }
        const current = report([
            semester(1, [type(1, '100'), type(2, '++'), type(3, '4')]),
            semester(2, [type(1, '80'), type(2, '0'), type(3, '5')]),
        ])

        const [student] = compareCourseGrading(current, area, definitions)

        expect(student.proposed.periods.map(({ grade }) => grade)).toEqual([2, 3])
        expect(student.proposed.periods[0].details).toContain('Fachleistung: gewichteter Rechenwert 1,75')
        expect(student.proposed.grade).toBe(3)
        expect(student.proposed.calculationValue).toBe(2.5625)
        expect(student.proposed.calculation).toContain('1. Semester 2,3125 × 75 % (Gewicht 75)')
        expect(student.previous.calculationValue).toBe(3.4)
    })

    it('keeps pupils without grades and flags an ambiguous direct grade without replacing it by a guess', () => {
        const area = { id: areaId, partial_note_drafts: [
            { id: 'direct', name: 'Mündlich', mode: 'direct_grade', entry_definition_ids: [3] },
        ] }
        const current = report([semester(1, [type(3, '2', '4')])])
        current.students.push({
            course_student_id: 102,
            year: { status: 'empty', result: null },
            semesters: [{ ...semester(1, []), status: 'empty', result: null }],
        })

        const students = compareCourseGrading(current, area, definitions)

        expect(students.map(({ courseStudentId, proposed }) => [courseStudentId, proposed.grade]))
            .toEqual([[101, null], [102, null]])
        expect(students[0].proposed.periods[0].issues[0]).toContain('genau eine Standardnote')
        expect(students[1].proposed.periods[0].issues).toEqual([])
    })

    it('does not present a grade for invalid periods or for an area without configured drafts', () => {
        const invalid = { ...semester(1, [type(1, '100')]), issues: [
            { code: 'invalid_period', message: 'Die Semestergrenze fehlt.' },
        ] }
        const [first] = compareCourseGrading(report([invalid]), { id: areaId, partial_note_drafts: [pointsDraft] }, definitions)
        const [second] = compareCourseGrading(report([semester(1, [type(1, '100')])]), { id: areaId }, definitions)

        expect(first.proposed.grade).toBeNull()
        expect(first.proposed.percentage).toBeNull()
        expect(first.previous.percentage).toBeNull()
        expect(first.proposed.periods[0].issues).toContain('Die Semestergrenze fehlt.')
        expect(second.proposed.grade).toBeNull()
        expect(second.proposed.periods[0].issues).toContain('Für diesen Eintragsbereich ist noch keine neue Berechnung eingerichtet.')
    })

    it('sums awarded and maximum points across semesters, rather than averaging rounded percentages or grades', () => {
        const area = { id: areaId, semester_1_weight: 50, semester_2_weight: 50, partial_note_drafts: [pointsDraft] }
        const current = report([
            semester(1, [type(1, '100')]),
            semester(2, [type(1, '0', '0')]),
        ])

        const [student] = compareCourseGrading(current, area, definitions)

        for (const model of [student.previous, student.proposed]) {
            expect(model.percentage).toBe(33.33)
            expect(model.periods.map(({ percentage }) => percentage)).toEqual([100, 0])
        }
    })

    it('uses the old report’s adjusted points, not the unadjusted score or the grade', () => {
        const current = report([semester(1, [type(1, '60')])])
        Object.assign(current.students[0].semesters[0].parts[0], { status: 'complete', trace: {
            method: 'sum_percent', sum: 60, maximum: 100,
            points_adjustment: { status: 'complete', source: 'Mitarbeit', original_exact: '60', adjusted_exact: '125/2' },
        } })

        const [student] = compareCourseGrading(current, { id: areaId, partial_note_drafts: [pointsDraft] }, definitions)

        expect(student.previous.percentage).toBe(62.5)
        expect(student.proposed.percentage).toBe(60)
        expect(student.previous.periods[0].details[0]).toBe(
            'Altes Modell: Vorher: 60 / 100 Punkte (60 %) → Nachher: 62,5 / 100 Punkte (62,5 %) · Änderung: +2,5 Punkte durch Mitarbeit · Rechenwert vorher 3,4',
        )
        expect(student.proposed.periods[0].details.join(' ')).not.toContain('Nachher')
    })

    it('adds the same ten percentage points as the old method to 10.6 out of 15', () => {
        const area = { id: areaId, partial_note_drafts: [
            pointsDraft,
            { id: 'adjustment', name: 'Bonus', mode: 'sign_adjust', entry_definition_ids: [2],
                target_partial_note_id: 'points', adjustment_method: 'earned_points_percent', adjustment_percent: 5 },
        ] }
        const current = report([semester(1, [type(1, '4.6', '5', '1'), type(2, '+', '+')])])
        Object.assign(current.students[0].semesters[0].parts[0], { status: 'complete', trace: {
            method: 'sum_percent', sum: 10.6, maximum: 15,
            points_adjustment: { status: 'complete', original: 10.6, adjusted: 12.1 },
        } })
        const fivePointDefinitions = definitions.map((definition) => definition.id === 1
            ? { ...definition, maximum_points: 5 } : definition)

        const [student] = compareCourseGrading(current, area, fivePointDefinitions)

        expect(student.previous.percentage).toBe(80.67)
        expect(student.proposed.percentage).toBe(80.67)
        expect(student.proposed.periods[0].details.find((detail) => detail.startsWith('Schriftlich: Vorher:'))).toContain(
            'Vorher: 10,6 / 15 Punkte (70,67 %) → Nachher: 12,1 / 15 Punkte (80,67 %) · Änderung: +1,5 Punkte',
        )
    })

    it.each([
        ['98', '+', '100', '+2'],
        ['3', '-', '0', '−3'],
        ['40', '-', '30', '−10'],
        ['0', '+', '10', '+10'],
    ])('reports the actual change when adjusting %s points with %s', (before, sign, after, delta) => {
        const area = { id: areaId, partial_note_drafts: [
            pointsDraft,
            { id: 'adjustment', name: 'Bonus', mode: 'sign_adjust', entry_definition_ids: [2],
                target_partial_note_id: 'points', adjustment_method: 'earned_points_percent', adjustment_percent: 10 },
        ] }

        const [student] = compareCourseGrading(report([semester(1, [type(1, before), type(2, sign)])]), area, definitions)

        expect(student.proposed.periods[0].details.find((detail) => detail.startsWith('Schriftlich: Vorher:'))).toContain(
            `Vorher: ${before} / 100 Punkte (${before} %) → Nachher: ${after} / 100 Punkte (${after} %) · Änderung: ${delta} Punkte`,
        )
    })

    it('shows the before and applied after value of a legacy direct grade adjustment', () => {
        const period = semester(1, [])
        Object.assign(period.parts[0], {
            name: 'Mitarbeit', result: 1, result_exact: '1', status: 'complete',
            trace: { base_exact: '3/2', adjusted_exact: '3/4' },
        })

        const [student] = compareCourseGrading(report([period]), { id: areaId }, definitions)

        expect(student.previous.periods[0].details).toContain('Mitarbeit: Notenwert vorher: 1,5 → nachher: 1')
    })

    it('counts old grouped points only once and uses the configured group name', () => {
        const period = semester(1, [type(1, '50')])
        Object.assign(period.parts[0], { id: 44, config: { grading_group_id: 'inner' } })
        Object.assign(period, { groups: [
            { id: 'inner', status: 'complete', result: 4, trace: { method: 'group_points_sum', sum: 50, maximum: 100 } },
            { id: 'outer', status: 'complete', result: 2, trace: { method: 'group_points_sum', sum: 170, maximum: 200 } },
        ] })
        const area = { id: areaId, partial_note_drafts: [pointsDraft], grading_part_groups: [
            { id: 'inner', name: 'Teilgruppe', parent_group_id: 'outer' },
            { id: 'outer', name: 'Schriftliche Leistungen' },
        ] }

        const [student] = compareCourseGrading(report([period]), area, definitions)

        expect(student.previous.percentage).toBe(85)
        expect(student.previous.periods[0].details[0]).toBe(
            'Schriftliche Leistungen: 170 / 200 Punkte · 85 % · Rechenwert 2',
        )
        expect(student.previous.periods[0].details.join(' ')).not.toContain('undefined')
    })

    it('shows no percentage for direct grades or signs without a maximum', () => {
        const area = { id: areaId, partial_note_drafts: [
            { id: 'direct', name: 'Mündlich', mode: 'direct_grade', entry_definition_ids: [3] },
        ] }

        const [student] = compareCourseGrading(report([semester(1, [type(2, '+'), type(3, '2')])]), area, definitions)

        expect(student.previous.percentage).toBeNull()
        expect(student.proposed.percentage).toBeNull()
        expect(student.proposed.grade).toBe(2)
    })
})
