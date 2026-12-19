<template>
    <section class="teaching-games" :class="{ 'teaching-games--selection': selection, 'teaching-games--v4': v4 && !selection }">
        <template v-if="['number-systems', 'networks'].includes(game)">
            <RouterLink to="/admin/teaching-tools/games" class="teaching-games__back">
                <v-icon icon="mdi-arrow-left" size="18" aria-hidden="true" />
                Zur Spieleübersicht
            </RouterLink>
            <NetworksGame v-if="game === 'networks'" />
            <NumberSystemsGame v-else />
        </template>
        <template v-else>
            <header class="teaching-games__heading">
                <h1>Spiele</h1>
                <p>{{ selection ? 'Wähle ein Spiel für diesen Kurstermin aus.' : 'Wähle ein Spiel aus.' }}</p>
            </header>
            <ul class="teaching-games__grid" aria-label="Verfügbare Spiele">
                <li>
                    <component :is="selection ? 'button' : RouterLink" :to="selection ? undefined : '/admin/teaching-tools/games/number-systems'" class="game-tile"
                        :type="selection ? 'button' : undefined" :disabled="selection && busy"
                        :aria-label="selection && !assigned.includes('number-systems') ? 'Zahlensysteme hinzufügen' : 'Zahlensysteme öffnen'"
                        @click="selection && emit('select', 'number-systems')">
                        <div class="game-tile__board" aria-hidden="true">
                            <span>2</span><span>01</span><span>10</span><span>16</span>
                        </div>
                        <div class="game-tile__caption">
                            <h2>Zahlen<wbr>systeme</h2>
                            <span v-if="selection && assigned.includes('number-systems')">Spiel öffnen</span>
                        </div>
                    </component>
                </li>
                <li>
                    <component :is="selection ? 'button' : RouterLink" :to="selection ? undefined : '/admin/teaching-tools/games/networks'" class="game-tile"
                        :type="selection ? 'button' : undefined" :disabled="selection && (busy || assigned.includes('networks'))"
                        :aria-label="selection ? 'Netzwerke hinzufügen' : 'Netzwerke öffnen'" @click="selection && emit('select', 'networks')">
                        <svg class="game-tile__network" viewBox="0 0 60 44" aria-hidden="true">
                            <path d="M 5 38 V 5 M 5 22 H 57 M 5 22 C 15 22 17 6 25 6 S 40 37 48 28 S 52 15 57 15" />
                            <circle cx="25" cy="6" r="3" /><circle cx="48" cy="28" r="3" />
                        </svg>
                        <div class="game-tile__caption"><h2>Netzwerke</h2><span v-if="selection && assigned.includes('networks')">Hinzugefügt</span></div>
                    </component>
                </li>
            </ul>
        </template>
    </section>
</template>

<script setup>
import { RouterLink } from 'vue-router'
import NumberSystemsGame from './NumberSystemsGame.vue'
import NetworksGame from './NetworksGame.vue'

defineProps({
    game: { type: String, default: null },
    v4: Boolean,
    selection: { type: Boolean, default: false },
    busy: { type: Boolean, default: false },
    assigned: { type: Array, default: () => [] },
})
const emit = defineEmits(['select'])
</script>

<style scoped>
.teaching-games {
    --game-night: #171c28;
    --game-board: #242c3c;
    --game-gold: #efd18a;
    --game-brass: #ad925a;
    --game-line: #615334;
    color: #243447;
    padding: 16px 6px 30px;
}

.teaching-games h1 { font-size: 1.6rem; font-weight: 700; line-height: 1.25; }
.teaching-games__heading p { margin-top: 7px; color: #68768a; font-size: .94rem; }
.teaching-games__grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(min(100%, 100px), 100px));
    gap: 16px;
    margin-top: 24px;
    padding: 0;
    list-style: none;
}

.teaching-games__grid li { min-width: 0; }
.teaching-games--selection .teaching-games__grid { grid-auto-rows: 1fr; }
.teaching-games--selection .game-tile { width: 100%; height: 100%; min-width: 0; min-height: 8rem; aspect-ratio: auto; box-sizing: border-box; }
.teaching-games--selection .game-tile__caption { min-height: 3rem; }
.game-tile {
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    aspect-ratio: 1;
    padding: 8px;
    border: 1px solid var(--game-line);
    border-radius: 10px;
    background: var(--game-night);
    color: var(--game-gold);
    text-decoration: none;
    box-shadow: inset 0 0 0 2px var(--game-night), inset 0 0 0 3px #3c3740, 0 2px 7px rgb(23 28 40 / .12);
    transition: border-color .16s ease, box-shadow .16s ease;
}

.game-tile:hover {
    border-color: var(--game-gold);
    box-shadow: inset 0 0 0 2px var(--game-night), inset 0 0 0 3px var(--game-line), 0 3px 9px rgb(23 28 40 / .2);
}
.game-tile:disabled { opacity: .6; cursor: default; }
.game-tile__caption span { display: block; margin-top: 4px; font-size: .6rem; text-align: center; }

.game-tile:focus-visible, .teaching-games__back:focus-visible {
    outline: 3px solid #ad7c1e;
    outline-offset: 5px;
}

.game-tile__board {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 4px;
    width: 44px;
    margin: 1px auto 6px;
}

.game-tile__board span {
    display: grid;
    place-items: center;
    aspect-ratio: 1;
    background: var(--game-board);
    border: 1px solid var(--game-line);
    border-bottom: 2px solid #373744;
    border-radius: 4px;
    font: 600 .78rem/1 Consolas, ui-monospace, monospace;
}

.game-tile__caption h2 { font-size: .75rem; font-weight: 700; line-height: 1.15; letter-spacing: -.02em; text-align: center; }
.game-tile__network { width: 60px; height: 44px; margin: 1px auto 6px; fill: var(--game-night); stroke: var(--game-gold); stroke-width: 2; }
.teaching-games__back { display: inline-flex; align-items: center; justify-content: center; gap: 10px; min-height: 44px; max-width: 100%; padding: 10px 16px; margin-bottom: 18px; border: 1px solid #c7d0de; border-radius: 10px; background: #f4f6fa; color: #334760; font-size: .9rem; font-weight: 600; line-height: 1.4; text-decoration: none; box-shadow: 0 1px 2px rgb(23 28 40 / .06); }
.teaching-games__back:hover { background: #e8edf5; border-color: #9aaac0; }
@media (max-width: 480px) { .teaching-games__back { width: 100%; justify-content: flex-start; } }
.game-placeholder { max-width: 660px; padding: clamp(28px, 6vw, 64px); border: 1px solid var(--game-line); border-radius: 18px; background: var(--game-night); color: var(--game-gold); }
.game-placeholder__symbol { margin-bottom: 28px; font: 600 clamp(2.5rem, 8vw, 4rem)/1 Consolas, ui-monospace, monospace; letter-spacing: .08em; }
.game-placeholder__symbol span { color: var(--game-brass); }
.game-placeholder p { margin-top: 12px; color: #e1d8c4; line-height: 1.6; }

.teaching-games--v4 {
    color: var(--v4-ink);
    padding: 8px 0 0;
}

.teaching-games--v4 .teaching-games__heading {
    padding: 14px 18px;
    border: 1px solid var(--v4-line);
    border-radius: 12px;
    background: var(--v4-card);
}

.teaching-games--v4 .teaching-games__heading p {
    color: inherit;
}

.teaching-games--v4 .teaching-games__grid {
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 8rem), 10rem));
    margin-top: 14px;
}

.teaching-games--v4 .teaching-games__back {
    border-color: var(--v4-line);
    background: var(--v4-card);
    color: var(--v4-teaching-ink);
}

.teaching-games--v4 .teaching-games__back:hover {
    background: var(--v4-teaching-tint);
}

@media (prefers-reduced-motion: reduce) { .game-tile { transition: none; } }
</style>
