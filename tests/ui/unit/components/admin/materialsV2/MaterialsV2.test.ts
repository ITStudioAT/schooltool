import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { config, flushPromises, shallowMount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { reactive } from 'vue'
import { createVuetify } from 'vuetify'
import { VOverlay } from 'vuetify/components/VOverlay'
import axios from 'axios'
import MaterialsV2 from '@/pages/admin/materialsV2/MaterialsV2.vue'
import CurriculumPdfPreview from '@/pages/admin/teaching/curricula/CurriculumPdfPreview.vue'
import { useMaterialsV2Store } from '@/stores/admin/materialsV2/MaterialsV2Store'

const notify = vi.fn()
const { routeQuery, routerReplace, adminRoles } = vi.hoisted(() => ({
    routeQuery: {} as Record<string, string>,
    routerReplace: vi.fn(() => Promise.resolve()),
    adminRoles: [] as string[],
}))
const adminConfig = reactive({
    user: { id: 11 as number | null },
    roles: adminRoles,
    capabilities: { materials_v2_cloud_copy: false },
    selected_schoolyear: { name: '2026/2027' },
    selected_school: {
        long_name: 'Christian-Doppler-Gymnasium Salzburg',
        logo: 'logos/cdgym.svg',
    },
})

config.global.stubs = {
    ...Object.fromEntries([
        'v-alert', 'v-btn', 'v-btn-toggle', 'v-card', 'v-card-actions', 'v-card-text', 'v-card-title',
        'v-chip', 'v-col', 'v-combobox', 'v-container', 'v-dialog', 'v-divider', 'v-file-input',
        'v-icon', 'v-list', 'v-list-item', 'v-list-item-title', 'v-menu', 'v-pagination', 'v-row', 'v-select',
        'v-sheet', 'v-skeleton-loader', 'v-slide-group', 'v-spacer', 'v-text-field', 'v-textarea',
    ].map((name) => [name, true])),
    'v-tab': {
        template: '<button v-bind="$attrs" @click="$emit(\'click\', $event)"><slot /></button>',
    },
    'v-tabs': {
        template: '<div><slot /></div>',
    },
    'v-overlay': { template: '<span hidden />' },
    MaterialsV2Calendar: false,
    MaterialsV2Header: false,
}

vi.mock('axios', () => ({
    default: {
        get: vi.fn(),
        patch: vi.fn(),
        post: vi.fn(),
        put: vi.fn(),
        delete: vi.fn(),
    },
}))

vi.mock('vue-router', () => ({
    useRoute: () => ({ query: routeQuery }),
    useRouter: () => ({ replace: routerReplace }),
}))

vi.mock('@/stores/spa/NotificationStore', () => ({
    useNotificationStore: () => ({ notify }),
}))

vi.mock('@/stores/admin/AdminStore', () => ({
    useAdminStore: () => ({ config: adminConfig }),
}))

function deferredResponse() {
    let resolve = (_value: unknown) => {}
    const promise = new Promise((promiseResolve) => {
        resolve = promiseResolve
    })

    return {
        promise,
        resolve,
    }
}

describe('MaterialsV2', () => {
    afterEach(() => {
        vi.useRealTimers()
        vi.restoreAllMocks()
        vi.unstubAllGlobals()
    })

    beforeEach(() => {
        setActivePinia(createPinia())
        window.localStorage.clear()
        vi.clearAllMocks()
        Object.keys(routeQuery).forEach((key) => delete routeQuery[key])
        routeQuery.view = 'standard'
        adminRoles.splice(0)
        adminConfig.capabilities.materials_v2_cloud_copy = false
        adminConfig.user.id = 11
        Object.defineProperty(URL, 'createObjectURL', {
            configurable: true,
            value: vi.fn(() => 'blob:screenshot-preview'),
        })
        Object.defineProperty(URL, 'revokeObjectURL', {
            configurable: true,
            value: vi.fn(),
        })
        vi.mocked(axios.get).mockImplementation(async (url) => {
            if (url === '/api/admin/materials-v2/config') {
                return {
                    data: {
                        categories: ['Termine', 'Screenshots', 'Links', 'Videos', 'Dateien', 'Notizen', 'Biologie', 'Mathematik'],
                        category_details: [
                            { name: 'Termine', items_count: 0 },
                            { name: 'Screenshots', items_count: 0 },
                            { name: 'Links', items_count: 0 },
                            { name: 'Videos', items_count: 0 },
                            { name: 'Dateien', items_count: 0 },
                            { name: 'Notizen', items_count: 0 },
                            { name: 'Biologie', items_count: 1 },
                            { name: 'Mathematik', items_count: 0 },
                        ],
                        cluster_details: [
                            { id: 3, name: 'Wochenplanung', items_count: 1 },
                        ],
                    },
                }
            }

            return {
                data: {
                    data: [
                        {
                            id: 1,
                            title: 'Photosynthese',
                            category: 'Biologie',
                            cluster: {
                                id: 3,
                                name: 'Wochenplanung',
                            },
                            description: 'Arbeitsblatt',
                            user_keywords: ['Biologie'],
                            generated_keywords: ['welche'],
                            automatic_tag_suggestions: [
                                {
                                    name: 'Chlorophyll',
                                    score: 9.75,
                                    rank: 1,
                                    language: 'de',
                                    attachment_id: 41,
                                },
                            ],
                            processing_status: 'ready',
                            processed_at: '2026-07-25T12:30:00+02:00',
                            attachments: [
                                {
                                    id: 41,
                                    original_name: 'arbeitsblatt.docx',
                                    mime_type: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                                    size_bytes: 4096,
                                    keyword_extraction_status: 'ready',
                                    keyword_extraction_error: null,
                                    keywords_extracted_at: '2026-07-25T12:30:00+02:00',
                                    preview_url: '/api/admin/materials-v2/attachments/41/preview',
                                    download_url: '/api/admin/materials-v2/attachments/41/download',
                                },
                            ],
                        },
                    ],
                    meta: {
                        total: 1,
                        current_page: 1,
                        last_page: 1,
                    },
                },
            }
        })
    })

    it('shows the material description on hover and closes the preview when the pointer leaves', async () => {
        vi.stubGlobal('visualViewport', undefined)
        const wrapper = shallowMount(MaterialsV2, {
            attachTo: document.body,
            global: {
                plugins: [createVuetify({ components: { VOverlay } })],
                components: { 'v-overlay': VOverlay },
                renderStubDefaultSlot: true,
                stubs: { 'v-overlay': false, VOverlay: false, teleport: false, transition: false },
            },
        })

        try {
            await flushPromises()
            const card = wrapper.get('[aria-label="Details zu Photosynthese öffnen"]')
            expect(document.querySelector('[role="tooltip"]')).toBeNull()

            await card.trigger('mouseenter')
            await vi.waitFor(() => {
                expect(card.attributes('aria-describedby')).toBe('materials-v2-card-preview-1')
                const preview = document.querySelector('[role="tooltip"]')
                expect(preview).toHaveTextContent('Photosynthese')
                expect(preview).toHaveTextContent('Arbeitsblatt')
                expect(preview).toHaveTextContent('Wochenplanung')
            })

            await card.trigger('mouseleave')

            await vi.waitFor(() => {
                expect(card.attributes('aria-describedby')).toContain('materials-v2-card-description-1')
                expect(document.querySelector('.materials-v2-card-preview-overlay.v-overlay--active')).toBeNull()
            })
        } finally {
            wrapper.unmount()
        }
    })

    it('shows appointment details on a single card and opens the appointment from its title', async () => {
        vi.useFakeTimers()
        vi.stubGlobal('visualViewport', undefined)
        routeQuery.category = 'Termine'
        const appointment = {
            id: 12,
            title: 'Projektbesprechung',
            category: 'Termine',
            custom_category: 'Besprechung',
            description: 'Planung der nächsten Schritte',
            reminder_date: '2026-12-22',
            reminder_time: '10:30',
            can_edit: true,
            attachments: [],
        }
        const allDayAppointment = {
            ...appointment,
            id: 13,
            title: 'Heimreise',
            custom_category: null,
            description: '',
            reminder_date: '2026-12-23',
            reminder_time: null,
        }
        const getDefaultResponse = vi.mocked(axios.get).getMockImplementation()!
        vi.mocked(axios.get).mockImplementation(async (url, config) => {
            if (url === '/api/admin/materials-v2/items') {
                const items = config?.params?.reminder_kind === 'todo' ? [] : [appointment, allDayAppointment]
                return { data: { data: items, meta: { total: items.length, current_page: 1, last_page: 1 } } }
            }
            return getDefaultResponse(url, config)
        })
        const wrapper = shallowMount(MaterialsV2, {
            attachTo: document.body,
            global: {
                plugins: [createVuetify({ components: { VOverlay } })],
                components: { 'v-overlay': VOverlay },
                renderStubDefaultSlot: true,
                stubs: { 'v-overlay': false, VOverlay: false, teleport: false, transition: false },
            },
        })

        try {
            await flushPromises()
            const title = wrapper.get('button[aria-label="Details zu Projektbesprechung öffnen"]')
            const card = wrapper.get('.materials-v2-card--reminder:has(time[datetime="2026-12-22"])')
            const date = card.get('time[datetime="2026-12-22"]')
            expect(date.text()).toContain('Dezember')
            expect(date.text()).toContain('Dienstag')
            expect(card.text()).toContain('Besprechung')
            expect(card.text()).toContain('Planung der nächsten Schritte')
            expect(card.get('.materials-v2-appointment-heading').text()).toContain('10:30 Uhr')
            expect(title.attributes('aria-describedby')).toContain(date.attributes('id'))
            const compact = wrapper.get('.materials-v2-appointment--compact')
            expect(compact.get('.materials-v2-appointment-heading').text()).toBe('Ganztägig')
            expect(compact.find('.materials-v2-appointment-description').exists()).toBe(false)
            expect(wrapper.find('.materials-v2-result-heading').exists()).toBe(false)
            expect(wrapper.findAll('.materials-v2-reminder-display-toggle v-btn-stub').map((button) => button.text()))
                .toEqual(['Woche', 'Monat', 'Aktuell', 'Erledigt'])

            await card.trigger('mouseenter')
            await vi.advanceTimersByTimeAsync(300)
            expect(document.querySelector('[role="tooltip"]')).toBeNull()
            expect(wrapper.findAll('.materials-v2-appointment')).toHaveLength(2)

            await title.trigger('click')
            await flushPromises()
            expect(wrapper.vm.$.setupState.materialDialog.open).toBe(true)
            expect(wrapper.vm.$.setupState.materialDialog.item.id).toBe(appointment.id)
        } finally {
            wrapper.unmount()
        }
    })

    it('opens the week of an appointment moved from the current list', async () => {
        routeQuery.category = 'Termine'
        const appointment = {
            id: 12, title: 'Projektbesprechung', system_category: 'Termine',
            reminder_date: '2027-12-09', can_edit: true, attachments: [],
        }
        const newDate = '2027-12-21'
        vi.mocked(axios.put).mockResolvedValueOnce({ data: { data: { ...appointment, reminder_date: newDate } } })
        const wrapper = shallowMount(MaterialsV2, { global: { renderStubDefaultSlot: true } })
        await flushPromises()
        const component = wrapper.vm as any
        await component.openEditDialog(appointment)
        component.materialForm.reminderDate = newDate
        await component.saveMaterial()
        component.reminderViewSelection = 'week'
        await flushPromises()

        expect(axios.put).toHaveBeenCalledWith('/api/admin/materials-v2/items/12', expect.objectContaining({ reminder_date: newDate }))
        expect(routerReplace).toHaveBeenLastCalledWith({
            query: { category: 'Termine', view: 'calendar', calendar: 'week', date: newDate },
        })
        expect(wrapper.find('.materials-v2-calendar-day time[datetime="2027-12-21"]').exists()).toBe(true)
        wrapper.unmount()
    })

    it('drags the category separator without jumping and restores the saved user width on reopening', async () => {
        const wrapper = shallowMount(MaterialsV2, { global: { renderStubDefaultSlot: true } })
        await flushPromises()
        const workspace = wrapper.get('.materials-v2-workspace')
        vi.spyOn(workspace.element, 'getBoundingClientRect').mockReturnValue({ width: 1000 } as DOMRect)
        const separator = wrapper.get('[role="separator"]')

        await separator.trigger('pointerdown', { button: 0, pointerId: 1, clientX: 300 })
        expect(separator.attributes('aria-valuenow')).toBe('250')
        await separator.trigger('pointermove', { pointerId: 2, clientX: 800 })
        expect(separator.attributes('aria-valuenow')).toBe('250')
        await separator.trigger('pointermove', { pointerId: 1, clientX: 400 })
        expect(separator.attributes('aria-valuenow')).toBe('350')
        expect(workspace.attributes('style')).toContain('--materials-category-width: 350px')
        expect(window.localStorage.getItem('materials-v2-category-width.11')).toBeNull()
        await separator.trigger('pointerup', { pointerId: 1 })
        expect(window.localStorage.getItem('materials-v2-category-width.11')).toBe('350')
        wrapper.unmount()

        const reopened = shallowMount(MaterialsV2, { global: { renderStubDefaultSlot: true } })
        await flushPromises()
        expect(reopened.get('[role="separator"]').attributes('aria-valuenow')).toBe('350')
        reopened.unmount()
    })

    it('supports keyboard resizing, width limits, and resetting the separator', async () => {
        const wrapper = shallowMount(MaterialsV2, { global: { renderStubDefaultSlot: true } })
        await flushPromises()
        vi.spyOn(wrapper.get('.materials-v2-workspace').element, 'getBoundingClientRect')
            .mockReturnValue({ width: 1200 } as DOMRect)
        const separator = wrapper.get('[role="separator"]')

        await separator.trigger('keydown', { key: 'ArrowRight' })
        expect(separator.attributes('aria-valuenow')).toBe('260')
        await separator.trigger('keydown', { key: 'ArrowLeft' })
        expect(separator.attributes('aria-valuenow')).toBe('250')
        await separator.trigger('keydown', { key: 'Home' })
        await separator.trigger('keydown', { key: 'ArrowLeft' })
        expect(separator.attributes('aria-valuenow')).toBe('220')
        await separator.trigger('keydown', { key: 'End' })
        await separator.trigger('keydown', { key: 'ArrowRight' })
        expect(separator.attributes('aria-valuenow')).toBe('480')
        expect(separator.attributes('aria-valuetext')).toBe('480 Pixel')
        expect(window.localStorage.getItem('materials-v2-category-width.11')).toBe('480')
        await separator.trigger('dblclick')
        expect(separator.attributes('aria-valuenow')).toBe('250')
        expect(window.localStorage.getItem('materials-v2-category-width.11')).toBe('250')
        wrapper.unmount()
    })

    it('keeps the content usable in a narrower workspace without overwriting the preferred width', async () => {
        window.localStorage.setItem('materials-v2-category-width.11', '480')
        const wrapper = shallowMount(MaterialsV2, { global: { renderStubDefaultSlot: true } })
        await flushPromises()
        const bounds = vi.spyOn(wrapper.get('.materials-v2-workspace').element, 'getBoundingClientRect')
            .mockReturnValue({ width: 760 } as DOMRect)

        window.dispatchEvent(new Event('resize'))
        await flushPromises()
        expect(wrapper.get('[role="separator"]').attributes('aria-valuenow')).toBe('228')
        expect(window.localStorage.getItem('materials-v2-category-width.11')).toBe('480')
        bounds.mockReturnValue({ width: 1200 } as DOMRect)
        window.dispatchEvent(new Event('resize'))
        await flushPromises()
        expect(wrapper.get('[role="separator"]').attributes('aria-valuenow')).toBe('480')
        wrapper.unmount()
    })

    it('isolates preferences and cancels a drag when the signed-in user changes', async () => {
        window.localStorage.setItem('materials-v2-category-width.11', '330')
        window.localStorage.setItem('materials-v2-category-width.12', '290')
        const wrapper = shallowMount(MaterialsV2, { global: { renderStubDefaultSlot: true } })
        await flushPromises()
        const separator = wrapper.get('[role="separator"]')
        expect(separator.attributes('aria-valuenow')).toBe('330')

        await separator.trigger('pointerdown', { button: 0, pointerId: 1, clientX: 300 })
        await separator.trigger('pointermove', { pointerId: 1, clientX: 390 })
        adminConfig.user.id = 12
        await separator.trigger('pointerup', { pointerId: 1 })
        expect(separator.attributes('aria-valuenow')).toBe('290')
        expect(window.localStorage.getItem('materials-v2-category-width.11')).toBe('330')
        expect(window.localStorage.getItem('materials-v2-category-width.12')).toBe('290')

        adminConfig.user.id = null
        await separator.trigger('keydown', { key: 'ArrowRight' })
        expect(separator.attributes('aria-valuenow')).toBe('260')
        expect(window.localStorage.length).toBe(2)
        adminConfig.user.id = 13
        await flushPromises()
        expect(separator.attributes('aria-valuenow')).toBe('250')
        adminConfig.user.id = 11
        await flushPromises()
        expect(separator.attributes('aria-valuenow')).toBe('330')
        wrapper.unmount()
    })

    it.each(['NaN', 'Infinity', '0', '1000'])('ignores invalid stored category width %s', async (width) => {
        window.localStorage.setItem('materials-v2-category-width.11', width)
        const wrapper = shallowMount(MaterialsV2, { global: { renderStubDefaultSlot: true } })
        await flushPromises()

        expect(wrapper.get('[role="separator"]').attributes('aria-valuenow')).toBe('250')
        wrapper.unmount()
    })

    it('keeps resizing usable when browser storage is unavailable', async () => {
        const storagePrototype = Object.getPrototypeOf(window.localStorage)
        vi.spyOn(storagePrototype, 'getItem').mockImplementation(() => { throw new Error('Storage blocked') })
        vi.spyOn(storagePrototype, 'setItem').mockImplementation(() => { throw new Error('Storage blocked') })
        const wrapper = shallowMount(MaterialsV2, { global: { renderStubDefaultSlot: true } })
        await flushPromises()

        await wrapper.get('[role="separator"]').trigger('keydown', { key: 'ArrowRight' })
        expect(wrapper.get('[role="separator"]').attributes('aria-valuenow')).toBe('260')
        wrapper.unmount()
    })

    it('releases pointer capture on cancellation and ignores subsequent pointer moves', async () => {
        const wrapper = shallowMount(MaterialsV2, { global: { renderStubDefaultSlot: true } })
        await flushPromises()
        const separator = wrapper.get('[role="separator"]')
        const setPointerCapture = vi.fn()
        const releasePointerCapture = vi.fn()
        Object.assign(separator.element, {
            setPointerCapture,
            hasPointerCapture: () => true,
            releasePointerCapture,
        })

        await separator.trigger('pointerdown', { button: 2, pointerId: 1, clientX: 300 })
        expect(setPointerCapture).not.toHaveBeenCalled()
        await separator.trigger('pointerdown', { button: 0, pointerId: 1, clientX: 300 })
        await separator.trigger('pointermove', { pointerId: 1, clientX: 350 })
        await separator.trigger('pointercancel', { pointerId: 1 })
        expect(setPointerCapture).toHaveBeenCalledWith(1)
        expect(releasePointerCapture).toHaveBeenCalledWith(1)
        await separator.trigger('pointermove', { pointerId: 1, clientX: 400 })
        expect(separator.attributes('aria-valuenow')).toBe('300')
        expect(window.localStorage.getItem('materials-v2-category-width.11')).toBe('300')
        wrapper.unmount()
    })

    it('responds to workspace size changes and disconnects its observer on unmount', async () => {
        let resizeWorkspace = () => {}
        const observe = vi.fn()
        const disconnect = vi.fn()
        vi.stubGlobal('ResizeObserver', class {
            readonly callback: () => void
            constructor(callback: () => void) {
                this.callback = callback
            }
            observe(element: Element) {
                observe(element)
                if (element.classList.contains('materials-v2-workspace')) {
                    resizeWorkspace = this.callback
                }
            }
            disconnect = disconnect
        })
        const wrapper = shallowMount(MaterialsV2, { global: { renderStubDefaultSlot: true } })
        await flushPromises()
        const workspace = wrapper.get('.materials-v2-workspace')
        vi.spyOn(workspace.element, 'getBoundingClientRect').mockReturnValue({ width: 400 } as DOMRect)

        resizeWorkspace()
        await flushPromises()
        expect(observe).toHaveBeenCalledWith(workspace.element)
        expect(wrapper.get('[role="separator"]').attributes('aria-valuenow')).toBe('194')
        await wrapper.get('[role="separator"]').trigger('keydown', { key: 'ArrowRight' })
        expect(window.localStorage.getItem('materials-v2-category-width.11')).toBe('220')
        wrapper.unmount()
        expect(disconnect).toHaveBeenCalled()
    })

    it.each(['super_admin', 'admin', 'materials_admin', 'materials_moderator'])('offers the right-hand Admin menu for %s', async (role) => {
        adminRoles.push(role)
        delete routeQuery.view
        const wrapper = shallowMount(MaterialsV2, { global: { renderStubDefaultSlot: true } })
        await flushPromises()

        await wrapper.get('.materials-v2-admin-button').trigger('click')
        expect(routerReplace).toHaveBeenCalledWith({ query: { section: 'admin', panel: 'material_settings' } })
        wrapper.unmount()
    })

    it.each(['teacher', 'user'])('keeps administration hidden for %s even through a direct URL', async (role) => {
        adminRoles.push(role)
        delete routeQuery.view
        Object.assign(routeQuery, { section: 'admin', panel: 'material_groups' })
        const wrapper = shallowMount(MaterialsV2, { global: { renderStubDefaultSlot: true } })
        await flushPromises()

        expect(wrapper.find('.materials-v2-admin-button').exists()).toBe(false)
        expect(wrapper.find('.materials-v2-administration').exists()).toBe(false)
        expect(routerReplace).toHaveBeenCalledWith({ query: {} })
        wrapper.unmount()
    })

    it.each(['material_settings', 'material_groups'])('restores the moved %s panel and can return to the material list', async (panel) => {
        adminRoles.push('admin')
        Object.assign(routeQuery, { section: 'admin', panel })
        const wrapper = shallowMount(MaterialsV2, {
            global: {
                renderStubDefaultSlot: true,
                stubs: {
                    MaterialsSettingsView: { template: '<div class="settings-content-stub" />' },
                    Groups: { name: 'Groups', props: ['embedded', 'embeddedFilter'], template: '<div class="groups-content-stub" />' },
                },
            },
        })
        await flushPromises()

        expect(wrapper.get('.materials-v2-admin-button').attributes('aria-pressed')).toBe('true')
        expect(wrapper.find('.materials-v2-workspace').exists()).toBe(false)
        expect(wrapper.findAll('.materials-v2-admin-panel-button').map((button) => button.text())).toEqual(['Einstellungen', 'Materialgruppen'])
        expect(wrapper.find('.settings-content-stub').exists()).toBe(panel === 'material_settings')
        expect(wrapper.find('.groups-content-stub').exists()).toBe(panel === 'material_groups')
        if (panel === 'material_groups') {
            expect(wrapper.findComponent({ name: 'Groups' }).props()).toMatchObject({ embedded: true, embeddedFilter: 'materials' })
        }

        await wrapper.findAll('.materials-v2-system-tab')[0].trigger('click')
        expect(routerReplace).toHaveBeenCalledWith({ query: { areas: 'all' } })
        wrapper.unmount()
    })

    it.each([true, false])('opens the Cloudways panel only with the local capability (%s)', async (available) => {
        adminRoles.push('super_admin')
        delete routeQuery.view
        adminConfig.capabilities.materials_v2_cloud_copy = available
        Object.assign(routeQuery, { section: 'admin', panel: 'cloud_copy' })
        const wrapper = shallowMount(MaterialsV2, {
            global: {
                renderStubDefaultSlot: true,
                stubs: { MaterialCloudCopy: { template: '<div class="cloud-copy-content" />' } },
            },
        })
        await flushPromises()

        expect(wrapper.text().includes('Von Cloudways übernehmen')).toBe(available)
        expect(wrapper.find('.cloud-copy-content').exists()).toBe(available)
        expect(wrapper.get('nav[aria-label="Materialien Administration"]').text()).not.toContain('2026/2027')
        if (!available) expect(routerReplace).toHaveBeenCalledWith({ query: { section: 'admin', panel: 'material_settings' } })
        wrapper.unmount()
    })

    it('loads the independent materials v2 endpoint on mount', async () => {
        const wrapper = shallowMount(MaterialsV2, {
            global: {
                renderStubDefaultSlot: true,
                stubs: {
                    'v-alert': true,
                    'v-btn': true,
                    'v-btn-toggle': true,
                    'v-card': true,
                    'v-card-actions': true,
                    'v-card-text': true,
                    'v-card-title': true,
                    'v-chip': true,
                    'v-col': true,
                    'v-combobox': true,
                    'v-container': true,
                    'v-dialog': true,
                    'v-divider': true,
                    'v-file-input': true,
                    'v-icon': true,
                    'v-list': true,
                    'v-list-item': true,
                    'v-list-item-title': true,
                    'v-menu': true,
                    'v-pagination': true,
                    'v-row': true,
                    'v-sheet': true,
                    'v-skeleton-loader': true,
                    'v-spacer': true,
                    'v-text-field': true,
                    'v-textarea': true,
                },
            },
        })

        await flushPromises()

        expect(axios.get).toHaveBeenCalledWith('/api/admin/materials-v2/items', {
            params: {
                search: undefined,
                category: undefined,
                system_category: 'Termine',
                reminder_kind: 'appointment',
                page: 1,
                per_page: 18,
            },
        })
        expect(axios.get).toHaveBeenCalledWith('/api/admin/materials-v2/config')
        expect(wrapper.find('.materials-v2-title').text()).toBe('Materialien')
        expect(wrapper.find('.materials-v2-school-name').text()).toBe('Christian-Doppler-Gymnasium Salzburg')
        expect(wrapper.find('.materials-v2-school-logo').attributes('src')).toBe('/storage/images/logos/cdgym.svg')
        expect(wrapper.find('.materials-v2-header-search').attributes('placeholder')).toBe(
            'Was suchst du? Wortteile und kleine Tippfehler sind erlaubt …',
        )
        expect(wrapper.find('.materials-v2-reminder-header-button').exists()).toBe(false)
        expect(wrapper.text()).toContain('Photosynthese')
        expect(wrapper.text()).toContain('Biologie')
    })

    it('keeps the latest search response and resets scoped state on unmount', async () => {
        vi.useFakeTimers()
        const initialResponse = deferredResponse()
        const searchResponse = deferredResponse()
        const itemResponses = [initialResponse.promise, searchResponse.promise]
        vi.mocked(axios.get).mockImplementation(async (url, config) => {
            if (url === '/api/admin/materials-v2/config') {
                return {
                    data: {
                        categories: ['Biologie'],
                        category_details: [{ name: 'Biologie', items_count: 1 }],
                    },
                }
            }

            return config?.params?.reminder_kind === 'todo' ? { data: { data: [] } } : await itemResponses.shift()
        })
        const wrapper = shallowMount(MaterialsV2, {
            global: {
                renderStubDefaultSlot: true,
                stubs: {
                    'v-alert': true,
                    'v-btn': true,
                    'v-btn-toggle': true,
                    'v-card': true,
                    'v-card-actions': true,
                    'v-card-text': true,
                    'v-card-title': true,
                    'v-chip': true,
                    'v-col': true,
                    'v-combobox': true,
                    'v-container': true,
                    'v-dialog': true,
                    'v-divider': true,
                    'v-file-input': true,
                    'v-icon': true,
                    'v-list': true,
                    'v-list-item': true,
                    'v-list-item-title': true,
                    'v-menu': true,
                    'v-pagination': true,
                    'v-row': true,
                    'v-sheet': true,
                    'v-skeleton-loader': true,
                    'v-spacer': true,
                    'v-text-field': true,
                    'v-textarea': true,
                },
            },
        })
        const component = wrapper.vm as any

        component.search = 'neu'
        await wrapper.vm.$nextTick()
        await vi.advanceTimersByTimeAsync(350)

        searchResponse.resolve({
            data: {
                data: [{ id: 2, title: 'Neues Ergebnis', processing_status: 'ready', attachments: [] }],
                meta: { total: 1, current_page: 1, last_page: 1 },
            },
        })
        await flushPromises()
        expect(component.items.map((item) => item.title)).toEqual(['Neues Ergebnis'])

        initialResponse.resolve({
            data: {
                data: [{ id: 1, title: 'Altes Ergebnis', processing_status: 'ready', attachments: [] }],
                meta: { total: 1, current_page: 1, last_page: 1 },
            },
        })
        await flushPromises()
        expect(component.items.map((item) => item.title)).toEqual(['Neues Ergebnis'])

        const materialsStore = useMaterialsV2Store()
        wrapper.unmount()

        expect(materialsStore.items).toEqual([])
        expect(materialsStore.categoryDetails).toEqual([])
        expect(materialsStore.loadError).toBe('')
    })

    it('shows the screenshot file count and opens the preview from the detail dialog', async () => {
        const wrapper = shallowMount(MaterialsV2, {
            global: {
                renderStubDefaultSlot: true,
                stubs: {
                    'v-alert': true,
                    'v-btn': true,
                    'v-btn-toggle': true,
                    'v-card': true,
                    'v-card-actions': true,
                    'v-card-text': true,
                    'v-card-title': true,
                    'v-chip': true,
                    'v-col': true,
                    'v-combobox': true,
                    'v-container': true,
                    'v-dialog': true,
                    'v-divider': true,
                    'v-file-input': true,
                    'v-icon': true,
                    'v-list': true,
                    'v-list-item': true,
                    'v-list-item-title': true,
                    'v-menu': true,
                    'v-pagination': true,
                    'v-row': true,
                    'v-sheet': true,
                    'v-skeleton-loader': true,
                    'v-spacer': true,
                    'v-text-field': true,
                    'v-textarea': true,
                },
            },
        })
        await flushPromises()

        const component = wrapper.vm as any
        component.items[0] = {
            ...component.items[0],
            title: 'Tafelbild',
            category: 'Screenshots',
            attachments: [
                {
                    id: 42,
                    original_name: 'tafelbild.png',
                    mime_type: 'image/png',
                    preview_url: '/api/admin/materials-v2/attachments/42/preview',
                    download_url: '/api/admin/materials-v2/attachments/42/download',
                },
            ],
        }
        await wrapper.vm.$nextTick()

        const card = wrapper.get('.materials-v2-card--screenshot')
        expect(card.get('.materials-v2-file-summary').text()).toMatch(/1\s+Datei/)
        expect(card.find('img').exists()).toBe(false)
        expect(card.find('[title="Vorschau"]').exists()).toBe(false)
        expect(card.find('[title="Herunterladen"]').exists()).toBe(false)

        await card.trigger('click')
        const details = wrapper.get('.materials-v2-edit-attachments')
        expect(details.get('[title="Herunterladen"]').attributes('href')).toBe('/api/admin/materials-v2/attachments/42/download')
        await details.get('[title="Vorschau"]').trigger('click')

        expect(component.previewDialog.attachment.id).toBe(42)
        expect(component.previewDialog.open).toBe(true)
    })

    it('gives each system material a recognizable overview treatment', async () => {
        routeQuery.areas = 'all'
        const wrapper = shallowMount(MaterialsV2, {
            global: {
                renderStubDefaultSlot: true,
                stubs: {
                    'v-alert': true,
                    'v-btn': true,
                    'v-btn-toggle': true,
                    'v-card': true,
                    'v-card-actions': true,
                    'v-card-text': true,
                    'v-card-title': true,
                    'v-chip': true,
                    'v-col': true,
                    'v-combobox': true,
                    'v-container': true,
                    'v-dialog': true,
                    'v-divider': true,
                    'v-file-input': true,
                    'v-icon': true,
                    'v-list': true,
                    'v-list-item': true,
                    'v-list-item-title': true,
                    'v-menu': true,
                    'v-pagination': true,
                    'v-row': true,
                    'v-sheet': true,
                    'v-skeleton-loader': true,
                    'v-spacer': true,
                    'v-text-field': true,
                    'v-textarea': true,
                },
            },
        })
        await flushPromises()

        const component = wrapper.vm as any
        component.items = [
            {
                id: 11,
                title: 'Elternbrief',
                category: 'Dateien',
                processing_status: 'ready',
                user_keywords: [],
                automatic_tag_suggestions: [],
                attachments: [{
                    id: 111,
                    original_name: 'elternbrief.pdf',
                    mime_type: 'application/pdf',
                    size_bytes: 2048,
                    preview_url: '/preview/111',
                    download_url: '/download/111',
                }],
            },
            {
                id: 12,
                title: 'Konferenz',
                category: 'Termine',
                reminder_date: '2026-09-15',
                reminder_time: '14:30',
                attachments: [],
            },
            {
                id: 13,
                title: 'Schulwebsite',
                category: 'Links',
                link_url: 'https://schooltool.at/hilfe',
                description: 'Erste Notizzeile\nZweite Notizzeile',
                attachments: [],
            },
            {
                id: 14,
                title: 'Idee',
                category: 'Notizen',
                description: 'Arbeitsauftrag vereinfachen',
                attachments: [],
            },
            {
                id: 15,
                title: 'Zweite Datei',
                system_category: 'dateien',
                custom_category: 'Mathematik',
                user_keywords: ['Lichtreaktion'],
                attachments: [],
            },
        ]
        await wrapper.vm.$nextTick()

        expect(wrapper.findAll('.materials-v2-area-column').map((area) => area.attributes('aria-label'))).toEqual([
            'Dateien', 'Kalender', 'Links', 'Notizen',
        ])
        const files = wrapper.get('.materials-v2-area-column[aria-label="Dateien"]')
        expect(files.findAll('.materials-v2-card-title').map((title) => title.text())).toEqual(['Elternbrief', 'Zweite Datei'])
        expect(files.get('.materials-v2-card-category').text()).toBe('Mathematik')
        expect(files.get('.materials-v2-file-summary').text()).toMatch(/1\s+Datei/)
        expect(files.get('.materials-v2-file-summary v-icon-stub').attributes('icon')).toBe('mdi-folder-outline')
        expect(files.findAll('.materials-v2-file-summary')).toHaveLength(1)
        expect(wrapper.get('.materials-v2-card--note').text()).toContain('Arbeitsauftrag vereinfachen')
        expect(wrapper.get('.materials-v2-card--link').text()).toContain('Zweite Notizzeile')

        const appointment = wrapper.get('.materials-v2-card--reminder')
        expect(appointment.get('time[datetime="2026-09-15"]').text()).toContain('September')
        expect(appointment.text()).toContain('14:30 Uhr')

        expect(wrapper.find('.materials-v2-card--link').exists()).toBe(true)
        expect(wrapper.get('.materials-v2-link-target').text()).toBe('Link öffnen')
        expect(wrapper.get('.materials-v2-link-target').attributes('href')).toBe('https://schooltool.at/hilfe')

        expect(wrapper.find('.materials-v2-card--note').exists()).toBe(true)
        expect(wrapper.find('.materials-v2-note-sheet').text()).toContain('Arbeitsauftrag vereinfachen')
    })

    it('restores category selections from the URL and writes every selection back to it', async () => {
        routeQuery.category = 'Biologie'
        routeQuery.view = 'compact'

        const wrapper = shallowMount(MaterialsV2, {
            global: {
                renderStubDefaultSlot: true,
                stubs: {
                    'v-alert': true,
                    'v-btn': true,
                    'v-btn-toggle': true,
                    'v-card': true,
                    'v-card-actions': true,
                    'v-card-text': true,
                    'v-card-title': true,
                    'v-chip': true,
                    'v-col': true,
                    'v-combobox': true,
                    'v-container': true,
                    'v-dialog': true,
                    'v-divider': true,
                    'v-file-input': true,
                    'v-icon': true,
                    'v-list': true,
                    'v-list-item': true,
                    'v-list-item-title': true,
                    'v-menu': true,
                    'v-pagination': true,
                    'v-row': true,
                    'v-sheet': true,
                    'v-skeleton-loader': true,
                    'v-spacer': true,
                    'v-text-field': true,
                    'v-textarea': true,
                },
            },
        })
        await flushPromises()

        const component = wrapper.vm as any

        expect(component.selectedCategory).toBe('Biologie')
        expect(axios.get).toHaveBeenCalledWith('/api/admin/materials-v2/items', {
            params: {
                search: undefined,
                category: undefined,
                custom_category: 'Biologie',
                page: 1,
                per_page: 18,
            },
        })

        vi.mocked(routerReplace).mockClear()

        const expectedQueries = {
            Termine: { category: 'Termine', view: 'calendar', calendar: 'week', date: expect.stringMatching(/^\d{4}-\d{2}-\d{2}$/) },
            Screenshots: { category: 'Screenshots' },
            Links: { category: 'Links' },
            Videos: { category: 'Videos' },
            Dateien: { category: 'Dateien' },
            Notizen: { category: 'Notizen' },
            Mathematik: { category: 'Mathematik' },
        }

        for (const [category, query] of Object.entries(expectedQueries)) {
            component.selectCategory(category)
            await wrapper.vm.$nextTick()

            expect(routerReplace).toHaveBeenLastCalledWith({
                query,
            })
        }

        component.selectCategory('__all_categories__')
        await wrapper.vm.$nextTick()

        expect(routerReplace).toHaveBeenLastCalledWith({
            query: { areas: 'all' },
        })
    })

    it('shows reminder month and week calendars and keeps their selection in the URL', async () => {
        vi.useFakeTimers({ toFake: ['Date'] })
        vi.setSystemTime(new Date('2026-09-15T10:00:00Z'))
        routeQuery.category = 'Termine'
        routeQuery.view = 'calendar'
        routeQuery.calendar = 'week'
        routeQuery.date = '2026-09-15'
        vi.mocked(axios.get).mockImplementation(async (url, requestConfig) => {
            if (url === '/api/admin/teaching/personal-timetable') {
                const courseDate = { id: 5, date: '2026-09-15', hours: [1, 2], cancelled_hours: [2] }
                return { data: { data: [
                    {
                        school_id: 1,
                        school_name: 'Erste Schule',
                        hours: [{ hour: 1, from: '07:45:00', until: '08:35:00' }],
                        courses: [{ id: 21, title: 'Informatik', course_dates: [courseDate] }],
                    },
                    {
                        school_id: 2,
                        school_name: 'Zweite Schule',
                        hours: [{ hour: 1, from: '07:30:00', until: '08:20:00' }],
                        courses: [{ id: 22, title: 'Medien', course_dates: [{ ...courseDate, id: 6 }] }],
                    },
                ] } }
            }
            if (url === '/api/admin/materials-v2/config') {
                return {
                    data: {
                        categories: ['Termine'],
                        category_details: [{ name: 'Termine', items_count: 1 }],
                    },
                }
            }

            if (requestConfig?.params?.reminder_kind === 'todo') {
                return { data: { data: [], meta: { total: 0, current_page: 1, last_page: 1 } } }
            }

            return {
                data: {
                    data: [
                        {
                            id: 7,
                            title: 'Elternabend',
                            category: 'Termine',
                            description: 'Im Festsaal',
                            reminder_date: '2026-09-15',
                            reminder_time: '18:30',
                            user_keywords: [],
                            automatic_tag_suggestions: [],
                            attachments: [],
                            processing_status: 'ready',
                        },
                    ],
                    meta: {
                        total: 1,
                        current_page: 1,
                        last_page: 1,
                    },
                },
            }
        })

        const wrapper = shallowMount(MaterialsV2, {
            global: {
                renderStubDefaultSlot: true,
                stubs: {
                    'v-alert': true,
                    'v-btn': true,
                    'v-btn-toggle': true,
                    'v-card': true,
                    'v-card-actions': true,
                    'v-card-text': true,
                    'v-card-title': true,
                    'v-chip': true,
                    'v-col': true,
                    'v-combobox': true,
                    'v-container': true,
                    'v-dialog': true,
                    'v-divider': true,
                    'v-file-input': true,
                    'v-icon': true,
                    'v-list': true,
                    'v-list-item': true,
                    'v-list-item-title': true,
                    'v-menu': true,
                    'v-pagination': true,
                    'v-row': true,
                    'v-sheet': true,
                    'v-skeleton-loader': true,
                    'v-spacer': true,
                    'v-text-field': true,
                    'v-textarea': true,
                },
            },
        })
        await flushPromises()

        const component = wrapper.vm as any

        expect(component.reminderDisplayMode).toBe('calendar')
        expect(component.calendarDisplayMode).toBe('week')
        expect(component.reminderViewSelection).toBe('week')
        expect(wrapper.find('.materials-v2-calendar-previous').attributes('title')).toBe('Vorherige Woche')
        expect(wrapper.find('.materials-v2-calendar-today').attributes('title')).toBe('Heute')
        expect(wrapper.find('.materials-v2-calendar-next').attributes('title')).toBe('Nächste Woche')
        expect(wrapper.findAll('.materials-v2-calendar-toolbar v-btn-stub')).toHaveLength(3)
        expect(wrapper.get('.materials-v2-calendar-week-number').text()).toBe('Kalenderwoche 38')
        expect(wrapper.findAll('.materials-v2-reminder-display-toggle')).toHaveLength(1)
        expect(wrapper.find('.materials-v2-calendar-display-toggle').exists()).toBe(false)
        expect(wrapper.find('.materials-v2-reminder-display-toggle').text()).toContain('Aktuell')
        expect(wrapper.find('[aria-label="Darstellungsgröße der Materialien"]').exists()).toBe(false)
        expect(wrapper.find('.materials-v2-reminder-display-toggle').text()).toContain('Monat')
        expect(wrapper.find('.materials-v2-reminder-display-toggle').text()).toContain('Woche')
        expect(component.calendarDays).toHaveLength(7)
        expect(wrapper.find('.materials-v2-calendar-grid--week').exists()).toBe(true)
        const week = wrapper.get('.materials-v2-reminders-split')
        expect(week.find('[aria-label="To-dos"]').exists()).toBe(true)
        expect(week.find('.materials-v2-calendar-weekdays').exists()).toBe(false)
        expect(week.get('.materials-v2-calendar-grid--week').text()).not.toContain('Keine Termine')
        expect(wrapper.findAll('.materials-v2-calendar-day')).toHaveLength(7)
        expect(wrapper.find('.materials-v2-calendar-event').text()).toContain('Elternabend')
        const timetable = wrapper.get('.materials-v2-timetable-toggle input')
        vi.mocked(axios.put).mockResolvedValueOnce({ data: { show_timetable: true } })
        expect(wrapper.findAll('.materials-v2-calendar-lesson')).toHaveLength(0)
        await timetable.setValue(true)
        await flushPromises()
        const lessons = wrapper.findAll('.materials-v2-calendar-lesson')
        expect(lessons).toHaveLength(2)
        expect(lessons[0].findAll('span, strong').map((part) => part.text()))
            .toEqual(['07:30–08:20', 'Medien', 'Zweite Schule'])
        expect(lessons[1].findAll('span, strong').map((part) => part.text()))
            .toEqual(['07:45–08:35', 'Informatik', 'Erste Schule'])
        expect(axios.put).toHaveBeenLastCalledWith('/api/admin/materials-v2/timetable-preference', { view: 'week', show_timetable: true })
        expect(axios.get).toHaveBeenCalledWith('/api/admin/teaching/personal-timetable', {
            signal: expect.any(AbortSignal),
            params: { school_scope: 'all', from: '2026-09-14', until: '2026-09-20' },
        })
        vi.mocked(axios.put).mockResolvedValueOnce({ data: { show_timetable: false } })
        await timetable.setValue(false)
        await flushPromises()
        expect(axios.put).toHaveBeenLastCalledWith('/api/admin/materials-v2/timetable-preference', { view: 'week', show_timetable: false })
        expect(wrapper.find('.materials-v2-calendar-lesson').exists()).toBe(false)
        component.loading = true
        await wrapper.vm.$nextTick()

        expect(wrapper.find('.materials-v2-calendar-loading').text()).toContain('Termine werden geladen')
        expect(wrapper.find('.materials-v2-calendar-event').text()).toContain('Elternabend')

        component.loading = false
        await wrapper.vm.$nextTick()
        expect(axios.get).toHaveBeenCalledWith('/api/admin/materials-v2/items', {
            params: {
                search: undefined,
                category: undefined,
                system_category: 'Termine',
                reminder_kind: 'todo',
                page: 1,
                per_page: 18,
            },
        })
        expect(axios.get).toHaveBeenCalledWith('/api/admin/materials-v2/items', {
            params: {
                search: undefined,
                category: undefined,
                system_category: 'Termine',
                reminder_from: '2026-09-14',
                reminder_to: '2026-09-20',
                page: 1,
                per_page: 48,
            },
        })

        component.moveCalendar(1)
        await flushPromises()

        expect(component.calendarFocusDate).toBe('2026-09-22')
        expect(routerReplace).toHaveBeenLastCalledWith({
            query: {
                category: 'Termine',
                view: 'calendar',
                calendar: 'week',
                date: '2026-09-22',
            },
        })

        component.moveCalendar(-1)
        await flushPromises()

        expect(component.calendarFocusDate).toBe('2026-09-15')

        component.calendarFocusDate = '2026-08-03'
        await flushPromises()
        vi.mocked(routerReplace).mockClear()
        component.reminderViewSelection = 'month'
        await flushPromises()

        expect(component.reminderViewSelection).toBe('month')
        expect(component.calendarDays).toHaveLength(35)
        expect(wrapper.find('.materials-v2-calendar-grid--month').exists()).toBe(true)
        vi.mocked(axios.put).mockResolvedValueOnce({ data: { show_timetable: true } })
        await wrapper.get('.materials-v2-timetable-toggle input').setValue(true)
        await flushPromises()
        expect(axios.put).toHaveBeenLastCalledWith('/api/admin/materials-v2/timetable-preference', { view: 'month', show_timetable: true })
        const monthDay = wrapper.get('.materials-v2-calendar-day:has(time[datetime="2026-09-22"])')
        await monthDay.get('.materials-v2-calendar-add').trigger('click')
        expect(component.materialForm.reminderDate).toBe('2026-09-22')
        component.closeMaterialDialog()
        await wrapper.vm.$nextTick()
        expect(wrapper.find('[aria-label="To-dos"]').exists()).toBe(false)
        expect(wrapper.find('.materials-v2-calendar-previous').attributes('title')).toBe('Vorheriger Monat')
        expect(wrapper.find('.materials-v2-calendar-next').attributes('title')).toBe('Nächster Monat')
        expect(routerReplace).toHaveBeenLastCalledWith({
            query: {
                category: 'Termine',
                view: 'calendar',
                calendar: 'month',
                date: '2026-09-15',
            },
        })

        component.moveCalendar(1)
        await flushPromises()

        expect(component.calendarFocusDate).toBe('2026-10-15')

        vi.setSystemTime(new Date('2026-09-15T22:30:00Z'))
        component.showToday()
        await flushPromises()

        expect(component.calendarFocusDate).toBe('2026-09-16')

        component.reminderViewSelection = 'standard'
        await flushPromises()

        expect(component.reminderViewSelection).toBe('standard')
        expect(wrapper.find('.materials-v2-calendar').exists()).toBe(false)
        expect(wrapper.find('[aria-label="Darstellungsgröße der Materialien"]').exists()).toBe(false)
        expect(routerReplace).toHaveBeenLastCalledWith({
            query: {
                category: 'Termine',
                view: 'standard',
            },
        })

        component.reminderViewSelection = 'completed'
        await flushPromises()
        expect(component.reminderViewSelection).toBe('completed')
        expect(wrapper.find('[aria-label="To-dos"]').exists()).toBe(false)
        expect(routerReplace).toHaveBeenLastCalledWith({
            query: { category: 'Termine', view: 'standard', appointments: 'completed' },
        })
        expect(axios.get).toHaveBeenLastCalledWith('/api/admin/materials-v2/items', {
            params: {
                search: undefined,
                category: undefined,
                system_category: 'Termine',
                reminder_kind: 'completed_appointment',
                page: 1,
                per_page: 18,
            },
        })
    })

    it('opens the week by default when no reminder view was selected', async () => {
        vi.useFakeTimers({ toFake: ['Date'] })
        vi.setSystemTime(new Date('2026-09-15T10:00:00Z'))
        routeQuery.category = 'Termine'
        delete routeQuery.view

        const wrapper = shallowMount(MaterialsV2, {
            global: {
                renderStubDefaultSlot: true,
                stubs: {
                    'v-alert': true,
                    'v-btn': true,
                    'v-btn-toggle': true,
                    'v-card': true,
                    'v-card-actions': true,
                    'v-card-text': true,
                    'v-card-title': true,
                    'v-chip': true,
                    'v-col': true,
                    'v-combobox': true,
                    'v-container': true,
                    'v-dialog': true,
                    'v-divider': true,
                    'v-file-input': true,
                    'v-icon': true,
                    'v-list': true,
                    'v-list-item': true,
                    'v-list-item-title': true,
                    'v-menu': true,
                    'v-pagination': true,
                    'v-row': true,
                    'v-sheet': true,
                    'v-skeleton-loader': true,
                    'v-spacer': true,
                    'v-text-field': true,
                    'v-textarea': true,
                },
            },
        })
        await flushPromises()

        const component = wrapper.vm as any

        expect(component.reminderDisplayMode).toBe('calendar')
        expect(component.calendarDisplayMode).toBe('week')
        expect(component.calendarFocusDate).toBe('2026-09-15')
        expect(component.reminderViewSelection).toBe('week')
        expect(wrapper.find('.materials-v2-calendar-grid--week').exists()).toBe(true)
    })

    it('opens the matching create dialog from each system category plus button', async () => {
        const wrapper = shallowMount(MaterialsV2, {
            global: {
                renderStubDefaultSlot: true,
                stubs: {
                    'v-alert': true,
                    'v-btn': {
                        template: '<button v-bind="$attrs" @click="$emit(\'click\', $event)"><slot /></button>',
                    },
                    'v-btn-toggle': true,
                    'v-card': true,
                    'v-card-actions': true,
                    'v-card-text': true,
                    'v-card-title': true,
                    'v-chip': true,
                    'v-col': true,
                    'v-combobox': true,
                    'v-container': true,
                    'v-dialog': true,
                    'v-divider': true,
                    'v-file-input': true,
                    'v-icon': true,
                    'v-list': true,
                    'v-list-item': true,
                    'v-list-item-title': true,
                    'v-menu': true,
                    'v-pagination': true,
                    'v-row': true,
                    'v-sheet': true,
                    'v-skeleton-loader': true,
                    'v-spacer': true,
                    'v-text-field': true,
                    'v-textarea': true,
                },
            },
        })
        await flushPromises()

        const createButtons = wrapper.findAll('.materials-v2-system-tab-create-button')
        const component = wrapper.vm as any

        expect(createButtons).toHaveLength(6)
        expect(createButtons.map((button) => button.attributes('title'))).toEqual([
            'Termin hinzufügen',
            'Screenshot hinzufügen',
            'Link hinzufügen',
            'Video hinzufügen',
            'Dateien hinzufügen',
            'Notiz hinzufügen',
        ])

        await createButtons[0].trigger('click')
        expect(component.materialForm.category).toBe('Termine')
        expect(component.materialDialog.open).toBe(true)

        component.materialDialog.open = false
        await createButtons[1].trigger('click')
        expect(component.materialForm.category).toBe('Screenshots')
        expect(component.materialForm.title).toBe('Screenshot')
        expect(component.materialDialog.open).toBe(true)

        component.materialDialog.open = false
        await createButtons[2].trigger('click')
        expect(component.materialForm.category).toBe('Links')
        expect(component.materialForm.title).toBe('Link')
        expect(component.materialDialog.open).toBe(true)

        component.materialDialog.open = false
        await createButtons[3].trigger('click')
        expect(component.materialForm.category).toBe('Videos')
        expect(component.materialDialogTitle).toBe('Video hinzufügen')
        expect(wrapper.find('.materials-v2-link-input').exists()).toBe(true)

        component.materialDialog.open = false
        await createButtons[4].trigger('click')
        expect(component.materialForm.category).toBe('Dateien')
        expect(component.materialForm.title).toBe('Dateien')
        expect(component.materialDialog.open).toBe(true)

        component.materialDialog.open = false
        await createButtons[5].trigger('click')
        expect(component.materialForm.category).toBe('Notizen')
        expect(component.materialForm.title).toBe('Notiz')
        expect(component.materialDialog.open).toBe(true)
    })

    it('uploads multiple files through the dedicated Dateien form', async () => {
        const wrapper = shallowMount(MaterialsV2, {
            global: {
                renderStubDefaultSlot: true,
                stubs: {
                    'v-alert': true,
                    'v-btn': true,
                    'v-btn-toggle': true,
                    'v-card': true,
                    'v-card-actions': true,
                    'v-card-text': true,
                    'v-card-title': true,
                    'v-chip': true,
                    'v-col': true,
                    'v-combobox': true,
                    'v-container': true,
                    'v-dialog': true,
                    'v-divider': true,
                    'v-file-input': true,
                    'v-icon': true,
                    'v-list': true,
                    'v-list-item': true,
                    'v-list-item-title': true,
                    'v-menu': true,
                    'v-pagination': true,
                    'v-row': true,
                    'v-sheet': true,
                    'v-skeleton-loader': true,
                    'v-spacer': true,
                    'v-text-field': true,
                    'v-textarea': true,
                },
            },
        })
        await flushPromises()

        const component = wrapper.vm as any
        component.openFileDialog()
        await wrapper.vm.$nextTick()

        expect(component.materialForm.category).toBe('Dateien')
        expect(component.materialForm.title).toBe('Dateien')
        expect(component.isFileForm).toBe(true)
        expect(component.materialDialogTitle).toBe('Dateien hinzufügen')
        expect(wrapper.find('.materials-v2-system-chooser').exists()).toBe(true)
        expect(wrapper.find('.materials-v2-cluster-chooser').exists()).toBe(true)
        expect(wrapper.find('.materials-v2-cluster-chooser').attributes()).toHaveProperty('always-filter')
        expect(component.clusterSearchFilter('Wochenplanung', 'Wochenplannung')).toBe(true)
        expect(component.clusterSearchFilter('Wochenplanung', 'Medien')).toBe(false)
        expect(wrapper.find('.materials-v2-file-input').attributes('label')).toBe('Dateien auswählen')
        expect(wrapper.find('.materials-v2-keywords-field').exists()).toBe(true)

        const worksheet = new File(['Bruchrechnen'], 'arbeitsblatt.txt', { type: 'text/plain' })
        const notes = new File(['# Planung'], 'planung.md', { type: 'text/markdown' })
        component.materialForm.attachments = [worksheet, notes]
        component.materialForm.clusterName = 'Wochenplanung'
        component.materialForm.keywords = 'Mathematik, Planung'
        vi.mocked(axios.post).mockResolvedValueOnce({
            data: {
                data: {
                    id: 11,
                    title: 'Dateien',
                    category: 'Dateien',
                },
            },
        })

        await component.saveMaterial()
        await flushPromises()

        const payload = vi.mocked(axios.post).mock.calls[0][1] as FormData

        expect(payload.get('system_category')).toBe('Dateien')
        expect(payload.get('cluster_name')).toBe('Wochenplanung')
        expect(payload.getAll('attachments[]')).toEqual([worksheet, notes])
        expect(payload.getAll('user_keywords[]')).toEqual(['Mathematik', 'Planung'])
        expect(component.selectedCategory).toBe('Dateien')
        expect(notify).toHaveBeenCalledWith({
            message: 'Dateien gespeichert.',
            type: 'success',
            timeout: 3200,
        })
    })

    it('creates an appointment from a weekday with its date prefilled', async () => {
        Object.assign(routeQuery, { category: 'Termine', view: 'calendar', calendar: 'week', date: '2026-09-14' })
        const wrapper = shallowMount(MaterialsV2, {
            global: {
                renderStubDefaultSlot: true,
                stubs: {
                    'v-alert': true,
                    'v-btn': true,
                    'v-btn-toggle': true,
                    'v-card': true,
                    'v-card-actions': true,
                    'v-card-text': true,
                    'v-card-title': true,
                    'v-chip': true,
                    'v-col': true,
                    'v-combobox': true,
                    'v-container': true,
                    'v-dialog': true,
                    'v-divider': true,
                    'v-file-input': true,
                    'v-icon': true,
                    'v-list': true,
                    'v-list-item': true,
                    'v-list-item-title': true,
                    'v-menu': true,
                    'v-pagination': true,
                    'v-row': true,
                    'v-sheet': true,
                    'v-skeleton-loader': true,
                    'v-spacer': true,
                    'v-text-field': true,
                    'v-textarea': true,
                },
            },
        })
        await flushPromises()

        const component = wrapper.vm as any

        expect(component.systemCategoryOptions).toContainEqual({ name: 'Termine', value: 'Termine' })

        expect(wrapper.findAll('.materials-v2-calendar-add')).toHaveLength(7)
        const tuesday = wrapper.get('.materials-v2-calendar-day:has(time[datetime="2026-09-15"])')
        await tuesday.get('.materials-v2-calendar-add').trigger('click')

        expect(component.materialDialog.open).toBe(true)
        expect(component.materialForm.category).toBe('Termine')
        expect(component.materialForm.reminderDate).toBe('2026-09-15')
        expect(component.isReminderForm).toBe(true)
        expect(wrapper.find('.materials-v2-category-chooser').exists()).toBe(true)
        expect(wrapper.find('.materials-v2-system-chooser').exists()).toBe(true)
        expect(wrapper.find('.materials-v2-reminder-fields').exists()).toBe(true)
        expect(wrapper.find('.materials-v2-keywords-field').exists()).toBe(false)
        expect(component.formatReminderDate('2026-09-15')).toContain('15.09.2026')

        component.materialForm.title = 'Elternabend'
        component.materialForm.reminderTime = '18:30'
        component.materialForm.reminderEndTime = '19:30'
        component.materialForm.description = 'Festsaal'
        vi.mocked(axios.post).mockResolvedValueOnce({
            data: {
                data: {
                    id: 2,
                    title: 'Elternabend',
                    category: 'Termine',
                    reminder_date: '2026-09-15',
                    reminder_time: '18:30',
                },
            },
        })

        await component.saveMaterial()
        await flushPromises()

        const payload = vi.mocked(axios.post).mock.calls[0][1] as FormData

        expect(payload.get('system_category')).toBe('Termine')
        expect(payload.get('reminder_date')).toBe('2026-09-15')
        expect(payload.get('reminder_time')).toBe('18:30')
        expect(payload.get('reminder_end_time')).toBe('19:30')
        expect(payload.getAll('user_keywords[]')).toEqual([])
        expect(payload.getAll('attachments[]')).toEqual([])
        expect(component.selectedCategory).toBe('Termine')
        expect(notify).toHaveBeenCalledWith({
            message: 'Termin gespeichert.',
            type: 'success',
            timeout: 3200,
        })
    })

    it('creates a screenshot from a pasted clipboard image', async () => {
        const wrapper = shallowMount(MaterialsV2, {
            global: {
                renderStubDefaultSlot: true,
                stubs: {
                    'v-alert': true,
                    'v-btn': true,
                    'v-btn-toggle': true,
                    'v-card': true,
                    'v-card-actions': true,
                    'v-card-text': true,
                    'v-card-title': true,
                    'v-chip': true,
                    'v-col': true,
                    'v-combobox': true,
                    'v-container': true,
                    'v-dialog': true,
                    'v-divider': true,
                    'v-file-input': true,
                    'v-icon': true,
                    'v-list': true,
                    'v-list-item': true,
                    'v-list-item-title': true,
                    'v-menu': true,
                    'v-pagination': true,
                    'v-row': true,
                    'v-sheet': true,
                    'v-skeleton-loader': true,
                    'v-spacer': true,
                    'v-text-field': true,
                    'v-textarea': true,
                },
            },
        })
        await flushPromises()

        const component = wrapper.vm as any
        component.openScreenshotDialog()
        await wrapper.vm.$nextTick()

        expect(component.materialForm.category).toBe('Screenshots')
        expect(component.materialForm.title).toBe('Screenshot')
        expect(component.isScreenshotForm).toBe(true)
        expect(wrapper.find('.materials-v2-category-chooser').exists()).toBe(true)
        expect(wrapper.find('.materials-v2-system-chooser').exists()).toBe(true)
        expect(wrapper.find('.materials-v2-screenshot-paste-zone').exists()).toBe(true)
        expect(wrapper.find('.materials-v2-keywords-field').exists()).toBe(false)

        const nonImagePreventDefault = vi.fn()
        component.handleScreenshotPaste({
            preventDefault: nonImagePreventDefault,
            clipboardData: {
                items: [{ kind: 'string', type: 'text/plain' }],
            },
        })
        expect(nonImagePreventDefault).not.toHaveBeenCalled()

        const image = new File(['png'], 'clipboard.png', { type: 'image/png' })
        const preventDefault = vi.fn()
        component.handleScreenshotPaste({
            preventDefault,
            clipboardData: {
                items: [{
                    kind: 'file',
                    type: 'image/png',
                    getAsFile: () => image,
                }],
            },
        })
        await wrapper.vm.$nextTick()

        expect(preventDefault).toHaveBeenCalledOnce()
        expect(component.materialForm.attachments).toEqual([image])
        expect(component.screenshotPreviewUrl).toBe('blob:screenshot-preview')
        expect(URL.createObjectURL).toHaveBeenCalledWith(image)

        vi.mocked(axios.post).mockResolvedValueOnce({
            data: {
                data: {
                    id: 3,
                    title: 'Screenshot',
                    category: 'Screenshots',
                },
            },
        })

        await component.saveMaterial()
        await flushPromises()

        const payload = vi.mocked(axios.post).mock.calls[0][1] as FormData

        expect(payload.get('system_category')).toBe('Screenshots')
        expect(payload.getAll('attachments[]')).toEqual([image])
        expect(payload.get('reminder_date')).toBeNull()
        expect(payload.getAll('user_keywords[]')).toEqual([])
        expect(component.selectedCategory).toBe('Screenshots')
        expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:screenshot-preview')
        expect(notify).toHaveBeenCalledWith({
            message: 'Screenshot gespeichert.',
            type: 'success',
            timeout: 3200,
        })
    })

    it('creates a clickable link from pasted clipboard text', async () => {
        const wrapper = shallowMount(MaterialsV2, {
            global: {
                renderStubDefaultSlot: true,
                stubs: {
                    'v-alert': true,
                    'v-btn': true,
                    'v-btn-toggle': true,
                    'v-card': true,
                    'v-card-actions': true,
                    'v-card-text': true,
                    'v-card-title': true,
                    'v-chip': true,
                    'v-col': true,
                    'v-combobox': true,
                    'v-container': true,
                    'v-dialog': true,
                    'v-divider': true,
                    'v-file-input': true,
                    'v-icon': true,
                    'v-list': true,
                    'v-list-item': true,
                    'v-list-item-title': true,
                    'v-menu': true,
                    'v-pagination': true,
                    'v-row': true,
                    'v-sheet': true,
                    'v-skeleton-loader': true,
                    'v-spacer': true,
                    'v-text-field': true,
                    'v-textarea': true,
                },
            },
        })
        await flushPromises()

        const component = wrapper.vm as any
        component.items = [{
            id: 9,
            title: 'Schooltool',
            category: 'Links',
            link_url: 'https://schooltool.at/admin/materials-v2',
            processing_status: 'ready',
            user_keywords: [],
            automatic_tag_suggestions: [],
            attachments: [],
        }]
        await wrapper.vm.$nextTick()

        const linkTarget = wrapper.find('.materials-v2-link-target')
        expect(linkTarget.attributes('href')).toBe('https://schooltool.at/admin/materials-v2')
        expect(linkTarget.attributes('target')).toBe('_blank')
        expect(linkTarget.attributes('rel')).toBe('noopener noreferrer')
        expect(linkTarget.get('v-icon-stub').attributes('icon')).toBe('mdi-open-in-new')

        component.openLinkDialog()
        await wrapper.vm.$nextTick()

        expect(component.materialForm.category).toBe('Links')
        expect(component.materialForm.title).toBe('Link')
        expect(component.isLinkForm).toBe(true)
        expect(wrapper.find('.materials-v2-category-chooser').exists()).toBe(true)
        expect(wrapper.find('.materials-v2-system-chooser').exists()).toBe(true)
        expect(wrapper.find('.materials-v2-link-paste-zone').exists()).toBe(true)
        expect(wrapper.find('.materials-v2-keywords-field').exists()).toBe(false)

        vi.mocked(axios.post).mockImplementation(async (url) => {
            if (url === '/api/admin/materials-v2/link-preview') {
                return {
                    data: {
                        data: {
                            reachable: true,
                            status: 'success',
                            url: 'https://schooltool.at/admin/materials-v2',
                            title: 'Schooltool Materialien',
                            message: 'Zieladresse erreichbar. Der Seitentitel wurde übernommen.',
                            http_status: 200,
                        },
                    },
                }
            }

            return {
                data: {
                    data: {
                        id: 9,
                        title: 'Schooltool Materialien',
                        category: 'Links',
                        link_url: 'https://schooltool.at/admin/materials-v2',
                    },
                },
            }
        })

        const invalidPreventDefault = vi.fn()
        component.handleLinkPaste({
            preventDefault: invalidPreventDefault,
            clipboardData: {
                getData: () => 'kein gültiger Link',
            },
        })
        expect(invalidPreventDefault).toHaveBeenCalledOnce()
        expect(component.formErrors.link_url).not.toEqual([])

        const preventDefault = vi.fn()
        await component.handleLinkPaste({
            preventDefault,
            clipboardData: {
                getData: () => 'schooltool.at/admin/materials-v2',
            },
        })
        await wrapper.vm.$nextTick()

        expect(preventDefault).toHaveBeenCalledOnce()
        expect(component.materialForm.linkUrl).toBe('https://schooltool.at/admin/materials-v2')
        expect(component.materialForm.title).toBe('Schooltool Materialien')
        expect(component.formErrors.link_url).toEqual([])
        expect(component.linkPreview.state).toBe('success')
        expect(component.linkPreview.checkedUrl).toBe('https://schooltool.at/admin/materials-v2')
        expect(wrapper.find('.materials-v2-link-status').exists()).toBe(true)

        await component.saveMaterial()
        await flushPromises()

        const saveCall = vi.mocked(axios.post).mock.calls
            .find(([url]) => url === '/api/admin/materials-v2/items')
        const payload = saveCall?.[1] as FormData

        expect(payload.get('system_category')).toBe('Links')
        expect(payload.get('link_url')).toBe('https://schooltool.at/admin/materials-v2')
        expect(payload.getAll('attachments[]')).toEqual([])
        expect(payload.getAll('user_keywords[]')).toEqual([])
        expect(component.selectedCategory).toBe('Links')
        expect(notify).toHaveBeenCalledWith({
            message: 'Link gespeichert.',
            type: 'success',
            timeout: 3200,
        })
    })

    it('warns about an unconfirmed target without overwriting a manual title', async () => {
        const wrapper = shallowMount(MaterialsV2, {
            global: {
                renderStubDefaultSlot: true,
                stubs: {
                    'v-alert': true,
                    'v-btn': true,
                    'v-btn-toggle': true,
                    'v-card': true,
                    'v-card-actions': true,
                    'v-card-text': true,
                    'v-card-title': true,
                    'v-chip': true,
                    'v-col': true,
                    'v-combobox': true,
                    'v-container': true,
                    'v-dialog': true,
                    'v-divider': true,
                    'v-file-input': true,
                    'v-icon': true,
                    'v-list': true,
                    'v-list-item': true,
                    'v-list-item-title': true,
                    'v-menu': true,
                    'v-pagination': true,
                    'v-row': true,
                    'v-sheet': true,
                    'v-skeleton-loader': true,
                    'v-spacer': true,
                    'v-text-field': true,
                    'v-textarea': true,
                },
            },
        })
        await flushPromises()

        const component = wrapper.vm as any
        component.openLinkDialog()
        component.materialForm.title = 'Mein eigener Titel'

        vi.mocked(axios.post).mockResolvedValueOnce({
            data: {
                data: {
                    reachable: false,
                    status: 'warning',
                    url: 'https://nicht-erreichbar.example',
                    title: null,
                    message: 'Die Zieladresse ist derzeit nicht erreichbar.',
                    http_status: null,
                },
            },
        })

        await component.setLinkUrl('https://nicht-erreichbar.example')
        await flushPromises()

        expect(component.linkPreview.state).toBe('warning')
        expect(component.linkPreview.message).toContain('nicht erreichbar')
        expect(component.materialForm.title).toBe('Mein eigener Titel')
        expect(wrapper.find('.materials-v2-link-status').exists()).toBe(true)
    })

    it('creates a short note without tag or attachment fields', async () => {
        const wrapper = shallowMount(MaterialsV2, {
            global: {
                renderStubDefaultSlot: true,
                stubs: {
                    'v-alert': true,
                    'v-btn': true,
                    'v-btn-toggle': true,
                    'v-card': true,
                    'v-card-actions': true,
                    'v-card-text': true,
                    'v-card-title': true,
                    'v-chip': true,
                    'v-col': true,
                    'v-combobox': true,
                    'v-container': true,
                    'v-dialog': true,
                    'v-divider': true,
                    'v-file-input': true,
                    'v-icon': true,
                    'v-list': true,
                    'v-list-item': true,
                    'v-list-item-title': true,
                    'v-menu': true,
                    'v-pagination': true,
                    'v-row': true,
                    'v-sheet': true,
                    'v-skeleton-loader': true,
                    'v-spacer': true,
                    'v-text-field': true,
                    'v-textarea': true,
                },
            },
        })
        await flushPromises()

        const component = wrapper.vm as any
        component.openNoteDialog()
        await wrapper.vm.$nextTick()

        expect(component.materialForm.category).toBe('Notizen')
        expect(component.materialForm.title).toBe('Notiz')
        expect(component.isNoteForm).toBe(true)
        expect(wrapper.find('.materials-v2-category-chooser').exists()).toBe(true)
        expect(wrapper.find('.materials-v2-system-chooser').exists()).toBe(true)
        expect(wrapper.find('.materials-v2-cluster-chooser').exists()).toBe(true)
        expect(wrapper.find('.materials-v2-note-body').attributes('label')).toBe('Notiz')
        expect(wrapper.find('.materials-v2-reminder-fields').exists()).toBe(false)
        expect(wrapper.find('.materials-v2-screenshot-input').exists()).toBe(false)
        expect(wrapper.find('.materials-v2-link-input').exists()).toBe(false)
        expect(wrapper.find('.materials-v2-keywords-field').exists()).toBe(false)
        expect(wrapper.find('.materials-v2-edit-attachments').exists()).toBe(false)

        component.materialForm.clusterName = 'Wochenplanung'
        component.materialForm.description = 'Arbeitsblätter für Montag kopieren.'
        vi.mocked(axios.post).mockResolvedValueOnce({
            data: {
                data: {
                    id: 10,
                    title: 'Notiz',
                    category: 'Notizen',
                    description: 'Arbeitsblätter für Montag kopieren.',
                },
            },
        })

        await component.saveMaterial()
        await flushPromises()

        const payload = vi.mocked(axios.post).mock.calls[0][1] as FormData

        expect(payload.get('title')).toBe('Notiz')
        expect(payload.get('system_category')).toBe('Notizen')
        expect(payload.get('cluster_name')).toBe('Wochenplanung')
        expect(payload.get('description')).toBe('Arbeitsblätter für Montag kopieren.')
        expect(payload.getAll('user_keywords[]')).toEqual([])
        expect(payload.getAll('attachments[]')).toEqual([])
        expect(component.selectedCategory).toBe('Notizen')
        expect(notify).toHaveBeenCalledWith({
            message: 'Notiz gespeichert.',
            type: 'success',
            timeout: 3200,
        })
    })

    it('shows a single card layout even when an old layout preference is present', async () => {
        routeQuery.category = 'Biologie'
        routeQuery.view = 'large'
        window.localStorage.setItem('materials-v2-display-mode', 'standard')
        const wrapper = shallowMount(MaterialsV2, { global: { renderStubDefaultSlot: true } })
        await flushPromises()

        const card = wrapper.get('.materials-v2-card')
        expect(card.attributes('aria-label')).toBe('Details zu Photosynthese öffnen')
        expect(card.attributes('tabindex')).toBe('0')
        expect(wrapper.find('[aria-label="Darstellungsgröße der Materialien"]').exists()).toBe(false)
        expect(card.get('.materials-v2-file-summary').text()).toMatch(/1\s+Datei/)
        expect(card.find('[title="Vorschau"]').exists()).toBe(false)

        await card.trigger('click')
        const component = wrapper.vm as any
        expect(component.materialDialog.open).toBe(true)
        expect(component.materialDialog.item.id).toBe(1)
        wrapper.unmount()
    })

    it('deletes an editable material after confirmation from its edit dialog', async () => {
        const wrapper = shallowMount(MaterialsV2, { global: { renderStubDefaultSlot: true } })
        await flushPromises()

        const card = wrapper.get('.materials-v2-card')
        expect(card.find('[aria-label="Weitere Aktionen"]').exists()).toBe(false)
        expect(wrapper.find('.materials-v2-material-delete').exists()).toBe(false)

        await card.trigger('click')
        await wrapper.get('.materials-v2-material-delete').trigger('click')
        expect(axios.delete).not.toHaveBeenCalled()

        vi.mocked(axios.delete).mockResolvedValueOnce({ status: 204 })
        vi.mocked(axios.get).mockResolvedValueOnce({ data: { data: [], meta: { total: 0, last_page: 1 } } })
        const confirmation = wrapper.get('.materials-v2-delete-confirmation')
        await confirmation.get('v-btn-stub[color="error"]').trigger('click')
        await flushPromises()

        expect(axios.delete).toHaveBeenCalledWith('/api/admin/materials-v2/items/1')
        expect((wrapper.vm as any).materialDialog.open).toBe(false)
        expect(wrapper.find('.materials-v2-card').exists()).toBe(false)
    })

    it('refreshes the sidebar count when opening a category after its materials changed elsewhere', async () => {
        let materialCount = 7
        vi.mocked(axios.get).mockImplementation(async (url) => ({
            data: url === '/api/admin/materials-v2/config'
                ? { category_details: [{ name: 'Abendschule', items_count: materialCount }] }
                : { data: [], meta: { total: materialCount, last_page: 1 } },
        }))
        const wrapper = shallowMount(MaterialsV2, {
            global: {
                renderStubDefaultSlot: true,
                stubs: { 'v-list-item': { template: '<div><slot /><slot name="append" /></div>' } },
            },
        })
        await flushPromises()
        const category = wrapper.get('.materials-v2-category-item')
        expect(category.get('.materials-v2-category-item-count').text()).toBe('7')

        materialCount = 4
        await category.trigger('click')
        await flushPromises()

        expect(category.get('.materials-v2-category-item-count').text()).toBe('4')
        expect(wrapper.text()).toMatch(/Abendschule\s*·\s*4 Materialien/)
        wrapper.unmount()
    })

    it('shows a category selection list and combines the selected category with the search', async () => {
        vi.useFakeTimers()

        const wrapper = shallowMount(MaterialsV2, {
            global: {
                renderStubDefaultSlot: true,
                stubs: {
                    'v-alert': true,
                    'v-btn': true,
                    'v-btn-toggle': true,
                    'v-card': true,
                    'v-card-actions': true,
                    'v-card-text': true,
                    'v-card-title': true,
                    'v-chip': true,
                    'v-col': true,
                    'v-combobox': true,
                    'v-container': true,
                    'v-dialog': true,
                    'v-divider': true,
                    'v-file-input': true,
                    'v-icon': true,
                    'v-list': true,
                    'v-list-item': true,
                    'v-list-item-title': true,
                    'v-menu': true,
                    'v-pagination': true,
                    'v-row': true,
                    'v-sheet': true,
                    'v-skeleton-loader': true,
                    'v-spacer': true,
                    'v-text-field': true,
                    'v-textarea': true,
                },
            },
        })
        await flushPromises()

        const systemTabs = wrapper.findAll('.materials-v2-system-tab')
        const categoryItems = wrapper.findAll('.materials-v2-category-item')
        expect(systemTabs).toHaveLength(7)
        expect(systemTabs[0].text()).toContain('Alle Bereiche')
        expect(systemTabs[1].text()).toContain('Kalender')
        expect(systemTabs[2].text()).toContain('Screenshots')
        expect(systemTabs[3].text()).toContain('Links')
        expect(systemTabs[4].text()).toContain('Videos')
        expect(systemTabs[5].text()).toContain('Dateien')
        expect(systemTabs[6].text()).toContain('Notizen')
        expect(categoryItems).toHaveLength(2)
        expect(categoryItems[0].text()).toContain('Biologie')
        expect(categoryItems[1].text()).toContain('Mathematik')

        vi.mocked(axios.get).mockClear()
        const component = wrapper.vm as any
        component.search = 'Zellen'
        await categoryItems[0].trigger('click')
        await flushPromises()

        expect(component.selectedCategory).toBe('Biologie')
        expect(axios.get).toHaveBeenCalledWith('/api/admin/materials-v2/items', {
            params: {
                search: 'Zellen',
                category: undefined,
                custom_category: 'Biologie',
                page: 1,
                per_page: 18,
            },
        })
    })

    it('opens the cluster navigation outside the area tabs and loads the assigned materials', async () => {
        const wrapper = shallowMount(MaterialsV2, {
            global: {
                renderStubDefaultSlot: true,
                stubs: {
                    'v-alert': true,
                    'v-btn': true,
                    'v-btn-toggle': true,
                    'v-card': true,
                    'v-card-actions': true,
                    'v-card-text': true,
                    'v-card-title': true,
                    'v-chip': true,
                    'v-col': true,
                    'v-combobox': true,
                    'v-container': true,
                    'v-dialog': true,
                    'v-divider': true,
                    'v-file-input': true,
                    'v-icon': true,
                    'v-list': true,
                    'v-list-item': true,
                    'v-list-item-title': true,
                    'v-menu': true,
                    'v-pagination': true,
                    'v-row': true,
                    'v-sheet': true,
                    'v-skeleton-loader': true,
                    'v-spacer': true,
                    'v-text-field': true,
                    'v-textarea': true,
                },
            },
        })
        await flushPromises()

        const component = wrapper.vm as any
        const areaNavigation = wrapper.get('nav[aria-label="Bereiche"]')
        const clusterButton = wrapper.get('header .materials-v2-cluster-navigation')

        expect(areaNavigation.text()).not.toContain('Cluster')
        expect(clusterButton.text()).toMatch(/^Cluster\s*1$/)

        vi.mocked(axios.get).mockClear()
        await clusterButton.trigger('click')
        await flushPromises()

        expect(component.isClusterView).toBe(true)
        expect(clusterButton.attributes('aria-current')).toBe('page')
        expect(component.selectedClusterId).toBe(3)
        expect(component.selectedCluster.name).toBe('Wochenplanung')
        expect(axios.get).toHaveBeenCalledWith('/api/admin/materials-v2/items', {
            params: {
                search: undefined,
                category: undefined,
                cluster_id: 3,
                page: 1,
                per_page: 18,
            },
        })
        expect(routerReplace).toHaveBeenCalledWith({
            query: {
                section: 'clusters',
                cluster: '3',
            },
        })

        await areaNavigation.findAll('.materials-v2-system-tab')[3].trigger('click')
        await flushPromises()

        expect(clusterButton.attributes('aria-current')).toBeUndefined()
        expect(routerReplace).toHaveBeenLastCalledWith({ query: { category: 'Links' } })
        wrapper.unmount()
    })

    it('restores a cluster directly from its saved link', async () => {
        routeQuery.section = 'clusters'
        routeQuery.cluster = '3'
        const wrapper = shallowMount(MaterialsV2, { global: { renderStubDefaultSlot: true } })
        await flushPromises()

        expect(wrapper.get('header .materials-v2-cluster-navigation').attributes('aria-current')).toBe('page')
        expect(wrapper.get('[aria-label="Materialien nach Cluster filtern"]').text()).toContain('Wochenplanung')
        expect(axios.get).toHaveBeenCalledWith('/api/admin/materials-v2/items', {
            params: { search: undefined, category: undefined, cluster_id: 3, page: 1, per_page: 18 },
        })
        wrapper.unmount()
    })

    it('toggles areas on a single click and selects only one area on a double click', async () => {
        const wrapper = shallowMount(MaterialsV2, { global: { renderStubDefaultSlot: true } })
        await flushPromises()
        const areaButtons = wrapper.findAll('.materials-v2-system-tab')
        const all = areaButtons[0]
        const reminders = areaButtons[1]
        const videos = areaButtons[4]
        expect(reminders.attributes('aria-pressed')).toBe('true')
        expect(videos.attributes('aria-pressed')).toBe('false')
        for (const reminder_kind of ['appointment', 'todo']) {
            expect(axios.get).toHaveBeenCalledWith('/api/admin/materials-v2/items', {
                params: { search: undefined, category: undefined, system_category: 'Termine', reminder_kind, page: 1, per_page: 18 },
            })
        }

        await videos.trigger('click', { detail: 1 })
        await flushPromises()

        expect(reminders.attributes('aria-pressed')).toBe('true')
        expect(videos.attributes('aria-pressed')).toBe('true')
        expect(routerReplace).toHaveBeenLastCalledWith({ query: { areas: 'Termine,Videos' } })
        expect(axios.get).toHaveBeenLastCalledWith('/api/admin/materials-v2/items', {
            params: { search: undefined, category: undefined, system_categories: ['Termine', 'Videos'], page: 1, per_page: 18 },
        })

        await videos.trigger('click', { detail: 1 })
        await videos.trigger('click', { detail: 2 })
        await videos.trigger('dblclick', { detail: 2 })
        await flushPromises()
        expect(routerReplace).toHaveBeenLastCalledWith({ query: { category: 'Videos' } })
        expect(reminders.attributes('aria-pressed')).toBe('false')

        await reminders.trigger('click', { detail: 0 })
        await flushPromises()
        expect(routerReplace).toHaveBeenLastCalledWith({ query: { areas: 'Termine,Videos' } })
        expect(reminders.attributes('aria-pressed')).toBe('true')

        await all.trigger('click')
        await flushPromises()
        expect(areaButtons.every((button) => button.attributes('aria-pressed') === 'true')).toBe(true)
        expect(routerReplace).toHaveBeenLastCalledWith({ query: { areas: 'all' } })

        vi.mocked(axios.get).mockClear()
        await wrapper.get('.materials-v2-clear-areas').trigger('click')
        await flushPromises()
        expect(areaButtons.every((button) => button.attributes('aria-pressed') === 'false')).toBe(true)
        expect(wrapper.text()).toContain('Keine Bereiche ausgewählt')
        expect(wrapper.find('.materials-v2-card').exists()).toBe(false)
        expect(wrapper.find('.materials-v2-empty').exists()).toBe(false)
        expect(wrapper.find('.materials-v2-material-create-button').exists()).toBe(false)
        expect(routerReplace).toHaveBeenLastCalledWith({ query: { areas: 'none' } })
        expect(vi.mocked(axios.get).mock.calls.some(([url]) => url === '/api/admin/materials-v2/items')).toBe(false)
        wrapper.unmount()
    })

    it('replaces an intermediate toggle even when the double click selects the current URL', async () => {
        routeQuery.category = 'Videos'
        const wrapper = shallowMount(MaterialsV2, { global: { renderStubDefaultSlot: true } })
        await flushPromises()
        const videos = wrapper.findAll('.materials-v2-system-tab')[4]
        let settle = () => {}
        routerReplace.mockImplementationOnce(() => new Promise<void>((resolve) => { settle = resolve }))

        await videos.trigger('click', { detail: 1 })
        expect(routerReplace).toHaveBeenLastCalledWith({ query: { areas: 'none' } })
        await videos.trigger('dblclick', { detail: 2 })
        expect(routerReplace).toHaveBeenLastCalledWith({ query: { category: 'Videos' } })
        expect(videos.attributes('aria-pressed')).toBe('true')
        settle()
        await flushPromises()
        wrapper.unmount()
    })

    it('restores a combined area link and preserves an explicit empty selection', async () => {
        routeQuery.areas = 'Termine,Videos'
        const combined = shallowMount(MaterialsV2, { global: { renderStubDefaultSlot: true } })
        await flushPromises()
        expect(axios.get).toHaveBeenLastCalledWith('/api/admin/materials-v2/items', {
            params: { search: undefined, category: undefined, system_categories: ['Termine', 'Videos'], page: 1, per_page: 18 },
        })
        combined.unmount()

        routeQuery.areas = 'none'
        vi.mocked(axios.get).mockClear()
        const empty = shallowMount(MaterialsV2, { global: { renderStubDefaultSlot: true } })
        await flushPromises()
        expect(empty.text()).toContain('Keine Bereiche ausgewählt')
        expect(vi.mocked(axios.get).mock.calls.some(([url]) => url === '/api/admin/materials-v2/items')).toBe(false)
        empty.unmount()
    })

    it('creates a category from a persistent dialog', async () => {
        const wrapper = shallowMount(MaterialsV2, {
            global: {
                renderStubDefaultSlot: true,
                stubs: {
                    'v-alert': true,
                    'v-btn': true,
                    'v-btn-toggle': true,
                    'v-card': true,
                    'v-card-actions': true,
                    'v-card-text': true,
                    'v-card-title': true,
                    'v-chip': true,
                    'v-col': true,
                    'v-combobox': true,
                    'v-container': true,
                    'v-dialog': true,
                    'v-divider': true,
                    'v-file-input': true,
                    'v-icon': true,
                    'v-list': true,
                    'v-list-item': true,
                    'v-list-item-title': true,
                    'v-menu': true,
                    'v-pagination': true,
                    'v-row': true,
                    'v-sheet': true,
                    'v-skeleton-loader': true,
                    'v-spacer': true,
                    'v-text-field': true,
                    'v-textarea': true,
                },
            },
        })
        await flushPromises()

        const createButton = wrapper.find('.materials-v2-category-create-button')
        expect(createButton.exists()).toBe(true)

        await createButton.trigger('click')

        const component = wrapper.vm as any
        const categoryDialog = wrapper.find('.materials-v2-category-dialog')
        expect(component.categoryDialog.open).toBe(true)
        expect(categoryDialog.attributes()).toHaveProperty('persistent')

        component.categoryDialog.name = 'Physik'
        vi.mocked(axios.post).mockResolvedValueOnce({
            data: {
                data: {
                    id: 8,
                    name: 'Physik',
                },
            },
        })

        await component.saveCategory()
        await flushPromises()

        expect(axios.post).toHaveBeenCalledWith('/api/admin/materials-v2/categories', {
            name: 'Physik',
        })
        expect(component.categoryDialog.open).toBe(false)
        expect(notify).toHaveBeenCalledWith({
            message: 'Kategorie gespeichert.',
            type: 'success',
            timeout: 3200,
        })
    })

    it('keeps the category dialog open and warns about duplicate casing', async () => {
        const wrapper = shallowMount(MaterialsV2, {
            global: {
                renderStubDefaultSlot: true,
                stubs: {
                    'v-alert': true,
                    'v-btn': true,
                    'v-btn-toggle': true,
                    'v-card': true,
                    'v-card-actions': true,
                    'v-card-text': true,
                    'v-card-title': true,
                    'v-chip': true,
                    'v-col': true,
                    'v-combobox': true,
                    'v-container': true,
                    'v-dialog': true,
                    'v-divider': true,
                    'v-file-input': true,
                    'v-icon': true,
                    'v-list': true,
                    'v-list-item': true,
                    'v-list-item-title': true,
                    'v-menu': true,
                    'v-pagination': true,
                    'v-row': true,
                    'v-sheet': true,
                    'v-skeleton-loader': true,
                    'v-spacer': true,
                    'v-text-field': true,
                    'v-textarea': true,
                },
            },
        })
        await flushPromises()

        const component = wrapper.vm as any
        component.openCategoryDialog()
        component.categoryDialog.name = 'video'
        vi.mocked(axios.post).mockRejectedValueOnce({
            response: {
                status: 409,
                data: {
                    category_conflict: {
                        entered: 'video',
                        existing: 'Video',
                    },
                },
            },
        })

        await component.saveCategory()

        expect(component.categoryDialog.open).toBe(true)
        expect(component.categoryDialog.warning).toBe(
            'Die Kategorie „Video“ existiert bereits. Bitte wähle einen anderen Namen.',
        )
        expect(notify).not.toHaveBeenCalled()
    })

    it('edits a category from its list action', async () => {
        const wrapper = shallowMount(MaterialsV2, {
            global: {
                renderStubDefaultSlot: true,
                stubs: {
                    'v-alert': true,
                    'v-btn': true,
                    'v-btn-toggle': true,
                    'v-card': true,
                    'v-card-actions': true,
                    'v-card-text': true,
                    'v-card-title': true,
                    'v-chip': true,
                    'v-col': true,
                    'v-combobox': true,
                    'v-container': true,
                    'v-dialog': true,
                    'v-divider': true,
                    'v-file-input': true,
                    'v-icon': true,
                    'v-list': true,
                    'v-list-item': {
                        template: '<div><slot /><slot name="append" /></div>',
                    },
                    'v-list-item-title': true,
                    'v-menu': true,
                    'v-pagination': true,
                    'v-row': true,
                    'v-sheet': true,
                    'v-skeleton-loader': true,
                    'v-spacer': true,
                    'v-text-field': true,
                    'v-textarea': true,
                },
            },
        })
        await flushPromises()

        const editButtons = wrapper.findAll('.materials-v2-category-edit-button')
        expect(editButtons).toHaveLength(2)

        await editButtons[0].trigger('click')

        const component = wrapper.vm as any
        expect(component.categoryDialog.mode).toBe('edit')
        expect(component.categoryDialog.originalName).toBe('Biologie')
        expect(component.categoryDialog.name).toBe('Biologie')

        component.categoryDialog.name = 'Naturkunde'
        vi.mocked(axios.put).mockResolvedValueOnce({
            data: {
                data: {
                    id: 8,
                    name: 'Naturkunde',
                },
            },
        })

        await component.saveCategory()
        await flushPromises()

        expect(axios.put).toHaveBeenCalledWith('/api/admin/materials-v2/categories', {
            original_name: 'Biologie',
            name: 'Naturkunde',
        })
        expect(component.categoryDialog.open).toBe(false)
        expect(notify).toHaveBeenCalledWith({
            message: 'Kategorie aktualisiert.',
            type: 'success',
            timeout: 3200,
        })
    })

    it('shows item counters and only offers deletion for an empty category', async () => {
        const wrapper = shallowMount(MaterialsV2, {
            global: {
                renderStubDefaultSlot: true,
                stubs: {
                    'v-alert': true,
                    'v-btn': {
                        template: '<button v-bind="$attrs" @click="$emit(\'click\', $event)"><slot /></button>',
                    },
                    'v-btn-toggle': true,
                    'v-card': true,
                    'v-card-actions': true,
                    'v-card-text': true,
                    'v-card-title': true,
                    'v-chip': {
                        template: '<span v-bind="$attrs"><slot /></span>',
                    },
                    'v-col': true,
                    'v-combobox': true,
                    'v-container': true,
                    'v-dialog': true,
                    'v-divider': true,
                    'v-file-input': true,
                    'v-icon': true,
                    'v-list': true,
                    'v-list-item': {
                        template: '<div><slot /><slot name="append" /></div>',
                    },
                    'v-list-item-title': {
                        template: '<div><slot /></div>',
                    },
                    'v-menu': true,
                    'v-pagination': true,
                    'v-row': true,
                    'v-sheet': true,
                    'v-skeleton-loader': true,
                    'v-spacer': true,
                    'v-text-field': true,
                    'v-textarea': true,
                },
            },
        })
        await flushPromises()

        const counters = wrapper.findAll('.materials-v2-category-item-count')
        const systemCounters = wrapper.findAll('.materials-v2-system-tab-count')
        const deleteButtons = wrapper.findAll('.materials-v2-category-delete-button')
        const reminderCreateButtons = wrapper.findAll('.materials-v2-reminder-create-button')
        const screenshotCreateButtons = wrapper.findAll('.materials-v2-screenshot-create-button')
        const linkCreateButtons = wrapper.findAll('.materials-v2-link-create-button')

        expect(systemCounters.map((counter) => counter.text())).toEqual(['1', '0', '0', '0', '0', '0', '0'])
        expect(wrapper.get('.materials-v2-cluster-navigation .materials-v2-cluster-count').text()).toBe('1')
        expect(counters.map((counter) => counter.text())).toEqual(['1', '0'])
        expect(deleteButtons).toHaveLength(1)
        expect(reminderCreateButtons).toHaveLength(0)
        expect(screenshotCreateButtons).toHaveLength(0)
        expect(linkCreateButtons).toHaveLength(0)

        await deleteButtons[0].trigger('click')

        const component = wrapper.vm as any
        expect(component.categoryDeleteDialog.open).toBe(true)
        expect(component.categoryDeleteDialog.name).toBe('Mathematik')

        vi.mocked(axios.delete).mockResolvedValueOnce({ data: null })
        await component.deleteCategory()
        await flushPromises()

        expect(axios.delete).toHaveBeenCalledWith('/api/admin/materials-v2/categories', {
            data: {
                name: 'Mathematik',
            },
        })
        expect(component.categoryDeleteDialog.open).toBe(false)
        expect(notify).toHaveBeenCalledWith({
            message: 'Kategorie gelöscht.',
            type: 'success',
            timeout: 3200,
        })
    })

    it('moves an editable link to Videos from the regular dialog without rechecking its URL', async () => {
        routeQuery.category = 'Links'
        const wrapper = shallowMount(MaterialsV2, { global: { renderStubDefaultSlot: true } })
        await flushPromises()
        const store = useMaterialsV2Store()
        store.items = [{
            id: 9,
            title: 'Lehrfilm',
            category: 'Links',
            can_edit: true,
            link_url: 'https://example.com',
            description: 'Vorhandene Beschreibung',
            user_keywords: ['Physik'],
            attachments: [],
        }]
        await wrapper.vm.$nextTick()

        await wrapper.get('[aria-label="Details zu Lehrfilm öffnen"]').trigger('click')
        const category = wrapper.getComponent('.materials-v2-system-chooser')
        category.vm.$emit('update:modelValue', 'Videos')
        wrapper.getComponent('.materials-v2-category-chooser').vm.$emit('update:modelValue', 'Unterricht')
        await wrapper.vm.$nextTick()
        expect(wrapper.text()).toContain('Video bearbeiten')
        await wrapper.getComponent('[label="Dauer"]').vm.$emit('update:modelValue', '1:05')

        vi.mocked(axios.put).mockResolvedValueOnce({ data: { data: { system_category: 'Videos', custom_category: 'Unterricht' } } })
        const save = wrapper.findAll('v-btn-stub').find((button) => button.text() === 'Speichern')
        expect(save).toBeDefined()
        await save!.trigger('click')
        await flushPromises()

        expect(axios.put).toHaveBeenCalledWith('/api/admin/materials-v2/items/9', expect.objectContaining({
            title: 'Lehrfilm',
            system_category: 'Videos',
            custom_category: 'Unterricht',
            duration_seconds: 65,
        }))
        expect(vi.mocked(axios.put).mock.calls[0][1]).not.toHaveProperty('link_url')
        expect(vi.mocked(axios.put).mock.calls[0][1]).not.toHaveProperty('description')
        expect(vi.mocked(axios.put).mock.calls[0][1]).not.toHaveProperty('user_keywords')
        expect(axios.post).not.toHaveBeenCalled()
        expect(routerReplace).toHaveBeenLastCalledWith({ query: { category: 'Videos' } })
        wrapper.unmount()
    })

    it.each(['Video', ''])('uses the pasted video page title in place of "%s" and saves the manual duration', async (initialTitle) => {
        const wrapper = shallowMount(MaterialsV2, { global: { renderStubDefaultSlot: true } })
        await flushPromises()
        const component = wrapper.vm as any
        await wrapper.get('[aria-label="Video hinzufügen"]').trigger('click')
        if (!initialTitle) {
            wrapper.getComponent('v-text-field-stub[label="Titel"]').vm.$emit('update:modelValue', '')
        }
        const videoUrl = 'https://example.invalid/video'
        vi.mocked(axios.post).mockResolvedValueOnce({ data: { data: {
            status: 'success', url: videoUrl, title: 'Der Seitentitel des Videos',
        } } })
        await component.handleLinkPaste({
            preventDefault: vi.fn(),
            clipboardData: { getData: () => videoUrl },
        })
        expect(axios.post).toHaveBeenCalledWith('/api/admin/materials-v2/link-preview', { url: videoUrl })
        expect(component.materialForm.title).toBe('Der Seitentitel des Videos')

        component.materialForm.duration = '1:02:03'
        vi.mocked(axios.post).mockResolvedValueOnce({ data: { data: { id: 4 } } })

        await component.saveMaterial()

        expect(axios.post).toHaveBeenCalledTimes(2)
        const [url, payload] = vi.mocked(axios.post).mock.calls[1] as [string, FormData]
        expect(url).toBe('/api/admin/materials-v2/items')
        expect(payload.get('title')).toBe('Der Seitentitel des Videos')
        expect(payload.get('link_url')).toBe(videoUrl)
        expect(payload.get('duration_seconds')).toBe('3723')
        expect(component.selectedCategory).toBe('Videos')
        wrapper.unmount()
    })

    it('keeps a manually entered video title even if it matches the default', async () => {
        const wrapper = shallowMount(MaterialsV2, { global: { renderStubDefaultSlot: true } })
        await flushPromises()
        const component = wrapper.vm as any
        await wrapper.get('[aria-label="Video hinzufügen"]').trigger('click')
        const title = wrapper.getComponent('v-text-field-stub[label="Titel"]')
        title.vm.$emit('update:modelValue', 'Meine Auswahl')
        title.vm.$emit('update:modelValue', 'Video')
        const videoUrl = 'https://example.invalid/clip'
        vi.mocked(axios.post).mockResolvedValueOnce({ data: { data: {
            status: 'success', url: videoUrl, title: 'Vorschlag der Webseite',
        } } })

        await component.setLinkUrl(videoUrl)

        expect(component.materialForm.title).toBe('Video')
        expect(component.linkPreview.checkedUrl).toBe(videoUrl)
        wrapper.unmount()
    })

    it('keeps the new URL fallback for a video with no title when the old response arrives late', async () => {
        const wrapper = shallowMount(MaterialsV2, { global: { renderStubDefaultSlot: true } })
        await flushPromises()
        const component = wrapper.vm as any
        await wrapper.get('[aria-label="Video hinzufügen"]').trigger('click')
        const oldPreview = deferredResponse()
        const oldUrl = 'https://example.invalid/old'
        const currentUrl = 'https://example.invalid/current'
        vi.mocked(axios.post)
            .mockImplementationOnce(() => oldPreview.promise)
            .mockResolvedValueOnce({ data: { data: { status: 'success', url: currentUrl, title: null } } })
        const oldInspection = component.setLinkUrl(oldUrl)
        await flushPromises()
        expect(axios.post).toHaveBeenCalledWith('/api/admin/materials-v2/link-preview', { url: oldUrl })

        await component.setLinkUrl(currentUrl)
        oldPreview.resolve({ data: { data: { status: 'success', url: oldUrl, title: 'Veralteter Titel' } } })
        await oldInspection

        expect(component.materialForm.title).toBe('example.invalid/current')
        expect(component.materialForm.linkUrl).toBe(currentUrl)
        expect(component.linkPreview.checkedUrl).toBe(currentUrl)
        wrapper.unmount()
    })

    it('keeps the saved title when editing the address of an existing video', async () => {
        const wrapper = shallowMount(MaterialsV2, { global: { renderStubDefaultSlot: true } })
        await flushPromises()
        const component = wrapper.vm as any
        await component.openEditDialog({
            id: 9, title: 'Mein gespeicherter Titel', system_category: 'Videos',
            link_url: 'https://example.invalid/original', can_edit: true, attachments: [],
        })
        await flushPromises()
        expect(axios.post).not.toHaveBeenCalled()
        const changedUrl = 'https://example.invalid/changed'
        vi.mocked(axios.post).mockResolvedValueOnce({ data: { data: {
            status: 'success', url: changedUrl, title: 'Neuer Seitentitel',
        } } })

        await component.setLinkUrl(changedUrl)

        expect(component.materialForm.title).toBe('Mein gespeicherter Titel')
        expect(component.linkPreview.checkedUrl).toBe(changedUrl)
        wrapper.unmount()
    })

    it('edits and reopens manual keywords on a saved video alongside automatic tags and both assignments', async () => {
        const item = {
            id: 9,
            title: 'Lehrfilm',
            system_category: 'Videos',
            custom_category: 'Unterricht',
            can_edit: true,
            link_url: 'https://example.com',
            duration_seconds: 245,
            user_keywords: ['Optik'],
            generated_keywords: ['Licht'],
            attachments: [],
        }
        const axiosMock = vi.mocked(axios.get)
        const defaultGet = axiosMock.getMockImplementation()
        const refreshedItems = deferredResponse()
        let refreshPending = false
        let persistedItem = item
        axiosMock.mockImplementation(async (url, config) => url === '/api/admin/materials-v2/items'
            ? (refreshPending ? refreshedItems.promise : { data: { data: [item] } })
            : defaultGet?.(url, config))
        const wrapper = shallowMount(MaterialsV2, { global: { renderStubDefaultSlot: true } })
        await flushPromises()

        const card = wrapper.get('[aria-label="Details zu Lehrfilm öffnen"]')
        await card.trigger('click')
        const keywords = wrapper.getComponent('.materials-v2-keywords-field')
        expect(keywords.attributes('modelvalue')).toBe('Optik')
        keywords.vm.$emit('update:modelValue', 'Optik, Reflexionswinkel, optik')
        vi.mocked(axios.put).mockImplementationOnce(async (_url, payload: any) => {
            persistedItem = { ...item, user_keywords: payload.user_keywords }
            refreshPending = true
            return { data: { data: persistedItem } }
        })
        const saving = (wrapper.vm as any).saveMaterial()
        await flushPromises()
        expect(axios.put).toHaveBeenCalledWith('/api/admin/materials-v2/items/9', expect.objectContaining({
            system_category: 'Videos',
            custom_category: 'Unterricht',
            user_keywords: ['Optik', 'Reflexionswinkel'],
        }))
        expect(vi.mocked(axios.put).mock.calls[0][1]).not.toHaveProperty('generated_keywords')
        await card.trigger('click')
        expect(wrapper.getComponent('.materials-v2-keywords-field').attributes('modelvalue')).toBe('Optik, Reflexionswinkel')
        expect(wrapper.get('[label="Dauer"]').attributes('modelvalue')).toBe('4:05')
        refreshedItems.resolve({ data: { data: [persistedItem] } })
        await saving
        wrapper.unmount()
    })

    it('shows the source schools and opens linked materials with read-only details', async () => {
        const wrapper = shallowMount(MaterialsV2, { global: { renderStubDefaultSlot: true } })
        await flushPromises()
        const store = useMaterialsV2Store()
        const item = {
            id: 29,
            title: 'Verknüpfter Lehrfilm',
            system_category: 'Videos',
            custom_category: 'Unterricht',
            can_edit: false,
            school_id: 2,
            link_url: 'https://example.com/video',
            duration_seconds: 245,
            attachments: [],
        }
        store.sourceSchools = [{ id: 1, name: 'Erste Testschule' }, { id: 2, name: 'Zweite Testschule' }]
        store.items = [item]
        await wrapper.vm.$nextTick()

        const schoolFilter = wrapper.getComponent('.materials-v2-school-filter')
        expect(schoolFilter.attributes('modelvalue')).toBe('0')
        expect((wrapper.vm as any).schoolOptions).toEqual([
            { id: 0, name: 'Alle Schulen' },
            { id: 1, name: 'Erste Testschule' },
            { id: 2, name: 'Zweite Testschule' },
        ])
        expect(wrapper.get('.materials-v2-source-school').text()).toContain('Zweite Testschule')
        const videoTarget = wrapper.get('.materials-v2-link-target')
        expect(videoTarget.attributes('href')).toBe(item.link_url)
        expect(videoTarget.text()).toBe('Video öffnen')
        expect(videoTarget.get('v-icon-stub').attributes('icon')).toBe('mdi-play-circle-outline')
        expect(wrapper.get('[aria-label="Details zu Verknüpfter Lehrfilm öffnen"]').find('v-menu-stub').exists()).toBe(false)

        vi.mocked(axios.get).mockResolvedValueOnce({ data: { data: item } })
        await wrapper.get('[aria-label="Details zu Verknüpfter Lehrfilm öffnen"]').trigger('click')
        await flushPromises()
        expect(axios.get).toHaveBeenCalledWith('/api/admin/materials-v2/items/29')
        expect(wrapper.text()).toContain('Zum Bearbeiten in das Quellkonto wechseln.')
        expect(wrapper.text()).toContain('Dauer 4:05')
        expect(wrapper.find('.materials-v2-material-delete').exists()).toBe(false)
        expect(wrapper.find('.materials-v2-category-chooser').exists()).toBe(false)
        wrapper.unmount()
    })

    it('shows the active school in both creation dialogs with another source school selected', async () => {
        const wrapper = shallowMount(MaterialsV2, { global: { renderStubDefaultSlot: true } })
        await flushPromises()
        vi.mocked(axios.get).mockResolvedValueOnce({
            data: {
                source_schools: [
                    { id: 2, name: 'Zweite Testschule' },
                    { id: 1, name: adminConfig.selected_school.long_name },
                ],
            },
        })
        const sourceFilter = wrapper.getComponent('.materials-v2-school-filter')
        sourceFilter.vm.$emit('update:modelValue', 2)
        await flushPromises()
        expect(sourceFilter.attributes('modelvalue')).toBe('2')

        await wrapper.get('[aria-label="Video hinzufügen"]').trigger('click')
        const materialDialog = wrapper.get('v-dialog-stub[modelvalue="true"]')
        expect(materialDialog.get('dt').text()).toBe('Zielschule')
        expect(materialDialog.get('dd').text()).toBe(adminConfig.selected_school.long_name)
        await materialDialog.findAll('v-btn-stub').find((button) => button.text() === 'Abbrechen')!.trigger('click')

        await wrapper.get('[aria-label="Kategorie hinzufügen"]').trigger('click')
        const categoryDialog = wrapper.get('v-dialog-stub[modelvalue="true"]')
        expect(categoryDialog.get('dt').text()).toBe('Zielschule')
        expect(categoryDialog.get('dd').text()).toBe(adminConfig.selected_school.long_name)
        wrapper.unmount()
    })

    it('loads school-specific tab counts and combines school, category and search', async () => {
        routeQuery.category = 'Videos'
        const wrapper = shallowMount(MaterialsV2, { global: { renderStubDefaultSlot: true } })
        await flushPromises()
        const component = wrapper.vm as any
        component.search = 'Lehrfilm'
        const axiosMock = vi.mocked(axios.get)
        axiosMock.mockImplementationOnce(async () => ({
            data: {
                items_count: 1,
                source_schools: [{ id: 2, name: 'Zweite Testschule' }],
                category_details: [{ name: 'Videos', items_count: 1 }],
            },
        }))
        wrapper.getComponent('.materials-v2-school-filter').vm.$emit('update:modelValue', 2)
        await flushPromises()

        expect(axios.get).toHaveBeenCalledWith('/api/admin/materials-v2/config', {
            params: { source_school_id: 2 },
        })
        expect(axios.get).toHaveBeenCalledWith('/api/admin/materials-v2/items', {
            params: expect.objectContaining({ source_school_id: 2, system_category: 'Videos', search: 'Lehrfilm' }),
        })
        expect(wrapper.findAll('.materials-v2-system-tab-count')[4].text()).toBe('1')
        wrapper.unmount()
    })

    it('opens attachments in an embedded browser preview', async () => {
        routeQuery.category = 'Biologie'

        const wrapper = shallowMount(MaterialsV2, {
            global: {
                renderStubDefaultSlot: true,
                stubs: {
                    'v-alert': true,
                    'v-btn': true,
                    'v-btn-toggle': true,
                    'v-card': true,
                    'v-card-actions': true,
                    'v-card-text': true,
                    'v-card-title': true,
                    'v-chip': true,
                    'v-col': true,
                    'v-combobox': true,
                    'v-container': true,
                    'v-dialog': true,
                    'v-divider': true,
                    'v-file-input': true,
                    'v-icon': true,
                    'v-list': true,
                    'v-list-item': true,
                    'v-list-item-title': true,
                    'v-menu': true,
                    'v-pagination': true,
                    'v-row': true,
                    'v-sheet': true,
                    'v-skeleton-loader': true,
                    'v-spacer': true,
                    'v-text-field': true,
                    'v-textarea': true,
                },
            },
        })

        await flushPromises()

        const card = wrapper.get('.materials-v2-card')
        expect(card.find('[title="Vorschau"]').exists()).toBe(false)
        await card.trigger('click')
        expect(wrapper.get('.materials-v2-edit-attachments').find('[title="Vorschau"]').exists()).toBe(true)

        await wrapper.find('.materials-v2-attachment-name').trigger('click')

        const previewFrame = wrapper.find('.materials-v2-preview-frame')
        expect(previewFrame.exists()).toBe(true)
        expect(previewFrame.attributes('src')).toBe('/api/admin/materials-v2/attachments/41/preview')
        expect(previewFrame.attributes('title')).toBe('Vorschau: arbeitsblatt.docx')
    })

    it.each([
        ['application/pdf', 'arbeitsblatt.pdf'],
        ['application/octet-stream', 'arbeitsblatt.PDF'],
    ])('renders PDF attachments from the edit dialog with the PDF viewer (%s)', async (mimeType, originalName) => {
        const wrapper = shallowMount(MaterialsV2, {
            global: {
                renderStubDefaultSlot: true,
                stubs: {
                    ...Object.fromEntries([
                        'v-alert', 'v-btn-toggle', 'v-card', 'v-card-actions', 'v-card-text', 'v-card-title',
                        'v-chip', 'v-col', 'v-combobox', 'v-container', 'v-dialog', 'v-divider', 'v-file-input',
                        'v-icon', 'v-list', 'v-list-item', 'v-list-item-title', 'v-menu', 'v-pagination',
                        'v-row', 'v-sheet', 'v-skeleton-loader', 'v-spacer', 'v-text-field', 'v-textarea',
                    ].map((name) => [name, true])),
                    'v-btn': {
                        template: '<button v-bind="$attrs" @click="$emit(\'click\', $event)"><slot /></button>',
                    },
                },
            },
        })
        await flushPromises()

        const component = wrapper.vm as any
        const item = component.items[0]
        item.attachments[0].mime_type = mimeType
        item.attachments[0].original_name = originalName
        component.openEditDialog(item)
        component.materialForm.title = 'Ungespeicherte Änderung'
        await wrapper.vm.$nextTick()

        await wrapper.find('.materials-v2-edit-attachments [title="Vorschau"]').trigger('click')

        const viewer = wrapper.findComponent(CurriculumPdfPreview)
        expect(viewer.exists()).toBe(true)
        expect(viewer.props('src')).toBe('/api/admin/materials-v2/attachments/41/preview')
        expect(viewer.props('documentId')).toBe(41)
        expect(wrapper.find('iframe.materials-v2-preview-frame').exists()).toBe(false)
        expect(component.materialDialog.open).toBe(true)

        await wrapper.find('[title="Vorschau schließen"]').trigger('click')

        expect(wrapper.findComponent(CurriculumPdfPreview).exists()).toBe(false)
        expect(component.materialDialog.open).toBe(true)
        expect(component.materialForm.title).toBe('Ungespeicherte Änderung')
        wrapper.unmount()
    })

    it('asks whether to reuse a similar cluster before saving', async () => {
        const wrapper = shallowMount(MaterialsV2, {
            global: {
                renderStubDefaultSlot: true,
                stubs: {
                    'v-alert': true,
                    'v-btn': true,
                    'v-btn-toggle': true,
                    'v-card': true,
                    'v-card-actions': true,
                    'v-card-text': true,
                    'v-card-title': true,
                    'v-chip': true,
                    'v-col': true,
                    'v-combobox': true,
                    'v-container': true,
                    'v-dialog': true,
                    'v-divider': true,
                    'v-file-input': true,
                    'v-icon': true,
                    'v-list': true,
                    'v-list-item': true,
                    'v-list-item-title': true,
                    'v-menu': true,
                    'v-pagination': true,
                    'v-row': true,
                    'v-sheet': true,
                    'v-skeleton-loader': true,
                    'v-spacer': true,
                    'v-text-field': true,
                    'v-textarea': true,
                },
            },
        })
        await flushPromises()

        const component = wrapper.vm as any
        component.openNoteDialog()
        component.materialForm.description = 'Montag vorbereiten'
        component.materialForm.clusterName = 'Wochenplannung'
        vi.mocked(axios.post).mockRejectedValueOnce({
            response: {
                status: 409,
                data: {
                    cluster_suggestion: {
                        entered: 'Wochenplannung',
                        existing: 'Wochenplanung',
                    },
                },
            },
        })

        await component.saveMaterial()

        expect(component.clusterSuggestionDialog.open).toBe(true)
        expect(wrapper.text()).toContain('Neuen Cluster anlegen')
        expect(wrapper.text()).toContain('Bestehenden übernehmen')

        vi.mocked(axios.post).mockResolvedValueOnce({
            data: {
                data: {
                    id: 11,
                    title: 'Notiz',
                    category: 'Notizen',
                    cluster: {
                        id: 3,
                        name: 'Wochenplanung',
                    },
                },
            },
        })

        await component.useSuggestedCluster()

        const savedPayload = vi.mocked(axios.post).mock.calls[1][1] as FormData
        expect(savedPayload.get('cluster_name')).toBe('Wochenplanung')
        expect(savedPayload.get('force_new_cluster')).toBeNull()
    })

    it('asks whether to reuse a similar category before saving', async () => {
        const wrapper = shallowMount(MaterialsV2, {
            global: {
                renderStubDefaultSlot: true,
                stubs: {
                    'v-alert': true,
                    'v-btn': true,
                    'v-btn-toggle': true,
                    'v-card': true,
                    'v-card-actions': true,
                    'v-card-text': true,
                    'v-card-title': true,
                    'v-chip': true,
                    'v-col': true,
                    'v-combobox': true,
                    'v-container': true,
                    'v-dialog': true,
                    'v-divider': true,
                    'v-file-input': true,
                    'v-icon': true,
                    'v-list': true,
                    'v-list-item': true,
                    'v-list-item-title': true,
                    'v-menu': true,
                    'v-pagination': true,
                    'v-row': true,
                    'v-sheet': true,
                    'v-skeleton-loader': true,
                    'v-spacer': true,
                    'v-text-field': true,
                    'v-textarea': true,
                },
            },
        })
        await flushPromises()

        const component = wrapper.vm as any
        component.openCreateDialog()
        component.materialForm.title = 'Zellen'
        component.materialForm.personalCategory = 'Biolgie'
        vi.mocked(axios.post).mockRejectedValueOnce({
            response: {
                status: 409,
                data: {
                    category_suggestion: {
                        entered: 'Biolgie',
                        existing: 'Biologie',
                    },
                },
            },
        })

        await component.saveMaterial()

        expect(component.categorySuggestionDialog.open).toBe(true)
        expect(wrapper.text()).toContain('Neue Kategorie anlegen')
        expect(wrapper.text()).toContain('Bestehende übernehmen')

        vi.mocked(axios.post).mockResolvedValueOnce({
            data: {
                data: {
                    id: 2,
                    title: 'Zellen',
                    category: 'Biologie',
                },
            },
        })

        await component.useSuggestedCategory()

        const savedPayload = vi.mocked(axios.post).mock.calls[1][1] as FormData
        expect(savedPayload.get('custom_category')).toBe('Biologie')
        expect(savedPayload.get('force_new_category')).toBeNull()
    })

    it('can keep the newly typed category after the warning', async () => {
        const wrapper = shallowMount(MaterialsV2, {
            global: {
                renderStubDefaultSlot: true,
                stubs: {
                    'v-alert': true,
                    'v-btn': true,
                    'v-btn-toggle': true,
                    'v-card': true,
                    'v-card-actions': true,
                    'v-card-text': true,
                    'v-card-title': true,
                    'v-chip': true,
                    'v-col': true,
                    'v-combobox': true,
                    'v-container': true,
                    'v-dialog': true,
                    'v-divider': true,
                    'v-file-input': true,
                    'v-icon': true,
                    'v-list': true,
                    'v-list-item': true,
                    'v-list-item-title': true,
                    'v-menu': true,
                    'v-pagination': true,
                    'v-row': true,
                    'v-sheet': true,
                    'v-skeleton-loader': true,
                    'v-spacer': true,
                    'v-text-field': true,
                    'v-textarea': true,
                },
            },
        })
        await flushPromises()

        const component = wrapper.vm as any
        component.openCreateDialog()
        component.materialForm.title = 'Zellen'
        component.materialForm.personalCategory = 'Biolgie'
        component.categorySuggestionDialog.entered = 'Biolgie'
        component.categorySuggestionDialog.existing = 'Biologie'
        component.categorySuggestionDialog.open = true
        vi.mocked(axios.post).mockResolvedValueOnce({
            data: {
                data: {
                    id: 2,
                    title: 'Zellen',
                    category: 'Biolgie',
                },
            },
        })

        await component.keepNewCategory()

        const savedPayload = vi.mocked(axios.post).mock.calls[0][1] as FormData
        expect(savedPayload.get('custom_category')).toBe('Biolgie')
        expect(savedPayload.get('force_new_category')).toBe('1')
    })

    it('reloads the first unfiltered page after creating a material', async () => {
        const wrapper = shallowMount(MaterialsV2, {
            global: {
                renderStubDefaultSlot: true,
                stubs: {
                    'v-alert': true,
                    'v-btn': true,
                    'v-btn-toggle': true,
                    'v-card': true,
                    'v-card-actions': true,
                    'v-card-text': true,
                    'v-card-title': true,
                    'v-chip': true,
                    'v-col': true,
                    'v-combobox': true,
                    'v-container': true,
                    'v-dialog': true,
                    'v-divider': true,
                    'v-file-input': true,
                    'v-icon': true,
                    'v-list': true,
                    'v-list-item': true,
                    'v-list-item-title': true,
                    'v-menu': true,
                    'v-pagination': true,
                    'v-row': true,
                    'v-sheet': true,
                    'v-skeleton-loader': true,
                    'v-spacer': true,
                    'v-text-field': true,
                    'v-textarea': true,
                },
            },
        })
        await flushPromises()

        const component = wrapper.vm as any
        component.search = 'Altes Material'
        component.selectedCategory = 'Biologie'
        component.page = 3
        await wrapper.vm.$nextTick()
        vi.mocked(axios.get).mockClear()

        component.openCreateDialog()
        component.materialForm.title = 'Neues Material'
        component.materialForm.personalCategory = 'Mathematik'
        vi.mocked(axios.post).mockResolvedValueOnce({
            data: {
                data: {
                    id: 2,
                    title: 'Neues Material',
                    category: 'Mathematik',
                },
            },
        })

        await component.saveMaterial()
        await flushPromises()

        expect(component.search).toBe('')
        expect(component.selectedCategory).toBe('__all_categories__')
        expect(component.page).toBe(1)
        expect(axios.get).toHaveBeenCalledWith('/api/admin/materials-v2/items', {
            params: {
                search: undefined,
                category: undefined,
                page: 1,
                per_page: 18,
            },
        })
    })

    it('hides ranked local tags from the overview and supports review actions', async () => {
        routeQuery.category = 'Biologie'

        const wrapper = shallowMount(MaterialsV2, {
            global: {
                renderStubDefaultSlot: true,
                stubs: {
                    'v-alert': {
                        template: '<div><slot /></div>',
                    },
                    'v-btn': {
                        template: '<button v-bind="$attrs" @click="$emit(\'click\', $event)"><slot /></button>',
                    },
                    'v-btn-toggle': true,
                    'v-card': true,
                    'v-card-actions': true,
                    'v-card-text': {
                        template: '<div><slot /></div>',
                    },
                    'v-card-title': {
                        template: '<div><slot /></div>',
                    },
                    'v-chip': {
                        template: '<span v-bind="$attrs"><slot /></span>',
                    },
                    'v-col': true,
                    'v-combobox': true,
                    'v-container': {
                        template: '<div><slot /></div>',
                    },
                    'v-dialog': {
                        template: '<div><slot /></div>',
                    },
                    'v-divider': true,
                    'v-file-input': true,
                    'v-icon': true,
                    'v-list': true,
                    'v-list-item': true,
                    'v-list-item-title': true,
                    'v-menu': true,
                    'v-pagination': true,
                    'v-row': {
                        template: '<div><slot /></div>',
                    },
                    'v-sheet': true,
                    'v-skeleton-loader': true,
                    'v-spacer': true,
                    'v-text-field': true,
                    'v-textarea': true,
                },
            },
        })
        await flushPromises()

        expect(wrapper.text()).not.toContain('Aus dem Inhalt erkannt')
        expect(wrapper.text()).not.toContain('Chlorophyll')
        expect(wrapper.text()).not.toContain('welche')

        const component = wrapper.vm as any
        component.openEditDialog(component.items[0])
        await wrapper.vm.$nextTick()

        expect(wrapper.find('.materials-v2-automatic-tag-review').exists()).toBe(true)
        expect(wrapper.find('.materials-v2-material-dialog-close').attributes('title')).toBe('Schließen')
        const editAttachments = wrapper.find('.materials-v2-edit-attachments')
        expect(editAttachments.exists()).toBe(true)
        expect(editAttachments.text()).toContain('arbeitsblatt.docx')
        expect(editAttachments.find('[title="Dateien hinzufügen"]').exists()).toBe(true)
        expect(editAttachments.find('[title="Vorschau"]').exists()).toBe(true)
        expect(editAttachments.find('[title="Herunterladen"]').exists()).toBe(true)
        await editAttachments.find('[title="Vorschau"]').trigger('click')
        expect(wrapper.find('.materials-v2-preview-frame').attributes('src')).toBe(
            '/api/admin/materials-v2/attachments/41/preview',
        )
        expect(wrapper.find('.materials-v2-preview-frame').attributes('sandbox')).toBe('allow-downloads allow-same-origin')
        expect(component.materialDialog.open).toBe(true)
        await wrapper.find('[title="Vorschau schließen"]').trigger('click')
        expect(wrapper.find('.materials-v2-preview-frame').exists()).toBe(false)
        expect(component.materialDialog.open).toBe(true)
        expect(wrapper.find('.materials-v2-automatic-tag-summary').text()).toContain('Chlorophyll')
        expect(wrapper.find('.materials-v2-automatic-tag-names').classes()).toContain(
            'materials-v2-automatic-tag-names',
        )
        expect(wrapper.text()).not.toContain('Dokumente werden nach dem Speichern lokal gelesen.')
        expect(wrapper.find('.materials-v2-automatic-tag-list').exists()).toBe(false)
        expect(wrapper.text()).not.toContain('9.75 Punkte')

        await wrapper.find('.materials-v2-automatic-tag-edit').trigger('click')

        expect(wrapper.find('.materials-v2-automatic-tag-list').exists()).toBe(true)
        expect(wrapper.text()).toContain('9.75 Punkte')
        expect(wrapper.text()).toContain('Tags erkannt')

        const suggestion = component.materialDialog.item.automatic_tag_suggestions[0]
        vi.mocked(axios.post).mockResolvedValueOnce({
            data: {
                data: {
                    ...component.materialDialog.item,
                    user_keywords: ['Biologie', 'Chlorophyll'],
                    generated_keywords: [],
                    automatic_tag_suggestions: [],
                },
            },
        })

        await component.convertAutomaticTag(component.materialDialog.item, suggestion)

        expect(axios.post).toHaveBeenCalledWith('/api/admin/materials-v2/items/1/automatic-tags/convert', {
            tag_name: 'Chlorophyll',
        })
        expect(component.materialForm.keywords).toBe('Biologie, Chlorophyll')
        expect(notify).toHaveBeenCalledWith({
            message: 'Tag als eigenes Suchwort übernommen.',
            type: 'success',
            timeout: 3200,
        })

        await wrapper.find('.materials-v2-material-dialog-close').trigger('click')

        expect(component.materialDialog.open).toBe(false)
    })

    it('removes one automatic tag and can request a forced recalculation', async () => {
        const wrapper = shallowMount(MaterialsV2, {
            global: {
                renderStubDefaultSlot: true,
                stubs: {
                    'v-alert': true,
                    'v-btn': true,
                    'v-btn-toggle': true,
                    'v-card': true,
                    'v-card-actions': true,
                    'v-card-text': true,
                    'v-card-title': true,
                    'v-chip': true,
                    'v-col': true,
                    'v-combobox': true,
                    'v-container': true,
                    'v-dialog': true,
                    'v-divider': true,
                    'v-file-input': true,
                    'v-icon': true,
                    'v-list': true,
                    'v-list-item': true,
                    'v-list-item-title': true,
                    'v-menu': true,
                    'v-pagination': true,
                    'v-row': true,
                    'v-sheet': true,
                    'v-skeleton-loader': true,
                    'v-spacer': true,
                    'v-text-field': true,
                    'v-textarea': true,
                },
            },
        })
        await flushPromises()

        const component = wrapper.vm as any
        const item = component.items[0]
        const suggestion = item.automatic_tag_suggestions[0]
        vi.mocked(axios.delete).mockResolvedValueOnce({
            data: {
                data: {
                    ...item,
                    generated_keywords: [],
                    automatic_tag_suggestions: [],
                },
            },
        })

        await component.removeAutomaticTag(item, suggestion)

        expect(axios.delete).toHaveBeenCalledWith('/api/admin/materials-v2/items/1/automatic-tags', {
            data: {
                tag_name: 'Chlorophyll',
            },
        })
        expect(component.items[0].automatic_tag_suggestions).toEqual([])

        vi.mocked(axios.post).mockResolvedValueOnce({ data: { message: 'started' } })
        await component.recalculateAutomaticTags(component.items[0])
        await flushPromises()

        expect(axios.post).toHaveBeenCalledWith('/api/admin/materials-v2/items/1/recalculate-automatic-tags')
        expect(notify).toHaveBeenCalledWith({
            message: 'Automatische Tag-Erkennung gestartet.',
            type: 'info',
            timeout: 3200,
        })
    })
})
