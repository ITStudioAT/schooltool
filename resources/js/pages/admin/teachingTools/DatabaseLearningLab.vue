<template>
    <article class="database-lab" aria-labelledby="database-lab-title">
        <header class="lab-header">
            <div>
                <h1 id="database-lab-title">Datenbank-Labor</h1>
                <p>Geräteverleih und Schulkino-Festival</p>
            </div>
            <div class="lab-header-actions">
                <RouterLink v-if="!standalone" class="primary workshop-link" to="/admin/teaching-tools/explanations/databases/workshop">
                    SQL-Werkstatt
                </RouterLink>
                <a v-if="v4 && !standalone && chapterIndex === 0" class="quiet-action pdf-download" :href="fundamentalsPdf"
                    download="grundlagen-datenbanken.pdf">Grundlagen als PDF</a>
            </div>
        </header>

        <nav class="lab-chapters" aria-label="Lernteile">
            <button v-for="(chapter, index) in chapters" :key="chapter.title" type="button"
                :aria-current="chapterIndex === index ? 'step' : undefined" @click="goToChapter(index)">
                <span aria-hidden="true">{{ index + 1 }}</span>{{ chapter.title }}
            </button>
        </nav>

        <nav v-if="isDesign" class="design-examples" aria-label="Abschnitte zum Tabellenentwurf">
            <button v-for="(section, index) in designSections" :key="section.title" type="button" class="toggle"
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
                    <li v-for="(item, index) in steps" :key="item.view + item.tab">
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
                :class="{ 'lesson--split-cards': v4 && ['database', 'structure', 'key', 'relations'].includes(step.view) }"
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
                    <div v-if="v4 && step.view === 'structure'" class="concept-explanation" role="status">
                        <template v-if="concept">
                            <h3>{{ concept.label }}</h3>
                            <p>{{ concept.explanation }}</p>
                        </template>
                    </div>
                    <div v-if="v4 && step.view === 'key'" class="concept-explanation">
                        <h3>Ein Schlüsselfeld</h3>
                        <p>
                            In der Artikeltabelle identifiziert die <code>ID</code> jedes Gerät eindeutig – auch wenn zwei Geräte gleich heißen.
                            Sie hat hier den Datentyp <code>INT UNSIGNED</code> für ganze Zahlen ab 0.
                        </p>
                        <h3>Warum die ID statt der Artikelnummer?</h3>
                        <p>
                            Auch die Artikelnummer eignet sich als Primärschlüssel, wenn jedes Gerät eine eindeutige Artikelnummer hat
                            und diese sich nie ändert. Eine interne <code>ID</code> ist praktisch: Sie ist kurz und bleibt gleich,
                            auch wenn ein Gerät später eine neue Artikelnummer bekommt.
                        </p>
                    </div>
                </header>

                <div class="lab-board">
                    <div v-if="!v4 || !['database', 'relations'].includes(step.view)" class="board-toolbar">
                        <p>{{ isQuery || step.view === 'shop-join' ? 'SQL-Labor' : 'Lerntafel' }}</p>
                        <button type="button" class="quiet-action" @click="replay">Wiederholen</button>
                    </div>

                    <div v-if="step.view === 'structure'" class="control-bar" aria-label="Tabellenbegriffe">
                        <button v-for="item in tableConcepts" :key="item.label" type="button"
                            class="toggle" :aria-pressed="concept?.label === item.label" @click="concept = item; replay()">
                            {{ item.label }}
                        </button>
                    </div>
                    <div v-if="!v4 && step.view === 'relations'" class="control-bar" aria-label="Gerät für die Beziehung wählen">
                        <button v-for="device in relationDevices" :key="device.id" type="button"
                            class="toggle" :aria-pressed="relationDevice.id === device.id" @click="relationDevice = device; replay()">
                            Gerät {{ device.id }}
                        </button>
                    </div>
                    <form v-if="isFiltering || canProject" class="control-bar query-controls"
                        :aria-label="isSelecting ? 'Ausgabespalten wählen' : 'Abfrage ausprobieren'" @submit.prevent>
                        <label v-if="isFiltering">Kategorie
                            <select v-model="category" @change="replay">
                                <option value="">Alle Kategorien</option>
                                <option v-for="option in categories" :key="option">{{ option }}</option>
                            </select>
                        </label>
                        <label v-if="isFiltering">Höchstens
                            <select v-model.number="maxWeight" @change="replay">
                                <option :value="0">Keine Grenze</option>
                                <option v-for="weight in [100, 250, 500]" :key="weight" :value="weight">{{ weight }} g</option>
                            </select>
                        </label>
                        <label v-if="canProject">Ausgabe
                            <select v-model="projection" @change="replay">
                                <option value="all">Alle Spalten</option>
                                <option value="details">Name und Gewicht</option>
                                <option value="names">Nur Namen</option>
                            </select>
                        </label>
                    </form>

                    <div v-if="step.view === 'shop-join' && step.categories" class="control-bar query-controls">
                        <label>Kategorie für WHERE
                            <select v-model="shopCategoryFilter">
                                <option value="">Alle Kategorien</option>
                                <option v-for="item in step.categories" :key="item.id" :value="item.name">{{ item.name }}</option>
                            </select>
                        </label>
                    </div>

                    <div :key="animationRun" class="board-content" :class="{ 'board-content--reveal': boardReveal }">
                        <div v-if="step.view === 'database'" class="search-demo">
                            <div class="search-flow">
                                <span>Daten erfassen</span><span aria-hidden="true">→</span>
                                <span>Geordnet speichern</span><span aria-hidden="true">→</span>
                                <span>Wiederfinden</span>
                            </div>
                            <div class="search-line">
                                <strong>Wo steht das Handmikrofon mit der ID {{ exampleDevice.id }}?</strong>
                                <button type="button" class="primary" @click="searched = true">Gerät {{ exampleDevice.id }} suchen</button>
                            </div>
                            <DatabaseLabTable :caption="articleTableCaption" :columns="searchColumns"
                                :rows="searchRows" :highlight="searched ? searchHighlight : undefined" />
                            <div class="search-result" role="status">
                                <template v-if="searched">
                                    <span>Gerät {{ exampleDevice.id }} gefunden</span>
                                    <strong>Standort: {{ locationNames[exampleDevice.standort_id] }}</strong>
                                </template>
                            </div>
                        </div>

                        <template v-else-if="step.view === 'structure'">
                            <div v-if="!v4 && concept" class="concept-description" role="status">
                                <strong>{{ concept.label }}</strong><span>{{ concept.definition }}</span>
                            </div>
                            <DatabaseLabTable caption="geraet · Ausschnitt" :columns="overviewColumns" :rows="devices.slice(0, 3)"
                                :highlight="concept?.highlight" :class="{ 'marked-table': concept?.label === 'Tabelle' }" />
                        </template>

                        <div v-else-if="step.view === 'key'" :class="{ 'type-grid': !v4 }">
                            <div>
                                <DatabaseLabTable :caption="v4 ? articleTableCaption : 'geraet · Ein Schlüsselfeld'"
                                    :columns="v4 ? searchColumns : keyColumns" :rows="v4 ? searchRows : devices.slice(1, 3)"
                                    :highlight="{ column: 'id' }" />
                                <p v-if="!v4" class="key-note"><code>id</code> ist eindeutig. Der Typ <code>INT UNSIGNED</code> speichert ganze Nummern ab 0.</p>
                            </div>
                            <div v-if="!v4">
                                <DatabaseLabTable caption="ausleihposition · Zwei Schlüsselfelder" :columns="loanItemColumns" :rows="loanItems" />
                                <p class="key-note"><code>ausleihe_id</code> und <code>geraet_id</code> dürfen sich einzeln wiederholen. Zusammen ist jedes Wertepaar eindeutig.</p>
                            </div>
                        </div>

                        <figure v-else-if="step.view === 'relations' && v4" class="relation-sketch">
                            <div class="relation-sketch__grid" aria-hidden="true">
                                <span class="relation-sketch__heading relation-sketch__heading--devices">Tabelle: Geräte</span>
                                <span class="relation-sketch__heading relation-sketch__heading--locations">Tabelle: Standorte</span>
                                <template v-for="(device, index) in relationSketchDevices" :key="device.id">
                                    <span class="relation-sketch__device" :style="{ gridRow: index + 2 }">{{ device.name }}</span>
                                    <span class="relation-sketch__arrow" :style="{ gridRow: index + 2 }" />
                                </template>
                                <span class="relation-sketch__room relation-sketch__room--shared">{{ locationNames[1] }}</span>
                                <span class="relation-sketch__room relation-sketch__room--studio">{{ locationNames[2] }}</span>
                            </div>
                            <figcaption>
                                Kompaktkamera und Handmikrofon stehen beide im Medienraum, der Audio-Recorder steht im Studio.
                            </figcaption>
                        </figure>

                        <div v-else-if="step.view === 'relations'" class="relation-stage">
                            <DatabaseLabTable caption="geraet" :columns="relationColumns" :rows="relationDevices"
                                :highlight="{ row: relationDevice.id, column: 'standort_id' }" />
                            <div class="relation-arrow"><span>verweist auf</span><strong aria-hidden="true">→</strong></div>
                            <DatabaseLabTable caption="standort" :columns="locationColumns" :rows="locations"
                                :highlight="{ row: relationDevice.standort_id, column: 'id' }" />
                            <div class="relation-legend">
                                <p><code>geraet.standort_id</code><span>Fremdschlüssel</span></p>
                                <p><code>standort.id</code><span>Primärschlüssel</span></p>
                            </div>
                            <p class="diagram-note" role="status">
                                <strong>{{ relationDevice.name }} ({{ relationDevice.id }})</strong> steht im Raum
                                <strong>{{ relationLocation }}</strong>. Mehrere Geräte können auf denselben Raum verweisen.
                            </p>
                        </div>

                        <div v-else-if="step.view === 'design-introduction'" class="type-grid">
                            <section class="type-card">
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
                            <div class="design-field-notes">
                                <section class="type-card">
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
                                </section>
                                <section class="type-card">
                                    <h3>Zusammengesetzte Angaben aufteilen</h3>
                                    <p>Teile zusammengesetzte Angaben in elementare Felder auf. Speichere jeden Bestandteil in einer eigenen Spalte.</p>
                                    <dl>
                                        <div v-for="[label, fields] in step.fieldExamples" :key="label">
                                            <dt><strong>{{ label }}</strong></dt>
                                            <dd><span aria-hidden="true">→</span> {{ fields }}</dd>
                                        </div>
                                    </dl>
                                </section>
                            </div>
                        </div>

                        <div v-else-if="step.view === 'mapping'" class="mapping-stage">
                            <div class="equipment-label">
                                <p>Inventaretikett</p><strong>{{ exampleDevice.name }}</strong>
                                <span>Inventarnummer {{ exampleDevice.inventarnummer }}</span>
                            </div>
                            <span class="mapping-arrow" aria-hidden="true">→</span>
                            <DatabaseLabTable caption="geraet · Erste Spalten" :columns="mappingColumns" :rows="[exampleDevice]"
                                :highlight="{ column: 'id' }" />
                            <p class="diagram-note mapping-note">Primärschlüssel in SQL: <code>id {{ columnsByKey.id.type }} {{ columnsByKey.id.rule }}</code></p>
                        </div>

                        <div v-else-if="step.view === 'types'" class="type-grid">
                            <section v-for="example in step.examples" :key="example.column" class="type-card">
                                <h3>{{ columnsByKey[example.column].label }} <code>{{ example.column }}</code></h3>
                                <strong class="type-label">{{ columnsByKey[example.column].type }}</strong>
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
                            <div><code>leihgebuehr</code><strong class="type-label">DECIMAL(7,2)</strong></div>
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
                                <div><dt>Leihgebühr</dt><dd>4,50 € <span aria-hidden="true">→</span> <code>4.50</code></dd></div>
                                <div><dt>Größter positiver Wert</dt><dd>99.999,99 € <span aria-hidden="true">→</span> <code>99999.99</code></dd></div>
                            </dl>
                        </div>

                        <DatabaseLabTable v-else-if="step.view === 'schema'" caption="Schema · geraet"
                            :columns="schemaColumns" :rows="schemaRows" />

                        <template v-else-if="step.view === 'festival-draft'">
                            <DatabaseLabTable caption="festivalfilme · Ausschnitt" :columns="festivalPreviewColumns"
                                :rows="festivalFilms" :highlight="{ column: 'id' }" />
                            <p class="diagram-note mapping-note">Primärschlüssel in SQL: <code>id {{ festivalColumns[0].type }} {{ festivalColumns[0].rule }}</code></p>
                        </template>

                        <dl v-else-if="step.view === 'festival-schema'" class="festival-schema" aria-label="Felder, Datentypen und Beispielwerte">
                            <div v-for="column in festivalColumns" :key="column.key">
                                <dt><code>{{ column.key }}</code></dt>
                                <dd>
                                    <code class="festival-type">{{ column.rule ? `${column.type} ${column.rule}` : column.type }}</code>
                                    <p class="festival-type-description">{{ column.explanation }}</p>
                                </dd>
                                <dd class="festival-value">{{ festivalFilms[0][column.key] }}</dd>
                            </div>
                        </dl>

                        <template v-else-if="step.view === 'festival-records'">
                            <p class="festival-scroll">Seitlich scrollen, um alle 18 Spalten zu sehen.</p>
                            <DatabaseLabTable class="festival-records-table" caption="festivalfilme · Alle Einreichungen" :columns="festivalColumns"
                                :rows="festivalFilms" :highlight="{ row: 2, column: 'vorfuehrdatum' }" wide />
                        </template>

                        <div v-else-if="step.view === 'shop-table-comparison'" class="type-grid">
                            <section class="type-card">
                                <h3>Eine Tabelle</h3>
                                <DatabaseLabTable class="comparison-table" caption="Produkte mit Kategorie-Angaben"
                                    :columns="step.combinedColumns" :rows="step.combinedRows" />
                                <p>Bei Heft und Bleistift stehen derselbe Kategoriename und dieselbe Beschreibung. Für die Umbenennung musst du beide Zeilen ändern.</p>
                                <p><strong>Eine Zeile vergessen?</strong> Dann steht beim Heft schon <strong>Schreibbedarf</strong>, beim Bleistift aber noch <strong>Schreibwaren</strong>. Der Shop würde dieselbe Kategorie unter zwei Namen führen.</p>
                            </section>
                            <section class="type-card">
                                <h3>Zwei Tabellen</h3>
                                <DatabaseLabTable class="comparison-table" caption="Kategorien"
                                    :columns="step.categoryColumns" :rows="step.categories" />
                                <DatabaseLabTable class="comparison-table" caption="Produkte und ihre Zuordnung"
                                    :columns="step.productColumns" :rows="step.products" />
                                <p>Die Produktliste zeigt den zugeordneten Namen aus der Kategorientabelle. Dort hat jede Kategorie genau eine Zeile. Beim Umbenennen änderst du nur diese Zeile.</p>
                            </section>
                        </div>

                        <div v-else-if="step.view === 'relation-introduction'" class="type-grid">
                            <section class="type-card">
                                <h3>Kategorien im Shop</h3>
                                <DatabaseLabTable class="comparison-table" caption="Kategorien"
                                    :columns="step.categoryColumns" :rows="step.categories" :highlight="{ column: 'id' }" />
                            </section>
                            <section class="type-card">
                                <h3>Primärschlüssel</h3>
                                <p>Die ID <strong>10</strong> kennzeichnet genau die Zeile „Schreibwaren“. Die ID <strong>20</strong> kennzeichnet „Unterwegs“. Die Spalte <code>id</code> ist der Primärschlüssel der Kategorientabelle.</p>
                            </section>
                        </div>

                        <div v-else-if="step.view === 'shop-relation'" class="relation-stage">
                            <DatabaseLabTable :caption="step.cardinality ? 'kategorie · 1-Seite' : 'kategorie'"
                                :columns="step.categoryColumns" :rows="step.categories" :highlight="step.categoryHighlight" />
                            <div v-if="step.cardinality" class="relation-arrow relation-cardinality" role="img"
                                aria-label="1 zu n: Jedes Produkt verweist auf eine Kategorie">
                                <span aria-hidden="true">1</span>
                                <strong aria-hidden="true">←</strong>
                                <span aria-hidden="true">n</span>
                            </div>
                            <div v-else class="relation-arrow"><span>verweist auf</span><strong aria-hidden="true">←</strong></div>
                            <DatabaseLabTable :caption="step.cardinality ? 'produkt · n-Seite' : 'produkt'"
                                :columns="step.productColumns" :rows="step.products" :highlight="step.productHighlight" />
                            <div class="relation-legend">
                                <p><code>kategorie.id</code><span>Primärschlüssel</span></p>
                                <p><code>produkt.kategorie_id</code><span>Fremdschlüssel</span></p>
                            </div>
                            <p v-if="step.cardinality" class="diagram-note">
                                Wird „Schreibwaren“ umbenannt, verweist die <code>kategorie_id</code> der Produkte weiterhin auf die Kategorie <strong>10</strong>.
                            </p>
                            <p v-else class="diagram-note">
                                Die Produkt-ID <strong>101</strong> kennzeichnet das Heft selbst. Seine Kategorie-ID <strong>10</strong> verweist auf „Schreibwaren“. Deshalb heißt <code>produkt.kategorie_id</code> Fremdschlüssel.
                            </p>
                        </div>

                        <div v-else-if="step.view === 'relation-directions'" class="type-grid">
                            <section class="type-card">
                                <h3>Zu welcher Kategorie gehört der Bleistift?</h3>
                                <p>Lies beim Bleistift die <code>kategorie_id</code> <strong>10</strong> ab. Die Kategorie mit der ID 10 heißt „Schreibwaren“.</p>
                            </section>
                            <section class="type-card">
                                <h3>Welche Produkte gehören zu „Schreibwaren“?</h3>
                                <p>Suche alle Produkte mit <code>kategorie_id</code> <strong>10</strong>. Heft und Bleistift tragen beide diese ID. Die Trinkflasche hat die Kategorie-ID 20 und gehört zu „Unterwegs“.</p>
                            </section>
                        </div>

                        <div v-else-if="step.view === 'join-column-names'" class="type-grid">
                            <section class="type-card">
                                <h3>Der Punkt zeigt, aus welcher Tabelle die Spalte kommt</h3>
                                <p>Bei <code>produkt.name</code> steht links vom Punkt die Tabelle <code>produkt</code> und rechts die Spalte <code>name</code>.</p>
                                <dl>
                                    <div><dt><code>produkt.name</code></dt><dd>Name des Produkts, zum Beispiel „Heft“</dd></div>
                                    <div><dt><code>kategorie.name</code></dt><dd>Name der Kategorie, zum Beispiel „Schreibwaren“</dd></div>
                                </dl>
                            </section>
                            <section class="type-card">
                                <h3>AS benennt die Spalte im Ergebnis</h3>
                                <p>Ohne <code>AS</code> würden in der Ausgabe beide Spalten <code>name</code> heißen. Mit <code>AS</code> bekommen sie verständliche Überschriften.</p>
                                <p><code>produkt.name AS produkt</code> zeigt den Produktnamen unter <strong>produkt</strong> an.</p>
                                <p><code>kategorie.name AS kategorie</code> zeigt den Kategorienamen unter <strong>kategorie</strong> an. Die Spalten in den Tabellen heißen weiterhin <code>name</code>.</p>
                            </section>
                        </div>

                        <template v-else-if="step.view === 'shop-join'">
                            <ol v-if="!step.categories" class="design-instructions join-instructions">
                                <li><code>FROM produkt</code> gibt an, aus welcher Tabelle wir starten.</li>
                                <li><code>JOIN kategorie</code> nimmt die Tabelle <code>kategorie</code> dazu.</li>
                                <li><code>ON produkt.kategorie_id = kategorie.id</code> prüft, ob die Kategorie-ID des Produkts zur ID der Kategorie passt. Beim Heft gilt <code>10 = 10</code>.</li>
                                <li><code>SELECT</code> legt fest, welche Spalten im Ergebnis stehen. <code>AS</code> gibt ihnen die Namen <code>produkt</code> und <code>kategorie</code>.</li>
                            </ol>
                            <pre class="sql-code" aria-label="SQL-Abfrage mit JOIN"><code><b>SELECT</b> produkt.name AS produkt,
       kategorie.name AS kategorie
<b>FROM</b> produkt
<b>JOIN</b> kategorie
  <b>ON</b> produkt.kategorie_id = kategorie.id<template v-if="shopJoinCategory">
<b>WHERE</b> kategorie.name = '{{ shopJoinCategory }}'</template>;</code></pre>
                            <div class="query-tables">
                                <DatabaseLabTable caption="Ergebnis der JOIN-Abfrage" :columns="step.columns" :rows="shopJoinResults" />
                                <p v-if="step.categories && shopJoinCategory === 'Schreibwaren'" class="diagram-note" role="status">
                                    Gelöst. Heft und Bleistift gehören zu „Schreibwaren“.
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
                            <pre v-if="isSelecting" class="sql-code" aria-label="SQL-Baustein"><code><b>SELECT</b> {{ selectList }}</code></pre>
                            <pre v-else-if="isQuery" class="sql-code" aria-label="SQL-Abfrage"><code><b>SELECT</b> {{ selectList }}
<b>FROM</b> geraet<template v-if="whereClause">
<b>WHERE</b> {{ whereClause }}</template>;</code></pre>
                            <p v-if="isSelecting" class="scroll-hint">Im nächsten Schritt ergänzt du FROM. Dann ist die Abfrage ausführbar.</p>
                            <p v-else-if="!isFiltering || resultColumns === deviceColumns" class="scroll-hint">Seitlich scrollen, um alle Spalten zu sehen.</p>
                            <div class="query-tables" :class="{ 'split-result': (isSelecting || isFiltering) && resultColumns !== deviceColumns }">
                                <DatabaseLabTable v-if="!isSelecting || resultColumns !== deviceColumns"
                                    :caption="isFiltering || isSelecting ? 'Quelle · Ausschnitt aus geraet' : 'geraet · Gerätebestand'"
                                    :columns="isFiltering || isSelecting ? filterColumns : deviceColumns" :rows="devices"
                                    :match-ids="isFiltering ? matchIds : null" :wide="!isFiltering && !isSelecting" />
                                <DatabaseLabTable v-if="isSelecting" caption="Vorschau der Ausgabespalten"
                                    :columns="resultColumns" :rows="devices" :wide="resultColumns === deviceColumns" />
                                <DatabaseLabTable v-else-if="isFiltering" :caption="`Ergebnis · ${results.length} von ${devices.length} Datensätzen`"
                                    :columns="resultColumns" :rows="results" :wide="resultColumns === deviceColumns" />
                            </div>
                        </template>
                    </div>
                </div>

                <fieldset v-if="step.question" class="step-question">
                    <legend>{{ step.question.prompt }}</legend>
                    <div class="answer-options">
                        <button v-for="(answer, index) in step.question.options" :key="answer.label" type="button" class="toggle"
                            :aria-pressed="answers[step.title] === index" @click="answers[step.title] = index">
                            {{ answer.label }}
                        </button>
                    </div>
                    <p role="status" :class="{ correct: selectedAnswer?.correct }">
                        {{ selectedAnswer?.feedback ?? 'Wähle eine Antwort, um weiterzugehen.' }}
                    </p>
                </fieldset>
                <p v-if="step.view === 'challenge'" class="challenge-status" role="status">
                    {{ querySolved ? '✓ Gelöst. Audio-Recorder erfüllt beide Bedingungen.' : 'Stell Kategorie, Gewicht und Ausgabe oben ein.' }}
                </p>

                <footer class="lesson-actions">
                    <button type="button" class="quiet-action" :disabled="chapterIndex === 0 && stepIndex === 0" @click="move(-1)">Zurück</button>
                    <button type="button" class="primary" :disabled="!canMoveForward" @click="move(1)">{{ nextLabel }}</button>
                </footer>
            </section>
            </Transition>
            </div>
        </div>
    </article>
</template>

<script setup>
import { computed, nextTick, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { databaseLabPilot } from '@/routes/admin/teaching-tools'
import DatabaseLabTable from './DatabaseLabTable.vue'
import fundamentalsPdf from './grundlagen-datenbanken.pdf?inline'
import { chapters, datatypeExamples, designIntroduction, deviceColumns, devices, locations } from './databaseLearningLabData'
import { festivalColumns, festivalFilms, festivalSteps } from './festivalFilmLabData'

const props = defineProps({ animatePageChanges: Boolean, pilotAvailable: Boolean, standalone: Boolean, v4: Boolean })

const designSections = [
    { title: 'Einführung', steps: [designIntroduction] },
    { title: 'Geräteverleih', nextLabel: 'Zum Geräteverleih', steps: chapters[1].steps },
    { title: 'Schulkino-Festival', nextLabel: 'Zum Schulkino-Festival', steps: festivalSteps },
]
const festivalPreviewColumns = festivalColumns.filter(column => ['id', 'titel', 'vorfuehrdatum'].includes(column.key))

const exampleDevice = devices[1]
const columnsByKey = Object.fromEntries(deviceColumns.map(column => [column.key, column]))
const locationNames = Object.fromEntries(locations.map(location => [location.id, location.raum]))
const overviewColumns = ['id', 'name', 'kategorie', 'gewicht_g'].map(key => columnsByKey[key])
const articleTableCaption = 'Artikeldaten · Ausschnitt aus dem Gerätebestand'
const searchColumns = computed(() => {
    const deviceName = { key: 'name', heading: 'Gerät' }
    const deviceNumber = { key: 'inventarnummer', heading: props.v4 ? 'Artikelnummer' : 'Inventarnummer' }
    return [
        { key: 'id', heading: 'ID' },
        ...(props.v4 ? [deviceNumber, deviceName] : [deviceName, deviceNumber]),
        { key: 'kategorie', heading: 'Kategorie' },
        { key: 'standort', heading: 'Standort' },
    ]
})
const searchRows = devices.slice(0, 3).map(({ id, name, inventarnummer, kategorie, standort_id }) => ({
    id, name, inventarnummer, kategorie, standort: locationNames[standort_id],
}))
const searchHighlight = { row: exampleDevice.id, column: 'standort', wholeRow: true }
const keyColumns = overviewColumns.slice(0, 2)
const mappingColumns = ['id', 'inventarnummer', 'name'].map(key => columnsByKey[key])
const loanItemColumns = [{ key: 'ausleihe_id' }, { key: 'geraet_id' }]
const loanItems = [
    { id: '17-102', ausleihe_id: 17, geraet_id: 102 },
    { id: '17-103', ausleihe_id: 17, geraet_id: 103 },
    { id: '18-102', ausleihe_id: 18, geraet_id: 102 },
]
const filterColumns = overviewColumns.slice(1)
const relationColumns = [...keyColumns, { key: 'standort_id' }]
const locationColumns = [{ key: 'id' }, { key: 'raum' }]
const schemaColumns = [{ key: 'spalte' }, { key: 'datentyp' }, { key: 'regeln' }]
const schemaRows = deviceColumns.map(column => ({
    id: column.key,
    spalte: column.key,
    datentyp: column.type,
    regeln: column.rule ?? '–',
}))
const relationDevices = devices.slice(1, 4)
const relationSketchDevices = [devices[0], devices[1], devices[3]]
const categories = [...new Set(devices.map(device => device.kategorie))]
const tableConcepts = [
    {
        label: 'Tabelle',
        definition: 'Alle Zeilen und Spalten zum Gerätebestand.',
        explanation: 'Eine Tabelle ordnet Daten zu einem Thema in Zeilen und Spalten. Hier steht jedes Gerät in einer eigenen Zeile.',
        highlight: {},
    },
    {
        label: 'Datensatz',
        definition: 'Eine Zeile mit allen Angaben zu einem Gerät.',
        explanation: 'Ein Datensatz ist eine Zeile mit den Angaben zu einem Gerät. Die markierte Zeile zeigt die ID, den Namen, die Kategorie und das Gewicht des Handmikrofons mit der ID 102.',
        highlight: { row: exampleDevice.id },
    },
    {
        label: 'Spalte',
        definition: 'Eine Angabe für jedes Gerät, hier das Gewicht in Gramm.',
        explanation: 'In einer Spalte steht für jedes Gerät dieselbe Art von Angabe. In der markierten Spalte „gewicht_g“ stehen die Gewichte aller Geräte in Gramm.',
        highlight: { column: 'gewicht_g' },
    },
    {
        label: 'Feld',
        definition: 'Eine einzelne Zelle. Der Feldwert ist hier 280.',
        explanation: 'Ein Feld ist eine einzelne Zelle am Schnittpunkt einer Zeile und einer Spalte. Hier steht in der Zeile von Gerät 102 und in der Spalte „gewicht_g“ der Wert 280. Das Handmikrofon wiegt also 280 Gramm.',
        highlight: { row: exampleDevice.id, column: 'gewicht_g' },
    },
]

const chapterIndex = ref(0)
const designSectionIndex = ref(0)
const stepIndex = ref(0)
const animationRun = ref(0)
const boardReveal = ref(true)
const stepHeading = ref(null)
const answers = ref({})
const searched = ref(false)
const concept = ref(null)
const relationDevice = ref(relationDevices[0])
const category = ref('Ton')
const maxWeight = ref(0)
const projection = ref('details')
const shopCategoryFilter = ref('')
const datatypeExample = ref(datatypeExamples[0])
const datatypeExampleSql = computed(() => {
    const { name, type } = datatypeExample.value
    return `CREATE TABLE beispiel (\n    ${name} ${type}\n);`
})

const isDesign = computed(() => chapterIndex.value === 1)
const steps = computed(() => isDesign.value ? designSections[designSectionIndex.value].steps : chapters[chapterIndex.value].steps)
const step = computed(() => steps.value[stepIndex.value])
const pageKey = computed(() => `${chapterIndex.value}:${isDesign.value ? designSectionIndex.value : 0}:${stepIndex.value}`)
const nextChapter = computed(() => chapters[chapterIndex.value + 1])
const nextDesignSection = computed(() => isDesign.value ? designSections[designSectionIndex.value + 1] : undefined)
const nextLabel = computed(() => {
    if (stepIndex.value < steps.value.length - 1) return 'Weiter'
    return nextDesignSection.value?.nextLabel ?? nextChapter.value?.nextLabel ?? 'Von vorne beginnen'
})
const selectedAnswer = computed(() => step.value.question?.options[answers.value[step.value.title]])
const canMoveForward = computed(() => !step.value.question || selectedAnswer.value?.correct === true)
const relationLocation = computed(() => locationNames[relationDevice.value.standort_id])
const isQuery = computed(() => ['from', 'where', 'select', 'challenge'].includes(step.value.view))
const isSelecting = computed(() => step.value.view === 'select')
const isFiltering = computed(() => ['where', 'challenge'].includes(step.value.view))
const canProject = computed(() => isSelecting.value || step.value.view === 'challenge')
const resultColumns = computed(() => {
    if (projection.value === 'all') return deviceColumns
    if (projection.value === 'names') return [columnsByKey.name]
    return [columnsByKey.name, columnsByKey.gewicht_g]
})
const selectList = computed(() => resultColumns.value === deviceColumns
    ? '*' : resultColumns.value.map(column => column.key).join(', '))
const whereClause = computed(() => {
    if (!isFiltering.value) return ''
    const conditions = []
    if (category.value) conditions.push(`kategorie = '${category.value}'`)
    if (maxWeight.value) conditions.push(`gewicht_g <= ${maxWeight.value}`)
    return conditions.join(' AND ')
})
const results = computed(() => devices.filter(device =>
    (!category.value || device.kategorie === category.value) && (!maxWeight.value || device.gewicht_g <= maxWeight.value),
))
const matchIds = computed(() => results.value.map(device => device.id))
const querySolved = computed(() => category.value === 'Ton' && maxWeight.value === 250 && projection.value === 'names')
const shopJoinCategory = computed(() => step.value.categories ? shopCategoryFilter.value : '')
const shopJoinResults = computed(() => shopJoinCategory.value
    ? step.value.rows.filter(product => product.kategorie === shopJoinCategory.value)
    : step.value.rows)

function replay() {
    boardReveal.value = true
    animationRun.value++
}

async function goToStep(chapter, index) {
    chapterIndex.value = chapter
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
    designSectionIndex.value = section
    return goToStep(1, index)
}

function goToChapter(chapter) {
    return chapter === 1 ? goToDesignSection(0) : goToStep(chapter, 0)
}

function move(direction) {
    if (direction > 0 && !canMoveForward.value) return

    const next = stepIndex.value + direction
    if (next < 0) {
        if (isDesign.value && designSectionIndex.value > 0) {
            const previousSection = designSectionIndex.value - 1
            return goToDesignSection(previousSection, designSections[previousSection].steps.length - 1)
        }
        const previousIndex = chapterIndex.value - 1
        const previous = chapters[previousIndex]
        if (!previous) return
        if (previousIndex === 1) return goToDesignSection(designSectionIndex.value, designSections[designSectionIndex.value].steps.length - 1)
        return goToStep(previousIndex, previous.steps.length - 1)
    }
    if (next < steps.value.length) return goToStep(chapterIndex.value, next)
    if (nextDesignSection.value) return goToDesignSection(designSectionIndex.value + 1)
    if (nextChapter.value) return goToChapter(chapterIndex.value + 1)

    answers.value = {}
    designSectionIndex.value = 0
    searched.value = false
    relationDevice.value = relationDevices[0]
    category.value = 'Ton'
    maxWeight.value = 0
    projection.value = 'details'
    shopCategoryFilter.value = ''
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
.lab-header-actions { display: flex; flex-wrap: wrap; align-items: flex-start; gap: 8px; }
.workshop-link { display: inline-flex; align-items: center; align-self: flex-start; gap: 8px; text-decoration: none; }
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
.lesson--split-cards .lesson-header {
    margin-bottom: 14px;
    padding: clamp(14px, 1.5vw, 22px);
    border: 1px solid var(--line);
    border-radius: 10px;
    background: #f5f8fa;
}
.lab-board { min-width: 0; border: 1px solid #afc5d2; border-radius: 10px; background: #f4f8fa; container-type: inline-size; }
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
.board-toolbar .quiet-action { color: white; border-color: #7a9cac; background: transparent; }
.board-toolbar .quiet-action:hover { background: #30566c; }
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
.control-bar, .answer-options { display: flex; flex-wrap: wrap; gap: 6px; }
.control-bar { padding: 10px clamp(9px, 2vw, 17px) 0; }
.query-controls { gap: 7px 12px; }
.query-controls label { display: grid; gap: 3px; max-width: 100%; font-size: .81rem; font-weight: 700; }
.query-controls select {
    min-width: 0;
    min-height: 44px;
    padding: 5px 8px;
    appearance: auto;
    border: 1px solid #9db4c4;
    border-radius: 7px;
    background: white;
    color: var(--ink);
}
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
.relation-sketch__heading--devices { grid-column: 1; grid-row: 1; }
.relation-sketch__heading--locations { grid-column: 3; grid-row: 1; }
.relation-sketch__device, .relation-sketch__room {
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
.relation-sketch__device { grid-column: 1; display: flex; align-items: center; }
.relation-sketch__room {
    grid-column: 3;
    display: flex;
    align-items: center;
    justify-content: center;
    border-color: #8dbdb9;
    background: var(--active);
    color: #075454;
    text-align: center;
}
.relation-sketch__room--shared { grid-row: 2 / span 2; }
.relation-sketch__room--studio { grid-row: 4; }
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
.design-field-notes { display: grid; align-content: start; gap: 10px; }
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
.festival-schema { display: grid; gap: 1px; border: 1px solid var(--line); border-radius: 8px; overflow: hidden; background: var(--line); }
.festival-schema > div {
    display: grid;
    grid-template-columns: minmax(0, .85fr) minmax(0, 1.6fr) minmax(0, 1fr);
    align-items: start;
    gap: 4px 12px;
    padding: 7px 10px;
    background: white;
    overflow-wrap: anywhere;
    font-size: .86rem;
}
.festival-schema dt { font-weight: 720; }
.festival-type { display: inline-block; padding: 2px 5px; border-radius: 3px; background: var(--active); color: #075454; }
.festival-schema .festival-type-description { margin-top: 4px; color: var(--muted); font-size: .88rem; line-height: 1.4; }
.festival-value { border-inline-start: 2px solid #b1c9d4; padding-inline-start: 8px; }
.board-content > .festival-scroll { margin-bottom: 5px; color: var(--muted); font-size: .82rem; }
.festival-records-table { padding-bottom: 12px; }
.festival-records-table :deep(tbody td) { padding-block: 10px; }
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
.sql-code + .query-tables, .scroll-hint + .query-tables { margin-top: 8px; }
.scroll-hint { display: none; color: var(--muted); padding-top: 6px; font-size: .8rem; }
.step-question {
    min-inline-size: 0;
    margin: 15px 0 0;
    padding: 8px 10px;
    border: 1px solid var(--line);
    border-radius: 8px;
    background: #f5f8fa;
}
.step-question legend { max-width: 100%; padding-inline: 5px; font-size: .93rem; font-weight: 740; }
.step-question p { padding-top: 4px; color: var(--muted); font-size: .88rem; }
.step-question p.correct { color: #075950; font-weight: 700; }
.challenge-status { padding-top: 8px; color: var(--accent); font-weight: 680; }
.lesson-actions { display: flex; justify-content: space-between; gap: 7px; padding-top: 14px; }

@container lab-lesson (min-width: 1120px) {
    .lesson--split-cards {
        display: grid;
        grid-template-columns: clamp(17rem, 27%, 24rem) minmax(0, 1fr);
        align-items: stretch;
        column-gap: clamp(20px, 2vw, 36px);
    }
    .lesson--split-cards .lesson-header { margin-bottom: 0; }
    .lesson--split-cards .lesson-actions { grid-column: 1 / -1; }
}

@container (max-width: 650px) {
    .scroll-hint { display: block; }
}
@container (min-width: 730px) {
    .split-result { grid-template-columns: minmax(0, 1.55fr) minmax(0, 1fr); align-items: start; }
}
@container (max-width: 550px) {
    .mapping-stage, .relation-stage, .type-grid { grid-template-columns: minmax(0, 1fr); }
    .festival-schema > div { grid-template-columns: minmax(0, 1fr); }
    .relation-arrow, .mapping-arrow { justify-self: center; }
    .relation-arrow strong, .mapping-arrow { transform: rotate(90deg); }
    .relation-cardinality { flex-direction: column; }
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
