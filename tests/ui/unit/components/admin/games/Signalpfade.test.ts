import { describe, expect, it } from 'vitest'
import { createSignalpfade, directions, mazePosition } from '@/pages/admin/games/signalpfade.js'
import { signalMaps } from '@/pages/admin/games/signalpfadeMaps.js'

const firstRound = [
    [0, 'right'], [640, 'down'], [1024, 'right'], [1408, 'up'], [1792, 'right'], [2672, 'right'],
    [3312, 'down'], [3696, 'right'], [4080, 'up'], [4464, 'right'], [5616, 'down'], [6384, 'left'],
    [6768, 'down'], [7152, 'left'], [7536, 'down'], [8304, 'right'], [9072, 'up'], [9408, 'down'],
    [9472, 'left'], [11344, 'right'], [11408, 'up'], [11792, 'right'], [12176, 'up'], [12560, 'left'],
    [12944, 'up'], [13344, 'left'], [14496, 'up'], [15200, 'down'], [16416, 'right'],
] as const

describe('Signalpfade', () => {
    it('reaches every signal and keeps every scanner circuit inside walkable corridors', () => {
        const offsets = Object.values(directions)
        const layouts = new Set()
        for (const map of signalMaps) {
            const reachable = new Set([map.start])
            for (const cell of reachable) {
                for (const offset of offsets) {
                    if (map.floor.has(cell + offset)) reachable.add(cell + offset)
                }
            }
            expect(reachable.size).toBe(map.floor.size)
            expect(map.signals.every(cell => reachable.has(cell))).toBe(true)
            for (const route of map.circuits) {
                expect(route.every((cell, index) =>
                    reachable.has(cell) && offsets.includes(route[(index + 1) % route.length] - cell),
                )).toBe(true)
            }
            layouts.add([...map.floor].sort((a, b) => a - b).join(','))
        }
        expect(layouts.size).toBe(3)
    })

    it('uses the corridor entrance, pauses both actors and blocks movement through a wall', () => {
        const game = createSignalpfade()
        game.reset()
        game.steer('up')
        game.advance(0.05)
        expect(mazePosition(game.state.player)).toEqual({ x: 3.5, y: 1.5 })
        game.steer('left')
        game.advance(0.05)
        const position = mazePosition(game.state.player)
        expect(position.x).toBeLessThan(3.5)
        game.togglePause()
        const age = game.state.age
        game.advance(0.05)
        expect(mazePosition(game.state.player)).toEqual(position)
        expect(game.state.age).toBe(age)
    })

    it('records a scanner contact, completes a real collection route, and resets the run', () => {
        const events: string[] = []
        const game = createSignalpfade(event => events.push(event))
        game.reset()
        let next = 0
        for (let elapsed = 0; elapsed <= 17_000; elapsed += 16) {
            if (firstRound[next]?.[0] === elapsed) game.steer(firstRound[next++][1])
            game.advance(0.016)
        }
        expect(events.filter(event => event === 'signal')).toHaveLength(12)
        expect(events.filter(event => event === 'contact')).toHaveLength(1)
        expect(game.state.phase).toBe('between')
        expect(game.state.score).toBe(1500)
        for (let frame = 0; frame < 100; frame++) game.advance(0.02)
        expect(game.state.round).toBe(2)
        expect(game.state.signals.size).toBe(13)
        expect(game.state.energy).toBe(2)
        expect(game.state.score).toBe(1500)
        game.reset()
        expect(game.state.round).toBe(1)
        expect(game.state.energy).toBe(3)
        expect(game.state.score).toBe(0)
    })
})
