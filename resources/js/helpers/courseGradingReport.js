import axios from 'axios'
import { show } from '@/actions/App/Http/Controllers/Admin/Teaching/CourseEvaluationController'

export async function loadCourseGradingReport(courseId, schoolyearId, signal, simulation = null) {
    const query = { semester: 3 }
    if (simulation) query.simulation = 1
    if (simulation?.withoutAssessment) query.without_assessment = simulation.withoutAssessment
    const url = show.url(courseId, { query })
    const { data } = await (signal ? axios.get(url, { signal }) : axios.get(url))
    const report = data.data
    return String(report?.course_id) === String(courseId) && String(report?.schoolyear_id) === String(schoolyearId)
        ? report
        : null
}
