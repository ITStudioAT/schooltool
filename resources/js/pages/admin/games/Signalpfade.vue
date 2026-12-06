<template>
    <section class="signalpfade" aria-labelledby="signalpfade-title" @keydown="handleKey">
        <header class="signal-header">
            <div class="signal-heading">
                <GhostManIcon class="signal-game-logo" />
                <div>
                    <h2 id="signalpfade-title">{{ gameTitle }}</h2>
                    <p>Sammle die gelben Signale und weiche den Scannern aus.</p>
                </div>
            </div>
            <GameSoundToggle />
        </header>

        <div class="signal-console">
            <dl class="signal-hud">
                <div>
                    <dt>Runde</dt>
                    <dd><output aria-live="off">{{ String(display.round).padStart(2, '0') }}</output></dd>
                </div>
                <div>
                    <dt>Signale übrig</dt>
                    <dd><output aria-live="off">{{ display.signals }}</output></dd>
                </div>
                <div>
                    <dt>Punkte</dt>
                    <dd><output aria-live="off">{{ score }}</output></dd>
                </div>
                <div>
                    <dt id="signal-energy-label">Akku</dt>
                    <dd>
                        <div
                            class="signal-energy"
                            role="meter"
                            aria-labelledby="signal-energy-label"
                            aria-valuemin="0"
                            :aria-valuemax="maxEnergy"
                            :aria-valuenow="display.energy"
                            :aria-valuetext="`${display.energy} von ${maxEnergy}`">
                            <span
                                v-for="unit in maxEnergy"
                                :key="unit"
                                class="signal-energy__cell"
                                :class="{ 'signal-energy__cell--charged': unit <= display.energy }"
                                aria-hidden="true"></span>
                        </div>
                    </dd>
                </div>
            </dl>

            <div class="signal-field">
                <canvas
                    ref="board"
                    :width="maze.columns * mazeTile"
                    :height="maze.rows * mazeTile"
                    :style="{ aspectRatio: maze.columns + ' / ' + maze.rows }"
                    tabindex="0"
                    :aria-label="gameTitle + ' – Spielfeld'"
                    aria-describedby="signalpfade-controls"
                    @pointerdown="beginSwipe"
                    @pointerup="finishSwipe"
                    @pointercancel="clearSwipe">
                    Das Labyrinth benötigt einen Browser mit Canvas-Unterstützung.
                </canvas>
                <div v-if="display.paused" class="signal-overlay">
                    <p>Pausiert</p>
                    <button type="button" class="signal-primary" @click="togglePause">Fortsetzen</button>
                    <button type="button" @click="start">Neu starten</button>
                </div>
                <div v-else-if="display.phase === 'ready'" class="signal-overlay">
                    <button type="button" class="signal-primary" @click="start">Runde starten</button>
                </div>
                <div v-else-if="display.phase === 'lost'" class="signal-overlay">
                    <p>Akku leer</p>
                    <button type="button" class="signal-primary" @click="start">Neu starten</button>
                </div>
                <div v-else-if="display.phase === 'between'" class="signal-overlay signal-overlay--between" aria-hidden="true">
                    <p>Runde {{ display.round }} geschafft</p>
                    <span>+300 Punkte</span>
                </div>
            </div>

            <div class="signal-actions" aria-label="Richtungssteuerung">
                <button
                    v-for="direction in controls"
                    :key="direction.turn"
                    type="button"
                    :aria-label="direction.label"
                    :disabled="!canSteer"
                    @click="game.steer(direction.turn)">
                    {{ direction.arrow }}
                </button>
                <button type="button" aria-keyshortcuts="P" :disabled="!canPause" @click="togglePause">
                    {{ display.paused ? 'Fortsetzen' : 'Pause' }}
                </button>
            </div>
            <p id="signalpfade-controls" class="signal-instructions">
                <span>Pfeiltasten oder eine Wischbewegung steuern.</span>
                <span><kbd>P</kbd> pausiert.</span>
            </p>
        </div>
        <p class="signal-screen-reader" role="status">{{ announcement }}</p>
    </section>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref, shallowRef } from 'vue'
import GameSoundToggle from './GameSoundToggle.vue'
import GhostManIcon from './GhostManIcon.vue'
import { createSignalpfade, maxEnergy } from './signalpfade.js'
import { createSignalpfadeAudio } from './signalpfadeAudio.js'
import { maze } from './signalpfadeMaps.js'
import { mazeTile, paintSignalpfade } from './signalpfadeRender.js'
import { useGameActivity } from './useGameActivity.js'

const gameTitle = 'Ghost Man'
const controls = [
    { turn: 'left', arrow: '←', label: 'Nach links' },
    { turn: 'up', arrow: '↑', label: 'Nach oben' },
    { turn: 'down', arrow: '↓', label: 'Nach unten' },
    { turn: 'right', arrow: '→', label: 'Nach rechts' },
]
const keys = {
    ArrowUp: 'up', ArrowRight: 'right', ArrowDown: 'down', ArrowLeft: 'left',
    KeyW: 'up', KeyD: 'right', KeyS: 'down', KeyA: 'left',
}
const audio = createSignalpfadeAudio()
const game = createSignalpfade(audio.play)
const board = ref(null)
const display = shallowRef(readDisplay())
const numberFormat = new Intl.NumberFormat('de-AT')
const score = computed(() => numberFormat.format(display.value.score))
const canPause = computed(() => ['running', 'between'].includes(display.value.phase))
const canSteer = computed(() => display.value.phase === 'running' && !display.value.paused)
const announcement = computed(() => {
    const { phase, paused, energy, round } = display.value
    if (paused) return 'Pausiert'
    if (phase === 'lost') return 'Akku leer.'
    if (phase === 'between') return 'Runde ' + round + ' geschafft.'
    return phase === 'running' ? 'Runde ' + round + '. Akku ' + energy + '.' : ''
})

let frame = null
let previousTime = 0
let context
let boardSize
let reducedMotion
let swipe

function readDisplay() {
    const { phase, paused, round, score, energy, signals } = game.state
    return { phase, paused, round, score, energy, signals: signals.size }
}

function present() {
    const next = readDisplay()
    if (Object.keys(next).some(key => next[key] !== display.value[key])) display.value = next
    paintSignalpfade(context, game.state, game.isShielded(), reducedMotion.matches)
}

function fitBoard() {
    const canvas = board.value
    const { width, height } = canvas.getBoundingClientRect()
    const scale = window.devicePixelRatio || 1
    const pixelsWide = Math.round(width * scale)
    const pixelsHigh = Math.round(height * scale)
    if (!pixelsWide || !pixelsHigh) return
    if (canvas.width !== pixelsWide) canvas.width = pixelsWide
    if (canvas.height !== pixelsHigh) canvas.height = pixelsHigh
    present()
}

function animate(timestamp) {
    frame = null
    game.advance((timestamp - previousTime) / 1000)
    previousTime = timestamp
    present()
    if (canPause.value && !game.state.paused) frame = requestAnimationFrame(animate)
}

function run() {
    if (frame !== null) return
    previousTime = performance.now()
    frame = requestAnimationFrame(animate)
}

function stop() {
    if (frame !== null) cancelAnimationFrame(frame)
    frame = null
}

function start() {
    stop()
    clearSwipe()
    audio.reset()
    audio.unlock()
    game.reset()
    present()
    board.value.focus({ preventScroll: true })
    run()
}

function togglePause() {
    if (!canPause.value) return
    game.togglePause()
    audio.setPaused(game.state.paused)
    clearSwipe()
    if (game.state.paused) {
        stop()
    } else {
        board.value.focus({ preventScroll: true })
        run()
    }
    present()
}

function handleKey(event) {
    if (event.ctrlKey || event.metaKey || event.altKey || event.isComposing) return
    if (event.code === 'KeyP' && canPause.value) {
        event.preventDefault()
        if (!event.repeat) togglePause()
    } else if (keys[event.code] && canSteer.value) {
        event.preventDefault()
        if (!event.repeat) game.steer(keys[event.code])
    }
}

function beginSwipe(event) {
    if (!canSteer.value || event.pointerType === 'mouse') return
    swipe = { x: event.clientX, y: event.clientY, id: event.pointerId }
    event.currentTarget.setPointerCapture(event.pointerId)
}

function finishSwipe(event) {
    if (swipe?.id !== event.pointerId) return
    const horizontal = event.clientX - swipe.x
    const vertical = event.clientY - swipe.y
    clearSwipe()
    if (Math.max(Math.abs(horizontal), Math.abs(vertical)) < 14) return
    if (Math.abs(horizontal) > Math.abs(vertical)) game.steer(horizontal > 0 ? 'right' : 'left')
    else game.steer(vertical > 0 ? 'down' : 'up')
}

function clearSwipe() {
    swipe = null
}

onMounted(() => {
    context = board.value.getContext('2d')
    reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)')
    boardSize = new ResizeObserver(fitBoard)
    boardSize.observe(board.value)
    window.addEventListener('resize', fitBoard)
    fitBoard()
})

useGameActivity(active => {
    if (!active) {
        stop()
        clearSwipe()
        audio.setPaused(true)
    } else if (canPause.value && !game.state.paused) {
        fitBoard()
        audio.setPaused(false)
        run()
    }
})

onBeforeUnmount(() => {
    boardSize.disconnect()
    window.removeEventListener('resize', fitBoard)
    stop()
    audio.dispose()
})
</script>

<style scoped>
.signalpfade {
    --signal-ink: #203d38;
    --signal-moss: #315a4e;
    --signal-paper: #f0efe2;
    --signal-line: #b4c1ad;
    --signal-copper: #945722;
    max-width: 748px;
    padding: clamp(10px, 2vw, 22px);
    border: 1px solid #bdc9b8;
    border-radius: 18px;
    color: var(--signal-ink);
    background: #e6ecdf;
    font-family: "Segoe UI", sans-serif;
}

.signal-header {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    justify-content: space-between;
    gap: 8px 16px;
    margin-bottom: 16px;
}

.signal-heading {
    display: flex;
    align-items: center;
    gap: 12px;
}

.signal-game-logo {
    font-size: clamp(40px, 6vw, 56px);
}

.signal-header h2 {
    margin: 0;
    font: 730 clamp(2rem, 5vw, 3.2rem)/1.02 "Bahnschrift", "Segoe UI", sans-serif;
    letter-spacing: -0.052em;
}

.signal-header p { margin: 6px 0 0; color: #435d51; }

.signal-console {
    padding: 11px;
    border: 1px solid var(--signal-line);
    border-radius: 10px;
    background: var(--signal-paper);
    box-shadow: 0 10px 24px #204a3b1a;
}

.signal-hud {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    margin: 0 0 11px;
    font: 650 0.79rem/1.25 Consolas, ui-monospace, monospace;
    font-variant-numeric: tabular-nums;
}

.signal-hud > div { min-width: 0; padding: 0 12px; }
.signal-hud > div + div { border-inline-start: 1px solid var(--signal-line); }
.signal-hud dt { color: #455e51; }
.signal-hud dd { margin: 4px 0 0; font-size: clamp(1.05rem, 3vw, 1.48rem); }
.signal-hud > div:nth-child(2) dd { color: var(--signal-copper); }

.signal-energy {
    position: relative;
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 2px;
    width: 36px;
    height: 18px;
    margin: 6px 5px 0 0;
    padding: 2px;
    border: 2px solid currentColor;
    border-radius: 3px;
}

.signal-energy::after {
    content: "";
    position: absolute;
    inset-inline-end: -5px;
    top: 3px;
    width: 3px;
    height: 8px;
    border-radius: 0 1px 1px 0;
    background: currentColor;
}

.signal-energy__cell { border: 1px solid currentColor; border-radius: 1px; }
.signal-energy__cell--charged { background: currentColor; }

.signal-field {
    position: relative;
    overflow: hidden;
    border: 1px solid #35564a;
    border-radius: 6px;
}

.signal-field canvas { display: block; width: 100%; height: auto; touch-action: none; }
.signal-field canvas:focus-visible { outline: 3px solid #c78034; outline-offset: -4px; }

.signalpfade button {
    min-width: 44px;
    min-height: 44px;
    padding: 6px 12px;
    border: 1px solid #9fae96;
    border-radius: 6px;
    color: var(--signal-ink);
    background: #dfe9d7;
    font: 650 0.9rem/1.2 "Segoe UI", sans-serif;
    cursor: pointer;
    touch-action: manipulation;
}

.signalpfade button:focus-visible { outline: 3px solid #a56024; outline-offset: 3px; }
.signalpfade button:hover:not(:disabled) { background: #d1dfc7; }
.signalpfade button:disabled { opacity: 0.53; cursor: default; }
.signalpfade .signal-primary { color: #fff; background: var(--signal-moss); border-color: var(--signal-moss); }
.signalpfade .signal-primary:hover { background: #25473e; }

.signal-overlay {
    position: absolute;
    inset: 52% auto auto 50%;
    display: grid;
    gap: 7px;
    width: min(230px, calc(100% - 24px));
    transform: translate(-50%, -50%);
    padding: 13px;
    border: 1px solid #8da78f;
    border-radius: 7px;
    text-align: center;
    color: var(--signal-ink);
    background: #f5f2e7fa;
    box-shadow: 0 8px 20px #1e3c3a47;
}

.signal-overlay p { margin: 0; font-size: clamp(1.08rem, 3vw, 1.36rem); font-weight: 720; }
.signal-overlay span { color: var(--signal-copper); font: 700 0.85rem Consolas, ui-monospace, monospace; }
.signal-overlay--between { pointer-events: none; }

.signal-actions { display: grid; grid-template-columns: repeat(4, 1fr) 1.65fr; gap: 6px; margin-top: 10px; }
.signal-actions button:not(:last-child) { font-size: 1.25rem; }
.signal-actions button:last-child { padding-inline: 5px; }
.signal-instructions { display: flex; flex-wrap: wrap; gap: 4px 10px; margin: 9px 0 1px; color: #40594e; font-size: 0.79rem; }
.signal-instructions kbd { font: inherit; font-weight: 700; }
.signal-screen-reader { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }

@media (max-width: 520px) {
    .signal-header { margin-bottom: 10px; }
    .signal-header p { font-size: 0.87rem; }
    .signal-console { padding: 7px; }
    .signal-hud { font-size: 0.68rem; }
    .signal-hud > div { padding-inline: 6px; }
    .signal-actions { gap: 4px; }
    .signal-actions button { padding-inline: 4px; }
}
</style>
