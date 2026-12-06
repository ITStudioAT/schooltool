import { watch } from 'vue'
import { gameSoundEnabled } from './gameSound.js'

export function createGameAudio({ onEnable, onClose } = {}) {
    let context
    let output
    let paused = false

    function withAudio(play) {
        if (!gameSoundEnabled.value || paused) return
        const AudioContext = window.AudioContext ?? window.webkitAudioContext
        if (!AudioContext) return
        try {
            if (!context) {
                context = new AudioContext()
                output = context.createGain()
                output.connect(context.destination)
            }
            const active = context
            if (active.state === 'running') {
                play?.(active, output)
            } else {
                active.resume().then(() => {
                    if (context === active && !paused && gameSoundEnabled.value) play?.(active, output)
                }).catch(() => {})
            }
        } catch {
            // Sound stays optional when the browser cannot open an audio output.
        }
    }

    function tone({ wave = 'sine', from, to = from, duration, volume, delay = 0, startDelay = 0.005, attack = 0.012 }) {
        if (!gameSoundEnabled.value || paused || context?.state !== 'running') return
        const oscillator = context.createOscillator()
        const gain = context.createGain()
        const start = context.currentTime + startDelay + delay
        const end = start + duration
        oscillator.type = wave
        oscillator.frequency.setValueAtTime(from, start)
        oscillator.frequency.exponentialRampToValueAtTime(to, end)
        gain.gain.setValueAtTime(0.001, start)
        gain.gain.linearRampToValueAtTime(volume, start + attack)
        gain.gain.exponentialRampToValueAtTime(0.001, end)
        oscillator.connect(gain).connect(output)
        oscillator.onended = () => {
            oscillator.disconnect()
            gain.disconnect()
        }
        oscillator.start(start)
        oscillator.stop(end)
    }

    function close() {
        const previous = context
        if (output) {
            output.gain.value = 0
            output.disconnect()
        }
        context = null
        output = null
        onClose?.()
        if (previous && previous.state !== 'closed') previous.close().catch(() => {})
    }

    const stopWatching = watch(gameSoundEnabled, enabled => {
        if (!enabled) close()
        else if (!paused) {
            withAudio()
            onEnable?.()
        }
    }, { flush: 'sync' })

    return {
        withAudio,
        tone,
        unlock() {
            withAudio()
        },
        setPaused(value) {
            paused = value
            if (paused) context?.suspend().catch(() => {})
            else withAudio()
        },
        reset() {
            close()
            paused = false
        },
        dispose() {
            stopWatching()
            close()
        },
    }
}
