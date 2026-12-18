export const availabilityWeekdays = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag']
    .map((name, index) => ({ name, number: index + 1 }))

export function availabilityHours(grid, day) {
    return Object.keys(grid[day] ?? {}).map(Number)
}

function displayTime(time) {
    return time.length === 8 && time.endsWith(':00') ? time.slice(0, 5) : time
}

export function availabilityTimeRanges(source) {
    return source.map(({ from, until }) => ({ from: displayTime(from), until: displayTime(until) }))
}

export function availabilityTimeLabel(ranges) {
    return ranges.map(({ from, until }) => `${from}–${until}`).join(', ')
}

export function availabilitySlotIsOpen(day, hour, closedDays, closedSlots) {
    return !closedDays.has(day) && !closedSlots.has(`${day}-${hour}`)
}
