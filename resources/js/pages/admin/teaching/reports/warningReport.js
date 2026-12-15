import { standardPercentageGrades } from '@/helpers/gradeCalculation'
import { teachingDateKey, teachingPerformanceDateScope } from '@/helpers/teachingSemester'

const enteredGrades = new Map(standardPercentageGrades.flatMap(({ grade, label }) => [[String(grade), grade], [label.toLowerCase(), grade]]))

function projectedSemesterGrade(evaluation) {
    if (evaluation?.status !== 'complete' || !Number.isFinite(evaluation.result)) return null
    // Structured assessments already supply the grade; the course overview rounds ordinary results.
    return Math.round(evaluation.result)
}

export function warningReportStudents(course, report, semester) {
    const singleSemester = Number(course.semester_count) === 1
    const gradeField = singleSemester ? 'sem_grade' : semester === 2 ? 'sem_2_grade' : 'sem_1_grade'
    const resultsByStudent = new Map((report?.students ?? []).map(student => [String(student.course_student_id), student.semesters?.find(value => Number(value.semester) === (singleSemester ? 1 : Number(semester)))]))
    const students = []
    let unrated = 0

    for (const student of course.students ?? []) {
        if (student.canceled_at) continue

        const manual = String(student[gradeField] ?? '').trim().toLowerCase().replace(/^([1-5])[.,]0+$/, '$1')
        const evaluation = resultsByStudent.get(String(student.course_student_id))
        const projected = projectedSemesterGrade(evaluation)
        const result = { ...student, entered: student[gradeField], evaluation, projected }
        if (manual) {
            if (enteredGrades.get(manual) === 5) students.push(result)
            else if (!enteredGrades.has(manual)) unrated++
        } else if (projected != null) {
            if (projected === 5) students.push(result)
        } else {
            unrated++
        }
    }

    return { students, unrated }
}

export function warningReportStatus(warnings, files, schoolyear) {
    const recorded = (warnings ?? []).map(warning => warning.date)
    const registered = (warnings ?? []).filter(warning => warning.entry.has_sokrates_pdf === true).map(warning => warning.date)
    const sent = []

    for (const file of files ?? []) {
        const date = teachingDateKey(file.date)
        if (teachingPerformanceDateScope(date, 3, null, schoolyear) !== 'included') continue

        if (file.name === `Sokrates-Original-${date}.pdf`) registered.push(date)
        if (file.name === `edu.FLOW-Versandbestätigung-${date}.pdf`) sent.push(date)
    }

    return {
        recorded: recorded.filter(Boolean).sort().at(-1),
        registered: registered.filter(Boolean).sort().at(-1),
        sent: sent.sort().at(-1),
    }
}
