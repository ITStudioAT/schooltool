import { createGezeitenlaborAudio, errorBeatDuration, errorDuration } from './gezeitenlaborAudio.js'
import { colors, drawBubble } from './gezeitenlaborBubbles.js'
import { fireworksDuration, paintFireworks } from './gezeitenlaborFireworks.js'
import { createFogTexture } from './gezeitenlaborFog.js'
import { circleContactDistance, descentSpeed, drawShotColor, graceDuration, pointsForClear } from './gezeitenlaborRules.js'
import { randomStart } from './gezeitenlaborStart.js'

const width = 520
const height = 550
const radius = 19.5
const spacing = 41
const rowSpacing = spacing * Math.sqrt(3) / 2
const top = 38
const left = radius + 10
const right = width - left
const rowCount = 12
const dangerLine = top + (rowCount - 1) * rowSpacing + 12
const launcher = { x: width / 2, y: 496 }
const maxAngle = 1.22
const shotSpeed = 0.82
const snapDuration = 75
const popDuration = 390
const lossWaveDuration = 660
const lossParticleDuration = 1160
const maxFrameDuration = 50

export function createGezeitenlabor(canvas, onUpdate) {
    const context = canvas.getContext('2d')
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)')
    const listeners = new AbortController()
    const audio = createGezeitenlaborAudio()
    const fog = createFogTexture(width)

    const cells = Array.from({ length: rowCount }, (_, row) =>
        Array.from({ length: 12 - (row % 2) }, (_, column) => ({
            row,
            column,
            x: width / 2 + (column - 5.5 + (row % 2) / 2) * spacing,
            y: top + row * rowSpacing,
            color: null,
        }))
    )
    const allCells = cells.flat()
    const board = new Set()
    let previousLayout = -1

    let angle
    let loadedColor
    let nextColor
    let outcome
    let flight
    let effects
    let frameId = null
    let paused = false
    let active = true
    let activePointer = null
    let level
    let score
    let time
    let lastFrameTime
    let fallAt
    let fallSpeed
    let frozenOffset
    let nextLevelAt
    let loss
    let message
    let reportedGrace

    function neighbors(cell) {
        const { row, column } = cell
        const diagonal = column - 1 + (row % 2)
        return [
            cells[row][column - 1], cells[row][column + 1],
            cells[row - 1]?.[diagonal], cells[row - 1]?.[diagonal + 1],
            cells[row + 1]?.[diagonal], cells[row + 1]?.[diagonal + 1],
        ].filter(Boolean)
    }

    function connected(start, accepts) {
        const visited = new Set(start)
        for (const cell of visited) {
            for (const neighbor of neighbors(cell)) {
                if (accepts(neighbor)) visited.add(neighbor)
            }
        }
        return visited
    }

    function countFieldColors() {
        const counts = new Map()
        for (const { color } of board) {
            counts.set(color, (counts.get(color) ?? 0) + 1)
        }
        return counts
    }

    function nearestFree(candidates, x, y) {
        let closest = null
        let distance = Infinity
        for (const cell of candidates) {
            if (cell.color) continue
            const squared = (cell.x - x) ** 2 + (cell.y - y) ** 2
            if (squared < distance) {
                closest = cell
                distance = squared
            }
        }
        return closest
    }

    function offsetAt(at) {
        return frozenOffset ?? Math.max(0, at - fallAt) * fallSpeed
    }

    function fieldDeadline() {
        const lowest = Math.max(...Array.from(board, cell => cell.y))
        return fallAt + (dangerLine - radius - lowest) / fallSpeed
    }

    // Trace in the field's moving frame. The shot itself still travels at the same speed.
    function trace(direction, start) {
        let { x, y } = launcher
        let dx = Math.sin(direction)
        const dy = -Math.cos(direction)
        const legs = []
        const graceDistance = Math.max(0, fallAt - start) * shotSpeed
        let length = 0

        while (true) {
            const untilDescent = length < graceDistance ? graceDistance - length : Infinity
            const relativeDy = untilDescent === Infinity ? dy - fallSpeed / shotSpeed : dy
            const fieldOffset = offsetAt(start + length / shotSpeed)
            const wallDistance = dx ? ((dx > 0 ? right : left) - x) / dx : Infinity
            const ceilingDistance = (top + fieldOffset - y) / relativeDy
            let distance = Math.min(wallDistance, ceilingDistance, untilDescent)
            let hit = null

            for (const cell of board) {
                const contact = circleContactDistance(cell.x - x, cell.y + fieldOffset - y, dx, relativeDy, 2 * radius)
                if (contact <= distance) {
                    distance = contact
                    hit = cell
                }
            }

            legs.push({ x, y, dx, dy, distance })
            x += dx * distance
            y += dy * distance
            length += distance

            if (hit || distance === ceilingDistance) {
                const target = nearestFree(hit ? neighbors(hit) : cells[0], x, y - offsetAt(start + length / shotSpeed))
                return { legs, length, target }
            }

            if (distance === wallDistance) {
                x = dx > 0 ? right : left
                dx = -dx
            }
            if (distance === untilDescent) length = graceDistance
        }
    }

    function pointOnPath(path, traveled) {
        for (const leg of path.legs) {
            if (traveled <= leg.distance) {
                return { x: leg.x + leg.dx * traveled, y: leg.y + leg.dy * traveled }
            }
            traveled -= leg.distance
        }
        const leg = path.legs.at(-1)
        return { x: leg.x + leg.dx * leg.distance, y: leg.y + leg.dy * leg.distance }
    }

    function graceSeconds() {
        return outcome ? null : Math.max(0, Math.ceil((fallAt - time) / 1000))
    }

    function canPause() {
        return outcome !== 'blocked'
    }

    function updatePanel(nextMessage = message) {
        message = nextMessage
        reportedGrace = graceSeconds()
        onUpdate({
            remaining: board.size,
            next: outcome ? null : colors[nextColor],
            level,
            score,
            graceSeconds: reportedGrace,
            paused,
            canPause: canPause(),
            outcome,
            message,
        })
    }

    function finishRound(nextOutcome, at, nextMessage) {
        frozenOffset = offsetAt(at)
        outcome = nextOutcome
        audio.setDescent(false)
        flight = null
        nextLevelAt = nextOutcome === 'clear' ? at + fireworksDuration : null
        updatePanel(nextMessage)
    }

    function startLoss(at, reason) {
        const rows = Array.from(board, cell => cell.row)
        const lowestRow = Math.max(...rows)
        const rowSpan = Math.max(1, lowestRow - Math.min(...rows))
        const offset = offsetAt(at)
        const waveAt = at + errorDuration
        const bursts = Array.from(board, cell => ({
            cell,
            x: cell.x,
            y: cell.y + offset,
            color: cell.color,
            start: waveAt + (lowestRow - cell.row) / rowSpan * lossWaveDuration,
        }))
        loss = { start: at, bursts, endsAt: waveAt + lossWaveDuration + lossParticleDuration }
        finishRound('losing', at, reason)
        audio.error()
    }

    function advanceLoss() {
        if (time >= loss.endsAt) {
            loss = null
            finishRound('blocked', time, 'Spiel vorbei')
            return
        }

        const previousCount = board.size
        for (const { cell, start } of loss.bursts) {
            if (time >= start && board.delete(cell)) cell.color = null
        }
        if (board.size !== previousCount) {
            if (previousCount === loss.bursts.length) audio.shatter()
            updatePanel('Die Kugeln zerplatzen.')
        }
    }

    function settle(target, at) {
        const firedColor = loadedColor
        flight = null
        if (!target) {
            finishRound('blocked', at, 'Für die Kugel ist kein Platz zum Andocken.')
            return
        }

        let nextMessage = 'Kugel angedockt.'
        const offset = offsetAt(at)
        target.color = firedColor
        board.add(target)
        const group = connected([target], cell => cell.color === firedColor)
        if (group.size >= 3) {
            const removed = []
            function remove(cell) {
                removed.push({ x: cell.x, y: Math.min(cell.y + offset, dangerLine - radius), color: cell.color })
                board.delete(cell)
                cell.color = null
            }
            for (const cell of group) remove(cell)

            const supported = connected(cells[0].filter(cell => cell.color), cell => Boolean(cell.color))
            for (const cell of board) {
                if (!supported.has(cell)) remove(cell)
            }
            const points = pointsForClear(removed.length)
            score += points
            effects = { start: at, removed, reduced: reducedMotion.matches }
            audio.pop()
            nextMessage = `${removed.length} Kugeln gelöst. +${points} Punkte.`
        }

        if (!board.size) {
            finishRound('clear', at, `Level ${level} geräumt! ${nextMessage}`)
            audio.success()
            return
        }
        if (target.color && target.y + offset + radius >= dangerLine) {
            board.delete(target)
            target.color = null
            startLoss(at, 'Das Feld hat die untere Linie erreicht.')
            return
        }

        const counts = countFieldColors()
        loadedColor = counts.has(nextColor) ? nextColor : drawShotColor(counts)
        nextColor = drawShotColor(counts)
        updatePanel(nextMessage)
    }

    function paintBubble(x, y, color) {
        drawBubble(context, x, y, radius, colors[color])
    }

    function paintBackground(offset) {
        const water = context.createLinearGradient(0, 0, 180, height)
        water.addColorStop(0, '#103743')
        water.addColorStop(.6, '#0b3440')
        water.addColorStop(1, '#071e2a')
        context.fillStyle = water
        context.fillRect(0, 0, width, height)

        const ceiling = top + offset - radius - 5
        context.drawImage(fog, 0, 0, width, ceiling)

        context.fillStyle = '#a4e7d735'
        context.beginPath()
        for (const cell of allCells) {
            const y = cell.y + offset
            if (y >= dangerLine) continue

            context.moveTo(cell.x + 1.2, y)
            context.arc(cell.x, y, 1.2, 0, 2 * Math.PI)
        }
        context.fill()

        context.strokeStyle = '#91cbb47b'
        context.lineWidth = 1
        context.beginPath()
        context.moveTo(12, ceiling)
        context.lineTo(width - 12, ceiling)
        context.moveTo(left - radius, ceiling)
        context.lineTo(left - radius, dangerLine)
        context.moveTo(right + radius, ceiling)
        context.lineTo(right + radius, dangerLine)
        context.stroke()

        context.setLineDash([5, 6])
        context.beginPath()
        context.moveTo(left - radius, dangerLine)
        context.lineTo(right + radius, dangerLine)
        context.stroke()
        context.setLineDash([])

        for (const size of [32, 42]) {
            context.strokeStyle = size === 32 ? '#79c0aeaa' : '#79c0ae42'
            context.beginPath()
            const opening = size === 32 ? 0.45 : 0
            const direction = angle - Math.PI / 2
            context.arc(launcher.x, launcher.y, size, direction + opening, direction + 2 * Math.PI - opening)
            context.stroke()
        }
    }

    function paintFlight(at, offset) {
        const { path, arrivesAt } = flight
        const distance = Math.min(path.length, Math.max(0, at - flight.start) * shotSpeed)
        const impact = pointOnPath(path, distance)
        const snap = path.target ? Math.min(1, Math.max(0, at - arrivesAt) / snapDuration) : 0
        const eased = 1 - (1 - snap) ** 2
        const position = path.target && snap > 0
            ? {
                x: impact.x + (path.target.x - impact.x) * eased,
                y: impact.y + (Math.min(path.target.y + offset, dangerLine - radius) - impact.y) * eased,
            }
            : impact

        paintBubble(position.x, position.y, loadedColor)
    }

    function paintAlarm() {
        const elapsed = time - loss.start
        const beat = (elapsed % errorBeatDuration) / errorBeatDuration
        const pulse = elapsed < errorDuration && !reducedMotion.matches ? Math.sin(Math.PI * beat) ** 2 : 0
        const fade = 1 - Math.max(0, elapsed - errorDuration) / (lossWaveDuration + lossParticleDuration)
        const halo = context.createLinearGradient(0, dangerLine - 14, 0, dangerLine + 16)
        halo.addColorStop(0, '#ff926300')
        halo.addColorStop(.47, '#ef824b70')
        halo.addColorStop(1, '#ff926300')

        context.globalAlpha = (.52 + .42 * pulse) * fade
        context.fillStyle = halo
        context.fillRect(left - radius, dangerLine - 14, right - left + 2 * radius, 30)
        context.strokeStyle = '#ffc18e'
        context.lineWidth = 2
        context.beginPath()
        context.moveTo(left - radius, dangerLine)
        context.lineTo(right + radius, dangerLine)
        context.stroke()
        context.globalAlpha = 1
    }

    function paintBurst(cell, progress, reduced, expansion) {
        const palette = colors[cell.color]
        const spread = 1 - (1 - progress) ** 2
        const fade = (1 - progress) ** 1.55
        const ringScale = reduced ? 0.96 : 0.82 + spread * 0.34 * expansion
        context.globalAlpha = fade * 0.72
        context.strokeStyle = palette.light
        context.beginPath()
        context.arc(cell.x, cell.y, radius * ringScale, 0, 2 * Math.PI)
        context.stroke()

        for (let index = 0; index < 6; index++) {
            const direction = index * Math.PI / 3 + (cell.x + cell.y) * 0.027
            const travel = reduced ? 11 + index : 7 + spread * (14 + index * 1.5) * expansion
            context.globalAlpha = fade * 0.88
            context.fillStyle = index % 2 ? palette.fill : palette.light
            context.beginPath()
            context.arc(
                cell.x + Math.cos(direction) * travel,
                cell.y + Math.sin(direction) * travel,
                (2 + (index % 3) * 0.55) * (1 - progress * 0.42),
                0,
                2 * Math.PI,
            )
            context.fill()
        }
    }

    function paintPop(time) {
        const progress = Math.max(0, (time - effects.start) / popDuration)
        if (progress >= 1) {
            effects = null
            return
        }

        context.lineWidth = 1.25
        for (const cell of effects.removed) paintBurst(cell, progress, effects.reduced, 1)
        context.globalAlpha = 1
    }

    function paintLossWave() {
        const reduced = reducedMotion.matches
        context.lineWidth = 1.5
        for (const burst of loss.bursts) {
            const progress = (time - burst.start) / lossParticleDuration
            if (progress >= 0 && progress < 1) paintBurst(burst, progress, reduced, 1.45)
        }
        context.globalAlpha = 1
    }

    function render() {
        const offset = offsetAt(time)
        context.setTransform(2, 0, 0, 2, 0, 0)
        paintBackground(offset)
        if (loss) paintAlarm()
        for (const cell of board) paintBubble(cell.x, cell.y + offset, cell.color)
        if (flight) {
            paintFlight(time, offset)
        } else if (!outcome) {
            paintBubble(launcher.x, launcher.y, loadedColor)
        }
        if (effects) paintPop(time)
        if (loss) paintLossWave()
        if (nextLevelAt !== null) {
            paintFireworks(context, width, height, time - (nextLevelAt - fireworksDuration), reducedMotion.matches)
        }
    }

    function animate(timestamp) {
        frameId = null
        if (!active || paused) return
        // A suspended background tab should not cause an abrupt loss when it resumes.
        time += Math.min(maxFrameDuration, Math.max(0, timestamp - lastFrameTime))
        lastFrameTime = Math.max(lastFrameTime, timestamp)

        if (nextLevelAt !== null && time >= nextLevelAt) {
            level++
            startLevel()
        }
        if (!outcome) {
            if (flight && flight.endsAt <= Math.min(time, fieldDeadline())) {
                settle(flight.path.target, flight.endsAt)
            }
            if (!outcome && time >= fieldDeadline()) {
                startLoss(fieldDeadline(), 'Das Feld hat die untere Linie erreicht.')
            }
        }
        if (loss) advanceLoss()
        audio.setDescent(!outcome && time > fallAt)
        if (reportedGrace !== graceSeconds()) updatePanel()
        render()
        if (canPause() || effects) frameId = requestAnimationFrame(animate)
    }

    function shoot() {
        if (!active || paused || outcome || flight) return

        const path = trace(angle, time)
        audio.shot()
        const arrivesAt = time + path.length / shotSpeed
        flight = { path, start: time, arrivesAt, endsAt: arrivesAt + (path.target ? snapDuration : 0) }
    }

    function aim(direction) {
        if (!active || paused || outcome || flight) return
        angle = Math.max(-maxAngle, Math.min(maxAngle, direction))
        render()
    }

    function aimAtPointer(event) {
        const bounds = canvas.getBoundingClientRect()
        const x = (event.clientX - bounds.left) * width / bounds.width
        const y = (event.clientY - bounds.top) * height / bounds.height
        if (y >= launcher.y - radius || x < 0 || x > width || y < 0) return false
        aim(Math.atan2(x - launcher.x, launcher.y - y))
        return true
    }

    function startLevel() {
        fallAt = time + graceDuration
        fallSpeed = descentSpeed(level)
        frozenOffset = null
        nextLevelAt = null
        loss = null
        flight = null
        effects = null
        outcome = ''
        activePointer = null
        angle = 0
        board.clear()

        const { index, rows, firstShotColor } = randomStart(previousLayout)
        previousLayout = index
        for (const cell of allCells) {
            const color = rows[cell.row]?.[cell.column]
            cell.color = colors[color] ? color : null
            if (cell.color) board.add(cell)
        }
        loadedColor = firstShotColor
        nextColor = drawShotColor(countFieldColors())
        updatePanel('Bereit zum Schießen.')
    }

    function stopFrame() {
        if (frameId !== null) cancelAnimationFrame(frameId)
        frameId = null
    }

    function syncPlayback() {
        const stopped = !active || paused
        audio.setPaused(stopped)
        audio.setDescent(!stopped && !outcome && time > fallAt)
        if (stopped) {
            stopFrame()
            activePointer = null
        } else if (frameId === null && (canPause() || effects)) {
            lastFrameTime = performance.now()
            frameId = requestAnimationFrame(animate)
        }
    }

    function togglePause() {
        if (!active || !canPause()) return
        paused = !paused
        syncPlayback()
        updatePanel()
    }

    function reset() {
        stopFrame()
        audio.setDescent(false)
        audio.reset()
        paused = false
        level = 1
        score = 0
        time = 0
        lastFrameTime = performance.now()
        startLevel()
        render()
        if (active) frameId = requestAnimationFrame(animate)
    }

    canvas.addEventListener('pointermove', event => {
        if (event.pointerType === 'mouse' || event.pointerId === activePointer) aimAtPointer(event)
    }, { signal: listeners.signal })

    canvas.addEventListener('pointerdown', event => {
        if (!active || paused || event.button !== 0 || activePointer !== null || !aimAtPointer(event)) return
        activePointer = event.pointerId
        canvas.setPointerCapture(event.pointerId)
    }, { signal: listeners.signal })

    canvas.addEventListener('pointerup', event => {
        if (event.pointerId !== activePointer) return
        activePointer = null
        if (aimAtPointer(event)) shoot()
    }, { signal: listeners.signal })

    canvas.addEventListener('lostpointercapture', event => {
        if (event.pointerId === activePointer) activePointer = null
    }, { signal: listeners.signal })

    canvas.addEventListener('keydown', event => {
        switch (event.key) {
            case 'ArrowLeft':
            case 'ArrowRight':
                event.preventDefault()
                aim(angle + (event.key === 'ArrowLeft' ? -.06 : .06))
                break
            case ' ':
            case 'Enter':
                event.preventDefault()
                if (!event.repeat) shoot()
                break
        }
    }, { signal: listeners.signal })

    reset()
    return {
        reset() {
            reset()
            audio.setPaused(!active)
        },
        setActive(value) {
            if (active === value) return
            active = value
            syncPlayback()
        },
        togglePause,
        dispose() {
            listeners.abort()
            stopFrame()
            audio.dispose()
        },
    }
}
