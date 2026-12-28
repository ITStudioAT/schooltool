<template>
    <section class="course-grading-simulation" aria-labelledby="course-grading-simulation-title">
        <header>
            <h3 id="course-grading-simulation-title" class="text-h6 font-weight-bold">Simulation</h3>
            <p class="text-body-2 text-medium-emphasis mt-1 mb-0">
                Vergleicht beide Modelle mit denselben Leistungen. Es wird nichts gespeichert.
            </p>
        </header>

        <div class="simulation-controls mt-4">
            <v-select
                v-model="selectedCourseId"
                class="simulation-course-select"
                :items="courseOptions"
                item-title="label"
                item-value="value"
                label="Kurs"
                variant="outlined"
                hide-details="auto"
                :loading="isLoadingCourses"
                :disabled="isLoadingCourses || !courseOptions.length"
                aria-label="Kurs" />
            <v-btn
                class="simulation-start-button"
                color="primary"
                variant="flat"
                :disabled="!canStart"
                :loading="isStarting"
                @click="startSimulation()">
                Simulation starten
            </v-btn>
        </div>

        <p v-if="isLoadingCourses" class="text-body-2 text-medium-emphasis mt-4" role="status">Kurse werden geladen …</p>
        <div v-if="coursesError" class="mt-4">
            <v-alert type="error" variant="tonal" role="alert">{{ coursesError }}</v-alert>
            <v-btn
                class="simulation-retry-courses mt-2"
                color="primary"
                variant="tonal"
                size="small"
                :loading="isLoadingCourses"
                :disabled="isLoadingCourses"
                @click="loadCourses">
                Kurse erneut laden
            </v-btn>
        </div>
        <v-alert v-else-if="errorMessage" type="error" variant="tonal" class="mt-4" role="alert">
            {{ errorMessage }}
        </v-alert>
        <p v-else-if="!isLoadingCourses && coursesLoaded && !courseOptions.length" class="text-body-2 text-medium-emphasis mt-4" role="status">
            Keine vergleichbaren eigenen Kurse mit einem vorhandenen Eintragsbereich gefunden.
        </p>

        <div v-if="isStarting" class="mt-4" role="status" aria-live="polite">
            <v-progress-linear indeterminate color="primary" aria-label="Simulation wird berechnet" />
            <span class="text-body-2 text-medium-emphasis mt-2 d-inline-block">Berechnung wird verglichen …</span>
        </div>

        <v-alert v-else-if="hasResult && !resultRows.length" type="info" variant="tonal" class="mt-4">
            Für diesen Kurs liegen keine Schülerdaten für den Vergleich vor.
        </v-alert>

        <div v-if="hasResult && resultRows.length" class="simulation-results-block mt-5">
            <p class="simulation-percentage-explanation text-body-2 text-medium-emphasis">
                Punktequote: erreichte geteilt durch mögliche Punkte. Direkt erfasste Noten können die Gesamtnote ändern,
                zählen aber nicht zur Punktequote.
            </p>
            <div class="simulation-results">
                <article
                    v-for="student in resultRows"
                    :key="student.courseStudentId"
                    class="simulation-student-card"
                    :aria-labelledby="studentHeadingId(student.courseStudentId)">
                    <h4 :id="studentHeadingId(student.courseStudentId)" class="simulation-student-name">
                        {{ studentName(student.courseStudentId) }}
                    </h4>
                    <div class="simulation-model-grid">
                        <section
                            v-for="model in [studentModel(student, 'previous'), studentModel(student, 'proposed')]"
                            :key="model.title"
                            class="simulation-model-cell">
                            <h5 class="simulation-model-title">{{ model.title }}</h5>
                            <div class="simulation-metrics">
                                <div class="simulation-metric">
                                    <span class="simulation-metric-label">Gesamtnote</span>
                                    <strong class="simulation-metric-value simulation-grade-value">{{ model.data.grade ?? '–' }}</strong>
                                    <span
                                        v-if="model.data.grade === null || model.data.grade === undefined"
                                        class="simulation-no-grade text-medium-emphasis">Keine Note</span>
                                    <span
                                        v-else-if="Number.isFinite(model.data.calculationValue) && model.data.calculationValue !== model.data.grade"
                                        class="simulation-no-grade text-medium-emphasis">Rechenwert {{ valueFormatter.format(model.data.calculationValue) }}</span>
                                </div>
                                <div class="simulation-metric">
                                    <span class="simulation-metric-label">Punktequote</span>
                                    <strong class="simulation-metric-value simulation-percentage-value">{{ formatPercentage(model.data.percentage) }}</strong>
                                </div>
                            </div>
                            <p v-if="model.data.examDecision" class="simulation-detail-row">{{ model.data.examDecision }}</p>
                            <p v-if="model.data.calculation" class="simulation-detail-row">{{ model.data.calculation }}</p>
                            <div v-if="model.data.issues?.length" class="simulation-issue-list" aria-label="Hinweise">
                                <p v-for="(issue, issueIndex) in model.data.issues" :key="issueIndex" class="simulation-issue-row">
                                    <v-icon icon="mdi-alert-circle-outline" size="16" aria-hidden="true" />
                                    <span>{{ issue }}</span>
                                </p>
                            </div>
                            <div v-if="model.data.periods?.length" class="simulation-period-list">
                                <div
                                    v-for="(period, periodIndex) in model.data.periods"
                                    :key="`${period.label}-${periodIndex}`"
                                    class="simulation-period-item">
                                    <div v-if="hasMultiplePeriods(model)" class="simulation-period-header">
                                        <p class="simulation-period-title"><strong>{{ period.label }}</strong></p>
                                        <p class="simulation-period-summary">
                                            <span>Note <strong>{{ period.grade ?? '–' }}</strong></span>
                                            <span>Punktequote <strong>{{ formatPercentage(period.percentage) }}</strong></span>
                                        </p>
                                    </div>
                                    <div v-if="period.details?.length" class="simulation-detail-list">
                                        <p
                                            v-for="(detail, detailIndex) in period.details"
                                            :key="detailIndex"
                                            class="simulation-detail-row">{{ detail }}</p>
                                    </div>
                                    <div v-if="period.issues?.length" class="simulation-issue-list" aria-label="Hinweise zum Zeitraum">
                                        <p v-for="(issue, issueIndex) in period.issues" :key="issueIndex" class="simulation-issue-row">
                                            <v-icon icon="mdi-alert-circle-outline" size="16" aria-hidden="true" />
                                            <span>{{ issue }}</span>
                                        </p>
                                    </div>
                                    <p
                                        v-if="!period.details?.length && !period.issues?.length"
                                        class="simulation-period-empty text-medium-emphasis">Keine Details vorhanden.</p>
                                </div>
                            </div>
                            <p
                                v-else-if="!model.data.issues?.length"
                                class="simulation-empty-details text-body-2 text-medium-emphasis">Keine Details vorhanden.</p>
                        </section>
                    </div>
                </article>
            </div>
        </div>
    </section>
</template>

<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useCourseStore } from '@/stores/admin/teaching/CourseStore'
import { loadCourseGradingReport } from '@/helpers/courseGradingReport'
import { compareCourseGrading } from '@/helpers/courseGradingComparison'

const props = defineProps({
    areas: { type: Array, default: () => [] },
    entries: { type: Array, default: () => [] },
})

const adminStore = useAdminStore()
const courseStore = useCourseStore()

const courses = ref([])
const coursesLoaded = ref(false)
const isLoadingCourses = ref(false)
const coursesError = ref('')
const selectedCourseId = ref(null)
const isStarting = ref(false)
const hasResult = ref(false)
const resultRows = ref([])
const errorMessage = ref('')
const studentNames = ref(new Map())

let coursesRequestToken = 0
let reportRequestToken = 0
let reportController = null
let disposed = false

const context = computed(() => {
    const config = adminStore.config
    return {
        userId: config?.user?.id ?? null,
        schoolId: config?.selected_school?.id ?? null,
        schoolyearId: config?.selected_schoolyear?.id ?? null,
    }
})
const contextKey = computed(() => [context.value.userId, context.value.schoolId, context.value.schoolyearId]
    .map((value) => value ?? '').join(':'))

function isPresentId(value) {
    return value !== null && value !== undefined && value !== ''
}

function hasExactContext(course) {
    if (!hasCompleteContext.value) return false
    const { userId, schoolId, schoolyearId } = context.value
    return isPresentId(course?.user_id) && String(course.user_id) === String(userId)
        && isPresentId(course.school_id) && String(course.school_id) === String(schoolId)
        && isPresentId(course.schoolyear_id) && String(course.schoolyear_id) === String(schoolyearId)
}

const hasCompleteContext = computed(() => isPresentId(context.value.userId)
    && isPresentId(context.value.schoolId) && isPresentId(context.value.schoolyearId))

function courseArea(course) {
    const areaId = course?.teaching_entry_area_id ?? course?.teaching_entry_area?.id
    if (!isPresentId(areaId)) return null
    return props.areas.find((area) => String(area.id) === String(areaId)) || null
}

function courseClassesLabel(classes) {
    if (Array.isArray(classes)) return classes.map(String).filter(Boolean).join(', ')
    if (typeof classes === 'string') return classes.replace(/\s*,\s*/g, ', ').trim()
    return ''
}

const comparableCourses = computed(() => courses.value.filter(
    (course) => hasExactContext(course) && courseArea(course) !== null,
))

const courseOptions = computed(() => {
    const baseTitle = (course) => course.title || `Kurs ${course.id}`
    const titleCounts = new Map()
    for (const course of comparableCourses.value) {
        const title = baseTitle(course)
        titleCounts.set(title, (titleCounts.get(title) || 0) + 1)
    }
    return comparableCourses.value.map((course) => {
        const area = courseArea(course)
        const title = baseTitle(course)
        const classesLabel = courseClassesLabel(course.classes)
        const duplicateSuffix = titleCounts.get(title) > 1 && classesLabel ? ` (${classesLabel})` : ''
        return {
            value: course.id,
            label: `${title}${duplicateSuffix}${area?.name ? ` · ${area.name}` : ''}`,
        }
    })
})

const selectedCourse = computed(() => comparableCourses.value.find(
    (course) => String(course.id) === String(selectedCourseId.value),
) || null)
const canStart = computed(() => Boolean(hasCompleteContext.value && selectedCourse.value && !isStarting.value && !isLoadingCourses.value))

function studentHeadingId(courseStudentId) {
    return `course-grading-simulation-student-${String(courseStudentId).replace(/[^a-zA-Z0-9_-]/g, '')}`
}

function studentModel(student, modelKey) {
    return {
        title: modelKey === 'previous' ? 'Bisherige Berechnung' : 'Berechnung neu',
        data: student[modelKey],
    }
}

const valueFormatter = new Intl.NumberFormat('de-AT', { maximumFractionDigits: 2 })

function formatPercentage(value) {
    if (value === null || value === undefined || value === '') return '—'
    const numericValue = Number(value)
    if (!Number.isFinite(numericValue)) return '—'
    return `${valueFormatter.format(numericValue === 0 ? 0 : numericValue)} %`
}

function hasMultiplePeriods(model) {
    return (model?.data?.periods?.length ?? 0) > 1
}

function studentName(courseStudentId) {
    return studentNames.value.get(String(courseStudentId)) || 'Schüler:in'
}

function detailStudentList(details) {
    for (const list of [details?.students, details?.students_info]) {
        if (Array.isArray(list) && list.some((item) => item && typeof item === 'object')) return list
    }
    return []
}

function storeStudentNames(details) {
    const names = new Map()
    for (const student of detailStudentList(details)) {
        if (student?.course_student_id === null || student?.course_student_id === undefined) continue
        const fullName = student.name || [student.first_name, student.last_name].filter(Boolean).join(' ')
        if (fullName) names.set(String(student.course_student_id), fullName)
    }
    studentNames.value = names
}

function abortActiveReport() {
    reportRequestToken += 1
    if (reportController) reportController.abort()
    reportController = null
    isStarting.value = false
}

function clearComparisonResult() {
    abortActiveReport()
    hasResult.value = false
    resultRows.value = []
    studentNames.value = new Map()
    errorMessage.value = ''
}

async function loadCourses() {
    const token = ++coursesRequestToken
    clearComparisonResult()
    selectedCourseId.value = null
    coursesError.value = ''
    courses.value = []
    coursesLoaded.value = false

    if (!hasCompleteContext.value || disposed) {
        isLoadingCourses.value = false
        return
    }

    const requestedContextKey = contextKey.value
    isLoadingCourses.value = true
    try {
        const loaded = await courseStore.index()
        if (disposed || token !== coursesRequestToken || requestedContextKey !== contextKey.value) return
        if (loaded === false) {
            coursesError.value = 'Die Kurse konnten nicht geladen werden.'
            return
        }
        courses.value = Array.isArray(courseStore.courses) ? courseStore.courses : []
        coursesLoaded.value = true
    } catch {
        if (!disposed && token === coursesRequestToken) coursesError.value = 'Die Kurse konnten nicht geladen werden.'
    } finally {
        if (!disposed && token === coursesRequestToken) isLoadingCourses.value = false
    }
}

async function startSimulation() {
    const course = selectedCourse.value
    const schoolyearId = context.value.schoolyearId
    const area = courseArea(course)
    if (!course || !area || !hasCompleteContext.value || isStarting.value) return

    abortActiveReport()
    const token = ++reportRequestToken
    const requestedContextKey = contextKey.value
    const courseId = course.id
    const controller = new AbortController()
    reportController = controller
    isStarting.value = true
    hasResult.value = false
    resultRows.value = []
    errorMessage.value = ''

    try {
        const [report, details] = await Promise.all([
            loadCourseGradingReport(courseId, schoolyearId, controller.signal, {}),
            courseStore.loadCourseDetails(courseId),
        ])
        if (controller.signal.aborted || disposed || token !== reportRequestToken
            || requestedContextKey !== contextKey.value || String(selectedCourseId.value) !== String(courseId)) return
        if (!report || !details) throw new Error('Bericht oder Kursdetails fehlen.')
        if (!hasCompleteContext.value
            || String(details.id) !== String(courseId)
            || (isPresentId(report.course_id) && String(report.course_id) !== String(courseId))
            || (isPresentId(report.schoolyear_id) && String(report.schoolyear_id) !== String(schoolyearId))
            || (isPresentId(details.teaching_entry_area_id) && String(details.teaching_entry_area_id) !== String(area.id))
            || (isPresentId(details.teaching_entry_area?.id) && String(details.teaching_entry_area.id) !== String(area.id))) {
            throw new Error('Bericht oder Kursdetails passen nicht zum gewählten Kurs und Bereich.')
        }

        const definitions = props.entries.filter((entry) => entry.teaching_entry_area_id === null
            || entry.teaching_entry_area_id === undefined
            || String(entry.teaching_entry_area_id) === String(area.id))
        const comparison = compareCourseGrading(report, area, definitions)
        storeStudentNames(details)
        resultRows.value = Array.isArray(comparison) ? comparison : []
        hasResult.value = true
    } catch {
        if (controller.signal.aborted || disposed || token !== reportRequestToken) return
        hasResult.value = false
        resultRows.value = []
        errorMessage.value = 'Die Simulation konnte nicht geladen werden. Bitte versuchen Sie es erneut.'
    } finally {
        if (token === reportRequestToken) {
            isStarting.value = false
            reportController = null
        }
    }
}

watch(contextKey, () => {
    void loadCourses()
}, { immediate: true })

watch(selectedCourseId, () => {
    clearComparisonResult()
})

watch(comparableCourses, (list) => {
    if (selectedCourseId.value !== null && !list.some((course) => String(course.id) === String(selectedCourseId.value))) {
        selectedCourseId.value = null
        clearComparisonResult()
    }
})

onBeforeUnmount(() => {
    disposed = true
    coursesRequestToken += 1
    abortActiveReport()
})
</script>

<style scoped>
.course-grading-simulation {
    min-width: 0;
    color: rgb(var(--v-theme-on-surface));
}

.simulation-controls {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: start;
    gap: 12px;
    max-width: 760px;
}

.simulation-results-block,
.simulation-results {
    min-width: 0;
}

.simulation-percentage-explanation {
    margin: 0 0 12px;
}

.simulation-results {
    display: grid;
    gap: 16px;
}

.simulation-student-card {
    min-width: 0;
    overflow: hidden;
    border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    border-radius: 8px;
    background: rgb(var(--v-theme-surface));
}

.simulation-student-name {
    margin: 0;
    padding: 10px 14px;
    font-size: 1rem;
    line-height: 1.4;
    font-weight: 700;
    background: rgba(var(--v-theme-primary), 0.07);
    overflow-wrap: anywhere;
}

.simulation-model-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
}

.simulation-model-cell {
    min-width: 0;
    padding: 12px 14px;
    overflow-wrap: anywhere;
}

.simulation-model-cell + .simulation-model-cell {
    border-left: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    background: rgba(var(--v-theme-primary), 0.035);
}

.simulation-model-title {
    margin: 0 0 8px;
    font-size: 0.9375rem;
    line-height: 1.35;
    font-weight: 700;
}

.simulation-metrics {
    display: flex;
    flex-wrap: wrap;
    gap: 8px 18px;
    margin: 0 0 10px;
}

.simulation-metric {
    display: grid;
    align-content: start;
    gap: 2px;
    min-width: 0;
}

.simulation-metric-label {
    font-size: 0.75rem;
    line-height: 1.3;
    color: rgba(var(--v-theme-on-surface), 0.72);
}

.simulation-metric-value {
    font-size: 1.4rem;
    line-height: 1.2;
    font-weight: 700;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
}

.simulation-grade-value {
    font-size: clamp(1.875rem, 3vw, 2.25rem);
    line-height: 1.1;
}

.simulation-no-grade {
    font-size: 0.75rem;
    line-height: 1.3;
}

.simulation-period-list {
    margin-top: 4px;
}

.simulation-period-item + .simulation-period-item {
    margin-top: 10px;
}

.simulation-period-header {
    padding: 6px 0 8px;
    border-top: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.simulation-period-title {
    margin: 0 0 4px;
    font-size: 0.875rem;
    line-height: 1.4;
}

.simulation-period-summary {
    display: flex;
    flex-wrap: wrap;
    gap: 4px 14px;
    margin: 0;
    font-size: 0.8125rem;
    line-height: 1.4;
    font-variant-numeric: tabular-nums;
}

.simulation-detail-row,
.simulation-issue-row {
    margin: 0;
    padding: 7px 0;
    border-top: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    font-size: 0.8125rem;
    line-height: 1.45;
    overflow-wrap: anywhere;
}

.simulation-issue-list {
    margin: 4px 0 0;
}

.simulation-issue-row {
    display: flex;
    align-items: flex-start;
    gap: 6px;
}

.simulation-issue-row .v-icon {
    flex: 0 0 auto;
    margin-top: 2px;
}

.simulation-period-empty,
.simulation-empty-details {
    margin: 4px 0 0;
    font-size: 0.8125rem;
}

@media (max-width: 600px) {
    .simulation-controls {
        grid-template-columns: minmax(0, 1fr);
    }

    .simulation-student-name {
        padding: 10px 12px;
    }

    .simulation-model-cell {
        padding: 10px;
    }

    .simulation-metrics {
        gap: 8px 12px;
    }

    .simulation-percentage-value {
        font-size: 1.3rem;
    }
}
</style>
