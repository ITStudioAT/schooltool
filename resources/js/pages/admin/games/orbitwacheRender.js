import { arena, droneSize } from './orbitwache.js'

const stars = Array.from({ length: 76 }, (_, index) => ({
    x: (index * 193.73 + 47) % arena.width,
    y: (index * 109.83 + 29) % arena.height,
    size: index % 8 === 0 ? 1.45 : 0.65,
    alpha: 0.18 + (index % 7) * 0.085,
}))

const droneSkins = [
    {
        hull: [[-22, -6], [-8, -11], [0, -5], [8, -11], [22, -6], [14, 8], [0, 14], [-14, 8]],
        shell: '#76629f', outline: '#f0d2ff', inset: '#352c54', core: '#ffb1e6',
    },
    {
        hull: [[-22, -4], [-13, -10], [-5, -11], [5, -11], [13, -10], [22, -4], [15, 9], [0, 14], [-15, 9]],
        shell: '#387b85', outline: '#a3ebe3', inset: '#193e53', core: '#a3fff0',
    },
    {
        hull: [[-22, -6], [-14, -5], [-8, -11], [8, -11], [14, -5], [22, -6], [16, 8], [0, 14], [-16, 8]],
        shell: '#a1546a', outline: '#ffd0c6', inset: '#5e324f', core: '#ffa89d',
    },
    {
        hull: [[-22, -6], [-15, -11], [0, -8], [15, -11], [22, -6], [16, 7], [9, 7], [0, 14], [-9, 7], [-16, 7]],
        shell: '#486fae', outline: '#b1d6ff', inset: '#254076', core: '#9ac7ff',
    },
]
const emberSkins = [
    { color: '#c4a5ff', outline: '#f3daff', size: 6 },
    { color: '#64e2db', outline: '#d8fff7', size: 8 },
    { color: '#ff9d88', outline: '#fff0c4', size: 10 },
    { color: '#7faaff', outline: '#d9efff', size: 11 },
]
const shieldTints = [
    { top: '#a17464', base: '#503f51', rim: '#e8b783' },
    { top: '#58717f', base: '#29364c', rim: '#798a9d' },
    { top: '#4295a0', base: '#213f5b', rim: '#8bd5d8' },
]

function polygon(context, points, fill, outline) {
    context.beginPath()
    context.moveTo(...points[0])
    for (const point of points.slice(1)) context.lineTo(...point)
    context.closePath()
    context.fillStyle = fill
    context.fill()
    if (outline) {
        context.strokeStyle = outline
        context.stroke()
    }
}

function sky(context) {
    const backdrop = context.createLinearGradient(0, 0, arena.width * 0.8, arena.height)
    backdrop.addColorStop(0, '#13192f')
    backdrop.addColorStop(0.52, '#201936')
    backdrop.addColorStop(1, '#101e32')
    context.fillStyle = backdrop
    context.fillRect(0, 0, arena.width, arena.height)

    const halo = context.createRadialGradient(469, 143, 0, 469, 143, 154)
    halo.addColorStop(0, '#69558055')
    halo.addColorStop(0.62, '#63436d28')
    halo.addColorStop(1, '#45325f00')
    context.fillStyle = halo
    context.fillRect(260, 0, 340, 325)
    for (const star of stars) {
        context.globalAlpha = star.alpha
        context.fillStyle = '#d1dff2'
        context.fillRect(star.x, star.y, star.size, star.size)
    }
    context.globalAlpha = 1

    const planet = context.createLinearGradient(397, 61, 514, 218)
    planet.addColorStop(0, '#5e5878')
    planet.addColorStop(0.3, '#343453')
    planet.addColorStop(1, '#20233d')
    context.fillStyle = planet
    context.beginPath()
    context.arc(463, 133, 71, 0, Math.PI * 2)
    context.fill()
    context.strokeStyle = '#b2a1c24e'
    context.lineWidth = 1.1
    context.beginPath()
    context.ellipse(463, 138, 108, 24, -0.37, 0, Math.PI * 2)
    context.stroke()
    context.strokeStyle = '#886e9b55'
    context.beginPath()
    context.ellipse(463, 140, 123, 30, -0.37, 0, Math.PI * 2)
    context.stroke()

    const deck = context.createLinearGradient(0, 421, 0, arena.height)
    deck.addColorStop(0, '#162a4650')
    deck.addColorStop(1, '#102238c0')
    context.fillStyle = deck
    context.fillRect(0, 421, arena.width, arena.height - 421)
    context.strokeStyle = '#79a7bf48'
    context.setLineDash([6, 8])
    context.beginPath()
    context.moveTo(12, 421)
    context.lineTo(arena.width - 12, 421)
    context.stroke()
    context.setLineDash([])
    context.fillStyle = '#a4b9d354'
    for (let x = 25; x < arena.width; x += 25) {
        context.fillRect(x, 497, 1, x % 100 ? 4 : 9)
    }
}

function paintDrone(context, drone) {
    const skin = droneSkins[drone.row]
    context.save()
    context.translate(drone.x, drone.y)
    context.scale((droneSize.halfWidth - 0.5) / 22, (droneSize.halfHeight - 0.5) / 14)
    context.lineWidth = 1.25
    polygon(context, skin.hull, skin.shell, drone.armor ? '#ffe0a6' : skin.outline)
    polygon(context, [[-13, -5], [0, 2], [13, -5], [8, 6], [0, 10], [-8, 6]],
        skin.inset)
    context.fillStyle = drone.armor && drone.hp > 1 ? '#fff0bd' : skin.core
    context.shadowColor = context.fillStyle
    context.shadowBlur = 10
    context.beginPath()
    context.arc(0, 2, 3.25, 0, Math.PI * 2)
    context.fill()
    context.restore()
}

function paintShip(context, x, shielded, playing) {
    context.save()
    context.translate(x, arena.shipY)
    if (playing) {
        const trail = context.createLinearGradient(0, 5, 0, 28)
        trail.addColorStop(0, '#aaffef')
        trail.addColorStop(0.45, '#65bde8a0')
        trail.addColorStop(1, '#65bde800')
        polygon(context, [[-8, 4], [8, 4], [0, 27]], trail)
    }
    context.lineWidth = 1.5
    polygon(context, [[0, -21], [9, -5], [24, 5], [15, 11], [0, 7], [-15, 11], [-24, 5], [-9, -5]],
        '#f3bd72', '#fff0c8')
    polygon(context, [[0, -17], [7, -4], [5, 5], [-5, 5], [-7, -4]], '#384a68')
    polygon(context, [[-22, 5], [-10, 0], [-9, 6], [-15, 9]], '#bd754a')
    polygon(context, [[22, 5], [10, 0], [9, 6], [15, 9]], '#bd754a')
    context.fillStyle = '#bbf8fc'
    context.beginPath()
    context.arc(0, -7, 4.25, 0, Math.PI * 2)
    context.fill()
    if (shielded) {
        context.strokeStyle = '#9bfff4ba'
        context.lineWidth = 2
        context.beginPath()
        context.ellipse(0, 0, 30, 25, 0, 0, Math.PI * 2)
        context.stroke()
    }
    context.restore()
}

function paintShield(context, { x, markerY, hp, hull }, gradients) {
    if (!hp) return
    context.save()
    const [, topRight, bottomRight, bottomLeft] = hull
    context.lineWidth = 1.3
    polygon(context, hull, gradients[hp - 1], shieldTints[hp - 1].rim)
    context.strokeStyle = hp === 3 ? '#9aebed80' : '#20172990'
    context.beginPath()
    context.moveTo(bottomLeft[0] + 3, bottomLeft[1] - 4)
    context.lineTo(bottomRight[0] - 3, bottomRight[1] - 4)
    if (hp < 3) {
        context.moveTo(topRight[0] - 4, topRight[1] + 1)
        context.lineTo(x - 2, markerY - 5)
        context.lineTo(x + 2, markerY - 2)
    }
    context.stroke()
    context.fillStyle = hp === 1 ? '#f5bc83' : '#c1f3eb'
    for (let bar = 0; bar < hp; bar++) context.fillRect(x - 5.5 + bar * 4, markerY, 3, 2)
    context.restore()
}

export function paintOrbitwache(context, state, shielded, reduced) {
    const { width, height } = arena
    context.setTransform(context.canvas.width / width, 0, 0, context.canvas.height / height, 0, 0)
    sky(context)
    const shieldGradients = shieldTints.map(({ top, base }) => {
        const gradient = context.createLinearGradient(0, 355, 0, 407)
        gradient.addColorStop(0, top)
        gradient.addColorStop(1, base)
        return gradient
    })
    for (const segment of state.shields) paintShield(context, segment, shieldGradients)
    for (const drone of state.drones) paintDrone(context, drone)

    for (const shot of state.shots) {
        context.fillStyle = '#6bd6eb50'
        context.fillRect(shot.x - 3, shot.y, 6, 16)
        context.fillStyle = '#c9fbff'
        context.fillRect(shot.x - 1, shot.y, 2, 13)
    }
    for (const ember of state.embers) {
        const { color, outline, size } = emberSkins[ember.row]
        polygon(context, [[ember.x, ember.y - size], [ember.x + 5, ember.y], [ember.x, ember.y + size - 2], [ember.x - 5, ember.y]],
            color, outline)
    }
    for (const effect of state.effects) {
        const progress = (state.age - effect.start) / 0.43
        context.globalAlpha = (1 - progress) ** 1.4
        context.fillStyle = effect.color
        for (let index = 0; index < 8; index++) {
            const angle = index * Math.PI / 4 + 0.2
            const radius = reduced ? 12 : 7 + progress * (21 + (index % 3) * 4)
            context.fillRect(effect.x + Math.cos(angle) * radius, effect.y + Math.sin(angle) * radius, 3, 3)
        }
    }
    context.globalAlpha = 1
    paintShip(context, state.shipX, shielded, state.phase === 'running')
}
