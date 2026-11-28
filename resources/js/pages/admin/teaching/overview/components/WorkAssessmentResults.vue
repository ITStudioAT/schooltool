<template>
    <section aria-labelledby="work-assessment-overall">
        <h3 id="work-assessment-overall" class="text-subtitle-1 font-weight-bold">Gesamtbeurteilung</h3>
        <div v-if="overallUrl" class="d-flex flex-wrap ga-2 mt-2">
            <v-btn :href="overallInlineUrl" target="_blank" rel="noopener" variant="tonal" min-height="44"
                prepend-icon="mdi-eye-outline">PDF ansehen</v-btn>
            <v-btn :href="overallUrl" variant="text" min-height="44" prepend-icon="mdi-download">PDF herunterladen</v-btn>
        </div>
        <p v-else class="text-body-2 mt-1">{{ fileStatus }}</p>
    </section>
    <section aria-label="Einzelbeurteilungen" class="mt-5">
        <p v-if="!students.length" class="text-body-2">Keine zugeordneten Schüler:innen verfügbar.</p>
        <table v-else class="assessment-results">
            <thead><tr><th scope="col">Name</th><th scope="col">Gesamtpunkte</th><th scope="col">Beurteilung</th></tr></thead>
            <tbody>
                <tr v-for="student in students" :key="student.id">
                    <th scope="row">{{ student.name }}</th>
                    <td>{{ student.points === null ? 'Offen' : pointsFormat.format(student.points) }}</td>
                    <td>
                        <v-btn v-if="student.url" :href="student.url" icon variant="text" width="44" height="44"
                            color="primary" :aria-label="`Beurteilung für ${student.name} herunterladen`">
                            <v-icon icon="mdi-download" aria-hidden="true" />
                            <v-tooltip activator="parent" location="top" open-on-focus text="Beurteilung herunterladen" />
                        </v-btn>
                        <span v-else class="text-medium-emphasis">{{ fileStatus }}</span>
                    </td>
                </tr>
            </tbody>
        </table>
    </section>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { downloadEvaluation, show } from '@/actions/App/Http/Controllers/Admin/Teaching/CourseWorkController'
import { personalWorkAssessment } from '@/helpers/workSubmission'

const props = defineProps({
    work: { type: Object, required: true },
    roster: { type: Array, required: true },
    pointsScale: Boolean,
})

const pointsFormat = new Intl.NumberFormat('de-AT', { maximumFractionDigits: 2 })
const names = new Intl.Collator('de-AT')
const availableFiles = ref([])
const checkingFiles = ref(false)
const failedCheck = ref(false)
const fileStatus = computed(() => checkingFiles.value ? 'Wird geprüft …'
    : failedCheck.value ? 'Nicht bestätigt' : 'Kein PDF verfügbar')
const savedFiles = computed(() => (props.work.status?.evaluation_pdfs || [])
    .filter(pdf => pdf.origin === 'evaluation_import' && /^[a-f0-9]{64}$/.test(pdf.sha256 || '')))

watch([() => props.work.id, savedFiles], async ([id, files], _previous, onCleanup) => {
    availableFiles.value = []
    failedCheck.value = false
    checkingFiles.value = Boolean(id && files.length)
    if (!checkingFiles.value) return
    const controller = new AbortController()
    onCleanup(() => controller.abort())
    try {
        const { data } = await axios.get(show.url(id, { query: { evaluation_pdf_availability: 1 } }), {
            signal: controller.signal,
        })
        if (!Array.isArray(data?.data)) throw new Error()
        if (!controller.signal.aborted) availableFiles.value = data.data
    } catch {
        if (!controller.signal.aborted) failedCheck.value = true
    } finally {
        if (!controller.signal.aborted) checkingFiles.value = false
    }
}, { immediate: true })

function fileUrl(id, sha256, inline = false) {
    const samePerson = pdf => id === null ? pdf.student_id === null : String(pdf.student_id) === id
    const pdf = savedFiles.value.findLast(file => samePerson(file) && (!sha256 || file.sha256 === sha256))
    if (!pdf || !availableFiles.value.some(file => samePerson(file) && file.sha256 === pdf.sha256)) return null
    const query = id === null ? { overall: 1 } : { student_id: id }
    if (inline) query.inline = 1
    return downloadEvaluation.url({ course_work: props.work.id, sha256: pdf.sha256 }, { query })
}

const overallUrl = computed(() => fileUrl(null))
const overallInlineUrl = computed(() => fileUrl(null, null, true))

function numericPoints(value) {
    if (typeof value === 'string' && value.trim() !== '') value = Number(value.trim().replace(',', '.'))
    return Number.isFinite(value) ? value : null
}

function groupValue(values, id, field) {
    if (Array.isArray(values)) return values.find(row => String(row.student_id) === id)?.[field]
    return values?.[id]?.[field] ?? values?.[id]
}

const students = computed(() => {
    const groups = props.work.groups || []
    const ids = new Set(groups.flatMap(group => group.student_ids || []).map(String))
    return [...ids].map(id => {
        const person = props.roster.find(item => String(item.user_id ?? item.resolved_user_id
            ?? (Object.hasOwn(item, 'user_id') ? null : item.id)) === id)
        const name = [person?.last_name, person?.first_name].filter(Boolean).join(' ') || 'Name nicht verfügbar'
        const record = personalWorkAssessment(props.work, id)
        if (record && record.evaluation_state !== 'complete') return { id, name, points: null, url: null }

        const memberships = groups.filter(group => group.student_ids?.some(studentId => String(studentId) === id))
        const group = memberships.length === 1 ? memberships[0] : null
        const savedPoints = numericPoints(groupValue(group?.points, id, 'points'))
        const legacyPoints = props.pointsScale && group
            ? numericPoints(groupValue(group.grades, id, 'grade') ?? (!group.use_individual_grades ? group.grade : null)) : null
        const recordPoints = Number.isFinite(record?.total_minor) ? record.total_minor / 100 : null
        const total = savedPoints ?? recordPoints ?? legacyPoints
        const url = total === null || (record && 'pdf' in record && !record.pdf?.sha256) ? null : fileUrl(id, record?.pdf?.sha256)
        return { id, name, points: total, url }
    }).sort((first, second) => names.compare(first.name, second.name))
})
</script>

<style scoped>
.assessment-results { inline-size: 100%; border-collapse: collapse; font-size: .875rem; text-align: start; }
.assessment-results th, .assessment-results td { padding: .375rem .5rem; text-align: start; overflow-wrap: anywhere; }
.assessment-results tbody th, .assessment-results td { border-block-start: 1px solid rgba(var(--v-border-color), .18); }
.assessment-results tbody th { font-weight: 500; }
.assessment-results td:nth-child(2) { font-variant-numeric: tabular-nums; }
.assessment-results td:last-child { font-size: .75rem; }
@media (max-width: 480px) {
    .assessment-results th, .assessment-results td { padding-inline: .25rem; }
    .assessment-results thead th { font-size: .75rem; white-space: nowrap; }
    .assessment-results thead th:first-child { width: 35%; }
}
</style>
