<template>
    <form class="workshop-form" @submit.prevent="save">
        <h3>{{ record ? 'Datensatz bearbeiten' : 'Neuer Datensatz' }}</h3>
        <p v-if="!record && fields.some(field => field.automatic)" class="hint">
            Lass die ID auf „Automatisch“, damit SQLite sie beim Einfügen vergibt.
        </p>
        <div class="record-fields">
            <fieldset v-for="input in inputs" :key="input.field.name" class="record-field">
                <legend>{{ input.field.name }} <code>{{ input.field.type || 'ohne Typ' }}</code></legend>
                <label class="field">Eingabe
                    <select v-model="input.mode">
                        <option value="value">Eigener Wert</option>
                        <option v-if="!input.field.required && (!input.field.primary || input.field.automatic)" value="null">NULL</option>
                        <option v-if="!record" value="omit">{{ input.field.automatic ? 'Automatisch' : 'Standardwert der Tabelle' }}</option>
                    </select>
                </label>
                <label v-if="input.mode === 'value'" class="field">Wert für {{ input.field.name }}
                    <select v-if="input.field.type.toUpperCase() === 'BOOLEAN'" v-model="input.value" required>
                        <option value="" disabled>Wählen</option><option value="1">Ja (1)</option><option value="0">Nein (0)</option>
                    </select>
                    <textarea v-else v-model="input.value" rows="2" :placeholder="placeholder(input.field.type)" spellcheck="false" />
                </label>
            </fieldset>
        </div>
        <div class="form-actions">
            <button type="submit" class="control primary" :disabled="busy">{{ record ? 'Änderungen speichern' : 'Datensatz einfügen' }}</button>
            <button type="button" class="control" @click="emit('cancel')">Abbrechen</button>
        </div>
    </form>
</template>

<script setup>
import { ref } from 'vue'
import { fieldText } from './databaseWorkshopSchema'

const props = defineProps({ fields: { type: Array, required: true }, record: { type: Object, default: null }, busy: Boolean })
const emit = defineEmits(['save', 'cancel'])
const inputs = ref(props.fields.flatMap((field, index) => {
    if (field.generated) return []
    const stored = props.record?.values[index]
    const mode = props.record ? (stored === null ? 'null' : 'value')
        : (field.required && !field.automatic && field.fallback === null ? 'value' : 'omit')
    const value = stored === undefined ? '' : fieldText(stored)
    return [{ field, mode, value, originalMode: mode, originalValue: value }]
}))

function placeholder(type) {
    const upper = type.toUpperCase()
    if (upper.includes('BLOB')) return 'Hexadezimal, z. B. 89504E47'
    if (upper.startsWith('DATETIME') || upper.startsWith('TIMESTAMP')) return '2025-09-10 14:30:00'
    if (upper.startsWith('DATE')) return '2025-09-10'
    if (upper.startsWith('TIME')) return '14:30:00'
    if (upper.startsWith('JSON')) return '["de", "en"]'
    return ''
}

function save() {
    const changes = inputs.value.filter(input => !props.record || input.mode !== input.originalMode || input.value !== input.originalValue)
    emit('save', changes.map(input => ({ name: input.field.name, mode: input.mode, value: input.value })))
}
</script>
