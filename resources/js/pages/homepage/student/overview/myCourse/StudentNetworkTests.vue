<template>
    <section v-if="tests.length || error" class="student-network-tests mb-5" aria-labelledby="student-network-tests-title">
        <div class="d-flex justify-space-between align-center ga-2 mb-2">
            <h2 id="student-network-tests-title" class="text-h6">Netzwerktests</h2>
            <v-btn variant="text" height="44" class="text-none" :loading="loading" @click="load">Aktualisieren</v-btn>
        </div>
        <v-alert v-if="error" type="error" variant="tonal" class="mb-2">{{ error }}</v-alert>
        <article v-for="test in tests" :key="test.id">
            <div>
                <h3 class="text-subtitle-1 font-weight-bold">{{ test.title }}</h3>
                <p v-if="test.work_title" class="text-medium-emphasis">Arbeit: {{ test.work_title }}</p>
                <p><template v-if="test.reopened">Persönliches Zeitfenster · </template>{{ test.has_completed_attempt ? 'Abgeschlossen' : statusLabels[test.status] }}
                    <template v-if="test.status === 'scheduled'"> · {{ dateLabel(test.starts_at) }}</template>
                    <template v-if="test.status === 'running' && !test.has_completed_attempt"> · bis {{ dateLabel(test.ends_at) }}</template>
                </p>
            </div>
            <v-btn v-if="test.status === 'running' || test.has_attempt" height="44" variant="tonal" color="primary"
                class="text-none" :to="{ name: 'student-network-test', params: { courseId, networkTest: test.id } }">
                {{ test.has_completed_attempt || ['ended', 'paused', 'waiting', 'scheduled'].includes(test.status) ? 'Gespeicherten Stand ansehen'
                    : test.has_attempt ? 'Weiterbearbeiten' : 'Test öffnen' }}
            </v-btn>
        </article>
    </section>
</template>

<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { index } from '@/routes/student/network-tests'
import { networkTestStatusAt } from '@/pages/admin/teachingTools/networkTestDisplay'

const props = defineProps({ courseId: { type: [String, Number], required: true } })
const received = ref([])
const now = ref(null)
const tests = computed(() => received.value.map(test => ({ ...test, status: networkTestStatusAt(test, now.value) })))
const loading = ref(false)
const error = ref('')
const statusLabels = { waiting: 'Wartet auf den Start', scheduled: 'Geplant', running: 'Läuft', paused: 'Pausiert', ended: 'Beendet' }
const formatDate = new Intl.DateTimeFormat('de-AT', { dateStyle: 'short', timeStyle: 'short', timeZone: 'Europe/Vienna' })
let refreshTimer
let clockTimer
let clockOffset
let controller

onMounted(() => {
    load()
    refreshTimer = window.setInterval(() => {
        if (!document.hidden) load()
    }, 10000)
    clockTimer = window.setInterval(updateClock, 500)
})
onUnmounted(() => {
    window.clearInterval(refreshTimer)
    window.clearInterval(clockTimer)
    controller?.abort()
})

function updateClock() {
    now.value = Number.isFinite(clockOffset) ? performance.now() + clockOffset : null
}

function dateLabel(value) {
    return formatDate.format(new Date(value))
}

async function load() {
    if (loading.value) return
    loading.value = true
    controller = new AbortController()
    try {
        const { data } = await window.axios.get(index.url(props.courseId), { signal: controller.signal, timeout: 8000 })
        clockOffset = Date.parse(data.server_time) - performance.now()
        updateClock()
        received.value = data.tests
        error.value = ''
    } catch (requestError) {
        if (requestError.code !== 'ERR_CANCELED') error.value = 'Die Netzwerktests konnten nicht geladen werden.'
    } finally {
        loading.value = false
    }
}
</script>

<style scoped>
.student-network-tests article {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 8px 16px;
    border-top: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    padding-block: 10px;
}
</style>
