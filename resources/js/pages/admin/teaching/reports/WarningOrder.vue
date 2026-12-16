<template>
    <div class="d-flex flex-wrap ga-3 align-center">
        <v-btn variant="tonal" prepend-icon="mdi-text-box-search-outline" :disabled="!cases.length || busy" @click="prepare">
            Auftrag ansehen ({{ cases.length }})
        </v-btn>
        <label v-if="cases.length">Stichtag <input v-model="date" type="date" :min="dateKey(schoolyear.from)"
            :max="dateKey(schoolyear.until)" :disabled="busy" class="border rounded px-2" /></label>
        <span v-if="error" role="alert" class="text-error">{{ error }}</span>
    </div>
    <section v-if="order" class="order-preview border rounded-lg pa-4" aria-label="Auftragsvorschau">
        <h2 class="text-subtitle-1 font-weight-bold">{{ saved ? 'Gespeicherter Auftrag' : 'Auftragsvorschau' }} · {{ order.cases.length }} {{ order.cases.length === 1 ? 'Fall' : 'Fälle' }}</h2>
        <p v-if="!saved" class="text-body-2 mt-1">Die Mahnungen werden erst mit der Schaltfläche unten eingetragen. Der Auftrag ist für die Übergabe nach erfolgreicher Erfassung in Schooltool bestimmt.</p>
        <pre tabindex="0" aria-label="Vollständiger Auftrag">{{ order.text }}</pre>
        <v-btn v-if="!saved" class="order-save text-none" color="primary" :loading="busy" :disabled="busy" @click="save">Mahnungen eintragen und Auftrag kopieren</v-btn>
        <template v-else>
            <p role="status">Die ausgewählten Mahnungen sind in Schooltool eingetragen.</p>
            <div class="d-flex flex-wrap align-center ga-3 mt-2">
                <KiAuftragCopyButton ref="copyButton" chat="ChatGPT" new-chat label="Auftrag erneut kopieren" :prompt="order.text" />
                <a href="https://chatgpt.com/" target="_blank" rel="noopener noreferrer">Neuen ChatGPT-Chat öffnen</a>
            </div>
        </template>
    </section>
</template>

<script setup>
import axios from 'axios'
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { preview, store } from '@/actions/App/Http/Controllers/Admin/Teaching/WarningReportOrderController'
import { applicationDate } from '@/helpers/date'
import { teachingDateKey as dateKey } from '@/helpers/teachingSemester'
import KiAuftragCopyButton from '../overview/components/KiAuftragCopyButton.vue'
import { sokratesWarningPrompt } from '../overview/components/sokratesWarningPrompt'
import { classTeacherSchoolMailInstruction } from '../overview/components/eduFlowWarningAudience'

const props = defineProps({ cases: { type: Array, required: true }, schoolId: [String, Number], schoolyear: Object, semester: Number })
const emit = defineEmits(['saved', 'busy'])
const date = ref(applicationDate())
const order = ref(null)
const busy = ref(false)
const saved = ref(false)
const error = ref('')
const copyButton = ref(null)
const selection = computed(() => JSON.stringify([props.schoolId, props.schoolyear?.id, props.semester, props.cases, date.value]))
let generation = 0
watch(selection, () => {
    generation++
    if (!saved.value || props.cases.length) order.value = null
    error.value = ''
}, { flush: 'sync' })
onBeforeUnmount(() => { generation++ })

function setBusy(value) {
    busy.value = value
    emit('busy', value)
}

async function prepare() {
    if (busy.value || !props.cases.length) return
    const version = generation
    const payload = { request_id: crypto.randomUUID(), date: date.value, cases: props.cases, school_id: props.schoolId,
        schoolyear_id: props.schoolyear.id, semester: props.semester }
    order.value = null
    saved.value = false
    error.value = ''
    setBusy(true)
    try {
        const { data } = await axios.post(preview.url(), payload)
        if (version !== generation) return
        const blocks = data.cases.map((item, index) => {
            const prompt = sokratesWarningPrompt(item, item.recipients, { batch: true })
            if (!prompt) throw new Error('Unvollständige Zuordnung')
            return `Fall ${index + 1} · ${item.school} · ${item.schoolyear}\n${prompt}`
        })
        order.value = { payload, confirmation: data.confirmation, cases: data.cases, text: [
            'Bearbeite alle folgenden Fälle in diesem einen neuen ChatGPT-Chat.',
            'Verwende diesen Auftrag nach der bestätigten Erfassung der ausgewählten Mahnungen in Schooltool. Prüfe je Fall Schule, Schuljahr, Person, Klasse, Fach und Stichtag erneut. Vermeide doppelte Einträge und Mitteilungen.',
            'Bereite für jeden Fall einen eigenen edu.FLOW-Entwurf für die Eltern und die Schülerkopie vor. Zeige die vollständigen Vorschauen mit Empfängern, Kenntnisnahme und Original-PDF. Warte vor jedem Versand auf meine gesonderte ausdrückliche Freigabe.',
            classTeacherSchoolMailInstruction,
            ...blocks,
        ].join('\n\n') }
    } catch (failure) {
        if (version === generation) error.value = failure.response?.data?.message || 'Auftrag konnte nicht vorbereitet werden.'
    } finally { setBusy(false) }
}

async function save() {
    if (!order.value || busy.value || saved.value) return
    const current = order.value
    setBusy(true)
    error.value = ''
    try {
        await axios.post(store.url(), { ...current.payload, confirmation: current.confirmation })
        if (order.value !== current) return
        saved.value = true
        emit('saved', current.cases)
        await nextTick()
        await copyButton.value?.copyPrompt()
    } catch (failure) {
        error.value = failure.response?.data?.message || 'Speicherstatus unklar. Dieselbe Aktion erneut prüfen.'
    } finally { setBusy(false) }
}
</script>

<style scoped>
.order-save { max-width: 100%; height: auto; min-height: 44px; }
.order-save :deep(.v-btn__content) { white-space: normal; }
.order-preview pre { white-space: pre-wrap; overflow-wrap: anywhere; max-height: 23rem; overflow-y: auto; margin: .75rem 0 1rem; font: inherit; font-size: .875rem; }
</style>
