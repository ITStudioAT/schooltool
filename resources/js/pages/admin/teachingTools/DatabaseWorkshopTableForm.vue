<template>
    <form class="workshop-form" @submit.prevent="submitTable">
        <h3 v-if="existingTable">Feld hinzufügen</h3>
        <fieldset v-for="(column, index) in columns" :key="column.key" class="column-form">
            <legend>Feld {{ index + 1 }}</legend>
            <div class="column-inputs">
                <label class="field">Feldname<input v-model="column.name" required maxlength="80" /></label>
                <label class="field">Datentyp
                    <select v-model="column.type" :aria-describedby="`${autoIncrementHelpId}-type-${column.key}`"
                        @change="column.args = typesByKey[column.type].args ?? ''">
                        <option v-for="type in columnTypes" :key="type.key">{{ type.key }}</option>
                    </select>
                </label>
                <label v-if="typesByKey[column.type].args" class="field">
                    {{ parameterLabels[column.type] }}
                    <input v-model="column.args" required maxlength="200" />
                </label>
            </div>
            <p :id="`${autoIncrementHelpId}-type-${column.key}`" class="hint">
                <template v-if="typesByKey[column.type].range">
                    <strong>Wertebereich:</strong> {{ typesByKey[column.type].range }}.
                </template>
                {{ typesByKey[column.type].description }}
            </p>
            <div class="column-options">
                <label><input v-model="column.primary" type="checkbox" :disabled="!canChoosePrimary" /> Primärschlüssel</label>
                <label>
                    <input v-model="column.autoIncrement" type="checkbox" :disabled="column !== autoIncrementColumn"
                        :aria-describedby="autoIncrementHelpId" /> Auto-Increment
                </label>
                <label><input v-model="column.required" type="checkbox" /> Pflichtfeld</label>
                <label><input v-model="column.unique" type="checkbox" /> Eindeutig</label>
                <button v-if="!existingTable" type="button" class="control"
                    :aria-label="`Feld ${index + 1} entfernen`" @click="columns.splice(index, 1)">Entfernen</button>
            </div>
        </fieldset>
        <p v-if="columns.length" :id="autoIncrementHelpId" class="hint">
            Ein einzelner INTEGER-Primärschlüssel erhält beim Einfügen automatisch eine ID, wenn du keine eingibst.
            Mit Auto-Increment vergibt SQLite eine gelöschte ID nicht erneut automatisch.
        </p>
        <div v-if="!existingTable" class="form-actions">
            <button type="button" class="control" :disabled="columns.length >= 32" @click="addField">Feld hinzufügen</button>
        </div>
        <div v-if="!existingTable && columns.length" class="table-preview">
            <h4>SQL-Vorschau</h4>
            <pre v-if="preview.sql">{{ preview.sql }}</pre>
            <p v-else class="hint">{{ preview.error }}</p>
        </div>
        <p v-if="existingTable && preview.error" class="hint">{{ preview.error }}</p>
        <p v-if="error" class="workshop-error" role="alert">{{ error }}</p>
        <div class="form-actions">
            <button type="submit" class="control primary" :disabled="busy || !preview.sql">
                {{ existingTable ? 'Feld speichern' : 'Felder speichern' }}
            </button>
            <button v-if="existingTable" type="button" class="control" :disabled="busy" @click="emit('cancel')">Abbrechen</button>
        </div>
    </form>
</template>

<script setup>
import { computed, ref, useId, watch } from 'vue'
import { columnTypes, createTableSql, eligibleAutoIncrementColumn } from './databaseWorkshopSchema'

const props = defineProps({
    busy: Boolean,
    error: String,
    tableName: { type: String, required: true },
    existingTable: { type: Object, default: null },
})
const emit = defineEmits(['create', 'append', 'cancel'])
const typesByKey = Object.fromEntries(columnTypes.map(type => [type.key, type]))
const parameterLabels = { VARCHAR: 'Max. Zeichen', CHAR: 'Zeichenanzahl', DECIMAL: 'Gesamtstellen, Nachkommastellen', ENUM: 'Erlaubte Werte' }
const autoIncrementHelpId = useId()
let nextField = 0
const columns = ref(props.existingTable ? [newField()] : [])
const canChoosePrimary = computed(() => !props.existingTable?.primaryCount && !props.existingTable?.withoutRowid)
const autoIncrementColumn = computed(() => eligibleAutoIncrementColumn(columns.value.filter(column => column.primary)))
watch(autoIncrementColumn, (column, previousColumn) => {
    if (previousColumn) previousColumn.autoIncrement = false
}, { flush: 'sync' })

function newField() {
    return {
        key: nextField++, name: '', type: 'TEXT', args: '', primary: false, autoIncrement: false, required: false, unique: false,
    }
}

function addField() {
    columns.value.push(newField())
}

const preview = computed(() => {
    if (columns.value.length === 0) return {}
    if (columns.value.some(column => !column.name.trim())) return { error: 'Benenne alle Felder.' }
    try {
        return { sql: createTableSql(props.tableName, columns.value) }
    } catch (error) {
        return { error: error.message }
    }
})

function submitTable() {
    if (props.busy || !preview.value.sql) return
    if (props.existingTable) {
        const [column] = columns.value
        emit('append', { ...column, name: column.name.trim() })
    } else {
        emit('create', preview.value.sql, props.tableName)
    }
}
</script>
