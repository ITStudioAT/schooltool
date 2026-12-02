import { fireEvent, render, screen, within } from '@testing-library/vue'
import { afterEach, describe, expect, it } from 'vitest'
import Inselpost from '@/pages/homepage/inselpost/Inselpost.vue'
import { build, decodeGame, discoverIsland, newGame, nextRound, saveKey, storySites } from '@/pages/homepage/inselpost/islandGame'

afterEach(() => window.localStorage.removeItem(saveKey))

describe('Inselpost', () => {
    it('starts with one clear move, rewards adjacent buildings and resumes after reload', async () => {
        const view = render(Inselpost)
        const map = within(screen.getByLabelText('Inselkarte'))

        expect(screen.getByRole('button', { name: 'Haus', exact: true })).toHaveAttribute('aria-pressed', 'true')
        await fireEvent.click(map.getByRole('button', { name: 'A2 · Haus bauen · erfüllt den Wunsch' }))
        expect(screen.getByRole('status')).toHaveTextContent('Erste Inselpost')

        await fireEvent.click(map.getByRole('button', { name: 'C2 · Obstgarten bauen' }))
        await fireEvent.click(map.getByRole('button', { name: 'B2 · Café bauen' }))
        expect(screen.getByRole('status')).toHaveTextContent('Der lange Frühstückstisch')
        expect(screen.getByRole('status')).toHaveTextContent('Kuchen aus dem Obstgarten')

        await fireEvent.click(screen.getByRole('button', { name: 'Zug zurücknehmen' }))
        expect(map.getByRole('button', { name: /^B2 · .* bauen/ })).toBeVisible()
        await fireEvent.click(screen.getByRole('button', { name: 'Café', exact: true }))
        await fireEvent.click(map.getByRole('button', { name: 'B2 · Café bauen' }))

        view.unmount()
        render(Inselpost)
        expect(screen.getByRole('button', { name: 'B2 · Café' })).toBeVisible()
        expect(screen.getByRole('button', { name: 'Anleger', exact: true })).toBeVisible()
        expect(screen.getByText('4 / 12 Geschichten')).toBeVisible()
    })

    it('keeps delivering legal moves and new islands beyond the initial coastline layouts', () => {
        let game = newGame()
        const layouts = new Set<string>()

        for (let islandIndex = 0; islandIndex < 26; islandIndex++) {
            let island = game.islands.at(-1)!
            layouts.add(JSON.stringify(island.cells))

            while (island.cells.includes(null)) {
                if (!island.hand.length) island = nextRound(island, islandIndex)
                const handIndex = Math.max(0, island.hand.findIndex((tile) => storySites(island, tile).length > 0))
                const position = storySites(island, island.hand[handIndex])[0] ?? island.cells.indexOf(null)
                const action = build(island, position, handIndex)
                expect(action).not.toBeNull()
                island = action!.island
            }

            game = { ...game, islands: [...game.islands.slice(0, -1), island] }
            game = discoverIsland(game)
            expect(game.islands).toHaveLength(islandIndex + 2)
        }

        expect(layouts.size).toBeGreaterThan(18)
        expect(decodeGame(JSON.stringify(game))).toEqual(game)
        expect(decodeGame(JSON.stringify({ version: 1, islands: [{}] }))).toBeNull()
    })
})
