<template>
    <v-card variant="outlined" class="kv-webuntis pa-4" :aria-label="sectionLabels[section]">

        <div v-if="section === 'contacts'" class="d-flex align-start flex-wrap ga-3 mb-2">
            <v-select
                v-if="overview"
                :model-value="overview.class_name"
                :items="classOptions"
                item-title="label"
                item-value="value"
                label="Klasse"
                density="compact"
                variant="outlined"
                hide-details
                class="kv-webuntis__class"
                :disabled="loading || saving || importing || workflowRunning"
                @update:model-value="load" />
            <v-btn
                variant="outlined"
                class="text-none"
                prepend-icon="mdi-refresh"
                :loading="loading"
                :disabled="saving || importing"
                @click="refreshContacts">
                Elternkontakte aktualisieren
            </v-btn>
            <v-btn v-if="canOpenParentImport" variant="text" class="text-none" prepend-icon="mdi-import"
                :to="{ path: teachingAdministration.url(), query: { panel: 'import' } }">
                Import 116 öffnen
            </v-btn>
        </div>

        <p v-if="notice || (importStep && !loginDialogOpen)" class="mb-3" role="status">
            {{ importStep && !loginDialogOpen ? importStep : notice }}
        </p>
        <v-card v-if="workflow" variant="outlined" class="kv-webuntis__workflow mb-3 pa-4"
            aria-label="Abrufstatus" aria-live="polite">
            <p class="font-weight-medium">{{ workflowAction }}</p>
            <p v-if="workflow.message" class="mt-2" role="alert">{{ workflow.message }}</p>
        </v-card>
        <template v-if="section === 'overview'">
            <dl class="kv-webuntis__counts mb-4">
                <div><dt>Fehlzeiten</dt><dd>{{ overview ? sortedAbsences.length : '–' }}</dd></div>
                <div><dt>Nachrichten</dt><dd>{{ overview ? overview.archived_messages.length : '–' }}</dd></div>
                <div v-if="canShowEmails"><dt>E-Mails</dt><dd>{{ emailCount ?? '–' }}</dd></div>
                <div>
                    <dt>Prüfdatum</dt>
                    <dd class="kv-webuntis__check-date">
                        {{ checkDate ? formatMessageDate(checkDate) : '–' }}
                    </dd>
                    <small v-if="checkDate">Nachrichten und E-Mails ab diesem Zeitpunkt prüfen</small>
                </div>
            </dl>
            <v-btn color="primary" prepend-icon="mdi-refresh" class="text-none"
                :loading="(importing && !applyingDecisions) || workflowRunning" :disabled="loading || importing || !overview || saving || loginDialogOpen"
                @click="refreshAll">
                Neues herunterladen
            </v-btn>
            <v-btn v-if="overview?.can_queue_import" class="text-none ms-2" variant="outlined" prepend-icon="mdi-cloud-upload-outline"
                :loading="importing && applyingDecisions" :disabled="loading || importing || workflowRunning || saving || loginDialogOpen"
                @click="updateDecisions">
                Abwesenheiten aktualisieren
            </v-btn>
            <p v-if="lastDownloadAt" class="text-caption mt-2">Letzter Download gestartet {{ formatMessageDate(lastDownloadAt) }}</p>
            <section v-if="overview" class="mt-6" aria-label="Aktuelle Fehlzeiten mit Prüfergebnis">
                <h3 class="text-subtitle-1 font-weight-bold mb-2">Aktuelle Fehlzeiten</h3>
                <v-table v-if="sortedAbsences.length" density="compact" class="kv-webuntis__table">
                    <thead><tr><th>Kind</th><th>Klasse</th><th>Fehlzeit</th><th>Prüfergebnis</th><th>Entscheidung</th></tr></thead>
                    <tbody>
                        <tr v-for="absence in sortedAbsences" :key="absence.id">
                            <td>{{ absence.student_name }}</td>
                            <td>{{ absence.class_name }}</td>
                            <td>
                                {{ absenceDates(absence) }}<br>
                                {{ absence.starts_at ? `${absence.starts_at}–${absence.ends_at}` : 'Ganztägig' }}
                            </td>
                            <td class="py-2">
                                <v-chip size="small" :color="reviewColors[reviewStatus(absence)]">{{ reviewLabels[reviewStatus(absence)] }}</v-chip>
                                <p v-if="absence.decided_at" class="text-caption mt-1">Manuell entschieden {{ formatMessageDate(absence.decided_at) }}</p>
                                <p v-if="absence.webuntis_reason" class="text-body-2">{{ absence.webuntis_reason.label }}</p>
                                <p v-if="absence.webuntis_synced" class="text-caption">In WebUntis bestätigt</p>
                                <p v-if="absence.note" class="text-body-2">{{ absence.note }}</p>
                                <AbsenceEvidenceReview :review="absence.evidence_review" />
                            </td>
                            <td>
                                <v-btn size="small" variant="text" class="text-none"
                                    :disabled="saving || importing || workflowRunning"
                                    @click="openForm(absence, true)">Entscheiden</v-btn>
                            </td>
                        </tr>
                    </tbody>
                </v-table>
                <p v-else>Keine aktuellen Fehlzeiten in den KV-Klassen.</p>
            </section>
        </template>

        <template v-else-if="overview && !loading">
            <section v-if="section === 'contacts'" aria-label="Elternkontakte aus Import 116">
                <p class="mb-2">
                    {{ overview.students.length }} Schüler/innen aus Import 116.
                    <span v-if="missingEmailCount">Bei {{ missingEmailCount }} fehlt jede Eltern-E-Mail.</span>
                </p>
                <v-table v-if="overview.students.length" density="compact" class="kv-webuntis__table">
                    <thead>
                        <tr><th>Schüler/in</th><th>Elternkontakt</th><th>E-Mail</th></tr>
                    </thead>
                    <tbody>
                        <template v-for="student in overview.students" :key="student.id">
                            <tr v-if="!student.contacts.length">
                                <td>{{ student.name }}</td><td colspan="2">Kein Elternkontakt hinterlegt</td>
                            </tr>
                            <tr v-for="(contact, index) in student.contacts" :key="contact.role">
                                <td v-if="index === 0" :rowspan="student.contacts.length">{{ student.name }}</td>
                                <td>{{ contact.name || contact.role }}</td>
                                <td>{{ contact.email || 'E-Mail fehlt' }}</td>
                            </tr>
                        </template>
                    </tbody>
                </v-table>
                <p v-else>Keine Elternkontakte für diese Klasse im aktuellen Import 116.</p>
            </section>

            <section v-else-if="section === 'absences'" aria-label="Erledigte Fehlzeiten">
                <div class="d-flex flex-wrap ga-2 mb-3">
                    <v-btn
                        variant="outlined"
                        prepend-icon="mdi-plus"
                        class="text-none"
                        :disabled="importing || workflowRunning"
                        @click="createAbsence">
                        Fehlzeit erfassen
                    </v-btn>
                </div>
                <v-table v-if="completedAbsences.length" density="compact" class="kv-webuntis__table">
                    <thead>
                        <tr><th>Datum</th><th>Zeitraum</th><th>Klasse</th><th>Schüler/in</th><th>Status in Schooltool</th><th>Status in WebUntis</th><th>Eingelesen am</th><th>Eltern informiert</th><th>Prüfergebnis</th><th>Notiz</th><th>Aktion</th></tr>
                    </thead>
                    <tbody>
                        <tr v-for="absence in completedAbsences" :key="absence.id">
                            <td>{{ absenceDates(absence) }}</td>
                            <td>{{ absence.starts_at ? `${absence.starts_at}–${absence.ends_at}` : 'Ganztägig' }}</td>
                            <td>{{ absence.class_name }}</td>
                            <td>{{ absence.student_name }}</td>
                            <td>{{ reviewLabels[reviewStatus(absence)] }}</td>
                            <td>{{ absence.webuntis_open === null ? '–' : statusLabels[absence.webuntis_status] || 'Nicht bestätigt' }}</td>
                            <td>{{ absence.webuntis_imported_at ? formatMessageDate(absence.webuntis_imported_at) : '–' }}</td>
                            <td>{{ parentNotificationLabel(absence.webuntis_parent_notification) }}</td>
                            <td>
                                <AbsenceEvidenceReview v-if="absence.evidence_review" :review="absence.evidence_review" />
                                <span v-else>–</span>
                            </td>
                            <td>{{ absence.note || '–' }}</td>
                            <td>
                                <div class="d-flex flex-wrap">
                                    <v-btn size="small" variant="text" class="text-none" :disabled="importing" @click="openForm(absence)">Bearbeiten</v-btn>
                                    <v-btn
                                        v-if="absence.webuntis_open === null"
                                        size="small"
                                        variant="text"
                                        color="error"
                                        class="text-none"
                                        :disabled="importing"
                                        @click="confirmDeletion(absence)">
                                        Löschen
                                    </v-btn>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </v-table>
                <p v-else>Keine erledigten Fehlzeiten in den KV-Klassen.</p>
            </section>

            <section v-else-if="section === 'messages'" aria-label="Gespeicherte WebUntis-Nachrichten">
                <p v-if="overview.inbox_status?.checked_at" class="mb-2">
                    Letzter Abruf am {{ formatMessageDate(overview.inbox_status.checked_at) }}.
                </p>
                <v-table v-if="overview.archived_messages.length" density="compact" class="kv-webuntis__table">
                    <thead><tr><th>Eingang</th><th>Klasse</th><th>Absender</th><th>Betreff</th></tr></thead>
                    <tbody>
                        <tr v-for="message in overview.archived_messages" :key="message.id">
                            <td>{{ formatMessageDate(message.sent_at) }}</td>
                            <td>{{ message.class_name }}</td>
                            <td>{{ message.sender || '–' }}</td>
                            <td>{{ message.subject || '(Ohne Betreff)' }}</td>
                        </tr>
                    </tbody>
                </v-table>
                <p v-else>Keine gespeicherten WebUntis-Nachrichten.</p>
            </section>
        </template>

        <v-dialog v-model="dialogOpen" max-width="620" :persistent="saving">
            <v-card v-if="form && overview" :title="deciding ? 'Fehlzeit entscheiden' : form.id ? 'Fehlzeit bearbeiten' : 'Fehlzeit erfassen'">
                <form @submit.prevent="save">
                    <v-card-text>
                        <p v-if="form.id" class="mb-3">{{ form.student_name }}</p>
                        <v-select
                            v-if="!form.id && overview.head_classes.length > 1"
                            :model-value="overview.class_name"
                            :items="overview.head_classes"
                            label="Klasse"
                            :disabled="saving || loading"
                            @update:model-value="changeEntryClass" />
                        <v-select
                            v-if="!form.id"
                            v-model="form.student_id"
                            label="Schüler/in"
                            :items="overview.students"
                            item-title="name"
                            item-value="id"
                            :error-messages="errors.student_id"
                            :disabled="saving" />
                        <p v-if="deciding || form.webuntis_open !== null" class="mb-3">
                            {{ absenceDates(form) }}<span v-if="form.webuntis_open !== null"> · WebUntis</span>
                        </p>
                        <template v-else>
                            <v-text-field
                                v-model="form.absence_date"
                                type="date"
                                label="Datum"
                                required
                                :min="overview.schoolyear.from"
                                :max="overview.schoolyear.until"
                                :error-messages="errors.absence_date"
                                :disabled="saving" />
                            <v-checkbox v-model="form.all_day" label="Ganztägig" hide-details class="mb-2" :disabled="saving" />
                            <div v-if="!form.all_day" class="d-flex flex-wrap ga-2">
                                <v-text-field v-model="form.starts_at" label="Von" type="time" required :disabled="saving" :error-messages="errors.starts_at" />
                                <v-text-field v-model="form.ends_at" label="Bis" type="time" required :disabled="saving" :error-messages="errors.ends_at" />
                            </div>
                        </template>
                        <v-select v-model="form.status" label="Status" :items="deciding ? decisionOptions : statusOptions" :disabled="saving" />
                        <template v-if="deciding">
                            <v-select v-model="form.webuntis_reason_id" label="WebUntis-Kategorie" :items="overview.webuntis_reasons"
                                item-title="label" item-value="id" :disabled="saving || !overview.webuntis_reasons?.length"
                                :error-messages="errors.webuntis_reason_id" />
                            <p v-if="!overview.webuntis_reasons?.length" class="text-body-2 mb-3">
                                Starte „Neues herunterladen“, um die WebUntis-Kategorien zu laden.
                            </p>
                            <p class="text-caption mb-3">Die Entscheidung wird in Schooltool gespeichert.</p>
                        </template>
                        <v-textarea v-model="form.note" label="Notiz (optional)" rows="2" maxlength="500" :disabled="saving" :error-messages="errors.note" />
                        <p v-if="formError" role="alert">{{ formError }}</p>
                    </v-card-text>
                    <v-card-actions>
                        <v-btn class="text-none" :disabled="saving" @click="dialogOpen = false">Abbrechen</v-btn>
                        <v-spacer />
                        <v-btn class="text-none" color="primary" variant="flat" type="submit" :loading="saving"
                            :disabled="conflict || (deciding && (!form.status || !form.webuntis_reason_id))">Speichern</v-btn>
                    </v-card-actions>
                </form>
            </v-card>
        </v-dialog>
        <v-dialog v-model="loginDialogOpen" max-width="560" :persistent="loginPending || importing">
            <v-card title="Bei WebUntis anmelden">
                <v-card-text>
                    <p v-if="importStep" class="mb-3" role="status">{{ importStep }}</p>
                    <WebUntisCredentialsForm
                        v-if="loginChallenge"
                        :pending="loginPending || importing"
                        :error="loginError"
                        @submit="submitWebUntisLogin" />
                </v-card-text>
                <v-card-actions>
                    <v-spacer />
                    <v-btn class="text-none" :disabled="loginPending || importing" @click="loginDialogOpen = false">Abbrechen</v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>
        <v-dialog v-model="deleteDialogOpen" max-width="480" :persistent="saving">
            <v-card v-if="pendingDeletion" title="Fehlzeit löschen?">
                <v-card-text>
                    <p>{{ pendingDeletion.student_name }} · {{ absenceDates(pendingDeletion) }}</p>
                    <p v-if="deleteError" class="mt-2" role="alert">{{ deleteError }}</p>
                </v-card-text>
                <v-card-actions>
                    <v-spacer />
                    <v-btn class="text-none" :disabled="saving" @click="deleteDialogOpen = false">Abbrechen</v-btn>
                    <v-btn color="error" variant="flat" class="text-none" :loading="saving" @click="deleteAbsence">Fehlzeit löschen</v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>
    </v-card>
</template>

<script setup>
import axios from 'axios'
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { destroy, importOpen, index, store, update, workflowStatus } from '@/actions/App/Http/Controllers/Admin/WebUntisClassAdministrationController'
import { applicationDate, parseLocalDate } from '@/helpers/date'
import { createWebUntisLoginEncryptor } from '@/helpers/webUntisLoginEncryption'
import WebUntisCredentialsForm from '@/pages/admin/components/WebUntisCredentialsForm.vue'
import AbsenceEvidenceReview from '@/pages/admin/settings/components/AbsenceEvidenceReview.vue'
import { administration as teachingAdministration } from '@/routes/admin/teaching'

defineProps({
    section: { type: String, default: 'overview' },
    emailCount: { type: Number, default: null },
    canShowEmails: Boolean,
    canOpenParentImport: Boolean,
})
const emit = defineEmits(['refreshed'])
const sectionLabels = {
    overview: 'Verwaltungsübersicht',
    contacts: 'Elternkontakte',
    absences: 'Erledigte Fehlzeiten',
    messages: 'WebUntis-Nachrichten',
}
const statusLabels = { open: 'Offen', excused: 'Entschuldigt', unexcused: 'Unentschuldigt' }
const statusOptions = Object.entries(statusLabels).map(([value, title]) => ({ value, title }))
const decisionOptions = statusOptions.filter(({ value }) => value !== 'open')
const reviewLabels = { ...statusLabels, unclear: 'Unklar' }
const reviewColors = { excused: 'success', unclear: 'warning', unexcused: 'error' }
const dateFormatter = new Intl.DateTimeFormat('de-AT', { day: '2-digit', month: '2-digit', year: 'numeric' })
const messageDateFormatter = new Intl.DateTimeFormat('de-AT', {
    dateStyle: 'medium', timeStyle: 'short', timeZone: 'Europe/Vienna',
})
const overview = ref(null)
const checkDate = computed(() => overview.value?.review_date)
const lastDownloadAt = ref(null)
const loading = ref(false)
const saving = ref(false)
const importing = ref(false)
const applyingDecisions = ref(false)
const importStep = ref('')
const importSteps = {
    prepare: 'Klasse und Schuljahr werden geprüft …',
    browser: 'Der WebUntis-Browser wird gestartet …',
    connect: 'WebUntis wird geöffnet und die Anmeldung geprüft …',
    login: 'Die Anmeldung bei WebUntis wird verarbeitet …',
    report: 'Klasse und Zeitraum werden im WebUntis-Bericht eingestellt …',
    download: 'Der Bericht mit den offenen Fehlzeiten wird heruntergeladen …',
    inbox: 'Der WebUntis-Posteingang wird geprüft …',
    decisions: 'Gespeicherte Entscheidungen werden in WebUntis abgeglichen …',
    validate: 'Der Fehlzeitenbericht wird geprüft …',
    save: 'Die Fehlzeiten werden zugeordnet und gespeichert …',
    webuntis_access_ok: 'WebUntis-Zugang geprüft.',
    outlook_prepare: 'Outlook-Postfächer und Suchzeitraum werden ermittelt …',
    outlook_contacts: 'Elternkontakte für die E-Mail-Suche werden ermittelt …',
    outlook_search: 'Die Outlook-Postfächer werden parallel durchsucht …',
    outlook_review: 'Outlook-Treffer werden den Fehlzeiten zugeordnet …',
    outlook_save: 'Passende E-Mails werden gespeichert …',
}
const workflowLabels = {
    queued: 'WebUntis-Zugang geprüft. Der Abruf startet im Hintergrund.',
    webuntis: 'Offene Fehlzeiten werden aus WebUntis übernommen …',
    outlook: 'Outlook wird nach E-Mails zu offenen Fehlzeiten durchsucht …',
    done: 'Hintergrundauftrag beendet.',
    failed: 'Hintergrundauftrag abgebrochen.',
}
const workflow = ref(null)
const workflowRunning = computed(() => ['queued', 'webuntis', 'outlook'].includes(workflow.value?.stage))
const workflowAction = computed(() => {
    const state = workflow.value
    const currentAction = importSteps[state?.action]
    if (state?.stage === 'failed' && currentAction) {
        return `Hintergrundauftrag abgebrochen bei: ${currentAction}`
    }
    const label = currentAction ?? workflowLabels[state?.stage]

    return state?.active_class ? `Klasse ${state.active_class} · ${label}` : label
})
const refreshAllClasses = ref(false)
const loginDialogOpen = ref(false)
const loginChallenge = ref(null)
const loginPending = ref(false)
const loginError = ref('')
const encryptText = createWebUntisLoginEncryptor()
const dialogOpen = ref(false)
const deciding = ref(false)
const deleteDialogOpen = ref(false)
const pendingDeletion = ref(null)
const deleteError = ref('')
const form = ref(null)
const notice = ref('')
const errors = ref({})
const formError = ref('')
const conflict = ref(false)
let loadRequest
let workflowTimer
const lifetime = new AbortController()

const classOptions = computed(() => (overview.value?.contact_classes ?? []).map((value) => ({
    value,
    label: overview.value.head_classes.includes(value) ? `${value} · KV` : value,
})))
const canManageAbsences = computed(() => overview.value?.head_classes.includes(overview.value?.class_name) ?? false)
const missingEmailCount = computed(() => overview.value?.students.filter((student) => !student.contacts.some((contact) => contact.email)).length ?? 0)
function compareAbsences(a, b) {
    return (
        b.absence_date.localeCompare(a.absence_date)
        || (a.starts_at ?? '').localeCompare(b.starts_at ?? '')
        || a.student_name.localeCompare(b.student_name, 'de')
    )
}
const sortedAbsences = computed(() => [...(overview.value?.current_absences ?? [])].sort(compareAbsences))
const completedAbsences = computed(() => [...(overview.value?.completed_absences ?? [])].sort(compareAbsences))
function reviewStatus(absence) {
    return absence.review_status ?? (absence.status === 'open' ? 'unclear' : absence.status)
}

function absenceDates(absence) {
    const start = dateFormatter.format(parseLocalDate(absence.absence_date))
    if (!absence.ends_on || absence.ends_on === absence.absence_date) return start
    return `${start} – ${dateFormatter.format(parseLocalDate(absence.ends_on))}`
}

function formatMessageDate(date) {
    return messageDateFormatter.format(new Date(date))
}

function parentNotificationLabel(notification) {
    if (!notification) return '-'
    if (!notification.notified) return 'Nein'
    if (!notification.at) return 'Ja'
    return notification.at.length === 10
        ? dateFormatter.format(parseLocalDate(notification.at))
        : formatMessageDate(notification.at)
}

async function load(className) {
    loadRequest?.abort()
    const request = new AbortController()
    loadRequest = request
    loading.value = true
    notice.value = ''

    try {
        const query = className ? { class_name: className } : {}
        const { data } = await axios.get(index.url({ query }), { signal: request.signal })
        if (loadRequest !== request) return
        overview.value = data
        lastDownloadAt.value = data.last_download_at ?? null
    } catch (error) {
        if (axios.isCancel(error) || loadRequest !== request) return
        overview.value = null
        notice.value = 'Die Klassenübersicht konnte nicht geladen werden. Prüfe deinen Zugang und das ausgewählte Schuljahr.'
    } finally {
        if (loadRequest === request) loading.value = false
    }
}

async function refreshContacts() {
    await load(overview.value?.class_name)
    if (overview.value) notice.value = 'Elternkontakte aus Import 116 neu geladen.'
}

async function refreshAll() {
    if (!overview.value || importing.value || workflowRunning.value || loading.value) return
    applyingDecisions.value = false
    workflow.value = null
    refreshAllClasses.value = true
    if (overview.value.can_import) {
        await loadFromWebUntis(null, true)
    } else {
        await load(overview.value.class_name)
        emit('refreshed')
        notice.value = 'Gespeicherte Stände neu geladen.'
    }
}

async function updateDecisions() {
    if (!overview.value?.can_queue_import || importing.value || workflowRunning.value || saving.value) return
    applyingDecisions.value = true
    refreshAllClasses.value = true
    await loadFromWebUntis()
}

async function streamWebUntisImport(request) {
    const { data: stream, headers, status } = await axios.post(importOpen.url(), request, {
        adapter: 'fetch',
        responseType: 'stream',
        headers: { Accept: 'application/json, application/x-ndjson' },
        signal: lifetime.signal,
        timeout: 400000,
        validateStatus: () => true,
    })
    if (status >= 400 || !headers['content-type']?.includes('application/x-ndjson')) {
        const result = await new Response(stream).json()
        if (status >= 400) throw new Error(result.message)
        return result
    }

    const reader = stream.pipeThrough(new TextDecoderStream()).getReader()
    let pending = ''
    try {
        while (true) {
            const { value, done } = await reader.read()
            if (done) break
            const lines = (pending + value).split('\n')
            pending = lines.pop()
            for (const line of lines) {
                if (!line.trim()) continue
                const { type, data } = JSON.parse(line)
                if (type === 'progress' && importSteps[data.step]) importStep.value = importSteps[data.step]
                if (type === 'error') throw new Error(data.message)
                if (type === 'result') return data
            }
        }
        throw new Error('Die Verbindung wurde vor der WebUntis-Rückmeldung unterbrochen.')
    } finally {
        await reader.cancel().catch(() => {})
        reader.releaseLock()
    }
}

async function monitorWorkflow() {
    if (lifetime.signal.aborted) return
    clearTimeout(workflowTimer)
    try {
        const { data } = await axios.get(workflowStatus.url(), { signal: lifetime.signal })
        const wasRunning = workflowRunning.value
        const outlookStarted = workflow.value?.stage !== 'outlook' && data.workflow?.stage === 'outlook'
        workflow.value = data.workflow
        if (workflowRunning.value) {
            workflowTimer = setTimeout(monitorWorkflow, 1000)
        }
        if (outlookStarted || (wasRunning && !workflowRunning.value)) {
            await load(overview.value?.class_name)
            emit('refreshed')
        }
    } catch (error) {
        if (!lifetime.signal.aborted && workflowRunning.value) {
            workflowTimer = setTimeout(monitorWorkflow, 4000)
        }
    }
}

async function loadFromWebUntis(login = null, downloadStarted = false) {
    if (!overview.value || (!refreshAllClasses.value && !canManageAbsences.value)
        || importing.value || saving.value || workflowRunning.value) return
    importing.value = true
    notice.value = ''
    importStep.value = applyingDecisions.value ? importSteps.decisions : 'Der WebUntis-Abruf wird gestartet …'
    const className = refreshAllClasses.value ? overview.value.head_classes[0] : overview.value.class_name
    try {
        const request = {
            class_name: className,
            queued: !applyingDecisions.value && overview.value.can_queue_import === true,
            all_classes: refreshAllClasses.value,
            ...(downloadStarted ? { download_started: true } : {}),
            ...(applyingDecisions.value ? { apply_decisions: true } : {}),
            ...(login ? { login } : {}),
        }
        const data = await streamWebUntisImport(request)
        if (data.last_download_at) lastDownloadAt.value = data.last_download_at
        if (data.login) {
            loginChallenge.value = data.login
            loginError.value = login ? data.message : ''
            loginDialogOpen.value = true
            notice.value = 'Für diese Aktion ist eine WebUntis-Anmeldung erforderlich.'
            return
        }
        loginDialogOpen.value = false
        loginChallenge.value = null
        if ((data.workflow || data.access_failed) && !overview.value?.webuntis_reasons?.length) {
            await load(overview.value?.class_name)
        }
        if (data.workflow) {
            workflow.value = data.workflow
            void monitorWorkflow()
            return
        }
        if (data.access_failed) {
            notice.value = data.message
            return
        }
        if (applyingDecisions.value) {
            await load(overview.value?.class_name)
            notice.value = data.remaining > 0
                ? `${data.confirmed} in WebUntis bestätigt. ${data.remaining} konnten noch nicht bestätigt werden.`
                : data.confirmed > 0
                    ? `${data.confirmed} in WebUntis bestätigt. Erledigte Fehlzeiten aktualisiert.`
                    : 'Keine ausstehenden WebUntis-Entscheidungen.'
            return
        }
        importStep.value = 'Die Klassenübersicht wird aktualisiert …'
        await load(overview.value.class_name)
        emit('refreshed')
        if (overview.value) {
            const result = data.found === 0 ? 'Keine zugeordneten offenen Fehlzeiten gefunden.'
                : `Offene Fehlzeiten in WebUntis: ${data.found}. Neu gespeichert: ${data.added}.`
            notice.value = data.unmatched > 0
                ? `${result} Ohne eindeutige Zuordnung in Import 116: ${data.unmatched}.`
                : result
            if (!data.inbox_checked) notice.value += ' Der WebUntis-Posteingang konnte nicht geprüft werden.'
        }
    } catch (error) {
        if (!lifetime.signal.aborted) {
            if (downloadStarted) await load(overview.value?.class_name)
            notice.value = error.message && !axios.isAxiosError(error) && !(error instanceof SyntaxError)
                ? error.message
                : applyingDecisions.value ? 'Die WebUntis-Aktualisierung konnte nicht bestätigt werden.'
                    : 'Die offenen Fehlzeiten konnten nicht aus WebUntis geladen werden.'
            if (loginDialogOpen.value) loginError.value = notice.value
        }
    } finally {
        importing.value = false
        importStep.value = ''
    }
}

async function createAbsence() {
    if (!canManageAbsences.value) await load(overview.value.head_classes[0])
    if (canManageAbsences.value) openForm()
}

async function changeEntryClass(className) {
    form.value.student_id = null
    await load(className)
}

async function submitWebUntisLogin({ username, password }) {
    if (!loginChallenge.value || loginPending.value) return
    const { id, key } = loginChallenge.value
    loginPending.value = true
    loginError.value = ''
    importStep.value = 'Die Anmeldung wird vorbereitet …'
    try {
        const [encryptedUsername, encryptedPassword] = await Promise.all([
            encryptText(username, key), encryptText(password, key),
        ])
        await loadFromWebUntis({ id, encryptedUsername, encryptedPassword })
    } catch {
        loginError.value = 'Die WebUntis-Anmeldung konnte nicht vorbereitet werden. Bitte versuche es erneut.'
    } finally {
        loginPending.value = false
        importStep.value = ''
    }
}

function openForm(absence = null, decision = false) {
    deciding.value = decision
    errors.value = {}
    formError.value = ''
    conflict.value = false
    const today = applicationDate()
    const { from, until } = overview.value.schoolyear
    const withinSchoolyear = (!from || today >= from) && (!until || today <= until)
    form.value = absence ? { ...absence, all_day: !absence.starts_at } : {
        student_id: null,
        request_id: crypto.randomUUID(),
        absence_date: withinSchoolyear ? today : '',
        all_day: true,
        webuntis_open: null,
        starts_at: null,
        ends_at: null,
        status: 'open',
        note: '',
    }
    if (decision) {
        form.value.status = absence.status === 'open' ? null : absence.status
        form.value.webuntis_reason_id = absence.webuntis_reason?.id ?? null
    }
    dialogOpen.value = true
}

async function save() {
    if (saving.value || conflict.value || !form.value || (!form.value.id && !canManageAbsences.value)) return
    const { id, version, student_id, request_id, absence_date, all_day, starts_at, ends_at, status, note, webuntis_reason_id } = form.value
    if (deciding.value && (!status || !webuntis_reason_id)) return
    const values = { absence_date, starts_at: all_day ? null : starts_at, ends_at: all_day ? null : ends_at, status, note }
    saving.value = true
    errors.value = {}
    formError.value = ''

    try {
        if (id) {
            await axios.put(update.url(id), {
                ...values,
                version,
                ...(deciding.value ? { webuntis_reason_id } : {}),
            }, { signal: lifetime.signal })
        } else {
            await axios.post(store.url(), { ...values, student_id, request_id }, { signal: lifetime.signal })
        }
        dialogOpen.value = false
        await load(overview.value?.class_name)
        if (overview.value) notice.value = 'Fehlzeit gespeichert.'
    } catch (error) {
        if (axios.isCancel(error)) return
        const statusCode = error.response?.status
        if (statusCode === 422) errors.value = error.response.data.errors ?? {}
        conflict.value = statusCode === 409
        formError.value = conflict.value
            ? 'Die Fehlzeit wurde inzwischen geändert. Schließe den Dialog und aktualisiere die Übersicht.'
            : 'Die Fehlzeit konnte nicht gespeichert werden. Prüfe die Eingaben und deinen Zugang.'
    } finally {
        saving.value = false
    }
}

function confirmDeletion(absence) {
    pendingDeletion.value = absence
    deleteError.value = ''
    deleteDialogOpen.value = true
}

async function deleteAbsence() {
    if (saving.value || !pendingDeletion.value) return
    const { id, version } = pendingDeletion.value
    saving.value = true
    deleteError.value = ''
    try {
        await axios.delete(destroy.url(id), { data: { version }, signal: lifetime.signal })
        deleteDialogOpen.value = false
        await load(overview.value?.class_name)
        if (overview.value) notice.value = 'Fehlzeit gelöscht.'
    } catch (error) {
        if (axios.isCancel(error)) return
        deleteError.value = [404, 409].includes(error.response?.status)
            ? 'Die Fehlzeit hat sich geändert. Schließe den Dialog und aktualisiere die Übersicht.'
            : 'Die Fehlzeit konnte nicht gelöscht werden.'
    } finally {
        saving.value = false
    }
}

onMounted(async () => {
    await load()
    if (overview.value?.can_queue_import) await monitorWorkflow()
})
onBeforeUnmount(() => {
    clearTimeout(workflowTimer)
    loadRequest?.abort()
    lifetime.abort()
})
</script>

<style scoped>
.kv-webuntis {
    background: var(--v4-card, var(--admin-page-surface));
    border-color: var(--v4-line, var(--admin-page-border));
    border-radius: 12px;
}

.kv-webuntis__workflow {
    border-color: var(--v4-line, var(--admin-page-border));
    border-radius: 8px;
}

.kv-webuntis__class {
    flex: 0 1 270px;
    min-width: 180px;
}

.kv-webuntis__table :is(th, td) {
    overflow-wrap: anywhere;
}

.kv-webuntis__counts {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(9rem, 1fr));
    gap: 12px;
}

.kv-webuntis__counts > div {
    padding: 14px 18px;
    border: 1px solid var(--v4-line, var(--admin-page-border));
    border-radius: 8px;
    background: var(--v4-teaching-tint, var(--admin-page-surface));
}

.kv-webuntis__counts dd {
    margin: 0;
    font-size: 1.8rem;
    font-weight: 650;
    font-variant-numeric: tabular-nums;
}

.kv-webuntis__counts .kv-webuntis__check-date {
    font-size: 1.15rem;
}
</style>
