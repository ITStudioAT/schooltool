const launchDuration = 250
const burstDuration = 1040

const fireworks = [
    { x: .25, y: .32, at: 390, size: 78, color: '#ffc16e', light: '#fff2bb' },
    { x: .75, y: .29, at: 615, size: 92, color: '#58e6bf', light: '#c4fff2' },
    { x: .50, y: .17, at: 920, size: 94, color: '#b59aff', light: '#efe0ff' },
    { x: .19, y: .56, at: 1130, size: 66, color: '#ff947e', light: '#ffe5c7' },
    { x: .82, y: .53, at: 1340, size: 64, color: '#63d7f0', light: '#d3faff' },
    { x: .53, y: .42, at: 1520, size: 88, color: '#efb958', light: '#fff3c9' },
]

export const fireworksDuration = fireworks.at(-1).at + burstDuration + 140

export function paintFireworks(context, width, height, elapsed, reduced) {
    context.save()
    context.lineCap = 'round'
    for (const [index, firework] of fireworks.entries()) {
        const age = elapsed - firework.at
        if (age < -launchDuration || age >= burstDuration) continue

        const x = firework.x * width
        const y = firework.y * height
        if (age < 0) {
            if (reduced) continue
            const rocketY = y + height * .37 * (age / launchDuration) ** 2
            context.globalAlpha = .68
            context.strokeStyle = firework.light
            context.lineWidth = 2
            context.beginPath()
            context.moveTo(x, rocketY + 13)
            context.lineTo(x, rocketY)
            context.stroke()
            continue
        }

        const progress = age / burstDuration
        const spread = reduced ? .8 : 1 - (1 - progress) ** 2.3
        const drift = reduced ? 0 : 32 * progress ** 2
        const fade = (1 - progress) ** 1.35 * Math.min(1, .3 + progress * 14)

        for (let spark = 0; spark < 26; spark++) {
            const angle = spark * Math.PI * 2 / 26 + index * .37
            const reach = firework.size * (.72 + (spark % 5) * .075) * spread * (spark % 4 === 0 ? .62 : 1)
            const tail = Math.min(reach, 19 * (1 - progress))
            const horizontal = Math.cos(angle)
            const vertical = Math.sin(angle)
            const sparkX = x + horizontal * reach
            const sparkY = y + vertical * reach + drift

            context.globalAlpha = fade * .7
            context.strokeStyle = firework.color
            context.lineWidth = 1.6
            context.beginPath()
            context.moveTo(sparkX - horizontal * tail, sparkY - vertical * tail)
            context.lineTo(sparkX, sparkY)
            context.stroke()

            context.globalAlpha = fade
            context.fillStyle = firework.light
            context.beginPath()
            context.arc(sparkX, sparkY, spark % 4 === 0 ? 1.1 : 1.75, 0, Math.PI * 2)
            context.fill()
        }
    }
    context.restore()
}
