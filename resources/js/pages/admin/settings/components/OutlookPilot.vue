<template>
    <v-card variant="outlined" class="outlook-panel pa-4" aria-label="Outlook-Postfächer">
        <h2 class="text-h6 mb-2">Outlook-Postfächer</h2>
        <p>Bis zu drei Postfächer mit @cdgym.at oder @bildung.gv.at.</p>
        <p class="mb-3">Nach einem erfolgreichen Abruf merkt sich Schooltool die Anmeldekennung. Wähle bei Microsoft „Angemeldet bleiben“, falls die Option angeboten wird.</p>

        <v-btn
            v-if="savedAccounts.some(Boolean)"
            color="primary"
            prepend-icon="mdi-email-multiple-outline"
            class="text-none mb-3"
            :disabled="busy || dirty"
            :loading="readingAll"
            @click="fetchAllSubjects">
            Alle Postfächer abrufen
        </v-btn>

        <form @submit.prevent="saveAccounts">
            <div v-for="(account, index) in accounts" :key="index" class="outlook-account py-3">
                <v-text-field
                    v-model="accounts[index]"
                    :label="`Postfach ${index + 1}`"
                    type="email"
                    autocomplete="off"
                    variant="outlined"
                    density="comfortable"
                    hide-details="auto"
                    :disabled="busy"
                    :error-messages="errors[`accounts.${index}`]" />

                <div v-if="account && account.trim().toLowerCase() === savedAccounts[index]" class="mt-2 d-flex flex-wrap ga-2">
                    <v-btn
                        variant="tonal"
                        prepend-icon="mdi-open-in-new"
                        class="text-none"
                        :disabled="busy"
                        :loading="activeSlot === index && activeAction === 'connect'"
                        @click="run(index, 'connect')">
                        Bei Microsoft anmelden
                    </v-btn>
                    <v-btn
                        variant="tonal"
                        color="primary"
                        prepend-icon="mdi-email-search-outline"
                        class="text-none"
                        :disabled="busy"
                        :loading="readingAll || (activeSlot === index && activeAction === 'subjects')"
                        @click="run(index, 'subjects')">
                        5 Betreffe abrufen
                    </v-btn>
                </div>

                <div v-if="results[index]" class="mt-2" role="status">
                    <template v-if="results[index].status === 'ready'">
                        <ol v-if="results[index].subjects.length" class="outlook-subjects ps-6">
                            <li v-for="(subject, position) in results[index].subjects" :key="position">
                                {{ subject || '(Ohne Betreff)' }}
                            </li>
                        </ol>
                        <p v-else>Der Posteingang ist leer.</p>
                    </template>
                    <p v-else>{{ statusMessages[results[index].status] }}</p>
                </div>
            </div>

            <div class="mt-3 d-flex align-center flex-wrap ga-3">
                <v-btn type="submit" color="primary" class="text-none" :disabled="busy || !dirty" :loading="saving">
                    Konten speichern
                </v-btn>
                <p v-if="notice" role="status">{{ notice }}</p>
            </div>
        </form>
    </v-card>
</template>

<script setup>
import axios from 'axios'
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { connect, index, subjects, subjectsForAll, update } from '@/actions/App/Http/Controllers/Admin/LocalOutlookPilotController'

const statusMessages = {
    opened: 'Melde dich im Microsoft-Fenster an und warte, bis dein Outlook-Posteingang sichtbar ist. Du kannst das Fenster für weitere Abrufe minimieren.',
    login_required: 'Öffne „Bei Microsoft anmelden“, wähle das passende Konto und bestätige bei Bedarf die Anmeldung.',
    account_unverified: 'Das geöffnete Postfach konnte der eingetragenen Adresse nicht zugeordnet werden. Öffne die Microsoft-Anmeldung und wechsle dort zum richtigen Konto.',
    busy: 'Dieses Postfach ist gerade in Benutzung. Versuche es gleich erneut. Falls ein Outlook-Fenster aus dem vorherigen Test offen ist, schließe es einmal.',
    unsupported: 'Die Betreffzeilen konnten in dieser Outlook-Ansicht nicht zuverlässig ermittelt werden.',
    unavailable: 'Der lokale Outlook-Browser konnte nicht gestartet werden.',
    timeout: 'Outlook hat zu lange gebraucht. Versuche es erneut.',
}

const accounts = ref(['', '', ''])
const savedAccounts = ref(['', '', ''])
const results = ref([null, null, null])
const errors = ref({})
const notice = ref('')
const loading = ref(true)
const saving = ref(false)
const readingAll = ref(false)
const activeSlot = ref(null)
const activeAction = ref(null)
const aborter = new AbortController()
const requestConfig = { headers: { Accept: 'application/json' }, signal: aborter.signal, timeout: 50000 }
const busy = computed(() => loading.value || saving.value || readingAll.value || activeSlot.value !== null)
const dirty = computed(() => accounts.value.some((address, position) => address.trim().toLowerCase() !== savedAccounts.value[position]))

function showSaved(list) {
    savedAccounts.value = [list[0] ?? '', list[1] ?? '', list[2] ?? '']
    accounts.value = [...savedAccounts.value]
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
        showSaved(data.accounts)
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
        showSaved(data.accounts)
        notice.value = 'Konten gespeichert.'
    } catch (error) {
        if (error.response?.status === 422) errors.value = error.response.data.errors ?? {}
        else if (!axios.isCancel(error)) notice.value = requestFailure(error)
    } finally {
        saving.value = false
    }
}

async function run(position, action) {
    if (busy.value) return
    activeSlot.value = position
    activeAction.value = action
    results.value[position] = null
    notice.value = ''
    try {
        const route = action === 'connect' ? connect : subjects
        const { data } = await axios.post(route.url(position + 1), null, requestConfig)
        results.value[position] = data
    } catch (error) {
        if (!axios.isCancel(error)) notice.value = requestFailure(error)
    } finally {
        activeSlot.value = null
        activeAction.value = null
    }
}

async function fetchAllSubjects() {
    if (busy.value || dirty.value) return

    readingAll.value = true
    results.value = [null, null, null]
    notice.value = ''
    try {
        const { data } = await axios.post(subjectsForAll.url(), null, requestConfig)
        for (const result of data.results) results.value[result.slot - 1] = result
    } catch (error) {
        if (!axios.isCancel(error)) notice.value = requestFailure(error)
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
