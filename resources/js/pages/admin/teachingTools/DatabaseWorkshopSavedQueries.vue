<template>
    <details open class="saved-queries">
        <summary>Gespeicherte Abfragen ({{ queries.length }})</summary>
        <div class="saved-queries-content">
            <p v-if="!queries.length" class="hint">Noch keine Abfragen gespeichert.</p>
            <ul v-else>
                <li v-for="query in queries" :key="query.name">
                    <strong>{{ query.name }}</strong>
                    <div class="query-actions">
                        <button class="control" type="button" :disabled="busy" :aria-label="`Abfrage ${query.name} laden`"
                            @click="loadQuery(query, $event.currentTarget)">Laden</button>
                        <button class="control" type="button" :disabled="busy" :aria-label="`Abfrage ${query.name} bearbeiten`"
                            @click="editQuery($event, query)">Bearbeiten</button>
                        <button class="control danger" type="button" :disabled="busy" :aria-label="`Abfrage ${query.name} löschen`"
                            @click="openDialog($event.currentTarget, 'delete', query)">Löschen</button>
                    </div>
                </li>
            </ul>
            <div class="query-actions">
                <button ref="saveButton" class="control" type="button" :disabled="busy"
                    @click="editQuery($event)">Abfrage speichern</button>
                <small class="hint">Speichert den SQL-Text in diesem Browser, ohne ihn auszuführen.</small>
            </div>
        </div>
    </details>

    <v-dialog :model-value="!!dialog" persistent scrollable max-width="640" aria-labelledby="workshop-query-dialog-title"
        @after-leave="restoreFocus">
        <v-card>
            <v-card-title id="workshop-query-dialog-title" class="query-title">{{ dialogTitle }}</v-card-title>
            <v-card-text v-if="dialog">
                <form v-if="dialog.action === 'edit'" id="workshop-query-form" class="query-form" @submit.prevent="confirm">
                    <label>Abfragename <input v-model="name" required maxlength="80" autofocus :disabled="busy" /></label>
                    <label>SQL <textarea v-model="draftSql" required maxlength="200000" rows="7"
                        spellcheck="false" :disabled="busy" /></label>
                </form>
                <p v-else-if="dialog.action === 'delete'" class="query-title">
                    Die gespeicherte Abfrage „{{ dialog.query.name }}“ wird gelöscht. Daten in der Tabelle bleiben unverändert.
                </p>
                <p v-else class="query-title">
                    „{{ dialog.query.name }}“ ersetzt den aktuellen Text im Editor. Die Abfrage wird dabei nicht ausgeführt.
                </p>
                <v-alert v-if="dialog.action !== 'load' && error" role="alert" type="error" class="mt-3">{{ error }}</v-alert>
            </v-card-text>
            <v-card-actions class="justify-end flex-wrap">
                <v-btn min-height="44" :disabled="busy" @click="closeDialog">Abbrechen</v-btn>
                <v-btn v-if="dialog?.action === 'edit'" type="submit" form="workshop-query-form" color="primary" variant="flat"
                    min-height="44" :loading="busy" :disabled="busy || !name.trim() || !draftSql.trim()">Speichern</v-btn>
                <v-btn v-else-if="dialog" :color="dialog.action === 'delete' ? 'error' : 'primary'" variant="flat" min-height="44"
                    :loading="busy" :disabled="busy" @click="confirm">
                    {{ dialog.action === 'delete' ? 'Abfrage löschen' : 'In Editor laden' }}
                </v-btn>
            </v-card-actions>
        </v-card>
    </v-dialog>
</template>

<script setup>
import { computed, ref, shallowRef } from 'vue'

const props = defineProps({
    queries: { type: Array, required: true }, sql: { type: String, required: true }, busy: Boolean, error: String,
    saveQuery: { type: Function, required: true }, deleteQuery: { type: Function, required: true },
})
const emit = defineEmits(['load', 'clear-error'])
const dialog = shallowRef(null)
const name = ref('')
const draftSql = ref('')
const saveButton = ref(null)
let dialogTrigger = null
let loadedInEditor = false

const dialogTitle = computed(() => {
    if (dialog.value?.action === 'delete') return 'Abfrage löschen?'
    if (dialog.value?.action === 'load') return 'Editortext ersetzen?'
    return dialog.value?.query ? 'Abfrage bearbeiten' : 'Abfrage speichern'
})

function openDialog(trigger, action, query) {
    if (props.busy) return
    dialogTrigger = trigger
    loadedInEditor = false
    emit('clear-error')
    dialog.value = { action, query }
}

function editQuery(event, query = null) {
    name.value = query?.name ?? ''
    draftSql.value = query?.sql ?? props.sql
    openDialog(event.currentTarget, 'edit', query)
}

function loadQuery(query, trigger) {
    if (props.busy) return
    if (props.sql.trim() && props.sql !== query.sql) openDialog(trigger, 'load', query)
    else emit('load', query.sql)
}

defineExpose({ loadQuery })

function closeDialog() {
    if (props.busy) return
    dialog.value = null
    emit('clear-error')
}

function restoreFocus() {
    if (!loadedInEditor) {
        const target = dialogTrigger?.isConnected ? dialogTrigger : saveButton.value
        target?.focus()
    }
    dialogTrigger = null
}

async function confirm() {
    if (props.busy || !dialog.value) return
    const { action, query } = dialog.value
    if (action === 'load') {
        loadedInEditor = true
        emit('load', query.sql)
    } else if (action === 'delete') {
        if (!await props.deleteQuery(query.name)) return
    } else {
        if (!name.value.trim() || !draftSql.value.trim()) return
        if (!await props.saveQuery({ name: name.value.trim(), sql: draftSql.value }, query?.name)) return
    }
    dialog.value = null
}
</script>

<style scoped>
.saved-queries { border: 1px solid #c6d9df; border-radius: 7px; background: #fafcfc; }
.saved-queries summary { cursor: pointer; min-height: 44px; padding: 10px 12px; font-weight: 650; }
.saved-queries summary:focus-visible { outline: 2px solid #007b80; outline-offset: 3px; }
.saved-queries-content { display: grid; justify-items: start; gap: 8px; padding: 0 12px 12px; }
.saved-queries-content ul { display: grid; width: 100%; padding: 0; gap: 6px; list-style: none; }
.saved-queries-content li { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 4px 12px; }
.saved-queries-content strong, .query-title { overflow-wrap: anywhere; white-space: normal; }
.query-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 10px; }
.query-form { display: grid; gap: 12px; }
.query-form label { display: grid; gap: 4px; font-weight: 600; }
.query-form :is(input, textarea) {
    width: 100%; min-width: 0; min-height: 44px; padding: 6px 8px; border: 1px solid #9db8c1; border-radius: 6px;
    background: white; color: #14324a; font: inherit;
}
.query-form textarea { resize: vertical; font-family: ui-monospace, monospace; }
.query-form :is(input, textarea):focus-visible { outline: 2px solid #007b80; outline-offset: 2px; }
</style>
