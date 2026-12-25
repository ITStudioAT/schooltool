<template>
    <article
        class="button-led-explanation"
        :class="{ 'button-led-explanation--embedded': embedded }"
        :aria-labelledby="embedded ? undefined : 'raspberry-pi-button-led-title'"
    >
        <header v-if="!embedded" class="button-led-header">
            <h1 id="raspberry-pi-button-led-title">Button &amp; LED</h1>
        </header>

        <nav class="button-led-page-nav" aria-label="Projektseiten">
            <button
                v-for="page in pages"
                :key="page.slug"
                type="button"
                class="button-led-page-button"
                :aria-current="currentPage === page.number ? 'step' : undefined"
                @click="goToPage(page.number)"
            >{{ page.number }} · {{ page.title }}</button>
        </nav>

        <section v-if="currentPage === 1" class="button-led-section" aria-labelledby="button-led-goal-title">
            <div class="button-led-goal-layout">
                <div class="button-led-goal-copy">
                    <h2 id="button-led-goal-title" ref="sectionHeading" tabindex="-1">Ziel</h2>
                    <p class="button-led-lead">Die LED leuchtet nur, solange du den Taster gedrückt hältst.</p>
                    <p class="button-led-description">
                        In diesem Projekt steuerst du eine LED mit einem Drucktaster. Solange du den Taster gedrückt hältst,
                        leuchtet die LED. Sobald du ihn loslässt, geht sie aus. Das ist ein Momenttaster: Er rastet nicht ein.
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
                            <path d="M24 8V3M12 12 8 8m28 4 4-4M7 23H3m38 0h4" fill="none" stroke="#ffd54f" stroke-width="2.5" stroke-linecap="round" />
                            <path d="M14 31V21a10 10 0 0 1 20 0v10Z" fill="#ff5252" stroke="#ffd7d4" stroke-width="2" stroke-linejoin="round" />
                            <path d="M18.5 22a5.5 5.5 0 0 1 5-5.5" fill="none" stroke="#ffe082" stroke-width="2.5" stroke-linecap="round" />
                            <rect x="12" y="30" width="24" height="4" rx="1" fill="#ffd7d4" />
                            <path d="M19 34v9m10-9v6" fill="none" stroke="#ffd7d4" stroke-width="2.5" stroke-linecap="round" />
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
                            <path d="M14 31V21a10 10 0 0 1 20 0v10Z" fill="#1a2f3f" stroke="#b8c7d1" stroke-width="2" stroke-linejoin="round" />
                            <rect x="12" y="30" width="24" height="4" rx="1" fill="#8fa6b5" />
                            <path d="M19 34v9m10-9v6" fill="none" stroke="#b8c7d1" stroke-width="2.5" stroke-linecap="round" />
                        </svg>
                        <strong>Losgelassen</strong>
                        <span class="button-led-state-tag button-led-state-tag--off">LED aus</span>
                    </div>
                </div>
            </div>
        </section>

        <section v-else-if="currentPage === 2" class="button-led-section" aria-labelledby="button-led-contacts-title">
            <h2 id="button-led-contacts-title" ref="sectionHeading" tabindex="-1">Taster verstehen</h2>
            <PushButtonContacts />
        </section>

        <section v-else class="button-led-section" aria-labelledby="button-led-material-title">
            <h2 id="button-led-material-title" ref="sectionHeading" tabindex="-1">Das brauchst du</h2>
            <div class="button-led-material-layout">
                <ul class="button-led-parts-list">
                    <li><strong>1 Raspberry Pi Pico 2</strong> mit Stiftleisten</li>
                    <li><strong>1 Micro-USB-Datenkabel</strong></li>
                    <li><strong>1 Breadboard (Steckbrett)</strong></li>
                    <li><strong>Jumperkabel</strong></li>
                    <li><strong>1 LED</strong></li>
                    <li><strong>1 Widerstand mit 220 Ω</strong></li>
                    <li><strong>2 Widerstände mit je 10 kΩ</strong></li>
                    <li><strong>1 Drucktaster</strong></li>
                </ul>

                <figure class="button-led-material-figure">
                    <img
                        :src="materialImage"
                        width="787"
                        height="736"
                        alt="Materialübersicht mit Raspberry Pi Pico ohne Stiftleisten, Micro-USB-Kabel, Breadboard, Jumperkabel, roter LED, 220-Ω-Widerstand, zwei 10-kΩ-Widerständen und Drucktaster."
                    >
                    <figcaption>
                        Das Bild zeigt den ursprünglichen Raspberry Pi Pico statt des Pico 2 – für dieses Projekt brauchst du den Pico 2 mit Stiftleisten.
                    </figcaption>
                </figure>
            </div>
            <details class="button-led-pinout">
                <summary>Pinbelegung des Pico 2 nachschlagen</summary>
                <div class="button-led-pinout-body">
                    <p>Die <strong>Pin-Nummer</strong> zeigt den Platz auf der Platine. <strong>GP13</strong> ist der Name des Anschlusses an Pin 17.</p>
                    <ul>
                        <li><strong>Pin 17 – GP13:</strong> hier liest der Pico den Taster.</li>
                        <li><strong>Pin 20 – GP15:</strong> hier steuert er die LED.</li>
                        <li><strong>Pin 18 – GND:</strong> einer der Anschlüsse für Masse (0 Volt).</li>
                        <li><strong>Pin 36 – 3V3(OUT):</strong> der Ausgang für 3,3 Volt.</li>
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

        <div class="button-led-page-actions">
            <button
                type="button"
                class="button-led-page-action"
                :disabled="isFirstPage"
                @click="goToPage(currentPage - 1)"
            >Zurück</button>
            <p class="button-led-page-status" aria-live="polite">Seite {{ currentPage }} von {{ pageCount }}</p>
            <button
                type="button"
                class="button-led-page-action button-led-page-action--next"
                :disabled="isLastPage"
                @click="goToPage(currentPage + 1)"
            >Weiter</button>
        </div>
    </article>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import pinoutImage from '../../../../images/teaching-tools/raspberry-pi-pico-2-pinout.png'
import PushButtonContacts from './PushButtonContacts.vue'
import materialImage from './button-led-material.png'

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

const pages = [
    { number: 1, slug: 'ziel', title: 'Ziel' },
    { number: 2, slug: 'taster', title: 'Taster verstehen' },
    { number: 3, slug: 'material', title: 'Material' },
]
const pageCount = pages.length
const localPage = ref(1)
const sectionHeading = ref(null)
const currentPage = computed(() => {
    if (!props.locationQuery) return localPage.value

    return pages.find(page => page.slug === props.locationQuery.page)?.number ?? 1
})
const isFirstPage = computed(() => currentPage.value === 1)
const isLastPage = computed(() => currentPage.value === pageCount)

function goToPage(pageNumber) {
    const page = pages[pageNumber - 1]
    if (!page) return

    if (props.locationQuery) {
        if (props.locationQuery.page !== page.slug) emit('navigate', { page: page.slug })
    } else {
        localPage.value = pageNumber
    }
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
.button-led-header {
    margin-bottom: 14px;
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
.button-led-material-layout {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 300px), 1fr));
    align-items: start;
    gap: clamp(16px, 3vw, 24px);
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
.button-led-parts-list {
    display: grid;
    gap: 8px;
    min-width: 0;
    padding: 0;
    list-style: none;
}
.button-led-parts-list li {
    position: relative;
    padding: 9px 11px 9px 28px;
    border: 1px solid var(--line);
    border-radius: 8px;
    background: #f7fafc;
    color: var(--muted);
    font-size: var(--body-size);
}
.button-led-parts-list li::before {
    content: '';
    position: absolute;
    left: 12px;
    top: 21px;
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: var(--accent);
}
.button-led-parts-list strong {
    color: var(--ink);
}
.button-led-material-figure {
    min-width: 0;
    margin: 0;
    padding: 10px;
    border: 1px solid var(--line);
    border-radius: 10px;
    background: #f7fafc;
}
.button-led-material-figure img {
    display: block;
    width: 100%;
    height: auto;
    border-radius: 6px;
}
.button-led-material-figure figcaption {
    margin-top: 8px;
    color: var(--muted);
    font-size: var(--note-size);
    line-height: 1.45;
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
</style>
