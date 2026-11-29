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
                <div v-if="canEdit">
                    <span>Restzeit</span>
                    <strong class="student-network-test__clock ms-2" role="timer">{{ timeLabel }}</strong>
                </div>
                <strong v-else>{{ test.completion_reason === 'submitted' ? 'Abgegeben' : closed ? 'Bearbeitungszeit abgelaufen' : 'Gespeicherter Stand wird geladen …' }}</strong>
                <p v-if="canEdit" role="status">
                    {{ saving ? 'Wird gespeichert …' : dirty ? 'Änderungen noch nicht gespeichert' : test.saved_at ? 'Gespeichert' : 'Automatisches Speichern aktiv' }}
                </p>
                <p v-else-if="test.completed_at">Letzter gespeicherter Stand</p>
            </header>
            <v-alert v-if="saveError" type="warning" variant="tonal" class="mt-3">
                {{ saveError }}
                <v-btn v-if="canEdit && dirty" variant="text" height="44" class="text-none"
                    :disabled="saving" @click="save(false)">Erneut speichern</v-btn>
            </v-alert>
            <NetworkTestWork v-if="!awaitingFinalState" :key="editorVersion" :test="test" :plan="plan" :answers="answers"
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
import NetworkTestWork from '@/pages/admin/teachingTools/NetworkTestWork.vue'
import { answerMap } from '@/pages/admin/teachingTools/networkTestDisplay'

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
const timeLabel = computed(() => {
    const minutes = Math.floor(remaining.value / 60)
    const seconds = remaining.value % 60
    return `${String(minutes).padStart(2, '0')}:${String(seconds).padStart(2, '0')}`
})
let deadline = 0
let countdownTimer
let saveTimer
let reloadTimer
let lastSaveStarted = -Infinity
let destroyed = false
let inFlightSave

onMounted(() => {
    loadTest()
    countdownTimer = window.setInterval(tick, 250)
    window.addEventListener('online', resume)
    window.addEventListener('beforeunload', warnAboutUnsavedChanges)
    document.addEventListener('visibilitychange', resume)
})
onUnmounted(() => {
    destroyed = true
    window.clearInterval(countdownTimer)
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
        if (afterDeadline && data.status === 'running' && !data.completed_at) {
            reloadTimer = window.setTimeout(() => loadTest({ afterDeadline: true }), 750)
            return
        }
        const roundTrip = performance.now() - started
        deadline = started + roundTrip / 2 + Date.parse(data.ends_at) - Date.parse(data.server_time)
        applyServerDraft(data)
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

function applyServerDraft(data) {
    test.value = data
    answers.value = answerMap(data.answers)
    plan.value = data.room_plan_state
    savedVersion.value = localVersion.value
    closed.value = data.status === 'ended'
    awaitingFinalState.value = false
    editorVersion.value++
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

function resume() {
    if (document.hidden) return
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
