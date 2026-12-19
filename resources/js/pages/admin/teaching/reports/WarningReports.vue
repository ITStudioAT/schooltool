<template>
    <v-col cols="12">
        <section ref="reportSection" aria-label="Mahnungen" class="d-flex flex-column ga-3">
            <header class="d-flex flex-wrap align-center justify-space-between ga-2">
                <p class="text-body-2">{{ schoolyear?.name }} · {{ semester }}. Semester · Mahnungen im ganzen Schuljahr</p>
                <v-btn color="primary" class="text-none" :prepend-icon="hasRun ? 'mdi-refresh' : 'mdi-play'"
                    :disabled="!schoolId || !schoolyear?.id || loading || orderBusy" @click="runReport">
                    {{ hasRun ? 'Mahnungen erneut auswerten' : 'Mahnungen auswerten' }}
                </v-btn>
            </header>

            <WarningOrder v-if="!loading && courses.length" :cases="selectedCases" :school-id="schoolId"
                :schoolyear="schoolyear" :semester="semester" @saved="markSaved" @busy="orderBusy = $event" />
            <div v-if="loading" class="d-flex flex-column ga-2">
                <p role="status" class="text-body-2 font-weight-medium">
                    {{ runningCourses.length ? `${completedCourseCount} von ${runningCourses.length} Kursen bearbeitet` : 'Kurse werden ermittelt …' }}
                </p>
                <v-progress-linear :indeterminate="!runningCourses.length" :model-value="progressPercent" color="primary"
                    aria-label="Fortschritt der Mahnungsauswertung" />
                <ul v-if="runningCourses.length" aria-label="Fortschritt je Kurs" class="warning-progress-list">
                    <li v-for="course in runningCourses" :key="course.id" class="text-body-2 rounded border pa-2">
                        <strong>{{ course.title }}</strong>
                        <span v-if="course.classes?.length" class="text-medium-emphasis ml-1">· {{ course.classes.join(', ') }}</span>
                        <div>{{ courseProgressLabels[course.phase] }}</div>
                    </li>
                </ul>
            </div>
            <v-alert v-if="error" type="error" variant="tonal">Die Kurse konnten nicht geladen werden.</v-alert>
            <p v-else-if="hasRun && !loading && !courses.length" class="text-body-2">Keine zugänglichen Kurse in diesem Schuljahr.</p>

            <p v-if="courses.length && !visibleCourses.length">Keine negativen Beurteilungen oder erfassten Mahnungen im gewählten Zeitraum.</p>
            <v-card v-for="course in visibleCourses" :key="course.id" variant="outlined" rounded="xl" class="bg-surface">
                <v-card-item>
                    <h2 class="text-subtitle-1 font-weight-bold">{{ course.title }}</h2>
                    <p v-if="course.classes?.length" class="text-body-2">{{ course.classes.join(', ') }}</p>
                </v-card-item>
                <v-card-text v-if="course.result.error" class="text-error">Beurteilungen konnten nicht geladen werden.</v-card-text>
                <template v-else>
                    <p v-if="course.result.evaluationError" role="alert" class="px-4 pb-2 text-error">Semesterauswertung nicht verfügbar.</p>
                    <p v-if="course.result.warnings === null" role="alert" class="px-4 pb-2 text-error">Erfasste Mahnungen konnten nicht geprüft werden.</p>
                    <div v-if="course.result.students.length" class="warning-scroll" @scroll.passive="alignTables" role="region" tabindex="0" :aria-label="`Mahnungen in ${course.title}`">
                    <table class="warnings" :aria-label="`Mahnungsfälle in ${course.title}`">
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
                                    <div v-if="student.warningStatus?.hasRecordedWarning" class="mt-1">
                                        <v-chip size="small" color="error" variant="tonal">
                                            <span class="warning-badge-label font-weight-bold">GEMAHNT</span>
                                        </v-chip>
                                    </div>
                                </th>
                                <td>
                                    <div v-for="part in (worksVisible ? student.progress : [])" :key="part.name" class="mb-1">
                                        <strong>{{ part.name }}</strong> · {{ part.percent == null ? 'Prozentwert offen' : formatNumber(part.percent) + ' %' }}
                                    </div>
                                    <details v-if="student.details?.length"><summary>{{ student.details.length }} {{ student.details.length === 1 ? 'Einzelleistung' : 'Einzelleistungen' }}</summary>
                                        <ul class="results-list"><li v-for="entry in student.details" :key="entry.id"><strong>{{ entry.name }}</strong> · {{ entry.result }} <small>{{ dateLabel(entry.date) }}</small></li></ul>
                                    </details>
                                    <span v-else>{{ course.result.warnings === null ? 'Einträge nicht prüfbar' : 'Keine Einzelleistungen verfügbar' }}</span>
                                </td>
                                <td><dl class="grade-list">
                                    <template v-if="worksVisible && student.grade.sameGrade">
                                        <dt>Berechnet und voraussichtlich</dt><dd>{{ student.projected }} <small>nach aktuellem Stand</small></dd>
                                    </template>
                                    <template v-else-if="worksVisible">
                                        <dt>Berechnet</dt><dd>{{ student.grade.calculated ?? 'Nicht berechenbar' }}</dd>
                                        <dt>Voraussichtlich</dt><dd>{{ student.projected ?? 'Offen' }} <small v-if="student.projected != null">nach aktuellem Stand</small></dd>
                                    </template>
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
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { show as courseEvaluation } from '@/actions/App/Http/Controllers/Admin/Teaching/CourseEvaluationController'
import { index as courseEntries } from '@/actions/App/Http/Controllers/Admin/Teaching/CourseStudentEntryController'
import { directWarnings } from '@/actions/App/Http/Controllers/Admin/Teaching/CourseStudentFileController'
import { index as courseIndex, show as courseDetails } from '@/actions/App/Http/Controllers/Admin/Teaching/TeachingCourseController'
import { teachingCourseMatchesSchoolyear } from '@/helpers/teachingSemester'
import { visibleTeachingEntries } from '@/helpers/workOverview'
import { earlyWarningsByStudent } from '../overview/components/earlyWarningStorage'
import { warningReportStatus, warningReportStudents } from './warningReport'

import WarningOrder from './WarningOrder.vue'
import { formatNumber, individualResults, pointsProgress, semesterGradeDetails } from './warningPerformance'

const props = defineProps({
    schoolId: { type: [Number, String], default: null },
    schoolyear: { type: Object, default: null },
    semester: { type: Number, required: true },
    worksVisible: { type: Boolean, default: true },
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
const visibleCourses = computed(() => courses.value.filter(({ result }) =>
    result.error || result.evaluationError || result.warnings === null || result.students.length))
const caseKey = (course, student) => course.id + '/' + student.course_student_id
const selectedCases = computed(() => courses.value.flatMap(course => (course.result?.students ?? [])
    .filter(student => student.warningStatus?.eligible && selected.value.includes(caseKey(course, student)))
    .map(student => ({ course_id: course.id, membership_id: student.course_student_id, user_id: student.user_id ?? student.resolved_user_id }))))
function markSaved(cases) {
    selected.value = []
    for (const item of cases) {
        const student = courses.value.find(course => course.id === item.course.id)?.result?.students.find(s => s.course_student_id === item.membershipId)
        if (student) Object.assign(student.warningStatus, { eligible: false, hasRecordedWarning: true, recorded: item.date })
    }
}
const loading = ref(false)
const error = ref(false)
const hasRun = ref(false)
const runningCourses = ref([])
const courseProgressLabels = {
    queued: 'Wartet auf Prüfung',
    grades: 'Noten und Einträge werden geprüft',
    awaitingEvidence: 'Wartet auf Belegprüfung',
    evidence: 'Belege werden geprüft',
    complete: 'Bearbeitet',
}
const completedCourseCount = computed(() => runningCourses.value.filter(course => course.phase === 'complete').length)
const progressPercent = computed(() =>
    runningCourses.value.length ? 100 * completedCourseCount.value / runningCourses.value.length : 0)
let reportController = null
const courseSort = new Intl.Collator('de-AT', { numeric: true, sensitivity: 'base' })

function resetReport() {
    reportController?.abort()
    reportController = null
    selected.value = []
    orderBusy.value = false
    courses.value = []
    runningCourses.value = []
    loading.value = false
    error.value = false
    hasRun.value = false
}

watch([
    () => props.schoolId, () => props.schoolyear?.id, () => props.schoolyear?.from,
    () => props.schoolyear?.until, () => props.schoolyear?.sem_2_start, () => props.semester,
], resetReport, { flush: 'sync' })
onBeforeUnmount(() => reportController?.abort())

async function runReport() {
    const { schoolId, schoolyear, semester } = props
    if (!schoolId || !schoolyear?.id || loading.value || orderBusy.value) return

    resetReport()
    reportController = new AbortController()
    const { signal } = reportController
    hasRun.value = true
    loading.value = true

    try {
        const { data } = await axios.get(courseIndex.url(), { signal })
        if (signal.aborted) return

        runningCourses.value = data.data
            .filter(course => belongsToScope(course, schoolId, schoolyear))
            .sort((left, right) => courseSort.compare(left.title, right.title))
            .map(course => ({ ...course, result: null, phase: 'queued', pendingEvidence: 0 }))
        const reportCourses = runningCourses.value

        for (let index = 0; index < reportCourses.length && !signal.aborted; index += 3) {
            await Promise.all(reportCourses.slice(index, index + 3).map(async course => {
                course.phase = 'grades'
                const result = await loadGrades(course, schoolId, schoolyear, semester, signal)
                if (signal.aborted) return

                course.result = result
                course.pendingEvidence = result.students?.length ?? 0
                course.phase = course.pendingEvidence ? 'awaitingEvidence' : 'complete'
            }))
        }
        if (signal.aborted) return

        const warningsToCheck = reportCourses.flatMap(course => (course.result.students ?? []).map(student => ({ course, student })))
        for (let index = 0; index < warningsToCheck.length && !signal.aborted; index += 4) {
            await Promise.all(warningsToCheck.slice(index, index + 4).map(async ({ course, student }) => {
                course.phase = 'evidence'
                const status = await loadWarningStatus(course, student, schoolyear, signal)
                if (signal.aborted) return

                student.warningStatus = status
                course.pendingEvidence--
                if (course.pendingEvidence === 0) course.phase = 'complete'
            }))
        }
        if (!signal.aborted) courses.value = reportCourses
    } catch {
        if (!signal.aborted) error.value = true
    } finally {
        if (!signal.aborted) {
            loading.value = false
            runningCourses.value = []
            reportController = null
        }
    }
}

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

        let entries = []
        let warnings = new Map()
        if (course.students?.some(student => !student.canceled_at) && !signal.aborted) {
            try {
                const { data } = await axios.get(courseEntries.url({ query: { course_id: course.id, include_work_labels: 1 } }), { signal })
                entries = data.data
                warnings = earlyWarningsByStudent(entries, course, 3, null, schoolyear)
            } catch {
                warnings = null
            }
        }

        const result = warningReportStudents(course, report, semester, warnings)
        result.warnings = warnings
        result.anyWarnings = new Set(entries.filter(entry => String(entry.teaching_course_id) === String(course.id)
            && entry.type === 'FW' && entry.source !== 'course_work').map(entry => String(entry.user_id)))
        result.evaluationError = !report
        result.supportsWarning = course.teaching_entry_area?.entry_definitions?.some(item => item.short_name === 'FW' && item.sokrates_early_warning === 'Frühwarnung: Mahnung')
        for (const student of result.students) {
            const evaluation = student.evaluation
            student.grade = semesterGradeDetails(evaluation, student.projected)
            student.progress = pointsProgress(evaluation)
            student.details = individualResults(student, course, visibleTeachingEntries(entries, props.worksVisible), semester, schoolyear)
        }
        result.students.sort((left, right) => courseSort.compare(`${left.last_name} ${left.first_name}`, `${right.last_name} ${right.first_name}`))
        return result
    } catch {
        return { error: true }
    }
}

async function loadWarningStatus(course, student, schoolyear, signal) {
    const userId = student.user_id ?? student.resolved_user_id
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

    const status = warningReportStatus(student.studentWarnings, files, schoolyear)
    const hasEntry = course.result.anyWarnings?.has(String(userId))
    const entriesKnown = course.result.warnings != null && userId
    const hasUnassignedFile = folderOccupied && !files?.length
    return {
        ...status,
        hasRecordedWarning: student.studentWarnings.length > 0,
        eligible: Boolean(student.warningCandidate && entriesKnown && course.result.supportsWarning && !hasEntry && files?.length === 0 && !folderOccupied
            && student.first_name && student.last_name && student.schoolclass),
        entryLabel: !entriesKnown ? 'Einträge nicht prüfbar' : hasEntry ? 'Eintragsdatum prüfen' : 'Kein Eintrag',
        evidenceLabel: !userId || files === null || hasUnassignedFile ? 'Nicht prüfbar' : 'Ohne Beleg',
    }
}
</script>

<style scoped>
.warning-progress-list {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 21rem), 1fr));
    gap: .5rem;
    list-style: none;
    padding: 0;
}
.warning-scroll { overflow-x: auto; }
.warnings { table-layout: fixed; border-collapse: collapse; width: 100%; min-width: 58rem; font-size: .875rem; }
.warnings .select-col { width: 3rem; }
.warnings .name-col { width: 15%; }
.warnings .work-col { width: 26%; }
.warnings .grade-col { width: 17%; }
.warnings th, .warnings td { text-align: left; vertical-align: top; overflow-wrap: anywhere; padding: .55rem .65rem; border-top: 1px solid rgba(var(--v-theme-on-surface), .14); }
.warnings input { width: 1.1rem; height: 1.1rem; }
.warning-badge-label { color: rgb(var(--v-theme-on-surface)); }
.grade-list dt { font-size: .75rem; color: rgba(var(--v-theme-on-surface), .72); }
.grade-list dd { margin: 0 0 .25rem; }
.results-list { padding-inline-start: 1rem; }
.results-list li { margin-block: .35rem; }
.warnings summary { cursor: pointer; }
.sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
@media (min-width: 80rem) { .warnings .name-col { width: 18%; } }
</style>
