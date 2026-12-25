<template>
    <form class="workshop-form" @submit.prevent="emit('save', changes)">
        <h3>Feld „{{ field.name }}“ bearbeiten</h3>
        <div class="column-inputs">
            <label class="field">Feldname<input v-model="name" required maxlength="80" /></label>
            <label class="field">Datentyp
                <select v-model="type" :disabled="field.generated" :aria-describedby="shownType ? typeHintId : undefined"
                    @change="args = typeDetails?.args ?? ''">
                    <option value="">{{ field.type || 'Ohne Typangabe' }} beibehalten</option>
                    <option v-for="item in columnTypes" :key="item.key">{{ item.key }}</option>
                </select>
            </label>
            <label v-if="typeDetails?.args" class="field">
                {{ parameterLabels[type] }}
                <input v-model="args" required maxlength="200" />
            </label>
            <label class="field">Standardwert (SQL)
                <input v-model="fallback" :disabled="field.generated" placeholder="z. B. 0 oder 'Offen'" />
            </label>
        </div>
        <p v-if="shownType" :id="typeHintId" class="hint">
            <template v-if="shownType.range"><strong>Wertebereich:</strong> {{ shownType.range }}. </template>
            {{ shownType.description }}
        </p>
        <div class="column-options">
            <label><input v-model="primary" type="checkbox" :disabled="!primaryEditable" /> Primärschlüssel</label>
            <label><input v-model="autoIncrement" type="checkbox" :disabled="!automaticAllowed" /> Auto-Increment</label>
            <label><input v-model="required" type="checkbox" /> Pflichtfeld</label>
            <label><input v-model="unique" type="checkbox" /> Eindeutig</label>
        </div>
        <p v-if="otherKeyFields" class="hint">Der Schlüssel enthält weitere Felder. Seine Zusammensetzung lässt sich im SQL-Editor ändern.</p>
        <p class="hint">Mit Auto-Increment vergibt SQLite eine gelöschte ID nicht erneut automatisch.</p>
        <div v-if="preview.length" class="table-preview">
            <h4>Geplante Änderungen</h4>
            <ul><li v-for="item in preview" :key="item">{{ item }}</li></ul>
        </div>
        <p v-if="error" class="workshop-error" role="alert">{{ error }}</p>
        <div class="form-actions">
            <button type="submit" class="control primary" :disabled="busy || !name.trim() || !preview.length">Änderungen speichern</button>
            <button type="button" class="control" :disabled="busy" @click="emit('cancel')">Abbrechen</button>
        </div>
    </form>
</template>

<script setup>
import { computed, ref, useId, watch } from 'vue'
import { columnTypes } from './databaseWorkshopSchema'

const props = defineProps({ field: { type: Object, required: true }, table: { type: Object, required: true }, busy: Boolean, error: String })
const emit = defineEmits(['save', 'cancel'])
const { field } = props
const typeHintId = useId()
const parameterLabels = { VARCHAR: 'Max. Zeichen', CHAR: 'Zeichenanzahl', DECIMAL: 'Gesamtstellen, Nachkommastellen', ENUM: 'Erlaubte Werte' }
const name = ref(field.name)
const type = ref('')
const args = ref('')
const primary = ref(Boolean(field.primary))
const autoIncrement = ref(field.autoIncrement)
const required = ref(field.required)
const unique = ref(field.unique)
const fallback = ref(field.fallback ?? '')
const typeDetails = computed(() => columnTypes.find(item => item.key === type.value))
const currentType = /^[A-Z]+/.exec(field.type.trim().toUpperCase())?.[0]
const shownType = computed(() => typeDetails.value ?? columnTypes.find(item => item.key === currentType))
const otherKeyFields = computed(() => props.table.primaryCount > Number(Boolean(field.primary)))
const primaryEditable = computed(() => !field.generated && !otherKeyFields.value && !props.table.withoutRowid)
const automaticAllowed = computed(() => !field.generated && !props.table.withoutRowid && !otherKeyFields.value && primary.value
    && (type.value || field.type.toUpperCase()) === 'INTEGER'
    && (!field.primary || field.type.toUpperCase() !== 'INTEGER' || field.automatic))
watch(automaticAllowed, (allowed) => {
    if (!allowed) autoIncrement.value = false
}, { flush: 'sync' })

const rules = [
    { key: 'primary', label: 'Primärschlüssel', value: primary, original: Boolean(field.primary) },
    { key: 'autoIncrement', label: 'Auto-Increment', value: autoIncrement, original: field.autoIncrement },
    { key: 'required', label: 'Pflichtfeld', value: required, original: field.required },
    { key: 'unique', label: 'Eindeutigkeit', value: unique, original: field.unique },
]
const changes = computed(() => ({
    ...(name.value.trim() !== field.name ? { name: name.value.trim() } : {}),
    ...(type.value ? { type: type.value, args: args.value } : {}),
    ...(fallback.value.trim() !== (field.fallback ?? '') ? { fallback: fallback.value.trim() } : {}),
    ...Object.fromEntries(rules.filter(rule => rule.value.value !== rule.original).map(rule => [rule.key, rule.value.value])),
}))
const preview = computed(() => [
    changes.value.name !== undefined && `Feldname → ${changes.value.name}`,
    changes.value.type && `Datentyp → ${changes.value.type}${typeDetails.value?.args ? ` (${args.value})` : ''}`,
    changes.value.fallback !== undefined && `Standardwert → ${changes.value.fallback || 'kein Standardwert'}`,
    ...rules.filter(rule => rule.key in changes.value).map(rule => `${rule.label} → ${rule.value.value ? 'Ja' : 'Nein'}`),
].filter(Boolean))
</script>
