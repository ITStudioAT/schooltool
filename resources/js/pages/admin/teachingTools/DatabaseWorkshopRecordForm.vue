<template>
    <form class="workshop-form record-form" @submit.prevent="save">
        <h3>{{ record ? 'Datensatz bearbeiten' : 'Neuer Datensatz' }}</h3>
        <div class="record-fields">
            <div v-for="input in inputs" :key="input.id" class="record-field" role="group" :aria-labelledby="`${input.id}-label`">
                <div class="record-field-label">
                    <label :id="`${input.id}-label`" :for="input.id">{{ input.field.name }}</label>
                    <code :id="`${input.id}-type`">{{ input.field.type || 'ohne Typ' }}</code>
                </div>
                <div class="record-field-controls" :class="{ 'implicit-value': input.mode !== 'value' }">
                    <select v-if="input.boolean" :id="input.id" :value="displayValue(input)" :required="input.mode === 'value'"
                        :aria-describedby="`${input.id}-type`" :disabled="busy" @change="setValue(input, $event.target.value)">
                        <option value="" disabled>{{ placeholder(input) || 'Ja oder Nein wählen' }}</option>
                        <option value="1">Ja (1)</option>
                        <option value="0">Nein (0)</option>
                        <option v-if="input.otherBooleanValue" :value="input.originalValue">{{ input.originalValue }}</option>
                    </select>
                    <input v-else-if="input.scalar" :id="input.id" type="text" :value="displayValue(input)"
                        :placeholder="placeholder(input)" :aria-describedby="`${input.id}-type`" :disabled="busy"
                        spellcheck="false" @input="setValue(input, $event.target.value)" />
                    <textarea v-else :id="input.id" rows="1" :value="displayValue(input)" :placeholder="placeholder(input)"
                        :aria-describedby="`${input.id}-type`" :disabled="busy" spellcheck="false"
                        @input="setValue(input, $event.target.value)" />
                    <div v-if="input.nullable || input.canOmit" class="record-value-options">
                        <button v-if="input.nullable" type="button" class="value-option" :aria-pressed="input.mode === 'null'"
                            :disabled="busy" title="Kein Wert (SQL NULL)" @click="toggleMode(input, 'null')">NULL</button>
                        <button v-if="input.canOmit" type="button" class="value-option" :aria-pressed="input.mode === 'omit'"
                            :disabled="busy" :title="input.field.automatic ? 'SQLite vergibt die ID' : `Tabellenstandard ${input.field.fallback}`"
                            @click="toggleMode(input, 'omit')">{{ input.field.automatic ? 'Auto-ID' : 'Standardwert' }}</button>
                    </div>
                </div>
            </div>
        </div>
        <div class="form-actions">
            <button type="submit" class="control primary" :disabled="busy">{{ record ? 'Änderungen speichern' : 'Datensatz einfügen' }}</button>
            <button type="button" class="control" @click="emit('cancel')">Abbrechen</button>
        </div>
    </form>
</template>

<script setup>
import { ref, useId } from 'vue'
import { fieldText } from './databaseWorkshopSchema'

const props = defineProps({ fields: { type: Array, required: true }, record: { type: Object, default: null }, busy: Boolean })
const emit = defineEmits(['save', 'cancel'])
const formId = useId()
const inputs = ref(props.fields.flatMap((field, index) => {
    if (field.generated) return []
    const stored = props.record?.values[index]
    const type = field.type.toUpperCase()
    const boolean = type === 'BOOLEAN'
    const value = typeof stored === 'boolean' && boolean ? String(Number(stored)) : fieldText(stored ?? null)
    const nullable = !field.required && !field.automatic && (!field.primary || stored === null)
    const canOmit = !props.record && (field.automatic || typeof field.fallback === 'string')
    const mode = props.record ? (stored === null ? 'null' : 'value')
        : (canOmit ? 'omit' : nullable ? 'null' : 'value')
    const scalarType = /^(?:INTEGER|\w*INT|YEAR|REAL|FLOAT|DOUBLE|DECIMAL|NUMERIC|DATE|TIME|DATETIME|TIMESTAMP)\b/
    const scalar = scalarType.test(type) && !/[\r\n]/.test(value)
    return [{ id: `${formId}-${index}`, field, type, boolean, nullable, canOmit, scalar, mode, value,
        originalMode: mode, originalValue: value, otherBooleanValue: boolean && value !== '' && !['0', '1'].includes(value) }]
}))

function displayValue(input) {
    return input.mode === 'value' ? input.value : ''
}

function setValue(input, value) {
    input.mode = 'value'
    input.value = value
}

function toggleMode(input, mode) {
    input.mode = input.mode === mode ? 'value' : mode
}

function placeholder(input) {
    if (input.mode === 'null') return 'Kein Wert'
    if (input.mode === 'omit') return input.field.automatic ? 'Wird vergeben' : 'Tabellenstandard'
    if (input.type.includes('BLOB')) return 'Hex, z. B. 89504E47'
    if (/^(DATETIME|TIMESTAMP)/.test(input.type)) return '2025-09-10 14:30:00'
    if (input.type.startsWith('DATE')) return '2025-09-10'
    if (input.type.startsWith('TIME')) return '14:30:00'
    if (input.type.startsWith('JSON')) return '["de", "en"]'
    return ''
}

function save() {
    const changes = inputs.value.filter(input => !props.record || input.mode !== input.originalMode
        || (input.mode === 'value' && input.value !== input.originalValue))
    emit('save', changes.map(input => ({ name: input.field.name, mode: input.mode, value: input.value })))
}
</script>

<style scoped>
.record-fields { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(255px, 100%), 1fr)); gap: 14px 18px; }
.record-field { display: grid; align-content: start; gap: 5px; min-width: 0; }
.record-field-label { display: flex; flex-wrap: wrap; align-items: baseline; gap: 2px 8px; overflow-wrap: anywhere; }
.record-field-label label { color: var(--ink); font-size: .88rem; font-weight: 680; }
.record-field-label code { color: var(--muted); font-size: .75rem; }
.record-field-controls { display: flex; flex-wrap: wrap; align-items: flex-start; gap: 6px; min-width: 0; }
.record-field-controls :is(input, select, textarea) { flex: 1 1 7rem; width: auto; font-size: .88rem; }
.record-field-controls textarea { field-sizing: content; resize: vertical; max-block-size: 9rem; }
.record-field-controls.implicit-value select, .record-field-controls :is(input, textarea)::placeholder { color: var(--muted); }
.record-value-options { display: flex; flex-wrap: wrap; gap: 4px; }
.value-option {
    min-height: 42px; padding: 5px 8px; border: 1px solid var(--line); border-radius: 6px;
    background: white; color: var(--muted); font-size: .78rem; font-weight: 650; cursor: pointer;
}
.value-option:hover:not(:disabled) { border-color: var(--accent); }
.value-option[aria-pressed='true'] { border-color: #7aa4a5; color: var(--accent); background: var(--wash); }
.value-option:disabled { opacity: .53; cursor: default; }
</style>
