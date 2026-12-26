<template>
    <DatabaseSkillCheckTableDesign heading-id="skill-check-customers-title" section-class="skill-check-customers"
        title="Kunden"
        task-intro="Stellen Sie sich vor, Sie würden ein Bekleidungsgeschäft besitzen. Sie wollen für Ihre Kundenverwaltung eine Tabelle erstellen, in der Sie alle wichtigen Daten zu Ihren Kunden speichern."
        table-label="Kundentabelle" table-name="kunden" :schema-fields="schemaFields" />
</template>

<script setup>
import DatabaseSkillCheckTableDesign from './DatabaseSkillCheckTableDesign.vue'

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
</script>
