<template>
    <v-col cols="12">
        <section ref="reportSection" aria-label="Mahnungen" :aria-busy="loading" class="d-flex flex-column ga-3">
            <header class="d-flex flex-wrap align-center justify-space-between ga-2">
                <p class="text-body-2">{{ schoolyear?.name }} · {{ semester }}. Semester · Mahnungen im ganzen Schuljahr</p>
                <v-btn variant="text" prepend-icon="mdi-refresh" :disabled="loading || orderBusy" @click="revision++">Aktualisieren</v-btn>
            </header>

            <WarningOrder v-if="schoolyear && schoolId" :key="orderScope" :cases="selectedCases" :school-id="schoolId"
                :schoolyear="schoolyear" :semester="semester" @saved="markSaved" @busy="orderBusy = $event" />
            <v-progress-linear v-if="loading" indeterminate color="primary" aria-label="Mahnungsübersicht wird geladen" />
            <v-alert v-if="error" type="error" variant="tonal">Die Kurse konnten nicht geladen werden.</v-alert>
            <p v-else-if="!loading && !courses.length" class="text-body-2">Keine zugänglichen Kurse in diesem Schuljahr.</p>

            <p v-if="!loading && courses.length && !visibleCourses.length">Keine negativen Beurteilungen im gewählten Zeitraum.</p>
            <v-card v-for="course in visibleCourses" :key="course.id" variant="outlined" rounded="xl" class="bg-surface">
                <v-card-item>
                    <h2 class="text-subtitle-1 font-weight-bold">{{ course.title }}</h2>
                    <p v-if="course.classes?.length" class="text-body-2">{{ course.classes.join(', ') }}</p>
                </v-card-item>
                <v-card-text v-if="!course.result">Beurteilungen werden geladen …</v-card-text>
                <v-card-text v-else-if="course.result.error" class="text-error">Beurteilungen konnten nicht geladen werden.</v-card-text>
                <template v-else>
                    <p v-if="course.result.evaluationError" role="alert" class="px-4 pb-2 text-error">Semesterauswertung nicht verfügbar.</p>
                    <div v-if="course.result.students.length" class="warning-scroll" @scroll.passive="alignTables" role="region" tabindex="0" :aria-label="`Mahnungen in ${course.title}`">
                    <table class="warnings" :aria-label="`Negative Beurteilungen in ${course.title}`">
                        <colgroup><col class="select-col" /><col class="name-col" /><col class="work-col" /><col class="grade-col" /><col class="proof-col" span="3" /></colgroup>
                        <thead>
                            <tr>
                                <th scope="col"><span class="sr-only">Auswahl</span></th>
                                <th scope="col">Schüler:in</th>
                                <th scope="col">Leistungen</th><th scope="col">Notenstand</th>
                                <th scope="col">Mahnung</th>
                                <th scope="col">Sokrates</th>
                                <th scope="col">edu.FLOW</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="student in course.result.students" :key="student.course_student_id">
                                <td><input type="checkbox" v-model="selected" :value="caseKey(course, student)"
                                    :aria-label="`Mahnung auswählen: ${student.first_name} ${student.last_name}, ${course.title}`"
                                    :disabled="loading || orderBusy || !student.warningStatus?.eligible" /></td>
                                <th scope="row" class="font-weight-medium">
                                    {{ student.last_name }} {{ student.first_name }}
                                    <span v-if="student.schoolclass" class="text-medium-emphasis ml-1">{{ student.schoolclass }}</span>
                                </th>
                                <td>
                                    <div v-for="part in student.progress" :key="part.name" class="mb-1">
                                        <strong>{{ part.name }}</strong> · {{ part.percent == null ? 'Prozentwert offen' : formatNumber(part.percent) + ' %' }}
                                        <small v-if="part.missing != null" class="d-block">{{ part.missing ? formatGap(part.missing) + ' Prozentpunkte bis positiv' : 'Positiver Bereich erreicht' }} (ab {{ formatNumber(part.minimum) }} %)</small>
                                    </div>
                                    <details v-if="student.details?.length"><summary>{{ student.details.length }} {{ student.details.length === 1 ? 'Einzelleistung' : 'Einzelleistungen' }}</summary>
                                        <ul class="results-list"><li v-for="entry in student.details" :key="entry.id"><strong>{{ entry.name }}</strong> · {{ entry.result }} <small>{{ dateLabel(entry.date) }}</small></li></ul>
                                    </details>
                                    <span v-else>{{ course.result.warnings === null ? 'Einträge nicht prüfbar' : 'Keine Einzelleistungen verfügbar' }}</span>
                                </td>
                                <td><dl class="grade-list">
                                    <dt>Berechnet</dt><dd>{{ student.calculated ?? 'Nicht berechenbar' }}<small v-if="student.average" class="d-block">Rechenwert {{ student.average }}</small></dd>
                                    <template v-if="!student.progress.some(part => part.missing != null)">
                                        <dt>Abstand zu positiv</dt><dd>{{ student.gradeGap }}</dd>
                                    </template>
                                    <dt>Voraussichtlich</dt><dd>Keine eigenständige Prognose</dd>
                                    <dt>Eingetragen</dt><dd>{{ student.entered || 'Offen' }}</dd>
                                </dl></td>
                                <td>{{ student.warningStatus?.recorded ? 'Eintragsdatum ' + dateLabel(student.warningStatus.recorded) : student.warningStatus?.entryLabel ?? 'Wird geprüft' }}</td>
                                <td>{{ student.warningStatus?.registered ? 'Original zur Mahnung vom ' + dateLabel(student.warningStatus.registered) : student.warningStatus?.evidenceLabel ?? 'Wird geprüft' }}</td>
                                <td><strong v-if="student.warningStatus?.sent" class="text-success">Versandbeleg zur Mahnung vom {{ dateLabel(student.warningStatus.sent) }}</strong>
                                    <span v-else>{{ student.warningStatus?.evidenceLabel ?? 'Wird geprüft' }}</span></td>
                            </tr>
                        </tbody>
                    </table></div>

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
import { computed, ref, watch } from 'vue'
import { show as courseEvaluation } from '@/actions/App/Http/Controllers/Admin/Teaching/CourseEvaluationController'
import { index as courseEntries } from '@/actions/App/Http/Controllers/Admin/Teaching/CourseStudentEntryController'
import { directWarnings } from '@/actions/App/Http/Controllers/Admin/Teaching/CourseStudentFileController'
import { index as courseIndex, show as courseDetails } from '@/actions/App/Http/Controllers/Admin/Teaching/TeachingCourseController'
import { teachingCourseMatchesSchoolyear } from '@/helpers/teachingSemester'
import { earlyWarningsByStudent } from '../overview/components/earlyWarningStorage'
import { warningReportStatus, warningReportStudents } from './warningReport'

import WarningOrder from './WarningOrder.vue'
import { formatGap, formatNumber, individualResults, pointsProgress } from './warningPerformance'

const props = defineProps({
    schoolId: { type: [Number, String], default: null },
    schoolyear: { type: Object, default: null },
    semester: { type: Number, required: true },
})

const reportSection = ref(null)
function alignTables({ currentTarget }) {
    for (const table of reportSection.value?.querySelectorAll('.warning-scroll') ?? []) {
        if (table.scrollLeft !== currentTarget.scrollLeft) table.scrollLeft = currentTarget.scrollLeft
    }
}

const courses = ref([])
const selected = ref([])
const orderBusy = ref(false)
const orderScope = computed(() => [props.schoolId, props.schoolyear?.id, props.semester, revision.value].join('-'))
const visibleCourses = computed(() => courses.value.filter(({ result }) => !result || result.error || result.evaluationError || result.students.length))
const caseKey = (course, student) => course.id + '/' + student.course_student_id
const selectedCases = computed(() => courses.value.flatMap(course => (course.result?.students ?? [])
    .filter(student => student.warningStatus?.eligible && selected.value.includes(caseKey(course, student)))
    .map(student => ({ course_id: course.id, membership_id: student.course_student_id, user_id: student.user_id ?? student.resolved_user_id }))))
function markSaved(cases) {
    selected.value = []
    for (const item of cases) {
        const student = courses.value.find(course => course.id === item.course.id)?.result?.students.find(s => s.course_student_id === item.membershipId)
        if (student) Object.assign(student.warningStatus, { eligible: false, recorded: item.date })
    }
}
const loading = ref(true)
const error = ref(false)
const revision = ref(0)
const courseSort = new Intl.Collator('de-AT', { numeric: true, sensitivity: 'base' })

watch([() => props.schoolId, () => props.schoolyear?.id, () => props.semester, revision], async (_, __, onCleanup) => {
    const controller = new AbortController()
    const { signal } = controller
    onCleanup(() => controller.abort())
    const { schoolId, schoolyear, semester } = props
    selected.value = []
    orderBusy.value = false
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
        result.evaluationError = !report
        result.supportsWarning = course.teaching_entry_area?.entry_definitions?.some(item => item.short_name === 'FW' && item.sokrates_early_warning === 'Frühwarnung: Mahnung')
        for (const student of result.students) {
            const evaluation = student.evaluation
            student.calculated = evaluation?.status === 'complete' && Number.isFinite(evaluation.result) ? Math.round(evaluation.result) : null
            student.gradeGap = 'Nicht berechenbar'
            const exact = evaluation?.result_exact ?? (evaluation?.trace?.rounding === 'half_up' ? null : evaluation?.result)
            if (student.calculated != null && exact != null) {
                const [numerator, denominator = 1] = String(exact).split('/').map(Number)
                const value = numerator / denominator
                if (Number.isFinite(value)) {
                    student.average = formatNumber(value)
                    student.gradeGap = student.calculated < 5 ? 'Positiver Bereich erreicht'
                        : value >= 4.5 ? 'Rechenwert muss unter 4,5 liegen' : 'Nicht berechenbar'
                }
            }
            student.progress = pointsProgress(evaluation)
        }
        result.students.sort((left, right) => courseSort.compare(`${left.last_name} ${left.first_name}`, `${right.last_name} ${right.first_name}`))
        if (!result.students.length || signal.aborted) return result

        try {
            const { data } = await axios.get(courseEntries.url({ query: { course_id: course.id, include_work_labels: 1 } }), { signal })
            result.anyWarnings = new Set(data.data.filter(entry => String(entry.teaching_course_id) === String(course.id) && entry.type === 'FW' && entry.source !== 'course_work').map(entry => String(entry.user_id)))
            for (const student of result.students) student.details = individualResults(student, course, data.data, semester, schoolyear)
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
    let folderOccupied = false
    let files = []
    if (userId) {
        const url = directWarnings.url({ course: course.id, courseStudent: student.course_student_id, folder: 'mahnungen' })
        try {
            const response = await axios.get(url, { signal })
            folderOccupied = response.headers?.['x-warning-folder-occupied'] === '1'
            files = Array.isArray(response.data) ? response.data : null
        } catch {
            files = null
        }
    }

    const status = warningReportStatus(warnings, files, schoolyear)
    const hasEntry = course.result.anyWarnings?.has(String(userId))
    const entriesKnown = course.result.warnings != null && userId
    const hasUnassignedFile = folderOccupied && !files?.length
    return {
        ...status,
        eligible: Boolean(entriesKnown && course.result.supportsWarning && !hasEntry && files?.length === 0 && !folderOccupied
            && student.first_name && student.last_name && student.schoolclass),
        entryLabel: !entriesKnown ? 'Einträge nicht prüfbar' : hasEntry ? 'Eintragsdatum prüfen' : 'Kein Eintrag',
        evidenceLabel: !userId || files === null || hasUnassignedFile ? 'Nicht prüfbar' : 'Ohne Beleg',
    }
}
</script>

<style scoped>
.warning-scroll { overflow-x: auto; }
.warnings { table-layout: fixed; border-collapse: collapse; width: 100%; min-width: 58rem; font-size: .875rem; }
.warnings .select-col { width: 3rem; }
.warnings .name-col { width: 15%; }
.warnings .work-col { width: 26%; }
.warnings .grade-col { width: 17%; }
.warnings th, .warnings td { text-align: left; vertical-align: top; overflow-wrap: anywhere; padding: .55rem .65rem; border-top: 1px solid rgba(var(--v-theme-on-surface), .14); }
.warnings input { width: 1.1rem; height: 1.1rem; }
.grade-list dt { font-size: .75rem; color: rgba(var(--v-theme-on-surface), .72); }
.grade-list dd { margin: 0 0 .25rem; }
.results-list { padding-inline-start: 1rem; }
.results-list li { margin-block: .35rem; }
.warnings summary { cursor: pointer; }
.sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
@media (min-width: 80rem) { .warnings .name-col { width: 18%; } }
</style>
