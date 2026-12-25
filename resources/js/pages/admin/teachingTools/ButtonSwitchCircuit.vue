<template>
    <figure class="button-switch-circuit">
        <svg
            class="button-switch-svg"
            viewBox="0 0 420 350"
            role="img"
            :aria-label="ariaLabel"
            focusable="false"
        >
            <g
                v-if="pressed"
                fill="none"
                stroke="#e0f3f0"
                stroke-width="13"
                stroke-linecap="round"
                stroke-linejoin="round"
            >
                <path d="M121 46V85 M121 145V223 M121 278V316" />
            </g>

            <g fill="none" stroke="#193247" stroke-width="3" stroke-linecap="round" stroke-linejoin="round">
                <path d="M66 46H176 M121 186H390" />
                <circle cx="390" cy="186" r="5" fill="#ffffff" />
                <path d="M96 316H146 M104 325H138 M113 334H129" />
            </g>

            <g
                fill="none"
                :stroke="pressed ? '#006b70' : '#193247'"
                stroke-width="3"
                stroke-linecap="round"
                stroke-linejoin="round"
            >
                <path d="M121 46V85 M121 145V223 M121 278V316" />
                <rect x="112" y="85" width="18" height="60" rx="1" fill="#ffffff" />
                <line v-if="pressed" x1="121" y1="223" x2="121" y2="278" />
                <line v-else x1="121" y1="223" x2="154" y2="263" />
            </g>

            <g fill="#ffffff" stroke="#193247" stroke-width="3">
                <circle cx="121" cy="223" r="4.5" />
                <circle cx="121" cy="278" r="4.5" />
            </g>
            <circle cx="121" cy="186" r="6" fill="#193247" />

            <text x="66" y="33" font-size="20" font-weight="700" fill="#193247">3,3 V</text>
            <text x="144" y="116" font-size="20" font-weight="700" fill="#193247">Widerstand</text>

            <text x="106" y="179" text-anchor="end" font-size="16" font-weight="600" fill="#4a6374">Messpunkt</text>
            <text x="106" y="203" text-anchor="end" font-size="20" font-weight="700" fill="#193247">
                {{ pressed ? '0 V' : '3,3 V' }}
            </text>

            <text x="260" y="166" text-anchor="middle" font-size="20" font-weight="700" fill="#193247">Eingang am Pico 2</text>

            <text x="172" y="254" font-size="19" font-weight="700" fill="#193247">Taster</text>
            <text x="172" y="277" font-size="18" font-weight="700" fill="#193247">
                {{ pressed ? 'geschlossen' : 'offen' }}
            </text>

            <text x="160" y="325" font-size="18" font-weight="700" fill="#193247">GND (0 V)</text>
        </svg>
        <figcaption class="button-switch-caption">
            Die 3,3 V oben sind die Versorgung. Am Eingang zählt die Spannung am Messpunkt.
        </figcaption>
    </figure>
</template>

<script setup>
import { computed } from 'vue'

const props = defineProps({
    pressed: {
        type: Boolean,
        default: false,
    },
})

const ariaLabel = computed(() => props.pressed
    ? 'Pull-up-Beispielschaltung: Taster gedrückt und geschlossen. Am Messpunkt liegen 0 V an, der Eingang am Pico 2 misst gegen GND ebenfalls 0 V. Der hervorgehobene Strom fließt von 3,3 V durch den Pull-up-Widerstand und den geschlossenen Taster nach GND (0 V). Der waagrechte Ast zum Eingang führt keinen nennenswerten Strom.'
    : 'Pull-up-Beispielschaltung: Taster losgelassen und offen mit sichtbarer Kontaktlücke. Am Messpunkt liegen über den Pull-up-Widerstand etwa 3,3 V an. Zum GND-Anschluss (0 V) ist der Weg unterbrochen.')
</script>

<style scoped>
.button-switch-circuit {
    min-width: 0;
    margin: 0;
}
.button-switch-svg {
    display: block;
    width: 100%;
    height: auto;
    font-family: 'Segoe UI', sans-serif;
}
.button-switch-caption {
    margin-top: 8px;
    color: var(--muted, #4a6374);
    font-size: 1rem;
    line-height: 1.5;
}
</style>
