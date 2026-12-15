import { standardPercentageGrades } from '@/helpers/gradeCalculation'
import { teachingDateKey, teachingPerformanceDateScope } from '@/helpers/teachingSemester'

const number = new Intl.NumberFormat('de-AT', { maximumFractionDigits: 2 })
export const formatNumber = value => number.format(value)

export const formatGap = value => value > 0 && value < 0.01 ? 'Unter 0,01' : formatNumber(value)

const gradeNumber = new Intl.NumberFormat('de-AT', { maximumFractionDigits: 4 })

export function semesterGradeDetails(evaluation, projected) {
    if (projected == null) return { calculated: null, sameGrade: false, gap: null }
    const exact = evaluation.result_exact ?? (evaluation.trace?.rounding === 'half_up' ? null : evaluation.result)
    const [numerator, denominator = 1] = String(exact ?? '').split('/').map(Number)
    const value = exact == null ? NaN : numerator / denominator
    const gap = projected < 5 ? 'Positiver Bereich erreicht'
        : value >= 4.5 ? 'Rechenwert muss unter 4,5 liegen' : null
    if (!Number.isFinite(value)) return { calculated: null, sameGrade: false, gap }

    const formatted = gradeNumber.format(value)
    const displayedValue = Number(formatted.replace(',', '.'))
    const calculated = Math.round(displayedValue) > projected ? `Unter ${formatted}` : formatted
    return { calculated, sameGrade: value === projected, gap }
}

export function pointsProgress(semester) {
    return (semester?.parts || []).flatMap(part => {
        const { method, maximum, sum, points_adjustment: adjustment } = part.trace ?? {}
        if (!['overall_points', 'sum_percent'].includes(method)) return []
        const earned = adjustment ? adjustment.adjusted : sum
        if (part.status !== 'complete' || (adjustment && adjustment.status !== 'complete')
            || semester.issues?.some(issue => ['invalid_period', 'unassigned_date'].includes(issue.code))
            || !Number.isFinite(earned) || !Number.isFinite(maximum) || maximum <= 0) {
            return [{ name: part.name, percent: null }]
        }
        const percent = earned / maximum * 100
        const threshold = method === 'sum_percent'
            ? standardPercentageGrades.find(band => band.grade === 4).min
            : part.config?.overall_points_grade_thresholds?.[4]
        const minimum = threshold != null && Number.isFinite(Number(threshold))
            ? (method === 'sum_percent' ? Number(threshold) : Number(threshold) / maximum * 100) : null
        return [{ name: part.name, percent, minimum, missing: minimum === null ? null : Math.max(0, minimum - percent) }]
    })
}

export function individualResults(student, course, entries, semesterNumber, schoolyear) {
    const semester = student.evaluation
    const types = [...(semester?.parts ?? []).flatMap(part => part.types ?? []), ...(semester?.unassigned_types ?? [])]
    const rows = new Map(types.flatMap(type => (type.entries ?? []).map(row => [String(row.id), { type, row }])))
    const excluded = new Map((semester?.excluded_entries ?? []).map(row => [String(row.id), row]))
    const definitions = course.teaching_entry_area?.entry_definitions ?? []
    const details = []
    const userId = student.user_id ?? student.resolved_user_id
    if (!userId) return details
    for (const entry of entries) {
        if (String(entry.teaching_course_id) !== String(course.id) || String(entry.user_id) !== String(userId)) continue
        const key = String(entry.id)
        const { type, row } = rows.get(key) ?? {}
        const legacy = course.teacher_teaching_schema?.works?.find(item => item.short_name === entry.type)
        const config = type?.config ?? definitions.find(item => item.short_name === entry.type) ?? legacy
        if (!type && config?.category !== 'Benotung' && !legacy) continue
        const skipped = excluded.get(key)
        if (skipped?.issues?.some(issue => ['outside_period', 'duplicate_work', 'unassigned_date'].includes(issue.code))) continue
        const work = entry.teaching_course_work
        const date = teachingDateKey(row?.date ?? skipped?.date ?? work?.finish_until_date ?? entry.date)
        const period = Number(course.semester_count) === 1 ? 3 : semesterNumber
        if (!row && teachingPerformanceDateScope(date, period, schoolyear.sem_2_start ?? course.teaching_count_for_semester_2_date, schoolyear) !== 'included') continue
        const pending = skipped?.issues?.some(issue => issue.code === 'unprocessed_work')
        const raw = String(row?.raw_value ?? entry.grade ?? '').trim()
        let result = pending || !raw ? 'Bewertung offen' : raw
        if (!pending && raw && row?.status === 'included') {
            const max = config?.properties_mode === 'points' ? config.maximum_points
                : config?.maximum_plus_grading_mode === 'standard_percentage' ? work?.maximum_plus : null
            if (Number.isFinite(row.numeric_value) && Number(max) > 0) {
                result = `${formatNumber(row.numeric_value)} / ${formatNumber(max)} ${config.properties_mode === 'points' ? 'Punkte' : 'Plus'} · ${formatNumber(row.numeric_value / max * 100)} %`
            }
            if (row.grade != null) result += ` · Note ${row.grade}`
        }
        if (row?.status === 'ignored') result += ' · ohne Wertung'
        if (raw && row?.status === 'incomplete') result += ' · nicht auswertbar'
        details.push({ id: entry.id, date, name: work?.title || (entry.source !== 'course_work' && entry.description) || type?.name || config?.name || entry.type, result })
    }
    return details.sort((a, b) => b.date.localeCompare(a.date))
}
