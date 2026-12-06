import { afterEach, describe, expect, it, vi } from 'vitest'
import { circleContactDistance, descentSpeed, drawShotColor, graceDuration, pointsForClear } from '@/pages/admin/games/gezeitenlaborRules.js'

describe('Gezeitenlabor shot colors', () => {
    afterEach(() => vi.restoreAllMocks())

    it('mixes relative frequency with an equal share, using 70% as the boundary for an 18:2 field', () => {
        const counts = new Map([['A', 18], ['C', 2]])
        vi.spyOn(Math, 'random')
            .mockReturnValueOnce(0)
            .mockReturnValueOnce(0.699999)
            .mockReturnValueOnce(0.7)
            .mockReturnValueOnce(0.999999)

        expect(Array.from({ length: 4 }, () => drawShotColor(counts))).toEqual(['A', 'A', 'C', 'C'])
    })

    it('returns the last color or no color without consulting the random source', () => {
        const random = vi.spyOn(Math, 'random')

        expect(drawShotColor(new Map([['C', 5]]))).toBe('C')
        expect(drawShotColor(new Map())).toBeNull()
        expect(random).not.toHaveBeenCalled()
    })
})

describe('Gezeitenlabor level rules', () => {
    it('holds the field for ten seconds and caps the later speed increases', () => {
        expect(graceDuration).toBe(10_000)
        expect(descentSpeed(1) * 1000).toBeCloseTo(2.2)
        expect(descentSpeed(2) * 1000).toBeCloseTo(2.65)
        expect(descentSpeed(8) * 1000).toBeCloseTo(5.35)
        expect(descentSpeed(50)).toBeCloseTo(descentSpeed(8))
    })

    it('awards five extra points for each cleared bubble beyond the first three', () => {
        expect(pointsForClear(3)).toBe(30)
        expect(pointsForClear(4)).toBe(45)
        expect(pointsForClear(6)).toBe(75)
    })

    it('uses the relative velocity for contact with a descending bubble', () => {
        expect(circleContactDistance(0, -100, 0, -1, 39)).toBeCloseTo(61)
        expect(circleContactDistance(0, -100, 0, -1.05, 39)).toBeCloseTo(61 / 1.05)
        expect(circleContactDistance(40, -100, 0, -1.05, 39)).toBe(Infinity)
        expect(circleContactDistance(0, 100, 0, -1.05, 39)).toBe(Infinity)
    })
})
