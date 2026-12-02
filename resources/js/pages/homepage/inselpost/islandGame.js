export const boardSize = 5
export const roundSize = 5
export const saveKey = 'schooltool.inselpost.v1'

export const tiles = {
    house: { name: 'Haus', hint: 'Am Hafen zieht die erste Familie ein.' },
    orchard: { name: 'Obstgarten', hint: 'Versorgt ein benachbartes Café mit frischem Obst.' },
    cafe: { name: 'Café', hint: 'Neben einem Haus trifft sich die Nachbarschaft.' },
    pier: { name: 'Anleger', hint: 'An der Küste legt hier ein Postboot an.' },
    garden: { name: 'Garten', hint: 'Neben einem Haus entsteht ein Gemeinschaftsgarten.' },
    market: { name: 'Markt', hint: 'Obstgärten und Anleger bringen Waren an die Stände.' },
    stage: { name: 'Bühne', hint: 'Neben Café oder Markt ist Publikum in der Nähe.' },
    lighthouse: { name: 'Leuchtturm', hint: 'Am Wasser leuchtet er den Booten den Weg.' },
}

export const stories = [
    {
        id: 'welcome', tile: 'house', near: ['harbor'],
        title: 'Erste Inselpost',
        wish: 'Setze ein Haus neben den Hafen.',
        text: 'Im ersten Briefkasten steckt schon eine Postkarte.',
    },
    {
        id: 'breakfast', tile: 'cafe', near: ['house'],
        title: 'Kaffee am Morgen',
        wish: 'Setze ein Café neben ein Haus.',
        text: 'Der Duft von frischem Gebäck zieht durchs Viertel.',
    },
    {
        id: 'harvest', tile: 'cafe', near: ['orchard'],
        title: 'Kuchen aus dem Obstgarten',
        wish: 'Bring Café und Obstgarten zusammen.',
        text: 'Heute kommt Apfelkuchen aus dem eigenen Garten auf den Tisch.',
    },
    {
        id: 'ferry', tile: 'pier', near: ['water'],
        title: 'Ein Boot legt an',
        wish: 'Setze einen Anleger ans Wasser.',
        text: 'Das Postboot nimmt einen neuen Anleger in seinen Fahrplan auf.',
    },
    {
        id: 'bees', tile: 'garden', near: ['orchard'],
        title: 'Das Summen der Bienen',
        wish: 'Lege einen Garten neben einen Obstgarten.',
        text: 'Die Bienen finden zwischen Gemüsebeeten und Obstbäumen genug zu tun.',
    },
    {
        id: 'neighbors', tile: 'garden', near: ['house'],
        title: 'Ein Garten für alle',
        wish: 'Lege einen Garten neben ein Haus.',
        text: 'Heute tauscht die Nachbarschaft Setzlinge und Gartentipps.',
    },
    {
        id: 'produce', tile: 'market', near: ['orchard', 'pier'],
        title: 'Frisch auf den Tisch',
        wish: 'Setze einen Markt neben Obstgarten oder Anleger.',
        text: 'Die ersten Kisten landen direkt auf dem Markt.',
    },
    {
        id: 'concert', tile: 'stage', near: ['market', 'cafe'],
        title: 'Zugabe am Abend',
        wish: 'Setze eine Bühne neben Markt oder Café.',
        text: 'Am Abend bleiben die Leute für ein Lied länger.',
    },
    {
        id: 'beacon', tile: 'lighthouse', near: ['water'],
        title: 'Ein Licht für Heimkehrer',
        wish: 'Setze einen Leuchtturm ans Wasser.',
        text: 'Vom Wasser aus ist die Insel jetzt schon von Weitem zu sehen.',
    },
    {
        id: 'visitor', tile: 'stage', near: ['pier'],
        title: 'Besuch von drüben',
        wish: 'Setze eine Bühne neben einen Anleger.',
        text: 'Ein paar Gäste sind für das Konzert mit dem Boot gekommen.',
    },
    {
        id: 'breakfast-table', tile: 'cafe', near: ['house'], alsoNear: 'orchard',
        title: 'Der lange Frühstückstisch',
        wish: 'Baue ein Café mit Haus und Obstgarten als Nachbarn.',
        text: 'Der Obstgarten liefert den Apfelsaft und das ganze Viertel frühstückt an einem Tisch.',
    },
    {
        id: 'harbor-festival', tile: 'stage', near: ['pier'], alsoNear: 'market',
        title: 'Das Hafenfest',
        wish: 'Baue eine Bühne mit Markt und Anleger als Nachbarn.',
        text: 'Das Postboot bringt Gäste, der Markt bleibt offen und auf der Bühne spielt die Inselband.',
    },
]

const tileTypes = Object.keys(tiles)
const storyIds = new Set(stories.map(({ id }) => id))
const cellTypes = new Set([null, 'water', 'harbor', ...tileTypes])
const layouts = [
    { harbor: 10, water: [0, 4, 20, 24] },
    { harbor: 2, water: [0, 5, 15, 20, 21, 22] },
    { harbor: 14, water: [4, 9, 15, 19, 20, 24] },
    { harbor: 22, water: [0, 1, 2, 4, 8, 9, 14] },
    { harbor: 5, water: [0, 3, 4, 13, 14, 19, 24] },
    { harbor: 3, water: [0, 5, 6, 11, 16, 20, 21] },
]
const islandNames = ['Briefbucht', 'Apfelholm', 'Wellenwinkel', 'Laternenriff', 'Windkap', 'Amselhafen']

export function islandName(index) {
    const name = islandNames[index % islandNames.length]
    return index < islandNames.length ? name : `${name} ${Math.floor(index / islandNames.length) + 1}`
}

function neighbors(index) {
    const column = index % boardSize
    return [
        index >= boardSize ? index - boardSize : -1,
        column < boardSize - 1 ? index + 1 : -1,
        index < boardSize * (boardSize - 1) ? index + boardSize : -1,
        column > 0 ? index - 1 : -1,
    ]
}

function matchesSite(cells, index, story) {
    const neighboringTiles = neighbors(index).map((neighbor) => neighbor === -1 ? 'water' : cells[neighbor])
    return story.near.some((tile) => neighboringTiles.includes(tile))
        && (!story.alsoNear || neighboringTiles.includes(story.alsoNear))
}

export function storySites(island, tile) {
    const story = stories.find(({ id }) => id === island.wish)
    if (!story || story.tile !== tile || island.stories.includes(story.id)) return []

    return island.cells.flatMap((cell, index) => cell === null && matchesSite(island.cells, index, story) ? [index] : [])
}

function shuffled(items, seed) {
    const result = [...items]
    for (let index = result.length - 1; index > 0; index--) {
        seed = (Math.imul(seed, 1664525) + 1013904223) >>> 0
        const other = seed % (index + 1)
        const item = result[index]
        result[index] = result[other]
        result[other] = item
    }
    return result
}

function deal(island, index) {
    const freeCount = island.cells.filter((cell) => cell === null).length
    const count = Math.min(freeCount, roundSize)
    const seed = Math.imul(index + 1, 9137) + Math.imul(island.round, 5711)
    const candidates = shuffled(stories, seed).filter((story) =>
        !island.stories.includes(story.id) && island.cells.some((cell, position) => cell === null && matchesSite(island.cells, position, story)),
    )
    const nextWish = candidates[0]
    const hand = shuffled(tileTypes.filter((tile) => tile !== nextWish?.tile), seed + 1).slice(0, count)
    if (nextWish) hand.splice(count - 1, 1, nextWish.tile)

    return { ...island, hand, wish: nextWish?.id ?? null, roundSize: count }
}

function islandLayout(index) {
    const layout = layouts[index % layouts.length]
    const rotation = Math.floor(index / layouts.length) % 4
    const rotate = (position) => {
        for (let turn = 0; turn < rotation; turn++) {
            position = (position % boardSize) * boardSize + boardSize - 1 - Math.floor(position / boardSize)
        }
        return position
    }

    return { harbor: rotate(layout.harbor), water: layout.water.map(rotate) }
}

function newIsland(index) {
    const layout = islandLayout(index)
    const cells = Array.from({ length: boardSize ** 2 }, (_, position) => {
        if (position === layout.harbor) return 'harbor'
        return layout.water.includes(position) ? 'water' : null
    })
    const island = { cells, stories: [], points: 0, round: 1 }
    if (index === 0) {
        return { ...island, hand: ['house', 'orchard', 'cafe', 'pier', 'garden'], wish: 'welcome', roundSize }
    }
    return deal(island, index)
}

export function newGame() {
    return { version: 1, islands: [newIsland(0)] }
}

export function build(island, index, handIndex) {
    const tile = island.hand[handIndex]
    if (!tile || island.cells[index] !== null) return null

    const cells = island.cells.map((cell, position) => position === index ? tile : cell)
    const discoveries = stories.filter((story) => !island.stories.includes(story.id)
        && cells.some((cell, position) => cell === story.tile && matchesSite(cells, position, story)))
    const fulfilledWish = discoveries.some(({ id }) => id === island.wish)

    return {
        island: {
            ...island,
            cells,
            hand: island.hand.filter((_, position) => position !== handIndex),
            stories: [...island.stories, ...discoveries.map(({ id }) => id)],
            points: island.points + 1 + discoveries.length * 2 + (fulfilledWish ? 3 : 0),
        },
        discoveries,
    }
}

export function nextRound(island, index) {
    if (island.hand.length || !island.cells.includes(null)) return island
    return deal({ ...island, round: island.round + 1 }, index)
}

export function discoverIsland(game) {
    if (game.islands.at(-1).cells.includes(null)) return game
    return { ...game, islands: [...game.islands, newIsland(game.islands.length)] }
}

export function decodeGame(raw) {
    try {
        const game = JSON.parse(raw)
        if (game?.version !== 1 || !Array.isArray(game.islands) || game.islands.length === 0) return null
        const valid = game.islands.every((island, index) => {
            const layout = islandLayout(index)
            return Array.isArray(island?.cells) && island.cells.length === boardSize ** 2
                && island.cells.every((cell, position) => {
                    if (position === layout.harbor) return cell === 'harbor'
                    if (layout.water.includes(position)) return cell === 'water'
                    return cellTypes.has(cell) && cell !== 'harbor' && cell !== 'water'
                })
                && Array.isArray(island.hand) && island.hand.every((tile) => Object.hasOwn(tiles, tile))
                && Number.isInteger(island.roundSize) && island.roundSize >= 1 && island.roundSize <= roundSize
                && island.hand.length <= island.roundSize
                && island.hand.length <= island.cells.filter((cell) => cell === null).length
                && Array.isArray(island.stories) && island.stories.every((story) => storyIds.has(story))
                && (island.wish === null || storyIds.has(island.wish))
                && Number.isSafeInteger(island.points) && island.points >= 0
                && Number.isSafeInteger(island.round) && island.round >= 1
                && (index === game.islands.length - 1 || !island.cells.includes(null))
        })
        return valid ? game : null
    } catch {
        return null
    }
}
