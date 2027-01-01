<template>
    <v-card variant="outlined" class="kv-webuntis pa-4" aria-label="WebUntis-Klassenverwaltung">
        <h2 class="text-h6 mb-3">Einrichtung und Fehlzeiten</h2>

        <div class="d-flex align-start flex-wrap ga-3 mb-2">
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
                :disabled="loading || saving || importing"
                @update:model-value="load" />
            <v-btn
                variant="outlined"
                class="text-none"
                prepend-icon="mdi-refresh"
                :loading="loading"
                :disabled="saving || importing"
                @click="load(overview?.class_name)">
                Aktualisieren
            </v-btn>
        </div>

        <p v-if="notice" class="mb-3" role="status">{{ notice }}</p>
        <template v-if="overview && !loading">
            <div class="d-flex flex-wrap ga-2 my-3" aria-label="WebUntis-Verwaltung">
                <v-btn
                    class="text-none"
                    :variant="panel === 'contacts' ? 'tonal' : 'text'"
                    :aria-pressed="panel === 'contacts'"
                    @click="panel = 'contacts'">
                    Elternkontakte
                </v-btn>
                <v-btn
                    v-if="canManageAbsences"
                    class="text-none"
                    :variant="panel === 'absences' ? 'tonal' : 'text'"
                    :aria-pressed="panel === 'absences'"
                    @click="panel = 'absences'">
                    Fehlzeiten
                </v-btn>
            </div>

            <section v-if="panel === 'contacts'" aria-label="Elternkontakte aus Import 116">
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
            </section>

            <section v-else-if="canManageAbsences" aria-label="Fehlzeiten der KV-Klasse">
                <div class="d-flex flex-wrap ga-2 mb-3">
                    <v-btn
                        v-if="overview.can_import"
                        color="primary"
                        prepend-icon="mdi-download"
                        class="text-none"
                        :loading="importing"
                        :disabled="saving"
                        @click="loadFromWebUntis()">
                        Offene Fehlzeiten aus WebUntis laden
                    </v-btn>
                    <v-btn
                        variant="outlined"
                        prepend-icon="mdi-plus"
                        class="text-none"
                        :disabled="importing || !overview.students.length"
                        @click="openForm()">
                        Fehlzeit erfassen
                    </v-btn>
                </div>
                <section v-if="overview.inbox" class="mb-4" aria-label="Neue WebUntis-Meldungen">
                    <h3 class="text-subtitle-1 font-weight-bold">Neue WebUntis-Meldungen</h3>
                    <p v-if="overview.inbox.next_since" class="mb-2">
                        Nächster Posteingangsabgleich ab {{ formatMessageDate(overview.inbox.next_since) }}.
                    </p>
                    <p v-if="overview.inbox.checked_at" class="mb-2">
                        Posteingang geprüft am {{ formatMessageDate(overview.inbox.checked_at) }}. Zeitraum ab {{ formatMessageDate(overview.inbox.since) }}.
                    </p>
                    <v-table v-if="overview.inbox.messages.length" density="compact" class="kv-webuntis__table">
                        <thead>
                            <tr><th>Eingang</th><th>Absender</th><th>Betreff</th></tr>
                        </thead>
                        <tbody>
                            <tr v-for="message in overview.inbox.messages" :key="message.id">
                                <td>{{ formatMessageDate(message.sent_at) }}</td>
                                <td>{{ message.sender || '–' }}</td>
                                <td>{{ message.subject || '(Ohne Betreff)' }}</td>
                            </tr>
                        </tbody>
                    </v-table>
                    <p v-else-if="overview.inbox.checked_at">Keine neuen Meldungen im geprüften Zeitraum.</p>
                </section>
                <v-table v-if="sortedAbsences.length" density="compact" class="kv-webuntis__table">
                    <thead>
                        <tr><th>Datum</th><th>Zeitraum</th><th>Schüler/in</th><th>Status in Schooltool</th><th>Quelle</th><th>Notiz</th><th>Aktion</th></tr>
                    </thead>
                    <tbody>
                        <tr v-for="absence in sortedAbsences" :key="absence.id">
                            <td>{{ absenceDates(absence) }}</td>
                            <td>{{ absence.starts_at ? `${absence.starts_at}–${absence.ends_at}` : 'Ganztägig' }}</td>
                            <td>{{ absence.student_name }}</td>
                            <td>{{ statusLabels[absence.status] }}</td>
                            <td>{{ absence.webuntis_open === null ? 'Manuell' : absence.webuntis_open ? 'WebUntis · offen' : 'WebUntis · nicht mehr offen gemeldet' }}</td>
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
                <p v-else>Für diese Klasse sind noch keine Fehlzeiten in Schooltool erfasst.</p>
            </section>
        </template>

        <v-dialog v-model="dialogOpen" max-width="620" :persistent="saving">
            <v-card v-if="form" :title="form.id ? 'Fehlzeit bearbeiten' : 'Fehlzeit erfassen'">
                <form @submit.prevent="save">
                    <v-card-text>
                        <p v-if="form.id" class="mb-3">{{ form.student_name }}</p>
                        <v-select
                            v-else
                            v-model="form.student_id"
                            label="Schüler/in"
                            :items="overview.students"
                            item-title="name"
                            item-value="id"
                            :error-messages="errors.student_id"
                            :disabled="saving" />
                        <p v-if="form.webuntis_open !== null" class="mb-3">{{ absenceDates(form) }} · WebUntis</p>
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
                        <v-select v-model="form.status" label="Status" :items="statusOptions" :disabled="saving" />
                        <v-textarea v-model="form.note" label="Notiz (optional)" rows="2" maxlength="500" :disabled="saving" :error-messages="errors.note" />
                        <p v-if="formError" role="alert">{{ formError }}</p>
                    </v-card-text>
                    <v-card-actions>
                        <v-btn class="text-none" :disabled="saving" @click="dialogOpen = false">Abbrechen</v-btn>
                        <v-spacer />
                        <v-btn class="text-none" color="primary" variant="flat" type="submit" :loading="saving" :disabled="conflict">Speichern</v-btn>
                    </v-card-actions>
                </form>
            </v-card>
        </v-dialog>
        <v-dialog v-model="loginDialogOpen" max-width="560" :persistent="loginPending || importing">
            <v-card title="Bei WebUntis anmelden">
                <v-card-text>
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
import { destroy, importOpen, index, store, update } from '@/actions/App/Http/Controllers/Admin/WebUntisClassAdministrationController'
import { applicationDate, parseLocalDate } from '@/helpers/date'
import { createWebUntisLoginEncryptor } from '@/helpers/webUntisLoginEncryption'
import WebUntisCredentialsForm from '@/pages/admin/components/WebUntisCredentialsForm.vue'

const statusLabels = { open: 'Offen', excused: 'Entschuldigt', unexcused: 'Unentschuldigt' }
const statusOptions = Object.entries(statusLabels).map(([value, title]) => ({ value, title }))
const dateFormatter = new Intl.DateTimeFormat('de-AT', { day: '2-digit', month: '2-digit', year: 'numeric' })
const messageDateFormatter = new Intl.DateTimeFormat('de-AT', {
    dateStyle: 'medium', timeStyle: 'short', timeZone: 'Europe/Vienna',
})
const overview = ref(null)
const panel = ref('contacts')
const loading = ref(false)
const saving = ref(false)
const importing = ref(false)
const loginDialogOpen = ref(false)
const loginChallenge = ref(null)
const loginPending = ref(false)
const loginError = ref('')
const encryptText = createWebUntisLoginEncryptor()
const dialogOpen = ref(false)
const deleteDialogOpen = ref(false)
const pendingDeletion = ref(null)
const deleteError = ref('')
const form = ref(null)
const notice = ref('')
const errors = ref({})
const formError = ref('')
const conflict = ref(false)
let loadRequest
const lifetime = new AbortController()

const classOptions = computed(() => (overview.value?.contact_classes ?? []).map((value) => ({
    value,
    label: overview.value.head_classes.includes(value) ? `${value} · KV` : value,
})))
const canManageAbsences = computed(() => overview.value?.head_classes.includes(overview.value?.class_name) ?? false)
const missingEmailCount = computed(() => overview.value?.students.filter((student) => !student.contacts.some((contact) => contact.email)).length ?? 0)
const sortedAbsences = computed(() => [...(overview.value?.absences ?? [])].sort((a, b) => (
    b.absence_date.localeCompare(a.absence_date)
    || (a.starts_at ?? '').localeCompare(b.starts_at ?? '')
    || a.student_name.localeCompare(b.student_name, 'de')
)))

function absenceDates(absence) {
    const start = dateFormatter.format(parseLocalDate(absence.absence_date))
    if (!absence.ends_on || absence.ends_on === absence.absence_date) return start
    return `${start} – ${dateFormatter.format(parseLocalDate(absence.ends_on))}`
}

function formatMessageDate(date) {
    return messageDateFormatter.format(new Date(date))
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
        if (!canManageAbsences.value) panel.value = 'contacts'
    } catch (error) {
        if (axios.isCancel(error) || loadRequest !== request) return
        overview.value = null
        notice.value = 'Die Klassenübersicht konnte nicht geladen werden. Prüfe deinen Zugang und das ausgewählte Schuljahr.'
    } finally {
        if (loadRequest === request) loading.value = false
    }
}

async function loadFromWebUntis(login = null) {
    if (!canManageAbsences.value || importing.value || saving.value) return
    importing.value = true
    notice.value = 'WebUntis wird abgerufen …'
    const className = overview.value.class_name
    try {
        const request = { class_name: className, ...(login ? { login } : {}) }
        const { data } = await axios.post(importOpen.url(), request, { signal: lifetime.signal, timeout: 285000 })
        if (data.login) {
            loginChallenge.value = data.login
            loginError.value = login ? data.message : ''
            loginDialogOpen.value = true
            notice.value = 'Für den Abruf ist eine WebUntis-Anmeldung erforderlich.'
            return
        }
        loginDialogOpen.value = false
        loginChallenge.value = null
        await load(className)
        if (overview.value) {
            const result = data.found === 0 ? 'Keine zugeordneten offenen Fehlzeiten gefunden.'
                : `Offene Fehlzeiten in WebUntis: ${data.found}. Neu gespeichert: ${data.added}.`
            notice.value = data.unmatched > 0
                ? `${result} Ohne eindeutige Zuordnung in Import 116: ${data.unmatched}.`
                : result
            if (!data.inbox_checked) notice.value += ' Der WebUntis-Posteingang konnte nicht geprüft werden.'
        }
    } catch (error) {
        if (!axios.isCancel(error)) {
            notice.value = error.response?.data?.message || 'Die offenen Fehlzeiten konnten nicht aus WebUntis geladen werden.'
            if (loginDialogOpen.value) loginError.value = notice.value
        }
    } finally {
        importing.value = false
    }
}

async function submitWebUntisLogin({ username, password }) {
    if (!loginChallenge.value || loginPending.value) return
    const { id, key } = loginChallenge.value
    loginPending.value = true
    loginError.value = ''
    try {
        const [encryptedUsername, encryptedPassword] = await Promise.all([
            encryptText(username, key), encryptText(password, key),
        ])
        await loadFromWebUntis({ id, encryptedUsername, encryptedPassword })
    } catch {
        loginError.value = 'Die WebUntis-Anmeldung konnte nicht vorbereitet werden. Bitte versuche es erneut.'
    } finally {
        loginPending.value = false
    }
}

function openForm(absence = null) {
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
    dialogOpen.value = true
}

async function save() {
    if (saving.value || conflict.value || !form.value || !canManageAbsences.value) return
    const { id, version, student_id, request_id, absence_date, all_day, starts_at, ends_at, status, note } = form.value
    const values = { absence_date, starts_at: all_day ? null : starts_at, ends_at: all_day ? null : ends_at, status, note }
    saving.value = true
    errors.value = {}
    formError.value = ''

    try {
        const { data } = id
            ? await axios.put(update.url(id), { ...values, version }, { signal: lifetime.signal })
            : await axios.post(store.url(), { ...values, student_id, request_id }, { signal: lifetime.signal })
        overview.value.absences = [...overview.value.absences.filter((entry) => entry.id !== data.absence.id), data.absence]
        notice.value = 'Fehlzeit gespeichert.'
        dialogOpen.value = false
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
        overview.value.absences = overview.value.absences.filter((entry) => entry.id !== id)
        deleteDialogOpen.value = false
        notice.value = 'Fehlzeit gelöscht.'
    } catch (error) {
        if (axios.isCancel(error)) return
        deleteError.value = [404, 409].includes(error.response?.status)
            ? 'Die Fehlzeit hat sich geändert. Schließe den Dialog und aktualisiere die Übersicht.'
            : 'Die Fehlzeit konnte nicht gelöscht werden.'
    } finally {
        saving.value = false
    }
}

onMounted(() => load())
onBeforeUnmount(() => {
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

.kv-webuntis__class {
    flex: 0 1 270px;
    min-width: 180px;
}

.kv-webuntis__table :is(th, td) {
    overflow-wrap: anywhere;
}
</style>
