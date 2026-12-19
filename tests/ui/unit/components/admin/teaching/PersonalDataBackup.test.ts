import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import axios from 'axios'
import PersonalDataBackup from '@/pages/admin/teaching/settings/components/PersonalDataBackup.vue'
import PersonalBackupRecovery from '@/pages/admin/teaching/settings/components/PersonalBackupRecovery.vue'
import ProfileSecurityConfirmation from '@/pages/admin/profile/components/ProfileSecurityConfirmation.vue'

vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() } }))

const backup = { id: 17, created_at: '2026-09-10T10:00:00Z', summary: { courses: 2 }, mail_message: 'E-Mail versendet.' }
const review = {
    mapping_digest: 'a'.repeat(64),
    mappings: [{ kind: 'users', source_id: 8, target_id: 33, source_name: 'Anna Gesichert', target_name: 'Anna Wiederhergestellt' }],
    unresolved: { users: 0, imports: 0 },
    mapping_error: null,
    recovery_requested_at: null,
}

function renderPage() {
    const go = vi.fn()
    const wrapper = mount(PersonalDataBackup, {
        global: {
            mocks: { $router: { go } },
            stubs: {
                ProfileSecurityConfirmation: true,
                ItsGridBox: { template: '<section><slot /></section>' },
                'v-alert': { template: '<div><slot /></div>' },
                'v-btn': {
                    props: ['disabled', 'href'],
                    template: '<a v-if="href" :href="href"><slot /></a><button v-else :disabled="disabled"><slot /></button>',
                },
                'v-dialog': { props: ['modelValue'], template: '<div v-if="modelValue" role="dialog"><slot /></div>' },
                'v-card': { template: '<div><slot /></div>' },
                'v-card-title': { template: '<h2><slot /></h2>' },
                'v-card-text': { template: '<div><slot /></div>' },
                'v-card-actions': { template: '<div><slot /></div>' },
                'v-file-input': true,
            },
        },
    })

    function button(label: string) {
        return wrapper.findAll('button').find((entry) => entry.text() === label)!
    }

    return { wrapper, go, button }
}

describe('Personal teaching backups', () => {
    beforeEach(() => {
        vi.resetAllMocks()
        vi.mocked(axios.get).mockImplementation(async (url) => ({ data: { data: url.endsWith('/restore-review') ? review : [backup] } }))
    })

    it('requires a target-bound confirmation for downloads and opens a cancellable overwrite confirmation', async () => {
        const { wrapper, button, go } = renderPage()
        await flushPromises()

        expect(axios.get).toHaveBeenCalledWith('/api/admin/teaching/personal-backups')
        expect(wrapper.text()).toContain('2 Kurse')
        await button('Herunterladen').trigger('click')
        const security = wrapper.findComponent(ProfileSecurityConfirmation)
        expect(security.props()).toMatchObject({ modelValue: true, purpose: 'personal-teaching-backup-export', targetId: 17 })
        expect(wrapper.find('a').exists()).toBe(false)
        await button('Wiederherstellung prüfen').trigger('click')
        await flushPromises()
        expect(button('Hilfe der Administration anfordern')).toBeUndefined()
        expect(wrapper.find('[role="dialog"]').text()).toContain('Spätere Änderungen werden überschrieben')
        await button('Abbrechen').trigger('click')
        expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
        expect(axios.post).not.toHaveBeenCalled()
        expect(go).not.toHaveBeenCalled()
        wrapper.unmount()
    })

    it('submits the selected backup once after its security confirmation and reloads after restoring', async () => {
        const { wrapper, button, go } = renderPage()
        await flushPromises()
        vi.mocked(axios.post).mockResolvedValue({ data: { data: { restored: true } } })
        await button('Wiederherstellung prüfen').trigger('click')
        await flushPromises()
        expect(wrapper.text()).toContain('Anna Gesichert (ID 8) → Anna Wiederhergestellt (ID 33)')
        await button('Jetzt ersetzen und wiederherstellen').trigger('click')
        const confirmation = wrapper.findAllComponents(ProfileSecurityConfirmation).find((component) => component.props('purpose') === 'personal-teaching-backup-restore')!
        expect(confirmation.props()).toMatchObject({ modelValue: true, targetId: 17, context: { mapping_digest: review.mapping_digest } })
        expect(axios.post).not.toHaveBeenCalled()
        confirmation.vm.$emit('confirmed')
        await flushPromises()

        expect(axios.post).toHaveBeenCalledExactlyOnceWith('/api/admin/teaching/personal-backups/17/restore', { confirm_restore: true })
        expect(go).toHaveBeenCalledExactlyOnceWith(0)
        expect(button('Jetzt ersetzen und wiederherstellen').attributes('disabled')).toBeDefined()
        wrapper.unmount()
    })

    it('keeps confirmation open with an understandable validation failure and does not reload', async () => {
        const { wrapper, button, go } = renderPage()
        await flushPromises()
        vi.mocked(axios.post).mockRejectedValue({ response: { data: { errors: { backup: ['Ein benötigtes Schülerkonto fehlt.'] } } } })
        await button('Wiederherstellung prüfen').trigger('click')
        await flushPromises()
        await button('Jetzt ersetzen und wiederherstellen').trigger('click')
        const confirmation = wrapper.findAllComponents(ProfileSecurityConfirmation).find((component) => component.props('purpose') === 'personal-teaching-backup-restore')!
        confirmation.vm.$emit('confirmed')
        await flushPromises()

        expect(wrapper.find('[role="dialog"]').text()).toContain('Ein benötigtes Schülerkonto fehlt.')
        expect(go).not.toHaveBeenCalled()
        expect(button('Abbrechen').attributes('disabled')).toBeUndefined()
        wrapper.unmount()
    })

    it('retains the created backup when email fails and offers a manual download', async () => {
        const { wrapper, button } = renderPage()
        await flushPromises()
        vi.mocked(axios.post).mockResolvedValue({ data: { data: { ...backup, id: 18, mail_status: 'failed', mail_message: 'E-Mail fehlgeschlagen. Bitte herunterladen.' } } })
        await button('Sicherung erstellen').trigger('click')
        await flushPromises()

        expect(axios.post).toHaveBeenCalledExactlyOnceWith('/api/admin/teaching/personal-backups')
        expect(wrapper.text()).toContain('E-Mail fehlgeschlagen. Bitte herunterladen.')
        await button('Herunterladen').trigger('click')
        expect(wrapper.findComponent(ProfileSecurityConfirmation).props('targetId')).toBe(18)
        wrapper.unmount()
    })

    it('uploads a saved file without restoring it automatically', async () => {
        const { wrapper, button, go } = renderPage()
        await flushPromises()
        await button('Sicherungsdatei importieren').trigger('click')
        const file = new File(['encrypted'], 'unterricht.schooltool')
        wrapper.vm.file = file
        await wrapper.vm.$nextTick()
        vi.mocked(axios.post).mockResolvedValue({ data: { data: { ...backup, id: 19 } } })
        await button('Sicherungsdatei hochladen').trigger('click')
        await flushPromises()

        expect(axios.post).toHaveBeenCalledTimes(1)
        const [url, form] = vi.mocked(axios.post).mock.calls[0]
        expect(url).toBe('/api/admin/teaching/personal-backups/import')
        const uploaded = (form as FormData).get('backup') as File
        expect(uploaded.name).toBe('unterricht.schooltool')
        expect(await uploaded.text()).toBe('encrypted')
        expect(go).not.toHaveBeenCalled()
        expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
        wrapper.unmount()
    })

    it('requests administrative student mapping without restoring or sending a message automatically', async () => {
        const requestedAt = '2026-09-10T12:00:00Z'
        const blockedReview = { ...review, mappings: [], unresolved: { users: 1, imports: 1 } }
        vi.mocked(axios.get).mockImplementation(async (url) => ({
            data: { data: url.endsWith('/restore-review') ? blockedReview : [{ ...backup }] },
        }))
        const { wrapper, button, go } = renderPage()
        await flushPromises()
        expect(button('Hilfe der Administration anfordern')).toBeUndefined()
        await button('Wiederherstellung prüfen').trigger('click')
        await flushPromises()
        expect(button('Jetzt ersetzen und wiederherstellen')).toBeUndefined()
        vi.mocked(axios.post).mockResolvedValue({ data: { data: { recovery_requested_at: requestedAt } } })
        await button('Hilfe der Administration anfordern').trigger('click')
        await flushPromises()

        expect(axios.post).toHaveBeenCalledExactlyOnceWith('/api/admin/teaching/personal-backups/17/request-recovery')
        expect(wrapper.find('[role="dialog"]').text()).toContain('Ihre Anfrage liegt in Schooltool vor.')
        expect(button('Hilfe der Administration anfordern')).toBeUndefined()

        vi.mocked(axios.get).mockResolvedValueOnce({ data: { data: { ...review, recovery_requested_at: requestedAt } } })
        await button('Erneut prüfen').trigger('click')
        await flushPromises()
        expect(button('Jetzt ersetzen und wiederherstellen').attributes('disabled')).toBeUndefined()
        expect(go).not.toHaveBeenCalled()
        wrapper.unmount()
    })

    it('omits the storage details and removes only the backup explicitly confirmed by its owner', async () => {
        vi.mocked(axios.get).mockResolvedValueOnce({
            data: {
                data: [{ ...backup, recovery_requested_at: null }, { ...backup, id: 18, recovery_requested_at: '2026-09-10T12:00:00Z' }],
                limits: { count: 20, bytes: 268435456 },
            },
        })
        vi.mocked(axios.delete).mockResolvedValue({ status: 204 })
        const { wrapper, button } = renderPage()
        await flushPromises()

        expect(wrapper.findAll('summary').map((summary) => summary.text())).not.toContain('Inhalt und Speichergrenzen')
        expect(wrapper.findAll('article')[1].findAll('button').find((entry) => entry.text() === 'Löschen')?.attributes('disabled')).toBeDefined()
        await button('Löschen').trigger('click')
        const confirmation = wrapper.findAllComponents(ProfileSecurityConfirmation).find((component) => component.props('purpose') === 'personal-teaching-backup-delete')!
        expect(confirmation.props()).toMatchObject({ modelValue: true, targetId: 17 })
        expect(axios.delete).not.toHaveBeenCalled()
        confirmation.vm.$emit('confirmed')
        await flushPromises()

        expect(axios.delete).toHaveBeenCalledExactlyOnceWith('/api/admin/teaching/personal-backups/17')
        expect(wrapper.findAll('article')).toHaveLength(1)
        expect(wrapper.find('article').text()).toContain('Hilfe bei der Schülerzuordnung wurde angefordert.')
        wrapper.unmount()
    })
})

it('holds an administrator’s exact student mapping until the scoped confirmation succeeds', async () => {
    vi.resetAllMocks()
    vi.mocked(axios.get).mockResolvedValue({ data: {
        data: [{ id: 17, owner_name: 'Lehrkraft', missing: { users: [], imports: [] }, student_mappings: { 8: 33 }, import_mappings: {} }],
        meta: { student_options: [], import_options: [] },
    } })
    vi.mocked(axios.post).mockResolvedValue({ data: { data: { resolved: true } } })
    const wrapper = mount(PersonalBackupRecovery, { global: { stubs: {
        ProfileSecurityConfirmation: true,
        ItsGridBox: { template: '<section><slot /></section>' },
        'v-alert': { template: '<div><slot /></div>' },
        'v-btn': { props: ['disabled'], template: '<button :disabled="disabled"><slot /></button>' },
        'v-checkbox': { props: ['modelValue'], template: '<input type="checkbox" :checked="modelValue" @change="$emit(\'update:modelValue\', $event.target.checked)">' },
    } } })
    await flushPromises()
    await wrapper.get('input').setValue(true)
    await wrapper.findAll('button').find((entry) => entry.text() === 'Zuordnung freigeben')!.trigger('click')

    const confirmation = wrapper.getComponent(ProfileSecurityConfirmation)
    const context = { student_mappings: { 8: 33 }, import_mappings: {}, confirm_identity: true }
    expect(confirmation.props()).toMatchObject({ modelValue: true, purpose: 'personal-teaching-backup-mapping', targetId: 17, context })
    expect(axios.post).not.toHaveBeenCalled()
    confirmation.vm.$emit('confirmed')
    await flushPromises()
    expect(axios.post).toHaveBeenCalledExactlyOnceWith('/api/admin/teaching/personal-backup-recovery/17/resolve', context)
    wrapper.unmount()
})
