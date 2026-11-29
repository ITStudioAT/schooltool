<template>
    <section class="network-tests mb-4" aria-label="Netzwerktests">
        <div class="d-flex flex-wrap align-center ga-2 mb-3">
            <v-btn color="primary" prepend-icon="mdi-plus" height="44" class="text-none" :loading="loading"
                :disabled="!settings || loading || busy" @click="newTest">Neuer Test</v-btn>
            <v-btn v-if="settings?.tests.length || (error && !settings)" variant="text" height="44" class="text-none"
                :disabled="loading || busy" prepend-icon="mdi-refresh" @click="load">Aktualisieren</v-btn>
        </div>
        <v-alert v-if="error" type="error" variant="tonal" class="mb-3">{{ error }}</v-alert>
        <article v-for="test in tests" :key="test.id" class="network-tests__entry">
            <div>
                <h2 class="text-subtitle-1 font-weight-bold">{{ test.title }}</h2>
                <p>{{ courseLabel(settings.courses.find(course => course.id === test.course_id)) }} · {{ test.duration_minutes }} Min.</p>
                <p>{{ statusLabels[test.status] }}<template v-if="test.starts_at"> · {{ dateLabel(test.starts_at) }} bis {{ dateLabel(test.ends_at) }}</template></p>
                <p class="text-medium-emphasis">
                    {{ test.points.build }} P. Netzwerkbau · {{ test.question_counts.device }} Gerätefragen ({{ test.points.device }} P.)
                    · {{ test.question_counts.additional }} weitere Fragen ({{ test.points.additional }} P.)
                </p>
            </div>
            <div class="d-flex flex-wrap ga-2">
                <v-btn v-if="test.status === 'waiting'" color="primary" variant="tonal" height="44" class="text-none"
                    :disabled="busy" @click="startTarget = test">Test starten</v-btn>
                <v-btn v-if="['running', 'ended'].includes(test.status)" variant="outlined" height="44" class="text-none"
                    :disabled="busy" @click="loadAttempts(test)">Abgaben anzeigen</v-btn>
            </div>
        </article>
        <v-dialog v-model="editorOpen" max-width="700" scrollable :persistent="busy" aria-labelledby="new-network-test-title">
            <v-card v-if="form">
                <v-card-title id="new-network-test-title">Neuer Test</v-card-title>
                <v-card-text>
                    <v-alert v-if="!settings.courses.length" type="info" variant="tonal">
                        Dir ist in diesem Schuljahr kein Kurs zur Testanlage zugeordnet.
                    </v-alert>
                    <v-alert v-if="formError" class="mb-3" type="error" variant="tonal">{{ formError }}</v-alert>
                    <form id="new-network-test" class="network-tests__form" @submit.prevent="createTest">
                        <v-text-field v-model="form.title" label="Testtitel" maxlength="120" required
                            :error-messages="validation.title" />
                        <v-select v-model="form.course_id" :items="settings.courses" :item-title="courseLabel" item-value="id"
                            label="Kurs" :error-messages="validation.course_id" />
                        <fieldset>
                            <legend>Netzwerk bauen</legend>
                            <div class="network-tests__columns">
                                <v-select v-model="form.room_plan" :items="settings.room_plans" item-title="title" item-value="id"
                                    label="Raumplan" :error-messages="validation.room_plan" />
                                <v-text-field v-model.number="form.points.build" type="number" min="0" max="10000" step="any"
                                    label="Maximalpunkte Netzwerkbau" required :error-messages="validation['points.build']" />
                            </div>
                        </fieldset>
                        <fieldset v-for="section in sections" :key="section.id">
                            <legend>{{ section.label }}</legend>
                            <div class="network-tests__columns">
                                <v-text-field v-model.number="form.question_counts[section.id]" type="number" min="0"
                                    :max="poolSizes?.[section.id]" label="Anzahl der Fragen" required
                                    :disabled="!poolSizes" :hint="poolSizes ? `${poolSizes[section.id]} verfügbar` : ''" persistent-hint
                                    :error-messages="validation[`question_counts.${section.id}`]" />
                                <v-text-field v-model.number="form.points[section.id]" type="number" min="0" max="10000" step="any"
                                    :label="`Maximalpunkte ${section.pointsLabel}`" required
                                    :error-messages="validation[`points.${section.id}`]" />
                            </div>
                        </fieldset>
                        <fieldset>
                            <legend>Start und Dauer</legend>
                            <div class="network-tests__columns">
                                <v-select v-model="form.start_mode" :items="startModes" label="Startart" />
                                <v-text-field v-model.number="form.duration_minutes" type="number" label="Dauer in Minuten"
                                    min="1" max="1440" required :error-messages="validation.duration_minutes" />
                            </div>
                            <v-text-field v-if="form.start_mode === 'scheduled'" v-model="form.scheduled_start"
                                type="datetime-local" label="Starttermin" active required :hint="settings.timezone" persistent-hint
                                :error-messages="validation.scheduled_start" />
                        </fieldset>
                    </form>
                </v-card-text>
                <v-card-actions class="justify-end flex-wrap ga-2">
                    <v-btn variant="text" height="44" class="text-none" :disabled="busy" @click="editorOpen = false">Abbrechen</v-btn>
                    <v-btn type="submit" form="new-network-test" color="primary" variant="flat" height="44" class="text-none"
                        :loading="busy" :disabled="!form.course_id || !form.room_plan || !poolSizes">Test anlegen</v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>
        <v-dialog :model-value="Boolean(startTarget)" max-width="460" :persistent="busy"
            aria-labelledby="start-network-test-title" @update:model-value="!$event && (startTarget = null)">
            <v-card v-if="startTarget">
                <v-card-title id="start-network-test-title">Test starten?</v-card-title>
                <v-card-text>
                    Mit dem Start von „{{ startTarget.title }}“ beginnt die Bearbeitungszeit von {{ startTarget.duration_minutes }} Minuten für den ganzen Kurs.
                </v-card-text>
                <v-card-actions class="justify-end flex-wrap ga-2">
                    <v-btn height="44" class="text-none" :disabled="busy" @click="startTarget = null">Abbrechen</v-btn>
                    <v-btn variant="flat" color="primary" height="44" class="text-none" :loading="busy" @click="startTest">Jetzt starten</v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>
        <v-dialog v-model="attemptsOpen" max-width="1100" scrollable aria-labelledby="network-test-submissions">
            <v-card v-if="review">
                <v-card-title id="network-test-submissions" class="text-wrap">Abgaben zu „{{ review.test.title }}“</v-card-title>
                <v-card-text>
                    <v-alert v-if="review.error" type="error" variant="tonal">{{ review.error }}</v-alert>
                    <p v-else-if="review.loading" role="status">Wird geladen …</p>
                    <p v-else-if="!review.attempts.length">Es liegen noch keine abgeschlossenen Versuche vor.</p>
                    <template v-else>
                        <v-select :model-value="review.selected" :items="review.attempts" item-title="student_name"
                            item-value="id" label="Abgabe auswählen" @update:model-value="loadAttempt" />
                        <p v-if="review.detailLoading" role="status">Abgabe wird geladen …</p>
                        <NetworkTestWork v-if="review.detail" :key="review.selected" :test="review.detail"
                            :answers="answerMap(review.detail.answers)" :plan="review.detail.room_plan_state" read-only />
                    </template>
                </v-card-text>
                <v-card-actions class="justify-end">
                    <v-btn height="44" class="text-none" @click="attemptsOpen = false">Schließen</v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>
    </section>
</template>

<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import * as routes from '@/routes/admin/teaching-tools/network-tests'
import NetworkTestWork from './NetworkTestWork.vue'
import { answerMap, networkQuestionSections as sections, networkTestStatusAt } from './networkTestDisplay'
import { useTeachingToolsSchools } from './teachingToolsSchools'

const { scope: schoolScope, schoolName, lockSchoolFilter } = useTeachingToolsSchools()
const scoped = computed(() => schoolScope.value.query !== null)
const coursePoolSizes = ref(null)
const poolSizes = computed(() => scoped.value ? coursePoolSizes.value : settings.value?.pool_sizes)
const settings = ref(null)
const loading = ref(false)
const error = ref('')
const editorOpen = ref(false)
const form = ref(null)
const formError = ref('')
const validation = ref({})
const busy = ref(false)
const startTarget = ref(null)
const attemptsOpen = ref(false)
const review = ref(null)
const now = ref(null)
const tests = computed(() => (settings.value?.tests ?? []).map(test => ({ ...test, status: networkTestStatusAt(test, now.value) })))
const startModes = [{ title: 'Manuell', value: 'manual' }, { title: 'Termin festlegen', value: 'scheduled' }]
const statusLabels = { waiting: 'Wartet auf den manuellen Start', scheduled: 'Geplant', running: 'Läuft', ended: 'Beendet' }
let clockOffset
let timer
let listGeneration = 0
let poolGeneration = 0

onMounted(() => {
    load()
    timer = window.setInterval(updateClock, 500)
})
watch(() => JSON.stringify(schoolScope.value.query), () => {
    settings.value = null
    void load()
})
watch([editorOpen, () => form.value?.course_id], loadCoursePoolSizes)
watch(() => Boolean(busy.value || editorOpen.value || startTarget.value || attemptsOpen.value), lockSchoolFilter)
onUnmounted(() => {
    listGeneration++
    poolGeneration++
    window.clearInterval(timer)
    lockSchoolFilter(false)
})

function updateClock() {
    now.value = Number.isFinite(clockOffset) ? performance.now() + clockOffset : null
}

function courseLabel(course) {
    if (!course) return ''
    const courseTitle = course.classes?.length ? `${course.title} (${course.classes.join(', ')})` : course.title
    const school = schoolName(course.school_id)
    return school ? `${courseTitle} · ${school}` : courseTitle
}

function dateLabel(date) {
    return new Intl.DateTimeFormat('de-AT', {
        dateStyle: 'short', timeStyle: 'short', timeZone: settings.value.timezone,
    }).format(new Date(date))
}

async function load() {
    const generation = ++listGeneration
    loading.value = true
    error.value = ''
    try {
        const { data } = await window.axios.get(routes.index.url(scoped.value ? { query: schoolScope.value.query } : undefined))
        if (generation !== listGeneration) return
        clockOffset = Date.parse(data.server_time) - performance.now()
        updateClock()
        settings.value = data
    } catch {
        if (generation === listGeneration) error.value = 'Die Netzwerktests konnten nicht geladen werden.'
    } finally {
        if (generation === listGeneration) loading.value = false
    }
}

async function loadCoursePoolSizes() {
    const generation = ++poolGeneration
    coursePoolSizes.value = null
    if (!scoped.value || !editorOpen.value) return
    const course = settings.value.courses.find(item => item.id === form.value.course_id)
    if (!course) return
    formError.value = ''
    try {
        const { data } = await window.axios.get(routes.index.url({ query: { pool_course_id: course.id, school_id: course.school_id } }))
        if (generation === poolGeneration) coursePoolSizes.value = data.pool_sizes
    } catch {
        if (generation === poolGeneration) formError.value = 'Die Fragen für den gewählten Kurs konnten nicht geladen werden.'
    }
}

function newTest() {
    const { courses, room_plans: roomPlans } = settings.value
    form.value = {
        title: 'Netzwerktest', course_id: courses.length === 1 ? courses[0].id : null, room_plan: roomPlans[0]?.id,
        question_counts: { device: 0, additional: 0 }, points: { build: 0, device: 0, additional: 0 },
        start_mode: 'manual', scheduled_start: '', duration_minutes: 45,
    }
    formError.value = ''
    validation.value = {}
    editorOpen.value = true
}

async function createTest() {
    if (busy.value || !poolSizes.value) return
    busy.value = true
    formError.value = ''
    validation.value = {}
    try {
        const course = settings.value.courses.find(item => item.id === form.value.course_id)
        const { data } = await window.axios.post(routes.store.url(), {
            ...form.value, ...(scoped.value && course?.school_id ? { school_id: course.school_id } : {}),
        })
        settings.value.tests.unshift(data)
        editorOpen.value = false
    } catch (requestError) {
        validation.value = requestError.response?.data?.errors ?? {}
        formError.value = Object.keys(validation.value).length
            ? 'Prüfe die markierten Felder.' : 'Der Test konnte nicht angelegt werden.'
    } finally {
        busy.value = false
    }
}

async function startTest() {
    const target = startTarget.value
    if (busy.value || !target) return
    busy.value = true
    error.value = ''
    try {
        const { data } = await window.axios.post(routes.start.url(target.id))
        clockOffset = Date.parse(data.server_time) - performance.now()
        updateClock()
        settings.value.tests = settings.value.tests.map(test => test.id === data.id ? data : test)
    } catch {
        error.value = 'Der Start konnte nicht bestätigt werden. Aktualisiere die Liste, um den Status zu prüfen.'
    } finally {
        busy.value = false
        startTarget.value = null
    }
}

async function loadAttempts(test) {
    review.value = { test, loading: true, error: '', attempts: [], selected: null, detail: null, detailLoading: false }
    const current = review.value
    attemptsOpen.value = true
    try {
        const { data } = await window.axios.get(routes.attempts.url(test.id))
        current.attempts = data
    } catch {
        current.error = 'Die Abgaben konnten nicht geladen werden.'
    } finally {
        current.loading = false
    }
}

async function loadAttempt(id) {
    const current = review.value
    current.selected = id
    current.detail = null
    current.detailLoading = true
    try {
        const { data } = await window.axios.get(routes.attempt.url({ networkTest: current.test.id, attempt: id }))
        if (current.selected === id) current.detail = data
    } catch {
        if (current.selected === id) current.error = 'Die Abgabe konnte nicht geladen werden.'
    } finally {
        if (current.selected === id) current.detailLoading = false
    }
}
</script>

<style scoped>
.network-tests {
    max-width: 960px;
    padding-inline: 6px;
}

.network-tests__entry {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    gap: 12px;
    padding: 12px 0;
    border-top: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.network-tests__form fieldset {
    border: 0;
    margin: 0 0 14px;
    min-inline-size: 0;
}

.network-tests__form legend {
    font-weight: 700;
    margin-bottom: 8px;
}

.network-tests__columns {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 250px), 1fr));
    gap: 0 16px;
}
</style>
