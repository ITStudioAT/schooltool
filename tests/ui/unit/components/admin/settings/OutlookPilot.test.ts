import { fireEvent, render, screen, within } from '@testing-library/vue'
import axios from 'axios'
import { expect, it, vi } from 'vitest'
import OutlookPilot from '@/pages/admin/settings/components/OutlookPilot.vue'

vi.mock('axios', () => ({
    default: { get: vi.fn(), post: vi.fn(), isCancel: () => false },
}))

it('shows previously archived mail on page load without making a new Outlook request', async () => {
    vi.mocked(axios.get).mockResolvedValue({
        data: {
            accounts: ['example@cdgym.at'],
            archive: [{ slot: 1, messages: [{
                id: 21, sender: 'parent@example.test', subject: 'Fehlzeit am Montag', received: '2026-12-20T08:30:00Z',
            }] }],
        },
    })
    render(OutlookPilot, {
        global: {
            stubs: {
                VCard: { template: '<div><slot /></div>' },
                VBtn: { template: '<button><slot /></button>' },
                VTextField: true,
                VTable: { template: '<table><slot /></table>' },
            },
        },
    })

    const savedMail = await screen.findByRole('region', { name: 'Gespeicherte E-Mails zu Fehlzeiten' })
    expect(await within(savedMail).findByRole('cell', { name: 'Fehlzeit am Montag' })).toBeVisible()
    expect(within(savedMail).getByRole('cell', { name: 'parent@example.test' })).toBeVisible()
    expect(axios.post).not.toHaveBeenCalled()
})

it('opens Microsoft sign-in only after confirmation in the Schooltool dialog', async () => {
    vi.mocked(axios.post).mockClear()
    vi.mocked(axios.get).mockResolvedValue({ data: { accounts: ['example@cdgym.at'], archive: [] } })
    vi.mocked(axios.post).mockResolvedValue({ data: { status: 'opened' } })
    render(OutlookPilot, {
        global: {
            stubs: {
                VCard: { template: '<div><slot /></div>' },
                VBtn: { template: '<button><slot /></button>' },
                'v-dialog': { props: ['modelValue'], template: '<div v-if="modelValue" role="dialog"><slot /></div>' },
                VCardText: { template: '<div><slot /></div>' },
                VCardActions: { template: '<div><slot /></div>' },
                VSpacer: true,
                VTextField: true,
            },
        },
    })

    const settings = screen.getByText('Outlook-Postfächer').closest('details')!
    settings.open = true
    await fireEvent.click(await screen.findByText('Bei Microsoft anmelden'))
    const dialog = screen.getByRole('dialog')
    expect(dialog).toHaveTextContent('example@cdgym.at')
    expect(axios.post).not.toHaveBeenCalled()

    await fireEvent.click(within(dialog).getByText('Microsoft-Anmeldung öffnen'))
    expect(axios.post).toHaveBeenCalledWith('/admin/verwaltung/outlook/1/connect', null, expect.anything())
    expect(await within(dialog).findByText(/im geöffneten Microsoft-Fenster/)).toBeVisible()
})
