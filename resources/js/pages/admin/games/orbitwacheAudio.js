import { createGameAudio } from './gameAudio.js'

export function createOrbitwacheAudio() {
    const channel = createGameAudio()
    function tone(from, to, duration, volume, delay = 0, wave = 'sine') {
        channel.tone({ from, to, duration, volume, delay, wave, startDelay: 0.004 })
    }

    function play(event) {
        switch (event) {
            case 'shot': tone(790, 1060, 0.075, 0.028); break
            case 'hit': tone(380, 189, 0.12, 0.052, 0, 'triangle'); break
            case 'damage': tone(203, 95, 0.24, 0.068, 0, 'triangle'); break
            case 'shield': tone(369, 244, 0.10, 0.036, 0, 'triangle'); break
            case 'travel': tone(146, 108, 0.082, 0.052, 0, 'triangle'); break
            case 'lost': tone(217, 78, 0.44, 0.074, 0.12, 'triangle'); break
            case 'clear':
                tone(392, 523, 0.19, 0.058)
                tone(587, 659, 0.32, 0.048, 0.14)
                tone(784, 1047, 0.32, 0.045, 0.29)
                break
        }
    }

    return {
        play: event => channel.withAudio(() => play(event)),
        unlock: channel.unlock, setPaused: channel.setPaused, reset: channel.reset, dispose: channel.dispose,
    }
}
