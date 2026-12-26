<template>
    <DatabaseLabShell :title="title" heading-id="database-skill-check-title">
        <div class="skill-check-topics" role="group" aria-label="Themen für den Skill Check">
            <button v-for="topic in topics" :key="topic.id" type="button" class="skill-check-topic"
                :aria-pressed="selectedTopic === topic.id" @click="toggleTopic(topic.id)">
                {{ topic.label }}
            </button>
        </div>
        <template v-if="selectedTopic === tableDesignTopic">
            <div class="skill-check-tables" role="group" aria-label="Tabellen für den Tabellenentwurf">
                <button v-for="table in tableOptions" :key="table.id" type="button" class="skill-check-table"
                    :aria-pressed="selectedTable === table.id" @click="selectTable(table.id)">
                    {{ table.label }}
                </button>
            </div>
            <DatabaseSkillCheckCustomers v-if="selectedTable === defaultTable" />
            <DatabaseSkillCheckTableDesign v-else-if="selectedTable === articleTable"
                heading-id="skill-check-articles-title" title="Artikel" :task-intro="articleTaskIntro"
                table-label="Artikeltabelle" table-name="artikel" :schema-fields="articleSchemaFields" />
            <DatabaseSkillCheckTableDesign v-else-if="selectedTable === dishesTable"
                heading-id="skill-check-dishes-title" title="Speisen" :task-intro="dishesTaskIntro"
                table-label="Speisentabelle" table-name="speisen" :schema-fields="dishesSchemaFields" />
            <DatabaseSkillCheckTableDesign v-else-if="selectedTable === complaintsTable"
                heading-id="skill-check-complaints-title" title="Beschwerden" :task-intro="complaintsTaskIntro"
                table-label="Beschwerdetabelle" table-name="beschwerden" :schema-fields="complaintsSchemaFields" />
        </template>
    </DatabaseLabShell>
</template>

<script setup>
import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import DatabaseLabShell from './DatabaseLabShell.vue'
import DatabaseSkillCheckCustomers from './DatabaseSkillCheckCustomers.vue'
import DatabaseSkillCheckTableDesign from './DatabaseSkillCheckTableDesign.vue'

defineProps({ title: { type: String, required: true } })

const route = useRoute()
const router = useRouter()
const tableDesignTopic = 'tabellenentwurf'
const defaultTable = 'kunden'
const articleTable = 'artikel'
const dishesTable = 'speisen'
const complaintsTable = 'beschwerden'
const topics = [
    { id: tableDesignTopic, label: 'Tabellenentwurf inkl. Datentypen' },
    { id: 'selektionsabfragen', label: 'Einfache Selektionsabfragen' },
    { id: 'relationen', label: 'Relationen' },
]
const tableOptions = [
    { id: defaultTable, label: 'Kunden' },
    { id: articleTable, label: 'Artikel' },
    { id: dishesTable, label: 'Speisen' },
    { id: complaintsTable, label: 'Beschwerden' },
]
const articleTaskIntro = [
    'Stellen Sie sich vor, Sie besitzen ein Bekleidungsgeschäft.',
    'Für Ihre Artikelverwaltung benötigen Sie eine Tabelle, in der Sie alle wichtigen Artikeldaten speichern.',
].join(' ')
const articleSchemaFields = [
    { feld: 'id', datentyp: 'INTEGER', zweck: 'AUTO_INCREMENT, Primärschlüssel' },
    { feld: 'artikelnummer', datentyp: 'VARCHAR(10)', zweck: 'Eindeutige Nummer je Variante, darf Buchstaben enthalten' },
    { feld: 'bezeichnung', datentyp: 'VARCHAR(255)', zweck: 'Name des Modells' },
    { feld: 'kategorie', datentyp: 'VARCHAR(50)', zweck: 'Warengruppe, z. B. T-Shirts' },
    { feld: 'marke', datentyp: 'VARCHAR(50)', zweck: 'Marke des Modells' },
    { feld: 'groesse', datentyp: 'VARCHAR(10)', zweck: 'Größe der Variante, z. B. M oder 38' },
    { feld: 'farbe', datentyp: 'VARCHAR(30)', zweck: 'Farbe der Variante, z. B. Blau oder Schwarz' },
    { feld: 'material', datentyp: 'VARCHAR(50)', zweck: 'Material, z. B. Baumwolle' },
    { feld: 'einkaufspreis', datentyp: 'DECIMAL(8,2)', zweck: 'Einkaufspreis in Euro' },
    { feld: 'verkaufspreis', datentyp: 'DECIMAL(8,2)', zweck: 'Verkaufspreis in Euro' },
    { feld: 'lagerbestand', datentyp: 'DECIMAL(8,2)', zweck: 'Aktuell verfügbare Menge' },
    { feld: 'mindestbestand', datentyp: 'DECIMAL(8,2)', zweck: 'Schwelle zum Nachbestellen' },
    { feld: 'im_sortiment_seit', datentyp: 'DATE', zweck: 'Datum der Aufnahme ins Sortiment' },
    { feld: 'aktiv', datentyp: 'BOOLEAN', zweck: 'Ob der Artikel weiterhin angeboten wird, unabhängig vom Lagerbestand' },
    { feld: 'beschreibung', datentyp: 'VARCHAR(255)', zweck: 'Weitere Produktdetails' },
]
const dishesTaskIntro = [
    'Stellen Sie sich vor, Sie besitzen ein Restaurant.',
    'Für die Verwaltung Ihrer Speisekarte benötigen Sie eine Tabelle, in der Sie alle wichtigen Daten zu Ihren Speisen speichern.',
].join(' ')
const dishesSchemaFields = [
    { feld: 'id', datentyp: 'INTEGER', zweck: 'AUTO_INCREMENT, Primärschlüssel' },
    { feld: 'speisennummer', datentyp: 'VARCHAR(10)', zweck: 'Eindeutiges Kürzel für Bestellungen, z. B. H12' },
    { feld: 'bezeichnung', datentyp: 'VARCHAR(255)', zweck: 'Name der Speise auf der Karte' },
    { feld: 'kategorie', datentyp: 'VARCHAR(50)', zweck: 'Gruppe auf der Karte, z. B. Vorspeise oder Dessert' },
    { feld: 'beschreibung', datentyp: 'VARCHAR(255)', zweck: 'Kurze Beschreibung der Speise für Gäste' },
    { feld: 'verkaufspreis', datentyp: 'DECIMAL(8,2)', zweck: 'Preis pro Portion in Euro' },
    { feld: 'zutatenkosten', datentyp: 'DECIMAL(8,2)', zweck: 'Kosten der Zutaten pro Portion in Euro' },
    { feld: 'portionsgewicht_gramm', datentyp: 'SMALLINT UNSIGNED', zweck: 'Gewicht einer Portion in Gramm' },
    { feld: 'zubereitungszeit_minuten', datentyp: 'SMALLINT UNSIGNED', zweck: 'Übliche Zubereitungszeit in Minuten' },
    { feld: 'allergenhinweis', datentyp: 'VARCHAR(255)', zweck: 'Hinweis für Gäste, z. B. „Enthält Milch“' },
    { feld: 'schaerfegrad', datentyp: 'TINYINT UNSIGNED', zweck: 'Schärfe auf einer Skala von 0 (nicht scharf) bis 3 (sehr scharf)' },
    { feld: 'auf_der_karte_seit', datentyp: 'DATE', zweck: 'Datum, an dem die Speise auf die Karte kam' },
    { feld: 'vegetarisch', datentyp: 'BOOLEAN', zweck: 'Ob die Speise vegetarisch ist' },
    { feld: 'auf_der_karte', datentyp: 'BOOLEAN', zweck: 'Ob die Speise aktuell auf der Karte steht' },
    { feld: 'saisonhinweis', datentyp: 'VARCHAR(100)', zweck: 'Optionaler Hinweis zur Saison, z. B. „Nur im Herbst“' },
]
const complaintsTaskIntro = [
    'Stellen Sie sich vor, Sie arbeiten an einer Kundenhotline und nehmen Beschwerden telefonisch entgegen.',
    'Entwerfen Sie eine Tabelle, in der Sie jede Beschwerde erfassen und den Stand der Bearbeitung festhalten können.',
].join(' ')
const complaintsSchemaFields = [
    { feld: 'id', datentyp: 'INTEGER', zweck: 'AUTO_INCREMENT, Primärschlüssel' },
    { feld: 'beschwerdenummer', datentyp: 'VARCHAR(12)', zweck: 'Eindeutige Nummer für Rückfragen, z. B. B-0042' },
    { feld: 'eingegangen_am', datentyp: 'DATETIME', zweck: 'Datum und Uhrzeit der Aufnahme der Beschwerde' },
    { feld: 'kategorie', datentyp: 'VARCHAR(50)', zweck: 'Art der Beschwerde, z. B. Lieferung oder Rechnung' },
    { feld: 'betreff', datentyp: 'VARCHAR(120)', zweck: 'Kurzer Titel für die Übersicht' },
    { feld: 'schilderung', datentyp: 'VARCHAR(1000)', zweck: 'Beschreibung des Problems aus Sicht der anrufenden Person' },
    { feld: 'kundennummer', datentyp: 'VARCHAR(10)', zweck: 'Zuordnung zum Kundenkonto, falls bekannt' },
    { feld: 'bestellnummer', datentyp: 'VARCHAR(20)', zweck: 'Betroffene Bestellung, falls zutreffend' },
    { feld: 'rueckrufnummer', datentyp: 'VARCHAR(30)', zweck: 'Telefonnummer für einen Rückruf, falls angegeben' },
    { feld: 'prioritaet', datentyp: 'TINYINT UNSIGNED', zweck: 'Dringlichkeit von 1 (niedrig) bis 3 (hoch)' },
    { feld: 'status', datentyp: 'VARCHAR(20)', zweck: 'Bearbeitungsstand, z. B. offen oder erledigt' },
    { feld: 'rueckruf_erbeten', datentyp: 'BOOLEAN', zweck: 'Ob die anrufende Person einen Rückruf wünscht' },
    { feld: 'rueckmeldung_bis', datentyp: 'DATE', zweck: 'Vereinbartes Datum für eine Rückmeldung, falls festgelegt' },
    { feld: 'gewuenschte_erstattung', datentyp: 'DECIMAL(8,2)', zweck: 'Gewünschter Erstattungsbetrag in Euro, falls angegeben' },
    { feld: 'loesung', datentyp: 'VARCHAR(500)', zweck: 'Vereinbarte oder umgesetzte Lösung, sobald bekannt' },
]
const selectedTopic = computed(() => topics.find(topic => topic.id === route.query.topic)?.id)
const savedTable = computed(() => {
    const tableId = route.query.table === 'nachrichten' ? complaintsTable : route.query.table
    return tableOptions.find(table => table.id === tableId)?.id
})
const selectedTable = computed(() => savedTable.value ?? defaultTable)

function toggleTopic(topic) {
    const nextTopic = selectedTopic.value === topic ? undefined : topic
    return navigateToSelection(nextTopic, nextTopic === tableDesignTopic ? selectedTable.value : savedTable.value)
}

function selectTable(table) {
    return navigateToSelection(tableDesignTopic, table)
}

function navigateToSelection(topic, table) {
    return router.push({
        path: route.path,
        query: { ...route.query, topic, table },
        hash: route.hash,
    })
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
