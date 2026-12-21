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
})
