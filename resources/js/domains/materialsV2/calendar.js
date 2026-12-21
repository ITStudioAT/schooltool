import { activeCourseDateHours } from '@/helpers/courseDateHours'
import { viennaDateTime } from '@/helpers/date'
import { personalAppointmentLabel, personalAppointmentOccurrences, personalAppointmentTimeLabel } from '@/helpers/teachingPersonalAppointments'

export function parseCalendarDate(value, fallbackDate = new Date()) {
    const match = String(value || '').match(/^(\d{4})-(\d{2})-(\d{2})$/u)
    if (!match) {
        return new Date(fallbackDate)
    }

    const [, year, month, day] = match
    const date = new Date(Number(year), Number(month) - 1, Number(day))

    return Number.isNaN(date.getTime()) ? new Date(fallbackDate) : date
}

export function isCalendarDate(value) {
    const match = String(value || '').match(/^(\d{4})-(\d{2})-(\d{2})$/u)
    if (!match) {
        return false
    }

    const [, year, month, day] = match
    const date = new Date(Number(year), Number(month) - 1, Number(day))

    return date.getFullYear() === Number(year)
        && date.getMonth() === Number(month) - 1
        && date.getDate() === Number(day)
}

export function formatCalendarDate(date) {
    const year = date.getFullYear()
    const month = String(date.getMonth() + 1).padStart(2, '0')
    const day = String(date.getDate()).padStart(2, '0')

    return `${year}-${month}-${day}`
}

export function startOfCalendarWeek(date) {
    const start = new Date(date)
    const daysSinceMonday = (start.getDay() + 6) % 7

    start.setDate(start.getDate() - daysSinceMonday)
    start.setHours(0, 0, 0, 0)

    return start
}

export function addCalendarDays(date, days) {
    const result = new Date(date)

    result.setDate(result.getDate() + days)

    return result
}

export function calendarVisibleRange(focusDate, displayMode) {
    if (displayMode === 'week') {
        const start = startOfCalendarWeek(focusDate)

        return {
            start,
            end: addCalendarDays(start, 6),
        }
    }

    const monthStart = new Date(focusDate.getFullYear(), focusDate.getMonth(), 1)
    const monthEnd = new Date(focusDate.getFullYear(), focusDate.getMonth() + 1, 0)

    return {
        start: startOfCalendarWeek(monthStart),
        end: addCalendarDays(startOfCalendarWeek(monthEnd), 6),
    }
}

export function calendarWeekNumber(date) {
    const thursday = new Date(Date.UTC(date.getFullYear(), date.getMonth(), date.getDate()))
    const isoDay = thursday.getUTCDay() || 7
    thursday.setUTCDate(thursday.getUTCDate() + 4 - isoDay)
    const yearStart = Date.UTC(thursday.getUTCFullYear(), 0, 1)

    return Math.ceil(((thursday.getTime() - yearStart) / 86400000 + 1) / 7)
}

export function calendarLessonsByDay(schedules, from, until) {
    const lessonsByDay = new Map()
    const showSchool = new Set(schedules.map((schedule) => schedule.school_id)).size > 1

    for (const schedule of schedules) {
        const hoursByNumber = new Map(schedule.hours.map((hour) => [Number(hour.hour), hour]))
        for (const course of schedule.courses) {
            const hoursByDate = new Map()
            for (const date of course.course_dates) {
                const hours = hoursByDate.get(date.date) ?? new Map()
                const exam = /pr[üu]e?fung/iu.test(date.status?.join(' ') ?? '')
                activeCourseDateHours(date).forEach((hour) => hours.set(hour, exam || hours.get(hour) === true))
                hoursByDate.set(date.date, hours)
            }
            for (const [date, hours] of hoursByDate) {
                for (const { first, last, exam } of consecutiveHourBlocks(hours)) {
                    if (!lessonsByDay.has(date)) lessonsByDay.set(date, [])
                    const start = hoursByNumber.get(first)?.from?.slice(0, 5) || ''
                    const end = hoursByNumber.get(last)?.until?.slice(0, 5)
                    const time = start && end ? `${start}–${end}` : `${first === last ? first : `${first}.–${last}`}. Std.`
                    lessonsByDay.get(date).push({
                        key: `${course.id}-${date}-${first}`,
                        hour: first,
                        start,
                        end,
                        time,
                        kind: exam ? 'exam' : 'regular',
                        title: course.title,
                        school: showSchool ? schedule.school_name : '',
                    })
                }
            }
        }
        for (const appointment of personalAppointmentOccurrences(schedule.appointments ?? [], from, until)) {
            const date = appointment.occurrenceDate
            if (!lessonsByDay.has(date)) lessonsByDay.set(date, [])
            lessonsByDay.get(date).push({
                key: `special-${appointment.id}-${date}-${appointment.occurrenceHour ?? 'all'}`,
                hour: appointment.occurrenceHour ?? 0,
                start: appointment.starts_at,
                time: personalAppointmentTimeLabel(appointment),
                kind: 'special',
                title: personalAppointmentLabel(appointment),
                school: showSchool ? schedule.school_name : '',
            })
        }
    }

    const [today, currentTime] = viennaDateTime(new Date()).split('T')
    const teachingDate = from <= today && today <= until
        ? [...lessonsByDay.keys()].sort().find((day) => day >= today
            && lessonsByDay.get(day).some((lesson) => lesson.kind !== 'special'))
        : null
    for (const [date, lessons] of lessonsByDay) {
        lessons.sort((first, second) =>
            (first.start || '24:00').localeCompare(second.start || '24:00') || first.hour - second.hour,
        )
        if (date === teachingDate) {
            for (const lesson of lessons) {
                if (lesson.kind === 'regular' && lesson.start && lesson.end > lesson.start
                    && (date > today || lesson.end > currentTime)) {
                    lesson.kind = 'upcoming'
                }
            }
        }
    }

    return lessonsByDay
}

function consecutiveHourBlocks(hours) {
    const blocks = []
    for (const [hour, exam] of [...hours].sort(([first], [second]) => first - second)) {
        const block = blocks.at(-1)
        if (block && hour === block.last + 1 && exam === block.exam) {
            block.last = hour
        } else {
            blocks.push({ first: hour, last: hour, exam })
        }
    }

    return blocks
}

export function buildCalendarDays({ focusDate, range, items, today = new Date() }) {
    const todayKey = formatCalendarDate(today)
    const itemsByDate = items.reduce((groupedItems, item) => {
        if (item.reminder_date) {
            groupedItems[item.reminder_date] ||= []
            groupedItems[item.reminder_date].push(item)
        }

        return groupedItems
    }, {})
    const days = []

    for (
        let date = new Date(range.start);
        date <= range.end;
        date = addCalendarDays(date, 1)
    ) {
        const key = formatCalendarDate(date)

        days.push({
            key,
            dayNumber: date.getDate(),
            weekday: new Intl.DateTimeFormat('de-AT', { weekday: 'short' }).format(date),
            isCurrentMonth: date.getMonth() === focusDate.getMonth(),
            isToday: key === todayKey,
            items: [...(itemsByDate[key] || [])].sort(compareReminderItems),
        })
    }

    return days
}

export function calendarPeriodLabel(focusDate, displayMode, range) {
    if (displayMode === 'month') {
        return new Intl.DateTimeFormat('de-AT', {
            month: 'long',
            year: 'numeric',
        }).format(focusDate)
    }

    const startLabel = new Intl.DateTimeFormat('de-AT', {
        day: 'numeric',
        month: range.start.getMonth() === range.end.getMonth() ? undefined : 'long',
    }).format(range.start)
    const endLabel = new Intl.DateTimeFormat('de-AT', {
        day: 'numeric',
        month: 'long',
        year: 'numeric',
    }).format(range.end)

    return `${startLabel} – ${endLabel}`
}

export function moveCalendarDate(value, displayMode, direction) {
    const focusDate = parseCalendarDate(value)

    if (displayMode === 'month') {
        const day = focusDate.getDate()

        focusDate.setDate(1)
        focusDate.setMonth(focusDate.getMonth() + direction)
        const lastDayOfTargetMonth = new Date(focusDate.getFullYear(), focusDate.getMonth() + 1, 0).getDate()

        focusDate.setDate(Math.min(day, lastDayOfTargetMonth))
    } else {
        focusDate.setDate(focusDate.getDate() + (direction * 7))
    }

    return formatCalendarDate(focusDate)
}

export function compareReminderItems(left, right) {
    const timeComparison = String(left.reminder_time || '').localeCompare(String(right.reminder_time || ''))

    return timeComparison !== 0 ? timeComparison : String(left.title || '').localeCompare(String(right.title || ''), 'de-AT')
}

export function calendarEventTitle(item) {
    return [calendarEventTime(item), item.title].filter(Boolean).join(' · ')
}

export function calendarEventTime(item) {
    if (!item.reminder_time) return 'Ganztägig'

    return item.reminder_end_time ? `${item.reminder_time}–${item.reminder_end_time}` : item.reminder_time
}
