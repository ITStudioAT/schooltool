import { flushPromises, mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import { afterEach, describe, expect, it, vi } from 'vitest'
import Synchronisation from '@/pages/admin/registerSystem/components/RegisterSystem/Synchronisation.vue'
import { useAdminStore } from '@/stores/admin/AdminStore'

vi.mock('@/actions/App/Http/Controllers/Admin/RegisterSynchronisationController', () => ({
    preview: Object.assign(vi.fn(), { url: () => '/test-register-sync/preview' }),
    apply: Object.assign(vi.fn(), { url: () => '/test-register-sync/apply' }),
}))

let wrapper

afterEach(() => {
    wrapper?.unmount()
    wrapper = undefined
    vi.unstubAllGlobals()
})

function mountPanel() {
    const post = vi.fn()
    vi.stubGlobal('axios', { post })
    const pinia = createTestingPinia({
        initialState: {
            AdminAdminStore: { config: { selected_school: { id: 1 } } },
        },
    })
    wrapper = mount(Synchronisation, {
        global: {
            plugins: [pinia],
            stubs: {
                ItsGridBox: { template: '<div><slot /></div>' },
                'v-btn': {
                    props: ['disabled', 'loading'],
                    template: '<button type="button" :disabled="disabled || loading"><slot /></button>',
                },
                'v-checkbox': {
                    props: ['modelValue', 'disabled', 'label'],
                    emits: ['update:modelValue'],
                    template: '<label><input type="checkbox" :disabled="disabled" :checked="modelValue" @change="$emit(\'update:modelValue\', $event.target.checked)" /><span>{{ label }}</span></label>',
                },
            },
        },
    })
    const adminStore = useAdminStore(pinia)
    return { post, adminStore }
}

function previewResponse(token = 'preview-token-1') {
    return {
        data: {
            data: {
                token,
                school: 'Beispielschule Musterstadt',
                local: { registers: 2, dates: 10, bookings: 40, users: 8 },
                online: { registers: 3, dates: 12, bookings: 45, users: 9 },
            },
        },
    }
}

function buttonsByText(text) {
    return wrapper.findAll('button').filter((button) => button.text().includes(text))
}

async function loadConfirmedPreview(post, token = 'preview-token-1') {
    post.mockResolvedValueOnce(previewResponse(token))
    await buttonsByText('Vorschau laden')[0].trigger('click')
    await flushPromises()
    await wrapper.get('input[type="checkbox"]').setValue(true)
}

describe('RegisterSystem Synchronisation', () => {
    it('explains scope, requires confirmation and applies the reviewed preview once', async () => {
        const { post } = mountPanel()
        expect(wrapper.text()).toContain('Cloudways → lokal · alle Schuljahre')
        expect(wrapper.text()).toContain('vollständig durch den Online-Stand')
        expect(wrapper.text()).toContain('nur lokal vorhandene Anmeldesysteme, Termine und Buchungen gelöscht')
        expect(wrapper.text()).toContain('Benötigte Benutzerkonten werden zugeordnet oder lokal ergänzt.')
        expect(wrapper.text()).toContain('Passwörter bleiben erhalten.')
        expect(wrapper.text()).toContain('Nur die Anmeldetool-Benutzerrolle wird abgeglichen.')
        expect(wrapper.text()).toContain('Andere Schulen und Module sowie die Online-Quelle bleiben unverändert.')
        expect(buttonsByText('Geprüften Stand übernehmen')).toHaveLength(0)
        expect(post).not.toHaveBeenCalled()

        post.mockResolvedValueOnce(previewResponse())
        await buttonsByText('Vorschau laden')[0].trigger('click')
        await flushPromises()

        expect(post).toHaveBeenCalledExactlyOnceWith('/test-register-sync/preview')
        expect(wrapper.text()).toContain('Beispielschule Musterstadt')
        expect(wrapper.text()).toContain('Lokal davor')
        expect(wrapper.text()).toContain('Online')
        const rows = wrapper.findAll('tbody tr').map((row) => row.text())
        expect(rows).toEqual([
            expect.stringContaining('Anmeldesysteme'),
            expect.stringContaining('Termine'),
            expect.stringContaining('Buchungen'),
            expect.stringContaining('Anmeldetool-Benutzer'),
        ])
        expect(wrapper.findAll('tbody tr')[0].text()).toContain('2')
        expect(wrapper.findAll('tbody tr')[0].text()).toContain('3')
        expect(buttonsByText('Geprüften Stand übernehmen')[0].attributes('disabled')).toBeDefined()

        await wrapper.get('input[type="checkbox"]').setValue(true)
        const applyButton = buttonsByText('Geprüften Stand übernehmen')[0]
        expect(applyButton.attributes('disabled')).toBeUndefined()

        const pendingApply = Promise.withResolvers()
        post.mockReturnValueOnce(pendingApply.promise)
        await applyButton.trigger('click')
        await buttonsByText('Geprüften Stand übernehmen')[0].trigger('click')
        expect(post).toHaveBeenCalledTimes(2)
        expect(post).toHaveBeenLastCalledWith('/test-register-sync/apply', { token: 'preview-token-1', confirmed: true })

        pendingApply.resolve({ data: { message: 'Synchronisation abgeschlossen.' } })
        await flushPromises()
        expect(wrapper.text()).toContain('Synchronisation abgeschlossen.')
        expect(wrapper.find('input[type="checkbox"]').exists()).toBe(false)
        expect(wrapper.emitted('applied')).toHaveLength(1)
    })

    it('discards the preview on any failed apply without rendering raw 500 or HTML output', async () => {
        const { post } = mountPanel()

        await loadConfirmedPreview(post, 'expired-token')
        post.mockRejectedValueOnce({ response: { status: 422, data: { message: 'Die Vorschau ist abgelaufen.' } } })
        await buttonsByText('Geprüften Stand übernehmen')[0].trigger('click')
        await flushPromises()
        expect(wrapper.text()).toContain('Die Vorschau ist abgelaufen.')
        expect(wrapper.find('input[type="checkbox"]').exists()).toBe(false)
        expect(buttonsByText('Geprüften Stand übernehmen')).toHaveLength(0)

        await loadConfirmedPreview(post, 'forbidden-token')
        post.mockRejectedValueOnce({ response: { status: 403, data: { message: 'Zugriff verweigert.' } } })
        await buttonsByText('Geprüften Stand übernehmen')[0].trigger('click')
        await flushPromises()
        expect(wrapper.text()).toContain('Zugriff verweigert.')
        expect(wrapper.find('input[type="checkbox"]').exists()).toBe(false)

        await loadConfirmedPreview(post, 'server-error-token')
        post.mockRejectedValueOnce({
            response: { status: 500, data: '<html><body>Stack Trace SQLSTATE secret</body></html>' },
        })
        await buttonsByText('Geprüften Stand übernehmen')[0].trigger('click')
        await flushPromises()
        expect(wrapper.html()).not.toContain('Stack Trace SQLSTATE')
        expect(wrapper.text()).not.toContain('SQLSTATE')
        expect(wrapper.text()).toContain('Die Übernahme ist fehlgeschlagen. Die Vorschau wurde verworfen; bitte erneut prüfen.')
        expect(wrapper.find('input[type="checkbox"]').exists()).toBe(false)
        expect(wrapper.emitted('applied')).toBeUndefined()
    })

    it('shows preview errors without offering apply and prevents duplicate preview requests', async () => {
        const { post } = mountPanel()
        const pendingPreview = Promise.withResolvers()
        post.mockReturnValueOnce(pendingPreview.promise)

        await buttonsByText('Vorschau laden')[0].trigger('click')
        await buttonsByText('Vorschau laden')[0].trigger('click')
        expect(post).toHaveBeenCalledTimes(1)

        pendingPreview.reject({ response: { status: 422, data: { message: 'Online-Quelle ist nicht erreichbar.' } } })
        await flushPromises()
        expect(wrapper.text()).toContain('Online-Quelle ist nicht erreichbar.')
        expect(buttonsByText('Geprüften Stand übernehmen')).toHaveLength(0)
    })

    it('invalidates previews on school switch and ignores late preview responses', async () => {
        const { post, adminStore } = mountPanel()
        const pendingPreview = Promise.withResolvers()
        post.mockReturnValueOnce(pendingPreview.promise)

        await buttonsByText('Vorschau laden')[0].trigger('click')
        adminStore.config.selected_school = { id: 2 }
        await flushPromises()

        pendingPreview.resolve(previewResponse('late-school-1-token'))
        await flushPromises()
        expect(wrapper.text()).not.toContain('Beispielschule Musterstadt')
        expect(wrapper.find('input[type="checkbox"]').exists()).toBe(false)
        expect(buttonsByText('Geprüften Stand übernehmen')).toHaveLength(0)

        await loadConfirmedPreview(post, 'school-2-token')
        expect(wrapper.find('input[type="checkbox"]').exists()).toBe(true)

        adminStore.config.selected_school = { id: 3 }
        await flushPromises()
        expect(wrapper.find('input[type="checkbox"]').exists()).toBe(false)
        expect(buttonsByText('Geprüften Stand übernehmen')).toHaveLength(0)
        expect(post).toHaveBeenCalledTimes(2)
    })

    it('does not refresh another school when an earlier apply completes', async () => {
        const { post, adminStore } = mountPanel()
        await loadConfirmedPreview(post)
        const pendingApply = Promise.withResolvers()
        post.mockReturnValueOnce(pendingApply.promise)
        await buttonsByText('Geprüften Stand übernehmen')[0].trigger('click')

        adminStore.config.selected_school = { id: 2 }
        await flushPromises()
        pendingApply.resolve({ data: { message: 'Stand von Schule 1 übernommen.' } })
        await flushPromises()

        expect(wrapper.text()).not.toContain('Stand von Schule 1 übernommen.')
        expect(wrapper.emitted('applied')).toBeUndefined()
    })
})
