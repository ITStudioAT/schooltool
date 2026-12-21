import { expect, it } from 'vitest'
import { cancelledAppointmentDates, nextPersonalAppointmentDate } from '@/helpers/teachingPersonalAppointments'

it('marks holidays and completely cancelled teaching days for duties and skips cancelled occurrences in navigation', () => {
    const dates = cancelledAppointmentDates(['2026-09-15'], [
        { date: '2026-09-22', cancelled: true },
        { date: '2026-09-22', cancelled: true },
        { date: '2026-09-29', cancelled: true },
        { date: '2026-09-29', cancelled: false },
    ])

    expect(dates).toEqual(new Set(['2026-09-15', '2026-09-22']))
    expect(nextPersonalAppointmentDate([
        { date: '2026-09-15', repeat_until: '2026-10-06', cancelledDates: dates },
    ], '2026-09-13')).toBe('2026-09-29')
    expect(nextPersonalAppointmentDate([{ date: '2026-09-15', cancelledDates: dates }], '2026-09-13')).toBeNull()
})
