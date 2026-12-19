<template>
    <article class="database-lab" :class="{ 'has-motion': motionEnabled }" aria-labelledby="database-lab-title">
        <header class="lab-header">
            <div>
                <h1 id="database-lab-title">Datenbank-Labor</h1>
                <p>Baue den Katalog einer Bibliothek und finde mit SQL die passenden Bücher.</p>
            </div>
            <label class="motion-control">
                <input type="checkbox" :checked="motionEnabled" @change="setMotion($event.target.checked)" />
                Animationen
            </label>
        </header>

        <nav class="lab-chapters" aria-label="Lernteile">
            <button v-for="(chapter, index) in chapters" :key="chapter.title" type="button"
                :aria-current="chapterIndex === index ? 'step' : undefined" @click="goToStep(index, 0)">
                <span class="chapter-number" aria-hidden="true">{{ index + 1 }}</span>
                <span><strong>{{ chapter.title }}</strong><small>{{ chapter.summary }}</small></span>
            </button>
        </nav>

        <section class="lab-workspace" aria-labelledby="database-lab-step">
            <div class="lab-instructions">
                <p class="step-counter">Schritt {{ stepIndex + 1 }} von {{ steps.length }}</p>
                <ol class="step-progress" aria-label="Schritte in diesem Lernteil">
                    <li v-for="(item, index) in steps" :key="item.title">
                        <button type="button" :aria-label="`Schritt ${index + 1}: ${item.title}`"
                            :aria-current="index === stepIndex ? 'step' : undefined"
                            :class="{ 'past-step': index < stepIndex }" @click="goToStep(chapterIndex, index)">
                            {{ index + 1 }}
                        </button>
                    </li>
                </ol>

                <h2 id="database-lab-step" ref="stepHeading" tabindex="-1">{{ step.title }}</h2>
                <p class="step-explanation">{{ step.description }}</p>

                <aside v-if="step.scene === 'challenge'" class="query-challenge">
                    <p><strong>Dein Auftrag</strong></p>
                    <p>Finde alle Comics ab 150 Seiten und zeige nur ihre Titel.</p>
                    <p role="status" :class="{ 'challenge-success': querySolved }">
                        {{ querySolved ? '✓ Gelöst! Der Titel des passenden Comics steht im Ergebnis.' : 'Ändere die Bedingungen und die Ausgabespalten auf der Tafel.' }}
                    </p>
                </aside>

                <div class="step-actions">
                    <button type="button" :disabled="chapterIndex === 0 && stepIndex === 0" @click="move(-1)">
                        <v-icon icon="mdi-arrow-left" aria-hidden="true" size="18" /> Zurück
                    </button>
                    <button v-if="!step.question" type="button" class="primary-action" @click="move(1)">
                        {{ nextLabel }} <v-icon icon="mdi-arrow-right" aria-hidden="true" size="18" />
                    </button>
                </div>
            </div>

            <div class="lab-board">
                <div class="board-toolbar">
                    <p><v-icon icon="mdi-table" aria-hidden="true" size="19" /> Lerntafel</p>
                    <button type="button" @click="replay">
                        <v-icon icon="mdi-replay" aria-hidden="true" size="18" /> Wiederholen
                    </button>
                </div>

                <form v-if="isFiltering" class="query-controls" aria-label="Abfrage ausprobieren" @submit.prevent>
                    <div class="query-control">
                        <label for="database-lab-genre">Kategorie</label>
                        <select id="database-lab-genre" v-model="genre" @change="replay">
                            <option value="">Alle Kategorien</option>
                            <option v-for="option in genres" :key="option">{{ option }}</option>
                        </select>
                    </div>
                    <div class="query-control">
                        <label for="database-lab-pages">Mindestens</label>
                        <select id="database-lab-pages" v-model.number="minimumPages" @change="replay">
                            <option :value="0">Keine Vorgabe</option>
                            <option v-for="count in [150, 200, 400]" :key="count" :value="count">{{ count }} Seiten</option>
                        </select>
                    </div>
                    <div v-if="canProject" class="query-control">
                        <label for="database-lab-projection">Ausgabe</label>
                        <select id="database-lab-projection" v-model="projection" @change="replay">
                            <option value="all">Alle Spalten</option>
                            <option value="details">Titel und Seiten</option>
                            <option value="titles">Nur Titel</option>
                        </select>
                    </div>
                </form>

                <div class="board-content">
                    <pre v-if="isQuery" class="sql-code" aria-label="SQL-Abfrage"><code><b>SELECT</b> {{ selectList }}
<b>FROM</b> buch<template v-if="whereClause">
<b>WHERE</b> {{ whereClause }}</template>;</code></pre>

                    <div :key="animationRun" class="board-scene">
                        <div v-if="step.scene === 'notes'" class="raw-stage">
                            <div class="raw-paper motion-item">
                                <v-icon icon="mdi-book-open-page-variant-outline" aria-hidden="true" size="33" />
                                <strong>{{ books[0].titel }}</strong>
                                <span>{{ books[0].kategorie }} · {{ books[0].seiten }} Seiten</span>
                            </div>
                            <v-icon class="stage-arrow" icon="mdi-arrow-right" aria-hidden="true" size="27" />
                            <div class="raw-target"><span>buch</span><strong>Welche Spalten brauchen wir?</strong></div>
                        </div>

                        <div v-else-if="lessonColumns.length" class="schema-stage">
                            <p class="board-label"><code>buch</code> · {{ schemaLabel }}</p>
                            <dl v-if="step.typeDetails" class="type-details motion-item" aria-label="Bedeutung des Datentyps">
                                <div v-for="[part, meaning] in step.typeDetails" :key="part">
                                    <dt><code>{{ part }}</code></dt>
                                    <dd>{{ meaning }}</dd>
                                </div>
                            </dl>
                            <div class="schema-fields" :class="{ 'complete-schema': step.scene === 'schema' }">
                                <div v-for="(column, index) in lessonColumns" :key="column.key" class="schema-field motion-item"
                                    :style="{ '--delay': `${index * 125}ms` }">
                                    <span>{{ column.label }}</span>
                                    <strong>{{ column.key }}</strong>
                                    <code v-if="step.scene !== 'fields'" class="type-mark">{{ column.type }}</code>
                                    <span v-if="column.key === 'id'"><code>PRIMARY KEY</code></span>
                                    <code v-if="step.scene === 'fields'">{{ books[0][column.key] }}</code>
                                    <dl v-if="step.scene === 'type'" class="column-examples">
                                        <div>
                                            <dt>Beispiele aus dem Katalog in SQL-Schreibweise</dt>
                                            <dd v-for="{ value, note } in column.examples" :key="value">
                                                <template v-if="note">{{ note }} <span aria-hidden="true">→</span> </template>
                                                <code>{{ value }}</code>
                                            </dd>
                                        </div>
                                        <div v-if="column.maxExample">
                                            <dt>Größter positiver Wert dieses Typs</dt>
                                            <dd>{{ column.maxExample.note }} <span aria-hidden="true">→</span> <code>{{ column.maxExample.value }}</code></dd>
                                        </div>
                                    </dl>
                                </div>
                            </div>
                        </div>

                        <div v-else class="table-stage" :class="{
                            'with-result': isFiltering,
                            'with-wide-result': isFiltering && resultColumns.length === bookColumns.length,
                        }">
                            <p v-if="step.scene !== 'key'" class="table-scroll-hint">Seitlich scrollen, um weitere Spalten zu sehen.</p>
                            <div class="data-pane" :class="{ 'wide-pane': step.scene !== 'key' }"
                                :tabindex="step.scene !== 'key' ? 0 : undefined"
                                :role="step.scene !== 'key' ? 'region' : undefined"
                                :aria-label="step.scene !== 'key' ? `Buchtabelle · ${sourceLabel}` : undefined">
                                <table class="data-table">
                                    <caption><code>buch</code> · {{ sourceLabel }}</caption>
                                    <thead>
                                        <tr>
                                            <th v-for="column in sourceColumns" :key="column.key" scope="col"
                                                :class="{ 'key-cell': step.scene === 'key' && column.key === 'id' }">
                                                <span v-if="step.scene === 'key' && column.key === 'id'" aria-label="Primärschlüssel">◆ </span>
                                                {{ column.key }}
                                            </th>
                                            <th v-if="isFiltering" scope="col">Treffer</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr v-for="(book, index) in sourceBooks" :key="book.id"
                                            :class="isFiltering ? (matches(book) ? 'passed-row' : 'rejected-row') : 'motion-item'"
                                            :style="{ '--delay': `${index * 105}ms` }">
                                            <td v-for="column in sourceColumns" :key="column.key"
                                                :class="{ 'key-cell': step.scene === 'key' && column.key === 'id' }">
                                                {{ book[column.key] }}
                                            </td>
                                            <td v-if="isFiltering" class="match-cell">
                                                <span v-if="matches(book)" role="img" aria-label="Ja">✓</span>
                                                <span v-else role="img" aria-label="Nein">×</span>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>

                            <dl v-if="step.scene === 'key'" class="type-details key-details motion-item" aria-label="Primärschlüssel und Datentyp der ID">
                                <div v-for="[part, meaning] in step.typeDetails" :key="part">
                                    <dt><code>{{ part }}</code></dt>
                                    <dd>{{ meaning }}</dd>
                                </div>
                            </dl>

                            <v-icon v-if="isFiltering" class="stage-arrow" icon="mdi-arrow-right" aria-hidden="true" size="24" />

                            <div v-if="isFiltering" class="data-pane result-pane"
                                :class="{ 'wide-pane': resultColumns.length === bookColumns.length }"
                                :tabindex="resultColumns.length === bookColumns.length ? 0 : undefined"
                                :role="resultColumns.length === bookColumns.length ? 'region' : undefined"
                                :aria-label="resultColumns.length === bookColumns.length ? 'Abfrageergebnis' : undefined">
                                <table class="data-table">
                                    <caption>Ergebnis · {{ resultSummary }}</caption>
                                    <thead>
                                        <tr><th v-for="column in resultColumns" :key="column.key" scope="col">{{ column.key }}</th></tr>
                                    </thead>
                                    <tbody>
                                        <tr v-for="(book, index) in results" :key="book.id" class="result-row"
                                            :style="{ '--delay': `${380 + index * 100}ms` }">
                                            <td v-for="column in resultColumns" :key="column.key">{{ book[column.key] }}</td>
                                        </tr>
                                        <tr v-if="results.length === 0">
                                            <td :colspan="resultColumns.length" class="empty-result">Kein Buch erfüllt die Bedingung.</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>

                    <p v-if="isQuery" class="board-note">
                        <template v-if="isFiltering"><code>WHERE</code> wählt Zeilen. <code>SELECT</code> bestimmt die sichtbaren Spalten.</template>
                        <template v-else><code>*</code> steht für alle Spalten.</template>
                    </p>
                    <p v-else-if="step.scene === 'key'" class="board-note">In SQL steht dafür <code>id {{ columnTypes.id }} PRIMARY KEY</code>.</p>
                    <p v-else-if="step.scene === 'table'" class="board-note">Eine Zeile pro Exemplar. Jede Spalte enthält dieselbe Art von Wert.</p>
                    <p v-else-if="step.scene === 'notes'" class="board-note">Aus dem Buchzettel entsteht eine Tabelle.</p>

                    <fieldset v-if="step.question" class="step-question">
                        <legend>{{ step.question.prompt }}</legend>
                        <div class="answer-options">
                            <button v-for="(answer, index) in step.question.answers" :key="answer.label" type="button"
                                :aria-pressed="answers[step.question.id] === index" @click="answers[step.question.id] = index">
                                {{ answer.label }}
                            </button>
                        </div>
                        <p role="status" :class="{ 'correct-answer': selectedAnswer?.correct }">
                            {{ selectedAnswer?.feedback ?? 'Wähle eine Antwort, um weiterzugehen.' }}
                        </p>
                        <div class="step-actions">
                            <button type="button" class="primary-action" :disabled="!canMoveForward" @click="move(1)">
                                {{ nextLabel }} <v-icon icon="mdi-arrow-right" aria-hidden="true" size="18" />
                            </button>
                        </div>
                    </fieldset>
                </div>
                <span v-if="isFiltering" class="lab-sr-only" role="status">{{ resultSummary }}, {{ resultColumns.length }} Spalten.</span>
            </div>
        </section>
    </article>
</template>

<script setup>
import { computed, nextTick, onMounted, onUnmounted, ref } from 'vue'
import { completedFields } from './bookTableSchema'

const columnTypes = Object.fromEntries(completedFields.map(({ name, mysqlType }) => [name, mysqlType]))
const books = [
    { id: 101, titel: 'Mondpost', hauptautor: 'Mira Stern', kategorie: 'Comic', seiten: 96,
        anschaffungsdatum: '2024-09-16', harter_einband: 0, anschaffungspreis: '12.50' },
    { id: 102, titel: 'Mondpost', hauptautor: 'Mira Stern', kategorie: 'Comic', seiten: 96,
        anschaffungsdatum: '2025-01-13', harter_einband: 0, anschaffungspreis: '12.50' },
    { id: 103, titel: 'Codeknacker', hauptautor: 'Leo Funke', kategorie: 'Sachbuch', seiten: 224,
        anschaffungsdatum: '2024-10-04', harter_einband: 1, anschaffungspreis: '19.90' },
    { id: 104, titel: 'Tiefsee-Team', hauptautor: 'Jana Welle', kategorie: 'Comic', seiten: 160,
        anschaffungsdatum: '2025-02-10', harter_einband: 1, anschaffungspreis: '15.00' },
    { id: 105, titel: 'Wunschwald', hauptautor: 'Lina Moos', kategorie: 'Roman', seiten: 312,
        anschaffungsdatum: '2025-03-03', harter_einband: 0, anschaffungspreis: '10.95' },
]
const bookColumns = [
    { key: 'id', label: 'Exemplarnummer', type: columnTypes.id },
    { key: 'titel', label: 'Titel', type: columnTypes.titel, quoted: true },
    { key: 'hauptautor', label: 'Autor oder Autorin', type: columnTypes.hauptautor, quoted: true },
    { key: 'kategorie', label: 'Kategorie', type: columnTypes.genre, quoted: true },
    { key: 'seiten', label: 'Seitenzahl', type: columnTypes.seitenzahl, exampleNote: value => `${value} Seiten` },
    { key: 'anschaffungsdatum', label: 'Datum des Kaufs', type: columnTypes.anschaffungsdatum,
        quoted: true, exampleNote: value => value.split('-').reverse().join('.') },
    { key: 'harter_einband', label: 'Harter Einband?', type: columnTypes.harter_einband,
        exampleNote: value => value === 1 ? 'Ja' : 'Nein' },
    { key: 'anschaffungspreis', label: 'Preis in Euro', type: columnTypes.anschaffungspreis,
        exampleNote: value => `${value.replace('.', ',')} €`, maxExample: { note: '99.999,99 €', value: '99999.99' } },
].map(column => ({
    ...column,
    examples: [...new Set(books.map(book => book[column.key]))].slice(0, 2).map(value => ({
        value: column.quoted ? `'${String(value).replaceAll("'", "''")}'` : value,
        note: column.exampleNote?.(value),
    })),
}))

const chapters = [
    { title: 'Tabellenentwurf', summary: 'Vom Buchzettel zur Tabelle', steps: [
        { scene: 'notes', title: 'Was steht auf dem Zettel?', description: 'Die Bibliothek hat für jedes Exemplar einen Zettel. Einen Titel, eine Kategorie und die Seitenzahl können wir daraus ablesen.' },
        { scene: 'fields', columns: ['titel', 'kategorie', 'seiten'], title: 'Ein Feld für jede Angabe',
            description: 'Wir geben den ersten drei Angaben je eine Spalte. So können wir später zum Beispiel nur die Kategorie herausgreifen.' },
        { scene: 'type', columns: ['titel', 'hauptautor', 'kategorie'], title: 'Wörter und Namen',
            description: 'Mit Titel, Name und Kategorie können wir im Katalog nach einem Buch suchen. Die Angaben sind unterschiedlich lang.',
            typeDetails: [
                ['VARCHAR', 'Speichert Text mit variabler Länge. In SQL stehen solche Werte in einfachen Anführungszeichen.'],
                ['(n)', 'Die Zahl in Klammern gibt an, wie viele Zeichen höchstens hineinpassen. VARCHAR(255) erlaubt bis zu 255 Zeichen. Auch Leerzeichen zählen mit.'],
            ],
        },
        { scene: 'type', columns: ['seiten'], title: 'Seiten lassen sich zählen',
            description: 'Wir speichern die Seitenzahl als Zahl. So kann SQL zum Beispiel 96 und 224 vergleichen und längere Bücher finden.',
            typeDetails: [
                ['SMALLINT', 'Speichert ganze Zahlen, also ohne Nachkommastellen. Der Wertebereich ist kleiner als bei INT und reicht für Seitenzahlen aus.'],
                ['UNSIGNED', 'Erlaubt nur null und positive Zahlen. Bei SMALLINT UNSIGNED reicht der Wertebereich von 0 bis 65.535.'],
            ],
            question: {
                id: 'pages',
                prompt: 'Welcher Datentyp passt zur Seitenzahl 96?',
                answers: [
                    { label: 'VARCHAR', feedback: 'VARCHAR speichert Text. Wir brauchen eine ganze Zahl, um Seiten zu zählen. Versuch es noch einmal.' },
                    { label: 'SMALLINT UNSIGNED', correct: true, feedback: 'Richtig. 96 ist eine ganze Zahl und liegt im Bereich von 0 bis 65.535.' },
                    { label: 'DATE', feedback: 'DATE speichert einen Kalendertag. Gesucht ist ein Typ für ganze Zahlen. Versuch es noch einmal.' },
                ],
            },
        },
        { scene: 'type', columns: ['anschaffungsdatum'], title: 'Wann kam das Buch dazu?',
            description: 'Das Anschaffungsdatum zeigt, seit wann das Exemplar zum Bestand gehört. Danach können wir die Zugänge sortieren.',
            typeDetails: [
                ['DATE', 'Speichert einen Kalendertag ohne Uhrzeit.'],
                ['JJJJ-MM-TT', 'In SQL schreiben wir zuerst das vierstellige Jahr, dann Monat und Tag mit je zwei Ziffern. Bindestriche trennen die drei Teile.'],
            ],
        },
        { scene: 'type', columns: ['harter_einband'], title: 'Ist der Einband hart?',
            description: 'Für jedes Exemplar halten wir fest, ob es einen harten Einband hat. So lassen sich Bücher mit hartem Einband später herausfiltern.',
            typeDetails: [
                ['BOOLEAN', 'Steht für eine Entscheidung mit zwei Antworten. Unsere Beispiele verwenden die MySQL-Schreibweise 1 für Ja und 0 für Nein.'],
            ],
        },
        { scene: 'type', columns: ['anschaffungspreis'], title: 'Was hat das Exemplar gekostet?',
            description: 'Die Bibliothek möchte ihre Ausgaben centgenau zusammenzählen. Deshalb speichern wir den bezahlten Betrag als Dezimalzahl.',
            typeDetails: [
                ['DECIMAL', 'Speichert Beträge mit fester Zahl an Nachkommastellen exakt. In SQL trennt ein Punkt die Euro von den Cent.'],
                ['7', 'Höchstens sieben Ziffern insgesamt.'],
                ['2', 'Zwei Stellen nach dem Komma für die Cent.'],
                ['7 − 2 = 5', 'Bis zu fünf Stellen vor dem Komma für die Euro.'],
            ],
            question: {
                id: 'price',
                prompt: 'Wofür steht die 2 in DECIMAL(7,2)?',
                answers: [
                    { label: 'Zwei Stellen vor dem Komma', feedback: 'Vor dem Komma sind bis zu fünf Stellen möglich. Versuch es noch einmal.' },
                    { label: 'Zwei Ziffern insgesamt', feedback: 'Die erste Zahl, 7, gibt die Höchstzahl der Ziffern an. Versuch es noch einmal.' },
                    { label: 'Zwei Stellen nach dem Komma', correct: true, feedback: 'Richtig. Bei 12,50 € sind die zwei Stellen nach dem Komma die 50 Cent.' },
                ],
            },
        },
        { scene: 'key', title: 'Was ist ein Primärschlüssel?',
            description: 'Mit einem Primärschlüssel findet man genau eine Zeile. Beide Exemplare heißen Mondpost und haben dieselbe Autorin. Erst die Exemplarnummer in der Spalte id zeigt eindeutig, welches Buch gemeint ist.',
            typeDetails: [
                ['PRIMARY KEY', 'Jede Zeile braucht eine ausgefüllte ID. Dieselbe ID darf in der Tabelle nur einmal vorkommen.'],
                ['INT', 'Speichert ganze Zahlen. INT hat einen größeren Wertebereich als SMALLINT.'],
                ['UNSIGNED', 'Erlaubt auch hier nur null und positive Zahlen. INT UNSIGNED reicht von 0 bis 4.294.967.295.'],
            ],
            question: {
                id: 'key',
                prompt: 'Welche Spalte unterscheidet beide Exemplare?',
                answers: [
                    { label: 'titel', feedback: 'Beide Exemplare heißen Mondpost. Suche eine Spalte mit zwei verschiedenen Werten.' },
                    { label: 'id', correct: true, feedback: 'Richtig. Die IDs 101 und 102 unterscheiden die Exemplare.' },
                    { label: 'hauptautor', feedback: 'Mira Stern steht in beiden Zeilen. Suche eine Spalte mit zwei verschiedenen Werten.' },
                ],
            },
        },
        { scene: 'schema', title: 'Der Bauplan für die Tabelle',
            description: 'Jetzt legen wir alle acht Spalten mit ihren Datentypen fest. Der Primärschlüssel id bestimmt, welche Spalte jedes Exemplar eindeutig bezeichnet.' },
        { scene: 'table', title: 'Der Katalog steht',
            description: 'Wir füllen den Bauplan mit fünf Exemplaren. Die beiden Mondpost-Zeilen haben denselben Titel und unterschiedliche IDs. Jetzt kannst du den Katalog durchsuchen.' },
    ] },
    { title: 'Selektionsabfragen', summary: 'Mit SQL die richtigen Zeilen finden', steps: [
        { scene: 'from', title: 'Lies den ganzen Katalog', description: 'FROM buch gibt die Quelltabelle an. SELECT * gibt alle Spalten aus. Ohne WHERE erscheinen alle Zeilen.' },
        { scene: 'where', title: 'Welche Zeilen passen?', description: 'WHERE prüft jede Zeile. Wähle eine Kategorie und eine Mindestseitenzahl. Wenn beide Bedingungen gesetzt sind, verknüpft AND sie.' },
        { scene: 'select', title: 'Welche Spalten möchtest du sehen?', description: 'Wähle die Ausgabe. SELECT ändert die sichtbaren Spalten. Die Bedingung in WHERE gilt auch dann, wenn ihre Spalte im Ergebnis fehlt.' },
        { scene: 'challenge', title: 'Finde das richtige Buch', description: 'Kombiniere Zeilenauswahl und Spaltenausgabe. Die Ergebnistabelle reagiert auf jede Änderung.' },
    ] },
]

const genres = [...new Set(books.map(book => book.kategorie))]

const chapterIndex = ref(0)
const stepIndex = ref(0)
const animationRun = ref(0)
const motionPreference = ref(null)
const systemReducedMotion = ref(false)
const stepHeading = ref(null)
const answers = ref({})
const genre = ref('Comic')
const minimumPages = ref(0)
const projection = ref('details')

const steps = computed(() => chapters[chapterIndex.value].steps)
const step = computed(() => steps.value[stepIndex.value])
const motionEnabled = computed(() => motionPreference.value ?? !systemReducedMotion.value)
const lessonColumns = computed(() => {
    if (step.value.scene === 'schema') return bookColumns
    return bookColumns.filter(column => step.value.columns?.includes(column.key))
})
const schemaLabel = computed(() => ({
    fields: 'Angaben als Spalten',
    type: 'Spalten mit Beispielwerten',
    schema: 'Vollständiges Schema',
})[step.value.scene])
const isQuery = computed(() => chapterIndex.value === 1)
const isFiltering = computed(() => isQuery.value && stepIndex.value > 0)
const canProject = computed(() => isQuery.value && stepIndex.value > 1)
const sourceLabel = computed(() => {
    if (step.value.scene === 'key') return 'Zwei Exemplare'
    return isFiltering.value ? 'Quelltabelle' : 'Alle Exemplare'
})
const sourceBooks = computed(() => step.value.scene === 'key' ? books.slice(0, 2) : books)
const sourceColumns = computed(() => step.value.scene === 'key' ? bookColumns.slice(0, 3) : bookColumns)
const nextLabel = computed(() => {
    if (stepIndex.value < steps.value.length - 1) return 'Weiter'
    return isQuery.value ? 'Von vorne beginnen' : 'Zu den Selektionsabfragen'
})
const selectedAnswer = computed(() => {
    const question = step.value.question
    return question?.answers[answers.value[question.id]]
})
const canMoveForward = computed(() => !step.value.question || selectedAnswer.value?.correct === true)

const resultColumns = computed(() => {
    if (!canProject.value || projection.value === 'all') return bookColumns
    const keys = projection.value === 'titles' ? ['titel'] : ['titel', 'seiten']
    return bookColumns.filter(column => keys.includes(column.key))
})
const selectList = computed(() => resultColumns.value.length === bookColumns.length
    ? '*'
    : resultColumns.value.map(column => column.key).join(', '))
const whereClause = computed(() => {
    if (!isFiltering.value) return ''
    const conditions = []
    if (genre.value) conditions.push(`kategorie = '${genre.value}'`)
    if (minimumPages.value) conditions.push(`seiten >= ${minimumPages.value}`)
    return conditions.join(' AND ')
})
const results = computed(() => books.filter(matches))
const resultSummary = computed(() => `${results.value.length} von ${books.length} Zeilen`)
const querySolved = computed(() => genre.value === 'Comic' && minimumPages.value === 150 && projection.value === 'titles')

const motionQuery = typeof window !== 'undefined' ? window.matchMedia?.('(prefers-reduced-motion: reduce)') : null
syncMotion()
onMounted(() => motionQuery?.addEventListener('change', syncMotion))
onUnmounted(() => motionQuery?.removeEventListener('change', syncMotion))

function matches(book) {
    return (!genre.value || book.kategorie === genre.value) && book.seiten >= minimumPages.value
}

function syncMotion() {
    systemReducedMotion.value = motionQuery?.matches ?? false
}

function setMotion(enabled) {
    motionPreference.value = enabled
    replay()
}

function replay() {
    animationRun.value++
}

async function goToStep(chapter, index) {
    chapterIndex.value = chapter
    stepIndex.value = index
    replay()
    await nextTick()
    stepHeading.value?.focus()
}

function move(direction) {
    if (direction > 0 && !canMoveForward.value) return

    const next = stepIndex.value + direction
    if (next < 0 && isQuery.value) return goToStep(0, chapters[0].steps.length - 1)
    if (next < steps.value.length) return goToStep(chapterIndex.value, next)
    if (!isQuery.value) return goToStep(1, 0)

    answers.value = {}
    genre.value = 'Comic'
    minimumPages.value = 0
    projection.value = 'details'
    return goToStep(0, 0)
}
</script>
<style scoped>
.database-lab {
    --ink: #271f45;
    --paper: #f5f2fb;
    --violet: #5235ac;
    --line: #d7cdeb;
    --board: #241e39;
    --lime: #d5ef91;
    --mono: ui-monospace, 'Cascadia Code', Consolas, monospace;
    max-width: 1440px;
    margin-inline: auto;
    border-radius: 22px;
    background: var(--paper);
    color: var(--ink);
    padding: clamp(14px, 2.8vw, 36px);
    font-family: 'Segoe UI', sans-serif;
    line-height: 1.5;
}
.database-lab :is(p, ol, ul, h1, h2, pre) { margin: 0; }
.database-lab :is(button, select, a, input):focus-visible, #database-lab-step:focus-visible {
    outline: 3px solid #845bd9;
    outline-offset: 3px;
}
.lab-board :is(button, select, [tabindex]):focus-visible { outline: 2px solid var(--lime); outline-offset: 2px; }
.lab-header {
    display: flex;
    align-items: end;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 12px 24px;
    padding-bottom: 19px;
}
.lab-header h1 {
    font-size: clamp(1.95rem, 3.9vw, 3.6rem);
    font-weight: 780;
    letter-spacing: -.055em;
    line-height: 1.08;
}
.lab-header p { color: #57496d; margin-top: 8px; }
.motion-control {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    min-height: 44px;
    font-size: .875rem;
    cursor: pointer;
}
.motion-control input { width: 18px; height: 18px; accent-color: var(--violet); }
.lab-chapters {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 208px), 1fr));
    gap: 8px;
    margin-bottom: 12px;
}
.lab-chapters button {
    display: flex;
    align-items: center;
    gap: clamp(6px, 2vw, 14px);
    min-height: 60px;
    padding: 8px clamp(8px, 2vw, 18px);
    border: 1px solid var(--line);
    border-radius: 12px;
    text-align: left;
    line-height: 1.3;
}
.lab-chapters button[aria-current] { background: var(--violet); color: #fff; border-color: var(--violet); }
.lab-chapters button:not([aria-current]):hover { background: #eae2f8; }
.lab-chapters small { display: block; margin-top: 3px; font-size: .79rem; }
.chapter-number {
    display: grid;
    place-items: center;
    flex: 0 0 auto;
    width: clamp(21px, 4vw, 34px);
    aspect-ratio: 1;
    border: 1px solid currentColor;
    border-radius: 6px;
    font: 700 .9rem var(--mono);
}
.database-lab button { cursor: pointer; }
.database-lab button:disabled { cursor: default; opacity: .48; }
.lab-workspace {
    display: grid;
    grid-template-columns: minmax(218px, .34fr) minmax(0, 1fr);
    gap: 12px;
    align-items: stretch;
}
.lab-instructions {
    display: flex;
    flex-direction: column;
    align-items: start;
    gap: 14px;
    min-width: 0;
    padding: clamp(14px, 2.1vw, 26px);
    border: 1px solid var(--line);
    border-radius: 14px;
    background: #fff;
}
.step-counter { font-size: .84rem; font-weight: 700; color: #655781; }
.step-progress { display: flex; flex-wrap: wrap; gap: 4px; padding: 0; list-style: none; }
.step-progress button {
    width: 35px;
    height: 35px;
    border: 1px solid var(--line);
    border-radius: 6px;
    color: #573d87;
    font: 700 .84rem var(--mono);
}
.step-progress button:is(:hover, .past-step) { background: #ebe2f9; }
.step-progress button[aria-current] { background: var(--violet); border-color: var(--violet); color: #fff; }
.lab-instructions h2 {
    font-size: clamp(1.38rem, 2.3vw, 2.02rem);
    font-weight: 760;
    line-height: 1.14;
    letter-spacing: -.035em;
    scroll-margin-top: 72px;
}
.step-explanation { color: #57496d; max-width: 46ch; }
.step-actions { display: flex; flex-wrap: wrap; gap: 8px; padding-top: 8px; margin-top: auto; }
.step-actions button, .board-toolbar button, .answer-options button {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 5px;
    min-height: 44px;
    padding: 7px 11px;
    border: 1px solid var(--line);
    border-radius: 8px;
    font-weight: 700;
    font-size: .875rem;
    line-height: 1.3;
}
.step-actions button:not(:disabled):hover, .answer-options button:hover { background: #eee7fb; }
.step-actions .primary-action { color: white; background: var(--violet); border-color: var(--violet); }
.step-actions .primary-action:not(:disabled):hover { background: #442a99; }
.step-question, .query-challenge {
    width: 100%;
    min-inline-size: 0;
    border: 0;
    border-inline-start: 3px solid var(--violet);
    border-radius: 0 8px 8px 0;
    background: #eee7fb;
    padding: 9px 10px;
    font-size: .88rem;
}
.step-question { margin-top: 20px; color: var(--ink); }
.step-question legend { max-width: 100%; padding-inline: 5px; border-radius: 4px; background: inherit; font-weight: 700; }
.answer-options { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 6px; }
.answer-options button { max-width: 100%; text-align: left; background: white; }
.answer-options button[aria-pressed='true'] { background: var(--violet); color: white; }
.query-challenge p + p { margin-top: 6px; }
.challenge-success, .correct-answer { font-weight: 700; color: #28541e; }

.lab-board {
    min-width: 0;
    border: 1px solid var(--board);
    border-radius: 14px;
    color: #faf6ff;
    background-color: var(--board);
    background-image:
        linear-gradient(#d7baff12 1px, transparent 1px),
        linear-gradient(90deg, #d7baff12 1px, transparent 1px);
    background-size: 22px 22px;
}
.board-toolbar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 4px 12px;
    min-height: 54px;
    padding: 5px clamp(8px, 2vw, 19px);
    background: #33294c;
    border-radius: 13px 13px 0 0;
    border-bottom: 1px solid #655484;
}
.board-toolbar p { display: flex; align-items: center; gap: 7px; font-weight: 700; }
.board-toolbar button { border-color: transparent; color: #f0e2ff; }
.board-toolbar button:hover { background: #45365e; }
.board-content { padding: clamp(11px, 2vw, 22px); }
.board-scene { display: grid; align-items: center; min-height: 190px; }
.board-note { color: #e0d1f6; padding-top: 12px; font-size: .86rem; }
.board-note code { color: var(--lime); }
.lab-board .step-question button:focus-visible { outline-color: var(--violet); }
.raw-stage {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto minmax(0, 1fr);
    align-items: center;
    gap: clamp(7px, 2vw, 19px);
    width: min(100%, 610px);
    margin: 10px auto;
}
.raw-paper, .raw-target {
    display: grid;
    align-content: center;
    gap: 6px;
    min-height: 145px;
    padding: clamp(9px, 2vw, 18px);
    border-radius: 8px;
}
.raw-paper {
    background: #e5dcfa;
    color: #2e204a;
    border-top: 5px solid #ab8fe1;
    box-shadow: 4px 5px 0 #594876;
    transform: rotate(-2.2deg);
}
.raw-paper strong { font-size: clamp(1.1rem, 2.4vw, 1.7rem); line-height: 1.15; }
.raw-paper span { font-size: .84rem; }
.raw-target { border: 1px dashed #bbabdc; background: #302544; }
.raw-target span, .board-label code, .data-table caption code { font-family: var(--mono); color: var(--lime); }
.raw-target strong { line-height: 1.25; }
.stage-arrow { color: var(--lime); }
.schema-fields { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(180px, 100%), 1fr)); gap: 8px; }
.complete-schema { grid-template-columns: repeat(4, minmax(0, 1fr)); }
.schema-field {
    display: grid;
    align-content: start;
    gap: 8px;
    min-width: 0;
    border: 1px solid #9580b8;
    border-radius: 8px;
    padding: clamp(6px, 1vw, 14px);
    background: #382d52;
    overflow-wrap: anywhere;
}
.schema-field strong { color: #f1e4ff; font: 700 .88rem var(--mono); }
.schema-field span { color: #e6daf7; }
.type-mark {
    width: fit-content;
    padding: 2px 6px;
    border-radius: 4px;
    background: var(--lime);
    color: #293817;
    font: 700 .82rem var(--mono);
}
.type-details {
    display: grid;
    gap: 7px;
    margin: 0 0 10px;
    padding: 10px;
    border: 1px solid #796496;
    border-radius: 8px;
    background: #302643;
    font-size: .9rem;
}
.type-details > div {
    display: grid;
    grid-template-columns: minmax(0, 7.3rem) minmax(0, 1fr);
    gap: 4px 10px;
    align-items: baseline;
}
.type-details dt { color: var(--lime); font: 700 .86rem var(--mono); overflow-wrap: anywhere; }
.type-details dd { margin: 0; }
.key-details { margin: 4px 0 0; }
.column-examples { display: grid; gap: 10px; margin: 0; }
.column-examples dt { color: #e6daf7; font-size: .82rem; }
.column-examples dd { display: flex; flex-wrap: wrap; align-items: baseline; gap: 3px 8px; margin: 4px 0 0; }
.column-examples code { color: #faf6ff; background: #251d3a; padding: 3px 7px; border-radius: 4px; }
.board-label { padding-bottom: 7px; font-weight: 700; }
.board-content .sql-code {
    padding: 10px 12px;
    margin-bottom: 12px;
    border: 1px solid #796496;
    border-inline-start: 3px solid #bca3ee;
    border-radius: 7px;
    background: #211a35;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
    font: .9rem/1.5 var(--mono);
}
.sql-code b { color: #cbb3fc; }
.query-controls {
    display: flex;
    align-items: end;
    flex-wrap: wrap;
    gap: 8px;
    padding: 10px clamp(10px, 2vw, 22px) 0;
}
.query-control { display: grid; gap: 4px; font-size: .8rem; color: #e7d9fa; }
.query-controls select {
    min-height: 40px;
    max-width: 100%;
    appearance: auto;
    padding: 4px 7px;
    border: 1px solid #a48abf;
    border-radius: 6px;
    background: #f4edff;
    color: var(--ink);
    font-size: .87rem;
}
.table-stage { display: grid; gap: 7px; min-width: 0; }
.table-stage.with-result {
    grid-template-columns: minmax(0, 3fr) auto minmax(0, 1fr);
    align-items: start;
}
.table-stage > .stage-arrow { align-self: center; }
.table-scroll-hint { display: none; color: #e0d1f6; font-size: .82rem; }
.data-pane { min-width: 0; }
.wide-pane { overflow-x: auto; }
.wide-pane .data-table :is(th, td) { white-space: nowrap; padding-inline: 8px; }
.data-table {
    table-layout: auto;
    width: 100%;
    border-collapse: separate;
    border-spacing: 0;
    background: #302643;
    border: 1px solid #796496;
    border-radius: 7px;
    font-size: clamp(.73rem, 1.19vw, .88rem);
    text-align: left;
}
.data-table caption { color: #efe3ff; font-size: .84rem; font-weight: 700; text-align: left; padding-bottom: 5px; }
.data-table :is(th, td) { padding: 5px clamp(3px, .65vw, 9px); border-bottom: 1px solid #65547d; }
.data-table th { background: #493768; font-family: var(--mono); font-weight: 700; overflow-wrap: anywhere; }
.data-table td { overflow-wrap: anywhere; }
.data-table tbody tr:last-child td { border-bottom: 0; }
.data-table .key-cell { color: var(--lime); background: #495137; }
.data-table .passed-row td { color: #f0f8dc; background: #394531; }
.data-table .rejected-row td { color: #c9b9dc; }
.match-cell { text-align: center; font-weight: 800; }
.result-pane .data-table { border-color: #9cb772; }
.result-pane th { color: #e7f8c1; background: #435333; }
.result-pane td { background: #313e2a; }
.empty-result { color: #e7f8c1; }
.lab-sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }

.has-motion .motion-item { animation: place-item 440ms ease-out var(--delay, 0ms) both; }
.has-motion .raw-paper { animation: drop-note 540ms cubic-bezier(.2, .8, .26, 1.15) both; }
.has-motion .type-mark, .has-motion .key-cell { animation: rule-mark 630ms ease-out var(--delay, 0ms) both; }
.has-motion .passed-row td, .has-motion .rejected-row td { animation: check-row 540ms ease-out var(--delay, 0ms) both; }
.has-motion .result-row { animation: place-item 480ms ease-out var(--delay, 0ms) both; }

@keyframes place-item {
    from { opacity: 0; transform: translateX(-14px); }
    to { opacity: 1; transform: translateX(0); }
}
@keyframes drop-note {
    from { opacity: 0; transform: translate(-12px, -13px) rotate(5deg); }
    to { opacity: 1; transform: rotate(-2.2deg); }
}
@keyframes rule-mark {
    from { box-shadow: inset 0 0 0 2px var(--lime); }
    to { box-shadow: inset 0 0 0 0 transparent; }
}
@keyframes check-row {
    0% { background-color: #302643; }
    38% { background-color: #67508e; }
}

.table-stage.with-wide-result { grid-template-columns: minmax(0, 1fr); }
.with-wide-result > .stage-arrow { justify-self: center; transform: rotate(90deg); }
@container (max-width: 940px) {
    .table-stage.with-result { grid-template-columns: minmax(0, 1fr); }
    .table-stage > .stage-arrow { justify-self: center; transform: rotate(90deg); }
}
@container (max-width: 790px) {
    .complete-schema { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .schema-field strong { font-size: .82rem; }
}
@container (max-width: 700px) {
    .table-scroll-hint { display: block; }
}
@container (max-width: 330px) {
    .complete-schema { grid-template-columns: minmax(0, 1fr); }
    .type-details > div { grid-template-columns: minmax(0, 1fr); }
}
.lab-board { container-type: inline-size; }
@media (max-width: 820px) {
    .lab-workspace { grid-template-columns: minmax(0, 1fr); }
    .lab-instructions { gap: 9px; }
    .lab-header { gap: 2px 20px; }
}
@media (max-width: 425px) {
    .lab-chapters button { min-height: 44px; font-size: .85rem; }
    .lab-chapters small { display: none; }
    .raw-paper, .raw-target { min-height: 123px; }
    .board-scene { min-height: 145px; }
    .step-actions button { padding-inline: 8px; }
    .query-controls { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(118px, 100%), 1fr)); }
    .query-control select { min-width: 0; }
}
</style>
