<template>
    <article class="database-workshop" aria-labelledby="workshop-title">
        <header class="workshop-header">
            <div>
                <h1 id="workshop-title">SQL-Werkstatt</h1>
                <p>Tabellen und Abfragen mit SQLite</p>
            </div>
            <nav class="file-actions" aria-label="Datenbankdatei">
                <button class="control" type="button" :disabled="!ready || busy" @click="importInput?.click()">Importieren</button>
                <input ref="importInput" type="file" accept=".sqlite,.sqlite3,.db,.db3,application/vnd.sqlite3"
                    hidden @change="queueImport" />
                <button class="control" type="button" :disabled="!bytes || busy" @click="exportDatabase">Exportieren</button>
            </nav>
        </header>

        <div class="workshop-status" :class="{ 'status-warning': unsaved }" role="status">
            <span class="storage-dot" aria-hidden="true"></span>
            {{ unsaved ? 'Der aktuelle Stand ist nicht im Browser gesichert. Exportiere die Datei vor dem Schließen.'
                : ready ? 'Speichert in diesem Browser' : 'SQLite wird geladen …' }}
            <span v-if="status" class="status-message">{{ status }}</span>
        </div>
        <p v-if="error && !structureField" class="workshop-error" role="alert">{{ error }}</p>
        <div v-if="!ready && error" class="form-actions">
            <button class="control" type="button" :disabled="busy" @click="initialize">Erneut versuchen</button>
            <button v-if="bytes" class="control" type="button" :disabled="busy" @click="queueReplacement('reset', 'Leere Datenbank starten')">Leere Datenbank starten</button>
        </div>

        <section v-if="replacement" class="replacement" aria-label="Datenbank ersetzen">
            <strong>{{ replacement.action === 'import' ? `Datei importieren: ${replacement.file.name}` : 'Aktuelle Datenbank ersetzen?' }}</strong>
            <p>Der bisherige Stand wird ersetzt. Über „Exportieren“ kannst du ihn vorher als Datei sichern.</p>
            <div class="form-actions">
                <button class="control primary" type="button" :disabled="busy" @click="replaceDatabase">{{ replacement.label }}</button>
                <button class="control" type="button" :disabled="busy" @click="replacement = null">Abbrechen</button>
            </div>
        </section>

        <div v-if="ready" class="workbench" :aria-busy="busy">
            <aside class="table-list" aria-label="Datenbank und Tabellen">
                <section class="database-selection" aria-labelledby="database-selection-heading">
                    <h2 id="database-selection-heading">Datenbank auswählen</h2>
                    <div class="database-actions">
                        <button class="control" type="button" :disabled="busy" @click="queueReplacement('example', 'Geräteverleih laden')">Geräteverleih laden</button>
                        <button class="control" type="button" :disabled="busy" @click="queueReplacement('festival', 'Schulkino-Festival laden')">Schulkino-Festival laden</button>
                        <button class="control" type="button" :disabled="busy || !bytes" @click="queueReplacement('reset', 'Leere Datenbank starten')">Leere Datenbank starten</button>
                    </div>
                </section>
                <div class="list-heading"><h2>Tabellen</h2><span>{{ workspace.objects.length }}</span></div>
                <ul v-if="workspace.objects.length">
                    <li v-for="object in workspace.objects" :key="object.name">
                        <button type="button" :disabled="busy" :aria-pressed="workspace.table?.name === object.name"
                            @click="openTable(object.name)">
                            <span class="table-symbol" aria-hidden="true">{{ object.type === 'view' ? '▤' : '▦' }}</span>
                            <code>{{ object.name }}</code>
                            <span v-if="object.type === 'view'" class="view-label">Ansicht</span>
                        </button>
                    </li>
                </ul>
                <p v-else class="hint">Noch keine Tabellen.</p>
                <button class="control new-table" type="button" :disabled="busy" @click="showPanel('builder')">
                    <span aria-hidden="true">＋</span> Neue Tabelle
                </button>
            </aside>

            <section class="workbench-main" aria-label="Arbeitsbereich">
                <nav class="panel-nav" aria-label="Ansichten der Werkstatt">
                    <button class="control" type="button" :aria-pressed="panel === 'records'" :disabled="busy" @click="showPanel('records')">Datensätze</button>
                    <button class="control" type="button" :aria-pressed="panel === 'structure'" :disabled="busy" @click="showPanel('structure')">Struktur</button>
                    <button class="control" type="button" :aria-pressed="panel === 'sql'" :disabled="busy" @click="showPanel('sql')">SQL</button>
                </nav>

                <DatabaseWorkshopTableForm v-if="panel === 'builder'" :busy="busy"
                    @create="createTable" @cancel="showPanel('records')" />

                <section v-else-if="panel === 'sql'" class="sql-panel" aria-labelledby="workshop-sql-heading">
                    <div class="editor-heading">
                        <h2 id="workshop-sql-heading">SQL-Editor</h2>
                        <label class="example-selector">Beispiel einsetzen
                            <select :value="''" :disabled="busy" @change="useExample">
                                <option value="" disabled>Wählen</option>
                                <option v-for="(example, index) in sqlExamples" :key="example.label" :value="index">{{ example.label }}</option>
                            </select>
                        </label>
                    </div>
                    <label class="sr-only" for="workshop-sql">SQL-Anweisungen</label>
                    <textarea id="workshop-sql" v-model="sql" class="sql-editor" spellcheck="false" autocapitalize="off"
                        placeholder="SELECT * FROM geraet;" @keydown.ctrl.enter.prevent="executeSql" @keydown.meta.enter.prevent="executeSql" />
                    <div class="form-actions sql-actions">
                        <button class="control primary" type="button" :disabled="busy || !sql.trim()" @click="executeSql">SQL ausführen</button>
                        <button v-if="executing" class="control" type="button" @click="stop">Abbrechen</button>
                        <span class="hint"><kbd>Ctrl</kbd> / <kbd>⌘</kbd> + <kbd>Enter</kbd></span>
                    </div>
                    <div v-if="queryResult" class="sql-results" aria-live="polite">
                        <p>{{ queryResult.statements }} {{ queryResult.statements === 1 ? 'Anweisung ausgeführt' : 'Anweisungen ausgeführt' }}.
                            <template v-if="queryResult.changed">{{ queryResult.changed }} {{ String(queryResult.changed) === '1' ? 'Zeilenänderung' : 'Zeilenänderungen' }}.</template>
                        </p>
                        <section v-for="result in queryResult.results" :key="result.statement" class="query-result">
                            <h3>Ergebnis der Anweisung {{ result.statement }}</h3>
                            <div class="data-scroll" tabindex="0" role="region" :aria-label="`Ergebnis ${result.statement}`">
                                <table>
                                    <thead><tr><th v-for="(name, index) in result.columns" :key="index" scope="col">{{ name }}</th></tr></thead>
                                    <tbody>
                                        <tr v-for="(row, index) in result.rows" :key="index">
                                            <td v-for="(value, column) in row" :key="column" :class="{ 'null-cell': value === null }">{{ cellText(value) }}</td>
                                        </tr>
                                        <tr v-if="!result.rows.length"><td :colspan="result.columns.length">Keine Treffer.</td></tr>
                                    </tbody>
                                </table>
                            </div>
                            <p v-if="result.more" class="hint">Vorschau der ersten 100 Zeilen. Verwende LIMIT und OFFSET für weitere Ausschnitte.</p>
                        </section>
                        <p v-if="queryResult.omitted" class="hint">{{ queryResult.omitted }} weitere Ergebnistabellen wurden ausgeblendet.</p>
                    </div>
                </section>

                <section v-else-if="workspace.table" class="table-content" aria-labelledby="workshop-table-heading">
                    <div class="editor-heading">
                        <h2 id="workshop-table-heading">{{ workspace.table.name }}</h2>
                        <button v-if="panel === 'records' && workspace.table.editable && !recordForm" class="control primary"
                            type="button" :disabled="busy" @click="openRecord(null)">Neuer Datensatz</button>
                    </div>
                    <template v-if="panel === 'structure'">
                        <div v-if="structureField" ref="structureFormArea">
                            <DatabaseWorkshopStructureForm :key="structureField.name"
                                :field="structureField" :table="structureTarget.table" :busy="busy" :error="error"
                                @save="saveStructure" @cancel="closeStructure(structureField.name)" />
                        </div>
                        <div ref="structureTableArea" class="data-scroll" tabindex="0" role="region" :aria-label="`Struktur von ${workspace.table.name}`">
                            <table>
                                <thead><tr><th scope="col">Feld</th><th scope="col">Datentyp</th><th scope="col">Regeln</th><th scope="col">Standardwert</th>
                                    <th v-if="workspace.table.editable" scope="col">Aktionen</th></tr></thead>
                                <tbody><tr v-for="field in workspace.table.fields" :key="field.name">
                                    <th scope="row">{{ field.name }}</th><td><code>{{ field.type || '–' }}</code></td>
                                    <td>{{ fieldRules(field) || '–' }}</td><td><code>{{ field.fallback ?? '–' }}</code></td>
                                    <td v-if="workspace.table.editable">
                                        <button class="control" type="button" :disabled="busy || !!structureField"
                                            :aria-label="`Feld ${field.name} bearbeiten`" @click="openStructure(field)">Bearbeiten</button>
                                    </td>
                                </tr></tbody>
                            </table>
                        </div>
                        <h3>SQL-Definition</h3>
                        <pre class="definition">{{ workspace.table.sql }}</pre>
                    </template>
                    <template v-else>
                        <DatabaseWorkshopRecordForm v-if="recordForm" :key="recordForm.token" :fields="workspace.table.fields"
                            :record="recordForm.record" :busy="busy" @save="saveRecord" @cancel="recordForm = null" />
                        <div v-if="pendingDelete" class="replacement">
                            <strong>Datensatz wirklich löschen?</strong>
                            <div class="form-actions">
                                <button class="control danger" type="button" :disabled="busy" @click="deleteRecord">Datensatz löschen</button>
                                <button class="control" type="button" @click="pendingDelete = null">Abbrechen</button>
                            </div>
                        </div>
                        <div class="data-scroll" tabindex="0" role="region" :aria-label="`Datensätze in ${workspace.table.name}`">
                            <table class="records-table">
                                <thead><tr>
                                    <th v-for="field in workspace.table.fields" :key="field.name" scope="col">
                                        {{ field.name }}<span v-if="field.primary" class="key-mark" title="Primärschlüssel"> PK</span>
                                    </th>
                                    <th v-if="workspace.table.editable" scope="col">Aktionen</th>
                                </tr></thead>
                                <tbody>
                                    <tr v-for="(record, index) in workspace.table.records" :key="index">
                                        <td v-for="(value, column) in record.values" :key="column"
                                            :class="{ 'null-cell': value === null, 'long-text-cell': typeof value === 'string' && value.length > 32 }">
                                            <span>{{ recordCell(value) }}</span>
                                        </td>
                                        <td v-if="workspace.table.editable" class="row-actions">
                                            <template v-if="record.key">
                                                <button class="control" type="button" :disabled="busy || !!pendingDelete"
                                                    :aria-label="`Datensatz ${workspace.table.offset + index + 1} bearbeiten`" @click="openRecord(record)">Bearbeiten</button>
                                                <button class="control" type="button" :disabled="busy || !!recordForm"
                                                    :aria-label="`Datensatz ${workspace.table.offset + index + 1} löschen`" @click="pendingDelete = record">Löschen</button>
                                            </template>
                                            <span v-else class="hint">Im SQL-Editor</span>
                                        </td>
                                    </tr>
                                    <tr v-if="!workspace.table.records.length"><td :colspan="workspace.table.fields.length + Number(workspace.table.editable)">Keine Datensätze.</td></tr>
                                </tbody>
                            </table>
                        </div>
                        <p v-if="workspace.table.fields.length > 10" class="hint">Seitlich scrollen, um alle Spalten und Aktionen zu sehen.</p>
                        <nav v-if="workspace.table.offset || workspace.table.more" class="form-actions paging" aria-label="Seiten der Tabelle">
                            <button class="control" type="button" :disabled="busy || !workspace.table.offset" @click="page(-1)">Zurück</button>
                            <span>Seite {{ workspace.table.offset / recordPageSize + 1 }}</span>
                            <button class="control" type="button" :disabled="busy || !workspace.table.more" @click="page(1)">Weiter</button>
                        </nav>
                    </template>
                </section>

                <section v-else class="empty-workbench">
                    <h2>Eine leere Datenbank</h2>
                    <p>Wähle unter „Datenbank auswählen“ ein Beispiel oder entwirf hier deine eigene Tabelle.</p>
                    <div class="form-actions">
                        <button type="button" class="control primary" :disabled="busy" @click="showPanel('builder')">Tabelle entwerfen</button>
                    </div>
                </section>
            </section>
        </div>
    </article>
</template>

<script setup>
import { computed, nextTick, ref, shallowRef } from 'vue'
import DatabaseWorkshopTableForm from './DatabaseWorkshopTableForm.vue'
import DatabaseWorkshopRecordForm from './DatabaseWorkshopRecordForm.vue'
import DatabaseWorkshopStructureForm from './DatabaseWorkshopStructureForm.vue'
import { cellText, maxDatabaseSize, recordPageSize } from './databaseWorkshopSchema'
import { useDatabaseWorkshop } from './useDatabaseWorkshop'

const props = defineProps({ accountId: { type: [String, Number], default: null } })
const { workspace, queryResult, bytes, ready, busy, executing, error, status, unsaved, perform, initialize, stop } =
    useDatabaseWorkshop(props.accountId === null ? null : String(props.accountId))
const importInput = ref(null)
const panel = ref('records')
const sql = ref('')
const replacement = shallowRef(null)
const recordForm = shallowRef(null)
const structureTarget = shallowRef(null)
const structureField = computed(() => structureTarget.value?.field)
const structureFormArea = ref(null)
const structureTableArea = ref(null)
const pendingDelete = shallowRef(null)
let formToken = 0

const sqlExamples = [
    { label: 'Filtern und sortieren · Geräteverleih', sql: "SELECT name, gewicht_g\nFROM geraet\nWHERE kategorie = 'Ton'\nORDER BY gewicht_g;" },
    { label: 'Gruppieren · Geräteverleih', sql: 'SELECT kategorie, COUNT(*) AS anzahl, ROUND(AVG(gewicht_g)) AS durchschnitt_g\nFROM geraet\nGROUP BY kategorie;' },
    { label: 'JOIN · Geräteverleih', sql: 'SELECT g.name, s.raum\nFROM geraet AS g\nJOIN standort AS s ON s.id = g.standort_id\nORDER BY s.raum, g.name;' },
    { label: 'Rang mit Fensterfunktion · Geräteverleih', sql: 'SELECT name, kategorie, gewicht_g,\n       RANK() OVER (PARTITION BY kategorie ORDER BY gewicht_g) AS rang\nFROM geraet;' },
    { label: 'CTE und JSON', sql: `WITH filme(daten) AS (\n    VALUES ('{"titel":"Licht im Hof","sprachen":["de","en"]}')\n)\nSELECT json_extract(daten, '$.titel') AS titel,\n       json_array_length(daten, '$.sprachen') AS sprachen\nFROM filme;` },
    { label: 'Tabelle und automatisch vergebene IDs', sql: "CREATE TABLE filme (\n    id INTEGER PRIMARY KEY,\n    titel TEXT NOT NULL\n);\nINSERT INTO filme (titel) VALUES ('Licht im Hof'), ('Spätschicht');\nSELECT * FROM filme;" },
]

function showPanel(view) {
    panel.value = view
    recordForm.value = null
    structureTarget.value = null
    pendingDelete.value = null
}

async function openStructure(field) {
    error.value = ''
    structureTarget.value = { field, table: workspace.value.table }
    await nextTick()
    structureFormArea.value?.querySelector('input')?.focus()
}

async function closeStructure(name) {
    error.value = ''
    structureTarget.value = null
    await nextTick()
    const index = workspace.value.table?.fields.findIndex(field => field.name === name)
    structureTableArea.value?.querySelectorAll('tbody button')[index]?.focus()
}

async function saveStructure(changes) {
    const { field, table } = structureTarget.value
    const completed = await perform('structure', { table: table.name, expectedSql: table.sql,
        column: field.name, changes }, 'Struktur gespeichert.')
    if (completed) await closeStructure(changes.name ?? field.name)
}

async function openTable(table) {
    if (await perform('inspect', { table, offset: 0 })) showPanel('records')
}

async function createTable(sqlText, createdTable) {
    if (await perform('create', { sql: sqlText, createdTable, offset: 0 }, 'Tabelle angelegt.')) showPanel('records')
}

function openRecord(record) {
    pendingDelete.value = null
    recordForm.value = { record, token: ++formToken }
}

async function saveRecord(inputs) {
    const record = recordForm.value.record
    const completed = await perform('record', { operation: record ? 'update' : 'insert',
        key: record?.key, inputs }, record ? 'Datensatz gespeichert.' : 'Datensatz eingefügt.')
    if (completed) recordForm.value = null
}

async function deleteRecord() {
    const { key } = pendingDelete.value
    const completed = await perform('record', { operation: 'delete', key, inputs: [] }, 'Datensatz gelöscht.')
    if (!completed) return
    pendingDelete.value = null
    if (workspace.value.table.offset && !workspace.value.table.records.length) await page(-1)
}

function page(direction) {
    recordForm.value = null
    pendingDelete.value = null
    return perform('inspect', { offset: workspace.value.table.offset + direction * recordPageSize })
}

function fieldRules(field) {
    return [field.primary && `Primärschlüssel ${field.primary}`,
        field.autoIncrement ? 'Auto-Increment' : field.automatic && 'automatische ID',
        field.required && 'Pflichtfeld', field.unique && 'eindeutig', field.generated && 'berechnet'].filter(Boolean).join(' · ')
}

function recordCell(value) {
    return typeof value === 'string' ? value : cellText(value)
}

function useExample(event) {
    sql.value = sqlExamples[Number(event.target.value)].sql
    event.target.value = ''
}

function executeSql() {
    if (sql.value.trim()) return perform('sql', { sql: sql.value, offset: 0 })
}

function queueReplacement(action, label, file = null) {
    replacement.value = { action, label, file }
    if (!bytes.value) void replaceDatabase()
}

function queueImport(event) {
    const file = event.target.files?.[0]
    event.target.value = ''
    if (!file) return
    if (file.size > maxDatabaseSize) {
        error.value = 'Die SQLite-Datei darf höchstens 16 MiB groß sein.'
        return
    }
    queueReplacement('import', 'Datei importieren', file)
}

async function replaceDatabase() {
    const request = replacement.value
    let replaced
    if (request.file) {
        try {
            const imported = new Uint8Array(await request.file.arrayBuffer())
            if (replacement.value !== request) return
            replaced = await perform('import', { bytes: imported, table: null, offset: 0 }, 'Datenbank importiert.')
        } catch {
            error.value = 'Die Datei konnte nicht gelesen werden.'
        }
    } else {
        const messages = { example: 'Geräteverleih geladen.', festival: 'Schulkino-Festival geladen.', reset: 'Leere Datenbank gestartet.' }
        replaced = await perform(request.action, { offset: 0 }, messages[request.action])
    }
    if (!replaced) return
    ready.value = true
    replacement.value = null
    showPanel('records')
}

function exportDatabase() {
    if (!bytes.value) return
    const url = URL.createObjectURL(new Blob([bytes.value], { type: 'application/vnd.sqlite3' }))
    const link = document.createElement('a')
    link.href = url
    link.download = 'datenbank-werkstatt.sqlite3'
    document.body.append(link)
    link.click()
    link.remove()
    setTimeout(() => URL.revokeObjectURL(url), 1000)
    status.value = 'SQLite-Datei zum Download bereitgestellt.'
}
</script>

<style scoped>
.database-workshop {
    --ink: #14324a;
    --muted: #466174;
    --line: #c6d9df;
    --accent: #00696e;
    --wash: #e4f2f0;
    --paper: #f3f8f8;
    --mono: ui-monospace, 'Cascadia Mono', Consolas, monospace;
    min-width: 0;
    padding: clamp(12px, 2.4vw, 30px);
    color: var(--ink);
    background: var(--paper);
    border: 1px solid var(--line);
    border-radius: 16px;
}
.workshop-header, .editor-heading, .file-actions, .form-actions, .panel-nav {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px;
}
.workshop-header, .editor-heading { justify-content: space-between; gap: 14px; align-items: flex-start; }
.workshop-header h1 { font-size: clamp(1.75rem, 3.5vw, 2.85rem); line-height: 1.04; letter-spacing: -.045em; }
.workshop-header p { color: var(--muted); margin-top: 6px; }
.workshop-status { display: flex; align-items: baseline; flex-wrap: wrap; gap: 6px; margin: 15px 0; color: var(--muted); font-size: .85rem; }
.storage-dot { width: .55rem; height: .55rem; align-self: center; border-radius: 50%; background: var(--accent); }
.status-message { margin-inline-start: 5px; font-weight: 650; color: var(--ink); }
.status-warning { color: #773c05; }
.status-warning .storage-dot { background: #ad6412; }
.workbench { display: grid; grid-template-columns: minmax(185px, .26fr) minmax(0, 1fr); min-width: 0; border: 1px solid var(--line); background: white; border-radius: 11px; }
.table-list { min-width: 0; display: flex; flex-direction: column; padding: 14px; gap: 9px; background: #eaf3f3; border-inline-end: 1px solid var(--line); border-radius: 10px 0 0 10px; }
.list-heading { display: flex; align-items: center; justify-content: space-between; }
.database-selection h2, .list-heading h2, .editor-heading h2, .empty-workbench h2 { font-size: 1.25rem; line-height: 1.3; overflow-wrap: anywhere; }
.list-heading span { font-size: .8rem; color: var(--muted); }
.table-list ul { display: grid; gap: 3px; list-style: none; padding: 0; margin: 0; }
.table-list li button { display: flex; align-items: center; gap: 7px; width: 100%; min-height: 44px; padding: 7px 8px; border: 1px solid transparent; border-radius: 6px; text-align: left; }
.table-list li button:hover { background: white; }
.table-list li button[aria-pressed='true'] { border-color: #84b5b4; background: white; box-shadow: inset 3px 0 var(--accent); }
.table-list code { overflow-wrap: anywhere; }
.table-symbol { color: var(--accent); font-size: 1.2rem; line-height: 1; }
.view-label { margin-inline-start: auto; font-size: .74rem; color: var(--muted); }
.database-selection { display: grid; gap: 9px; padding-bottom: 12px; border-bottom: 1px solid var(--line); }
.database-actions { display: grid; gap: 6px; }
.workbench-main { min-width: 0; }
.panel-nav { padding: 8px 12px; border-bottom: 1px solid var(--line); border-radius: 0 10px 0 0; background: #fafcfc; }
.panel-nav .control { border-color: transparent; background: transparent; }
.panel-nav .control[aria-pressed='true'] { background: var(--wash); color: #00494e; border-color: #96baba; }
.database-workshop :deep(.control) { display: inline-flex; align-items: center; justify-content: center; min-height: 44px; padding: 7px 12px; border: 1px solid #a7bfc6; border-radius: 7px; color: var(--ink); background: white; font: inherit; font-size: .86rem; font-weight: 650; text-align: center; cursor: pointer; }
.database-workshop :deep(.control:hover:not(:disabled)) { background: var(--wash); }
.database-workshop :deep(.control:disabled) { opacity: .53; cursor: default; }
.database-workshop :deep(.primary) { background: var(--accent); border-color: var(--accent); color: white; }
.database-workshop :deep(.primary:hover:not(:disabled)) { background: #005459; }
.database-workshop :deep(.danger) { color: #912b26; border-color: #bd7773; }
.database-workshop :deep(:is(button, input, select, textarea, [tabindex]):focus-visible) { outline: 2px solid #007b80; outline-offset: 3px; }
.database-workshop :deep(.hint) { color: var(--muted); font-size: .85rem; }
.database-workshop :deep(.workshop-form), .table-content, .sql-panel, .empty-workbench { display: grid; gap: 14px; padding: clamp(12px, 2.2vw, 22px); min-width: 0; align-content: start; }
.table-content :deep(.workshop-form) { padding: 12px; background: var(--paper); border: 1px solid var(--line); border-radius: 8px; }
.empty-workbench { min-height: 240px; align-content: center; }
.empty-workbench p { color: var(--muted); }
.database-workshop :deep(.field), .example-selector { display: grid; gap: 4px; min-width: 0; font-size: .85rem; font-weight: 650; }
.database-workshop :deep(:is(input:not([type='checkbox']), textarea:not(.sql-editor), select)) {
    min-height: 42px; min-width: 0; max-width: 100%; width: 100%; padding: 6px 9px; color: var(--ink);
    border: 1px solid #9db8c1; border-radius: 6px; background: white; font: inherit;
}
.database-workshop :deep(input[type='checkbox']) { accent-color: var(--accent); }
.database-workshop :deep(.column-form) { display: grid; gap: 7px; min-width: 0; border: 1px solid var(--line); border-radius: 7px; padding: 9px; }
.database-workshop :deep(legend) { padding-inline: 5px; font-size: .85rem; font-weight: 650; overflow-wrap: anywhere; }
.database-workshop :deep(.column-inputs) { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(150px, 100%), 1fr)); gap: 8px; }
.database-workshop :deep(.column-options), .database-workshop :deep(.form-actions) { display: flex; align-items: center; flex-wrap: wrap; gap: 8px 12px; }
.database-workshop :deep(.column-options label), .database-workshop :deep(.form-actions label) { display: inline-flex; align-items: center; gap: 4px; font-size: .85rem; }
.database-workshop :deep(code), .database-workshop :deep(pre) { font-family: var(--mono); }
.database-workshop :deep(pre) { max-width: 100%; overflow: auto; border: 1px solid var(--line); border-radius: 6px; padding: 9px; background: var(--paper); font-size: .83rem; }
.data-scroll { max-width: 100%; overflow: auto; border: 1px solid var(--line); border-radius: 7px; }
.data-scroll table { width: 100%; border-collapse: collapse; text-align: start; font-size: .86rem; }
.data-scroll :is(th, td) { border-bottom: 1px solid var(--line); padding: 7px 10px; text-align: start; max-width: 28rem; white-space: pre-wrap; overflow-wrap: anywhere; }
.data-scroll thead { background: #e8f1f3; font-family: var(--mono); }
.data-scroll tbody tr:last-child > * { border-bottom-width: 0; }
.data-scroll tbody tr:nth-child(even) { background: #f6f9fa; }
.data-scroll .records-table { width: max-content; min-width: 100%; }
.records-table :is(th, td) { max-width: none; white-space: pre; overflow-wrap: normal; }
.records-table .long-text-cell > span { display: block; width: 34ch; white-space: pre-wrap; overflow-wrap: anywhere; }
.records-table .row-actions { white-space: nowrap; }
.records-table .row-actions .control { padding-inline: 8px; }
.row-actions .control + .control { margin-inline-start: 4px; }
.table-content :deep(.table-preview ul) { padding-inline-start: 1.4em; overflow-wrap: anywhere; }
.key-mark { color: #00595e; font-size: .7rem; }
.null-cell { color: #526977; font: .78rem var(--mono); }
.sql-panel .sql-editor { width: 100%; min-width: 0; min-height: 180px; resize: vertical; border: 1px solid #24495c; border-radius: 6px; padding: 13px; background: #153449; color: #edf9f7; font: .94rem/1.55 var(--mono); }
.sql-editor::placeholder { color: #bdd3dd; opacity: 1; }
.sql-results, .query-result { display: grid; gap: 7px; min-width: 0; }
.query-result h3 { font-size: 1rem; }
.workshop-error, .table-content :deep(.workshop-error), .replacement { padding: 10px 12px; margin-bottom: 10px; border: 1px solid #ce8e89; border-radius: 7px; color: #7d2721; background: #fff3f1; overflow-wrap: anywhere; }
.replacement { display: grid; gap: 8px; border-color: #d7bc81; background: #fff9e9; color: #644607; }
.sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
@media (max-width: 720px) {
    .workbench { grid-template-columns: minmax(0, 1fr); }
    .table-list { border-inline-end: 0; border-bottom: 1px solid var(--line); border-radius: 10px 10px 0 0; }
    .table-list ul, .database-actions { display: flex; flex-wrap: wrap; }
    .table-list li button { background: #f8fbfb; border-color: var(--line); }
    .table-list .new-table { align-self: flex-start; }
    .editor-heading .example-selector { width: 100%; }
    .database-workshop :deep(.column-inputs) { grid-template-columns: minmax(0, 1fr); }
}
</style>
