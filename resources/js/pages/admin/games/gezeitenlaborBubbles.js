export const colors = {
    A: { name: 'Aqua', fill: '#3ac9ac', light: '#b2f6e5', shade: '#14796e', edge: '#0c4949' },
    C: { name: 'Koralle', fill: '#ee795f', light: '#ffd0b4', shade: '#ac4137', edge: '#67272c' },
    V: { name: 'Violett', fill: '#a18beb', light: '#e6d9ff', shade: '#614db0', edge: '#3d306f' },
    S: { name: 'Bernstein', fill: '#efb941', light: '#fff0aa', shade: '#ae761a', edge: '#654713' },
}

const spriteSize = 128
const spriteRadius = 56
const sprites = new WeakMap()

function createBubbleSprite(palette) {
    const sprite = document.createElement('canvas')
    sprite.width = sprite.height = spriteSize
    const context = sprite.getContext('2d')
    context.translate(spriteSize / 2, spriteSize / 2)

    const radius = spriteRadius
    const glass = context.createRadialGradient(-radius * 0.3, -radius * 0.4, radius * 0.06, 0, 0, radius)
    glass.addColorStop(0, palette.light)
    glass.addColorStop(0.42, palette.fill)
    glass.addColorStop(0.76, palette.shade)
    glass.addColorStop(1, palette.edge)
    context.beginPath()
    context.arc(0, 0, radius, 0, Math.PI * 2)
    context.fillStyle = glass
    context.fill()

    context.save()
    context.clip()
    const reflectionX = radius * 0.24
    const reflectionY = radius * 0.59
    const innerReflection = context.createRadialGradient(reflectionX, reflectionY, 0, reflectionX, reflectionY, radius * 0.64)
    innerReflection.addColorStop(0, `${palette.light}ba`)
    innerReflection.addColorStop(0.45, `${palette.fill}82`)
    innerReflection.addColorStop(1, `${palette.fill}00`)
    context.fillStyle = innerReflection
    context.fillRect(-radius, -radius, radius * 2, radius * 2)

    context.translate(-radius * 0.27, -radius * 0.48)
    context.rotate(-0.49)
    context.scale(1, 0.43)
    const gloss = context.createRadialGradient(-radius * 0.09, -radius * 0.08, 0, 0, 0, radius * 0.53)
    gloss.addColorStop(0, 'rgba(255, 255, 255, 0.96)')
    gloss.addColorStop(0.27, 'rgba(255, 255, 255, 0.78)')
    gloss.addColorStop(0.68, 'rgba(255, 255, 255, 0.19)')
    gloss.addColorStop(1, 'rgba(255, 255, 255, 0)')
    context.fillStyle = gloss
    context.fillRect(-radius, -radius, radius * 2, radius * 2)
    context.restore()

    const rim = context.createLinearGradient(-radius * 0.68, -radius, radius * 0.57, radius)
    rim.addColorStop(0, '#f4fff8')
    rim.addColorStop(0.38, palette.light)
    rim.addColorStop(0.64, palette.shade)
    rim.addColorStop(0.88, palette.light)
    rim.addColorStop(1, palette.fill)
    context.beginPath()
    context.arc(0, 0, radius - 1.4, 0, Math.PI * 2)
    context.strokeStyle = rim
    context.lineWidth = 2.8
    context.stroke()

    context.beginPath()
    context.arc(0, 0, radius * 0.85, 0.37, 1.31)
    context.strokeStyle = `${palette.light}98`
    context.lineWidth = 1.85
    context.lineCap = 'round'
    context.stroke()

    return sprite
}

export function drawBubble(context, x, y, radius, palette) {
    if (!sprites.has(palette)) sprites.set(palette, createBubbleSprite(palette))
    const spriteHalf = radius * spriteSize / (2 * spriteRadius)
    context.drawImage(sprites.get(palette), x - spriteHalf, y - spriteHalf, spriteHalf * 2, spriteHalf * 2)
}
