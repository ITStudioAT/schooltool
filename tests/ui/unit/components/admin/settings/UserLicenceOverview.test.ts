import { fireEvent, render, screen } from '@testing-library/vue'
import axios from 'axios'
import { beforeEach, expect, it, vi } from 'vitest'
import { createVuetify } from 'vuetify'
import { VBtn, VIcon, VPagination, VSheet } from 'vuetify/components'
import UserLicenceOverview from '@/pages/admin/settings/UserLicenceOverview.vue'

vi.mock('axios', () => ({ default: { get: vi.fn() } }))

function renderOverview() {
    return render(UserLicenceOverview, {
        global: {
            plugins: [createVuetify({ components: { VBtn, VIcon, VPagination, VSheet } })],
            stubs: { 'v-btn': VBtn, 'v-icon': VIcon },
        },
    })
}

function responsePage(page: number, name: string) {
    return {
        data: {
            data: [{ id: page, name, school_name: 'Beispielschule' }],
            meta: { current_page: page, last_page: 2, total: 2, from: page, to: page },
        },
    }
}

beforeEach(() => {
    vi.mocked(axios.get).mockReset()
})

it('fetches the next server page only when requested and replaces the previous rows', async () => {
    vi.mocked(axios.get)
        .mockResolvedValueOnce(responsePage(1, 'Alex Beispiel'))
        .mockResolvedValueOnce(responsePage(2, 'Robin Beispiel'))

    renderOverview()

    expect(await screen.findByRole('rowheader', { name: 'Alex Beispiel' })).toBeVisible()
    expect(axios.get).toHaveBeenCalledTimes(1)
    expect(screen.getByText('1–1 von 2 Benutzern')).toBeVisible()

    await fireEvent.click(screen.getByRole('button', { name: 'Next page' }))

    expect(await screen.findByRole('rowheader', { name: 'Robin Beispiel' })).toBeVisible()
    expect(screen.queryByRole('rowheader', { name: 'Alex Beispiel' })).not.toBeInTheDocument()
    expect(screen.getByText('2–2 von 2 Benutzern')).toBeVisible()
    expect(axios.get).toHaveBeenNthCalledWith(2, '/api/admin/user-licences/assigned-users?page=2')
})

it('retries the same page after an error and shows the empty state when no user is assigned', async () => {
    vi.mocked(axios.get)
        .mockRejectedValueOnce(new Error('synthetic request failure'))
        .mockResolvedValueOnce({ data: { data: [], meta: { current_page: 1, last_page: 1, total: 0 } } })

    renderOverview()

    expect(await screen.findByRole('alert')).toHaveTextContent('Benutzer konnten nicht geladen werden.')
    await fireEvent.click(screen.getByRole('button', { name: 'Erneut versuchen' }))

    expect(await screen.findByText('Keine Benutzer mit zugeordneter User-Lizenz.')).toBeVisible()
    expect(screen.queryByRole('navigation', { name: 'Seiten der Benutzerliste' })).not.toBeInTheDocument()
    expect(axios.get).toHaveBeenNthCalledWith(2, '/api/admin/user-licences/assigned-users?page=1')
})
