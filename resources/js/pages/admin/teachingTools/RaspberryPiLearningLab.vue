<template>
    <article class="raspberry-pi-lab" aria-labelledby="raspberry-pi-lab-title">
        <header class="lab-header">
            <div>
                <h1 id="raspberry-pi-lab-title">Raspberry Pi Pico 2</h1>
                <p>Lernteil {{ chapterIndex + 1 }} von {{ chapters.length }}: <strong>{{ chapters[chapterIndex].title }}</strong></p>
            </div>
            <a v-if="chapters[chapterIndex].slug === 'start'" class="quiet-action pdf-download" :href="ersteSchrittePdf"
                download="erste-schritte-raspberry-pi-pico-2.pdf">Erste Schritte als PDF</a>
        </header>

        <nav class="lab-chapters" aria-label="Lernteile">
            <button v-for="(chapter, index) in chapters" :key="chapter.slug" type="button"
                :aria-current="chapterIndex === index ? 'step' : undefined" @click="goToChapter(index)">
                <span aria-hidden="true">{{ index + 1 }}</span>{{ chapter.title }}
            </button>
        </nav>

        <div class="lab-layout">
            <nav class="step-nav" aria-label="Lernschritte">
                <ol>
                    <li v-for="(item, index) in steps" :key="item.slug">
                        <button type="button" :aria-current="stepIndex === index ? 'step' : undefined"
                            @click="goToStep(index)">
                            <span class="step-nav__number" aria-hidden="true">{{ index + 1 }}</span>
                            <span class="step-nav__label">{{ item.tab }}</span>
                        </button>
                    </li>
                </ol>
            </nav>

            <div class="lesson-stage">
                <section class="lesson" aria-labelledby="raspberry-pi-lab-step">
                    <header class="lesson-header">
                        <h2 id="raspberry-pi-lab-step" ref="stepHeading" tabindex="-1">{{ step.title }}</h2>
                        <p>{{ step.summary }}</p>
                    </header>

                    <div class="lab-board">
                        <div class="board-toolbar">
                            <h3 v-if="boardPage" ref="boardPageHeading" tabindex="-1">
                                Schritt {{ boardPageIndex + 1 }} von {{ boardPages.length }}: {{ boardPage.title }}
                            </h3>
                            <p v-else>{{ step.board.label }}</p>
                        </div>

                        <div class="board-content">
                            <nav v-if="boardPages.length" class="step-nav board-stepper"
                                aria-label="Thonny-Installationsschritte">
                                <ol>
                                    <li v-for="(page, index) in boardPages" :key="page.title">
                                        <button type="button" :aria-label="`Schritt ${index + 1}: ${page.tab}`"
                                            :aria-current="boardPageIndex === index ? 'step' : undefined"
                                            @click="goToBoardPage(index)">
                                            <span class="step-nav__number" aria-hidden="true">{{ index + 1 }}</span>
                                            <span class="step-nav__label">{{ page.tab }}</span>
                                        </button>
                                    </li>
                                </ol>
                            </nav>

                            <figure v-if="step.board.image" class="pico-figure">
                                <img :src="step.board.image" width="1032" height="416"
                                    alt="Raspberry Pi Pico 2 von oben. Rechts sind der Micro-USB-Anschluss und die BOOTSEL-Taste.">
                                <figcaption>
                                    <a href="https://www.raspberrypi.com/documentation/microcontrollers/pico-series.html#non-wireless-pinout-pico2"
                                        >Raspberry Pi Ltd</a> · Ausschnitt, gedreht ·
                                    <a href="https://creativecommons.org/licenses/by-sa/4.0/">CC BY-SA 4.0</a>
                                </figcaption>
                            </figure>

                            <div v-if="step.board.flow" class="board-flow" aria-label="Ablauf in Kürze">
                                <template v-for="(item, index) in step.board.flow" :key="item">
                                    <span v-if="index > 0" class="flow-arrow" aria-hidden="true">→</span>
                                    <span>{{ item }}</span>
                                </template>
                            </div>

                            <pre v-if="boardCode" class="code-example" :aria-label="step.board.codeLabel"><code>{{ boardCode }}</code></pre>

                            <section v-if="boardCodeNotes.length" class="code-notes">
                                <h3>Zeile für Zeile erklärt</h3>
                                <dl>
                                    <div v-for="line in boardCodeNotes" :key="line.code">
                                        <dt><code>{{ line.code }}</code></dt>
                                        <dd>{{ line.explanation }}</dd>
                                    </div>
                                </dl>
                            </section>

                            <div class="type-grid" :class="{ 'type-grid--single': boardCards.length === 1 }">
                                <section v-for="card in boardCards" :key="card.title" class="type-card">
                                    <h3 v-if="!boardPage">{{ card.title }}</h3>
                                    <p v-if="card.text">
                                        {{ card.text }} <strong v-if="card.emphasis">{{ card.emphasis }}</strong>
                                    </p>
                                    <a v-if="card.link" :href="card.link.href" target="_blank" rel="noopener noreferrer">
                                        {{ card.link.label }}
                                    </a>
                                    <ol v-if="card.steps" class="card-steps">
                                        <li v-for="item in card.steps" :key="item">{{ item }}</li>
                                    </ol>
                                </section>
                            </div>

                            <p v-if="step.board.note" class="board-note">
                                {{ step.board.note }}
                            </p>
                        </div>
                    </div>

                    <footer class="lesson-actions">
                        <button type="button" class="quiet-action" :disabled="isFirstStep" @click="move(-1)">Zurück</button>
                        <button type="button" class="primary" :disabled="isLastStep" @click="move(1)">Weiter</button>
                    </footer>
                </section>
            </div>
        </div>
    </article>
</template>

<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import picoBoard from '../../../../images/teaching-tools/raspberry-pi-pico-2.png'
import ersteSchrittePdf from './erste-schritte-raspberry-pi-pico-2.pdf?inline'

const props = defineProps({
    locationQuery: { type: Object, default: null },
})
const emit = defineEmits(['navigate'])

const chapters = [
    {
        slug: 'start',
        title: 'Erste Schritte',
        steps: [
            {
                slug: 'was-ist-ein-raspberry-pi-pico-2',
                tab: 'Was ist das?',
                title: 'Was ist ein Raspberry Pi Pico 2?',
                summary: 'Der Pico 2 ist eine kleine Platine mit einem Mikrocontroller. Er führt Programme aus, die zum Beispiel eine LED steuern oder Messwerte einlesen.',
                board: {
                    label: 'Der Pico 2 auf einen Blick',
                    image: picoBoard,
                    flow: ['Programm am PC schreiben', 'Am Pico ausführen', 'Ergebnis beobachten'],
                    cards: [
                        {
                            title: 'Der Chip auf der Platine',
                            text: 'Auf dem Pico 2 sitzt der RP2350. Dieser Mikrocontroller verarbeitet Eingaben und steuert Ausgänge.',
                        },
                        {
                            title: 'Wo schreiben wir das Programm?',
                            text: 'Wir schreiben es am Computer. Über ein USB-Kabel verbinden wir den Pico und führen das Programm auf ihm aus.',
                        },
                        {
                            title: 'Was probieren wir aus?',
                            text: 'Wir bringen die eingebaute LED zum Leuchten. Dafür brauchen wir keine zusätzlichen Bauteile.',
                        },
                    ],
                },
            },
            {
                slug: 'thonny-installieren',
                tab: 'Thonny installieren',
                title: 'Thonny installieren',
                summary: 'Python ist eine Programmiersprache. Damit kannst du dem Pico 2 zum Beispiel sagen, dass er eine LED einschalten soll. Mit Thonny schreibst du solche Programme am PC und startest sie auf dem Pico 2.',
                board: {
                    pages: [
                        {
                            slug: 'herunterladen',
                            title: 'Thonny herunterladen',
                            tab: 'Herunterladen',
                            link: { href: 'https://thonny.org/', label: 'thonny.org öffnen (neuer Tab)' },
                            steps: [
                                'Klicke oben auf „Windows“.',
                                'Wähle die Datei „…-x64.exe“. Auf einem Windows-PC mit ARM-Prozessor nimmst du „…-arm64.exe“.',
                            ],
                        },
                        {
                            slug: 'installieren',
                            title: 'Installieren und öffnen',
                            tab: 'Installieren',
                            steps: [
                                'Öffne die .exe-Datei im Ordner „Downloads“. Falls gefragt, wähle „Install for me only“.',
                                'Klicke auf „Next“ und akzeptiere die Lizenz. Lass die Einstellungen unverändert. Klicke auf „Install“ und zum Schluss auf „Finish“.',
                                'Suche im Windows-Startmenü nach „Thonny“ und öffne das Programm.',
                            ],
                        },
                        {
                            slug: 'standardansicht',
                            title: 'Standardansicht einschalten',
                            tab: 'Standardansicht',
                            text: 'Ist die Menüleiste schon sichtbar? Springe direkt zum letzten Punkt.',
                            steps: [
                                'Falls nicht: Klicke oben rechts auf „Switch to regular mode“. Vergrößere das Fenster, wenn du den Link nicht siehst.',
                                'Klicke auf „OK“ und starte Thonny neu.',
                                'Öffne „Ansicht“ und aktiviere „Dateien“ und „Kommandozeile“, falls sie noch nicht sichtbar sind.',
                            ],
                        },
                    ],
                },
            },
            {
                slug: 'micropython-installieren',
                tab: 'MicroPython installieren',
                title: 'MicroPython installieren',
                summary: 'Thonny kann MicroPython direkt auf dem Pico 2 installieren. Du musst keine Datei von Hand herunterladen.',
                board: {
                    label: 'So geht’s in Thonny',
                    cards: [
                        {
                            title: 'MicroPython mit Thonny installieren',
                            steps: [
                                'Halte am Pico 2 die Taste BOOTSEL gedrückt und stecke das USB-Datenkabel ein. Lass die Taste los, sobald Windows das Laufwerk RP2350 anzeigt.',
                                'Klicke in Thonny ganz unten rechts auf den Eintrag mit der Python-Version. Wähle „MicroPython installieren …“ (auf Englisch „Install MicroPython…“).',
                                'Wähle bei „Target volume“ das Laufwerk RP2350. Wähle bei „MicroPython family“ RP2 und bei „variant“ Raspberry Pi Pico 2, nicht Pico 2 W.',
                                'Klicke auf „Install“ und warte, bis der Pico 2 neu startet. Schließe dann das Installationsfenster.',
                            ],
                        },
                    ],
                },
            },
        ],
    },
    {
        slug: 'ausprobieren',
        title: 'Ausprobieren',
        steps: [
            {
                slug: 'erste-micropython-befehle',
                tab: 'Erste Befehle',
                title: 'Erste Befehle in MicroPython',
                summary: 'Tippe die Befehle nacheinander unten in die Thonny-Shell. Der Pico führt jede Zeile aus, sobald du die Eingabetaste drückst.',
                board: {
                    label: 'Beispiel · Thonny-Shell',
                    codeLabel: 'Zwei MicroPython-Befehle und ihre Ausgaben',
                    code: '>>> print("Hallo Pico!")\nHallo Pico!\n>>> print(2 + 3)\n5',
                    cards: [
                        {
                            title: 'Text ausgeben',
                            text: 'Mit print() zeigt der Pico eine Ausgabe an. Text steht in Anführungszeichen.',
                        },
                        {
                            title: 'Rechnen',
                            text: 'Ohne Anführungszeichen berechnet der Pico zuerst 2 + 3 und zeigt dann das Ergebnis an.',
                        },
                    ],
                    note: 'Die Zeichen >>> zeigt Thonny an. Tippe nur den Befehl dahinter. Mit Strg+L leerst du die Anzeige der Thonny-Shell.',
                },
            },
            {
                slug: 'eingebaute-led',
                tab: 'LED',
                title: 'Die eingebaute LED steuern',
                summary: 'Das erste kleine Programm lässt die LED auf dem Pico kurz aufleuchten. Du brauchst keine zusätzlichen Bauteile.',
                board: {
                    label: 'Übung · Dein erstes Programm',
                    cards: [
                        {
                            title: 'Programm ausführen',
                            text: 'Kopiere den Code in den Editor oben in Thonny und starte ihn mit „Ausführen“. Die LED leuchtet eine Sekunde und geht dann wieder aus.',
                        },
                        {
                            title: 'Ändere die Dauer',
                            text: 'Ersetze die 1 in sleep(1) durch 3 und starte das Programm erneut. Wie lange leuchtet die LED jetzt?',
                        },
                    ],
                    codeLabel: 'MicroPython-Programm für die eingebaute LED',
                    annotatedCode: [
                        { code: 'from machine import Pin', explanation: 'Importiert Pin. Damit kannst du Anschlüsse des Pico steuern.' },
                        { code: 'from time import sleep', explanation: 'Importiert sleep. Damit kann das Programm eine Pause machen.' },
                        { code: '' },
                        {
                            code: 'led = Pin("LED", Pin.OUT)',
                            explanation: 'Richtet den Anschluss der eingebauten LED als Ausgang ein. Die Variable led steht danach für diesen Ausgang.',
                        },
                        { code: 'led.on()', explanation: 'Schaltet die LED ein.' },
                        { code: 'sleep(1)', explanation: 'Wartet eine Sekunde. Die LED bleibt dabei an.' },
                        { code: 'led.off()', explanation: 'Schaltet die LED wieder aus.' },
                    ],
                },
            },
        ],
    },
    {
        slug: 'grundbegriffe',
        title: 'Grundbegriffe',
        steps: [
            {
                slug: 'modul-und-import',
                tab: 'Modul & Import',
                title: 'Modul und Import',
                summary: 'Unser LED-Programm beginnt mit zwei Importen. So können wir die Hardware steuern und Wartezeiten einbauen, ohne den Code dafür selbst zu schreiben.',
                board: {
                    label: 'Code · Importe am Programmanfang',
                    codeLabel: 'Die zwei Importzeilen des LED-Programms',
                    code: 'from machine import Pin\nfrom time import sleep',
                    cards: [
                        {
                            title: 'Modul',
                            text: 'Ein Modul bündelt zusammengehörigen Code. Das Modul machine enthält Bausteine für die Hardware des Pico, time enthält Zeitfunktionen.',
                        },
                        {
                            title: 'Import',
                            text: 'Der Import macht Pin aus machine und sleep aus time direkt verfügbar.',
                            emphasis: 'Groß- und Kleinschreibung zählen: Pin ist nicht dasselbe wie pin. Schreibe auch from und import klein.',
                        },
                    ],
                },
            },
            {
                slug: 'klasse-objekt-variable',
                tab: 'Klasse, Objekt, Variable',
                title: 'Klasse, Objekt und Variable',
                summary: 'Mit einer einzigen Zeile richten wir den Ausgang der eingebauten LED ein. Dabei treffen die Begriffe Klasse, Objekt und Variable direkt aufeinander.',
                board: {
                    label: 'Code · Ausgang einrichten',
                    codeLabel: 'Eine Zeile zum Erzeugen des Pin-Objekts',
                    code: 'led = Pin("LED", Pin.OUT)',
                    cards: [
                        {
                            title: 'Klasse',
                            text: 'Pin ist eine Klasse, also eine Vorlage. Sie legt fest, was Pin-Objekte können und wie sie eingerichtet werden.',
                        },
                        {
                            title: 'Objekt',
                            text: 'Der Aufruf Pin("LED", Pin.OUT) erzeugt ein konkretes Pin-Objekt. Es ist nicht die LED selbst, sondern steuert ihren Anschluss.',
                        },
                        {
                            title: 'Variable',
                            text: 'Die Variable led verweist auf das erzeugte Objekt. Das Zeichen = weist der Variablen das Objekt zu.',
                        },
                    ],
                },
            },
            {
                slug: 'methoden-und-oop',
                tab: 'Methoden & OOP',
                title: 'Was ist objektorientierte Programmierung?',
                summary: 'Nun lassen wir das Objekt led etwas tun. Dazu rufen wir Methoden auf und legen mit einer eigenständigen Funktion eine Pause ein.',
                board: {
                    label: 'Code · LED ein- und ausschalten',
                    codeLabel: 'Drei Aufrufe zum Schalten der LED und Warten',
                    code: 'led.on()\nsleep(1)\nled.off()',
                    cards: [
                        {
                            title: 'Methode',
                            text: 'on() und off() sind Methoden: Wir rufen sie über den Punkt direkt am Objekt led auf. sleep(1) ist hier dagegen eine eigenständige Funktion, die nicht an einem Objekt hängt.',
                        },
                        {
                            title: 'Objektorientierte Programmierung',
                            text: 'Programme werden um Objekte herum aufgebaut. Objekte verbinden Zustand und Verhalten: Hier ist der Zustand des Ausgangs an oder aus, und Methoden ändern diesen Zustand. Wir verwenden eine vorhandene Klasse und müssen keine eigene schreiben.',
                        },
                    ],
                    note: 'Denkfrage: Welche Aufrufe ändern den Zustand der LED und welcher wartet nur?',
                },
            },
        ],
    },
]

function findSlugIndex(items, slug) {
    if (typeof slug !== 'string') return 0

    return Math.max(0, items.findIndex(item => item.slug === slug))
}

function resolveLocation(query) {
    const chapter = findSlugIndex(chapters, query?.chapter)
    const chapterSteps = chapters[chapter].steps
    const step = findSlugIndex(chapterSteps, query?.step)
    const pages = chapterSteps[step].board.pages ?? []
    const boardPage = findSlugIndex(pages, query?.page)

    return { chapter, step, boardPage }
}

const initialLocation = resolveLocation(props.locationQuery)
const chapterIndex = ref(initialLocation.chapter)
const stepIndex = ref(initialLocation.step)
const boardPageIndex = ref(initialLocation.boardPage)
const stepHeading = ref(null)
const boardPageHeading = ref(null)

const steps = computed(() => chapters[chapterIndex.value].steps)
const step = computed(() => steps.value[stepIndex.value])
const boardPages = computed(() => step.value.board.pages ?? [])
const boardPage = computed(() => boardPages.value[boardPageIndex.value])
const boardCards = computed(() => boardPage.value ? [boardPage.value] : step.value.board.cards)
const boardCode = computed(() => step.value.board.annotatedCode?.map(({ code }) => code).join('\n') ?? step.value.board.code)
const boardCodeNotes = computed(() => step.value.board.annotatedCode?.filter(({ explanation }) => explanation) ?? [])
const isFirstStep = computed(() => chapterIndex.value === 0 && stepIndex.value === 0 && boardPageIndex.value === 0)
const isLastStep = computed(() => chapterIndex.value === chapters.length - 1
    && stepIndex.value === steps.value.length - 1
    && boardPageIndex.value >= boardPages.value.length - 1)

watch(() => props.locationQuery, (query) => {
    if (!query) return

    const location = resolveLocation(query)
    if (location.chapter === chapterIndex.value && location.step === stepIndex.value
        && location.boardPage === boardPageIndex.value) return

    showLocation(location)
})

function emitLocation() {
    if (!props.locationQuery) return

    const currentChapter = chapters[chapterIndex.value]
    const currentStep = currentChapter.steps[stepIndex.value]
    const pages = currentStep.board.pages ?? []
    emit('navigate', {
        chapter: currentChapter.slug,
        step: currentStep.slug,
        page: pages.length ? pages[boardPageIndex.value]?.slug : undefined,
    })
}

async function showLocation({ chapter, step, boardPage }) {
    chapterIndex.value = chapter
    stepIndex.value = step
    boardPageIndex.value = boardPage
    await nextTick()
    const heading = boardPageHeading.value ?? stepHeading.value
    heading?.focus()
}

function goToChapter(index) {
    showStep(index, 0)
}

function goToStep(index) {
    showStep(chapterIndex.value, index)
}

function goToBoardPage(index) {
    if (index < 0 || index >= boardPages.value.length) return

    boardPageIndex.value = index
    emitLocation()
}

async function showStep(chapter, index, fromEnd = false) {
    if (chapter < 0 || chapter >= chapters.length) return
    if (index < 0 || index >= chapters[chapter].steps.length) return

    chapterIndex.value = chapter
    stepIndex.value = index
    boardPageIndex.value = fromEnd ? Math.max(0, boardPages.value.length - 1) : 0
    emitLocation()
    await nextTick()
    const heading = boardPageHeading.value ?? stepHeading.value
    heading?.focus()
}

async function move(direction) {
    const nextBoardPage = boardPageIndex.value + direction
    if (nextBoardPage >= 0 && nextBoardPage < boardPages.value.length) {
        boardPageIndex.value = nextBoardPage
        emitLocation()
        await nextTick()
        boardPageHeading.value?.focus()
        return
    }

    const nextStep = stepIndex.value + direction
    if (nextStep >= 0 && nextStep < steps.value.length) {
        await showStep(chapterIndex.value, nextStep, direction < 0)
        return
    }

    if (direction < 0 && chapterIndex.value > 0) {
        const previousChapter = chapterIndex.value - 1
        await showStep(previousChapter, chapters[previousChapter].steps.length - 1, true)
        return
    }

    if (direction > 0 && chapterIndex.value < chapters.length - 1) {
        await showStep(chapterIndex.value + 1, 0)
    }
}
</script>

<style scoped>
.raspberry-pi-lab {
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
.raspberry-pi-lab :is(h1, h2, h3, p, pre, ol, li) { margin: 0; }
.raspberry-pi-lab code { font-family: var(--mono); font-variant-ligatures: none; }
.raspberry-pi-lab button { cursor: pointer; }
.raspberry-pi-lab button:disabled { cursor: default; opacity: .46; }
.raspberry-pi-lab :is(a, button, h2, h3[tabindex]):focus-visible {
    outline: 2px solid #087c88;
    outline-offset: 3px;
}
.lab-header { display: flex; flex-wrap: wrap; align-items: flex-start; justify-content: space-between; gap: 12px; margin-bottom: 20px; }
.lab-header h1 { font-size: clamp(1.95rem, 3.9vw, 3.45rem); line-height: 1.07; letter-spacing: -.05em; font-weight: 780; }
.lab-header p { padding-top: 5px; color: var(--muted); }
.pdf-download { display: inline-flex; align-items: center; text-decoration: none; }
.lab-chapters { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 6px; margin-bottom: 14px; }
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
.lab-chapters button:not([aria-current]):hover, .step-nav button:not([aria-current]):hover { background: #eaf2f7; }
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
.step-nav__label { min-width: 0; white-space: normal; overflow-wrap: normal; word-break: normal; }
.step-nav button[aria-current] { background: var(--active); border-color: #9dcac5; color: #155654; }
.lesson-stage { min-width: 0; container: lab-lesson / inline-size; }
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
.board-content { display: grid; gap: 12px; padding: clamp(9px, 2vw, 17px); }
.board-stepper { padding: 6px; }
.board-stepper ol { display: grid; grid-template-columns: minmax(0, 1fr); gap: 4px; }
.board-stepper li { min-inline-size: 0; }
.board-stepper button { inline-size: 100%; }
@container (min-width: 470px) {
    .board-stepper ol { grid-template-columns: repeat(3, minmax(0, 1fr)); }
}
.pico-figure { inline-size: min(100%, 516px); margin: 0 auto; text-align: center; }
.pico-figure img { display: block; inline-size: 100%; block-size: auto; border-radius: 8px; }
.pico-figure figcaption { margin-top: 4px; color: var(--muted); font-size: .75rem; }
.pico-figure a { color: #155654; text-decoration: underline; }
.board-flow {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px 12px;
    padding: 10px clamp(10px, 1.6vw, 15px);
    border: 1px solid var(--line);
    border-radius: 8px;
    background: #eaf2f6;
    color: #36586e;
    font-size: .88rem;
    font-weight: 700;
}
.board-flow .flow-arrow { color: var(--accent); }
.code-example {
    max-width: 100%;
    margin: 0;
    padding: 10px 12px;
    border-radius: 7px;
    background: #162f41;
    color: #f0f7fb;
    font: .9rem/1.6 var(--mono);
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}
.code-notes h3 { margin-bottom: 4px; font-size: 1rem; font-weight: 730; }
.code-notes dl, .code-notes dd { margin: 0; }
.code-notes dl > div {
    display: grid;
    gap: 2px 14px;
    padding-block: 7px;
    border-bottom: 1px solid var(--line);
}
.code-notes dt { color: var(--accent); font-size: .88rem; font-weight: 650; overflow-wrap: anywhere; }
.code-notes dd { color: var(--ink); font-size: .9rem; }
@container (min-width: 550px) {
    .code-notes dl > div { grid-template-columns: minmax(0, 28ch) minmax(0, 1fr); align-items: baseline; }
}
.type-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
.type-grid--single { grid-template-columns: minmax(0, 1fr); }
.type-card {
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
.type-card a { color: #155654; font-size: .88rem; font-weight: 650; text-decoration: underline; }
.type-card p, .card-steps { color: var(--muted); font-size: .88rem; }
.card-steps { display: grid; gap: 5px; margin: 0; padding-inline-start: 1.35rem; }
.board-note {
    padding: 9px 11px;
    border: 1px solid var(--line);
    border-radius: 8px;
    background: #eaf2f6;
    color: var(--ink);
    font-size: .9rem;
}
.primary, .quiet-action {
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
.quiet-action:not(:disabled):hover { background: #edf4f8; }
.primary { background: var(--accent); border-color: var(--accent); color: white; }
.primary:not(:disabled):hover { background: #05535b; }
.lesson-actions { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 8px; padding-top: 14px; }

@container lab-lesson (min-width: 880px) {
    .lesson {
        display: grid;
        grid-template-columns: minmax(0, 1fr) minmax(0, 2.4fr);
        column-gap: clamp(14px, 2vw, 28px);
    }
    .lesson-header {
        padding: clamp(14px, 1.5vw, 22px);
        border: 1px solid var(--line);
        border-radius: 10px;
        background: #f5f8fa;
    }
    .lesson-actions { grid-column: 1 / -1; }
}
@container (max-width: 550px) {
    .type-grid { grid-template-columns: minmax(0, 1fr); }
}
@media (max-width: 550px) {
    .lab-chapters { grid-template-columns: minmax(0, 1fr); }
    .lab-header { margin-bottom: 12px; }
    .lesson-header p { font-size: .95rem; }
}
</style>
