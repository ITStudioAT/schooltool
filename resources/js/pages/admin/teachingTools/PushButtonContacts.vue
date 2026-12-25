<template>
    <section class="push-button-contacts" aria-labelledby="push-button-contacts-title">
        <h3 id="push-button-contacts-title" class="push-button-title">Der vierbeinige Momenttaster</h3>
        <p class="push-button-intro">
            Ein offener Taster ist wie eine Lücke im Kabel. Beim Drücken schließt er die Lücke, beim Loslassen
            öffnet er sie wieder.
        </p>
        <p class="push-button-intro">
            Dieser Taster hat vier Beine, aber nur <strong>zwei Kontaktpaare</strong>: Im Bild bilden die beiden linken Beine
            <strong>Paar 1</strong> und die beiden rechten <strong>Paar 2</strong>. Innerhalb eines Paars sind die Beine
            <strong>immer verbunden</strong>. Erst beim Drücken verbindet der Taster auch die beiden Paare miteinander.
        </p>

        <div class="push-button-controls" role="group" aria-label="Zustand des Momenttasters">
            <button
                type="button"
                class="push-button-option"
                :aria-pressed="!isPressed"
                @click="isPressed = false"
            >Losgelassen</button>
            <button
                type="button"
                class="push-button-option"
                :aria-pressed="isPressed"
                @click="isPressed = true"
            >Gedrückt</button>
        </div>

        <div class="push-button-status" aria-live="polite" aria-atomic="true">
            <p class="push-button-status-text">{{ stateInfo.status }}</p>
            <p>Der Pico liest in diesem Beispiel <strong>{{ isPressed ? '0 (LOW)' : '1 (HIGH)' }}</strong>.</p>
        </div>

        <div class="push-button-diagrams">
            <figure class="push-button-figure">
                <h4 class="push-button-figure-title">Draufsicht: vier Beine, zwei feste Paare</h4>
                <svg
                    class="push-button-svg"
                    viewBox="0 0 400 306"
                    role="img"
                    :aria-label="stateInfo.topViewLabel"
                    focusable="false"
                >
                    <rect x="126" y="84" width="148" height="152" rx="12" fill="#f7fafc" stroke="#8aa3b3" stroke-width="2" />

                    <g font-size="16" font-weight="700" text-anchor="middle" fill="#193247">
                        <text x="126" y="40">Paar 1</text>
                        <text x="274" y="40">Paar 2</text>
                    </g>
                    <g font-size="15" font-weight="600" text-anchor="middle" fill="#006b70">
                        <text x="126" y="61">immer verbunden</text>
                        <text x="274" y="61">immer verbunden</text>
                    </g>
                    <g stroke="#006b70" stroke-width="2" stroke-linecap="round">
                        <line x1="126" y1="68" x2="126" y2="80" />
                        <line x1="274" y1="68" x2="274" y2="80" />
                    </g>

                    <g fill="#dce6ee" stroke="#4a6374" stroke-width="2">
                        <rect x="72" y="109" width="56" height="14" rx="3" />
                        <rect x="72" y="197" width="56" height="14" rx="3" />
                        <rect x="272" y="109" width="56" height="14" rx="3" />
                        <rect x="272" y="197" width="56" height="14" rx="3" />
                    </g>
                    <g fill="#ffffff" stroke="#4a6374" stroke-width="3">
                        <circle cx="72" cy="116" r="9" />
                        <circle cx="72" cy="204" r="9" />
                        <circle cx="328" cy="116" r="9" />
                        <circle cx="328" cy="204" r="9" />
                    </g>

                    <g stroke="#006b70" stroke-width="10" stroke-linecap="round">
                        <line x1="126" y1="116" x2="126" y2="204" />
                        <line x1="274" y1="116" x2="274" y2="204" />
                    </g>

                    <circle cx="200" cy="160" r="32" fill="#ffffff" fill-opacity="0.72" stroke="#8aa3b3" stroke-width="2" />

                    <g stroke="#4a6374" stroke-width="6" stroke-linecap="round">
                        <line x1="126" y1="160" x2="146" y2="160" />
                        <line x1="254" y1="160" x2="274" y2="160" />
                    </g>
                    <line
                        v-if="isPressed"
                        x1="146"
                        y1="160"
                        x2="254"
                        y2="160"
                        stroke="#006b70"
                        stroke-width="9"
                        stroke-linecap="round"
                    />
                    <line
                        v-else
                        x1="146"
                        y1="160"
                        x2="226"
                        y2="118"
                        stroke="#006b70"
                        stroke-width="9"
                        stroke-linecap="round"
                    />
                    <g fill="#193247">
                        <circle cx="146" cy="160" r="6" />
                        <circle cx="254" cy="160" r="6" />
                    </g>

                    <g font-size="15" font-weight="600" text-anchor="middle" fill="#193247">
                        <text x="72" y="92">links oben</text>
                        <text x="72" y="236">links unten</text>
                        <text x="328" y="92">rechts oben</text>
                        <text x="328" y="236">rechts unten</text>
                    </g>

                    <text x="200" y="290" font-size="16" font-weight="700" text-anchor="middle" fill="#193247">
                        {{ isPressed ? 'Zustand: gedrückt (Paare verbunden)' : 'Zustand: losgelassen (Paare getrennt)' }}
                    </text>
                </svg>
                <figcaption class="push-button-caption">
                    Schematischer Blick ins Gehäuse: Der Kreis in der Mitte ist der Knopf. Die senkrechten Leisten links und
                    rechts verbinden die Beine ihres Paars dauerhaft. Die Brücke dazwischen verbindet Paar 1 und Paar 2 nur
                    im gedrückten Zustand.
                </figcaption>
            </figure>

            <section class="push-button-figure" aria-labelledby="push-button-circuit-title">
                <h4 id="push-button-circuit-title" class="push-button-figure-title">So erkennt der Pico den Tastendruck</h4>
                <p class="push-button-circuit-intro">
                    Der Pico vergleicht die Spannung am Eingang mit <strong>GND (0 V)</strong>.
                    Er unterscheidet nur: nahe 0 V ist <strong>0</strong>, nahe 3,3 V ist <strong>1</strong>.
                </p>
                <ButtonSwitchCircuit :pressed="isPressed" />

                <div class="push-button-circuit-result">
                    <p class="push-button-circuit-value">Am Eingang: {{ isPressed ? 'ca. 0 V → 0' : 'ca. 3,3 V → 1' }}</p>
                    <p v-if="isPressed">
                        Der Taster verbindet den Messpunkt mit GND. <strong>Oben bleiben 3,3 V.</strong>
                        Der Widerstand verbindet also zwei Stellen mit unterschiedlicher Spannung:
                        oben 3,3 V, unten fast 0 V. Durch den Widerstand und den Taster fließt jetzt
                        ein kleiner Strom nach GND.
                    </p>
                    <p v-else>
                        Der Weg nach GND ist offen. Durch den Widerstand fließt fast kein Strom.
                        Deshalb sind am Messpunkt fast dieselben <strong>3,3 V</strong> wie oben an der Versorgung.
                    </p>
                </div>
                <p class="push-button-caption">
                    In diesem Beispiel hält der Widerstand den offenen Eingang auf 3,3 V. Das nennt man
                    <strong>Pull-up</strong>. Bei anderer Verdrahtung kann „gedrückt“ auch die 1 bedeuten.
                </p>
            </section>
        </div>

        <div class="push-button-tip" role="note" aria-labelledby="push-button-tip-title">
            <h4 id="push-button-tip-title" class="push-button-tip-title">Praktischer Tipp: Vor dem Einbau durchmessen</h4>
            <p class="push-button-tip-intro">
                Miss im <strong>spannungsfreien Zustand</strong> am losen Taster (ohne angeschlossene Schaltung) mit dem
                Multimeter im Widerstands- oder Durchgangsprüfer-Modus:
            </p>
            <ul class="push-button-tip-list">
                <li>
                    <strong>Zwei Beine desselben Paars</strong> (z. B. links oben und links unten) ändern sich beim Drücken
                    <strong>nicht</strong>: Du misst immer Durchgang beziehungsweise fast 0 Ω, weil das Paar dauerhaft
                    verbunden ist.
                </li>
                <li>
                    <strong>Prüfe gegenüberliegende Paare</strong>: Halte einen Messpunkt an ein Bein von Paar 1 und den
                    anderen an ein Bein von Paar 2 auf der gegenüberliegenden Seite (z. B. links oben und rechts oben).
                    Losgelassen ist die Strecke offen (kein Durchgang, unendlich hoher Widerstand), gedrückt zeigt das
                    Multimeter Durchgang beziehungsweise fast 0 Ω.
                </li>
            </ul>
        </div>
    </section>
</template>

<script setup>
import { computed, ref } from 'vue'
import ButtonSwitchCircuit from './ButtonSwitchCircuit.vue'

const isPressed = ref(false)

const states = {
    released: {
        status: 'Losgelassen (normal offen): Paar 1 und Paar 2 sind voneinander getrennt.',
        topViewLabel: 'Draufsicht eines vierbeinigen Momenttasters, Zustand losgelassen: Paar 1 verbindet links oben und links unten dauerhaft, Paar 2 verbindet rechts oben und rechts unten dauerhaft. Die Brücke zwischen Paar 1 und Paar 2 ist offen, die beiden Paare sind voneinander getrennt (normal offen).',
    },
    pressed: {
        status: 'Gedrückt: Die beiden Paare sind verbunden. Jetzt haben alle vier Beine Durchgang zueinander.',
        topViewLabel: 'Draufsicht eines vierbeinigen Momenttasters, Zustand gedrückt: Paar 1 verbindet weiterhin dauerhaft links oben und links unten, Paar 2 verbindet dauerhaft rechts oben und rechts unten. Die geschlossene Brücke verbindet Paar 1 und Paar 2 miteinander, sodass alle vier Beine elektrisch verbunden sind.',
    },
}

const stateInfo = computed(() => isPressed.value ? states.pressed : states.released)
</script>

<style scoped>
.push-button-contacts {
    min-width: 0;
    padding: clamp(14px, 2.5vw, 24px);
    border: 1px solid var(--line, #cddbe4);
    border-radius: 12px;
    background: #f5f8fa;
    color: var(--ink, #193247);
    font-family: 'Segoe UI', sans-serif;
    font-size: var(--body-size, 1.125rem);
    line-height: 1.55;
}
.push-button-contacts :where(h3, h4, p, ul, figure) {
    margin: 0;
}
.push-button-title {
    margin-bottom: 10px;
    font-size: clamp(1.25rem, 2vw, 1.375rem);
    font-weight: 760;
    line-height: 1.25;
    letter-spacing: -.01em;
}
.push-button-intro {
    max-width: 80ch;
    font-size: 1.125rem;
    line-height: 1.55;
}
.push-button-intro + .push-button-intro {
    margin-top: 8px;
}
.push-button-controls {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-top: 16px;
}
.push-button-option {
    box-sizing: border-box;
    min-height: 44px;
    padding: 8px 20px;
    border: 2px solid var(--line, #cddbe4);
    border-radius: 8px;
    background: #ffffff;
    color: var(--ink, #193247);
    font-family: inherit;
    font-size: var(--control-size, 1.0625rem);
    font-weight: 650;
    line-height: 1.25;
    cursor: pointer;
}
.push-button-option:hover:not([aria-pressed="true"]) {
    border-color: #8bbdb8;
    background: #eaf4f3;
}
.push-button-option[aria-pressed="true"] {
    padding: 7px 19px;
    border: 3px solid var(--accent, #006b70);
    background: var(--accent, #006b70);
    color: #ffffff;
    font-weight: 800;
}
.push-button-option:focus-visible {
    outline: 3px solid var(--accent, #006b70);
    outline-offset: 3px;
}
.push-button-status {
    margin-top: 12px;
    padding: 12px 14px;
    border: 1px solid #b8dcd6;
    border-radius: 8px;
    background: var(--active, #e0f3f0);
    color: var(--ink, #193247);
}
.push-button-status-text {
    font-size: 1.125rem;
    line-height: 1.5;
}
.push-button-status p + p {
    margin-top: 4px;
}
.push-button-diagrams {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 300px), 1fr));
    align-items: start;
    gap: clamp(14px, 2.5vw, 20px);
    margin-top: 16px;
}
.push-button-figure {
    min-width: 0;
    padding: 12px;
    border: 1px solid var(--line, #cddbe4);
    border-radius: 10px;
    background: #ffffff;
}
.push-button-figure-title {
    margin-bottom: 8px;
    font-size: 1.125rem;
    font-weight: 700;
    line-height: 1.3;
    color: var(--ink, #193247);
    text-align: center;
}
.push-button-svg {
    display: block;
    width: 100%;
    height: auto;
    font-family: 'Segoe UI', sans-serif;
}
.push-button-caption {
    margin-top: 8px;
    color: var(--muted, #4a6374);
    font-size: 1rem;
    line-height: 1.5;
}
.push-button-circuit-intro {
    margin-bottom: 8px;
}
.push-button-circuit-result {
    margin-top: 12px;
    padding: 10px 12px;
    border: 1px solid var(--line, #cddbe4);
    border-radius: 8px;
    background: var(--active, #e0f3f0);
}
.push-button-circuit-value {
    margin-bottom: 4px;
    font-weight: 750;
}
.push-button-tip {
    margin-top: 16px;
    padding: 14px 16px;
    border: 1px solid var(--line, #cddbe4);
    border-radius: 10px;
    background: #ffffff;
}
.push-button-tip-title {
    margin-bottom: 8px;
    font-size: 1.125rem;
    font-weight: 700;
    line-height: 1.3;
}
.push-button-tip-intro,
.push-button-tip-list {
    font-size: 1.125rem;
    line-height: 1.55;
}
.push-button-tip-list {
    display: grid;
    gap: 8px;
    margin-top: 8px;
    padding-left: 1.3em;
}
.push-button-tip-list li::marker {
    color: var(--accent, #006b70);
}
</style>
