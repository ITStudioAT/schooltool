import { standardPercentageGrades } from '@/helpers/gradeCalculation'
import { teachingDateKey, teachingPerformanceDateScope } from '@/helpers/teachingSemester'

const enteredGrades = new Map(standardPercentageGrades.flatMap(({ grade, label }) => [[String(grade), grade], [label.toLowerCase(), grade]]))

function projectedSemesterGrade(evaluation) {
    if (evaluation?.status !== 'complete' || !Number.isFinite(evaluation.result)) return null
    // Structured assessments already supply the grade; the course overview rounds ordinary results.
    return Math.round(evaluation.result)
}

export function warningReportStudents(course, report, semester, warnings) {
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
        const warningCandidate = (manual ? enteredGrades.get(manual) : projected) === 5
        const studentWarnings = warnings?.get(String(student.user_id ?? student.resolved_user_id))
            ?.filter(warning => warning.folder === 'mahnungen') ?? []
        if (warningCandidate || projected === 5 || studentWarnings.length) {
            students.push({ ...student, entered: student[gradeField], evaluation, projected, warningCandidate, studentWarnings })
        } else if (manual ? !enteredGrades.has(manual) : projected == null) {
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
