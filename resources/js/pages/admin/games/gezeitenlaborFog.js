// Soft, layered silhouettes sit in the same texture as the mist.
const layers = [
    { x: 87, y: 58, width: 170, height: 29, color: '#427a8077' },
    { x: 354, y: 62, width: 223, height: 35, color: '#3c837e74' },
    { x: 94, y: 47, width: 32, height: 61, color: '#000a11dc' },
    { x: 137, y: 62, width: 23, height: 75, color: '#000e15bb' },
    { x: 302, y: 55, width: 42, height: 72, color: '#010a11e0' },
    { x: 411, y: 39, width: 34, height: 64, color: '#010b13cc' },
    { x: 25, y: 103, width: 142, height: 29, color: '#4e9a9475' },
    { x: 212, y: 105, width: 166, height: 27, color: '#47898288' },
    { x: 445, y: 111, width: 188, height: 36, color: '#468a8773' },
    { x: 104, y: 149, width: 220, height: 19, color: '#64a49c53' },
    { x: 409, y: 147, width: 184, height: 20, color: '#588f8a63' },
]

export function createFogTexture(width) {
    const height = 160
    const texture = document.createElement('canvas')
    texture.width = width * 2
    texture.height = height * 2
    const context = texture.getContext('2d')
    context.scale(2, 2)

    const water = context.createLinearGradient(0, 0, 0, height)
    water.addColorStop(0, '#020e16')
    water.addColorStop(.55, '#081d26')
    water.addColorStop(1, '#123339')
    context.fillStyle = water
    context.fillRect(0, 0, width, height)

    for (const layer of layers) {
        context.save()
        context.translate(layer.x, layer.y)
        context.scale(layer.width, layer.height)
        const cloud = context.createRadialGradient(0, 0, 0, 0, 0, 1)
        cloud.addColorStop(0, layer.color)
        cloud.addColorStop(1, layer.color.slice(0, 7) + '00')
        context.fillStyle = cloud
        context.fillRect(-1, -1, 2, 2)
        context.restore()
    }

    return texture
}
