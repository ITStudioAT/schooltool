<template>
    <div class="network-test-fields">
        <v-text-field v-model="form.title" label="Testtitel" maxlength="120" required :error-messages="errors.title" />
        <slot />
        <fieldset>
            <legend>Netzwerk bauen</legend>
            <div class="network-test-fields__columns">
                <v-select v-model="form.room_plan_mode" :items="roomModes" label="Raumplan-Modus"
                    :error-messages="errors.room_plan_mode"
                    :hint="form.room_plan_mode === 'random' ? 'Jede Person erhält eine eigene Variante.' : undefined"
                    :persistent-hint="form.room_plan_mode === 'random'" />
                <v-select v-if="form.room_plan_mode === 'fixed'" v-model="form.room_plan" :items="plans" item-title="title"
                    item-value="id" label="Raumplan" :error-messages="errors.room_plan" />
                <v-text-field v-model.number="form.points.build" type="number" min="0" max="10000" step="any"
                    label="Maximalpunkte Netzwerkbau" required :error-messages="errors['points.build']" />
            </div>
        </fieldset>
        <fieldset v-for="section in sections" :key="section.id">
            <legend>{{ section.label }}</legend>
            <div class="network-test-fields__columns">
                <v-text-field v-model.number="form.question_counts[section.id]" type="number" min="0"
                    :max="poolSizes?.[section.id]" label="Anzahl der Fragen" required :disabled="!poolSizes"
                    :hint="poolSizes ? `${poolSizes[section.id]} verfügbar` : ''" persistent-hint
                    :error-messages="errors[`question_counts.${section.id}`]" />
                <v-text-field v-model.number="form.points[section.id]" type="number" min="0" max="10000" step="any"
                    :label="`Maximalpunkte ${section.pointsLabel}`" required
                    :error-messages="errors[`points.${section.id}`]" />
            </div>
        </fieldset>
        <fieldset>
            <legend>Start und Dauer</legend>
            <NetworkTestTimingFields v-model="form" :timezone="timezone" :errors="errors" />
        </fieldset>
    </div>
</template>

<script setup>
import NetworkTestTimingFields from './NetworkTestTimingFields.vue'
import { networkQuestionSections as sections } from './networkTestDisplay'

const form = defineModel({ type: Object, required: true })
defineProps({
    plans: { type: Array, required: true },
    poolSizes: { type: Object, default: null },
    timezone: { type: String, required: true },
    errors: { type: Object, default: () => ({}) },
})

const roomModes = [{ title: 'Fixer Raumplan', value: 'fixed' }, { title: 'Zufälliger Raumplan', value: 'random' }]

</script>

<style scoped>
.network-test-fields fieldset {
    border: 0;
    margin: 0 0 14px;
    min-inline-size: 0;
}

.network-test-fields legend {
    font-weight: 700;
    margin-bottom: 8px;
}

.network-test-fields__columns {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 250px), 1fr));
    gap: 0 16px;
}
</style>
