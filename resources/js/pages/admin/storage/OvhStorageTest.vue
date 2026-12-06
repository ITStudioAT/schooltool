<template>
    <v-card tag="section" variant="outlined" class="ovh-tests" aria-labelledby="ovh-test-title">
        <v-card-text>
            <h2 id="ovh-test-title" class="text-h6 mb-2">Dateitest</h2>
            <p role="status" class="mb-2">{{ connection }}</p>
            <OvhBucketInventory :enabled="configured && ready" :measurements="measurements" :active="active" />
            <v-btn color="primary" :disabled="!canStart" :loading="starting" @click="start">
                Test starten
            </v-btn>
            <p v-if="suiteStatus" role="status" class="font-weight-medium mt-3">{{ suiteStatus }}</p>
            <p v-if="preflight?.message" :role="preflight.status === 'error' ? 'alert' : 'status'"
                class="d-flex align-center ga-2 my-2" :class="{ 'text-error': preflight.status === 'error' }">
                <v-progress-circular v-if="preflight.status === 'running'" aria-hidden="true" indeterminate :size="16" :width="2" />
                {{ preflight.message }}
            </p>
            <p v-if="message" role="status" class="mb-2">{{ message }}</p>
            <div v-if="refreshFailed" class="d-flex align-center flex-wrap ga-2">
                <p role="status">Die Statusabfrage ist unterbrochen. Der Hintergrundtest kann weiterlaufen.</p>
                <v-btn variant="text" @click="refreshStatus">Status erneut abrufen</v-btn>
            </div>
            <OvhAutomaticStorageTest
                mode="standard"
                :run="visibleSuite?.phases?.standard"
                :other-run="otherRun('standard')" />
            <OvhAutomaticStorageTest
                mode="large"
                :run="visibleSuite?.phases?.large"
                :other-run="otherRun('large')" />
        </v-card-text>
    </v-card>
</template>

<script setup>
import axios from 'axios'
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { index } from '@/actions/App/Http/Controllers/Admin/OvhStorageTestController'
import OvhAutomaticStorageTest from './OvhAutomaticStorageTest.vue'
import OvhBucketInventory from './OvhBucketInventory.vue'

const connection = ref('OVH-Testzugang wird geprüft …')
const configured = ref(false)
const active = ref(null)
const suite = ref(null)
const recent = ref({})
const measurements = ref({})
const starting = ref(false)
const message = ref('')
const refreshFailed = ref(false)
const ready = ref(false)
const canStart = computed(() => configured.value && ready.value && !active.value && !starting.value && !refreshFailed.value)
const visibleSuite = computed(() => starting.value ? null : suite.value)
const preflight = computed(() => active.value ? active.value.preflight : visibleSuite.value?.preflight)
const suiteStatus = computed(() => {
    if (!configured.value) return ''
    if (starting.value) return 'Test wird gestartet …'
    if (!ready.value && !refreshFailed.value) return 'Laufstatus wird geladen …'
    if (active.value && preflight.value?.status === 'running') return 'Vorprüfung läuft'
    if (!active.value && preflight.value?.status === 'error') return 'Testlauf vor dem Upload angehalten.'
    if (active.value && !active.value.mine) return 'Ein Test läuft bereits. Der aktuelle Fortschritt steht bei der laufenden Phase.'
    if (suite.value?.status === 'queued') return 'Gesamt-Testlauf angenommen. Warte auf den Hintergrunddienst.'
    if (suite.value?.status === 'running') return suite.value.active_mode === 'standard'
        ? 'Gesamt-Testlauf läuft · Phase 1 von 2: Standardtest'
        : 'Gesamt-Testlauf läuft · Phase 2 von 2: Großdateitest'
    if (suite.value?.status === 'finished') return 'Gesamt-Testlauf erfolgreich abgeschlossen.'
    if (suite.value?.status === 'failed') return 'Gesamt-Testlauf mit Fehler beendet. Details stehen bei der betroffenen Phase.'
    if (suite.value?.status === 'interrupted') return 'Gesamt-Testlauf unterbrochen. Der Hintergrunddienst meldet keinen aktiven Lauf.'
    return ''
})
const request = new AbortController()
const options = { signal: request.signal, timeout: 15000, headers: { Accept: 'application/json' } }
const autoUrl = index.url().replace(/\/$/, '') + '/automatic'
let timer
let generation = 0

function otherRun(mode) {
    if (active.value?.mode === mode && !active.value.mine) return active.value
    return starting.value || suite.value ? null : recent.value[mode]
}

async function refreshStatus() {
    window.clearTimeout(timer)
    if (!configured.value) return
    const current = ++generation
    try {
        const { data } = await axios.get(autoUrl, options)
        if (current !== generation || request.signal.aborted) return
        refreshFailed.value = false
        ready.value = true
        active.value = data.active
        suite.value = data.suite
        recent.value = data.recent ?? {}
        measurements.value = data.inventory ?? {}
    } catch (error) {
        if (current !== generation || request.signal.aborted) return
        if (error.response?.status === 404) {
            configured.value = false
            refreshFailed.value = false
            connection.value = 'Der automatische OVH-Dateitest ist hier nicht freigeschaltet.'
            return
        }
        refreshFailed.value = true
    } finally {
        if (configured.value && current === generation && !request.signal.aborted) {
            timer = window.setTimeout(refreshStatus, active.value ? 2400 : 5000)
        }
    }
}

async function start() {
    if (!canStart.value) return
    window.clearTimeout(timer)
    ++generation
    starting.value = true
    message.value = ''
    try {
        const { data } = await axios.post(autoUrl, {}, options)
        active.value = data.active
        suite.value = data.suite
        recent.value = data.recent ?? {}
        measurements.value = data.inventory ?? {}
    } catch (error) {
        if (request.signal.aborted) return
        message.value = error.response?.status === 409
            ? 'Dein Klick hat keinen neuen Lauf gestartet. Der bereits laufende Test steht unten.'
            : error.response?.data?.message ?? 'Der Start konnte nicht bestätigt werden. Der Serverstatus wird erneut geprüft.'
        if (error.response?.status === 409) {
            await refreshStatus()
        }
    } finally {
        if (!request.signal.aborted) {
            starting.value = false
            void refreshStatus()
        }
    }
}

onMounted(async () => {
    try {
        const { data } = await axios.get(index.url({ query: { include_runs: false } }), options)
        configured.value = data.configured
        connection.value = data.configured
            ? 'Privater OVH-Testbucket in Paris eingerichtet.'
            : 'Der OVH-Testzugang ist noch nicht eingerichtet.'
        if (configured.value) void refreshStatus()
    } catch (error) {
        if (request.signal.aborted) return
        connection.value = [401, 403, 419].includes(error.response?.status)
            ? 'Die Superadmin-Sitzung ist abgelaufen oder der Zugriff fehlt.'
            : 'Der private OVH-Testbucket ist derzeit nicht erreichbar.'
    }
})

onBeforeUnmount(() => {
    window.clearTimeout(timer)
    request.abort()
})
</script>

<style scoped>
.ovh-tests {
    max-width: 1160px;
}
</style>
