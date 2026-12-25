<template>
    <v-dialog :model-value="true" persistent scrollable max-width="1040" aria-labelledby="sample-dialog-title">
        <v-card>
            <v-card-title id="sample-dialog-title" class="sample-title">Beispieldaten für „{{ table.name }}“</v-card-title>
            <v-card-text class="sample-body">
                <p>Die neuen Zeilen werden ergänzt, nicht ersetzt. SQLite-Regeln und Trigger gelten wie beim normalen Einfügen.</p>
                <div class="sample-layout">
                    <form id="workshop-sample-form" @submit.prevent="generate">
                        <fieldset :disabled="busy || generating || stale">
                            <legend class="visually-hidden">Beispieldaten konfigurieren</legend>
                            <div class="sample-settings">
                                <label>Anzahl (1–{{ maxSampleCount }})
                                    <input v-model.number="count" type="number" min="1" :max="maxSampleCount"
                                        step="1" required autofocus />
                                </label>
                                <label>Sprache
                                    <select v-model="locale">
                                        <option value="de_DE">Deutsch (Deutschland)</option>
                                        <option value="de_AT">Deutsch (Österreich)</option>
                                        <option value="en_US">Englisch (USA)</option>
                                    </select>
                                </label>
                            </div>
                            <h3>Felder zuordnen</h3>
                            <p v-if="columns.length > 64">Die Tabelle hat mehr als 64 Felder. Für sie ist der Generator nicht verfügbar.</p>
                            <div v-for="column in columns" :key="column.field.name" class="sample-column">
                                <label class="sample-field">
                                    <span><strong>{{ column.field.name }}</strong> <small>{{ column.field.type }}</small></span>
                                    <select v-model="column.kind" :disabled="column.field.automatic">
                                        <option v-for="(label, kind) in column.options" :key="kind" :value="kind">{{ label }}</option>
                                    </select>
                                </label>
                                <div v-if="['integer', 'decimal', 'year'].includes(column.kind)" class="sample-settings">
                                    <label>Von <input v-model.number="column.min" type="number" step="1" required /></label>
                                    <label>Bis <input v-model.number="column.max" type="number" step="1" required /></label>
                                </div>
                                <label v-else-if="column.kind === 'fixed'">Fester Wert
                                    <input v-model="column.fixed" maxlength="240" />
                                </label>
                                <label v-else-if="column.kind === 'sequence'">Startwert
                                    <input v-model.number="column.start" type="number" step="1" required />
                                </label>
                                <label v-else-if="column.kind === 'choices'">Ein Wert pro Zeile
                                    <textarea v-model="column.choices" rows="2" maxlength="2000" required />
                                </label>
                            </div>
                        </fieldset>
                    </form>

                    <section class="sample-preview" aria-labelledby="sample-preview-title">
                        <h3 id="sample-preview-title">Vorschau</h3>
                        <p v-if="generating" role="status">Beispieldaten werden erstellt …</p>
                        <template v-else-if="rows.length">
                            <p role="status">{{ rows.length }} Datensätze bereit. Vorschau der ersten {{ shownRows.length }}.</p>
                            <div class="sample-scroll" tabindex="0" role="region" aria-label="Beispieldaten-Vorschau">
                                <table>
                                    <thead><tr><th v-for="column in columns" :key="column.field.name" scope="col">
                                        {{ column.field.name }}
                                    </th></tr></thead>
                                    <tbody><tr v-for="(row, index) in shownRows" :key="index">
                                        <td v-for="cell in row" :key="cell.name">{{ sampleText(cell) }}</td>
                                    </tr></tbody>
                                </table>
                            </div>
                            <p v-if="automaticValues" class="sample-note">
                                Automatische IDs und Standardwerte setzt SQLite erst beim Einfügen.
                            </p>
                        </template>
                        <p v-else>Erstelle eine Vorschau, bevor du die Beispieldaten einfügst.</p>
                        <p v-if="stale" role="status">Die Tabelle wurde inzwischen geändert. Öffne den Dialog erneut.</p>
                        <v-alert v-if="generationError || error" role="alert" type="error" class="mt-3">
                            {{ generationError || error }}
                        </v-alert>
                    </section>
                </div>
            </v-card-text>
            <v-card-actions class="sample-actions">
                <v-btn min-height="44" :disabled="busy || generating" @click="emit('cancel')">Abbrechen</v-btn>
                <v-btn min-height="44" variant="outlined" type="submit" form="workshop-sample-form"
                    :disabled="busy || generating || stale || columns.length > 64" :loading="generating">
                    {{ rows.length ? 'Neu generieren' : 'Vorschau erstellen' }}
                </v-btn>
                <v-btn min-height="44" color="primary" variant="flat" :disabled="busy || generating || stale || !rows.length"
                    :loading="busy" @click="emit('insert', rows)">{{ rows.length ? `${rows.length} einfügen` : 'Einfügen' }}</v-btn>
            </v-card-actions>
        </v-card>
    </v-dialog>
</template>

<script setup>
import { computed, ref, shallowRef, watch } from 'vue'
import { samples } from '@/routes/admin/teaching-tools/database-workshop'
import { assembleSampleRows, buildSamplePlan, sampleField } from './databaseWorkshopSamples'

const props = defineProps({
    table: { type: Object, required: true }, busy: Boolean, stale: Boolean, error: String,
    remainingSlots: { type: Number, required: true },
})
const emit = defineEmits(['cancel', 'insert', 'clear-error'])
const maxSampleCount = computed(() => Math.min(100, props.remainingSlots))
const count = ref(Math.min(10, maxSampleCount.value))
const locale = ref('de_DE')
const columns = ref(props.table.fields.filter(field => !field.generated).map(sampleField))
const rows = shallowRef([])
const shownRows = computed(() => rows.value.slice(0, 5))
const automaticValues = computed(() => columns.value.some(column => column.kind === 'omit'))
const generating = ref(false)
const generationError = ref('')
watch([count, locale, columns], () => {
    rows.value = []
    generationError.value = ''
    emit('clear-error')
}, { deep: true })

async function generate() {
    if (props.busy || props.stale || generating.value || columns.value.length > 64) return
    generationError.value = ''
    emit('clear-error')
    if (!Number.isInteger(count.value) || count.value < 1 || count.value > maxSampleCount.value) {
        generationError.value = `Gib eine Anzahl zwischen 1 und ${maxSampleCount.value} an.`
        return
    }

    generating.value = true
    rows.value = []
    try {
        const { profiles, entries } = buildSamplePlan(columns.value, count.value)
        const generatedRows = profiles.length > 0
            ? (await window.axios.post(samples.url(), { count: count.value, locale: locale.value, profiles })).data.rows
            : []
        rows.value = assembleSampleRows(entries, generatedRows, count.value)
    } catch (reason) {
        generationError.value = reason.response?.data?.message || reason.message || 'Die Vorschau konnte nicht erstellt werden.'
    } finally {
        generating.value = false
    }
}

function sampleText(cell) {
    if (cell.mode === 'omit') return 'SQLite-Standard'
    if (cell.mode === 'null') return 'NULL'
    return cell.value || 'Leerer Text'
}
</script>

<style scoped>
.sample-title { white-space: normal; overflow-wrap: anywhere; }
.sample-layout { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); align-items: start; gap: 20px; margin-block: 16px; }
.sample-body h3 { margin-bottom: 6px; font-size: 1.05rem; }
.sample-body fieldset { display: grid; gap: 8px; min-width: 0; border: 0; }
.sample-body label { display: grid; gap: 4px; min-width: 0; font-size: .88rem; font-weight: 600; }
.sample-body small { margin-inline-start: 4px; color: #466174; font-weight: 400; }
.sample-body input, .sample-body select, .sample-body textarea {
    width: 100%; min-width: 0; min-height: 44px; padding: 6px 8px; border: 1px solid #9db8c1; border-radius: 6px;
    background: white; color: #14324a; font: inherit;
}
.sample-body :is(input, select, textarea):focus-visible, .sample-scroll:focus-visible { outline: 2px solid #007b80; outline-offset: 2px; }
.sample-settings { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; }
.sample-column { display: grid; gap: 8px; padding: 8px; border: 1px solid #c6d9df; border-radius: 6px; overflow-wrap: anywhere; }
.sample-column .sample-field { grid-template-columns: minmax(0, 1fr) minmax(0, 1.3fr); align-items: center; }
.sample-preview { min-width: 0; padding: 12px; border: 1px solid #c6d9df; border-radius: 8px; background: #f3f8f8; color: #14324a; }
.sample-preview p { margin-block: 4px 10px; }
.sample-note { font-size: .85rem; }
.sample-scroll { overflow: auto; max-width: 100%; }
.sample-scroll table { width: 100%; text-align: start; border-collapse: collapse; }
.sample-scroll :is(th, td) { padding: 6px; max-width: 16ch; border-bottom: 1px solid #c6d9df; overflow-wrap: anywhere; }
.sample-actions { justify-content: flex-end; flex-wrap: wrap; }
.visually-hidden { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
@media (max-width: 720px) { .sample-layout { grid-template-columns: minmax(0, 1fr); } }
</style>
