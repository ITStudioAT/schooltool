<template>
    <div class="island-game">
        <div class="game-shell">
            <header class="game-header">
                <a class="game-home" href="/">← Schooltool</a>
                <div class="game-heading">
                    <h1>Inselpost</h1>
                    <p>Aus fünf Teilen wächst deine Insel.</p>
                </div>
                <div class="game-score">
                    <strong>{{ totalPoints }}</strong>
                    <span>Inselpunkte</span>
                </div>
            </header>

            <div class="game-layout">
                <section class="island-letter" aria-labelledby="letter-title">
                    <div class="letter-stamp" aria-hidden="true"><IslandTile :type="wish?.tile ?? 'harbor'" /></div>
                    <h2 id="letter-title">Post aus {{ name }}</h2>
                    <p v-if="!isCurrentIsland">Diese Insel ist fertig gebaut. Du kannst sie jederzeit wieder besuchen.</p>
                    <p v-else-if="islandFull">Die letzte Parzelle ist bebaut. Das Postboot ist bereit für eine neue Insel.</p>
                    <p v-else-if="wishDone"><strong>Wunsch erfüllt.</strong> Die Postkarte liegt im Album.</p>
                    <p v-else-if="wish">{{ wish.wish }} <span v-if="hints.size">Tippe auf ein leuchtendes Feld.</span></p>
                    <p v-else>Diese Lieferung lässt dir freie Hand. Wo könnten sich deine Nachbarn gut treffen?</p>
                </section>

                <section class="island-map" aria-labelledby="map-title">
                    <div class="map-header">
                        <div>
                            <h2 id="map-title">{{ name }}</h2>
                            <p>Insel {{ islandIndex + 1 }} · Runde {{ island.round }}</p>
                        </div>
                        <div v-if="game.islands.length > 1" class="island-nav" aria-label="Inseln">
                            <button type="button" aria-label="Vorherige Insel" :disabled="islandIndex === 0" @click="visit(islandIndex - 1)">‹</button>
                            <button type="button" aria-label="Nächste bereits entdeckte Insel" :disabled="isCurrentIsland" @click="visit(islandIndex + 1)">›</button>
                        </div>
                    </div>
                    <div class="island-board" aria-label="Inselkarte" @keydown="navigateMap">
                        <button
                            v-for="(cell, index) in island.cells"
                            :key="index"
                            :ref="(element) => { mapButtons[index] = element }"
                            type="button"
                            class="map-cell"
                            :class="{
                                'map-cell--water': cell === 'water',
                                'map-cell--harbor': cell === 'harbor' || cell === 'pier',
                                'map-cell--empty': cell === null,
                                'map-cell--hint': hints.has(index) && isCurrentIsland,
                                'map-cell--built': index === lastBuilt && isCurrentIsland,
                            }"
                            :aria-label="cellLabel(cell, index)"
                            :aria-disabled="cell !== null || !canBuild"
                            :tabindex="index === focusIndex ? 0 : -1"
                            @focus="focusIndex = index"
                            @click="placeTile(index, $event)">
                            <IslandTile v-if="cell && cell !== 'water'" :type="cell" />
                            <span v-else-if="cell === null && canBuild" class="map-cell-marker" aria-hidden="true">+</span>
                        </button>
                    </div>
                    <div class="map-footer">
                        <span>{{ island.cells.filter((cell) => cell === null).length }} freie Bauplätze</span>
                        <button class="game-undo" type="button" :disabled="!canUndo" @click="undo">Zug zurücknehmen</button>
                    </div>
                </section>

                <section class="game-controls" aria-labelledby="delivery-title">
                    <div class="delivery-header">
                        <h2 id="delivery-title">{{ isCurrentIsland ? 'Deine Lieferung' : 'Inselarchiv' }}</h2>
                        <span v-if="isCurrentIsland" class="delivery-count">{{ island.roundSize - island.hand.length }} / {{ island.roundSize }}</span>
                    </div>
                    <ul v-if="isCurrentIsland && island.hand.length" class="delivery-tiles">
                        <li v-for="(tile, index) in island.hand" :key="tile">
                            <button
                                type="button"
                                :aria-pressed="selectedIndex === index"
                                @click="chooseTile(index)">
                                <span class="delivery-art"><IslandTile :type="tile" /></span>
                                <span>{{ tiles[tile].name }}</span>
                            </button>
                        </li>
                    </ul>
                    <p v-if="selectedTile && isCurrentIsland" class="delivery-hint">{{ tiles[selectedTile].hint }}</p>
                    <button v-else-if="isCurrentIsland" ref="advanceButton" class="game-next" type="button" @click="advance">
                        {{ islandFull ? 'Neue Insel entdecken' : 'Nächste Lieferung öffnen' }}
                    </button>
                    <button v-else class="game-next" type="button" @click="visit(game.islands.length - 1)">Weiterbauen</button>

                    <div class="game-feedback" role="status" aria-atomic="true">
                        <template v-if="isCurrentIsland">
                            <p v-if="notice">{{ notice }}</p>
                            <article v-for="story in newStories" :key="story.id" class="story-reveal">
                                <strong>{{ story.title }}</strong>
                                <p>{{ story.text }}</p>
                            </article>
                        </template>
                    </div>
                </section>
            </div>

            <details class="postcard-album">
                <summary>Postkartenalbum <span>{{ album.size }} / {{ stories.length }} Geschichten</span></summary>
                <p v-if="!album.size">Baue passende Nachbarn, um deine erste Postkarte zu entdecken.</p>
                <ul v-else>
                    <li v-for="story in stories.filter(({ id }) => album.has(id))" :key="story.id">
                        <IslandTile :type="story.tile" />
                        <div><strong>{{ story.title }}</strong><p>{{ story.text }}</p></div>
                    </li>
                </ul>
            </details>
            <p class="save-note" :role="storageAvailable ? undefined : 'status'">
                {{ storageAvailable ? 'Deine Inseln werden in diesem Browser gespeichert.' : 'Der Spielstand lässt sich gerade nicht speichern. Du kannst hier weiterspielen.' }}
            </p>
        </div>
    </div>
</template>

<script setup>
import { computed, nextTick, onMounted, onUnmounted, ref, shallowRef } from 'vue'
import IslandTile from './IslandTile.vue'
import { boardSize, build, decodeGame, discoverIsland, islandName, newGame, nextRound, saveKey, stories, storySites, tiles } from './islandGame'

const storageAvailable = ref(true)
const game = shallowRef(loadGame() ?? newGame())
const islandIndex = ref(game.value.islands.length - 1)
const selectedIndex = ref(0)
const lastBuilt = ref(-1)
const notice = ref('')
const newStories = shallowRef([])
const previousIsland = shallowRef(null)
const advanceButton = ref(null)
const mapButtons = []

const island = computed(() => game.value.islands[islandIndex.value])
const name = computed(() => islandName(islandIndex.value))
const isCurrentIsland = computed(() => islandIndex.value === game.value.islands.length - 1)
const islandFull = computed(() => !island.value.cells.includes(null))
const selectedTile = computed(() => island.value.hand[selectedIndex.value])
const canBuild = computed(() => isCurrentIsland.value && Boolean(selectedTile.value))
const canUndo = computed(() => isCurrentIsland.value && previousIsland.value !== null)
const wish = computed(() => stories.find(({ id }) => id === island.value.wish))
const wishDone = computed(() => wish.value && island.value.stories.includes(wish.value.id))
const hints = computed(() => new Set(storySites(island.value, selectedTile.value)))
const album = computed(() => new Set(game.value.islands.flatMap((entry) => entry.stories)))
const totalPoints = computed(() => game.value.islands.reduce((total, entry) => total + entry.points, 0))
const focusIndex = ref(preferredSite())

function loadGame() {
    try {
        return decodeGame(window.localStorage.getItem(saveKey))
    } catch {
        storageAvailable.value = false
        return null
    }
}

function saveGame(nextGame) {
    game.value = nextGame
    try {
        window.localStorage.setItem(saveKey, JSON.stringify(nextGame))
        storageAvailable.value = true
    } catch {
        storageAvailable.value = false
    }
}

function updateIsland(nextIsland) {
    const islands = game.value.islands.map((entry, index) => index === islandIndex.value ? nextIsland : entry)
    saveGame({ ...game.value, islands })
}

function preferredSite() {
    return hints.value.values().next().value ?? Math.max(0, island.value.cells.indexOf(null))
}

function chooseTile(index) {
    selectedIndex.value = index
    focusIndex.value = preferredSite()
}

function cellLabel(cell, index) {
    const column = String.fromCharCode(65 + index % boardSize)
    const row = Math.floor(index / boardSize) + 1
    const names = { harbor: 'Hafen', water: 'Wasser' }
    if (cell !== null) return `${column}${row} · ${tiles[cell]?.name ?? names[cell]}`
    if (!canBuild.value) return `${column}${row} · Freier Bauplatz`

    return `${column}${row} · ${tiles[selectedTile.value].name} bauen${hints.value.has(index) ? ' · erfüllt den Wunsch' : ''}`
}

function navigateMap(event) {
    const moves = { ArrowUp: -boardSize, ArrowDown: boardSize, ArrowLeft: -1, ArrowRight: 1 }
    const move = moves[event.key]
    if (!move) return

    event.preventDefault()
    const index = focusIndex.value
    if (event.key === 'ArrowLeft' && index % boardSize === 0) return
    if (event.key === 'ArrowRight' && index % boardSize === boardSize - 1) return

    const target = mapButtons[index + move]
    if (target) target.focus()
}

async function placeTile(index, event) {
    if (!canBuild.value) return

    const result = build(island.value, index, selectedIndex.value)
    if (!result) return

    previousIsland.value = island.value
    lastBuilt.value = index
    notice.value = `${tiles[selectedTile.value].name} gebaut.`
    newStories.value = result.discoveries
    updateIsland(result.island)
    chooseTile(Math.max(0, Math.min(selectedIndex.value, result.island.hand.length - 1)))

    if (event.detail === 0) {
        await nextTick()
        if (result.island.hand.length) mapButtons[focusIndex.value]?.focus()
        else advanceButton.value?.focus()
    }
}

function undo() {
    if (!canUndo.value) return

    updateIsland(previousIsland.value)
    previousIsland.value = null
    lastBuilt.value = -1
    notice.value = 'Letzten Zug zurückgenommen.'
    newStories.value = []
    chooseTile(0)
}

function visit(index) {
    islandIndex.value = index
    chooseTile(0)
}

async function advance(event) {
    if (!isCurrentIsland.value || island.value.hand.length) return

    previousIsland.value = null
    lastBuilt.value = -1
    newStories.value = []
    if (islandFull.value) {
        saveGame(discoverIsland(game.value))
        visit(game.value.islands.length - 1)
        notice.value = `${name.value} ist entdeckt.`
    } else {
        updateIsland(nextRound(island.value, islandIndex.value))
        chooseTile(0)
        notice.value = 'Die neue Lieferung ist da.'
    }
    if (event.detail === 0) {
        await nextTick()
        mapButtons[focusIndex.value]?.focus()
    }
}

function syncGame(event) {
    if (event.key !== saveKey) return

    const savedGame = loadGame()
    if (!savedGame) return

    previousIsland.value = null
    lastBuilt.value = -1
    newStories.value = []
    game.value = savedGame
    visit(savedGame.islands.length - 1)
    notice.value = 'Spielstand aus dem anderen Tab übernommen.'
}

onMounted(() => window.addEventListener('storage', syncGame))
onUnmounted(() => window.removeEventListener('storage', syncGame))
</script>

<style scoped src="./inselpost.css"></style>
