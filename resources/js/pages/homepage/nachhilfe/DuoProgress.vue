<template>
    <div class="nh-stack rewards">
        <section class="score" aria-label="Dein Punktestand">
            <div class="nh-between">
                <strong>{{ progress.points }} Punkte</strong>
                <span>{{ progress.duos }} {{ progress.duos === 1 ? 'Duo' : 'Duos' }}</span>
            </div>
            <progress :value="progress.points" :max="goal?.points || 50" aria-label="Fortschritt zum nächsten Design" />
            <p v-if="!progress.duos">Für deine erste gemeinsame Stunde wartet „Lagune“ auf dich.</p>
            <p v-else-if="goal">Noch {{ goal.points - progress.points }} Punkte bis „{{ goal.name }}“.</p>
            <p v-else>Alle vier Sticker und Designs gehören dir!</p>
        </section>

        <section aria-labelledby="nh-collection">
            <div class="nh-between">
                <h3 id="nh-collection">Deine Sticker</h3>
                <button v-if="theme !== 'original'" type="button" class="reset" :disabled="busy"
                    @click="$emit('choose', 'original')">Originaldesign</button>
            </div>
            <p class="hint">{{ progress.duos
                ? 'Wähle die Farben deiner Nachhilfe-Seite für diese Sitzung.'
                : 'Jeder Sticker schaltet ein neues Farbdesign frei.' }}</p>
            <div class="collection">
                <button v-for="item in designs" :key="item.id" class="sticker" type="button"
                    :disabled="busy || progress.points < item.points" :aria-pressed="theme === item.id"
                    :style="{ '--sticker-color': 'var(--nh-' + item.id + ')' }"
                    @click="$emit('choose', item.id)">
                    <DuoBadge :kind="item.id" :earned="progress.points >= item.points" />
                    <strong>{{ item.name }}</strong>
                    <span v-if="progress.points < item.points">
                        <v-icon icon="mdi-lock-outline" size="14" aria-hidden="true" />
                        {{ item.points }} P.
                    </span>
                    <span v-else-if="theme === item.id">
                        <v-icon icon="mdi-check" size="15" aria-hidden="true" /> Aktiv
                    </span>
                    <span v-else>Wählen</span>
                </button>
            </div>
        </section>

        <section v-if="thanks.length" aria-labelledby="nh-thanks">
            <h3 id="nh-thanks">Dafür sagen andere Danke</h3>
            <div class="thanks">
                <span v-for="[key, count] in thanks" :key="key">
                    <v-icon icon="mdi-heart" size="16" aria-hidden="true" /> {{ count }} × {{ feedbackLabels[key] }}
                </span>
            </div>
        </section>
        <div class="how">
            <strong><v-icon icon="mdi-lock-outline" size="17" aria-hidden="true" /> Nur für dich sichtbar</strong>
            <p>Bestätigt ihr beide eure erste gemeinsame Stunde, bekommt ihr je 10 Punkte.
                Jedes Duo zählt einmal, egal wer hilft. Sterne spielen dabei keine Rolle.</p>
            <p v-if="progress.helped && progress.learned">Du hast {{ people(progress.helped) }} geholfen und von {{ people(progress.learned) }} gelernt.</p>
            <p v-else-if="progress.helped">Du hast {{ people(progress.helped) }} geholfen.</p>
            <p v-else-if="progress.learned">Du hast mit {{ people(progress.learned) }} gelernt.</p>
        </div>
        <button v-if="!progress.duos" class="nh-btn nh-primary" type="button" @click="$emit('explore')">
            {{ hasContacts ? 'Zu meinen Anfragen & Chats' : 'Angebote entdecken' }}
            <v-icon icon="mdi-arrow-right" aria-hidden="true" size="19" />
        </button>
    </div>
</template>

<script setup>
import { computed } from 'vue'
import DuoBadge from '@/components/nachhilfe/DuoBadge.vue'
import { feedbackLabels } from './presentation'

const props = defineProps({
    progress: { type: Object, required: true },
    theme: { type: String, default: 'original' },
    busy: Boolean,
    hasContacts: Boolean,
})
defineEmits(['choose', 'explore'])
const designs = [
    { id: 'start', name: 'Lagune', points: 10 },
    { id: 'spark', name: 'Koralle', points: 20 },
    { id: 'orbit', name: 'Orbit', points: 30 },
    { id: 'nova', name: 'Aurora', points: 50 },
]
const goal = computed(() => designs.find(item => props.progress.points < item.points))
const thanks = computed(() => Object.entries(props.progress.thanks).filter(([key, count]) => feedbackLabels[key] && count > 0))
function people(n) {
    return n === 1 ? 'einer Person' : n + ' Personen'
}
</script>

<style scoped>
.score {
    padding: 18px 20px;
    background: var(--nh-ink);
    color: #fff;
    border-radius: 20px;
}
.score strong { color: var(--nh-lime); font-size: clamp(1.6rem, 7vw, 2rem); letter-spacing: -.04em; }
.score progress { display: block; width: 100%; margin: 10px 0; border: 0; height: 9px; border-radius: 6px; overflow: hidden; background: #ffffff30; }
.score progress::-webkit-progress-bar { background: transparent; }
.score progress::-webkit-progress-value { background: var(--nh-lime); border-radius: 6px; }
.score progress::-moz-progress-bar { background: var(--nh-lime); border-radius: 6px; }
.score p, .hint, .how, .thanks { font-size: .92rem; }
.rewards .hint { margin: 6px 0 12px; color: var(--nh-muted); }
.reset { color: var(--nh-violet); font-size: .88rem; font-weight: 650; text-decoration: underline; text-underline-offset: 3px; padding: 8px 0; }
.collection { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 8px; }
.sticker {
    display: grid;
    gap: 4px;
    justify-items: center;
    padding: 8px 4px 11px;
    background: var(--nh-paper);
    border-radius: 17px;
    border: 2px solid transparent;
    font-size: .92rem;
}
.sticker .duo-badge { max-width: 90px; }
.sticker span { font-size: .83rem; font-weight: 650; }
.sticker:enabled span { color: var(--sticker-color); }
.sticker[aria-pressed="true"], .sticker:enabled:hover { border-color: var(--sticker-color); }
.sticker:disabled { opacity: 1; cursor: default; color: var(--nh-muted); }
.thanks { display: flex; flex-wrap: wrap; gap: 7px; margin-top: 10px; }
.thanks span { display: inline-flex; gap: 6px; align-items: center; padding: 6px 10px; border-radius: 20px; background: #ffede9; }
.thanks i { color: #ae3453; }
.how { display: grid; gap: 5px; padding-top: 15px; border-top: 1px solid var(--nh-line); color: var(--nh-muted); }
.how strong { color: var(--nh-ink); }
@media (max-width: 420px) {
    .collection { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .sticker .duo-badge { width: 70px; }
    .score { padding: 14px; }
}
@media (prefers-reduced-motion: no-preference) {
    .sticker .duo-badge { transition: transform .18s ease-out; }
    .sticker:enabled:hover .duo-badge { transform: translateY(-2px) rotate(-7deg); }
}
</style>
