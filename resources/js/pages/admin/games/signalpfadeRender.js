import { directions, mazePosition } from './signalpfade.js'
import { maze } from './signalpfadeMaps.js'
import { paintGhostManCharacter } from './ghostManCharacters.js'

export const mazeTile = 32
const scannerPaths = ['#f0776584', '#c4a4fd75']
function board(context, map) {
    const width = maze.columns * mazeTile
    const height = maze.rows * mazeTile
    context.fillStyle = '#162d39'
    context.fillRect(0, 0, width, height)
    for (const tile of map.floor) {
        const { x, y } = mazePosition({ cell: tile })
        const left = (x - 0.5) * mazeTile
        const top = (y - 0.5) * mazeTile
        context.fillStyle = (tile + Math.floor(tile / maze.columns)) % 4 === 0 ? '#101d2a' : '#0a1420'
        context.fillRect(left, top, mazeTile, mazeTile)
        context.fillStyle = '#5c9e9c'
        if (!map.floor.has(tile + directions.up)) context.fillRect(left, top, mazeTile, 2)
        if (!map.floor.has(tile + directions.left)) context.fillRect(left, top, 2, mazeTile)
        if (!map.floor.has(tile + directions.right)) context.fillRect(left + mazeTile - 2, top, 2, mazeTile)
        if (!map.floor.has(tile + directions.down)) context.fillRect(left, top + mazeTile - 2, mazeTile, 2)
    }

    context.strokeStyle = '#739fa53a'
    context.lineWidth = 1
    context.beginPath()
    for (const tile of map.floor) {
        const { x, y } = mazePosition({ cell: tile })
        for (const direction of [directions.right, directions.down]) {
            if (!map.floor.has(tile + direction)) continue
            const end = mazePosition({ cell: tile + direction })
            context.moveTo(x * mazeTile, y * mazeTile)
            context.lineTo(end.x * mazeTile, end.y * mazeTile)
        }
    }
    context.stroke()

    for (const [index, circuit] of map.circuits.entries()) {
        context.strokeStyle = scannerPaths[index]
        context.lineWidth = 2
        context.beginPath()
        for (const [offset, tile] of circuit.entries()) {
            const { x, y } = mazePosition({ cell: tile })
            if (offset > 0) context.lineTo(x * mazeTile, y * mazeTile)
            else context.moveTo(x * mazeTile, y * mazeTile)
        }
        context.closePath()
        context.stroke()
    }

    context.fillStyle = '#81bbb14d'
    for (let row = 1; row < maze.rows - 1; row++) {
        for (let column = 1; column < maze.columns - 1; column++) {
            if ((row + column * 3) % 4 === 0 && !map.floor.has(row * maze.columns + column)) {
                context.fillRect(column * mazeTile + 9, row * mazeTile + 15, 14, 1)
            }
        }
    }
    context.strokeStyle = '#77b9b28a'
    context.lineWidth = 1
    context.strokeRect(8.5, 8.5, width - 17, height - 17)
}

function token(context, x, y) {
    context.save()
    context.fillStyle = '#ffcb58'
    context.fillRect(x - 5, y - 2.5, 10, 5)
    context.fillRect(x - 2.5, y - 5, 5, 10)
    context.fillStyle = '#fff6ae'
    context.fillRect(x - 2, y - 2, 4, 4)
    context.restore()
}

function paintScanner(context, scanner) {
    const { x, y } = mazePosition(scanner)
    paintGhostManCharacter(context, scanner.tone ? 'lilac' : 'coral', x * mazeTile, y * mazeTile, 1, scanner.tone ? -0.45 : 0.35)
}

function paintPlayer(context, player, shielded) {
    const { x, y } = mazePosition(player)
    if (shielded) {
        context.strokeStyle = '#73f0cf'
        context.lineWidth = 2
        context.beginPath()
        context.arc(x * mazeTile, y * mazeTile, 14, 0, Math.PI * 2)
        context.stroke()
    }
    const lookX = Number(player.direction === directions.right) - Number(player.direction === directions.left)
    const lookY = Number(player.direction === directions.down) - Number(player.direction === directions.up)
    paintGhostManCharacter(context, 'player', x * mazeTile, y * mazeTile, 1, lookX, lookY)
}
export function paintSignalpfade(context, state, shielded, reduced) {
    context.setTransform(context.canvas.width / (maze.columns * mazeTile), 0, 0,
        context.canvas.height / (maze.rows * mazeTile), 0, 0)
    board(context, state.map)
    for (const tile of state.signals) {
        const { x, y } = mazePosition({ cell: tile })
        token(context, x * mazeTile, y * mazeTile)
    }
    for (const flash of state.flashes) {
        const { x, y } = mazePosition({ cell: flash.cell })
        const progress = (state.age - flash.started) / 0.48
        context.globalAlpha = 1 - progress
        context.lineWidth = 1.5
        context.strokeStyle = '#ffd36f'
        context.beginPath()
        context.arc(x * mazeTile, y * mazeTile, reduced ? 8 : 6 + progress * 13, 0, Math.PI * 2)
        context.stroke()
    }
    context.globalAlpha = 1
    for (const scanner of state.scanners) paintScanner(context, scanner)
    paintPlayer(context, state.player, shielded && state.phase === 'running')
}
