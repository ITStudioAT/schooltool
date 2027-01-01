<template>
    <v-card variant="outlined" class="outlook-panel pa-4" aria-label="Outlook-Postfächer">
        <section aria-label="Gespeicherte E-Mails zu Fehlzeiten">
            <h3 class="text-subtitle-1 font-weight-bold mb-2">Gespeicherte E-Mails zu Fehlzeiten</h3>
            <p v-if="!loading && !mailboxes.length" class="mb-3">Keine gespeicherten E-Mails zu Fehlzeiten.</p>
            <div v-for="mailbox in mailboxes" :key="mailbox.slot" class="mb-4">
                <h4 class="text-body-1 font-weight-medium">{{ savedAccounts[mailbox.slot - 1] }}</h4>
                <p v-if="mailbox.status === 'ready'" class="mb-2">
                    Letzter Abruf ab {{ formatDate(mailbox.since) }} · {{ mailbox.newCount }} Treffer
                </p>
                <p v-else-if="mailbox.status" role="status">{{ statusMessages[mailbox.status] || statusMessages.unavailable }}</p>
                <p v-if="mailbox.read_unverified" role="status">
                    Bei {{ mailbox.read_unverified }} E-Mails konnte Outlook den Gelesen-Status nicht bestätigen.
                </p>
                <v-table v-if="mailbox.messages?.length" density="compact">
                    <thead>
                        <tr><th>Absender</th><th>Betreff</th><th>Eingangsdatum</th></tr>
                    </thead>
                    <tbody>
                        <tr v-for="message in mailbox.messages" :key="message.id">
                            <td>{{ message.sender }}</td>
                            <td>{{ message.subject || '(Ohne Betreff)' }}</td>
                            <td>{{ formatDate(message.received) }}</td>
                        </tr>
                    </tbody>
                </v-table>
            </div>
        </section>
        <p v-if="notice" class="mb-3" role="status">{{ notice }}</p>
        <details class="mt-4" :open="!savedAccounts.some(Boolean)">
            <summary class="font-weight-medium">Outlook-Postfächer</summary>
            <form class="mt-2" @submit.prevent="saveAccounts">
                <div v-for="(_, index) in accounts" :key="index" class="outlook-account py-3">
                    <v-text-field
                        v-model="accounts[index]"
                        :label="`Postfach ${index + 1}`"
                        type="email"
                        autocomplete="off"
                        variant="outlined"
                        density="comfortable"
                        hide-details="auto"
                        :hint="isSaved(index) ? 'Gespeichert' : undefined"
                        :persistent-hint="isSaved(index)"
                        :disabled="busy"
                        :error-messages="errors[`accounts.${index}`]" />
                    <v-btn v-if="isSaved(index)" type="button" class="mt-2 text-none" variant="tonal"
                        :disabled="busy" @click="showLogin(index + 1)">
                        Bei Microsoft anmelden
                    </v-btn>
                </div>
                <div class="mt-2 d-flex flex-wrap ga-2">
                    <v-btn type="submit" color="primary" class="text-none" :disabled="busy || !dirty" :loading="saving">
                        Postfächer speichern
                    </v-btn>
                    <v-btn v-if="savedAccounts.some(Boolean)" variant="outlined" prepend-icon="mdi-email-multiple-outline"
                        class="text-none" :disabled="busy || dirty" :loading="readingAll" @click="fetchParentMail">
                        Alle Postfächer abrufen
                    </v-btn>
                </div>
            </form>
        </details>
        <v-dialog v-model="loginDialogOpen" max-width="560" :persistent="connecting">
            <v-card title="Bei Outlook anmelden">
                <v-card-text>
                    <p class="mb-2">{{ savedAccounts[loginSlot - 1] }}</p>
                    <p>Die Anmeldung öffnet sich bei Microsoft. Starte den E-Mail-Abruf anschließend erneut.</p>
                    <p v-if="loginNotice" class="mt-3" role="status">{{ loginNotice }}</p>
                </v-card-text>
                <v-card-actions>
                    <v-spacer />
                    <v-btn class="text-none" :disabled="connecting" @click="loginDialogOpen = false">Schließen</v-btn>
                    <v-btn v-if="!loginOpened" class="text-none" color="primary" variant="flat"
                        :loading="connecting" :disabled="connecting" @click="connectMailbox">
                        Microsoft-Anmeldung öffnen
                    </v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>
    </v-card>
</template>

<script setup>
import axios from 'axios'
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { connect, index, parentMailForAll, update } from '@/actions/App/Http/Controllers/Admin/LocalOutlookPilotController'

const props = defineProps({ refreshVersion: { type: Number, default: 0 } })
const emit = defineEmits(['archive-count', 'activity', 'busy', 'download-at'])
const statusMessages = {
    opened: 'Melde dich im geöffneten Microsoft-Fenster an und starte den Abruf erneut.',
    login_required: 'Wähle unter Outlook-Postfächer „Bei Microsoft anmelden“ und starte den Abruf anschließend erneut.',
    account_unverified: 'Das geöffnete Postfach gehört zu einer anderen Adresse. Wechsle im Outlook-Fenster zum eingetragenen Konto und starte den Abruf erneut.',
    restart_required: 'Schließe das noch offene Outlook-Fenster aus dem bisherigen Abruf und starte den Abruf erneut.',
    busy: 'Dieses Postfach ist gerade in Benutzung. Versuche es gleich erneut. Falls ein Outlook-Fenster aus dem vorherigen Test offen ist, schließe es einmal.',
    unsupported: 'Outlook hat keine vollständige Nachrichtenliste geliefert. Der letzte Abrufzeitpunkt bleibt gespeichert.',
    partial: 'Der Abruf war teilweise erfolgreich. Der Abrufzeitpunkt bleibt gespeichert.',
    unavailable: 'Der lokale Outlook-Browser konnte nicht gestartet werden.',
    timeout: 'Outlook hat zu lange gebraucht. Versuche es erneut.',
    no_open_absences: 'Für das ausgewählte Schuljahr liegen keine offenen Fehlzeiten vor.',
}

const accounts = ref(['', '', ''])
const savedAccounts = ref(['', '', ''])
const results = ref([null, null, null])
const archive = ref([])
const errors = ref({})
const notice = ref('')
const loading = ref(true)
const saving = ref(false)
const readingAll = ref(false)
const connecting = ref(false)
const loginDialogOpen = ref(false)
const loginSlot = ref(0)
const loginOpened = ref(false)
const loginNotice = ref('')
const messageDate = new Intl.DateTimeFormat('de-AT', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Europe/Vienna' })
const aborter = new AbortController()
const requestConfig = { headers: { Accept: 'application/json' }, signal: aborter.signal, timeout: 50000 }
const busy = computed(() => loading.value || saving.value || readingAll.value || connecting.value)
const dirty = computed(() => accounts.value.some((address, position) => address.trim().toLowerCase() !== savedAccounts.value[position]))
const mailboxes = computed(() => savedAccounts.value.flatMap((address, position) => {
    const slot = position + 1
    const result = results.value[position]
    const stored = archive.value.find((mailbox) => mailbox.slot === slot)
    if (!address || (!result && !stored)) return []

    return [{ ...result, slot, messages: stored?.messages ?? [], newCount: result?.messages?.length ?? 0 }]
}))

function formatDate(value) {
    return messageDate.format(new Date(value))
}

function showSaved(list) {
    savedAccounts.value = [list[0] ?? '', list[1] ?? '', list[2] ?? '']
    accounts.value = [...savedAccounts.value]
}

function showSettings(data) {
    showSaved(data.accounts)
    showArchive(data)
}

function showArchive(data) {
    archive.value = data.archive ?? []
    emit('download-at', data.last_download_at ?? null)
    emit('archive-count', archive.value.reduce((sum, mailbox) => sum + mailbox.messages.length, 0))
}

function isSaved(index) {
    return Boolean(savedAccounts.value[index]) && accounts.value[index].trim().toLowerCase() === savedAccounts.value[index]
}

function requestFailure(error) {
    return ({
        401: 'Bitte erneut in Schooltool anmelden.',
        403: 'Dieses Schooltool-Konto hat keinen Zugriff auf den Outlook-Pilot.',
        419: 'Die Schooltool-Sitzung ist abgelaufen. Bitte die Seite neu laden.',
        429: 'Zu viele Anfragen. Bitte versuche es gleich erneut.',
    })[error.response?.status] ?? 'Der lokale Outlook-Pilot ist gerade nicht verfügbar.'
}

async function loadAccounts() {
    try {
        const { data } = await axios.get(index.url(), requestConfig)
        showSettings(data)
    } catch (error) {
        if (!axios.isCancel(error)) notice.value = requestFailure(error)
    } finally {
        loading.value = false
    }
}

async function saveAccounts() {
    if (busy.value || !dirty.value) return
    saving.value = true
    errors.value = {}
    notice.value = ''
    try {
        const payload = { accounts: accounts.value.map((address) => address.trim().toLowerCase() || null) }
        const { data } = await axios.put(update.url(), payload, requestConfig)
        showSettings(data)
        results.value = [null, null, null]
        const count = savedAccounts.value.filter(Boolean).length
        notice.value = count === 1 ? '1 Postfach gespeichert.' : `${count} Postfächer gespeichert.`
    } catch (error) {
        if (error.response?.status === 422) errors.value = error.response.data.errors ?? {}
        else if (!axios.isCancel(error)) notice.value = requestFailure(error)
    } finally {
        saving.value = false
    }
}

function showLogin(slot) {
    loginSlot.value = slot
    loginNotice.value = ''
    loginOpened.value = false
    loginDialogOpen.value = true
}

async function connectMailbox() {
    if (busy.value || !isSaved(loginSlot.value - 1)) return

    connecting.value = true
    loginNotice.value = ''
    try {
        const { data } = await axios.post(connect.url(loginSlot.value), null, requestConfig)
        loginOpened.value = data.status === 'opened'
        loginNotice.value = statusMessages[data.status] || statusMessages.unavailable
    } catch (error) {
        if (!axios.isCancel(error)) loginNotice.value = requestFailure(error)
    } finally {
        connecting.value = false
    }
}

async function fetchParentMail(downloadStarted = false) {
    if (busy.value || dirty.value) return

    readingAll.value = true
    results.value = [null, null, null]
    notice.value = 'Outlook-Postfächer werden nach Eltern-E-Mails durchsucht …'
    emit('activity', 'Outlook-Postfächer werden geprüft und abgeglichen …')
    try {
        const { data } = await axios.post(parentMailForAll.url(), downloadStarted === true ? { download_started: true } : null, { ...requestConfig, timeout: 110000 })
        for (const result of data.results) results.value[result.slot - 1] = result
        notice.value = ''
        await loadAccounts()
        emit('activity', data.results.some((result) => !['ready', 'no_open_absences'].includes(result.status))
            ? 'Outlook-Aktualisierung teilweise abgeschlossen. Details stehen unter E-Mails.'
            : 'Outlook-Aktualisierung abgeschlossen.')
    } catch (error) {
        if (!axios.isCancel(error)) {
            notice.value = error.response?.data?.message || requestFailure(error)
            emit('activity', notice.value)
        }
    } finally {
        readingAll.value = false
    }
}

watch(accounts, () => {
    for (const [position, address] of accounts.value.entries()) {
        if (address.trim().toLowerCase() !== savedAccounts.value[position]) results.value[position] = null
    }
}, { deep: true })

onMounted(loadAccounts)
onBeforeUnmount(() => aborter.abort())
watch(() => props.refreshVersion, async () => {
    try {
        const { data } = await axios.get(index.url(), requestConfig)
        if (dirty.value) showArchive(data)
        else showSettings(data)
    } catch (error) {
        if (!axios.isCancel(error)) notice.value = requestFailure(error)
    }
})
watch(busy, (value) => emit('busy', value), { immediate: true })
defineExpose({ fetchParentMail })
</script>

<style scoped>
.outlook-panel {
    background: var(--v4-card, var(--admin-page-surface));
    border-color: var(--v4-line, var(--admin-page-border));
    border-radius: 12px;
}

.outlook-account + .outlook-account {
    border-top: 1px solid var(--v4-line, var(--admin-page-border));
}

.outlook-subjects {
    overflow-wrap: anywhere;
}
</style>
