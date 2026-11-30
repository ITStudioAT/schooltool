<template>
    <section class="network-tests mb-4" aria-labelledby="network-tests-heading">
        <header class="network-tests__header">
            <h2 id="network-tests-heading" class="d-sr-only">Netzwerktests</h2>
            <div class="network-tests__actions">
                <v-btn v-if="settings || error" variant="text" height="44" class="text-none"
                    :disabled="loading || busy || controlTestId !== null" prepend-icon="mdi-refresh" @click="load()">Aktualisieren</v-btn>
                <v-btn color="primary" prepend-icon="mdi-plus" height="44" class="text-none"
                    :disabled="!settings || loading || busy || controlTestId !== null" @click="newTest">Neuer Test</v-btn>
            </div>
        </header>
        <v-alert v-if="error" type="error" variant="tonal" class="mb-3">{{ error }}</v-alert>
        <v-progress-linear v-if="loading && !settings" indeterminate aria-label="Netzwerktests werden geladen" />
        <div v-else-if="settings && !tests.length && !error" class="network-tests__empty">
            <h3 class="text-subtitle-1 font-weight-bold">Noch keine Netzwerktests</h3>
            <p v-if="schoolScope.showNames" class="text-medium-emphasis">Für die ausgewählten Schulen sind keine Tests angelegt.</p>
        </div>
        <ul v-if="tests.length" class="network-tests__list" role="list">
            <li v-for="test in tests" :key="test.id">
                <article class="network-tests__entry" :aria-labelledby="`network-test-${test.id}`">
                    <div class="network-tests__main">
                        <div class="network-tests__identity">
                            <h3 :id="`network-test-${test.id}`" class="text-subtitle-1 font-weight-bold">{{ test.title }}</h3>
                            <p>{{ courseTitle(test.course) || 'Kurs nicht verfügbar' }}</p>
                            <p v-if="test.school" class="text-body-2 text-medium-emphasis">{{ test.school }}</p>
                        </div>
                        <v-chip :color="statuses[test.status].color" size="small" :variant="statuses[test.status].variant ?? 'tonal'">
                            {{ statuses[test.status].label }}
                        </v-chip>
                        <div class="text-body-2">
                            <p>{{ test.starts_at ? dateRange(test) : 'Manueller Start' }}</p>
                            <p v-if="test.status === 'paused'">Restzeit {{ networkRemainingTime(test.remaining_seconds) }}</p>
                            <p class="text-medium-emphasis">Dauer {{ test.duration_minutes }} Min.</p>
                        </div>
                        <div v-if="test.status !== 'scheduled'" class="network-tests__row-actions">
                            <NetworkTestControls v-if="test.status !== 'ended'" :test="test"
                                :disabled="busy || (controlTestId !== null && controlTestId !== test.id)"
                                @busy="setControlBusy(test.id, $event)" @updated="updateTest" @error="error = $event" />
                            <v-btn v-if="test.status !== 'waiting'" variant="outlined" height="44" class="text-none"
                                :disabled="busy || controlTestId !== null || test.preparation_blocked" @click="reviewTest = test">Abgaben anzeigen</v-btn>
                        </div>
                    </div>
                    <NetworkTestDropboxStatus v-if="test.dropbox_folder" :test="test" show-name class="mt-2"
                        :disabled="busy || controlTestId !== null" @updated="updateTest" />
                    <details class="network-tests__details">
                        <summary>Aufgaben und Punkte</summary>
                        <dl>
                            <div>
                                <dt>Netzwerk bauen</dt>
                                <dd>{{ test.points.build }} P. · {{ test.roomLabel }}</dd>
                            </div>
                            <div>
                                <dt>Fragen zu Geräten</dt>
                                <dd>{{ test.question_counts.device }} {{ test.question_counts.device === 1 ? 'Frage' : 'Fragen' }} · {{ test.points.device }} P.</dd>
                            </div>
                            <div>
                                <dt>Weitere Fragen</dt>
                                <dd>{{ test.question_counts.additional }} {{ test.question_counts.additional === 1 ? 'Frage' : 'Fragen' }} · {{ test.points.additional }} P.</dd>
                            </div>
                        </dl>
                    </details>
                </article>
            </li>
        </ul>
        <v-dialog v-model="editorOpen" max-width="700" scrollable :persistent="busy" aria-labelledby="new-network-test-title">
            <v-card v-if="form">
                <v-card-title id="new-network-test-title">Neuer Test</v-card-title>
                <v-card-text>
                    <v-alert v-if="!settings.courses.length" type="info" variant="tonal">
                        Dir ist in diesem Schuljahr kein Kurs zur Testanlage zugeordnet.
                    </v-alert>
                    <v-alert v-if="formError" class="mb-3" type="error" variant="tonal">{{ formError }}</v-alert>
                    <form id="new-network-test" @submit.prevent="createTest">
                        <NetworkTestFields v-model="form" :plans="settings.room_plans" :pool-sizes="poolSizes"
                            :timezone="settings.timezone" :errors="validation">
                            <v-select v-model="form.course_id" :items="settings.courses" :item-title="courseLabel" item-value="id"
                                label="Kurs" :error-messages="validation.course_id" />
                        </NetworkTestFields>
                    </form>
                </v-card-text>
                <v-card-actions class="justify-end flex-wrap ga-2">
                    <v-btn variant="text" height="44" class="text-none" :disabled="busy" @click="editorOpen = false">Abbrechen</v-btn>
                    <v-btn type="submit" form="new-network-test" color="primary" variant="flat" height="44" class="text-none"
                        :loading="busy" :disabled="!form.course_id || (form.room_plan_mode === 'fixed' && !form.room_plan) || !poolSizes">Test anlegen</v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>
        <NetworkTestSubmissions v-model="reviewTest" />
    </section>
</template>

<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import * as routes from '@/routes/admin/teaching-tools/network-tests'
import NetworkTestControls from './NetworkTestControls.vue'
import NetworkTestDropboxStatus from './NetworkTestDropboxStatus.vue'
import NetworkTestFields from './NetworkTestFields.vue'
import NetworkTestSubmissions from './NetworkTestSubmissions.vue'
import { defaultNetworkTestSettings, networkRemainingTime, networkTestStatusAt } from './networkTestDisplay'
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
const controlTestId = ref(null)
const reviewTest = ref(null)
const now = ref(null)
const tests = computed(() => {
    if (!settings.value) return []
    const { courses, room_plans: roomPlans } = settings.value
    return settings.value.tests.map(test => {
        const course = courses.find(item => item.id === test.course_id)
        return {
            ...test, course, status: networkTestStatusAt(test, now.value),
            school: schoolName(course?.school_id ?? schoolScope.value.currentSchoolId),
            roomLabel: test.room_plan_mode === 'random' ? 'Zufälliger Raumplan'
                : roomPlans.find(plan => plan.id === test.room_plan)?.title || 'Fixer Raumplan',
        }
    })
})
const statuses = {
    waiting: { label: 'Startbereit', color: 'primary' },
    scheduled: { label: 'Geplant', color: 'primary', variant: 'outlined' },
    running: { label: 'Läuft', color: 'success' },
    paused: { label: 'Pausiert', color: 'warning' },
    ended: { label: 'Beendet' },
}
const dateFormatter = computed(() => new Intl.DateTimeFormat('de-AT', {
    dateStyle: 'short', timeStyle: 'short', timeZone: settings.value?.timezone,
}))
let clockOffset
let timer
let refreshTimer
let listGeneration = 0
let poolGeneration = 0

onMounted(() => {
    load()
    timer = window.setInterval(updateClock, 500)
    refreshTimer = window.setInterval(() => {
        if (!document.hidden && !loading.value && !busy.value && !editorOpen.value && !reviewTest.value
            && controlTestId.value === null && settings.value?.tests.some(test =>
                test.status !== 'ended' || test.dropbox_folder?.status === 'pending')) {
            void load(true)
        }
    }, 5000)
})
watch(() => JSON.stringify(schoolScope.value.query), () => {
    settings.value = null
    void load()
})
watch([editorOpen, () => form.value?.course_id], loadCoursePoolSizes)
watch(() => Boolean(busy.value || editorOpen.value || controlTestId.value !== null || reviewTest.value), lockSchoolFilter)
onUnmounted(() => {
    listGeneration++
    poolGeneration++
    window.clearInterval(timer)
    window.clearInterval(refreshTimer)
    lockSchoolFilter(false)
})

function updateClock() {
    now.value = Number.isFinite(clockOffset) ? performance.now() + clockOffset : null
}

function courseTitle(course) {
    if (!course) return ''
    return course.classes?.length ? `${course.title} (${course.classes.join(', ')})` : course.title
}

function courseLabel(course) {
    if (!course) return ''
    const school = schoolName(course.school_id)
    return school ? `${courseTitle(course)} · ${school}` : courseTitle(course)
}

function dateRange(test) {
    const start = new Date(test.starts_at)
    return test.ends_at ? dateFormatter.value.formatRange(start, new Date(test.ends_at)) : dateFormatter.value.format(start)
}

async function load(quiet = false) {
    const generation = ++listGeneration
    if (!quiet) {
        loading.value = true
        error.value = ''
    }
    try {
        const { data } = await window.axios.get(routes.index.url(scoped.value ? { query: schoolScope.value.query } : undefined))
        if (generation !== listGeneration) return
        if (quiet && controlTestId.value !== null) return
        clockOffset = Date.parse(data.server_time) - performance.now()
        updateClock()
        settings.value = data
    } catch {
        if (!quiet && generation === listGeneration) error.value = 'Die Netzwerktests konnten nicht geladen werden.'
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
        ...defaultNetworkTestSettings(roomPlans), course_id: courses.length === 1 ? courses[0].id : null,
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

function updateTest(data) {
    listGeneration++
    loading.value = false
    clockOffset = Date.parse(data.server_time) - performance.now()
    updateClock()
    settings.value.tests = settings.value.tests.map(test => test.id === data.id ? data : test)
}

function setControlBusy(id, controlling) {
    if (controlling) controlTestId.value = id
    else if (controlTestId.value === id) controlTestId.value = null
}

</script>

<style scoped>
.network-tests {
    max-width: 1080px;
    padding-inline: 6px;
    container-type: inline-size;
}

.network-tests__header,
.network-tests__actions {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
}

.network-tests__header {
    justify-content: flex-end;
    margin-bottom: 12px;
}

.network-tests__list {
    display: grid;
    gap: 12px;
    list-style: none;
    padding: 0;
}

.network-tests__entry,
.network-tests__empty {
    border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    border-radius: 8px;
    background: rgb(var(--v-theme-surface));
    overflow-wrap: anywhere;
}

.network-tests__empty {
    padding: 24px 16px;
}

.network-tests__main {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    align-items: start;
    justify-items: start;
    gap: 10px 12px;
    padding: 14px 16px;
}

.network-tests__identity,
.network-tests__row-actions {
    grid-column: 1 / -1;
}

.network-tests__row-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
}

.network-tests__details {
    border-top: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.network-tests__details summary {
    box-sizing: border-box;
    min-height: 44px;
    padding: 11px 16px;
    cursor: pointer;
    font-size: .875rem;
    color: rgb(var(--v-theme-primary));
}

.network-tests__details dl {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 12rem), 1fr));
    gap: 12px 16px;
    padding: 0 16px 14px;
    font-size: .875rem;
}

.network-tests__details dt {
    font-weight: 600;
}

@container (min-width: 760px) {
    .network-tests__main {
        grid-template-columns: minmax(0, 1.5fr) minmax(6rem, .45fr) minmax(10rem, .85fr) 11rem;
        align-items: center;
        gap: 16px;
    }

    .network-tests__identity,
    .network-tests__row-actions {
        grid-column: auto;
    }

    .network-tests__row-actions {
        justify-self: end;
        justify-content: flex-end;
    }
}
</style>
