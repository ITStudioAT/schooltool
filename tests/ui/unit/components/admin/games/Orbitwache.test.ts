import { describe, expect, it } from 'vitest'
import { arena, createOrbitwache, droneSize } from '@/pages/admin/games/orbitwache.js'

describe('Space Control', () => {
    it('places twelve UFOs in each of two rows with the first row at the top edge', () => {
        const { state } = createOrbitwache()
        const levels = [...new Set(state.drones.map(drone => drone.y))]
        expect(levels).toHaveLength(2)
        expect(levels[0] - droneSize.halfHeight).toBe(0)
        for (const y of levels) {
            const row = state.drones.filter(drone => drone.y === y)
            expect(row).toHaveLength(12)
            for (const [index, drone] of row.entries()) {
                expect(drone.x - droneSize.halfWidth).toBeGreaterThanOrEqual(0)
                expect(drone.x + droneSize.halfWidth).toBeLessThanOrEqual(arena.width)
                if (index > 0) expect(drone.x - row[index - 1].x).toBeGreaterThan(2 * droneSize.halfWidth)
            }
        }
    })

    it('moves laterally, holds position and fire during pause, and resumes the same run', () => {
        const game = createOrbitwache()
        game.reset()
        game.advance(0.05, { direction: -1 })
        expect(game.state.shipX).toBeLessThan(arena.width / 2)

        game.togglePause()
        const pausedPosition = game.state.shipX
        game.fire()
        game.advance(0.05, { direction: 1 })
        expect(game.state.shipX).toBe(pausedPosition)
        expect(game.state.shots).toHaveLength(0)

        game.togglePause()
        game.fire()
        game.advance(0.05, { direction: 1 })
        expect(game.state.shipX).toBeGreaterThan(pausedPosition)
        expect(game.state.shots).toHaveLength(1)
    })

    it('fires immediately on each separate action and speeds up only after an alien is destroyed', () => {
        const game = createOrbitwache()
        game.reset()
        const lead = game.state.drones[0]
        const target = game.state.drones[5]
        target.x = game.state.shipX
        target.y = 404

        const before = lead.x
        game.advance(0.02)
        const baseSpeed = (lead.x - before) / 0.02
        expect(baseSpeed).toBeCloseTo(42)
        game.fire()
        game.fire()
        expect(game.state.shots).toHaveLength(2)
        game.advance(0.05)
        expect(game.state.score).toBe(100)
        const afterHit = lead.x
        game.advance(0.02)
        expect((lead.x - afterHit) / 0.02).toBeCloseTo(baseSpeed + 0.85)
    })

    it('sends one movement cue per stretch traveled and stays silent while paused', () => {
        const pulses: number[] = []
        const game = createOrbitwache(event => {
            if (event === 'travel') pulses.push(game.state.age)
        })
        game.advance(0.05)
        expect(pulses).toHaveLength(0)
        game.reset()
        for (let frame = 0; frame < 20; frame++) game.advance(0.05)
        expect(pulses).toHaveLength(2)
        expect(pulses[1] - pulses[0]).toBeCloseTo(32 / 42, 1)
        game.togglePause()
        for (let frame = 0; frame < 40; frame++) game.advance(0.05)
        expect(pulses).toHaveLength(2)
        game.togglePause()
        for (let frame = 0; frame < 18; frame++) game.advance(0.05)
        expect(pulses).toHaveLength(3)
    })

    it('clears all four rows with aimed fire and dodges, then starts the next wave with two rows', () => {
        const events: string[] = []
        const game = createOrbitwache(event => events.push(event))
        game.reset()

        let travelSpeed = 42
        let nextPress = 0
        for (let frame = 0; frame < 6000 && game.state.phase === 'running'; frame++) {
            const { drones, shipX, embers } = game.state
            const aim = (drone: { x: number, y: number }) =>
                Math.max(25, Math.min(575, drone.x + travelSpeed * (arena.shipY - 21 - drone.y) / 630))
            const target = drones.reduce<(typeof drones)[number] | undefined>((nearest, drone) =>
                !nearest || Math.abs(aim(drone) - shipX) < Math.abs(aim(nearest) - shipX) ? drone : nearest, undefined,
            )
            const previousX = target?.x
            const gap = target ? aim(target) - shipX : 0
            let direction = Math.abs(gap) > 2 ? Math.sign(gap) : 0
            const danger = embers.map(ember => {
                const time = (arena.shipY - ember.y) / ember.dy
                return { time, x: ember.x }
            }).filter(hit => hit.time > 0 && hit.time < 0.38 && Math.abs(hit.x - shipX) < 43)
                .sort((first, second) => first.time - second.time)[0]
            if (danger) {
                direction = Math.sign(shipX - danger.x) || 1
                if ((shipX < 65 && direction < 0) || (shipX > 535 && direction > 0)) direction *= -1
            }
            if (target && Math.abs(gap) <= 16 && game.state.age >= nextPress) {
                game.fire()
                nextPress = game.state.age + 0.1
            }
            game.advance(1 / 120, { direction })
            if (target && previousX !== undefined) travelSpeed = (target.x - previousX) * 120 || travelSpeed
        }

        expect(game.state.phase).toBe('between')
        expect(game.state.score).toBe(5050)
        expect(events.filter(event => event === 'clear')).toHaveLength(1)
        for (let frame = 0; frame < 100; frame++) game.advance(0.02)
        expect(game.state.wave).toBe(2)
        const levels = [...new Set(game.state.drones.map(drone => drone.y))]
        expect(levels).toHaveLength(2)
        expect(levels[0] - droneSize.halfHeight).toBe(0)
        expect(levels.map(y => game.state.drones.filter(drone => drone.y === y).length)).toEqual([12, 12])
        expect(game.state.drones.some(drone => drone.hp === 2)).toBe(true)
        expect(game.state.shields.every(segment => segment.hp === 3)).toBe(true)
        expect(game.state.score).toBe(5050)
        const waveTwoLead = game.state.drones[0]
        const secondStart = waveTwoLead.x
        game.advance(0.02)
        expect((waveTwoLead.x - secondStart) / 0.02).toBeCloseTo(45)

        for (let frame = 0; frame < 1000 && !game.state.drones.some(drone => drone.row === 3); frame++) game.advance(0.02)
        expect(game.state.drones.some(drone => drone.row === 3)).toBe(true)
        game.state.drones = []
        for (let frame = 0; frame < 100; frame++) game.advance(0.02)
        expect(game.state.wave).toBe(3)
        const waveThreeLead = game.state.drones[0]
        const thirdStart = waveThreeLead.x
        game.advance(0.02)
        expect((waveThreeLead.x - thirdStart) / 0.02).toBeCloseTo(48)
    })

    it('introduces the third and fourth rows one at a time at the top of the same wave', () => {
        const game = createOrbitwache()
        game.reset()
        const arrivals: number[] = []
        const seen = new Set([0, 1])
        for (let frame = 0; frame < 900 && seen.size < 4; frame++) {
            game.advance(0.02)
            for (const row of new Set(game.state.drones.map(drone => drone.row))) {
                if (seen.has(row)) continue
                const newcomers = game.state.drones.filter(drone => drone.row === row)
                expect(newcomers).toHaveLength(12)
                expect(newcomers.every(drone => drone.y === droneSize.halfHeight)).toBe(true)
                expect(newcomers.every(drone => drone.x >= droneSize.halfWidth && drone.x <= arena.width - droneSize.halfWidth)).toBe(true)
                seen.add(row)
                arrivals.push(game.state.age)
            }
            expect(game.state.embers.every(ember => seen.has(ember.row))).toBe(true)
            expect(game.state.wave).toBe(1)
        }
        expect(arrivals).toHaveLength(2)
        expect(arrivals[0]).toBeGreaterThan(1)
        expect(arrivals[1]).toBeGreaterThan(arrivals[0])
        expect(game.state.drones).toHaveLength(48)
    })

    it('keeps waiting for reinforcements when all visible aliens have already been cleared', () => {
        const game = createOrbitwache()
        game.reset()
        game.state.drones = []
        for (let frame = 0; frame < 180; frame++) game.advance(0.02)
        expect(game.state.phase).toBe('running')
        expect(game.state.embers).toHaveLength(0)
        for (let frame = 0; frame < 210; frame++) game.advance(0.02)
        expect(game.state.drones).toHaveLength(12)
        expect(game.state.drones.every(drone => drone.row === 2)).toBe(true)
    })

    it('sweeps in aligned rows and drops once each time the formation reaches either edge', () => {
        const game = createOrbitwache()
        game.reset()
        const initial = game.state.drones.map(({ x, y }) => ({ x, y }))
        const drops: number[][] = []
        for (let frame = 0; frame < 280; frame++) {
            const before = game.state.drones[0].y
            game.advance(0.02)
            const left = Math.min(...game.state.drones.map(drone => drone.x))
            const right = Math.max(...game.state.drones.map(drone => drone.x))
            expect(left).toBeGreaterThanOrEqual(droneSize.halfWidth)
            expect(right).toBeLessThanOrEqual(arena.width - droneSize.halfWidth)
            const dx = game.state.drones[0].x - initial[0].x
            const dy = game.state.drones[0].y - initial[0].y
            game.state.drones.forEach((drone, index) => {
                expect(drone.x - initial[index].x).toBeCloseTo(dx)
                expect(drone.y - initial[index].y).toBe(dy)
            })
            if (game.state.drones[0].y !== before) drops.push([left, right, dy])
        }
        expect(drops).toHaveLength(2)
        expect(drops[0][1]).toBeCloseTo(arena.width - droneSize.halfWidth, -1)
        expect(drops[1][0]).toBeCloseTo(droneSize.halfWidth, -1)
        expect(drops.map(([, , depth]) => depth)).toEqual([18, 36])
    })

    it('uses the surviving edge of a one-drone formation and preserves its direction during pause', () => {
        const game = createOrbitwache()
        game.reset()
        game.state.drones = [game.state.drones[2]]
        const [lastDrone] = game.state.drones
        lastDrone.x = arena.width - droneSize.halfWidth - 42 * 0.02
        const y = lastDrone.y
        game.togglePause()
        game.advance(0.05)
        expect(lastDrone.y).toBe(y)
        game.togglePause()
        game.advance(0.021)
        expect(lastDrone.x).toBeCloseTo(arena.width - droneSize.halfWidth, 0)
        expect(lastDrone.y).toBe(y + 18)
        const turn = lastDrone.x
        game.advance(0.02)
        expect(lastDrone.x).toBeLessThan(turn)
        expect(lastDrone.y).toBe(y + 18)
    })

    it('lets a shot enter the arch before hitting its roof and pass through once the roof segment is gone', () => {
        const game = createOrbitwache()
        game.reset()
        const roof = game.state.shields.find(segment => segment.x === 226)!
        game.move(226 - arena.width / 2)
        game.fire()
        game.advance(0.04)
        game.advance(0.04)
        expect(game.state.shots[0].y).toBeLessThan(407)
        expect(roof.hp).toBe(3)
        game.advance(0.04)
        expect(game.state.shots).toHaveLength(0)
        expect(roof.hp).toBe(2)
        game.advance(0.05)
        game.advance(0.05)

        for (const remaining of [1, 0]) {
            game.fire()
            for (let frame = 0; frame < 5; frame++) game.advance(0.05)
            expect(roof.hp).toBe(remaining)
            expect(game.state.shots).toHaveLength(0)
        }
        game.fire()
        for (let frame = 0; frame < 5; frame++) game.advance(0.05)
        expect(game.state.shots[0].y).toBeLessThan(355)
        expect(game.state.shields.filter(segment => segment !== roof).every(segment => segment.hp === 3)).toBe(true)
    })

    it('leaves four separate bunkers and a shooting lane in the center', () => {
        const game = createOrbitwache()
        game.reset()
        const segments = game.state.shields
        const bunkerStarts = segments.filter((segment, index) => !index || segment.hull[0][0] > segments[index - 1].hull[1][0])
        expect(bunkerStarts).toHaveLength(4)
        game.fire()
        for (let frame = 0; frame < 5; frame++) game.advance(0.05)
        expect(game.state.shots[0].y).toBeLessThan(355)
        expect(game.state.shields.every(segment => segment.hp === 3)).toBe(true)
    })

    it.each([[0, 144, 2], [1, 166, 1], [2, 186, 0], [3, 198, 1]])('uses the row %i attack speed and bunker damage', (row, speed, remaining) => {
        const game = createOrbitwache()
        game.reset()
        game.move(226 - arena.width / 2)
        game.state.drones = [{ ...game.state.drones[0], row, x: 226 - 42 * 2.46 }]
        const roof = game.state.shields.find(segment => segment.x === 226)!

        for (let frame = 0; frame < 125 && !game.state.embers.length; frame++) game.advance(0.02)
        const projectile = game.state.embers[0]
        expect(projectile.dy).toBe(speed)
        const { x, y } = projectile
        game.advance(0.05)
        expect(projectile.x).toBe(x)
        expect(projectile.y).toBeGreaterThan(y)
        for (let frame = 0; frame < 125 && roof.hp === 3; frame++) game.advance(0.02)

        expect(roof.hp).toBe(remaining)
        expect(game.state.hull).toBe(3)
    })

    it('blocks hostile fire before the ship and freezes shield damage while paused', () => {
        const events: string[] = []
        const game = createOrbitwache(event => events.push(event))
        game.reset()
        for (let frame = 0; frame < 600 && !events.includes('shield'); frame++) game.advance(0.02)
        expect(events).toContain('shield')
        expect(game.state.hull).toBe(3)
        const wear = game.state.shields.map(segment => segment.hp)
        expect(wear.filter(hp => hp === 2)).toHaveLength(1)
        game.togglePause()
        for (let frame = 0; frame < 300; frame++) game.advance(0.02)
        expect(game.state.shields.map(segment => segment.hp)).toEqual(wear)
        game.reset()
        expect(game.state.shields.every(segment => segment.hp === 3)).toBe(true)
    })

    it('really loses hull to hostile projectiles and restarts with a fresh ship and score', () => {
        const events: string[] = []
        const game = createOrbitwache(event => events.push(event))
        game.reset()
        for (let frame = 0; frame < 3600 && game.state.phase === 'running'; frame++) {
            const danger = game.state.embers.find(ember => ember.y > 408 && ember.y < 449)
            if (danger) game.move(danger.x - game.state.shipX)
            game.advance(0.02)
        }

        expect(game.state.phase).toBe('lost')
        expect(events).toContain('damage')
        expect(events.filter(event => event === 'lost')).toHaveLength(1)
        game.reset()
        expect(game.state.phase).toBe('running')
        expect(game.state.wave).toBe(1)
        expect(game.state.score).toBe(0)
        expect(game.state.hull).toBe(3)
        expect(game.state.embers).toHaveLength(0)
    })
})
