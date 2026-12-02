<template>
    <v-dialog v-model="opened" scrollable max-width="900" :persistent="busy || Boolean(confirmation)">
        <v-card>
            <v-card-title class="text-wrap">{{ work.network_test ? 'Schüler:innen per E-Mail verständigen' : 'Schüler:innen informieren' }} · {{ work.title }}</v-card-title>
            <v-card-text>
                <v-progress-linear v-if="busy || previewPending" indeterminate class="mb-3" />
                <v-alert v-if="error" type="error" variant="tonal" class="mb-3" role="alert">{{ error }}</v-alert>
                <template v-if="result">
                    <v-alert v-if="result.transport === 'mailpit'" type="info" variant="tonal" class="mb-3">
                        Lokaler Versand über Mailpit
                        <a href="http://127.0.0.1:8025" target="_blank" rel="noopener noreferrer" class="ml-2">Mailpit öffnen</a>
                    </v-alert>
                    <v-alert v-if="statusText" :type="statusType" variant="tonal" class="mb-3" role="status">{{ statusText }}</v-alert>
                    <p v-if="result.workflow_blocked" class="mb-3">{{ result.workflow_blocked }}</p>
                    <p class="mb-2">{{ selected.length }} Schüler:innen ausgewählt. Jede Person erhält eine eigene E-Mail.</p>
                    <v-table density="compact" aria-label="Empfänger der Ergebnisbenachrichtigung">
                        <thead><tr><th>Auswahl</th><th>Nachname, Vorname</th><th>Status</th><th v-if="work.network_test">Datum und Uhrzeit</th></tr></thead>
                        <tbody><tr v-for="row in sortedPeople(result.rows)" :key="row.student_id">
                            <td><input v-model="selected" type="checkbox" :value="row.student_id" :disabled="busy || processing || uncertain || !row.eligible"
                                :aria-label="`${row.last_name}, ${row.first_name} informieren`" @change="updatePreview" /></td>
                            <td>{{ row.last_name }}, {{ row.first_name }}<div class="text-caption">{{ row.email || 'E-Mail-Adresse fehlt' }}</div></td>
                            <td>
                                <div v-if="row.result_label" class="font-weight-bold">{{ row.result_label }}</div>
                                {{ deliveryLabel(row) }}
                                <div v-if="work.network_test && row.previous_delivery" class="text-caption">
                                    Vorheriger Bewertungsstand · {{ deliveryStatusLabel(row.previous_delivery) }}
                                    · {{ deliveryTime(row.previous_delivery) }}
                                </div>
                            </td>
                            <td v-if="work.network_test">{{ deliveryTime(row.delivery) }}</td>
                        </tr></tbody>
                    </v-table>
                    <v-text-field v-model="subject" label="Betreff" maxlength="200" :disabled="busy || processing || uncertain || !hasEligible" class="mt-4" @update:model-value="updatePreview" />
                    <v-textarea v-model="body" label="Ergänzender Nachrichtentext" maxlength="3000" :disabled="busy || processing || uncertain || !hasEligible"
                        hint="Gemeinsamer Text für alle ausgewählten Personen. Bitte keine Noten oder Punkte eintragen."
                        rows="2" auto-grow @update:model-value="updatePreview" />
                    <template v-if="!dirty && previewMessage">
                        <v-select v-if="examples.length > 1" v-model="example" :items="examples" label="Persönliche Vorschau" />
                        <section aria-label="Persönliche Nachricht" class="mt-2">
                            <dl class="notification-envelope">
                                <dt>Von</dt><dd>{{ result.sender_name }} &lt;{{ result.sender }}&gt;</dd>
                                <dt>Antwort an</dt><dd>{{ result.reply_to }}</dd>
                                <dt>An</dt><dd>{{ previewMessage.name }} &lt;{{ previewMessage.email }}&gt;</dd>
                                <dt>Betreff</dt><dd>{{ previewMessage.subject }}</dd>
                            </dl>
                            <iframe :srcdoc="previewMessage.html" sandbox="" title="E-Mail-Vorschau" class="notification-html" />
                        </section>
                    </template>
                </template>
            </v-card-text>
            <v-card-actions class="d-flex flex-wrap ga-2" aria-label="Dialogaktionen">
                <slot name="additional-actions" />
                <v-spacer />
                <v-btn v-if="hasEligible && !processing && !uncertain" color="primary" variant="tonal" min-height="44" prepend-icon="mdi-send-outline"
                    :disabled="!canConfirm" @click="openConfirmation">Benachrichtigung versenden</v-btn>
                <v-btn v-if="result?.can_resume" color="primary" variant="tonal" min-height="44" :disabled="busy" @click="resume">Versand fortsetzen</v-btn>
                <v-btn v-if="uncertain" variant="tonal" min-height="44" :disabled="busy" @click="checkReceipt">Versandbeleg prüfen</v-btn>
                <v-btn v-if="hasPostmarkEvidence" variant="text" min-height="44" prepend-icon="mdi-refresh" :disabled="busy || dirty" @click="checkPostmark">Versandstatus prüfen</v-btn>
                <v-btn v-else-if="work.network_test && result" variant="text" min-height="44" prepend-icon="mdi-refresh"
                    :disabled="busy || dirty" @click="request(loadDraft)">Stand aktualisieren</v-btn>
                <v-btn variant="text" min-height="44" :disabled="busy" @click="opened = false">Schließen</v-btn>
            </v-card-actions>
        </v-card>
    </v-dialog>
    <v-dialog :model-value="Boolean(confirmation)" persistent scrollable max-width="540" aria-label="Versand bestätigen">
        <v-card v-if="confirmation">
            <v-card-title class="text-wrap">Benachrichtigung versenden?</v-card-title>
            <v-card-text>
                <p v-if="confirmation.recipients.length === 1">Eine persönliche E-Mail an die folgende Person senden?</p>
                <p v-else>Je eine persönliche E-Mail an {{ confirmation.recipients.length }} ausgewählte Schüler:innen senden?</p>
                <ul class="pl-5 mt-3">
                    <li v-for="recipient in confirmation.recipients" :key="recipient.student_id" class="text-break">
                        {{ recipient.name }} &lt;{{ recipient.email }}&gt;
                    </li>
                </ul>
            </v-card-text>
            <v-card-actions>
                <v-spacer />
                <v-btn variant="text" min-height="44" @click="confirmation = null">Abbrechen</v-btn>
                <v-btn color="primary" variant="tonal" min-height="44" @click="confirmSend">Versenden</v-btn>
            </v-card-actions>
        </v-card>
    </v-dialog>
</template>

<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { draft, preview, confirm, reconcile, refreshPostmark, send as sendNotification } from '@/actions/App/Http/Controllers/Admin/Teaching/WorkResultNotificationController'
import { formatViennaDateTime } from '@/helpers/date'
import { sortedPeople } from '@/helpers/personNames'

const props = defineProps({ work: { type: Object, required: true }, date: { type: String, default: '' } })
const opened = defineModel({ type: Boolean, required: true })
const emit = defineEmits(['saved'])
const busy = ref(false)
const result = ref(null)
const error = ref('')
const selected = ref([])
const subject = ref('')
const body = ref('')
const dirty = ref(false)
const previewPending = ref(false)
const confirmation = ref(null)
const example = ref(null)
let sequence = 0
let pollTimer
let previewTimer
let providerPolls = 0
let manualPolls = 0

const deliveries = computed(() => result.value?.deliveries || [])
const scopeDeliveries = computed(() => {
    if (props.work.network_test) return (result.value?.rows || []).map(row => row.delivery).filter(Boolean)
    return result.value?.transport === 'postmark' ? result.value.postmark_deliveries ?? deliveries.value : deliveries.value
})
const processing = computed(() => (props.work.network_test ? scopeDeliveries.value : deliveries.value)
    .some(row => ['queued', 'sending'].includes(row.state)))
const uncertain = computed(() => deliveries.value.some(row => row.state === 'uncertain'))
const hasEligible = computed(() => result.value?.rows.some(row => row.eligible))
const providerSent = row => ['sent', 'delivered'].includes(row.postmark_status)
const hasPostmarkEvidence = computed(() => result.value?.transport === 'postmark' && scopeDeliveries.value.some(row => row.state === 'accepted'))
const canConfirm = computed(() => opened.value && !busy.value && !dirty.value && !processing.value && !uncertain.value
    && Boolean(result.value?.preview_hash) && selected.value.length > 0)
const deliveryLabels = computed(() => ({
    queued: 'Für den Versand vorgemerkt',
    sending: 'Versand läuft',
    accepted: result.value?.transport === 'mailpit' ? 'In Mailpit bestätigt' : 'Von Postmark angenommen',
    uncertain: 'Versandstatus ungeklärt',
    rejected: 'Vom Versanddienst abgelehnt',
    blocked: 'Freigabe, Empfängerdaten oder Bewertung haben sich geändert',
}))
const providerLabels = {
    sent: 'Von Postmark versandt', delivered: 'Vom Empfängerserver angenommen',
    deferred: 'Zustellung verzögert', bounced: 'Unzustellbar',
}
function deliveryStatusLabel(delivery) {
    if (props.work.network_test && delivery?.postmark_status === 'queued') return 'Beim Versanddienst in Warteschlange'
    return providerLabels[delivery?.postmark_status] || deliveryLabels.value[delivery?.state]
}

function deliveryLabel(row) {
    const delivery = props.work.network_test ? row.delivery
        : scopeDeliveries.value.find(item => String(item.student_id) === String(row.student_id))
    return deliveryStatusLabel(delivery) || (props.work.network_test && row.eligible ? 'Noch nicht versendet' : row.status)
}

function deliveryTime(delivery) {
    if (!delivery) return '–'
    const timestamp = delivery.postmark_status ? delivery.postmark_event_at
        : delivery.state === 'accepted' ? delivery.accepted_at
            : ['queued', 'sending', 'blocked', 'rejected'].includes(delivery.state) ? delivery.updated_at : null
    return Number.isFinite(Date.parse(timestamp)) ? formatViennaDateTime(timestamp) : '–'
}

const statusText = computed(() => {
    if (scopeDeliveries.value.length) {
        const accepted = scopeDeliveries.value.filter(row => row.state === 'accepted').length
        const total = scopeDeliveries.value.length
        if (result.value?.transport === 'mailpit') {
            if (processing.value) return 'Versand läuft'
            if (uncertain.value) return 'Versandstatus ungeklärt. Bitte den Versandbeleg prüfen.'
            return `${accepted} von ${total} Nachrichten in Mailpit bestätigt.`
        }
        const sent = scopeDeliveries.value.filter(providerSent).length
        const deferred = scopeDeliveries.value.filter(row => row.postmark_status === 'deferred').length
        const bounced = scopeDeliveries.value.filter(row => row.postmark_status === 'bounced').length
        const pending = accepted - sent - deferred - bounced
        const failed = scopeDeliveries.value.filter(row => ['rejected', 'blocked'].includes(row.state)).length
        return [sent ? `${sent} von ${total} Nachrichten von Postmark versandt.` : '',
            pending ? `${pending} von ${total} Nachrichten von Postmark angenommen.` : '',
            deferred ? `Zustellung bei ${deferred} von ${total} Nachrichten verzögert.` : '',
            bounced ? `${bounced} von ${total} Nachrichten unzustellbar.` : '',
            failed ? `Versand bei ${failed} von ${total} Nachrichten fehlgeschlagen.` : '',
            scopeDeliveries.value.some(row => ['queued', 'sending'].includes(row.state)) ? 'Versand läuft' : '',
            scopeDeliveries.value.some(row => row.state === 'uncertain') ? 'Versandstatus ungeklärt. Bitte den Versandbeleg prüfen.' : ''].filter(Boolean).join(' ')
    }
    return ''
})
const statusType = computed(() => scopeDeliveries.value.some(row => row.postmark_status === 'bounced' || ['rejected', 'blocked'].includes(row.state)) ? 'error'
    : scopeDeliveries.value.some(row => row.state === 'uncertain' || row.postmark_status === 'deferred') ? 'warning'
        : !hasEligible.value && scopeDeliveries.value.length && scopeDeliveries.value.every(row => result.value?.transport === 'mailpit' ? row.state === 'accepted' : providerSent(row)) ? 'success' : 'info')
const previewMessage = computed(() => result.value?.messages.find(message => message.student_id === example.value) || result.value?.messages[0])
const examples = computed(() => (result.value?.messages || []).map(message => ({ title: message.name, value: message.student_id })))
const dateInput = () => props.date ? { date: props.date } : {}
const loadDraft = () => axios.get(draft.url(props.work.id), { params: { ...dateInput(), review: 1 } })
const draftInput = () => ({ draft_id: result.value.draft_id, ...dateInput(), review: 1 })
const messageInput = () => ({ ...dateInput(), student_ids: [...selected.value], subject: subject.value, body: body.value })
const failureText = failure => Object.values(failure.response?.data?.errors || {}).flat().join(' ') || failure.response?.data?.message || failure.message || 'Die Benachrichtigung konnte nicht geladen werden.'

function acceptResponse(response) {
    const data = response.data.data
    if (String(data?.work_id) !== String(props.work.id) || String(data?.course_id) !== String(props.work.teaching_course_id)) {
        throw new Error('Die Nachricht gehört nicht zu dieser Arbeit.')
    }
    const eligibleIds = new Set(data.rows.filter(row => row.eligible).map(row => row.student_id))
    result.value = data
    selected.value = data.student_ids.filter(id => eligibleIds.has(id))
    subject.value = data.subject
    body.value = data.body
    dirty.value = false
    if (!data.messages.some(message => message.student_id === example.value)) {
        example.value = data.messages[0]?.student_id ?? null
    }
    const evidence = response.data.work?.result_mail_deliveries
    if (Array.isArray(evidence) && JSON.stringify(evidence) !== JSON.stringify(props.work.result_mail_deliveries || [])) {
        emit('saved', { ...props.work, result_mail_deliveries: evidence })
    }
}

async function request(action, background = false, refreshOnConflict = false) {
    if (busy.value || !opened.value) return
    clearTimeout(pollTimer)
    if (!background) busy.value = true
    error.value = ''
    const operation = ++sequence
    let conflict
    try {
        const response = await action()
        if (operation === sequence && opened.value) acceptResponse(response)
    } catch (failure) {
        if (operation === sequence && opened.value) {
            error.value = failureText(failure)
            if (refreshOnConflict && failure.response?.status === 409) {
                dirty.value = true
                conflict = error.value
            }
        }
    } finally {
        if (operation === sequence) {
            busy.value = false
            if (conflict) {
                await request(loadDraft)
                if (opened.value && !error.value) error.value = conflict
            } else schedulePolling()
        }
    }
}

function schedulePolling() {
    if (error.value || !opened.value) return
    if (processing.value) {
        pollTimer = setTimeout(() => request(loadDraft, true), 3000)
    } else if (manualPolls > 0 || (hasPostmarkEvidence.value && providerPolls < 20 && scopeDeliveries.value.some(row =>
        row.state === 'accepted' && row.postmark_status !== 'bounced' && Date.now() - Date.parse(row.accepted_at) < 15 * 60 * 1000))) {
        pollTimer = setTimeout(() => {
            if (dirty.value || confirmation.value) {
                schedulePolling()
                return
            }
            providerPolls++
            if (manualPolls > 0) manualPolls--
            request(loadDraft, true)
        }, manualPolls > 0 ? 2500 : 12000)
    }
}

function updatePreview() {
    clearTimeout(previewTimer)
    const operation = ++sequence
    dirty.value = true
    previewPending.value = false
    error.value = ''
    if (!subject.value.trim() || !selected.value.length) return
    previewPending.value = true
    previewTimer = setTimeout(async () => {
        try {
            const response = await axios.post(preview.url(props.work.id), messageInput())
            if (operation === sequence && opened.value) acceptResponse(response)
        } catch (failure) {
            if (operation === sequence && opened.value) error.value = failureText(failure)
        } finally {
            if (operation === sequence) previewPending.value = false
        }
    }, 350)
}

function openConfirmation() {
    if (!canConfirm.value || confirmation.value) return
    confirmation.value = {
        input: { ...messageInput(), previous_id: result.value.draft_id, preview_hash: result.value.preview_hash },
        recipients: result.value.messages,
    }
}

function confirmSend() {
    if (!confirmation.value || !canConfirm.value) return
    const { input } = confirmation.value
    confirmation.value = null
    request(() => axios.post(confirm.url(props.work.id), input), false, true)
}

function resume() {
    if (!result.value?.can_resume) return
    request(() => axios.post(sendNotification.url(props.work.id), draftInput()))
}

function checkReceipt() {
    request(() => axios.post(reconcile.url(props.work.id), draftInput()))
}

function checkPostmark() {
    manualPolls = 5
    request(async () => {
        await axios.post(refreshPostmark.url(props.work.id), dateInput())
        return loadDraft()
    })
}

function reset() {
    sequence++
    clearTimeout(pollTimer)
    clearTimeout(previewTimer)
    busy.value = false
    previewPending.value = false
    confirmation.value = null
    providerPolls = 0
    manualPolls = 0
    result.value = null
    example.value = null
}

watch(() => [opened.value, props.work.id, props.work.teaching_course_id, props.date], () => {
    reset()
    if (opened.value) request(loadDraft)
}, { immediate: true })
onBeforeUnmount(reset)
</script>

<style scoped>
.notification-envelope {
    display: grid;
    grid-template-columns: max-content minmax(0, 1fr);
    gap: 4px 14px;
    font-size: .875rem;
}
.notification-envelope dt { font-weight: 600; }
.notification-envelope dd { overflow-wrap: anywhere; }
.notification-html { display: block; width: 100%; height: 725px; border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)); margin-top: 10px; }

@media (max-width: 480px) {
    .notification-html { height: 1000px; }
}
</style>
