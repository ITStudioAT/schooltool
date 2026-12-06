export const maze = { columns: 17, rows: 13 }

const blueprints = [
    {
        start: [3, 1],
        halls: [[1, 1, 7], [1, 9, 15], [3, 3, 13], [5, 1, 7], [5, 11, 15], [7, 3, 13], [9, 1, 13], [11, 3, 15]],
        shafts: [[1, 1, 9], [3, 1, 5], [3, 7, 11], [5, 3, 9], [7, 1, 7], [7, 9, 11], [9, 1, 9], [11, 3, 11], [13, 1, 7], [15, 1, 5], [15, 7, 11]],
        signals: [[1, 2], [6, 1], [3, 5], [6, 5], [9, 2], [14, 1], [15, 4], [12, 7], [9, 8], [2, 9], [6, 11], [15, 10]],
        circuits: [
            [[9, 1], [15, 1], [15, 5], [13, 5], [13, 3], [9, 3]],
            [[5, 7], [11, 7], [11, 11], [7, 11], [7, 9], [5, 9]],
        ],
    },
    {
        start: [7, 11],
        halls: [[1, 1, 15], [3, 1, 5], [3, 7, 11], [3, 13, 15], [5, 3, 15], [7, 1, 7], [7, 9, 13], [9, 3, 11], [9, 13, 15], [11, 1, 15]],
        shafts: [[1, 1, 11], [3, 3, 9], [5, 1, 7], [7, 3, 11], [9, 1, 9], [11, 3, 11], [13, 1, 9], [15, 3, 11]],
        signals: [[2, 11], [1, 8], [3, 4], [4, 1], [5, 4], [7, 4], [9, 2], [12, 1], [14, 3], [15, 7], [13, 8], [14, 11], [8, 9]],
        circuits: [
            [[1, 1], [5, 1], [5, 5], [3, 5], [3, 7], [1, 7]],
            [[9, 3], [11, 3], [11, 7], [13, 7], [13, 9], [15, 9], [15, 11], [11, 11], [11, 9], [9, 9]],
        ],
    },
    {
        start: [1, 11],
        halls: [[1, 1, 5], [1, 7, 15], [3, 1, 13], [5, 1, 3], [5, 5, 9], [5, 11, 15], [7, 3, 11], [7, 13, 15], [9, 1, 5], [9, 7, 15], [11, 1, 9], [11, 11, 15]],
        shafts: [[1, 1, 5], [1, 7, 11], [3, 3, 9], [5, 1, 11], [7, 1, 11], [9, 3, 11], [11, 1, 11], [13, 1, 9], [15, 1, 11]],
        signals: [[1, 2], [3, 1], [3, 4], [1, 7], [5, 6], [7, 2], [8, 5], [12, 1], [15, 2], [14, 5], [13, 6], [15, 10], [12, 11], [8, 11]],
        circuits: [
            [[7, 1], [13, 1], [13, 3], [9, 3], [9, 5], [7, 5]],
            [[3, 7], [7, 7], [7, 11], [5, 11], [5, 9], [3, 9]],
        ],
    },
]

function cell([column, row]) {
    return row * maze.columns + column
}

function makeCircuit(corners) {
    const route = []
    for (const [index, [column, row]] of corners.entries()) {
        const [endColumn, endRow] = corners[(index + 1) % corners.length]
        const length = Math.abs(endColumn - column) + Math.abs(endRow - row)
        const stepColumn = Math.sign(endColumn - column)
        const stepRow = Math.sign(endRow - row)
        for (let step = 0; step < length; step++) {
            route.push(cell([column + step * stepColumn, row + step * stepRow]))
        }
    }
    return route
}

export const signalMaps = blueprints.map(({ start, halls, shafts, signals, circuits }) => {
    const floor = new Set()
    for (const [row, from, to] of halls) {
        for (let column = from; column <= to; column++) floor.add(cell([column, row]))
    }
    for (const [column, from, to] of shafts) {
        for (let row = from; row <= to; row++) floor.add(cell([column, row]))
    }
    return { floor, start: cell(start), signals: signals.map(cell), circuits: circuits.map(makeCircuit) }
})
