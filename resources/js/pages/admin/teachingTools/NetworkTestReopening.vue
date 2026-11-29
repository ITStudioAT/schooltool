<template>
    <v-dialog v-model="opened" max-width="560" scrollable :persistent="pending" :aria-labelledby="titleId">
        <template #activator="{ props: activator }">
            <v-btn v-bind="activator" type="button" icon width="40" height="40" variant="text"
                aria-label="Portalabgabe wieder öffnen" aria-haspopup="dialog" :disabled="disabled">
                <v-icon icon="mdi-lock-open-outline" size="20" aria-hidden="true" />
                <v-tooltip activator="parent" location="top" open-on-focus text="Portalabgabe wieder öffnen" />
            </v-btn>
        </template>
        <v-card v-if="opened">
            <v-card-title :id="titleId" class="text-wrap">Portalabgabe wieder öffnen</v-card-title>
            <v-card-text>
                <p v-if="displayDate" class="mb-3">Durchführung am {{ displayDate }}</p>
                <p v-if="loading" role="status">Teilnehmende werden geladen …</p>
                <v-alert v-if="error" type="error" variant="tonal" class="mb-3" role="alert">{{ error }}</v-alert>
                <template v-if="!loading">
                    <ul v-if="running.length" class="mb-3 pl-5">
                        <li v-for="person in running" :key="person.id">
                            {{ person.student_name }} · offen bis {{ formatViennaDateTime(person.window.ends_at) }}
                        </li>
                    </ul>
                    <p v-if="!eligible.length && !error">Für diesen Test gibt es keine geschlossene Portalabgabe zum Wiederöffnen.</p>
                    <form v-if="eligible.length" :id="formId" @submit.prevent.stop="save">
                        <fieldset class="reopening-choices" :disabled="pending || disabled">
                            <legend>Für wen soll die Bearbeitung wieder geöffnet werden?</legend>
                            <label class="reopening-person">
                                <input v-model="scope" type="radio" :name="formId" value="all" />
                                Alle mit geschlossener Abgabe ({{ eligible.length }})
                            </label>
                            <label class="reopening-person">
                                <input v-model="scope" type="radio" :name="formId" value="selected" />
                                Einzelne Personen auswählen
                            </label>
                            <div v-if="scope === 'selected'" class="ms-4">
                                <label v-for="person in eligible" :key="person.id" class="reopening-person">
                                    <input v-model="selectedIds" type="checkbox" :value="person.id" />
                                    <span>{{ person.student_name }}<small v-if="person.status === 'waiting' || person.status === 'scheduled'">
                                        {{ choiceStatus(person) }}
                                    </small></span>
                                </label>
                            </div>
                            <div v-if="targets.length" class="mt-3 reopening-timing">
                                <label>
                                    Startart
                                    <select v-model="form.start_mode">
                                        <option value="manual">Manueller Start</option>
                                        <option value="scheduled">Geplanter Start</option>
                                    </select>
                                </label>
                                <p v-if="fieldErrors.start_mode" role="status" class="text-error text-body-2">{{ fieldErrors.start_mode[0] }}</p>
                                <label v-if="form.start_mode === 'scheduled'">
                                    Starttermin ({{ timezone === 'Europe/Vienna' ? 'Wiener Ortszeit' : timezone }})
                                    <input v-model="form.scheduled_start" type="datetime-local" required />
                                </label>
                                <p v-if="form.start_mode === 'scheduled' && fieldErrors.scheduled_start" role="status" class="text-error text-body-2">
                                    {{ fieldErrors.scheduled_start[0] }}
                                </p>
                                <label>
                                    Dauer in Minuten
                                    <input v-model.number="form.duration_minutes" type="number" min="1" max="1440" required />
                                </label>
                                <p v-if="fieldErrors.duration_minutes" role="status" class="text-error text-body-2">{{ fieldErrors.duration_minutes[0] }}</p>
                            </div>
                        </fieldset>
                    </form>
                </template>
            </v-card-text>
            <v-card-actions class="flex-wrap">
                <v-spacer />
                <v-btn type="button" variant="text" min-height="44" :disabled="pending" @click="opened = false">Schließen</v-btn>
                <v-btn v-if="eligible.length" type="submit" :form="formId" min-height="44" color="primary"
                    :variant="hasManualStart ? 'tonal' : 'flat'" :disabled="!canSave" :loading="pending">
                    {{ targetsHaveWindow ? 'Änderungen speichern' : 'Wieder öffnen' }}
                </v-btn>
                <v-btn v-if="hasManualStart" type="button" min-height="44" color="primary" variant="flat"
                    :disabled="disabled || pending || loading || timingChanged" @click="start">
                    Jetzt starten<template v-if="waiting.length > 1"> ({{ waiting.length }})</template>
                </v-btn>
            </v-card-actions>
        </v-card>
    </v-dialog>
</template>

<script setup>
import { computed, onUnmounted, ref, useId, watch } from 'vue'
import { formatViennaDateTime } from '@/helpers/date'
import { reopenParticipants, reopeningOptions, startParticipantReopenings } from '@/routes/admin/teaching-tools/network-tests'

const props = defineProps({
    testId: { type: [Number, String], required: true },
    date: String,
    disabled: Boolean,
})
const emit = defineEmits(['updated'])
const opened = ref(false)
const titleId = useId()
const formId = useId()
const timezone = ref('')
const options = ref([])
const version = ref('')
const scope = ref(null)
const selectedIds = ref([])
const fieldErrors = ref({})
const loading = ref(true)
const pending = ref(false)
const error = ref('')
const displayDate = computed(() => props.date?.split('-').reverse().join('.'))
const running = computed(() => options.value.filter(person => person.status === 'running'))
const eligible = computed(() => options.value.filter(person => person.status !== 'running'))
const targets = computed(() => scope.value === 'all' ? eligible.value
    : scope.value === 'selected' ? eligible.value.filter(person => selectedIds.value.includes(person.id)) : [])
const waiting = computed(() => targets.value.filter(person => person.status === 'waiting'))
const hasManualStart = computed(() => waiting.value.length > 0 && (scope.value === 'all' || waiting.value.length === targets.value.length))
const targetsHaveWindow = computed(() => targets.value.length > 0
    && targets.value.every(person => ['waiting', 'scheduled'].includes(person.status)))
const savedTiming = computed(() => {
    const first = targets.value[0]?.window
    if (!targetsHaveWindow.value || !targets.value.every(person => JSON.stringify(person.window) === JSON.stringify(first))) {
        return { start_mode: 'manual', duration_minutes: null, scheduled_start: '' }
    }
    return {
        start_mode: first.start_mode,
        duration_minutes: first.duration_minutes,
        scheduled_start: first.start_mode === 'scheduled' ? first.starts_at.slice(0, 16) : '',
    }
})
const form = ref({ ...savedTiming.value })
const timingChanged = computed(() => JSON.stringify(form.value) !== JSON.stringify(savedTiming.value))
const canSave = computed(() => {
    if (props.disabled || pending.value || loading.value || !version.value || !targets.value.length || !timingChanged.value) return false
    const { start_mode, scheduled_start, duration_minutes } = form.value
    return Number.isInteger(duration_minutes) && duration_minutes >= 1 && duration_minutes <= 1440
        && (start_mode === 'manual' || Boolean(scheduled_start))
})
let controller
let lastSelection = null

watch(savedTiming, (timing, previous) => {
    if (!targets.value.length || JSON.stringify(form.value) === JSON.stringify(previous)) form.value = { ...timing }
    fieldErrors.value = {}
})
watch(opened, show => {
    if (show) {
        error.value = ''
        fieldErrors.value = {}
        options.value = []
        scope.value = lastSelection?.scope ?? null
        selectedIds.value = lastSelection?.student_ids ?? []
        form.value = { ...savedTiming.value }
        load()
    } else {
        controller?.abort()
    }
})
onUnmounted(() => controller?.abort())

function choiceStatus(person) {
    return person.status === 'waiting'
        ? 'Wartet auf den manuellen Start'
        : 'Geplant für ' + formatViennaDateTime(person.window.starts_at)
}

async function load() {
    controller?.abort()
    controller = new AbortController()
    const { signal } = controller
    loading.value = true
    version.value = ''
    try {
        const { data } = await window.axios.get(reopeningOptions.url(props.testId), { signal })
        if (signal.aborted) return
        options.value = data.participants
        timezone.value = data.timezone
        version.value = data.version
    } catch {
        if (!signal.aborted) error.value = 'Die Teilnehmenden konnten nicht geladen werden.'
    } finally {
        if (!signal.aborted) loading.value = false
    }
}

async function save() {
    if (canSave.value) await update(reopenParticipants, form.value)
}

async function start() {
    if (hasManualStart.value && !timingChanged.value) await update(startParticipantReopenings, {})
}

async function update(route, input) {
    if (props.disabled || pending.value || loading.value || !version.value || !targets.value.length) return
    const selection = {
        scope: scope.value,
        ...(scope.value === 'selected' ? { student_ids: targets.value.map(person => person.id) } : {}),
    }
    pending.value = true
    fieldErrors.value = {}
    error.value = ''
    try {
        const { data } = await window.axios.post(route.url(props.testId), { ...input, ...selection, version: version.value })
        lastSelection = data.status === 'waiting' || data.status === 'scheduled' ? selection : null
        opened.value = false
        emit('updated', data)
    } catch (requestError) {
        const response = requestError.response
        if (response?.status === 422 && response.data?.errors) {
            fieldErrors.value = response.data.errors
            error.value = fieldErrors.value.student_ids?.[0] ?? ''
        } else {
            error.value = response?.status === 409 ? response.data.message : 'Die persönlichen Zeitfenster konnten nicht gespeichert werden.'
            if (response?.status === 409) await load()
        }
    } finally {
        pending.value = false
    }
}
</script>

<style scoped>
.reopening-choices { border: 0; min-width: 0; padding: 0; }
.reopening-choices legend { font-weight: 600; }
.reopening-person { align-items: center; display: flex; gap: .5rem; min-height: 44px; }
.reopening-person input { accent-color: rgb(var(--v-theme-primary)); }
.reopening-person small { display: block; }
.reopening-timing { display: grid; gap: .5rem; }
.reopening-timing label { align-items: flex-start; display: flex; flex-direction: column; gap: .5rem; }
.reopening-timing :is(input, select) {
    border: 1px solid currentColor;
    border-radius: 4px;
    max-width: 100%;
    min-height: 44px;
    padding: .375rem .5rem;
}
</style>
