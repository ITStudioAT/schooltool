import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import RestaurantSepa from '@/pages/admin/restaurant/components/RestaurantSepa.vue'

describe('Restaurant SEPA page', () => {
    const axiosMock = {
        get: vi.fn(),
        post: vi.fn(),
    }
    const createObjectURL = vi.fn(() => 'blob:sepa-test')
    const revokeObjectURL = vi.fn()

    function makeUser(index: number, overrides: Record<string, unknown> = {}) {
        return {
            id: index,
            name: `Benutzer ${index}`,
            email: `benutzer${index}@example.test`,
            schoolclass: index % 2 === 0 ? '2A' : '4B',
            flow_uuid: `flow-uuid-${index}`,
            entry_point: index % 2 === 0 ? 'login' : 'register',
            entry_point_label: index % 2 === 0 ? 'Login' : 'Registrierung',
            completed_at: `${String(index).padStart(2, '0')}.04.2026 09:45`,
            ...overrides,
        }
    }

    beforeEach(() => {
        axiosMock.get.mockReset()
        axiosMock.post.mockReset()
        createObjectURL.mockClear()
        revokeObjectURL.mockClear()
        globalThis.axios = axiosMock as never
        vi.stubGlobal('URL', Object.assign(class extends URL {}, { createObjectURL, revokeObjectURL }))
    })

    afterEach(() => {
        vi.useRealTimers()
        vi.unstubAllGlobals()
        vi.restoreAllMocks()
    })

    it('loads and renders the online SEPA users', async () => {
        const firstPageUsers = [
            makeUser(30, {
                name: 'Berta Register',
                email: 'berta.register@example.test',
                schoolclass: '4B',
                flow_uuid: 'flow-register-uuid-002',
                entry_point: 'register',
                entry_point_label: 'Registrierung',
                completed_at: '01.04.2026 09:45',
            }),
            makeUser(29, {
                name: 'Anna Login',
                email: 'anna.login@example.test',
                schoolclass: '2A',
                flow_uuid: 'flow-login-uuid-001',
                entry_point: 'login',
                entry_point_label: 'Login',
                completed_at: '31.03.2026 08:15',
            }),
            ...Array.from({ length: 28 }, (_, index) => makeUser(index + 1)),
        ]

        const secondPageUsers = [
            makeUser(31, {
                name: 'Celine Seite Zwei',
                email: 'celine.seite.zwei@example.test',
                schoolclass: '5B',
                flow_uuid: 'flow-page-two-uuid',
                entry_point: 'login',
                entry_point_label: 'Login',
                completed_at: '02.04.2026 10:15',
            }),
        ]

        axiosMock.get
            .mockResolvedValueOnce({
                data: {
                    data: firstPageUsers,
                    meta: {
                        current_page: 1,
                        last_page: 2,
                        per_page: 30,
                        total: 31,
                        from: 1,
                        to: 30,
                    },
                },
            })
            .mockResolvedValueOnce({
                data: {
                    data: secondPageUsers,
                    meta: {
                        current_page: 2,
                        last_page: 2,
                        per_page: 30,
                        total: 31,
                        from: 31,
                        to: 31,
                    },
                },
            })
        const key = '0123456789ab'.repeat(4)
        axiosMock.post
            .mockResolvedValueOnce({ data: { preview: '<p>Geschütztes Mandat</p>', expires_in: 90 } })
            .mockResolvedValueOnce({ data: { archive: btoa('PK synthetic'), filename: 'SEPA-Mandat.zip', key, expires_in: 90 } })

        const wrapper = mount(RestaurantSepa, {
            global: {
                stubs: {
                    'v-alert': { template: '<div><slot /></div>' },
                    'v-card': { template: '<div><slot /></div>' },
                    'v-card-text': { template: '<div><slot /></div>' },
                    'v-card-title': { template: '<div><slot /></div>' },
                    'v-card-actions': { template: '<div><slot /></div>' },
                    'v-chip': { template: '<span><slot /></span>' },
                    'v-col': { template: '<div><slot /></div>' },
                    'v-dialog': { template: '<div><slot /></div>' },
                    'v-spacer': { template: '<div />' },
                    'v-btn': {
                        props: ['href', 'download'],
                        template: '<a v-if="href" :href="href" :download="download"><slot /></a><button v-else @click="$emit(\'click\')"><slot /></button>',
                    },
                    'v-pagination': {
                        props: ['modelValue', 'length'],
                        template: '<button class="pagination" @click="$emit(\'update:modelValue\', Number(modelValue || 1) + 1)">Seite {{ modelValue }} von {{ length }}</button>',
                    },
                    'v-progress-linear': { template: '<div />' },
                    'v-text-field': {
                        props: ['modelValue', 'label', 'readonly'],
                        template: '<input :value="modelValue" :aria-label="label" :readonly="readonly" />',
                    },
                    ProfileSecurityConfirmation: {
                        props: ['modelValue', 'purpose', 'context'],
                        emits: ['confirmed'],
                        template: '<button v-if="modelValue" class="confirm-export" :data-flow="context?.flow_uuid" :data-operation="context?.operation" @click="$emit(\'confirmed\')">{{ purpose }}</button>',
                    },
                    ItsGridBox: {
                        props: ['title'],
                        template: '<section><h3>{{ title }}</h3><slot /></section>',
                    },
                },
            },
        })

        await flushPromises()

        expect(axiosMock.get).toHaveBeenCalledWith('/api/admin/restaurant/sepa-users', { params: { page: 1 } })
        expect(wrapper.text()).toContain('31 Benutzer mit Online-SEPA gefunden')
        expect(wrapper.text()).toContain('1 - 30 von 31')
        expect(wrapper.text()).toContain('Seite 1 von 2')
        expect(wrapper.text()).toContain('Berta Register')
        expect(wrapper.text()).toContain('berta.register@example.test')
        expect(wrapper.text()).toContain('Registrierung')
        expect(wrapper.text()).toContain('IDENTIFIKATION')
        expect(wrapper.text()).toContain('flow-register-uuid-002')
        expect(wrapper.text()).toContain('Anna Login')
        expect(wrapper.text()).toContain('Login')
        expect(wrapper.text()).toContain('flow-login-uuid-001')

        const previewButtons = wrapper.findAll('button').filter((button) => button.text() === 'Mandat ansehen')
        expect(previewButtons).toHaveLength(30)

        await previewButtons[0].trigger('click')
        expect(axiosMock.post).not.toHaveBeenCalled()
        expect(wrapper.find('a[download]').exists()).toBe(false)
        const anchorClick = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})
        const confirmation = wrapper.get('.confirm-export')
        expect(confirmation.text()).toBe('sepa-export')
        expect(confirmation.attributes('data-flow')).toBe('flow-register-uuid-002')
        expect(confirmation.attributes('data-operation')).toBe('preview')
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })
        await confirmation.trigger('click')
        await flushPromises()
        expect(axiosMock.post).toHaveBeenLastCalledWith(
            '/api/admin/restaurant/sepa-users/flow-register-uuid-002/preview',
            {},
            expect.objectContaining({ headers: { Accept: 'application/json' } }),
        )
        expect(anchorClick).not.toHaveBeenCalled()
        expect(wrapper.get('iframe').attributes()).toMatchObject({
            sandbox: '',
            referrerpolicy: 'no-referrer',
            srcdoc: '<p>Geschütztes Mandat</p>',
        })
        expect(wrapper.find('a[download]').exists()).toBe(false)
        expect(createObjectURL).not.toHaveBeenCalled()
        await vi.advanceTimersByTimeAsync(90_000)
        expect(wrapper.find('iframe').exists()).toBe(false)
        vi.useRealTimers()

        const archiveButton = wrapper.findAll('button').find((button) => button.text() === 'Verschlüsselt speichern')
        await archiveButton!.trigger('click')
        expect(axiosMock.post).toHaveBeenCalledTimes(1)
        const archiveConfirmation = wrapper.get('.confirm-export')
        expect(archiveConfirmation.attributes('data-operation')).toBe('archive')
        await archiveConfirmation.trigger('click')
        await flushPromises()
        expect(axiosMock.post).toHaveBeenLastCalledWith(
            '/api/admin/restaurant/sepa-users/flow-register-uuid-002/archive',
            {},
            expect.objectContaining({ headers: { Accept: 'application/json' } }),
        )
        expect(wrapper.get('input[aria-label="Archivschlüssel"]').element.value).toBe(key)
        expect(wrapper.get('a[download]').attributes()).toMatchObject({ href: 'blob:sepa-test', download: 'SEPA-Mandat.zip' })
        expect(createObjectURL.mock.calls[0][0].type).toBe('application/zip')
        expect(wrapper.get('a[download]').attributes('href')).not.toContain(key)
        expect(anchorClick).not.toHaveBeenCalled()

        window.dispatchEvent(new Event('pagehide'))
        await flushPromises()
        expect(revokeObjectURL).toHaveBeenCalledExactlyOnceWith('blob:sepa-test')
        expect(wrapper.find('input[aria-label="Archivschlüssel"]').exists()).toBe(false)
        expect(wrapper.find('a[download]').exists()).toBe(false)

        await wrapper.find('button.pagination').trigger('click')
        await flushPromises()

        expect(axiosMock.get).toHaveBeenLastCalledWith('/api/admin/restaurant/sepa-users', { params: { page: 2 } })
        expect(wrapper.text()).toContain('Seite 2 von 2')
        expect(wrapper.text()).toContain('31 - 31 von 31')
        expect(wrapper.text()).toContain('Celine Seite Zwei')
        expect(wrapper.text()).toContain('flow-page-two-uuid')
        expect(wrapper.text()).not.toContain('Berta Register')
        wrapper.unmount()
    })
})
