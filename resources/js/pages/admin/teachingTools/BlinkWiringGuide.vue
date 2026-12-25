<template>
    <div class="blink-wiring-guide">
        <div class="wiring-layout">
            <figure class="wiring-board">
                <svg
                    class="wiring-board__drawing"
                    :viewBox="isPreparation ? '0 -112 680 486' : '0 0 680 374'"
                    role="img"
                    :aria-label="`Breadboard-Draufsicht, ${stepStatus}: ${activeInstruction.diagram}`"
                    focusable="false"
                >
                    <rect x="38" y="52" width="620" height="306" rx="14" fill="#ffffff" stroke="#9fb8c6" stroke-width="2" />
                    <path d="M39 184H657V217H39Z" fill="#deebf1" />
                    <path d="M64 68H630M64 345H630" fill="none" stroke="#9fb8c6" stroke-dasharray="4 5" />
                    <text x="467" y="206" fill="#4a6374" font-size="18" font-weight="700">Mittelgraben</text>
                    <g fill="#4a6374" font-size="18" font-weight="700" text-anchor="middle">
                        <text x="643" y="74">+</text>
                        <text x="643" y="351">−</text>
                    </g>

                    <g fill="#193247" font-size="17" font-weight="700" text-anchor="middle">
                        <text v-for="row in rows" :key="row.label" x="25" :y="row.y + 6">{{ row.label }}</text>
                        <text
                            v-for="column in labelledColumns"
                            :key="column.number"
                            :x="column.x"
                            y="43"
                        >{{ column.number }}</text>
                    </g>
                    <g stroke="#cddbe4" stroke-linecap="round" stroke-width="2">
                        <template v-for="column in columns" :key="column.number">
                            <path :d="`M${column.x} 96V172 M${column.x} 229V305`" />
                        </template>
                    </g>
                    <g stroke="#006b70" stroke-width="7" stroke-linecap="round">
                        <path
                            v-for="column in activeInstruction.groups"
                            :key="column"
                            :d="`M${columns[column - 1].x} 229V305`"
                            opacity=".65"
                        />
                    </g>
                    <g fill="#ffffff" stroke="#607989" stroke-width="1.5">
                        <template v-for="column in columns" :key="column.number">
                            <circle
                                v-for="row in rows"
                                :key="row.label"
                                :cx="column.x"
                                :cy="row.y"
                                r="3.6"
                            />
                        </template>
                    </g>

                    <g v-if="isPreparation" fill="#193247">
                        <text x="332" y="-55" font-size="24" font-weight="750">Noch nicht eingesteckt</text>
                        <text x="332" y="-26" font-size="19">Pico 2 mit Stiftleisten bereitlegen</text>
                    </g>
                    <g
                        :data-part="isPreparation ? undefined : 1"
                        :transform="isPreparation ? 'translate(40 -159) scale(.58)' : undefined"
                        :class="{ 'wiring-part--enter': animatedPart === 1 }"
                    >
                        <rect x="64" y="122" width="385" height="157" rx="9" fill="#155654" />
                        <rect x="46" y="175" width="44" height="50" rx="5" fill="#cddbe4" stroke="#193247" stroke-width="2" />
                        <rect x="46" y="186" width="14" height="28" rx="2" fill="#193247" />
                        <text x="106" y="200" fill="#ffffff" font-size="24" font-weight="750">Pico 2</text>
                        <text x="106" y="223" fill="#e0f3f0" font-size="16">USB ausgesteckt</text>
                        <rect x="246" y="172" width="54" height="54" rx="5" fill="#193247" stroke="#4a6374" />
                        <rect x="101" y="147" width="22" height="13" rx="3" fill="#e0f3f0" />
                        <g fill="#e0f3f0">
                            <template v-for="column in picoColumns" :key="column.number">
                                <circle :cx="column.x" cy="134" r="4" />
                                <circle :cx="column.x" cy="267" r="4" />
                            </template>
                        </g>
                        <g fill="#ffffff" font-size="15" font-weight="700" text-anchor="end">
                            <text x="404" y="240">GND</text>
                            <text x="441" y="258">GP15</text>
                        </g>
                        <path d="M398 243V260" stroke="#e0f3f0" stroke-width="1.5" />
                        <g fill="#e0f3f0" stroke="#006b70" stroke-width="1.5">
                            <circle cx="398" cy="267" r="5" />
                            <circle cx="436" cy="267" r="5" />
                        </g>
                    </g>

                    <g v-if="activeStep >= 2" data-part="2" :class="{ 'wiring-part--enter': animatedPart === 2 }">
                        <path d="M436 286H512" stroke="#4a6374" stroke-width="4" stroke-linecap="round" />
                        <rect x="449" y="276" width="50" height="20" rx="5" fill="#ffe2a6" stroke="#94652d" stroke-width="1.5" />
                        <path d="M458 277V295M466 277V295" stroke="#b62929" stroke-width="3" />
                        <path d="M476 277V295" stroke="#71411e" stroke-width="3" />
                        <path d="M490 277V295" stroke="#a27920" stroke-width="3" />
                        <text class="wiring-halo" x="480" y="269" text-anchor="middle" fill="#634721" font-size="18" font-weight="750">220 Ω</text>
                        <circle cx="436" cy="286" r="4" fill="#006b70" />
                        <circle cx="512" cy="286" r="4" fill="#006b70" />
                    </g>

                    <g v-if="activeStep >= 3" data-part="3" :class="{ 'wiring-part--enter': animatedPart === 3 }">
                        <path d="M512 305H550" stroke="#4a6374" stroke-width="4" stroke-linecap="round" />
                        <path d="M543 294H532A11 11 0 0 0 532 316H543Z" fill="#c83b3b" stroke="#871d1d" stroke-width="2" />
                        <path d="M539 297V313" stroke="#fbe8e8" stroke-width="2" />
                        <circle cx="512" cy="305" r="4" fill="#006b70" />
                        <circle cx="550" cy="305" r="4" fill="#006b70" />
                        <text class="wiring-halo" x="511" y="329" text-anchor="middle" fill="#193247" font-size="20" font-weight="750">+</text>
                        <text class="wiring-halo" x="550" y="329" text-anchor="middle" fill="#193247" font-size="20" font-weight="750">−</text>
                    </g>

                    <g v-if="activeStep >= 4" data-part="4" :class="{ 'wiring-part--enter': animatedPart === 4 }">
                        <path
                            d="M398 305V323Q398 339 414 339H548Q560 339 560 327V297Q560 286 550 286"
                            fill="none" stroke="#193247" stroke-width="4.5" stroke-linecap="round"
                        />
                        <circle cx="398" cy="305" r="4.5" fill="#193247" />
                        <circle cx="550" cy="286" r="4.5" fill="#193247" />
                    </g>
                </svg>
                <figcaption class="wiring-caption">
                    <template v-if="isPreparation">Leeres Breadboard und noch nicht eingesteckter Pico 2. Die USB-Buchse zeigt nach links.</template>
                    <template v-else>Die markierten Löcher einer Spalte sind auf derselben Seite des Mittelgrabens verbunden. Die +/−-Leisten bleiben frei.</template>
                </figcaption>
            </figure>

            <div class="wiring-panel">
                <ol class="wiring-steps" aria-label="Aufbauschritte">
                    <li v-for="step in steps" :key="step.number">
                        <button
                            type="button"
                            class="wiring-step"
                            :aria-current="activeStep === step.number ? 'step' : undefined"
                            @click="selectStep(step.number)"
                        >{{ step.number }} · {{ step.title }}</button>
                    </li>
                </ol>

                <div class="wiring-current" aria-live="polite" aria-atomic="true">
                    <p class="wiring-status">{{ stepStatus }}</p>
                    <h3>{{ activeInstruction.title }}</h3>
                    <p class="wiring-contacts">{{ activeInstruction.contacts }}</p>
                    <p>{{ activeInstruction.text }}</p>
                </div>

                <button type="button" class="wiring-primary" @click="handlePrimaryAction">
                    {{ activeStep === lastStep ? 'Aufbau erneut ansehen' : 'Nächster Aufbauschritt' }}
                </button>
            </div>
        </div>
    </div>
</template>

<script setup>
import { computed, ref, watch } from 'vue'

const props = defineProps({
    step: {
        type: Number,
        default: null,
    },
})
const emit = defineEmits(['update:step'])
const steps = [
    {
        number: 0,
        title: 'Pico bereitlegen',
        contacts: 'Noch kein Bauteil einstecken',
        text: 'Lege den Pico 2 mit angelöteten Stiftleisten neben das leere Breadboard. Ziehe das USB-Kabel ab und drehe den Pico so, dass die USB-Buchse nach links zeigt.',
        diagram: 'Das Breadboard ist leer. Der Pico 2 liegt getrennt bereit, die USB-Buchse links. Kein Kabel und kein Bauteil steckt im Breadboard.',
        groups: [],
    },
    {
        number: 1,
        title: 'Pico einsetzen',
        contacts: 'C1–C20 und H1–H20',
        text: 'Stecke den Pico mit seinen Stiftleisten längs über den Mittelgraben. Die USB-Buchse zeigt nach links und bleibt frei. GP15 steckt in H20, GND in H18.',
        diagram: 'Pico 2 mit USB links längs über dem Mittelgraben, in C1 bis C20 und H1 bis H20. GP15 ist H20, GND ist H18.',
        groups: [18, 20],
    },
    {
        number: 2,
        title: 'Widerstand einsetzen',
        contacts: '220 Ω: I20 und I24',
        text: 'Stecke den Widerstand in I20 und I24. I20 und GP15 in H20 liegen in derselben Kontaktgruppe. Dafür brauchst du kein Jumperkabel.',
        diagram: 'Ein 220-Ω-Widerstand steckt in I20 und I24. I20 ist mit dem GP15-Pin des Pico in H20 intern verbunden.',
        groups: [18, 20, 24],
    },
    {
        number: 3,
        title: 'LED einsetzen',
        contacts: 'Lang (+): J24 · Kurz (−): J26',
        text: 'Stecke das lange Bein (+) in J24 zum Widerstand in I24. Das kurze Bein (−) kommt in J26, also in eine andere Kontaktgruppe.',
        diagram: 'Der Widerstand sitzt in I20 und I24. Die LED steckt mit dem langen Bein in J24 und mit dem kurzen Bein in J26.',
        groups: [18, 20, 24, 26],
    },
    {
        number: 4,
        title: 'GND verbinden',
        contacts: 'Jumper: J18 und I26',
        text: 'Verbinde J18 und I26 mit dem Jumperkabel. J18 liegt in derselben Gruppe wie GND in H18; I26 in derselben wie das kurze LED-Bein in J26. Prüfe alles, bevor du USB anschließt.',
        diagram: 'Das Jumperkabel verbindet GND über J18 mit I26 und damit mit dem kurzen LED-Bein in J26. Alle Bauteile sind eingesetzt, USB ist ausgesteckt.',
        groups: [18, 20, 24, 26],
    },
]
const columns = Array.from({ length: 30 }, (_, index) => ({ number: index + 1, x: 75 + 19 * index }))
const labelledColumns = columns.filter(({ number }) => [1, 5, 10, 15, 18, 20, 24, 26, 30].includes(number))
const picoColumns = columns.slice(0, 20)
const rows = [
    { label: 'A', y: 96 }, { label: 'B', y: 115 }, { label: 'C', y: 134 }, { label: 'D', y: 153 }, { label: 'E', y: 172 },
    { label: 'F', y: 229 }, { label: 'G', y: 248 }, { label: 'H', y: 267 }, { label: 'I', y: 286 }, { label: 'J', y: 305 },
]
const lastStep = steps.length - 1
const activeStep = ref(isStep(props.step) ? props.step : 0)
const animatedPart = ref(null)
const isPreparation = computed(() => activeStep.value === 0)
const activeInstruction = computed(() => steps[activeStep.value])
const stepStatus = computed(() => isPreparation.value ? 'Vorbereitung' : `Schritt ${activeStep.value} von ${lastStep}`)

function isStep(step) {
    return Number.isInteger(step) && step >= 0 && step <= lastStep
}

watch(() => props.step, step => {
    if (isStep(step) && step !== activeStep.value) {
        activeStep.value = step
        animatedPart.value = null
    }
})

function selectStep(step) {
    if (!isStep(step) || step === activeStep.value) return

    animatedPart.value = step > activeStep.value ? step : null
    activeStep.value = step
    emit('update:step', step)
}

function handlePrimaryAction() {
    selectStep(activeStep.value === lastStep ? 0 : activeStep.value + 1)
}
</script>

<style scoped>
.blink-wiring-guide {
    container: blink-wiring / inline-size;
    min-width: 0;
    color: var(--ink, #193247);
}
.wiring-layout {
    display: grid;
    grid-template-columns: minmax(0, 1.8fr) minmax(0, 1fr);
    align-items: start;
    gap: 18px;
}
.wiring-board {
    min-width: 0;
    margin: 0;
    padding: 8px;
    border: 1px solid var(--line, #cddbe4);
    border-radius: 10px;
    background: #f3f8fb;
}
.wiring-board__drawing {
    display: block;
    width: 100%;
    height: auto;
}
.wiring-caption {
    margin: 0 6px 6px;
    color: var(--muted, #4a6374);
    font-size: var(--blink-note-size, 1rem);
}
.wiring-halo {
    paint-order: stroke;
    stroke: #ffffff;
    stroke-width: 4;
    stroke-linejoin: round;
}
.wiring-panel {
    display: grid;
    gap: 12px;
    min-width: 0;
}
.wiring-steps {
    display: grid;
    gap: 6px;
    margin: 0;
    padding: 0;
    list-style: none;
}
.blink-wiring-guide button {
    min-height: 44px;
    padding: 9px 12px;
    border: 1px solid var(--line, #cddbe4);
    border-radius: 8px;
    background: #fff;
    color: inherit;
    font: inherit;
    font-size: var(--blink-control-size, 1.0625rem);
    font-weight: 650;
    line-height: 1.25;
    cursor: pointer;
}
.blink-wiring-guide button:focus-visible {
    outline: 3px solid var(--accent, #006b70);
    outline-offset: 3px;
}
.wiring-step {
    width: 100%;
    text-align: left;
}
.blink-wiring-guide .wiring-step[aria-current='step'] {
    border-color: var(--accent, #006b70);
    background: var(--active, #e0f3f0);
    color: #155654;
    font-weight: 750;
}
.wiring-current {
    display: grid;
    gap: 6px;
    padding: 12px 14px;
    border: 1px solid var(--line, #cddbe4);
    border-radius: 10px;
    background: #f7fafc;
}
.wiring-current :is(p, h3) {
    margin: 0;
}
.wiring-status {
    color: var(--muted, #4a6374);
    font-size: var(--blink-note-size, 1rem);
}
.wiring-current h3 {
    font-size: var(--blink-subheading-size, 1.25rem);
    line-height: 1.25;
}
.wiring-contacts {
    color: #155654;
    font-weight: 750;
}
.blink-wiring-guide .wiring-primary {
    border-color: var(--accent, #006b70);
    background: var(--accent, #006b70);
    color: #fff;
    font-weight: 750;
}
@media (hover: hover) and (pointer: fine) {
    .blink-wiring-guide .wiring-step:hover:not([aria-current='step']) {
        background: #eaf4f3;
    }
    .blink-wiring-guide .wiring-primary:hover {
        background: #00565a;
    }
}
@container blink-wiring (max-width: 760px) {
    .wiring-layout {
        grid-template-columns: minmax(0, 1fr);
    }
}
.wiring-part--enter {
    animation: wiring-part-enter 260ms cubic-bezier(0.23, 1, 0.32, 1);
}
@keyframes wiring-part-enter {
    from { opacity: .15; }
}
@media (prefers-reduced-motion: reduce) {
    .wiring-part--enter { animation: none; }
}
</style>
