const errorBeats = 3
export const errorBeatDuration = 550
export const errorDuration = errorBeats * errorBeatDuration

export function createGezeitenlaborAudio() {
    let audio

    function tone({ wave, from, to, duration, volume, delay = 0 }) {
        if (audio?.state !== 'running') return

        const oscillator = audio.createOscillator()
        const gain = audio.createGain()
        const start = audio.currentTime + 0.005 + delay
        const end = start + duration
        oscillator.type = wave
        oscillator.frequency.setValueAtTime(from, start)
        oscillator.frequency.exponentialRampToValueAtTime(to, end)
        gain.gain.setValueAtTime(0.001, start)
        gain.gain.linearRampToValueAtTime(volume, start + 0.012)
        gain.gain.exponentialRampToValueAtTime(0.001, end)
        oscillator.connect(gain).connect(audio.destination)
        oscillator.onended = () => {
            oscillator.disconnect()
            gain.disconnect()
        }
        oscillator.start(start)
        oscillator.stop(end)
    }

    function withAudio(play) {
        const AudioContext = window.AudioContext ?? window.webkitAudioContext
        if (!AudioContext) return

        try {
            audio ??= new AudioContext()
            const context = audio
            if (context.state === 'running') {
                play()
            } else {
                context.resume().then(() => {
                    if (audio === context) play()
                }).catch(() => {})
            }
        } catch {
            // The game remains playable when the browser cannot open an audio output.
        }
    }

    function shot() {
        withAudio(() => tone({ wave: 'triangle', from: 340, to: 160, duration: 0.12, volume: 0.11 }))
    }

    function pop() {
        tone({ wave: 'sine', from: 760, to: 430, duration: 0.16, volume: 0.12 })
        tone({ wave: 'sine', from: 1080, to: 650, duration: 0.14, volume: 0.07, delay: 0.045 })
    }

    function error() {
        withAudio(() => {
            for (let beat = 0; beat < errorBeats; beat++) {
                const delay = beat * errorBeatDuration / 1000
                tone({ wave: 'square', from: 252, to: 212, duration: 0.11, volume: 0.105, delay })
                tone({ wave: 'sawtooth', from: 177, to: 120, duration: 0.19, volume: 0.075, delay: delay + 0.09 })
            }
        })
    }

    function shatter() {
        tone({ wave: 'sine', from: 1460, to: 1180, duration: 0.67, volume: 0.08 })
        tone({ wave: 'sine', from: 2180, to: 1550, duration: 0.79, volume: 0.042, delay: 0.24 })
        tone({ wave: 'sine', from: 1140, to: 920, duration: 0.91, volume: 0.035, delay: 0.56 })
    }

    function success() {
        const melody = [
            { pitch: 523.25, delay: 0.17, duration: 0.27 },
            { pitch: 659.25, delay: 0.35, duration: 0.27 },
            { pitch: 783.99, delay: 0.53, duration: 0.27 },
            { pitch: 880, delay: 0.71, duration: 0.29 },
            { pitch: 1046.50, delay: 0.94, duration: 0.76 },
        ]
        for (const { pitch, delay, duration } of melody) {
            tone({ wave: 'triangle', from: pitch, to: pitch, duration, volume: 0.083, delay })
        }
        tone({ wave: 'sine', from: 523.25, to: 523.25, duration: 0.92, volume: 0.063, delay: 0.94 })
        tone({ wave: 'sine', from: 659.25, to: 659.25, duration: 0.83, volume: 0.048, delay: 0.96 })
        tone({ wave: 'sine', from: 783.99, to: 783.99, duration: 0.88, volume: 0.04, delay: 0.98 })
    }

    function setPaused(paused) {
        if (paused) {
            audio?.suspend().catch(() => {})
        } else {
            withAudio(() => {})
        }
    }

    function dispose() {
        if (audio && audio.state !== 'closed') audio.close().catch(() => {})
        audio = null
    }

    return { shot, pop, error, shatter, success, setPaused, dispose }
}
