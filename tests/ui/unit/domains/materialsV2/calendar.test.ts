import { describe, expect, it } from 'vitest'
import {
    buildCalendarDays,
    calendarLessonsByDay,
    calendarVisibleRange,
    calendarWeekNumber,
    formatCalendarDate,
    isCalendarDate,
    moveCalendarDate,
    parseCalendarDate,
} from '@/domains/materialsV2/calendar'

describe('Materials V2 calendar helpers', () => {
    it('combines consecutive periods of one course across entries and leaves gaps for cancelled periods', () => {
        const date = '2026-09-15'
        const lessons = calendarLessonsByDay([{
            school_id: 1,
            hours: [
                { hour: 5, from: '11:35', until: '12:25' },
                { hour: 6, from: '12:30', until: '13:20' },
                { hour: 8, from: '14:15', until: '15:05' },
            ],
            courses: [{
                id: 12,
                title: 'Informatik',
                course_dates: [{ date, hours: [5] }, { date, hours: [6, 7, 8], cancelled_hours: [7] }],
            }],
        }]).get(date)

        expect(lessons.map((lesson) => lesson.time)).toEqual(['11:35–13:20', '14:15–15:05'])
    })

    it('validates and parses local calendar dates without UTC conversion', () => {
        expect(isCalendarDate('2026-02-28')).toBe(true)
        expect(isCalendarDate('2026-02-30')).toBe(false)
        expect(formatCalendarDate(parseCalendarDate('2026-09-15'))).toBe('2026-09-15')
    })

    it('includes recurring personal appointments on their occurrence day', () => {
        const byDay = calendarLessonsByDay([{
            school_id: 1,
            courses: [],
            hours: [],
            appointments: [{
                id: 8, kind: 'consultation', date: '2026-09-08', repeat_until: '2026-09-22',
                starts_at: '14:00', ends_at: '14:45', title: 'Sprechstunde',
                title_exceptions: { '2026-09-15:all': 'Zusatzsprechstunde' },
            }],
        }], '2026-09-14', '2026-09-20')

        expect([...byDay.keys()]).toEqual(['2026-09-15'])
        expect(byDay.get('2026-09-15')).toMatchObject([{ title: 'Zusatzsprechstunde', time: '14:00–14:45' }])
    })

    it('moves month dates while clamping the day to the target month', () => {
        expect(moveCalendarDate('2026-01-31', 'month', 1)).toBe('2026-02-28')
        expect(moveCalendarDate('2026-09-15', 'week', -1)).toBe('2026-09-08')
    })

    it('uses the ISO calendar week across New Year', () => {
        expect(calendarWeekNumber(parseCalendarDate('2027-01-01'))).toBe(53)
        expect(calendarWeekNumber(parseCalendarDate('2027-01-04'))).toBe(1)
    })

    it('builds Monday-based calendar days with reminders ordered by time', () => {
        const focusDate = parseCalendarDate('2026-09-15')
        const range = calendarVisibleRange(focusDate, 'week')
        const days = buildCalendarDays({
            focusDate,
            range,
            today: parseCalendarDate('2026-09-15'),
            items: [
                { id: 2, title: 'Später', reminder_date: '2026-09-15', reminder_time: '18:00' },
                { id: 1, title: 'Früher', reminder_date: '2026-09-15', reminder_time: '08:00' },
            ],
        })

        expect(days).toHaveLength(7)
        expect(days[0].key).toBe('2026-09-14')
        expect(days[1].isToday).toBe(true)
        expect(days[1].items.map((item) => item.id)).toEqual([1, 2])
    })
})
