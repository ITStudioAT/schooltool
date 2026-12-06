import { maze, signalMaps } from './signalpfadeMaps.js'

export const directions = { up: -maze.columns, right: 1, down: maze.columns, left: -1 }
export const maxEnergy = 3

const playerSpeed = 5.2
const intermission = 1.65
const shieldTime = 1.55

function actor(cell) {
    return { cell, next: null, progress: 0 }
}

export function mazePosition({ cell, next = null, progress = 0 }) {
    const column = cell % maze.columns
    const row = Math.floor(cell / maze.columns)
    if (next === null) return { x: column + 0.5, y: row + 0.5 }
    return {
        x: column + 0.5 + (next % maze.columns - column) * progress,
        y: row + 0.5 + (Math.floor(next / maze.columns) - row) * progress,
    }
}

function travel(mover, tiles, nextCell, onArrival = () => {}) {
    while (tiles > 0) {
        if (mover.next === null) mover.next = nextCell()
        if (mover.next === null) return

        const remaining = 1 - mover.progress
        if (tiles < remaining) {
            mover.progress += tiles
            return
        }

        tiles -= remaining
        mover.cell = mover.next
        mover.next = null
        mover.progress = 0
        onArrival(mover.cell)
    }
}

export function createSignalpfade(onEvent = () => {}) {
    const state = {
        phase: 'ready', paused: false, round: 1, score: 0, energy: maxEnergy, age: 0,
        map: null, player: null, signals: null, scanners: [], flashes: [],
    }
    let queued = 0
    let nextRoundAt = 0
    let shieldUntil = 0
    let dispatchAt = 0

    function loadRound(round) {
        const map = signalMaps[(round - 1) % signalMaps.length]
        Object.assign(state, {
            round, phase: 'running', map, signals: new Set(map.signals),
            player: { ...actor(map.start), direction: 0 },
            scanners: map.circuits.map((route, index) => ({ ...actor(route[0]), route, index: 0, tone: index })),
            flashes: [],
        })
        queued = 0
        shieldUntil = state.age
        dispatchAt = state.age + 0.55
    }

    function reset() {
        Object.assign(state, { paused: false, score: 0, energy: maxEnergy, age: 0 })
        loadRound(1)
    }

    function steer(direction) {
        if (state.phase !== 'running' || state.paused || !Object.hasOwn(directions, direction)) return
        const player = state.player
        const requested = directions[direction]
        if (player.next !== null && player.direction === -requested) {
            [player.cell, player.next] = [player.next, player.cell]
            player.progress = 1 - player.progress
            player.direction = requested
            queued = 0
        } else {
            queued = requested
        }
    }

    function nextPlayerCell() {
        const player = state.player
        if (queued && state.map.floor.has(player.cell + queued)) {
            player.direction = queued
            queued = 0
        }
        return player.direction && state.map.floor.has(player.cell + player.direction)
            ? player.cell + player.direction
            : null
    }

    function collect(cell) {
        if (!state.signals.delete(cell)) return
        state.score += 100
        state.flashes.push({ cell, started: state.age })
        onEvent('signal')
    }

    function touchesScanner(scanner) {
        const player = mazePosition(state.player)
        const hazard = mazePosition(scanner)
        return (player.x - hazard.x) ** 2 + (player.y - hazard.y) ** 2 < 0.51 ** 2
    }

    function overload() {
        state.energy--
        if (state.energy === 0) {
            state.phase = 'lost'
            onEvent('lost')
            return
        }
        state.player = { ...actor(state.map.start), direction: 0 }
        queued = 0
        shieldUntil = state.age + shieldTime
        onEvent('contact')
    }

    function advance(seconds) {
        if (state.paused || state.phase === 'ready' || state.phase === 'lost') return
        const step = Math.max(0, Math.min(0.05, seconds))
        state.age += step
        state.flashes = state.flashes.filter(flash => state.age - flash.started < 0.48)
        if (state.phase === 'between') {
            if (state.age >= nextRoundAt) loadRound(state.round + 1)
            return
        }

        travel(state.player, playerSpeed * step, nextPlayerCell, collect)
        if (state.signals.size === 0) {
            state.phase = 'between'
            state.score += 300
            nextRoundAt = state.age + intermission
            onEvent('clear')
            return
        }

        if (state.age < dispatchAt) return
        const waveSpeed = Math.min((state.round - 1) * 0.18, 1.55)
        for (const scanner of state.scanners) {
            travel(scanner, (2.05 + scanner.tone * 0.45 + waveSpeed) * step, () => {
                scanner.index = (scanner.index + 1) % scanner.route.length
                return scanner.route[scanner.index]
            })
        }
        if (state.age >= shieldUntil && state.scanners.some(touchesScanner)) overload()
    }

    function togglePause() {
        if (state.phase === 'running' || state.phase === 'between') state.paused = !state.paused
    }

    loadRound(1)
    state.phase = 'ready'
    return { state, reset, steer, advance, togglePause, isShielded: () => state.age < shieldUntil }
}
