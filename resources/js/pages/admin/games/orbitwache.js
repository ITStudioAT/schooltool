export const arena = { width: 600, height: 520, shipY: 462 }
export const droneSize = { halfWidth: 17, halfHeight: 11 }

const rowsPerWave = 4
const dronesPerRow = 12
const droneSpacing = { x: 40, y: 38 }
const rowHalfWidth = (dronesPerRow - 1) * droneSpacing.x / 2
const formationMargin = rowHalfWidth + droneSize.halfWidth
const bunkerProfile = [
    [-49, 371, 407], [-35, 355, 407], [-21, 355, 396], [-9, 355, 379],
    [9, 355, 379], [21, 355, 396], [35, 355, 407], [49, 371, 407],
]
const emberProfiles = [
    { speed: 144, bunkerDamage: 1 },
    { speed: 166, bunkerDamage: 2 },
    { speed: 186, bunkerDamage: 3 },
    { speed: 198, bunkerDamage: 2 },
]

const shipSpeed = 342
const shotSpeed = 630
const intermission = 1.65
const travelPulseSpacing = 32
const clamp = (value, min, max) => Math.max(min, Math.min(max, value))

function newShields() {
    return [78, 226, 374, 522].flatMap(bunkerX =>
        bunkerProfile.slice(1).map(([right, roofRight, baseRight], index) => {
            const [left, roofLeft, baseLeft] = bunkerProfile[index]
            const x1 = bunkerX + left
            const x2 = bunkerX + right
            return {
                hull: [[x1, roofLeft], [x2, roofRight], [x2, baseRight], [x1, baseLeft]],
                x: (x1 + x2) / 2,
                markerY: Math.max(roofLeft, roofRight) + 10,
                hp: 3,
            }
        }),
    )
}

function contactTime(path, target, halfWidth, halfHeight) {
    let enter = 0
    let leave = 1
    for (const [origin, travel, center, halfSize] of [
        [path.x, path.dx, target.x, halfWidth],
        [path.y, path.dy, target.y, halfHeight],
    ]) {
        if (travel === 0) {
            if (Math.abs(origin - center) > halfSize) return Infinity
            continue
        }
        const from = (center - halfSize - origin) / travel
        const to = (center + halfSize - origin) / travel
        enter = Math.max(enter, Math.min(from, to))
        leave = Math.min(leave, Math.max(from, to))
        if (enter > leave) return Infinity
    }
    return enter
}

function shieldContactTime(path, hull) {
    let enter = 0
    let leave = 1
    for (const [index, [x, y]] of hull.entries()) {
        const [endX, endY] = hull[(index + 1) % hull.length]
        const edgeX = endX - x
        const edgeY = endY - y
        const side = edgeX * (path.y - y) - edgeY * (path.x - x)
        const speed = edgeX * path.dy - edgeY * path.dx
        if (speed === 0) {
            if (side < 0) return Infinity
            continue
        }

        const crossing = -side / speed
        if (speed > 0) enter = Math.max(enter, crossing)
        else leave = Math.min(leave, crossing)
        if (enter > leave) return Infinity
    }
    return enter
}

export function createOrbitwache(onEvent = () => {}) {
    const state = {
        phase: 'ready',
        paused: false,
        wave: 1,
        score: 0,
        hull: 3,
        shipX: arena.width / 2,
        age: 0,
        shots: [],
        embers: [],
        effects: [],
        drones: [],
        shields: [],
        warning: '',
    }

    let nextAttack = 0
    let attackIndex = 0
    let nextWaveAt = 0
    let shieldUntil = 0
    let flightDirection = 1
    let formationCenter = arena.width / 2
    let nextRow = 0
    let dropSinceArrival = 0
    let defeated = 0
    let remainingPulseDistance = 0

    function addRow(y) {
        formationCenter = clamp(formationCenter, formationMargin, arena.width - formationMargin)
        const row = nextRow++
        for (let column = 0; column < dronesPerRow; column++) {
            const index = row * dronesPerRow + column
            const armor = state.wave > 1 && (index + state.wave) % 4 === 0
            state.drones.push({
                x: formationCenter - rowHalfWidth + column * droneSpacing.x,
                y,
                row,
                armor,
                hp: armor ? 2 : 1,
            })
        }
    }

    function launchWave(wave) {
        state.wave = wave
        state.phase = 'running'
        state.shots = []
        state.embers = []
        state.shields = newShields()
        state.drones = []
        formationCenter = arena.width / 2
        nextRow = 0
        dropSinceArrival = 0
        defeated = 0
        remainingPulseDistance = 0
        addRow(droneSize.halfHeight)
        addRow(droneSize.halfHeight + droneSpacing.y)
        nextAttack = state.age + Math.max(1.05, 2.45 - (wave - 1) * 0.18)
        attackIndex = 0
        flightDirection = 1
    }

    function reset() {
        Object.assign(state, {
            age: 0, paused: false, score: 0, hull: 3, shipX: arena.width / 2, effects: [], warning: '',
        })
        shieldUntil = 0
        launchWave(1)
    }

    function move(distance) {
        if (state.phase !== 'running' || state.paused) return
        state.shipX = clamp(state.shipX + distance, 25, arena.width - 25)
    }

    function fire() {
        if (state.phase !== 'running' || state.paused) return
        state.shots.push({ x: state.shipX, y: arena.shipY - 21 })
        onEvent('shot')
    }

    function burst(x, y, color) {
        state.effects.push({ x, y, color, start: state.age })
    }

    function hitsShield(path, before, damage = 1) {
        let closest
        let contact = before
        for (const segment of state.shields) {
            if (!segment.hp) continue
            const time = shieldContactTime(path, segment.hull)
            if (time < contact) {
                closest = segment
                contact = time
            }
        }
        if (!closest) return false

        closest.hp = Math.max(0, closest.hp - damage)
        burst(path.x + path.dx * contact, path.y + path.dy * contact, closest.hp ? '#84d8e6' : '#f2c583')
        onEvent('shield')
        return true
    }

    function fail(warning) {
        state.phase = 'lost'
        state.warning = warning
        state.shots = []
        state.embers = []
        onEvent('lost')
    }

    function flyDrones(seconds) {
        const baseSpeed = 42 + Math.min((state.wave - 1) * 3, 27)
        const travel = (baseSpeed + defeated * 0.85) * seconds
        const { halfWidth } = droneSize
        const visible = state.drones.length > 0
        if (!visible) formationCenter = clamp(formationCenter, formationMargin, arena.width - formationMargin)
        const positions = visible
            ? state.drones.map(drone => drone.x)
            : [formationCenter - rowHalfWidth, formationCenter + rowHalfWidth]
        const room = flightDirection > 0
            ? arena.width - halfWidth - Math.max(...positions)
            : Math.min(...positions) - halfWidth
        const reachedEdge = travel > 0 && travel >= room
        const distance = (reachedEdge ? 2 * room - travel : travel) * flightDirection
        const drop = reachedEdge ? Math.min(18 + (state.wave - 1) * 2, 30) : 0

        for (const drone of state.drones) {
            drone.x += distance
            drone.y += drop
        }
        formationCenter += distance
        if (reachedEdge) flightDirection *= -1
        dropSinceArrival += drop
        if (nextRow < rowsPerWave && dropSinceArrival >= droneSpacing.y) {
            addRow(droneSize.halfHeight)
            dropSinceArrival = 0
        }
        return visible ? travel : 0
    }

    function moveShots(seconds) {
        state.shots = state.shots.filter(shot => {
            const path = { x: shot.x, y: shot.y, dx: 0, dy: -shotSpeed * seconds }
            shot.y += path.dy
            let hit
            let contact = Infinity
            for (const drone of state.drones) {
                if (!drone.hp) continue
                const time = contactTime(path, drone, droneSize.halfWidth, droneSize.halfHeight)
                if (time < contact) {
                    contact = time
                    hit = drone
                }
            }
            if (hitsShield(path, contact)) return false
            if (!hit) return shot.y >= -15
            hit.hp--
            if (!hit.hp) {
                defeated++
                state.score += hit.armor ? 160 : 100
            }
            burst(hit.x, hit.y, hit.armor ? '#ffd78c' : '#c3a5ff')
            onEvent('hit')
            return false
        })
        state.drones = state.drones.filter(drone => drone.hp > 0)
    }

    function moveEmbers(seconds) {
        state.embers = state.embers.filter(ember => {
            const path = { x: ember.x, y: ember.y, dx: 0, dy: ember.dy * seconds }
            const shipContact = contactTime(path, { x: state.shipX, y: arena.shipY }, 17, 13)
            if (hitsShield(path, shipContact, emberProfiles[ember.row].bunkerDamage)) return false
            ember.y += path.dy
            if (shipContact < Infinity) {
                if (state.age >= shieldUntil) {
                    shieldUntil = state.age + 1.05
                    state.hull--
                    burst(state.shipX, arena.shipY, '#ff997e')
                    onEvent('damage')
                }
                return false
            }
            return ember.y < arena.height + 12
        })
    }

    function attack() {
        const drone = state.drones[(attackIndex * 3 + state.wave) % state.drones.length]
        attackIndex++
        nextAttack = state.age + Math.max(0.65, 1.53 - (state.wave - 1) * 0.135)
        state.embers.push({
            x: drone.x,
            y: drone.y + droneSize.halfHeight,
            dy: Math.min(emberProfiles[drone.row].speed + (state.wave - 1) * 13, 272),
            row: drone.row,
        })
    }

    function advance(seconds, { direction = 0 } = {}) {
        if (state.paused || state.phase === 'ready' || state.phase === 'lost') return
        const step = clamp(seconds, 0, 0.05)
        state.age += step
        state.effects = state.effects.filter(effect => state.age - effect.start < 0.43)
        if (state.phase === 'between') {
            if (state.age >= nextWaveAt) launchWave(state.wave + 1)
            return
        }

        move(direction * shipSpeed * step)
        const traveled = flyDrones(step)
        moveShots(step)
        moveEmbers(step)

        if (state.hull <= 0) {
            fail('Die Hülle hat keine Energie mehr.')
        } else if (state.drones.length === 0 && nextRow === rowsPerWave) {
            state.phase = 'between'
            state.embers = []
            state.shots = []
            state.score += 250
            nextWaveAt = state.age + intermission
            onEvent('clear')
        } else if (state.drones.some(drone => drone.y + droneSize.halfHeight >= arena.shipY - 41)) {
            fail('Die Drohnen haben die Verteidigungslinie erreicht.')
        } else if (state.drones.length && state.age >= nextAttack) {
            attack()
        }

        if (state.phase === 'running' && state.drones.length && traveled > 0) {
            remainingPulseDistance -= traveled
            if (remainingPulseDistance <= 0) {
                remainingPulseDistance += travelPulseSpacing
                onEvent('travel')
            }
        }
    }

    function togglePause() {
        if (state.phase === 'running' || state.phase === 'between') state.paused = !state.paused
    }

    launchWave(1)
    state.phase = 'ready'
    return { state, reset, fire, move, advance, togglePause, isShielded: () => state.age < shieldUntil }
}
