import { render, screen, within } from '@testing-library/vue'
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
