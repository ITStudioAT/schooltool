<template>
    <DatabaseLabShell :title="title" heading-id="database-skill-check-title">
        <div class="skill-check-topics" role="group" aria-label="Themen für den Skill Check">
            <button v-for="topic in topics" :key="topic" type="button" class="skill-check-topic"
                :aria-pressed="selectedTopic === topic" @click="toggleTopic(topic)">
                {{ topic }}
            </button>
        </div>
        <template v-if="selectedTopic === tableDesignTopic">
            <div class="skill-check-tables" role="group" aria-label="Tabellen für den Tabellenentwurf">
                <button v-for="table in tableOptions" :key="table" type="button" class="skill-check-table"
                    :aria-pressed="selectedTable === table" @click="selectTable(table)">
                    {{ table }}
                </button>
            </div>
            <DatabaseSkillCheckCustomers v-if="selectedTable === 'Kunden'" />
        </template>
    </DatabaseLabShell>
</template>

<script setup>
import { ref } from 'vue'
import DatabaseLabShell from './DatabaseLabShell.vue'
import DatabaseSkillCheckCustomers from './DatabaseSkillCheckCustomers.vue'

defineProps({ title: { type: String, required: true } })

const tableDesignTopic = 'Tabellenentwurf inkl. Datentypen'
const topics = [
    tableDesignTopic,
    'Einfache Selektionsabfragen',
    'Relationen',
]
const tableOptions = ['Kunden', 'Artikel', 'Speisen', 'Nachrichten']
const selectedTopic = ref(null)
const selectedTable = ref('Kunden')

function toggleTopic(topic) {
    selectedTopic.value = selectedTopic.value === topic ? null : topic
}

function selectTable(table) {
    selectedTable.value = table
}
</script>

<style scoped>
.skill-check-topics {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 176px), 1fr));
    gap: 8px;
}
.skill-check-topic {
    min-height: 48px;
    padding: 8px 12px;
    border: 1px solid var(--line);
    border-radius: 8px;
    background: white;
    color: var(--ink);
    font-weight: 700;
    line-height: 1.3;
    text-align: left;
    cursor: pointer;
}
.skill-check-topic:hover { border-color: var(--skill-check-accent); }
.skill-check-topic[aria-pressed='true'] {
    border-color: var(--skill-check-accent);
    background: var(--skill-check-band);
    color: var(--skill-check-accent);
}
.skill-check-topic:focus-visible {
    outline: 2px solid var(--skill-check-accent);
    outline-offset: 2px;
}
.skill-check-tables {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 120px), 1fr));
    gap: 8px;
    margin-top: 10px;
}
.skill-check-table {
    min-height: 44px;
    padding: 6px 12px;
    border: 1px solid var(--line);
    border-radius: 8px;
    background: white;
    color: var(--muted);
    font-family: inherit;
    font-size: .9rem;
    font-weight: 600;
    line-height: 1.3;
    cursor: pointer;
}
.skill-check-table:hover { border-color: var(--skill-check-accent); color: var(--skill-check-accent); }
.skill-check-table[aria-pressed='true'] {
    border-color: var(--skill-check-accent);
    background: var(--skill-check-band);
    color: var(--skill-check-accent);
}
.skill-check-table:focus-visible {
    outline: 2px solid var(--skill-check-accent);
    outline-offset: 2px;
}
</style>
