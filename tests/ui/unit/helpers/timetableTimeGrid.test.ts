import { describe, expect, it } from 'vitest'
import { timetableInterval, timetableLessonBlocks, timetableTimeGrid } from '@/helpers/timetableTimeGrid'

describe('shared timetable time grid', () => {
    it('combines consecutive periods around a short passing break but preserves gaps and cancellation changes', () => {
        const periods = new Map([
            [6, { from: '17:50', until: '18:35' }],
            [7, { from: '18:45', until: '19:30' }],
            [8, { from: '19:30', until: '20:15' }],
            [9, { from: '20:40', until: '21:00' }],
            [10, { from: '21:00', until: '21:25' }],
        ])
        const blocks = timetableLessonBlocks([6, 8, 7, 9, 10, 11], (hour) => periods.get(hour), (hour) => hour === 10 ? 'cancelled' : 'regular')

        expect(blocks.map((block) => [block.hours, block.time?.from, block.time?.until])).toEqual([
            [[6, 7, 8], '17:50', '20:15'],
            [[9], '20:40', '21:00'],
            [[10], '21:00', '21:25'],
            [[11], undefined, undefined],
        ])
    })

    it('shares time boundaries between days and gives overlapping events separate lanes', () => {
        const sameTime = timetableInterval('10:20', '11:05')
        const grid = timetableTimeGrid([
            { date: '2026-03-03', entries: [
                { key: 'lesson', time: timetableInterval('10:00', '10:50') },
                { key: 'overlapping', time: sameTime },
                { key: 'after', time: timetableInterval('11:05', '11:50') },
                { key: 'unknown', time: null },
            ] },
            { date: '2026-03-04', entries: [{ key: 'next day', time: sameTime }] },
        ])

        const [lesson, overlapping, after] = grid.days[0].timed
        expect([lesson.lane, overlapping.lane]).toEqual([0, 1])
        expect([lesson.laneCount, overlapping.laneCount, after.laneCount]).toEqual([2, 2, 1])
        expect(overlapping.row).toBe(grid.days[1].timed[0].row)
        expect(grid.days[0].untimed.map((entry) => entry.key)).toEqual(['unknown'])
    })

    it('keeps primary hour numbers and times with an empty hour and adds clipped outer ticks without inner extra ticks', () => {
        const primaryPeriods = [
            { hour: 1, time: timetableInterval('08:00', '08:50') },
            { hour: 2, time: timetableInterval('09:00', '09:50') },
            { hour: 3, time: timetableInterval('10:00', '10:50') },
            { hour: 4, time: timetableInterval('11:00', '11:45') },
        ]
        const days = [{ date: '2026-12-21', entries: [
            { key: 'early-same-1', time: timetableInterval('06:30', '07:10') },
            { key: 'early-same-2', time: timetableInterval('06:30', '07:20') },
            { key: 'early-cross', time: timetableInterval('07:15', '08:20') },
            { key: 'inner-secondary', time: timetableInterval('08:10', '08:40') },
            { key: 'late-cross', time: timetableInterval('11:20', '12:10') },
            { key: 'late-full', time: timetableInterval('12:20', '13:05') },
            { key: 'untimed', time: null },
        ] }]

        const grid = timetableTimeGrid(days, primaryPeriods)
        const byKey = Object.fromEntries(grid.days[0].timed.map((entry) => [entry.key, entry]))
        const fallback = timetableTimeGrid(days)

        expect(grid.ticks).toEqual([
            { row: 1, endRow: 4, from: '06:30', until: '07:20' },
            { row: 3, endRow: 5, from: '07:15', until: '08:00' },
            { row: 5, endRow: 9, hour: 1, from: '08:00', until: '08:50' },
            { row: 10, endRow: 11, hour: 2, from: '09:00', until: '09:50' },
            { row: 12, endRow: 13, hour: 3, from: '10:00', until: '10:50' },
            { row: 14, endRow: 16, hour: 4, from: '11:00', until: '11:45' },
            { row: 16, endRow: 17, from: '11:45', until: '12:10' },
            { row: 18, endRow: 19, from: '12:20', until: '13:05' },
        ])
        expect(new Set(grid.ticks.map((tick) => tick.row)).size).toBe(grid.ticks.length)
        expect(grid.rowCount).toBe(18)
        expect(byKey['inner-secondary']).toMatchObject({ row: '6 / 8', time: { from: '08:10', until: '08:40' } })
        expect(byKey['early-cross']).toMatchObject({ row: '3 / 7', time: { from: '07:15', until: '08:20' } })
        expect(byKey['late-cross']).toMatchObject({ row: '15 / 17', time: { from: '11:20', until: '12:10' } })
        expect(byKey['early-same-1'].laneCount).toBe(byKey['early-same-2'].laneCount)
        expect(byKey['early-same-1'].lane).not.toBe(byKey['early-same-2'].lane)
        expect(grid.days[0].untimed.map((entry) => entry.key)).toEqual(['untimed'])
        expect(grid.gridColumns).toBe(fallback.gridColumns)
        expect(grid.minWidth).toBe(fallback.minWidth)
        expect(grid.columnRatios).toEqual(fallback.columnRatios)
    })

    it('builds primary rows and ticks from primary periods alone while preserving untimed entries', () => {
        const grid = timetableTimeGrid([{ date: '2026-12-21', entries: [{ key: 'note', time: null }] }], [
            { hour: 2, time: timetableInterval('09:00', '09:50') },
            { hour: 1, time: timetableInterval('08:00', '08:50') },
        ])

        expect(grid.rowCount).toBe(3)
        expect(grid.ticks).toEqual([
            { row: 1, endRow: 2, hour: 1, from: '08:00', until: '08:50' },
            { row: 3, endRow: 4, hour: 2, from: '09:00', until: '09:50' },
        ])
        expect(grid.days[0].timed).toEqual([])
        expect(grid.days[0].untimed.map((entry) => entry.key)).toEqual(['note'])
    })

    it('falls back to unchanged clock-hour ticks when no valid primary periods are given', () => {
        const days = [{ date: '2026-03-03', entries: [{ key: 'lesson', time: timetableInterval('09:10', '10:05') }] }]
        const fallback = timetableTimeGrid(days)

        expect(fallback.ticks).toEqual([
            { row: 1, label: '09:00' },
            { row: 3, label: '10:00' },
        ])
        expect(timetableTimeGrid(days, [])).toEqual(fallback)
        expect(timetableTimeGrid(days, [{ hour: 1, time: null }])).toEqual(fallback)
    })
})
