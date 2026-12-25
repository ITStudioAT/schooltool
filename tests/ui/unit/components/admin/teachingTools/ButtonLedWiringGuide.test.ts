import { afterEach, describe, expect, it, vi } from 'vitest'
import { cleanup, fireEvent, render, screen, within } from '@testing-library/vue'
import { nextTick } from 'vue'
import ButtonLedWiringGuide from '@/pages/admin/teachingTools/ButtonLedWiringGuide.vue'

const stepButtonNames = [
    '0 · Pico 2 bereitlegen',
    '1 · Pico 2 einsetzen',
    '2 · Taster einsetzen',
    '3 · GP13 + Serienwiderstand',
    '4 · Rote Leitung + Pull-up',
    '5 · GND und Kontrolle',
    '6 · LED testen',
]
const stepTitles = [
    'Pico 2 bereitlegen',
    'Pico 2 einsetzen',
    'Taster einsetzen',
    'GP13 + Serienwiderstand',
    'Rote Leitung + Pull-up',
    'GND und Kontrolle',
    'LED testen',
]
const lastStep = 6
const initialViewBoxValue = '0 0 794 378'
const nextLabel = 'Nächster Aufbauschritt'
const restartLabel = 'Aufbau neu starten'
const quickLabel = 'Fertigen Aufbau ansehen'
const overlayName = 'Taster in der Zeichnung'

const expectedHoles: Record<string, [string, string]> = {
    B5: ['146', '95'],
    B29: ['602', '95'],
    D29: ['602', '129'],
    D32: ['659', '129'],
    I17: ['374', '246'],
    I29: ['602', '246'],
    J29: ['602', '274'],
    J32: ['659', '274'],
    J18: ['393', '274'],
    J34: ['697', '274'],
}

function renderGuide(props: Record<string, unknown> = {}) {
    const { container, emitted, rerender } = render(ButtonLedWiringGuide, { props })
    const stepButtons = stepButtonNames.map(name => screen.getByRole('button', { name }))
    const primaryButton = container.querySelector('.wiring-primary') as HTMLButtonElement
    expect(primaryButton).not.toBeNull()

    function liveRegion() {
        const region = container.querySelector('[aria-live="polite"]')
        expect(region).not.toBeNull()
        return region as HTMLElement
    }

    function svg() {
        return screen.getByRole('img')
    }

    function endpointsPanel() {
        const panel = container.querySelector('.wiring-endpoints')
        expect(panel).not.toBeNull()
        return panel as HTMLElement
    }

    function diagramLabel() {
        return svg().getAttribute('aria-label') ?? ''
    }

    function viewBox() {
        return svg().getAttribute('viewBox')
    }

    function overlayButton() {
        return screen.getByRole('button', { name: overlayName })
    }

    function queryOverlayButton() {
        return screen.queryByRole('button', { name: overlayName })
    }

    function expectActiveStep(active: number) {
        stepButtons.forEach((button, index) => {
            if (index === active) {
                expect(button).toHaveAttribute('aria-current', 'step')
            } else {
                expect(button).not.toHaveAttribute('aria-current')
            }
        })

        expect(screen.getByRole('heading', { level: 3 })).toHaveTextContent(stepTitles[active])
        expect(liveRegion().textContent).toContain(active === 0 ? 'Vorbereitung' : `Schritt ${active} von ${lastStep}`)
        expect(screen.getByRole('button', { name: active === lastStep ? restartLabel : nextLabel })).toBe(primaryButton)
    }

    function expectPlugAt(endpoint: string, cx: string, cy: string) {
        const plug = container.querySelector(`[data-endpoint="${endpoint}"]`)
        expect(plug).not.toBeNull()
        expect(plug!.tagName).toBe('circle')
        expect(plug).toHaveAttribute('cx', cx)
        expect(plug).toHaveAttribute('cy', cy)
        expect(Number(plug!.getAttribute('r'))).toBeGreaterThanOrEqual(4.5)
        expect(plug).not.toHaveAttribute('fill', 'none')
    }

    function expectMountedPicoPads() {
        const expectedColumns = Array.from({ length: 20 }, (_, index) => String(70 + 19 * index))

        for (const [row, cy] of [['C', '112'], ['H', '226']] as const) {
            const pads = Array.from(container.querySelectorAll(`[data-pico-pads="${row}"] > circle`))
            expect(pads).toHaveLength(20)
            pads.forEach((pad, index) => {
                expect(pad).toHaveAttribute('cx', expectedColumns[index])
                expect(pad).toHaveAttribute('cy', cy)
                expect(pad).toHaveAttribute('fill', '#dbba6a')
                expect(Number(pad.getAttribute('r'))).toBeGreaterThanOrEqual(5)
            })
        }
    }

    function groupEndpoints(selector: string) {
        const group = container.querySelector(selector)
        expect(group).not.toBeNull()
        return Array.from(group!.querySelectorAll('[data-endpoint]')).map(circle => circle.getAttribute('data-endpoint'))
    }

    function expectFullWiringAtExactHoles() {
        const jumperKinds = Array.from(container.querySelectorAll('[data-jumper]'))
            .map(group => group.getAttribute('data-jumper'))
            .sort()
        const resistorKinds = Array.from(container.querySelectorAll('[data-resistor]'))
            .map(group => group.getAttribute('data-resistor'))
            .sort()

        expect(jumperKinds).toEqual(['gnd', 'gp13', 'power'])
        expect(resistorKinds).toEqual(['pullup', 'series'])
        expect(container.querySelectorAll('[data-endpoint]')).toHaveLength(10)

        for (const [endpoint, [cx, cy]] of Object.entries(expectedHoles)) {
            expectPlugAt(endpoint, cx, cy)
        }

        expect(groupEndpoints('[data-jumper="power"]')).toEqual(['B5', 'B29'])
        expect(groupEndpoints('[data-jumper="gp13"]')).toEqual(['I17', 'I29'])
        expect(groupEndpoints('[data-jumper="gnd"]')).toEqual(['J18', 'J34'])
        expect(groupEndpoints('[data-resistor="pullup"]')).toEqual(['D29', 'D32'])
        expect(groupEndpoints('[data-resistor="series"]')).toEqual(['J29', 'J32'])

        expect(container.querySelector('[data-jumper="power"] path')).toHaveAttribute(
            'd',
            'M146 95C146 89 151 86.5 158 86.5H590C597 86.5 602 89 602 95',
        )
        expect(container.querySelector('[data-jumper="gp13"] path')).toHaveAttribute(
            'd',
            'M374 246C374 253 380 260 390 260H586C596 260 602 253 602 246',
        )
        expect(container.querySelector('[data-jumper="gnd"] path')).toHaveAttribute(
            'd',
            'M393 274C393 285 399 287 409 287H681C691 287 697 285 697 274',
        )
        expect(container.querySelector('[data-resistor="pullup"] [data-leads]')).toHaveAttribute('d', 'M602 129H659')
        expect(container.querySelector('[data-resistor="series"] [data-leads]')).toHaveAttribute('d', 'M602 274H659')

        for (const selector of ['[data-resistor="pullup"]', '[data-resistor="series"]']) {
            const body = container.querySelector(`${selector} [data-resistor-body]`)!
            expect(body).toHaveAttribute('width', '36')
            expect(body).toHaveAttribute('height', '11')
            const bodyX = Number(body.getAttribute('x'))
            const bands = Array.from(container.querySelectorAll(`${selector} [data-band]`))
            expect(bands).toHaveLength(5)
            expect(bands.map(band => band.getAttribute('stroke'))).toEqual([
                '#815338', '#252b32', '#252b32', '#bf493d', '#815338',
            ])
            expect(bands.map(band => Number(band.getAttribute('x1')))).toEqual([7, 13, 19, 25, 31].map(offset => bodyX + offset))
        }

        for (const label of ['B5 → B29', 'D29 → D32', 'I17 → I29', 'J29 → J32', 'J18 → J34']) {
            expect(within(svg()).getByText(label)).toBeInTheDocument()
            expect(within(endpointsPanel()).getByText(label)).toBeInTheDocument()
            expect(svg().textContent).toContain(label.replaceAll(' ', ''))
        }
        expect(within(svg()).getAllByText('10 kΩ')).toHaveLength(2)
        expect(endpointsPanel().querySelectorAll('[data-connection]')).toHaveLength(5)
    }

    function expectLabelsAndBodiesClearOfTerminals() {
        const rectOf = (element: Element) => {
            const x = Number(element.getAttribute('x'))
            const y = Number(element.getAttribute('y'))
            const width = Number(element.getAttribute('width'))
            const height = Number(element.getAttribute('height'))
            return { left: x, top: y, right: x + width, bottom: y + height }
        }
        const overlaps = (a: ReturnType<typeof rectOf>, b: ReturnType<typeof rectOf>) =>
            a.left < b.right && a.right > b.left && a.top < b.bottom && a.bottom > b.top
        const circleClearOfRect = (circle: { cx: number, cy: number, r: number }, rect: ReturnType<typeof rectOf>) => {
            const closestX = Math.max(rect.left, Math.min(circle.cx, rect.right))
            const closestY = Math.max(rect.top, Math.min(circle.cy, rect.bottom))
            return (circle.cx - closestX) ** 2 + (circle.cy - closestY) ** 2 > circle.r ** 2
        }

        const badges = Array.from(container.querySelectorAll('[data-badge]')).map(rectOf)
        const bodies = Array.from(container.querySelectorAll('[data-resistor-body]')).map(rectOf)
        const housing = rectOf(container.querySelector('[data-button-housing]')!)
        const endpointCircles = Array.from(container.querySelectorAll('[data-endpoint]')).map(circle => ({
            cx: Number(circle.getAttribute('cx')),
            cy: Number(circle.getAttribute('cy')),
            r: Number(circle.getAttribute('r')),
        }))
        const legCircles = Array.from(container.querySelectorAll('[data-leg]')).map(circle => ({
            cx: Number(circle.getAttribute('cx')),
            cy: Number(circle.getAttribute('cy')),
            r: Number(circle.getAttribute('r')),
        }))

        // Used Pico target pads C5 (3V3), H17 (GP13) and H18 (GND) must stay visible and uncovered.
        const usedPads = [
            container.querySelectorAll('[data-pico-pads="C"] > circle')[4],
            container.querySelectorAll('[data-pico-pads="H"] > circle')[16],
            container.querySelectorAll('[data-pico-pads="H"] > circle')[17],
        ].map(pad => ({
            cx: Number(pad.getAttribute('cx')),
            cy: Number(pad.getAttribute('cy')),
            r: Number(pad.getAttribute('r')),
        }))

        for (let index = 0; index < badges.length; index++) {
            for (let other = index + 1; other < badges.length; other++) {
                expect(overlaps(badges[index], badges[other])).toBe(false)
            }
            for (const body of bodies) {
                expect(overlaps(badges[index], body)).toBe(false)
            }
            expect(overlaps(badges[index], housing)).toBe(false)
            for (const circle of [...endpointCircles, ...legCircles, ...usedPads]) {
                expect(circleClearOfRect(circle, badges[index])).toBe(true)
            }
        }

        for (const body of bodies) {
            expect(overlaps(body, housing)).toBe(false)
            for (const circle of [...endpointCircles, ...legCircles]) {
                expect(circleClearOfRect(circle, body)).toBe(true)
            }
        }

        const pairCards = Array.from(container.querySelectorAll('[data-pair-card]')).map(rectOf)
        expect(pairCards).toHaveLength(2)
        for (let index = 0; index < pairCards.length; index++) {
            expect(overlaps(pairCards[index], housing)).toBe(false)
            for (let other = index + 1; other < pairCards.length; other++) {
                expect(overlaps(pairCards[index], pairCards[other])).toBe(false)
            }
            for (const rect of [...badges, ...bodies]) {
                expect(overlaps(pairCards[index], rect)).toBe(false)
            }
            for (const circle of [...endpointCircles, ...legCircles]) {
                expect(circleClearOfRect(circle, pairCards[index])).toBe(true)
            }
        }

        // Every badge, body and callout card stays inside the 794 × 378 viewBox.
        for (const element of container.querySelectorAll('[data-badge], [data-resistor-body], [data-button-housing], [data-pair-card]')) {
            const rect = rectOf(element)
            expect(rect.left).toBeGreaterThanOrEqual(0)
            expect(rect.top).toBeGreaterThanOrEqual(0)
            expect(rect.right).toBeLessThanOrEqual(794)
            expect(rect.bottom).toBeLessThanOrEqual(378)
        }
    }

    function expectNoUsbCable() {
        expect(container.querySelector('[data-usb-cable]')).toBeNull()
    }

    function expectNoOverlayButton() {
        expect(queryOverlayButton()).toBeNull()
    }

    return {
        container,
        emitted,
        rerender,
        stepButtons,
        primaryButton,
        liveRegion,
        svg,
        endpointsPanel,
        diagramLabel,
        viewBox,
        overlayButton,
        queryOverlayButton,
        expectActiveStep,
        expectPlugAt,
        expectMountedPicoPads,
        expectFullWiringAtExactHoles,
        expectLabelsAndBodiesClearOfTerminals,
        expectNoUsbCable,
        expectNoOverlayButton,
    }
}

afterEach(() => {
    cleanup()
    vi.useRealTimers()
})

describe('ButtonLedWiringGuide', () => {
    it('starts with USB unplugged and a separate Pico 2 without external LED or resistor', () => {
        const {
            container,
            stepButtons,
            svg,
            liveRegion,
            diagramLabel,
            viewBox,
            expectActiveStep,
            expectNoUsbCable,
            expectNoOverlayButton,
        } = renderGuide()

        expectActiveStep(0)
        expect(viewBox()).toBe(initialViewBoxValue)
        const stepList = screen.getByRole('list', { name: 'Aufbauschritte' })
        expect(within(stepList).getAllByRole('button')).toHaveLength(7)
        for (const button of stepButtons) {
            expect(button.tagName).toBe('BUTTON')
            expect(button).toHaveAttribute('type', 'button')
            expect(button).not.toHaveAttribute('tabindex')
        }

        expect(liveRegion().textContent).toContain('Noch nichts eingesteckt')
        expect(liveRegion().textContent).toContain('USB abgezogen')
        expect(liveRegion().textContent).toContain('eingebaute LED')
        expect(diagramLabel()).toContain('Das Breadboard ist leer')
        expect(diagramLabel()).toContain('USB-Buchse zeigt nach links')
        expect(screen.getByText('Noch nicht eingesteckt')).toBeInTheDocument()

        // Physical breadboard geometry: 36 columns on the unchanged x = 70 + 19 * (n - 1) grid, extended rails and board.
        const boardRect = svg().querySelector('rect')!
        expect(boardRect).toHaveAttribute('x', '40')
        expect(boardRect).toHaveAttribute('y', '46')
        expect(boardRect).toHaveAttribute('width', '730')
        expect(boardRect).toHaveAttribute('height', '266')
        expect(boardRect).toHaveAttribute('fill', '#edf1f0')
        expect(container.querySelectorAll('[data-breadboard-holes] circle[fill="#566568"]')).toHaveLength(360)
        expect(container.querySelector('[data-power-rails]')).not.toBeNull()
        for (const railPath of container.querySelectorAll('[data-power-rails] > path')) {
            expect(railPath.getAttribute('d')).toContain('H738')
        }
        expect(container.querySelector('.wiring-caption')?.textContent).toContain('36 Spalten')

        for (const [column, x] of [
            ['17', '374'], ['18', '393'], ['20', '431'], ['29', '602'], ['32', '659'], ['34', '697'], ['36', '735'],
        ]) {
            const label = container.querySelector(`[data-column="${column}"]`)
            expect(label).toHaveTextContent(column)
            expect(label).toHaveAttribute('x', x)
        }
        for (const removedLabel of ['21', '24', '26', '30']) {
            expect(container.querySelector(`[data-column="${removedLabel}"]`)).toBeNull()
        }
        // Column 36 holes sit on the exact grid (x = 735) for all rows A–J.
        const column36Holes = Array.from(container.querySelectorAll('[data-breadboard-holes] circle[fill="#566568"]'))
            .filter(hole => hole.getAttribute('cx') === '735')
        expect(column36Holes.map(hole => hole.getAttribute('cy'))).toEqual(['78', '95', '112', '129', '146', '192', '209', '226', '246', '274'])

        // Loose Pico 2: dark green PCB, silver USB socket on the left and 20 visible gold pads per row.
        const loosePico = container.querySelector('[data-loose-pico]') as HTMLElement
        expect(loosePico).not.toBeNull()
        expect(loosePico.querySelector('rect[fill="#155640"]')).not.toBeNull()
        const looseUsbSocket = loosePico.querySelector('rect[fill="#b8c5c6"]') as SVGRectElement
        expect(looseUsbSocket).not.toBeNull()
        expect(Number(looseUsbSocket.getAttribute('x'))).toBeLessThan(62)

        const topPads = Array.from(container.querySelectorAll('[data-loose-pico-pads="top"] > circle'))
        const bottomPads = Array.from(container.querySelectorAll('[data-loose-pico-pads="bottom"] > circle'))
        expect(topPads).toHaveLength(20)
        expect(bottomPads).toHaveLength(20)
        for (const pad of [...topPads, ...bottomPads]) {
            expect(pad).toHaveAttribute('fill', '#dbba6a')
            expect(Number(pad.getAttribute('r'))).toBeGreaterThanOrEqual(3)
        }

        expect(container.querySelector('[data-diagram-pico]')).toBeNull()
        expect(container.querySelector('[data-part="button"]')).toBeNull()
        expect(container.querySelectorAll('[data-jumper]')).toHaveLength(0)
        expect(container.querySelectorAll('[data-resistor]')).toHaveLength(0)
        expect(container.querySelectorAll('[data-endpoint]')).toHaveLength(0)
        expect(container.querySelector('[data-external-led]')).toBeNull()
        expectNoUsbCable()
        expectNoOverlayButton()

        expect(screen.queryByText('Paar 1')).not.toBeInTheDocument()
        expect(screen.queryByText('I17 → I29')).not.toBeInTheDocument()
        expect(screen.queryByText('J18 → J34')).not.toBeInTheDocument()
        expect(screen.queryByRole('button', { name: 'Gedrückt' })).not.toBeInTheDocument()
        expect(container.textContent).not.toContain('I17 → I24')
        expect(container.textContent).not.toContain('I17→I24')
        expect(container.textContent).not.toMatch(/220\s*Ω/)
        expect(container.querySelector('pre')).toBeNull()

        const quickAction = screen.getByRole('button', { name: quickLabel })
        expect(quickAction.tagName).toBe('BUTTON')
        expect(quickAction).toHaveAttribute('type', 'button')
        expect(quickAction).not.toHaveAttribute('tabindex')
    })

    it('builds progressively through steps 1–6 with exact coordinates, stable SVG size and primary focus', async () => {
        const {
            container,
            primaryButton,
            liveRegion,
            svg,
            endpointsPanel,
            diagramLabel,
            viewBox,
            expectActiveStep,
            expectPlugAt,
            expectMountedPicoPads,
            overlayButton,
            expectFullWiringAtExactHoles,
            expectLabelsAndBodiesClearOfTerminals,
            expectNoUsbCable,
            expectNoOverlayButton,
        } = renderGuide()
        expect(viewBox()).toBe(initialViewBoxValue)
        const initialDiagramLabel = diagramLabel()

        await fireEvent.click(primaryButton)
        expectActiveStep(1)
        expect(liveRegion().textContent).toContain('C1–C20 und H1–H20')
        expect(liveRegion().textContent).toContain('physischer Pin 17')
        expect(liveRegion().textContent).toContain('H17')
        expect(liveRegion().textContent).toContain('physischer Pin 18')
        expect(liveRegion().textContent).toContain('H18')
        expect(liveRegion().textContent).toContain('3V3')
        expect(liveRegion().textContent).toContain('Pin 36')
        expect(liveRegion().textContent).toContain('GP15')
        expect(within(svg()).getByText('Pin 17')).toBeInTheDocument()
        expect(within(svg()).getByText('Pin 18')).toBeInTheDocument()
        expect(within(svg()).getByText('Pin 36')).toBeInTheDocument()
        expect(within(svg()).getByText('3V3')).toBeInTheDocument()
        expect(within(svg()).getByText('C5')).toBeInTheDocument()
        expect(screen.queryByText('Noch nicht eingesteckt')).not.toBeInTheDocument()
        expect(screen.queryByText('Paar 1')).not.toBeInTheDocument()
        expectMountedPicoPads()
        expectNoUsbCable()
        expectNoOverlayButton()
        expect(container.querySelectorAll('[data-jumper]')).toHaveLength(0)
        expect(container.querySelectorAll('[data-resistor]')).toHaveLength(0)

        // USB socket on the left of the dark green PCB, onboard LED below longitudinal center next to it.
        const picoGroup = container.querySelector('[data-diagram-pico]') as SVGGElement
        expect(picoGroup.querySelector('rect[width="386"][fill="#155640"]')).not.toBeNull()
        const mountedUsbSocket = picoGroup.querySelector('[data-usb-socket] rect') as SVGRectElement
        expect(Number(mountedUsbSocket.getAttribute('x'))).toBe(32)
        expect(Number(mountedUsbSocket.getAttribute('x'))).toBeLessThan(62)
        const led = picoGroup.querySelector('[data-board-led]') as SVGCircleElement
        expect(led).toHaveAttribute('cx', '106')
        expect(led).toHaveAttribute('cy', '196')
        expect(Number(led.getAttribute('cy'))).toBeGreaterThan(170.5)
        expect(Number(led.getAttribute('cy'))).toBeLessThan(226)
        expect(viewBox()).toBe(initialViewBoxValue)

        await fireEvent.click(primaryButton)
        expectActiveStep(2)
        expect(liveRegion().textContent).toContain('E32/F32 und E34/F34')
        expect(liveRegion().textContent).toContain('Durchgangsprüfer')
        expect(liveRegion().textContent).toContain('passe die Spalten an deinen Taster an')
        expect(screen.getByText('Paar 1')).toBeInTheDocument()
        expect(screen.getByText('Paar 2')).toBeInTheDocument()
        expect(within(svg()).getByText('E32/F32')).toBeInTheDocument()
        expect(within(svg()).getByText('E34/F34')).toBeInTheDocument()
        expect(container.textContent).toContain('Spalte 32 = Paar 1 (E32/F32) · Spalte 34 = Paar 2 (E34/F34)')
        expect(screen.queryAllByText('I17 → I29')).toHaveLength(0)
        expect(screen.queryAllByText('J18 → J34')).toHaveLength(0)

        for (const [leg, cx, cy] of [
            ['E32', '659', '146'],
            ['F32', '659', '192'],
            ['E34', '697', '146'],
            ['F34', '697', '192'],
        ]) {
            const legElement = container.querySelector(`[data-leg="${leg}"]`)
            expect(legElement).toHaveAttribute('cx', cx)
            expect(legElement).toHaveAttribute('cy', cy)
        }
        const buttonHousing = container.querySelector('[data-button-housing]')!
        expect(buttonHousing).toHaveAttribute('x', '647')
        expect(buttonHousing).toHaveAttribute('y', '136')
        expect(buttonHousing).toHaveAttribute('width', '62')
        expect(buttonHousing).toHaveAttribute('height', '66')
        expect(diagramLabel()).toContain('E32, F32, E34 und F34')
        expect(diagramLabel()).not.toContain('E24')
        expectLabelsAndBodiesClearOfTerminals()
        expectMountedPicoPads()
        expect(container.querySelectorAll('[data-jumper]')).toHaveLength(0)
        expect(container.querySelectorAll('[data-resistor]')).toHaveLength(0)
        expect(viewBox()).toBe(initialViewBoxValue)

        // Step 3: petrol jumper I17 -> I29 plus series resistor 7-8 (J29 -> J32) only.
        await fireEvent.click(primaryButton)
        expectActiveStep(3)
        expect(liveRegion().textContent).toContain('Petrol: I17 → I29')
        expect(liveRegion().textContent).toContain('Serienwiderstand 7–8 (10 kΩ): J29 → J32')
        expect(liveRegion().textContent).toContain('nicht direkt mit einem Jumper am Taster')
        expect(liveRegion().textContent).toContain('Spalte 20')
        expect(within(svg()).getByText('I17 → I29')).toBeInTheDocument()
        expect(within(svg()).getByText('J29 → J32')).toBeInTheDocument()
        expect(within(svg()).getAllByText('10 kΩ')).toHaveLength(1)
        expect(within(svg()).queryByText('J18 → J34')).not.toBeInTheDocument()
        expect(within(svg()).queryByText('B5 → B29')).not.toBeInTheDocument()
        expect(within(svg()).queryByText('D29 → D32')).not.toBeInTheDocument()
        expect(within(endpointsPanel()).getByText('I17 → I29')).toBeInTheDocument()
        expect(within(endpointsPanel()).getByText('J29 → J32')).toBeInTheDocument()
        expect(endpointsPanel().querySelectorAll('[data-connection]')).toHaveLength(2)
        expect(container.querySelectorAll('[data-jumper]')).toHaveLength(1)
        expect(container.querySelectorAll('[data-resistor]')).toHaveLength(1)
        expect(container.querySelectorAll('[data-endpoint]')).toHaveLength(4)
        expectPlugAt('I17', '374', '246')
        expectPlugAt('I29', '602', '246')
        expectPlugAt('J29', '602', '274')
        expectPlugAt('J32', '659', '274')
        for (const absent of ['B5', 'B29', 'D29', 'D32', 'J18', 'J34', 'B21', 'D21', 'I21', 'J21', 'D24', 'J24']) {
            expect(container.querySelector(`[data-endpoint="${absent}"]`)).toBeNull()
        }
        expect(container.querySelector('[data-column="32"]')).toHaveAttribute('fill', '#006b70')
        expectLabelsAndBodiesClearOfTerminals()
        expectNoUsbCable()
        expectNoOverlayButton()
        expect(container.textContent).not.toContain('I17 → I24')
        expect(viewBox()).toBe(initialViewBoxValue)

        // Step 4: red 3V3 wire B5 -> B29 and pull-up 5-6 (D29 -> D32) added; GND still missing, USB unplugged.
        primaryButton.focus()
        expect(document.activeElement).toBe(primaryButton)
        await fireEvent.click(primaryButton)

        expectActiveStep(4)
        expect(container.querySelectorAll('[data-jumper]')).toHaveLength(2)
        expect(container.querySelectorAll('[data-resistor]')).toHaveLength(2)
        expect(container.querySelectorAll('[data-endpoint]')).toHaveLength(8)
        expectPlugAt('B5', '146', '95')
        expectPlugAt('B29', '602', '95')
        expectPlugAt('D29', '602', '129')
        expectPlugAt('D32', '659', '129')
        expectPlugAt('I17', '374', '246')
        expectPlugAt('I29', '602', '246')
        expectPlugAt('J29', '602', '274')
        expectPlugAt('J32', '659', '274')
        expect(container.querySelector('[data-endpoint="J18"]')).toBeNull()
        expect(container.querySelector('[data-endpoint="J34"]')).toBeNull()
        expect(container.querySelector('[data-jumper="gnd"]')).toBeNull()
        expect(within(svg()).getByText('B5 → B29')).toBeInTheDocument()
        expect(within(svg()).getByText('D29 → D32')).toBeInTheDocument()
        expect(within(svg()).queryByText('J18 → J34')).not.toBeInTheDocument()
        expect(endpointsPanel().querySelectorAll('[data-connection]')).toHaveLength(4)
        expectNoUsbCable()
        expect(endpointsPanel().textContent).toContain('USB: abgezogen')
        expect(liveRegion().textContent).toContain('externe Pull-up 5–6')
        expect(liveRegion().textContent).toContain('HIGH')
        expect(liveRegion().textContent).toContain('kein nennenswerter Strom')
        expect(diagramLabel()).toContain('abgezogen')
        expect(diagramLabel()).not.toBe(initialDiagramLabel)
        expect(screen.queryByRole('button', { name: 'Gedrückt' })).not.toBeInTheDocument()
        expectNoOverlayButton()
        expectMountedPicoPads()
        expectLabelsAndBodiesClearOfTerminals()
        expect(viewBox()).toBe(initialViewBoxValue)
        expect(document.activeElement).toBe(primaryButton)

        // Step 5: complete powerless build with concise 3-point checklist, black GND J18 -> J34, USB unplugged.
        await fireEvent.click(primaryButton)
        expectActiveStep(5)
        expect(document.activeElement).toBe(primaryButton)
        expectFullWiringAtExactHoles()
        expectLabelsAndBodiesClearOfTerminals()
        expectNoUsbCable()
        expectNoOverlayButton()
        expect(endpointsPanel().textContent).toContain('USB: abgezogen')
        expect(endpointsPanel().querySelectorAll('[data-connection]')).toHaveLength(5)

        const checklist = liveRegion().querySelector('ul.wiring-checklist')!
        expect(checklist).not.toBeNull()
        const items = within(checklist as HTMLElement).getAllByRole('listitem')
        expect(items).toHaveLength(3)
        expect(items[0].textContent).toContain('Schwarz: J18 → J34')
        expect(items[0].textContent).toMatch(/unter den anderen Kabeln/)
        expect(items[1].textContent).toContain('Drei Jumper')
        expect(items[1].textContent).toMatch(/beide .*Widerstände/)
        expect(items[1].textContent).toMatch(/Verbindungsliste daneben/)
        expect(items[2].textContent).toContain('USB abgezogen lassen')
        expect(items[2]).toHaveClass('wiring-checklist-usb')

        // No HIGH/LOW or pull-up theory and no copied wiring list in the step 5 box.
        expect(liveRegion().textContent).not.toContain('HIGH')
        expect(liveRegion().textContent).not.toContain('LOW')
        expect(liveRegion().textContent).not.toContain('Pull-up')
        for (const otherWire of ['B5', 'B29', 'D29', 'D32', 'I17', 'I29', 'J29', 'J32']) {
            expect(liveRegion().textContent).not.toContain(otherWire)
        }
        expect(liveRegion().querySelector('p.wiring-note')).toBeNull()
        expect(container.textContent).not.toContain('interne Pull')
        expect(screen.queryByRole('button', { name: 'Gedrückt' })).not.toBeInTheDocument()
        expect(container.querySelector('[data-board-led]')).toHaveAttribute('data-board-led', 'aus')
        expectMountedPicoPads()
        expect(viewBox()).toBe(initialViewBoxValue)

        // Step 6: USB data cable visibly plugged into the left socket, full circuit unchanged, overlay and sim available.
        await fireEvent.click(primaryButton)
        expectActiveStep(6)
        expect(document.activeElement).toBe(primaryButton)
        expectFullWiringAtExactHoles()
        expectLabelsAndBodiesClearOfTerminals()
        expect(overlayButton()).toBeInTheDocument()
        expect(liveRegion().querySelector('.wiring-checklist')).toBeNull()

        const usbCable = container.querySelector('[data-usb-cable="connected"]')
        expect(usbCable).not.toBeNull()
        const usbGrip = usbCable!.querySelector('rect[fill="#293740"]') as SVGRectElement
        expect(usbGrip).not.toBeNull()
        expect(Number(usbGrip.getAttribute('x'))).toBeLessThan(32)
        expect(liveRegion().textContent).toContain('Thonny')
        expect(liveRegion().textContent).toContain('Unter „Programmierung“ findest du den Code für Thonny.')
        expect(liveRegion().textContent).toContain('USB-Datenkabel')
        expect(liveRegion().textContent).toContain('eingebaute LED')
        expect(viewBox()).toBe(initialViewBoxValue)
    })

    it('shows the exact full circuit without direct GP13-to-button jumper, column 20 plugs or external LED', () => {
        const {
            container,
            svg,
            liveRegion,
            expectFullWiringAtExactHoles,
            expectLabelsAndBodiesClearOfTerminals,
            expectNoUsbCable,
        } = renderGuide({ step: 5 })

        expectFullWiringAtExactHoles()
        expectLabelsAndBodiesClearOfTerminals()
        expectNoUsbCable()

        // Every connection group touches only its own specified holes; GP13 never goes straight to a button leg hole.
        const allEndpoints = Array.from(container.querySelectorAll('[data-endpoint]'))
            .map(circle => circle.getAttribute('data-endpoint'))
            .sort()
        expect(allEndpoints).toEqual(Object.keys(expectedHoles).sort())
        for (const absentEndpoint of ['H17', 'E32', 'F32', 'E34', 'F34', 'C5', 'B21', 'D21', 'I21', 'J21', 'D24', 'J24', 'D26', 'J26']) {
            expect(container.querySelector(`[data-endpoint="${absentEndpoint}"]`)).toBeNull()
        }

        // Columns 20 (GP15 at H20, x = 431) and 21 (unused intermediate column, x = 450) have no plugs or strip highlights.
        for (const plug of container.querySelectorAll('[data-endpoint]')) {
            expect(plug.getAttribute('cx')).not.toBe('431')
            expect(plug.getAttribute('cx')).not.toBe('450')
        }
        const highlights = Array.from(svg().querySelectorAll('[class^="strip-highlight--"]')).map(path => path.getAttribute('d'))
        expect(highlights.length).toBeGreaterThan(0)
        for (const d of highlights) {
            expect(d).toMatch(/^M\d+ (?:78V146|192V274)$/)
            expect(d).not.toContain('M431 ')
            expect(d).not.toContain('M450 ')
        }

        // New intermediate column 29 (x = 602): upper and lower strips stay separate across the center trench (y = 154..184).
        for (const path of svg().querySelectorAll('path')) {
            const d = path.getAttribute('d') ?? ''
            expect(d).not.toMatch(/M602 (?:78|95|112|129|146)[^H]*V(?:192|246|274)/)
        }
        expect(container.querySelector('[data-column="29"]')).toHaveTextContent('29')
        expect(container.querySelector('[data-column="36"]')).toHaveTextContent('36')
        expect(container.querySelector('[data-column="36"]')).toHaveAttribute('x', '735')

        expect(container.querySelectorAll('[data-board-led]')).toHaveLength(1)
        expect(container.querySelector('[data-external-led]')).toBeNull()
        expect(container.textContent).not.toContain('I17 → I24')
        expect(container.textContent).not.toContain('I17→I24')
        expect(container.textContent).not.toContain('D24')
        expect(container.textContent).not.toContain('J24')
        expect(container.textContent).not.toContain('D21')
        expect(container.textContent).not.toContain('J21')
        expect(container.textContent).not.toContain('B21')
        expect(liveRegion().textContent).not.toMatch(/nennenswerter Strom fließt durch (?:den )?(?:GP13|7–8)/i)
    })

    it('runs LED test only at step 6 as a preview with released and pressed states in text and SVG', async () => {
        const {
            stepButtons, viewBox, diagramLabel, container, expectActiveStep, expectNoUsbCable, expectNoOverlayButton, overlayButton,
        } = renderGuide()
        const initialViewBox = viewBox()

        await fireEvent.click(stepButtons[5])
        expectActiveStep(5)
        expect(screen.queryByRole('button', { name: 'Gedrückt' })).not.toBeInTheDocument()
        expectNoOverlayButton()
        expectNoUsbCable()

        await fireEvent.click(stepButtons[6])
        expectActiveStep(6)
        expect(container.querySelector('[data-usb-cable="connected"]')).not.toBeNull()
        expect(screen.getByText(/Nur Vorschau am Bildschirm/)).toBeInTheDocument()
        expect(screen.getByText(/kein Zugriff auf die echte Hardware/)).toBeInTheDocument()
        expect(screen.getByText(/im Bild drücken und halten/)).toBeInTheDocument()

        const overlay = overlayButton()
        expect(overlay.tagName).toBe('BUTTON')
        expect(overlay).toHaveAttribute('type', 'button')
        expect(overlay).not.toHaveAttribute('tabindex')
        const housing = container.querySelector('[data-button-housing]')!
        const housingCenterX = Number(housing.getAttribute('x')) + Number(housing.getAttribute('width')) / 2
        expect(housingCenterX).toBe(678)
        expect(parseFloat(overlay.style.left)).toBeCloseTo((housingCenterX / 794) * 100, 6)
        expect(parseFloat(overlay.style.top)).toBeCloseTo((169 / 378) * 100, 6)
        expect(overlay.style.minWidth).toBe('44px')
        expect(overlay.style.minHeight).toBe('44px')
        expect(overlay.style.transform).toBe('translate(-50%, -50%)')
        expect(overlay.closest('svg')).toBeNull()
        expect(container.querySelector('svg')).toHaveAttribute('role', 'img')

        const controls = screen.getByRole('group', { name: /Simulation/ })
        const releasedButton = within(controls).getByRole('button', { name: 'Losgelassen' })
        const pressedButton = within(controls).getByRole('button', { name: 'Gedrückt' })
        for (const button of [releasedButton, pressedButton]) {
            expect(button.tagName).toBe('BUTTON')
            expect(button).toHaveAttribute('type', 'button')
        }

        expect(releasedButton).toHaveAttribute('aria-pressed', 'true')
        expect(pressedButton).toHaveAttribute('aria-pressed', 'false')
        expect(screen.getByRole('status')).toHaveTextContent('GP13 = 1 (HIGH)')
        expect(screen.getByRole('status')).toHaveTextContent('Board-LED: aus')
        expect(diagramLabel()).toContain('GP13 = 1 (HIGH)')
        expect(screen.getByText('Losgelassen: GP13 = 1 (HIGH) · Board-LED aus')).toBeInTheDocument()
        const led = container.querySelector('[data-board-led]') as SVGCircleElement
        expect(led).toHaveAttribute('data-board-led', 'aus')
        expect(led).toHaveAttribute('fill', '#2f5749')
        expect(viewBox()).toBe(initialViewBox)

        await fireEvent.click(pressedButton)

        expect(releasedButton).toHaveAttribute('aria-pressed', 'false')
        expect(pressedButton).toHaveAttribute('aria-pressed', 'true')
        expect(screen.getByRole('status')).toHaveTextContent('GP13 = 0 (LOW)')
        expect(screen.getByRole('status')).toHaveTextContent('Board-LED: an (grün)')
        expect(diagramLabel()).toContain('GP13 = 0 (LOW)')
        expect(diagramLabel()).toContain('leuchtet sichtbar grün')
        expect(diagramLabel()).toContain('nur Vorschau')
        expect(screen.getByText('Gedrückt: GP13 = 0 (LOW) · Board-LED an (grün)')).toBeInTheDocument()
        expect(led).toHaveAttribute('data-board-led', 'an')
        expect(led).toHaveAttribute('fill', '#4ade80')
        expect(viewBox()).toBe(initialViewBox)

        await fireEvent.click(releasedButton)

        expect(releasedButton).toHaveAttribute('aria-pressed', 'true')
        expect(pressedButton).toHaveAttribute('aria-pressed', 'false')
        expect(screen.getByRole('status')).toHaveTextContent('GP13 = 1 (HIGH)')
        expect(screen.getByRole('status')).toHaveTextContent('Board-LED: aus')
        expect(led).toHaveAttribute('data-board-led', 'aus')
        expect(led).toHaveAttribute('fill', '#2f5749')
        expect(viewBox()).toBe(initialViewBox)
    })

    it('drives the drawn momentary button with pointer capture, cancel/lost capture, keyboard, blur and click fallback', async () => {
        const { container, stepButtons, expectActiveStep } = renderGuide({ step: lastStep })
        expectActiveStep(lastStep)

        const overlay = screen.getByRole('button', { name: overlayName }) as HTMLButtonElement
        const setPointerCapture = vi.fn()
        const releasePointerCapture = vi.fn()
        Object.assign(overlay, {
            setPointerCapture,
            releasePointerCapture,
            hasPointerCapture: () => true,
        })

        const status = () => screen.getByRole('status')
        const led = () => container.querySelector('[data-board-led]')!
        const expectReleased = () => {
            expect(status()).toHaveTextContent('GP13 = 1 (HIGH)')
            expect(status()).toHaveTextContent('Board-LED: aus')
            expect(led()).toHaveAttribute('data-board-led', 'aus')
            expect(overlay).toHaveAttribute('aria-pressed', 'false')
        }
        const expectPressed = () => {
            expect(status()).toHaveTextContent('GP13 = 0 (LOW)')
            expect(status()).toHaveTextContent('Board-LED: an (grün)')
            expect(led()).toHaveAttribute('data-board-led', 'an')
            expect(overlay).toHaveAttribute('aria-pressed', 'true')
        }

        expectReleased()

        // Non-primary pointer button does not press.
        await fireEvent.pointerDown(overlay, { button: 2, pointerId: 1 })
        expectReleased()
        expect(setPointerCapture).not.toHaveBeenCalled()

        // Primary mouse press holds simulation, captures pointer, and release outside via capture releases.
        overlay.focus()
        await fireEvent.pointerDown(overlay, { button: 0, pointerId: 7, pointerType: 'mouse' })
        expect(setPointerCapture).toHaveBeenCalledWith(7)
        expect(document.activeElement).toBe(overlay)
        expectPressed()

        // A subsequent real mouse click (detail > 0) must NOT double-toggle after pointerup.
        await fireEvent.pointerUp(overlay, { button: 0, pointerId: 7, pointerType: 'mouse' })
        expect(releasePointerCapture).toHaveBeenCalledWith(7)
        expectReleased()
        await fireEvent.click(overlay, { detail: 1 })
        expectReleased()

        // Pointer cancel releases.
        await fireEvent.pointerDown(overlay, { button: 0, pointerId: 8, pointerType: 'touch' })
        expectPressed()
        await fireEvent.pointerCancel(overlay, { pointerId: 8, pointerType: 'touch' })
        expectReleased()

        // Lost pointer capture (e.g. release outside or browser takeover) also releases.
        await fireEvent.pointerDown(overlay, { button: 0, pointerId: 9, pointerType: 'touch' })
        expectPressed()
        await fireEvent(overlay, new PointerEvent('lostpointercapture', { bubbles: true, pointerId: 9 }))
        expectReleased()

        // Space hold and release via keyboard, focus stays on overlay.
        overlay.focus()
        await fireEvent.keyDown(overlay, { key: ' ', code: 'Space', repeat: false })
        expectPressed()
        expect(document.activeElement).toBe(overlay)
        await fireEvent.keyDown(overlay, { key: ' ', code: 'Space', repeat: true })
        expectPressed()
        await fireEvent.keyUp(overlay, { key: ' ', code: 'Space' })
        expectReleased()
        expect(document.activeElement).toBe(overlay)

        // Enter hold and release via keyboard.
        await fireEvent.keyDown(overlay, { key: 'Enter', code: 'Enter' })
        expectPressed()
        await fireEvent.keyUp(overlay, { key: 'Enter', code: 'Enter' })
        expectReleased()

        // Blur while holding resets immediately.
        await fireEvent.keyDown(overlay, { key: ' ', code: 'Space' })
        expectPressed()
        await fireEvent.blur(overlay)
        expectReleased()

        // Assistive technology click (detail 0) toggles the same existing simulation state.
        await fireEvent.click(overlay, { detail: 0 })
        expectPressed()
        await fireEvent.click(overlay, { detail: 0 })
        expectReleased()

        // Leaving last step while pressed drops the overlay and resets simulation cleanly.
        await fireEvent.pointerDown(overlay, { button: 0, pointerId: 12 })
        expectPressed()
        await fireEvent.click(stepButtons[5])
        expectActiveStep(5)
        expect(screen.queryByRole('button', { name: overlayName })).toBeNull()
        expect(container.querySelector('[data-board-led]')).toHaveAttribute('data-board-led', 'aus')
        expect(container.querySelector('[data-usb-cable]')).toBeNull()

        await fireEvent.click(stepButtons[6])
        expectActiveStep(6)
        expect(screen.getByRole('button', { name: overlayName })).toHaveAttribute('aria-pressed', 'false')
        expect(screen.getByRole('status')).toHaveTextContent('GP13 = 1 (HIGH)')
    })

    it('offers a quick action from step 0 to the finished powerless step 5 with jump focus model', async () => {
        const {
            container,
            liveRegion,
            svg,
            endpointsPanel,
            expectActiveStep,
            expectFullWiringAtExactHoles,
            expectLabelsAndBodiesClearOfTerminals,
            expectNoUsbCable,
            expectNoOverlayButton,
        } = renderGuide()

        expectActiveStep(0)
        await fireEvent.click(screen.getByRole('button', { name: quickLabel }))

        expectActiveStep(5)
        expect(document.activeElement).toBe(liveRegion())
        expect(screen.queryByRole('button', { name: quickLabel })).not.toBeInTheDocument()
        expectFullWiringAtExactHoles()
        expectLabelsAndBodiesClearOfTerminals()
        expectNoUsbCable()
        expectNoOverlayButton()
        expect(within(svg()).getByText('I17 → I29')).toBeInTheDocument()
        expect(within(svg()).getByText('J18 → J34')).toBeInTheDocument()
        expect(within(svg()).getByText('B5 → B29')).toBeInTheDocument()
        expect(within(endpointsPanel()).getByText('J29 → J32')).toBeInTheDocument()
        expect(within(endpointsPanel()).getByText('D29 → D32')).toBeInTheDocument()
        expect(endpointsPanel().textContent).toContain('USB: abgezogen')
        expect(screen.queryByRole('button', { name: 'Gedrückt' })).not.toBeInTheDocument()
        expect(container.querySelector('[data-board-led]')).toHaveAttribute('data-board-led', 'aus')
    })

    it('resets simulation on leaving step 6, on going back, on restart and on returning clean', async () => {
        const {
            stepButtons,
            primaryButton,
            liveRegion,
            diagramLabel,
            viewBox,
            container,
            expectActiveStep,
            expectFullWiringAtExactHoles,
            expectNoUsbCable,
            expectNoOverlayButton,
        } = renderGuide()
        const initialDiagramLabel = diagramLabel()
        const initialViewBox = viewBox()

        await fireEvent.click(stepButtons[6])
        await fireEvent.click(screen.getByRole('button', { name: 'Gedrückt' }))
        expect(screen.getByRole('status')).toHaveTextContent('GP13 = 0 (LOW)')
        expect(container.querySelector('[data-board-led]')).toHaveAttribute('data-board-led', 'an')

        // Leaving step 6 backwards to step 5: preview and USB disappear, LED goes off, full wiring stays.
        await fireEvent.click(stepButtons[5])
        expectActiveStep(5)
        expect(screen.queryByRole('button', { name: 'Gedrückt' })).not.toBeInTheDocument()
        expectNoOverlayButton()
        expectNoUsbCable()
        expectFullWiringAtExactHoles()
        expect(container.querySelector('[data-board-led]')).toHaveAttribute('data-board-led', 'aus')

        await fireEvent.click(stepButtons[6])
        expectActiveStep(6)
        expect(container.querySelector('[data-usb-cable="connected"]')).not.toBeNull()
        expect(screen.getByRole('button', { name: 'Losgelassen' })).toHaveAttribute('aria-pressed', 'true')
        expect(screen.getByRole('status')).toHaveTextContent('GP13 = 1 (HIGH)')

        await fireEvent.click(screen.getByRole('button', { name: 'Gedrückt' }))
        const restartButton = screen.getByRole('button', { name: restartLabel })
        restartButton.focus()
        await fireEvent.click(restartButton)

        expectActiveStep(0)
        expect(screen.getByRole('button', { name: nextLabel })).toBe(primaryButton)
        expect(document.activeElement).toBe(restartButton)
        expect(screen.queryByRole('button', { name: 'Losgelassen' })).not.toBeInTheDocument()
        expectNoOverlayButton()
        expectNoUsbCable()
        expect(diagramLabel()).toBe(initialDiagramLabel)
        expect(viewBox()).toBe(initialViewBox)
        expect(liveRegion().textContent).toContain('Pico 2 bereitlegen')

        await fireEvent.click(stepButtons[6])
        expect(screen.getByRole('button', { name: 'Losgelassen' })).toHaveAttribute('aria-pressed', 'true')
        expect(screen.getByRole('status')).toHaveTextContent('GP13 = 1 (HIGH)')
        expect(container.querySelector('[data-board-led]')).toHaveAttribute('data-board-led', 'aus')
    })

    it('supports selectable numbered steps and removes later parts immediately when going backwards', async () => {
        const { stepButtons, svg, container, expectActiveStep, expectNoUsbCable, expectNoOverlayButton } = renderGuide()

        await fireEvent.click(stepButtons[6])
        expectActiveStep(6)
        expect(container.querySelector('[data-usb-cable="connected"]')).not.toBeNull()
        expect(within(svg()).getByText('J18 → J34')).toBeInTheDocument()
        expect(screen.getByRole('button', { name: overlayName })).toBeInTheDocument()

        await fireEvent.click(stepButtons[4])
        expectActiveStep(4)
        expect(within(svg()).getByText('I17 → I29')).toBeInTheDocument()
        expect(within(svg()).getByText('B5 → B29')).toBeInTheDocument()
        expect(within(svg()).queryByText('J18 → J34')).not.toBeInTheDocument()
        expect(container.querySelectorAll('[data-jumper]')).toHaveLength(2)
        expect(container.querySelectorAll('[data-resistor]')).toHaveLength(2)
        expectNoUsbCable()
        expectNoOverlayButton()

        await fireEvent.click(stepButtons[3])
        expectActiveStep(3)
        expect(within(svg()).getByText('I17 → I29')).toBeInTheDocument()
        expect(within(svg()).queryByText('B5 → B29')).not.toBeInTheDocument()
        expect(within(svg()).queryByText('D29 → D32')).not.toBeInTheDocument()
        expect(container.querySelectorAll('[data-jumper]')).toHaveLength(1)
        expect(container.querySelectorAll('[data-resistor]')).toHaveLength(1)

        await fireEvent.click(stepButtons[2])
        expectActiveStep(2)
        expect(screen.queryByText('I17 → I29')).not.toBeInTheDocument()
        expect(screen.getByText('Paar 1')).toBeInTheDocument()
        expect(container.querySelectorAll('[data-resistor]')).toHaveLength(0)
        expect(container.querySelectorAll('[data-jumper]')).toHaveLength(0)

        await fireEvent.click(stepButtons[0])
        expectActiveStep(0)
        expect(screen.queryByText('Paar 1')).not.toBeInTheDocument()

        await fireEvent.click(stepButtons[0])
        expectActiveStep(0)
    })

    it('restores controlled steps 0–6 without emitting and resets simulation on external step changes', async () => {
        const { emitted, rerender, container } = render(ButtonLedWiringGuide, { props: { step: 5 } })
        expect(screen.getByRole('button', { name: stepButtonNames[5] })).toHaveAttribute('aria-current', 'step')
        expect(screen.getByRole('button', { name: nextLabel })).toBeInTheDocument()
        expect(container.querySelectorAll('[data-jumper]')).toHaveLength(3)
        expect(container.querySelectorAll('[data-resistor]')).toHaveLength(2)
        expect(container.querySelector('[data-usb-cable]')).toBeNull()
        expect(screen.queryByRole('button', { name: 'Gedrückt' })).not.toBeInTheDocument()
        expect(screen.queryByRole('button', { name: overlayName })).toBeNull()

        await rerender({ step: 6 })
        expect(screen.getByRole('button', { name: stepButtonNames[6] })).toHaveAttribute('aria-current', 'step')
        expect(container.querySelector('[data-usb-cable="connected"]')).not.toBeNull()
        expect(screen.getByRole('button', { name: overlayName })).toBeInTheDocument()

        await fireEvent.click(screen.getByRole('button', { name: 'Gedrückt' }))
        expect(screen.getByRole('status')).toHaveTextContent('GP13 = 0 (LOW)')

        await rerender({ step: 1 })
        expect(screen.getByRole('button', { name: stepButtonNames[1] })).toHaveAttribute('aria-current', 'step')
        expect(screen.queryByRole('button', { name: 'Gedrückt' })).not.toBeInTheDocument()
        expect(screen.queryByRole('button', { name: overlayName })).toBeNull()
        expect(container.querySelector('[data-usb-cable]')).toBeNull()
        expect(container.querySelectorAll('[data-jumper]')).toHaveLength(0)
        expect(container.querySelectorAll('[data-resistor]')).toHaveLength(0)
        expect(emitted('update:step')).toBeUndefined()

        await rerender({ step: 6 })
        expect(screen.getByRole('button', { name: 'Losgelassen' })).toHaveAttribute('aria-pressed', 'true')
        expect(screen.getByRole('status')).toHaveTextContent('GP13 = 1 (HIGH)')

        await fireEvent.click(screen.getByRole('button', { name: stepButtonNames[3] }))
        expect(emitted('update:step')).toEqual([[3]])
    })

    it('offers a keyboard-focusable jump to the live guide and keeps native focusable controls', async () => {
        const { container, liveRegion } = renderGuide({ step: 6 })

        const jumpLink = screen.getByRole('link', { name: 'Zur aktuellen Live-Anleitung' })
        expect(jumpLink.tagName).toBe('A')
        expect(jumpLink.getAttribute('href')).toBe(`#${liveRegion().id}`)
        expect(screen.getByRole('button', { name: overlayName })).not.toHaveAttribute('tabindex')

        await fireEvent.click(jumpLink)
        expect(document.activeElement).toBe(liveRegion())

        const negativeTabindices = Array.from(container.querySelectorAll('[tabindex]'))
            .map(element => element.getAttribute('tabindex'))
        expect(negativeTabindices.every(value => value === '-1')).toBe(true)
    })

    it('never autoplays and settles rapid clicks immediately without delayed changes', async () => {
        vi.useFakeTimers()
        const { primaryButton, viewBox, expectActiveStep } = renderGuide()
        const initialViewBox = viewBox()
        expect(initialViewBox).toBe(initialViewBoxValue)

        vi.advanceTimersByTime(10000)
        expectActiveStep(0)

        await Promise.all([fireEvent.click(primaryButton), fireEvent.click(primaryButton)])
        expectActiveStep(2)

        vi.advanceTimersByTime(5000)
        await nextTick()
        expectActiveStep(2)
        expect(viewBox()).toBe(initialViewBox)
    })
})

describe('ButtonLedWiringGuide extension mode', () => {
    function plugCoords(container: HTMLElement, endpoint: string) {
        const plug = container.querySelector(`[data-endpoint="${endpoint}"]`)
        expect(plug, `endpoint ${endpoint}`).not.toBeNull()
        return { cx: Number(plug!.getAttribute('cx')), cy: Number(plug!.getAttribute('cy')) }
    }

    function legCoords(container: HTMLElement, leg: string) {
        const el = container.querySelector(`[data-leg="${leg}"]`)
        expect(el, `leg ${leg}`).not.toBeNull()
        return { cx: Number(el!.getAttribute('cx')), cy: Number(el!.getAttribute('cy')) }
    }

    function groupEndpoints(container: HTMLElement, selector: string) {
        const group = container.querySelector(selector)
        expect(group, selector).not.toBeNull()
        return Array.from(group!.querySelectorAll('[data-endpoint]')).map(el => el.getAttribute('data-endpoint'))
    }

    it('keeps the 36-column default unchanged and renders mode="extension" with 41 columns and static USB-unplugged build', async () => {
        const defaultGuide = render(ButtonLedWiringGuide, { props: { step: 5 } })
        expect(screen.queryByRole('region', { name: 'Neue Verbindungen für die rote LED' })).toBeNull()
        expect(defaultGuide.container.querySelector('[data-extension-branch]')).toBeNull()
        expect(defaultGuide.container.querySelector('[data-external-led]')).toBeNull()
        expect(defaultGuide.container.querySelector('[data-pair-card="1"]')).not.toBeNull()
        expect(screen.getByRole('img')).toHaveAttribute('viewBox', initialViewBoxValue)
        expect(defaultGuide.container.querySelector('svg > rect')).toHaveAttribute('width', '730')
        expect(defaultGuide.container.querySelectorAll('[data-breadboard-holes] circle[fill="#566568"]')).toHaveLength(360)
        cleanup()

        const { container, rerender, emitted } = render(ButtonLedWiringGuide, { props: { mode: 'extension', step: 0 } })
        const svg = screen.getByRole('img')

        expect(svg.getAttribute('viewBox')).toBe('0 0 889 378')
        expect(svg.querySelector('rect')).toHaveAttribute('width', '825')
        expect(container.querySelectorAll('[data-breadboard-holes] circle[fill="#566568"]')).toHaveLength(410)
        const column41Holes = Array.from(container.querySelectorAll('[data-breadboard-holes] circle[fill="#566568"]'))
            .filter(hole => hole.getAttribute('cx') === '830')
        expect(column41Holes.map(hole => hole.getAttribute('cy'))).toEqual(['78', '95', '112', '129', '146', '192', '209', '226', '246', '274'])
        expect(container.querySelector('[data-column="41"]')).toHaveAttribute('x', '830')
        expect(container.querySelector('[data-column="40"]')).toHaveAttribute('x', '811')

        for (const railPath of container.querySelectorAll('[data-power-rails] > path')) {
            expect(railPath.getAttribute('d')).toContain('H833')
        }

        expect(svg.getAttribute('aria-label')).toContain('GP15')
        expect(svg.getAttribute('aria-label')).toContain('Pin 20')
        expect(svg.getAttribute('aria-label')).toContain('H20')
        expect(svg.getAttribute('aria-label')).toContain('330 Ω')
        expect(svg.getAttribute('aria-label')).toContain('D40')
        expect(svg.getAttribute('aria-label')).toContain('D41')
        expect(svg.getAttribute('aria-label')).toContain('abgezogenem USB')

        // No multi-step explorer, simulator, overlay or step actions in the static extension view.
        expect(screen.queryByRole('list', { name: 'Aufbauschritte' })).toBeNull()
        expect(screen.queryByRole('button', { name: nextLabel })).toBeNull()
        expect(screen.queryByRole('button', { name: restartLabel })).toBeNull()
        expect(screen.queryByRole('button', { name: quickLabel })).toBeNull()
        expect(screen.queryByRole('button', { name: 'Gedrückt' })).toBeNull()
        expect(screen.queryByRole('button', { name: 'Losgelassen' })).toBeNull()
        expect(screen.queryByRole('button', { name: overlayName })).toBeNull()
        expect(screen.queryByRole('link', { name: 'Zur aktuellen Live-Anleitung' })).toBeNull()

        // Previous finished build stays intact on columns 1–36 with USB unplugged and onboard LED off.
        expect(container.querySelector('[data-diagram-pico]')).not.toBeNull()
        expect(container.querySelector('[data-board-led]')).toHaveAttribute('data-board-led', 'aus')
        expect(container.querySelector('[data-usb-cable]')).toBeNull()
        expect(container.querySelector('[data-part="button"]')).not.toBeNull()
        expect(container.querySelector('[data-pair-card]')).toBeNull()
        expect(container.textContent).not.toContain('bleibt frei')
        expect(container.textContent).not.toContain('GPT-15')

        for (const [endpoint, cx, cy] of [
            ['B5', 146, 95], ['B29', 602, 95], ['D29', 602, 129], ['D32', 659, 129],
            ['I17', 374, 246], ['I29', 602, 246], ['J29', 602, 274], ['J32', 659, 274],
            ['J18', 393, 274], ['J34', 697, 274],
        ]) {
            expect(plugCoords(container, endpoint as string)).toEqual({ cx, cy })
        }
        expect(groupEndpoints(container, '[data-jumper="gp13"]')).toEqual(['I17', 'I29'])
        expect(groupEndpoints(container, '[data-jumper="gnd"]')).toEqual(['J18', 'J34'])
        expect(groupEndpoints(container, '[data-resistor="pullup"]')).toEqual(['D29', 'D32'])
        expect(groupEndpoints(container, '[data-resistor="series"]')).toEqual(['J29', 'J32'])

        // New GP15 branch components on columns 35–41 and labels.
        expect(container.querySelector('[data-extension-branch="gp15-led"]')).not.toBeNull()
        expect(groupEndpoints(container, '[data-jumper="gp15"]')).toEqual(['I20', 'E35'])
        expect(groupEndpoints(container, '[data-resistor="led-series"]')).toEqual(['A35', 'A40'])
        expect(groupEndpoints(container, '[data-jumper="gnd-led"]')).toEqual(['E41', 'H34'])
        expect(plugCoords(container, 'I20')).toEqual({ cx: 431, cy: 246 })
        expect(plugCoords(container, 'E35')).toEqual({ cx: 716, cy: 146 })
        expect(plugCoords(container, 'A35')).toEqual({ cx: 716, cy: 78 })
        expect(plugCoords(container, 'A40')).toEqual({ cx: 811, cy: 78 })
        expect(plugCoords(container, 'E41')).toEqual({ cx: 830, cy: 146 })
        expect(plugCoords(container, 'H34')).toEqual({ cx: 697, cy: 226 })
        expect(legCoords(container, 'D40')).toEqual({ cx: 811, cy: 129 })
        expect(legCoords(container, 'D41')).toEqual({ cx: 830, cy: 129 })
        expect(container.querySelector('[data-leg="D35"]')).toBeNull()
        expect(container.querySelector('[data-leg="D36"]')).toBeNull()
        expect(container.querySelector('[data-external-led]')).not.toBeNull()
        expect(container.querySelector('[data-external-led-body]')).toHaveAttribute('data-external-led-body', 'aus')

        for (const column of ['35', '40', '41']) {
            expect(container.querySelector(`[data-column="${column}"]`)).not.toBeNull()
        }
        for (const label of ['GP15', 'Pin 20', 'H20', 'I20 → E35', '330 Ω', 'Rote LED', 'E41 → H34']) {
            expect(within(svg).getByText(label)).toBeInTheDocument()
        }
        const externalLedGroup = container.querySelector('[data-external-led]') as HTMLElement
        expect(within(externalLedGroup).getByText('+')).toBeInTheDocument()
        expect(within(externalLedGroup).getByText('−')).toBeInTheDocument()

        // One semantic extension section directly after the wiring diagram, with one numbered list of four static cards.
        const extensionSection = screen.getByRole('region', { name: 'Neue Verbindungen für die rote LED' }) as HTMLElement
        expect(within(extensionSection).getByRole('heading', { level: 3, name: 'Neue Verbindungen für die rote LED' })).toBeInTheDocument()
        expect(extensionSection.previousElementSibling?.tagName).toBe('FIGURE')
        expect(extensionSection.previousElementSibling?.querySelector('svg[role="img"]')).toBe(svg)

        const lists = within(extensionSection).getAllByRole('list')
        expect(lists).toHaveLength(1)
        const list = lists[0]
        expect(list.tagName).toBe('OL')

        const cards = within(list).getAllByRole('listitem')
        expect(cards).toHaveLength(4)
        const expectedCards = [
            { number: '1', title: 'Signal-Jumper', endpoints: 'I20 → E35', facts: ['F20–J20', 'H20', 'GP15'], why: ['digitale Signal', 'rote LED', 'HIGH', 'LOW'] },
            { number: '2', title: '330-Ω-Vorwiderstand', endpoints: 'A35 → A40', facts: ['E35', 'Fünferstreifen', 'D40'], why: ['Reihe', 'Strom', 'GP15'] },
            { number: '3', title: 'Rote LED', endpoints: 'D40 (+, lang) / D41 (−, kurz)', facts: ['D40', 'D41', 'Anode', 'Kathode', 'getrennten Fünferstreifen'], why: ['Polung', 'umgedreht', 'nicht'] },
            { number: '4', title: 'GND-Jumper', endpoints: 'E41 → H34', facts: ['D41', 'J34 → J18', 'GND'], why: ['Stromkreis', 'ohne Rückweg', 'aus'] },
        ]
        expectedCards.forEach((expected, index) => {
            const card = cards[index]
            expect(card.tagName).toBe('LI')
            expect(within(card).getByRole('heading', { level: 4, name: expected.title })).toBeInTheDocument()
            expect(card.textContent?.trim().startsWith(expected.number)).toBe(true)
            expect(card.textContent).toContain(expected.endpoints)
            for (const fact of expected.facts) {
                expect(card.textContent).toContain(fact)
            }
            expect(card.textContent).toContain('So steckst du')
            expect(card.textContent).toContain('Warum')
            const whyText = card.textContent?.split('Warum:')[1] ?? ''
            expect(whyText.trim().length).toBeGreaterThan(20)
            for (const token of expected.why) {
                expect(whyText).toContain(token)
            }
            expect(within(card).queryByRole('button')).toBeNull()
        })
        expect(cards[0].textContent).not.toContain('GP13')
        expect(cards[1].textContent).toContain('3,3 V − 2,0 V = 1,3 V')
        expect(cards[1].textContent).toContain('1,3 V / 330 Ω ≈ 4 mA')
        expect(cards[3].textContent).toContain('USB erst nach der Kontrolle wieder ein')
        expect(extensionSection.textContent).not.toContain('Taster an GP13 (H17, Pin 17)')
        expect(container.querySelector('.wiring-under')).toBeNull()
        expect(screen.queryByText('USB: abgezogen (stromlos)')).toBeNull()

        // Static mode ignores step prop changes and never emits step updates.
        await rerender({ mode: 'extension', step: 6 })
        expect(container.querySelector('[data-usb-cable]')).toBeNull()
        expect(container.querySelector('[data-extension-branch="gp15-led"]')).not.toBeNull()
        expect(screen.queryByRole('button', { name: overlayName })).toBeNull()
        expect(emitted('update:step')).toBeUndefined()
    })

    it('places the red LED five columns right of D35/D36 and wires GP15 through its own 330 Ω to existing GND without overlaps', () => {
        const { container } = render(ButtonLedWiringGuide, { props: { mode: 'extension' } })
        const svg = screen.getByRole('img')
        const upperHalf = (cy: number) => cy >= 78 && cy <= 146
        const lowerHalf = (cy: number) => cy >= 192 && cy <= 274

        // GP15 strip (F20–J20) via I20 -> E35 to strip A35–E35, then 330 Ω A35 -> A40 to strip A40–E40.
        const i20 = plugCoords(container, 'I20')
        const e35 = plugCoords(container, 'E35')
        const a35 = plugCoords(container, 'A35')
        const a40 = plugCoords(container, 'A40')
        expect(i20.cx).toBe(431) // H20 (GP15 pad) is also at x = 431 in F20–J20
        expect(lowerHalf(i20.cy)).toBe(true)
        expect(e35.cx).toBe(a35.cx) // E35 and A35 in same A35–E35 strip
        expect(upperHalf(e35.cy) && upperHalf(a35.cy)).toBe(true)
        expect(a35.cx).not.toBe(a40.cx) // resistor bridges separate strips

        // LED legs at D40/D41 are exactly five columns (5 × 19 = 95 px) right of the former D35/D36 positions (716/735).
        const d40 = legCoords(container, 'D40')
        const d41 = legCoords(container, 'D41')
        expect(d40.cx - 716).toBe(5 * 19)
        expect(d41.cx - 735).toBe(5 * 19)
        expect(d40.cx).toBe(a40.cx) // anode D40 with resistor end A40 in A40–E40
        expect(upperHalf(d40.cy) && upperHalf(a40.cy)).toBe(true)
        expect(d41.cx).not.toBe(d40.cx) // kathode in different strip A41–E41

        // GND jumper joins kathode strip A41–E41 with existing GND strip F34–J34 (J34 -> J18 unchanged).
        const e41 = plugCoords(container, 'E41')
        const h34 = plugCoords(container, 'H34')
        const j34 = plugCoords(container, 'J34')
        const j18 = plugCoords(container, 'J18')
        expect(e41.cx).toBe(d41.cx)
        expect(upperHalf(e41.cy) && upperHalf(d41.cy)).toBe(true)
        expect(h34.cx).toBe(j34.cx)
        expect(lowerHalf(h34.cy) && lowerHalf(j34.cy)).toBe(true)
        expect(j18.cx).toBe(393) // J18 shares strip with H18 GND pad at x = 393

        // No new endpoint touches GP13 (F17–J17, F29–J29, column 32) or 3V3 (column 5, A29–E29) strips.
        const newPoints = [
            i20, e35, a35, a40, e41, h34, d40, d41,
        ]
        for (const point of newPoints) {
            expect(point.cx).not.toBe(659) // button Paar 1 column 32
            expect(point.cx).not.toBe(146) // 3V3 column 5
            expect(point.cx === 374 && lowerHalf(point.cy)).toBe(false) // GP13 strip F17–J17
            expect(point.cx === 602).toBe(false) // column 29 carries 3V3 (A–E) and GP13 (F–J)
        }

        // Labels, resistor bodies and LED body do not overlap terminals or each other, and stay inside the extended SVG.
        const rectOf = (element: Element) => {
            const x = Number(element.getAttribute('x'))
            const y = Number(element.getAttribute('y'))
            const width = Number(element.getAttribute('width'))
            const height = Number(element.getAttribute('height'))
            return { left: x, top: y, right: x + width, bottom: y + height }
        }
        const overlaps = (a: ReturnType<typeof rectOf>, b: ReturnType<typeof rectOf>) =>
            a.left < b.right && a.right > b.left && a.top < b.bottom && a.bottom > b.top
        const circleClearOfRect = (circle: { cx: number, cy: number, r: number }, rect: ReturnType<typeof rectOf>) => {
            const closestX = Math.max(rect.left, Math.min(circle.cx, rect.right))
            const closestY = Math.max(rect.top, Math.min(circle.cy, rect.bottom))
            return (circle.cx - closestX) ** 2 + (circle.cy - closestY) ** 2 > circle.r ** 2
        }

        const badges = Array.from(container.querySelectorAll('[data-badge]')).map(rectOf)
        const bodies = Array.from(container.querySelectorAll('[data-resistor-body]')).map(rectOf)
        const housing = rectOf(container.querySelector('[data-button-housing]')!)
        const boardRect = rectOf(svg.querySelector('rect')!)
        const ledBodyEl = container.querySelector('[data-external-led-body]')!
        const ledCircle = {
            cx: Number(ledBodyEl.getAttribute('cx')),
            cy: Number(ledBodyEl.getAttribute('cy')),
            r: Number(ledBodyEl.getAttribute('r')),
        }
        const terminals = [
            ...Array.from(container.querySelectorAll('[data-endpoint]')).map(el => ({
                cx: Number(el.getAttribute('cx')),
                cy: Number(el.getAttribute('cy')),
                r: Number(el.getAttribute('r')),
            })),
            ...Array.from(container.querySelectorAll('[data-leg]')).map(el => ({
                cx: Number(el.getAttribute('cx')),
                cy: Number(el.getAttribute('cy')),
                r: Number(el.getAttribute('r')),
            })),
        ]

        expect(badges).toHaveLength(7)
        for (let i = 0; i < badges.length; i++) {
            for (let j = i + 1; j < badges.length; j++) {
                expect(overlaps(badges[i], badges[j])).toBe(false)
            }
            for (const body of bodies) {
                expect(overlaps(badges[i], body)).toBe(false)
            }
            expect(overlaps(badges[i], housing)).toBe(false)
            for (const terminal of terminals) {
                expect(circleClearOfRect(terminal, badges[i])).toBe(true)
            }
        }

        for (const body of bodies) {
            expect(overlaps(body, housing)).toBe(false)
            for (const terminal of terminals) {
                expect(circleClearOfRect(terminal, body)).toBe(true)
            }
        }

        const otherTerminals = terminals.filter(terminal =>
            !(terminal.cx === d40.cx && terminal.cy === d40.cy) && !(terminal.cx === d41.cx && terminal.cy === d41.cy))
        for (const terminal of otherTerminals) {
            const distToLed = Math.hypot(terminal.cx - ledCircle.cx, terminal.cy - ledCircle.cy)
            expect(distToLed).toBeGreaterThan(ledCircle.r + terminal.r)
        }

        // LED body, badges and resistor bodies sit on the extended board (x = 40..865) and inside viewBox (width 889).
        for (const element of container.querySelectorAll('[data-badge], [data-resistor-body], [data-button-housing]')) {
            const rect = rectOf(element)
            expect(rect.left).toBeGreaterThanOrEqual(boardRect.left)
            expect(rect.top).toBeGreaterThanOrEqual(0)
            expect(rect.right).toBeLessThanOrEqual(boardRect.right)
            expect(rect.bottom).toBeLessThanOrEqual(378)
        }
        expect(ledCircle.cx - ledCircle.r).toBeGreaterThan(boardRect.left)
        expect(ledCircle.cx + ledCircle.r).toBeLessThan(boardRect.right)
        expect(svg.querySelectorAll('[data-endpoint]')).toHaveLength(16)
    })
})
