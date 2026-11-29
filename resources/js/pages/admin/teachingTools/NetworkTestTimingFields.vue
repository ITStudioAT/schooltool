<template>
    <div class="network-test-timing-fields">
        <v-select v-model="form.start_mode" :items="startModes" label="Startart"
            :error-messages="errors.start_mode" :readonly="readonly" />
        <v-text-field v-model.number="form.duration_minutes" type="number" label="Dauer in Minuten"
            min="1" max="1440" required :error-messages="errors.duration_minutes" :readonly="readonly" />
    </div>
    <v-text-field v-if="form.start_mode === 'scheduled'" v-model="form.scheduled_start" type="datetime-local"
        label="Starttermin" active required :hint="timezone" persistent-hint
        :error-messages="errors.scheduled_start" :readonly="readonly" />
</template>

<script setup>
const form = defineModel({ type: Object, required: true })
defineProps({
    timezone: { type: String, required: true },
    errors: { type: Object, default: () => ({}) },
    readonly: Boolean,
})

const startModes = [{ title: 'Manuell', value: 'manual' }, { title: 'Termin festlegen', value: 'scheduled' }]
</script>

<style scoped>
.network-test-timing-fields {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 250px), 1fr));
    gap: 0 16px;
}
</style>
