<template>
    <v-col cols="12">
        <section aria-label="Mahnungen" :aria-busy="loading" class="d-flex flex-column ga-3">
            <header class="d-flex flex-wrap align-center justify-space-between ga-2">
                <p class="text-body-2">{{ schoolyear?.name }} · {{ semester }}. Semester · Mahnungen im ganzen Schuljahr</p>
                <v-btn variant="text" prepend-icon="mdi-refresh" :disabled="loading" @click="revision++">Aktualisieren</v-btn>
            </header>

            <v-progress-linear v-if="loading" indeterminate color="primary" aria-label="Mahnungsübersicht wird geladen" />
            <v-alert v-if="error" type="error" variant="tonal">Die Kurse konnten nicht geladen werden.</v-alert>
            <p v-else-if="!loading && !courses.length" class="text-body-2">Keine zugänglichen Kurse in diesem Schuljahr.</p>

            <v-card v-for="course in courses" :key="course.id" variant="outlined" rounded="xl" class="bg-surface">
                <v-card-item>
                    <h2 class="text-subtitle-1 font-weight-bold">{{ course.title }}</h2>
                    <p v-if="course.classes?.length" class="text-body-2">{{ course.classes.join(', ') }}</p>
                </v-card-item>
                <v-card-text v-if="!course.result">Beurteilungen werden geladen …</v-card-text>
                <v-card-text v-else-if="course.result.error" class="text-error">Beurteilungen konnten nicht geladen werden.</v-card-text>
                <template v-else>
                    <v-table v-if="course.result.students.length" density="compact" :aria-label="`Negative Beurteilungen in ${course.title}`">
                        <thead>
                            <tr>
                                <th scope="col">Schüler:in</th>
                                <th scope="col">Note</th>
                                <th scope="col">Mahnung</th>
                                <th scope="col">Sokrates</th>
                                <th scope="col">edu.FLOW</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="student in course.result.students" :key="student.course_student_id">
                                <th scope="row" class="font-weight-medium">
                                    {{ student.last_name }} {{ student.first_name }}
                                    <span v-if="student.schoolclass" class="text-medium-emphasis ml-1">{{ student.schoolclass }}</span>
                                </th>
                                <td><span class="text-error font-weight-bold" aria-label="5, Nicht genügend">5</span></td>
                                <td>{{ student.warningStatus?.recorded ? `Erfasst am ${dateLabel(student.warningStatus.recorded)}` : student.warningStatus?.entryLabel ?? 'Wird geprüft' }}</td>
                                <td>{{ student.warningStatus?.registered ? `Eingetragen am ${dateLabel(student.warningStatus.registered)}` : student.warningStatus?.evidenceLabel ?? 'Wird geprüft' }}</td>
                                <td>
                                    <strong v-if="student.warningStatus?.sent" class="text-success">Versand belegt am {{ dateLabel(student.warningStatus.sent) }}</strong>
                                    <span v-else>{{ student.warningStatus?.evidenceLabel ?? 'Wird geprüft' }}</span>
                                </td>
                            </tr>
                        </tbody>
                    </v-table>
                    <v-card-text v-else>Keine negative Beurteilung ermittelt.</v-card-text>
                    <v-card-text v-if="course.result.unrated" class="pt-1 text-medium-emphasis">
                        Ohne auswertbare Beurteilung: {{ course.result.unrated }}
                    </v-card-text>
                </template>
            </v-card>
        </section>
    </v-col>
</template>

<script setup>
import axios from 'axios'
import { ref, watch } from 'vue'
import { show as courseEvaluation } from '@/actions/App/Http/Controllers/Admin/Teaching/CourseEvaluationController'
import { index as courseEntries } from '@/actions/App/Http/Controllers/Admin/Teaching/CourseStudentEntryController'
import { directWarnings } from '@/actions/App/Http/Controllers/Admin/Teaching/CourseStudentFileController'
import { index as courseIndex, show as courseDetails } from '@/actions/App/Http/Controllers/Admin/Teaching/TeachingCourseController'
import { teachingCourseMatchesSchoolyear } from '@/helpers/teachingSemester'
import { earlyWarningsByStudent } from '../overview/components/earlyWarningStorage'
import { warningReportStatus, warningReportStudents } from './warningReport'

const props = defineProps({
    schoolId: { type: [Number, String], default: null },
    schoolyear: { type: Object, default: null },
    semester: { type: Number, required: true },
})

const courses = ref([])
const loading = ref(true)
const error = ref(false)
const revision = ref(0)
const courseSort = new Intl.Collator('de-AT', { numeric: true, sensitivity: 'base' })

watch([() => props.schoolId, () => props.schoolyear?.id, () => props.semester, revision], async (_, __, onCleanup) => {
    const controller = new AbortController()
    const { signal } = controller
    onCleanup(() => controller.abort())
    const { schoolId, schoolyear, semester } = props
    courses.value = []
    loading.value = true
    error.value = false
    if (!schoolId || !schoolyear?.id) return

    try {
        const { data } = await axios.get(courseIndex.url(), { signal })
        if (signal.aborted) return

        courses.value = data.data
            .filter(course => belongsToScope(course, schoolId, schoolyear))
            .sort((left, right) => courseSort.compare(left.title, right.title))
            .map(course => ({ ...course, result: null }))

        for (let index = 0; index < courses.value.length && !signal.aborted; index += 3) {
            await Promise.all(courses.value.slice(index, index + 3).map(async course => {
                course.result = await loadGrades(course, schoolId, schoolyear, semester, signal)
            }))
        }

        const warningsToCheck = courses.value.flatMap(course => (course.result?.students ?? []).map(student => ({ course, student })))
        for (let index = 0; index < warningsToCheck.length && !signal.aborted; index += 4) {
            await Promise.all(warningsToCheck.slice(index, index + 4).map(async ({ course, student }) => {
                student.warningStatus = await loadWarningStatus(course, student, schoolyear, signal)
            }))
        }
    } catch {
        if (!signal.aborted) error.value = true
    } finally {
        if (!signal.aborted) loading.value = false
    }
}, { immediate: true })

function belongsToScope(course, schoolId, schoolyear) {
    return String(course?.school_id) === String(schoolId) && teachingCourseMatchesSchoolyear(course, schoolyear)
}

function dateLabel(date) {
    return date.split('-').reverse().join('.')
}

async function loadGrades(summary, schoolId, schoolyear, semester, signal) {
    try {
        const { data: { data: course } } = await axios.get(courseDetails.url(summary.id), { signal })
        if (String(course.id) !== String(summary.id) || !belongsToScope(course, schoolId, schoolyear)) return { error: true }

        let report = null
        try {
            const url = courseEvaluation.url(course.id, { query: { semester } })
            const response = await axios.get(url, { signal })
            const evaluation = response.data.data
            if (String(evaluation.course_id) === String(course.id) && String(evaluation.schoolyear_id) === String(schoolyear.id)) {
                report = evaluation
            }
        } catch {
            // An entered grade is available independently of the calculation.
        }

        const result = warningReportStudents(course, report, semester)
        result.students.sort((left, right) => courseSort.compare(`${left.last_name} ${left.first_name}`, `${right.last_name} ${right.first_name}`))
        if (!result.students.length || signal.aborted) return result

        try {
            const { data } = await axios.get(courseEntries.url({ query: { course_id: course.id } }), { signal })
            result.warnings = earlyWarningsByStudent(data.data, course, 3, null, schoolyear)
        } catch {
            result.warnings = null
        }
        return result
    } catch {
        return { error: true }
    }
}

async function loadWarningStatus(course, student, schoolyear, signal) {
    const userId = student.user_id ?? student.resolved_user_id
    const warnings = course.result.warnings?.get(String(userId))?.filter(warning => warning.folder === 'mahnungen')
    let files = []
    if (userId) {
        const url = directWarnings.url({ course: course.id, courseStudent: student.course_student_id, folder: 'mahnungen' })
        try {
            const response = await axios.get(url, { signal })
            files = response.data
        } catch {
            files = null
        }
    }

    return {
        ...warningReportStatus(warnings, files, schoolyear),
        entryLabel: course.result.warnings === null ? 'Einträge nicht prüfbar' : 'Kein Eintrag',
        evidenceLabel: !userId || files === null ? 'Nicht prüfbar' : 'Ohne Beleg',
    }
}
</script>
