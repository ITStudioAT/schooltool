<template>
    <div class="table-region" :class="{ 'wide-table': wide }" :tabindex="wide ? 0 : undefined"
        :role="wide ? 'region' : undefined" :aria-label="wide ? caption : undefined">
        <table>
            <caption>{{ caption }}</caption>
            <thead>
                <tr>
                    <th v-for="column in columns" :key="column.key" scope="col"
                        :class="{ 'marked-axis': highlight.column === column.key }">
                        {{ column.heading ?? column.key }}
                    </th>
                    <th v-if="matchIds" scope="col" class="match-cell">Treffer</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="row in rows" :key="row.id" :class="{
                    'matched-row': matchIds?.includes(row.id),
                    'marked-row': highlight.row === row.id && (!highlight.column || highlight.wholeRow),
                }">
                    <td v-for="column in columns" :key="column.key" :class="{
                        'marked-axis': highlight.column === column.key && !highlight.row,
                        'marked-field': (highlight.column === column.key && highlight.row === row.id)
                            || highlight.cells?.[row.id]?.includes(column.key),
                    }">{{ row[column.key] }}</td>
                    <td v-if="matchIds" class="match-cell">
                        <span v-if="matchIds.includes(row.id)" role="img" aria-label="Treffer">✓</span>
                        <span v-else role="img" aria-label="Kein Treffer">–</span>
                    </td>
                </tr>
                <tr v-if="rows.length === 0">
                    <td :colspan="columns.length" class="empty-result">Keine passenden Datensätze.</td>
                </tr>
            </tbody>
        </table>
    </div>
</template>

<script setup>
defineProps({
    caption: { type: String, required: true },
    columns: { type: Array, required: true },
    rows: { type: Array, required: true },
    highlight: { type: Object, default: () => ({}) },
    matchIds: { type: Array, default: null },
    wide: Boolean,
})
</script>

<style scoped>
.table-region {
    min-width: 0;
    overflow: auto;
    border: 1px solid var(--line);
    border-radius: 9px;
    background: white;
}
.table-region:focus-visible { outline: 2px solid var(--accent); outline-offset: 3px; }
table { width: 100%; border-collapse: separate; border-spacing: 0; font-size: .87rem; text-align: left; }
caption {
    padding: 9px 11px;
    border-bottom: 1px solid var(--line);
    background: white;
    font-weight: 720;
    text-align: left;
}
th, td { padding: 7px clamp(4px, .7vw, 11px); border-bottom: 1px solid var(--line); }
th {
    background: #e9f0f4;
    color: #263f56;
    font: 700 .79rem var(--mono);
    overflow-wrap: anywhere;
}
td { overflow-wrap: anywhere; font-variant-numeric: tabular-nums; }
tr:last-child td { border-bottom: 0; }
.wide-table :is(th, td) { white-space: nowrap; padding-inline: 9px; }
.matched-row td { background: #cbeae3; color: #134b43; font-weight: 700; }
.marked-row td { background: #e4f3ef; }
.marked-row td:first-child { box-shadow: inset 3px 0 var(--accent); }
.marked-axis { background: #dfedf9; color: #224b70; }
td.marked-field { background: #fff0cd; color: #6b4004; box-shadow: inset 0 0 0 2px #ac761a; font-weight: 800; }
.match-cell { width: 1%; text-align: center; white-space: nowrap; overflow-wrap: normal; }
.match-cell span { font-weight: 800; }
.matched-row .match-cell span {
    display: inline-grid;
    place-items: center;
    inline-size: 1.375rem;
    block-size: 1.375rem;
    border-radius: 50%;
    background: var(--accent);
    color: white;
    line-height: 1;
}
.empty-result { color: #4b6172; }
</style>
