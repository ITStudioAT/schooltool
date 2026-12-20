<template>
    <article class="book-queries" aria-labelledby="book-queries-title">
        <h1 id="book-queries-title">Abfragen</h1>

        <section v-if="!opened" class="book-queries__intro">
            <h2>Tabelle <code>{{ tableName }}</code></h2>
            <p>Die Tabelle enthält anfangs 100 Beispieldatensätze. Änderungen werden in diesem Browser gespeichert.</p>
            <button type="button" class="book-button book-button--primary" @click="openTable">Tabelle buch öffnen</button>
            <p v-if="loadError" role="alert" class="book-error">{{ loadError }}</p>
        </section>

        <section v-else aria-labelledby="book-table-title" class="book-queries__workspace">
            <header class="book-toolbar">
                <div>
                    <h2 id="book-table-title" ref="tableHeading" tabindex="-1">Tabelle <code>{{ tableName }}</code></h2>
                    <p>{{ books.length }} {{ books.length === 1 ? 'Buch' : 'Bücher' }}</p>
                </div>
                <div class="book-actions">
                    <button type="button" class="book-button" :disabled="rowActionsDisabled" @click="opened = false">Tabelle schließen</button>
                    <button type="button" class="book-button book-button--primary" :disabled="rowActionsDisabled"
                        @click="editBook(newBookDraft())">Buch hinzufügen</button>
                </div>
            </header>

            <p v-if="feedbackMessage" role="status" class="book-feedback">{{ feedbackMessage }}</p>
            <p v-if="deleteError" role="alert" class="book-error">{{ deleteError }}</p>

            <form v-if="draft" class="book-editor" aria-labelledby="book-editor-title" @submit.prevent="submitBook">
                <h3 id="book-editor-title" ref="editorHeading" tabindex="-1">
                    {{ draft.id === null ? 'Buch hinzufügen' : `Buch ${draft.id} bearbeiten` }}
                </h3>
                <fieldset class="book-editor__fields" :disabled="saving">
                    <label v-for="editor in bookEditors" :key="editor.name">
                        <span>{{ editor.label }}</span>
                        <input v-if="editor.name === 'harter_einband'" v-model="draft.harter_einband"
                            type="checkbox" name="harter_einband" :true-value="1" :false-value="0" />
                        <input v-else v-model="draft[editor.name]" :name="editor.name" :type="editor.type"
                            :maxlength="editor.maxlength" :pattern="editor.pattern" :inputmode="editor.inputmode"
                            :required="editor.required" :min="editor.min" :max="editor.max" :step="editor.step" />
                    </label>
                </fieldset>
                <p v-if="saveError" role="alert" class="book-error">{{ saveError }}</p>
                <div class="book-actions">
                    <button type="button" class="book-button" :disabled="saving" @click="cancelEditing">Abbrechen</button>
                    <button type="submit" class="book-button book-button--primary" :disabled="saving">
                        {{ saving ? 'Wird gespeichert …' : 'Speichern' }}
                    </button>
                </div>
            </form>

            <div class="book-table-scroll" role="region" aria-label="Bücherdaten" tabindex="0">
                <table aria-labelledby="book-table-title">
                    <thead>
                        <tr>
                            <th scope="col">Aktion</th>
                            <th v-for="column in bookColumns" :key="column.name" scope="col">
                                <span :title="column.label">{{ column.name }}</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in books" :key="row.id">
                            <td>
                                <div class="book-row-actions">
                                    <button type="button" class="book-button book-button--row" :disabled="rowActionsDisabled"
                                        :aria-label="`Buch ${row.id} bearbeiten`" title="Bearbeiten" @click="editBook(row)">
                                        <v-icon icon="mdi-pencil-outline" size="18" aria-hidden="true" />
                                    </button>
                                    <button type="button" class="book-button book-button--row book-button--delete"
                                        :disabled="rowActionsDisabled" :aria-label="`Buch ${row.id} löschen`"
                                        title="Löschen" @click="removeBook(row)">
                                        <v-icon icon="mdi-trash-can-outline" size="18" aria-hidden="true" />
                                    </button>
                                </div>
                            </td>
                            <th scope="row">{{ row.id }}</th>
                            <td v-for="column in dataColumns" :key="column.name">{{ cellValue(column.name, row[column.name]) }}</td>
                        </tr>
                        <tr v-if="!books.length">
                            <td :colspan="bookColumns.length + 1">Die Tabelle enthält keine Bücher.</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <details>
                <summary>MySQL-Tabellenstruktur</summary>
                <pre><code>{{ createBookTableSql }}</code></pre>
            </details>
        </section>
    </article>
</template>

<script setup>
import { computed, nextTick, onMounted, ref } from 'vue'
import { tableName } from './bookTableSchema'
import { bookColumns, bookEditors, createBookTableSql, deleteBook, newBookDraft, readBookTable, saveBook } from './bookQueriesData'

const props = defineProps({ openImmediately: Boolean, guest: Boolean })
let guestSnapshot = null
const guestStorage = {
    getItem: () => guestSnapshot,
    setItem: (key, value) => { guestSnapshot = value },
}
const storage = props.guest ? guestStorage : undefined
const dataColumns = bookColumns.slice(1)
const books = ref([])
const opened = ref(false)
const draft = ref(null)
const saving = ref(false)
const deleting = ref(false)
const loadError = ref('')
const saveError = ref('')
const deleteError = ref('')
const feedbackMessage = ref('')
const editorHeading = ref(null)
const tableHeading = ref(null)
const rowActionsDisabled = computed(() => draft.value !== null || deleting.value)
const priceFormat = new Intl.NumberFormat('de-AT', { minimumFractionDigits: 2, maximumFractionDigits: 2 })

function cellValue(field, value) {
    if (value === undefined || value === null || value === '') return '—'
    if (field === 'harter_einband') return value === 1 ? 'Ja (1)' : 'Nein (0)'
    if (field === 'anschaffungspreis') return priceFormat.format(value)
    return value
}

async function openTable() {
    loadError.value = ''
    deleteError.value = ''
    feedbackMessage.value = ''
    try {
        books.value = readBookTable(storage)
        opened.value = true
        await nextTick()
        tableHeading.value?.focus()
    } catch (error) {
        loadError.value = error?.message || 'Die Tabelle konnte nicht geöffnet werden.'
    }
}

async function editBook(row) {
    draft.value = { ...newBookDraft(), ...row }
    saveError.value = ''
    deleteError.value = ''
    feedbackMessage.value = ''
    await nextTick()
    editorHeading.value?.focus()
}

async function cancelEditing() {
    draft.value = null
    await nextTick()
    tableHeading.value?.focus()
}

async function submitBook() {
    if (saving.value || !draft.value) return

    saving.value = true
    saveError.value = ''
    try {
        const saved = await saveBook(draft.value, storage)
        books.value = saved.books
        feedbackMessage.value = `Buch ${saved.id} gespeichert.`
        await cancelEditing()
    } catch (error) {
        saveError.value = error?.message || 'Das Buch konnte nicht gespeichert werden.'
    } finally {
        saving.value = false
    }
}

async function removeBook(row) {
    if (rowActionsDisabled.value || !window.confirm(`Buch ${row.id} „${row.titel}“ löschen?`)) return

    deleting.value = true
    deleteError.value = ''
    feedbackMessage.value = ''
    try {
        const result = await deleteBook(row, storage)
        books.value = result.books
        if (result.error) {
            deleteError.value = result.error
        } else {
            feedbackMessage.value = `Buch ${row.id} gelöscht.`
        }
        await nextTick()
        tableHeading.value?.focus({ preventScroll: true })
    } catch (error) {
        deleteError.value = error?.message || 'Das Buch konnte nicht gelöscht werden.'
    } finally {
        deleting.value = false
    }
}

onMounted(() => { if (props.openImmediately) void openTable() })
</script>

<style scoped>
.book-queries {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 16px;
    max-inline-size: 1440px;
    margin-inline: auto;
    color: #173458;
    font-size: .875rem;
}

.book-queries h1 {
    font-size: 1.7rem;
    line-height: 1.25;
}

.book-queries :is(h2, h3) {
    font-size: 1rem;
    line-height: 1.4;
}

.book-queries__intro,
.book-editor {
    padding: 12px 14px;
    border: 1px solid #c8d5e5;
    border-radius: 12px;
    background: white;
}

.book-queries__intro,
.book-queries__workspace,
.book-editor {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 8px;
}

.book-queries__intro {
    justify-items: start;
    max-inline-size: 230px;
}

.book-queries__intro p {
    line-height: 1.45;
}

.book-toolbar,
.book-actions {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
}

.book-toolbar {
    justify-content: space-between;
}

.book-button {
    min-block-size: 44px;
    padding: 8px 14px;
    border: 1px solid #aebed1;
    border-radius: 8px;
    background: white;
    color: #173458;
    font-weight: 650;
}

.book-button--primary {
    border-color: #1b62c5;
    background: #1b62c5;
    color: white;
}

.book-button--row {
    display: inline-grid;
    place-items: center;
    inline-size: 34px;
    min-block-size: 34px;
    padding: 0;
}

.book-row-actions {
    display: flex;
    gap: 4px;
}

.book-button--delete {
    color: #a62e30;
}

.book-button--delete:hover:not(:disabled) {
    background: #fff1f1;
    border-color: currentColor;
}

.book-button:disabled {
    opacity: .5;
}

.book-queries :is(button, input, summary, .book-table-scroll):focus-visible {
    outline: 3px solid #1b62c5;
    outline-offset: 2px;
}

.book-editor__fields {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 210px), 1fr));
    gap: 8px;
    min-inline-size: 0;
    padding: 0;
    border: 0;
}

.book-editor__fields label {
    display: grid;
    align-content: start;
    gap: 4px;
    font-weight: 600;
}

.book-editor__fields input:not([type="checkbox"]) {
    inline-size: 100%;
    min-block-size: 40px;
    padding: 6px 9px;
    border: 1px solid #aebed1;
    border-radius: 6px;
    background: white;
    color: #173458;
    font-weight: 400;
}

.book-editor__fields input[type="checkbox"] {
    inline-size: 20px;
    block-size: 20px;
    accent-color: #1b62c5;
}

.book-table-scroll {
    max-block-size: min(62vh, 38rem);
    overflow: auto;
    border: 1px solid #c8d5e5;
    border-radius: 10px;
    background: white;
}

.book-table-scroll table {
    inline-size: 100%;
    border-spacing: 0;
    font-size: .9rem;
    text-align: start;
}

.book-table-scroll :is(th, td) {
    max-inline-size: 240px;
    padding: 8px 12px;
    border-block-end: 1px solid #e4ebf3;
    text-align: start;
    vertical-align: middle;
}

.book-table-scroll td {
    min-inline-size: 120px;
    overflow-wrap: anywhere;
}

.book-table-scroll thead th {
    position: sticky;
    inset-block-start: 0;
    z-index: 1;
    background: #eaf1fb;
    white-space: nowrap;
}

.book-table-scroll tbody tr:nth-child(even) {
    background: #f7f9fc;
}

.book-table-scroll tbody td:first-child {
    min-inline-size: auto;
}

.book-queries summary {
    cursor: pointer;
    font-weight: 650;
}

.book-queries pre {
    max-inline-size: 100%;
    padding: 10px;
    overflow: auto;
    background: #eaf1fb;
}

.book-feedback {
    color: #237353;
}

.book-error {
    color: #a62e30;
}
</style>
