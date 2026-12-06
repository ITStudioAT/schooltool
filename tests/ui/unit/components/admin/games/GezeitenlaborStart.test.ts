import { afterEach, describe, expect, it, vi } from 'vitest'
import { randomStart } from '@/pages/admin/games/gezeitenlaborStart.js'

describe('Gezeitenlabor start board', () => {
    afterEach(() => vi.restoreAllMocks())

    it('preserves the occupied positions and chooses a different mixed board on each reset', () => {
        let seed = 724
        vi.spyOn(Math, 'random').mockImplementation(() => {
            seed = (1664525 * seed + 1013904223) >>> 0
            return seed / 2 ** 32
        })

        const shape = ['############', '###########', '.#########..', '..#######..', '...#####....', '....##.....']
        const seen = new Set()
        let previousIndex = -1
        let previousColors = ''

        for (let restart = 0; restart < 60; restart++) {
            const { index, rows, firstShotColor } = randomStart(previousIndex)
            const occupied = rows.map((row, i) => row.replace(/[ACVS]/g, '#').padEnd(shape[i].length, '.'))
            const distribution = rows.join('')
            const counts = ['A', 'C', 'V', 'S'].map(color => distribution.split(color).length - 1)

            expect(occupied).toEqual(shape)
            expect(counts.sort((a, b) => a - b)).toEqual([11, 11, 12, 12])
            expect(rows[5].slice(4)).toBe(firstShotColor.repeat(2))
            expect(index).not.toBe(previousIndex)
            expect(distribution).not.toBe(previousColors)

            seen.add(distribution)
            previousIndex = index
            previousColors = distribution
        }

        expect(seen.size).toBeGreaterThan(45)
    })
})
