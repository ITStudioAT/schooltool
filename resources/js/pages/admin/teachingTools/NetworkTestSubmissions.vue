<template>
    <v-dialog :model-value="Boolean(test)" max-width="1100" scrollable :aria-labelledby="titleId"
        @update:model-value="!$event && (test = null)">
        <v-card v-if="test">
            <v-card-title :id="titleId" class="text-wrap">
                {{ title }} zu „{{ test.title }}“
            </v-card-title>
            <v-card-text>
                <NetworkTestTimeWindow v-if="!practical" :window="test" heading="Gemeinsames Zeitfenster" class="mb-4" />
                <p v-if="practical" class="mb-4">
                    <strong>Netzwerk bauen</strong><template v-if="test.points?.build != null"> · Maximal {{ formatPoints(test.points.build) }}</template>
                </p>
                <v-alert v-if="review?.error" type="error" variant="tonal" role="alert">{{ review.error }}</v-alert>
                <p v-else-if="!review || review.loading" role="status">Wird geladen …</p>
                <template v-else-if="practical">
                    <NetworkTestPracticalRoster :show-list="!selectedParticipant" :items="review.items" :statuses="participantStatuses"
                        :test-id="test.id" :maximum-points="test.points?.build" :question-points="test.points"
                        @select="openPracticalParticipant" />
                    <div v-if="selectedParticipant">
                        <v-btn type="button" variant="text" min-height="44" class="text-none mb-3" prepend-icon="mdi-arrow-left"
                            @click="showRoster">Zurück zur Liste</v-btn>
                        <h3 ref="participantHeading" tabindex="-1" class="text-h6">{{ selectedParticipant.student_name }}</h3>
                        <v-alert v-if="detail?.error" type="error" variant="tonal" role="alert">{{ detail.error }}</v-alert>
                        <p v-else-if="detail?.loading" role="status">Abgabe wird geladen …</p>
                        <NetworkTestPracticalAssessment v-else-if="detail?.data" :key="detail.id" :result="detail.data"
                            :maximum-points="test.points?.build" :submission="detail.data.submission" />
                    </div>
                </template>
                <template v-else-if="roster">
                    <template v-if="selectedParticipant">
                        <v-btn type="button" variant="text" min-height="44" class="text-none mb-3"
                            prepend-icon="mdi-arrow-left" @click="showRoster">Zurück zur Liste</v-btn>
                        <h3 ref="participantHeading" tabindex="-1" class="text-h6">{{ selectedParticipant.student_name }}</h3>
                        <p class="mb-4">{{ participantStatuses[selectedParticipant.status].label }}</p>
                        <v-alert v-if="detail?.error" type="error" variant="tonal" role="alert">{{ detail.error }}</v-alert>
                        <p v-else-if="detail?.loading" role="status">Abgabe wird geladen …</p>
                        <template v-else-if="detail?.data">
                            <NetworkTestTimeWindow v-if="detail.data.submission?.individual_window" :window="detail.data.submission.individual_window"
                                heading="Persönliches Zeitfenster dieser Abgabe" class="mb-3" />
                            <p v-if="detail.data.submission?.completed_at" class="text-body-2 mb-4">
                                {{ submissionLabel(detail.data.submission) }}
                            </p>
                            <NetworkTestWork :key="detail.id" :test="detail.data"
                                :answers="answerMap(detail.data.answers ?? [])" :plan="detail.data.room_plan_state" read-only show-missing-plan />
                        </template>
                        <p v-else-if="selectedParticipant.status === 'in_progress'">Die Bearbeitung läuft. Es liegt noch keine abgeschlossene Abgabe vor.</p>
                        <p v-else>Für diese Person liegt keine Abgabe vor.</p>
                    </template>
                    <template v-else-if="review.items.length">
                        <h3 class="text-subtitle-1 font-weight-bold mb-2">Schüler:innen</h3>
                        <ul class="network-submissions__roster" role="list">
                            <li v-for="participant in review.items" :key="participant.id">
                                <v-btn :id="rosterButtonId(participant.id)" type="button" block variant="text"
                                    min-height="48" class="network-submissions__row text-none" @click="openParticipant(participant)">
                                    <span class="network-submissions__name">{{ participant.student_name }}</span>
                                    <v-chip size="small" variant="tonal" :color="participantStatuses[participant.status].color">
                                        {{ participantStatuses[participant.status].label }}
                                    </v-chip>
                                    <v-icon icon="mdi-chevron-right" size="18" aria-hidden="true" />
                                </v-btn>
                            </li>
                        </ul>
                    </template>
                    <p v-else>Für diesen Test sind keine Schüler:innen zugeordnet.</p>
                </template>
                <v-alert v-else-if="detail?.error" type="error" variant="tonal" role="alert">{{ detail.error }}</v-alert>
                <p v-else-if="!review.items.length">Es liegen noch keine abgeschlossenen Versuche vor.</p>
                <template v-else>
                    <v-select :model-value="detail?.id" :items="review.items" item-title="student_name"
                        item-value="id" label="Abgabe auswählen" @update:model-value="loadAttempt" />
                    <p v-if="detail?.loading" role="status">Abgabe wird geladen …</p>
                    <template v-else-if="detail?.data">
                        <NetworkTestTimeWindow v-if="detail.data.submission?.individual_window" :window="detail.data.submission.individual_window"
                            heading="Persönliches Zeitfenster dieser Abgabe" class="mb-3" />
                        <p v-if="detail.data.submission?.completed_at" class="text-body-2 mb-4">{{ submissionLabel(detail.data.submission) }}</p>
                        <NetworkTestWork :key="detail.id" :test="detail.data"
                            :answers="answerMap(detail.data.answers)" :plan="detail.data.room_plan_state" read-only />
                    </template>
                </template>
            </v-card-text>
            <v-card-actions class="justify-end">
                <v-btn height="44" class="text-none" @click="test = null">Schließen</v-btn>
            </v-card-actions>
        </v-card>
    </v-dialog>
</template>

<script setup>
import { computed, nextTick, ref, useId, watch } from 'vue'
import { attempt, attempts, participants } from '@/routes/admin/teaching-tools/network-tests'
import NetworkTestPracticalAssessment from './NetworkTestPracticalAssessment.vue'
import NetworkTestPracticalRoster from './NetworkTestPracticalRoster.vue'
import { formatViennaDateTime } from '@/helpers/date'
import NetworkTestWork from './NetworkTestWork.vue'
import NetworkTestTimeWindow from './NetworkTestTimeWindow.vue'
import { answerMap, formatPoints } from './networkTestDisplay'

const props = defineProps({ mode: { type: String, default: 'submission' } })
const test = defineModel({ type: Object, default: null })
const practical = computed(() => props.mode === 'practical')
const roster = computed(() => props.mode === 'roster')
const participantStatuses = {
    submitted: { label: 'Abgegeben', color: 'success' },
    in_progress: { label: 'In Bearbeitung', color: 'primary' },
    reopening_waiting: { label: 'Wartet auf persönlichen Start' },
    reopening_scheduled: { label: 'Persönlicher Start geplant' },
    not_started: { label: 'Noch nicht begonnen' },
    missing: { label: 'Keine Abgabe' },
    timeout: { label: 'Zeit abgelaufen', color: 'warning' },
    stopped: { label: 'Test beendet', color: 'warning' },
}
const title = computed(() => practical.value ? 'Praktische Auswertung' : 'Abgaben')
const titleId = useId()
const review = ref(null)
const detail = ref(null)
const selectedParticipant = ref(null)
const participantHeading = ref(null)

watch(test, async selected => {
    review.value = null
    detail.value = null
    selectedParticipant.value = null
    if (!selected) return
    review.value = { loading: true, items: [], error: '' }
    const current = review.value
    try {
        const route = roster.value || practical.value ? participants : attempts
        const { data } = await window.axios.get(route.url(selected.id))
        current.items = data
    } catch {
        current.error = roster.value || practical.value ? 'Die Schülerliste konnte nicht geladen werden.' : 'Die Abgaben konnten nicht geladen werden.'
    } finally {
        current.loading = false
    }
})

function submissionLabel(submission) {
    const label = submission.completion_reason === 'submitted' ? 'Abgegeben am' : 'Abgeschlossen am'
    return `${label} ${formatViennaDateTime(submission.completed_at)}`
}

function rosterButtonId(id) {
    return `${titleId}-student-${id}`
}

async function openParticipant(person) {
    selectedParticipant.value = person
    if (person.attempt_id !== null) void loadAttempt(person.attempt_id)
    await nextTick()
    participantHeading.value?.focus()
}

async function openPracticalParticipant(person, data, focusId) {
    selectedParticipant.value = { ...person, focusId }
    detail.value = { id: person.attempt_id, loading: false, data, error: '' }
    await nextTick()
    participantHeading.value?.focus()
}

async function showRoster() {
    const id = selectedParticipant.value.focusId ?? rosterButtonId(selectedParticipant.value.id)
    selectedParticipant.value = null
    detail.value = null
    await nextTick()
    document.getElementById(id)?.focus()
}

async function loadAttempt(id) {
    detail.value = { id, loading: true, data: null, error: '' }
    const current = detail.value
    try {
        const { data } = await window.axios.get(attempt.url({ networkTest: test.value.id, attempt: id }))
        current.data = data
    } catch {
        current.error = 'Die Abgabe konnte nicht geladen werden.'
    } finally {
        current.loading = false
    }
}
</script>

<style scoped>
.network-submissions__roster {
    list-style: none;
    padding: 0;
}

.network-submissions__roster li + li {
    border-top: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.network-submissions__row {
    height: auto;
    padding-block: 8px;
}

.network-submissions__row :deep(.v-btn__content) {
    display: flex;
    width: 100%;
    gap: 12px;
}

.network-submissions__name {
    flex: 1;
    white-space: normal;
    overflow-wrap: anywhere;
    text-align: start;
}
</style>
