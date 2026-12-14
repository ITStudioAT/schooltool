<template>
    <div v-if="warnings.length" class="student-early-warnings" aria-label="Frühwarnungen">
        <div v-for="warning in warnings" :key="warning.entry.id" class="student-early-warning">
            <button v-if="editable" type="button" class="student-early-warning-title"
                aria-haspopup="dialog" @click.stop="emit('open', warning.entry, $event)">
                <v-icon size="18" aria-hidden="true">mdi-alert</v-icon>
                Frühwarnung
            </button>
            <strong v-else class="student-early-warning-title">
                <v-icon size="18" aria-hidden="true">mdi-alert</v-icon>
                Frühwarnung
            </strong>
            <div class="student-early-warning-detail">
                {{ warning.label }}<span v-if="warning.date"> · {{ warning.date.split('-').reverse().join('.') }}</span>
            </div>
            <div class="student-early-warning-statuses">
                <span :class="{ 'student-early-warning-confirmed': sokratesConfirmed(warning) }">
                    Sokrates · {{ sokratesConfirmed(warning) ? 'Eingetragen' : evidenceStatus(warning, 'Sokrates-Original') }}
                </span>
                <span :class="{ 'student-early-warning-confirmed': dispatchConfirmed(warning) }">
                    edu.FLOW · {{ dispatchConfirmed(warning) ? 'Versand belegt' : evidenceStatus(warning, 'edu.FLOW-Versandbestätigung') }}
                </span>
            </div>
        </div>
    </div>
</template>

<script setup>
import axios from 'axios'
import { computed, ref, watch } from 'vue'
import { directWarnings } from '@/actions/App/Http/Controllers/Admin/Teaching/CourseStudentFileController'

const props = defineProps({
    courseId: { type: [Number, String], required: true },
    membershipId: { type: [Number, String], default: null },
    warnings: { type: Array, required: true },
    editable: { type: Boolean, default: false },
})
const emit = defineEmits(['open'])

const evidenceDateToleranceMs = 7 * 24 * 60 * 60 * 1000
const filesByFolder = ref({})
const folders = computed(() => [...new Set(props.warnings.filter(warning => warning.date).map(warning => warning.folder))]
    .sort().join(','))

watch([() => props.courseId, () => props.membershipId, folders], ([course, courseStudent, folderKeys], previous, onCleanup) => {
    filesByFolder.value = {}
    if (!courseStudent || !folderKeys) return

    const controller = new AbortController()
    onCleanup(() => controller.abort())
    for (const folder of folderKeys.split(',')) {
        axios.get(directWarnings.url({ course, courseStudent, folder }), { signal: controller.signal })
            .then(({ data }) => {
                if (!controller.signal.aborted) filesByFolder.value[folder] = Array.isArray(data) ? data : null
            })
            .catch(() => {
                if (!controller.signal.aborted) filesByFolder.value[folder] = null
            })
    }
}, { immediate: true })

function hasDocument(warning, name) {
    const files = filesByFolder.value[warning.folder]
    if (!warning.date || !files) return false

    return files.some(file => isEvidenceForSource(file, name) && matchesWarningDate(file, warning))
}

function isEvidenceForSource(file, name) {
    return Boolean(file.date) && file.name === `${name}-${file.date}.pdf`
}

function matchesWarningDate(file, warning) {
    if (file.date === warning.date) return true

    const fileDate = Date.parse(file.date)
    const nearbyWarnings = props.warnings.filter(candidate =>
        candidate.folder === warning.folder && Math.abs(Date.parse(candidate.date) - fileDate) <= evidenceDateToleranceMs)

    return nearbyWarnings.length === 1 && nearbyWarnings[0] === warning
}

function sokratesConfirmed(warning) {
    return warning.entry.has_sokrates_pdf === true || hasDocument(warning, 'Sokrates-Original')
}

function dispatchConfirmed(warning) {
    return hasDocument(warning, 'edu.FLOW-Versandbestätigung')
}

function evidenceStatus(warning, name) {
    if (!props.membershipId || !warning.date) return 'Ohne Beleg'
    const files = filesByFolder.value[warning.folder]
    if (files === undefined) return 'Wird geprüft'
    if (files === null) return 'Prüfung fehlgeschlagen'

    const sameFolderWarnings = props.warnings.filter(candidate => candidate.folder === warning.folder)
    const otherDates = [...new Set(files
        .filter(file => isEvidenceForSource(file, name)
            && !sameFolderWarnings.some(candidate => matchesWarningDate(file, candidate)))
        .map(file => file.date))]
        .sort()
        .reverse()
        .map(date => date.split('-').reverse().join('.'))

    if (!otherDates.length) return 'Ohne Beleg'
    const label = otherDates.length === 1 ? 'Beleg vom' : 'Belege vom'
    return `${label} ${otherDates.join(', ')} · Zuordnung offen`
}
</script>

<style scoped>
.student-early-warnings {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-block: 4px;
    white-space: normal;
}

.student-early-warning {
    background: #fff3e0;
    border: 1px solid #e6b371;
    border-inline-start: 4px solid #b45309;
    border-radius: 6px;
    color: #713509;
    display: grid;
    gap: 2px;
    padding: 5px 8px;
}

.student-early-warning-title {
    align-items: center;
    display: inline-flex;
    font-size: 0.9375rem;
    font-weight: 750;
    gap: 4px;
    justify-self: start;
    line-height: 1.25;
}

button.student-early-warning-title {
    text-decoration: underline;
    text-underline-offset: 2px;
}

.student-early-warning-detail,
.student-early-warning-statuses {
    font-size: 0.75rem;
    font-weight: 600;
    line-height: 1.25;
}

.student-early-warning-statuses {
    display: flex;
    flex-wrap: wrap;
    gap: 2px 8px;
    color: #59504a;
}

.student-early-warning-confirmed {
    color: #17613c;
}
</style>
