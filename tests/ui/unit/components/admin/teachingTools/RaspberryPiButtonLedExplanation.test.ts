import { afterEach, describe, expect, it } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { defineComponent, h, nextTick } from 'vue'
import { createMemoryHistory, createRouter, useRoute, useRouter } from 'vue-router'
import RaspberryPiButtonLedExplanation from '@/pages/admin/teachingTools/RaspberryPiButtonLedExplanation.vue'

const menuTitles = [
    '1 · Ziel',
    '2 · Taster verstehen',
    '3 · Material',
    '4 · Zusammenbau',
    '5 · Programmierung',
    '6 · Erweiterung',
]
const extensionSubTitles = ['6.1 · Ziel & Material', '6.2 · Aufbau', '6.3 · Programm & Test', '6.4 · LED testen']
const lessonPath = '/admin/teaching-tools/explanations/button-led'

const wrappers: Array<ReturnType<typeof mount>> = []
const hosts: HTMLElement[] = []

afterEach(() => {
    for (const wrapper of wrappers.splice(0)) {
        wrapper.unmount()
    }
    for (const host of hosts.splice(0)) {
        host.remove()
    }
})

function mountAttached(component, options = {}) {
    const host = document.createElement('div')
    document.body.appendChild(host)
    hosts.push(host)
    const wrapper = mount(component, { ...options, attachTo: host })
    wrappers.push(wrapper)
    return wrapper
}

async function settleRouter() {
    await new Promise(resolve => setTimeout(resolve, 10))
    await flushPromises()
    await nextTick()
}

function findButton(wrapper, label: string) {
    const button = wrapper.findAll('button').find(item => item.text() === label)
    expect(button, `button ${label}`).toBeDefined()
    return button!
}

function topCurrent(wrapper) {
    return wrapper.get('nav[aria-label="Projektseiten"] [aria-current="step"]').text()
}

function subCurrent(wrapper) {
    return wrapper.get('nav[aria-label="Teilseiten zu Erweiterung"] [aria-current="step"]').text()
}

async function mountRoutedLesson(startUrl: string) {
    const LessonHarness = defineComponent({
        setup() {
            const route = useRoute()
            const router = useRouter()
            return () => h(RaspberryPiButtonLedExplanation, {
                embedded: true,
                locationQuery: { page: route.query.seite, step: route.query.aufbau },
                onNavigate: ({ page, step }: { page?: string, step?: string }) => {
                    void router.push({ query: { ...route.query, seite: page, aufbau: step }, hash: route.hash })
                },
            })
        },
    })
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: lessonPath, component: LessonHarness }] })
    await router.push(startUrl)
    await router.isReady()
    const wrapper = mountAttached(LessonHarness, { global: { plugins: [router] } })
    await flushPromises()
    return { wrapper, router }
}

describe('RaspberryPiButtonLedExplanation – Lektion 6 Erweiterung', () => {
    it('walks from 5 through 6.1–6.4 and back locally with active menu 6 and focus', async () => {
        const wrapper = mountAttached(RaspberryPiButtonLedExplanation)
        await flushPromises()

        const navButtons = wrapper.get('nav[aria-label="Projektseiten"]').findAll('button')
        expect(navButtons.map(button => button.text())).toEqual(menuTitles)

        await findButton(wrapper, '5 · Programmierung').trigger('click')
        await nextTick()
        expect(wrapper.get('h2').text()).toBe('Programmierung')
        expect(wrapper.get('.button-led-page-status').text()).toBe('Seite 5 von 6')

        await findButton(wrapper, 'Weiter').trigger('click')
        await nextTick()
        expect(wrapper.get('h2').text()).toBe('Ziel & Material')
        expect(topCurrent(wrapper)).toBe('6 · Erweiterung')
        expect(wrapper.get('nav[aria-label="Teilseiten zu Erweiterung"]').findAll('button').map(b => b.text())).toEqual(extensionSubTitles)
        expect(subCurrent(wrapper)).toBe('6.1 · Ziel & Material')
        expect(wrapper.get('.button-led-page-status').text()).toBe('Seite 6 von 6 · Teil 1 von 4')
        expect(document.activeElement).toBe(wrapper.get('h2').element)
        expect(findButton(wrapper, 'Weiter').attributes('disabled')).toBeUndefined()
        expect(findButton(wrapper, 'Zurück').attributes('disabled')).toBeUndefined()

        await findButton(wrapper, 'Weiter').trigger('click')
        await nextTick()
        expect(wrapper.get('h2').text()).toBe('Aufbau')
        expect(topCurrent(wrapper)).toBe('6 · Erweiterung')
        expect(subCurrent(wrapper)).toBe('6.2 · Aufbau')
        expect(wrapper.get('.button-led-page-status').text()).toBe('Seite 6 von 6 · Teil 2 von 4')

        await findButton(wrapper, 'Weiter').trigger('click')
        await nextTick()
        expect(wrapper.get('h2').text()).toBe('Programm & Test')
        expect(topCurrent(wrapper)).toBe('6 · Erweiterung')
        expect(subCurrent(wrapper)).toBe('6.3 · Programm & Test')
        expect(wrapper.get('.button-led-page-status').text()).toBe('Seite 6 von 6 · Teil 3 von 4')
        expect(findButton(wrapper, 'Weiter').attributes('disabled')).toBeUndefined()
        expect(document.activeElement).toBe(wrapper.get('h2').element)

        await findButton(wrapper, 'Weiter').trigger('click')
        await nextTick()
        expect(wrapper.get('h2').text()).toBe('LED testen')
        expect(topCurrent(wrapper)).toBe('6 · Erweiterung')
        expect(subCurrent(wrapper)).toBe('6.4 · LED testen')
        expect(wrapper.get('.button-led-page-status').text()).toBe('Seite 6 von 6 · Teil 4 von 4')
        expect(findButton(wrapper, 'Weiter').attributes('disabled')).toBeDefined()
        expect(document.activeElement).toBe(wrapper.get('h2').element)

        await findButton(wrapper, 'Zurück').trigger('click')
        await nextTick()
        expect(wrapper.get('h2').text()).toBe('Programm & Test')
        await findButton(wrapper, 'Zurück').trigger('click')
        await nextTick()
        expect(wrapper.get('h2').text()).toBe('Aufbau')
        await findButton(wrapper, 'Zurück').trigger('click')
        await nextTick()
        expect(wrapper.get('h2').text()).toBe('Ziel & Material')
        await findButton(wrapper, 'Zurück').trigger('click')
        await nextTick()
        expect(wrapper.get('h2').text()).toBe('Programmierung')
        expect(topCurrent(wrapper)).toBe('5 · Programmierung')

        // Sub-nav jumps and top menu 6 returns to 6.1.
        await findButton(wrapper, '6 · Erweiterung').trigger('click')
        await nextTick()
        await findButton(wrapper, '6.3 · Programm & Test').trigger('click')
        await nextTick()
        expect(subCurrent(wrapper)).toBe('6.3 · Programm & Test')
        await findButton(wrapper, '6 · Erweiterung').trigger('click')
        await nextTick()
        expect(wrapper.get('h2').text()).toBe('Ziel & Material')
        expect(subCurrent(wrapper)).toBe('6.1 · Ziel & Material')
    })

    it('opens ?seite=erweiterung as 6.1 and supports stable subpage slugs as deep links and browser history', async () => {
        const { wrapper, router } = await mountRoutedLesson(`${lessonPath}?seite=erweiterung&quelle=kurs#aufbau`)

        expect(router.currentRoute.value.query.seite).toBe('erweiterung')
        expect(wrapper.get('h2').text()).toBe('Ziel & Material')
        expect(topCurrent(wrapper)).toBe('6 · Erweiterung')
        expect(subCurrent(wrapper)).toBe('6.1 · Ziel & Material')
        expect(wrapper.get('.button-led-page-status').text()).toBe('Seite 6 von 6 · Teil 1 von 4')

        await findButton(wrapper, '6.2 · Aufbau').trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.query).toEqual({ seite: 'erweiterung-aufbau', quelle: 'kurs' })
        expect(router.currentRoute.value.hash).toBe('#aufbau')
        expect(wrapper.get('h2').text()).toBe('Aufbau')
        expect(topCurrent(wrapper)).toBe('6 · Erweiterung')
        expect(subCurrent(wrapper)).toBe('6.2 · Aufbau')
        expect(document.activeElement).toBe(wrapper.get('h2').element)

        await findButton(wrapper, 'Weiter').trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.query.seite).toBe('erweiterung-programm')
        expect(wrapper.get('h2').text()).toBe('Programm & Test')
        expect(topCurrent(wrapper)).toBe('6 · Erweiterung')
        expect(subCurrent(wrapper)).toBe('6.3 · Programm & Test')
        await findButton(wrapper, '6.4 · LED testen').trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.query.seite).toBe('erweiterung-test')
        expect(wrapper.get('h2').text()).toBe('LED testen')
        expect(findButton(wrapper, 'Weiter').attributes('disabled')).toBeDefined()

        router.back()
        await settleRouter()
        expect(router.currentRoute.value.query.seite).toBe('erweiterung-programm')

        router.back()
        await settleRouter()
        expect(router.currentRoute.value.query.seite).toBe('erweiterung-aufbau')
        expect(wrapper.get('h2').text()).toBe('Aufbau')
        expect(topCurrent(wrapper)).toBe('6 · Erweiterung')
        expect(document.activeElement).toBe(wrapper.get('h2').element)

        router.back()
        await settleRouter()
        expect(router.currentRoute.value.query.seite).toBe('erweiterung')
        expect(wrapper.get('h2').text()).toBe('Ziel & Material')

        router.forward()
        await settleRouter()
        expect(router.currentRoute.value.query.seite).toBe('erweiterung-aufbau')
        expect(wrapper.get('h2').text()).toBe('Aufbau')

        // Direct deep links to each subpage slug and 5 -> 6.1 navigation.
        await router.push(`${lessonPath}?seite=erweiterung-programm`)
        await flushPromises()
        expect(wrapper.get('h2').text()).toBe('Programm & Test')
        expect(topCurrent(wrapper)).toBe('6 · Erweiterung')
        expect(subCurrent(wrapper)).toBe('6.3 · Programm & Test')

        await router.push(`${lessonPath}?seite=programmierung`)
        await flushPromises()
        await findButton(wrapper, 'Weiter').trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.query.seite).toBe('erweiterung')
        expect(wrapper.get('h2').text()).toBe('Ziel & Material')
    })

    it('lists only the new components needed for 6.1 Ziel & Material', async () => {
        const wrapper = mountAttached(RaspberryPiButtonLedExplanation, { props: { locationQuery: { page: 'erweiterung' } } })
        await flushPromises()

        const section = wrapper.get('section[aria-labelledby="button-led-extension-title"]')
        expect(section.get('h2').text()).toBe('Ziel & Material')
        expect(section.findAll('h3').map(heading => heading.text())).toEqual(['Ziel', 'Zusätzliches Material'])
        expect(section.find('.button-led-wiring-guide').exists()).toBe(false)
        expect(section.find('pre').exists()).toBe(false)

        const goal = section.get('section[aria-labelledby="button-led-ext-goal-title"]')
        expect(goal.text()).toContain('GP15')
        expect(goal.text()).toContain('Pin 20')
        expect(goal.text()).toContain('GP13')

        const materialSection = section.get('section[aria-labelledby="button-led-ext-material-title"]')
        const items = materialSection.get('ul').findAll('li').map(item => item.text())
        expect(items).toHaveLength(3)
        expect(items[0]).toContain('rote LED')
        expect(items[0]).toContain('Anode')
        expect(items[0]).toContain('Kathode')
        expect(items[1]).toContain('330 Ω')
        expect(items[2]).toContain('2 Jumperkabel')
        expect(materialSection.text()).not.toMatch(/Breadboard|Steckbrett|umsteck/i)
    })

    it('shows 6.2 Aufbau with the 41-column static board and exactly four wiring steps', async () => {
        const wrapper = mountAttached(RaspberryPiButtonLedExplanation, { props: { locationQuery: { page: 'erweiterung-aufbau' } } })
        await flushPromises()

        const section = wrapper.get('section[aria-labelledby="button-led-extension-title"]')
        expect(section.get('h2').text()).toBe('Aufbau')
        expect(topCurrent(wrapper)).toBe('6 · Erweiterung')
        expect(subCurrent(wrapper)).toBe('6.2 · Aufbau')
        expect(section.get('.button-led-safety').text()).toContain('USB vor dem Stecken abziehen')
        expect(section.text()).not.toMatch(/Breadboard|Steckbrett|umsteck/i)

        const guide = section.get('.button-led-wiring-guide')
        const connectionsHeading = guide.get('h3')
        expect(connectionsHeading.text()).toBe('Neue Verbindungen für die rote LED')
        expect(connectionsHeading.attributes('id')).toBeTruthy()

        // Exactly one numbered list directly after the wiring diagram, no duplicate second list.
        const orderedLists = section.findAll('ol')
        expect(orderedLists).toHaveLength(1)
        expect(section.findAll('ul')).toHaveLength(0)
        const stepsList = orderedLists[0]
        const figure = guide.get('figure')
        expect(figure.element.nextElementSibling).toBe(stepsList.element.parentElement)
        expect(figure.element.nextElementSibling?.tagName).toBe('SECTION')

        const cards = stepsList.findAll('li')
        expect(cards).toHaveLength(4)
        const expectedCards = [
            { title: 'Signal-Jumper', endpoints: 'I20 → E35', facts: ['F20–J20', 'H20', 'GP15'], why: ['digitale Signal', 'rote LED', 'HIGH', 'LOW'] },
            { title: '330-Ω-Vorwiderstand', endpoints: 'A35 → A40', facts: ['330-Ω', 'A35', 'E35', 'Fünferstreifen', 'D40'], why: ['Reihe', 'Strom', 'GP15', '4 mA'] },
            { title: 'Rote LED', endpoints: 'D40 (+, lang) / D41 (−, kurz)', facts: ['Anode', 'Kathode', 'getrennten Fünferstreifen'], why: ['Polung', 'umgedreht', 'nicht'] },
            { title: 'GND-Jumper', endpoints: 'E41 → H34', facts: ['D41', 'J34 → J18', 'GND'], why: ['Stromkreis', 'ohne Rückweg', 'LED aus'] },
        ]
        cards.forEach((card, index) => {
            const expected = expectedCards[index]
            expect(card.get('h4').text()).toBe(expected.title)
            expect(card.text().trim().startsWith(String(index + 1))).toBe(true)
            expect(card.text()).toContain(expected.endpoints)
            for (const fact of expected.facts) {
                expect(card.text()).toContain(fact)
            }
            expect(card.text()).toContain('So steckst du')
            expect(card.text()).toContain('Warum')
            const whyPart = card.text().split('Warum:')[1] ?? ''
            expect(whyPart.trim().length).toBeGreaterThan(20)
            for (const token of expected.why) {
                expect(whyPart).toContain(token)
            }
            expect(card.findAll('button')).toHaveLength(0)
        })
        expect(cards[3].text()).toContain('USB erst nach der Kontrolle wieder ein')
        const joinedSteps = cards.map(card => card.text()).join('\n')
        expect(joinedSteps).not.toContain('E30')
        expect(joinedSteps).not.toContain('D35')
        expect(joinedSteps).not.toContain('D36')
        expect(guide.get('svg[role="img"]').attributes('viewBox')).toBe('0 0 889 378')
        expect(guide.get('svg[role="img"]').attributes('aria-label')).toContain('GP15')
        expect(guide.find('[data-column="41"]').exists()).toBe(true)
        expect(guide.findAll('button')).toHaveLength(0)
        expect(section.text()).not.toContain('GPT-15')
    })

    it('shows 6.3 Programm & Test with complete code, cleanup notes and Solltest while keeping page 5 unchanged', async () => {
        const wrapper = mountAttached(RaspberryPiButtonLedExplanation, { props: { locationQuery: { page: 'erweiterung-programm' } } })
        await flushPromises()

        const section = wrapper.get('section[aria-labelledby="button-led-extension-title"]')
        expect(section.get('h2').text()).toBe('Programm & Test')
        expect(topCurrent(wrapper)).toBe('6 · Erweiterung')
        expect(subCurrent(wrapper)).toBe('6.3 · Programm & Test')
        expect(section.find('[aria-label="Simulation des Momenttasters"]').exists()).toBe(false)

        const codeCard = section.get('figure[aria-labelledby="button-led-extension-code-title"]')
        const program = codeCard.get('pre.button-led-code code').element.textContent ?? ''
        expect(codeCard.get('pre').element.closest('details')).toBeNull()
        expect(program).toContain('from machine import Pin\nfrom time import sleep')
        expect(program).toContain('led = Pin("LED", Pin.OUT)\nbutton = Pin(13, Pin.IN)\nled_15 = Pin(15, Pin.OUT)')

        const startupOff = program.indexOf('led_15.off()')
        const startupOn = program.indexOf('led.on()\nsleep(1)\nled.off()')
        expect(startupOff).toBeGreaterThan(program.indexOf('led_15 = Pin(15, Pin.OUT)'))
        expect(startupOff).toBeLessThan(startupOn)

        expect(program).toMatch(/try:\n[^\n]*\n {4}while True:\n {8}if button\.value\(\) == 0:\n {12}led\.on\(\)\n {12}led_15\.on\(\)\n {8}else:\n {12}led\.off\(\)\n {12}led_15\.off\(\)/)
        const tryComment = program.split('try:')[1].split('while True:')[0]
        expect(tryComment.toLowerCase()).not.toContain('blink')
        expect(program).toContain('except KeyboardInterrupt:\n    print("Programm beendet.")')
        expect(program).toMatch(/finally:\n {4}led_15\.off\(\)\n[^\n]*\n {4}led\.on\(\)\n {4}sleep\(0\.5\)\n {4}led\.off\(\)$/)

        const numberedLines = codeCard.get('ol.button-led-line-numbers').findAll('li').map(line => Number(line.text()))
        expect(numberedLines).toEqual(program.split('\n').map((_, index) => index + 1))

        const programSection = section.get('section[aria-labelledby="button-led-ext-program-title"]')
        expect(programSection.get('h3').text()).toBe('Programm erweitern')

        // Three compact explanation cards first, then one clear paste instruction and the unchanged code card (no second list).
        const programCardLists = programSection.findAll('ul')
        expect(programCardLists).toHaveLength(1)
        const programCards = programCardLists[0].findAll('li')
        expect(programCards).toHaveLength(3)
        const expectedProgramCards = [
            { title: '1 · Ausgang', tokens: ['Pin(15, Pin.OUT)'], sentence: 'GP15 steuert die rote LED.' },
            { title: '2 · Taster', tokens: ['led_15.on()', 'led_15.off()'], sentence: 'Drücken: an. Loslassen: aus.' },
            { title: '3 · Programmende', tokens: ['finally'], sentence: 'Strg+C: Die rote LED geht sofort aus.' },
        ]
        expectedProgramCards.forEach((expected, index) => {
            const card = programCards[index]
            expect(card.get('h4').text()).toBe(expected.title)
            for (const token of expected.tokens) {
                expect(card.text()).toContain(token)
            }
            expect(card.text()).toContain(expected.sentence)
            expect(card.findAll('p')).toHaveLength(0)
            expect(card.findAll('li')).toHaveLength(0)
        })
        expect(programCards[2].element.compareDocumentPosition(codeCard.element) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
        expect(programSection.text()).toContain('Kopiere diesen vollständigen Code in Thonny und ersetze damit dein bisheriges Programm.')
        expect(programSection.text()).not.toContain('Neuer Ausgang')
        expect(programSection.text()).not.toContain('Tasterabfrage')
        expect(programSection.text()).not.toContain('10-kΩ-Pull-up')
        expect(programSection.text()).not.toContain('physischer Pin 20')

        const checkSection = section.get('section[aria-labelledby="button-led-ext-check-title"]')
        expect(checkSection.text()).toContain('Vergleiche den Aufbau mit 6.2, bevor du USB anschließt.')
        expect(checkSection.findAll('p')).toHaveLength(1)
        expect(checkSection.findAll('ul')).toHaveLength(0)
        expect(checkSection.findAll('ol')).toHaveLength(1)
        expect(checkSection.text()).not.toMatch(/A35|I20 → E35|E41 → H34/)

        const testCards = checkSection.findAll('ol')[0].findAll('li')
        expect(testCards).toHaveLength(4)
        expect(testCards.map(card => card.get('h4').text())).toEqual(['Starten', 'Drücken', 'Loslassen', 'Beenden'])
        expect(checkSection.find('p').element.compareDocumentPosition(testCards[0].element) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()

        expect(testCards[0].text()).toContain('Taster nicht drücken')
        expect(testCards[0].findAll('dt').map(item => item.text())).toEqual(['Eingebaute LED', 'Rote LED'])
        expect(testCards[0].findAll('dd').map(item => item.text())).toEqual(['1 s an', 'aus'])

        expect(testCards[1].text()).toContain('hältst')
        expect(testCards[1].findAll('dt').map(item => item.text())).toEqual(['Eingebaute LED', 'Rote LED'])
        expect(testCards[1].findAll('dd').map(item => item.text())).toEqual(['an', 'an'])

        expect(testCards[2].findAll('dt').map(item => item.text())).toEqual(['Eingebaute LED', 'Rote LED'])
        expect(testCards[2].findAll('dd').map(item => item.text())).toEqual(['aus', 'aus'])

        expect(testCards[3].text()).toContain('Strg+C bei gedrücktem Taster')
        expect(testCards[3].text()).toContain('gedrücktem Taster')
        expect(testCards[3].findAll('dt').map(item => item.text())).toEqual(['Rote LED', 'Eingebaute LED'])
        const stopValues = testCards[3].findAll('dd').map(item => item.text())
        expect(stopValues[0]).toContain('sofort aus')
        expect(stopValues[1]).toContain('0,5 s')
        expect(stopValues[1]).toContain('dann aus')
        expect(testCards[3].text()).toContain('Programm beendet.')

        // Sibling page 5 keeps its original program without the extension pin.
        await findButton(wrapper, '5 · Programmierung').trigger('click')
        expect(wrapper.emitted('navigate')?.at(-1)).toEqual([{ page: 'programmierung' }])
        await wrapper.setProps({ locationQuery: { page: 'programmierung' } })
        await nextTick()
        expect(wrapper.get('h2').text()).toBe('Programmierung')
        const baseProgram = wrapper.get('pre.button-led-code code').element.textContent ?? ''
        expect(baseProgram).toContain('led = Pin("LED",Pin.OUT)')
        expect(baseProgram).not.toContain('led_15')
    })

    it('opens 6.4 as a deep link and simulates both LEDs when pressing and releasing the button', async () => {
        const { wrapper } = await mountRoutedLesson(`${lessonPath}?seite=erweiterung-test`)

        const simulation = wrapper.get('section[aria-labelledby="button-led-extension-title"]')
        expect(simulation.get('h2').text()).toBe('LED testen')
        expect(simulation.find('[data-usb-cable="connected"]').exists()).toBe(true)
        const boardLed = simulation.get('[data-board-led]')
        const redLed = simulation.get('[data-external-led-body]')
        const status = simulation.get('[role="status"]')
        expect(boardLed.attributes('data-board-led')).toBe('aus')
        expect(redLed.attributes('data-external-led-body')).toBe('aus')

        await findButton(simulation, 'Gedrückt').trigger('click')
        expect(boardLed.attributes('data-board-led')).toBe('an')
        expect(redLed.attributes('data-external-led-body')).toBe('an')
        expect(status.text()).toContain('GP13 = 0 (LOW)')

        await findButton(simulation, 'Losgelassen').trigger('click')
        expect(boardLed.attributes('data-board-led')).toBe('aus')
        expect(redLed.attributes('data-external-led-body')).toBe('aus')
        expect(status.text()).toContain('GP13 = 1 (HIGH)')
    })
})

describe('RaspberryPiButtonLedExplanation – PDF-Download', () => {
    it.each([false, true])('offers Button & LED - Teil 1 als PDF above project navigation (embedded: %s)', async embedded => {
        const wrapper = mountAttached(RaspberryPiButtonLedExplanation, { props: { embedded } })
        await flushPromises()

        const pdf = wrapper.get('a[download="button-led.pdf"]')
        expect(pdf.text()).toBe('Button & LED - Teil 1 als PDF')
        expect(pdf.attributes('download')).toBe('button-led.pdf')
        expect(pdf.attributes('target')).toBe('_blank')
        expect(pdf.attributes('rel')).toBe('noopener')
        expect(pdf.attributes('href')).toMatch(/\/button-led\.pdf(?:\?.*)?$/)

        const pageNav = wrapper.get('nav[aria-label="Projektseiten"]')
        expect(pdf.element.compareDocumentPosition(pageNav.element) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()

        if (embedded) {
            expect(wrapper.find('h1').exists()).toBe(false)
        } else {
            expect(wrapper.get('h1').text()).toBe('Button & LED - Teil 1')
            expect(wrapper.get('h1').element.compareDocumentPosition(pdf.element) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
        }
    })
})
