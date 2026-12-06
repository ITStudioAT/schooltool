import { createGameAudio } from './gameAudio.js'

const errorBeats = 3
export const errorBeatDuration = 550
export const errorDuration = errorBeats * errorBeatDuration

function descentBuffer(context) {
    const period = 1.65
    const buffer = context.createBuffer(1, Math.round(period * context.sampleRate), context.sampleRate)
    const samples = buffer.getChannelData(0)
    const pulses = [
        { start: 0, duration: 0.64, pitch: 154, volume: 0.047 },
        { start: 0.78, duration: 0.49, pitch: 118, volume: 0.031 },
    ]
    for (const { start, duration, pitch, volume } of pulses) {
        const first = Math.round(start * context.sampleRate)
        const length = Math.round(duration * context.sampleRate)
        for (let index = 0; index < length; index++) {
            const time = index / context.sampleRate
            const envelope = Math.min(1, time / 0.045) * (1 - index / length) ** 2
            const phase = 2 * Math.PI * pitch * time
            samples[first + index] = volume * envelope * (Math.sin(phase) + 0.23 * Math.sin(2 * phase))
        }
    }
    return buffer
}

export function createGezeitenlaborAudio() {
    let descending = false
    let descent
    let buffer
    const channel = createGameAudio({
        onEnable: playDescent,
        onClose() {
            stopDescent()
            buffer = null
        },
    })
    const { tone, withAudio } = channel

    function stopDescent() {
        if (!descent) return
        descent.stop()
        descent.disconnect()
        descent = null
    }

    function playDescent() {
        if (!descending || descent) return
        withAudio((context, output) => {
            if (!descending || descent) return
            buffer ??= descentBuffer(context)
            const source = context.createBufferSource()
            source.buffer = buffer
            source.loop = true
            source.connect(output)
            source.start()
            descent = source
        })
    }

    function setDescent(active) {
        if (descending === active) return
        descending = active
        if (active) playDescent()
        else stopDescent()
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

    return {
        shot, pop, error, shatter, success, setDescent,
        setPaused: channel.setPaused, reset: channel.reset, dispose: channel.dispose,
    }
}
