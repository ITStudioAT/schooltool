<template>
    <section aria-label="Netzwerk bauen" class="network-practical"
        :class="{ 'network-practical--score-only': scoreOnly }" :aria-hidden="scoreOnly || undefined" :inert="scoreOnly">
        <p v-if="submission && !scoreOnly" class="text-body-2">
            {{ completionLabels[submission.completion_reason] ?? 'Abgeschlossen' }}
            <template v-if="submission.completed_at"> · {{ formatViennaDateTime(submission.completed_at) }}</template>
        </p>
        <p v-if="!result.room_plan_state" role="status">Für diesen Versuch ist kein Raumplan gespeichert.</p>
        <p v-else-if="result.room_plan_mode === 'random' && !result.room_layout" role="status">
            Die zugewiesene Raumplanvariante fehlt.
        </p>
        <p v-else-if="!editor || !supportedDraft" role="status">Dieser gespeicherte Raumplan kann nicht geprüft werden.</p>
        <template v-else>
            <div v-if="!scoreOnly" class="network-practical__heading">
                <h3 class="text-subtitle-1 font-weight-bold">Praktische Kriterien</h3>
                <p v-if="completion" role="status">{{ fulfilled }} von {{ roomPlanTaskSteps.length }} erfüllt</p>
                <p v-else role="status">Raumplan wird geprüft …</p>
            </div>
            <p v-if="!scoreOnly && score?.earned != null" class="text-subtitle-1 font-weight-bold" role="status">
                {{ formatPoints(score.earned) }} erreicht · maximal {{ formatPoints(maximumPoints) }}
            </p>
            <ul v-if="!scoreOnly && score" class="network-practical__criteria" role="list">
                <li v-for="criterion in score.criteria" :key="criterion.id">
                    <div>
                        <div>{{ criterion.title }}</div>
                        <div class="text-caption text-medium-emphasis">
                            {{ criterion.weight }} %
                            <template v-if="criterion.points !== null"> · {{ formatPoints(criterion.points) }} möglich</template>
                        </div>
                    </div>
                    <div class="network-practical__outcome">
                        <span v-if="criterion.points !== null" class="text-body-2">
                            {{ formatPoints(criterion.points) }} {{ criterion.fulfilled ? 'erreicht' : criterion.points === '1' ? 'fehlt' : 'fehlen' }}
                        </span>
                        <v-chip size="small" variant="tonal" :color="criterion.fulfilled ? 'success' : undefined">
                            {{ criterion.fulfilled ? 'Erfüllt' : 'Offen' }}
                        </v-chip>
                    </div>
                </li>
            </ul>
            <component :is="editor" :server-draft="result.room_plan_state" :room-layout="result.room_layout"
                heading-tag="h3" read-only report-tasks @tasks-checked="completion = $event" />
        </template>
    </section>
</template>

<script setup>
import { computed, shallowRef, watch } from 'vue'
import { formatViennaDateTime } from '@/helpers/date'
import { floorLayoutVersion } from './networkRoomPlanDraft'
import { networkRoomPlanEditor } from './networkRoomPlanEditors'
import { roomPlanPracticalScore, roomPlanTaskSteps } from './networkRoomPlanTasks'
import { formatPoints } from './networkTestDisplay'

const props = defineProps({ result: { type: Object, required: true }, submission: Object, maximumPoints: Number, scoreOnly: Boolean })
const emit = defineEmits(['score-ready'])
const completionLabels = { submitted: 'Abgegeben', timeout: 'Mit Fristablauf abgeschlossen', stopped: 'Mit Testende abgeschlossen' }
const completion = shallowRef(null)
const editor = computed(() => props.result.room_plan === 1 ? networkRoomPlanEditor(props.result.room_plan) : undefined)
const supportedDraft = computed(() => {
    const draft = props.result.room_plan_state
    return [1, floorLayoutVersion].includes(draft?.floorLayoutVersion)
        && Array.isArray(draft.placements) && Array.isArray(draft.connections)
})
const fulfilled = computed(() => roomPlanTaskSteps.filter(({ id }) => completion.value?.[id]).length)
const score = computed(() => completion.value ? roomPlanPracticalScore(props.maximumPoints, completion.value) : null)
if (props.scoreOnly) {
    const canEvaluate = computed(() => Boolean(editor.value && supportedDraft.value
        && (props.result.room_plan_mode !== 'random' || props.result.room_layout)))
    watch([canEvaluate, score], ([eligible, result]) => {
        if (!eligible || result) emit('score-ready', result?.earned ?? null, result?.criteria ?? [])
    }, { immediate: true })
}
</script>

<style scoped>
.network-practical { display: grid; gap: 12px; }
.network-practical--score-only {
    position: absolute;
    inset-inline-start: -10000px;
    inset-block-start: 0;
    width: 720px;
    visibility: hidden;
    pointer-events: none;
}
.network-practical__heading,
.network-practical__criteria li {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 4px 12px;
}
.network-practical__criteria {
    list-style: none;
    border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    border-radius: 8px;
    padding: 0 12px;
}
.network-practical__criteria li { padding-block: 8px; }
.network-practical__criteria li + li { border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)); }
.network-practical__outcome { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
</style>
