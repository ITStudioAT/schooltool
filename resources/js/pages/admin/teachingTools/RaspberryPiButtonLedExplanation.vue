<template>
    <article
        class="button-led-explanation"
        :class="{ 'button-led-explanation--embedded': embedded }"
        :aria-labelledby="embedded ? undefined : 'raspberry-pi-button-led-title'"
    >
        <div class="button-led-topbar">
            <header v-if="!embedded" class="button-led-header">
                <h1 id="raspberry-pi-button-led-title">Button &amp; LED</h1>
            </header>
            <a
                class="button-led-pdf-download"
                :href="buttonLedPdf"
                download="button-led.pdf"
                target="_blank"
                rel="noopener"
            >Button &amp; LED als PDF</a>
        </div>

        <nav class="button-led-page-nav" aria-label="Projektseiten">
            <button
                v-for="page in menuPages"
                :key="page.slug"
                type="button"
                class="button-led-page-button"
                :aria-current="currentPage.number === page.number ? 'step' : undefined"
                @click="goToPage(page.slug)"
            >{{ page.number }} · {{ page.title }}</button>
        </nav>

        <section v-if="currentPage.number === 1" class="button-led-section" aria-labelledby="button-led-goal-title">
            <div class="button-led-goal-layout">
                <div class="button-led-goal-copy">
                    <h2 id="button-led-goal-title" ref="sectionHeading" tabindex="-1">Ziel</h2>
                    <p class="button-led-lead">Die eingebaute LED leuchtet, solange du den Taster gedrückt hältst.</p>
                    <p class="button-led-description">
                        Du steuerst die LED auf dem Pico 2 mit einem Drucktaster. Sobald du ihn loslässt, geht die LED aus.
                        Das ist ein Momenttaster: Er rastet nicht ein.
                    </p>
                </div>

                <div class="button-led-states" role="list" aria-label="LED-Zustände">
                    <div class="button-led-state" role="listitem">
                        <svg
                            class="button-led-state-icon"
                            viewBox="0 0 48 48"
                            aria-hidden="true"
                            focusable="false"
                        >
                            <rect x="11" y="5" width="26" height="38" rx="5" fill="#155654" stroke="#b8d3dd" stroke-width="2" />
                            <rect x="19" y="3" width="10" height="7" rx="2" fill="#b8d3dd" />
                            <rect x="20" y="25" width="9" height="9" rx="2" fill="#193247" stroke="#b8d3dd" />
                            <circle cx="24" cy="17" r="4" fill="#c2ffb3" />
                            <path d="M16 17h-3m22 0h-3" stroke="#c2ffb3" stroke-width="2" stroke-linecap="round" />
                        </svg>
                        <strong>Gedrückt</strong>
                        <span class="button-led-state-tag button-led-state-tag--on">LED an</span>
                    </div>

                    <div class="button-led-state" role="listitem">
                        <svg
                            class="button-led-state-icon"
                            viewBox="0 0 48 48"
                            aria-hidden="true"
                            focusable="false"
                        >
                            <rect x="11" y="5" width="26" height="38" rx="5" fill="#155654" stroke="#b8d3dd" stroke-width="2" />
                            <rect x="19" y="3" width="10" height="7" rx="2" fill="#b8d3dd" />
                            <rect x="20" y="25" width="9" height="9" rx="2" fill="#193247" stroke="#b8d3dd" />
                            <circle cx="24" cy="17" r="4" fill="#193247" stroke="#b8d3dd" />
                        </svg>
                        <strong>Losgelassen</strong>
                        <span class="button-led-state-tag button-led-state-tag--off">LED aus</span>
                    </div>
                </div>
            </div>
        </section>

        <section v-else-if="currentPage.number === 2" class="button-led-section" aria-labelledby="button-led-contacts-title">
            <h2 id="button-led-contacts-title" ref="sectionHeading" tabindex="-1">{{ currentPage.title }}</h2>
            <nav class="button-led-page-nav" aria-label="Teilseiten zu Taster verstehen">
                <button
                    v-for="(page, index) in buttonPages"
                    :key="page.slug"
                    type="button"
                    class="button-led-page-button"
                    :aria-current="currentPage.slug === page.slug ? 'step' : undefined"
                    @click="goToPage(page.slug)"
                >{{ index + 1 }} · {{ page.partTitle }}</button>
            </nav>
            <PushButtonContacts :show-breadboard="currentPage.slug === 'taster-steckbrett'" />
        </section>

        <section v-else-if="currentPage.number === 3" class="button-led-section" aria-labelledby="button-led-material-title">
            <h2 id="button-led-material-title" ref="sectionHeading" tabindex="-1">Materialliste</h2>
            <div class="button-led-material-list">
                <ul>
                    <li class="button-led-material-pico">
                        <div><strong>1</strong> Raspberry Pi Pico 2 mit Stiftleisten</div>
                        <img :src="picoImage" width="1032" height="416" alt="">
                    </li>
                    <li class="button-led-material-switch">
                        <div><strong>1</strong> vierbeiniger Drucktaster</div>
                        <svg viewBox="0 0 180 136" aria-hidden="true" focusable="false">
                            <path d="M65 36V14 M115 36V14 M65 100v22 M115 100v22" stroke="#7d9197" stroke-width="9" stroke-linecap="round" />
                            <rect x="49" y="28" width="82" height="80" rx="10" fill="#334348" stroke="#202d32" stroke-width="3" />
                            <rect x="60" y="38" width="60" height="60" rx="8" fill="#596a70" />
                            <circle cx="90" cy="68" r="20" fill="#785243" stroke="#322623" stroke-width="3" />
                            <path d="M81 63a10 10 0 0 1 11-5" fill="none" stroke="#ad8068" stroke-linecap="round" stroke-width="2" />
                        </svg>
                    </li>
                    <li class="button-led-material-board">
                        <div><strong>1</strong> Steckbrett mit Mittelgraben (mindestens 36 Spalten)</div>
                        <svg viewBox="0 0 640 224" aria-hidden="true" focusable="false">
                            <rect x="12" y="12" width="616" height="200" rx="14" fill="#edf1f0" stroke="#abbcbe" stroke-width="2" />
                            <rect x="14" y="102" width="612" height="20" fill="#dbe4e4" />
                            <path d="M28 23H612 M28 201H612" stroke="#be6d6c" />
                            <path d="M28 48H612 M28 176H612" stroke="#779bbf" />
                            <g fill="none" stroke="#c3cece" stroke-width="7" stroke-linecap="round" stroke-dasharray="0.1 15.9">
                                <path v-for="row in materialBoardRows" :key="row" :d="`M40 ${row}H600`" />
                            </g>
                            <g fill="none" stroke="#526468" stroke-width="3.5" stroke-linecap="round" stroke-dasharray="0.1 15.9">
                                <path v-for="row in materialBoardRows" :key="row" :d="`M40 ${row}H600`" />
                            </g>
                        </svg>
                    </li>
                    <li class="button-led-material-resistors">
                        <div><strong>2</strong> Widerstände mit je <strong>10 kΩ</strong></div>
                        <svg viewBox="0 0 300 112" aria-hidden="true" focusable="false">
                            <g v-for="row in [35, 77]" :key="row" :transform="`translate(0 ${row})`">
                                <path d="M24 0H276" stroke="#7a8a91" stroke-width="4" stroke-linecap="round" />
                                <rect x="102" y="-13" width="96" height="26" rx="12" fill="#cde4e4" stroke="#537573" stroke-width="2" />
                                <path d="M117-11v22 M181-11v22" stroke="#815338" stroke-width="6" />
                                <path d="M132-11v22 M147-11v22" stroke="#252b32" stroke-width="6" />
                                <path d="M162-11v22" stroke="#bf493d" stroke-width="6" />
                            </g>
                        </svg>
                    </li>
                    <li class="button-led-material-jumpers">
                        <div><strong>3</strong> Jumperkabel: rot, grün und schwarz</div>
                        <svg viewBox="0 0 300 112" aria-hidden="true" focusable="false">
                            <g v-for="(color, index) in materialJumperColors" :key="color" :transform="`translate(0 ${18 + index * 36})`">
                                <path d="M31 0H269" :stroke="color" stroke-width="6" stroke-linecap="round" />
                                <path d="M12 0H34 M266 0H288" stroke="#7a8a91" stroke-width="3" stroke-linecap="round" />
                                <path d="M34 0H53 M247 0H266" stroke="#28383e" stroke-width="10" stroke-linecap="round" />
                            </g>
                        </svg>
                    </li>
                </ul>
            </div>
        </section>

        <section v-else-if="currentPage.number === 4" class="button-led-section" aria-labelledby="button-led-assembly-title">
            <h2 id="button-led-assembly-title" ref="sectionHeading" tabindex="-1">Zusammenbau</h2>
            <div class="button-led-safety" role="note">
                <strong>Nur ohne Strom verkabeln.</strong> Zieh das USB-Kabel vor dem Aufbau und vor jeder Änderung ab.
                Steck es erst nach der Kontrolle wieder ein.
            </div>
            <ButtonLedWiringGuide />
            <details class="button-led-pinout">
                <summary>Pinbelegung des Pico 2 nachschlagen</summary>
                <div class="button-led-pinout-body">
                    <p>Die <strong>Pin-Nummer</strong> zeigt den Platz auf der Platine. Für diesen Aufbau brauchst du drei Anschlüsse:</p>
                    <ul>
                        <li><strong>Pin 36 – 3V3 (OUT):</strong> Hier beginnt das rote Kabel zum Pull-up-Widerstand.</li>
                        <li><strong>Pin 17 – GP13:</strong> Hier liest der Pico 2 den Taster über den Schutzwiderstand.</li>
                        <li><strong>Pin 18 – GND:</strong> Hier beginnt das schwarze Kabel zum anderen Kontaktpaar des Tasters.</li>
                    </ul>
                    <figure>
                        <a :href="pinoutImage" target="_blank" rel="noopener" aria-label="Pinbelegung in Originalgröße öffnen">
                            <img
                                :src="pinoutImage"
                                width="859"
                                height="974"
                                loading="lazy"
                                alt="Vollständige Pinbelegung des Raspberry Pi Pico 2 mit USB-Buchse oben und Farblegende."
                            >
                        </a>
                        <figcaption>
                            <a href="https://datasheets.raspberrypi.com/pico/pico-2-datasheet.pdf" target="_blank" rel="noopener">Offizielles Datenblatt zum Pico 2</a>
                        </figcaption>
                    </figure>
                </div>
            </details>
        </section>

        <section v-else-if="currentPage.number === 5" class="button-led-section" aria-labelledby="button-led-programming-title">
            <h2 id="button-led-programming-title" ref="sectionHeading" tabindex="-1">Programmierung</h2>
            <p>
                Schließe das Micro-USB-Datenkabel erst nach der Kontrolle des Aufbaus an und starte diesen Code in Thonny.
                Die LED leuchtet zum Start eine Sekunde. Danach leuchtet sie nur beim Drücken des Tasters.
                Beendest du das Programm mit Strg+C, leuchtet die LED noch eine halbe Sekunde und geht dann aus.
            </p>
            <figure class="button-led-code-card" aria-labelledby="button-led-code-title">
                <figcaption id="button-led-code-title">MicroPython-Programm · für Thonny</figcaption>
                <div class="button-led-code-layout">
                    <ol class="button-led-line-numbers" aria-hidden="true">
                        <li v-for="line in programLineCount" :key="line">{{ line }}</li>
                    </ol>
                    <pre class="button-led-code"><code>{{ buttonProgram }}</code></pre>
                </div>
            </figure>
        </section>

        <section v-else-if="currentPage.number === 6" class="button-led-section" aria-labelledby="button-led-extension-title">
            <h2 id="button-led-extension-title" ref="sectionHeading" tabindex="-1">{{ currentPage.partTitle }}</h2>
            <nav class="button-led-page-nav" aria-label="Teilseiten zu Erweiterung">
                <button
                    v-for="(page, index) in extensionPages"
                    :key="page.slug"
                    type="button"
                    class="button-led-page-button"
                    :aria-current="currentPage.slug === page.slug ? 'step' : undefined"
                    @click="goToPage(page.slug)"
                >{{ currentPage.number }}.{{ index + 1 }} · {{ page.partTitle }}</button>
            </nav>

            <template v-if="currentPage.slug === 'erweiterung'">
                <section class="button-led-extension-block" aria-labelledby="button-led-ext-goal-title">
                    <h3 id="button-led-ext-goal-title">Ziel</h3>
                    <p class="button-led-description">
                        Der Taster schaltet die eingebaute LED und die neue rote LED gemeinsam ein, solange du ihn drückst.
                        Die rote LED kommt an <strong>GP15</strong> (physischer Pin 20, H20). Der Taster an GP13 bleibt unverändert.
                    </p>
                </section>

                <section class="button-led-extension-block" aria-labelledby="button-led-ext-material-title">
                    <h3 id="button-led-ext-material-title">Zusätzliches Material</h3>
                    <ul>
                        <li><strong>1 rote LED</strong> – das lange Bein ist die Anode (+), das kurze Bein die Kathode (−, oft an der abgeflachten Gehäuseseite).</li>
                        <li><strong>1 Vorwiderstand mit 330 Ω</strong> für die rote LED</li>
                        <li><strong>2 Jumperkabel</strong> für GP15 und GND</li>
                    </ul>
                </section>
            </template>

            <div v-else-if="currentPage.slug === 'erweiterung-aufbau'" class="button-led-extension-block">
                <div class="button-led-safety" role="note">
                    <strong>USB vor dem Stecken abziehen.</strong>
                </div>
                <ButtonLedWiringGuide mode="extension" />
            </div>

            <template v-else-if="currentPage.slug === 'erweiterung-programm'">
                <section class="button-led-extension-block" aria-labelledby="button-led-ext-program-title">
                    <h3 id="button-led-ext-program-title">Programm erweitern</h3>
                    <ul class="button-led-card-grid button-led-program-grid" role="list">
                        <li class="button-led-mini-card">
                            <h4><span class="button-led-step-num">1</span> <span class="button-led-step-dot" aria-hidden="true">·</span> <span class="button-led-step-name">Ausgang</span></h4>
                            <div class="button-led-mini-code"><code>Pin(15, Pin.OUT)</code></div>
                            <div class="button-led-mini-text">GP15 steuert die rote LED.</div>
                        </li>
                        <li class="button-led-mini-card">
                            <h4><span class="button-led-step-num">2</span> <span class="button-led-step-dot" aria-hidden="true">·</span> <span class="button-led-step-name">Taster</span></h4>
                            <div class="button-led-mini-code">
                                <code>led_15.on()</code>
                                <span class="button-led-mini-sep" aria-hidden="true">/</span>
                                <code>led_15.off()</code>
                            </div>
                            <div class="button-led-mini-text">Drücken: an. Loslassen: aus.</div>
                        </li>
                        <li class="button-led-mini-card">
                            <h4><span class="button-led-step-num">3</span> <span class="button-led-step-dot" aria-hidden="true">·</span> <span class="button-led-step-name">Programmende</span></h4>
                            <div class="button-led-mini-code"><code>finally</code></div>
                            <div class="button-led-mini-text">Strg+C: Die rote LED geht sofort aus.</div>
                        </li>
                    </ul>
                    <p class="button-led-code-instruction">
                        Kopiere diesen vollständigen Code in Thonny und ersetze damit dein bisheriges Programm.
                    </p>
                    <figure class="button-led-code-card" aria-labelledby="button-led-extension-code-title">
                        <figcaption id="button-led-extension-code-title">MicroPython-Programm mit roter LED · für Thonny</figcaption>
                        <div class="button-led-code-layout">
                            <ol class="button-led-line-numbers" aria-hidden="true">
                                <li v-for="line in extensionProgramLineCount" :key="line">{{ line }}</li>
                            </ol>
                            <pre class="button-led-code"><code>{{ extensionProgram }}</code></pre>
                        </div>
                    </figure>
                </section>

                <section class="button-led-extension-block" aria-labelledby="button-led-ext-check-title">
                    <h3 id="button-led-ext-check-title">Abschluss-Solltest</h3>
                    <p class="button-led-test-prep">Vergleiche den Aufbau mit 6.2, bevor du USB anschließt.</p>
                    <ol class="button-led-card-grid button-led-test-grid" role="list">
                        <li class="button-led-mini-card">
                            <div class="button-led-test-head">
                                <span class="button-led-test-num" aria-hidden="true">01</span>
                                <h4>Starten</h4>
                            </div>
                            <div class="button-led-mini-condition">Taster nicht drücken</div>
                            <dl class="button-led-mini-states">
                                <div><dt>Eingebaute LED</dt><dd class="button-led-state-chip button-led-state-chip--time">1 s an</dd></div>
                                <div><dt>Rote LED</dt><dd class="button-led-state-chip button-led-state-chip--off">aus</dd></div>
                            </dl>
                        </li>
                        <li class="button-led-mini-card">
                            <div class="button-led-test-head">
                                <span class="button-led-test-num" aria-hidden="true">02</span>
                                <h4>Drücken</h4>
                            </div>
                            <div class="button-led-mini-condition">Solange du den Taster hältst</div>
                            <dl class="button-led-mini-states">
                                <div><dt>Eingebaute LED</dt><dd class="button-led-state-chip button-led-state-chip--on">an</dd></div>
                                <div><dt>Rote LED</dt><dd class="button-led-state-chip button-led-state-chip--on">an</dd></div>
                            </dl>
                        </li>
                        <li class="button-led-mini-card">
                            <div class="button-led-test-head">
                                <span class="button-led-test-num" aria-hidden="true">03</span>
                                <h4>Loslassen</h4>
                            </div>
                            <div class="button-led-mini-condition">Taster loslassen</div>
                            <dl class="button-led-mini-states">
                                <div><dt>Eingebaute LED</dt><dd class="button-led-state-chip button-led-state-chip--off">aus</dd></div>
                                <div><dt>Rote LED</dt><dd class="button-led-state-chip button-led-state-chip--off">aus</dd></div>
                            </dl>
                        </li>
                        <li class="button-led-mini-card">
                            <div class="button-led-test-head">
                                <span class="button-led-test-num" aria-hidden="true">04</span>
                                <h4>Beenden</h4>
                            </div>
                            <div class="button-led-mini-condition">Strg+C bei gedrücktem Taster</div>
                            <dl class="button-led-mini-states">
                                <div><dt>Rote LED</dt><dd class="button-led-state-chip button-led-state-chip--off">sofort aus</dd></div>
                                <div><dt>Eingebaute LED</dt><dd class="button-led-state-chip button-led-state-chip--time">0,5 s an, dann aus</dd></div>
                            </dl>
                            <div class="button-led-mini-code button-led-mini-terminal"><code>Programm beendet.</code></div>
                        </li>
                    </ol>
                </section>
            </template>
        </section>

        <div class="button-led-page-actions">
            <button
                type="button"
                class="button-led-page-action"
                :disabled="isFirstPage"
                @click="goToAdjacentPage(-1)"
            >Zurück</button>
            <p class="button-led-page-status" aria-live="polite">
                Seite {{ currentPage.number }} von {{ menuPages.length }}
                <template v-if="currentPage.number === 2">· Teil {{ buttonPages.indexOf(currentPage) + 1 }} von {{ buttonPages.length }}</template>
                <template v-else-if="currentPage.number === 6">· Teil {{ extensionPages.indexOf(currentPage) + 1 }} von {{ extensionPages.length }}</template>
            </p>
            <button
                type="button"
                class="button-led-page-action button-led-page-action--next"
                :disabled="isLastPage"
                @click="goToAdjacentPage(1)"
            >Weiter</button>
        </div>
    </article>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import picoImage from '../../../../images/teaching-tools/raspberry-pi-pico-2.png'
import pinoutImage from '../../../../images/teaching-tools/raspberry-pi-pico-2-pinout.png'
import ButtonLedWiringGuide from './ButtonLedWiringGuide.vue'
import PushButtonContacts from './PushButtonContacts.vue'
import buttonLedPdf from './button-led.pdf?url'

const props = defineProps({
    embedded: {
        type: Boolean,
        default: false,
    },
    locationQuery: {
        type: Object,
        default: null,
    },
})
const emit = defineEmits(['navigate'])

const materialBoardRows = [30, 40, 56, 66, 76, 86, 96, 128, 138, 148, 158, 168, 184, 194]
const materialJumperColors = ['#c72f35', '#267943', '#252b32']

const buttonProgram = `from machine import Pin
from time import sleep

led = Pin("LED",Pin.OUT)
button = Pin(13,Pin.IN)

# 1 Sekunde leuchten bei Programmstart
led.on()
sleep(1)
led.off()

try:
    # Den Taster laufend abfragen. Gedrückt liefert er 0.
    while True:

        if button.value() == 0:
            led.on()
        else:
            led.off()

except KeyboardInterrupt:
    # Beim Unterbrechen mit Strg+C eine Meldung ausgeben.
    print("Programm beendet.")

finally:
    # Zum Abschluss leuchtet die LED eine halbe Sekunde und geht dann aus.
    led.on()
    sleep(0.5)
    led.off()`
const programLineCount = buttonProgram.split('\n').length

const extensionProgram = `from machine import Pin
from time import sleep

led = Pin("LED", Pin.OUT)
button = Pin(13, Pin.IN)
led_15 = Pin(15, Pin.OUT)
led_15.off()

# Beim Programmstart leuchtet die eingebaute LED eine Sekunde.
led.on()
sleep(1)
led.off()

try:
    # Den Taster laufend abfragen. Gedrückt liefert er 0, dann leuchten beide LEDs dauerhaft.
    while True:
        if button.value() == 0:
            led.on()
            led_15.on()
        else:
            led.off()
            led_15.off()

except KeyboardInterrupt:
    print("Programm beendet.")

finally:
    led_15.off()
    # Abschlusszeichen: Die eingebaute LED leuchtet 0,5 s und geht dann aus.
    led.on()
    sleep(0.5)
    led.off()`
const extensionProgramLineCount = extensionProgram.split('\n').length

const pages = [
    { number: 1, slug: 'ziel', title: 'Ziel' },
    { number: 2, slug: 'taster', title: 'Taster verstehen', partTitle: 'So schaltet der Taster' },
    { number: 2, slug: 'taster-steckbrett', title: 'Steckbrett und Messwerte', partTitle: 'Steckbrett und Messwerte', subpage: true },
    { number: 3, slug: 'material', title: 'Material' },
    { number: 4, slug: 'zusammenbau', title: 'Zusammenbau' },
    { number: 5, slug: 'programmierung', title: 'Programmierung' },
    { number: 6, slug: 'erweiterung', title: 'Erweiterung', partTitle: 'Ziel & Material' },
    { number: 6, slug: 'erweiterung-aufbau', title: 'Aufbau', partTitle: 'Aufbau', subpage: true },
    { number: 6, slug: 'erweiterung-programm', title: 'Programm & Test', partTitle: 'Programm & Test', subpage: true },
]
const menuPages = pages.filter(page => !page.subpage)
const buttonPages = pages.filter(page => page.number === 2)
const extensionPages = pages.filter(page => page.number === 6)
const localPageSlug = ref(pages[0].slug)
const sectionHeading = ref(null)
const currentPage = computed(() => {
    const slug = props.locationQuery ? props.locationQuery.page : localPageSlug.value
    return pages.find(page => page.slug === slug) ?? pages[0]
})
const currentPageIndex = computed(() => pages.indexOf(currentPage.value))
const isFirstPage = computed(() => currentPageIndex.value === 0)
const isLastPage = computed(() => currentPageIndex.value === pages.length - 1)

function goToPage(slug) {
    if (!slug || slug === currentPage.value.slug) return

    if (props.locationQuery) {
        emit('navigate', { page: slug })
    } else {
        localPageSlug.value = slug
    }
}

function goToAdjacentPage(offset) {
    goToPage(pages[currentPageIndex.value + offset]?.slug)
}

watch(currentPage, () => {
    const heading = sectionHeading.value
    heading?.focus({ preventScroll: true })
    heading?.scrollIntoView?.({ block: 'start', behavior: 'auto' })
}, { flush: 'post' })
</script>

<style scoped>
.button-led-explanation {
    --ink: #193247;
    --muted: #4a6374;
    --line: #cddbe4;
    --accent: #006b70;
    --active: #e0f3f0;
    --body-size: 1.125rem;
    --control-size: 1.0625rem;
    --note-size: 1rem;
    width: min(100%, 1080px);
    margin-inline: auto;
    padding: clamp(14px, 2.4vw, 28px);
    border: 1px solid var(--line);
    border-radius: 16px;
    background: #f5f8fa;
    color: var(--ink);
    font: var(--body-size)/1.55 'Segoe UI', sans-serif;
}
.button-led-explanation--embedded {
    width: 100%;
    padding: 0;
    border: 0;
    border-radius: 0;
    background: transparent;
}
.button-led-explanation :is(h1, h2, p, ul, figure) {
    margin: 0;
}
.button-led-topbar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px 16px;
    margin-bottom: 14px;
}
.button-led-pdf-download {
    display: inline-flex;
    align-items: center;
    min-height: 44px;
    margin-inline-start: auto;
    padding: 8px 13px;
    border: 1px solid var(--line);
    border-radius: 8px;
    background: white;
    color: var(--accent);
    font-size: var(--control-size);
    font-weight: 700;
    text-decoration: none;
}
.button-led-pdf-download:hover {
    background: var(--active);
    text-decoration: underline;
}
.button-led-pdf-download:focus-visible {
    outline: 3px solid var(--accent);
    outline-offset: 3px;
}
.button-led-header h1 {
    font-size: clamp(1.75rem, 3.2vw, 2.4rem);
    line-height: 1.12;
    letter-spacing: -.025em;
    font-weight: 780;
}
.button-led-explanation :where(button) {
    font: inherit;
    cursor: pointer;
}
.button-led-explanation button:disabled {
    cursor: default;
}
.button-led-explanation button:focus-visible {
    outline: 3px solid var(--accent);
    outline-offset: 3px;
}
.button-led-page-nav {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 12px;
}
.button-led-page-button {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-height: 44px;
    padding: 8px 16px;
    border: 1px solid var(--line);
    border-radius: 8px;
    background: white;
    color: var(--ink);
    font-size: var(--control-size);
    font-weight: 700;
    line-height: 1.2;
}
.button-led-page-button:hover:not([aria-current]) {
    background: #eaf4f3;
    border-color: #8bbdb8;
}
.button-led-page-button[aria-current="step"] {
    background: var(--accent);
    border-color: var(--accent);
    color: white;
}
.button-led-section {
    min-width: 0;
    padding: clamp(14px, 3vw, 28px);
    border: 1px solid var(--line);
    border-radius: 12px;
    background: white;
}
.button-led-section h2 {
    width: fit-content;
    max-width: 100%;
    margin-bottom: 12px;
    font-size: clamp(1.35rem, 2.4vw, 1.5rem);
    font-weight: 760;
    line-height: 1.2;
    letter-spacing: -.015em;
    scroll-margin-top: 120px;
}
.button-led-section h2:focus {
    outline: 2px solid var(--accent);
    outline-offset: 4px;
    border-radius: 4px;
}
.button-led-goal-layout {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 320px), 1fr));
    align-items: center;
    gap: clamp(16px, 3vw, 28px);
}
.button-led-goal-copy {
    min-width: 0;
}
.button-led-lead {
    max-width: 26ch;
    color: var(--ink);
    font-size: clamp(1.5rem, 2.8vw, 2rem);
    font-weight: 780;
    line-height: 1.15;
    letter-spacing: -.025em;
    text-wrap: balance;
}
.button-led-description {
    max-width: 62ch;
    margin-top: 12px;
    color: var(--muted);
    font-size: var(--body-size);
    line-height: 1.55;
}
.button-led-states {
    display: grid;
    gap: 10px;
    min-width: 0;
    padding: 14px;
    border-radius: 10px;
    background: var(--ink);
}
.button-led-state {
    display: grid;
    grid-template-columns: 44px minmax(0, 1fr) auto;
    align-items: center;
    gap: 12px;
    padding: 12px 14px;
    border: 1px solid #3b617a;
    border-radius: 8px;
    background: #25475e;
    color: #ffffff;
}
.button-led-state strong {
    font-size: var(--body-size);
    font-weight: 700;
}
.button-led-state-icon {
    display: block;
    width: 44px;
    height: 44px;
}
.button-led-state-tag {
    padding: 4px 11px;
    border-radius: 999px;
    font-size: var(--note-size);
    font-weight: 700;
    line-height: 1.3;
    white-space: nowrap;
}
.button-led-state-tag--on {
    background: #ffd54f;
    color: #193247;
}
.button-led-state-tag--off {
    border: 1px solid #b8c7d1;
    background: transparent;
    color: #f0f7fb;
}
.button-led-material-list {
    overflow: hidden;
    border: 1px solid var(--line);
    border-radius: 10px;
}
.button-led-material-list ul {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 1px;
    padding: 0;
    background: var(--line);
    list-style: none;
}
.button-led-material-list li {
    display: grid;
    grid-template-rows: auto 1fr;
    gap: 10px;
    min-width: 0;
    padding: clamp(10px, 2vw, 18px);
    background: #fff;
    line-height: 1.35;
}
.button-led-material-board {
    grid-column: 1 / -1;
}
.button-led-material-list :is(img, svg) {
    display: block;
    align-self: center;
    justify-self: center;
    width: 100%;
    height: auto;
}
.button-led-material-pico img { max-width: 360px; }
.button-led-material-switch svg { max-width: 142px; }
.button-led-material-board svg { max-width: 640px; }
.button-led-material-resistors svg,
.button-led-material-jumpers svg { max-width: 280px; }
@media (max-width: 375px) {
    .button-led-material-list ul {
        grid-template-columns: minmax(0, 1fr);
    }
}
.button-led-safety {
    margin-bottom: 16px;
    padding: 10px 14px;
    border: 1px solid #bd770c;
    border-radius: 8px;
    background: #fff7e2;
    color: #693b11;
}
.button-led-pinout {
    margin-top: 16px;
    padding-inline: 12px;
    border: 1px solid var(--line);
    border-radius: 8px;
}
.button-led-pinout summary {
    min-height: 44px;
    padding-block: 9px;
    color: var(--accent);
    font-weight: 700;
    cursor: pointer;
}
.button-led-pinout :is(summary, a):focus-visible {
    outline: 2px solid var(--accent);
    outline-offset: 3px;
}
.button-led-pinout-body {
    display: grid;
    gap: 10px;
    padding-bottom: 12px;
}
.button-led-pinout-body ul {
    padding-inline-start: 1.25rem;
}
.button-led-pinout figure img {
    display: block;
    width: min(100%, 640px);
    height: auto;
}
.button-led-pinout figure > a {
    display: block;
    width: fit-content;
    max-width: 100%;
}
.button-led-pinout figcaption {
    margin-top: 6px;
    font-size: var(--note-size);
}
.button-led-pinout figcaption a {
    color: var(--accent);
}
.button-led-section .button-led-code-card {
    min-width: 0;
    margin-top: 12px;
    overflow: hidden;
    border: 1px solid #afc5d2;
    border-radius: 10px;
}
.button-led-code-card figcaption {
    padding: 6px 14px;
    background: #19384e;
    color: #ffffff;
    font-size: var(--note-size);
    font-weight: 700;
}
.button-led-code-layout {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr);
    background: #162f41;
    color: #f0f7fb;
    font: .9375rem/1.65 Consolas, monospace;
    tab-size: 4;
}
.button-led-line-numbers,
.button-led-code {
    margin: 0;
    padding: 14px 16px;
    font: inherit;
}
.button-led-line-numbers {
    padding-inline: 12px;
    border-inline-end: 1px solid #39556a;
    color: #aeccdf;
    text-align: end;
    list-style: none;
    user-select: none;
}
.button-led-code {
    min-width: 0;
    overflow-x: auto;
    white-space: pre;
}
.button-led-code > code {
    font: inherit;
}
.button-led-page-actions {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: 10px;
    margin-top: 14px;
}
.button-led-page-action {
    min-height: 44px;
    padding: 8px 18px;
    border: 1px solid var(--line);
    border-radius: 8px;
    background: white;
    color: var(--ink);
    font-size: var(--control-size);
    font-weight: 700;
}
.button-led-page-action:hover:not(:disabled) {
    background: #eaf4f3;
    border-color: #8bbdb8;
}
.button-led-page-action--next {
    border-color: var(--accent);
    background: var(--accent);
    color: white;
}
.button-led-page-action--next:hover:not(:disabled) {
    border-color: #00565a;
    background: #00565a;
}
.button-led-page-action:disabled {
    border-color: var(--line);
    background: #eef3f6;
    color: #52697a;
}
.button-led-page-status {
    min-width: 0;
    color: var(--ink);
    font-size: var(--note-size);
    font-weight: 650;
    font-variant-numeric: tabular-nums;
    text-align: center;
}
.button-led-extension-block {
    min-width: 0;
    margin-top: 18px;
}
.button-led-extension-block h3 {
    margin: 0 0 8px;
    font-size: 1.15rem;
    font-weight: 740;
    line-height: 1.3;
    letter-spacing: -.01em;
}
.button-led-extension-block p {
    margin: 0;
}
.button-led-extension-block p + p,
.button-led-extension-block ul + p {
    margin-top: 8px;
}
.button-led-extension-block ul,
.button-led-extension-block ol {
    margin: 8px 0 0;
    padding: 0 0 0 1.35rem;
}
.button-led-extension-block li + li {
    margin-top: 5px;
}
.button-led-extension-block code {
    font-family: Consolas, monospace;
    font-size: .9em;
    overflow-wrap: anywhere;
}
.button-led-extension-block .button-led-safety {
    margin-top: 10px;
}
.button-led-extension-block .button-led-wiring-guide {
    margin-top: 12px;
}
.button-led-extension-block .button-led-card-grid {
    display: grid;
    gap: 16px;
    margin: 12px 0 0;
    padding: 0;
    list-style: none;
}
.button-led-extension-block .button-led-program-grid {
    grid-template-columns: repeat(auto-fit, minmax(min(100%, max(12rem, 29%)), 1fr));
    gap: 14px;
}
.button-led-extension-block .button-led-test-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
}
.button-led-extension-block .button-led-card-grid > li {
    margin: 0;
}
.button-led-mini-card {
    display: flex;
    flex-direction: column;
    align-items: stretch;
    gap: 10px;
    min-width: 0;
    padding: 16px;
    border: 1px solid #bdd1de;
    border-radius: 12px;
    background: #ffffff;
    box-shadow: 0 1px 2px rgba(25, 50, 71, .05);
    color: var(--ink);
}
.button-led-mini-card h4 {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    margin: 0;
    color: var(--ink);
    font-size: 1.0625rem;
    font-weight: 750;
    line-height: 1.25;
}
.button-led-step-num {
    display: inline-flex;
    flex: none;
    align-items: center;
    justify-content: center;
    width: 1.75rem;
    height: 1.75rem;
    border-radius: 7px;
    background: var(--accent);
    color: #ffffff;
    font-size: .95rem;
    font-weight: 800;
    font-variant-numeric: tabular-nums;
    line-height: 1;
}
.button-led-step-dot {
    display: none;
}
.button-led-step-name {
    min-width: 0;
    overflow-wrap: break-word;
}
.button-led-mini-code {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 4px 8px;
    min-width: 0;
}
.button-led-program-grid .button-led-mini-code {
    padding: 9px 12px;
    border: 1px solid #c4d8e4;
    border-radius: 8px;
    background: #eef5f9;
}
.button-led-extension-block .button-led-mini-code code {
    padding: 0;
    border: 0;
    border-radius: 0;
    background: transparent;
    color: #143349;
    font-family: Consolas, monospace;
    font-size: .875rem;
    font-weight: 700;
    line-height: 1.4;
    overflow-wrap: anywhere;
}
.button-led-mini-sep {
    color: #5d7a8c;
    font-family: Consolas, monospace;
    font-size: .8125rem;
    font-weight: 700;
}
.button-led-mini-text {
    color: var(--ink);
    font-size: var(--note-size);
    line-height: 1.45;
}
.button-led-test-head {
    display: flex;
    align-items: center;
    gap: 12px;
    min-width: 0;
}
.button-led-test-num {
    display: inline-flex;
    flex: none;
    align-items: center;
    justify-content: center;
    min-width: 2.25rem;
    height: 2.25rem;
    padding-inline: 6px;
    border-radius: 8px;
    background: var(--accent);
    color: #ffffff;
    font-size: 1rem;
    font-weight: 800;
    font-variant-numeric: tabular-nums;
    letter-spacing: .01em;
    line-height: 1;
}
.button-led-test-head h4 {
    min-width: 0;
    font-size: 1.125rem;
    font-weight: 760;
    overflow-wrap: break-word;
}
.button-led-mini-condition {
    color: #3d586b;
    font-size: .9375rem;
    line-height: 1.4;
}
.button-led-mini-states {
    display: grid;
    gap: 8px;
    margin: 2px 0 0;
    padding-top: 10px;
    border-top: 1px solid #e2ebf1;
}
.button-led-mini-states > div {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: center;
    column-gap: 12px;
    min-width: 0;
}
.button-led-mini-states dt {
    min-width: 0;
    color: #243f52;
    font-size: .9375rem;
    font-weight: 600;
    line-height: 1.3;
    overflow-wrap: break-word;
}
.button-led-mini-states dd.button-led-state-chip {
    display: inline-block;
    justify-self: end;
    max-width: 100%;
    margin: 0;
    padding: 4px 10px;
    border: 1px solid transparent;
    border-radius: 999px;
    font-size: .875rem;
    font-weight: 700;
    font-variant-numeric: tabular-nums;
    line-height: 1.3;
    text-align: center;
    white-space: normal;
}
.button-led-mini-states dd.button-led-state-chip--on {
    border-color: #8cc6c0;
    background: #dff2ef;
    color: #004e52;
}
.button-led-mini-states dd.button-led-state-chip--time {
    border-color: #7fbab4;
    background: #f0f8f7;
    color: #005256;
}
.button-led-mini-states dd.button-led-state-chip--off {
    border-color: #c3cfd8;
    background: #edf1f4;
    color: #2c4353;
}
.button-led-extension-block .button-led-mini-code.button-led-mini-terminal {
    display: block;
    margin-top: 2px;
    padding: 7px 11px;
    border: 1px solid #254a63;
    border-radius: 7px;
    background: #162f41;
    color: #f0f7fb;
    font-family: Consolas, monospace;
    font-size: .8125rem;
    line-height: 1.35;
}
.button-led-mini-terminal::before {
    content: '>';
    margin-right: 8px;
    color: #8fd8d2;
    font-weight: 700;
}
.button-led-extension-block .button-led-mini-code.button-led-mini-terminal code {
    padding: 0;
    border: 0;
    background: transparent;
    color: inherit;
    font: inherit;
    overflow-wrap: anywhere;
}
.button-led-extension-block .button-led-code-instruction {
    margin: 18px 0 0;
    color: var(--ink);
    font-size: var(--note-size);
    font-weight: 600;
    line-height: 1.45;
}
.button-led-extension-block .button-led-test-prep {
    margin: 8px 0 14px;
    padding: 8px 12px;
    border: 1px solid #cde4e1;
    border-radius: 8px;
    background: #f2f9f8;
    color: #1d3b4e;
    font-size: var(--note-size);
    font-weight: 600;
    line-height: 1.4;
}
@media (max-width: 720px) {
    .button-led-extension-block .button-led-program-grid,
    .button-led-extension-block .button-led-test-grid {
        grid-template-columns: minmax(0, 1fr);
    }
    .button-led-mini-card {
        padding: 14px;
    }
}
</style>
