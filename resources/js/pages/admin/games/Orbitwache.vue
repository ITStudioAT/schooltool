<template>
    <section class="orbitwache" aria-labelledby="orbitwache-title" @keydown="handleKeyDown">
        <header class="orbit-header">
            <div class="orbit-heading">
                <img :src="spaceControlLogo" class="orbit-logo" width="72" height="64" alt="" />
                <div>
                    <h2 id="orbitwache-title">{{ gameTitle }}</h2>
                    <p>Halte die Drohnenwellen auf und weiche ihren Plasmageschossen aus.</p>
                </div>
            </div>
            <GameSoundToggle />
        </header>

        <div class="orbit-console">
            <dl class="orbit-hud">
                <div>
                    <dt>Welle</dt>
                    <dd><output aria-live="off">{{ String(display.wave).padStart(2, '0') }}</output></dd>
                </div>
                <div>
                    <dt>Punkte</dt>
                    <dd><output aria-live="off">{{ score }}</output></dd>
                </div>
                <div>
                    <dt>Hülle</dt>
                    <dd class="hull">
                        <output aria-live="off">{{ display.hull }}</output>
                        <span class="hull-meter" aria-hidden="true">
                            <span v-for="unit in 3" :key="unit" :class="{ 'hull-meter__spent': unit > display.hull }"></span>
                        </span>
                    </dd>
                </div>
            </dl>

            <div class="orbit-field">
                <canvas
                    ref="board"
                    :width="arena.width * 2"
                    :height="arena.height * 2"
                    tabindex="0"
                    :aria-label="gameTitle + ' – Spielfeld'"
                    aria-describedby="orbitwache-controls">
                    Das Spielfeld benötigt einen Browser mit Canvas-Unterstützung.
                </canvas>
                <div v-if="display.paused" class="orbit-overlay">
                    <p>Pausiert</p>
                    <button type="button" class="orbit-primary" @click="togglePause">Fortsetzen</button>
                </div>
                <div v-else-if="display.phase === 'ready'" class="orbit-overlay">
                    <button type="button" class="orbit-primary" @click="start">Einsatz starten</button>
                </div>
                <div v-else-if="display.phase === 'lost'" class="orbit-overlay">
                    <p>Orbit verloren</p>
                    <span>{{ display.warning }}</span>
                    <button type="button" class="orbit-primary" @click="start">Neu starten</button>
                </div>
                <div v-else-if="display.phase === 'between'" class="orbit-overlay orbit-overlay--between" aria-hidden="true">
                    <p>Welle {{ display.wave }} abgewehrt</p>
                    <span>+250 Punkte</span>
                </div>
            </div>

            <div class="orbit-actions" aria-label="Flugsteuerung">
                <button
                    v-for="action in actions"
                    :key="action.value"
                    type="button"
                    :class="{ 'orbit-trigger': action.value === 'fire' }"
                    :aria-label="action.label"
                    :disabled="!canFly"
                    @pointerdown="hold($event, action.value)"
                    @pointerup="release"
                    @pointercancel="release"
                    @lostpointercapture="release"
                    @keydown="ignoreFireRepeat($event, action.value)"
                    @click="activate($event, action.value)">
                    {{ action.text }}
                </button>
                <button
                    type="button"
                    class="orbit-pause"
                    aria-keyshortcuts="P"
                    :disabled="!canPause"
                    @click="togglePause">
                    {{ display.paused ? 'Fortsetzen' : 'Pause' }}
                </button>
            </div>
            <p id="orbitwache-controls" class="orbit-keyboard">
                <span><kbd>←</kbd> <kbd>→</kbd> steuern</span>
                <span><kbd>Leertaste</kbd> feuert</span>
                <span><kbd>P</kbd> pausiert</span>
                <span>Bunker nehmen von beiden Seiten Schaden und erneuern sich mit jeder Welle.</span>
            </p>
        </div>
        <p class="orbit-screen-reader" role="status">{{ announcement }}</p>
    </section>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref, shallowRef } from 'vue'
import spaceControlLogo from '../../../../images/space-control-logo.png'
import GameSoundToggle from './GameSoundToggle.vue'
import { arena, createOrbitwache } from './orbitwache.js'
import { createOrbitwacheAudio } from './orbitwacheAudio.js'
import { paintOrbitwache } from './orbitwacheRender.js'
import { useGameActivity } from './useGameActivity.js'

const gameTitle = 'Space Control'
const actions = [
    { value: 'left', text: '←', label: 'Nach links steuern' },
    { value: 'right', text: '→', label: 'Nach rechts steuern' },
    { value: 'fire', text: 'Feuer', label: 'Feuer' },
]
const keyActions = { ArrowLeft: 'left', ArrowRight: 'right', KeyA: 'left', KeyD: 'right', Space: 'fire' }
const audio = createOrbitwacheAudio()
const game = createOrbitwache(audio.play)
const board = ref(null)
const display = shallowRef(readDisplay())
const keys = new Map()
const pointers = new Map()
const scoreFormat = new Intl.NumberFormat('de-AT')
const score = computed(() => scoreFormat.format(display.value.score))
const canPause = computed(() => ['running', 'between'].includes(display.value.phase))
const canFly = computed(() => display.value.phase === 'running' && !display.value.paused)
const announcement = computed(() => {
    const { phase, paused, hull, warning, wave } = display.value
    if (paused) return 'Pausiert'
    if (phase === 'lost') return 'Orbit verloren. ' + warning
    if (phase === 'between') return 'Welle ' + wave + ' abgewehrt.'
    return phase === 'running' ? 'Welle ' + wave + '. Hülle ' + hull + '.' : ''
})

let context
let reducedMotion
let previousTime = 0
let frame = null

function readDisplay() {
    const { phase, wave, score, hull, paused, warning } = game.state
    return { phase, wave, score, hull, paused, warning }
}

function present() {
    const next = readDisplay()
    if (Object.keys(next).some(key => next[key] !== display.value[key])) display.value = next
    paintOrbitwache(context, game.state, game.isShielded(), reducedMotion.matches)
}

function isHeld(action) {
    return [...keys.values(), ...pointers.values()].includes(action)
}

function animate(timestamp) {
    frame = null
    const elapsed = (timestamp - previousTime) / 1000
    previousTime = timestamp
    game.advance(elapsed, {
        direction: Number(isHeld('right')) - Number(isHeld('left')),
    })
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

function clearControls() {
    keys.clear()
    pointers.clear()
}

function start() {
    stop()
    clearControls()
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
    clearControls()
    if (game.state.paused) {
        stop()
    } else {
        board.value.focus({ preventScroll: true })
        run()
    }
    present()
}

function tapAction(action) {
    if (action === 'fire') game.fire()
    else game.move(action === 'left' ? -12 : 12)
}

function hold(event, action) {
    if (!canFly.value || event.button !== 0) return
    event.preventDefault()
    event.currentTarget.setPointerCapture(event.pointerId)
    pointers.set(event.pointerId, action)
    tapAction(action)
}

function release(event) {
    pointers.delete(event.pointerId)
}

function activate(event, action) {
    if (event.detail === 0) tapAction(action)
}

function ignoreFireRepeat(event, action) {
    if (action === 'fire' && event.repeat && (event.key === 'Enter' || event.code === 'Space')) event.preventDefault()
}

function handleKeyDown(event) {
    if (event.ctrlKey || event.metaKey || event.altKey || event.isComposing) return
    if (event.code === 'KeyP' && canPause.value) {
        event.preventDefault()
        if (!event.repeat) togglePause()
        return
    }
    const action = keyActions[event.code]
    if (!action || !canFly.value || (action === 'fire' && event.target !== board.value)) return
    event.preventDefault()
    if (!keys.has(event.code) && (action !== 'fire' || !event.repeat)) tapAction(action)
    keys.set(event.code, action)
}

function handleKeyUp(event) {
    keys.delete(event.code)
}

function clearKeys() {
    keys.clear()
}

onMounted(() => {
    context = board.value.getContext('2d')
    reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)')
    window.addEventListener('keyup', handleKeyUp)
    window.addEventListener('blur', clearControls)
    board.value.addEventListener('blur', clearKeys)
    present()
})

useGameActivity(active => {
    if (!active) {
        stop()
        clearControls()
        audio.setPaused(true)
    } else if (canPause.value && !game.state.paused) {
        audio.setPaused(false)
        run()
    }
})

onBeforeUnmount(() => {
    stop()
    window.removeEventListener('keyup', handleKeyUp)
    window.removeEventListener('blur', clearControls)
    board.value.removeEventListener('blur', clearKeys)
    audio.dispose()
})
</script>

<style scoped>
.orbitwache {
    --orbit-ink: #1d233b;
    --orbit-brass: #f3c282;
    --orbit-text: #eaf3ff;
    --orbit-muted: #aebbd2;
    --orbit-line: #394864;
    max-width: 748px;
    padding: clamp(10px, 2vw, 22px);
    border: 1px solid #d5dce2;
    border-radius: 20px;
    color: var(--orbit-ink);
    background: #f4f3ef;
    font-family: "Segoe UI", sans-serif;
}

.orbit-header {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    justify-content: space-between;
    gap: 8px 16px;
    margin-bottom: 16px;
}

.orbit-heading {
    display: flex;
    align-items: center;
    gap: 12px;
}

.orbit-logo {
    flex-shrink: 0;
    object-fit: contain;
}

.orbit-header h2 {
    margin: 0;
    font: 730 clamp(2rem, 5vw, 3.2rem)/1.02 "Bahnschrift", "Segoe UI", sans-serif;
    letter-spacing: -0.055em;
}

.orbit-header p { margin: 6px 0 0; color: #435266; }

.orbitwache button {
    min-width: 44px;
    min-height: 44px;
    padding: 6px 13px;
    border: 1px solid transparent;
    border-radius: 7px;
    font: 650 0.9rem/1.2 "Segoe UI", sans-serif;
    cursor: pointer;
    touch-action: manipulation;
}

.orbitwache button:disabled { opacity: 0.48; cursor: default; }
.orbitwache button:focus-visible, .orbit-field canvas:focus-visible { outline: 3px solid #5cc5e9; outline-offset: 3px; }

.orbit-console {
    overflow: hidden;
    padding: 12px;
    border: 1px solid #48536c;
    border-radius: 14px;
    background: #151f34;
    color: var(--orbit-text);
    box-shadow: 0 12px 26px #1625382e;
}

.orbit-hud {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    margin: 0 0 9px;
    font-family: Consolas, ui-monospace, monospace;
    font-variant-numeric: tabular-nums;
}

.orbit-hud > div { min-width: 0; padding: 1px 14px; }
.orbit-hud > div + div { border-inline-start: 1px solid var(--orbit-line); }
.orbit-hud dt { color: var(--orbit-muted); font-size: 0.74rem; }
.orbit-hud dd { margin: 0; font-size: clamp(1.05rem, 3vw, 1.52rem); font-weight: 700; }
.hull { display: flex; align-items: center; gap: 8px; }
.hull-meter { display: flex; gap: 4px; }
.hull-meter span { width: 7px; height: 11px; background: #8fe1df; transform: skewX(-12deg); }
.hull-meter .hull-meter__spent { background: var(--orbit-line); }

.orbit-field {
    position: relative;
    border: 1px solid #5a6780;
    border-radius: 7px;
    background: #151a2e;
}

.orbit-field canvas {
    display: block;
    width: 100%;
    height: auto;
    border-radius: inherit;
}

.orbit-overlay {
    position: absolute;
    inset: 52% auto auto 50%;
    display: grid;
    gap: 9px;
    max-width: calc(100% - 24px);
    min-width: min(220px, calc(100% - 24px));
    transform: translate(-50%, -50%);
    padding: 16px;
    text-align: center;
    color: var(--orbit-text);
    background: #151e34ed;
    border: 1px solid #8997ae;
    border-radius: 9px;
}

.orbit-overlay p { margin: 0; font-size: clamp(1.07rem, 3vw, 1.4rem); font-weight: 700; }
.orbit-overlay span { color: var(--orbit-muted); font-size: 0.86rem; }
.orbit-overlay--between { pointer-events: none; }

.orbit-actions {
    display: grid;
    grid-template-columns: 1fr 1fr 1.5fr 1.2fr;
    gap: 8px;
    margin-top: 10px;
}

.orbit-actions button { background: #25344d; color: var(--orbit-text); border-color: #51607b; }
.orbit-actions button:not(:disabled):hover { background: #314462; }
.orbit-actions button:active { transform: translateY(1px); }
.orbit-actions button:nth-child(-n+2) { font-size: 1.24rem; }
.orbitwache .orbit-primary, .orbit-actions .orbit-trigger { color: #242135; background: var(--orbit-brass); border-color: #ffdaaa; }
.orbitwache .orbit-primary:hover, .orbit-actions .orbit-trigger:not(:disabled):hover { background: #ffd398; }
.orbit-actions .orbit-pause { padding-inline: 5px; }

.orbit-keyboard {
    display: flex;
    flex-wrap: wrap;
    gap: 4px 13px;
    margin: 10px 0 0;
    font-size: 0.76rem;
    color: var(--orbit-muted);
}

.orbit-keyboard kbd { color: var(--orbit-text); font: inherit; font-weight: 650; }
.orbit-screen-reader { position: absolute; width: 1px; height: 1px; padding: 0; overflow: hidden; clip-path: inset(50%); }

@media (max-width: 520px) {
    .orbit-header { margin-bottom: 10px; }
    .orbit-logo { width: 56px; height: 50px; }
    .orbit-header p { font-size: 0.86rem; }
    .orbit-console { padding: 7px; }
    .orbit-hud > div { padding-inline: 7px; }
    .orbit-actions { gap: 5px; }
    .orbit-actions button { padding-inline: 6px; font-size: 0.8rem; }
}
</style>
