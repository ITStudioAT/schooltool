import { enableAutoUnmount, mount } from '@vue/test-utils'
import { afterEach, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import Gezeitenlabor from '@/pages/admin/games/Gezeitenlabor.vue'

const { playShot, playError, playShatter, playSuccess, setDescent, shortGame } = vi.hoisted(() => ({
    playShot: vi.fn(),
    playError: vi.fn(),
    playShatter: vi.fn(),
    playSuccess: vi.fn(),
    setDescent: vi.fn(),
    shortGame: { row: '' },
}))
vi.mock('@/pages/admin/games/gezeitenlaborAudio.js', async (importOriginal) => ({
    ...await importOriginal<typeof import('@/pages/admin/games/gezeitenlaborAudio.js')>(),
    createGezeitenlaborAudio: () => ({
        shot: playShot, pop() {}, error: playError, shatter: playShatter, success: playSuccess,
        setDescent, setPaused() {}, reset() {}, dispose() {},
    }),
}))

vi.mock('@/pages/admin/games/gezeitenlaborStart.js', async (importOriginal) => {
    const game = await importOriginal<typeof import('@/pages/admin/games/gezeitenlaborStart.js')>()
    return {
        ...game,
        randomStart(previous: number) {
            if (shortGame.row && previous === -1) return { index: 0, rows: [shortGame.row], firstShotColor: 'A' }
            return game.randomStart(previous)
        },
    }
})

enableAutoUnmount(afterEach)
afterEach(() => {
    vi.useRealTimers()
    vi.restoreAllMocks()
    playShot.mockClear()
    playError.mockClear()
    playShatter.mockClear()
    playSuccess.mockClear()
    setDescent.mockClear()
    shortGame.row = ''
})

async function mountGame() {
    vi.useFakeTimers({ toFake: ['requestAnimationFrame', 'cancelAnimationFrame', 'performance'] })
    const gradient = () => ({ addColorStop() {} })
    const methods = [
        'arc', 'beginPath', 'clip', 'drawImage', 'fill', 'fillRect', 'lineTo', 'moveTo',
        'restore', 'rotate', 'save', 'scale', 'setLineDash', 'setTransform', 'stroke', 'translate', 'clearRect',
    ]
    const context = {
        ...Object.fromEntries(methods.map(method => [method, () => {}])),
        createLinearGradient: gradient,
        createRadialGradient: gradient,
    }
    vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue(context as unknown as CanvasRenderingContext2D)

    const view = mount(Gezeitenlabor, { attachTo: document.body })
    await nextTick()
    const tick = async (ms: number) => {
        vi.advanceTimersByTime(ms)
        await nextTick()
    }
    return { view, tick }
}

it('pauses only from game controls and preserves the remaining countdown until resumed or restarted', async () => {
    const { view, tick } = await mountGame()
    const board = view.get('[aria-label="Spielfeld"]')
    const pause = view.get('[aria-keyshortcuts="P"]')
    const phase = view.get('.phase')
    await tick(2100)
    expect(phase.text()).toBe('Feld sinkt in 8 s.')
    await board.trigger('keydown', { key: 'p' })
    expect(pause.text()).toBe('Fortsetzen')
    expect(view.get('.field button').text()).toBe('Pausiert')

    await board.trigger('keydown', { key: 'p', repeat: true })
    await tick(12_000)
    expect(phase.text()).toBe('Feld sinkt in 8 s.')
    expect(pause.text()).toBe('Fortsetzen')

    await pause.trigger('click')
    await tick(1000)
    expect(phase.text()).toBe('Feld sinkt in 7 s.')
    expect(view.find('.field button').exists()).toBe(false)
    expect(document.activeElement).toBe(board.element)

    const textField = document.createElement('input')
    view.element.append(textField)
    textField.focus()
    textField.dispatchEvent(new KeyboardEvent('keydown', { key: 'p', bubbles: true }))
    await nextTick()
    expect(pause.text()).toBe('Pause')

    await pause.trigger('click')
    expect(view.get('.field button').text()).toBe('Pausiert')
    await view.findAll('button').find(button => button.text() === 'Neu starten')!.trigger('click')
    expect(pause.text()).toBe('Pause')
    expect(phase.text()).toBe('Feld sinkt in 10 s.')
    await tick(1100)
    expect(phase.text()).toBe('Feld sinkt in 9 s.')
    expect(playError).not.toHaveBeenCalled()
})

it('resumes when the paused overlay is activated without firing a shot', async () => {
    const { view, tick } = await mountGame()
    const board = view.get('[aria-label="Spielfeld"]')
    await board.trigger('keydown', { key: 'p' })
    const overlay = view.get('button[aria-label="Pausiert. Spiel fortsetzen"]')
    await overlay.trigger('pointerdown')
    await overlay.trigger('pointerup')
    await overlay.trigger('click')

    expect(view.find('.field button').exists()).toBe(false)
    expect(view.get('[aria-keyshortcuts="P"]').text()).toBe('Pause')
    expect(document.activeElement).toBe(board.element)
    await tick(1100)
    expect(view.get('.phase').text()).toBe('Feld sinkt in 9 s.')
    expect(view.get('output.remaining').text()).toBe('46')
    expect(playShot).not.toHaveBeenCalled()
})

it('holds the field for three error beats, breaks it in stages, and animates the aftermath before the result', async () => {
    const { view, tick } = await mountGame()
    const status = view.get('.status')
    const count = view.get('output.remaining')
    const pause = view.get('[aria-keyshortcuts="P"]')

    await tick(103_000)
    for (let step = 0; step < 60 && !status.text().includes('untere Linie'); step++) await tick(16)
    expect(status.text()).toBe('Das Feld hat die untere Linie erreicht.')
    expect(playError).toHaveBeenCalledTimes(1)
    const beforeError = setDescent.mock.invocationCallOrder.findLastIndex(order => order < playError.mock.invocationCallOrder[0])
    expect(setDescent).toHaveBeenCalledWith(true)
    expect(setDescent.mock.calls[beforeError]).toEqual([false])
    expect(count.text()).toBe('46')
    expect(view.find('.field p').exists()).toBe(false)

    await tick(950)
    await pause.trigger('click')
    await tick(2500)
    expect(count.text()).toBe('46')
    expect(playShatter).not.toHaveBeenCalled()
    await pause.trigger('click')
    await tick(500)
    expect(count.text()).toBe('46')
    await tick(320)
    expect(Number(count.text())).toBeGreaterThan(0)
    expect(Number(count.text())).toBeLessThan(46)
    expect(playShatter).toHaveBeenCalledTimes(1)
    await tick(600)
    expect(count.text()).toBe('0')
    expect(view.find('.field p').exists()).toBe(false)
    await tick(850)
    expect(view.find('.field p').exists()).toBe(false)
    await tick(400)
    expect(view.get('.field p').text()).toBe('Spiel vorbei')
    expect(view.get('output.score').text()).toBe('0')
    expect(view.get('output.level').text()).toBe('1')
    expect(playError).toHaveBeenCalledTimes(1)

    await view.findAll('button').find(button => button.text() === 'Neu starten')!.trigger('click')
    expect(view.find('.field p').exists()).toBe(false)
    expect(count.text()).toBe('46')
    expect(playError).toHaveBeenCalledTimes(1)
})

it('keeps the points during a pausable celebration and starts the next level with the full countdown', async () => {
    shortGame.row = '.....AA.....'
    const { view, tick } = await mountGame()
    const board = view.get('[aria-label="Spielfeld"]')
    const pause = view.get('[aria-keyshortcuts="P"]')
    const level = view.get('output.level')
    const score = view.get('output.score')
    await tick(11_000)
    await board.trigger('keydown', { key: ' ' })
    await tick(660)
    expect(view.get('.field p').text()).toContain('Level 1 geräumt!')
    expect(score.text()).toBe('30')
    expect(playSuccess).toHaveBeenCalledTimes(1)
    const beforeSuccess = setDescent.mock.invocationCallOrder.findLastIndex(order => order < playSuccess.mock.invocationCallOrder[0])
    expect(setDescent).toHaveBeenCalledWith(true)
    expect(setDescent.mock.calls[beforeSuccess]).toEqual([false])

    await pause.trigger('click')
    await tick(5000)
    expect(view.get('.field button').text()).toBe('Pausiert')
    expect(level.text()).toBe('1')
    await pause.trigger('click')
    await tick(2400)
    expect(level.text()).toBe('1')
    await tick(360)
    expect(level.text()).toBe('2')
    expect(score.text()).toBe('30')
    expect(view.get('.phase').text()).toBe('Feld sinkt in 10 s.')
    expect(playSuccess).toHaveBeenCalledTimes(1)
    expect(playError).not.toHaveBeenCalled()
})

it('replaces a vanished preview color and redraws using the settled field', async () => {
    shortGame.row = '.....AA....C'
    const random = vi.spyOn(Math, 'random').mockReturnValue(0)
    const { view, tick } = await mountGame()
    const board = view.get('[aria-label="Spielfeld"]')
    const preview = view.get('.next span')
    expect(preview.text()).toBe('Aqua')
    expect(random).toHaveBeenCalledTimes(1)

    await board.trigger('keydown', { key: ' ' })
    await tick(660)
    expect(view.get('output.remaining').text()).toBe('1')
    expect(preview.text()).toBe('Koralle')
    expect(random).toHaveBeenCalledTimes(1)

    await board.trigger('keydown', { key: ' ' })
    await tick(640)
    expect(view.get('output.remaining').text()).toBe('2')
    expect(preview.text()).toBe('Koralle')
    expect(random).toHaveBeenCalledTimes(1)
})
