import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { DOMWrapper, flushPromises, mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import { createMemoryHistory, createRouter, RouterLink, RouterView } from 'vue-router'
import { routes } from '../../../../../../resources/routes/admin.js'
import { roomPlanPracticalScore, roomPlanTaskSteps } from '@/pages/admin/teachingTools/networkRoomPlanTasks'
import { formatPoints } from '@/pages/admin/teachingTools/networkTestDisplay'
import { teachingExplanationCategories, teachingExplanations } from '@/helpers/teachingExplanations'
import DatabaseWorkshop from '@/pages/admin/teachingTools/DatabaseWorkshop.vue'
import DatabaseLearningLab from '@/pages/admin/teachingTools/DatabaseLearningLab.vue'
import RaspberryPiLearningLab from '@/pages/admin/teachingTools/RaspberryPiLearningLab.vue'
import raspberryPiStartPdfUrl from '@/pages/admin/teachingTools/erste-schritte-raspberry-pi-pico-2.pdf?inline'
import { useAdminStore } from '@/stores/admin/AdminStore'

vi.mock('@/pages/admin/teachingTools/MultipleChoiceWorkspace.vue', () => ({
    default: { template: '<div data-test="mc-workspace">Vorhandener MC-Workflow</div>' },
}))
vi.mock('@/pages/admin/teachingTools/NumberSystemsGame.vue', () => ({
    default: { template: '<div data-test="number-systems">Signal Null · Neues Abenteuer</div>' },
}))

const wrappers = []
const examsEndpoint = '/api/admin/teaching-tools/tests/networks/exams'
const simulatorEndpoint = '/api/admin/teaching-simulator'
const deviceQuestionsEndpoint = '/api/admin/teaching-tools/tests/networks/device-questions'
const additionalQuestionsEndpoint = '/api/admin/teaching-tools/tests/networks/additional-questions'
const networkQuestionsPath = '/admin/teaching-tools/tests/networks/questions'
const networkExamSettings = { courses: [], room_plans: [], pool_sizes: { device: 5, additional: 0 }, timezone: 'Europe/Vienna', tests: [] }
beforeEach(() => {
    vi.stubGlobal('axios', {
        get: vi.fn(async (url: string) => {
            if (url === examsEndpoint) return { data: networkExamSettings }
            if (url === deviceQuestionsEndpoint) return { data: { school_id: 21, manageable_school_ids: [21], questions: [] } }
            if (url === additionalQuestionsEndpoint) return { data: [] }
            return { data: {} }
        }),
        post: vi.fn(), delete: vi.fn(),
    })
})

it('uses the seven fixed practical weights and preserves exact points for fractional maxima', () => {
    const completion = Object.fromEntries(roomPlanTaskSteps.map(({ id }) => [id, true]))
    const complete = roomPlanPracticalScore(30, completion)
    expect(complete.criteria.map(({ weight }) => weight)).toEqual([10, 10, 22, 16, 10, 10, 22])
    expect(complete.criteria.map(({ points }) => points)).toEqual(['3', '3', '6.6', '4.8', '3', '3', '6.6'])
    expect(complete.earned).toBe('30')
    const partial = roomPlanPracticalScore(12.345, { ...completion, ducts: false, furniture: false })
    expect(partial.earned).toBe('8.3946')
    expect(partial.criteria[2]).toMatchObject({ fulfilled: false, points: '2.7159' })
    expect(formatPoints(partial.criteria[2].points)).toBe('2,7159 Punkte')
    expect(roomPlanPracticalScore(0, completion).earned).toBe('0')
})
const navigationButton = defineComponent({
    props: ['to'],
    setup(props, { slots, attrs }) {
        return () => props.to
            ? h(RouterLink, { ...attrs, to: props.to }, slots.default)
            : h('button', { ...attrs, type: attrs.type ?? 'button' }, slots.default?.())
    },
})
const navigationCard = defineComponent({
    props: ['to'],
    setup(props, { slots }) {
        return () => props.to ? h(RouterLink, { to: props.to }, slots.default) : h('div', slots.default?.())
    },
})

afterEach(() => {
    wrappers.splice(0).forEach(wrapper => wrapper.unmount())
    window.localStorage.clear()
    vi.unstubAllGlobals()
})

async function renderTools(path, deliveryMode = 'mailpit', userId?: number, roles = ['teacher'], tileNavigation = false, pilotAvailable = false) {
    const router = createRouter({ history: createMemoryHistory(), routes: routes.filter(route => route.path.startsWith('/admin/teaching-tools')) })
    await router.push(path)
    await router.isReady()
    const wrapper = mount(RouterView, {
        attachTo: document.body,
        global: { plugins: [router, createTestingPinia({ createSpy: vi.fn, initialState: {
            AdminAdminStore: { config: {
                roles, teaching_email_delivery: { mode: deliveryMode }, user: { id: userId, school_id: 21 },
                admin_tile_navigation_enabled: tileNavigation,
                database_lab_pilot_available: pilotAvailable,
            } },
        } })], stubs: { AdminPageHeader: true, 'v-btn': navigationButton, 'v-card': navigationCard,
            'v-overlay': { props: ['modelValue'], template: '<div v-if="modelValue"><slot /></div>' },
            'v-sheet': { template: '<div><slot /></div>' }, 'v-container': { template: '<div><slot /></div>' },
            'v-dialog': { props: ['modelValue'], emits: ['update:modelValue'], template: `
                <slot name="activator" :props="{ onClick: () => $emit('update:modelValue', true) }" />
                <div v-if="modelValue" v-bind="$attrs" role="dialog"><slot /></div>
            ` } } },
    })
    wrappers.push(wrapper)
    await flushPromises()
    return { wrapper, router }
}

async function selectOptionByText(select, label: string) {
    const option = select.findAll('option').find(item => item.text() === label)!
    await select.setValue(option.attributes('value'))
}

function stubQuestionAxios({ deviceGet, additionalGet, schools = [], ...methods }: Record<string, any>) {
    return {
        get: vi.fn((url: string) => {
            const path = url.split('?')[0]
            if (url.includes('school_options=1')) return Promise.resolve({ data: { schools } })
            if (path === deviceQuestionsEndpoint) return deviceGet(url)
            if (path === additionalQuestionsEndpoint) return additionalGet(url)
            if (url === examsEndpoint) return Promise.resolve({ data: networkExamSettings })
            return Promise.resolve({ data: {} })
        }),
        post: vi.fn(),
        put: vi.fn(),
        delete: vi.fn(),
        ...methods,
    }
}

function expectSingleQuestionsView(wrapper) {
    expect(wrapper.get('h1').text()).toBe('Fragen')
    expect(wrapper.find('nav[aria-label="Fragenbereiche"]').exists()).toBe(false)
    expect(wrapper.find('[role="tablist"], .v-tabs').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('Fragen zu Geräten')
    expect(wrapper.text()).not.toContain('Weitere Fragen')
}

async function measureRoomPlan(wrapper) {
    const layer = wrapper.get('[aria-label="Geräte im Grundriss"]').element
    Object.defineProperty(layer, 'offsetWidth', { value: 800 })
    layer.getBoundingClientRect = () => new DOMRect(0, 0, 800, 450)
    const rooms = wrapper.findAll('.network-floor__room')
    const layout = [
        [[0, 0, 399, 148], [369, 59, 30, 30]],
        [[0, 150, 399, 149], [369, 209, 30, 30]],
        [[0, 301, 399, 149], [369, 361, 30, 30]],
        [[401, 0, 399, 450], [585, 420, 30, 30]],
    ] as const
    rooms.forEach((room, index) => {
        const [bounds, door] = layout[index]
        room.element.getBoundingClientRect = () => new DOMRect(...bounds)
        room.get('.network-floor__door').element.getBoundingClientRect = () => new DOMRect(...door)
    })
    window.dispatchEvent(new Event('resize'))
    await flushPromises()
}

describe('Teaching tools navigation', () => {
    it.each([false, true])('shows the phpMyAdmin pilot in table design only when enabled (%s)', async (pilotAvailable) => {
        const { wrapper } = await renderTools('/admin/teaching-tools/explanations/databases', 'mailpit', 42, ['admin'], true, pilotAvailable)
        const lab = wrapper.get('article[aria-labelledby="database-lab-title"]')

        expect(lab.find('a[target="_blank"]').exists()).toBe(false)
        await lab.get('[aria-label="Lernteile"]').findAll('button')[1].trigger('click')

        const pilot = lab.find('a[target="_blank"]')
        expect(pilot.exists()).toBe(pilotAvailable)
        if (pilotAvailable) {
            expect(pilot.attributes('href')).toBe('/admin/teaching-tools/database-lab-pilot')
            expect(pilot.attributes('rel')).toBe('noopener noreferrer')
        }
    })

    it('teaches database keys and selection with the same book records', async () => {
        const { wrapper } = await renderTools('/admin/teaching-tools/explanations/databases')
        const lab = wrapper.get('article[aria-labelledby="database-lab-title"]')

        await lab.get('.search-line button').trigger('click')
        expect(lab.get('.search-result').text()).toContain('Verfügbar: Nein')

        const steps = lab.get('[aria-label="Lernschritte"]')
        await steps.findAll('button')[2].trigger('click')
        const next = lab.get('.lesson-actions button.primary')
        expect(lab.get('h2').text()).toBe('Was ist ein Primärschlüssel?')
        expect(lab.find('fieldset').exists()).toBe(false)
        expect(lab.find('legend').exists()).toBe(false)
        expect(lab.text()).toContain('Zwei Schlüsselfelder')
        expect(next.attributes('disabled')).toBeUndefined()

        await lab.get('[aria-label="Lernteile"]').findAll('button')[3].trigger('click')
        await lab.get('[aria-label="Lernschritte"]').findAll('button')[3].trigger('click')
        expect(lab.get('h2').text()).toBe('Passende Datensätze auswählen')
        const controls = lab.get('[aria-label="Abfrage ausprobieren"]')
        const controlSelect = (label: string) => controls.findAll('label').find(item => item.text().startsWith(label))!.get('select')
        const pageInput = controls.findAll('label').find(item => item.text().startsWith('Seitenzahl'))!.get('input')
        expect(controls.text()).not.toContain('Höchstens')
        expect(lab.find('.challenge-status').exists()).toBe(false)
        await controlSelect('Genre').setValue('Abenteuer')
        await pageInput.setValue('250')
        await selectOptionByText(controlSelect('Ausgabe'), 'Nur Titel')
        expect(lab.get('[aria-label="SQL-Abfrage"]').text()).toMatch(/SELECT titel\s+FROM buecher\s+WHERE genre = 'Abenteuer' AND seitenanzahl <= 250/)
        const resultTables = lab.get('.query-tables').findAll('table')
        expect(resultTables.at(-1)!.get('caption').text()).toContain('1 von 5')
        expect(resultTables.at(-1)!.get('tbody').text()).toBe('Der geheime Garten')
    })

    it.each([false, true])('uses one module navigation on every reachable section (V4 = %s)', async (v4) => {
        const { wrapper, router } = await renderTools('/admin/teaching-tools', 'mailpit', undefined, ['super_admin'], v4)
        const moduleRoutes = routes.filter(route => route.path.startsWith('/admin/teaching-tools/') && !route.redirect && !route.path.includes('/:probe'))

        for (const { path } of moduleRoutes) {
            await router.push(path)
            await flushPromises()

            const section = path.split('/')[3]
            const nav = wrapper.get('.teaching-nav')
            expect(nav.findAll('[aria-pressed="true"]')).toHaveLength(1)
            expect(nav.get('[aria-pressed="true"]').attributes('href')).toBe(`/admin/teaching-tools/${section}`)
            expect(wrapper.find('.teaching-page--v4').exists()).toBe(v4)
            expect(wrapper.find('admin-page-header-stub').exists()).toBe(!v4)
        }
    })

    it('restores the saved room plan and zoom for the same user after a new mount', async () => {
        const path = '/admin/teaching-tools/tests/networks/build-network/room-plan/1'
        const { wrapper } = await renderTools(path, 'mailpit', 1)
        const palette = wrapper.get('[aria-label="Geräteauswahl"]')
        await palette.findAll('button[aria-pressed]').find(button => button.text() === 'Router')!.trigger('click')
        await wrapper.get('[aria-label="Geräte im Grundriss"]').trigger('keydown.enter')
        await wrapper.get('[aria-label="Grundriss vergrößern"]').trigger('click')
        const marker = '[aria-label="Router im Grundriss"]'
        const position = wrapper.get(marker).attributes('style')

        const { wrapper: restored } = await renderTools(path, 'mailpit', 1)
        expect(restored.get(marker).attributes('style')).toBe(position)
        expect(restored.get('[aria-label="Zoomstufe"]').text()).toBe('105 %')

        const { wrapper: otherUser } = await renderTools(path, 'mailpit', 2)
        expect(otherUser.find(marker).exists()).toBe(false)
        expect(otherUser.get('[aria-label="Zoomstufe"]').text()).toBe('100 %')
    })

    it('previews devices before placing them and snaps cable ducts and outlets into position', async () => {
        const path = '/admin/teaching-tools/tests/networks/build-network/room-plan/1'
        const { wrapper } = await renderTools(path)
        await measureRoomPlan(wrapper)
        const layer = wrapper.get('[aria-label="Geräte im Grundriss"]')
        const palette = wrapper.get('[aria-label="Geräteauswahl"]')
        const deviceButton = label => palette.findAll('button').find(button => button.text() === label)!
        const preview = '.network-floor__placement-preview'
        const move = (clientX, clientY) => layer.trigger('pointermove', { pointerType: 'mouse', clientX, clientY })
        const hitTest = vi.spyOn(document, 'elementFromPoint').mockReturnValue(layer.element)
        try {
            await deviceButton('Kabelkanal').trigger('click')
            await move(140, 94)
            expect(layer.find(preview).exists()).toBe(false)
            await move(140, 13)
            expect(layer.get(preview).attributes('data-wall')).toBe('north-office-1')
            expect(layer.find('[data-placement-id]').exists()).toBe(false)
            await layer.trigger('click', { clientX: 140, clientY: 13 })
            expect(layer.find(preview).exists()).toBe(false)
            const channel = layer.get('[data-placement-id][data-wall="north-office-1"]')

            await deviceButton('Einfache Netzwerkdose').trigger('click')
            await move(140, 13)
            expect(layer.get(preview).attributes('data-channel-id')).toBe(channel.attributes('data-placement-id'))
            await layer.trigger('pointerleave')
            expect(layer.find(preview).exists()).toBe(false)

            await deviceButton('Switch').trigger('click')
            await move(600, 180)
            expect(layer.get(preview).text()).toBe('Switch')
            expect(layer.findAll('[data-placement-id]')).toHaveLength(1)
            await layer.trigger('click', { clientX: 600, clientY: 180 })
            expect(layer.find(preview).exists()).toBe(false)
            expect(layer.findAll('[data-placement-id]')).toHaveLength(2)

            const routerButton = deviceButton('Router')
            routerButton.element.setPointerCapture = vi.fn()
            const pointer = { pointerId: 1, isPrimary: true, pointerType: 'mouse', button: 0 }
            await routerButton.trigger('pointerdown', { ...pointer, clientX: 50, clientY: 510 })
            await routerButton.trigger('pointermove', { ...pointer, clientX: 600, clientY: 240 })
            expect(layer.get(preview).text()).toBe('Router')
            await routerButton.trigger('pointerup', { ...pointer, clientX: 600, clientY: 240 })
            expect(layer.find(preview).exists()).toBe(false)
            expect(layer.findAll('[data-placement-id]')).toHaveLength(3)
        } finally {
            hitTest.mockRestore()
        }
    })

    it('closes photo previews and hides device hover hints while a device is selected', async () => {
        const path = '/admin/teaching-tools/tests/networks/build-network/room-plan/1'
        window.localStorage.setItem('schooltool:network-room-plan:v1:1:21:1', JSON.stringify({
            placements: [{ id: 1, deviceId: 'router', x: .25, y: .8 }],
            connections: [],
        }))
        const { wrapper } = await renderTools(path, 'mailpit', 1)
        const palette = wrapper.get('[aria-label="Geräteauswahl"]')
        const deviceButton = label => palette.findAll('button').find(button => button.text() === label)!
        const routerItem = new DOMWrapper(deviceButton('Router').element.closest('.network-device-photo__item')!)
        const routerPhoto = '[aria-label="Foto: Router"]'
        const router = wrapper.get('[data-placement-id="1"]')
        const hover = () => routerItem.trigger('pointerenter', { pointerType: 'mouse', buttons: 0 })
        await hover()
        expect(routerItem.find(routerPhoto).exists()).toBe(true)
        expect(router.attributes('title')).toBe('Router')

        await deviceButton('Switch').trigger('click')
        expect(routerItem.find(routerPhoto).exists()).toBe(false)
        expect(router.attributes('title')).toBeUndefined()
        await hover()
        expect(routerItem.find(routerPhoto).exists()).toBe(false)

        await deviceButton('Switch').trigger('click')
        await hover()
        expect(routerItem.find(routerPhoto).exists()).toBe(true)
        expect(router.attributes('title')).toBe('Router')
    })

    it('clears the saved room plan only after confirming the reset', async () => {
        const path = '/admin/teaching-tools/tests/networks/build-network/room-plan/1'
        const draftKey = 'schooltool:network-room-plan:v1:1:21:1'
        const savedDraft = JSON.stringify({
            floorLayoutVersion: 2,
            zoom: 120,
            placements: [
                { id: 1, deviceId: 'workstation', x: .2, y: .2 },
                { id: 2, deviceId: 'cable-duct', wallId: 'south-server', x: .2, y: 1 },
                { id: 3, deviceId: 'network-outlet', channelId: 2, channelPosition: .5 },
                { id: 4, deviceId: 'server-rack', x: .25, y: .8, rackModules: ['patch-panel', 'switch'] },
            ],
            connections: [{ id: 1, start: { placementId: 1, index: 0 }, end: { placementId: 3, index: 0 } }],
        })
        window.localStorage.setItem(draftKey, savedDraft)
        const { wrapper } = await renderTools(path, 'mailpit', 1)
        const resetButton = wrapper.get('header').findAll('button').find(button => button.text() === 'Raumplan zurücksetzen')!
        const dialogSelector = '[role="dialog"][aria-labelledby="ground-floor-reset-title"]'
        const planDevices = '[aria-label="Geräte im Grundriss"] [data-placement-id]'

        await resetButton.trigger('click')
        expect(window.localStorage.getItem(draftKey)).toBe(savedDraft)
        await wrapper.get(dialogSelector).findAll('button').find(button => button.text() === 'Abbrechen')!.trigger('click')
        expect(wrapper.find(dialogSelector).exists()).toBe(false)
        expect(wrapper.findAll(planDevices)).toHaveLength(4)
        expect(wrapper.get('[aria-label="Zoomstufe"]').text()).toBe('120 %')

        await resetButton.trigger('click')
        await wrapper.get(dialogSelector).findAll('button').find(button => button.text() === 'Raumplan zurücksetzen')!.trigger('click')
        expect(wrapper.find(dialogSelector).exists()).toBe(false)
        expect(wrapper.findAll(planDevices)).toHaveLength(0)
        expect(wrapper.get('[aria-label="Zoomstufe"]').text()).toBe('100 %')
        expect(JSON.parse(window.localStorage.getItem(draftKey)!)).toMatchObject({ placements: [], connections: [], zoom: 100 })

        const { wrapper: restored } = await renderTools(path, 'mailpit', 1)
        expect(restored.findAll(planDevices)).toHaveLength(0)
        expect(restored.get('[aria-label="Zoomstufe"]').text()).toBe('100 %')
    })

    it('marks completed work cards and removes the checks when the plan no longer meets a step', async () => {
        const path = '/admin/teaching-tools/tests/networks/build-network/room-plan/1'
        const patchPort = (slot, port) => ({ slot, port })
        const clientIds = [1, 2, 3, 4, 5, 14]
        const outlets = [[30, 0], [30, 1], [31, 0], [32, 0], [32, 1], [33, 0]]
        window.localStorage.setItem('schooltool:network-room-plan:v1:1:21:1', JSON.stringify({
            floorLayoutVersion: 2,
            placements: [
                ...[[.1, .18], [.24, .18], [.38, .18], [.1, .52], [.26, .52]].map(([x, y], index) =>
                    ({ id: index + 1, deviceId: 'workstation', x, y })),
                ...[[.65, .2], [.82, .2], [.65, .5], [.82, .5]].map(([x, y], index) =>
                    ({ id: index + 10, deviceId: 'standing-table', x, y })),
                { id: 14, deviceId: 'access-point', x: .7, y: .82 },
                ...['west-office-1', 'west-office-2', 'west-server', 'south-server', 'partition-server-bottom',
                    'partition-server-bottom-foyer'].map((wallId, index) =>
                    ({ id: index + 20, deviceId: 'cable-duct', wallId, x: .5, y: .5 })),
                { id: 30, deviceId: 'double-network-outlet', channelId: 20, channelPosition: .25 },
                { id: 31, deviceId: 'network-outlet', channelId: 20, channelPosition: .75 },
                { id: 32, deviceId: 'double-network-outlet', channelId: 21, channelPosition: .5 },
                { id: 33, deviceId: 'network-outlet', channelId: 25, channelPosition: .5 },
                { id: 40, deviceId: 'server-rack', x: .25, y: .8, rackModules: ['patch-panel', 'switch', 'router', 'server'],
                    rackPatchConnections: [
                        ...clientIds.map((_, port) => ({ start: patchPort(0, port), end: patchPort(1, port) })),
                        { start: patchPort(1, 6), end: patchPort(2, 0) },
                    ] },
                { id: 41, deviceId: 'bundle-outlet', channelId: 23, channelPosition: .5, rackId: 40 },
            ],
            connections: clientIds.map((placementId, port) => ({
                id: port + 1, rackPort: port, start: { placementId, index: 0 },
                end: { placementId: outlets[port][0], index: outlets[port][1] },
            })),
        }))
        const { wrapper } = await renderTools(path, 'mailpit', 1)
        await measureRoomPlan(wrapper)
        const card = wrapper.get('#ground-floor-task-card')
        const steps = wrapper.get('[aria-label="Arbeitsschritte"]').findAll('button')
        const completionText = 'Arbeitsschritt erfüllt'
        expect(steps[1].attributes('color')).toBe('success')
        expect(steps[1].attributes('aria-pressed')).toBe('false')
        expect(steps[1].attributes('aria-label')).toContain('erfüllt')
        expect(steps[6].attributes('color')).toBe('primary')
        for (const step of [1, 2, 3, 4, 5, 6]) {
            await steps[step - 1].trigger('click')
            expect(card.text(), `Schritt ${step}`).toContain(completionText)
        }
        await steps[6].trigger('click')
        expect(card.text()).not.toContain(completionText)

        const actions = new DOMWrapper(document.body)
        await wrapper.get('[data-placement-id="40"]').trigger('click')
        await actions.get('#network-floor-marker-actions button').trigger('click')
        const dialog = wrapper.get('[role="dialog"]')
        await dialog.findAll('button').find(button => button.text() === 'Patchkabel ein-/ausstecken')!.trigger('click')
        await dialog.get('[aria-label="Platz 2, Switch, Buchse 8"]').trigger('click')
        await dialog.get('[aria-label="Platz 4, Datenserver, Buchse 1"]').trigger('click')
        expect(card.text()).not.toContain(completionText)
        await dialog.findAll('button').find(button => button.text() === 'Speichern')!.trigger('click')
        expect(card.text()).toContain(completionText)
        expect(steps[6].attributes('color')).toBe('success')

        await wrapper.get('[data-placement-id="40"]').trigger('click')
        await actions.get('#network-floor-marker-actions button').trigger('click')
        const reopenedDialog = wrapper.get('[role="dialog"]')
        await reopenedDialog.get('[aria-label="Patchkabel zwischen Platz 2, Switch, Buchse 8 und Platz 4, Datenserver, Buchse 1 entfernen"]')
            .trigger('click')
        await reopenedDialog.findAll('button').find(button => button.text() === 'Speichern')!.trigger('click')
        expect(wrapper.get('[aria-label="Netzwerkstatus"]').text()).toMatch(
            /^LAN\s*aktivWLAN\s*aktivInternet\s*aktivDatenserver\s*nicht erreichbar$/,
        )
        expect(card.text()).not.toContain(completionText)
        expect(steps[6].attributes('color')).toBe('primary')

        await wrapper.get('[data-placement-id="33"]').trigger('click')
        await actions.get('#network-floor-marker-actions [aria-label="Einfache Netzwerkdose entfernen"]').trigger('click')
        expect(steps[2].attributes('color')).toBe('success')
        expect(steps[3].attributes('color')).toBe('primary')

        await wrapper.get('[data-placement-id="1"]').trigger('click')
        await actions.get('#network-floor-marker-actions [aria-label="Arbeitsplatz entfernen"]').trigger('click')
        expect(card.text()).not.toContain(completionText)
        expect(steps[6].attributes('color')).toBe('primary')
        await steps[0].trigger('click')
        expect(card.text()).not.toContain(completionText)
        await steps[6].trigger('click')
        expect(card.text()).not.toContain(completionText)
    })

    it('confirms rack component removal before disconnecting its patch cables', async () => {
        const path = '/admin/teaching-tools/tests/networks/build-network/room-plan/1'
        window.localStorage.setItem('schooltool:network-room-plan:v1:1:21:1', JSON.stringify({
            placements: [{ id: 1, deviceId: 'server-rack', x: .25, y: .8 }],
            connections: [],
        }))
        const { wrapper } = await renderTools(path, 'mailpit', 1)
        await wrapper.get('[data-placement-id="1"]').trigger('click')
        await new DOMWrapper(document.body).get('#network-floor-marker-actions button').trigger('click')
        const dialog = wrapper.get('[role="dialog"]')
        const button = label => dialog.findAll('button').find(candidate => candidate.text() === label)
        const patchButton = () => button('Patchkabel ein-/ausstecken')

        expect(patchButton()).toBeUndefined()
        await button('Switch')!.trigger('click')
        await dialog.get('[aria-label="Platz 3, frei"]').trigger('click')
        expect(patchButton()).toBeUndefined()
        await button('Router')!.trigger('click')
        await dialog.get('[aria-label="Platz 5, frei"]').trigger('click')
        await patchButton()!.trigger('click')
        expect(dialog.get('[aria-label="Buchsen auf Platz 3"]').exists()).toBe(true)

        const switchPort = '[aria-label="Platz 3, Switch, Buchse 1"]'
        const routerPort = '[aria-label="Platz 5, Router, Buchse 1"]'
        const cable = '[aria-label="Patchkabel zwischen Platz 3, Switch, Buchse 1 und Platz 5, Router, Buchse 1 entfernen"]'
        await dialog.get(switchPort).trigger('click')
        await dialog.get(routerPort).trigger('click')
        const removeRouter = '[aria-label="Router aus Platz 5 entfernen"]'
        const confirmation = () => wrapper.get('[role="dialog"][aria-labelledby="network-rack-remove-title"]')

        await dialog.get(removeRouter).trigger('click')
        expect(confirmation().text()).toContain('Router aus Platz 5 entfernen?')
        expect(dialog.find(cable).exists()).toBe(true)
        await confirmation().findAll('button').find(candidate => candidate.text() === 'Abbrechen')!.trigger('click')
        expect(dialog.find(removeRouter).exists()).toBe(true)
        expect(dialog.find(cable).exists()).toBe(true)

        await dialog.get(removeRouter).trigger('click')
        await confirmation().findAll('button').find(candidate => candidate.text() === 'Entfernen')!.trigger('click')
        expect(dialog.find(cable).exists()).toBe(false)
        expect(patchButton()).toBeUndefined()
        expect(dialog.find('[aria-label="Buchsen auf Platz 3"]').exists()).toBe(false)
        await button('Router')!.trigger('click')
        await dialog.get('[aria-label="Platz 5, frei"]').trigger('click')
        expect(patchButton()!.attributes('aria-pressed')).toBe('false')
        await patchButton()!.trigger('click')
        expect(dialog.find(routerPort).exists()).toBe(true)
        expect(dialog.find(cable).exists()).toBe(false)
    })

    it('updates the internet cloud immediately when the switch-to-router cable is added or removed', async () => {
        const path = '/admin/teaching-tools/tests/networks/build-network/room-plan/1'
        window.localStorage.setItem('schooltool:network-room-plan:v1:1:21:1', JSON.stringify({
            placements: [
                { id: 1, deviceId: 'server-rack', x: .25, y: .8, rackModules: ['switch'] },
                { id: 2, deviceId: 'router', x: .4, y: .8 },
            ],
            connections: [],
        }))
        const { wrapper } = await renderTools(path, 'mailpit', 1)
        const internet = wrapper.get('[role="status"][aria-label="Netzwerkstatus"]')
        async function openRack() {
            await wrapper.get('[data-placement-id="1"]').trigger('click')
            await new DOMWrapper(document.body).get('#network-floor-marker-actions button').trigger('click')
            return wrapper.get('[role="dialog"]')
        }
        const clickButton = (scope, label) => scope.findAll('button').find(button => button.text() === label)!.trigger('click')

        expect(internet.text()).toMatch(/Internet\s*inaktiv/)
        const dialog = await openRack()
        await clickButton(dialog, 'Router')
        await dialog.get('button[aria-label="Platz 2, frei"]').trigger('click')
        expect(internet.text()).toMatch(/Internet\s*inaktiv/)
        await clickButton(dialog, 'Patchkabel ein-/ausstecken')
        await dialog.get('[aria-label="Platz 1, Switch, Buchse 1"]').trigger('click')
        await dialog.get('[aria-label="Platz 2, Router, Buchse 1"]').trigger('click')
        expect(internet.text()).toMatch(/Internet\s*aktiv/)
        const { wrapper: restored } = await renderTools(path, 'mailpit', 1)
        expect(restored.get('[role="status"][aria-label="Netzwerkstatus"]').text()).toMatch(/Internet\s*aktiv/)
        await clickButton(dialog, 'Speichern')

        const uplink = '[aria-label="Patchkabel zwischen Platz 1, Switch, Buchse 1 und Platz 2, Router, Buchse 1 entfernen"]'
        const edited = await openRack()
        await edited.get(uplink).trigger('click')
        expect(internet.text()).toMatch(/Internet\s*inaktiv/)
        await clickButton(edited, 'Abbrechen')
        expect(internet.text()).toMatch(/Internet\s*aktiv/)
        const { wrapper: restoredAfterCancel } = await renderTools(path, 'mailpit', 1)
        expect(restoredAfterCancel.get('[role="status"][aria-label="Netzwerkstatus"]').text()).toMatch(/Internet\s*aktiv/)

        const reopened = await openRack()
        await reopened.get(uplink).trigger('click')
        await clickButton(reopened, 'Speichern')
        expect(internet.text()).toMatch(/Internet\s*inaktiv/)
    })

    it('reports LAN, WLAN, internet and data-server reachability along the wired paths', async () => {
        const path = '/admin/teaching-tools/tests/networks/build-network/room-plan/1'
        const endpoint = (slot, port) => ({ slot, port })
        window.localStorage.setItem('schooltool:network-room-plan:v1:1:21:1', JSON.stringify({
            floorLayoutVersion: 2,
            placements: [
                { id: 1, deviceId: 'cable-duct', wallId: 'north-office-1', x: .25, y: 0 },
                { id: 2, deviceId: 'double-network-outlet', channelId: 1, channelPosition: .3 },
                { id: 3, deviceId: 'double-network-outlet', channelId: 1, channelPosition: .7 },
                { id: 4, deviceId: 'workstation', x: .1, y: .2 },
                { id: 5, deviceId: 'standing-table', x: .2, y: .2 },
                { id: 6, deviceId: 'workstation', x: .3, y: .2 },
                { id: 7, deviceId: 'access-point', x: .4, y: .2 },
                { id: 8, deviceId: 'server-rack', x: .25, y: .8, rackModules: ['patch-panel', 'switch', 'router', 'switch', 'server'],
                    rackPatchConnections: [
                        { start: endpoint(0, 0), end: endpoint(3, 0) },
                        { start: endpoint(0, 1), end: endpoint(1, 0) },
                        { start: endpoint(0, 2), end: endpoint(1, 1) },
                        { start: endpoint(0, 3), end: endpoint(1, 2) },
                    ] },
                { id: 9, deviceId: 'cable-duct', wallId: 'south-server', x: .25, y: 1 },
                { id: 10, deviceId: 'bundle-outlet', channelId: 9, channelPosition: .5, rackId: 8 },
                { id: 11, deviceId: 'standing-table', x: .8, y: .2 },
                ...[
                    'east-foyer',
                    'partition-office-1-top-foyer',
                    'partition-office-1-bottom-foyer',
                    'partition-office-2-top-foyer',
                    'partition-office-2-bottom-foyer',
                    'partition-server-top-foyer',
                    'partition-server-bottom-foyer',
                    'partition-server-bottom',
                ].map((wallId, index) => ({ id: 12 + index, deviceId: 'cable-duct', wallId, x: .5, y: .5 })),
            ],
            connections: [
                { id: 1, start: { placementId: 4, index: 0 }, end: { placementId: 2, index: 0 } },
                { id: 2, start: { placementId: 2, index: 1 }, end: { placementId: 5, index: 0 } },
                { id: 3, start: { placementId: 3, index: 0 }, end: { placementId: 6, index: 0 } },
                { id: 4, start: { placementId: 7, index: 0 }, end: { placementId: 3, index: 1 } },
            ],
        }))
        const { wrapper } = await renderTools(path, 'mailpit', 1)
        await measureRoomPlan(wrapper)
        const mark = id => wrapper.get(`[data-placement-id="${id}"]`)
        const actions = new DOMWrapper(document.body)
        const clickButton = (scope, label) => scope.findAll('button').find(button => button.text() === label)!.trigger('click')
        const onlineIds = () => wrapper.findAll('.network-floor__client-connections')
            .map(indicator => indicator.element.parentElement.dataset.placementId)
        const badgeCounts = () => [4, 5, 6, 7, 11].map(id => mark(id).findAll('.network-floor__connection-badge').length)
        const connectionStatus = () => wrapper.get('.network-floor__connection-status').text()
        const activeChannels = () => wrapper.findAll('[data-wall]').filter(marker =>
            marker.attributes('aria-label')?.includes('Verbindung aktiv')).map(marker => marker.attributes('data-placement-id'))
        const workingComponents = dialog => dialog.findAll('button[aria-description="Funktionsfähig"]')
            .map(button => button.attributes('aria-label'))
        const litRackSlots = () => mark(8).findAll('.network-rack-icon > [data-module].is-lit')
            .map(slot => slot.attributes('data-module'))
        const assignedDevices = (dialog) => dialog.get('[aria-labelledby="network-rack-panel-devices"]').findAll('dl > div')
            .map(entry => [entry.get('dt').text(), entry.get('dd').text()])
        async function openRack() {
            await mark(8).trigger('click')
            await clickButton(actions.get('#network-floor-marker-actions'), 'Serverschrank konfigurieren')
            return wrapper.get('[role="dialog"]')
        }

        expect(onlineIds()).toEqual([])
        expect(activeChannels()).toEqual([])
        expect(connectionStatus()).toMatch(/^LAN\s*inaktivWLAN\s*inaktivInternet\s*inaktivDatenserver\s*nicht erreichbar$/)
        expect(mark(7).attributes('aria-label')).not.toContain('mit Internet verbunden')
        expect(mark(4).text()).toBe('Arbeitsplatz 1')
        expect(mark(6).text()).toBe('Arbeitsplatz 2')
        expect(mark(5).text()).toBe('Stehtisch 1')
        const dialog = await openRack()
        expect(dialog.text()).toContain('Eingehende Kabel: 0')
        expect(workingComponents(dialog)).toEqual([])
        expect(dialog.findAll('.rack-module-graphic__status.is-lit')).toHaveLength(0)
        expect(litRackSlots()).toEqual([])
        await clickButton(dialog, 'Patchkabel ein-/ausstecken')
        await dialog.get('[aria-label="Platz 2, Switch, Buchse 4"]').trigger('click')
        await dialog.get('[aria-label="Platz 3, Router, Buchse 1"]').trigger('click')
        expect(connectionStatus()).toMatch(/^LAN\s*inaktivWLAN\s*inaktivInternet\s*aktivDatenserver\s*nicht erreichbar$/)
        expect(workingComponents(dialog)).toEqual(['Platz 2, Switch', 'Platz 3, Router'])
        expect(dialog.findAll('.rack-module-graphic__status.is-lit')).toHaveLength(2)
        expect(litRackSlots()).toEqual(['switch', 'router'])
        expect(activeChannels()).toEqual([])
        await clickButton(dialog, 'Speichern')

        async function placeMissingDuct() {
            await clickButton(wrapper.get('[aria-label="Geräteauswahl"]'), 'Kabelkanal')
            const layer = wrapper.get('[aria-label="Geräte im Grundriss"]')
            const hit = vi.spyOn(document, 'elementFromPoint').mockReturnValue(layer.element)
            try {
                await layer.trigger('click', { clientX: 390, clientY: 28 })
            } finally {
                hit.mockRestore()
            }
            expect(wrapper.find('[data-wall="partition-office-1-top"]').exists()).toBe(true)
        }
        await placeMissingDuct()
        const connectedChannels = ['1', '9', '13', '14', '15', '16', '17', '18', '19', '20']
        expect(activeChannels()).toEqual(connectedChannels)
        expect(onlineIds()).toEqual(['4', '5', '6', '7', '11'])
        expect(badgeCounts()).toEqual([1, 2, 2, 1, 2])
        expect(mark(4).attributes('aria-label')).toContain('per LAN verbunden')
        expect(mark(5).attributes('aria-label')).toContain('mit Internet verbunden')
        expect(mark(7).attributes('aria-label')).toContain('mit Internet verbunden')
        expect(mark(11).attributes('aria-label')).toContain('per WLAN mit Internet verbunden')
        expect(connectionStatus()).toMatch(/^LAN\s*aktivWLAN\s*aktivInternet\s*aktivDatenserver\s*nicht erreichbar$/)

        const connectedDialog = await openRack()
        expect(workingComponents(connectedDialog)).toEqual([
            'Platz 1, Patchpanel, 4 Anschlüsse belegt', 'Platz 2, Switch', 'Platz 3, Router', 'Platz 4, Switch',
        ])
        expect(assignedDevices(connectedDialog)).toEqual([
            ['Buchse 1', 'Arbeitsplatz 1'],
            ['Buchse 2', 'Stehtisch 1'],
            ['Buchse 3', 'Arbeitsplatz 2'],
            ['Buchse 4', 'Access Point 1'],
        ])
        await clickButton(connectedDialog, 'Patchkabel ein-/ausstecken')
        expect(connectedDialog.get('[data-rack-slot="0"] [data-rack-patch-port="2"]').attributes('title')).toBe('Arbeitsplatz 2')
        await connectedDialog.get('[aria-label="Platz 2, Switch, Buchse 5"]').trigger('click')
        await connectedDialog.get('[aria-label="Platz 5, Datenserver, Buchse 1"]').trigger('click')
        expect(connectionStatus()).toMatch(/^LAN\s*aktivWLAN\s*aktivInternet\s*aktivDatenserver\s*erreichbar$/)
        expect(workingComponents(connectedDialog)).toContain('Platz 5, Datenserver')
        expect(connectedDialog.get('[data-rack-slot="4"] .rack-module-graphic__status').classes()).toContain('is-lit')
        expect(litRackSlots()).toEqual(['patch-panel', 'switch', 'router', 'switch', 'server'])
        await clickButton(connectedDialog, 'Speichern')

        const withoutUplinkDialog = await openRack()
        await clickButton(withoutUplinkDialog, 'Patchkabel ein-/ausstecken')
        await withoutUplinkDialog.get('[aria-label="Patchkabel zwischen Platz 2, Switch, Buchse 4 und Platz 3, Router, Buchse 1 entfernen"]')
            .trigger('click')
        expect(connectionStatus()).toMatch(/^LAN\s*aktivWLAN\s*aktivInternet\s*inaktivDatenserver\s*erreichbar$/)
        expect(workingComponents(withoutUplinkDialog)).toEqual([
            'Platz 1, Patchpanel, 4 Anschlüsse belegt', 'Platz 2, Switch', 'Platz 4, Switch', 'Platz 5, Datenserver',
        ])
        expect(withoutUplinkDialog.get('[data-rack-slot="2"] .rack-module-graphic__status').classes()).not.toContain('is-lit')
        expect(litRackSlots()).toEqual(['patch-panel', 'switch', 'switch', 'server'])
        expect(activeChannels()).toEqual(connectedChannels)
        expect(badgeCounts()).toEqual([1, 1, 1, 1, 1])
        expect(mark(5).attributes('aria-label')).toContain('per LAN verbunden')
        expect(mark(11).attributes('aria-label')).toContain('per WLAN verbunden')
        await clickButton(withoutUplinkDialog, 'Abbrechen')
        await mark(4).trigger('click')
        await actions.get('[aria-label="Arbeitsplatz entfernen"]').trigger('click')
        expect(onlineIds()).toEqual(['5', '6', '7', '11'])
        expect(mark(6).text()).toBe('Arbeitsplatz 2')

        const edited = await openRack()
        await edited.get('[aria-label="Patchkabel zwischen Platz 1, Patchpanel, Buchse 4 und Platz 2, Switch, Buchse 3 entfernen"]')
            .trigger('click')
        expect(onlineIds()).toEqual(['5', '6'])
        expect(connectionStatus()).toMatch(/^LAN\s*aktivWLAN\s*inaktivInternet\s*aktivDatenserver\s*erreichbar$/)
        expect(mark(7).attributes('aria-label')).not.toContain('mit Internet verbunden')
        await clickButton(edited, 'Speichern')
        expect(onlineIds()).toEqual(['5', '6'])

        await wrapper.get('[data-wall="partition-office-1-top"]').trigger('click')
        await actions.get('[aria-label="Kabelkanal entfernen"]').trigger('click')
        expect(activeChannels()).toEqual([])
        expect(connectionStatus()).toMatch(/^LAN\s*inaktivWLAN\s*inaktivInternet\s*aktivDatenserver\s*nicht erreichbar$/)
        await placeMissingDuct()
        expect(onlineIds()).toEqual(['5', '6'])

        await mark(10).trigger('click')
        await clickButton(actions.get('#network-floor-marker-actions'), 'Verbindung lösen')
        expect(onlineIds()).toEqual([])
        expect(activeChannels()).toEqual([])
        expect(connectionStatus()).toMatch(/^LAN\s*inaktivWLAN\s*inaktivInternet\s*aktivDatenserver\s*nicht erreichbar$/)
    })

    it.each([
        { description: 'connects the aligned west-wall ducts', middleDuct: true, activeChannels: ['1', '4', '7'] },
        { description: 'leaves the west-wall route offline with a missing duct', middleDuct: false, activeChannels: [] },
    ])('$description through the office and server room walls', async ({ middleDuct, activeChannels }) => {
        const path = '/admin/teaching-tools/tests/networks/build-network/room-plan/1'
        const cord = (slot, port, targetSlot, targetPort) => ({
            start: { slot, port }, end: { slot: targetSlot, port: targetPort },
        })
        const placements = [
            { id: 1, deviceId: 'cable-duct', wallId: 'west-office-1', x: 0, y: .1 },
            { id: 2, deviceId: 'network-outlet', channelId: 1, channelPosition: .3 },
            { id: 3, deviceId: 'workstation', x: .25, y: .2 },
            { id: 4, deviceId: 'cable-duct', wallId: 'west-office-2', x: 0, y: .4 },
            { id: 5, deviceId: 'network-outlet', channelId: 4, channelPosition: .3 },
            { id: 6, deviceId: 'workstation', x: .25, y: .5 },
            { id: 7, deviceId: 'cable-duct', wallId: 'west-server', x: 0, y: .8 },
            { id: 8, deviceId: 'bundle-outlet', channelId: 7, channelPosition: .3, rackId: 9 },
            { id: 9, deviceId: 'server-rack', x: .2, y: .8, rackModules: ['patch-panel', 'switch', 'router'],
                rackPatchConnections: [cord(0, 0, 1, 0), cord(0, 1, 1, 1), cord(0, 2, 1, 2), cord(1, 3, 2, 0)] },
            { id: 10, deviceId: 'cable-duct', wallId: 'north-foyer', x: .8, y: 0 },
            { id: 11, deviceId: 'network-outlet', channelId: 10, channelPosition: .5 },
            { id: 12, deviceId: 'access-point', x: .8, y: .2 },
        ]
        window.localStorage.setItem('schooltool:network-room-plan:v1:1:21:1', JSON.stringify({
            floorLayoutVersion: 2,
            placements: placements.filter(({ id }) => middleDuct || id !== 4),
            connections: [[2, 3], [5, 6], [11, 12]].map(([outlet, device], port) => ({
                id: port + 1,
                start: { placementId: outlet, index: 0 },
                end: { placementId: device, index: 0 },
                rackPort: port,
            })),
        }))

        const { wrapper } = await renderTools(path, 'mailpit', 1)
        await measureRoomPlan(wrapper)

        const status = wrapper.get('.network-floor__connection-status').text()
        expect(status).toMatch(middleDuct ? /^LAN\s*aktivWLAN\s*inaktiv/ : /^LAN\s*inaktivWLAN\s*inaktiv/)
        const onlineChannels = wrapper.findAll('[data-wall]').filter(marker =>
            marker.attributes('aria-label')?.includes('Verbindung aktiv'))
        expect(onlineChannels.map(marker => marker.attributes('data-placement-id'))).toEqual(activeChannels)
        expect(wrapper.findAll('.network-floor__channel-bridge')).toHaveLength(middleDuct ? 2 : 0)
    })

    it.each([0, 2])('shows %i incoming cables only while the bundle is linked to the rack', async cableCount => {
        const path = '/admin/teaching-tools/tests/networks/build-network/room-plan/1'
        window.localStorage.setItem('schooltool:network-room-plan:v1:1:21:1', JSON.stringify({
            placements: [
                { id: 1, deviceId: 'cable-duct', wallId: 'south-server', x: .2, y: .95 },
                { id: 2, deviceId: 'bundle-outlet', channelId: 1, channelPosition: .5 },
                { id: 3, deviceId: 'server-rack', x: .25, y: .8, rackModules: ['patch-panel'] },
                { id: 4, deviceId: 'server-rack', x: .35, y: .8, rackModules: ['patch-panel'] },
                { id: 5, deviceId: 'cable-duct', wallId: 'north-office-1', x: .25, y: .05 },
                { id: 6, deviceId: 'double-network-outlet', channelId: 1, channelPosition: .7 },
                { id: 7, deviceId: 'workstation', x: .2, y: .8 },
                { id: 8, deviceId: 'workstation', x: .3, y: .8 },
                { id: 9, deviceId: 'workstation', x: .4, y: .2 },
                { id: 10, deviceId: 'network-outlet', channelId: 5, channelPosition: .7 },
            ],
            connections: [
                { id: 1, start: { placementId: 7, index: 0 }, end: { placementId: 6, index: 0 } },
                { id: 2, start: { placementId: 6, index: 1 }, end: { placementId: 8, index: 0 } },
            ].slice(0, cableCount),
        }))
        const { wrapper } = await renderTools(path, 'mailpit', 1)
        await measureRoomPlan(wrapper)
        const actions = new DOMWrapper(document.body)
        const marker = id => wrapper.get(`[data-placement-id="${id}"]`)
        const dialog = () => wrapper.get('[role="dialog"]')
        const clickNamedButton = (scope, name) => scope.findAll('button').find(button => button.text() === name)!.trigger('click')
        async function openRack(id) {
            await marker(id).trigger('click')
            await clickNamedButton(actions.get('#network-floor-marker-actions'), 'Serverschrank konfigurieren')
        }

        await clickNamedButton(wrapper.get('[aria-label="Geräteauswahl"]'), 'Kabelstrang')
        await marker(2).trigger('click')
        await marker(3).trigger('click')

        await openRack(3)
        expect(dialog().text()).toContain(`Eingehende Kabel: ${cableCount}`)
        const connectedPorts = () => dialog().findAll('.rack-module-graphic__ports > .is-connected')
        expect(connectedPorts()).toHaveLength(cableCount)
        if (cableCount > 0) {
            await dialog().get('button[aria-label="Platz 1, Patchpanel, 2 Anschlüsse belegt"]').trigger('click')
            await dialog().get('button[aria-label="Platz 3, frei"]').trigger('click')
            const movedPanel = dialog().get('button[aria-label="Platz 3, Patchpanel, 2 Anschlüsse belegt"]')
            expect(movedPanel.findAll('.rack-module-graphic__ports > .is-connected')).toHaveLength(cableCount)
            await dialog().get('button[aria-label="Patchpanel aus Platz 3 entfernen"]').trigger('click')
            await clickNamedButton(wrapper.get('[role="dialog"][aria-labelledby="network-rack-remove-title"]'), 'Entfernen')
            expect(connectedPorts()).toHaveLength(0)
        }
        await clickNamedButton(dialog(), 'Abbrechen')
        await openRack(4)
        expect(dialog().text()).not.toContain('Eingehende Kabel')
        expect(connectedPorts()).toHaveLength(0)
        await clickNamedButton(dialog(), 'Abbrechen')

        await marker(2).trigger('click')
        await clickNamedButton(actions.get('#network-floor-marker-actions'), 'Verbindung lösen')
        await openRack(3)
        expect(dialog().text()).not.toContain('Eingehende Kabel')
    })

    it('keeps rack cables on moved components and lets an occupied socket disconnect its cable', async () => {
        const path = '/admin/teaching-tools/tests/networks/build-network/room-plan/1'
        window.localStorage.setItem('schooltool:network-room-plan:v1:1:21:1', JSON.stringify({
            placements: [{ id: 1, deviceId: 'server-rack', x: .25, y: .8, rackModules: ['patch-panel', 'switch', 'server'] }],
            connections: [],
        }))
        async function openRack(wrapper) {
            await wrapper.get('[data-placement-id="1"]').trigger('click')
            await new DOMWrapper(document.body).get('#network-floor-marker-actions button').trigger('click')
            return wrapper.get('[role="dialog"]')
        }
        const clickButton = (scope, label) => scope.findAll('button').find(button => button.text() === label)!.trigger('click')
        const { wrapper } = await renderTools(path, 'mailpit', 1)
        const dialog = await openRack(wrapper)
        await clickButton(dialog, 'Patchkabel ein-/ausstecken')

        const overlay = dialog.get('.network-rack-config__patch-lines').element
        const firstSocket = dialog.get('[aria-label="Platz 1, Patchpanel, Buchse 1"]')
        const secondSocket = dialog.get('[aria-label="Platz 2, Switch, Buchse 2"]')
        Object.defineProperties(overlay, { clientWidth: { value: 400 }, clientHeight: { value: 600 } })
        overlay.getBoundingClientRect = () => new DOMRect(10, 20, 200, 300)
        firstSocket.element.getBoundingClientRect = () => new DOMRect(70, 98, 22, 22)
        secondSocket.element.getBoundingClientRect = () => new DOMRect(96, 174, 22, 22)

        await firstSocket.trigger('click')
        await dialog.get('[aria-label="Platz 1, Patchpanel, Buchse 2"]').trigger('click')
        expect(dialog.get('[role="status"]').text()).toContain('anderen Komponente')
        await secondSocket.trigger('click')
        const segments = dialog.findAll<HTMLElement>('.network-rack-config__patch-line > span')
        const socketPoint = ({ element }: DOMWrapper<HTMLElement>) => {
            const { left, top, width, height } = element.style
            return [parseFloat(left) + parseFloat(width) / 2, parseFloat(top) + parseFloat(height)]
        }
        expect(socketPoint(segments[0])).toEqual([142, 158])
        expect(socketPoint(segments.at(-1)!)).toEqual([194, 310])
        expect(dialog.get('[aria-label="Platz 1, Patchpanel, Buchse 1, verbunden mit Platz 2, Switch, Buchse 2"]').exists()).toBe(true)
        await dialog.get('[aria-label="Platz 2, Switch, Buchse 2, verbunden mit Platz 1, Patchpanel, Buchse 1"]').trigger('click')
        expect(dialog.get('[role="status"]').text()).toContain('bereits')
        await dialog.get('button[aria-label="Platz 1, Patchpanel"]').trigger('click')
        await dialog.get('button[aria-label="Platz 3, Datenserver"]').trigger('click')
        await clickButton(dialog, 'Speichern')

        const { wrapper: restored } = await renderTools(path, 'mailpit', 1)
        const restoredDialog = await openRack(restored)
        const cable = 'Patchkabel zwischen Platz 3, Patchpanel, Buchse 1 und Platz 2, Switch, Buchse 2 entfernen'
        expect(restoredDialog.find(`[aria-label="${cable}"]`).exists()).toBe(true)
        await clickButton(restoredDialog, 'Patchkabel ein-/ausstecken')
        const switchPort = restoredDialog.get('[aria-label="Platz 2, Switch, Buchse 2, verbunden mit Platz 3, Patchpanel, Buchse 1"]')
        await switchPort.trigger('click')
        await clickButton(restoredDialog.get('[aria-label="Buchsen auf Platz 2"]'), 'Patchkabel entfernen')
        await flushPromises()

        expect(restoredDialog.get('[aria-label="Platz 2, Switch, Buchse 2"]').element).toBe(document.activeElement)
        expect(restoredDialog.find('[aria-label="Platz 3, Patchpanel, Buchse 1"]').exists()).toBe(true)
        expect(restoredDialog.find(`[aria-label="${cable}"]`).exists()).toBe(false)
        await clickButton(restoredDialog, 'Speichern')
        const reopened = await openRack(restored)
        expect(reopened.find(`[aria-label="${cable}"]`).exists()).toBe(false)
    })

    it.each([false, true])('redirects the old simulator URL and omits the entry even with local Mailpit (V4 = %s)', async (v4) => {
        const { wrapper, router } = await renderTools('/admin/teaching-tools/simulator', 'mailpit', 1, ['super_admin'], v4)
        const navigation = wrapper.get('.teaching-nav')

        expect(router.currentRoute.value.path).toBe('/admin/teaching-tools/multiple-choice')
        expect(navigation.findAll('a').map(link => link.text())).toEqual(['Erklärungen', 'Multiple Choice', 'Tests', 'Spiele'])
        expect(wrapper.find('[data-test="mc-workspace"]').exists()).toBe(true)
        expect(axios.get).not.toHaveBeenCalledWith(simulatorEndpoint)
    })
    it.each([false, true])('opens a menu item and deselects it on a second click (V4 = %s)', async (v4) => {
        const landingPath = '/admin/teaching-tools'
        const { wrapper, router } = await renderTools(landingPath, 'mailpit', 1, ['teacher'], v4)
        const navigation = wrapper.get('[aria-label="Unterricht Tools"]')
        const multipleChoice = navigation.get(`a[href="${landingPath}/multiple-choice"]`)

        expect(router.currentRoute.value.path).toBe(landingPath)
        expect(navigation.findAll('[aria-pressed="false"]')).toHaveLength(4)
        expect(wrapper.find('[data-test="mc-workspace"]').exists()).toBe(false)
        expect(axios.get).not.toHaveBeenCalled()

        await multipleChoice.trigger('click')
        await flushPromises()

        expect(router.currentRoute.value.path).toBe(`${landingPath}/multiple-choice`)
        expect(multipleChoice.attributes('aria-pressed')).toBe('true')
        expect(wrapper.find('[data-test="mc-workspace"]').exists()).toBe(true)

        await multipleChoice.trigger('click')
        await flushPromises()

        expect(router.currentRoute.value.path).toBe(landingPath)
        expect(navigation.findAll('[aria-pressed="false"]')).toHaveLength(4)
        expect(wrapper.find('[data-test="mc-workspace"]').exists()).toBe(false)
    })

    it('opens both landing highlights and restores the unselected menu when returning', async () => {
        const landingPath = '/admin/teaching-tools'
        const { wrapper, router } = await renderTools(landingPath, 'mailpit', 1, ['teacher'], true)
        const highlights = [
            { title: 'Button & LED - Teil 1', path: `${landingPath}/explanations/button-led` },
            { title: 'SQL-Werkstatt', path: `${landingPath}/explanations/databases/workshop` },
        ]

        for (const { title, path } of highlights) {
            const link = wrapper.get(`a[href="${path}"]`)
            expect(link.get('h3').text()).toBe(title)
            await link.trigger('click')
            await flushPromises()
            expect(router.currentRoute.value.path).toBe(path)
            expect(wrapper.find(`a[href="${path}"] h3`).exists()).toBe(false)
            router.back()
            await flushPromises()
            expect(router.currentRoute.value.path).toBe(landingPath)
            expect(wrapper.get('[aria-label="Unterricht Tools"]').findAll('[aria-pressed="false"]')).toHaveLength(4)
        }
    })

    it('lists Tests immediately after Multiple Choice and shows the Netzwerke card', async () => {
        const { wrapper, router } = await renderTools('/admin/teaching-tools', 'office_outlook')
        const testsPath = '/admin/teaching-tools/tests'
        const navigation = wrapper.get('[aria-label="Unterricht Tools"]')

        expect(navigation.findAll('a').map(link => link.text())).toEqual([
            'Erklärungen', 'Multiple Choice', 'Tests', 'Spiele',
        ])
        await navigation.get(`a[href="${testsPath}"]`).trigger('click')
        await flushPromises()

        expect(router.currentRoute.value.path).toBe(testsPath)
        expect(navigation.get(`a[href="${testsPath}"]`).attributes('aria-pressed')).toBe('true')
        expect(wrapper.get('h1').text()).toBe('Tests')
        expect(wrapper.findAll('li').map(entry => entry.get('h2').text())).toEqual(['Netzwerke'])
        expect(wrapper.find('[data-test="mc-workspace"]').exists()).toBe(false)

        const direct = await renderTools(testsPath, 'office_outlook')
        expect(direct.wrapper.get('h1').text()).toBe('Tests')
        expect(direct.wrapper.get('li h2').text()).toBe('Netzwerke')
        expect(axios.get).not.toHaveBeenCalled()
    })

    it('loads both question pools in parallel into one sorted list without tabs or categories', async () => {
        const deviceQuestions = [
            { id: 40, question: 'Gerätefrage vierzig?', answer: 'Antwort vierzig.', revision: 0 },
            { id: 5, question: 'Gerätefrage fünf?', answer: 'Antwort fünf.', revision: 1 },
        ]
        const additionalQuestions = [
            { id: 25, question: 'Eigene Frage fünfundzwanzig?', answer: 'Antwort fünfundzwanzig.', revision: 0 },
            { id: 12, question: 'Eigene Frage zwölf?', answer: 'Antwort zwölf.', revision: 2 },
        ]
        const deviceRequest = Promise.withResolvers()
        const additionalRequest = Promise.withResolvers()
        const deviceGet = vi.fn(() => deviceRequest.promise)
        const additionalGet = vi.fn(() => additionalRequest.promise)
        vi.stubGlobal('axios', stubQuestionAxios({ deviceGet, additionalGet }))

        const { wrapper, router } = await renderTools(networkQuestionsPath)

        expect(deviceGet).toHaveBeenCalledTimes(1)
        expect(additionalGet).toHaveBeenCalledTimes(1)
        expect(wrapper.text()).not.toContain('Gerätefrage fünf?')
        expect(wrapper.text()).not.toContain('Eigene Frage zwölf?')

        deviceRequest.resolve({ data: { school_id: 21, manageable_school_ids: [21], questions: deviceQuestions } })
        additionalRequest.resolve({ data: additionalQuestions })
        await flushPromises()

        expect(router.currentRoute.value.path).toBe(networkQuestionsPath)
        expect(router.currentRoute.value.matched[0].props.default).toEqual({ section: 'tests', testPage: 'questions' })
        expectSingleQuestionsView(wrapper)
        expect(wrapper.findAll('.network-questions h2').map(heading => heading.text())).toEqual([
            'Gerätefrage fünf?', 'Eigene Frage zwölf?', 'Eigene Frage fünfundzwanzig?', 'Gerätefrage vierzig?',
        ])
        expect(wrapper.findAll('.network-questions__answer').map(answer => answer.text())).toEqual([
            'Antwort fünf.', 'Antwort zwölf.', 'Antwort fünfundzwanzig.', 'Antwort vierzig.',
        ])
        expect(wrapper.findAll('button').filter(button => button.text() === 'Frage hinzufügen')).toHaveLength(1)
    })

    it.each([
        { pool: 'device', endpoint: deviceQuestionsEndpoint },
        { pool: 'additional', endpoint: additionalQuestionsEndpoint },
    ])('edits and deletes $pool questions through their pool API with revision', async ({ pool, endpoint }) => {
        const deviceQuestion = { id: 12, question: 'Was macht ein Router?', answer: 'Verbindet IP-Netzwerke.', revision: 2 }
        const ownQuestion = { id: 34, question: 'Was ist ein LAN?', answer: 'Ein lokales Netzwerk.', revision: 1 }
        const target = pool === 'device' ? deviceQuestion : ownQuestion
        const other = pool === 'device' ? ownQuestion : deviceQuestion
        const revised = {
            ...target,
            question: `${target.question} (überarbeitet)`,
            answer: `${target.answer} Aktualisiert.`,
            revision: target.revision + 1,
        }
        const deviceGet = vi.fn().mockResolvedValue({ data: {
            school_id: 21, manageable_school_ids: [21], questions: [deviceQuestion],
        } })
        const additionalGet = vi.fn().mockResolvedValue({ data: [ownQuestion] })
        const deletion = Promise.withResolvers()
        const put = vi.fn().mockResolvedValue({ data: revised })
        const remove = vi.fn().mockReturnValue(deletion.promise)
        vi.stubGlobal('axios', stubQuestionAxios({ deviceGet, additionalGet, put, delete: remove }))
        const { wrapper } = await renderTools(networkQuestionsPath)
        const action = (text: string) => wrapper.findAll('button').filter(button => button.text() === text).at(-1)!

        expectSingleQuestionsView(wrapper)
        expect(wrapper.text()).toContain(deviceQuestion.question)
        expect(wrapper.text()).toContain(ownQuestion.question)
        expect(deviceGet).toHaveBeenCalledTimes(1)
        expect(additionalGet).toHaveBeenCalledTimes(1)

        await wrapper.get(`button[aria-label="Frage „${target.question}“ bearbeiten"]`).trigger('click')
        await flushPromises()
        await wrapper.get('#network-question').setValue(revised.question)
        await wrapper.get('#network-answer').setValue(revised.answer)
        await wrapper.get('form').trigger('submit')
        await flushPromises()

        expect(put).toHaveBeenCalledTimes(1)
        expect(put).toHaveBeenCalledWith(`${endpoint}/${target.id}`, {
            question: revised.question, answer: revised.answer, revision: target.revision,
        })
        expect(wrapper.text()).toContain(revised.answer)
        expect(wrapper.text()).toContain(other.question)

        await wrapper.get(`button[aria-label="Frage „${revised.question}“ löschen"]`).trigger('click')
        const dialog = wrapper.get('[role="dialog"]')
        expect(dialog.text()).toContain(revised.question)
        expect(dialog.attributes()).toHaveProperty('persistent')
        expect(remove).not.toHaveBeenCalled()
        await action('Abbrechen').trigger('click')
        expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
        expect(wrapper.text()).toContain(revised.question)
        expect(remove).not.toHaveBeenCalled()

        await wrapper.get(`button[aria-label="Frage „${revised.question}“ löschen"]`).trigger('click')
        const confirmDelete = action('Löschen')
        await confirmDelete.trigger('click')
        await confirmDelete.trigger('click')
        expect(remove).toHaveBeenCalledTimes(1)
        expect(remove).toHaveBeenCalledWith(`${endpoint}/${target.id}`, { data: { revision: revised.revision } })
        deletion.resolve({})
        await flushPromises()

        expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
        expect(wrapper.text()).not.toContain(revised.question)
        expect(wrapper.text()).toContain(other.question)
    })

    it('creates new questions only in the additional pool through the single add action and reloads on revisit', async () => {
        const overview = '/admin/teaching-tools/tests/networks/tasks'
        const deviceQuestion = { id: 10, question: 'Was macht ein Router?', answer: 'Verbindet IP-Netzwerke.', revision: 0 }
        const initial = { id: 15, question: 'Was ist ein WLAN?', answer: 'Ein drahtloses lokales Netzwerk.', revision: 0 }
        const deviceGet = vi.fn().mockResolvedValue({ data: {
            school_id: 21, manageable_school_ids: [21], questions: [deviceQuestion],
        } })
        const additionalGet = vi.fn()
            .mockResolvedValueOnce({ data: [] })
            .mockResolvedValue({ data: [initial] })
        const post = vi.fn().mockResolvedValue({ data: initial })
        vi.stubGlobal('axios', stubQuestionAxios({ deviceGet, additionalGet, post }))
        const { wrapper, router } = await renderTools(overview)

        await wrapper.get(`li a[href="${networkQuestionsPath}"]`).trigger('click')
        await flushPromises()

        expect(router.currentRoute.value.path).toBe(networkQuestionsPath)
        expectSingleQuestionsView(wrapper)
        const addButtons = wrapper.findAll('button').filter(button => button.text() === 'Frage hinzufügen')
        expect(addButtons).toHaveLength(1)
        expect(wrapper.text()).toContain(deviceQuestion.question)

        await addButtons[0].trigger('click')
        await flushPromises()
        expect(wrapper.find('form').exists()).toBe(true)
        await wrapper.get('#network-question').setValue(initial.question)
        await wrapper.get('#network-answer').setValue(initial.answer)
        await wrapper.get('form').trigger('submit')
        await flushPromises()

        expect(post).toHaveBeenCalledTimes(1)
        expect(post).toHaveBeenCalledWith(additionalQuestionsEndpoint, {
            question: initial.question, answer: initial.answer,
        })
        expect(wrapper.text()).toContain(initial.question)
        expect(wrapper.text()).toContain(initial.answer)
        expect(wrapper.text()).toContain(deviceQuestion.question)

        await router.push(overview)
        await router.push(networkQuestionsPath)
        await flushPromises()

        expect(deviceGet.mock.calls.length).toBeGreaterThan(1)
        expect(additionalGet.mock.calls.length).toBeGreaterThan(1)
        expect(wrapper.text()).toContain(initial.question)
        expect(wrapper.text()).toContain(deviceQuestion.question)
    })

    it('sends target_school_id without school_id when adding a question with an active school selection', async () => {
        const schools = [
            { id: 21, name: 'Schule Nord', can_target: true },
            { id: 22, name: 'Schule Süd', can_target: false },
        ]
        window.localStorage.setItem('schooltool:teaching-tools:schools:7:21', JSON.stringify(['all']))
        const initial = { id: 31, question: 'Was ist ein Switch?', answer: 'Verbindet Geräte im LAN.', revision: 0, school_id: 21 }
        const deviceGet = vi.fn().mockResolvedValue({ data: {
            school_id: null, manageable_school_ids: [21], questions: [],
        } })
        const additionalGet = vi.fn().mockResolvedValue({ data: [] })
        const post = vi.fn().mockResolvedValue({ data: initial })
        vi.stubGlobal('axios', stubQuestionAxios({ deviceGet, additionalGet, schools, post }))
        const { wrapper } = await renderTools(networkQuestionsPath, 'mailpit', 7)
        await vi.waitFor(() => expect(wrapper.findAll('button').some(button => button.text() === 'Frage hinzufügen')).toBe(true))

        expect(deviceGet).toHaveBeenCalledWith(expect.stringContaining('school_scope=all'))
        expect(additionalGet).toHaveBeenCalledWith(expect.stringContaining('school_scope=all'))
        await wrapper.findAll('button').find(button => button.text() === 'Frage hinzufügen')!.trigger('click')
        await wrapper.get('#network-question').setValue(initial.question)
        await wrapper.get('#network-answer').setValue(initial.answer)
        await wrapper.get('form').trigger('submit')
        await flushPromises()

        expect(post).toHaveBeenCalledTimes(1)
        expect(post).toHaveBeenCalledWith(additionalQuestionsEndpoint, {
            question: initial.question, answer: initial.answer, target_school_id: 21,
        })
        expect(wrapper.text()).toContain(initial.question)
    })

    it('keeps a conflicting device-question draft visible until the teacher reloads it', async () => {
        const original = { id: 15, question: 'Was macht ein Switch?', answer: 'Verbindet Geräte.', revision: 0 }
        const newer = { ...original, answer: 'Verbindet Geräte im lokalen Netzwerk.', revision: 1 }
        const deviceGet = vi.fn()
            .mockResolvedValueOnce({ data: { school_id: 21, questions: [original], manageable_school_ids: [21] } })
            .mockResolvedValueOnce({ data: { school_id: 21, questions: [newer], manageable_school_ids: [21] } })
        const additionalGet = vi.fn().mockResolvedValue({ data: [] })
        const put = vi.fn().mockRejectedValue({ response: { status: 409 } })
        vi.stubGlobal('axios', stubQuestionAxios({ deviceGet, additionalGet, put }))
        const { wrapper } = await renderTools(networkQuestionsPath)
        const action = (text: string) => wrapper.findAll('button').find(button => button.text() === text)!

        expectSingleQuestionsView(wrapper)
        await wrapper.get(`button[aria-label="Frage „${original.question}“ bearbeiten"]`).trigger('click')
        await wrapper.get('#network-answer').setValue('Meine neue Antwort')
        await wrapper.get('form').trigger('submit')
        await flushPromises()

        expect(put).toHaveBeenCalledWith(`${deviceQuestionsEndpoint}/15`, {
            question: original.question, answer: 'Meine neue Antwort', revision: 0,
        })
        expect(wrapper.get<HTMLTextAreaElement>('#network-answer').element.value).toBe('Meine neue Antwort')
        expect(wrapper.get('[role="alert"]').text()).toContain('Der gespeicherte Stand hat sich geändert.')
        await action('Gespeicherten Stand laden').trigger('click')
        await flushPromises()
        expect(wrapper.find('form').exists()).toBe(false)
        expect(wrapper.get('.network-questions__answer').text()).toBe(newer.answer)
        expect(deviceGet).toHaveBeenCalledTimes(2)
        expect(additionalGet).toHaveBeenCalledTimes(2)
    })

    it('shows shared device questions without edit or delete while keeping global add and own controls', async () => {
        const deviceQuestion = { id: 15, question: 'Was macht ein Switch?', answer: 'Verbindet Geräte.', revision: 0, school_id: 21 }
        const ownQuestion = { id: 22, question: 'Was ist ein VLAN?', answer: 'Ein virtuelles LAN.', revision: 0, school_id: 21 }
        const deviceGet = vi.fn().mockResolvedValue({ data: {
            school_id: 21, manageable_school_ids: [], questions: [deviceQuestion],
        } })
        const additionalGet = vi.fn().mockResolvedValue({ data: [ownQuestion] })
        vi.stubGlobal('axios', stubQuestionAxios({ deviceGet, additionalGet }))
        const { wrapper } = await renderTools(networkQuestionsPath)

        expectSingleQuestionsView(wrapper)
        expect(wrapper.text()).toContain(deviceQuestion.question)
        expect(wrapper.text()).toContain(ownQuestion.question)
        expect(wrapper.findAll('button').filter(button => button.text() === 'Frage hinzufügen')).toHaveLength(1)
        expect(wrapper.find(`button[aria-label="Frage „${deviceQuestion.question}“ bearbeiten"]`).exists()).toBe(false)
        expect(wrapper.find(`button[aria-label="Frage „${deviceQuestion.question}“ löschen"]`).exists()).toBe(false)
        expect(wrapper.get(`button[aria-label="Frage „${ownQuestion.question}“ bearbeiten"]`).exists()).toBe(true)
        expect(wrapper.get(`button[aria-label="Frage „${ownQuestion.question}“ löschen"]`).exists()).toBe(true)
    })

    it.each([
        '/admin/teaching-tools/tests/networks/device-questions',
        '/admin/teaching-tools/tests/networks/additional-questions',
    ])('redirects the legacy address %s to the single questions view', async legacyPath => {
        const deviceGet = vi.fn().mockResolvedValue({ data: {
            school_id: 21,
            manageable_school_ids: [21],
            questions: [{ id: 8, question: 'Gerätefrage?', answer: 'Geräteantwort.', revision: 0 }],
        } })
        const additionalGet = vi.fn().mockResolvedValue({ data: [
            { id: 3, question: 'Eigene Frage?', answer: 'Eigene Antwort.', revision: 0 },
        ] })
        vi.stubGlobal('axios', stubQuestionAxios({ deviceGet, additionalGet }))
        const { wrapper, router } = await renderTools(legacyPath)

        expect(router.currentRoute.value.path).toBe(networkQuestionsPath)
        expect(router.currentRoute.value.matched[0].props.default).toEqual({ section: 'tests', testPage: 'questions' })
        expectSingleQuestionsView(wrapper)
        expect(deviceGet).toHaveBeenCalledTimes(1)
        expect(additionalGet).toHaveBeenCalledTimes(1)
        expect(wrapper.findAll('.network-questions h2').map(heading => heading.text())).toEqual([
            'Eigene Frage?', 'Gerätefrage?',
        ])
    })

    it('keeps deletion errors in the dialog and reloads the current question after a conflict', async () => {
        const original = { id: 15, question: 'Was macht ein Switch?', answer: 'Verbindet Geräte.', revision: 0 }
        const newer = { ...original, question: 'Was ist die Aufgabe eines Switchs?', revision: 1 }
        const deviceGet = vi.fn().mockResolvedValue({ data: {
            school_id: 21, manageable_school_ids: [], questions: [],
        } })
        const additionalGet = vi.fn().mockResolvedValueOnce({ data: [original] }).mockResolvedValueOnce({ data: [newer] })
        const remove = vi.fn().mockRejectedValueOnce({ response: { status: 503 } }).mockRejectedValueOnce({ response: { status: 409 } })
        vi.stubGlobal('axios', stubQuestionAxios({ deviceGet, additionalGet, delete: remove }))
        const { wrapper } = await renderTools(networkQuestionsPath)

        await wrapper.get(`button[aria-label="Frage „${original.question}“ löschen"]`).trigger('click')
        const dialog = wrapper.get('[role="dialog"]')
        const action = (text: string) => dialog.findAll('button').find(button => button.text() === text)!

        await action('Löschen').trigger('click')
        await flushPromises()
        expect(dialog.get('[role="alert"]').text()).toBe('Die Frage konnte nicht gelöscht werden.')
        await action('Löschen').trigger('click')
        await flushPromises()
        expect(dialog.get('[role="alert"]').text()).toContain('Der gespeicherte Stand hat sich geändert.')
        expect(action('Löschen').attributes()).toHaveProperty('disabled')

        await action('Gespeicherten Stand laden').trigger('click')
        await flushPromises()
        expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
        expect(wrapper.text()).toContain(newer.question)
        expect(remove).toHaveBeenCalledTimes(2)
        expect(remove).toHaveBeenNthCalledWith(1, `${additionalQuestionsEndpoint}/15`, { data: { revision: 0 } })
        expect(remove).toHaveBeenNthCalledWith(2, `${additionalQuestionsEndpoint}/15`, { data: { revision: 0 } })
    })

    it.each(['device', 'additional'])('shows no partial list and retries both requests when the %s request fails', async failingPool => {
        const deviceQuestion = { id: 9, question: 'Gerätefrage eins?', answer: 'Antwort eins.', revision: 0 }
        const ownQuestion = { id: 21, question: 'Eigene Frage zwei?', answer: 'Antwort zwei.', revision: 0 }
        const deviceGet = vi.fn().mockResolvedValue({ data: {
            school_id: 21, manageable_school_ids: [21], questions: [deviceQuestion],
        } })
        const additionalGet = vi.fn().mockResolvedValue({ data: [ownQuestion] })
        if (failingPool === 'device') deviceGet.mockRejectedValueOnce(new Error('device pool failed'))
        else additionalGet.mockRejectedValueOnce(new Error('additional pool failed'))
        vi.stubGlobal('axios', stubQuestionAxios({ deviceGet, additionalGet }))
        const { wrapper } = await renderTools(networkQuestionsPath)

        expect(wrapper.get('[role="alert"]').text()).toBe('Die Fragen konnten nicht geladen werden.')
        expect(wrapper.text()).not.toContain(deviceQuestion.question)
        expect(wrapper.text()).not.toContain(ownQuestion.question)
        expect(wrapper.findAll('button').some(button => button.text() === 'Frage hinzufügen')).toBe(false)

        const retry = wrapper.findAll('button').find(button => button.text() === 'Erneut laden')!
        await retry.trigger('click')
        await flushPromises()

        expect(wrapper.find('[role="alert"]').exists()).toBe(false)
        expect(deviceGet).toHaveBeenCalledTimes(2)
        expect(additionalGet).toHaveBeenCalledTimes(2)
        expect(wrapper.findAll('.network-questions h2').map(heading => heading.text())).toEqual([
            deviceQuestion.question, ownQuestion.question,
        ])
    })

    it('shows the network test areas and opens the only room plan', async () => {
        const testsPath = '/admin/teaching-tools/tests'
        const networksPath = `${testsPath}/networks`
        const tasksPath = `${networksPath}/tasks`
        const buildPath = `${networksPath}/build-network`
        const { wrapper, router } = await renderTools(testsPath)

        await wrapper.get(`li a[href="${tasksPath}"]`).trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.path).toBe(tasksPath)
        expect(wrapper.get('h1').text()).toBe('Aufgabenbereiche')
        expect(axios.get).not.toHaveBeenCalled()
        await wrapper.get(`nav a[href="${networksPath}"]`).trigger('click')
        await flushPromises()

        expect(router.currentRoute.value.path).toBe(networksPath)
        expect(wrapper.get('h1').text()).toBe('Netzwerke')
        expect(wrapper.findAll('button').some(button => button.text() === 'Neuer Test')).toBe(true)
        expect(wrapper.text()).toContain('Noch keine Netzwerktests')
        expect(wrapper.find(`a[href="${buildPath}"]`).exists()).toBe(false)
        await wrapper.get(`nav a[href="${tasksPath}"]`).trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.path).toBe(tasksPath)
        expect(wrapper.get('h1').text()).toBe('Aufgabenbereiche')
        const sections = wrapper.findAll('li')
        expect(sections.map(section => section.get('h2').text())).toEqual(['Netzwerk bauen', 'Fragen'])
        expect(sections[1].get('a').attributes('href')).toBe(`${networksPath}/questions`)
        await sections[0].get(`a[href="${buildPath}"]`).trigger('click')
        await flushPromises()

        expect(router.currentRoute.value.path).toBe(buildPath)
        expect(wrapper.get('h1').text()).toBe('Netzwerk bauen')
        const plans = wrapper.findAll('li a')
        expect(plans.map(plan => plan.get('h2').text())).toEqual(['Raumplan 1'])
        expect(wrapper.get(`a[href="${testsPath}"]`).attributes('aria-pressed')).toBe('true')

        const firstPlanPath = `${buildPath}/room-plan/1`
        await wrapper.get(`li a[href="${firstPlanPath}"]`).trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.path).toBe(firstPlanPath)
        const planHeader = wrapper.get('header')
        expect(planHeader.get('h1').text()).toBe('Raumplan 1: Erdgeschoss')
        const instructions = wrapper.get<HTMLDetailsElement>('details[aria-labelledby="ground-floor-task-title"]')
        const stepButtons = instructions.get('[aria-label="Arbeitsschritte"]').findAll('button')
        const taskCard = instructions.get('#ground-floor-task-card')
        expect(stepButtons.map(button => button.text())).toEqual(['1', '2', '3', '4', '5', '6', '7'])
        expect(stepButtons[0].attributes('aria-pressed')).toBe('true')
        expect(taskCard.text()).toContain('fünf Arbeitsplätze')
        expect(taskCard.text()).toContain('Gewichtung 10 %')
        expect(taskCard.text()).toContain('Foyer vier Stehtische')
        await stepButtons[6].trigger('click')
        expect(stepButtons[6].attributes('aria-pressed')).toBe('true')
        expect(stepButtons[0].attributes('aria-pressed')).toBe('false')
        expect(taskCard.text()).toContain('der Zugriff auf den Datenserver funktionieren')
        expect(taskCard.text()).toContain('Gewichtung 22 %')
        expect(taskCard.text()).toContain('alle fünf Arbeitsplätze per LAN und alle vier Laptops an den Stehtischen per WLAN')
        expect(taskCard.text()).not.toContain('Foyer vier Stehtische')
        expect(instructions.element.open).toBe(true)
        await instructions.get('summary').trigger('click')
        expect(instructions.element.open).toBe(false)
        await instructions.get('summary').trigger('click')
        expect(instructions.element.open).toBe(true)
        expect(wrapper.find('textarea').exists()).toBe(false)
        expect(wrapper.get('[aria-label="Grundriss"]').findAll('.network-floor__room').map(room => room.text())).toEqual([
            'Büro 1', 'Büro 2', 'Serverraum', 'Foyer',
        ])
        expect(planHeader.get('[role="status"][aria-label="Netzwerkstatus"]').text()).toMatch(/LAN.*WLAN.*Internet/)
        const palette = wrapper.get('[aria-label="Geräteauswahl"]')
        expect(palette.findAll('section').map(group => ({
            title: group.get('h3').text(),
            devices: group.findAll('button[aria-pressed]').map(button => button.text()),
        }))).toEqual([
            { title: 'Arbeitsplätze und Möbel', devices: ['5 × Arbeitsplatz', '4 × Stehtisch'] },
            { title: 'Netzwerk und Server', devices: ['Router', 'Switch', 'Access Point', 'Datenserver', 'Serverschrank'] },
            { title: 'Verkabelung', devices: ['Kabelkanal', 'Einfache Netzwerkdose', 'Doppelte Netzwerkdose',
                'Kabelstrang-Ausgang', 'Kabelstrang', 'Patchkabel'] },
        ])
        expect(palette.find('button[aria-label^="Foto anzeigen:"]').exists()).toBe(false)
        const zoom = planHeader.get('[aria-label="Grundriss-Zoom"]')
        expect(zoom.get('output').text()).toBe('100 %')
        await zoom.get('[aria-label="Grundriss vergrößern"]').trigger('click')
        expect(zoom.get('output').text()).toBe('105 %')
        await zoom.get('[aria-label="Grundriss vergrößern"]').trigger('click')
        expect(zoom.get('output').text()).toBe('110 %')
        await zoom.get('[aria-label="Grundriss verkleinern"]').trigger('click')
        expect(zoom.get('output').text()).toBe('105 %')
        expect(zoom.findAll('button').map(button => button.text())).toEqual(['−', '+'])

        await wrapper.get(`section a[href="${buildPath}"]`).trigger('click')
        await flushPromises()
        expect(wrapper.get('h1').text()).toBe('Netzwerk bauen')
        await wrapper.get(`section a[href="${tasksPath}"]`).trigger('click')
        await flushPromises()
        expect(wrapper.get('h1').text()).toBe('Aufgabenbereiche')
        await wrapper.get(`nav a[href="${networksPath}"]`).trigger('click')
        await flushPromises()
        expect(wrapper.get('h1').text()).toBe('Netzwerke')
        await wrapper.get(`section a[href="${testsPath}"]`).trigger('click')
        await flushPromises()
        expect(wrapper.get('h1').text()).toBe('Tests')
        expect(vi.mocked(axios.get).mock.calls).toEqual([[examsEndpoint], [examsEndpoint]])
    })

    it.each([
        ['/admin/teaching-tools/tests/networks', 'Netzwerke', 0],
        ['/admin/teaching-tools/tests/networks/tasks', 'Aufgabenbereiche', 2],
        ['/admin/teaching-tools/tests/networks/build-network', 'Netzwerk bauen', 1],
    ])('renders %s directly', async (path, title, cardCount) => {
        const { wrapper } = await renderTools(path)
        expect(wrapper.get('h1').text()).toBe(title)
        expect(wrapper.findAll('li')).toHaveLength(cardCount)
        expect(wrapper.find('[aria-label="Grundriss"]').exists()).toBe(false)
        expect(vi.mocked(axios.get).mock.calls).toEqual(path.endsWith('/networks') ? [[examsEndpoint]] : [])
    })

    it('shows the current school and actions for each test without opening the task areas', async () => {
        const exam = {
            room_plan: 1, points: { build: 12, device: 6, additional: 4 }, question_counts: { device: 3, additional: 2 },
            duration_minutes: 45, course_id: 71,
        }
        const request = {
            get: vi.fn(async (url: string) => url.includes('school_options=1')
                ? { data: { schools: [{ id: 21, name: 'Beispielgymnasium' }] } }
                : { data: {
                    ...networkExamSettings,
                    courses: [{ id: 71, title: 'Informatik', classes: ['3A'] }],
                    room_plans: [{ id: 1, title: 'Raumplan 1: Erdgeschoss' }],
                    server_time: '2026-11-29T13:00:00Z',
                    tests: [
                        { ...exam, id: 1, title: 'Test im Erdgeschoss', status: 'waiting', room_plan_mode: 'fixed' },
                        { ...exam, id: 2, title: 'Verkabelung', status: 'ended', room_plan_mode: 'random',
                            starts_at: '2026-11-29T11:00:00Z', ends_at: '2026-11-29T11:45:00Z' },
                    ],
                } }),
            post: vi.fn(),
        }
        vi.stubGlobal('axios', request)
        const { wrapper } = await renderTools('/admin/teaching-tools/tests/networks', 'mailpit', 17)
        const [waiting, ended] = wrapper.findAll('article[aria-labelledby^="network-test-"]')
        expect(waiting.text()).toContain('Informatik (3A)')
        expect(waiting.text()).toContain('Beispielgymnasium')
        expect(waiting.text()).toContain('Startbereit')
        expect(waiting.text()).toContain('Dauer 45 Min.')
        expect(waiting.get('button').text()).toBe('Test starten')
        expect(ended.text()).toContain('Beendet')
        expect(ended.text()).toContain('Zufälliger Raumplan')
        expect(ended.get('button').text()).toBe('Abgaben anzeigen')
        expect(wrapper.find('a[href$="/build-network"]').exists()).toBe(false)
        expect(request.post).not.toHaveBeenCalled()
    })

    it('offers Zahlensysteme and opens the playable adventure workspace', async () => {
        const { wrapper, router } = await renderTools('/admin/teaching-tools/games')

        expect(wrapper.find('[data-test="mc-workspace"]').exists()).toBe(false)
        expect(wrapper.find('a[href="/admin/teaching-tools/games"]').attributes('aria-pressed')).toBe('true')
        expect(wrapper.findAll('[aria-label="Verfügbare Spiele"] a')).toHaveLength(2)
        expect(wrapper.find('[aria-label="Zahlensysteme öffnen"]').text()).toContain('Zahlensysteme')
        await wrapper.find('[aria-label="Zahlensysteme öffnen"]').trigger('click')
        await flushPromises()

        expect(router.currentRoute.value.path).toBe('/admin/teaching-tools/games/number-systems')
        expect(wrapper.get('[data-test="number-systems"]').text()).toContain('Neues Abenteuer')
        const back = wrapper.findAll('a').find(link => link.text() === 'Zur Spieleübersicht')
        await back.trigger('click')
        await flushPromises()
        expect(wrapper.get('h1').text()).toBe('Spiele')
        expect(wrapper.find('[aria-label="Zahlensysteme öffnen"]').exists()).toBe(true)
    })

    it('opens Netzwerke from the second tile and directly, then returns to the games list', async () => {
        const { wrapper, router } = await renderTools('/admin/teaching-tools/games')

        await wrapper.get('[aria-label="Netzwerke öffnen"]').trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.path).toBe('/admin/teaching-tools/games/networks')
        expect(wrapper.get('h1').text()).toBe('Netzwerke')
        expect(wrapper.findAll('svg [role="button"]')).toHaveLength(88)
        expect(wrapper.find('iframe').exists()).toBe(false)
        expect(axios.get).not.toHaveBeenCalled()
        await wrapper.get('.teaching-games__back').trigger('click')
        await flushPromises()
        expect(wrapper.get('h1').text()).toBe('Spiele')

        const direct = await renderTools('/admin/teaching-tools/games/networks')
        expect(direct.wrapper.get('h1').text()).toBe('Netzwerke')
    })

    it('navigates from categories through number systems to management and starts the student view only on request', async () => {
        const { wrapper, router } = await renderTools('/admin/teaching-tools')

        await wrapper.get('a[href="/admin/teaching-tools/explanations"]').trigger('click')
        await flushPromises()

        expect(router.currentRoute.value.path).toBe('/admin/teaching-tools/explanations')
        expect(wrapper.get('a[href="/admin/teaching-tools/explanations"]').attributes('aria-pressed')).toBe('true')
        expect(wrapper.get('h1').text()).toBe('Erklärungen')
        expect(wrapper.find('[aria-label="Dezimal auf Dual öffnen"]').exists()).toBe(false)
        expect(wrapper.get('[aria-label="Verfügbare Kategorien"]').findAll('a')).toHaveLength(5)
        await wrapper.get('[aria-label="Zahlensysteme öffnen"]').trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.path).toBe('/admin/teaching-tools/explanations/number-systems')
        expect(wrapper.get('h1').text()).toBe('Zahlensysteme')
        expect(wrapper.get('[aria-label="Dezimal auf Dual öffnen"]').text()).toContain('Dezimal auf Dual')
        expect(wrapper.find('[data-test="mc-workspace"]').exists()).toBe(false)
        expect(wrapper.find('[aria-label="Verfügbare Spiele"]').exists()).toBe(false)

        await wrapper.get('[aria-label="Dezimal auf Dual öffnen"]').trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.path).toBe('/admin/teaching-tools/explanations/decimal-to-binary')
        expect(wrapper.get('h1').text()).toBe('Dezimal auf Dual')
        expect(wrapper.find('.binary-explanation').exists()).toBe(false)
        expect(wrapper.find('img[alt="QR-Code zur freigegebenen Erklärung"]').exists()).toBe(false)
        expect(window.axios.post).not.toHaveBeenCalled()
        await wrapper.findAll('button').find(button => button.text() === 'Vorschau').trigger('click')
        await flushPromises()
        await vi.waitFor(() => expect(wrapper.get('[role="dialog"] input').element.value).toBe('13'))
        expect(wrapper.get('[role="dialog"]').text()).not.toContain('Veröffentlichen')
        expect(wrapper.get('[role="dialog"]').text()).not.toContain('Freigabe widerrufen')
        await wrapper.findAll('button').find(button => button.text() === 'Vorschau beenden').trigger('click')
        await flushPromises()
        expect(wrapper.find('.binary-explanation').exists()).toBe(false)
        await wrapper.get('.explanations__back').trigger('click')
        await flushPromises()
        expect(wrapper.get('h1').text()).toBe('Zahlensysteme')
        await wrapper.get('.explanations__back').trigger('click')
        await flushPromises()
        expect(wrapper.get('h1').text()).toBe('Erklärungen')
        const direct = await renderTools('/admin/teaching-tools/explanations/decimal-to-binary')
        expect(direct.wrapper.get('h1').text()).toBe('Dezimal auf Dual')
        expect(direct.wrapper.find('.binary-explanation').exists()).toBe(false)
        expect(direct.wrapper.get('.explanations__back').attributes('href')).toBe('/admin/teaching-tools/explanations/number-systems')
    })

    it('restores the student preview from the URL and preserves unrelated parameters and history', async () => {
        const { wrapper, router } = await renderTools('/admin/teaching-tools/explanations/network-media?other=kept#section')
        await wrapper.findAll('button').find(button => button.text() === 'Vorschau').trigger('click')
        await flushPromises()
        await vi.waitFor(() => expect(wrapper.get('[role="dialog"] h1').text()).toBe('Übertragungsmedien, LAN und WLAN'))
        expect(router.currentRoute.value.query.preview).toBe('1')
        expect(router.currentRoute.value.query.other).toBe('kept')
        expect(router.currentRoute.value.hash).toBe('#section')

        const restored = await renderTools(router.currentRoute.value.fullPath)
        await vi.waitFor(() => expect(restored.wrapper.get('[role="dialog"] h1').text()).toBe('Übertragungsmedien, LAN und WLAN'))

        await wrapper.findAll('button').find(button => button.text() === 'Vorschau beenden').trigger('click')
        await flushPromises()
        expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
        expect(router.currentRoute.value.query.preview).toBeUndefined()
        expect(router.currentRoute.value.query.other).toBe('kept')
        router.back()
        await vi.waitFor(() => expect(router.currentRoute.value.query.preview).toBe('1'))
        await vi.waitFor(() => expect(wrapper.find('[role="dialog"]').exists()).toBe(true))
    })

    it('opens the number systems category with binary and hexadecimal explanations', async () => {
        const { wrapper } = await renderTools('/admin/teaching-tools/explanations/number-systems')

        expect(wrapper.get('h1').text()).toBe('Zahlensysteme')
        expect(wrapper.get('[aria-label="Verfügbare Erklärungen"]').findAll('a')).toHaveLength(6)
        expect(wrapper.get('[aria-label="Dezimal auf Dual öffnen"]').attributes('href')).toBe('/admin/teaching-tools/explanations/decimal-to-binary')
        expect(wrapper.get('[aria-label="Dual auf Dezimal öffnen"]').attributes('href')).toBe('/admin/teaching-tools/explanations/binary-to-decimal')
        expect(wrapper.get('[aria-label="Hexadezimal auf Dezimal öffnen"]').attributes('href')).toBe('/admin/teaching-tools/explanations/hexadecimal-to-decimal')
        expect(wrapper.get('.explanations__back').attributes('href')).toBe('/admin/teaching-tools/explanations')
        expect(window.axios.post).not.toHaveBeenCalled()
    })

    it('keeps descriptions in the details and removes the school filter from explanations', async () => {
        const schools = [
            { id: 21, name: 'Schule Nord', can_target: true },
            { id: 22, name: 'Schule Süd', can_target: true },
        ]
        window.localStorage.setItem('schooltool:teaching-tools:schools:1:21', JSON.stringify(['all']))
        window.axios.get.mockImplementation(async url => ({
            data: url.includes('school_options=1') ? { schools } : {},
        }))

        const { wrapper } = await renderTools('/admin/teaching-tools/explanations/number-systems', 'mailpit', 1)
        const cards = wrapper.get('[aria-label="Verfügbare Erklärungen"]')
        expect(cards.text()).not.toContain('Immer durch zwei teilen')
        expect(cards.text()).not.toContain('Schule Nord')
        expect(cards.text()).not.toContain('Schule Süd')

        await cards.get('[aria-label="Dezimal auf Dual öffnen"]').trigger('click')
        await flushPromises()
        expect(wrapper.text()).toContain('Immer durch zwei teilen')
        expect(wrapper.text()).not.toContain('Schule Nord')
        expect(wrapper.find('.teaching-school-filter').exists()).toBe(false)
        expect(window.axios.get).not.toHaveBeenCalled()
    })

    it('opens the artificial intelligence category and its interactive student preview without publishing', async () => {
        const { wrapper, router } = await renderTools('/admin/teaching-tools/explanations')

        expect(wrapper.get('[aria-label="Künstliche Intelligenz öffnen"]').text()).toContain('1 Erklärung')
        await wrapper.get('[aria-label="Künstliche Intelligenz öffnen"]').trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.path).toBe('/admin/teaching-tools/explanations/artificial-intelligence')
        await wrapper.get('[aria-label="Wie ein neuronales Netz lernt öffnen"]').trigger('click')
        await flushPromises()
        expect(wrapper.get('h1').text()).toBe('Wie ein neuronales Netz lernt')
        expect(wrapper.get('.explanations__back').attributes('href')).toBe('/admin/teaching-tools/explanations/artificial-intelligence')

        await wrapper.findAll('button').find(button => button.text() === 'Vorschau').trigger('click')
        await vi.waitFor(() => expect(wrapper.get('[role="dialog"] iframe').attributes('title')).toBe('Wie ein neuronales Netz lernt'))
        expect(wrapper.get('[role="dialog"] iframe').attributes('sandbox')).toBe('allow-scripts')
        expect(window.axios.post).not.toHaveBeenCalled()
    })

    it('starts the table design lesson with a question and reveals the book and its fields in order', async () => {
        const { wrapper, router } = await renderTools('/admin/teaching-tools/explanations/table-design')
        expect(wrapper.get('h1').text()).toBe('Tabellenentwurf')
        expect(wrapper.get('.explanations__back').text()).toContain('Zur Kategorie Datenbanken')
        expect(wrapper.get('.explanations__back').attributes('href')).toBe('/admin/teaching-tools/explanations/databases/overview')

        await wrapper.findAll('button').find(button => button.text() === 'Vorschau').trigger('click')
        await vi.waitFor(() => expect(wrapper.get('[role="dialog"] h2').text()).toBe('Welche Informationen sind wichtig?'))
        const dialog = wrapper.get('[role="dialog"]')
        const click = async (label: string) => {
            await dialog.findAll('button').find(button => button.text() === label)!.trigger('click')
            await flushPromises()
        }
        const progress = dialog.get('.lesson-progress')
        const lessonContent = () => dialog.get('.table-design-lesson > section')
        expect(progress.text()).toBe('Schritt 1 von 40')
        expect(dialog.text()).toContain('Was sollte eine Schulbibliothek zu jedem Buch speichern?')
        expect(dialog.find('img').exists()).toBe(false)
        expect(dialog.find('table').exists()).toBe(false)

        await click('Buch ansehen')
        expect(dialog.get('h2').text()).toBe('Factfulness')
        expect(dialog.get('img').attributes('alt')).toContain('Factfulness')
        expect(dialog.find('table').exists()).toBe(false)

        await click('Buch aufschlagen')
        expect(dialog.get('h2').text()).toBe('Ein Blick ins Buch')
        expect(dialog.text()).toContain('Ullstein Taschenbuch')
        expect(lessonContent().text()).not.toContain('Wie soll die Tabelle heißen?')
        expect(dialog.find('table').exists()).toBe(false)

        await click('Weiter zur Tabelle')
        expect(dialog.get('h2').text()).toBe('Was ist eine Tabelle?')
        const example = dialog.get('[aria-label="Beispieltabelle mit einem Buchexemplar"]')
        expect(example.findAll('thead th').map(cell => cell.text())).toEqual(['Titel', 'Verlag'])
        expect(example.findAll('tbody td').map(cell => cell.text())).toEqual(['Factfulness', 'Ullstein Taschenbuch'])
        expect(dialog.findAll('dt').map(term => term.text())).toEqual(['Spalte (Feld)', 'Zeile (Datensatz)', 'Zelle'])

        await click('Weiter zum Tabellennamen')
        expect(dialog.get('h2').text()).toBe('Wie soll die Tabelle heißen?')
        expect(progress.text()).toBe('Schritt 5 von 40')
        expect(dialog.text()).toContain('Singular')
        expect(dialog.text()).toContain('Plural')
        expect(dialog.text()).toContain('Deutsch oder Englisch')
        expect(dialog.get('code').text()).toBe('buch')
        expect(dialog.find('table').exists()).toBe(false)

        await click('Felder entwerfen')
        const fields = [
            'titel', 'untertitel', 'hauptautor', 'isbn', 'verlag', 'erscheinungsjahr', 'auflage',
            'sprache', 'seitenzahl', 'genre', 'harter_einband', 'regalstandort', 'anschaffungsdatum', 'anschaffungspreis',
        ]
        const discoveredFields = dialog.get('[aria-label="Gefundene Felder"]')
        for (const [index, field] of fields.entries()) {
            expect(dialog.get('h2').text()).toBe(`Feld ${index + 2} · ${field}`)
            expect(progress.text()).toBe(`Schritt ${index + 6} von 40`)
            expect(dialog.get('#table-design-current-name').text()).toBe('Tabelle buch')
            expect(discoveredFields.findAll('thead th').map(cell => cell.text())).toEqual(['Feld', 'Beispiel', 'Kommentar'])
            expect(discoveredFields.findAll('tbody th').map(cell => cell.text())).toEqual(fields.slice(0, index + 1))
            const currentField = discoveredFields.get('tr[aria-current="true"]')
            expect(currentField.get('th').text()).toBe(field)
            const cells = currentField.findAll('td')
            expect(cells[0].text()).not.toBe('')
            if (field === 'harter_einband') expect(cells[0].text()).toBe('Nein')
            expect(cells[1].text()).not.toBe('')
            expect(lessonContent().text()).not.toContain('AUTO_INCREMENT')
            await click(index === fields.length - 1 ? 'Weiter zu den Datentypen' : 'Weiter')
        }

        expect(dialog.get('h2').text()).toBe('Was ist ein MySQL-Datentyp?')
        expect(progress.text()).toBe('Schritt 20 von 40')
        expect(dialog.find('table').exists()).toBe(false)

        await click('Datentypen zuordnen')
        const dataTypeTable = () => dialog.get('[aria-label="Gefundene Felder"]')
        const displayedTypes = () => dataTypeTable().findAll('tbody tr').map(row => row.findAll('td')[1].text())
        const mysqlTypes = [
            'VARCHAR(255)', 'VARCHAR(255)', 'VARCHAR(160)', 'CHAR(13)', 'VARCHAR(120)', 'INT UNSIGNED',
            'SMALLINT UNSIGNED', 'VARCHAR(40)', 'SMALLINT UNSIGNED', 'VARCHAR(80)', 'TINYINT(1)',
            'VARCHAR(80)', 'DATE', 'DECIMAL(7,2)',
        ]
        const bindingIndex = fields.indexOf('harter_einband')
        for (const [index, field] of fields.entries()) {
            expect(dialog.get('h2').text()).toBe(`MySQL-Datentyp für ${field}`)
            const stepNumber = index + 21 + (index > bindingIndex ? 2 : 0)
            expect(progress.text()).toBe(`Schritt ${stepNumber} von 40`)
            expect(dataTypeTable().findAll('tbody th').map(cell => cell.text())).toEqual(fields)
            const expectedTypes = mysqlTypes.map((type, typeIndex) => typeIndex <= index ? type : 'Offen')
            if (index === bindingIndex) expectedTypes[index] = 'BOOLEAN'
            expect(displayedTypes()).toEqual(expectedTypes)
            const currentField = dataTypeTable().get('tr[aria-current="true"]')
            expect(currentField.get('th').text()).toBe(field)
            expect(currentField.findAll('td')[2].text()).toContain(expectedTypes[index].split('(')[0])
            if (index === bindingIndex) {
                expect(currentField.findAll('td')[0].text()).toContain('Nein (0)')
                await click('Weiter')
                expect(dialog.get('h2').text()).toBe('Warum zeigt MySQL TINYINT(1) an?')
                expect(dialog.text()).toContain('ist in MySQL ein Alias für')
                expect(dialog.find('table').exists()).toBe(false)

                await click('Änderung anzeigen')
                expect(dialog.get('h2').text()).toBe('Aktualisierter Datentyp für harter_einband')
                expect(displayedTypes()[index]).toBe('TINYINT(1)')
                expect(dataTypeTable().get('tr[aria-current="true"]').text()).toContain('Nein (0)')
            }
            await click(index === fields.length - 1 ? 'Zum Primärschlüssel' : 'Weiter')
        }

        expect(dialog.get('h2').text()).toBe('Was ist ein Primärschlüssel?')
        expect(progress.text()).toBe('Schritt 37 von 40')
        expect(dialog.text()).toContain('Jeder Schlüsselwert kommt nur einmal vor')
        expect(dialog.findAll('dt').map(term => term.text())).toEqual(['Ein Feld', 'Kombination mehrerer Felder'])
        expect(lessonContent().text()).not.toContain('AUTO_INCREMENT')

        await click('Felder prüfen')
        expect(dialog.get('h2').text()).toBe('Welches unserer Felder eignet sich?')
        expect(progress.text()).toBe('Schritt 38 von 40')
        expect(dialog.findAll('dt').map(term => term.text())).toEqual(['titel', 'isbn', 'regalstandort'])
        expect(dialog.text()).toContain('Wenn jede Zeile eine andere Ausgabe mit ISBN enthält, eignet sich die ISBN als Primärschlüssel.')
        expect(lessonContent().text()).not.toContain('AUTO_INCREMENT')

        await click('ID einführen')
        expect(dialog.get('h2').text()).toBe('Feld 1 · id')
        expect(progress.text()).toBe('Schritt 39 von 40')
        expect(dialog.get('#table-design-current-name').text()).toBe('Tabelle buch')
        expect(dataTypeTable().findAll('tbody th').map(cell => cell.text())).toEqual(['id', ...fields])
        expect(dataTypeTable().get('tr[aria-current="true"] th').text()).toBe('id')
        const idTypeCell = dataTypeTable().get('tr[aria-current="true"] .lesson-field-type')
        expect(idTypeCell.findAll('code').map(code => code.text())).toEqual(['INT UNSIGNED', 'AUTO_INCREMENT'])
        expect(displayedTypes().slice(1)).toEqual(mysqlTypes)
        expect(dialog.text()).toContain('PRIMARY KEY')
        expect(dialog.text()).toContain('In unserem Beispiel bekommt ein Exemplar die ID 42 und das nächste die ID 43.')
        expect(dialog.text()).toContain('id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY')

        await click('Zurück')
        expect(dialog.get('h2').text()).toBe('Welches unserer Felder eignet sich?')
        expect(lessonContent().text()).not.toContain('AUTO_INCREMENT')
        await click('ID einführen')
        await click('Datentypen im Überblick')
        expect(dialog.get('h2').text()).toBe('Die wichtigsten MySQL-Datentypen')
        expect(progress.text()).toBe('Schritt 40 von 40')
        const overview = dialog.get('[aria-label="Überblick über MySQL-Datentypen"]')
        expect(overview.findAll('tbody th').map(cell => cell.text()))
            .toEqual(['VARCHAR(n)', 'CHAR(n)', 'TEXT', 'SMALLINT', 'INT', 'BIGINT', 'DECIMAL(p,s)', 'DATE', 'TIME', 'DATETIME', 'TIMESTAMP', 'BOOLEAN'])
        expect(overview.findAll('thead th').map(cell => cell.text())).toContain('Maximum')
        expect(overview.findAll('tbody tr').every(row => row.findAll('td')[1].text().length > 'Maximum'.length)).toBe(true)
        expect(overview.text()).toContain('Kurze Texte.')
        expect(overview.text()).toContain('VARCHAR(255) erlaubt bis zu 255 Zeichen.')
        expect(overview.text()).toContain('65.535 Bytes. Bei einem Byte pro Zeichen')
        expect(overview.text()).toContain('838:59:59')
        expect(overview.text()).toContain('2038-01-19 03:14:07 UTC')
        await click('Von vorne beginnen')
        expect(dialog.get('h2').text()).toBe('Welche Informationen sind wichtig?')
        expect(progress.text()).toBe('Schritt 1 von 40')
        expect(router.currentRoute.value.query.lernschritt).toBeUndefined()
        expect(window.axios.post).not.toHaveBeenCalled()
    })

    it.each([['classic', false], ['V4', true]] as const)('teaches table concepts and relations through the book inventory in %s', async (_view, tileNavigation) => {
        const { wrapper, router } = await renderTools('/admin/teaching-tools/explanations', 'mailpit', undefined, ['teacher'], tileNavigation)
        await wrapper.get('[aria-label="Datenbanken öffnen"]').trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.path).toBe('/admin/teaching-tools/explanations/databases/overview')

        await wrapper.get('[aria-label="Verfügbare Erklärungen"]').get('[aria-label="BASIC öffnen"]').trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.path).toBe('/admin/teaching-tools/explanations/databases')

        const lab = wrapper.get('article[aria-labelledby="database-lab-title"]')
        expect(lab.find('a.workshop-link').exists()).toBe(false)
        expect(lab.find('a[href*="/workshop"]').exists()).toBe(false)
        expect(lab.get('nav[aria-label="Lernteile"]').findAll('button')).toHaveLength(6)
        const button = (label: string) => lab.findAll('button').find(item => item.text().trim() === label)!
        expect(lab.get('h2').text()).toBe('Was ist eine Datenbank?')
        expect(button('Zurück').attributes()).toHaveProperty('disabled')
        expect(lab.get('table caption').text()).toBe('buecher · Ausschnitt aus dem Bücherbestand')
        const firstTable = lab.get('table')
        const firstTableHeadings = firstTable.findAll('th').map(cell => cell.text())
        expect(firstTableHeadings).toEqual(['ID', 'Exemplarnummer', 'Titel', 'Genre', 'Verfügbar'])
        expect(lab.find('.marked-row').exists()).toBe(false)
        await button('Buch 2 suchen').trigger('click')
        const markedSearchRow = lab.get('.marked-row').text()
        expect(markedSearchRow).toContain('2')
        expect(markedSearchRow).toContain('Das Rätsel am See')
        expect(lab.get('.search-result').text()).toContain('Verfügbar: Nein')
        await button('Weiter').trigger('click')
        expect(lab.get('h2').text()).toBe('Tabelle, Datensatz, Spalte und Feld')
        expect(lab.get('table').findAll('th').map(cell => cell.text())).toEqual(['id', 'titel', 'genre', 'seitenanzahl'])
        expect(lab.find('[aria-label="Tabellenbegriffe"] button[aria-pressed="true"]').exists()).toBe(false)
        expect(lab.find('.marked-row').exists()).toBe(false)
        await button('Datensatz').trigger('click')
        expect(lab.get('[aria-label="Tabellenbegriffe"] button[aria-pressed="true"]').text()).toBe('Datensatz')
        expect(lab.get('tr.marked-row').text()).toContain('Das Rätsel am See')
        const explanation = () => lab.get(tileNavigation ? 'header [role="status"]' : '.lab-board [role="status"]').text()
        expect(explanation()).toContain('Buch')
        await button('Spalte').trigger('click')
        expect(lab.get('th.marked-axis').text()).toBe('seitenanzahl')
        await button('Feld').trigger('click')
        expect(lab.get('td.marked-field').text()).toBe('192')
        expect(explanation()).toContain('192')
        await button('Weiter').trigger('click')
        expect(lab.get('h2').text()).toBe('Was ist ein Primärschlüssel?')
        expect(button('Wiederholen')).toBeUndefined()
        const keyTable = lab.findAll('table')[0]
        const keyTableRows = keyTable.findAll('tbody tr').map(row => row.findAll('td').map(cell => cell.text()))
        if (tileNavigation) {
            expect(keyTable.findAll('th').map(cell => cell.text())).toEqual(firstTableHeadings)
            expect(keyTableRows.length).toBeGreaterThan(0)
            expect(keyTable.findAll('th.marked-axis').map(cell => cell.text())).toEqual(['ID'])
            expect(keyTable.findAll('td.marked-axis').map(cell => cell.text())).toEqual(keyTableRows.map(row => row[0]))
            expect(lab.findAll('table')).toHaveLength(1)
        } else {
            expect(keyTable.findAll('th').map(cell => cell.text())).toEqual(['id', 'titel'])
            expect(keyTableRows).toEqual([['1', 'Spuren im Wald'], ['2', 'Das Rätsel am See']])
            expect(keyTable.findAll('th.marked-axis').map(cell => cell.text())).toEqual(['id'])
            expect(keyTable.findAll('td.marked-axis').map(cell => cell.text())).toEqual(['1', '2'])
            const compositeKeyExample = lab.findAll('table').find(table => table.get('caption').text().startsWith('ausleihposition'))!
            expect(compositeKeyExample.findAll('tbody tr').map(row => row.findAll('td').map(cell => cell.text()))).toEqual([
                ['17', '2'], ['17', '3'], ['18', '2'],
            ])
        }
        await button('Zurück').trigger('click')
        expect(lab.find('[aria-label="Tabellenbegriffe"] button[aria-pressed="true"]').exists()).toBe(false)
        await button('Weiter').trigger('click')
        expect(lab.get('h2').text()).toBe('Was ist ein Primärschlüssel?')
        expect(lab.find('fieldset').exists()).toBe(false)
        expect(lab.find('legend').exists()).toBe(false)
        expect(button('Weiter').attributes()).not.toHaveProperty('disabled')
        await button('Weiter').trigger('click')
        expect(lab.get('h2').text()).toBe('Wie hängen Tabellen zusammen?')
        if (tileNavigation) {
            const lessonSection = lab.get('.lesson')
            expect(lessonSection.classes()).toContain('lesson--split-cards')
            expect(lessonSection.text()).toContain('relationale Datenbankmodell (RDBM)')
            expect(lessonSection.text()).toContain('Genre')
            expect(lessonSection.text()).not.toContain('Primärschlüssel')
            expect(lessonSection.text()).not.toContain('Fremdschlüssel')
            expect(lab.findAll('table')).toHaveLength(0)
            expect(lab.find('[aria-label="Buch für die Beziehung wählen"]').exists()).toBe(false)
            expect(button('Wiederholen')).toBeUndefined()
            const sketch = lessonSection.get('figure')
            const visualGrid = sketch.get('[aria-hidden="true"]')
            expect(visualGrid.text()).toContain('Tabelle: Bücher')
            expect(visualGrid.text()).toContain('Tabelle: Genres')
            expect(visualGrid.text()).toContain('Der geheime Garten')
            expect(visualGrid.text()).toContain('Die Insel der Entdecker')
            expect(visualGrid.text()).toContain('Sterne über der Stadt')
            expect(visualGrid.text()).toContain('Abenteuer')
            expect(visualGrid.text()).toContain('Roman')
            expect(sketch.get('figcaption').text()).toContain('Abenteuer')
            expect(sketch.get('figcaption').text()).toContain('Roman')
        } else {
            expect(lab.findAll('table')[0].findAll('th').map(cell => cell.text())).toEqual(['id', 'titel', 'genre_id'])
            expect(lab.get('[role="status"]').text()).toContain('Abenteuer')
            await button('Buch 5').trigger('click')
            expect(lab.get('[role="status"]').text()).toContain('Roman')
            expect(lab.findAll('td.marked-field').map(cell => cell.text())).toEqual(['3', '3'])
        }
        await button('Zum Tabellenentwurf').trigger('click')
        expect(lab.get('h2').text()).toBe('Wie entwirft man eine Tabelle?')
        expect(button('Wiederholen')).toBeUndefined()
        await button('Zurück').trigger('click')
        expect(lab.get('h2').text()).toBe('Wie hängen Tabellen zusammen?')
        if (tileNavigation) {
            expect(lab.get('figcaption').text()).toContain('Abenteuer')
        } else {
            expect(button('Buch 5').attributes('aria-pressed')).toBe('true')
        }
        expect(window.axios.post).not.toHaveBeenCalled()
    })

    it.each([false, true])('opens the database lab and SQL workshop via the database overview and returns to the selection (V4 = %s)', async (v4) => {
        const labPath = '/admin/teaching-tools/explanations/databases'
        const overviewPath = `${labPath}/overview`
        const workshopPath = `${labPath}/workshop`
        const lessonQuery = { chapter: 'tabellenentwurf', section: 'buecher', step: 'dezimalzahlen' }
        const { wrapper, router } = await renderTools('/admin/teaching-tools/explanations', 'mailpit', 42, ['teacher'], v4)
        const navigation = wrapper.get('.teaching-nav')

        const overviewTile = wrapper.get('[aria-label="Datenbanken öffnen"]')
        expect(router.resolve(overviewTile.attributes('href')!).path).toBe(overviewPath)
        await overviewTile.trigger('click')
        await flushPromises()

        expect(router.currentRoute.value.path).toBe(overviewPath)
        expect(wrapper.get('h1').text()).toBe('Datenbanken')
        const cards = wrapper.get('[aria-label="Verfügbare Erklärungen"]')
        expect(cards.findAll('li')).toHaveLength(3)
        expect(cards.findAll('a')).toHaveLength(3)
        expect(cards.findAll('li h2').map(heading => heading.text())).toEqual(['BASIC', 'BASIC /\nSkill Check', 'SQL-Werkstätte'])
        expect(cards.get('[aria-label="BASIC öffnen"]').attributes('href')).toBe(labPath)
        expect(cards.get('[aria-label="BASIC / Skill Check öffnen"]').attributes('href')).toBe(`${labPath}/skill-check`)
        expect(cards.get('[aria-label="SQL-Werkstätte öffnen"]').attributes('href')).toBe(workshopPath)

        await router.push({
            path: overviewPath,
            query: { ...lessonQuery, focus: '1', preview: '1' },
            hash: '#labor',
        })
        await flushPromises()

        const labCard = wrapper.get('[aria-label="Verfügbare Erklärungen"]').get('[aria-label="BASIC öffnen"]')
        const labTarget = router.resolve(labCard.attributes('href')!)
        expect(labTarget.path).toBe(labPath)
        expect(labTarget.query).toMatchObject(lessonQuery)
        expect(labTarget.query.focus).toBe('1')
        expect(labTarget.query.preview).toBeUndefined()
        expect(labTarget.hash).toBe('#labor')
        await labCard.trigger('click')
        await flushPromises()

        expect(router.currentRoute.value.path).toBe(labPath)
        expect(router.currentRoute.value.query).toMatchObject(lessonQuery)
        expect(router.currentRoute.value.query.focus).toBe('1')
        expect(router.currentRoute.value.query.preview).toBeUndefined()
        expect(router.currentRoute.value.hash).toBe('#labor')
        expect(navigation.findAll('a').map(link => link.text())).toEqual(['Erklärungen', 'Multiple Choice', 'Tests', 'Spiele'])
        expect(navigation.get('[aria-pressed="true"]').text()).toBe('Erklärungen')

        const lab = wrapper.get('article[aria-labelledby="database-lab-title"]')
        await vi.waitFor(() => expect(lab.get('#database-lab-step').text()).toBe('Einen Ersatzpreis centgenau speichern'))
        const lesson = lab.get('#database-lab-step').text()
        expect(lab.find('a.workshop-link').exists()).toBe(false)
        expect(lab.find('a[href*="/workshop"]').exists()).toBe(false)

        const labBackLink = wrapper.get('a.explanations__back')
        const labBackTarget = router.resolve(labBackLink.attributes('href')!)
        expect(labBackTarget.path).toBe(overviewPath)
        expect(labBackTarget.query).toMatchObject(lessonQuery)
        expect(labBackTarget.query.focus).toBe('1')
        expect(labBackTarget.query.preview).toBeUndefined()
        await labBackLink.trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.path).toBe(overviewPath)
        expect(router.currentRoute.value.query).toMatchObject(lessonQuery)

        const workshopCard = wrapper.get('[aria-label="Verfügbare Erklärungen"]').get('[aria-label="SQL-Werkstätte öffnen"]')
        const workshopTarget = router.resolve(workshopCard.attributes('href')!)
        expect(workshopTarget.path).toBe(workshopPath)
        expect(workshopTarget.query).toMatchObject(lessonQuery)
        expect(workshopTarget.query.focus).toBe('1')
        expect(workshopTarget.query.preview).toBeUndefined()
        expect(workshopTarget.hash).toBe('#labor')
        await workshopCard.trigger('click')
        await flushPromises()
        await vi.waitFor(() => expect(wrapper.get('#workshop-title').text()).toBe('SQL-Werkstatt'))

        expect(router.currentRoute.value.path).toBe(workshopPath)
        expect(router.currentRoute.value.query).toMatchObject(lessonQuery)
        expect(router.currentRoute.value.query.focus).toBe('1')
        expect(router.currentRoute.value.query.preview).toBeUndefined()
        expect(router.currentRoute.value.hash).toBe('#labor')
        expect(navigation.findAll('a').map(link => link.text())).toEqual(['Erklärungen', 'Multiple Choice', 'Tests', 'Spiele'])
        expect(navigation.get('[aria-pressed="true"]').text()).toBe('Erklärungen')
        expect(wrapper.find('article[aria-labelledby="database-lab-title"]').exists()).toBe(false)
        expect(wrapper.find('.database-lab').exists()).toBe(false)

        const workshopBackLink = wrapper.get('a.explanations__back')
        const workshopBackTarget = router.resolve(workshopBackLink.attributes('href')!)
        expect(workshopBackTarget.path).toBe(overviewPath)
        expect(workshopBackTarget.query).toMatchObject(lessonQuery)
        expect(workshopBackTarget.query.focus).toBe('1')
        expect(workshopBackTarget.query.preview).toBeUndefined()
        await workshopBackLink.trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.path).toBe(overviewPath)

        await wrapper.get('[aria-label="Verfügbare Erklärungen"]').get('[aria-label="BASIC öffnen"]').trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.path).toBe(labPath)
        await vi.waitFor(() => expect(wrapper.get('article[aria-labelledby="database-lab-title"] #database-lab-step').text()).toBe(lesson))
        expect(wrapper.find('#workshop-title').exists()).toBe(false)

        await router.push('/admin/teaching-tools/database-workshop?quelle=kurs#workshop-title')
        await flushPromises()
        expect(router.currentRoute.value.fullPath).toBe(`${workshopPath}?quelle=kurs#workshop-title`)
        await vi.waitFor(() => expect(wrapper.get('#workshop-title').text()).toBe('SQL-Werkstatt'))
        expect(wrapper.find('article[aria-labelledby="database-lab-title"]').exists()).toBe(false)
    })

    it.each([false, true])('opens Skill Check beside BASIC, selects a topic and returns without preview (V4 = %s)', async (v4) => {
        const labPath = '/admin/teaching-tools/explanations/databases'
        const overviewPath = `${labPath}/overview`
        const skillCheckPath = `${labPath}/skill-check`
        const { wrapper, router } = await renderTools(overviewPath, 'mailpit', 42, ['teacher'], v4)

        const cards = wrapper.get('[aria-label="Verfügbare Erklärungen"]')
        expect(cards.findAll('li h2').map(heading => heading.text())).toEqual(['BASIC', 'BASIC /\nSkill Check', 'SQL-Werkstätte'])
        const skillCheckCard = cards.get('[aria-label="BASIC / Skill Check öffnen"]')
        expect(skillCheckCard.attributes('href')).toBe(skillCheckPath)
        expect(skillCheckCard.find('v-icon').attributes('icon')).toBe('mdi-clipboard-check-outline')
        expect(router.resolve(skillCheckCard.attributes('href')!).meta.capability).toBe('teaching')

        await skillCheckCard.trigger('click')
        await flushPromises()

        expect(router.currentRoute.value.path).toBe(skillCheckPath)
        const workspace = wrapper.get('article[aria-labelledby="database-skill-check-title"]')
        expect(workspace.classes()).toContain('database-lab')
        expect(wrapper.findAll('h1')).toHaveLength(1)
        expect(workspace.get('h1').text()).toBe('BASIC /\nSkill Check')
        const topics = workspace.get('[aria-label="Themen für den Skill Check"]')
        const topicButtons = topics.findAll('button')
        expect(topicButtons.map(button => button.text())).toEqual([
            'Tabellenentwurf inkl. Datentypen',
            'Einfache Selektionsabfragen',
            'Relationen',
        ])
        expect(topics.find('[aria-pressed="true"]').exists()).toBe(false)
        await topicButtons[0].trigger('click')
        await flushPromises()
        expect(topics.findAll('[aria-pressed="true"]').map(button => button.text())).toEqual(['Tabellenentwurf inkl. Datentypen'])
        await topicButtons[2].trigger('click')
        await flushPromises()
        expect(topics.findAll('[aria-pressed="true"]').map(button => button.text())).toEqual(['Relationen'])
        await topicButtons[2].trigger('click')
        await flushPromises()
        expect(topics.find('[aria-pressed="true"]').exists()).toBe(false)
        expect(workspace.findAll('p, nav, table, h2, a, [role="status"]')).toHaveLength(0)
        expect(wrapper.find('#database-lab-step, #workshop-title, .explanation-access, [role="dialog"], .explanation-tools button').exists()).toBe(false)
        expect(wrapper.text()).not.toContain('Vorschau')
        expect(window.axios.get).not.toHaveBeenCalled()
        expect(window.axios.post).not.toHaveBeenCalled()

        await router.push({
            path: skillCheckPath,
            query: { preview: '1', previewChapter: 'tabellenentwurf', previewStep: 'dezimalzahlen', chapter: 'tabellenentwurf' },
        })
        await flushPromises()

        expect(router.currentRoute.value.path).toBe(skillCheckPath)
        expect(router.currentRoute.value.query.preview).toBe('1')
        expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
        expect(wrapper.find('#database-lab-step, #workshop-title, .explanation-access, .lab-chapters, iframe').exists()).toBe(false)
        expect(wrapper.findAll('h1')).toHaveLength(1)
        expect(wrapper.get('#database-skill-check-title').text()).toBe('BASIC /\nSkill Check')
        expect(window.axios.get).not.toHaveBeenCalled()

        const backLink = wrapper.get('a.explanations__back')
        expect(backLink.text().trim()).toBe('← Zur Auswahl Datenbanken')
        await backLink.trigger('click')
        await flushPromises()

        expect(router.currentRoute.value.path).toBe(overviewPath)
        expect(router.currentRoute.value.query.preview).toBeUndefined()
        expect(router.currentRoute.value.query.previewChapter).toBeUndefined()
        expect(router.currentRoute.value.query.previewStep).toBeUndefined()
        expect(router.currentRoute.value.query.chapter).toBe('tabellenentwurf')
        expect(wrapper.find('article[aria-labelledby="database-skill-check-title"]').exists()).toBe(false)

        await router.push({ path: overviewPath, query: { preview: '1', quelle: 'kurs' } })
        await flushPromises()
        const skillCheckTarget = router.resolve(wrapper.get('[aria-label="BASIC / Skill Check öffnen"]').attributes('href')!)
        expect(skillCheckTarget.path).toBe(skillCheckPath)
        expect(skillCheckTarget.query).toEqual({ quelle: 'kurs' })
        expect(window.axios.get).not.toHaveBeenCalled()
    })

    it('shows the customers task and closed example schema for table choices in Skill Check', async () => {
        const { wrapper, router } = await renderTools('/admin/teaching-tools/explanations/databases/skill-check')
        const workspace = wrapper.get('article[aria-labelledby="database-skill-check-title"]')
        const topicButton = (label: string) => workspace.get('[aria-label="Themen für den Skill Check"]')
            .findAll('button').find(button => button.text() === label)!
        const tables = () => workspace.get('[aria-label="Tabellen für den Tabellenentwurf"]')
        const tableButton = (label: string) => tables().findAll('button').find(button => button.text() === label)!

        expect(workspace.find('[aria-label="Tabellen für den Tabellenentwurf"]').exists()).toBe(false)
        await topicButton('Tabellenentwurf inkl. Datentypen').trigger('click')
        await flushPromises()

        expect(tables().findAll('button').map(button => button.text())).toEqual([
            'Kunden', 'Artikel', 'Speisen', 'Beschwerden',
        ])
        expect(tables().findAll('button').every(button => button.attributes('aria-pressed') !== undefined)).toBe(true)
        expect(tables().findAll('[aria-pressed="true"]').map(button => button.text())).toEqual(['Kunden'])

        const customers = () => workspace.get('section[aria-labelledby="skill-check-customers-title"]')
        expect(customers().get('h2').text()).toBe('Kunden')
        expect(customers().text()).toContain('Stellen Sie sich vor, Sie würden ein Bekleidungsgeschäft besitzen. Sie wollen für Ihre Kundenverwaltung eine Tabelle erstellen, in der Sie alle wichtigen Daten zu Ihren Kunden speichern.')
        expect(customers().text()).toContain('Die Kundentabelle soll mindestens 15 sinnvolle Datenfelder beinhalten und jedenfalls über folgende Datentypen verfügen:')
        expect(customers().findAll('li').map(item => item.text())).toEqual([
            'Textfeld mit variabler Länge',
            'Zahlenfeld für Ganzzahlen',
            'Zahlenfeld für Dezimalzahlen',
            'Datumsfeld',
            'Wahr/Falsch-Feld',
        ])

        const disclosure = customers().get('details')
        expect(disclosure.attributes('open')).toBeUndefined()
        expect(disclosure.get('summary').text()).toBe('Mögliche Lösung - Schema')
        const schemaTable = disclosure.get('table')
        expect(schemaTable.get('caption').text()).toBe('Tabelle kunden · 17 Datenfelder')
        expect(schemaTable.get('thead').findAll('th').map(header => header.text()))
            .toEqual(['Feld', 'MySQL-Datentyp', 'Zweck'])
        const rows = schemaTable.get('tbody').findAll('tr').map(row => row.findAll('td').map(cell => cell.text()))
        expect(rows.map(row => row[0])).toEqual([
            'id', 'kundennummer', 'vorname', 'nachname', 'email', 'telefon', 'strasse', 'plz', 'ort', 'land', 'geburtsdatum',
            'registriert_am', 'treuepunkte', 'rabatt_prozent', 'newsletter', 'aktiv', 'bemerkungen',
        ])
        const typeFamilies = [...new Set(rows.map(row => row[1].split(/[ (]/)[0].replace(/^INTEGER$/, 'INT')))].sort()
        expect(typeFamilies).toEqual(['BOOLEAN', 'DATE', 'DECIMAL', 'INT', 'VARCHAR'])
        expect(rows[0]).toEqual(['id', 'INTEGER', 'AUTO_INCREMENT, Primärschlüssel'])
        expect(rows[1]).toEqual(['kundennummer', 'VARCHAR(10)', 'In Kundennummern können auch Buchstaben verwendet werden.'])
        expect(rows.find(row => row[0] === 'plz')![2]).toContain('führende Nullen')

        for (const label of ['Speisen', 'Beschwerden']) {
            await tableButton(label).trigger('click')
            await flushPromises()
            expect(tables().findAll('[aria-pressed="true"]').map(button => button.text())).toEqual([label])
            expect(workspace.find('section[aria-labelledby="skill-check-customers-title"]').exists()).toBe(false)
            expect(workspace.text()).not.toContain('Bekleidungsgeschäft')
        }

        await tableButton('Kunden').trigger('click')
        await flushPromises()
        expect(workspace.text()).toContain('Bekleidungsgeschäft')

        await tableButton('Speisen').trigger('click')
        await flushPromises()
        await topicButton('Relationen').trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.query).toMatchObject({ topic: 'relationen', table: 'speisen' })
        expect(workspace.find('[aria-label="Tabellen für den Tabellenentwurf"]').exists()).toBe(false)
        await topicButton('Tabellenentwurf inkl. Datentypen').trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.query).toMatchObject({ topic: 'tabellenentwurf', table: 'speisen' })
        expect(tables().get('[aria-pressed="true"]').text()).toBe('Speisen')
    })

    it('Skill Check shows the Artikel task with a closed schema that resets when switching exercises', async () => {
        const skillCheckPath = '/admin/teaching-tools/explanations/databases/skill-check'
        const { wrapper } = await renderTools(`${skillCheckPath}?topic=tabellenentwurf&table=artikel`)
        const workspace = wrapper.get('article[aria-labelledby="database-skill-check-title"]')
        const articles = () => workspace.find('section[aria-labelledby="skill-check-articles-title"]')
        const customers = () => workspace.find('section[aria-labelledby="skill-check-customers-title"]')
        const tableButton = (label: string) => workspace.get('[aria-label="Tabellen für den Tabellenentwurf"]')
            .findAll('button').find(button => button.text() === label)!

        expect(articles().exists()).toBe(true)
        expect(customers().exists()).toBe(false)
        expect(articles().get('h2').text()).toBe('Artikel')
        expect(articles().text()).toContain('mindestens 15 sinnvolle Datenfelder')

        const disclosure = articles().get('details')
        expect(disclosure.element.open).toBe(false)
        expect(disclosure.get('summary').text()).toBe('Mögliche Lösung - Schema')
        await disclosure.get('summary').trigger('click')
        expect(disclosure.element.open).toBe(true)

        const schemaTable = disclosure.get('table')
        expect(schemaTable.get('thead').findAll('th').map(header => header.text()))
            .toEqual(['Feld', 'MySQL-Datentyp', 'Zweck'])
        const rows = schemaTable.get('tbody').findAll('tr').map(row => row.findAll('td').map(cell => cell.text()))
        expect(rows.length).toBeGreaterThanOrEqual(15)
        expect(rows.every(([, , purpose]) => purpose.length > 0)).toBe(true)
        expect(rows.map(([field, type]) => [field, type])).toEqual(expect.arrayContaining([
            ['artikelnummer', 'VARCHAR(10)'],
            ['verkaufspreis', 'DECIMAL(8,2)'],
            ['lagerbestand', 'DECIMAL(8,2)'],
            ['mindestbestand', 'DECIMAL(8,2)'],
            ['im_sortiment_seit', 'DATE'],
            ['aktiv', 'BOOLEAN'],
        ]))

        await tableButton('Kunden').trigger('click')
        await flushPromises()
        expect(articles().exists()).toBe(false)
        expect(customers().get('details').element.open).toBe(false)

        await tableButton('Artikel').trigger('click')
        await flushPromises()
        expect(customers().exists()).toBe(false)
        expect(articles().get('details').element.open).toBe(false)
    })

    it('Skill Check shows the Speisen schema and restores the exercise on browser back', async () => {
        const skillCheckPath = '/admin/teaching-tools/explanations/databases/skill-check'
        const initialUrl = `${skillCheckPath}?topic=tabellenentwurf&table=speisen&quelle=kurs#pruefung`
        const { wrapper, router } = await renderTools(initialUrl)
        const workspace = () => wrapper.get('article[aria-labelledby="database-skill-check-title"]')
        const dishes = () => workspace().find('section[aria-labelledby="skill-check-dishes-title"]')
        const topics = () => workspace().get('[aria-label="Themen für den Skill Check"]')
        const tables = () => workspace().get('[aria-label="Tabellen für den Tabellenentwurf"]')
        const pressedTopics = () => topics().findAll('[aria-pressed="true"]').map(button => button.text())
        const pressedTables = () => tables().findAll('[aria-pressed="true"]').map(button => button.text())

        expect(router.currentRoute.value.query).toEqual({ topic: 'tabellenentwurf', table: 'speisen', quelle: 'kurs' })
        expect(router.currentRoute.value.hash).toBe('#pruefung')
        expect(pressedTopics()).toEqual(['Tabellenentwurf inkl. Datentypen'])
        expect(pressedTables()).toEqual(['Speisen'])
        expect(workspace().find('section[aria-labelledby="skill-check-customers-title"]').exists()).toBe(false)
        expect(dishes().text()).toContain('Sie besitzen ein Restaurant')
        expect(dishes().text()).toContain('mindestens 15 sinnvolle Datenfelder')
        const disclosure = dishes().get('details')
        expect(disclosure.element.open).toBe(false)
        await disclosure.get('summary').trigger('click')
        expect(disclosure.element.open).toBe(true)
        const rows = disclosure.findAll('tbody tr').map(row => row.findAll('td').map(cell => cell.text()))
        expect(rows.length).toBeGreaterThanOrEqual(15)
        expect(rows.every(([, , purpose]) => purpose.length > 0)).toBe(true)
        expect(rows.map(([field, type]) => [field, type])).toEqual(expect.arrayContaining([
            ['speisennummer', 'VARCHAR(10)'],
            ['zubereitungszeit_minuten', 'SMALLINT UNSIGNED'],
            ['verkaufspreis', 'DECIMAL(8,2)'],
            ['auf_der_karte_seit', 'DATE'],
            ['vegetarisch', 'BOOLEAN'],
        ]))

        await tables().findAll('button').find(button => button.text() === 'Artikel')!.trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.query).toEqual({ topic: 'tabellenentwurf', table: 'artikel', quelle: 'kurs' })
        expect(router.currentRoute.value.hash).toBe('#pruefung')
        expect(pressedTables()).toEqual(['Artikel'])
        expect(pressedTopics()).toEqual(['Tabellenentwurf inkl. Datentypen'])
        expect(dishes().exists()).toBe(false)

        router.back()
        await flushPromises()
        await vi.waitFor(() => expect(pressedTables()).toEqual(['Speisen']))
        expect(router.currentRoute.value.fullPath).toBe(initialUrl)
        expect(dishes().get('details').element.open).toBe(false)
    })

    it.each(['beschwerden', 'nachrichten'])('Skill Check shows the hotline exercise and schema for %s links', async table => {
        const path = '/admin/teaching-tools/explanations/databases/skill-check'
        const { wrapper } = await renderTools(`${path}?topic=tabellenentwurf&table=${table}`)
        const workspace = wrapper.get('article[aria-labelledby="database-skill-check-title"]')
        expect(workspace.get('[aria-label="Tabellen für den Tabellenentwurf"] [aria-pressed="true"]').text())
            .toBe('Beschwerden')
        const exercise = workspace.get('section[aria-labelledby="skill-check-complaints-title"]')
        expect(exercise.text()).toContain('Kundenhotline')
        expect(exercise.text()).toContain('mindestens 15 sinnvolle Datenfelder')

        const disclosure = exercise.get('details')
        expect(disclosure.element.open).toBe(false)
        await disclosure.get('summary').trigger('click')
        expect(disclosure.element.open).toBe(true)
        const rows = disclosure.findAll('tbody tr').map(row => row.findAll('td').map(cell => cell.text()))
        expect(rows.length).toBeGreaterThanOrEqual(15)
        expect(rows.every(([, , purpose]) => purpose.length > 0)).toBe(true)
        expect(rows.map(([field, type]) => [field, type])).toEqual(expect.arrayContaining([
            ['rueckrufnummer', 'VARCHAR(30)'],
            ['prioritaet', 'TINYINT UNSIGNED'],
            ['gewuenschte_erstattung', 'DECIMAL(8,2)'],
            ['rueckmeldung_bis', 'DATE'],
            ['rueckruf_erbeten', 'BOOLEAN'],
        ]))
    })

    it('Skill Check keeps an unknown topic query inactive without redirecting', async () => {
        const url = '/admin/teaching-tools/explanations/databases/skill-check?topic=unbekannt&table=speisen&quelle=kurs#pruefung'
        const { wrapper, router } = await renderTools(url)
        await flushPromises()
        const workspace = wrapper.get('article[aria-labelledby="database-skill-check-title"]')

        expect(router.currentRoute.value.fullPath).toBe(url)
        expect(workspace.get('[aria-label="Themen für den Skill Check"]').find('[aria-pressed="true"]').exists()).toBe(false)
        expect(workspace.find('[aria-label="Tabellen für den Tabellenentwurf"]').exists()).toBe(false)
    })

    it('Skill Check falls back to Kunden for an invalid table query with table design selected', async () => {
        const { wrapper, router } = await renderTools(
            '/admin/teaching-tools/explanations/databases/skill-check?topic=tabellenentwurf&table=unbekannt',
        )
        const workspace = wrapper.get('article[aria-labelledby="database-skill-check-title"]')

        expect(router.currentRoute.value.query.topic).toBe('tabellenentwurf')
        expect(workspace.get('[aria-label="Tabellen für den Tabellenentwurf"]')
            .findAll('[aria-pressed="true"]').map(button => button.text())).toEqual(['Kunden'])
        expect(workspace.get('section[aria-labelledby="skill-check-customers-title"] h2').text()).toBe('Kunden')
    })

    it.each([false, true])('previews the database lab in student mode and restores the teaching lesson (V4 = %s)', async (v4) => {
        const path = '/admin/teaching-tools/explanations/databases?quelle=kurs&chapter=tabellenentwurf&section=buecher&step=dezimalzahlen'
        const { wrapper, router } = await renderTools(path, 'mailpit', 42, ['teacher'], v4, true)
        const lab = wrapper.get('.database-lab')
        await vi.waitFor(() => expect(lab.get('#database-lab-step').text()).toBe('Einen Ersatzpreis centgenau speichern'))
        const previousLesson = lab.get('#database-lab-step').text()

        await wrapper.findAll('button').find(button => button.text() === 'Vorschau')!.trigger('click')
        await vi.waitFor(() => expect(wrapper.get('[role="dialog"] #database-lab-step').text()).toBe('Was ist eine Datenbank?'))
        expect(router.currentRoute.value.query).toMatchObject({
            preview: '1', quelle: 'kurs', chapter: 'tabellenentwurf', section: 'buecher', step: 'dezimalzahlen',
        })
        expect(router.currentRoute.value.query.previewChapter).toBeUndefined()
        expect(wrapper.findAll('#database-lab-title')).toHaveLength(1)

        const dialog = wrapper.get('[role="dialog"]')
        expect(dialog.attributes('aria-label')).toBe('Schüleransicht')
        await dialog.get('[aria-label="Lernteile"]').findAll('button')[1].trigger('click')
        await vi.waitFor(() => expect(router.currentRoute.value.query.previewChapter).toBe('tabellenentwurf'))
        expect(router.currentRoute.value.query.previewSection).toBe('einfuehrung')
        expect(router.currentRoute.value.query.previewStep).toBe('einfuehrung')
        expect(router.currentRoute.value.query.chapter).toBe('tabellenentwurf')
        expect(router.currentRoute.value.query.step).toBe('dezimalzahlen')
        expect(dialog.get('#database-lab-step').text()).toBe('Wie entwirft man eine Tabelle?')
        expect(dialog.find('a[href*="/workshop"], a[href*="database-lab-pilot"]').exists()).toBe(false)

        await dialog.get('[aria-label="Abschnitte zum Tabellenentwurf"]').findAll('button')
            .find(button => button.text().trim() === 'Bücher')!.trigger('click')
        await vi.waitFor(() => expect(router.currentRoute.value.query.previewSection).toBe('buecher'))
        expect(router.currentRoute.value.query.previewChapter).toBe('tabellenentwurf')
        expect(router.currentRoute.value.query.previewStep).toBeTruthy()
        expect(router.currentRoute.value.query.step).toBe('dezimalzahlen')

        await dialog.get('[aria-label="Erklärung schließen"]').trigger('click')
        await flushPromises()
        await vi.waitFor(() => expect(router.currentRoute.value.query.preview).toBeUndefined())
        expect(router.currentRoute.value.query).toEqual({
            quelle: 'kurs', chapter: 'tabellenentwurf', section: 'buecher', step: 'dezimalzahlen',
        })
        expect(wrapper.get('#database-lab-step').text()).toBe(previousLesson)
        expect(wrapper.get('.database-lab').find('a[href*="/workshop"], a.workshop-link').exists()).toBe(false)
    })

    it('restores the database lab preview location from previewChapter, previewSection and previewStep on fresh mount', async () => {
        const { wrapper, router } = await renderTools(
            '/admin/teaching-tools/explanations/databases?chapter=grundlagen&step=tabellenaufbau&preview=1&previewChapter=tabellenentwurf&previewSection=buecher&previewStep=dezimalzahlen',
            'mailpit', 42, ['teacher'], true,
        )
        await vi.waitFor(() => expect(wrapper.get('[role="dialog"] #database-lab-step').text()).toBe('Einen Ersatzpreis centgenau speichern'))

        await wrapper.get('[aria-label="Erklärung schließen"]').trigger('click')
        await flushPromises()
        await vi.waitFor(() => expect(router.currentRoute.value.query.preview).toBeUndefined())
        expect(router.currentRoute.value.query).toEqual({ chapter: 'grundlagen', step: 'tabellenaufbau' })
        await vi.waitFor(() => expect(wrapper.get('.database-lab #database-lab-step').text()).toBe('Tabelle, Datensatz, Spalte und Feld'))
    })

    const expectNoFocusMode = (wrapper) => {
        expect(wrapper.find('dialog').exists()).toBe(false)
        expect(wrapper.find('.database-focus-dialog').exists()).toBe(false)
        expect(wrapper.text()).not.toContain('Fokusmodus')
    }

    it('opens the Raspberry Pi lab from its overview and keeps the teacher lesson when leaving preview', async () => {
        const { wrapper, router } = await renderTools('/admin/teaching-tools/explanations', 'mailpit', 42, ['teacher'], true)
        const button = (label: string) => wrapper.findAll('button').find(item => item.text().trim() === label)!
        const lab = () => wrapper.get('article[aria-labelledby="raspberry-pi-lab-title"]')
        const raspberryOverviewPath = '/admin/teaching-tools/explanations/raspberry-pi/overview'

        await wrapper.get('[aria-label="Raspberry Pi öffnen"]').trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.path).toBe(raspberryOverviewPath)
        expect(wrapper.get('[aria-label="Verfügbare Erklärungen"]').get('[aria-label="Erste Schritte öffnen"]').text()).toContain('Erste Schritte')

        await wrapper.get('[aria-label="Erste Schritte öffnen"]').trigger('click')
        await vi.waitFor(() => expect(lab().get('h2').text()).toBe('Was ist ein Raspberry Pi Pico 2?'))
        expect(router.currentRoute.value.path).toBe('/admin/teaching-tools/explanations/raspberry-pi')
        expect(wrapper.get('.explanations__back').attributes('href')).toBe(raspberryOverviewPath)
        expect(lab().get('[aria-label="Lernteile"] [aria-current="step"]').text()).toContain('Erste Schritte')
        expect(lab().get('img[alt^="Raspberry Pi Pico 2"]').attributes('src')).toBeTruthy()
        const steps = lab().get('[aria-label="Lernschritte"]').findAll('button')
        expect(steps.map(step => step.text().replace(/^\d+/, ''))).toEqual([
            'Was ist das?', 'Thonny installieren', 'MicroPython installieren',
        ])
        await steps[1].trigger('click')
        const teacherLesson = lab().get('h2').text()
        expect(teacherLesson).toBe('Thonny installieren')
        await vi.waitFor(() => expect(router.currentRoute.value.query).toMatchObject({
            chapter: 'start', step: 'thonny-installieren', page: 'herunterladen',
        }))

        await button('Vorschau').trigger('click')
        await vi.waitFor(() => expect(wrapper.get('[role="dialog"] article h2').text()).toBe('Was ist ein Raspberry Pi Pico 2?'))
        expect(wrapper.get('[role="dialog"]').text()).not.toContain('Freigaben')
        await wrapper.get('[aria-label="Erklärung schließen"]').trigger('click')
        await vi.waitFor(() => expect(router.currentRoute.value.query.preview).toBeUndefined())
        expect(lab().get('h2').text()).toBe(teacherLesson)

        expectNoFocusMode(wrapper)
        expect(lab().get('h2').text()).toBe(teacherLesson)

        await wrapper.get('.explanations__back').trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.path).toBe(raspberryOverviewPath)
    })

    it('opens Projekt Blink and persists all ten lesson pages without opening the preview', async () => {
        const overview = '/admin/teaching-tools/explanations/raspberry-pi/overview'
        const { wrapper, router } = await renderTools(overview, 'mailpit', 42, ['teacher'], true)
        const cards = wrapper.get('[aria-label="Verfügbare Erklärungen"]')
        expect(cards.findAll('a').map(link => link.attributes('aria-label'))).toEqual([
            'Erste Schritte öffnen', 'Projekt Blink öffnen', 'Button & LED - Teil 1 öffnen',
            'Button & LED - Teil 2 öffnen',
        ])

        await cards.get('[aria-label="Projekt Blink öffnen"]').trigger('click')
        await vi.waitFor(() => expect(wrapper.get('.explanation-detail article h2').text()).toBe('Ziel'))
        const detail = wrapper.get('.explanation-detail')
        expect(router.currentRoute.value.path).toBe('/admin/teaching-tools/explanations/projekt-blink')
        expect(detail.findAll('h1').map(heading => heading.text())).toEqual(['Projekt Blink'])
        expect(detail.get('.explanations__back').attributes('href')).toBe(overview)
        const lesson = () => detail.get('article')
        expect(lesson().text()).toContain('Wir lassen eine externe LED blinken.')
        const pdf = lesson().get('a[download="projekt-blink.pdf"]')
        expect(pdf.text()).toBe('Projekt Blink als PDF')
        expect(pdf.attributes('href')).toMatch(/\/projekt-blink\.pdf(?:\?.*)?$/)
        const pageNav = () => lesson().get('[aria-label="Projekt-Blink-Seiten"]')
        const pageLabels = [
            'Ziel', 'Material', 'Widerstände', 'Farbcode', 'LED und Widerstand', 'Physik & Berechnung',
            'Breadboard', 'LED anschließen', 'Programmieren', 'Code optimieren',
        ]
        const pageSlugs = [
            'ziel', 'material', 'widerstaende', 'farbcode', 'led-und-widerstand', 'physik',
            'breadboard', 'led-anschliessen', 'programmieren', 'code-optimieren',
        ]
        expect(pageNav().findAll('button').map(button => button.text().replace(/^\d+\s*/, ''))).toEqual(pageLabels)
        const action = (label: string) => lesson().findAll('button').find(button => button.text() === label)!
        const pageHeadings = [
            'Ziel',
            'Das brauchst du',
            'Widerstände',
            'Farbcode',
            'LED und Widerstand kurz verstehen',
            'Physik & Berechnung',
            'Das Breadboard (Steckbrett) verstehen',
            'LED anschließen',
            'Blinken programmieren',
            'Code optimieren',
        ]
        expect(action('Zurück').attributes()).toHaveProperty('disabled')
        expect(lesson().find('pre').exists()).toBe(false)
        await pageNav().findAll('button')[0].trigger('click')
        await flushPromises()

        for (const [index, title] of pageHeadings.entries()) {
            expect(lesson().findAll('h2').map(heading => heading.text())).toEqual([title])
            expect(router.currentRoute.value.query.seite).toBe(pageSlugs[index])
            expect(pageNav().get('[aria-current="step"]').attributes('aria-label'))
                .toBe(`Seite ${index + 1}: ${pageLabels[index]}`)
            if (title === 'Das brauchst du') {
                expect(lesson().findAll('li')[0].text()).toContain('Raspberry Pi Pico 2 mit angelöteten Stiftleisten')
                expect(lesson().text()).toMatch(/220\s*Ω/)
                expect(lesson().text()).not.toContain('Farbringe:')
                expect(detail.text()).not.toContain('Wir lassen eine externe LED blinken.')
            }
            if (title === 'Widerstände') {
                expect(lesson().find('table').exists()).toBe(false)
                expect(lesson().text()).not.toContain('Ring 1:')
                expect(lesson().text()).toMatch(/1\s*kΩ/)
                expect(lesson().text()).toMatch(/10\s*kΩ/)
            }
            if (title === 'Farbcode') {
                expect(lesson().text()).toContain('4-Band-Code')
                expect(lesson().get('[aria-label="Widerstände mit ihren vier Farbringen"]').findAll('svg')).toHaveLength(3)
                expect(lesson().text()).toMatch(/22\s*×\s*10\s*=\s*220\s*Ω/)
                expect(lesson().text()).toMatch(/209\s*(?:[–-]|bis)\s*231\s*Ω/)
                const colorReference = lesson().get('details')
                expect(colorReference.get('summary').text()).toBe('Farbtabelle zum Nachschlagen')
                expect(colorReference.attributes()).not.toHaveProperty('open')
                expect(colorReference.get('table').text()).toContain('Silber')
            }
            if (title === 'LED und Widerstand kurz verstehen') {
                expect(lesson().text()).not.toContain('Spannung und Strom einer LED')
            }
            if (title === 'Physik & Berechnung') {
                expect(lesson().text()).toContain('Spannung und Strom einer LED')
                expect(lesson().text()).toContain('Datenblatt')
                expect(lesson().text()).toContain('5,9 mA')
            }
            if (title === 'Blinken programmieren') {
                expect(lesson().get('pre').text()).not.toContain('except')
            }
            if (index < pageHeadings.length - 1) {
                await action('Weiter').trigger('click')
                await flushPromises()
            }
        }
        expect(action('Weiter').attributes()).toHaveProperty('disabled')
        const optimizedCode = lesson().get('pre').text()
        expect(optimizedCode).toContain('led = Pin(15, Pin.OUT)')
        expect(optimizedCode).toContain('except KeyboardInterrupt:')
        expect(optimizedCode).toContain('finally:')
        expect(optimizedCode).toContain('# GP15')
        expect(lesson().text()).toContain('Python ignoriert ihn bis zum Zeilenende.')
        expect(document.activeElement).toBe(lesson().get('h2').element)

        await action('Zurück').trigger('click')
        await flushPromises()
        expect(lesson().get('h2').text()).toBe('Blinken programmieren')
        await action('Zurück').trigger('click')
        await flushPromises()
        expect(lesson().get('h2').text()).toBe('LED anschließen')
        expect(lesson().text()).toContain('Bauen nur bei ausgestecktem USB')
        const activeWiringStep = () => lesson().get('[aria-label="Aufbauschritte"] [aria-current="step"]').text()
        const nextWiringStep = () => lesson().findAll('button').find(button => button.text() === 'Nächster Aufbauschritt')!.trigger('click')
        expect(activeWiringStep()).toContain('Pico bereitlegen')
        await nextWiringStep()
        await flushPromises()
        expect(activeWiringStep()).toContain('Pico einsetzen')
        await nextWiringStep()
        await flushPromises()
        expect(lesson().get('h2').text()).toBe('LED anschließen')
        expect(activeWiringStep()).toContain('Widerstand')
        expect(router.currentRoute.value.query).toMatchObject({ seite: 'led-anschliessen', aufbau: '2' })
        await pageNav().findAll('button')[0].trigger('click')
        await flushPromises()
        expect(lesson().get('h2').text()).toBe('Ziel')
        expect(router.currentRoute.value.query).toEqual({ seite: 'ziel' })

        await wrapper.findAll('button').find(button => button.text() === 'Vorschau')!.trigger('click')
        await vi.waitFor(() => expect(wrapper.get('[role="dialog"] h1').text()).toBe('Projekt Blink'))
        expectNoFocusMode(wrapper)
        const preview = wrapper.get('[role="dialog"] article')
        expect(preview.get('h2').text()).toBe('Ziel')
        await preview.get('button[aria-label="Seite 4: Farbcode"]').trigger('click')
        await flushPromises()
        expect(preview.get('h2').text()).toBe('Farbcode')
        await preview.get('button[aria-label="Seite 9: Programmieren"]').trigger('click')
        await flushPromises()
        expect(preview.get('h2').text()).toBe('Blinken programmieren')
        expect(router.currentRoute.value.query).toMatchObject({ seite: 'ziel', preview: '1', previewPage: 'programmieren' })
    })

    it('restores a Projekt Blink subsection from a direct URL and browser history', async () => {
        const path = '/admin/teaching-tools/explanations/projekt-blink'
        const { wrapper, router } = await renderTools(`${path}?seite=led-anschliessen&aufbau=3&ansicht=test#projekt`, 'mailpit', 42, ['teacher'], true)
        const article = () => wrapper.get('article.blink-explanation')
        const activeWiringStep = () => article().get('[aria-label="Aufbauschritte"] [aria-current="step"]').text()
        await vi.waitFor(() => expect(article().get('h2').text()).toBe('LED anschließen'))
        expect(activeWiringStep()).toMatch(/^3\b/)

        await article().get('[aria-label="Seite 7: Breadboard"]').trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.query).toEqual({ ansicht: 'test', seite: 'breadboard' })
        expect(router.currentRoute.value.hash).toBe('#projekt')
        router.back()
        await vi.waitFor(() => expect(activeWiringStep()).toMatch(/^3\b/))
        router.forward()
        await vi.waitFor(() => expect(article().get('h2').text()).toBe('Das Breadboard (Steckbrett) verstehen'))

        await router.push(`${path}?seite=led-anschliessen&aufbau=0&aufbau=4`)
        expect(activeWiringStep()).toMatch(/^0\b/)
        await router.push(`${path}?seite=unbekannt`)
        expect(article().get('h2').text()).toBe('Ziel')
    })

    it('opens Button & LED - Teil 2 from the Raspberry Pi overview and guides readers through the test', async () => {
        const overview = '/admin/teaching-tools/explanations/raspberry-pi/overview'
        const { wrapper, router } = await renderTools(overview, 'mailpit', 42, ['teacher'], true)

        await wrapper.get('a[aria-label="Button & LED - Teil 2 öffnen"]').trigger('click')
        await vi.waitFor(() => expect(wrapper.get('.explanation-detail article h2').text()).toBe('Ziel'))
        expect(router.currentRoute.value.path).toBe('/admin/teaching-tools/explanations/button-led-2')
        expect(wrapper.get('.explanation-detail h1').text()).toBe('Button & LED - Teil 2')
        const lesson = () => wrapper.get('.explanation-detail article')
        expect(lesson().get('nav[aria-label="Projektseiten"]').findAll('button').map(button => button.text()))
            .toEqual(['1 · Ziel', '2 · Debounce', '3 · Aufbau', '4 · Programmierung', '5 · Test'])
        expect(lesson().text()).toContain('Einmal drücken: Licht an. Noch einmal drücken: Licht aus.')
        expect(lesson().text()).toContain('nach dem Loslassen weiter')
        expect(lesson().find('a[download]').exists()).toBe(false)

        await lesson().get('button.button-led-page-action--next').trigger('click')
        await vi.waitFor(() => expect(lesson().get('h2').text()).toBe('Debounce beim Drucktaster'))
        expect(router.currentRoute.value.query.seite).toBe('debounce')
        expect(lesson().text()).toContain('Das nennt man Bounce')
        expect(lesson().get('.button-led-page-status').text()).toBe('Seite 2 von 5')

        await lesson().get('button.button-led-page-action--next').trigger('click')
        await vi.waitFor(() => expect(lesson().get('h2').text()).toBe('Aufbau'))
        const [buttonPicture, ledPicture] = lesson().findAll('.button-led-build svg[role="img"]')
        expect(buttonPicture.find('[data-part="button"]').exists()).toBe(true)
        expect(ledPicture.find('[data-external-led="red"]').exists()).toBe(true)
        expect(lesson().find('.button-led-build button').exists()).toBe(false)

        await lesson().get('button.button-led-page-action--next').trigger('click')
        await vi.waitFor(() => expect(lesson().get('h2').text()).toBe('Programmierung'))
        expect(router.currentRoute.value.query.seite).toBe('toggle-programmierung')
        expect(lesson().get('pre code').text()).toContain('def reverseGPIO():')

        await lesson().get('button.button-led-page-action--next').trigger('click')
        await vi.waitFor(() => expect(lesson().get('h2').text()).toBe('Test'))
        expect(lesson().get('.button-led-page-status').text()).toBe('Seite 5 von 5')
        expect(lesson().get('button.button-led-page-action--next').attributes('disabled')).toBeDefined()

        await router.push({ query: { seite: 'material' } })
        expect(lesson().get('h2').text()).toBe('Ziel')
        expect(lesson().text()).not.toContain('Material')
    })

    it('separates Button & LED material, assembly and programming across navigation and history', async () => {
        const path = '/admin/teaching-tools/explanations/button-led'
        const startUrl = `${path}?seite=material&quelle=kurs#aufbau`
        const { wrapper, router } = await renderTools(startUrl, 'mailpit', 42, ['teacher'], true)
        const lesson = () => wrapper.get('.explanation-detail article.button-led-explanation')
        const pageNav = () => lesson().get('.button-led-page-nav')
        const action = (label: string) => lesson().findAll('button').find(button => button.text() === label)!

        await vi.waitFor(() => expect(lesson().get('h2').text()).toBe('Materialliste'))
        expect(pageNav().findAll('button').map(button => button.text())).toEqual([
            '1 · Ziel', '2 · Taster verstehen', '3 · Material', '4 · Zusammenbau', '5 · Programmierung', '6 · Erweiterung',
        ])
        expect(pageNav().get('[aria-current="step"]').text()).toBe('3 · Material')
        expect(lesson().get('.button-led-page-status').text()).toBe('Seite 3 von 6')
        expect(lesson().get('section.button-led-section').findAll('li').map(item => item.text().replace(/\s+/g, ' ').trim())).toEqual([
            '1 Raspberry Pi Pico 2 mit Stiftleisten',
            '1 vierbeiniger Drucktaster',
            '1 Steckbrett mit Mittelgraben (mindestens 36 Spalten)',
            '2 Widerstände mit je 10 kΩ',
            '3 Jumperkabel: rot, grün und schwarz',
        ])
        expect(lesson().text()).not.toContain('Micro-USB')
        expect(lesson().find('.button-led-wiring-guide').exists()).toBe(false)
        expect(lesson().find('.button-led-safety').exists()).toBe(false)
        expect(lesson().find('.button-led-pinout').exists()).toBe(false)
        expect(lesson().find('pre').exists()).toBe(false)
        expect(action('Zurück').attributes()).not.toHaveProperty('disabled')
        expect(action('Weiter').attributes()).not.toHaveProperty('disabled')

        await action('Weiter').trigger('click')
        await flushPromises()
        expect(lesson().get('h2').text()).toBe('Zusammenbau')
        expect(lesson().get('.button-led-page-status').text()).toBe('Seite 4 von 6')
        expect(router.currentRoute.value.query).toEqual({ seite: 'zusammenbau', quelle: 'kurs' })
        expect(router.currentRoute.value.hash).toBe('#aufbau')
        expect(pageNav().get('[aria-current="step"]').text()).toBe('4 · Zusammenbau')
        expect(lesson().get('.button-led-safety').text()).toContain('Nur ohne Strom verkabeln.')
        expect(lesson().get('.button-led-wiring-guide').exists()).toBe(true)
        expect(lesson().get('.button-led-wiring-guide [aria-label="Aufbauschritte"] [aria-current="step"]').text())
            .toBe('0 · Pico 2 bereitlegen')
        expect(lesson().findAll('.button-led-pinout summary').map(summary => summary.text()))
            .toEqual(['Pinbelegung des Pico 2 nachschlagen'])
        expect(lesson().get('.button-led-pinout').text()).toContain('Pin 36 – 3V3 (OUT)')
        expect(lesson().find('pre').exists()).toBe(false)

        await action('Weiter').trigger('click')
        await flushPromises()
        expect(lesson().get('h2').text()).toBe('Programmierung')
        expect(lesson().get('.button-led-page-status').text()).toBe('Seite 5 von 6')
        expect(router.currentRoute.value.query).toEqual({ seite: 'programmierung', quelle: 'kurs' })
        expect(router.currentRoute.value.hash).toBe('#aufbau')
        expect(action('Weiter').attributes()).not.toHaveProperty('disabled')
        expect(lesson().find('.button-led-wiring-guide').exists()).toBe(false)
        expect(lesson().find('.button-led-safety').exists()).toBe(false)
        expect(lesson().find('.button-led-pinout').exists()).toBe(false)
        expect(lesson().text()).toContain('Micro-USB-Datenkabel')
        expect(lesson().text()).toContain('Kontrolle')
        expect(lesson().text()).toContain('Thonny')
        const code = lesson().get('pre.button-led-code code')
        expect(code.element.closest('details')).toBeNull()
        const program = code.element.textContent ?? ''
        expect(program).toContain('led = Pin("LED",Pin.OUT)\nbutton = Pin(13,Pin.IN)')
        expect(program).toContain('led.on()\nsleep(1)\nled.off()')
        expect(program).toContain('if button.value() == 0:')
        expect(program).toContain('except KeyboardInterrupt:')
        expect(program).toMatch(/sleep\(0\.5\)\n {4}led\.off\(\)$/)
        const codeCard = lesson().get('figure[aria-labelledby="button-led-code-title"]')
        expect(codeCard.get('figcaption').text()).toBe('MicroPython-Programm · für Thonny')
        const numberedLines = codeCard.get('ol[aria-hidden="true"]').findAll('li').map(line => Number(line.text()))
        expect(numberedLines).toEqual(program.split('\n').map((_, index) => index + 1))

        await action('Zurück').trigger('click')
        await flushPromises()
        expect(lesson().get('h2').text()).toBe('Zusammenbau')
        expect(router.currentRoute.value.query).toEqual({ seite: 'zusammenbau', quelle: 'kurs' })

        await pageNav().findAll('button').find(button => button.text() === '3 · Material')!.trigger('click')
        await flushPromises()
        expect(lesson().get('h2').text()).toBe('Materialliste')
        expect(router.currentRoute.value.query).toEqual({ seite: 'material', quelle: 'kurs' })
        expect(router.currentRoute.value.hash).toBe('#aufbau')

        router.back()
        await vi.waitFor(() => expect(lesson().get('h2').text()).toBe('Zusammenbau'))
        expect(router.currentRoute.value.query.seite).toBe('zusammenbau')

        router.back()
        await vi.waitFor(() => expect(lesson().get('h2').text()).toBe('Programmierung'))
        expect(router.currentRoute.value.query).toEqual({ seite: 'programmierung', quelle: 'kurs' })

        router.back()
        await vi.waitFor(() => expect(lesson().get('h2').text()).toBe('Zusammenbau'))
        router.back()
        await vi.waitFor(() => expect(lesson().get('h2').text()).toBe('Materialliste'))
        expect(router.currentRoute.value.fullPath).toBe(startUrl)
        expect(lesson().find('.button-led-wiring-guide').exists()).toBe(false)
        expect(lesson().find('pre').exists()).toBe(false)

        await action('6 · Erweiterung').trigger('click')
        await flushPromises()
        expect(pageNav().get('[aria-current="step"]').text()).toBe('6 · Erweiterung')
        expect(router.currentRoute.value.query).toEqual({ seite: 'erweiterung', quelle: 'kurs' })
        expect(router.currentRoute.value.hash).toBe('#aufbau')
    })

    it('opens Button & LED and restores the onboard LED guide from its assembly URL', async () => {
        const path = '/admin/teaching-tools/explanations/button-led'
        const { wrapper, router } = await renderTools(`${path}?seite=zusammenbau`, 'mailpit', 42, ['teacher'], true)
        const lesson = () => wrapper.get('.explanation-detail article')
        await vi.waitFor(() => expect(lesson().get('h2').text()).toBe('Zusammenbau'))
        expect(lesson().get('.button-led-safety').text()).toContain('Nur ohne Strom verkabeln.')
        expect(lesson().get('.button-led-pinout').text()).toMatch(/hier liest der Pico 2 den Taster/i)
        expect(lesson().find('pre').exists()).toBe(false)

        const wiring = () => lesson().get('.button-led-wiring-guide')
        const activeWiring = () => wiring().get('[aria-label="Aufbauschritte"] [aria-current="step"]').text()
        const wiringButton = (label: string) => wiring().findAll('button').find(button => button.text() === label)!
        const overlayButton = () => wiring().findAll('button').find(button => button.attributes('aria-label') === 'Taster in der Zeichnung')
        const svgLabel = () => wiring().get('svg[role="img"]').attributes('aria-label') ?? ''

        expect(activeWiring()).toBe('0 · Pico 2 bereitlegen')
        expect(wiring().text()).toContain('Noch nicht eingesteckt')
        expect(wiring().find('[data-usb-cable]').exists()).toBe(false)
        expect(wiring().findAll('[data-jumper]')).toHaveLength(0)
        expect(wiring().findAll('[data-resistor]')).toHaveLength(0)
        expect(overlayButton()).toBeUndefined()
        expect(wiring().findAll('[data-loose-pico-pads="top"] > circle')).toHaveLength(20)
        expect(wiring().findAll('[data-loose-pico-pads="bottom"] > circle')).toHaveLength(20)

        await wiringButton('Fertigen Aufbau ansehen').trigger('click')
        await flushPromises()
        expect(activeWiring()).toBe('5 · GND und Kontrolle')
        expect(wiring().findAll('[data-jumper]')).toHaveLength(3)
        expect(wiring().findAll('[data-resistor]')).toHaveLength(2)
        expect(wiring().find('[data-usb-cable]').exists()).toBe(false)
        expect(wiring().get('.wiring-endpoints').text()).toContain('I17 → I29')
        expect(wiring().get('.wiring-endpoints').text()).toContain('J29 → J32')
        expect(wiring().get('.wiring-endpoints').text()).toContain('B5 → B29')
        expect(wiring().get('.wiring-endpoints').text()).toContain('D29 → D32')
        expect(wiring().get('.wiring-endpoints').text()).toContain('J18 → J34')
        expect(wiring().text()).not.toContain('I17 → I24')
        expect(wiringButton('Gedrückt')).toBeUndefined()
        expect(overlayButton()).toBeUndefined()
        expect(svgLabel()).toContain('abgezogen')

        await wiringButton('Nächster Aufbauschritt').trigger('click')
        await flushPromises()
        expect(activeWiring()).toBe('6 · LED testen')
        expect(wiring().find('[data-usb-cable]').exists()).toBe(true)
        expect(wiring().findAll('[data-jumper]')).toHaveLength(3)
        expect(wiring().findAll('[data-resistor]')).toHaveLength(2)
        expect(wiring().get('[role="status"]').text()).toContain('GP13 = 1 (HIGH)')
        expect(wiring().get('[role="status"]').text()).toContain('Board-LED: aus')
        expect(overlayButton()).toBeDefined()

        const drawnButton = overlayButton()!
        await drawnButton.trigger('pointerdown', { button: 0, pointerId: 1 })
        expect(wiring().get('[role="status"]').text()).toContain('GP13 = 0 (LOW)')
        expect(wiring().get('[data-board-led]').attributes('data-board-led')).toBe('an')
        await drawnButton.trigger('pointerup', { button: 0, pointerId: 1 })
        expect(wiring().get('[role="status"]').text()).toContain('GP13 = 1 (HIGH)')
        expect(wiring().get('[data-board-led]').attributes('data-board-led')).toBe('aus')

        await wiringButton('Gedrückt').trigger('click')
        expect(wiring().get('[role="status"]').text()).toContain('GP13 = 0 (LOW)')
        expect(wiring().get('[role="status"]').text()).toContain('Board-LED: an (grün)')
        expect(wiring().get('[data-board-led]').attributes('data-board-led')).toBe('an')

        await wiringButton('Losgelassen').trigger('click')
        expect(wiring().get('[role="status"]').text()).toContain('GP13 = 1 (HIGH)')
        expect(wiring().get('[role="status"]').text()).toContain('Board-LED: aus')
        expect(wiring().get('[data-board-led]').attributes('data-board-led')).toBe('aus')

        await wiringButton('Gedrückt').trigger('click')
        await wiringButton('Aufbau neu starten').trigger('click')
        await flushPromises()
        expect(activeWiring()).toBe('0 · Pico 2 bereitlegen')
        expect(wiringButton('Gedrückt')).toBeUndefined()
        expect(overlayButton()).toBeUndefined()
        expect(wiring().find('[data-usb-cable]').exists()).toBe(false)
        expect(wiring().find('[data-board-led]').exists()).toBe(false)

        await lesson().findAll('button').find(button => /^1\s*·?\s*Ziel$/.test(button.text()))!.trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.query.seite).toBe('ziel')
        expect(lesson().text()).toContain('gedrückt')
        expect(lesson().text()).toContain('loslässt')
        expect(lesson().text()).toContain('Momenttaster')
        expect(lesson().find('img').exists()).toBe(false)

        router.back()
        await vi.waitFor(() => expect(lesson().get('h2').text()).toBe('Zusammenbau'))
        expect(router.currentRoute.value.query.seite).toBe('zusammenbau')
        await vi.waitFor(() => expect(lesson().get('.button-led-wiring-guide').exists()).toBe(true))
        expect(lesson().get('.button-led-wiring-guide [aria-label="Aufbauschritte"] [aria-current="step"]').text())
            .toBe('0 · Pico 2 bereitlegen')
        expect(lesson().find('[data-usb-cable]').exists()).toBe(false)
    })

    it('shows the same button state in both diagrams and puts its breadboard on a separate Button & LED subpage', async () => {
        const path = '/admin/teaching-tools/explanations/button-led'
        const { wrapper, router } = await renderTools(`${path}?seite=taster`, 'mailpit', 42, ['teacher'], true)
        const lesson = () => wrapper.get('article.button-led-explanation')
        const contacts = () => wrapper.get('section[aria-labelledby="button-led-contacts-title"]')
        await vi.waitFor(() => expect(contacts().get('h2').text()).toBe('Taster verstehen'))
        const state = (label: string) => contacts().findAll('button').find(button => button.text() === label)!
        const nextPage = () => lesson().findAll('button').find(button => button.text() === 'Weiter')!.trigger('click')
        const status = () => contacts().get('[aria-live="polite"]').text()
        const diagramLabels = () => contacts().findAll('svg[role="img"]').map(diagram => diagram.attributes('aria-label'))

        expect(contacts().find('table').exists()).toBe(false)
        expect(state('Losgelassen').attributes('aria-pressed')).toBe('true')
        expect(status()).toMatch(/getrennt|offen/)
        expect(status()).toContain('1 (HIGH)')
        expect(diagramLabels()).toEqual([expect.stringContaining('losgelassen'), expect.stringContaining('Messpunkt liegen über den Pull-up-Widerstand etwa 3,3 V')])

        await state('Gedrückt').trigger('click')
        expect(state('Gedrückt').attributes('aria-pressed')).toBe('true')
        expect(state('Losgelassen').attributes('aria-pressed')).toBe('false')
        expect(status()).toMatch(/verbunden|geschlossen/)
        expect(status()).toContain('0 (LOW)')
        expect(diagramLabels()).toEqual([expect.stringContaining('gedrückt'), expect.stringContaining('Am Messpunkt liegen 0 V an')])
        expect(contacts().text()).toContain('Oben bleiben 3,3 V')

        await state('Losgelassen').trigger('click')
        expect(status()).toMatch(/getrennt|offen/)

        await nextPage()
        await vi.waitFor(() => expect(contacts().get('h2').text()).toBe('Steckbrett und Messwerte'))
        expect(router.currentRoute.value.query.seite).toBe('taster-steckbrett')
        expect(lesson().get('nav[aria-label="Projektseiten"] [aria-current="step"]').text()).toBe('2 · Taster verstehen')
        const partNavigation = () => contacts().get('nav[aria-label="Teilseiten zu Taster verstehen"]')
        expect(partNavigation().get('[aria-current="step"]').text()).toBe('2 · Steckbrett und Messwerte')
        expect(diagramLabels()).toHaveLength(0)

        const breadboard = contacts().get('section[aria-labelledby="push-button-breadboard-title"]')
        const drawing = breadboard.get('img')
        expect(drawing.attributes('alt')).toContain('Steckbrett')
        expect(drawing.attributes('alt')).toContain('GP13')
        expect(drawing.attributes('src')).toBeTruthy()
        expect(drawing.attributes('width')).toBe('984')
        expect(drawing.attributes('height')).toBe('590')
        const enlarge = breadboard.findAll('a').find(link => link.text() === 'Zeichnung vergrößern')!
        expect(enlarge.attributes('href')).toBe(drawing.attributes('src'))
        expect(enlarge.attributes('target')).toBe('_blank')

        const voltageTable = breadboard.get('table')
        expect(voltageTable.text()).toContain('GND')
        expect(voltageTable.get('thead').findAll('th').map(header => header.text())).toEqual(['Anschluss', 'Losgelassen', 'Gedrückt'])
        expect(voltageTable.get('tbody').findAll('tr').map(row => row.findAll('th, td').map(cell => cell.text()))).toEqual([
            ['5', '3,3 V', '3,3 V'],
            ['6·1·3·8', '3,3 V', '0 V'],
            ['2·4', '0 V', '0 V'],
            ['7·GP13', 'ca. 3,3 V → 1', 'ca. 0 V → 0'],
        ])
        router.back()
        await vi.waitFor(() => expect(contacts().get('h2').text()).toBe('Taster verstehen'))
        expect(router.currentRoute.value.query.seite).toBe('taster')
        await partNavigation().findAll('button').find(button => button.text() === '2 · Steckbrett und Messwerte')!.trigger('click')
        await vi.waitFor(() => expect(router.currentRoute.value.query.seite).toBe('taster-steckbrett'))
        await nextPage()
        await vi.waitFor(() => expect(lesson().get('h2').text()).toBe('Materialliste'))
    })

    it('opens Projekt Blink with legacy focus=1 in the normal view and keeps page, query and hash during navigation and preview', async () => {
        const path = '/admin/teaching-tools/explanations/projekt-blink'
        const startUrl = `${path}?seite=widerstaende&ansicht=test&focus=1#projekt`
        const { wrapper, router } = await renderTools(startUrl, 'mailpit', 42, ['teacher'], true)
        const blink = () => wrapper.get('article.blink-explanation')
        const pageButton = (label: string) => blink().get(`button[aria-label="${label}"]`)
        await vi.waitFor(() => expect(blink().get('h2').text()).toBe('Widerstände'))

        expect(router.currentRoute.value.fullPath).toBe(startUrl)
        expect(router.currentRoute.value.query).toEqual({ seite: 'widerstaende', ansicht: 'test', focus: '1' })
        expect(router.currentRoute.value.hash).toBe('#projekt')
        expect(wrapper.findAll('article.blink-explanation')).toHaveLength(1)
        expectNoFocusMode(wrapper)

        await pageButton('Seite 6: Physik & Berechnung').trigger('click')
        await flushPromises()
        expect(blink().get('h2').text()).toBe('Physik & Berechnung')
        expect(router.currentRoute.value.query).toEqual({ seite: 'physik', ansicht: 'test', focus: '1' })
        expect(router.currentRoute.value.hash).toBe('#projekt')
        expectNoFocusMode(wrapper)

        await wrapper.findAll('.explanation-tools button').find(button => button.text().trim() === 'Vorschau')!.trigger('click')
        await vi.waitFor(() => expect(wrapper.get('[role="dialog"] h1').text()).toBe('Projekt Blink'))
        expect(wrapper.get('[role="dialog"]').element.tagName).not.toBe('DIALOG')
        expect(router.currentRoute.value.query).toMatchObject({ seite: 'physik', ansicht: 'test', focus: '1', preview: '1' })
        expect(wrapper.findAll('article.blink-explanation')).toHaveLength(1)
        expect(wrapper.find('[role="dialog"] article.blink-explanation').exists()).toBe(true)
        expectNoFocusMode(wrapper)

        await wrapper.get('[aria-label="Erklärung schließen"]').trigger('click')
        await vi.waitFor(() => expect(router.currentRoute.value.query.preview).toBeUndefined())
        expect(router.currentRoute.value.query).toEqual({ seite: 'physik', ansicht: 'test', focus: '1' })
        expect(router.currentRoute.value.hash).toBe('#projekt')
        await vi.waitFor(() => expect(blink().get('h2').text()).toBe('Physik & Berechnung'))
        expectNoFocusMode(wrapper)
    })

    it('opens Button & LED with legacy focus=1 in the normal view without a focus dialog and keeps its page and query', async () => {
        const path = '/admin/teaching-tools/explanations/button-led'
        const startUrl = `${path}?seite=material&focus=1&quelle=kurs#taster`
        const { wrapper, router } = await renderTools(startUrl, 'mailpit', 42, ['teacher'], true)
        const lesson = () => wrapper.get('article.button-led-explanation')
        await vi.waitFor(() => expect(lesson().get('h2').text()).toBe('Materialliste'))

        expect(lesson().get('section.button-led-section').findAll('li')).toHaveLength(5)
        expect(lesson().find('.button-led-wiring-guide').exists()).toBe(false)
        expect(lesson().find('pre').exists()).toBe(false)
        expect(router.currentRoute.value.fullPath).toBe(startUrl)
        expectNoFocusMode(wrapper)

        await lesson().get('.button-led-page-nav').findAll('button')
            .find(button => button.text().includes('Taster verstehen'))!.trigger('click')
        await vi.waitFor(() => expect(lesson().get('h2').text()).toBe('Taster verstehen'))
        expect(router.currentRoute.value.query).toEqual({ seite: 'taster', focus: '1', quelle: 'kurs' })
        expect(router.currentRoute.value.hash).toBe('#taster')
        expectNoFocusMode(wrapper)

        router.back()
        await vi.waitFor(() => expect(lesson().get('h2').text()).toBe('Materialliste'))
        expect(router.currentRoute.value.fullPath).toBe(startUrl)
        expectNoFocusMode(wrapper)
    })

    it('shows one Thonny installation step at a time and returns to the last step from MicroPython', async () => {
        const { wrapper } = await renderTools('/admin/teaching-tools/explanations/raspberry-pi', 'mailpit', 42, ['teacher'], true)
        const button = (label: string) => wrapper.findAll('button')
            .find(item => item.text().replace(/^\d+/, '').trim() === label)!
        const lesson = () => wrapper.get('section[aria-labelledby="raspberry-pi-lab-step"]')

        await vi.waitFor(() => expect(button('Thonny installieren')).toBeDefined())
        await button('Thonny installieren').trigger('click')
        const progress = () => lesson().get('[aria-label="Thonny-Installationsschritte"]')
        expect(progress().findAll('button').map(step => step.attributes('aria-label'))).toEqual([
            'Schritt 1: Herunterladen', 'Schritt 2: Installieren', 'Schritt 3: Standardansicht',
        ])
        expect(lesson().get('h3').text()).toBe('Schritt 1 von 3: Thonny herunterladen')
        expect(lesson().text()).not.toContain('Install for me only')

        await button('Weiter').trigger('click')
        expect(lesson().get('h3').text()).toBe('Schritt 2 von 3: Installieren und öffnen')
        expect(lesson().find('a[href="https://thonny.org/"]').exists()).toBe(false)

        await button('Weiter').trigger('click')
        expect(lesson().get('h3').text()).toBe('Schritt 3 von 3: Standardansicht einschalten')
        expect(lesson().text()).toContain('Switch to regular mode')
        expect(lesson().text()).not.toContain('Install for me only')

        await button('Weiter').trigger('click')
        expect(lesson().get('h2').text()).toBe('MicroPython installieren')
        await button('Zurück').trigger('click')
        expect(lesson().get('h3').text()).toBe('Schritt 3 von 3: Standardansicht einschalten')
        expect(progress().get('[aria-current="step"]').attributes('aria-label')).toBe('Schritt 3: Standardansicht')

        await progress().get('[aria-label="Schritt 1: Herunterladen"]').trigger('click')
        expect(lesson().get('h3').text()).toBe('Schritt 1 von 3: Thonny herunterladen')
        expect(progress().get('[aria-current="step"]').attributes('aria-label')).toBe('Schritt 1: Herunterladen')
    })

    it('offers three Raspberry Pi chapters without Einrichten and keeps the bare lab URL as default', async () => {
        const { wrapper, router } = await renderTools('/admin/teaching-tools/explanations/raspberry-pi/overview', 'mailpit', 42, ['teacher'], true)
        const overviewLink = wrapper.get('[aria-label="Erste Schritte öffnen"]')
        expect(overviewLink.attributes('href')).toBe('/admin/teaching-tools/explanations/raspberry-pi')

        await overviewLink.trigger('click')
        await flushPromises()
        await vi.waitFor(() => expect(wrapper.get('article[aria-labelledby="raspberry-pi-lab-title"] h2').text()).toBe('Was ist ein Raspberry Pi Pico 2?'))

        const lab = wrapper.get('article[aria-labelledby="raspberry-pi-lab-title"]')
        expect(lab.get('[aria-label="Lernteile"]').findAll('button').map(button => button.text())).toEqual([
            '1Erste Schritte', '2Ausprobieren', '3Grundbegriffe',
        ])
        expect(lab.text()).not.toContain('Einrichten')
        expect(lab.text()).not.toContain('Den Pico 2 mit Thonny verbinden')
        expect(lab.get('[aria-label="Lernteile"]').get('[aria-current="step"]').text()).toContain('Erste Schritte')
        expect(router.currentRoute.value.path).toBe('/admin/teaching-tools/explanations/raspberry-pi')
        expect(router.currentRoute.value.query).toEqual({})
    })

    it('continues from the Raspberry Pi LED program to the programming basics and back', async () => {
        const path = '/admin/teaching-tools/explanations/raspberry-pi'
        const { wrapper, router } = await renderTools(`${path}?chapter=ausprobieren&step=eingebaute-led`, 'mailpit', 42, ['teacher'], true)
        const lab = () => wrapper.get('article[aria-labelledby="raspberry-pi-lab-title"]')
        const heading = () => lab().get('h2').text()
        const action = (label: string) => lab().findAll('button').find(button => button.text() === label)!

        await vi.waitFor(() => expect(heading()).toBe('Die eingebaute LED steuern'))
        await action('Weiter').trigger('click')
        await vi.waitFor(() => expect(router.currentRoute.value.query).toEqual({
            chapter: 'grundbegriffe', step: 'modul-und-import',
        }))
        expect(heading()).toBe('Modul und Import')

        await action('Zurück').trigger('click')
        await vi.waitFor(() => expect(router.currentRoute.value.query).toEqual({
            chapter: 'ausprobieren', step: 'eingebaute-led',
        }))
        expect(heading()).toBe('Die eingebaute LED steuern')

        await lab().get('[aria-label="Lernteile"]').findAll('button')[2].trigger('click')
        await vi.waitFor(() => expect(router.currentRoute.value.query.step).toBe('modul-und-import'))
        await action('Weiter').trigger('click')
        await vi.waitFor(() => expect(router.currentRoute.value.query.step).toBe('klasse-objekt-variable'))
        expect(heading()).toBe('Klasse, Objekt und Variable')
        await action('Weiter').trigger('click')
        await vi.waitFor(() => expect(router.currentRoute.value.query.step).toBe('methoden-und-oop'))
        expect(heading()).toBe('Was ist objektorientierte Programmierung?')
        expect(action('Weiter').attributes()).toHaveProperty('disabled')
    })

    it('writes Raspberry chapter, step and Thonny page slugs to the URL from tabs and Weiter/Zurück', async () => {
        const labPath = '/admin/teaching-tools/explanations/raspberry-pi'
        const { wrapper, router } = await renderTools(`${labPath}?quelle=kurs#labor`, 'mailpit', 42, ['teacher'], true)
        const lab = () => wrapper.get('article[aria-labelledby="raspberry-pi-lab-title"]')
        const heading = () => lab().get('h2').text()
        const boardHeading = () => lab().find('.board-toolbar h3')
        const query = () => router.currentRoute.value.query
        const button = (label: string) => lab().findAll('button')
            .find(item => item.text().replace(/^\d+/, '').trim() === label)!

        await vi.waitFor(() => expect(button('Thonny installieren')).toBeDefined())

        await lab().get('[aria-label="Lernteile"]').findAll('button')[1].trigger('click')
        expect(heading()).toBe('Erste Befehle in MicroPython')
        await vi.waitFor(() => expect(query()).toMatchObject({ chapter: 'ausprobieren', step: 'erste-micropython-befehle', quelle: 'kurs' }))
        expect('page' in query()).toBe(false)
        expect(router.currentRoute.value.hash).toBe('#labor')

        await lab().get('[aria-label="Lernteile"]').findAll('button')[0].trigger('click')
        await vi.waitFor(() => expect(query()).toMatchObject({ chapter: 'start', step: 'was-ist-ein-raspberry-pi-pico-2' }))
        expect('page' in query()).toBe(false)

        await button('Thonny installieren').trigger('click')
        await vi.waitFor(() => expect(query()).toMatchObject({ chapter: 'start', step: 'thonny-installieren', page: 'herunterladen' }))
        expect(boardHeading().text()).toBe('Schritt 1 von 3: Thonny herunterladen')

        const thonnySteps = () => lab().get('[aria-label="Thonny-Installationsschritte"]')
        await thonnySteps().get('[aria-label="Schritt 2: Installieren"]').trigger('click')
        await vi.waitFor(() => expect(query().page).toBe('installieren'))
        expect(boardHeading().text()).toBe('Schritt 2 von 3: Installieren und öffnen')
        expect(query().quelle).toBe('kurs')
        expect(router.currentRoute.value.hash).toBe('#labor')

        await thonnySteps().get('[aria-label="Schritt 3: Standardansicht"]').trigger('click')
        await vi.waitFor(() => expect(query().page).toBe('standardansicht'))
        expect(boardHeading().text()).toBe('Schritt 3 von 3: Standardansicht einschalten')

        await button('Weiter').trigger('click')
        await vi.waitFor(() => expect(query().step).toBe('micropython-installieren'))
        expect(heading()).toBe('MicroPython installieren')
        expect('page' in query()).toBe(false)

        await button('Weiter').trigger('click')
        await vi.waitFor(() => expect(query()).toMatchObject({ chapter: 'ausprobieren', step: 'erste-micropython-befehle' }))
        expect(heading()).toBe('Erste Befehle in MicroPython')
        expect(lab().get('[aria-label="Lernteile"]').get('[aria-current="step"]').text()).toContain('Ausprobieren')
        expect('page' in query()).toBe(false)

        await button('Zurück').trigger('click')
        await vi.waitFor(() => expect(query()).toMatchObject({ chapter: 'start', step: 'micropython-installieren' }))
        expect(heading()).toBe('MicroPython installieren')
        expect('page' in query()).toBe(false)

        await button('Zurück').trigger('click')
        await vi.waitFor(() => expect(query()).toMatchObject({ chapter: 'start', step: 'thonny-installieren', page: 'standardansicht' }))
        expect(boardHeading().text()).toBe('Schritt 3 von 3: Standardansicht einschalten')
        expect(query().quelle).toBe('kurs')
        expect(router.currentRoute.value.hash).toBe('#labor')
        expect(router.currentRoute.value.path).toBe(labPath)
    })

    it('restores the Raspberry Pi lesson and Thonny page from the determined URL on fresh mount and browser back/forward', async () => {
        const labPath = '/admin/teaching-tools/explanations/raspberry-pi'
        const first = await renderTools(labPath, 'mailpit', 42, ['teacher'], true)
        const firstLab = () => first.wrapper.get('article[aria-labelledby="raspberry-pi-lab-title"]')
        await firstLab().get('[aria-label="Lernteile"]').findAll('button')[1].trigger('click')
        await firstLab().get('[aria-label="Lernschritte"]').findAll('button')[1].trigger('click')
        await vi.waitFor(() => expect(first.router.currentRoute.value.query).toMatchObject({
            chapter: 'ausprobieren', step: 'eingebaute-led',
        }))
        const ledUrl = first.router.currentRoute.value.fullPath

        await firstLab().get('[aria-label="Lernteile"]').findAll('button')[0].trigger('click')
        await firstLab().get('[aria-label="Lernschritte"]').findAll('button')[1].trigger('click')
        await firstLab().get('[aria-label="Thonny-Installationsschritte"]').get('[aria-label="Schritt 2: Installieren"]').trigger('click')
        await vi.waitFor(() => expect(first.router.currentRoute.value.query).toMatchObject({
            chapter: 'start', step: 'thonny-installieren', page: 'installieren',
        }))
        const installUrl = first.router.currentRoute.value.fullPath

        const freshLed = await renderTools(ledUrl, 'mailpit', 42, ['teacher'], true)
        const freshLedLab = freshLed.wrapper.get('article[aria-labelledby="raspberry-pi-lab-title"]')
        expect(freshLedLab.get('h2').text()).toBe('Die eingebaute LED steuern')
        expect(freshLedLab.get('[aria-label="Lernteile"]').get('[aria-current="step"]').text()).toContain('Ausprobieren')
        expect(freshLed.router.currentRoute.value.fullPath).toBe(ledUrl)

        const freshInstall = await renderTools(installUrl, 'mailpit', 42, ['teacher'], true)
        const freshInstallLab = freshInstall.wrapper.get('article[aria-labelledby="raspberry-pi-lab-title"]')
        expect(freshInstallLab.get('h2').text()).toBe('Thonny installieren')
        expect(freshInstallLab.get('.board-toolbar h3').text()).toBe('Schritt 2 von 3: Installieren und öffnen')
        expect(freshInstallLab.get('[aria-label="Thonny-Installationsschritte"] [aria-current="step"]').attributes('aria-label'))
            .toBe('Schritt 2: Installieren')

        const { wrapper, router } = await renderTools(labPath, 'mailpit', 42, ['teacher'], true)
        const lab = () => wrapper.get('article[aria-labelledby="raspberry-pi-lab-title"]')
        const boardHeading = () => lab().get('.board-toolbar h3').text()
        await vi.waitFor(() => expect(lab().findAll('button').length).toBeGreaterThan(0))

        await lab().get('[aria-label="Lernschritte"]').findAll('button')[1].trigger('click')
        await vi.waitFor(() => expect(router.currentRoute.value.query.page).toBe('herunterladen'))
        const herunterladenUrl = router.currentRoute.value.fullPath

        await lab().get('[aria-label="Thonny-Installationsschritte"]').get('[aria-label="Schritt 2: Installieren"]').trigger('click')
        await vi.waitFor(() => expect(router.currentRoute.value.query.page).toBe('installieren'))
        const installierenUrl = router.currentRoute.value.fullPath

        await lab().get('.lesson-actions .primary').trigger('click')
        await vi.waitFor(() => expect(router.currentRoute.value.query.page).toBe('standardansicht'))
        const standardansichtUrl = router.currentRoute.value.fullPath

        router.back()
        await vi.waitFor(() => expect(router.currentRoute.value.fullPath).toBe(installierenUrl))
        await vi.waitFor(() => expect(boardHeading()).toBe('Schritt 2 von 3: Installieren und öffnen'))

        router.back()
        await vi.waitFor(() => expect(router.currentRoute.value.fullPath).toBe(herunterladenUrl))
        await vi.waitFor(() => expect(boardHeading()).toBe('Schritt 1 von 3: Thonny herunterladen'))

        router.back()
        await vi.waitFor(() => expect(router.currentRoute.value.fullPath).toBe(labPath))
        await vi.waitFor(() => expect(lab().get('h2').text()).toBe('Was ist ein Raspberry Pi Pico 2?'))
        expect(router.currentRoute.value.query).toEqual({})

        router.forward()
        await vi.waitFor(() => expect(router.currentRoute.value.fullPath).toBe(herunterladenUrl))
        await vi.waitFor(() => expect(boardHeading()).toBe('Schritt 1 von 3: Thonny herunterladen'))

        router.forward()
        await vi.waitFor(() => expect(router.currentRoute.value.fullPath).toBe(installierenUrl))
        await vi.waitFor(() => expect(boardHeading()).toBe('Schritt 2 von 3: Installieren und öffnen'))

        router.forward()
        await vi.waitFor(() => expect(router.currentRoute.value.fullPath).toBe(standardansichtUrl))
        await vi.waitFor(() => expect(boardHeading()).toBe('Schritt 3 von 3: Standardansicht einschalten'))
    })

    it('keeps Raspberry student preview and teacher URL positions separate and restores them', async () => {
        const labPath = '/admin/teaching-tools/explanations/raspberry-pi'
        const { wrapper, router } = await renderTools(`${labPath}?quelle=kurs&chapter=ausprobieren&step=eingebaute-led#labor`, 'mailpit', 42, ['teacher'], true)
        const query = () => router.currentRoute.value.query
        const lab = () => wrapper.get('article[aria-labelledby="raspberry-pi-lab-title"]')
        await vi.waitFor(() => expect(lab().get('h2').text()).toBe('Die eingebaute LED steuern'))
        expectNoFocusMode(wrapper)

        await lab().get('[aria-label="Lernteile"]').findAll('button')[0].trigger('click')
        await vi.waitFor(() => expect(query()).toMatchObject({ quelle: 'kurs', chapter: 'start' }))

        await lab().get('[aria-label="Lernschritte"]').findAll('button')[1].trigger('click')
        await vi.waitFor(() => expect(query()).toMatchObject({
            quelle: 'kurs', chapter: 'start', step: 'thonny-installieren', page: 'herunterladen',
        }))
        expect(router.currentRoute.value.hash).toBe('#labor')

        await lab().get('.lesson-actions .primary').trigger('click')
        await vi.waitFor(() => expect(query().page).toBe('installieren'))
        expect(lab().get('h2').text()).toBe('Thonny installieren')
        expect(lab().get('.board-toolbar h3').text()).toBe('Schritt 2 von 3: Installieren und öffnen')
        expect(wrapper.findAll('article[aria-labelledby="raspberry-pi-lab-title"]')).toHaveLength(1)
        expect(query()).toEqual({ quelle: 'kurs', chapter: 'start', step: 'thonny-installieren', page: 'installieren' })
        expect(router.currentRoute.value.hash).toBe('#labor')
        expectNoFocusMode(wrapper)

        await wrapper.findAll('.explanation-tools button').find(item => item.text().trim() === 'Vorschau')!.trigger('click')
        await vi.waitFor(() => expect(query().preview).toBe('1'))
        expect(query()).toEqual({
            quelle: 'kurs', chapter: 'start', step: 'thonny-installieren', page: 'installieren', preview: '1',
        })
        expect(router.currentRoute.value.hash).toBe('#labor')

        const previewDialog = () => wrapper.get('[role="dialog"]')
        await vi.waitFor(() => expect(previewDialog().find('article h2').text()).toBe('Was ist ein Raspberry Pi Pico 2?'))

        await previewDialog().get('[aria-label="Lernschritte"]').findAll('button')[1].trigger('click')
        await vi.waitFor(() => expect(query().previewPage).toBe('herunterladen'))
        expect(query().previewChapter).toBe('start')
        expect(query().previewStep).toBe('thonny-installieren')

        await previewDialog().get('.lesson-actions .primary').trigger('click')
        await vi.waitFor(() => expect(query().previewPage).toBe('installieren'))
        await previewDialog().get('.lesson-actions .primary').trigger('click')
        await vi.waitFor(() => expect(query().previewPage).toBe('standardansicht'))
        expect(previewDialog().get('.board-toolbar h3').text()).toBe('Schritt 3 von 3: Standardansicht einschalten')
        expect(query()).toEqual({
            quelle: 'kurs', chapter: 'start', step: 'thonny-installieren', page: 'installieren',
            preview: '1', previewChapter: 'start', previewStep: 'thonny-installieren', previewPage: 'standardansicht',
        })
        expect(router.currentRoute.value.hash).toBe('#labor')

        await previewDialog().get('[aria-label="Lernteile"]').findAll('button')[1].trigger('click')
        await vi.waitFor(() => expect(query().previewChapter).toBe('ausprobieren'))
        expect(query().previewStep).toBe('erste-micropython-befehle')
        expect('previewPage' in query()).toBe(false)
        expect(previewDialog().get('h2').text()).toBe('Erste Befehle in MicroPython')
        expect(query().page).toBe('installieren')

        await previewDialog().get('[aria-label="Erklärung schließen"]').trigger('click')
        await vi.waitFor(() => expect(query().preview).toBeUndefined())
        expect(query()).toEqual({ quelle: 'kurs', chapter: 'start', step: 'thonny-installieren', page: 'installieren' })
        expect(router.currentRoute.value.hash).toBe('#labor')
        await vi.waitFor(() => expect(wrapper.get('article[aria-labelledby="raspberry-pi-lab-title"] .board-toolbar h3').text())
            .toBe('Schritt 2 von 3: Installieren und öffnen'))
        expect(router.currentRoute.value.path).toBe(labPath)
        expectNoFocusMode(wrapper)
    })

    it('restores Raspberry preview from previewChapter, previewStep and previewPage on fresh mount and cleans labDestination and close', async () => {
        const labPath = '/admin/teaching-tools/explanations/raspberry-pi'
        const { wrapper, router } = await renderTools(
            `${labPath}?quelle=kurs&chapter=ausprobieren&step=eingebaute-led&preview=1&previewChapter=start&previewStep=thonny-installieren&previewPage=standardansicht#labor`,
            'mailpit', 42, ['teacher'], true,
        )
        await vi.waitFor(() => expect(wrapper.get('[role="dialog"] article h2').text()).toBe('Thonny installieren'))
        expect(wrapper.get('[role="dialog"] .board-toolbar h3').text()).toBe('Schritt 3 von 3: Standardansicht einschalten')
        expect(router.currentRoute.value.query.chapter).toBe('ausprobieren')
        expect(router.currentRoute.value.query.step).toBe('eingebaute-led')

        await wrapper.get('[role="dialog"] [aria-label="Erklärung schließen"]').trigger('click')
        await vi.waitFor(() => expect(router.currentRoute.value.query.preview).toBeUndefined())
        expect(router.currentRoute.value.query).toEqual({ quelle: 'kurs', chapter: 'ausprobieren', step: 'eingebaute-led' })
        expect(router.currentRoute.value.hash).toBe('#labor')
        await vi.waitFor(() => expect(wrapper.get('article[aria-labelledby="raspberry-pi-lab-title"] h2').text()).toBe('Die eingebaute LED steuern'))

        const stale = await renderTools(
            `${labPath}?chapter=start&step=thonny-installieren&page=installieren&previewChapter=ausprobieren&previewStep=eingebaute-led&previewPage=standardansicht&quelle=kurs#labor`,
            'mailpit', 42, ['teacher'], true,
        )
        await vi.waitFor(() => expect(stale.wrapper.get('article[aria-labelledby="raspberry-pi-lab-title"] .board-toolbar h3').text())
            .toBe('Schritt 2 von 3: Installieren und öffnen'))
        await stale.wrapper.findAll('.explanation-tools button').find(button => button.text().trim() === 'Vorschau')!.trigger('click')
        await vi.waitFor(() => expect(stale.router.currentRoute.value.query.preview).toBe('1'))
        expect(stale.router.currentRoute.value.query).toEqual({
            chapter: 'start', step: 'thonny-installieren', page: 'installieren', quelle: 'kurs', preview: '1',
        })
        await vi.waitFor(() => expect(stale.wrapper.get('[role="dialog"] article h2').text()).toBe('Was ist ein Raspberry Pi Pico 2?'))

        const legacyFocusUrl = `${labPath}?chapter=ausprobieren&step=eingebaute-led&focus=1&preview=1`
            + '&previewChapter=start&previewStep=thonny-installieren&previewPage=herunterladen&quelle=kurs#labor'
        const withLegacyFocus = await renderTools(legacyFocusUrl, 'mailpit', 42, ['teacher'], true)
        await vi.waitFor(() => expect(withLegacyFocus.wrapper.get('[role="dialog"] article h2').text()).toBe('Thonny installieren'))
        expect(withLegacyFocus.router.currentRoute.value.fullPath).toBe(legacyFocusUrl)
        expectNoFocusMode(withLegacyFocus.wrapper)
        await withLegacyFocus.wrapper.get('[role="dialog"] [aria-label="Erklärung schließen"]').trigger('click')
        await vi.waitFor(() => expect(withLegacyFocus.router.currentRoute.value.query.preview).toBeUndefined())
        expect(withLegacyFocus.router.currentRoute.value.query).toEqual({
            chapter: 'ausprobieren', step: 'eingebaute-led', focus: '1', quelle: 'kurs',
        })
        expect(withLegacyFocus.router.currentRoute.value.hash).toBe('#labor')
        await vi.waitFor(() => expect(withLegacyFocus.wrapper.get('article[aria-labelledby="raspberry-pi-lab-title"] h2').text())
            .toBe('Die eingebaute LED steuern'))
        expectNoFocusMode(withLegacyFocus.wrapper)
    })

    it.each([
        {
            query: 'chapter=gibtsnicht&step=gibtsnicht&page=gibtsnicht',
            chapter: 'Erste Schritte', heading: 'Was ist ein Raspberry Pi Pico 2?', board: null,
        },
        {
            query: 'chapter=einrichten&step=thonny-verbinden',
            chapter: 'Erste Schritte', heading: 'Was ist ein Raspberry Pi Pico 2?', board: null,
        },
        {
            query: 'chapter=ausprobieren&step=thonny-installieren&page=installieren',
            chapter: 'Ausprobieren', heading: 'Erste Befehle in MicroPython', board: null,
        },
        {
            query: 'chapter=start&step=thonny-installieren&page=gibtsnicht',
            chapter: 'Erste Schritte', heading: 'Thonny installieren', board: 'Schritt 1 von 3: Thonny herunterladen',
        },
        {
            query: 'chapter=start&step=thonny-installieren',
            chapter: 'Erste Schritte', heading: 'Thonny installieren', board: 'Schritt 1 von 3: Thonny herunterladen',
        },
        {
            query: 'chapter=start&step=thonny-installieren&page=installieren&page=standardansicht',
            chapter: 'Erste Schritte', heading: 'Thonny installieren', board: 'Schritt 1 von 3: Thonny herunterladen',
        },
        {
            query: 'chapter=ausprobieren&chapter=start&step=eingebaute-led&step=was-ist-ein-raspberry-pi-pico-2',
            chapter: 'Erste Schritte', heading: 'Was ist ein Raspberry Pi Pico 2?', board: null,
        },
        {
            query: 'chapter=ausprobieren&step=eingebaute-led&step=erste-micropython-befehle',
            chapter: 'Ausprobieren', heading: 'Erste Befehle in MicroPython', board: null,
        },
        {
            query: 'chapter=ausprobieren&step=eingebaute-led&page=standardansicht',
            chapter: 'Ausprobieren', heading: 'Die eingebaute LED steuern', board: null,
        },
    ])('falls back per level safely for invalid Raspberry query ($query)', async ({ query, chapter, heading, board }) => {
        const startUrl = `/admin/teaching-tools/explanations/raspberry-pi?${query}`
        const { wrapper, router } = await renderTools(startUrl, 'mailpit', 42, ['teacher'], true)
        const lab = wrapper.get('article[aria-labelledby="raspberry-pi-lab-title"]')

        expect(lab.get('h2').text()).toBe(heading)
        expect(lab.get('[aria-label="Lernteile"]').get('[aria-current="step"]').text()).toContain(chapter)
        if (board) {
            expect(lab.get('.board-toolbar h3').text()).toBe(board)
        } else {
            expect(lab.find('.board-toolbar h3').exists()).toBe(false)
        }
        await flushPromises()
        expect(router.currentRoute.value.fullPath).toBe(startUrl)

        const otherChapterHeading = chapter === 'Erste Schritte' ? 'Erste Befehle in MicroPython' : 'Was ist ein Raspberry Pi Pico 2?'
        await lab.get('[aria-label="Lernteile"] button:not([aria-current])').trigger('click')
        await vi.waitFor(() => expect(lab.get('h2').text()).toBe(otherChapterHeading))
    })

    it('implements the Raspberry locationQuery/navigate contract with synchronous init, silent restore and local fallback', async () => {
        const controlled = mount(RaspberryPiLearningLab, {
            props: { locationQuery: { chapter: 'start', step: 'thonny-installieren', page: 'standardansicht' } },
        })
        wrappers.push(controlled)

        expect(controlled.get('h2').text()).toBe('Thonny installieren')
        expect(controlled.get('.board-toolbar h3').text()).toBe('Schritt 3 von 3: Standardansicht einschalten')

        await controlled.get('.lesson-actions .primary').trigger('click')
        expect(controlled.emitted('navigate')).toHaveLength(1)
        expect(controlled.emitted('navigate')![0]).toStrictEqual([{ chapter: 'start', step: 'micropython-installieren', page: undefined }])

        await controlled.get('[aria-label="Lernteile"]').findAll('button')[1].trigger('click')
        expect(controlled.emitted('navigate')![1]).toStrictEqual([
            { chapter: 'ausprobieren', step: 'erste-micropython-befehle', page: undefined },
        ])

        await controlled.setProps({ locationQuery: { chapter: 'start', step: 'thonny-installieren', page: 'installieren' } })
        await flushPromises()
        expect(controlled.get('h2').text()).toBe('Thonny installieren')
        expect(controlled.get('.board-toolbar h3').text()).toBe('Schritt 2 von 3: Installieren und öffnen')
        expect(controlled.emitted('navigate')).toHaveLength(2)

        await controlled.setProps({ locationQuery: { chapter: ['ausprobieren', 'start'], step: 'eingebaute-led', page: null } })
        await flushPromises()
        expect(controlled.get('h2').text()).toBe('Was ist ein Raspberry Pi Pico 2?')
        expect(controlled.emitted('navigate')).toHaveLength(2)

        const local = mount(RaspberryPiLearningLab, { props: { locationQuery: null } })
        wrappers.push(local)
        expect(local.get('h2').text()).toBe('Was ist ein Raspberry Pi Pico 2?')

        await local.get('.lesson-actions .primary').trigger('click')
        expect(local.get('h2').text()).toBe('Thonny installieren')
        await local.get('.lesson-actions .primary').trigger('click')
        expect(local.get('.board-toolbar h3').text()).toBe('Schritt 2 von 3: Installieren und öffnen')
        await local.get('[aria-label="Thonny-Installationsschritte"]').get('[aria-label="Schritt 3: Standardansicht"]').trigger('click')
        expect(local.get('.board-toolbar h3').text()).toBe('Schritt 3 von 3: Standardansicht einschalten')
        await local.get('.lesson-actions button.quiet-action').trigger('click')
        expect(local.get('.board-toolbar h3').text()).toBe('Schritt 2 von 3: Installieren und öffnen')
        expect(local.emitted('navigate')).toBeUndefined()
    })

    it('offers the Erste Schritte PDF throughout the start chapter but not in later chapters', async () => {
        const wrapper = mount(RaspberryPiLearningLab, {
            props: { locationQuery: { chapter: 'start', step: 'thonny-installieren', page: 'standardansicht' } },
        })
        wrappers.push(wrapper)
        const pdfLink = () => wrapper.find('a[download]')
        const chapterButtons = wrapper.get('[aria-label="Lernteile"]').findAll('button')

        expect(wrapper.get('.board-toolbar h3').text()).toBe('Schritt 3 von 3: Standardansicht einschalten')
        expect(pdfLink().text()).toBe('Erste Schritte als PDF')
        expect(pdfLink().attributes('download')).toBe('erste-schritte-raspberry-pi-pico-2.pdf')
        expect(pdfLink().attributes('href')).toBe(raspberryPiStartPdfUrl)

        await chapterButtons[1].trigger('click')
        expect(pdfLink().exists()).toBe(false)
        await chapterButtons[2].trigger('click')
        expect(pdfLink().exists()).toBe(false)

        await chapterButtons[0].trigger('click')
        expect(pdfLink().attributes('href')).toBe(raspberryPiStartPdfUrl)
    })

    it('offers no focus mode button or dialog in database views, Raspberry Pi lab or inline projects even with focus=1', async () => {
        const classic = await renderTools('/admin/teaching-tools/explanations/databases?focus=1', 'mailpit', 42, ['teacher'], false)
        expect(classic.wrapper.get('article[aria-labelledby="database-lab-title"]').exists()).toBe(true)
        expectNoFocusMode(classic.wrapper)
        expect(classic.router.currentRoute.value.query.focus).toBe('1')

        const overviewUrl = '/admin/teaching-tools/explanations/databases/overview?focus=1'
        const overview = await renderTools(overviewUrl, 'mailpit', 42, ['teacher'], true)
        expect(overview.wrapper.get('[aria-label="Verfügbare Erklärungen"]').exists()).toBe(true)
        expectNoFocusMode(overview.wrapper)
        expect(overview.router.currentRoute.value.fullPath).toBe(overviewUrl)

        const workshop = await renderTools('/admin/teaching-tools/explanations/databases/workshop?focus=1', 'mailpit', 42, ['teacher'], true)
        await vi.waitFor(() => expect(workshop.wrapper.get('#workshop-title').text()).toBe('SQL-Werkstatt'))
        expect(workshop.wrapper.find('article[aria-labelledby="database-lab-title"]').exists()).toBe(false)
        expectNoFocusMode(workshop.wrapper)
        expect(workshop.router.currentRoute.value.query.focus).toBe('1')

        const studentPreviewUrl = '/admin/teaching-tools/explanations/databases?preview=1&focus=1'
        const studentPreview = await renderTools(studentPreviewUrl, 'mailpit', 42, ['teacher'], true)
        await vi.waitFor(() => expect(studentPreview.wrapper.get('[role="dialog"]').element.tagName).not.toBe('DIALOG'))
        expect(studentPreview.wrapper.get('[role="dialog"]').attributes('aria-label')).toBe('Schüleransicht')
        expect(studentPreview.router.currentRoute.value.fullPath).toBe(studentPreviewUrl)
        expectNoFocusMode(studentPreview.wrapper)
        await studentPreview.wrapper.get('[aria-label="Erklärung schließen"]').trigger('click')
        await vi.waitFor(() => expect(studentPreview.router.currentRoute.value.query.preview).toBeUndefined())
        expect(studentPreview.router.currentRoute.value.query).toEqual({ focus: '1' })
        expect(studentPreview.wrapper.get('article[aria-labelledby="database-lab-title"]').exists()).toBe(true)
        expectNoFocusMode(studentPreview.wrapper)

        const invalidFocus = await renderTools('/admin/teaching-tools/explanations/databases?focus=0', 'mailpit', 42, ['teacher'], true)
        expect(invalidFocus.wrapper.get('article[aria-labelledby="database-lab-title"]').exists()).toBe(true)
        expectNoFocusMode(invalidFocus.wrapper)
        expect(invalidFocus.router.currentRoute.value.query.focus).toBe('0')

        const raspberry = await renderTools(
            '/admin/teaching-tools/explanations/raspberry-pi?focus=1&chapter=start&step=thonny-installieren',
            'mailpit', 42, ['teacher'], true,
        )
        await vi.waitFor(() => expect(raspberry.wrapper.get('article[aria-labelledby="raspberry-pi-lab-title"] h2').text())
            .toBe('Thonny installieren'))
        expectNoFocusMode(raspberry.wrapper)
        expect(raspberry.router.currentRoute.value.query).toEqual({ focus: '1', chapter: 'start', step: 'thonny-installieren' })
    })

    it('opens legacy focus=1 URLs in the normal V4 database lab without losing lesson state, query or hash across history and preview', async () => {
        const basePath = '/admin/teaching-tools/explanations/databases'
        const startUrl = `${basePath}?focus=1&quelle=kurs&chapter=grundlagen&step=datenbank#labor`
        const { wrapper, router } = await renderTools(startUrl, 'mailpit', 42, ['teacher'], true)
        const lab = () => wrapper.get('article[aria-labelledby="database-lab-title"]')
        const button = (label: string) => lab().findAll('button').find(item => item.text().trim() === label)!
        await vi.waitFor(() => expect(lab().get('#database-lab-step').text()).toBe('Was ist eine Datenbank?'))

        expect(router.currentRoute.value.fullPath).toBe(startUrl)
        expectNoFocusMode(wrapper)
        await button('Buch 2 suchen').trigger('click')
        expect(lab().get('.search-result').text()).toContain('Verfügbar: Nein')
        await button('Weiter').trigger('click')
        await vi.waitFor(() => expect(router.currentRoute.value.query.step).toBe('tabellenaufbau'))
        expect(router.currentRoute.value.query).toEqual({
            focus: '1', quelle: 'kurs', chapter: 'grundlagen', step: 'tabellenaufbau',
        })
        expect(router.currentRoute.value.hash).toBe('#labor')
        expectNoFocusMode(wrapper)

        await button('Datensatz').trigger('click')
        const lessonTitle = lab().get('#database-lab-step').text()
        expect(lab().find('tr.marked-row').exists()).toBe(true)
        const tabellenaufbauUrl = router.currentRoute.value.fullPath

        router.back()
        await vi.waitFor(() => expect(router.currentRoute.value.fullPath).toBe(startUrl))
        await vi.waitFor(() => expect(lab().get('#database-lab-step').text()).toBe('Was ist eine Datenbank?'))
        expectNoFocusMode(wrapper)

        router.forward()
        await vi.waitFor(() => expect(router.currentRoute.value.fullPath).toBe(tabellenaufbauUrl))
        await vi.waitFor(() => expect(lab().get('#database-lab-step').text()).toBe(lessonTitle))
        expect(router.currentRoute.value.hash).toBe('#labor')
        expectNoFocusMode(wrapper)

        await wrapper.findAll('.explanation-tools button').find(item => item.text().trim() === 'Vorschau')!.trigger('click')
        await vi.waitFor(() => expect(wrapper.get('[role="dialog"] #database-lab-step').text()).toBe('Was ist eine Datenbank?'))
        expect(wrapper.get('[role="dialog"]').element.tagName).not.toBe('DIALOG')
        expect(wrapper.get('[role="dialog"]').attributes('aria-label')).toBe('Schüleransicht')
        expect(wrapper.findAll('#database-lab-title')).toHaveLength(1)
        expect(router.currentRoute.value.query).toEqual({
            focus: '1', quelle: 'kurs', chapter: 'grundlagen', step: 'tabellenaufbau', preview: '1',
        })
        expect(router.currentRoute.value.hash).toBe('#labor')
        expectNoFocusMode(wrapper)

        await wrapper.get('[aria-label="Erklärung schließen"]').trigger('click')
        await flushPromises()
        await vi.waitFor(() => expect(router.currentRoute.value.query.preview).toBeUndefined())
        expect(router.currentRoute.value.query).toEqual({
            focus: '1', quelle: 'kurs', chapter: 'grundlagen', step: 'tabellenaufbau',
        })
        expect(router.currentRoute.value.hash).toBe('#labor')
        await vi.waitFor(() => expect(lab().get('#database-lab-step').text()).toBe(lessonTitle))
        expectNoFocusMode(wrapper)
    })

    it('keeps legacy focus=1 harmless across overview, workshop, student preview and V4 toggle without modal leftovers', async () => {
        const labPath = '/admin/teaching-tools/explanations/databases'
        const overviewPath = `${labPath}/overview`
        const lessonQuery = { chapter: 'tabellenentwurf', section: 'buecher', step: 'dezimalzahlen' }
        const lessonUrl = `${labPath}?focus=1&chapter=tabellenentwurf&section=buecher&step=dezimalzahlen`
        const { wrapper, router } = await renderTools(lessonUrl, 'mailpit', 42, ['teacher'], true)
        const lab = () => wrapper.get('article[aria-labelledby="database-lab-title"]')
        await vi.waitFor(() => expect(lab().get('#database-lab-step').text()).toBe('Einen Ersatzpreis centgenau speichern'))
        const lessonTitle = lab().get('#database-lab-step').text()
        expect(lab().find('a.workshop-link').exists()).toBe(false)
        expect(router.currentRoute.value.fullPath).toBe(lessonUrl)
        expectNoFocusMode(wrapper)

        await router.push({ path: overviewPath, query: { ...router.currentRoute.value.query } })
        await flushPromises()
        expect(router.currentRoute.value.path).toBe(overviewPath)
        expect(router.currentRoute.value.query).toEqual({ focus: '1', ...lessonQuery })
        expect(wrapper.find('article[aria-labelledby="database-lab-title"]').exists()).toBe(false)
        expectNoFocusMode(wrapper)

        const workshopCard = wrapper.get('[aria-label="Verfügbare Erklärungen"]').get('[aria-label="SQL-Werkstätte öffnen"]')
        const workshopTarget = router.resolve(workshopCard.attributes('href')!)
        expect(workshopTarget.path).toBe(`${labPath}/workshop`)
        expect(workshopTarget.query).toMatchObject(lessonQuery)
        expect(workshopTarget.query.focus).toBe('1')
        expect(workshopTarget.query.preview).toBeUndefined()
        await workshopCard.trigger('click')
        await flushPromises()
        await vi.waitFor(() => expect(wrapper.get('#workshop-title').text()).toBe('SQL-Werkstatt'))
        expect(router.currentRoute.value.path).toBe(`${labPath}/workshop`)
        expect(router.currentRoute.value.query).toMatchObject(lessonQuery)
        expect(router.currentRoute.value.query.focus).toBe('1')
        expect(router.currentRoute.value.query.preview).toBeUndefined()
        expect(wrapper.find('article[aria-labelledby="database-lab-title"]').exists()).toBe(false)
        expectNoFocusMode(wrapper)

        await wrapper.get('a.explanations__back').trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.path).toBe(overviewPath)
        await wrapper.get('[aria-label="Verfügbare Erklärungen"]').get('[aria-label="BASIC öffnen"]').trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.path).toBe(labPath)
        await vi.waitFor(() => expect(lab().get('#database-lab-step').text()).toBe(lessonTitle))
        expect(router.currentRoute.value.query).toEqual({ focus: '1', ...lessonQuery })
        expectNoFocusMode(wrapper)

        await wrapper.findAll('.explanation-tools button').find(item => item.text().trim() === 'Vorschau')!.trigger('click')
        await flushPromises()
        await vi.waitFor(() => expect(wrapper.get('[role="dialog"]').attributes('aria-label')).toBe('Schüleransicht'))
        expect(wrapper.get('[role="dialog"]').element.tagName).not.toBe('DIALOG')
        expect(wrapper.findAll('#database-lab-title')).toHaveLength(1)
        expectNoFocusMode(wrapper)

        await wrapper.get('[aria-label="Erklärung schließen"]').trigger('click')
        await flushPromises()
        await vi.waitFor(() => expect(router.currentRoute.value.query.preview).toBeUndefined())
        expect(router.currentRoute.value.query).toEqual({ focus: '1', ...lessonQuery })
        await vi.waitFor(() => expect(lab().get('#database-lab-step').text()).toBe(lessonTitle))
        expectNoFocusMode(wrapper)

        useAdminStore().config.admin_tile_navigation_enabled = false
        await flushPromises()
        expect(wrapper.get('article[aria-labelledby="database-lab-title"]').exists()).toBe(true)
        expect(lab().get('#database-lab-step').text()).toBe(lessonTitle)
        expect(router.currentRoute.value.query).toMatchObject(lessonQuery)
        expect(router.currentRoute.value.query.focus).toBe('1')
        expectNoFocusMode(wrapper)
    })

    it('navigates the database lab by stable chapter, section and step IDs with browser back and forward', async () => {
        const { wrapper, router } = await renderTools(
            '/admin/teaching-tools/explanations/databases?chapter=grundlagen&step=tabellenaufbau', 'mailpit', 42, ['teacher'], true,
        )
        const lab = wrapper.get('article[aria-labelledby="database-lab-title"]')
        const heading = () => lab.get('#database-lab-step').text()
        expect(heading()).toBe('Tabelle, Datensatz, Spalte und Feld')

        await lab.get('[aria-label="Lernteile"]').findAll('button')[1].trigger('click')
        expect(heading()).toBe('Wie entwirft man eine Tabelle?')
        await vi.waitFor(() => expect(router.currentRoute.value.query).toMatchObject({
            chapter: 'tabellenentwurf', section: 'einfuehrung', step: 'einfuehrung',
        }))

        await lab.get('[aria-label="Abschnitte zum Tabellenentwurf"]').findAll('button')
            .find(button => button.text().trim() === 'Bücher')!.trigger('click')
        expect(heading()).toBe('Vom Buchetikett zur Tabelle')
        await vi.waitFor(() => expect(router.currentRoute.value.query.section).toBe('buecher'))
        const booksFirstUrl = router.currentRoute.value.fullPath

        await lab.get('[aria-label="Lernschritte"]').findAll('button')
            .find(button => button.text().includes('Dezimalzahlen'))!.trigger('click')
        expect(heading()).toBe('Einen Ersatzpreis centgenau speichern')
        await vi.waitFor(() => expect(router.currentRoute.value.query).toMatchObject({
            chapter: 'tabellenentwurf', section: 'buecher', step: 'dezimalzahlen',
        }))
        const decimalUrl = router.currentRoute.value.fullPath

        await lab.get('.lesson-actions .primary').trigger('click')
        expect(heading()).toBe('Der Bauplan der Tabelle')
        await vi.waitFor(() => expect(router.currentRoute.value.fullPath).not.toBe(decimalUrl))

        router.back()
        await vi.waitFor(() => expect(router.currentRoute.value.fullPath).toBe(decimalUrl))
        await vi.waitFor(() => expect(heading()).toBe('Einen Ersatzpreis centgenau speichern'))

        router.back()
        await vi.waitFor(() => expect(router.currentRoute.value.fullPath).toBe(booksFirstUrl))
        await vi.waitFor(() => expect(heading()).toBe('Vom Buchetikett zur Tabelle'))

        router.forward()
        await vi.waitFor(() => expect(router.currentRoute.value.fullPath).toBe(decimalUrl))
        await vi.waitFor(() => expect(heading()).toBe('Einen Ersatzpreis centgenau speichern'))
    })

    it('shows the chapter-specific PDF download only in the matching V4 lab chapters', async () => {
        const { wrapper } = await renderTools('/admin/teaching-tools/explanations/databases', 'mailpit', 42, ['teacher'], true)
        const lab = wrapper.get('article[aria-labelledby="database-lab-title"]')
        const pdfLink = () => lab.find('a.pdf-download')

        expect(pdfLink().text()).toBe('Grundlagen als PDF')
        expect(pdfLink().attributes('download')).toBe('grundlagen-datenbanken.pdf')
        const fundamentalsHref = pdfLink().attributes('href')
        expect(fundamentalsHref).toBeTruthy()

        await lab.get('[aria-label="Lernteile"]').findAll('button')[1].trigger('click')
        expect(pdfLink().text()).toBe('Tabellenentwurf als PDF')
        expect(pdfLink().attributes('download')).toBe('tabellenentwurf-datenbanken.pdf')
        const designHref = pdfLink().attributes('href')
        expect(designHref).toBeTruthy()
        expect(designHref).not.toBe(fundamentalsHref)

        await lab.get('[aria-label="Abschnitte zum Tabellenentwurf"]').findAll('button')
            .find(button => button.text().trim() === 'Bücher')!.trigger('click')
        expect(pdfLink().text()).toBe('Tabellenentwurf als PDF')
        expect(pdfLink().attributes('download')).toBe('tabellenentwurf-datenbanken.pdf')
        expect(pdfLink().attributes('href')).toBe(designHref)

        await lab.get('[aria-label="Lernteile"]').findAll('button')[2].trigger('click')
        expect(pdfLink().text()).toBe('Datentypen als PDF')
        expect(pdfLink().attributes('download')).toBe('datentypen-datenbanken.pdf')
        const datatypesHref = pdfLink().attributes('href')
        expect(datatypesHref).toBeTruthy()
        expect(datatypesHref).not.toBe(fundamentalsHref)
        expect(datatypesHref).not.toBe(designHref)

        await lab.get('[aria-label="Lernschritte"]').findAll('button')[3].trigger('click')
        expect(pdfLink().text()).toBe('Datentypen als PDF')
        expect(pdfLink().attributes('download')).toBe('datentypen-datenbanken.pdf')
        expect(pdfLink().attributes('href')).toBe(datatypesHref)

        await lab.get('[aria-label="Lernteile"]').findAll('button')[3].trigger('click')
        expect(pdfLink().text()).toBe('Selektionsabfragen als PDF')
        expect(pdfLink().attributes('download')).toBe('selektionsabfragen-datenbanken.pdf')
        const selectionHref = pdfLink().attributes('href')
        expect(selectionHref).toBeTruthy()
        expect(selectionHref).not.toBe(fundamentalsHref)
        expect(selectionHref).not.toBe(designHref)
        expect(selectionHref).not.toBe(datatypesHref)

        await lab.get('[aria-label="Lernschritte"]').findAll('button')[2].trigger('click')
        expect(pdfLink().text()).toBe('Selektionsabfragen als PDF')
        expect(pdfLink().attributes('download')).toBe('selektionsabfragen-datenbanken.pdf')
        expect(pdfLink().attributes('href')).toBe(selectionHref)

        await lab.get('[aria-label="Lernteile"]').findAll('button')[4].trigger('click')
        expect(pdfLink().text()).toBe('Beziehungen als PDF')
        expect(pdfLink().attributes('download')).toBe('beziehungen-datenbanken.pdf')
        const relationsHref = pdfLink().attributes('href')
        expect(relationsHref).toBeTruthy()
        expect(relationsHref).not.toBe(selectionHref)

        await lab.get('[aria-label="Lernschritte"]').findAll('button').at(-1)!.trigger('click')
        expect(pdfLink().attributes('href')).toBe(relationsHref)

        await lab.get('[aria-label="Lernteile"]').findAll('button')[5].trigger('click')
        expect(pdfLink().text()).toBe('JOIN als PDF')
        expect(pdfLink().attributes('download')).toBe('join-datenbanken.pdf')
        const joinHref = pdfLink().attributes('href')
        expect(joinHref).toBeTruthy()
        expect(joinHref).not.toBe(relationsHref)

        await lab.get('[aria-label="Lernschritte"]').findAll('button').at(-1)!.trigger('click')
        expect(pdfLink().attributes('href')).toBe(joinHref)

        const standaloneRouter = createRouter({
            history: createMemoryHistory(),
            routes: [{ path: '/public-lab', component: DatabaseLearningLab, props: { standalone: true, v4: true } }],
        })
        await standaloneRouter.push('/public-lab')
        await standaloneRouter.isReady()
        const standaloneWrapper = mount(RouterView, { attachTo: document.body, global: { plugins: [standaloneRouter] } })
        wrappers.push(standaloneWrapper)
        await flushPromises()
        expect(standaloneWrapper.find('a.pdf-download').exists()).toBe(false)
    })

    it('restores database lab deep links and falls back safely on unknown, mismatched or duplicate query IDs', async () => {
        const booksDecimal = await renderTools(
            '/admin/teaching-tools/explanations/databases?chapter=tabellenentwurf&section=buecher&step=dezimalzahlen',
            'mailpit', 42, ['teacher'], true,
        )
        expect(booksDecimal.wrapper.get('#database-lab-step').text()).toBe('Einen Ersatzpreis centgenau speichern')

        const designIntro = await renderTools(
            '/admin/teaching-tools/explanations/databases?chapter=tabellenentwurf&section=einfuehrung&step=einfuehrung',
            'mailpit', 42, ['teacher'], true,
        )
        expect(designIntro.wrapper.get('#database-lab-step').text()).toBe('Wie entwirft man eine Tabelle?')
        expect(designIntro.wrapper.get('[aria-label="Abschnitte zum Tabellenentwurf"]').findAll('button')[0].attributes('aria-pressed')).toBe('true')

        const unknown = await renderTools(
            '/admin/teaching-tools/explanations/databases?chapter=gibtsnicht&section=buecher&step=gibtsnicht',
            'mailpit', 42, ['teacher'], true,
        )
        expect(unknown.wrapper.get('#database-lab-step').text()).toBe('Was ist eine Datenbank?')

        const mismatched = await renderTools(
            '/admin/teaching-tools/explanations/databases?chapter=grundlagen&section=buecher&step=dezimalzahlen',
            'mailpit', 42, ['teacher'], true,
        )
        expect([
            'Was ist eine Datenbank?', 'Tabelle, Datensatz, Spalte und Feld', 'Was ist ein Primärschlüssel?', 'Wie hängen Tabellen zusammen?',
        ]).toContain(mismatched.wrapper.get('#database-lab-step').text())

        const duplicated = await renderTools(
            '/admin/teaching-tools/explanations/databases?chapter=grundlagen&chapter=tabellenentwurf&step=tabellenaufbau&step=dezimalzahlen',
            'mailpit', 42, ['teacher'], true,
        )
        expect(duplicated.wrapper.get('#database-lab-step').text()).toBeTruthy()
        expect(duplicated.wrapper.get('article[aria-labelledby="database-lab-title"]').exists()).toBe(true)
    })

    it('keeps the standalone database lab (public Shared/Guest) unchanged in the URL', async () => {
        const router = createRouter({
            history: createMemoryHistory(),
            routes: [{ path: '/public-lab', component: DatabaseLearningLab, props: { standalone: true } }],
        })
        const start = '/public-lab?chapter=tabellenentwurf&section=buecher&step=dezimalzahlen&focus=1'
        await router.push(start)
        await router.isReady()
        const wrapper = mount(RouterView, { attachTo: document.body, global: { plugins: [router] } })
        wrappers.push(wrapper)
        await flushPromises()

        expect(wrapper.get('#database-lab-step').text()).toBe('Was ist eine Datenbank?')
        await wrapper.get('[aria-label="Lernteile"]').findAll('button')[3].trigger('click')
        expect(wrapper.get('#database-lab-step').text()).toBe('Was ist eine Abfrage?')
        await flushPromises()

        expect(router.currentRoute.value.fullPath).toBe(start)
        expect(wrapper.find('dialog[open]').exists()).toBe(false)
    })

    it('opens the SQL workshop preview with a workspace separate from the teacher account', async () => {
        const path = '/admin/teaching-tools/explanations/databases/workshop'
        const { wrapper, router } = await renderTools(`${path}?preview=1`, 'mailpit', 42)
        await vi.waitFor(() => expect(wrapper.get('[role="dialog"] #workshop-title').text()).toBe('SQL-Werkstatt'))
        expect(wrapper.getComponent(DatabaseWorkshop).props('accountId')).toBeNull()
        await wrapper.get('[role="dialog"] [aria-label="Erklärung schließen"]').trigger('click')
        await vi.waitFor(() => expect(wrapper.getComponent(DatabaseWorkshop).props('accountId')).toBe(42))
        expect(router.currentRoute.value.fullPath).toBe(path)
        expect(wrapper.findAll('#workshop-title')).toHaveLength(1)
        expect(wrapper.find('article[aria-labelledby="database-lab-title"]').exists()).toBe(false)
        expect(wrapper.find('.database-lab').exists()).toBe(false)
    })

    it('demonstrates types before showing the book schema and individual copies', async () => {
        const { wrapper } = await renderTools('/admin/teaching-tools/explanations/databases')
        const lab = wrapper.get('article[aria-labelledby="database-lab-title"]')
        const button = (label: string) => lab.findAll('button').find(item => item.text().trim() === label)!
        await lab.get('[aria-label="Lernteile"]').findAll('button')[1].trigger('click')
        await button('Zu den Büchern').trigger('click')
        expect(lab.get('tbody tr').findAll('td').map(cell => cell.text())).toEqual(['1', 'B-0001', 'Spuren im Wald'])
        expect(lab.text()).toContain('id INT UNSIGNED PRIMARY KEY AUTO_INCREMENT')
        expect(lab.text()).toContain('vergibt die Datenbank die id automatisch')
        await button('Weiter').trigger('click')
        expect(lab.get('h2').text()).toBe('Text und ganze Zahlen')
        expect(lab.text()).toContain('VARCHAR(80)')
        expect(lab.text()).toContain('65.535')
        expect(lab.find('fieldset').exists()).toBe(false)
        expect(lab.find('legend').exists()).toBe(false)
        expect(button('Weiter').attributes()).not.toHaveProperty('disabled')
        await button('Weiter').trigger('click')
        expect(lab.get('h2').text()).toBe('Datum und Ja/Nein')
        expect(lab.text()).toContain("'2025-09-14'")
        expect(lab.text()).toContain('BOOLEAN')
        expect(button('Wiederholen')).toBeUndefined()
        await button('Weiter').trigger('click')
        expect(lab.get('h2').text()).toBe('Einen Ersatzpreis centgenau speichern')
        expect(button('Wiederholen')).toBeUndefined()
        expect(lab.text()).toContain('DECIMAL(7,2)')
        expect(lab.text()).toContain('18,90 €')
        expect(lab.text()).toContain('99.999,99 €')
        expect(lab.find('fieldset').exists()).toBe(false)
        expect(lab.find('legend').exists()).toBe(false)
        expect(button('Weiter').attributes()).not.toHaveProperty('disabled')
        await button('Weiter').trigger('click')
        expect(lab.get('h2').text()).toBe('Der Bauplan der Tabelle')
        const columns = ['id', 'exemplarnummer', 'titel', 'genre', 'seitenanzahl', 'zugangsdatum', 'verfuegbar', 'ersatzpreis_euro']
        expect(lab.findAll('tbody tr').map(row => row.get('td').text())).toEqual(columns)
        expect(lab.get('tbody tr').findAll('td').map(cell => cell.text())).toEqual([
            'id', 'INT UNSIGNED', 'PRIMARY KEY AUTO_INCREMENT',
        ])
        await button('Weiter').trigger('click')
        expect(lab.findAll('th').map(cell => cell.text())).toEqual(columns)
        expect(lab.findAll('tbody tr')).toHaveLength(5)
        expect(lab.findAll('tbody tr').slice(0, 2).map(row => row.findAll('td').map(cell => cell.text()))).toEqual([
            ['1', 'B-0001', 'Spuren im Wald', 'Krimi', '160', '2025-09-10', '1', '18.90'],
            ['2', 'B-0002', 'Das Rätsel am See', 'Krimi', '192', '2025-09-14', '0', '18.90'],
        ])
        await lab.get('[aria-label="Lernteile"]').findAll('button')[3].trigger('click')
        await button('Weiter').trigger('click')
        expect(lab.get('[aria-label="SQL-Baustein"]').text()).toBe('SELECT titel, seitenanzahl')
        expect(lab.get('label select').findAll('option').map(option => option.text()))
            .toEqual(expect.arrayContaining(['Titel und Seitenzahl', 'Nur Titel', 'Alle Spalten']))
        await button('Weiter').trigger('click')
        expect(lab.get('[aria-label="SQL-Abfrage"]').text()).toMatch(/SELECT titel, seitenanzahl\s+FROM buecher;$/)
        expect(lab.findAll('th').map(cell => cell.text())).toEqual(columns)
        await button('Zurück').trigger('click')
        expect(lab.get('h2').text()).toBe('Spalten für die Ausgabe wählen')
        await button('Zurück').trigger('click')
        expect(lab.get('h2').text()).toBe('Was ist eine Abfrage?')
        await button('Zurück').trigger('click')
        expect(lab.get('h2').text()).toBe('Datentyp in SQL festlegen')
    })

    it('moves between the design introduction, books and data types without other design examples', async () => {
        const { wrapper } = await renderTools('/admin/teaching-tools/explanations/databases')
        const lab = wrapper.get('article[aria-labelledby="database-lab-title"]')
        const button = (label: string) => lab.findAll('button').find(item => item.text().trim() === label)!
        await lab.get('[aria-label="Lernteile"]').findAll('button')[1].trigger('click')
        expect(lab.get('h2').text()).toBe('Wie entwirft man eine Tabelle?')
        expect(lab.text()).toContain('In einer Schulbibliothek sucht das Team Bücher und verwaltet einzelne Exemplare.')
        const examples = lab.get('[aria-label="Abschnitte zum Tabellenentwurf"]')
        expect(examples.findAll('button').map(item => item.text())).toEqual(['Einführung', 'Bücher'])
        await button('Zu den Büchern').trigger('click')
        expect(button('Bücher').attributes('aria-pressed')).toBe('true')
        expect(lab.get('h2').text()).toBe('Vom Buchetikett zur Tabelle')
        await button('Zurück').trigger('click')
        expect(button('Einführung').attributes('aria-pressed')).toBe('true')
        await button('Bücher').trigger('click')
        await lab.get('[aria-label="Lernschritte"]').findAll('button').at(-1)!.trigger('click')
        expect(lab.get('h2').text()).toBe('Datensätze im Bücherbestand')
        await button('Zu den Datentypen').trigger('click')
        expect(lab.get('h2').text()).toBe('Text oder Zahl?')
        await button('Zurück').trigger('click')
        expect(lab.get('h2').text()).toBe('Datensätze im Bücherbestand')
        expect(button('Bücher').attributes('aria-pressed')).toBe('true')
        await lab.get('[aria-label="Lernteile"]').findAll('button')[1].trigger('click')
        expect(lab.get('h2').text()).toBe('Wie entwirft man eine Tabelle?')
    })

    it('explains type choices and shows field definitions in MySQL', async () => {
        const { wrapper } = await renderTools('/admin/teaching-tools/explanations/databases')
        const lab = wrapper.get('.database-lab')
        const chapters = lab.get('[aria-label="Lernteile"]').findAll('button')
        expect(chapters.map(chapter => chapter.text())).toEqual([
            '1Grundlagen von Datenbanken', '2Tabellenentwurf', '3Datentypen', '4Selektionsabfragen',
            '5Beziehungen / Relationen', '6JOIN',
        ])
        await chapters[2].trigger('click')
        const next = lab.get('.lesson-actions .primary')
        expect(lab.get('h2').text()).toBe('Text oder Zahl?')
        expect(lab.find('fieldset').exists()).toBe(false)
        expect(lab.find('legend').exists()).toBe(false)
        expect(next.attributes('disabled')).toBeUndefined()
        await next.trigger('click')
        expect(lab.get('h2').text()).toBe('Ganze Zahlen, Messwerte und Geld')
        expect(lab.get('.lesson').text()).toContain('INT und INTEGER sind in MySQL zwei Namen für denselben Typ')
        expect(lab.get('.lesson').text()).toContain('5.120.000.000 Bytes')
        const numericCards = lab.findAll('.type-card')
        const bigint = numericCards.find(card => card.get('.type-label').text() === 'BIGINT')!
        expect(bigint.get('.datatype-storage dd').text()).toBe('8 Bytes je Wert.')

        const steps = lab.get('[aria-label="Lernschritte"]').findAll('button')
        for (const step of steps) {
            await step.trigger('click')
            expect(lab.get('.lesson').text()).not.toContain('Werkstatt')
            expect(lab.find('fieldset').exists()).toBe(false)
            expect(lab.findAll('.datatype-storage')).toHaveLength(lab.findAll('.type-card').length)
        }
        await steps[3].trigger('click')
        expect(lab.get('h2').text()).toBe('Ja, Nein und fehlende Werte')
        expect(lab.find('legend').exists()).toBe(false)
        expect(next.attributes('disabled')).toBeUndefined()
        await next.trigger('click')
        expect(lab.get('h2').text()).toBe('Auswahlwerte, Listen und Dateien')
        const examples = lab.get('.lesson').text()
        expect(examples).toContain('{"sprache":"de","baende":3}')
        expect(examples).toContain('Der Inhalt von vorschaubild.png')
        await steps.at(-1)!.trigger('click')
        const definition = lab.get('[aria-label="SQL-Vorschau für den Datentyp"]')
        expect(definition.text()).toBe('CREATE TABLE buecher (\n    exemplarnummer VARCHAR(20)\n);')
        const select = lab.get('.datatype-example select')
        await select.findAll('option')[2].setValue()
        expect(definition.text()).toBe('CREATE TABLE buecher (\n    ersatzpreis_euro DECIMAL(7,2)\n);')
        expect(lab.get('.datatype-storage dd').text()).toMatch(/^4 Bytes/)
        await select.findAll('option').at(-1)!.setValue()
        expect(definition.text()).toBe('CREATE TABLE buecher (\n    dateigroesse_bytes BIGINT\n);')
        expect(lab.get('.datatype-storage dd').text()).toMatch(/^8 Bytes/)
        expect(next.text()).toBe('Zu den Selektionsabfragen')
        await next.trigger('click')
        expect(lab.get('h2').text()).toBe('Was ist eine Abfrage?')
        await next.trigger('click')
        expect(lab.get('[aria-label="SQL-Baustein"]').text()).toBe('SELECT titel, seitenanzahl')
    })

    it('filters book records and projects columns with consistent SQL and results', async () => {
        const { wrapper, router } = await renderTools('/admin/teaching-tools/explanations/databases')
        const lab = wrapper.get('article[aria-labelledby="database-lab-title"]')
        const button = (label: string) => lab.findAll('button').find(item => item.text().trim() === label)!
        await lab.get('[aria-label="Lernteile"]').findAll('button')[3].trigger('click')
        expect(lab.get('[aria-label="Lernschritte"]').findAll('button').map(step => step.text())).toEqual([
            '1Einführung', '2SELECT', '3FROM', '4WHERE', '5Suchwerte und Operatoren',
        ])
        await button('Weiter').trigger('click')
        expect(lab.get('[aria-label="SQL-Baustein"]').text()).toBe('SELECT titel, seitenanzahl')
        const selectOutput = (label: string) => selectOptionByText(lab.get('label select'), label)
        await selectOutput('Nur Titel')
        expect(lab.get('[aria-label="SQL-Baustein"]').text()).toBe('SELECT titel')
        expect(lab.find('[aria-label="SQL-Abfrage"]').exists()).toBe(false)
        await button('Weiter').trigger('click')
        expect(lab.get('[aria-label="SQL-Abfrage"]').text()).toMatch(/SELECT titel\s+FROM buecher;$/)
        await button('Weiter').trigger('click')
        expect(lab.get('h2').text()).toBe('Passende Datensätze auswählen')
        expect(lab.get('[aria-label="SQL-Abfrage"]').text()).toMatch(/SELECT titel\s+FROM buecher\s+WHERE genre = 'Abenteuer';$/)
        const whereResult = lab.findAll('table').find(table => table.get('caption').text().startsWith('Ergebnis ·'))
        expect(whereResult?.findAll('tbody tr')).toHaveLength(2)
        expect(lab.findAll('[aria-label="Treffer"]')).toHaveLength(2)
        expect(lab.get('[aria-label="Bedingungen kombinieren"]').text()).toContain("WHERE genre = 'Abenteuer' OR seitenanzahl <= 250")
        expect(lab.text()).not.toContain('Nach Text, Datum oder Muster suchen')
        expect(lab.text()).not.toContain('Operatoren und Bedingungen in WHERE')
        const controls = lab.get('[aria-label="Abfrage ausprobieren"]')
        const controlSelect = (label: string) => controls.findAll('label').find(item => item.text().startsWith(label))!.get('select')
        const pageInput = controls.findAll('label').find(item => item.text().startsWith('Seitenzahl'))!.get('input')
        const result = () => lab.findAll('table').find(table => table.get('caption').text().startsWith('Ergebnis ·'))!
        expect(controls.text()).not.toContain('Höchstens')
        expect(lab.find('.challenge-status').exists()).toBe(false)
        expect(pageInput.attributes('type')).toBe('number')
        expect(controlSelect('Ausgabe').findAll('option').map(option => option.text()))
            .toEqual(expect.arrayContaining(['Titel und Seitenzahl', 'Nur Titel', 'Alle Spalten']))

        await controlSelect('Genre').setValue('Abenteuer')
        await pageInput.setValue('250')
        await selectOptionByText(controlSelect('Ausgabe'), 'Nur Titel')
        expect(lab.get('[aria-label="SQL-Abfrage"]').text()).toContain("WHERE genre = 'Abenteuer' AND seitenanzahl <= 250")
        expect(result().findAll('th').map(cell => cell.text())).toEqual(['titel'])
        expect(result().findAll('tbody td').map(cell => cell.text())).toEqual(['Der geheime Garten'])

        await selectOptionByText(controlSelect('Ausgabe'), 'Titel und Seitenzahl')
        expect(result().findAll('tbody td').map(cell => cell.text())).toEqual(['Der geheime Garten', '224'])
        await selectOptionByText(controlSelect('Ausgabe'), 'Alle Spalten')
        expect(lab.get('[aria-label="SQL-Abfrage"]').text()).toContain('SELECT *')
        expect(result().findAll('tbody td').map(cell => cell.text())).toEqual([
            '3', 'B-0003', 'Der geheime Garten', 'Abenteuer', '224', '2025-10-02', '1', '22.50',
        ])
        await pageInput.setValue('100')
        expect(result().text()).toContain('Keine passenden Datensätze')
        await controlSelect('Genre').setValue('')
        await pageInput.setValue('')
        expect(lab.get('[aria-label="SQL-Abfrage"]').text()).not.toContain('WHERE')
        expect(result().findAll('tbody tr')).toHaveLength(5)
        expect(lab.get('.lesson-actions .primary').text()).toBe('Weiter')
        await button('Weiter').trigger('click')
        expect(lab.get('h2').text()).toBe('Suchwerte und Operatoren')
        expect(lab.get('[aria-label="Lernschritte"] button[aria-current="step"]').text()).toBe('5Suchwerte und Operatoren')
        await vi.waitFor(() => expect(router.currentRoute.value.query).toEqual({
            chapter: 'selektionsabfragen', step: 'suchwerte-und-operatoren',
        }))
        expect(router.currentRoute.value.fullPath).toContain('chapter=selektionsabfragen&step=suchwerte-und-operatoren')
        expect(lab.find('[aria-label="Abfrage ausprobieren"]').exists()).toBe(false)
        const searchExamples = lab.get('[aria-labelledby="where-search-examples"]').text()
        expect(searchExamples).toContain('Text mit einfachen Anführungszeichen')
        expect(searchExamples).toContain("WHERE genre = 'Abenteuer'")
        expect(searchExamples).toContain('Datum im Format JJJJ-MM-TT')
        expect(searchExamples).toContain("WHERE zugangsdatum >= '2025-11-12'")
        expect(searchExamples).toContain('Textmuster mit LIKE')
        expect(searchExamples).toContain("WHERE titel LIKE '%Garten%'")
        const operatorTable = lab.findAll('table').find(table => table.get('caption').text() === 'Operatoren und Bedingungen in WHERE')!
        expect(operatorTable.text()).toContain('BETWEEN')
        expect(operatorTable.text()).toContain('LIKE')
        expect(operatorTable.text()).toContain('IS NULL / IS NOT NULL')
        expect(lab.get('.lesson-actions .primary').text()).toBe('Zu den Beziehungen')

        const direct = await renderTools(
            '/admin/teaching-tools/explanations/databases?chapter=selektionsabfragen&step=suchwerte-und-operatoren',
        )
        const directLab = direct.wrapper.get('article[aria-labelledby="database-lab-title"]')
        expect(directLab.get('h2').text()).toBe('Suchwerte und Operatoren')
        expect(directLab.get('[aria-label="Lernschritte"] button[aria-current="step"]').text()).toBe('5Suchwerte und Operatoren')
        expect(directLab.text()).toContain('Operatoren und Bedingungen in WHERE')
        expect(directLab.find('[aria-label="Abfrage ausprobieren"]').exists()).toBe(false)

        await button('Zu den Beziehungen').trigger('click')
        expect(lab.get('h2').text()).toBe('Warum zwei Tabellen?')
        const [combined, genresTable, productsTable] = lab.findAll('table')
        const expectedComparison = [
            ['Der geheime Garten', 'Abenteuer'],
            ['Die Insel der Entdecker', 'Abenteuer'],
            ['Sterne über der Stadt', 'Roman'],
        ]
        const combinedRows = combined.findAll('tbody tr').map(row => row.findAll('td').map(cell => cell.text()))
        expect(combinedRows.map(row => row.slice(0, 2))).toEqual(expectedComparison)
        expect(lab.get('.lesson').text()).toContain('Redundanz')
        expect(combinedRows[0][2]).toBeTruthy()
        expect(combinedRows[1][2]).toBe(combinedRows[0][2])
        const adventureGenreRows = genresTable.findAll('tbody tr').filter(row => row.text().includes('Abenteuer'))
        expect(adventureGenreRows).toHaveLength(1)
        const adventureGenreCells = adventureGenreRows[0].findAll('td').map(cell => cell.text())
        expect(adventureGenreCells[0]).toBe('1')
        expect(adventureGenreCells[1]).toBe('Abenteuer')
        expect(adventureGenreCells[2]).toBe(combinedRows[0][2])
        expect(productsTable.findAll('tbody tr').map(row => row.findAll('td').map(cell => cell.text())))
            .toEqual([
                ['Spuren im Wald', '2'],
                ['Das Rätsel am See', '2'],
                ['Der geheime Garten', '1'],
                ['Die Insel der Entdecker', '1'],
                ['Sterne über der Stadt', '3'],
            ])
        await button('Zurück').trigger('click')
        expect(lab.get('h2').text()).toBe('Suchwerte und Operatoren')
        expect(lab.find('[aria-label="Abfrage ausprobieren"]').exists()).toBe(false)
        await button('Zurück').trigger('click')
        expect(lab.get('h2').text()).toBe('Passende Datensätze auswählen')
        expect(lab.get('[aria-label="Abfrage ausprobieren"]').exists()).toBe(true)
        expect(lab.text()).not.toContain('Operatoren und Bedingungen in WHERE')
        await button('Weiter').trigger('click')
        expect(lab.get('h2').text()).toBe('Suchwerte und Operatoren')
        await button('Zu den Beziehungen').trigger('click')
        expect(lab.get('h2').text()).toBe('Warum zwei Tabellen?')
        await button('Weiter').trigger('click')
        expect(lab.findAll('tbody td.marked-axis').map(cell => cell.text())).toEqual(['1', '2', '3'])
        await button('Weiter').trigger('click')
        const lookupMarked = lab.findAll('tbody td.marked-field').map(cell => cell.text())
        expect(lookupMarked).toHaveLength(2)
        expect(lookupMarked[0]).toBe(lookupMarked[1])
        await button('Weiter').trigger('click')
        expect(lab.get('h2').text()).toBe('Die Zuordnung in beide Richtungen lesen')
        const [exampleBookTable, exampleGenreTable, allBooksTable] = lab.findAll('table')
        expect(exampleBookTable.findAll('tbody td').map(cell => cell.text())).toEqual(['4', 'Die Insel der Entdecker', '1'])
        expect(exampleGenreTable.findAll('tbody td').map(cell => cell.text())).toEqual(['1', 'Abenteuer'])
        const candidateBooks = allBooksTable.findAll('tbody tr')
        expect(candidateBooks).toHaveLength(5)
        const matchingTitles = candidateBooks.filter(row => row.find('[aria-label="Treffer"]').exists())
            .map(row => row.findAll('td')[1].text())
        expect(matchingTitles).toEqual(['Der geheime Garten', 'Die Insel der Entdecker'])
        await button('Weiter').trigger('click')
        expect(lab.get('h2').text()).toBe('1:n-Beziehung')
        const [genreTable, bookTable] = lab.findAll('table')
        expect(lab.get('[aria-label="1 zu n: Jedes Buch verweist auf ein Genre"]').exists()).toBe(true)
        const markedGenreId = genreTable.get('tbody td.marked-axis').text()
        expect(bookTable.findAll('tbody td.marked-axis').map(cell => cell.text()))
            .toEqual(bookTable.findAll('tbody tr').map(() => markedGenreId))
        await button('Zum JOIN').trigger('click')
        expect(lab.get('h2').text()).toBe('Welches Genre hat das Buch?')
        expect(lab.findAll('tbody td.marked-field').length).toBeGreaterThan(0)
        await button('Zurück').trigger('click')
        expect(lab.get('h2').text()).toBe('1:n-Beziehung')
        await button('Zum JOIN').trigger('click')
        await button('Weiter').trigger('click')
        expect(lab.get('h2').text()).toBe('Welche Spalte ist gemeint?')
        expect(lab.get('.lab-board').text()).toContain('genres.name')
        expect(lab.get('.lab-board').text()).toContain('AS')
        await button('Weiter').trigger('click')
        expect(lab.get('h2').text()).toBe('Zwei Tabellen mit JOIN verbinden')
        const joinSql = () => lab.get('[aria-label="SQL-Abfrage mit JOIN"]').text()
        const joinedRows = () => lab.findAll('table').at(-1)!.findAll('tbody tr').map(row => row.findAll('td').map(cell => cell.text()))
        expect(joinSql()).toContain('ON buecher.genre_id = genres.id')
        expect(joinedRows()).toEqual([
            ['Spuren im Wald', 'Krimi'],
            ['Das Rätsel am See', 'Krimi'],
            ['Der geheime Garten', 'Abenteuer'],
            ['Die Insel der Entdecker', 'Abenteuer'],
            ['Sterne über der Stadt', 'Roman'],
        ])
        await button('Weiter').trigger('click')
        expect(lab.get('h2').text()).toBe('Nur Abenteuerbücher anzeigen')
        await lab.get('select').setValue('Abenteuer')
        expect(joinSql()).toContain("WHERE genres.name = 'Abenteuer'")
        expect(joinedRows()).toEqual([
            ['Der geheime Garten', 'Abenteuer'],
            ['Die Insel der Entdecker', 'Abenteuer'],
        ])
        expect(lab.get('[role="status"]').text()).toContain('Gelöst')
        await lab.get('select').setValue('Roman')
        expect(joinedRows()).toEqual([['Sterne über der Stadt', 'Roman']])
        await button('Zurück').trigger('click')
        expect(joinSql()).not.toContain('WHERE')
        expect(joinedRows()).toHaveLength(5)
        await button('Weiter').trigger('click')
        await button('Von vorne beginnen').trigger('click')
        expect(lab.get('h2').text()).toBe('Was ist eine Datenbank?')
    })

    it('WHERE filters book rows by genre, logic, page operator and free page input', async () => {
        const { wrapper } = await renderTools(
            '/admin/teaching-tools/explanations/databases?chapter=selektionsabfragen&step=where',
            'mailpit', 42, ['teacher'], true,
        )
        const lab = wrapper.get('article[aria-labelledby="database-lab-title"]')
        expect(lab.get('#database-lab-step').text()).toBe('Passende Datensätze auswählen')

        const selectFor = (labelText: string) => {
            const label = lab.findAll('label').find(item => item.text().trim().startsWith(labelText))!
            return label.get('select')
        }
        const genreSelect = selectFor('Genre')
        const logicSelect = selectFor('Verknüpfung')
        const operatorSelect = selectFor('Seitenvergleich')
        const pageInput = lab.findAll('label').find(item => item.text().includes('Seitenzahl'))!.get('input')
        const sql = () => lab.get('[aria-label="SQL-Abfrage"]').text()
        const resultTable = () => lab.findAll('table').find(table => table.get('caption').text().startsWith('Ergebnis ·'))!
        const expectResults = (count: number) => {
            expect(resultTable().get('caption').text()).toContain(`${count} von 5`)
            if (count > 0) {
                expect(resultTable().findAll('tbody tr')).toHaveLength(count)
            } else {
                expect(resultTable().text()).toContain('Keine passenden Datensätze')
            }
        }

        expect(pageInput.attributes('type')).toBe('number')
        expect((genreSelect.element as HTMLSelectElement).value).toBe('Abenteuer')
        expect((logicSelect.element as HTMLSelectElement).value).toBe('AND')
        expect((operatorSelect.element as HTMLSelectElement).value).toBe('<=')
        expect((pageInput.element as HTMLInputElement).value).toBe('')
        expect(logicSelect.findAll('option').map(option => option.attributes('value'))).toEqual(['AND', 'OR'])
        expect(operatorSelect.findAll('option').map(option => option.attributes('value')))
            .toEqual(['=', '<>', '<', '<=', '>', '>='])
        expect(sql()).toContain("WHERE genre = 'Abenteuer'")
        expectResults(2)

        await pageInput.setValue('250')
        expect(sql()).toContain("genre = 'Abenteuer' AND seitenanzahl <= 250")
        expectResults(1)
        expect(resultTable().text()).toContain('Der geheime Garten')

        await logicSelect.setValue('OR')
        expect(sql()).toContain("genre = 'Abenteuer' OR seitenanzahl <= 250")
        expectResults(4)
        expect(resultTable().text()).toContain('Spuren im Wald')
        expect(resultTable().text()).toContain('Das Rätsel am See')

        await genreSelect.setValue('')
        await logicSelect.setValue('AND')
        await operatorSelect.setValue('>')
        expect(sql()).toContain('seitenanzahl > 250')
        expect(sql()).not.toContain('genre =')
        expectResults(2)
        expect(resultTable().text()).toContain('Die Insel der Entdecker')
        expect(resultTable().text()).toContain('Sterne über der Stadt')
        expect(resultTable().text()).not.toContain('Spuren im Wald')

        await operatorSelect.setValue('=')
        await pageInput.setValue('0')
        expect(sql()).toContain('seitenanzahl = 0')
        expectResults(0)

        await pageInput.setValue('')
        expect(sql()).not.toContain('WHERE')
        expectResults(5)

        const legacy = await renderTools(
            '/admin/teaching-tools/explanations/databases?chapter=selektionsabfragen&step=sql-ausprobieren',
            'mailpit', 42, ['teacher'], true,
        )
        const legacyLab = legacy.wrapper.get('article[aria-labelledby="database-lab-title"]')
        expect(legacyLab.get('#database-lab-step').text()).toBe('Passende Datensätze auswählen')
        expect(legacyLab.get('[aria-label="Lernschritte"] button[aria-current="step"]').text()).toContain('WHERE')
    })

    it('keeps new books, edits and confirmed deletions after a fresh load', async () => {
        const { wrapper, router } = await renderTools('/admin/teaching-tools/explanations/book-queries')
        expect(wrapper.get('.explanations__back').text()).toContain('Zur Kategorie Datenbanken')
        expect(wrapper.get('.explanations__back').attributes('href')).toBe('/admin/teaching-tools/explanations/databases/overview')
        await wrapper.findAll('button').find(button => button.text() === 'Vorschau')!.trigger('click')
        await vi.waitFor(() => expect(wrapper.get('[role="dialog"] tbody').findAll('tr')).toHaveLength(100))
        const dialog = wrapper.get('[role="dialog"]')

        await dialog.get('[aria-label="Buch 42 bearbeiten"]').trigger('click')
        await dialog.get('input[name="titel"]').setValue('Factfulness, bearbeitet')
        await dialog.get('form').trigger('submit')
        await vi.waitFor(() => expect(dialog.text()).toContain('Buch 42 gespeichert.'))

        await dialog.findAll('button').find(button => button.text() === 'Buch hinzufügen')!.trigger('click')
        await dialog.get('input[name="titel"]').setValue('Neues Testbuch')
        await dialog.get('input[name="harter_einband"]').setValue(true)
        await dialog.get('form').trigger('submit')
        await vi.waitFor(() => expect(dialog.text()).toContain('Buch 101 gespeichert.'))

        const restored = await renderTools(router.currentRoute.value.fullPath)
        await vi.waitFor(() => expect(restored.wrapper.get('[role="dialog"] tbody').findAll('tr')).toHaveLength(101))
        const rows = restored.wrapper.get('[role="dialog"] tbody')
        const editedRow = rows.get('[aria-label="Buch 42 bearbeiten"]').element.closest('tr')
        expect(editedRow?.textContent).toContain('Factfulness, bearbeitet')
        expect(editedRow?.lastElementChild?.textContent).toBe('16,50')
        const newRow = rows.get('[aria-label="Buch 101 bearbeiten"]').element.closest('tr')
        expect(newRow?.textContent).toContain('Neues Testbuch')
        expect(newRow?.textContent).toContain('Ja (1)')

        const confirm = vi.fn().mockReturnValueOnce(false).mockReturnValueOnce(true)
        vi.stubGlobal('confirm', confirm)
        const deleteButton = rows.get('[aria-label="Buch 101 löschen"]')
        await deleteButton.trigger('click')
        expect(confirm).toHaveBeenLastCalledWith('Buch 101 „Neues Testbuch“ löschen?')
        expect(rows.text()).toContain('Neues Testbuch')

        await deleteButton.trigger('click')
        await vi.waitFor(() => expect(restored.wrapper.get('.book-queries [role="status"]').text()).toBe('Buch 101 gelöscht.'))
        expect(rows.find('[aria-label="Buch 101 löschen"]').exists()).toBe(false)

        const afterDeletion = await renderTools(router.currentRoute.value.fullPath)
        await vi.waitFor(() => expect(afterDeletion.wrapper.get('[role="dialog"] tbody').findAll('tr')).toHaveLength(100))
        expect(afterDeletion.wrapper.find('[aria-label="Buch 101 löschen"]').exists()).toBe(false)
        expect(afterDeletion.wrapper.get('[role="dialog"] tbody').text()).toContain('Factfulness, bearbeitet')
        expect(window.axios.post).not.toHaveBeenCalled()
        expect(window.axios.delete).not.toHaveBeenCalled()
    })

    it('handles a stale book and persists an empty table when the final book is deleted', async () => {
        const storageKey = 'schooltool:book-queries:buch:v1'
        const path = '/admin/teaching-tools/explanations/book-queries?preview=1'
        window.localStorage.setItem(storageKey, JSON.stringify([{ id: 101, titel: 'Testbuch' }]))
        vi.stubGlobal('confirm', vi.fn().mockReturnValue(true))
        const { wrapper } = await renderTools(path)
        const deleteSelector = '[aria-label="Buch 101 löschen"]'
        await vi.waitFor(() => expect(wrapper.get(deleteSelector).exists()).toBe(true))

        window.localStorage.setItem(storageKey, JSON.stringify([{ id: 101, titel: 'Geändertes Testbuch' }]))
        await wrapper.get(deleteSelector).trigger('click')
        await vi.waitFor(() => expect(wrapper.get('[role="alert"]').text()).toContain('Dieser Eintrag wurde geändert.'))
        expect(wrapper.get('tbody').text()).toContain('Geändertes Testbuch')

        window.localStorage.setItem(storageKey, '[]')
        await wrapper.get(deleteSelector).trigger('click')
        await vi.waitFor(() => expect(wrapper.get('[role="alert"]').text()).toContain('nicht mehr vorhanden'))
        expect(wrapper.get('tbody').text()).toBe('Die Tabelle enthält keine Bücher.')

        window.localStorage.setItem(storageKey, JSON.stringify([{ id: 101, titel: 'Letztes Testbuch' }]))
        const reloaded = await renderTools(path)
        await vi.waitFor(() => expect(reloaded.wrapper.get(deleteSelector).exists()).toBe(true))
        await reloaded.wrapper.get(deleteSelector).trigger('click')
        await vi.waitFor(() => expect(reloaded.wrapper.get('tbody').text()).toBe('Die Tabelle enthält keine Bücher.'))
        expect(window.localStorage.getItem(storageKey)).toBe('[]')

        const emptyTable = await renderTools(path)
        await vi.waitFor(() => expect(emptyTable.wrapper.get('tbody').text()).toBe('Die Tabelle enthält keine Bücher.'))
        expect(emptyTable.wrapper.get('.book-toolbar').text()).toContain('0 Bücher')
    })

    it('jumps directly to any table design page from the step picker', async () => {
        const { wrapper, router } = await renderTools('/admin/teaching-tools/explanations/table-design?preview=1&other=kept#section')
        const dialog = wrapper.get('[role="dialog"]')
        await vi.waitFor(() => expect(dialog.get('h2').text()).toBe('Welche Informationen sind wichtig?'))
        const stepPicker = dialog.get('select')
        expect(stepPicker.findAll('option')).toHaveLength(40)

        await stepPicker.setValue('39')
        await flushPromises()
        expect(dialog.get('h2').text()).toBe('Die wichtigsten MySQL-Datentypen')
        expect(router.currentRoute.value.query).toEqual({ preview: '1', other: 'kept', lernschritt: 'datentypen-ueberblick' })
        expect(router.currentRoute.value.hash).toBe('#section')

        const restored = await renderTools(router.currentRoute.value.fullPath)
        const restoredDialog = restored.wrapper.get('[role="dialog"]')
        await vi.waitFor(() => expect(restoredDialog.get('select').element.value).toBe('39'))

        await restoredDialog.get('select').setValue('7')
        await flushPromises()
        expect(restoredDialog.get('h2').text()).toBe('Feld 4 · hauptautor')
        expect(restored.router.currentRoute.value.query.lernschritt).toBe('8')
    })

    it('restores the table design step from the URL and preserves the preview, other parameters and hash', async () => {
        const { wrapper, router } = await renderTools('/admin/teaching-tools/explanations/table-design?preview=1&lernschritt=8&other=kept#section')
        const dialog = wrapper.get('[role="dialog"]')
        await vi.waitFor(() => expect(dialog.get('h2').text()).toBe('Feld 4 · hauptautor'))
        expect(dialog.get('[aria-label="Gefundene Felder"]').findAll('tbody th').map(cell => cell.text()))
            .toEqual(['titel', 'untertitel', 'hauptautor'])

        await dialog.findAll('button').find(button => button.text() === 'Weiter')!.trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.query).toEqual({ preview: '1', lernschritt: '9', other: 'kept' })
        expect(router.currentRoute.value.hash).toBe('#section')

        const restored = await renderTools(router.currentRoute.value.fullPath)
        await vi.waitFor(() => expect(restored.wrapper.get('[role="dialog"] h2').text()).toBe('Feld 5 · isbn'))

        const dataType = await renderTools('/admin/teaching-tools/explanations/table-design?preview=1&lernschritt=datentyp-isbn')
        const dataTypeDialog = dataType.wrapper.get('[role="dialog"]')
        await vi.waitFor(() => expect(dataTypeDialog.get('h2').text()).toBe('MySQL-Datentyp für isbn'))
        expect(dataTypeDialog.get('tr[aria-current="true"]').text()).toContain('CHAR(13)')

        const binding = await renderTools('/admin/teaching-tools/explanations/table-design?preview=1&lernschritt=datentyp-einband')
        await vi.waitFor(() => expect(binding.wrapper.get('[role="dialog"] h2').text()).toBe('MySQL-Datentyp für harter_einband'))

        const storedBinding = await renderTools('/admin/teaching-tools/explanations/table-design?preview=1&lernschritt=datentyp-harter_einband-gespeichert')
        await vi.waitFor(() => expect(storedBinding.wrapper.get('[role="dialog"] h2').text()).toBe('Aktualisierter Datentyp für harter_einband'))
        expect(storedBinding.wrapper.get('tr[aria-current="true"] .lesson-field-type').text()).toBe('TINYINT(1)')

        const legacy = await renderTools('/admin/teaching-tools/explanations/table-design?preview=1&lernschritt=20')
        await vi.waitFor(() => expect(legacy.wrapper.get('[role="dialog"] h2').text()).toBe('Feld 1 · id'))
    })

    it('keeps the student preview and other URL state when the learning step changes', async () => {
        const { wrapper, router } = await renderTools('/admin/teaching-tools/explanations/neural-network-learning?preview=1&other=kept#section')
        await vi.waitFor(() => expect(wrapper.find('[role="dialog"] iframe').exists()).toBe(true))
        const frame = wrapper.get('[role="dialog"] iframe')
        window.dispatchEvent(new MessageEvent('message', { source: frame.element.contentWindow, data: { type: 'schooltool-neural-network-step', step: 12 } }))
        await vi.waitFor(() => expect(router.currentRoute.value.query.lernschritt).toBe('12'))
        expect(router.currentRoute.value.query.preview).toBe('1')
        expect(router.currentRoute.value.query.other).toBe('kept')
        expect(router.currentRoute.value.hash).toBe('#section')
        expect(wrapper.find('[role="dialog"] iframe').exists()).toBe(true)
    })

    it('opens the network learning area and its student preview', async () => {
        const { wrapper } = await renderTools('/admin/teaching-tools/explanations')
        expect(wrapper.get('[aria-label="Netzwerke öffnen"]').text()).toContain('7 Erklärungen')
        expect(wrapper.get('[aria-label="Verfügbare Kategorien"]').find('.explanation-tile__preview').exists()).toBe(false)
        await wrapper.get('[aria-label="Netzwerke öffnen"]').trigger('click')
        await flushPromises()
        expect(wrapper.get('h1').text()).toBe('Netzwerke')
        expect(wrapper.get('[aria-label="Verfügbare Erklärungen"]').findAll('a')).toHaveLength(7)
        expect(wrapper.get('[aria-label="Übertragungsmedien, LAN und WLAN öffnen"]').attributes('href')).toBe('/admin/teaching-tools/explanations/network-media')
        expect(wrapper.get('[aria-label="Datenkommunikation und Internet öffnen"]').attributes('href')).toBe('/admin/teaching-tools/explanations/network-communication')
        expect(wrapper.get('[aria-label="IP-Adressen, Netze und Routing öffnen"]').attributes('href')).toBe('/admin/teaching-tools/explanations/network-addressing')
        expect(wrapper.get('[aria-label="Netzwerkprotokolle und Dienste öffnen"]').attributes('href')).toBe('/admin/teaching-tools/explanations/network-protocols')
        expect(wrapper.get('[aria-label="Netzwerksicherheit und Datenschutz öffnen"]').attributes('href')).toBe('/admin/teaching-tools/explanations/network-security')
        expect(wrapper.get('[aria-label="Netzwerke planen, betreiben und Störungen erkennen öffnen"]').attributes('href')).toBe('/admin/teaching-tools/explanations/network-operations')
        expect(wrapper.get('.explanations__back').attributes('href')).toBe('/admin/teaching-tools/explanations')
        await wrapper.get('[aria-label="Netzwerkgrundlagen und Geräte öffnen"]').trigger('click')
        await flushPromises()
        expect(wrapper.get('h1').text()).toBe('Netzwerkgrundlagen und Geräte')
        expect(wrapper.get('.explanations__back').attributes('href')).toBe('/admin/teaching-tools/explanations/networks')
        expect(wrapper.text()).not.toContain('Mit eigener Zahl')
        expect(window.axios.post).not.toHaveBeenCalled()
        await wrapper.findAll('button').find(button => button.text() === 'Vorschau').trigger('click')
        await vi.waitFor(() => expect(wrapper.get('[role="dialog"] h1').text()).toContain('Netzwerkgrundlagen'))
        await wrapper.findAll('button').find(button => button.text() === 'Vorschau beenden').trigger('click')
    })

    it('opens network protocols and loads the interactive student preview without publishing', async () => {
        const { wrapper, router } = await renderTools('/admin/teaching-tools/explanations/networks')
        await wrapper.get('[aria-label="Netzwerkprotokolle und Dienste öffnen"]').trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.path).toBe('/admin/teaching-tools/explanations/network-protocols')
        await wrapper.findAll('button').find(button => button.text() === 'Vorschau').trigger('click')
        await vi.waitFor(() => expect(wrapper.get('[role="dialog"] .protocols-lesson h1').text()).toBe('Netzwerkprotokolle und Dienste'))
        expect(wrapper.get('[role="dialog"]').text()).toContain('Client und Server')
        expect(window.axios.post).not.toHaveBeenCalled()
    })

    it('opens network security and loads its student preview without publishing', async () => {
        const { wrapper, router } = await renderTools('/admin/teaching-tools/explanations/networks')
        await wrapper.get('[aria-label="Netzwerksicherheit und Datenschutz öffnen"]').trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.path).toBe('/admin/teaching-tools/explanations/network-security')
        await wrapper.findAll('button').find(button => button.text() === 'Vorschau').trigger('click')
        await vi.waitFor(() => expect(wrapper.get('[role="dialog"] .security-lesson h1').text()).toBe('Netzwerksicherheit und Datenschutz'))
        expect(wrapper.get('[role="dialog"]').text()).toContain('Vertraulichkeit')
        expect(window.axios.post).not.toHaveBeenCalled()
    })

    it('opens network operations and loads its student preview without publishing', async () => {
        const { wrapper, router } = await renderTools('/admin/teaching-tools/explanations/networks')
        await wrapper.get('[aria-label="Netzwerke planen, betreiben und Störungen erkennen öffnen"]').trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.path).toBe('/admin/teaching-tools/explanations/network-operations')
        await wrapper.findAll('button').find(button => button.text() === 'Vorschau').trigger('click')
        await vi.waitFor(() => expect(wrapper.get('[role="dialog"] .operations-lesson h1').text()).toBe('Netzwerke planen, betreiben und Störungen erkennen'))
        expect(wrapper.get('[role="dialog"]').text()).toContain('Nutzung und Dienste')
        expect(window.axios.post).not.toHaveBeenCalled()
    })

    it('opens IP addressing from the network overview and renders its packet journey in the student preview', async () => {
        const { wrapper, router } = await renderTools('/admin/teaching-tools/explanations/networks')
        await wrapper.get('[aria-label="IP-Adressen, Netze und Routing öffnen"]').trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.path).toBe('/admin/teaching-tools/explanations/network-addressing')
        await wrapper.findAll('button').find(button => button.text() === 'Vorschau').trigger('click')
        await vi.waitFor(() => expect(wrapper.get('[role="dialog"] .addressing-lesson h1').text()).toBe('IP-Adressen, Netze und Routing'))
        expect(wrapper.get('[role="dialog"]').text()).toContain('Was passiert wann?')
        expect(window.axios.post).not.toHaveBeenCalled()
    })

    it('opens the transmission media explanation from the network overview', async () => {
        const { wrapper } = await renderTools('/admin/teaching-tools/explanations/networks')
        await wrapper.get('[aria-label="Übertragungsmedien, LAN und WLAN öffnen"]').trigger('click')
        await flushPromises()
        expect(wrapper.get('h1').text()).toBe('Übertragungsmedien, LAN und WLAN')
        await wrapper.findAll('button').find(button => button.text() === 'Vorschau').trigger('click')
        await vi.waitFor(() => expect(wrapper.get('[role="dialog"] h1').text()).toBe('Übertragungsmedien, LAN und WLAN'))
    })

    it('opens the data communication explanation from the network overview', async () => {
        const { wrapper } = await renderTools('/admin/teaching-tools/explanations/networks')
        await wrapper.get('[aria-label="Datenkommunikation und Internet öffnen"]').trigger('click')
        await flushPromises()
        expect(wrapper.get('h1').text()).toBe('Datenkommunikation und Internet')
        await wrapper.findAll('button').find(button => button.text() === 'Vorschau').trigger('click')
        await vi.waitFor(() => expect(wrapper.get('[role="dialog"] h1').text()).toBe('Datenkommunikation und Internet'))
    })

    it.each(teachingExplanationCategories.filter(({ key }) => !['databases', 'raspberry-pi'].includes(key)).map(({ key }) => key))(
        'shows only explanation links on the %s cards',
        async category => {
            const { wrapper } = await renderTools(`/admin/teaching-tools/explanations/${category}`)
            const cards = wrapper.get('[aria-label="Verfügbare Erklärungen"]')
            const expectedLinks = teachingExplanations
                .filter(explanation => explanation.category === category)
                .map(({ key }) => `/admin/teaching-tools/explanations/${key}`)

            expect(cards.findAll('a').map(link => link.attributes('href'))).toEqual(expectedLinks)
            expect(cards.find('button, input, [role="img"]').exists()).toBe(false)
            expect(window.axios.get).not.toHaveBeenCalled()
        },
    )

    it.each(teachingExplanations.filter(({ key, inline }) => key !== 'raspberry-pi' && !inline).map(({ key }) => key))(
        'offers the student preview without separate sharing for %s',
        async key => {
            const { wrapper } = await renderTools(`/admin/teaching-tools/explanations/${key}`)
            const detail = wrapper.get('.explanation-detail')

            expect(detail.findAll('button').map(button => button.text())).toEqual(['Vorschau'])
            expect(detail.find('figure, img, input, select').exists()).toBe(false)
            expect(detail.text()).not.toMatch(/\bTeilen\b|Freigabe|Veröffentlichen|QR-Code/)
            expect(window.axios.get).not.toHaveBeenCalled()
            expect(window.axios.post).not.toHaveBeenCalled()
            expect(window.axios.delete).not.toHaveBeenCalled()
        },
    )
})
