import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import axios from 'axios'
import { createPinia } from 'pinia'
import { afterEach, describe, expect, it, vi } from 'vitest'
import Dashboard from '@/pages/admin/tutoring/TutoringDashboard.vue'
import { useAdminStore } from '@/stores/admin/AdminStore'

enableAutoUnmount(afterEach)
afterEach(() => {
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
})

const guardian = { id: 33, name: 'Testperson', email: 'testperson@example.invalid', active: true, can_remove: true }
const board = {
    settings: { enabled: true, login_required: true },
    student_login_ready: true,
    can_assign: false, has_guardian: true,
    offers: [], guardians: [], candidates: [],
}
const offer = {
    id: 6, subject: 'Mathematik', grades: [3, 4], availability: 'Mittwoch', price: 12.5,
    description: 'Gleichungen', expires_at: '2027-01-08', reports: [],
}
const reported = {
    ...offer, id: 7, subject: 'Englisch', description: 'Vokabeln', price: 0,
    reports: [{ id: 21, reason: 'Unpassender Inhalt', created_at: '2026-12-26' }],
}

async function open(data: object, failure?: number) {
    const get = vi.spyOn(axios, 'get')
    if (failure) get.mockRejectedValueOnce({ response: { status: failure } })
    get.mockResolvedValue({ data })
    const save = vi.spyOn(axios, 'request').mockResolvedValue({ status: 204 })
    const pinia = createPinia()
    useAdminStore(pinia).config = { admin_tile_navigation_enabled: true, selected_school: { short_name: 'BG Nord' } } as any
    const wrapper = mount(Dashboard, {
        global: {
            plugins: [pinia],
            stubs: {
                VIcon: true, AdminPageHeader: true,
                'v-autocomplete': { name: 'StaffPicker', template: '<div />' },
                ProfileSecurityConfirmation: {
                    name: 'Confirm', props: ['context', 'modelValue', 'purpose'],
                    template: '<div v-if="modelValue"><slot /></div>',
                },
            },
        },
    })
    await flushPromises()
    const click = async (label: string) => {
        const button = wrapper.findAll('button').find(node => node.text().includes(label))
        expect(button, label).toBeDefined()
        await button!.trigger('click')
        await flushPromises()
    }
    return { wrapper, get, save, click }
}

describe('Nachhilfe verwalten', () => {
    it('requires a guardian before activation and assigns directly without security confirmation', async () => {
        const { wrapper, save, click } = await open({
            ...board, settings: { enabled: false, login_required: true },
            has_guardian: false, can_assign: true, candidates: [guardian], guardian_role_id: 89,
        })
        expect(wrapper.get('[role=switch]').attributes('disabled')).toBeDefined()
        expect(wrapper.find('a[target="_blank"]').exists()).toBe(false)
        expect(wrapper.get('[aria-controls=tutoring-settings]').attributes('aria-expanded')).toBe('true')
        wrapper.getComponent({ name: 'StaffPicker' }).vm.$emit('update:modelValue', guardian.id)
        await flushPromises()
        expect(wrapper.get('#tutoring-settings').text()).toContain(guardian.email)
        expect(save).not.toHaveBeenCalled()
        await click('Betreuung zuweisen')
        expect(save).toHaveBeenCalledTimes(1)
        expect(save).toHaveBeenCalledWith({ method: 'put', url: '/api/admin/nachhilfe/guardians/33', data: { assigned: true } })
        expect(wrapper.findComponent({ name: 'Confirm' }).exists()).toBe(false)
        expect(wrapper.get('[role=status]').text()).toContain('Betreuung zugewiesen.')
        expect(wrapper.get('[role=status]').text()).toContain('neu anmelden')
    })

    it('warns before removing the last guardian and removes only after confirmation', async () => {
        const { wrapper, save } = await open({ ...board, can_assign: true, guardians: [guardian], guardian_role_id: 89 })
        await wrapper.get('button[aria-label*="entfernen"]').trigger('click')
        const dialog = wrapper.getComponent({ name: 'Confirm' })
        expect(dialog.text()).toContain('Nachhilfe pausiert')
        expect(dialog.text()).toContain('neu anmelden')
        expect(dialog.props('purpose')).toBe('user-administration')
        expect(dialog.props('context')).toEqual({ action: 'bulk-roles', ids: [33], role_ids: [{ id: 89, role_check: 2 }] })
        expect(save).not.toHaveBeenCalled()
        dialog.vm.$emit('confirmed')
        await flushPromises()
        expect(save).toHaveBeenCalledTimes(1)
        expect(save).toHaveBeenCalledWith({ method: 'put', url: '/api/admin/nachhilfe/guardians/33', data: { assigned: false } })
    })

    it('lets guardians choose public visibility explicitly and keeps staff management private', async () => {
        const { wrapper, save, get } = await open({ ...board, student_login_ready: false })
        expect(wrapper.get('h1').text()).toContain('Lernen im Duo')
        const toggle = wrapper.get('[aria-controls=tutoring-settings]')
        expect(toggle.attributes('aria-expanded')).toBe('false')
        await toggle.trigger('click')
        expect(toggle.attributes('aria-expanded')).toBe('true')
        expect(wrapper.text()).toContain('Lehrertool-Lizenz')
        expect(wrapper.find('#team-heading').exists()).toBe(false)
        await wrapper.findAll('input[name=audience]')[1].setValue()
        expect(save).not.toHaveBeenCalled()
        const settings = { enabled: true, login_required: false }
        get.mockResolvedValueOnce({ data: { ...board, settings } })
        await wrapper.get('form').trigger('submit')
        await flushPromises()
        expect(save).toHaveBeenCalledWith({ method: 'patch', url: '/api/admin/nachhilfe/settings', data: settings })
        expect(wrapper.get('header').text()).toContain('öffentlich')
        expect(wrapper.get('a[target="_blank"]').attributes('href')).toBe('/homepage/nachhilfe?school=BG%20Nord')
    })

    it('shares a login-protected link without navigating out of the admin session', async () => {
        const { wrapper, click } = await open(board)
        const writeText = vi.fn().mockResolvedValueOnce(undefined).mockRejectedValueOnce(new Error('blocked'))
        vi.stubGlobal('navigator', { clipboard: { writeText } })
        expect(wrapper.find('a[target="_blank"]').exists()).toBe(false)
        const expected = window.location.origin + '/homepage/nachhilfe?school=BG%20Nord'
        await click('Schülerlink kopieren')
        expect(writeText).toHaveBeenCalledWith(expected)
        expect(wrapper.get('[role=status]').text()).toContain('kopiert')
        await click('Schülerlink kopieren')
        expect((wrapper.get('input[readonly]').element as HTMLInputElement).value).toBe(expected)
    })

    it('prioritizes reported offers and keeps review and blocking independent', async () => {
        const { wrapper, save, click } = await open({ ...board, offers: [offer, reported] })
        expect(wrapper.get('article').text()).toContain('Unpassender Inhalt')
        await click('Gemeldet')
        expect(wrapper.findAll('article')).toHaveLength(1)
        await click('Angebot sperren')
        expect(wrapper.text()).toContain('Kontakte und Chats')
        expect(save).not.toHaveBeenCalled()
        await click('Jetzt sperren')
        expect(save).toHaveBeenCalledWith({ method: 'patch', url: '/api/admin/nachhilfe/offers/7', data: { hidden: true } })
        await click('Als geprüft markieren')
        expect(save).toHaveBeenLastCalledWith({ method: 'patch', url: '/api/admin/nachhilfe/reports/21', data: {} })
    })

    it('finds blocked offers by topic and restores them on confirmation', async () => {
        const { wrapper, save, click } = await open({ ...board, offers: [{ ...offer, hidden: true }, reported] })
        await click('Gesperrt')
        await wrapper.get('input[type=search]').setValue('vokabeln')
        expect(wrapper.text()).toContain('Kein Treffer')
        await wrapper.get('input[type=search]').setValue('GLEICH')
        await click('Sperre aufheben')
        await click('Jetzt freigeben')
        expect(save).toHaveBeenCalledWith({ method: 'patch', url: '/api/admin/nachhilfe/offers/6', data: { hidden: false } })
    })

    it('shows a migration hint and retries after a missing schema', async () => {
        const { wrapper, click } = await open(board, 503)
        expect(wrapper.get('[role=alert]').text()).toContain('Migration')
        await click('Erneut versuchen')
        expect(wrapper.get('h1').text()).toContain('Lernen im Duo')
    })
})
