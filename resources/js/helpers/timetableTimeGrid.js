function timeInMinutes(value) {
    const time = /^(\d{2}):([0-5]\d)(?::[0-5]\d)?$/.exec(value || '')
    if (!time || Number(time[1]) > 23) return null
    return Number(time[1]) * 60 + Number(time[2])
}

export function timetableInterval(from, until) {
    const start = timeInMinutes(from)
    const end = timeInMinutes(until)
    if (start === null || end === null || start >= end) return null
    return { start, end, from: from.slice(0, 5), until: until.slice(0, 5) }
}

export function timetableLessonBlocks(hours, periodForHour, statusForHour) {
    const blocks = []
    for (const hour of [...new Set(hours)].sort((first, second) => first - second)) {
        const period = periodForHour(hour)
        const time = timetableInterval(period?.from, period?.until)
        const status = statusForHour(hour)
        const previous = blocks.at(-1)
        // Consecutive periods may include a normal passing break. Keep longer gaps visible.
        if (time && previous?.time && hour === previous.hours.at(-1) + 1 && previous.status === status
            && time.start >= previous.time.end && time.start - previous.time.end <= 15) {
            previous.hours.push(hour)
            previous.time.end = time.end
            previous.time.until = time.until
        } else {
            blocks.push({ hours: [hour], time, status })
        }
    }
    return blocks
}

function assignLanes(entries) {
    const groups = []
    let group = []
    let groupEnd = 0
    const ordered = [...entries].sort((first, second) => first.time.start - second.time.start || second.time.end - first.time.end)
    for (const entry of ordered) {
        if (group.length && entry.time.start >= groupEnd) {
            groups.push(group)
            group = []
        }
        group.push(entry)
        groupEnd = Math.max(groupEnd, entry.time.end)
    }
    if (group.length) groups.push(group)

    return groups.flatMap((entries) => {
        const lanes = []
        const positioned = entries.map((entry) => {
            const available = lanes.findIndex((end) => end <= entry.time.start)
            const lane = available === -1 ? lanes.length : available
            lanes[lane] = entry.time.end
            return { ...entry, lane }
        })
        return positioned.map((entry) => ({ ...entry, laneCount: lanes.length }))
    })
}

export function timetableTimeGrid(days) {
    const gridDays = days.map(({ entries, ...day }) => ({
        ...day,
        timed: assignLanes(entries.filter((entry) => entry.time)),
        untimed: entries.filter((entry) => !entry.time),
    }))
    const entries = gridDays.flatMap((day) => day.timed)
    const widths = gridDays.map((day) => Math.max(130, ...day.timed.map((entry) => entry.laneCount * 110)))
    const minWidth = widths.reduce((total, width) => total + width, 44)
    const columns = {
        minWidth,
        columnRatios: [44, ...widths].map((width) => width / minWidth),
        gridColumns: `minmax(44px, 44fr) ${widths.map((width) => `minmax(0, ${width}fr)`).join(' ')}`,
    }
    if (!entries.length) return { days: gridDays, rows: '', rowCount: 0, ticks: [], ...columns }

    const first = Math.floor(Math.min(...entries.map((entry) => entry.time.start)) / 60) * 60
    const last = Math.ceil(Math.max(...entries.map((entry) => entry.time.end)) / 60) * 60
    const hours = Array.from({ length: (last - first) / 60 }, (_, index) => first + index * 60)
    const points = [...new Set([...hours, last, ...entries.flatMap(({ time }) => [time.start, time.end])])].sort((left, right) => left - right)
    const lineByTime = new Map(points.map((time, index) => [time, index + 1]))
    return {
        days: gridDays.map((day) => ({ ...day, timed: day.timed.map((entry) => ({
            ...entry,
            row: `${lineByTime.get(entry.time.start)} / ${lineByTime.get(entry.time.end)}`,
        })) })),
        rows: points.slice(1).map((time, index) => `minmax(${(time - points[index]) * 1.15}px, auto)`).join(' '),
        rowCount: points.length - 1,
        ticks: hours.map((time) => ({ row: lineByTime.get(time), label: `${String(time / 60).padStart(2, '0')}:00` })),
        ...columns,
    }
}
