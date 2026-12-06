import { createGameAudio } from './gameAudio.js'

const sounds = {
    signal: [[660, 0.09, 0.035, 0], [1000, 0.1, 0.028, 0.04]],
    contact: [[210, 0.14, 0.05, 0], [170, 0.16, 0.044, 0.08]],
    clear: [[466, 0.28, 0.041, 0], [622, 0.33, 0.038, 0.13], [933, 0.42, 0.032, 0.26]],
    lost: [[311, 0.19, 0.046, 0], [233, 0.2, 0.04, 0.13], [139, 0.32, 0.038, 0.27]],
}

export function createSignalpfadeAudio() {
    const channel = createGameAudio()

    function play(event) {
        channel.withAudio(() => {
            for (const [frequency, duration, volume, delay] of sounds[event]) {
                channel.tone({
                    from: frequency, duration, volume, delay, attack: 0.013,
                    wave: event === 'contact' ? 'triangle' : 'sine',
                })
            }
        })
    }

    return { play, unlock: channel.unlock, setPaused: channel.setPaused, reset: channel.reset, dispose: channel.dispose }
}
