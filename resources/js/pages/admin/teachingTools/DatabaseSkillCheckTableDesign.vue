<template>
    <section class="skill-check-table-design" :class="sectionClass" :aria-labelledby="headingId">
        <h2 :id="headingId">{{ title }}</h2>
        <h3>Aufgabenstellung</h3>
        <p>{{ taskIntro }}</p>
        <p>Die {{ tableLabel }} soll mindestens 15 sinnvolle Datenfelder beinhalten und jedenfalls über folgende Datentypen verfügen:</p>
        <ul>
            <li v-for="requirement in typeRequirements" :key="requirement">{{ requirement }}</li>
        </ul>
        <p>Erläutern Sie für jedes Datenfeld in der Spalte „Zweck“, was Sie mit dem Feld beabsichtigen.</p>

        <details class="skill-check-solution">
            <summary>Mögliche Lösung - Schema</summary>
            <DatabaseLabTable :caption="`Tabelle ${tableName} · ${schemaRows.length} Datenfelder`"
                :columns="schemaColumns" :rows="schemaRows" />
        </details>
    </section>
</template>

<script setup>
import { computed } from 'vue'
import DatabaseLabTable from './DatabaseLabTable.vue'

const props = defineProps({
    headingId: { type: String, required: true },
    sectionClass: { type: String, default: '' },
    title: { type: String, required: true },
    taskIntro: { type: String, required: true },
    tableLabel: { type: String, required: true },
    tableName: { type: String, required: true },
    schemaFields: { type: Array, required: true },
})

const typeRequirements = [
    'Textfeld mit variabler Länge',
    'Zahlenfeld für Ganzzahlen',
    'Zahlenfeld für Dezimalzahlen',
    'Datumsfeld',
    'Wahr/Falsch-Feld',
]
const schemaColumns = [
    { key: 'feld', heading: 'Feld' },
    { key: 'datentyp', heading: 'MySQL-Datentyp' },
    { key: 'zweck', heading: 'Zweck' },
]
const schemaRows = computed(() => props.schemaFields.map(field => ({ ...field, id: field.feld })))
</script>

<style scoped>
.skill-check-table-design {
    margin-top: 16px;
    padding: clamp(16px, 2.4vw, 24px);
    border: 1px solid var(--line);
    border-radius: 12px;
    background: white;
    color: var(--ink);
}
.skill-check-table-design h2 {
    margin: 0 0 12px;
    font-size: 1.3rem;
    line-height: 1.25;
}
.skill-check-table-design h3 {
    margin: 0 0 6px;
    font-size: 1rem;
    line-height: 1.3;
}
.skill-check-table-design p {
    max-width: 72ch;
    margin: 0;
    line-height: 1.6;
}
.skill-check-table-design :is(p, ul) + p { margin-top: 12px; }
.skill-check-table-design ul {
    margin: 6px 0 0;
    padding-left: 1.4rem;
    line-height: 1.6;
}
.skill-check-solution {
    margin-top: 18px;
    padding-top: 10px;
    border-top: 1px solid var(--line);
}
.skill-check-solution summary {
    min-height: 44px;
    padding: 8px 0;
    font-weight: 650;
    color: var(--skill-check-accent);
    cursor: pointer;
}
.skill-check-solution summary:focus-visible {
    outline: 2px solid var(--skill-check-accent);
    outline-offset: 3px;
}
.skill-check-solution[open] summary { margin-bottom: 10px; }
</style>
