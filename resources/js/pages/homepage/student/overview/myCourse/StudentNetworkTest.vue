<template>
    <main class="student-network-test pa-4">
        <v-btn height="44" class="text-none mb-2" variant="text" prepend-icon="mdi-arrow-left"
            :to="{ path: `/student/course/${courseId}`, query: { panel: 'tasks' } }">Zu meinen Aufgaben</v-btn>
        <h1 class="text-h5 font-weight-bold mb-3">{{ test?.title ?? 'Netzwerktest' }}</h1>
        <p v-if="loading && !test" role="status">Test wird geladen …</p>
        <v-alert v-if="loadError" type="error" variant="tonal" class="mb-3">
            {{ loadError }}
            <v-btn variant="text" height="44" class="text-none" :loading="loading" @click="loadTest()">Erneut laden</v-btn>
        </v-alert>
        <template v-if="test">
            <header class="student-network-test__status">
                <p v-if="test.reopened && canEdit" class="mb-1">Persönliches Zeitfenster</p>
                <div v-if="canEdit || paused">
                    <strong v-if="paused" class="me-4" role="status">Test pausiert</strong>
                    <span>{{ paused ? 'Verbleibende Zeit' : 'Restzeit' }}</span>
                    <strong class="student-network-test__clock ms-2" role="timer">{{ timeLabel }}</strong>
                </div>
                <strong v-else>{{ resultLabel }}</strong>
                <p v-if="canEdit" role="status">
                    {{ saving ? 'Wird gespeichert …' : dirty ? 'Änderungen noch nicht gespeichert' : test.saved_at ? 'Gespeichert' : 'Automatisches Speichern aktiv' }}
                </p>
                <p v-else-if="test.completed_at">Letzter gespeicherter Stand</p>
                <p v-else-if="paused">Du kannst weiterarbeiten, sobald die Lehrkraft den Test fortsetzt.</p>
                <p v-else-if="test.reopened && test.status === 'scheduled'">Beginn am {{ formatViennaDateTime(test.starts_at) }}</p>
                <p v-else-if="test.reopened && test.status === 'waiting'">Deine Lehrkraft startet die Bearbeitungszeit.</p>
            </header>
            <v-alert v-if="saveError" type="warning" variant="tonal" class="mt-3">
                {{ saveError }}
                <v-btn v-if="canEdit && dirty" variant="text" height="44" class="text-none"
                    :disabled="saving" @click="save(false)">Erneut speichern</v-btn>
            </v-alert>
            <p v-if="test.completed_at && !practicalResultVisible" class="text-body-2 mt-3">
                Das Praxisergebnis ist noch nicht freigegeben.
            </p>
            <NetworkTestWork v-if="!awaitingFinalState && test.attempt_available !== false"
                :key="editorVersion" :test="test" :plan="plan" :answers="answers"
                :show-practical-result="practicalResultVisible"
                :read-only="!canEdit" @answer="recordAnswer" @plan-change="recordPlan" />
            <v-btn v-if="canEdit" variant="flat" color="primary" height="44" class="text-none"
                :disabled="saving" @click="confirmOpen = true">Test abgeben</v-btn>
            <v-dialog :model-value="confirmOpen && canEdit" max-width="480" aria-labelledby="submit-network-test-title"
                @update:model-value="confirmOpen = $event">
                <v-card>
                    <v-card-title id="submit-network-test-title">Test abgeben?</v-card-title>
                    <v-card-text>Deine Antworten und dein Raumplan werden gespeichert. Die Bearbeitung endet mit der Abgabe.</v-card-text>
                    <v-card-actions class="justify-end flex-wrap ga-2">
                        <v-btn height="44" class="text-none" :disabled="saving" @click="confirmOpen = false">Weiterbearbeiten</v-btn>
                        <v-btn height="44" class="text-none" color="primary" variant="flat" :loading="saving"
                            @click="save(true)">Verbindlich abgeben</v-btn>
                    </v-card-actions>
                </v-card>
            </v-dialog>
        </template>
    </main>
</template>

<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { onBeforeRouteLeave } from 'vue-router'
import * as routes from '@/routes/student/network-tests'
import { formatViennaDateTime } from '@/helpers/date'
import NetworkTestWork from '@/pages/admin/teachingTools/NetworkTestWork.vue'
import { answerMap, networkRemainingTime } from '@/pages/admin/teachingTools/networkTestDisplay'

const props = defineProps({
    courseId: { type: String, required: true },
    networkTest: { type: String, required: true },
})
const params = () => ({ courseId: props.courseId, networkTest: props.networkTest })
const test = ref(null)
const answers = ref({})
const plan = ref(null)
const loading = ref(false)
const saving = ref(false)
const confirmOpen = ref(false)
const loadError = ref('')
const saveError = ref('')
const closed = ref(false)
const awaitingFinalState = ref(false)
const editorVersion = ref(0)
const remaining = ref(0)
const localVersion = ref(0)
const savedVersion = ref(0)
const dirty = computed(() => localVersion.value !== savedVersion.value)
const canEdit = computed(() => test.value?.status === 'running' && !test.value.completed_at && !closed.value && !awaitingFinalState.value)
const paused = computed(() => test.value?.status === 'paused' && !test.value.completed_at)
const practicalResultVisible = computed(() => Boolean(test.value?.completed_at && test.value.practical_result_visible === true))
const timeLabel = computed(() => networkRemainingTime(remaining.value))
const resultLabel = computed(() => {
    if (test.value?.completion_reason === 'submitted') return 'Abgegeben'
    if (test.value?.stopped_at) return 'Test beendet'
    if (test.value?.reopened && ['waiting', 'scheduled'].includes(test.value.status)) return 'Persönliches Zeitfenster steht bevor'
    return closed.value ? 'Bearbeitungszeit abgelaufen' : 'Gespeicherter Stand wird geladen …'
})
let deadline = 0
let countdownTimer
let stateTimer
let stateLoading = false
let lastResultVisibilityCheck = -Infinity
let saveTimer
let reloadTimer
let lastSaveStarted = -Infinity
let destroyed = false
let inFlightSave

onMounted(() => {
    loadTest()
    countdownTimer = window.setInterval(tick, 250)
    stateTimer = window.setInterval(checkState, 3000)
    window.addEventListener('online', resume)
    window.addEventListener('beforeunload', warnAboutUnsavedChanges)
    document.addEventListener('visibilitychange', resume)
})
onUnmounted(() => {
    destroyed = true
    window.clearInterval(countdownTimer)
    window.clearInterval(stateTimer)
    window.clearTimeout(saveTimer)
    window.clearTimeout(reloadTimer)
    window.removeEventListener('online', resume)
    window.removeEventListener('beforeunload', warnAboutUnsavedChanges)
    document.removeEventListener('visibilitychange', resume)
})
onBeforeRouteLeave(async () => {
    if (!dirty.value || !canEdit.value) return true
    await inFlightSave
    if (dirty.value && canEdit.value) await save(false)
    return !dirty.value || !canEdit.value || window.confirm('Änderungen sind noch nicht gespeichert. Test trotzdem verlassen?')
})

async function loadTest({ afterDeadline = closed.value && !test.value?.completed_at } = {}) {
    if (loading.value || destroyed) return
    loading.value = true
    loadError.value = ''
    const started = performance.now()
    try {
        const { data } = await window.axios.post(routes.open.url(params()), {}, { timeout: 8000 })
        if (destroyed) return
        if (afterDeadline && data.status === 'running' && !data.completed_at
            && data.clock_version === test.value?.clock_version && data.ends_at === test.value?.ends_at) {
            reloadTimer = window.setTimeout(() => loadTest({ afterDeadline: true }), 750)
            return
        }
        applyServerDraft(data, started)
        tick()
    } catch (error) {
        const status = error.response?.status
        loadError.value = status === 409 ? error.response.data.message
            : status === 401 || status === 403 || status === 404 ? 'Du hast keinen Zugriff auf diesen Test.'
                : 'Der gespeicherte Stand konnte nicht geladen werden.'
    } finally {
        loading.value = false
    }
}

function applyServerDraft(data, started = performance.now()) {
    test.value = data
    deadline = (started + performance.now()) / 2 + Date.parse(data.ends_at) - Date.parse(data.server_time)
    remaining.value = data.remaining_seconds ?? 0
    answers.value = answerMap(data.answers ?? [])
    plan.value = data.room_plan_state ?? null
    savedVersion.value = localVersion.value
    closed.value = data.status === 'ended'
    awaitingFinalState.value = false
    editorVersion.value++
}

async function checkState(force = false) {
    if (destroyed || document.hidden || !test.value || loading.value || stateLoading) return
    if (test.value.completed_at) {
        const now = performance.now()
        if (!force && now - lastResultVisibilityCheck < 15000) return
        lastResultVisibilityCheck = now
    }
    if (awaitingFinalState.value) {
        if (loadError.value && !saving.value) await loadTest()
        return
    }
    stateLoading = true
    try {
        const { data } = await window.axios.get(routes.state.url(params()), { timeout: 8000 })
        if (destroyed || (data.clock_version ?? 0) < (test.value.clock_version ?? 0)) return
        const changed = data.clock_version !== test.value.clock_version || data.status !== test.value.status
            || data.completed_at !== test.value.completed_at || Boolean(data.reopened) !== Boolean(test.value.reopened)
            || (data.reopened && (data.ends_at !== test.value.ends_at
                || data.starts_at !== test.value.starts_at || data.duration_minutes !== test.value.duration_minutes))
        if (test.value.attempt_available === false && data.status === 'ended') {
            applyServerDraft({ ...data, attempt_available: false })
        } else if (changed && !saving.value) {
            closeEditor()
            await loadTest({ afterDeadline: false })
        } else if (test.value.completed_at && data.completed_at) {
            test.value = { ...test.value, practical_result_visible: data.practical_result_visible === true }
        }
    } catch (error) {
        if (!destroyed && test.value.completed_at && [401, 403, 404].includes(error.response?.status)) {
            test.value = { ...test.value, practical_result_visible: false }
        }
    } finally {
        stateLoading = false
    }
}

function tick() {
    if (!canEdit.value) return
    remaining.value = Math.max(0, Math.ceil((deadline - performance.now()) / 1000))
    if (remaining.value === 0) {
        closed.value = true
        closeEditor()
        if (!saving.value) loadTest({ afterDeadline: true })
    }
}

function closeEditor() {
    confirmOpen.value = false
    awaitingFinalState.value = true
    window.clearTimeout(saveTimer)
    saveTimer = undefined
}

function recordAnswer(id, value) {
    if (!canEdit.value) return
    answers.value[id] = value
    recordChange()
}

function recordPlan(value) {
    if (!canEdit.value) return
    plan.value = value
    recordChange()
}

function recordChange() {
    localVersion.value++
    queueSave()
}

function queueSave() {
    if (!canEdit.value || !dirty.value || saving.value || saveTimer !== undefined) return
    const delay = Math.max(500, lastSaveStarted + 1600 - performance.now())
    saveTimer = window.setTimeout(() => {
        saveTimer = undefined
        save(false)
    }, delay)
}

function save(submit) {
    if (!canEdit.value || saving.value || (!submit && !dirty.value)) return
    tick()
    if (!canEdit.value) return
    window.clearTimeout(saveTimer)
    saveTimer = undefined

    const version = localVersion.value
    const draft = {
        revision: test.value.revision,
        ...(test.value.clock_version === undefined ? {} : { clock_version: test.value.clock_version }),
        answers: Object.entries(answers.value).map(([questionId, answer]) => ({ question_id: Number(questionId), answer })),
        room_plan_state: plan.value === null ? null : JSON.parse(JSON.stringify(plan.value)),
    }
    saving.value = true
    saveError.value = ''
    lastSaveStarted = performance.now()
    inFlightSave = persistDraft(draft, version, submit)
    return inFlightSave
}

async function persistDraft(draft, version, submit) {
    try {
        const { data } = submit
            ? await window.axios.post(routes.submit.url(params()), draft, { timeout: 8000 })
            : await window.axios.put(routes.update.url(params()), draft, { timeout: 8000 })
        if (destroyed) return
        if (submit) {
            confirmOpen.value = false
            applyServerDraft(data)
        } else {
            test.value = { ...test.value, revision: data.revision, saved_at: data.saved_at }
            savedVersion.value = version
        }
    } catch (error) {
        if (destroyed) return
        confirmOpen.value = false
        if (error.response?.status === 409) {
            saveError.value = 'Der Server hat diese Änderung abgelehnt. Der letzte gespeicherte Stand wird geladen.'
            closeEditor()
        } else {
            saveError.value = submit
                ? 'Die Abgabe konnte nicht bestätigt werden. Prüfe den gespeicherten Stand.'
                : 'Die letzten Änderungen konnten nicht gespeichert werden.'
        }
    } finally {
        saving.value = false
        if (!destroyed && awaitingFinalState.value) {
            loadTest({ afterDeadline: closed.value })
        } else if (!saveError.value) {
            queueSave()
        }
    }
}

async function resume() {
    if (document.hidden) return
    await checkState(true)
    tick()
    queueSave()
}

function warnAboutUnsavedChanges(event) {
    if (canEdit.value && (dirty.value || saving.value)) event.preventDefault()
}
</script>

<style scoped>
.student-network-test {
    max-width: 1200px;
    margin-inline: auto;
}

.student-network-test__status {
    position: sticky;
    top: 0;
    z-index: 8;
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    flex-wrap: wrap;
    gap: 4px 16px;
    padding: 8px 12px;
    background: rgb(var(--v-theme-surface));
    border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    border-radius: 4px;
}

.student-network-test__clock {
    font-size: 1.25rem;
    font-variant-numeric: tabular-nums;
}
</style>
