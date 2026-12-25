<template>
    <article class="database-lab" aria-labelledby="database-lab-title">
        <header class="lab-header">
            <div>
                <h1 id="database-lab-title">Datenbank-Labor</h1>
                <p>Tabellen entwerfen und SQL-Abfragen ausprobieren</p>
            </div>
            <a v-if="v4 && !standalone && chapterPdf" class="quiet-action pdf-download" :href="chapterPdf.href"
                :download="chapterPdf.download">{{ chapterPdf.label }}</a>
        </header>

        <nav class="lab-chapters" aria-label="Lernteile">
            <button v-for="(chapter, index) in chapters" :key="chapter.slug" type="button"
                :aria-current="chapterIndex === index ? 'step' : undefined" @click="goToChapter(index)">
                <span aria-hidden="true">{{ index + 1 }}</span>{{ chapter.title }}
            </button>
        </nav>

        <nav v-if="isDesign" class="design-examples" aria-label="Abschnitte zum Tabellenentwurf">
            <button v-for="(section, index) in designSections" :key="section.slug" type="button" class="toggle"
                :aria-pressed="designSectionIndex === index" @click="goToDesignSection(index)">
                {{ section.title }}
            </button>
            <a v-if="!standalone && pilotAvailable" class="primary pilot-link" :href="databaseLabPilot.url()"
                target="_blank" rel="noopener noreferrer">phpMyAdmin öffnen (neuer Tab)</a>
        </nav>

        <div class="lab-layout">
            <nav class="step-nav" aria-label="Lernschritte">
                <p>Schritt {{ stepIndex + 1 }} von {{ steps.length }}</p>
                <ol>
                    <li v-for="(item, index) in steps" :key="item.slug">
                        <button type="button" :aria-current="stepIndex === index ? 'step' : undefined"
                            @click="goToStep(chapterIndex, index)">
                            <span class="step-nav__number" aria-hidden="true">{{ index + 1 }}</span>
                            <span class="step-nav__label">{{ item.tab }}</span>
                        </button>
                    </li>
                </ol>
            </nav>

            <div class="lesson-stage">
            <Transition name="lesson-roll" :css="animatePageChanges"
                :mode="animatePageChanges ? 'out-in' : undefined"
                @before-leave="lesson => { lesson.inert = true }"
                @before-enter="lesson => { lesson.inert = true }"
                @enter-cancelled="lesson => { lesson.inert = false }"
                @after-enter="finishLessonEntrance">
            <section :key="animatePageChanges ? pageKey : undefined" class="lesson"
                :class="{
                    'lesson--split-cards': v4 && ['database', 'structure', 'key', 'relations'].includes(step.view),
                    'lesson--example-cards': usesExampleLayout,
                    'lesson--design-intro': step.view === 'design-introduction',
                }"
                aria-labelledby="database-lab-step">
                <header class="lesson-header">
                    <h2 id="database-lab-step" ref="stepHeading" tabindex="-1">{{ step.title }}</h2>
                    <template v-if="v4 && step.v4Introduction">
                        <p>{{ step.v4Introduction.definition }}</p>
                        <p>{{ step.v4Introduction.example }}</p>
                        <ul v-if="step.v4Introduction.items">
                            <li v-for="item in step.v4Introduction.items" :key="item">{{ item }}</li>
                        </ul>
                    </template>
                    <p v-else>{{ step.summary }}</p>
                    <section v-if="step.searchExamples" class="where-logic" aria-labelledby="where-search-examples">
                        <h3 id="where-search-examples">Nach Text, Datum oder Muster suchen</h3>
                        <dl>
                            <div v-for="item in step.searchExamples" :key="item.title">
                                <dt>{{ item.title }}</dt>
                                <dd>
                                    {{ item.meaning }}
                                    <code class="where-expression">WHERE {{ item.example }}</code>
                                    <span>Treffer: {{ item.result }}</span>
                                </dd>
                            </div>
                        </dl>
                    </section>
                    <section v-if="step.view === 'where'" class="where-logic" aria-label="Bedingungen kombinieren">
                        <h3>AND und OR</h3>
                        <dl>
                            <div v-for="item in step.logic" :key="item.operator">
                                <dt><code>{{ item.operator }}</code></dt>
                                <dd>{{ item.meaning }}<code class="where-expression">WHERE {{ item.example }}</code></dd>
                            </div>
                        </dl>
                        <p><code>AND</code> hat Vorrang vor <code>OR</code>. Mit Klammern legst du fest, welche Bedingungen zusammengehören.</p>
                    </section>
                    <div v-if="v4 && step.view === 'structure'" class="concept-explanation" role="status">
                        <template v-if="concept">
                            <h3>{{ concept.label }}</h3>
                            <p>{{ concept.explanation }}</p>
                        </template>
                    </div>
                    <div v-if="v4 && step.view === 'key'" class="concept-explanation">
                        <h3>Ein Schlüsselfeld</h3>
                        <p>
                            In <code>buecher</code> identifiziert die <code>ID</code> jedes Exemplar eindeutig – auch wenn zwei Bücher denselben Titel haben.
                            Sie hat hier den Datentyp <code>INT UNSIGNED</code> für ganze Zahlen ab 0.
                        </p>
                        <h3>Warum die ID statt der Exemplarnummer?</h3>
                        <p>
                            Auch die Exemplarnummer eignet sich als Primärschlüssel, wenn sie eindeutig ist und sich nie ändert.
                            Eine interne <code>ID</code> bleibt gleich, auch wenn ein Buch später ein Etikett mit einer anderen Nummer bekommt.
                        </p>
                    </div>
                </header>

                <section v-if="step.view === 'design-introduction'" class="design-intro-steps">
                    <h3>Von der Aufgabe zur Tabelle</h3>
                    <ol class="design-instructions">
                        <li v-for="(instruction, index) in step.instructions" :key="instruction">
                            {{ instruction }}
                            <p v-if="index === step.instructions.length - 1" class="design-instruction-note">
                                <strong>4a.</strong> {{ step.autoIncrement }}
                            </p>
                        </li>
                    </ol>
                </section>

                <div v-if="step.view !== 'design-introduction'" class="lab-board"
                    :class="{ 'lab-board--plain': usesExampleLayout }">
                    <div v-if="!usesExampleLayout && (!v4 || !['database', 'structure', 'key', 'relations'].includes(step.view))"
                        class="board-toolbar">
                        <p>{{ isQuery || step.view === 'shop-join' ? 'SQL-Labor' : 'Lerntafel' }}</p>
                    </div>

                    <div v-if="step.view === 'structure'" class="control-bar" aria-label="Tabellenbegriffe">
                        <button v-for="item in tableConcepts" :key="item.label" type="button"
                            class="toggle" :aria-pressed="concept?.label === item.label" @click="concept = item; replay()">
                            {{ item.label }}
                        </button>
                    </div>
                    <div v-if="!v4 && step.view === 'relations'" class="control-bar" aria-label="Buch für die Beziehung wählen">
                        <button v-for="book in relationBooks" :key="book.id" type="button"
                            class="toggle" :aria-pressed="relationBook.id === book.id" @click="relationBook = book; replay()">
                            Buch {{ book.id }}
                        </button>
                    </div>
                    <form v-if="isFiltering" class="control-bar query-controls" aria-label="Abfrage ausprobieren" @submit.prevent>
                        <label>Genre
                            <select v-model="genre" @change="replay">
                                <option value="">Alle Genres</option>
                                <option v-for="option in bookGenres" :key="option.id" :value="option.name">{{ option.name }}</option>
                            </select>
                        </label>
                        <label>Verknüpfung
                            <select v-model="whereConnector" @change="replay">
                                <option value="AND">AND – beide Bedingungen</option>
                                <option value="OR">OR – mindestens eine</option>
                            </select>
                        </label>
                        <label>Seitenvergleich
                            <select v-model="wherePageOperator" @change="replay">
                                <option v-for="(comparison, operator) in pageComparisons" :key="operator" :value="operator">
                                    {{ operator }} {{ comparison.label }}
                                </option>
                            </select>
                        </label>
                        <label>Seitenzahl
                            <input v-model.number="wherePageCount" type="number" min="0" step="1" placeholder="Kein Filter"
                                :aria-invalid="wherePageCountInvalid || undefined"
                                :aria-describedby="wherePageCountInvalid ? 'where-page-error' : undefined">
                        </label>
                        <label>Ausgabe
                            <select v-model="projection" @change="replay">
                                <option v-for="option in projectionOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
                            </select>
                        </label>
                        <p v-if="wherePageCountInvalid" id="where-page-error" class="query-input-error" role="status">
                            Gib eine ganze Zahl ab 0 ein.
                        </p>
                    </form>

                    <div v-if="step.view === 'shop-join' && step.genres" class="control-bar query-controls">
                        <label>Genre für WHERE
                            <select v-model="joinGenreFilter">
                                <option value="">Alle Genres</option>
                                <option v-for="item in step.genres" :key="item.id" :value="item.name">{{ item.name }}</option>
                            </select>
                        </label>
                    </div>

                    <div v-if="isSelecting" class="board-content">
                        <div class="query-tables" :class="{ 'split-result': resultColumns !== bookColumns }">
                            <DatabaseLabTable v-if="resultColumns !== bookColumns" caption="Quelle · Ausschnitt aus buecher"
                                :columns="overviewColumns" :rows="books" />
                            <section class="selection-preview" aria-label="SQL und Ausgabevorschau">
                                <form class="control-bar query-controls" aria-label="Ausgabespalten wählen" @submit.prevent>
                                    <label>Ausgabe
                                        <select v-model="projection" @change="replay">
                                            <option v-for="option in projectionOptions" :key="option.value"
                                                :value="option.value">{{ option.label }}</option>
                                        </select>
                                    </label>
                                </form>
                                <div :key="animationRun" class="selection-preview__output" :class="{ 'board-content--reveal': boardReveal }">
                                    <pre class="sql-code" aria-label="SQL-Baustein"><code><b>SELECT</b> {{ selectList }}</code></pre>
                                    <p v-if="resultColumns === bookColumns" class="scroll-hint scroll-hint--wide-table">
                                        Seitlich scrollen, um alle Spalten zu sehen.
                                    </p>
                                    <DatabaseLabTable caption="Vorschau der Ausgabespalten"
                                        :columns="resultColumns" :rows="books" :wide="resultColumns === bookColumns" />
                                    <p class="scroll-hint">Im nächsten Schritt ergänzt du FROM. Dann ist die Abfrage ausführbar.</p>
                                </div>
                            </section>
                        </div>
                    </div>

                    <div v-else-if="step.view !== 'where-reference'" :key="animationRun" class="board-content"
                        :class="{ 'board-content--reveal': boardReveal }">
                        <div v-if="step.view === 'database'" class="search-demo">
                            <div class="search-flow">
                                <span>Daten erfassen</span><span aria-hidden="true">→</span>
                                <span>Geordnet speichern</span><span aria-hidden="true">→</span>
                                <span>Wiederfinden</span>
                            </div>
                            <div class="search-line">
                                <strong>Ist das Buchexemplar mit der ID {{ exampleBook.id }} verfügbar?</strong>
                                <button type="button" class="primary" @click="searched = true">Buch {{ exampleBook.id }} suchen</button>
                            </div>
                            <DatabaseLabTable :caption="bookTableCaption" :columns="searchColumns"
                                :rows="searchRows" :highlight="searched ? searchHighlight : undefined" />
                            <div class="search-result" role="status">
                                <template v-if="searched">
                                    <span>Buch {{ exampleBook.id }} gefunden</span>
                                    <strong>Verfügbar: {{ availabilityLabel(exampleBook) }}</strong>
                                </template>
                            </div>
                        </div>

                        <template v-else-if="step.view === 'structure'">
                            <div v-if="!v4 && concept" class="concept-description" role="status">
                                <strong>{{ concept.label }}</strong><span>{{ concept.definition }}</span>
                            </div>
                            <DatabaseLabTable caption="buecher · Ausschnitt" :columns="overviewColumns" :rows="books.slice(0, 3)"
                                :highlight="concept?.highlight" :class="{ 'marked-table': concept?.label === 'Tabelle' }" />
                        </template>

                        <div v-else-if="step.view === 'key'" :class="{ 'type-grid': !v4 }">
                            <div>
                                <DatabaseLabTable :caption="v4 ? bookTableCaption : 'buecher · Ein Schlüsselfeld'"
                                    :columns="v4 ? searchColumns : keyColumns" :rows="v4 ? searchRows : books.slice(0, 2)"
                                    :highlight="{ column: 'id' }" />
                                <p v-if="!v4" class="key-note"><code>id</code> ist eindeutig. Der Typ <code>INT UNSIGNED</code> speichert ganze Nummern ab 0.</p>
                            </div>
                            <div v-if="!v4">
                                <DatabaseLabTable caption="ausleihposition · Zwei Schlüsselfelder" :columns="loanItemColumns" :rows="loanItems" />
                                <p class="key-note"><code>ausleihe_id</code> und <code>buch_id</code> dürfen sich einzeln wiederholen. Zusammen ist jedes Wertepaar eindeutig.</p>
                            </div>
                        </div>

                        <figure v-else-if="step.view === 'relations' && v4" class="relation-sketch">
                            <div class="relation-sketch__grid" aria-hidden="true">
                                <span class="relation-sketch__heading relation-sketch__heading--books">Tabelle: Bücher</span>
                                <span class="relation-sketch__heading relation-sketch__heading--genres">Tabelle: Genres</span>
                                <template v-for="(book, index) in relationBooks" :key="book.id">
                                    <span class="relation-sketch__book" :style="{ gridRow: index + 2 }">{{ book.titel }}</span>
                                    <span class="relation-sketch__arrow" :style="{ gridRow: index + 2 }" />
                                </template>
                                <span class="relation-sketch__genre relation-sketch__genre--shared">{{ genreNames[relationBooks[0].genre_id] }}</span>
                                <span class="relation-sketch__genre relation-sketch__genre--single">{{ genreNames[relationBooks[2].genre_id] }}</span>
                            </div>
                            <figcaption>
                                Der geheime Garten und Die Insel der Entdecker gehören zum Genre Abenteuer. Sterne über der Stadt gehört zum Genre Roman.
                            </figcaption>
                        </figure>

                        <div v-else-if="step.view === 'relations'" class="relation-stage">
                            <DatabaseLabTable caption="buecher" :columns="relationColumns" :rows="relationBooks"
                                :highlight="{ row: relationBook.id, column: 'genre_id' }" />
                            <div class="relation-arrow"><span>verweist auf</span><strong aria-hidden="true">→</strong></div>
                            <DatabaseLabTable caption="genres" :columns="genreColumns" :rows="bookGenres"
                                :highlight="{ row: relationBook.genre_id, column: 'id' }" />
                            <div class="relation-legend">
                                <p><code>buecher.genre_id</code><span>Fremdschlüssel</span></p>
                                <p><code>genres.id</code><span>Primärschlüssel</span></p>
                            </div>
                            <p class="diagram-note" role="status">
                                <strong>{{ relationBook.titel }} ({{ relationBook.id }})</strong> gehört zum Genre
                                <strong>{{ genreNames[relationBook.genre_id] }}</strong>. Mehrere Bücher können auf dasselbe Genre verweisen.
                            </p>
                        </div>

                        <div v-else-if="step.view === 'mapping'" class="mapping-stage">
                            <div class="equipment-label">
                                <p>Buchetikett</p><strong>{{ books[0].titel }}</strong>
                                <span>Exemplarnummer {{ books[0].exemplarnummer }}</span>
                            </div>
                            <span class="mapping-arrow" aria-hidden="true">→</span>
                            <DatabaseLabTable caption="buecher · Erste Spalten" :columns="mappingColumns" :rows="[books[0]]"
                                :highlight="{ column: 'id' }" />
                            <p class="diagram-note mapping-note">Primärschlüssel in SQL: <code>id {{ bookColumnsByKey.id.type }} {{ bookColumnsByKey.id.rule }}</code></p>
                        </div>

                        <div v-else-if="step.view === 'types'" class="type-grid">
                            <section v-for="example in step.examples" :key="example.column" class="type-card">
                                <h3>{{ bookColumnsByKey[example.column].label }} <code>{{ example.column }}</code></h3>
                                <strong class="type-label">{{ bookColumnsByKey[example.column].type }}</strong>
                                <p>{{ example.detail }}</p>
                                <dl>
                                    <div v-for="[label, value] in example.pairs" :key="label">
                                        <dt>{{ label }}</dt><dd><span aria-hidden="true">→</span> <code>{{ value }}</code></dd>
                                    </div>
                                </dl>
                            </section>
                        </div>

                        <div v-else-if="step.view === 'datatype-guide'" class="type-grid">
                            <section v-for="item in step.types" :key="item.type" class="type-card">
                                <h3>{{ item.label }}</h3>
                                <code class="type-label">{{ item.type }}</code>
                                <p>{{ item.detail }}</p>
                                <dl>
                                    <div><dt>Beispiel</dt><dd><code v-if="item.value">{{ item.value }}</code><template v-else>{{ item.example }}</template></dd></div>
                                    <div class="datatype-storage"><dt>Speicherbedarf</dt><dd>{{ item.storage }}</dd></div>
                                </dl>
                            </section>
                        </div>

                        <div v-else-if="step.view === 'datatype-settings'" class="datatype-settings">
                            <ol><li v-for="instruction in step.instructions" :key="instruction">{{ instruction }}</li></ol>
                            <div class="type-card">
                                <label class="datatype-example">Beispielspalte
                                    <select v-model="datatypeExample">
                                        <option v-for="example in datatypeExamples" :key="example.name" :value="example">
                                            {{ example.label }}
                                        </option>
                                    </select>
                                </label>
                                <p>{{ datatypeExample.hint }}</p>
                                <pre class="sql-code" aria-label="SQL-Vorschau für den Datentyp" aria-live="polite"><code>{{ datatypeExampleSql }}</code></pre>
                                <dl>
                                    <div><dt>Beispielwert</dt><dd><code>{{ datatypeExample.value }}</code></dd></div>
                                    <div class="datatype-storage"><dt>Speicherbedarf</dt><dd>{{ datatypeExample.storage }}</dd></div>
                                </dl>
                            </div>
                        </div>

                        <div v-else-if="step.view === 'decimal'" class="decimal-stage">
                            <div><code>ersatzpreis_euro</code><strong class="type-label">DECIMAL(7,2)</strong></div>
                            <figure class="precision">
                                <figcaption>Höchstens 7 Ziffern insgesamt</figcaption>
                                <div class="digit-groups">
                                    <div><div class="digits" aria-hidden="true"><span v-for="index in 5" :key="index">9</span></div>
                                        <p>Bis zu 5 vor dem Komma</p></div>
                                    <span class="decimal-separator" aria-hidden="true">,</span>
                                    <div><div class="digits cents" aria-hidden="true"><span>9</span><span>9</span></div>
                                        <p>2 nach dem Komma</p></div>
                                </div>
                            </figure>
                            <dl class="decimal-examples">
                                <div><dt>Ersatzpreis</dt><dd>18,90 € <span aria-hidden="true">→</span> <code>18.90</code></dd></div>
                                <div><dt>Größter positiver Wert</dt><dd>99.999,99 € <span aria-hidden="true">→</span> <code>99999.99</code></dd></div>
                            </dl>
                        </div>

                        <DatabaseLabTable v-else-if="step.view === 'schema'" caption="Schema · buecher"
                            :columns="schemaColumns" :rows="schemaRows" />

                        <template v-else-if="step.view === 'records'">
                            <p class="scroll-hint scroll-hint--wide-table">Seitlich scrollen, um alle Spalten zu sehen.</p>
                            <DatabaseLabTable caption="buecher · Bücherbestand" :columns="bookColumns" :rows="books" wide />
                        </template>

                        <div v-else-if="step.view === 'shop-table-comparison'" class="type-grid">
                            <section class="type-card">
                                <h3>Eine Tabelle: Genre-Angaben doppelt</h3>
                                <DatabaseLabTable class="comparison-table" caption="buecher · Mit Genre-Angaben"
                                    :columns="step.combinedColumns" :rows="step.combinedRows" :highlight="step.combinedHighlight" />
                                <p><strong>Das ist Redundanz:</strong> „Abenteuer“ und seine Beschreibung stehen in beiden markierten Buchzeilen. Für eine Umbenennung musst du beide Zeilen ändern.</p>
                                <p><strong>Eine Zeile vergessen?</strong> Dann steht bei einem Buch schon „Abenteuer &amp; Reisen“, beim anderen noch „Abenteuer“. Dasselbe Genre hätte zwei Namen.</p>
                            </section>
                            <section class="type-card">
                                <h3>Zwei Tabellen: Genre-Angaben nur einmal</h3>
                                <DatabaseLabTable class="comparison-table comparison-table--genres" caption="genres"
                                    :columns="step.genreColumns" :rows="step.genres" :highlight="step.genreHighlight" />
                                <DatabaseLabTable class="comparison-table" caption="buecher · Zuordnung zum Genre"
                                    :columns="step.bookColumns" :rows="step.books" />
                                <p>In <code>genres</code> stehen Name und Beschreibung genau einmal. Beide Bücher verweisen mit <code>genre_id = {{ abenteuerGenre.id }}</code> auf diese Zeile. Beim Umbenennen änderst du nur diese eine Stelle.</p>
                            </section>
                        </div>

                        <div v-else-if="step.view === 'relation-introduction'" class="type-grid">
                            <section class="type-card">
                                <h3>Genres der Bibliothek</h3>
                                <DatabaseLabTable class="comparison-table" caption="genres"
                                    :columns="step.genreColumns" :rows="step.genres" :highlight="{ column: 'id' }" />
                            </section>
                            <section class="type-card">
                                <h3>Primärschlüssel</h3>
                                <p>Die ID <strong>{{ abenteuerGenre.id }}</strong> kennzeichnet „Abenteuer“. Die Spalte <code>id</code> ist der Primärschlüssel von <code>genres</code>.</p>
                            </section>
                        </div>

                        <div v-else-if="step.view === 'shop-relation'" class="relation-stage">
                            <figure v-if="step.cardinality" class="cardinality-map" aria-labelledby="cardinality-map-title">
                                <h3 id="cardinality-map-title" class="cardinality-map__title">Ein Genre, viele Bücher</h3>
                                <div class="cardinality-map__grid" aria-hidden="true">
                                    <span class="cardinality-map__side cardinality-map__side--genre">1-Seite · Genre</span>
                                    <span class="cardinality-map__side cardinality-map__side--books">n-Seite · Bücher</span>
                                    <div class="cardinality-map__genre"
                                        :style="{ gridRow: `2 / span ${step.books.length}` }">
                                        <strong>{{ abenteuerGenre.name }}</strong>
                                        <span class="cardinality-map__meta"><code>id</code> = {{ abenteuerGenre.id }}</span>
                                    </div>
                                    <div class="cardinality-map__links"
                                        :style="{ gridRow: `2 / span ${step.books.length}` }">
                                        <svg class="cardinality-map__svg" viewBox="0 0 100 100"
                                            preserveAspectRatio="none" aria-hidden="true" focusable="false">
                                            <path v-for="connection in cardinalityConnections" :key="connection.id"
                                                :d="connection.path" fill="none" vector-effect="non-scaling-stroke" />
                                        </svg>
                                    </div>
                                    <div v-for="(book, index) in step.books" :key="book.id" class="cardinality-map__book"
                                        :style="{ gridRow: index + 2 }">
                                        <strong>{{ book.titel }}</strong>
                                        <span class="cardinality-map__meta"><code>genre_id</code> = {{ book.genre_id }}</span>
                                    </div>
                                </div>
                                <ul class="cardinality-map__list">
                                    <li>
                                        1-Seite, Genre {{ abenteuerGenre.name }} (ID {{ abenteuerGenre.id }})
                                        <ul>
                                            <li v-for="book in step.books" :key="book.id">
                                                n-Seite, Buch {{ book.titel }} (genre_id {{ book.genre_id }})
                                            </li>
                                        </ul>
                                    </li>
                                </ul>
                                <figcaption class="cardinality-map__caption">
                                    Die Bücher gehören zu „{{ abenteuerGenre.name }}“, weil ihre <code>genre_id</code>
                                    mit der <code>id</code> des Genres übereinstimmt.
                                </figcaption>
                            </figure>
                            <DatabaseLabTable v-if="step.cardinality" caption="genres · 1-Seite"
                                :columns="step.genreColumns" :rows="step.genres" :highlight="step.genreHighlight" />
                            <DatabaseLabTable v-else caption="buecher"
                                :columns="step.bookColumns" :rows="step.books" :highlight="step.bookHighlight" />
                            <div v-if="step.cardinality" class="relation-arrow relation-cardinality" role="img"
                                aria-label="1 zu n: Jedes Buch verweist auf ein Genre">
                                <span aria-hidden="true">1</span>
                                <strong aria-hidden="true">←</strong>
                                <span aria-hidden="true">n</span>
                            </div>
                            <div v-else class="relation-arrow"><span>verweist auf</span><strong aria-hidden="true">→</strong></div>
                            <DatabaseLabTable v-if="step.cardinality" caption="buecher · n-Seite"
                                :columns="step.bookColumns" :rows="step.books" :highlight="step.bookHighlight" />
                            <DatabaseLabTable v-else caption="genres"
                                :columns="step.genreColumns" :rows="step.genres" :highlight="step.genreHighlight" />
                            <div class="relation-legend">
                                <p><code>genres.id</code><span>Primärschlüssel</span></p>
                                <p><code>buecher.genre_id</code><span>Fremdschlüssel</span></p>
                            </div>
                            <p v-if="step.cardinality" class="diagram-note">
                                Wird „Abenteuer“ umbenannt, verweist die <code>genre_id</code> der Bücher weiterhin auf das Genre <strong>{{ abenteuerGenre.id }}</strong>.
                            </p>
                            <p v-else class="diagram-note">
                                Die Buch-ID <strong>3</strong> kennzeichnet „Der geheime Garten“. Seine Genre-ID <strong>{{ abenteuerGenre.id }}</strong> verweist auf „Abenteuer“. Deshalb heißt <code>buecher.genre_id</code> Fremdschlüssel.
                            </p>
                        </div>

                        <div v-else-if="step.view === 'relation-directions'" class="type-grid">
                            <section class="type-card">
                                <h3>Zu welchem Genre gehört „Die Insel der Entdecker“?</h3>
                                <p><strong>1.</strong> Finde in <code>buecher</code> die Zeile „{{ step.exampleBook.titel }}“ (Buch-ID {{ step.exampleBook.id }}).</p>
                                <DatabaseLabTable class="comparison-table" caption="buecher · Gefundenes Buch"
                                    :columns="step.bookColumns" :rows="step.books" :highlight="step.bookHighlight" />
                                <p><strong>2.</strong> Der markierte Wert in <code>genre_id</code> lautet <strong>{{ step.exampleBook.genre_id }}</strong>. Suche diese {{ step.exampleBook.genre_id }} in <code>genres.id</code> (nicht in <code>buecher.id</code>).</p>
                                <DatabaseLabTable class="comparison-table comparison-table--genres" caption="genres · Passendes Genre"
                                    :columns="step.genreColumns" :rows="step.genres" :highlight="step.genreHighlight" />
                            </section>
                            <section class="type-card">
                                <h3>Welche Bücher gehören zum Genre „Abenteuer“?</h3>
                                <p>Beginne bei „{{ abenteuerGenre.name }}“ in <code>genres</code> (ID {{ abenteuerGenre.id }}). Prüfe alle Zeilen in <code>buecher</code> nach <code>genre_id = {{ abenteuerGenre.id }}</code>.</p>
                                <DatabaseLabTable caption="buecher · Alle fünf Bücher"
                                    :columns="step.bookColumns" :rows="step.allBooks" :match-ids="step.matchIds" />
                                <p><strong>Ergebnis:</strong> Zum Genre „{{ abenteuerGenre.name }}“ gehören {{ directionResultText }}.</p>
                            </section>
                        </div>

                        <div v-else-if="step.view === 'join-column-names'" class="type-grid">
                            <section class="type-card">
                                <h3>Der Punkt zeigt, aus welcher Tabelle die Spalte kommt</h3>
                                <p>Bei <code>buecher.titel</code> steht links vom Punkt die Tabelle <code>buecher</code> und rechts die Spalte <code>titel</code>.</p>
                                <dl>
                                    <div><dt><code>buecher.titel</code></dt><dd>Titel des Buchs, zum Beispiel „Der geheime Garten“</dd></div>
                                    <div><dt><code>genres.name</code></dt><dd>Name des Genres, zum Beispiel „Abenteuer“</dd></div>
                                </dl>
                            </section>
                            <section class="type-card">
                                <h3>AS benennt die Spalte im Ergebnis</h3>
                                <p>Ohne <code>AS</code> hieße die zweite Ausgabespalte nur <code>name</code>. <code>genres.name AS genre</code> gibt ihr die klarere Überschrift <strong>genre</strong>.</p>
                                <p>In der Tabelle <code>genres</code> heißt die Spalte weiterhin <code>name</code>. <code>AS</code> benennt sie nur im Ergebnis um.</p>
                            </section>
                        </div>

                        <template v-else-if="step.view === 'shop-join'">
                            <ol v-if="!step.genres" class="design-instructions join-instructions">
                                <li><code>FROM buecher</code> gibt an, aus welcher Tabelle wir starten.</li>
                                <li><code>JOIN genres</code> nimmt die Tabelle <code>genres</code> dazu.</li>
                                <li><code>ON buecher.genre_id = genres.id</code> verknüpft passende Zeilen. Beim „Geheimen Garten“ gilt <code>{{ abenteuerGenre.id }} = {{ abenteuerGenre.id }}</code>.</li>
                                <li><code>SELECT</code> wählt den Buchtitel und den Genre-Namen. <code>AS</code> benennt den Genre-Namen im Ergebnis als <code>genre</code>.</li>
                            </ol>
                            <pre class="sql-code" aria-label="SQL-Abfrage mit JOIN"><code><b>SELECT</b> buecher.titel,
       genres.name AS genre
<b>FROM</b> buecher
<b>JOIN</b> genres
  <b>ON</b> buecher.genre_id = genres.id<template v-if="joinGenre">
<b>WHERE</b> genres.name = '{{ joinGenre }}'</template>;</code></pre>
                            <div class="query-tables">
                                <DatabaseLabTable caption="Ergebnis der JOIN-Abfrage" :columns="step.columns" :rows="joinResults" />
                                <p v-if="step.genres && joinGenre === 'Abenteuer'" class="diagram-note" role="status">
                                    Gelöst. „Der geheime Garten“ und „Die Insel der Entdecker“ gehören zum Genre „Abenteuer“.
                                </p>
                            </div>
                        </template>

                        <div v-else-if="step.view === 'query-introduction'" class="type-grid">
                            <section class="type-card">
                                <h3>Passende Datensätze und gewünschte Spalten</h3>
                                <p>{{ step.detail }}</p>
                            </section>
                            <section class="type-card">
                                <h3>Beispiel Schulbibliothek</h3>
                                <p>{{ step.example }}</p>
                            </section>
                        </div>

                        <template v-else>
                            <pre v-if="isQuery" class="sql-code" aria-label="SQL-Abfrage"><code><b>SELECT</b> {{ selectList }}
 <b>FROM</b> buecher<template v-if="whereClause">
 <b>WHERE</b> {{ whereClause }}</template>;</code></pre>
                            <p v-if="!isFiltering || resultColumns === bookColumns"
                                class="scroll-hint scroll-hint--wide-table">Seitlich scrollen, um alle Spalten zu sehen.</p>
                            <div class="query-tables" :class="{ 'split-result': isFiltering && resultColumns !== bookColumns }">
                                <DatabaseLabTable :caption="isFiltering ? 'Quelle · Ausschnitt aus buecher' : 'buecher · Bücherbestand'"
                                    :columns="isFiltering ? overviewColumns : bookColumns" :rows="books"
                                    :match-ids="isFiltering ? matchIds : null" :wide="!isFiltering" />
                                <DatabaseLabTable v-if="isFiltering" :caption="`Ergebnis · ${results.length} von ${books.length} Datensätzen`"
                                    :columns="resultColumns" :rows="results" :wide="resultColumns === bookColumns" />
                            </div>
                        </template>
                    </div>

                    <div v-if="step.view === 'where-reference'" class="where-reference">
                        <table>
                            <caption>Operatoren und Bedingungen in WHERE</caption>
                            <thead>
                                <tr>
                                    <th scope="col">Operator</th>
                                    <th scope="col">Bedeutung</th>
                                    <th scope="col">Beispiel</th>
                                </tr>
                            </thead>
                            <tbody v-for="group in [
                                { title: 'Vergleichsoperatoren', items: step.comparisons },
                                { title: 'Weitere Bedingungen', items: step.predicates },
                            ]" :key="group.title">
                                <tr><th scope="rowgroup" colspan="3">{{ group.title }}</th></tr>
                                <tr v-for="item in group.items" :key="item.operator">
                                    <th scope="row"><code>{{ item.operator }}</code></th>
                                    <td>{{ item.meaning }}</td>
                                    <td><code>{{ item.example }}</code></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div v-else class="design-reference">
                    <div :key="animationRun" class="design-reference__content" :class="{ 'board-content--reveal': boardReveal }">
                        <div class="design-reference__block">
                            <h3>Namenskonventionen für Felder</h3>
                            <p>
                                Beginne klein. Schreibe mehrteilige Namen entweder ganz klein mit Unterstrichen
                                (<code>first_name</code>) oder beginne jedes Folgewort mit einem Großbuchstaben
                                (camelCase, z. B. <code>firstName</code>). Verwende keine Leerzeichen oder
                                Sonderzeichen. Der Unterstrich ist bei der ersten Schreibweise die Ausnahme.
                            </p>
                            <p>
                                Bleib in einer Tabelle und möglichst im ganzen Projekt bei derselben Schreibweise
                                und Sprache. Wähle Deutsch oder Englisch. Englisch ist international leichter verständlich.
                            </p>
                        </div>
                        <div class="design-reference__block">
                            <h3>Zusammengesetzte Angaben aufteilen</h3>
                            <p>Teile zusammengesetzte Angaben in elementare Felder auf. Speichere jeden Bestandteil in einer eigenen Spalte.</p>
                            <dl>
                                <div v-for="[label, fields] in step.fieldExamples" :key="label">
                                    <dt><strong>{{ label }}</strong></dt>
                                    <dd><span aria-hidden="true">→</span> {{ fields }}</dd>
                                </div>
                            </dl>
                        </div>
                    </div>
                </div>

                <footer class="lesson-actions">
                    <button type="button" class="quiet-action" :disabled="chapterIndex === 0 && stepIndex === 0" @click="move(-1)">Zurück</button>
                    <button type="button" class="primary" @click="move(1)">{{ nextLabel }}</button>
                </footer>
            </section>
            </Transition>
            </div>
        </div>
    </article>
</template>

<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { databaseLabPilot } from '@/routes/admin/teaching-tools'
import DatabaseLabTable from './DatabaseLabTable.vue'
import datatypesPdf from './datentypen-datenbanken.pdf?inline'
import fundamentalsPdf from './grundlagen-datenbanken.pdf?inline'
import joinPdf from './join-datenbanken.pdf?inline'
import relationsPdf from './beziehungen-datenbanken.pdf?inline'
import selectionQueryPdf from './selektionsabfragen-datenbanken.pdf?inline'
import tableDesignPdf from './tabellenentwurf-datenbanken.pdf?inline'
import { abenteuerGenre, bookColumns, bookGenres, books, booksWithGenreIds, chapters, datatypeExamples, designIntroduction } from './databaseLearningLabData'

const props = defineProps({
    animatePageChanges: Boolean,
    pilotAvailable: Boolean,
    standalone: Boolean,
    v4: Boolean,
    locationQuery: { type: Object, default: null },
})
const emit = defineEmits(['navigate'])

const designSections = [
    { slug: 'einfuehrung', title: 'Einführung', steps: [designIntroduction] },
    { slug: 'buecher', title: 'Bücher', nextLabel: 'Zu den Büchern', steps: chapters[1].steps },
]

const exampleBook = books[1]
const bookColumnsByKey = Object.fromEntries(bookColumns.map(column => [column.key, column]))
const genreNames = Object.fromEntries(bookGenres.map(genre => [genre.id, genre.name]))
const overviewColumns = ['id', 'titel', 'genre', 'seitenanzahl'].map(key => bookColumnsByKey[key])
const bookTableCaption = 'buecher · Ausschnitt aus dem Bücherbestand'
const searchColumns = [
    { key: 'id', heading: 'ID' },
    { key: 'exemplarnummer', heading: 'Exemplarnummer' },
    { key: 'titel', heading: 'Titel' },
    { key: 'genre', heading: 'Genre' },
    { key: 'verfuegbar', heading: 'Verfügbar' },
]
const searchRows = books.slice(0, 3).map(book => ({ ...book, verfuegbar: availabilityLabel(book) }))
const searchHighlight = { row: exampleBook.id, column: 'verfuegbar', wholeRow: true }
const keyColumns = overviewColumns.slice(0, 2)
const mappingColumns = ['id', 'exemplarnummer', 'titel'].map(key => bookColumnsByKey[key])
const loanItemColumns = [{ key: 'ausleihe_id' }, { key: 'buch_id' }]
const loanItems = [
    { id: '17-2', ausleihe_id: 17, buch_id: 2 },
    { id: '17-3', ausleihe_id: 17, buch_id: 3 },
    { id: '18-2', ausleihe_id: 18, buch_id: 2 },
]
const relationColumns = [...keyColumns, { key: 'genre_id' }]
const genreColumns = [{ key: 'id' }, { key: 'name' }]
const schemaColumns = [{ key: 'spalte' }, { key: 'datentyp' }, { key: 'regeln' }]
const schemaRows = bookColumns.map(column => ({
    id: column.key,
    spalte: column.key,
    datentyp: column.type,
    regeln: column.rule ?? '–',
}))
const relationBooks = booksWithGenreIds.slice(2)
const projectionOptions = [
    { value: 'all', label: 'Alle Spalten' },
    { value: 'details', label: 'Titel und Seitenzahl' },
    { value: 'names', label: 'Nur Titel' },
]
const pageComparisons = {
    '=': { label: 'gleich', matches: (value, limit) => value === limit },
    '<>': { label: 'ungleich', matches: (value, limit) => value !== limit },
    '<': { label: 'kleiner als', matches: (value, limit) => value < limit },
    '<=': { label: 'höchstens', matches: (value, limit) => value <= limit },
    '>': { label: 'größer als', matches: (value, limit) => value > limit },
    '>=': { label: 'mindestens', matches: (value, limit) => value >= limit },
}
const tableConcepts = [
    {
        label: 'Tabelle',
        definition: 'Alle Zeilen und Spalten zum Bücherbestand.',
        explanation: 'Eine Tabelle ordnet Daten zu einem Thema in Zeilen und Spalten. Hier steht jedes Buchexemplar in einer eigenen Zeile.',
        highlight: {},
    },
    {
        label: 'Datensatz',
        definition: 'Eine Zeile mit allen Angaben zu einem Buch.',
        explanation: 'Ein Datensatz ist eine Zeile mit den Angaben zu einem Buch. Die markierte Zeile zeigt ID, Titel, Genre und Seitenzahl des Exemplars mit der ID 2.',
        highlight: { row: exampleBook.id },
    },
    {
        label: 'Spalte',
        definition: 'Eine Angabe für jedes Buch, hier die Seitenzahl.',
        explanation: 'In einer Spalte steht für jedes Buch dieselbe Art von Angabe. In „seitenanzahl“ stehen die Seitenzahlen aller Bücher.',
        highlight: { column: 'seitenanzahl' },
    },
    {
        label: 'Feld',
        definition: `Eine einzelne Zelle. Der Feldwert ist hier ${exampleBook.seitenanzahl}.`,
        explanation: 'Ein Feld ist eine einzelne Zelle am Schnittpunkt einer Zeile und einer Spalte. '
            + `Für das Buch mit der ID ${exampleBook.id} steht in „seitenanzahl“ der Wert ${exampleBook.seitenanzahl}.`,
        highlight: { row: exampleBook.id, column: 'seitenanzahl' },
    },
]

const initialLocation = resolveLessonLocation(props.locationQuery)
const chapterIndex = ref(initialLocation.chapter)
const designSectionIndex = ref(initialLocation.section)
const stepIndex = ref(initialLocation.step)
const animationRun = ref(0)
const boardReveal = ref(true)
const stepHeading = ref(null)
const searched = ref(false)
const concept = ref(null)
const relationBook = ref(relationBooks[0])
const genre = ref('Abenteuer')
const whereConnector = ref('AND')
const wherePageOperator = ref('<=')
const wherePageCount = ref('')
const projection = ref('details')
const joinGenreFilter = ref('')
const datatypeExample = ref(datatypeExamples[0])
const datatypeExampleSql = computed(() => {
    const { name, type } = datatypeExample.value
    return `CREATE TABLE buecher (\n    ${name} ${type}\n);`
})

const chapterPdfs = {
    grundlagen: { href: fundamentalsPdf, download: 'grundlagen-datenbanken.pdf', label: 'Grundlagen als PDF' },
    tabellenentwurf: { href: tableDesignPdf, download: 'tabellenentwurf-datenbanken.pdf', label: 'Tabellenentwurf als PDF' },
    datentypen: { href: datatypesPdf, download: 'datentypen-datenbanken.pdf', label: 'Datentypen als PDF' },
    selektionsabfragen: { href: selectionQueryPdf, download: 'selektionsabfragen-datenbanken.pdf', label: 'Selektionsabfragen als PDF' },
    beziehungen: { href: relationsPdf, download: 'beziehungen-datenbanken.pdf', label: 'Beziehungen als PDF' },
    join: { href: joinPdf, download: 'join-datenbanken.pdf', label: 'JOIN als PDF' },
}
const chapterPdf = computed(() => chapterPdfs[chapters[chapterIndex.value].slug])

const isDesign = computed(() => chapterIndex.value === 1)
const steps = computed(() => isDesign.value ? designSections[designSectionIndex.value].steps : chapters[chapterIndex.value].steps)
const step = computed(() => steps.value[stepIndex.value])
const usesExampleLayout = computed(() => (isDesign.value && step.value.view !== 'design-introduction')
    || ['datentypen', 'selektionsabfragen', 'beziehungen'].includes(chapters[chapterIndex.value].slug))
const pageKey = computed(() => `${chapterIndex.value}:${isDesign.value ? designSectionIndex.value : 0}:${stepIndex.value}`)
const nextChapter = computed(() => chapters[chapterIndex.value + 1])
const nextDesignSection = computed(() => isDesign.value ? designSections[designSectionIndex.value + 1] : undefined)
const nextLabel = computed(() => {
    if (stepIndex.value < steps.value.length - 1) return 'Weiter'
    return nextDesignSection.value?.nextLabel ?? nextChapter.value?.nextLabel ?? 'Von vorne beginnen'
})
const isQuery = computed(() => ['from', 'where', 'select'].includes(step.value.view))
const isSelecting = computed(() => step.value.view === 'select')
const isFiltering = computed(() => step.value.view === 'where')
const wherePageCountInvalid = computed(() => wherePageCount.value !== ''
    && (!Number.isSafeInteger(wherePageCount.value) || wherePageCount.value < 0))
const filterConnector = computed(() => whereConnector.value === 'OR' ? 'OR' : 'AND')
const resultColumns = computed(() => {
    if (projection.value === 'all') return bookColumns
    if (projection.value === 'names') return [bookColumnsByKey.titel]
    return [bookColumnsByKey.titel, bookColumnsByKey.seitenanzahl]
})
const selectList = computed(() => resultColumns.value === bookColumns
    ? '*' : resultColumns.value.map(column => column.key).join(', '))
const filterConditions = computed(() => {
    if (!isFiltering.value) return []

    const genreName = genre.value
    const conditions = []
    if (genreName) {
        conditions.push({ sql: `genre = '${genreName}'`, matches: book => book.genre === genreName })
    }
    if (wherePageCount.value !== '' && !wherePageCountInvalid.value) {
        const operator = wherePageOperator.value
        const limit = wherePageCount.value
        conditions.push({
            sql: `seitenanzahl ${operator} ${limit}`,
            matches: book => pageComparisons[operator].matches(book.seitenanzahl, limit),
        })
    }
    return conditions
})
const whereClause = computed(() => filterConditions.value.map(condition => condition.sql).join(` ${filterConnector.value} `))
const results = computed(() => {
    const conditions = filterConditions.value
    if (!conditions.length) return books

    return books.filter(book => filterConnector.value === 'OR'
        ? conditions.some(condition => condition.matches(book))
        : conditions.every(condition => condition.matches(book)))
})
const matchIds = computed(() => results.value.map(book => book.id))
const directionResultText = computed(() => (step.value.matchingBooks ?? [])
    .map(book => `„${book.titel}“ (Buch-ID ${book.id})`)
    .join(' und '))
const joinGenre = computed(() => step.value.genres ? joinGenreFilter.value : '')
const joinResults = computed(() => joinGenre.value
    ? step.value.rows.filter(book => book.genre === joinGenre.value)
    : step.value.rows)
const cardinalityConnections = computed(() => {
    const { books: genreBooks = [] } = step.value
    if (!genreBooks.length) return []

    return genreBooks.map((book, index) => {
        const targetY = ((index + 0.5) / genreBooks.length * 100).toFixed(2)
        return {
            id: book.id,
            path: `M 0 50 C 40 50, 60 ${targetY}, 100 ${targetY}`,
        }
    })
})

function availabilityLabel(book) {
    return book.verfuegbar ? 'Ja' : 'Nein'
}

watch(() => props.locationQuery, (query) => {
    if (!query) return

    const location = resolveLessonLocation(query)
    if (location.chapter === chapterIndex.value && location.step === stepIndex.value
        && (!isDesign.value || location.section === designSectionIndex.value)) return

    showStep(location.chapter, location.step, location.section)
})

function resolveLessonLocation(query) {
    const chapter = Math.max(0, chapters.findIndex(item => item.slug === query?.chapter))
    const section = chapter === 1 ? Math.max(0, designSections.findIndex(item => item.slug === query?.section)) : 0
    const steps = chapter === 1 ? designSections[section].steps : chapters[chapter].steps
    const stepSlug = chapters[chapter].slug === 'selektionsabfragen' && query?.step === 'sql-ausprobieren' ? 'where' : query?.step
    const step = Math.max(0, steps.findIndex(item => item.slug === stepSlug))

    return { chapter, section, step }
}

function replay() {
    boardReveal.value = true
    animationRun.value++
}

function goToStep(chapter, index, section = designSectionIndex.value) {
    showStep(chapter, index, section)
    if (!props.locationQuery) return

    const designSection = chapter === 1 ? designSections[section] : null
    emit('navigate', {
        chapter: chapters[chapter].slug,
        section: designSection?.slug,
        step: (designSection?.steps ?? chapters[chapter].steps)[index].slug,
    })
}

async function showStep(chapter, index, section) {
    chapterIndex.value = chapter
    if (chapter === 1) designSectionIndex.value = section
    stepIndex.value = index
    if (step.value.view === 'structure') concept.value = null
    boardReveal.value = !props.animatePageChanges
    animationRun.value++
    await nextTick()
    if (!stepHeading.value?.closest('[inert]')) stepHeading.value?.focus()
}

function finishLessonEntrance(lesson) {
    lesson.inert = false
    stepHeading.value?.focus()
}

function goToDesignSection(section, index = 0) {
    return goToStep(1, index, section)
}

function goToChapter(chapter) {
    return chapter === 1 ? goToDesignSection(0) : goToStep(chapter, 0)
}

function move(direction) {
    const next = stepIndex.value + direction
    if (next < 0) {
        if (isDesign.value && designSectionIndex.value > 0) {
            const previousSection = designSectionIndex.value - 1
            return goToDesignSection(previousSection, designSections[previousSection].steps.length - 1)
        }
        const previousIndex = chapterIndex.value - 1
        const previous = chapters[previousIndex]
        if (!previous) return
        if (previousIndex === 1) return goToDesignSection(designSections.length - 1, designSections.at(-1).steps.length - 1)
        return goToStep(previousIndex, previous.steps.length - 1)
    }
    if (next < steps.value.length) return goToStep(chapterIndex.value, next)
    if (nextDesignSection.value) return goToDesignSection(designSectionIndex.value + 1)
    if (nextChapter.value) return goToChapter(chapterIndex.value + 1)

    designSectionIndex.value = 0
    searched.value = false
    relationBook.value = relationBooks[0]
    genre.value = 'Abenteuer'
    whereConnector.value = 'AND'
    wherePageOperator.value = '<='
    wherePageCount.value = ''
    projection.value = 'details'
    joinGenreFilter.value = ''
    datatypeExample.value = datatypeExamples[0]
    return goToStep(0, 0)
}
</script>

<style scoped>
.database-lab {
    --ink: #193247;
    --muted: #4a6374;
    --line: #cddbe4;
    --accent: #006b70;
    --active: #e0f3f0;
    --mono: 'Cascadia Code', Consolas, monospace;
    width: min(100%, 1376px);
    margin-inline: auto;
    padding: clamp(14px, 2.4vw, 32px);
    border: 1px solid var(--line);
    border-radius: 20px;
    background: #f5f8fa;
    color: var(--ink);
    font: 1rem/1.5 'Segoe UI', sans-serif;
}
.database-lab :is(h1, h2, h3, p, pre, figure, dl, dd, ol) { margin: 0; }
.database-lab code { font-family: var(--mono); font-variant-ligatures: none; }
.database-lab button { cursor: pointer; }
.database-lab button:disabled { cursor: default; opacity: .46; }
.database-lab :is(button, input, select, h2):focus-visible {
    outline: 2px solid #087c88;
    outline-offset: 3px;
}
.lab-header { display: flex; flex-wrap: wrap; align-items: flex-start; justify-content: space-between; gap: 12px; margin-bottom: 20px; }
.lab-header h1 { font-size: clamp(1.95rem, 3.9vw, 3.45rem); line-height: 1.07; letter-spacing: -.05em; font-weight: 780; }
.lab-header p { padding-top: 5px; color: var(--muted); }
.lab-chapters { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 6px; margin-bottom: 14px; }
.lab-chapters button, .step-nav button {
    display: flex;
    align-items: center;
    gap: 8px;
    min-width: 0;
    min-height: 44px;
    text-align: left;
    line-height: 1.2;
    color: var(--ink);
    background: white;
}
.lab-chapters button { border: 1px solid var(--line); border-radius: 8px; padding: 8px 11px; font-weight: 700; }
.lab-chapters span, .step-nav__number {
    display: grid;
    flex: 0 0 23px;
    place-items: center;
    height: 23px;
    border: 1px solid currentColor;
    border-radius: 5px;
    font-size: .72rem;
    font-variant-numeric: tabular-nums;
}
.lab-chapters button[aria-current] { color: white; border-color: var(--accent); background: var(--accent); }
.design-examples { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 14px; }
.pilot-link { display: inline-flex; align-items: center; margin-inline-start: auto; text-decoration: none; }
.pdf-download { display: inline-flex; align-items: center; text-decoration: none; }
.lab-chapters button:not([aria-current]):hover, .step-nav button:hover { background: #eaf2f7; }
.lab-layout { display: grid; grid-template-columns: minmax(0, 1fr); gap: 14px; }
.step-nav {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 4px 10px;
    padding: 9px;
    border: 1px solid var(--line);
    border-radius: 10px;
    background: white;
}
.step-nav p { padding: 3px 7px; color: var(--muted); font-size: .8rem; font-weight: 700; }
.step-nav ol { display: flex; flex: 1 1 26rem; flex-wrap: wrap; gap: 4px 6px; min-width: 0; padding: 0; list-style: none; }
.step-nav li { flex: none; max-inline-size: 100%; }
.step-nav button {
    display: grid;
    grid-template-columns: 23px auto;
    inline-size: max-content;
    max-inline-size: 100%;
    padding: 5px 7px;
    border: 1px solid transparent;
    border-radius: 6px;
    font-size: .85rem;
    font-weight: 650;
}
.step-nav__label {
    min-width: 0;
    white-space: normal;
    overflow-wrap: normal;
    word-break: normal;
}
.step-nav button[aria-current] { background: var(--active); border-color: #9dcac5; color: #155654; }
.lesson-stage { min-width: 0; overflow: clip; container: lab-lesson / inline-size; }
.lesson { min-width: 0; padding: clamp(12px, 2.2vw, 26px); border: 1px solid var(--line); border-radius: 13px; background: white; }
.lesson-header { padding-bottom: 14px; }
.lesson-header h2 {
    scroll-margin-top: 65px;
    font-size: clamp(1.35rem, 2.6vw, 2.05rem);
    font-weight: 760;
    line-height: 1.13;
    letter-spacing: -.025em;
}
.lesson-header p { padding-top: 6px; max-width: 66ch; color: var(--muted); }
.lesson-header p + p { padding-top: 12px; }
.lesson-header ul { margin: 4px 0 0; padding-inline-start: 1.35em; list-style: disc; color: var(--muted); }
.where-logic { margin-top: 16px; }
.where-logic h3 { font-size: 1.05rem; font-weight: 730; }
.where-logic dl { display: grid; gap: 10px; margin-block: 8px; }
.where-logic dt { color: var(--accent); font-weight: 750; }
.where-logic dd, .where-logic > p { color: var(--muted); font-size: .88rem; }
.where-expression {
    display: block;
    margin-top: 4px;
    padding: 5px 8px;
    border-radius: 5px;
    background: #e9f1f8;
    color: var(--ink);
    overflow-wrap: anywhere;
}
.lesson--split-cards .lesson-header {
    margin-bottom: 14px;
    padding: clamp(14px, 1.5vw, 22px);
    border: 1px solid var(--line);
    border-radius: 10px;
    background: #f5f8fa;
}
.lab-board { min-width: 0; border: 1px solid #afc5d2; border-radius: 10px; background: #f4f8fa; container-type: inline-size; }
.lab-board--plain { border: 0; border-radius: 0; background: transparent; }
.lab-board--plain > .board-content { padding: 0; }
.lab-board--plain > .query-controls { padding: 0; margin-bottom: 10px; }
.board-toolbar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 6px;
    min-height: 54px;
    padding: 4px clamp(8px, 1.7vw, 15px);
    border-radius: 9px 9px 0 0;
    background: #19384e;
    color: white;
    font-weight: 750;
}
.board-content { padding: clamp(9px, 2vw, 17px); }
@media (prefers-reduced-motion: no-preference) {
    .board-content--reveal { animation: reveal-board 250ms ease-out both; }
}
.lesson-roll-enter-active,
.lesson-roll-leave-active {
    animation: lesson-roll-open var(--lesson-roll-duration) var(--lesson-roll-easing) both;
}
.lesson-roll-enter-active {
    --lesson-roll-duration: calc(500ms / 1.69);
    --lesson-roll-easing: cubic-bezier(.22, .58, .36, 1);
}
.lesson-roll-leave-active {
    --lesson-roll-duration: calc(450ms / 1.69);
    --lesson-roll-easing: cubic-bezier(.28, .28, .66, .92);
    animation-direction: reverse;
}
@keyframes lesson-roll-open {
    from { clip-path: inset(0 0 100% 0); transform: translateY(clamp(-62px, -7vh, -38px)); }
    to { clip-path: inset(0); transform: translateY(0); }
}
@keyframes reveal-board {
    from { opacity: .55; transform: translateY(3px); }
    to { opacity: 1; transform: translateY(0); }
}
.control-bar { display: flex; flex-wrap: wrap; gap: 6px; padding: 10px clamp(9px, 2vw, 17px) 0; }
.query-controls { gap: 7px 12px; }
.query-controls label { display: grid; gap: 3px; max-width: 100%; font-size: .81rem; font-weight: 700; }
.query-controls :is(select, input) {
    min-width: 0;
    min-height: 44px;
    padding: 5px 8px;
    appearance: auto;
    border: 1px solid #9db4c4;
    border-radius: 7px;
    background: white;
    color: var(--ink);
}
.query-controls input { inline-size: 8rem; }
.query-input-error { flex-basis: 100%; color: #983a32; font-size: .88rem; }
.toggle, .primary, .quiet-action {
    max-width: 100%;
    min-height: 44px;
    padding: 6px 11px;
    border: 1px solid #aebfcb;
    border-radius: 7px;
    background: white;
    color: var(--ink);
    font-size: .87rem;
    font-weight: 690;
    line-height: 1.25;
}
.toggle:hover, .quiet-action:not(:disabled):hover { background: #edf4f8; }
.toggle[aria-pressed='true'] { background: var(--active); border-color: var(--accent); color: #075454; box-shadow: inset 0 0 0 1px var(--accent); }
.primary { background: var(--accent); border-color: var(--accent); color: white; }
.primary:not(:disabled):hover { background: #05535b; }
.search-demo { background: white; border: 1px solid var(--line); border-radius: 9px; }
.search-flow, .search-line, .search-result {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 7px 14px;
    padding: 12px clamp(10px, 1.6vw, 17px);
}
.search-flow { border-bottom: 1px solid var(--line); color: #36586e; background: #eaf2f6; border-radius: 8px 8px 0 0; font-size: .85rem; font-weight: 700; }
.search-flow span[aria-hidden], .mapping-arrow, .relation-arrow { color: var(--accent); }
.search-line { justify-content: space-between; gap: 9px; }
.search-line strong { font-size: clamp(.95rem, 2vw, 1.24rem); }
.search-result { border-top: 1px solid #abd1c8; border-radius: 0 0 8px 8px; background: var(--active); }
.search-result:empty { padding: 0; border: 0; }
.search-demo > .table-region { margin: 0 clamp(10px, 1.6vw, 17px) 12px; }
.concept-description { display: flex; align-items: baseline; flex-wrap: wrap; gap: 2px 9px; padding: 0 0 10px; }
.concept-description strong { color: var(--accent); }
.concept-description span, .diagram-note { color: var(--muted); font-size: .9rem; }
.lesson-header .concept-explanation h3 { margin-top: 16px; color: var(--accent); font-size: 1.15rem; }
.marked-table { outline: 2px solid var(--accent); outline-offset: 1px; }
.mapping-stage, .relation-stage {
    display: grid;
    grid-template-columns: minmax(0, .9fr) auto minmax(0, 1.1fr);
    align-items: center;
    gap: 8px 12px;
}
.equipment-label {
    display: grid;
    justify-items: start;
    border: 1px dashed #829fad;
    border-radius: 5px;
    padding: 10px;
    background: #edf5f5;
    line-height: 1.4;
}
.equipment-label p, .equipment-label span { color: var(--muted); font-size: .83rem; }
.equipment-label strong { margin-block: 4px; font-size: 1.1rem; }
.mapping-arrow { font-size: 1.5rem; }
.mapping-note { grid-column: 1 / -1; overflow-wrap: anywhere; }
.relation-arrow { display: grid; justify-items: center; font-size: .77rem; font-weight: 700; }
.relation-arrow strong { font: 700 1.6rem/1 'Segoe UI', sans-serif; }
.relation-cardinality { display: flex; align-items: center; gap: 5px; color: var(--accent); }
.cardinality-map {
    grid-column: 1 / -1;
    justify-self: center;
    min-width: 0;
    width: min(100%, 44rem);
    padding: clamp(12px, 2vw, 18px);
    border: 1px solid var(--line);
    border-radius: 10px;
    background: white;
}
.cardinality-map__title { color: var(--accent); font-size: 1rem; font-weight: 730; line-height: 1.3; }
.cardinality-map__grid {
    display: grid;
    grid-template-columns: minmax(0, 1fr) clamp(2rem, 12%, 4.5rem) minmax(0, 1.15fr);
    grid-template-rows: auto;
    grid-auto-rows: 1fr;
    margin-top: 10px;
}
.cardinality-map__side {
    padding-bottom: 8px;
    color: var(--accent);
    font-size: .8rem;
    font-weight: 750;
    line-height: 1.3;
    text-align: center;
    overflow-wrap: anywhere;
}
.cardinality-map__side--genre { grid-column: 1; grid-row: 1; }
.cardinality-map__side--books { grid-column: 3; grid-row: 1; }
.cardinality-map__genre, .cardinality-map__book {
    position: relative;
    z-index: 1;
    min-width: 0;
    align-self: center;
    display: grid;
    justify-items: center;
    gap: 3px;
    padding: 9px 12px;
    border-radius: 16px;
    text-align: center;
    line-height: 1.25;
    overflow-wrap: anywhere;
}
.cardinality-map__genre {
    grid-column: 1;
    border: 1.5px solid #8dbdb9;
    background: var(--active);
    color: #075454;
}
.cardinality-map__book {
    grid-column: 3;
    margin-block: 5px;
    border: 1px solid #b7cbd8;
    background: #f4f8fa;
    color: var(--ink);
}
.cardinality-map__genre strong { font-size: .96rem; font-weight: 750; }
.cardinality-map__book strong { font-size: .9rem; font-weight: 680; }
.cardinality-map__meta { font-size: .79rem; font-weight: 650; }
.cardinality-map__genre .cardinality-map__meta { color: var(--accent); }
.cardinality-map__book .cardinality-map__meta { color: var(--muted); }
.cardinality-map__links {
    position: relative;
    grid-column: 2;
    min-width: 0;
    align-self: stretch;
}
.cardinality-map__svg {
    position: absolute;
    inset: 0;
    display: block;
    width: 100%;
    height: 100%;
}
.cardinality-map__svg path { stroke: var(--accent); stroke-width: 2; stroke-linecap: round; }
.cardinality-map__caption { margin-top: 12px; color: var(--muted); font-size: .88rem; line-height: 1.45; }
.cardinality-map__list {
    position: absolute;
    width: 1px;
    height: 1px;
    padding: 0;
    margin: -1px;
    overflow: hidden;
    clip: rect(0, 0, 0, 0);
    clip-path: inset(50%);
    white-space: nowrap;
    border: 0;
}
.relation-legend, .relation-stage > p { grid-column: 1 / -1; }
.relation-legend { display: flex; flex-wrap: wrap; gap: 5px 12px; }
.relation-legend p { display: grid; font-size: .85rem; padding: 4px 8px; border-inline-start: 2px solid #aa731c; background: #fff3d8; }
.relation-legend span { color: #654d1e; font-size: .79rem; }
.relation-sketch {
    padding: clamp(12px, 2vw, 20px);
    border: 1px solid var(--line);
    border-radius: 9px;
    background: white;
}
.relation-sketch__grid {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(2.25rem, 4rem) minmax(0, 1fr);
    grid-template-rows: auto repeat(3, minmax(3.25rem, auto));
    align-items: center;
    gap: 10px 6px;
}
.relation-sketch__heading { color: var(--accent); font-weight: 750; overflow-wrap: anywhere; }
.relation-sketch__heading--books { grid-column: 1; grid-row: 1; }
.relation-sketch__heading--genres { grid-column: 3; grid-row: 1; }
.relation-sketch__book, .relation-sketch__genre {
    min-width: 0;
    height: 100%;
    padding: 8px 10px;
    border: 1px solid #b7cbd8;
    border-radius: 7px;
    background: #f4f8fa;
    box-sizing: border-box;
    font-weight: 650;
    overflow-wrap: anywhere;
}
.relation-sketch__book { grid-column: 1; display: flex; align-items: center; }
.relation-sketch__genre {
    grid-column: 3;
    display: flex;
    align-items: center;
    justify-content: center;
    border-color: #8dbdb9;
    background: var(--active);
    color: #075454;
    text-align: center;
}
.relation-sketch__genre--shared { grid-row: 2 / span 2; }
.relation-sketch__genre--single { grid-row: 4; }
.relation-sketch__arrow {
    position: relative;
    grid-column: 2;
    height: 2px;
    margin-inline: 4px 10px;
    background: var(--accent);
}
.relation-sketch__arrow::after {
    content: '';
    position: absolute;
    right: -1px;
    top: 50%;
    width: 9px;
    height: 9px;
    border-top: 2px solid var(--accent);
    border-right: 2px solid var(--accent);
    transform: translateY(-50%) rotate(45deg);
}
.relation-sketch figcaption { margin-top: 12px; color: var(--muted); font-size: .92rem; line-height: 1.45; }
.board-content > .diagram-note { margin-top: 8px; }
.type-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
.comparison-table { width: 100%; }
.comparison-table :deep(table) { table-layout: fixed; }
.comparison-table--genres :deep(th:first-child) { width: 3rem; }
.type-grid .key-note { margin-top: 6px; color: var(--muted); font-size: .88rem; overflow-wrap: anywhere; }
.type-card, .decimal-stage {
    min-width: 0;
    display: grid;
    justify-items: start;
    align-content: start;
    gap: 7px;
    padding: 12px;
    border: 1px solid var(--line);
    border-radius: 8px;
    background: white;
}
.type-card h3 { font-size: 1rem; font-weight: 730; }
.type-card h3 code { display: block; color: var(--muted); font-size: .85rem; }
.type-label {
    display: inline-block;
    border-radius: 4px;
    padding: 3px 6px;
    background: var(--active);
    color: #075454;
    font: 700 .88rem var(--mono);
}
.type-card p, .type-card dt, .decimal-examples dt { color: var(--muted); font-size: .88rem; }
.type-card dl div, .decimal-examples div { display: flex; flex-wrap: wrap; align-items: baseline; gap: 4px 9px; }
.type-card dd code, .decimal-examples code { padding: 2px 5px; background: #e9f1f8; border-radius: 3px; }
.type-card dd { min-width: 0; overflow-wrap: anywhere; }
.type-card dl .datatype-storage { display: grid; gap: 2px; margin-top: 8px; }
.datatype-storage dt { font-weight: 720; }
.datatype-settings { display: grid; gap: 14px; }
.datatype-settings ol, .design-instructions { display: grid; gap: 8px; padding-inline-start: 1.4rem; }
.design-instructions { color: var(--muted); font-size: .88rem; }
.database-lab .join-instructions { margin-bottom: 10px; }
.design-instructions .design-instruction-note { margin-top: 6px; }
.lesson--design-intro .lesson-header > p { max-width: none; }
.design-intro-steps { margin-bottom: 14px; }
.design-intro-steps h3, .design-reference h3 { color: var(--accent); font-size: 1.05rem; font-weight: 730; line-height: 1.3; }
.design-intro-steps .design-instructions { margin-top: 10px; gap: 10px; font-size: .95rem; line-height: 1.55; }
.design-intro-steps, .design-reference {
    min-width: 0;
    padding: clamp(14px, 1.5vw, 22px);
    border: 1px solid var(--line);
    border-radius: 10px;
    background: #f5f8fa;
}
.design-reference { display: flex; flex-direction: column; }
.design-reference__content { min-width: 0; display: grid; gap: 16px; }
.design-reference__block { min-width: 0; display: grid; justify-items: start; gap: 9px; }
.design-reference__block + .design-reference__block { padding-top: 16px; border-top: 1px solid var(--line); }
.design-reference p, .design-reference dt, .design-reference dd { color: var(--muted); font-size: .95rem; line-height: 1.55; }
.design-reference code { overflow-wrap: anywhere; }
.design-reference dl { display: grid; gap: 8px; }
.design-reference dl > div { display: flex; flex-wrap: wrap; align-items: baseline; gap: 4px 9px; }
.design-reference dd { min-width: 0; overflow-wrap: anywhere; }
.datatype-example { display: grid; gap: 4px; max-width: 100%; font-weight: 650; }
.datatype-example select { min-height: 44px; max-width: 100%; padding-inline: 8px; border: 1px solid var(--line); border-radius: 6px; }
.datatype-settings .sql-code { max-width: 100%; }
.decimal-stage > div:first-child { display: flex; flex-wrap: wrap; align-items: center; gap: 5px 9px; }
.precision { max-width: 100%; }
.precision figcaption { margin-top: 4px; font-weight: 720; font-size: .88rem; }
.digit-groups { display: flex; align-items: start; gap: 3px; padding-block: 5px; }
.digits { display: flex; gap: 2px; }
.digits span {
    display: grid;
    place-items: center;
    width: clamp(19px, 3.5vw, 38px);
    aspect-ratio: 1;
    border: 1px solid #a7bfd1;
    border-radius: 4px;
    background: #e5eff8;
    font: 720 .9rem var(--mono);
}
.digits.cents span { background: var(--active); border-color: #8dbdb9; }
.digit-groups p { max-width: 13ch; padding-top: 3px; color: var(--muted); font-size: .76rem; line-height: 1.25; }
.decimal-separator { align-self: start; font-size: 1.1rem; }
.decimal-examples { display: grid; gap: 5px; }
.sql-code {
    padding: 9px 11px;
    border-radius: 7px;
    background: #162f41;
    color: #f0f7fb;
    font: .9rem/1.5 var(--mono);
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}
.sql-code b { color: #9fe3d6; }
.query-tables { display: grid; gap: 10px; }
.selection-preview {
    display: grid;
    gap: 10px;
    min-width: 0;
    padding: 10px;
    border: 1px solid var(--line);
    border-radius: 9px;
    background: #eaf2f6;
}
.selection-preview .query-controls { padding: 0; }
.selection-preview__output { display: grid; gap: 7px; min-width: 0; }
.where-reference {
    margin-top: 14px;
    border: 1px solid var(--line);
    border-radius: 9px;
    overflow: hidden;
    background: white;
}
.where-reference table { width: 100%; table-layout: fixed; border-collapse: collapse; text-align: left; font-size: .87rem; }
.where-reference caption { padding: 8px 10px; text-align: left; font-weight: 730; }
.where-reference :is(th, td) { padding: 5px clamp(4px, .7vw, 10px); border-top: 1px solid var(--line); vertical-align: top; overflow-wrap: anywhere; }
.where-reference thead th { background: #e9f0f4; }
.where-reference thead th:first-child { width: 23%; }
.where-reference thead th:nth-child(2) { width: 42%; }
.where-reference th[scope='rowgroup'] { background: #f5f8fa; color: var(--accent); }
.sql-code + .query-tables, .scroll-hint + .query-tables { margin-top: 8px; }
.scroll-hint { display: none; color: var(--muted); padding-top: 6px; font-size: .8rem; }
.lesson-actions { display: flex; justify-content: space-between; gap: 7px; padding-top: 14px; }

@container lab-lesson (min-width: 1120px) {
    .lesson--split-cards, .lesson--example-cards {
        display: grid;
        grid-template-columns: clamp(17rem, 27%, 24rem) minmax(0, 1fr);
        align-items: stretch;
        column-gap: clamp(20px, 2vw, 36px);
    }
    .lesson--split-cards .lesson-header { margin-bottom: 0; }
    .lesson--split-cards .lesson-actions,
    .lesson--example-cards .lesson-actions { grid-column: 1 / -1; }
    .lesson--example-cards .lesson-header {
        padding: clamp(14px, 1.5vw, 22px);
        border: 1px solid var(--line);
        border-radius: 10px;
        background: #f5f8fa;
    }
    .lesson--example-cards .lab-board {
        padding: clamp(9px, 2vw, 17px);
        border: 1px solid #afc5d2;
        border-radius: 10px;
        background: #f4f8fa;
    }
    .lesson--example-cards .mapping-stage { grid-template-columns: minmax(0, 17rem) auto minmax(0, 1fr); }
}

@container lab-lesson (min-width: 900px) {
    .lesson--design-intro {
        display: grid;
        grid-template-columns: minmax(0, 1.1fr) minmax(0, .9fr);
        align-items: stretch;
        column-gap: clamp(20px, 2vw, 36px);
    }
    .lesson--design-intro .design-intro-steps { margin-bottom: 0; }
    .lesson--design-intro :is(.lesson-header, .lesson-actions) { grid-column: 1 / -1; }
}

@container (max-width: 650px) {
    .scroll-hint { display: block; }
}
@container (max-width: 54rem) {
    .scroll-hint--wide-table { display: block; }
}
@container (min-width: 730px) {
    .split-result { grid-template-columns: minmax(0, 1.55fr) minmax(0, 1fr); align-items: start; }
}
@container (max-width: 550px) {
    .mapping-stage, .relation-stage, .type-grid { grid-template-columns: minmax(0, 1fr); }
    .relation-arrow, .mapping-arrow { justify-self: center; }
    .relation-arrow strong, .mapping-arrow { transform: rotate(90deg); }
    .relation-cardinality { flex-direction: column; }
}
@container (max-width: 380px) {
    .cardinality-map__grid { grid-template-columns: minmax(0, 1fr) clamp(1.5rem, 9%, 2.5rem) minmax(0, 1.15fr); }
    .cardinality-map__genre, .cardinality-map__book { padding: 7px 8px; border-radius: 13px; }
    .cardinality-map__genre strong { font-size: .88rem; }
    .cardinality-map__book strong { font-size: .84rem; }
    .cardinality-map__meta { font-size: .74rem; }
    .cardinality-map__side { font-size: .73rem; }
}
@container (max-width: 420px) {
    .search-demo :deep(table) { table-layout: fixed; }
    .search-demo :deep(th:first-child) { width: 16%; }
    .search-demo :deep(td) { font-size: .82rem; }
}
@media (max-width: 760px) {
    .lab-chapters { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .lab-layout { gap: 10px; }
}
@media (max-width: 550px) {
    .lab-chapters { grid-template-columns: minmax(0, 1fr); }
    .lab-header { margin-bottom: 9px; }
    .lesson-header :is(p, ul) { font-size: .92rem; }
    .search-flow { gap: 3px 7px; }
}
</style>
