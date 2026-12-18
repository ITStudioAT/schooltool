export function deskSize(desk) {
    return desk.orientation === 'vertical' ? { width: 1, height: desk.seats } : { width: desk.seats, height: 1 }
}

export function deskSeatPosition(desk, seat) {
    const horizontal = desk.orientation === 'horizontal'
    return { row: desk.row + (horizontal ? 0 : seat - 1), column: desk.column + (horizontal ? seat - 1 : 0) }
}

export function deskPieceStyle(desk) {
    const { width, height } = deskSize(desk)
    return {
        left: `calc(var(--cell) * ${desk.column} + 3px)`,
        top: `calc(var(--cell) * ${desk.row} + 3px)`,
        width: `calc(var(--cell) * ${width} - 6px)`,
        height: `calc(var(--cell) * ${height} - 6px)`,
    }
}

export function deskDrawing(layout, roomId) {
    const positions = layout.desks.flatMap((desk) =>
        Array.from({ length: desk.seats }, (_, index) => deskSeatPosition(desk, index + 1)))
    positions.sort((first, second) => first.row - second.row || first.column - second.column)

    const numbers = new Map(positions.map(({ row, column }, index) => {
        const number = index + 1
        return [`${row}:${column}`, `${roomId}${number < 100 ? String(number).padStart(2, '0') : `-${number}`}`]
    }))

    return {
        style: {
            '--columns': layout.columns,
            '--rows': layout.rows,
            '--seat-number-length': String(roomId).length + (positions.length > 99 ? String(positions.length).length + 1 : 2),
        },
        numberForSeat(desk, seat) {
            const { row, column } = deskSeatPosition(desk, seat)
            return numbers.get(`${row}:${column}`)
        },
    }
}
