<template>
    <section class="skill-check-customers" aria-labelledby="skill-check-customers-title">
        <h2 id="skill-check-customers-title">Kunden</h2>
        <h3>Prüfungsfrage</h3>
        <p>Stellen Sie sich vor, Sie würden ein Bekleidungsgeschäft besitzen. Sie wollen für Ihre Kundenverwaltung eine Tabelle erstellen, in der Sie alle wichtigen Daten zu Ihren Kunden speichern.</p>
        <p>Die Kundentabelle soll mindestens 15 sinnvolle Datenfelder beinhalten und jedenfalls über folgende Datentypen verfügen:</p>
        <ul>
            <li v-for="requirement in typeRequirements" :key="requirement">{{ requirement }}</li>
        </ul>
        <p>Erläutern Sie für jedes Datenfeld in der Spalte „Zweck“, was Sie mit dem Feld beabsichtigen.</p>

        <details class="skill-check-solution">
            <summary>Mögliche Lösung - Schema</summary>
            <DatabaseLabTable :caption="`Tabelle kunden · ${schemaRows.length} Datenfelder`"
                :columns="schemaColumns" :rows="schemaRows" />
        </details>
    </section>
</template>

<script setup>
import DatabaseLabTable from './DatabaseLabTable.vue'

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
const schemaFields = [
    { feld: 'id', datentyp: 'INTEGER', zweck: 'AUTO_INCREMENT, Primärschlüssel' },
    { feld: 'kundennummer', datentyp: 'VARCHAR(10)', zweck: 'In Kundennummern können auch Buchstaben verwendet werden.' },
    { feld: 'vorname', datentyp: 'VARCHAR(30)', zweck: 'Vorname für Ansprache und Anrede' },
    { feld: 'nachname', datentyp: 'VARCHAR(30)', zweck: 'Nachname für Sortierung und Ansprache' },
    { feld: 'email', datentyp: 'VARCHAR(50)', zweck: 'E-Mail-Adresse für Kontakt und Bestätigungen' },
    { feld: 'telefon', datentyp: 'VARCHAR(30)', zweck: 'Telefonnummer als Text, inklusive Vorwahl mit +' },
    { feld: 'strasse', datentyp: 'VARCHAR(30)', zweck: 'Straßenname der Adresse' },
    { feld: 'plz', datentyp: 'VARCHAR(7)', zweck: 'Postleitzahl, führende Nullen bleiben erhalten' },
    { feld: 'ort', datentyp: 'VARCHAR(30)', zweck: 'Ortsname der Adresse' },
    { feld: 'land', datentyp: 'VARCHAR(30)', zweck: 'Land der Adresse' },
    { feld: 'geburtsdatum', datentyp: 'DATE', zweck: 'Geburtsdatum (optional)' },
    { feld: 'registriert_am', datentyp: 'DATE', zweck: 'Datum der Registrierung' },
    { feld: 'treuepunkte', datentyp: 'INT UNSIGNED', zweck: 'Punktestand im Bonusprogramm, nicht negativ' },
    { feld: 'rabatt_prozent', datentyp: 'DECIMAL(5,2)', zweck: 'Rabatt in Prozent, z. B. 5,50 %' },
    { feld: 'newsletter', datentyp: 'BOOLEAN', zweck: 'Einwilligung zum Newsletterversand' },
    { feld: 'aktiv', datentyp: 'BOOLEAN', zweck: 'Aktiver Kundeneintrag' },
    { feld: 'bemerkungen', datentyp: 'VARCHAR(255)', zweck: 'Optionale Notizen zum Kundeneintrag' },
]
const schemaRows = schemaFields.map(field => ({ ...field, id: field.feld }))
</script>

<style scoped>
.skill-check-customers {
    margin-top: 16px;
    padding: clamp(16px, 2.4vw, 24px);
    border: 1px solid var(--line);
    border-radius: 12px;
    background: white;
    color: var(--ink);
}
.skill-check-customers h2 {
    margin: 0 0 12px;
    font-size: 1.3rem;
    line-height: 1.25;
}
.skill-check-customers h3 {
    margin: 0 0 6px;
    font-size: 1rem;
    line-height: 1.3;
}
.skill-check-customers p {
    max-width: 72ch;
    margin: 0;
    line-height: 1.6;
}
.skill-check-customers :is(p, ul) + p { margin-top: 12px; }
.skill-check-customers ul {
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
