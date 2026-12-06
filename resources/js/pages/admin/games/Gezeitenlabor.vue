<template>
    <section class="gezeitenlabor" aria-labelledby="gezeitenlabor-title" @keydown="pauseFromKeyboard">
        <header>
            <BallBopIcon class="game-mark" />
            <div>
                <h2 id="gezeitenlabor-title">Ball Bop</h2>
                <p>Triff gleichfarbige Kugeln und räume das Feld.</p>
            </div>
            <GameSoundToggle />
        </header>

        <div class="game">
            <div class="field">
                <canvas
                    ref="board"
                    width="1040"
                    height="1100"
                    tabindex="0"
                    aria-label="Spielfeld"
                    aria-describedby="gezeitenlabor-controls">
                    Dieses Spiel benötigt einen Browser mit Canvas-Unterstützung.
                </canvas>
                <button
                    v-if="state?.paused"
                    type="button"
                    class="result result--paused"
                    aria-label="Pausiert. Spiel fortsetzen"
                    @click="togglePause">
                    Pausiert
                </button>
                <p v-else-if="state?.outcome === 'clear' || state?.outcome === 'blocked'" class="result" aria-hidden="true">
                    {{ state.message }}
                </p>
            </div>

            <aside class="panel" aria-label="Spielstand und Steuerung">
                <dl class="readout primary">
                    <dt>Level</dt>
                    <dd><output class="level metric" aria-live="off">{{ state?.level }}</output></dd>
                </dl>
                <dl class="readout primary">
                    <dt>Punkte</dt>
                    <dd><output class="score metric" aria-live="off">{{ state?.score }}</output></dd>
                </dl>
                <dl class="readout">
                    <dt>Noch im Feld</dt>
                    <dd><output class="remaining metric" aria-live="off">{{ state?.remaining }}</output></dd>
                </dl>
                <dl class="readout">
                    <dt>Nächste Kugel</dt>
                    <dd class="next">
                        <canvas
                            v-if="state?.next"
                            ref="nextBall"
                            class="next-ball"
                            width="76"
                            height="76"
                            aria-hidden="true" />
                        <span>{{ state?.next?.name ?? '–' }}</span>
                    </dd>
                </dl>
                <p v-if="state && !state.outcome" class="phase">
                    <template v-if="state.graceSeconds">Feld sinkt in {{ state.graceSeconds }} s.</template>
                    <template v-else>{{ state.paused ? 'Absenken angehalten.' : 'Das Feld sinkt.' }}</template>
                </p>
                <p class="status" role="status" :data-outcome="state?.outcome">
                    {{ state?.paused ? 'Spiel pausiert.' : state?.message }}
                </p>
                <button type="button" aria-keyshortcuts="P" :disabled="!state?.canPause" @click="togglePause">
                    {{ state?.paused ? 'Fortsetzen' : 'Pause' }}
                </button>
                <p id="gezeitenlabor-controls" class="controls">
                    <span>Mit der Maus zielen und klicken. Am Touchscreen ziehen und loslassen.</span>
                    <span><kbd>←</kbd> <kbd>→</kbd> zielen. <kbd>Leertaste</kbd> schießt.</span>
                    <span><kbd>P</kbd> pausiert oder setzt fort.</span>
                    <span>Ab drei verbundenen Kugeln derselben Farbe löst sich die Gruppe auf.</span>
                    <span>10 Punkte je gelöster Kugel. Ab der vierten gibt es je 5 extra.</span>
                </p>
                <button type="button" @click="restart">Neu starten</button>
            </aside>
        </div>
    </section>
</template>

<script setup>
import { onBeforeUnmount, onMounted, ref, shallowRef, watchPostEffect } from 'vue'
import BallBopIcon from './BallBopIcon.vue'
import GameSoundToggle from './GameSoundToggle.vue'
import { createGezeitenlabor } from './gezeitenlabor.js'
import { drawBubble } from './gezeitenlaborBubbles.js'
import { useGameActivity } from './useGameActivity.js'

const board = ref(null)
const nextBall = ref(null)
const state = shallowRef(null)
let game

onMounted(() => {
    game = createGezeitenlabor(board.value, (nextState) => {
        state.value = nextState
    })
})

useGameActivity(active => game?.setActive(active))
onBeforeUnmount(() => game?.dispose())

watchPostEffect(() => {
    const preview = nextBall.value
    const palette = state.value?.next
    if (!preview || !palette) return

    const context = preview.getContext('2d')
    const center = preview.width / 2
    context.clearRect(0, 0, preview.width, preview.height)
    drawBubble(context, center, center, center - 3, palette)
})

function restart() {
    game.reset()
    board.value.focus()
}

function togglePause() {
    const wasPaused = state.value?.paused
    game.togglePause()
    if (wasPaused) board.value.focus({ preventScroll: true })
}

function pauseFromKeyboard(event) {
    const hasGameFocus = event.target === board.value || event.target instanceof HTMLButtonElement
    if (!hasGameFocus || !state.value?.canPause || event.repeat || event.isComposing
        || event.altKey || event.ctrlKey || event.metaKey || event.key.toLowerCase() !== 'p') return

    event.preventDefault()
    togglePause()
}
</script>

<style scoped>
.gezeitenlabor {
  color-scheme: light;
  font: 16px/1.5 "Segoe UI", sans-serif;
  color: #143b3c;
  background: #e6eee6 radial-gradient(ellipse at 28% 0%, #f5f8ee, transparent 70%);
  container-type: inline-size;
  max-width: 978px;
  padding: clamp(12px, 2vw, 22px);
  border-radius: 16px;
  --ink: #143b3c;
  --muted: #385e5c;
  --rule: #a9c1b6;
  --paper: #f4f7ed;
}

header {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
  align-items: center;
  gap: 18px;
  margin-bottom: 22px;
}

.game-mark { font-size: 52px; }

h2 {
  margin: 0;
  font: 700 clamp(1.7rem, 4vw, 2.5rem)/1 "Bahnschrift", "Segoe UI", sans-serif;
  letter-spacing: -.055em;
}

header p { margin: 4px 0 0; color: var(--muted); }

.game {
  display: grid;
  grid-template-columns: minmax(0, 620px) minmax(215px, 1fr);
  align-items: start;
  gap: 16px;
}

.field {
  position: relative;
  min-width: 0;
  background: #092d39;
  border: 1px solid #163f41;
  border-radius: 26px 26px 12px 12px;
  box-shadow: 0 12px 22px #143b3c25;
}

.field canvas {
  display: block;
  width: 100%;
  aspect-ratio: 520 / 550;
  border-radius: inherit;
  cursor: crosshair;
  touch-action: none;
}

.field canvas:focus-visible, button:focus-visible {
  outline: 3px solid #08786d;
  outline-offset: 4px;
}

.panel {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1.15fr);
  gap: 14px 12px;
  align-content: start;
  padding: 22px;
  border: 1px solid var(--rule);
  border-radius: 12px;
  background: var(--paper);
}

.readout {
  display: grid;
  gap: 4px;
  margin: 0;
}

dt { color: var(--muted); font-weight: 600; }
dd { margin: 0; }

.metric {
  display: block;
  font: 600 2.45rem/1 "Bahnschrift", "Segoe UI", sans-serif;
  font-variant-numeric: tabular-nums;
  letter-spacing: -.04em;
  overflow-wrap: anywhere;
}

.remaining { font-size: 1.6rem; }
.primary { padding-bottom: 12px; border-bottom: 1px solid var(--rule); }
.phase, .status, .controls, button { grid-column: 1 / -1; }

.phase {
  margin: 0 0 -7px;
  color: var(--muted);
  font-size: .9rem;
  font-weight: 600;
  font-variant-numeric: tabular-nums;
}

.next {
  display: flex;
  align-items: center;
  gap: 9px;
  font-weight: 600;
}

.next-ball {
  display: block;
  width: 27px;
  height: 27px;
  flex: 0 0 auto;
}

.status {
  align-content: center;
  margin: 0;
  min-height: 3.5em;
  padding: 8px 10px;
  border-left: 3px solid #487e75;
  color: var(--ink);
  background: #e3eee6;
}

.status[data-outcome="blocked"] { border-color: #b85243; }

.controls {
  display: grid;
  gap: 5px;
  margin: 0;
  padding-top: 15px;
  border-top: 1px solid var(--rule);
  color: var(--muted);
  font-size: .9rem;
}

kbd {
  font: inherit;
  color: var(--ink);
  font-weight: 600;
  white-space: nowrap;
}

button {
  min-height: 44px;
  padding: 8px 14px;
  border: 1px solid transparent;
  border-radius: 7px;
  background: #194f4c;
  color: #fff;
  font: inherit;
  font-weight: 600;
  cursor: pointer;
}

button:enabled:hover { background: #103c3c; }
button:enabled:active { background: #0c3033; }
button:disabled { opacity: .6; cursor: default; }

.result {
  position: absolute;
  inset: 56% 8% auto;
  margin: 0;
  padding: 16px;
  text-align: center;
  color: #f4f7ed;
  background: #143b3c;
  border: 1px solid #83b7a9;
  border-radius: 8px;
  font-size: 1.15rem;
  font-weight: 600;
  pointer-events: none;
}

.result--paused {
  inset: 50% auto auto 50%;
  transform: translate(-50%, -50%);
  padding: 10px 24px;
  background: #102f37e8;
  font-size: clamp(1.25rem, 3.5vw, 1.65rem);
  pointer-events: auto;
  touch-action: manipulation;
}

@container (max-width: 660px) {
  header { gap: 10px; margin-bottom: 14px; }
  header p { font-size: .9rem; }
  .game-mark { font-size: 40px; }
  .game { grid-template-columns: 1fr; gap: 12px; }
  .field { border-radius: 16px 16px 9px 9px; }
  .panel { padding: 14px; }
  .status { min-height: 0; }
}
</style>
