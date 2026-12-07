<template>
    <v-dialog v-model="opened" max-width="790" scrollable>
        <v-card>
            <v-card-title class="text-wrap">{{ historical ? 'Frühere Aufgabenmails' : 'Portal-Benachrichtigung' }} · {{ work.title }}</v-card-title>
            <v-card-text aria-live="polite">
                <v-select v-if="dates.length > 1 && (historical || !date)" v-model="selectedDate" :items="dateOptions" label="Durchführungstermin"
                    :disabled="busy" density="compact" @update:model-value="load" />
                <v-alert v-if="error" type="error" variant="tonal" class="mb-3">{{ error }}</v-alert>
                <v-btn v-if="error && !loaded" variant="tonal" :disabled="busy" @click="load()">Erneut laden</v-btn>
                <p v-if="busy && !preview && !loaded" role="status">Gespeicherte Vorbereitung wird geladen …</p>
                <template v-if="loaded && !preview && canPrepare">
                    <v-select v-if="local && !work.local_task_copy" v-model="transport" :items="transportOptions" label="Versandweg" density="compact" hide-details />
                    <p class="my-3">Die Vorschau zeigt die persönliche Benachrichtigung für die freigeschalteten Schüler:innen.</p>
                    <v-btn color="primary" :loading="busy" @click="prepare">Benachrichtigung vorbereiten</v-btn>
                </template>
                <p v-else-if="loaded && !preview">Für diesen Termin ist kein Versand gespeichert.</p>
                <template v-if="preview">
                    <v-alert v-if="preview.unavailable" type="warning" variant="tonal" class="mb-3">{{ preview.unavailable }}</v-alert>
                    <p class="text-subtitle-1 font-weight-bold">{{ batch.withdrawn_at ? 'Versand gestoppt' : states[batch.state] }}</p>
                    <p class="text-body-2 mb-4">{{ transportLabel }} · {{ acceptedCount }} von {{ batch.recipients.length }} {{ batch.transport === 'mailpit' ? 'im lokalen Testpostfach' : 'vom Versanddienst angenommen' }}</p>
                    <dl class="mail-addresses">
                        <dt>Absender</dt><dd>{{ preview.from }}</dd>
                        <dt>Antwort an</dt><dd>{{ preview.reply_to }}</dd>
                        <dt>Anhänge</dt><dd>
                            <a v-for="(name, index) in preview.attachments" :key="index" class="d-block"
                               :href="mail.attachment.url({ course_work: work.id, batch: batch.id, index }, { query: { date: slot || undefined } })" download>{{ name }}</a>
                            <span v-if="!preview.attachments.length">Keine</span>
                        </dd>
                    </dl>
                    <v-select v-model="selected" :items="recipients" label="Persönliche Nachricht" class="mt-4" density="compact" hide-details />
                    <template v-if="message">
                        <p class="mt-3"><strong>{{ message.subject }}</strong></p>
                        <p v-if="currentRow?.error" class="text-body-2 text-error my-2">{{ currentRow.error }}</p>
                        <iframe :srcdoc="message.html" sandbox="" referrerpolicy="no-referrer" class="mail-preview" title="Persönliche E-Mail-Vorschau" />
                        <details><summary>Klartext anzeigen</summary><p class="mail-text">{{ message.text }}</p></details>
                    </template>
                    <v-alert v-if="!error && preview.send_block && !batch.withdrawn_at" type="warning" variant="tonal" class="mt-4">
                        {{ preview.send_block }}
                    </v-alert>
                    <div class="d-flex ga-2 flex-wrap mt-5">
                        <v-btn v-if="canPrepare && !preview.unavailable && !preview.send_block && !batch.withdrawn_at && canSend"
                            color="primary" min-height="44" :disabled="busy || disabled" @click="act('send')">
                            {{ sendLabel }}
                        </v-btn>
                        <v-btn v-if="(preview.send_block || error) && !batch.withdrawn_at" min-height="44" variant="tonal" :disabled="busy"
                            @click="load()">Versandstatus aktualisieren</v-btn>
                        <v-btn v-if="batch.state === 'uncertain'" min-height="44" variant="tonal" :disabled="busy" @click="act('reconcile')">Versandbelege prüfen</v-btn>
                        <template v-if="canPrepare">
                            <v-btn v-if="canDiscard && !batch.withdrawn_at" min-height="44" variant="text" :disabled="busy || disabled"
                                @click="act('discard')">Entwürfe verwerfen</v-btn>
                            <v-btn v-else-if="!batch.withdrawn_at" min-height="44" variant="tonal" :disabled="busy || disabled"
                                @click="act('withdraw')">Versand stoppen</v-btn>
                            <v-btn v-else-if="!unclear" min-height="44" variant="text" :disabled="busy || disabled" @click="prepare">Neue Fassung vorbereiten</v-btn>
                        </template>
                    </div>
                </template>
            </v-card-text>
            <v-card-actions class="flex-wrap">
                <v-spacer />
                <v-btn variant="text" min-height="44" @click="close">Schließen</v-btn>
            </v-card-actions>
        </v-card>
    </v-dialog>
</template>

<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import * as mail from '@/actions/App/Http/Controllers/Admin/Teaching/WorkAssignmentMailController'

const props = defineProps({ work: { type: Object, required: true }, date: { type: String, default: '' }, disabled: Boolean, released: Boolean })
const emit = defineEmits(['saved'])
const opened = ref(false)
const loaded = ref(false)
const busy = ref(false)
const local = ref(false)
const error = ref('')
const preview = ref(null)
const selected = ref('')
const historical = ref(false)
const selectedDate = ref('')
const transport = ref('postmark')
const transportOptions = [{ title: 'Lokales Testpostfach (Mailpit)', value: 'mailpit' }, { title: 'Tatsächlicher Versand (Postmark)', value: 'postmark' }]
const states = { draft: 'Vorbereitet', already_sent: 'Identische Fassung bereits angenommen', queued: 'In der Warteschlange', sending: 'Versand läuft', accepted: 'Angenommen',
    sent: 'Versand abgeschlossen', partial: 'Teilweise abgeschlossen', rejected: 'Abgelehnt', uncertain: 'Einlieferung ungeklärt' }
const dates = computed(() => {
    if (historical.value) return Object.keys(props.work.status?.assignment_mail?.batches || {}).sort()
    return [...new Set((props.work.groups || []).map(group => group.date || props.work.date_for_all_groups).filter(Boolean))].sort()
})
const dateOptions = computed(() => dates.value.map(value => ({ value, title: value === 'all' ? 'Ohne Termin' : value })))
const date = computed(() => props.date || '')
const slot = computed(() => {
    if (historical.value) return selectedDate.value === 'all' ? '' : selectedDate.value
    return date.value || selectedDate.value || props.work.date_for_all_groups || dates.value[0] || ''
})
const canPrepare = computed(() => !historical.value && props.released && !props.disabled)
const batch = computed(() => preview.value?.batch)
const acceptedCount = computed(() => batch.value?.recipients.filter(row => row.state === 'accepted').length || 0)
const alreadySent = computed(() => batch.value?.recipients.every(row => row.state === 'already_sent' || row.state === 'accepted'))
const sendLabel = computed(() => {
    if (alreadySent.value) return 'Bestätigten Versand übernehmen'
    return batch.value?.transport === 'mailpit' ? 'An lokales Testpostfach senden' : 'Benachrichtigung senden'
})
const recipients = computed(() => (batch.value?.recipients || []).map(row => ({
    title: (preview.value.messages[row.key]?.to || '') + ' · ' + states[row.state], value: row.key,
})))
const currentRow = computed(() => batch.value?.recipients.find(row => row.key === selected.value))
const message = computed(() => preview.value?.messages[selected.value])
const canSend = computed(() => batch.value?.recipients.some(row => row.state === 'already_sent'
    || ['draft', 'rejected'].includes(row.state)) && batch.value.state !== 'sending')
const canDiscard = computed(() => batch.value?.recipients.every(row => ['draft', 'already_sent', 'rejected'].includes(row.state)))
const unclear = computed(() => batch.value?.recipients.some(row => ['sending', 'queued', 'uncertain'].includes(row.state)))
const transportLabel = computed(() => batch.value?.transport === 'mailpit' ? 'Lokaler Testversand' : 'Postmark')
let sequence = 0
let timer = null
let source = null

function stop() {
    clearTimeout(timer)
    timer = null
    source?.abort()
    sequence++
    busy.value = false
}

async function request(call, announce = false, poll = false) {
    stop()
    const current = sequence
    source = new AbortController()
    busy.value = !poll
    if (!poll) error.value = ''
    try {
        const { data } = await call(source.signal)
        if (!opened.value || current !== sequence) return
        if (String(data.data?.id) !== String(props.work.id)) throw new Error('Die Arbeitszuordnung hat sich geändert.')
        if (!loaded.value) {
            local.value = data.local
            transport.value = data.local ? 'mailpit' : 'postmark'
        }
        loaded.value = true
        preview.value = data.preview
        if (!data.preview?.messages?.[selected.value]) selected.value = data.preview?.batch?.recipients[0]?.key || ''
        if (announce || poll) emit('saved', data.data)
    } catch (failure) {
        if (opened.value && current === sequence) {
            error.value = Object.values(failure.response?.data?.errors || {}).flat()[0] || failure.response?.data?.message || failure.message || 'Die E-Mails konnten nicht geladen werden.'
        }
    } finally {
        if (current === sequence) {
            busy.value = false
            if (opened.value && batch.value?.state === 'sending') timer = setTimeout(() => load(true), 2300)
        }
    }
}

function load(poll = false) {
    if (poll !== true) {
        preview.value = null
        loaded.value = false
    }
    return request(signal => axios.get(mail.show.url(props.work.id), { params: { date: slot.value || undefined, historical: historical.value ? 1 : undefined }, signal }), false, poll === true)
}
function open(showHistory = false) {
    if (!props.work.id) return
    historical.value = showHistory
    opened.value = true
    const preferredDate = date.value || props.work.date_for_all_groups
    selectedDate.value = dates.value.includes(preferredDate) ? preferredDate : dates.value[0] || ''
    loaded.value = false
    preview.value = null
    load()
}
function close() {
    opened.value = false
}
function prepare() {
    if (busy.value || !canPrepare.value) return
    return request(signal => axios.post(mail.prepare.url(props.work.id), { date: slot.value || null,
        transport: batch.value?.transport || transport.value, previous: batch.value?.id || null }, { signal, timeout: 120000 }), true)
}
function act(action) {
    if (busy.value || !batch.value || (action !== 'reconcile' && !canPrepare.value) || (action === 'send' && preview.value.send_block)) return
    return request(signal => axios.post(mail.act.url(props.work.id), {
        date: slot.value || null, batch_id: batch.value.id, action, confirmed: true,
        ...(historical.value ? { historical: true } : {}),
    }, { signal }), true)
}
watch(opened, value => { if (!value) stop() })
watch(() => [props.work.id, props.date], () => { opened.value = false; stop() })
onBeforeUnmount(stop)
defineExpose({ open })
</script>

<style scoped>
.mail-addresses { display: grid; grid-template-columns: max-content minmax(0, 1fr); gap: .3rem .9rem; font-size: .9rem; }
.mail-addresses dt { color: rgb(var(--v-theme-on-surface-variant)); }
.mail-addresses dd { margin: 0; overflow-wrap: anywhere; }
.mail-preview { width: 100%; height: min(53vh, 520px); min-height: 220px; border: 1px solid rgba(var(--v-theme-on-surface), .16); border-radius: 5px; margin: .6rem 0; }
.mail-text { white-space: pre-wrap; overflow-wrap: anywhere; margin: 8px 0; }
</style>
