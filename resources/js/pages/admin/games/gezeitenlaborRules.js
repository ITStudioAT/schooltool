export const graceDuration = 10_000

export function descentSpeed(level) {
    return Math.min(5.35, 2.2 + (level - 1) * 0.45) / 1000
}

export function pointsForClear(count) {
    return count * 10 + Math.max(0, count - 3) * 5
}

export function drawShotColor(counts) {
    const colors = [...counts]
    if (colors.length <= 1) return colors[0]?.[0] ?? null

    const total = colors.reduce((sum, [, count]) => sum + count, 0)
    const uniformShare = 0.5 / colors.length
    const draw = Math.random()
    let threshold = 0
    for (const [color, count] of colors) {
        threshold += 0.5 * (count / total) + uniformShare
        if (draw < threshold) return color
    }

    return colors.at(-1)[0]
}

export function circleContactDistance(offsetX, offsetY, dx, dy, diameter) {
    const speedSquared = dx ** 2 + dy ** 2
    const projection = (offsetX * dx + offsetY * dy) / speedSquared
    if (projection <= 0) return Infinity

    const perpendicular = offsetX * dy - offsetY * dx
    const chordSquared = diameter ** 2 - perpendicular ** 2 / speedSquared
    return chordSquared < 0 ? Infinity : Math.max(0, projection - Math.sqrt(chordSquared / speedSquared))
}
