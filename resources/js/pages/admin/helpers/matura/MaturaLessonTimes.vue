<template>
    <section aria-labelledby="matura-times-heading">
        <h2 id="matura-times-heading" class="text-h6 mb-3">Zeiten</h2>
        <p v-if="loading" role="status">Zeiten werden geladen …</p>
        <v-alert v-else-if="error" type="error" variant="tonal" role="alert">
            {{ error }} <v-btn variant="text" type="button" @click="load">Erneut laden</v-btn>
        </v-alert>
        <form v-else-if="data" class="matura-times-form" :aria-label="data.can_manage ? 'Stundenzeiten bearbeiten' : undefined"
            novalidate @submit.prevent="saveChanges">
            <p v-if="!rows.length">Für diese Schule sind noch keine Stundenzeiten gespeichert.</p>
            <table v-else class="matura-times-table">
                <thead>
                    <tr>
                        <th scope="col">Stunde</th><th scope="col">Beginn</th><th scope="col">Ende</th>
                    </tr>
                </thead>
                <tbody>
                    <template v-for="row in rows" :key="row.number">
                        <tr :class="{ 'matura-time-complete': row.complete }">
                            <th scope="row">
                                <span class="matura-time-number">
                                    {{ row.number }}. Stunde
                                    <span v-if="row.complete" role="img" aria-label="Vollständig"
                                        :class="colorScheme === 'navy' ? 'text-green-lighten-3' : 'text-green-darken-3'">
                                        <v-icon icon="mdi-check" size="16" aria-hidden="true" />
                                    </span>
                                </span>
                            </th>
                            <template v-if="data.can_manage">
                                <td>
                                    <input :id="'matura-time-start-' + row.number" :value="row.starts_at" type="text"
                                        inputmode="numeric" maxlength="5" placeholder="HH:MM" :readonly="saving"
                                        :class="{ 'matura-time-suggested': row.suggestedStart }"
                                        :aria-description="row.suggestedStart ? 'Vorgeschlagen aus dem Ende der vorherigen Stunde' : undefined"
                                        :aria-label="'Beginn, ' + row.number + '. Stunde'" :aria-invalid="Boolean(row.error)"
                                        :aria-describedby="row.error ? 'matura-time-error-' + row.number : undefined"
                                        @focus="row.suggestedStart && $event.target.select()"
                                        @input="updateRow(row.number, 'starts_at', $event.target.value)">
                                </td>
                                <td>
                                    <input :value="row.ends_at" type="text" inputmode="numeric" maxlength="5"
                                        placeholder="HH:MM" :readonly="saving" :aria-label="'Ende, ' + row.number + '. Stunde'"
                                        :aria-invalid="Boolean(row.error)" :aria-describedby="row.error ? 'matura-time-error-' + row.number : undefined"
                                        @input="updateRow(row.number, 'ends_at', $event.target.value)">
                                </td>
                            </template>
                            <template v-else>
                                <td><time :datetime="row.starts_at">{{ row.starts_at }}</time></td>
                                <td><time :datetime="row.ends_at">{{ row.ends_at }}</time></td>
                            </template>
                        </tr>
                        <tr v-if="row.error" class="matura-time-error">
                            <td :id="'matura-time-error-' + row.number" colspan="3" class="text-error text-body-2">{{ row.error }}</td>
                        </tr>
                    </template>
                </tbody>
            </table>
            <v-alert v-if="formError" type="error" variant="tonal" role="alert" class="mt-2">{{ formError }}</v-alert>
            <div v-if="data.can_manage" class="d-flex align-center justify-space-between flex-wrap ga-2 mt-3">
                <v-btn type="button" variant="outlined" prepend-icon="mdi-plus" height="44" :disabled="saving" @click="addRows">
                    Weitere Stunden
                </v-btn>
                <v-btn color="primary" variant="flat" type="submit" height="44" :disabled="!canSave" :loading="saving">
                    Zeiten speichern
                </v-btn>
            </div>
            <p v-if="savedMessage" class="mt-2 text-body-2" role="status">{{ savedMessage }}</p>
        </form>
    </section>
</template>

<script setup>
import { computed, nextTick, ref } from 'vue'
import { index, saveBatch } from '@/actions/App/Http/Controllers/Admin/MaturaLessonTimeController'
import { useMaturaCatalog } from './useMaturaCatalog'

defineProps({ colorScheme: { type: String, required: true } })

const { data, loading, saving, error, formError, load, save } = useMaturaCatalog({ index, store: saveBatch })
const visibleThrough = ref(10)
const drafts = ref(new Map())
const savedMessage = ref('')
const savedRows = computed(() => new Map((data.value?.times ?? []).map((time) => [time.number, time])))
const rows = computed(() => {
    const numbers = new Set(savedRows.value.keys())
    if (data.value?.can_manage) {
        for (let number = 1; number <= visibleThrough.value; number++) numbers.add(number)
    }
    return [...numbers].sort((first, second) => first - second).map((number) => {
        const saved = savedRows.value.get(number)
        const draft = drafts.value.get(number)
        const previousEnd = drafts.value.get(number - 1)?.ends_at ?? savedRows.value.get(number - 1)?.ends_at
        const suggestedStart = !saved && draft?.starts_at === undefined ? parseTime(previousEnd ?? '') : null
        const values = {
            starts_at: draft?.starts_at ?? saved?.starts_at ?? suggestedStart ?? '',
            ends_at: draft?.ends_at ?? saved?.ends_at ?? '',
            suggestedStart,
        }
        const startsAt = parseTime(values.starts_at)
        const endsAt = parseTime(values.ends_at)
        const complete = Boolean(startsAt && endsAt && endsAt > startsAt)
        if (!draft) return { number, ...values, complete }

        let error = ''
        if (!values.starts_at.trim() || !values.ends_at.trim()) {
            error = saved && !values.starts_at.trim() && !values.ends_at.trim()
                ? 'Diese Stunde ist gespeichert. Gib Beginn und Ende ein, um sie zu ändern.'
                : 'Beginn und Ende sind erforderlich.'
        } else if (!startsAt || !endsAt) {
            error = 'Gib eine gültige Uhrzeit ein, z. B. 0850 oder 08:50.'
        } else if (endsAt <= startsAt) {
            error = 'Das Ende muss nach dem Beginn liegen.'
        }
        return { number, ...values, complete, error, payload: { number, starts_at: startsAt, ends_at: endsAt } }
    })
})
const changedRows = computed(() => rows.value.filter((row) => row.payload))
const canSave = computed(() => !saving.value && changedRows.value.length > 0 && !changedRows.value.some((row) => row.error))

function parseTime(value) {
    const match = /^(\d{1,2}):?(\d{2})$/.exec(value.trim())
    if (!match || Number(match[1]) > 23 || Number(match[2]) > 59) return null
    return match[1].padStart(2, '0') + ':' + match[2]
}

function updateRow(number, field, value) {
    const saved = savedRows.value.get(number)
    const change = { ...drafts.value.get(number), [field]: value }
    if (value === saved?.[field]) delete change[field]
    const unchanged = saved ? Object.keys(change).length === 0 : !change.starts_at?.trim() && !change.ends_at?.trim()
    if (unchanged) drafts.value.delete(number)
    else drafts.value.set(number, change)
    formError.value = ''
    savedMessage.value = ''
}

async function addRows() {
    let next = visibleThrough.value + 1
    while (savedRows.value.has(next)) next++
    const firstNew = next
    for (let added = 0; added < 5; next++) {
        if (!savedRows.value.has(next)) added++
    }
    visibleThrough.value = next - 1
    await nextTick()
    document.getElementById('matura-time-start-' + firstNew)?.focus()
}

async function saveChanges() {
    if (!canSave.value || !data.value?.can_manage) return

    if (await save(null, { times: changedRows.value.map((row) => row.payload) })) {
        drafts.value.clear()
        savedMessage.value = 'Zeiten gespeichert.'
    }
}
</script>

<style scoped>
.matura-times-form { max-width: 700px; }
.matura-times-table { width: 100%; border-collapse: collapse; text-align: left; }
.matura-times-table th, .matura-times-table td { padding: 5px 8px; border-bottom: 1px solid var(--v4-line); }
.matura-times-table thead { background: var(--v4-teaching-tint); color: var(--v4-teaching-ink); }
.matura-times-table td { width: 35%; }
.matura-time-number { display: inline-flex; align-items: center; gap: 5px; }
.matura-time-complete { background: color-mix(in srgb, #45a46a 11%, transparent); }
.matura-times-table time, .matura-times-table input { font-variant-numeric: tabular-nums; }
.matura-times-table input {
    width: 100%;
    min-height: 36px;
    padding: 3px 8px;
    border: 1px solid var(--v4-line);
    border-radius: 6px;
    background: var(--v4-card);
    font: inherit;
}
.matura-times-table input:focus-visible { outline: 2px solid var(--v4-emphasis); outline-offset: -2px; }
.matura-times-table input.matura-time-suggested { color: var(--v4-muted); }
.matura-times-table input[aria-invalid='true'] { border-color: rgb(var(--v-theme-error)); }
.matura-time-error td { padding-top: 2px; }
@media (max-width: 520px) {
    .matura-times-table th, .matura-times-table td { padding-inline: 5px; }
}
</style>
