<template>
    <form class="workshop-form" @submit.prevent="emit('create', preview.sql, name.trim())">
        <h3>Neue Tabelle</h3>
        <label class="field">Tabellenname<input v-model="name" required maxlength="80" placeholder="z. B. festivalfilme" /></label>
        <fieldset v-for="(column, index) in columns" :key="column.key" class="column-form">
            <legend>Feld {{ index + 1 }}</legend>
            <div class="column-inputs">
                <label class="field">Feldname<input v-model="column.name" required maxlength="80" /></label>
                <label class="field">Datentyp
                    <select v-model="column.type" @change="column.args = typesByKey[column.type].args ?? ''">
                        <option v-for="type in columnTypes" :key="type.key">{{ type.key }}</option>
                    </select>
                </label>
                <label v-if="typesByKey[column.type].args" class="field">
                    {{ parameterLabels[column.type] }}
                    <input v-model="column.args" required maxlength="200" />
                </label>
            </div>
            <p class="hint">{{ typesByKey[column.type].description }}</p>
            <div class="column-options">
                <label><input v-model="column.primary" type="checkbox" /> Primärschlüssel</label>
                <label>
                    <input v-model="column.autoIncrement" type="checkbox" :disabled="column !== autoIncrementColumn"
                        :aria-describedby="autoIncrementHelpId" /> Auto-Increment
                </label>
                <label><input v-model="column.required" type="checkbox" /> Pflichtfeld</label>
                <label><input v-model="column.unique" type="checkbox" /> Eindeutig</label>
                <button type="button" class="control" :disabled="columns.length < 2"
                    :aria-label="`Feld ${index + 1} entfernen`" @click="columns.splice(index, 1)">Entfernen</button>
            </div>
        </fieldset>
        <p :id="autoIncrementHelpId" class="hint">
            Ein einzelner INTEGER-Primärschlüssel erhält beim Einfügen automatisch eine ID, wenn du keine eingibst.
            Mit Auto-Increment vergibt SQLite eine gelöschte ID nicht erneut automatisch.
        </p>
        <div class="form-actions">
            <button type="button" class="control" :disabled="columns.length >= 32" @click="addField">Feld hinzufügen</button>
        </div>
        <div class="table-preview">
            <h4>SQL-Vorschau</h4>
            <pre v-if="preview.sql">{{ preview.sql }}</pre>
            <p v-else class="hint">{{ preview.error }}</p>
        </div>
        <div class="form-actions">
            <button type="submit" class="control primary" :disabled="busy || !preview.sql">Tabelle anlegen</button>
            <button type="button" class="control" @click="emit('cancel')">Abbrechen</button>
        </div>
    </form>
</template>

<script setup>
import { computed, ref, useId, watch } from 'vue'
import { columnTypes, createTableSql, eligibleAutoIncrementColumn } from './databaseWorkshopSchema'

defineProps({ busy: Boolean })
const emit = defineEmits(['create', 'cancel'])
const typesByKey = Object.fromEntries(columnTypes.map(type => [type.key, type]))
const parameterLabels = { VARCHAR: 'Max. Zeichen', CHAR: 'Zeichenanzahl', DECIMAL: 'Gesamtstellen, Nachkommastellen', ENUM: 'Erlaubte Werte' }
const name = ref('')
const autoIncrementHelpId = useId()
const columns = ref([
    { key: 0, name: 'id', type: 'INTEGER', args: '', primary: true, autoIncrement: true, required: false, unique: false },
    { key: 1, name: '', type: 'TEXT', args: '', primary: false, required: false, unique: false },
])
const autoIncrementColumn = computed(() => eligibleAutoIncrementColumn(columns.value.filter(column => column.primary)))
watch(autoIncrementColumn, (column, previousColumn) => {
    if (previousColumn) previousColumn.autoIncrement = false
}, { flush: 'sync' })
let nextField = 2

function addField() {
    columns.value.push({ key: nextField++, name: '', type: 'TEXT', args: '', primary: false, required: false, unique: false })
}

const preview = computed(() => {
    if (!name.value.trim()) return { error: 'Gib der Tabelle einen Namen.' }
    if (columns.value.some(column => !column.name.trim())) return { error: 'Benenne alle Felder.' }
    try {
        return { sql: createTableSql(name.value, columns.value) }
    } catch (error) {
        return { error: error.message }
    }
})
</script>
