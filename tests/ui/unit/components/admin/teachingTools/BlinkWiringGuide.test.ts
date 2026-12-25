import { afterEach, describe, expect, it, vi } from 'vitest'
import { cleanup, fireEvent, render, screen, within } from '@testing-library/vue'
import { nextTick } from 'vue'
import BlinkWiringGuide from '@/pages/admin/teachingTools/BlinkWiringGuide.vue'

const stepButtonNames = ['0 · Pico bereitlegen', '1 · Pico einsetzen', '2 · Widerstand einsetzen', '3 · LED einsetzen', '4 · GND verbinden']
const primaryLabels = ['Nächster Aufbauschritt', 'Aufbau erneut ansehen']

function renderGuide() {
    const { container } = render(BlinkWiringGuide)
    const stepButtons = stepButtonNames.map((name) => screen.getByRole('button', { name }))

    function liveRegion() {
        const region = container.querySelector('[aria-live="polite"]')
        expect(region).not.toBeNull()
        return region as HTMLElement
    }

    function visibleParts() {
        return [1, 2, 3, 4].filter((part) => container.querySelector(`[data-part="${part}"]`) !== null)
    }

    function expectState({ active, parts, buttonLabel }: { active: number; parts: number[]; buttonLabel: string }) {
        expect(stepButtons).toHaveLength(5)
        stepButtons.forEach((button, index) => {
            if (index === active) {
                expect(button).toHaveAttribute('aria-current', 'step')
            } else {
                expect(button).not.toHaveAttribute('aria-current')
            }
        })

        expect(visibleParts()).toEqual(parts)
        const status = active === 0 ? 'Vorbereitung' : `Schritt ${active} von 4`
        expect(liveRegion().textContent).toContain(status)

        for (const label of primaryLabels) {
            if (label === buttonLabel) {
                expect(screen.getByRole('button', { name: label })).toBeInTheDocument()
            } else {
                expect(screen.queryByRole('button', { name: label })).not.toBeInTheDocument()
            }
        }

        expect(screen.getByRole('img').getAttribute('aria-label')).toContain(status)
    }

    return { container, stepButtons, liveRegion, expectState }
}

afterEach(() => {
    cleanup()
    vi.useRealTimers()
})

describe('BlinkWiringGuide', () => {
    it('starts with an empty breadboard and a separate Pico', () => {
        const { container, stepButtons, liveRegion, expectState } = renderGuide()

        expectState({ active: 0, parts: [], buttonLabel: 'Nächster Aufbauschritt' })

        const stepList = screen.getByRole('list', { name: 'Aufbauschritte' })
        expect(within(stepList).getAllByRole('button')).toHaveLength(5)
        for (const button of stepButtons) {
            expect(button.tagName).toBe('BUTTON')
            expect(button).toHaveAttribute('type', 'button')
        }

        const diagram = screen.getByRole('img')
        expect(diagram.getAttribute('aria-label')).toContain('Das Breadboard ist leer.')
        expect(diagram.getAttribute('aria-label')).toContain('Der Pico 2 liegt getrennt bereit')
        expect(screen.queryByText('220 Ω')).not.toBeInTheDocument()
        expect(screen.getByText('Noch nicht eingesteckt')).toBeInTheDocument()
        expect(screen.getByText(/Leeres Breadboard und noch nicht eingesteckter Pico 2/)).toBeInTheDocument()

        expect(liveRegion()).toHaveAttribute('aria-live', 'polite')
        expect(liveRegion().textContent).toContain('Pico bereitlegen')
        expect(liveRegion().textContent).toContain('Ziehe das USB-Kabel ab')
        expect(container.textContent).not.toContain('Widerstand nicht weglassen')
    })

    it('builds cumulatively with Nächster Aufbauschritt and keeps the same focused action button at step 4', async () => {
        const { liveRegion, expectState } = renderGuide()
        const initialDiagramLabel = screen.getByRole('img').getAttribute('aria-label')
        const primaryButton = screen.getByRole('button', { name: 'Nächster Aufbauschritt' })

        await fireEvent.click(primaryButton)
        expectState({ active: 1, parts: [1], buttonLabel: 'Nächster Aufbauschritt' })
        expect(liveRegion().textContent).toContain('C1–C20 und H1–H20')
        expect(screen.queryByText('Noch nicht eingesteckt')).not.toBeInTheDocument()
        await fireEvent.click(primaryButton)

        expectState({ active: 2, parts: [1, 2], buttonLabel: 'Nächster Aufbauschritt' })
        expect(screen.getByRole('button', { name: 'Nächster Aufbauschritt' })).toBe(primaryButton)
        expect(liveRegion().textContent).toContain('220 Ω: I20 und I24')
        expect(screen.getByRole('img').getAttribute('aria-label')).not.toBe(initialDiagramLabel)
        await fireEvent.click(primaryButton)
        expectState({ active: 3, parts: [1, 2, 3], buttonLabel: 'Nächster Aufbauschritt' })
        expect(liveRegion().textContent).toContain('Lang (+): J24 · Kurz (−): J26')

        primaryButton.focus()
        expect(document.activeElement).toBe(primaryButton)
        await fireEvent.click(primaryButton)

        expectState({ active: 4, parts: [1, 2, 3, 4], buttonLabel: 'Aufbau erneut ansehen' })
        expect(screen.getByRole('button', { name: 'Aufbau erneut ansehen' })).toBe(primaryButton)
        expect(document.activeElement).toBe(primaryButton)
        expect(liveRegion().textContent).toContain('Jumper: J18 und I26')
        expect(screen.getByRole('img').getAttribute('aria-label')).toContain('GND über J18')
    })

    it('supports free cumulative jumps and removes later parts immediately when going backwards', async () => {
        const { stepButtons, liveRegion, expectState } = renderGuide()

        await fireEvent.click(stepButtons[4])
        expectState({ active: 4, parts: [1, 2, 3, 4], buttonLabel: 'Aufbau erneut ansehen' })

        await fireEvent.click(stepButtons[2])
        expectState({ active: 2, parts: [1, 2], buttonLabel: 'Nächster Aufbauschritt' })

        await fireEvent.click(stepButtons[3])
        expectState({ active: 3, parts: [1, 2, 3], buttonLabel: 'Nächster Aufbauschritt' })

        await fireEvent.click(stepButtons[0])
        expectState({ active: 0, parts: [], buttonLabel: 'Nächster Aufbauschritt' })
        expect(liveRegion().textContent).toContain('Noch kein Bauteil einstecken')

        await fireEvent.click(stepButtons[0])
        expectState({ active: 0, parts: [], buttonLabel: 'Nächster Aufbauschritt' })
    })

    it('restarts at the empty breadboard without losing the button or focus', async () => {
        const { liveRegion, stepButtons, expectState } = renderGuide()
        const initialDiagramLabel = screen.getByRole('img').getAttribute('aria-label')
        const nextButton = screen.getByRole('button', { name: 'Nächster Aufbauschritt' })

        await fireEvent.click(stepButtons[4])
        expectState({ active: 4, parts: [1, 2, 3, 4], buttonLabel: 'Aufbau erneut ansehen' })

        const restartButton = screen.getByRole('button', { name: 'Aufbau erneut ansehen' })
        expect(restartButton).toBe(nextButton)
        restartButton.focus()

        await fireEvent.click(restartButton)

        expectState({ active: 0, parts: [], buttonLabel: 'Nächster Aufbauschritt' })
        expect(screen.getByRole('button', { name: 'Nächster Aufbauschritt' })).toBe(restartButton)
        expect(document.activeElement).toBe(restartButton)
        expect(screen.getByRole('img').getAttribute('aria-label')).toBe(initialDiagramLabel)
        expect(liveRegion().textContent).toContain('Pico bereitlegen')
    })

    it('restores controlled steps silently and emits a selected step', async () => {
        const { emitted, rerender } = render(BlinkWiringGuide, { props: { step: 3 } })
        expect(screen.getByRole('button', { name: stepButtonNames[3] })).toHaveAttribute('aria-current', 'step')

        await rerender({ step: 0 })
        expect(screen.getByRole('button', { name: stepButtonNames[0] })).toHaveAttribute('aria-current', 'step')
        expect(emitted('update:step')).toBeUndefined()

        await fireEvent.click(screen.getByRole('button', { name: stepButtonNames[4] }))
        expect(screen.getByRole('button', { name: stepButtonNames[4] })).toHaveAttribute('aria-current', 'step')
        expect(emitted('update:step')).toEqual([[4]])
    })

    it('never autoplays and settles rapid clicks immediately without delayed state changes', async () => {
        vi.useFakeTimers()
        const { stepButtons, expectState } = renderGuide()

        vi.advanceTimersByTime(10000)
        expectState({ active: 0, parts: [], buttonLabel: 'Nächster Aufbauschritt' })

        const nextButton = screen.getByRole('button', { name: 'Nächster Aufbauschritt' })
        await Promise.all([fireEvent.click(nextButton), fireEvent.click(nextButton)])
        expectState({ active: 2, parts: [1, 2], buttonLabel: 'Nächster Aufbauschritt' })

        await Promise.all([fireEvent.click(stepButtons[0]), fireEvent.click(stepButtons[1])])
        await nextTick()
        expectState({ active: 1, parts: [1], buttonLabel: 'Nächster Aufbauschritt' })

        vi.advanceTimersByTime(5000)
        await nextTick()
        expectState({ active: 1, parts: [1], buttonLabel: 'Nächster Aufbauschritt' })
    })
})
