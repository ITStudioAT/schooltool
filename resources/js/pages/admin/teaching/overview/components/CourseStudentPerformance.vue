<template>
    <section class="student-performance" :class="{ 'student-performance--profile-timeline': profileTimeline && !compactAssignments }"
        :aria-label="`Leistungen von ${student.first_name} ${student.last_name}`">
        <template v-if="profileTimeline && !compactAssignments">
            <div v-if="!courseMatchesSchoolyear" class="text-caption" role="status">Kurse für das ausgewählte Schuljahr werden geladen …</div>
            <div v-else-if="loading" class="text-caption" role="status">Leistungen werden geladen …</div>
            <div v-else-if="loadFailed" class="text-caption text-error" role="alert">
                Leistungen konnten nicht vollständig geladen werden.
            </div>
            <div v-else-if="performancesReady" class="profile-performance-grid">
                <div class="profile-performance-list">
                    <h4 class="profile-performance-heading">Einzelne Leistungen</h4>
                    <div v-if="!hasYearBounds || summaryData.unassignedCount" class="profile-performance-meta">
                        <span v-if="!hasYearBounds" class="text-caption text-warning">Schuljahresgrenzen fehlen: keine datierten Summen.</span>
                        <v-chip v-if="summaryData.unassignedCount" size="x-small" color="warning" variant="outlined">
                            Ohne Zeitraumzuordnung: {{ summaryData.unassignedCount }} (nicht mitgezählt)
                        </v-chip>
                    </div>
                    <ol v-if="profileTimelineRows.length" class="profile-timeline-list">
                        <li v-for="row in profileTimelineRows" :key="row.key" class="profile-timeline-row"
                            :data-testid="`profile-timeline-entry-${row.source}-${row.entryId}`">
                            <time class="profile-timeline-date" :datetime="row.date">{{ formatDate(row.date) }}</time>
                            <button v-if="row.canOpen" type="button" class="profile-timeline-title profile-timeline-title--editable"
                                aria-haspopup="dialog" :aria-label="`${row.title} (${formatDate(row.date)}) bearbeiten`"
                                @click="openProfileEntry(row.source, row.entryId, $event)">
                                <strong>{{ row.title }}</strong>
                                <small>{{ row.subtitle }}</small>
                            </button>
                            <div v-else class="profile-timeline-title">
                                <strong>{{ row.title }}</strong>
                                <small>{{ row.subtitle }}</small>
                            </div>
                            <span v-if="row.value" class="profile-timeline-value"
                                :class="`profile-timeline-value--${row.tone}`">{{ row.value }}</span>
                            <details class="profile-timeline-details">
                                <summary :aria-label="`Details zu ${row.title} vom ${formatDate(row.date)}`">Details</summary>
                                <div class="profile-timeline-detail-body">
                                    <div class="performance-detail-item">
                                        <div class="text-caption text-medium-emphasis">{{ row.category }}</div>
                                        <div class="d-flex flex-wrap ga-2">
                                            <strong>{{ formatDate(row.detail.date) }}</strong>
                                            <span v-if="row.detail.grade">Ergebnis: {{ row.detail.grade }}</span>
                                            <span v-if="row.detail.status">{{ row.detail.status }}</span>
                                        </div>
                                        <div v-if="row.detail.description" class="performance-detail-text">Aufgabe: {{ row.detail.description }}</div>
                                        <div v-if="row.detail.comment" class="performance-detail-text">Kommentar: {{ row.detail.comment }}</div>
                                        <div v-if="row.detail.dueDate">Fällig: {{ formatDate(row.detail.dueDate) }} {{ row.detail.dueTime }}</div>
                                        <div v-if="row.detail.doneDate">Erledigt: {{ formatDate(row.detail.doneDate) }}</div>
                                        <WorkEvaluationPdf :work="row.detail.work" :student-id="student.user_id || student.id || ''" />
                                    </div>
                                </div>
                            </details>
                        </li>
                    </ol>
                    <p v-else class="text-caption text-medium-emphasis mb-0">
                        {{ !summaryData.groups.length && !summaryData.unassignedCount && !studentEvaluations.length && !assignedGrades.length && !hasStars && hasYearBounds
                            ? 'Keine Leistungen im Zeitraum.'
                            : 'Keine einzelnen Leistungen im Zeitraum.' }}
                    </p>
                    <slot name="entry-action" />
                </div>
                <aside class="profile-performance-summary" aria-label="Summen und Noten">
                    <h4 class="profile-performance-heading">Summen und Noten</h4>
                    <div v-if="gradingPartSummaries.length" class="grading-part-cards profile-grading-part-cards" role="group" aria-label="Benotungsteile"
                        :style="{ '--grading-part-columns': gradingPartColumns.length, '--grading-mobile-columns': Math.min(gradingPartColumns.length, 2) }">
                        <div v-for="part in gradingPartSummaries" :key="part.key" class="grading-part-card"
                            :title="part.hint"
                            :style="{ ...gradingPartCardPosition(part), '--calculated-grade-color': part.gradeColor,
                                '--assignment-color': assignmentCardColors[part.id],
                                '--balance-fill': `${Math.min(Math.abs(part.trace?.balance ?? 0), 4) * 25}%` }"
                            :class="[{ 'grading-part-card--incomplete': part.incomplete && !part.balanceTone, 'grading-part-card--note': part.id === 'calculated-semester-grade', 'grading-part-card--calculated-note': part.calculatedGrade,
                                'grading-part-card--points': ['sum_percent', 'overall_points'].includes(part.trace?.method),
                                'grading-part-card--full-balance': part.balanceTone && Math.abs(part.trace?.balance ?? 0) >= 4 }, part.balanceTone ? `grading-part-card--${part.balanceTone}` : null]">
                            <span class="grading-part-card-title">{{ part.label }}:</span>
                            <strong class="grading-part-card-value">{{ part.value }}</strong>
                            <span v-if="part.detail" class="text-caption">{{ part.detail }}</span>
                        </div>
                    </div>
                    <div v-for="progress in visibleAssignmentsProgress" :key="progress.id" class="assignment-progress">
                        <div class="assignment-progress-label">
                            <span>{{ progress.label }}</span>
                            <span :class="{ 'text-warning': progress.warning }">{{ progress.text }}</span>
                        </div>
                        <div class="assignment-progress-track">
                            <v-progress-linear :model-value="progress.fill" :max="100" :height="6" rounded
                                color="transparent" bg-color="grey-lighten-2" :bg-opacity="1"
                                :title="progress.bandLabel"
                                :aria-label="progress.label" :aria-valuetext="progress.text"
                                :aria-description="assignmentGradeDescription"
                                :aria-hidden="progress.percent === null ? true : undefined" />
                            <div v-if="progress.percent !== null" class="assignment-progress-fill" aria-hidden="true"
                                :style="{ backgroundImage: percentageProgressGradient, clipPath: `inset(0 ${100 - progress.fill}% 0 0)` }" />
                            <span v-for="band in assignmentGradeBoundaries" :key="band.grade" class="assignment-grade-boundary"
                                :style="{ left: `${band.min}%` }" :title="`Ab ${formatResult(band.min)} %: ${band.label}`" aria-hidden="true" />
                        </div>
                    </div>
                    <ul v-if="assignedGrades.length || studentEvaluations.length" class="profile-grade-list">
                        <li v-for="grade in assignedGrades" :key="grade.label" class="profile-grade-item">
                            <span>{{ grade.label }}:</span>
                            <strong>{{ grade.value }}</strong>
                        </li>
                        <li v-for="evaluation in studentEvaluations" :key="evaluation.id" class="profile-grade-item">
                            <button v-if="openEntry && evaluation.id" type="button" class="profile-grade-button"
                                aria-haspopup="dialog" :data-testid="`profile-evaluation-${evaluation.id}`"
                                :aria-label="`${evaluation.category_name} (${evaluationSemesterLabel(evaluation)}): ${evaluation.value} bearbeiten`"
                                @click="openProfileEntry('evaluation', evaluation.id, $event)">
                                <span>{{ evaluation.category_name }} · {{ evaluationSemesterLabel(evaluation) }}:</span>
                                <strong>{{ evaluation.value }}</strong>
                            </button>
                            <div v-else class="profile-grade-static">
                                <span>{{ evaluation.category_name }} · {{ evaluationSemesterLabel(evaluation) }}:</span>
                                <strong>{{ evaluation.value }}</strong>
                            </div>
                        </li>
                    </ul>
                    <p v-if="!gradingPartSummaries.length && !visibleAssignmentsProgress.length && !assignedGrades.length && !studentEvaluations.length"
                        class="text-caption text-medium-emphasis mt-2 mb-0">
                        Keine Summen oder Noten im Zeitraum.
                    </p>
                </aside>
            </div>
        </template>
        <template v-else>
        <template v-if="showPerformances && !compactAssignments">
            <div v-if="!courseMatchesSchoolyear" class="text-caption" role="status">Kurse für das ausgewählte Schuljahr werden geladen …</div>
            <div v-else-if="loading" class="text-caption" role="status">Leistungen werden geladen …</div>
            <div v-else-if="loadFailed" class="text-caption text-error" role="alert">
                Leistungen konnten nicht vollständig geladen werden.
            </div>
        </template>
        <div v-if="performancesReady && !compactAssignments && gradingPartSummaries.length" class="grading-part-cards" role="group" aria-label="Benotungsteile"
            :style="{ '--grading-part-columns': gradingPartColumns.length, '--grading-mobile-columns': Math.min(gradingPartColumns.length, 2) }">
            <div v-for="part in gradingPartSummaries" :key="part.key" class="grading-part-card"
                :title="part.hint"
                :style="{ ...gradingPartCardPosition(part), '--calculated-grade-color': part.gradeColor,
                    '--assignment-color': assignmentCardColors[part.id],
                    '--balance-fill': `${Math.min(Math.abs(part.trace?.balance ?? 0), 4) * 25}%` }"
                :class="[{ 'grading-part-card--incomplete': part.incomplete && !part.balanceTone, 'grading-part-card--note': part.id === 'calculated-semester-grade', 'grading-part-card--calculated-note': part.calculatedGrade,
                    'grading-part-card--points': ['sum_percent', 'overall_points'].includes(part.trace?.method),
                    'grading-part-card--full-balance': part.balanceTone && Math.abs(part.trace?.balance ?? 0) >= 4 }, part.balanceTone ? `grading-part-card--${part.balanceTone}` : null]">
                <span class="grading-part-card-title">{{ part.label }}:</span>
                <strong class="grading-part-card-value">{{ part.value }}</strong>
                <span v-if="part.detail" class="text-caption">{{ part.detail }}</span>
            </div>
        </div>
        <div v-if="!compactAssignments && (performancesReady || $slots['entry-action'])" class="performance-details">
            <span v-if="performancesReady && !hasYearBounds" class="text-caption text-warning">Schuljahresgrenzen fehlen: keine datierten Summen.</span>
            <v-chip v-if="performancesReady && summaryData.unassignedCount" size="x-small" color="warning" variant="outlined">
                Ohne Zeitraumzuordnung: {{ summaryData.unassignedCount }} (nicht mitgezählt)
            </v-chip>
            <div class="performance-entries">
                <div v-if="performancesReady" class="performance-entry-list">
                    <template v-for="(groups, rowIndex) in performanceRows" :key="rowIndex">
                        <div v-if="groups.length || (rowIndex === 0 && (assignedGrades.length || studentEvaluations.length))" class="performance-row">
                            <div v-if="rowIndex === 0 && (assignedGrades.length || studentEvaluations.length)" class="performance-group" role="group" aria-label="Noten und Beurteilungen">
                                <CourseStudentHoverDetails v-for="grade in assignedGrades" :key="grade.label" :title="grade.label" content-class="student-performance-tooltip">
                                    <template #activator="{ props: activatorProps }">
                                        <v-chip v-bind="activatorProps" size="x-small" color="success" variant="tonal" tabindex="0">
                                            {{ grade.label }}: {{ grade.value }}
                                        </v-chip>
                                    </template>
                                    <div>Bewertung: {{ grade.value }}</div>
                                </CourseStudentHoverDetails>
                                <CourseStudentHoverDetails v-for="evaluation in studentEvaluations" :key="evaluation.id" :title="evaluation.category_name" content-class="student-performance-tooltip">
                                    <template #activator="{ props: activatorProps }">
                                        <v-chip v-bind="entryActivator(activatorProps, 'evaluation', evaluation.id)" size="x-small" color="success" variant="tonal" tabindex="0">
                                            {{ evaluation.category_name }} · {{ Number(evaluation.semester) === 3 ? 'Gesamtjahr' : `Sem ${evaluation.semester}` }}: {{ evaluation.value }}
                                        </v-chip>
                                    </template>
                                    <div>Bewertung: {{ evaluation.value }}</div>
                                </CourseStudentHoverDetails>
                            </div>
                            <div v-for="group in groups" :key="group.category" class="performance-group" role="group" :aria-label="group.category">
                                <CourseStudentHoverDetails v-for="summary in group.summaries" :key="summary.key" :title="summary.label"
                                    :subtitle="`${group.category} · ${formatDate(summary.details[0].date)}`"
                                    :details-label="`Eintrag: ${summary.label}`"
                                    content-class="student-performance-tooltip">
                                    <template #activator="{ props: activatorProps }">
                                        <v-chip v-bind="entryActivator(activatorProps, summary.source, summary.entryId)" size="x-small" tabindex="0"
                                            :color="summary.values === 'Offen' && group.category !== 'Erinnerungen' ? 'error' : group.category === 'Benotung' ? 'primary' : 'warning'" variant="tonal"
                                            :aria-label="summary.label + ': ' + (summary.values || 'Eintrag') + ', ' + formatDate(summary.details[0].date)">
                                            {{ summary.type }}{{ summary.values ? `: ${summary.values}` : '' }}
                                        </v-chip>
                                    </template>
                                    <div class="performance-detail-list">
                                        <div v-for="(detail, index) in summary.details" :key="index" class="performance-detail-item">
                                            <div class="d-flex flex-wrap ga-2">
                                                <strong>{{ formatDate(detail.date) }}</strong>
                                                <span v-if="detail.grade">Ergebnis: {{ detail.grade }}</span>
                                                <span v-if="detail.status">{{ detail.status }}</span>
                                            </div>
                                            <div v-if="detail.title" class="font-weight-bold">{{ detail.title }}</div>
                                            <div v-if="detail.description" class="performance-detail-text">Aufgabe: {{ detail.description }}</div>
                                            <div v-if="detail.comment" class="performance-detail-text">Kommentar: {{ detail.comment }}</div>
                                            <WorkEvaluationPdf :work="detail.work" :student-id="student.user_id || student.id || ''" />
                                            <div v-if="detail.dueDate">Fällig: {{ formatDate(detail.dueDate) }} {{ detail.dueTime }}</div>
                                            <div v-if="detail.doneDate">Erledigt: {{ formatDate(detail.doneDate) }}</div>
                                        </div>
                                    </div>
                                </CourseStudentHoverDetails>
                            </div>
                        </div>
                    </template>
                    <div v-if="!summaryData.groups.length && !summaryData.unassignedCount && !studentEvaluations.length && !assignedGrades.length && !hasStars && hasYearBounds" class="text-caption text-medium-emphasis">
                        Keine Leistungen im Zeitraum.
                    </div>
                </div>
                <slot name="entry-action" />
            </div>
        </div>
        <div v-for="progress in visibleAssignmentsProgress" :key="progress.id" class="assignment-progress"
            :class="{ 'assignment-progress--compact': compactAssignments }"
            :title="compactAssignments ? `${progress.label}: ${progress.text}` : undefined">
            <div class="assignment-progress-label">
                <span v-if="!compactAssignments">{{ progress.label }}</span>
                <span :class="{ 'text-warning': progress.warning }">
                    {{ compactAssignments ? progress.percentageText ?? '–' : progress.text }}
                </span>
                <span v-if="compactAssignments && progress.percent === null" class="d-sr-only">
                    {{ progress.label }}: {{ progress.text }}
                </span>
            </div>
            <div class="assignment-progress-track">
                <v-progress-linear :model-value="progress.fill" :max="100" :height="compactAssignments ? 4 : 6" rounded
                    color="transparent" bg-color="grey-lighten-2" :bg-opacity="1"
                    :title="progress.bandLabel"
                    :aria-label="progress.label" :aria-valuetext="progress.text"
                    :aria-description="assignmentGradeDescription"
                    :aria-hidden="progress.percent === null ? true : undefined" />
                    <div v-if="progress.percent !== null" class="assignment-progress-fill" aria-hidden="true"
                        :style="{ backgroundImage: percentageProgressGradient, clipPath: `inset(0 ${100 - progress.fill}% 0 0)` }" />
                    <span v-for="band in assignmentGradeBoundaries" :key="band.grade" class="assignment-grade-boundary"
                        :style="{ left: `${band.min}%` }" :title="`Ab ${formatResult(band.min)} %: ${band.label}`" aria-hidden="true" />
            </div>
        </div>
        </template>
    </section>
</template>

<script setup>
import { computed, mergeProps } from 'vue'
import { percentageGradeBand, percentageProgressGradient, standardPercentageGrades } from '@/helpers/gradeCalculation'
import CourseStudentHoverDetails from './CourseStudentHoverDetails.vue'
import WorkEvaluationPdf from './WorkEvaluationPdf.vue'
import { earlyWarningKind } from './earlyWarningStorage'
import { teachingCourseMatchesSchoolyear, teachingDateKey, teachingPerformanceDateScope, teachingStarDateScope } from '@/helpers/teachingSemester'
import { visibleTeachingEntries } from '@/helpers/workOverview'

const props = defineProps({
    student: { type: Object, required: true },
    course: { type: Object, required: true },
    entries: { type: Array, default: () => [] },
    behaviourEntries: { type: Array, default: () => [] },
    works: { type: Array, default: () => [] },
    worksVisible: { type: Boolean, default: true },
    evaluations: { type: Array, default: () => [] },
    gradingReport: { type: Object, default: null },
    showCalculatedGrade: { type: Boolean, default: false },
    schema: { type: Object, default: null },
    usesEntryAreas: { type: Boolean, default: false },
    activeSemester: { type: Number, default: 3 },
    semesterTwoStartDate: { type: String, default: null },
    semesterCount: { type: Number, default: 2 },
    schoolyear: { type: Object, default: null },
    loading: { type: Boolean, default: false },
    loadFailed: { type: Boolean, default: false },
    showPerformances: { type: Boolean, default: true },
    hideEarlyWarnings: { type: Boolean, default: false },
    openEntry: { type: Function, default: null },
    compactAssignments: { type: Boolean, default: false },
    profileTimeline: { type: Boolean, default: false },
})

function sameId(left, right) {
    return left != null && right != null && String(left) === String(right)
}

function belongsToStudent(entry) {
    const userId = 'user_id' in props.student ? props.student.user_id : props.student.id
    return sameId(entry.teaching_course_id, props.course.id) && sameId(entry.user_id, userId)
}

function entryActivator(activatorProps, source, id) {
    if (!props.openEntry || !id) return activatorProps

    return mergeProps(activatorProps, {
        tag: 'button',
        type: 'button',
        link: true,
        'aria-haspopup': 'dialog',
        onClick: (event) => {
            event.stopPropagation()
            props.openEntry(props.student, { source, id }, event)
        },
    })
}

const courseMatchesSchoolyear = computed(() => teachingCourseMatchesSchoolyear(props.course, props.schoolyear))
const performancesReady = computed(() => props.showPerformances && courseMatchesSchoolyear.value && !props.loading && !props.loadFailed)
const gradingPartSummaries = computed(() => {
    if (!props.worksVisible) return []

    const report = props.gradingReport
    if (!report || !sameId(report.course_id, props.course.id) || !sameId(report.schoolyear_id, props.schoolyear?.id)) return []
    const students = report.students || []
    const evaluation = students.find((item) => sameId(item.course_student_id, props.student.course_student_id))
        || students.find((item) => sameId(item.user_id, props.student.user_id))
        || students.find((item) => sameId(item.import116_id, props.student.import116_id))
    const cards = (evaluation?.semesters || [])
        .filter((semester) => Number(report.semester_count) === 1 || props.activeSemester === 3 || Number(semester.semester) === props.activeSemester)
        .flatMap((semester) => {
            const cards = (semester.parts || []).filter((part) => {
            const types = part.types || []
            const emptyOptionalStandardGrade = part.config?.is_required === false && types.length > 0
                && types.every((type) => type.config?.calculation_mode === 'grades' && Array.isArray(type.entries) && type.entries.length === 0)
            return !emptyOptionalStandardGrade
        }).map((part) => {
            const shortName = part.name === 'Leistungsfeststellungen' ? 'LF' : part.name
            const label = props.activeSemester === 3 && Number(report.semester_count) > 1 ? `${shortName} · Sem ${semester.semester}` : shortName
            let value = 'Keine Bewertung'
            let detail = ''
            let hint = shortName !== part.name ? part.name : ''
            const gradeMethodPending = ['grade_each', 'grade_mean'].includes(part.trace?.method)
            const pending = (part.trace?.method === 'plus_minus' && !part.trace?.thresholds) || gradeMethodPending
            const appliedAdjustment = ['adjust_grade', 'adjust_points'].includes(part.trace?.purpose) && part.status === 'complete'
                && Number.isFinite(part.result)
            if (['adjust_grade', 'adjust_points'].includes(part.trace?.purpose)) {
                const trace = part.trace
                value = trace.balance_status === 'complete' && Number.isFinite(trace.balance)
                    ? `Saldo ${trace.balance > 0 ? '+' : ''}${formatResult(trace.balance)}`
                    : trace.balance_status === 'empty' ? 'Saldo 0' : 'Saldo unvollständig'
                if (trace.purpose === 'adjust_points' && appliedAdjustment) {
                    const original = exactNumber(trace.base_points_exact)
                    const adjusted = exactNumber(trace.adjusted_points_exact)
                    if (trace.base_points_exact != null && trace.adjusted_points_exact != null && Number.isFinite(original) && Number.isFinite(adjusted)) {
                        const change = adjusted - original
                        const normalizedChange = Math.abs(change) < 1e-9 ? 0 : change
                        detail = `${normalizedChange > 0 ? '+' : ''}${formatPoints(normalizedChange)} Punkte`
                    }
                    hint = trace.rule_label
                } else if (trace.purpose === 'adjust_grade' && appliedAdjustment && trace.base_exact != null) {
                    const base = exactNumber(trace.base_exact)
                    const requested = exactNumber(trace.delta_exact)
                    if (Number.isFinite(base) && Number.isFinite(requested)) {
                        const change = part.result - base
                        detail = `Note vorher ${formatResult(base)} · Anpassung ${change > 0 ? '+' : ''}${formatResult(change)} · danach ${formatResult(part.result)}`
                        if (Math.abs(change - requested) > 1e-9) detail += ` (berechnet ${requested > 0 ? '+' : ''}${formatResult(requested)}, begrenzt)`
                        hint = trace.rule_label
                    }
                }
            } else if (gradeMethodPending) {
                value = 'Regel offen'
                hint = `${part.trace.method === 'grade_each' ? 'Jede Note extra rechnen' : 'Notendurchschnitt'}: Berechnungsregel noch offen`
            } else if (pending) {
                const trace = part.trace || {}
                const pendingDetail = 'Note noch offen'
                if (trace.purpose) hint = 'Eigene Note berechnen: Regel wird noch festgelegt'
                if (trace.balance_status === 'complete' && Number.isFinite(trace.balance)) {
                    value = `Saldo ${trace.balance > 0 ? '+' : ''}${formatResult(trace.balance)}`
                    detail = pendingDetail
                } else if (trace.balance_status === 'incomplete') {
                    value = 'Saldo unvollständig'
                    detail = pendingDetail
                } else if (trace.balance_status === 'empty') {
                    value = 'Saldo 0'
                    detail = pendingDetail
                } else {
                    value = 'Berechnungsregel wird noch festgelegt'
                }
            } else if (part.trace?.method === 'plus_minus') {
                const trace = part.trace
                value = trace.balance_status === 'complete' ? `Saldo ${trace.balance > 0 ? '+' : ''}${formatResult(trace.balance)}` : trace.balance_status === 'empty' ? 'Saldo 0' : 'Saldo unvollständig'
                detail = part.status === 'complete' && Number.isFinite(part.result) ? `Note ${formatResult(part.result)}` : 'Note noch offen'
                hint = trace.rule_label
            } else if (part.status === 'incomplete' || part.trace?.points_adjustment?.status === 'incomplete' || (semester.issues || []).some((issue) => issue.severity === 'error' && ['invalid_period', 'unassigned_date'].includes(issue.code))) {
                value = 'Nicht vollständig berechenbar'
            } else if (part.status === 'complete') {
                const trace = part.trace || {}
                if (trace.method === 'single_grade' && Number.isFinite(part.result)) {
                    value = `Note ${formatResult(part.result)}`
                } else if (trace.method === 'standard_grade_mean' && Number.isFinite(part.result)) {
                    value = `Notendurchschnitt ${formatResult(part.result)}`
                    hint = trace.rule_label
                } else if (['sum_percent', 'overall_points'].includes(trace.method) && Number.isFinite(trace.sum) && Number.isFinite(trace.maximum) && trace.maximum > 0) {
                    const adjustment = trace.points_adjustment
                    const corrected = adjustment?.status === 'complete' && Number.isFinite(adjustment.adjusted)
                    value = `${formatPoints(corrected ? adjustment.adjusted : trace.sum)} / ${formatPoints(trace.maximum)}`
                    if (corrected && adjustment.change !== 0) {
                        const sign = adjustment.change > 0 ? '+' : ''
                        detail = `${formatPoints(adjustment.original)} ${adjustment.change < 0 ? '−' : '+'} ${formatPoints(Math.abs(adjustment.change))} ${adjustment.source}`
                        hint = `${part.name}: Vorher ${formatPoints(adjustment.original)} · ${adjustment.source}: ${sign}${formatPoints(adjustment.change)} Punkte`
                        if (adjustment.requested_change !== adjustment.change) hint += ` (berechnet ${adjustment.requested_change > 0 ? '+' : ''}${formatPoints(adjustment.requested_change)}, begrenzt)`
                    }
                } else if (Number.isFinite(part.result)) {
                    value = `Bewertung ${formatResult(part.result)}`
                }
            }
            return { key: `${semester.semester}-${part.id}`, id: part.id, semester: Number(semester.semester), name: part.name, status: part.status, trace: part.trace,
                balanceTone: part.trace?.method === 'plus_minus'
                    ? part.trace.balance_status === 'empty' ? 'neutral'
                        : part.trace.balance_status === 'complete' && Number.isFinite(part.trace.balance)
                            ? part.trace.balance > 0 ? 'positive' : part.trace.balance < 0 ? 'negative' : 'neutral' : null
                    : null,
                label, value, detail, hint, incomplete: (pending && !appliedAdjustment) || value === 'Nicht vollständig berechenbar' }
            })
            if (props.showCalculatedGrade) {
                const complete = semester.status === 'complete' && Number.isFinite(semester.result)
                cards.push({ key: `${semester.semester}-calculated-grade`, id: 'calculated-semester-grade', semester: Number(semester.semester),
                    name: 'Note', label: props.activeSemester === 3 && Number(report.semester_count) > 1 ? `Note · Sem ${semester.semester}` : 'Note',
                    value: complete ? String(Math.round(semester.result)) : 'Nicht berechenbar', incomplete: !complete,
                    gradeColor: complete ? standardPercentageGrades.find((band) => band.grade === Math.round(semester.result))?.color : undefined,
                    calculatedGrade: complete, detail: complete && semester.result_exact != null ? formatExactResult(semester.result_exact) : '',
                    hint: complete ? calculatedGradeHint(report, semester, 'Berechnete Semesternote') : (semester.issues || []).filter((issue) => issue.severity === 'error').map((issue) => issue.message).filter(Boolean).join(' ') || 'Eine vollständige berechenbare Semesterbewertung fehlt.',
                })
            }
            return cards
        })
    if (props.showCalculatedGrade && props.activeSemester === 3 && Number(report.semester_count) > 1) {
        const year = evaluation?.year
        const complete = year?.status === 'complete' && Number.isFinite(year.result)
        if (evaluation) cards.push({ key: 'calculated-year-grade', id: 'calculated-semester-grade', semester: 3,
            name: 'Gesamtnote', label: 'Gesamtnote', value: complete ? String(Math.round(year.result)) : 'Nicht berechenbar', incomplete: !complete,
            gradeColor: complete ? standardPercentageGrades.find((band) => band.grade === Math.round(year.result))?.color : undefined,
            calculatedGrade: complete, detail: complete && year.result_exact != null ? formatExactResult(year.result_exact) : '',
            hint: complete ? calculatedGradeHint(report, year, 'Berechnete Gesamtnote nach den Semester-Einstellungen') : (year?.issues || []).filter((issue) => issue.severity === 'error').map((issue) => issue.message).filter(Boolean).join(' ') || 'Vollständige Semesternoten und die Semestergewichtung fehlen.',
        })
    }
    return cards
})

function calculatedGradeHint(report, result, legacyHint) {
    if (report.calculation_mode !== 'proposed') return legacyHint
    return result.trace?.exam_decision || result.trace?.rule_label || 'Berechnung neu'
}

const gradingPartColumns = computed(() => [...new Set(gradingPartSummaries.value.map((part) => String(part.id)))]
    .sort((left, right) => left === 'calculated-semester-grade' ? 1 : right === 'calculated-semester-grade' ? -1 : 0))

function gradingPartCardPosition(part) {
    const column = gradingPartColumns.value.indexOf(String(part.id))
    const twoSemesters = props.activeSemester === 3 && Number(props.gradingReport?.semester_count) > 1
    const row = twoSemesters ? part.semester : 1
    return {
        '--grading-column': column + 1,
        '--grading-row': row,
        '--grading-mobile-column': column % 2 + 1,
        '--grading-mobile-row': Math.floor(column / 2) * (twoSemesters ? 2 : 1) + row,
    }
}

const assignmentsProgress = computed(() => {
    const byPart = new Map()
    for (const part of gradingPartSummaries.value.filter((part) => ['sum_percent', 'overall_points'].includes(part.trace?.method))) {
        const key = String(part.id)
        if (!byPart.has(key)) byPart.set(key, [])
        byPart.get(key).push(part)
    }
    return [...byPart.values()].map((parts) => {
        const unavailable = (text) => ({ id: parts[0].id, label: parts[0].name, percent: null, fill: 0, text, warning: true })
        if (parts.some((part) => part.incomplete)) return unavailable('Nicht vollständig berechenbar')
        if (parts.some((part) => part.status !== 'complete')) return unavailable('Keine Bewertung')
        if (parts.some((part) => !['sum_percent', 'overall_points'].includes(part.trace?.method) || !Number.isFinite(part.trace?.sum))) return unavailable('Keine Punktesumme verfügbar')
        if (parts.some((part) => !Number.isFinite(part.trace?.maximum) || part.trace.maximum <= 0)) return unavailable('Keine Maximalpunkte')
        const sum = parts.reduce((total, part) => total + (part.trace.points_adjustment?.status === 'complete' ? part.trace.points_adjustment.adjusted : part.trace.sum), 0)
        const maximum = parts.reduce((total, part) => total + part.trace.maximum, 0)
        const percent = sum / maximum * 100
        const band = percentageGradeBand(percent)
        const warning = percent < 0 || percent > 100
        const percentageText = `${percent.toLocaleString('de-AT', { maximumFractionDigits: 2 })} %`
        const text = warning ? `${percentageText} · außerhalb 0–100 %` : percentageText
        return { id: parts[0].id, label: parts[0].name, percent, fill: Math.max(0, Math.min(100, percent)), text, percentageText, warning, bandLabel: band?.label }
    })
})

const visibleAssignmentsProgress = computed(() => {
    if (!performancesReady.value) return []
    return props.compactAssignments
        ? assignmentsProgress.value.filter((progress) => progress.label === 'Leistungsfeststellungen')
        : assignmentsProgress.value
})

const assignmentCardColors = computed(() => Object.fromEntries(assignmentsProgress.value
    .filter((progress) => Number.isFinite(progress.percent))
    .map((progress) => {
        const failingBand = standardPercentageGrades.at(-1)
        // At the shared stop, the clipped bar still ends on the preceding red segment.
        if (progress.fill <= failingBand.max) {
            return [progress.id, failingBand.color]
        }
        const band = percentageGradeBand(progress.fill)
        const nextBand = standardPercentageGrades[standardPercentageGrades.indexOf(band) - 1]
        if (!nextBand) {
            return [progress.id, band.color]
        }
        const blend = (progress.fill - band.min) / (nextBand.min - band.min) * 100
        return [progress.id, `color-mix(in srgb, ${band.color}, ${nextBand.color} ${blend}%)`]
    })))

const assignmentGradeBoundaries = standardPercentageGrades.filter((band) => band.grade < 5)
const assignmentGradeDescription = `Notengrenzen: ${[...assignmentGradeBoundaries].reverse().map((band) => `${formatResult(band.min)} % ${band.label}`).join(', ')}`

function formatExactResult(value) {
    if (!/^\d+\/\d+$/.test(String(value))) return Number(value).toLocaleString('de-AT', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
    const [numerator, denominator] = String(value).split('/').map(BigInt)
    if (denominator === 0n) return '–'
    const scaled = numerator * 100n
    const hundredths = scaled / denominator + (scaled % denominator * 2n >= denominator ? 1n : 0n)
    return `${hundredths / 100n},${String(hundredths % 100n).padStart(2, '0')}`
}

function formatResult(value) {
    return Number(value).toLocaleString('de-AT', { maximumFractionDigits: 6 })
}
function formatPoints(value) {
    return Number(value).toLocaleString('de-AT', { minimumFractionDigits: 2, maximumFractionDigits: 6 })
}
function exactNumber(value) {
    const parts = String(value).split('/')
    return parts.length === 2 ? Number(parts[0]) / Number(parts[1]) : Number(value)
}
const hasYearBounds = computed(() => {
    const from = teachingDateKey(props.schoolyear?.from)
    const until = teachingDateKey(props.schoolyear?.until)
    return from && until && from <= until
})

const assignedGrades = computed(() => [
    { label: 'Note', value: props.student.sem_grade, semester: props.semesterCount === 1 ? 1 : 3 },
    { label: 'Note Sem 1', value: props.student.sem_1_grade, semester: 1 },
    { label: 'Note Sem 2', value: props.student.sem_2_grade, semester: 2 },
    { label: 'Verhalten', value: props.student.behaviour_grade, semester: props.semesterCount === 1 ? 1 : 3 },
    { label: 'Verhalten Sem 1', value: props.student.behaviour_1_grade, semester: 1 },
    { label: 'Verhalten Sem 2', value: props.student.behaviour_2_grade, semester: 2 },
].filter((grade) => grade.value != null && grade.value !== '' && (props.activeSemester === 3 || props.activeSemester === grade.semester)))

const studentEvaluations = computed(() => props.evaluations.filter((evaluation) =>
    belongsToStudent(evaluation) && (props.activeSemester === 3 || Number(evaluation.semester) === props.activeSemester),
))
const hasStars = computed(() => props.student.stars?.some((star) => teachingStarDateScope(star.date, props.activeSemester, props.semesterTwoStartDate) === 'included'))

function formatDate(date) {
    const key = teachingDateKey(date)
    return key ? key.split('-').reverse().join('.') : 'Kein Datum'
}

function workStudentComment(work) {
    const userId = 'user_id' in props.student ? props.student.user_id : props.student.id
    const group = work?.groups?.find((item) => item.student_ids?.some((id) => sameId(id, userId)))
    const comments = group?.comments
    const savedComment = Array.isArray(comments)
        ? comments.find((item) => sameId(item.student_id, userId))?.comment
        : comments?.[userId]
    const comment = savedComment && typeof savedComment === 'object' ? savedComment.comment : savedComment
    return String(comment || group?.comment || '').trim()
}

const summaryData = computed(() => {
    const grouped = new Map()
    let unassignedCount = (props.student.stars || []).filter((star) => teachingStarDateScope(star.date, props.activeSemester, props.semesterTwoStartDate) === 'unassigned').length
    const entries = [
        ...visibleTeachingEntries(props.entries, props.worksVisible).filter(belongsToStudent).map((entry) => ({ entry, legacy: false })),
        ...props.behaviourEntries.filter(belongsToStudent).map((entry) => ({ entry, legacy: true })),
    ]
    for (const [index, { entry, legacy }] of entries.entries()) {
        if (props.hideEarlyWarnings && !legacy && earlyWarningKind(entry, props.course)) continue
        const work = props.works.find((item) => sameId(item.teaching_course_id, props.course.id) && sameId(item.id, entry.teaching_course_work_id))
        const finishDate = teachingDateKey(work?.finish_until_date)
        const displayDate = !legacy && entry.source === 'course_work' && finishDate ? finishDate : entry.date
        const dateScope = teachingPerformanceDateScope(displayDate, props.activeSemester, props.semesterTwoStartDate, props.schoolyear)
        if (dateScope === 'unassigned') unassignedCount++
        if (dateScope !== 'included') continue

        const definitions = legacy
            ? (entry.kind === 'notification' ? props.course.teacher_teaching_notifications : props.course.teacher_teaching_behaviour) || []
            : (props.usesEntryAreas ? props.course.teaching_entry_area?.entry_definitions || [] : props.schema?.works || [])
        const definition = definitions.find((item) => item.short_name === entry.type)
        const category = legacy ? (entry.kind === 'notification' ? 'Erinnerungen' : 'Verhalten') : definition?.category || 'Benotung'
        const key = `${legacy ? 'legacy' : 'entry'}-${entry.kind || ''}-${entry.id ?? index}-${index}`
        if (!grouped.has(category)) grouped.set(category, new Map())
        const summaries = grouped.get(category)
        summaries.set(key, {
            key,
            entryId: entry.id,
            source: legacy ? 'behaviour' : 'assessment',
            type: entry.type || 'Eintrag',
            label: definition?.name ? `${entry.type} · ${definition.name}` : entry.type || 'Eintrag',
            sortName: definition?.name || entry.type || 'Eintrag',
            values: '',
            details: [],
        })
        const summary = summaries.get(key)
        const defaultGrade = !props.usesEntryAreas && definition?.grades?.some((grade) => String(grade.grade) === String(definition.default_grade))
            ? definition.default_grade : ''
        const directGrade = String(entry.effective_grade ?? '').trim() || String(entry.grade ?? '').trim()
        const grade = legacy && entry.kind === 'notification'
            ? (entry.done_date ? 'Erledigt' : 'Offen')
            : directGrade || defaultGrade || (legacy || definition?.has_properties === false ? '' : 'Offen')
        summary.values = String(grade)
        const sourceWork = !legacy && entry.source === 'course_work' ? work : null
        summary.details.push({
            date: teachingDateKey(displayDate),
            grade: directGrade,
            status: legacy && entry.kind === 'notification' ? (entry.done_date ? 'Erledigt' : 'Offen') : '',
            title: sourceWork?.title || '',
            description: sourceWork?.description || '',
            comment: sourceWork ? workStudentComment(sourceWork) : String(entry.description || '').trim(),
            work: sourceWork,
            dueDate: legacy && entry.kind === 'notification' ? entry.due_date : null,
            dueTime: legacy && entry.kind === 'notification' ? entry.due_time : null,
            doneDate: legacy && entry.kind === 'notification' ? entry.done_date : null,
        })
    }
    const categoryOrder = ['Benotung', 'Verhalten', 'Weitere', 'Erinnerungen']
    const groups = [...grouped].sort(([left], [right]) =>
        (categoryOrder.indexOf(left) + 1 || 99) - (categoryOrder.indexOf(right) + 1 || 99),
    ).map(([category, summaries]) => ({
        category,
        summaries: [...summaries.values()].sort((left, right) =>
            category === 'Benotung'
                ? left.details[0].date.localeCompare(right.details[0].date)
                : left.sortName.localeCompare(right.sortName, 'de-AT', { sensitivity: 'base', numeric: true })
                    || left.type.localeCompare(right.type, 'de-AT')
                    || left.details[0].date.localeCompare(right.details[0].date),
        ),
    }))
    return { groups, unassignedCount }
})

const performanceRows = computed(() => [
    summaryData.value.groups.filter((group) => group.category === 'Benotung'),
    summaryData.value.groups.filter((group) => group.category === 'Verhalten'),
    summaryData.value.groups.filter((group) => !['Benotung', 'Verhalten'].includes(group.category)),
])

const profileTimelineRows = computed(() => {
    if (!props.profileTimeline) return []

    return summaryData.value.groups.flatMap((group) => group.summaries.flatMap((summary) =>
        summary.details.map((detail, index) => ({
            key: `${summary.key}-${index}`,
            entryId: summary.entryId,
            source: summary.source,
            category: group.category,
            title: detail.title || summary.label,
            subtitle: detail.title ? `${summary.label} · ${group.category}` : group.category,
            value: summary.values,
            tone: summary.values === 'Offen' && group.category !== 'Erinnerungen'
                ? 'error'
                : group.category === 'Benotung' ? 'primary' : 'warning',
            date: detail.date,
            canOpen: Boolean(props.openEntry && summary.entryId),
            detail,
        })),
    )).sort((left, right) => String(right.date || '').localeCompare(String(left.date || '')))
})

function openProfileEntry(source, id, event) {
    if (!props.openEntry || !id) return
    props.openEntry(props.student, { source, id }, event)
}

function evaluationSemesterLabel(evaluation) {
    return Number(evaluation.semester) === 3 ? 'Gesamtjahr' : `Sem ${evaluation.semester}`
}
</script>

<style scoped>
.student-performance {
    display: contents;
}

.assignment-progress {
    order: 3;
    flex: 1 1 100%;
    min-width: 0;
}

.assignment-progress-label {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    gap: 4px;
    margin-bottom: 3px;
    font-size: 0.7rem;
    line-height: 1.3;
}

.assignment-progress--compact {
    contain: inline-size;
    margin-top: 4px;
    width: 100%;
}

.assignment-progress--compact .assignment-progress-label {
    flex-wrap: nowrap;
    font-size: 0.65rem;
    justify-content: flex-end;
    margin-bottom: 2px;
}

.assignment-progress-track { position: relative; }
.assignment-progress-fill {
    position: absolute;
    inset: 0;
    border-radius: 3px;
    pointer-events: none;
}
.assignment-grade-boundary {
    position: absolute;
    top: 0;
    bottom: 0;
    width: 1px;
    background: rgba(0, 0, 0, 0.65);
    box-shadow: 1px 0 rgba(255, 255, 255, 0.8);
}

.performance-details {
    display: flex;
    flex-direction: column;
    gap: 4px;
    flex: 1 1 160px;
    min-width: 0;
}

.performance-entries {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    gap: 4px 8px;
}

.performance-entry-list {
    display: flex;
    flex: 1 1 6rem;
    flex-direction: column;
    gap: 4px;
    min-width: 0;
}

.performance-row {
    display: flex;
    flex-wrap: wrap;
    gap: 4px;
    max-width: 100%;
}

.grading-part-cards {
    display: grid;
    grid-template-columns: repeat(var(--grading-part-columns), minmax(0, 100px));
    gap: 6px;
    order: 2;
    flex: 0 1 auto;
    max-width: 50%;
    margin-left: auto;
}

.grading-part-card {
    grid-column: var(--grading-column);
    grid-row: var(--grading-row);
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    gap: 3px;
    width: 100%;
    max-width: 100%;
    min-height: 58px;
    padding: 6px 8px;
    border: 1px solid rgba(var(--v-theme-primary), 0.2);
    border-radius: 8px;
    color: rgb(var(--v-theme-primary));
    background: linear-gradient(135deg, rgba(var(--v-theme-primary), 0.14), rgba(var(--v-theme-primary), 0.04));
    overflow-wrap: anywhere;
}

@media (max-width: 600px) {
    .grading-part-cards {
        grid-template-columns: repeat(var(--grading-mobile-columns), minmax(0, 100px));
    }

    .grading-part-card {
        grid-column: var(--grading-mobile-column);
        grid-row: var(--grading-mobile-row);
    }
}

.grading-part-card--incomplete {
    border-color: rgba(var(--v-theme-warning), 0.2);
    color: rgb(var(--v-theme-warning));
    background: linear-gradient(135deg, rgba(var(--v-theme-warning), 0.14), rgba(var(--v-theme-warning), 0.04));
}

.grading-part-card--positive {
    --balance-color: 22, 163, 74;
    border-color: rgba(22, 163, 74, 0.45);
    color: rgb(var(--v-theme-on-surface));
}

.grading-part-card--negative {
    --balance-color: var(--v-theme-error);
    border-color: rgba(var(--v-theme-error), 0.2);
    color: rgb(var(--v-theme-on-surface));
}

.grading-part-card--positive,
.grading-part-card--negative {
    --balance-softness: 20%;
    background: linear-gradient(to top,
        rgba(var(--balance-color), 0.34) max(0%, calc(var(--balance-fill) - var(--balance-softness))),
        transparent min(100%, calc(var(--balance-fill) + var(--balance-softness)))),
        rgb(var(--v-theme-surface));
}

.grading-part-card--full-balance {
    --balance-softness: 0%;
}

.grading-part-card--neutral {
    background: rgb(var(--v-theme-surface));
}

.grading-part-card--points {
    border-color: color-mix(in srgb, var(--assignment-color, rgb(var(--v-theme-primary))) 42%, rgb(var(--v-theme-surface)));
    color: rgb(var(--v-theme-on-surface));
    background: color-mix(in srgb, var(--assignment-color, rgb(var(--v-theme-surface))) 24%, rgb(var(--v-theme-surface)));
}

.grading-part-card-title {
    font-size: 0.7rem;
    font-weight: 600;
    line-height: 1.3;
}

.grading-part-card-value {
    font-size: 0.8rem;
    font-weight: 750;
    line-height: 1.25;
    font-variant-numeric: tabular-nums;
}

.grading-part-card--calculated-note .grading-part-card-value {
    font-size: 1.65rem;
    font-weight: 700;
    line-height: 1.1;
    text-align: right;
    align-self: stretch;
}

.grading-part-card--calculated-note {
    border-color: var(--calculated-grade-color);
    color: rgb(var(--v-theme-on-surface));
    background: linear-gradient(135deg, color-mix(in srgb, var(--calculated-grade-color) 32%, transparent), color-mix(in srgb, var(--calculated-grade-color) 20%, transparent));
}

.grading-part-card--calculated-note .text-caption {
    text-align: right;
    align-self: stretch;
    font-weight: 400;
}

.grading-part-card--note .grading-part-card-title {
    text-align: right;
    align-self: stretch;
}

.grading-part-card--note .grading-part-card-value {
    text-align: right;
    align-self: stretch;
}

.performance-group {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 4px;
    padding: 4px 8px;
    max-width: 100%;
    border: 1px solid rgba(37, 99, 235, 0.12);
    border-radius: 8px;
    background: rgba(255, 255, 255, 0.7);
}

.performance-group :deep(.v-chip) {
    height: auto;
    min-height: 20px;
    max-width: 100%;
    white-space: normal;
    overflow-wrap: anywhere;
}

.performance-group :deep(.v-chip:focus-visible) {
    outline: 2px solid currentColor;
    outline-offset: 2px;
}

.performance-detail-item {
    padding: 10px 0;
}

.performance-detail-item + .performance-detail-item {
    border-top: 1px solid #e2e8f0;
}

.performance-detail-text {
    white-space: pre-wrap;
}

.student-performance--profile-timeline {
    display: block;
    width: 100%;
    min-width: 0;
}

.profile-performance-grid {
    display: grid;
    grid-template-columns: minmax(0, 1.65fr) minmax(0, 1fr);
    gap: 20px;
    align-items: start;
}

.profile-performance-list,
.profile-performance-summary {
    min-width: 0;
}

.profile-performance-heading {
    margin: 0 0 10px;
    font-size: 0.95rem;
    font-weight: 650;
    line-height: 1.35;
    color: rgb(var(--v-theme-on-surface));
}

.profile-performance-meta {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
    margin-bottom: 8px;
}

.profile-timeline-list {
    margin: 0;
    padding: 0;
    list-style: none;
    border-top: 1px solid rgba(var(--v-theme-on-surface), 0.14);
}

.profile-timeline-row {
    display: grid;
    grid-template-columns: 5.5rem minmax(0, 1fr) auto auto;
    align-items: center;
    column-gap: 8px;
    padding: 4px 0;
    border-bottom: 1px solid rgba(var(--v-theme-on-surface), 0.12);
}

.profile-timeline-date {
    grid-column: 1;
    font-size: 0.8125rem;
    font-variant-numeric: tabular-nums;
    color: rgba(var(--v-theme-on-surface), 0.72);
    white-space: nowrap;
}

.profile-timeline-title {
    grid-column: 2;
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    min-width: 0;
    padding: 6px 6px;
    border: 0;
    border-radius: 6px;
    background: transparent;
    color: inherit;
    font: inherit;
    text-align: left;
    overflow-wrap: anywhere;
}

.profile-timeline-title strong {
    font-size: 0.875rem;
    line-height: 1.35;
    font-weight: 600;
    overflow-wrap: anywhere;
}

.profile-timeline-title small {
    font-size: 0.75rem;
    line-height: 1.3;
    color: rgba(var(--v-theme-on-surface), 0.7);
    overflow-wrap: anywhere;
}

.profile-timeline-title--editable {
    min-height: 44px;
    cursor: pointer;
}

.profile-timeline-title--editable:hover {
    background: rgba(var(--v-theme-primary), 0.06);
}

.profile-timeline-title--editable:focus-visible,
.profile-grade-button:focus-visible,
.profile-timeline-details summary:focus-visible {
    outline: 2px solid rgb(var(--v-theme-primary));
    outline-offset: 2px;
}

.profile-timeline-value {
    grid-column: 3;
    font-size: 0.875rem;
    font-weight: 700;
    font-variant-numeric: tabular-nums;
    text-align: right;
    overflow-wrap: anywhere;
    max-width: 9rem;
}

.profile-timeline-value--primary {
    color: rgb(var(--v-theme-primary));
}

.profile-timeline-value--error {
    color: rgb(var(--v-theme-error));
}

.profile-timeline-value--warning {
    color: rgb(var(--v-theme-on-surface));
}

.profile-timeline-details {
    grid-column: 4;
    position: relative;
}

.profile-timeline-details summary {
    display: flex;
    align-items: center;
    justify-content: center;
    min-width: 44px;
    min-height: 44px;
    padding: 4px 8px;
    border-radius: 6px;
    cursor: pointer;
    list-style: none;
    font-size: 0.75rem;
    color: rgb(var(--v-theme-primary));
}

.profile-timeline-details summary::-webkit-details-marker {
    display: none;
}

.profile-timeline-details summary:hover {
    background: rgba(var(--v-theme-primary), 0.06);
}

.profile-timeline-detail-body {
    position: absolute;
    top: calc(100% + 2px);
    right: 0;
    z-index: 6;
    width: min(400px, calc(100vw - 48px));
    max-height: min(360px, 50vh);
    overflow-y: auto;
    overscroll-behavior: contain;
    padding: 8px 14px;
    border: 1px solid rgba(var(--v-theme-on-surface), 0.2);
    border-radius: 10px;
    background: rgb(var(--v-theme-surface));
    color: rgb(var(--v-theme-on-surface));
    box-shadow: 0 8px 24px rgba(15, 23, 42, 0.16);
    font-size: 0.8125rem;
    line-height: 1.45;
    overflow-wrap: anywhere;
}

.profile-grading-part-cards.grading-part-cards {
    grid-template-columns: repeat(auto-fill, minmax(min(100%, 132px), 1fr));
    gap: 10px;
    order: initial;
    max-width: none;
    margin-left: 0;
}

.profile-grading-part-cards .grading-part-card {
    grid-column: auto;
    grid-row: auto;
    min-height: 104px;
    padding: 12px 14px;
    gap: 6px;
}

.profile-grading-part-cards .grading-part-card-title {
    font-size: 0.8125rem;
}

.profile-grading-part-cards .grading-part-card-value {
    font-size: 1.25rem;
}

.profile-grading-part-cards .grading-part-card--calculated-note .grading-part-card-value {
    font-size: 2rem;
}

.profile-performance-summary .assignment-progress {
    margin-top: 12px;
}

.profile-grade-list {
    margin: 12px 0 0;
    padding: 0;
    list-style: none;
    border-top: 1px solid rgba(var(--v-theme-on-surface), 0.12);
}

.profile-grade-item + .profile-grade-item {
    border-top: 1px solid rgba(var(--v-theme-on-surface), 0.08);
}

.profile-grade-item > div,
.profile-grade-button {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: baseline;
    gap: 4px 10px;
    width: 100%;
    min-height: 40px;
    padding: 8px 4px;
    border: 0;
    background: transparent;
    color: inherit;
    font: inherit;
    font-size: 0.8125rem;
    line-height: 1.4;
    text-align: left;
    overflow-wrap: anywhere;
}

.profile-grade-button {
    min-height: 44px;
    cursor: pointer;
    border-radius: 6px;
}

.profile-grade-button:hover {
    background: rgba(var(--v-theme-primary), 0.06);
}

.profile-grade-item strong {
    font-variant-numeric: tabular-nums;
}

@media (max-width: 700px) {
    .profile-performance-grid {
        grid-template-columns: minmax(0, 1fr);
        gap: 18px;
    }

    .profile-performance-list {
        order: 1;
    }

    .profile-performance-summary {
        order: 2;
    }

    .profile-timeline-row {
        grid-template-columns: minmax(0, 1fr) auto auto;
        row-gap: 2px;
        padding-block: 8px;
    }

    .profile-timeline-date {
        grid-row: 1;
        grid-column: 1 / -1;
    }

    .profile-timeline-title {
        grid-row: 2;
        grid-column: 1;
        padding-inline-start: 0;
    }

    .profile-timeline-value {
        grid-row: 2;
        grid-column: 2;
    }

    .profile-timeline-details {
        grid-row: 2;
        grid-column: 3;
    }

    .profile-timeline-details[open] {
        grid-row: 3;
        grid-column: 1 / -1;
        display: flex;
        flex-direction: column;
        align-items: flex-end;
    }

    .profile-timeline-details[open] summary {
        align-self: flex-end;
    }

    .profile-timeline-detail-body {
        position: static;
        width: 100%;
        max-height: none;
        margin-top: 4px;
        box-shadow: none;
        background: rgba(var(--v-theme-on-surface), 0.03);
    }
}
</style>
