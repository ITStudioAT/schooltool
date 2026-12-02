<template>
    <div>
        <div v-if="showList">
            <h3 class="text-subtitle-1 font-weight-bold mb-2">Punkte je Schüler:in</h3>
            <p v-if="!items.length">Für diesen Test sind keine Schüler:innen zugeordnet.</p>
            <ul v-else class="network-practical-roster" role="list">
                <li v-for="person in items" :key="person.id">
                    <div class="network-practical-roster__person">
                        <div class="font-weight-medium">{{ person.student_name }}</div>
                        <div class="text-body-2 text-medium-emphasis">{{ statuses[person.status].label }}</div>
                    </div>
                    <template v-if="person.assessment?.non_submission">
                        <div>
                            <div class="text-caption text-medium-emphasis">Kriterium</div>
                            <div class="text-body-2">Nicht abgegeben</div>
                        </div>
                        <div>
                            <div class="text-caption text-medium-emphasis">Erreicht</div>
                            <div class="text-body-2">0</div>
                        </div>
                    </template>
                    <template v-else>
                        <div>
                            <div class="text-caption text-medium-emphasis">Praxis</div>
                            <div class="text-body-2">{{ scoreLabel(person) }}</div>
                        </div>
                        <div>
                            <div class="text-caption text-medium-emphasis">Fragenpunkte</div>
                            <div v-if="person.assessment?.question_minor != null" class="text-body-2">
                                {{ formatPoints(person.assessment.question_minor / 100) }}<template v-if="questionMaximum !== null"> · max. {{ formatPoints(questionMaximum) }}</template>
                            </div>
                            <div v-else class="text-caption text-medium-emphasis">
                                Noch nicht ausgewertet<template v-if="questionMaximum !== null"> · max. {{ formatPoints(questionMaximum) }}</template>
                            </div>
                            <div v-if="person.assessment" class="text-body-2 mt-1">Gesamt {{ formatPoints(person.assessment.total_minor / 100) }}</div>
                        </div>
                    </template>
                    <v-btn v-if="results[person.id]?.data" :id="buttonId(person.id)" type="button" variant="text" min-height="44"
                        class="text-none network-practical-roster__detail" :aria-label="'Praxisdetails für ' + person.student_name"
                        @click="emit('select', person, results[person.id].data, buttonId(person.id))">Details</v-btn>
                </li>
            </ul>
        </div>
        <NetworkTestPracticalAssessment v-if="current" :key="current.id" :result="current.data" score-only
            :maximum-points="maximumPoints" @score-ready="recordScore" />
    </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, shallowRef, useId } from 'vue'
import { practicalAttempt } from '@/routes/admin/teaching-tools/network-tests'
import NetworkTestPracticalAssessment from './NetworkTestPracticalAssessment.vue'
import { formatNetworkQuestionMaximum, formatPoints } from './networkTestDisplay'

const props = defineProps({
    items: { type: Array, required: true },
    showList: Boolean,
    statuses: { type: Object, required: true },
    testId: { type: [Number, String], required: true },
    maximumPoints: Number,
    questionPoints: Object,
})
const questionMaximum = computed(() => formatNetworkQuestionMaximum(props.questionPoints))
const emit = defineEmits(['select'])
const id = useId()
const results = reactive({})
const current = shallowRef(null)
const submitted = computed(() => props.items.filter(person => person.attempt_id != null))
const controller = new AbortController()
let cursor = 0
let renderTimeout

onMounted(loadNext)
onBeforeUnmount(() => {
    controller.abort()
    window.clearTimeout(renderTimeout)
})

function buttonId(personId) {
    return `${id}-practice-${personId}`
}

function scoreLabel(person) {
    if (person.attempt_id == null) return 'Punkte offen'
    const result = results[person.id]
    if (result?.error) return 'Auswertung nicht verfügbar'
    if (!result) return 'Wird geprüft …'
    if (result.score === null) return 'Punkte offen'
    return `${formatPoints(result.score)} · max. ${formatPoints(props.maximumPoints)}`
}

async function loadNext() {
    while (cursor < submitted.value.length && !controller.signal.aborted) {
        const person = submitted.value[cursor++]
        try {
            const { data } = await window.axios.get(practicalAttempt.url({ networkTest: props.testId, attempt: person.attempt_id }),
                { signal: controller.signal, timeout: 8000 })
            if (controller.signal.aborted) return
            current.value = { id: person.id, data }
            renderTimeout = window.setTimeout(() => recordScore(null), 5000)
            return
        } catch {
            if (controller.signal.aborted) return
            results[person.id] = { error: true }
        }
    }
}

function recordScore(score) {
    if (!current.value || controller.signal.aborted) return
    window.clearTimeout(renderTimeout)
    results[current.value.id] = { data: current.value.data, score }
    current.value = null
    void loadNext()
}
</script>

<style scoped>
.network-practical-roster {
    list-style: none;
    padding: 0;
}
.network-practical-roster li {
    display: grid;
    grid-template-columns: minmax(0, 2fr) repeat(2, minmax(0, 1.25fr)) 72px;
    align-items: center;
    gap: 6px 16px;
    padding-block: 8px;
    min-height: 48px;
}
@media (max-width: 600px) {
    .network-practical-roster li { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .network-practical-roster__person { grid-column: 1 / -1; }
    .network-practical-roster__detail { justify-self: start; }
}
.network-practical-roster li + li {
    border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}
</style>
