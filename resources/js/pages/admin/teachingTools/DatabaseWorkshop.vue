<template>
    <article class="database-workshop" aria-labelledby="workshop-title">
        <header class="workshop-header">
            <div>
                <h1 id="workshop-title">SQL-Werkstatt</h1>
                <p>{{ ready && bytes ? 'Tabellen und Abfragen mit SQLite' : 'Arbeitsbereich für SQLite-Datenbanken' }}</p>
            </div>
            <nav class="file-actions" aria-label="Datenbankdatei">
                <button ref="importButton" class="control" type="button" :disabled="!ready || busy"
                    @click="importInput?.click()">Importieren</button>
                <input ref="importInput" type="file" accept=".sqlite,.sqlite3,.db,.db3,application/vnd.sqlite3"
                    hidden @change="queueImport" />
                <button v-if="bytes && (ready || error)" class="control" type="button" :disabled="busy"
                    @click="exportDatabase">Exportieren</button>
            </nav>
        </header>

        <div v-show="storageStatus || status" class="workshop-status" :class="{ 'status-warning': bytes && unsaved }" role="status">
            <span class="storage-dot" aria-hidden="true"></span>
            {{ storageStatus }}
            <span v-if="status" class="status-message">{{ status }}</span>
        </div>
        <p v-if="error && !structureField && !appendTarget && !createDatabaseDialog && !createTableDialog && !pendingStructureDelete && !sampleTarget"
            class="workshop-error" role="alert">{{ error }}</p>
        <div v-if="!ready && error" class="form-actions">
            <button class="control" type="button" :disabled="busy" @click="initialize">Erneut versuchen</button>
            <button v-if="bytes" ref="deleteDatabaseButton" class="control" type="button" :disabled="busy"
                @click="requestDatabaseDeletion">Datenbank löschen</button>
        </div>

        <section v-if="confirmation && bytes" class="replacement" aria-labelledby="workshop-confirmation">
            <strong id="workshop-confirmation">{{ confirmation.file
                ? `„${databaseName}“ durch „${confirmation.file.name}“ ersetzen?`
                : `„${databaseName}“ wirklich löschen?` }}</strong>
            <p>{{ confirmation.file ? 'Der bisherige Stand wird ersetzt.' : 'Alle Tabellen und Daten gehen verloren.' }}
                <template v-if="savedQueries.length">Auch gespeicherte Abfragen werden entfernt. Sie sind nicht Teil des SQLite-Exports.</template>
                Über „Exportieren“ kannst du die SQLite-Daten vorher sichern.</p>
            <div class="form-actions">
                <button ref="cancelConfirmationButton" class="control" type="button" :disabled="busy"
                    @click="cancelConfirmation">Abbrechen</button>
                <button class="control" :class="confirmation.file ? 'primary' : 'danger'" type="button"
                    :disabled="busy" @click="confirmDatabaseAction">
                    {{ confirmation.file ? 'Datenbank ersetzen' : 'Endgültig löschen' }}
                </button>
            </div>
        </section>

        <div v-if="ready" class="workbench" :aria-busy="busy">
            <aside class="table-list" aria-labelledby="workshop-databases-heading">
                <h2 id="workshop-databases-heading">Datenbank</h2>
                <template v-if="bytes">
                    <p class="database-name">{{ databaseName }}</p>
                    <button ref="deleteDatabaseButton" class="control" type="button" :disabled="busy"
                        @click="requestDatabaseDeletion">Datenbank löschen</button>
                    <div class="list-heading"><h2>Tabellen</h2><span>{{ workspace.objects.length + draftTables.length }}</span></div>
                    <ul v-if="workspace.objects.length || draftTables.length">
                        <li v-for="name in draftTables" :key="`draft:${name}`">
                            <button type="button" :disabled="busy" :aria-pressed="activeDraft === name && panel !== 'sql'"
                                @click="selectDraft(name)">
                                <span class="table-symbol" aria-hidden="true">▦</span>
                                <code>{{ name }}</code><span class="view-label">Entwurf</span>
                            </button>
                        </li>
                        <li v-for="object in workspace.objects" :key="object.name">
                            <button type="button" :disabled="busy" :aria-pressed="!activeDraft && workspace.table?.name === object.name"
                                @click="openTable(object.name)">
                                <span class="table-symbol" aria-hidden="true">{{ object.type === 'view' ? '▤' : '▦' }}</span>
                                <code>{{ object.name }}</code>
                                <span v-if="object.type === 'view'" class="view-label">Ansicht</span>
                            </button>
                        </li>
                    </ul>
                    <p v-else class="hint">Noch keine Tabellen.</p>
                    <button class="control new-table" type="button" :disabled="busy" aria-haspopup="dialog"
                        @click="openCreateTableDialog">
                        <span aria-hidden="true">＋</span> Neue Tabelle
                    </button>
                    <section class="query-shortcuts" aria-labelledby="workshop-queries-heading">
                        <div class="list-heading">
                            <h2 id="workshop-queries-heading">Gespeicherte Abfragen</h2>
                            <span>{{ savedQueries.length }}</span>
                        </div>
                        <ul v-if="savedQueries.length">
                            <li v-for="query in savedQueries" :key="query.name">
                                <button type="button" :disabled="busy" @click="openSavedQuery($event, query)">
                                    {{ query.name }}
                                </button>
                            </li>
                        </ul>
                        <p v-else class="hint">Noch keine Abfragen.</p>
                    </section>
                </template>
                <p v-else class="hint">In der Werkstatt ist Platz für eine Datenbank.</p>
            </aside>

            <section class="workbench-main" aria-label="Arbeitsbereich">
                <nav v-if="bytes" class="panel-nav" aria-label="Ansichten der Werkstatt">
                    <button class="control" type="button" :aria-pressed="panel === 'records' && !activeDraft"
                        :disabled="busy || !!activeDraft" @click="showPanel('records')">Datensätze</button>
                    <button class="control" type="button" :aria-pressed="panel === 'structure' || (!!activeDraft && panel !== 'sql')"
                        :disabled="busy" @click="showPanel('structure')">Struktur</button>
                    <button class="control" type="button" :aria-pressed="panel === 'sql'" :disabled="busy" @click="showPanel('sql')">SQL</button>
                </nav>

                <section v-if="!bytes" class="empty-workbench">
                    <h2>Noch keine Datenbank</h2>
                    <p>Lege eine SQLite-Datenbank an oder importiere eine vorhandene Datei.</p>
                    <div class="form-actions">
                        <button ref="createDatabaseButton" type="button" class="control primary" aria-haspopup="dialog"
                            :disabled="busy" @click="openCreateDatabaseDialog">Datenbank anlegen</button>
                    </div>
                </section>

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
                    <textarea id="workshop-sql" ref="sqlEditor" v-model="sql" class="sql-editor" spellcheck="false" autocapitalize="off"
                         placeholder="SELECT 1;" aria-describedby="workshop-sql-record-limit"
                         @keydown.ctrl.enter.prevent="executeSql" @keydown.meta.enter.prevent="executeSql" />
                    <p id="workshop-sql-record-limit" class="hint">Maximal {{ maxTableRecords }} Datensätze je Tabelle.</p>
                    <div class="form-actions sql-actions">
                        <button class="control primary" type="button" :disabled="busy || !sql.trim()" @click="executeSql">SQL ausführen</button>
                        <button v-if="executing" class="control" type="button" @click="stop">Abbrechen</button>
                        <span class="hint"><kbd>Ctrl</kbd> / <kbd>⌘</kbd> + <kbd>Enter</kbd></span>
                    </div>
                    <DatabaseWorkshopSavedQueries ref="savedQueryActions" :queries="savedQueries" :sql="sql" :busy="busy" :error="queryError"
                        :save-query="saveSqlQuery" :delete-query="deleteSqlQuery"
                        @clear-error="queryError = ''" @load="loadSqlQuery" />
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

                <section v-else-if="activeDraft" class="table-content" aria-labelledby="workshop-table-heading">
                    <div class="editor-heading">
                        <h2 id="workshop-table-heading" ref="draftHeading" tabindex="-1">{{ activeDraft }}</h2>
                        <button class="control" type="button" :disabled="busy" @click="discardDraft">Entwurf verwerfen</button>
                    </div>
                    <p class="hint">Der Tabellenname ist gespeichert. Sobald du das erste Feld speicherst, steht die Tabelle auch in SQLite und im Export zur Verfügung.</p>
                    <DatabaseWorkshopTableForm :key="activeDraft" :table-name="activeDraft" :busy="busy" @create="createTable" />
                </section>

                <section v-else-if="workspace.table" class="table-content" aria-labelledby="workshop-table-heading">
                    <div class="editor-heading">
                        <h2 id="workshop-table-heading" ref="tableHeading" tabindex="-1">{{ workspace.table.name }}</h2>
                        <div v-if="workspace.table.editable" class="form-actions">
                            <button class="control danger" type="button" aria-haspopup="dialog"
                                :disabled="busy || !!recordForm || !!pendingDelete || !!appendTarget || !!structureField"
                                @click="requestStructureDeletion">Tabelle löschen</button>
                            <button v-if="panel === 'records' && !recordForm" class="control primary"
                                type="button" :disabled="busy || remainingRecordSlots === 0" @click="openRecord(null)">Neuer Datensatz</button>
                            <button v-if="fakerEnabled && panel === 'records' && !recordForm"
                                ref="sampleButton" class="control" type="button" aria-haspopup="dialog"
                                :disabled="busy || !!pendingDelete || remainingRecordSlots === 0" @click="openSamples">Beispieldaten</button>
                            <button v-if="panel === 'structure' && !appendTarget"
                                ref="appendButton" class="control primary" type="button" :disabled="busy || !!structureField"
                                @click="openAppendField">Feld hinzufügen</button>
                        </div>
                    </div>
                    <template v-if="panel === 'structure'">
                        <div v-if="appendTarget" ref="appendFormArea">
                            <DatabaseWorkshopTableForm :table-name="appendTarget.name" :existing-table="appendTarget"
                                :busy="busy" :error="error" @append="appendField" @cancel="closeAppendField" />
                        </div>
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
                                        <div class="form-actions">
                                            <button class="control" type="button" :disabled="busy || !!structureField || !!appendTarget"
                                                :aria-label="`Feld ${field.name} bearbeiten`" @click="openStructure(field)">Bearbeiten</button>
                                            <button class="control danger" type="button" :disabled="busy || !!structureField || !!appendTarget"
                                                :aria-label="`Feld ${field.name} löschen`" aria-haspopup="dialog"
                                                @click="requestStructureDeletion($event, field)">Löschen</button>
                                        </div>
                                    </td>
                                </tr></tbody>
                            </table>
                        </div>
                        <h3>SQL-Definition</h3>
                        <pre class="definition">{{ workspace.table.sql }}</pre>
                    </template>
                    <template v-else>
                        <p v-if="workspace.table.editable" class="hint">
                            <template v-if="workspace.table.recordCount > maxTableRecords">
                                {{ workspace.table.recordCount }} Datensätze im Altbestand (Limit: {{ maxTableRecords }}).
                            </template>
                            <template v-else>{{ workspace.table.recordCount }} von {{ maxTableRecords }} Datensätzen.</template>
                            <template v-if="!remainingRecordSlots">
                                Lösche Datensätze, bevor du weitere hinzufügst.
                            </template>
                        </p>
                        <DatabaseWorkshopRecordForm v-if="recordForm" :key="recordForm.token" :fields="workspace.table.fields"
                            :record="recordForm.record" :busy="busy" @save="saveRecord" @cancel="recordForm = null" />
                        <div v-if="pendingDelete" class="replacement">
                            <strong>Datensatz wirklich löschen?</strong>
                            <div class="form-actions">
                                <button class="control danger" type="button" :disabled="busy" @click="deleteRecord">Datensatz löschen</button>
                                <button class="control" type="button" @click="pendingDelete = null">Abbrechen</button>
                            </div>
                        </div>
                        <nav class="record-pagination form-actions" aria-label="Seiten der Tabelle">
                            <span class="hint" role="status">
                                <template v-if="workspace.table.records.length">
                                    {{ workspace.table.offset + 1 }}–{{ workspace.table.offset + workspace.table.records.length }}
                                    <template v-if="workspace.table.recordCount !== null"> von {{ workspace.table.recordCount }}</template>
                                </template>
                                <template v-else>Keine Datensätze</template>
                            </span>
                            <div class="form-actions">
                                <button class="control" type="button" :disabled="busy || !workspace.table.offset"
                                    @click="page(-1)">Zurück</button>
                                <span class="hint">
                                    Seite {{ workspace.table.offset / recordPageSize + 1 }}<template v-if="workspace.table.recordCount !== null">
                                        von {{ Math.max(1, Math.ceil(workspace.table.recordCount / recordPageSize)) }}</template>
                                </span>
                                <button class="control" type="button" :disabled="busy || !workspace.table.more"
                                    @click="page(1)">Weiter</button>
                            </div>
                        </nav>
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
                    </template>
                </section>

                <section v-else class="empty-workbench">
                    <h2>Eine leere Datenbank</h2>
                    <p>Gib deiner ersten Tabelle einen Namen oder lege sie mit einer SQL-Anweisung an.</p>
                    <div class="form-actions">
                        <button ref="tableEntryButton" type="button" class="control primary" :disabled="busy"
                            @click="openCreateTableDialog">Tabelle anlegen</button>
                    </div>
                </section>
            </section>
        </div>

        <v-dialog v-model="createDatabaseDialog" persistent max-width="460" aria-labelledby="workshop-create-database-title"
            @after-leave="restoreDatabaseCreateFocus">
            <v-card>
                <form @submit.prevent="createDatabase">
                    <v-card-title id="workshop-create-database-title">Datenbank anlegen</v-card-title>
                    <v-card-text>
                        <v-text-field id="workshop-database-name" v-model="newDatabaseName" label="Name der Datenbank"
                            maxlength="120" required autofocus hide-details :disabled="busy" />
                        <v-alert v-if="error" type="error" role="alert" class="mt-3">{{ error }}</v-alert>
                    </v-card-text>
                    <v-card-actions class="justify-end">
                        <v-btn min-height="44" :disabled="busy" @click="cancelCreateDatabase">Abbrechen</v-btn>
                        <v-btn type="submit" color="primary" variant="flat" min-height="44" :loading="busy"
                            :disabled="busy || !newDatabaseName.trim()">Anlegen</v-btn>
                    </v-card-actions>
                </form>
            </v-card>
        </v-dialog>
        <DatabaseWorkshopSamplesDialog v-if="sampleTarget" :table="sampleTarget" :busy="busy" :remaining-slots="remainingRecordSlots"
            :stale="sampleTarget !== workspace.table" :error="error"
            @clear-error="error = ''" @cancel="closeSamples" @insert="insertSamples" />
        <v-dialog :model-value="!!pendingStructureDelete" persistent max-width="460" aria-labelledby="workshop-delete-structure-title"
            aria-describedby="workshop-delete-structure-summary" @after-leave="restoreStructureDeleteFocus">
            <v-card>
                <v-card-title id="workshop-delete-structure-title">
                    {{ pendingStructureDelete?.field ? 'Feld löschen?' : 'Tabelle löschen?' }}
                </v-card-title>
                <v-card-text v-if="pendingStructureDelete">
                    <p id="workshop-delete-structure-summary" class="delete-structure-summary">
                        <template v-if="pendingStructureDelete.field">
                            Feld <strong>„{{ pendingStructureDelete.field.name }}“</strong> in
                            „{{ pendingStructureDelete.table.name }}“.
                            {{ structureDeletionBlock || 'Alle Werte dieses Feldes werden endgültig gelöscht. Die übrigen Felder und Datensätze bleiben erhalten.' }}
                        </template>
                        <template v-else>
                            Die Tabelle <strong>„{{ pendingStructureDelete.table.name }}“</strong> und alle ihre Datensätze
                            werden endgültig gelöscht. Die Datenbank bleibt bestehen.
                        </template>
                    </p>
                    <v-alert v-if="error" type="error" role="alert" class="mt-3">{{ error }}</v-alert>
                </v-card-text>
                <v-card-actions class="justify-end">
                    <v-btn min-height="44" :disabled="busy" @click="cancelStructureDeletion">Abbrechen</v-btn>
                    <v-btn color="error" variant="flat" min-height="44" :loading="busy"
                        :disabled="busy || !!structureDeletionBlock || pendingStructureDelete?.table !== workspace.table"
                        @click="deleteStructureItem">
                        {{ pendingStructureDelete?.field ? 'Feld endgültig löschen' : 'Tabelle endgültig löschen' }}
                    </v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>
        <v-dialog v-model="createTableDialog" persistent max-width="460" aria-labelledby="workshop-create-table-title"
            @after-leave="restoreTableCreateFocus">
            <v-card>
                <form @submit.prevent="reserveTable">
                    <v-card-title id="workshop-create-table-title">Tabelle anlegen</v-card-title>
                    <v-card-text>
                        <v-text-field id="workshop-table-name" v-model="newTableName" label="Tabellenname"
                            maxlength="80" required autofocus hide-details :disabled="busy" />
                        <v-alert v-if="error" type="error" role="alert" class="mt-3">{{ error }}</v-alert>
                    </v-card-text>
                    <v-card-actions class="justify-end">
                        <v-btn min-height="44" :disabled="busy" @click="cancelCreateTable">Abbrechen</v-btn>
                        <v-btn type="submit" color="primary" variant="flat" min-height="44" :loading="busy"
                            :disabled="busy || !newTableName.trim()">Anlegen</v-btn>
                    </v-card-actions>
                </form>
            </v-card>
        </v-dialog>
    </article>
</template>

<script setup>
import { computed, defineAsyncComponent, nextTick, ref, shallowRef } from 'vue'
import DatabaseWorkshopTableForm from './DatabaseWorkshopTableForm.vue'
import DatabaseWorkshopRecordForm from './DatabaseWorkshopRecordForm.vue'
import DatabaseWorkshopSavedQueries from './DatabaseWorkshopSavedQueries.vue'
import DatabaseWorkshopStructureForm from './DatabaseWorkshopStructureForm.vue'
import { cellText, maxDatabaseSize, maxTableRecords, recordPageSize } from './databaseWorkshopSchema'
import { useDatabaseWorkshop } from './useDatabaseWorkshop'

const DatabaseWorkshopSamplesDialog = defineAsyncComponent(() => import('./DatabaseWorkshopSamplesDialog.vue'))
const props = defineProps({ accountId: { type: [String, Number], default: null }, fakerEnabled: Boolean })
const { workspace, queryResult, bytes, databaseName, draftTables, savedQueries, ready, busy: workerBusy, executing, error, status, unsaved,
    perform, initialize, deleteDatabase, stop } = useDatabaseWorkshop(props.accountId === null ? null : String(props.accountId))
const importInput = ref(null)
const importButton = ref(null)
const readingImport = ref(false)
const busy = computed(() => workerBusy.value || readingImport.value)
const remainingRecordSlots = computed(() => Math.max(0, maxTableRecords - (workspace.value.table?.recordCount ?? 0)))
const tableEntryButton = ref(null)
const createDatabaseButton = ref(null)
const createDatabaseDialog = ref(false)
const newDatabaseName = ref('')
const createTableDialog = ref(false)
const newTableName = ref('')
const tableDialogTrigger = shallowRef(null)
const selectedDraft = ref('')
const activeDraft = computed(() => draftTables.value.includes(selectedDraft.value) ? selectedDraft.value
    : workspace.value.table ? '' : draftTables.value[0] ?? '')
const draftHeading = ref(null)
const appendTarget = shallowRef(null)
const appendButton = ref(null)
const appendFormArea = ref(null)
const pendingStructureDelete = shallowRef(null)
const structureDeletionBlock = computed(() => {
    const target = pendingStructureDelete.value
    if (!target?.field) return ''
    if (target.table.fields.length < 2) return 'SQLite benötigt mindestens ein Feld. Das letzte Feld kann nicht gelöscht werden.'
    if (target.field.primary) return 'Das Feld ist Teil des Primärschlüssels. Entferne zuerst die Primärschlüssel-Regel.'
    return ''
})
const tableHeading = ref(null)
const sampleTarget = shallowRef(null)
const sampleButton = ref(null)
let structureDeleteTrigger = null
const deleteDatabaseButton = ref(null)
const cancelConfirmationButton = ref(null)
const storageStatus = computed(() => {
    if (!ready.value) return busy.value || !error.value ? 'Werkstatt wird geöffnet …' : 'Werkstatt nicht verfügbar'
    if (!bytes.value) return busy.value ? 'Datenbank wird vorbereitet …' : ''
    if (!unsaved.value) return 'Speichert in diesem Browser'
    return draftTables.value.length || savedQueries.value.length
        ? 'Der aktuelle Stand ist nicht im Browser gesichert. Die Exportdatei enthält weder Entwürfe noch gespeicherte Abfragen.'
        : 'Der aktuelle Stand ist nicht im Browser gesichert. Exportiere die Datei vor dem Schließen.'
})
const panel = ref('records')
const sql = ref('')
const sqlEditor = ref(null)
const savedQueryActions = ref(null)
const queryError = ref('')
const confirmation = shallowRef(null)
const recordForm = shallowRef(null)
const structureTarget = shallowRef(null)
const structureField = computed(() => structureTarget.value?.field)
const structureFormArea = ref(null)
const structureTableArea = ref(null)
const pendingDelete = shallowRef(null)
let formToken = 0

const sqlExamples = [
    { label: 'CTE und JSON', sql: `WITH filme(daten) AS (\n    VALUES ('{"titel":"Licht im Hof","sprachen":["de","en"]}')\n)\nSELECT json_extract(daten, '$.titel') AS titel,\n       json_array_length(daten, '$.sprachen') AS sprachen\nFROM filme;` },
    { label: 'Tabelle und automatisch vergebene IDs', sql: "CREATE TABLE filme (\n    id INTEGER PRIMARY KEY,\n    titel TEXT NOT NULL\n);\nINSERT INTO filme (titel) VALUES ('Licht im Hof'), ('Spätschicht');\nSELECT * FROM filme;" },
]

function showPanel(view) {
    panel.value = view
    recordForm.value = null
    structureTarget.value = null
    appendTarget.value = null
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
    structureTableArea.value?.querySelectorAll('tbody tr')[index]?.querySelector('button')?.focus()
}

async function saveStructure(changes) {
    const { field, table } = structureTarget.value
    const completed = await perform('structure', { table: table.name, expectedSql: table.sql,
        column: field.name, changes }, 'Struktur gespeichert.')
    if (completed) await closeStructure(changes.name ?? field.name)
}

async function openTable(table) {
    if (await perform('inspect', { table, offset: 0 })) {
        selectedDraft.value = ''
        showPanel('records')
    }
}

function openCreateDatabaseDialog() {
    if (busy.value || bytes.value) return
    error.value = ''
    newDatabaseName.value = ''
    createDatabaseDialog.value = true
}

function cancelCreateDatabase() {
    if (busy.value) return
    error.value = ''
    createDatabaseDialog.value = false
}

function restoreDatabaseCreateFocus() {
    const target = bytes.value ? tableEntryButton : createDatabaseButton
    target.value?.focus()
}

async function createDatabase() {
    const name = newDatabaseName.value.trim()
    if (!createDatabaseDialog.value || busy.value || bytes.value || !name) return
    if (await perform('reset', { name, offset: 0 }, 'Datenbank angelegt.')) resetWorkspaceView()
    if (bytes.value) createDatabaseDialog.value = false
}

function openCreateTableDialog(event) {
    if (busy.value || !bytes.value) return
    error.value = ''
    newTableName.value = ''
    tableDialogTrigger.value = event.currentTarget
    createTableDialog.value = true
}

function cancelCreateTable() {
    if (busy.value) return
    error.value = ''
    createTableDialog.value = false
}

function restoreTableCreateFocus() {
    const target = tableDialogTrigger.value
    if (target?.isConnected) target.focus()
    else draftHeading.value?.focus()
    tableDialogTrigger.value = null
}

function selectDraft(name) {
    error.value = ''
    selectedDraft.value = name
    showPanel('structure')
}

async function reserveTable() {
    const table = newTableName.value.trim()
    if (busy.value || !createTableDialog.value || !table) return
    if (!await perform('reserveTable', { table }, 'Tabellenname gespeichert.')) return
    selectDraft(table)
    tableDialogTrigger.value = null
    createTableDialog.value = false
}

async function discardDraft() {
    if (await perform('discardTable', { table: activeDraft.value }, 'Tabellenentwurf verworfen.')) {
        selectedDraft.value = ''
        showPanel('records')
    }
}

async function createTable(sqlText, createdTable) {
    if (!draftTables.value.includes(createdTable)) return
    if (await perform('create', { sql: sqlText, createdTable, offset: 0 }, 'Felder gespeichert.')) {
        selectedDraft.value = ''
        showPanel('structure')
        await nextTick()
        appendButton.value?.focus()
    }
}

async function openAppendField() {
    error.value = ''
    appendTarget.value = workspace.value.table
    await nextTick()
    appendFormArea.value?.querySelector('input')?.focus()
}

async function closeAppendField() {
    error.value = ''
    appendTarget.value = null
    await nextTick()
    appendButton.value?.focus()
}

async function appendField(column) {
    const table = appendTarget.value
    if (await perform('addField', { table: table.name, expectedSql: table.sql, column, offset: 0 }, 'Feld hinzugefügt.')) {
        await closeAppendField()
    } else if (workspace.value.table?.name !== table.name || workspace.value.table.sql !== table.sql) {
        appendTarget.value = null
    }
}

function requestStructureDeletion(event, field = null) {
    if (busy.value || !workspace.value.table?.editable) return
    structureDeleteTrigger = event.currentTarget
    error.value = ''
    pendingStructureDelete.value = { table: workspace.value.table, field }
}

function cancelStructureDeletion() {
    if (busy.value) return
    error.value = ''
    pendingStructureDelete.value = null
}

function restoreStructureDeleteFocus() {
    const fallback = appendButton.value ?? tableHeading.value ?? draftHeading.value ?? tableEntryButton.value ?? createDatabaseButton.value
    const target = structureDeleteTrigger?.isConnected ? structureDeleteTrigger : fallback
    target?.focus()
    structureDeleteTrigger = null
}

async function deleteStructureItem() {
    const target = pendingStructureDelete.value
    if (busy.value || !target || structureDeletionBlock.value || target.table !== workspace.value.table) return
    const { table, field } = target
    const action = field ? 'dropField' : 'dropTable'
    const completed = await perform(action, { table: table.name, expectedSql: table.sql, column: field?.name, offset: 0 },
        field ? 'Feld gelöscht.' : 'Tabelle gelöscht.')
    if (!completed) return
    structureDeleteTrigger = null
    pendingStructureDelete.value = null
    queryResult.value = null
    if (!field) showPanel('records')
}

function openRecord(record) {
    if (!record && remainingRecordSlots.value === 0) return
    pendingDelete.value = null
    recordForm.value = { record, token: ++formToken }
}

function openSamples() {
    if (!props.fakerEnabled || busy.value || !workspace.value.table?.editable || remainingRecordSlots.value === 0) return
    error.value = ''
    sampleTarget.value = workspace.value.table
}

async function closeSamples() {
    if (busy.value) return
    error.value = ''
    sampleTarget.value = null
    await nextTick()
    sampleButton.value?.focus()
}

async function insertSamples(rows) {
    const table = sampleTarget.value
    if (busy.value || !table || table !== workspace.value.table) return
    if (await perform('seedRecords', { table: table.name, expectedSql: table.sql, rows, offset: 0 },
        `${rows.length} ${rows.length === 1 ? 'Beispieldatensatz eingefügt' : 'Beispieldatensätze eingefügt'}.`)) {
        await closeSamples()
    }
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

async function openSavedQuery(event, query) {
    const trigger = event.currentTarget
    if (panel.value !== 'sql') {
        showPanel('sql')
        await nextTick()
    }
    savedQueryActions.value?.loadQuery(query, trigger)
}

function loadSqlQuery(querySql) {
    sql.value = querySql
    error.value = ''
    queryResult.value = null
    nextTick(() => sqlEditor.value?.focus())
}

async function updateSavedQueries(action, input, message) {
    queryError.value = ''
    const saved = await perform(action, input, message)
    if (!saved) {
        queryError.value = error.value
        error.value = ''
    }
    return saved
}

function saveSqlQuery(query, previousName) {
    return updateSavedQueries('saveQuery', { query, previousName }, 'Abfrage gespeichert.')
}

function deleteSqlQuery(queryName) {
    return updateSavedQueries('deleteQuery', { queryName }, 'Abfrage gelöscht.')
}

async function requestConfirmation(file = null) {
    confirmation.value = { file }
    await nextTick()
    cancelConfirmationButton.value?.focus()
}

function requestDatabaseDeletion() {
    if (bytes.value && !busy.value) return requestConfirmation()
}

function queueImport(event) {
    const file = event.target.files?.[0]
    event.target.value = ''
    if (!file || busy.value) return
    if (file.size > maxDatabaseSize) {
        error.value = 'Die SQLite-Datei darf höchstens 16 MiB groß sein.'
        return
    }
    if (bytes.value) return requestConfirmation(file)
    return importDatabase(file)
}

async function importDatabase(file) {
    const previousBytes = bytes.value
    readingImport.value = true
    try {
        const imported = new Uint8Array(await file.arrayBuffer())
        const name = file.name.replace(/\.(?:sqlite3?|db3?)$/i, '').trim() || 'Importierte Datenbank'
        const importedDatabase = await perform('import', { name, bytes: imported, table: null, offset: 0 }, 'Datenbank importiert.')
        if (importedDatabase || bytes.value !== previousBytes) resetWorkspaceView()
    } catch {
        error.value = 'Die Datei konnte nicht gelesen werden.'
    } finally {
        readingImport.value = false
    }
}

async function cancelConfirmation() {
    const trigger = confirmation.value?.file ? importButton : deleteDatabaseButton
    confirmation.value = null
    await nextTick()
    trigger.value?.focus()
}

async function confirmDatabaseAction() {
    if (busy.value || !confirmation.value || !bytes.value) return
    const { file } = confirmation.value
    if (file) {
        await importDatabase(file)
    } else {
        const previousBytes = bytes.value
        if (await deleteDatabase() || bytes.value !== previousBytes) resetWorkspaceView()
    }
    await cancelConfirmation()
    if (!bytes.value) createDatabaseButton.value?.focus()
}

function resetWorkspaceView() {
    newDatabaseName.value = ''
    selectedDraft.value = ''
    sql.value = ''
    queryError.value = ''
    showPanel('records')
}

function exportDatabase() {
    if (!bytes.value) return
    const url = URL.createObjectURL(new Blob([bytes.value], { type: 'application/vnd.sqlite3' }))
    const link = document.createElement('a')
    link.href = url
    const filename = databaseName.value.replace(/[<>:"/\\|?*\x00-\x1f]/g, '-').replace(/[. ]+$/, '')
    link.download = `${filename || 'Datenbank'}.sqlite3`
    document.body.append(link)
    link.click()
    link.remove()
    setTimeout(() => URL.revokeObjectURL(url), 1000)
    const excluded = [
        draftTables.value.length && 'Entwürfe ohne Felder',
        savedQueries.value.length && 'gespeicherte Abfragen',
    ].filter(Boolean)
    status.value = excluded.length
        ? `SQLite-Datei zum Download bereitgestellt. Nicht enthalten: ${excluded.join(', ')}.`
        : 'SQLite-Datei zum Download bereitgestellt.'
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
.table-list h2, .editor-heading h2, .empty-workbench h2 { font-size: 1.25rem; line-height: 1.3; overflow-wrap: anywhere; }
.list-heading span { font-size: .8rem; color: var(--muted); }
.table-list ul { display: grid; gap: 3px; list-style: none; padding: 0; margin: 0; }
.table-list li button { display: flex; align-items: center; gap: 7px; width: 100%; min-height: 44px; padding: 7px 8px; border: 1px solid transparent; border-radius: 6px; text-align: left; }
.table-list li button:hover { background: white; }
.table-list li button[aria-pressed='true'] { border-color: #84b5b4; background: white; box-shadow: inset 3px 0 var(--accent); }
.table-list code { overflow-wrap: anywhere; }
.query-shortcuts { display: grid; gap: 8px; padding-top: 12px; margin-top: 4px; border-top: 1px solid var(--line); }
.query-shortcuts button { overflow-wrap: anywhere; }
.database-name { font-weight: 650; overflow-wrap: anywhere; }
.table-symbol { color: var(--accent); font-size: 1.2rem; line-height: 1; }
.view-label { margin-inline-start: auto; font-size: .74rem; color: var(--muted); }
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
.record-pagination { justify-content: space-between; }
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
.delete-structure-summary { overflow-wrap: anywhere; }
.replacement { display: grid; gap: 8px; border-color: #d7bc81; background: #fff9e9; color: #644607; }
.sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
@media (pointer: fine) {
    .records-table tbody td { padding-block: 3px; }
    .records-table .row-actions .control { min-height: 32px; padding-block: 3px; }
}
@media (max-width: 720px) {
    .workbench { grid-template-columns: minmax(0, 1fr); }
    .table-list { border-inline-end: 0; border-bottom: 1px solid var(--line); border-radius: 10px 10px 0 0; }
    .table-list ul { display: flex; flex-wrap: wrap; }
    .table-list li button { background: #f8fbfb; border-color: var(--line); }
    .table-list .new-table { align-self: flex-start; }
    .editor-heading .example-selector { width: 100%; }
    .database-workshop :deep(.column-inputs) { grid-template-columns: minmax(0, 1fr); }
}
</style>
