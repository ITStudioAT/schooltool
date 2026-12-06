import { directions, mazePosition } from './signalpfade.js'
import { maze } from './signalpfadeMaps.js'

export const mazeTile = 32
const facing = {
    [directions.up]: [1, 0, 0, 1],
    [directions.right]: [0, 1, -1, 0],
    [directions.down]: [-1, 0, 0, -1],
    [directions.left]: [0, -1, 1, 0],
}
const scanners = [
    {
        path: '#f0776584',
        colors: { e: '#8b2d49', b: '#ff6b54', v: '#512239', l: '#fff6db', a: '#ffae73' },
        cells: [
            '....ee.....', '...eaae....', '..eabbbe...', '.eabbbbbee.', 'eabvbbvbbbe',
            'ebvlbbvlbbe', 'ebbbbbbbbbe', '.eebbvvbbe.', '...ebbbee..', '....ebbe...', '......ee...',
        ],
    },
    {
        path: '#c4a4fd75',
        colors: { e: '#573f9c', b: '#ad89ff', v: '#32234f', l: '#e3fffb', a: '#dac6ff' },
        cells: [
            '....ee.....', '...eaee....', '..eaaabeee.', '.eabbbababe', 'eabvvbbbbbe',
            'ebvlllvbbbe', 'ebbbvbbbbe.', '.ebbbbvvbe.', '..ebbbbbee.', '...ebbbe...', '....eee....',
        ],
    },
]

const rover = {
    colors: { g: '#ffd041', e: '#a76722', t: '#664128', w: '#fff199', v: '#203d49', f: '#e1fff6' },
    cells: [
        '....eee....', '...ewwwe...', '..ewvvvwe..', '.ewvffvwe..', 'ewgvvvvwgge',
        'ewggwwgggge', '.eggggggge.', '..eggggge..', '...eggge...', '....eee....', '.....t.....',
    ],
}

function sprite(context, { cells, colors }, x, y, direction) {
    const { a, d } = context.getTransform()
    const size = 2.65 * Math.min(a, d)
    const left = -cells[0].length * size / 2
    const top = -cells.length * size / 2
    context.save()
    context.setTransform(...(facing[direction] ?? facing[directions.up]), Math.round(x * a), Math.round(y * d))
    for (const [row, line] of cells.entries()) {
        const topEdge = Math.round(top + row * size)
        const bottomEdge = Math.round(top + (row + 1) * size)
        for (let column = 0; column < line.length; column++) {
            const color = colors[line[column]]
            if (!color) continue
            const leftEdge = Math.round(left + column * size)
            const rightEdge = Math.round(left + (column + 1) * size)
            context.fillStyle = color
            context.fillRect(leftEdge, topEdge, rightEdge - leftEdge, bottomEdge - topEdge)
        }
    }
    context.restore()
}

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
        context.strokeStyle = scanners[index].path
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
    sprite(context, scanners[scanner.tone], x * mazeTile, y * mazeTile)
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
    sprite(context, rover, x * mazeTile, y * mazeTile, player.direction)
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
