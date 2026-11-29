<template>
    <div class="network-test-work">
        <section class="network-test-work__part">
            <div class="network-test-work__heading">
                <h2>Netzwerk bauen</h2>
                <span>{{ formatPoints(test.points.build) }}</span>
            </div>
            <p v-if="showMissingPlan && !plan">Es wurde kein Netzwerkstand gespeichert.</p>
            <NetworkTestPracticalAssessment v-else-if="showPracticalResult" :result="{ ...test, room_plan_state: plan }"
                :maximum-points="test.points.build" />
            <component :is="editor" v-else-if="editor" :server-draft="plan" :read-only="readOnly" :room-layout="test.room_layout"
                :build-points="test.points.build"
                heading-tag="h3" @draft-change="$emit('plan-change', $event)" />
            <v-alert v-else type="error" variant="tonal">Der Raumplan konnte nicht geladen werden.</v-alert>
        </section>
        <section v-for="section in activeSections" :key="section.id" class="network-test-work__part">
            <div class="network-test-work__heading">
                <h2>{{ section.label }}</h2>
                <span>{{ test.points[section.id] }} P.</span>
            </div>
            <div v-for="(question, index) in test.questions[section.id]" :key="question.id" class="network-test-work__question">
                <label :for="questionId(question.id)">{{ index + 1 }}. {{ question.question }}</label>
                <textarea :id="questionId(question.id)" rows="3" maxlength="4000"
                    :value="answers[question.id] ?? ''" :readonly="readOnly" @input="$emit('answer', question.id, $event.target.value)" />
            </div>
        </section>
    </div>
</template>

<script setup>
import { computed, useId } from 'vue'
import NetworkTestPracticalAssessment from './NetworkTestPracticalAssessment.vue'
import { networkRoomPlanEditor } from './networkRoomPlanEditors'
import { formatPoints, networkQuestionSections } from './networkTestDisplay'

const props = defineProps({
    test: { type: Object, required: true },
    plan: { type: Object, default: null },
    answers: { type: Object, required: true },
    readOnly: Boolean,
    showPracticalResult: Boolean,
    showMissingPlan: Boolean,
})
defineEmits(['answer', 'plan-change'])
const instanceId = useId()
const editor = computed(() => networkRoomPlanEditor(props.test.room_plan))
const activeSections = computed(() => networkQuestionSections.filter(section => props.test.questions[section.id].length))

function questionId(id) {
    return `${instanceId}-question-${id}`
}
</script>

<style scoped>
.network-test-work__part {
    margin-block: 20px;
}

.network-test-work__heading {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: baseline;
    gap: 8px;
    border-bottom: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    margin-bottom: 12px;
    padding-bottom: 6px;
}

.network-test-work__heading h2 {
    font-size: 1.2rem;
}

.network-test-work__question {
    max-width: 70ch;
    margin-block: 12px;
}

.network-test-work__question label {
    display: block;
    font-weight: 600;
    margin-bottom: 6px;
}

.network-test-work__question textarea {
    width: 100%;
    resize: vertical;
    border: 1px solid rgba(var(--v-border-color), .45);
    border-radius: 4px;
    padding: 8px 10px;
}

.network-test-work__question textarea:focus-visible {
    outline: 2px solid rgb(var(--v-theme-primary));
    outline-offset: 1px;
}
</style>
