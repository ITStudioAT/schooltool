<template>
    <article class="table-design-lesson" aria-labelledby="table-design-title">
        <header>
            <h1 id="table-design-title">Tabellenentwurf</h1>
            <p class="lesson-progress">Schritt {{ page + 1 }} von {{ stepCount }}</p>
        </header>

        <section v-if="page === 0" class="lesson-panel lesson-copy" aria-labelledby="table-design-question">
            <h2 id="table-design-question" ref="stepHeading" tabindex="-1">Welche Informationen sind wichtig?</h2>
            <p>Überlege dir, welche Informationen zu Büchern wichtig sind. Was sollte eine Schulbibliothek zu jedem Buch speichern?</p>
        </section>

        <section v-else-if="page === 1" class="lesson-panel book-cover" aria-labelledby="table-design-cover">
            <img :src="coverUrl" alt="Buchcover der Ullstein-Taschenbuchausgabe von Factfulness"
                width="200" height="304" referrerpolicy="no-referrer" />
            <div class="lesson-copy">
                <h2 id="table-design-cover" ref="stepHeading" tabindex="-1">{{ book.title }}</h2>
                <p>{{ book.subtitle }}</p>
                <p>{{ book.authors }}</p>
                <p>Die Schulbibliothek möchte dieses Buch erfassen. Jede Zeile in ihrer Tabelle soll später für ein Exemplar stehen.</p>
                <p class="lesson-source"><a :href="publisherUrl" target="_blank" rel="noopener noreferrer">Buch und Cover beim Verlag</a></p>
            </div>
        </section>

        <section v-else-if="page === 2" class="lesson-panel lesson-copy" aria-labelledby="table-design-inside">
            <h2 id="table-design-inside" ref="stepHeading" tabindex="-1">Ein Blick ins Buch</h2>
            <div class="book-spread">
                <div class="book-page lesson-copy">
                    <p class="book-page__title">{{ book.title }}</p>
                    <p>{{ book.subtitle }}</p>
                    <p>{{ book.authors }}</p>
                </div>
                <div class="book-page lesson-copy">
                    <h3>Buchangaben der Taschenbuchausgabe</h3>
                    <dl>
                        <dt>Verlag</dt><dd>{{ book.publisher }}, Berlin</dd>
                        <dt>Erscheinungsjahr</dt><dd>{{ book.year }}</dd>
                        <dt>Auflage</dt><dd>{{ book.edition }}. Auflage</dd>
                        <dt>ISBN</dt><dd>978-3-548-06041-5</dd>
                        <dt>Sprache</dt><dd>{{ book.language }}</dd>
                    </dl>
                </div>
            </div>
            <p class="lesson-source">
                <a :href="sampleUrl" target="_blank" rel="noopener noreferrer">Verlagsleseprobe öffnen</a>
                · <a href="https://d-nb.info/1195635540/34#page=18" target="_blank" rel="noopener noreferrer">Deutsche Nationalbibliothek</a>
            </p>
        </section>

        <section v-else-if="page === 3" class="lesson-panel lesson-copy" aria-labelledby="table-design-basics">
            <h2 id="table-design-basics" ref="stepHeading" tabindex="-1">Was ist eine Tabelle?</h2>
            <p>Eine Tabelle ordnet Informationen in Spalten und Zeilen.</p>
            <table aria-label="Beispieltabelle mit einem Buchexemplar">
                <thead>
                    <tr><th scope="col">Titel</th><th scope="col">Verlag</th></tr>
                </thead>
                <tbody>
                    <tr><td>{{ book.title }}</td><td>{{ book.publisher }}</td></tr>
                </tbody>
            </table>
            <dl class="lesson-definitions">
                <div>
                    <dt>Spalte (Feld)</dt>
                    <dd>Eine Spalte steht für dieselbe Art von Information bei allen Büchern. „Titel“ ist eine Spalte.</dd>
                </div>
                <div>
                    <dt>Zeile (Datensatz)</dt>
                    <dd>Eine Zeile sammelt die Angaben zu einem Exemplar. Für ein weiteres Exemplar kommt eine Zeile dazu.</dd>
                </div>
                <div>
                    <dt>Zelle</dt>
                    <dd>Wo eine Zeile und eine Spalte zusammentreffen, steht ein einzelner Wert. In der Spalte „Titel“ steht hier „Factfulness“.</dd>
                </div>
            </dl>
        </section>

        <section v-else-if="page === 4" class="lesson-panel lesson-copy" aria-labelledby="table-design-name">
            <h2 id="table-design-name" ref="stepHeading" tabindex="-1">Wie soll die Tabelle heißen?</h2>
            <p>Verwende für Tabellennamen durchgehend Singular (Einzahl) oder durchgehend Plural (Mehrzahl). Bleib auch bei der Sprache einheitlich, also Deutsch oder Englisch.</p>
            <p>Für dieses Beispiel wählen wir Deutsch und Singular. Unsere Tabelle heißt <code>{{ tableName }}</code>.</p>
        </section>

        <section v-else-if="page === primaryKeyIntroPage" class="lesson-panel lesson-copy" aria-labelledby="table-design-key">
            <h2 id="table-design-key" ref="stepHeading" tabindex="-1">Was ist ein Primärschlüssel?</h2>
            <p>Mit einem Primärschlüssel finden wir genau eine Zeile in der Tabelle. Jeder Schlüsselwert kommt nur einmal vor, und in allen beteiligten Feldern muss ein Wert stehen.</p>
            <dl class="lesson-definitions">
                <div>
                    <dt>Ein Feld</dt>
                    <dd>Eine eindeutige Inventarnummer kann allein als Schlüssel dienen. Beim Suchen nach dieser Nummer finden wir genau den zugehörigen Gegenstand.</dd>
                </div>
                <div>
                    <dt>Kombination mehrerer Felder</dt>
                    <dd>Bestellung 120 hat die Positionen 1 und 2. Bestellung 121 hat ebenfalls eine Position 1. Suchen wir allein nach der Bestellnummer 120 oder nach der Positionsnummer 1, finden wir jeweils zwei Zeilen. Das Paar <code>(120, 1)</code> bezeichnet eindeutig die erste Position der Bestellung 120.</dd>
                </div>
            </dl>
        </section>

        <section v-else-if="page === primaryKeyIntroPage + 1" class="lesson-panel lesson-copy" aria-labelledby="table-design-key-candidates">
            <h2 id="table-design-key-candidates" ref="stepHeading" tabindex="-1">Welches unserer Felder eignet sich?</h2>
            <p>In der Tabelle <code>{{ tableName }}</code> steht jede Zeile für ein einzelnes Exemplar. Prüfen wir, welche Angaben sich wiederholen können.</p>
            <dl class="lesson-definitions">
                <div>
                    <dt><code>titel</code></dt>
                    <dd>Verschiedene Bücher können denselben Titel tragen.</dd>
                </div>
                <div>
                    <dt><code>isbn</code></dt>
                    <dd>Die ISBN <code>{{ book.isbn }}</code> identifiziert diese Taschenbuchausgabe von <em>Factfulness</em> eindeutig. Wenn jede Zeile eine andere Ausgabe mit ISBN enthält, eignet sich die ISBN als Primärschlüssel.</dd>
                </div>
                <div>
                    <dt><code>regalstandort</code></dt>
                    <dd>Mehrere Exemplare können im selben Regal stehen.</dd>
                </div>
            </dl>
            <p>Mehrere Exemplare derselben Ausgabe können dieselbe ISBN und dieselben übrigen Angaben haben. Deshalb brauchen wir eine eigene Kennung pro Exemplar.</p>
        </section>

        <section v-else-if="isLastPage" class="lesson-panel lesson-copy" aria-labelledby="table-design-type-overview">
            <h2 id="table-design-type-overview" ref="stepHeading" tabindex="-1">Die wichtigsten MySQL-Datentypen</h2>
            <table class="lesson-fields--typed lesson-type-overview" role="table" aria-label="Überblick über MySQL-Datentypen">
                <thead role="rowgroup">
                    <tr role="row">
                        <th scope="col" role="columnheader">MySQL-Datentyp</th>
                        <th scope="col" role="columnheader">Was wird gespeichert?</th>
                        <th scope="col" role="columnheader">Maximum</th>
                        <th scope="col" role="columnheader">Beispiel</th>
                    </tr>
                </thead>
                <tbody role="rowgroup">
                    <tr v-for="item in dataTypeOverview" :key="item.type" role="row">
                        <th scope="row" role="rowheader"><code>{{ item.type }}</code></th>
                        <td class="lesson-field-comment" role="cell">{{ item.description }}</td>
                        <td class="lesson-type-maximum" role="cell">
                            <span class="lesson-field-label" aria-hidden="true">Maximum</span>{{ item.maximum }}
                        </td>
                        <td class="lesson-field-example" role="cell">
                            <span class="lesson-field-label" aria-hidden="true">Beispiel</span>{{ item.example }}
                        </td>
                    </tr>
                </tbody>
            </table>
            <p class="lesson-source"><a href="https://dev.mysql.com/doc/refman/8.4/en/data-types.html" target="_blank" rel="noopener noreferrer">Datentypen im MySQL-Handbuch</a></p>
        </section>

        <section v-else class="lesson-panel lesson-copy" aria-labelledby="table-design-field">
            <h2 id="table-design-field" ref="stepHeading" tabindex="-1">
                <template v-if="isDataTypeIntro">Was ist ein MySQL-Datentyp?</template>
                <template v-else-if="isStorageExplanation">Warum zeigt MySQL <code>TINYINT(1)</code> an?</template>
                <template v-else-if="currentDataTypeStep?.showsStorage">Aktualisierter Datentyp für <code>{{ currentField.name }}</code></template>
                <template v-else-if="isDataTypeStep">MySQL-Datentyp für <code>{{ currentField.name }}</code></template>
                <template v-else>Feld {{ fieldNumber }} · <code>{{ currentField.name }}</code></template>
            </h2>
            <template v-if="isDataTypeIntro">
                <p>Der Datentyp einer Spalte legt fest, welche Werte MySQL darin speichern kann. Ein Buchtitel braucht Text, eine Seitenzahl eine ganze Zahl und ein Anschaffungsdatum ein Datum.</p>
                <p>Wir gehen die Felder unserer Tabelle durch und ergänzen jeweils einen passenden MySQL-Datentyp.</p>
                <p class="lesson-source"><a href="https://dev.mysql.com/doc/refman/8.4/en/data-types.html" target="_blank" rel="noopener noreferrer">Datentypen im MySQL-Handbuch</a></p>
            </template>
            <template v-else-if="isStorageExplanation">
                <p><code>BOOLEAN</code> ist in MySQL ein Alias für <code>TINYINT(1)</code>. MySQL speichert den Wert als Ganzzahl in einem Byte und zeigt diesen Typ in der Tabellendefinition an.</p>
                <p><code>FALSE</code> entspricht <code>0</code> und <code>TRUE</code> entspricht <code>1</code>. Die Spalte kann auch andere Zahlen speichern. In Bedingungen gilt jede Zahl ungleich <code>0</code> als wahr.</p>
                <p>Wir übernehmen <code>TINYINT(1)</code> in die Datentyp-Spalte. Der Beispielwert für <code>harter_einband</code> bleibt <code>0</code>.</p>
            </template>
            <template v-else>
                <template v-if="isIdPage">
                    <p>Wir ergänzen das Feld <code>id</code>. Die Nummer gehört zum Exemplar und bleibt gleich, wenn das Buch in ein anderes Regal wandert.</p>
                    <dl class="lesson-definitions">
                        <div>
                            <dt><code>id</code> als Primärschlüssel</dt>
                            <dd>MySQL prüft, dass jede ID genau einmal vorkommt. Damit lassen sich auch zwei Exemplare mit identischen Buchangaben eindeutig unterscheiden.</dd>
                        </div>
                        <div>
                            <dt>Automatische Vergabe mit <code>AUTO_INCREMENT</code></dt>
                            <dd>MySQL vergibt beim Speichern automatisch die nächste ID, wenn wir keine eingeben. In unserem Beispiel bekommt ein Exemplar die ID 42 und das nächste die ID 43. In der Zählfolge können Lücken entstehen.</dd>
                        </div>
                    </dl>
                    <p>So wird das Feld in MySQL definiert <code class="sql-definition">id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY</code></p>
                </template>
                <p id="table-design-current-name"><strong>Tabelle <code>{{ tableName }}</code></strong></p>
                <table ref="fieldTable" :class="{ 'lesson-fields--typed': showDataTypes }" role="table"
                    aria-label="Gefundene Felder" aria-describedby="table-design-current-name">
                    <thead role="rowgroup">
                        <tr role="row">
                            <th scope="col" role="columnheader">Feld</th>
                            <th scope="col" role="columnheader">Beispiel</th>
                            <th v-if="showDataTypes" scope="col" role="columnheader">MySQL-Datentyp</th>
                            <th scope="col" role="columnheader">Kommentar</th>
                        </tr>
                    </thead>
                    <tbody role="rowgroup">
                        <tr v-for="field in discoveredFields" :key="field.name" role="row"
                            :aria-current="field.active ? 'true' : undefined"
                            :tabindex="isDataTypeStep && field.active ? -1 : undefined">
                            <th scope="row" role="rowheader"><code>{{ field.name }}</code></th>
                            <td class="lesson-field-example" role="cell">
                                <span v-if="showDataTypes" class="lesson-field-label" aria-hidden="true">Beispiel</span>
                                {{ field.example }}<small v-if="field.simulated">Beispieldaten der Bibliothek</small>
                            </td>
                            <td v-if="showDataTypes" class="lesson-field-type" role="cell">
                                <template v-if="field.visibleType">
                                    <code>{{ field.visibleType }}</code>
                                    <small v-if="field.typeAttribute">Attribut <code>{{ field.typeAttribute }}</code></small>
                                </template>
                                <span v-else>Offen</span>
                            </td>
                            <td class="lesson-field-comment" role="cell">
                                <span v-if="showDataTypes" class="lesson-field-label" aria-hidden="true">Kommentar</span>
                                {{ field.comment }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </template>

        </section>

        <nav class="lesson-actions" :class="{ 'lesson-actions--fields': fieldIndex >= 0 }"
            aria-label="Schritte im Tabellenentwurf">
            <div class="lesson-step-buttons">
                <button type="button" :disabled="page === 0" @click="goToPage(page - 1)">Zurück</button>
                <button v-if="isLastPage" type="button" class="lesson-actions__next" @click="goToPage(0)">Von vorne beginnen</button>
                <button v-else type="button" class="lesson-actions__next" @click="goToPage(page + 1)">{{ nextLabel }}</button>
            </div>
            <label class="lesson-page-picker">
                Zu Schritt springen
                <select :value="page" @change="goToPage(Number($event.target.value))">
                    <option v-for="(step, index) in lessonSteps" :key="step.key" :value="index">
                        {{ index + 1 }} · {{ step.label }}
                    </option>
                </select>
            </label>
        </nav>
    </article>
</template>

<script setup>
import { computed, nextTick, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { book, completedFields, fields, idField, tableName } from './bookTableSchema'

const publisherUrl = 'https://www.ullstein.de/werke/factfulness/taschenbuch/9783548060415'
const coverUrl = 'https://content.ullstein.de/product-action/download-cover/78bac1b28816fc6bc7b130cde3e84dbc0038413abad8f843c0fcadb86f020bbf718710a419672/9783548060415.jpg'
const sampleUrl = 'https://www.bic-media.com/widget/?buyButton=no&isbn=9783548060415&showExtraDownloadButton=yes&showSettings=no&spine=yes&textToSpeech=yes'
const dataTypeOverview = [
    {
        type: 'VARCHAR(n)',
        description: 'Kurze Texte.',
        maximum: 'n Zeichen. MySQL sieht für n bis zu 65.535 vor. Der Zeichensatz und das Limit von 65.535 Bytes pro Zeile begrenzen die tatsächlich mögliche Länge.',
        example: 'VARCHAR(255) erlaubt bis zu 255 Zeichen.',
    },
    {
        type: 'CHAR(n)',
        description: 'Text mit einer festen Länge von n Zeichen.',
        maximum: 'n Zeichen, höchstens 255.',
        example: book.isbn,
    },
    {
        type: 'TEXT',
        description: 'Längere Texte.',
        maximum: '65.535 Bytes. Bei einem Byte pro Zeichen sind das höchstens 65.535 Zeichen.',
        example: 'Ein ausführlicher Klappentext',
    },
    {
        type: 'SMALLINT',
        description: 'Ganze Zahlen in einem kleinen Wertebereich.',
        maximum: '32.767 mit Vorzeichen, 65.535 mit UNSIGNED.',
        example: `${book.pages} Seiten`,
    },
    {
        type: 'INT',
        description: 'Ganze Zahlen. Mit UNSIGNED sind Werte ab 0 erlaubt.',
        maximum: '2.147.483.647 mit Vorzeichen, 4.294.967.295 mit UNSIGNED.',
        example: `${book.year} als Erscheinungsjahr`,
    },
    {
        type: 'BIGINT',
        description: 'Sehr große ganze Zahlen.',
        maximum: '9.223.372.036.854.775.807 mit Vorzeichen, 18.446.744.073.709.551.615 mit UNSIGNED.',
        example: '5.000.000.000 als Zählerstand',
    },
    {
        type: 'DECIMAL(p,s)',
        description: 'Exakte Dezimalzahlen mit bis zu p Ziffern, davon s nach dem Komma.',
        maximum: 'Bis zu 65 Ziffern insgesamt, davon höchstens 30 Nachkommastellen. Bei DECIMAL(7,2) ist der größte Wert 99.999,99.',
        example: '16.50 als Anschaffungspreis',
    },
    {
        type: 'DATE',
        description: 'Ein Datum ohne Uhrzeit.',
        maximum: '9999-12-31',
        example: '2024-09-16',
    },
    {
        type: 'TIME',
        description: 'Eine Uhrzeit oder Zeitspanne.',
        maximum: '838:59:59',
        example: '01:30:00 für 1 Stunde und 30 Minuten',
    },
    {
        type: 'DATETIME',
        description: 'Ein Datum mit Uhrzeit.',
        maximum: '9999-12-31 23:59:59',
        example: '2024-09-17 09:30:00 bei einer Ausleihe',
    },
    {
        type: 'TIMESTAMP',
        description: 'Ein Zeitpunkt. MySQL speichert ihn in UTC und zeigt ihn in der Zeitzone der Verbindung an.',
        maximum: '2038-01-19 03:14:07 UTC',
        example: '2024-09-17 09:30:00 UTC beim Anlegen eines Eintrags',
    },
    {
        type: 'BOOLEAN',
        description: 'Ja oder Nein. MySQL verwendet dafür TINYINT(1).',
        maximum: '1 als Wahrheitswert (TRUE). Der zugrunde liegende TINYINT(1) speichert mit Vorzeichen bis 127.',
        example: '0 für Nein, 1 für Ja',
    },
]
const introductionSteps = [
    { label: 'Welche Informationen sind wichtig?', nextLabel: 'Buch ansehen' },
    { label: 'Buchcover', nextLabel: 'Buch aufschlagen' },
    { label: 'Ein Blick ins Buch', nextLabel: 'Weiter zur Tabelle' },
    { label: 'Was ist eine Tabelle?', nextLabel: 'Weiter zum Tabellennamen' },
    { label: 'Wie soll die Tabelle heißen?', nextLabel: 'Felder entwerfen' },
]
const dataTypeIntroPage = introductionSteps.length + fields.length
const firstDataTypePage = dataTypeIntroPage + 1
const dataTypeSteps = fields.flatMap(field => {
    const key = `datentyp-${field.name}`
    const typeStep = { key, label: `MySQL-Datentyp für ${field.name}`, field, type: field.mysqlType, comment: field.typeComment }
    if (!field.storageType) return [typeStep]

    return [
        typeStep,
        { key: `${key}-speicherung`, label: `Warum zeigt MySQL ${field.storageType} an?`, field },
        {
            key: `${key}-gespeichert`,
            label: `Aktualisierter Datentyp für ${field.name}`,
            field, type: field.storageType, comment: field.storageComment, showsStorage: true,
        },
    ]
})
const primaryKeyIntroPage = firstDataTypePage + dataTypeSteps.length
const lessonSteps = [
    ...introductionSteps.map((step, index) => ({ ...step, key: String(index + 1) })),
    ...fields.map((field, index) => ({
        key: String(introductionSteps.length + index + 1),
        label: `Feld ${index + 2} · ${field.name}`,
    })),
    { key: 'datentypen', label: 'Was ist ein MySQL-Datentyp?' },
    ...dataTypeSteps,
    { key: 'primaerschluessel-grundlagen', label: 'Was ist ein Primärschlüssel?' },
    { key: 'primaerschluessel-pruefen', label: 'Welches unserer Felder eignet sich?' },
    { key: 'primaerschluessel', label: 'Feld 1 · id und AUTO_INCREMENT' },
    { key: 'datentypen-ueberblick', label: 'Die wichtigsten MySQL-Datentypen' },
]
const stepCount = lessonSteps.length
const idPage = lessonSteps.findIndex(step => step.key === 'primaerschluessel')
const route = useRoute()
const router = useRouter()
const page = computed(() => {
    const rawStep = route.query.lernschritt
    // Older links used step 20 to open the primary key.
    if (rawStep === '20') return idPage
    const stepKey = rawStep === 'datentyp-einband' ? 'datentyp-harter_einband' : rawStep
    return Math.max(0, lessonSteps.findIndex(step => step.key === stepKey))
})
const stepHeading = ref(null)
const fieldTable = ref(null)
const fieldIndex = computed(() => page.value - introductionSteps.length)
const isLastPage = computed(() => page.value === stepCount - 1)
const isIdPage = computed(() => page.value === idPage)
const isDataTypeIntro = computed(() => page.value === dataTypeIntroPage)
const currentDataTypeStep = computed(() => dataTypeSteps[page.value - firstDataTypePage])
const isDataTypeStep = computed(() => Boolean(currentDataTypeStep.value))
const isStorageExplanation = computed(() => isDataTypeStep.value && !currentDataTypeStep.value.type)
const showDataTypes = computed(() => page.value >= dataTypeIntroPage)
const currentField = computed(() => {
    if (isIdPage.value) return idField
    return currentDataTypeStep.value?.field ?? fields[fieldIndex.value]
})
const discoveredFields = computed(() => {
    const visibleFields = isIdPage.value ? completedFields : fields.slice(0, fieldIndex.value + 1)
    const revealedTypes = new Map(dataTypeSteps.slice(0, Math.max(0, page.value - firstDataTypePage + 1))
        .filter(step => step.type)
        .map(step => [step.field, step]))
    if (isIdPage.value) revealedTypes.set(idField, { type: idField.mysqlType, comment: idField.typeComment })

    return visibleFields.map(field => {
        const revealed = revealedTypes.get(field)
        return {
            ...field,
            active: field === currentField.value,
            example: revealed ? (field.typeExample ?? field.example) : field.example,
            visibleType: revealed?.type,
            comment: revealed?.comment ?? field.comment,
        }
    })
})
const fieldNumber = computed(() => isIdPage.value ? 1 : fieldIndex.value + 2)
const nextLabel = computed(() => {
    if (page.value === dataTypeIntroPage - 1) return 'Weiter zu den Datentypen'
    if (isDataTypeIntro.value) return 'Datentypen zuordnen'
    if (isStorageExplanation.value) return 'Änderung anzeigen'
    if (page.value === primaryKeyIntroPage - 1) return 'Zum Primärschlüssel'
    if (page.value === primaryKeyIntroPage) return 'Felder prüfen'
    if (page.value === primaryKeyIntroPage + 1) return 'ID einführen'
    if (isIdPage.value) return 'Datentypen im Überblick'
    return lessonSteps[page.value].nextLabel ?? 'Weiter'
})

async function goToPage(nextPage) {
    const step = lessonSteps[nextPage]
    if (!step) return

    const query = { ...route.query, lernschritt: nextPage === 0 ? undefined : step.key }
    if (await router.replace({ query, hash: route.hash })) return
    await nextTick()
    const activeRow = isDataTypeStep.value ? fieldTable.value?.querySelector('[aria-current="true"]') : null
    const focusTarget = activeRow ?? stepHeading.value
    focusTarget?.focus()
}
</script>

<style scoped>
.table-design-lesson {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 16px;
    max-inline-size: 880px;
    margin-inline: auto;
    color: #173458;
    line-height: 1.55;
    overflow-wrap: anywhere;
}

.lesson-panel {
    padding: clamp(14px, 3vw, 28px);
    border: 1px solid #c8d5e5;
    border-radius: 14px;
    background: white;
}

.lesson-copy {
    display: grid;
    gap: 12px;
    align-content: start;
}

.book-cover {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: clamp(18px, 4vw, 36px);
}

.book-cover img {
    display: block;
    inline-size: 200px;
    max-inline-size: 100%;
    block-size: auto;
    box-shadow: 0 8px 18px #17345826;
}

.book-cover .lesson-copy {
    flex: 1 1 260px;
}

.book-spread {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 235px), 1fr));
    gap: 1px;
    overflow: hidden;
    border: 1px solid #ddd6c9;
    border-radius: 10px;
    background: #ddd6c9;
}

.book-page {
    padding: clamp(14px, 3vw, 24px);
    background: #fbf8f0;
}

.book-page__title {
    font-size: 1.3rem;
    font-weight: 700;
}

.book-page dl {
    display: grid;
    grid-template-columns: auto 1fr;
    gap: 4px 12px;
}

.book-page dt,
.lesson-definitions dt {
    font-weight: 700;
}

.lesson-progress,
.lesson-source,
.table-design-lesson small {
    color: #50647c;
    font-size: .85rem;
}

.lesson-source a {
    color: #1b62c5;
}

.table-design-lesson table {
    inline-size: 100%;
    border-collapse: collapse;
    text-align: start;
}

.table-design-lesson th,
.table-design-lesson td {
    vertical-align: top;
    padding: 8px clamp(4px, 1.5vw, 14px);
    border: 1px solid #c8d5e5;
}

.table-design-lesson th[scope="row"] {
    inline-size: 1%;
    white-space: nowrap;
    overflow-wrap: normal;
    text-align: start;
}

.lesson-field-type code {
    white-space: nowrap;
    overflow-wrap: normal;
}

.lesson-field-label {
    display: none;
}

.table-design-lesson thead th {
    background: #eaf1fb;
}

.table-design-lesson tr[aria-current="true"] {
    background: #edf3fa;
}

@media (max-width: 600px) {
    .lesson-fields--typed,
    .lesson-fields--typed tbody {
        display: block;
    }

    .lesson-fields--typed thead {
        position: absolute;
        inline-size: 1px;
        block-size: 1px;
        overflow: hidden;
        clip-path: inset(50%);
    }

    .lesson-fields--typed tbody tr {
        display: grid;
        grid-template-areas: "field type" "example example" "comment comment";
        grid-template-columns: max-content minmax(0, 1fr);
        margin-block-end: 8px;
        border: 1px solid #c8d5e5;
    }

    .lesson-type-overview tbody tr {
        grid-template-areas: "field" "comment" "maximum" "example";
        grid-template-columns: minmax(0, 1fr);
    }

    .lesson-type-maximum {
        grid-area: maximum;
    }

    .lesson-fields--typed tbody th,
    .lesson-fields--typed tbody td {
        border: 0;
    }

    .lesson-fields--typed th[scope="row"] {
        grid-area: field;
        inline-size: auto;
    }

    .lesson-field-type {
        grid-area: type;
    }

    .lesson-field-type code {
        white-space: normal;
    }

    .lesson-field-example {
        grid-area: example;
    }

    .lesson-field-comment {
        grid-area: comment;
    }

    .lesson-fields--typed .lesson-field-label {
        display: inline;
        padding-inline-end: 6px;
        font-weight: 650;
    }
}

.table-design-lesson small {
    display: block;
}

.lesson-definitions {
    display: grid;
    gap: 14px;
}

.sql-definition {
    display: block;
    margin-block-start: 4px;
}

.lesson-actions {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
}

.lesson-step-buttons {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    gap: 8px;
}

.lesson-page-picker {
    display: flex;
    flex: 0 1 380px;
    align-items: center;
    gap: 8px;
    min-inline-size: 0;
    font-size: .9rem;
}

.lesson-page-picker select {
    flex: 1;
    inline-size: 0;
    min-inline-size: 0;
    min-block-size: 44px;
    padding: 6px 8px;
    border: 1px solid #aebed1;
    border-radius: 8px;
    background: white;
    color: #173458;
    appearance: auto;
}

@media (max-width: 600px) {
    .lesson-step-buttons,
    .lesson-page-picker {
        flex: 1 1 100%;
    }
}

.lesson-actions--fields {
    position: sticky;
    inset-block-end: 0;
    z-index: 1;
    padding-block: 8px;
    background: #f7f8fa;
}

.lesson-actions button {
    min-block-size: 44px;
    padding: 8px 16px;
    border: 1px solid #aebed1;
    border-radius: 8px;
    background: white;
    color: #173458;
    font-weight: 650;
}

.lesson-actions .lesson-actions__next {
    border-color: #1b62c5;
    background: #1b62c5;
    color: white;
}

.lesson-actions button:disabled {
    opacity: .5;
}

.lesson-actions button:focus-visible,
.lesson-page-picker select:focus-visible {
    outline: 3px solid #1b62c5;
    outline-offset: 3px;
}
</style>
