import { fireEvent, render, screen, within } from '@testing-library/vue'
import axios from 'axios'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import SchoolLicencesOverview from '@/pages/admin/settings/components/SchoolLicencesOverview.vue'

vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn() } }))

function renderOverview() {
    return render(SchoolLicencesOverview, {
        global: {
            stubs: {
                'v-sheet': { template: '<div><slot /></div>' },
                'v-btn': {
                    props: { type: { type: String, default: 'button' } },
                    template: '<button :type="type"><slot /></button>',
                },
                'v-dialog': {
                    props: ['modelValue'],
                    template: '<div v-if="modelValue" role="dialog"><slot /></div>',
                },
                'v-card': { template: '<div><slot /></div>' },
                'v-card-title': { template: '<h2><slot /></h2>' },
                'v-card-text': { template: '<div><slot /></div>' },
                'v-card-actions': { template: '<div><slot /></div>' },
                'v-menu': {
                    data: () => ({ open: false }),
                    template: `<div>
                        <slot name="activator" :props="{ onClick: () => open = !open, 'aria-expanded': String(open) }" />
                        <div v-if="open" @click="open = false"><slot /></div>
                    </div>`,
                },
                'v-list': { template: '<div><slot /></div>' },
                'v-list-item': {
                    props: ['title', 'subtitle'],
                    template: '<button type="button">{{ title }} {{ subtitle }}</button>',
                },
                'v-autocomplete': {
                    props: ['items', 'modelValue', 'label'],
                    emits: ['update:modelValue'],
                    template: `<label>{{ label }}
                        <select :value="modelValue" @change="$emit('update:modelValue', Number($event.target.value))">
                            <option value="">Bitte wählen</option>
                            <option v-for="item in items" :key="item.id" :value="item.id">{{ item.label }}</option>
                        </select>
                    </label>`,
                },
                'v-text-field': {
                    props: ['modelValue', 'label', 'type'],
                    emits: ['update:modelValue'],
                    template: `<label>{{ label }}
                        <input :type="type" :value="modelValue" @input="$emit('update:modelValue', $event.target.value)">
                    </label>`,
                },
                ProfileSecurityConfirmation: {
                    props: ['modelValue'],
                    emits: ['update:modelValue', 'confirmed'],
                    template: `<button v-if="modelValue" type="button"
                        @click="$emit('update:modelValue', false); $emit('confirmed')">Bestätigen</button>`,
                },
                SchoolAdminSetupPassword: {
                    props: ['details'],
                    template: '<p v-if="details">Startkennwort verfügbar</p>',
                },
            },
        },
    })
}

beforeEach(() => {
    vi.mocked(axios.get).mockReset()
    vi.mocked(axios.post).mockReset()
})

afterEach(() => {
    vi.useRealTimers()
})

function schoolList(schools) {
    return { data: { data: schools, meta: { last_page: 1 } } }
}

function mockAssignedLicence() {
    const licence = { id: 11, school_licence_id: 91, name: 'Unterricht', school_licence_enabled: true, valid_until: '2020-07-31' }
    const school = { id: 2, long_name: 'Schule Süd', short_name: 'SS', licences: [licence] }
    vi.mocked(axios.get).mockResolvedValueOnce(schoolList([school]))

    return school
}

describe('SchoolLicencesOverview', () => {
    it('shows schools from every page and filters by name or abbreviation without hiding schools without licences', async () => {
        vi.mocked(axios.get).mockImplementation(async (url) => {
            if (url === '/api/admin/schools?page=1') {
                return {
                    data: {
                        data: [{
                            id: 1,
                            long_name: 'Schule Nord',
                            short_name: 'SN',
                            licences: [
                                {
                                    id: 10,
                                    name: 'Stundenplan',
                                    long_name: 'Planung von Unterrichtsstunden',
                                    school_licence_enabled: true,
                                    valid_until: '2020-07-31',
                                },
                                { id: 11, name: 'Unterricht', school_licence_enabled: true, valid_until: null },
                                { id: 12, name: 'Persönliche Lizenz', school_licence_enabled: false },
                            ],
                        }],
                        meta: { last_page: 2 },
                    },
                }
            }
            if (url === '/api/admin/schools?page=2') {
                return {
                    data: {
                        data: [{ id: 2, long_name: 'Schule Süd', short_name: 'SÜD', licences: [] }],
                        meta: { last_page: 2 },
                    },
                }
            }
            throw new Error('Unexpected request')
        })
        renderOverview()

        const north = within(await screen.findByRole('row', { name: /Schule Nord/ }))
        expect(north.getByText('Stundenplan')).toBeVisible()
        expect(north.queryByText('Planung von Unterrichtsstunden')).not.toBeInTheDocument()
        expect(north.getByText('Abgelaufen')).toBeVisible()
        expect(north.getByText('Unbefristet')).toBeVisible()
        expect(north.queryByText('Persönliche Lizenz')).not.toBeInTheDocument()
        expect(within(screen.getByRole('row', { name: /Schule Süd/ })).getByText('Keine Schullizenzen')).toBeVisible()

        const search = screen.getByRole('searchbox', { name: 'Schulen suchen' })
        await fireEvent.update(search, '  sud  ')
        expect(screen.getByRole('row', { name: /Schule Süd/ })).toBeVisible()
        expect(screen.queryByRole('row', { name: /Schule Nord/ })).not.toBeInTheDocument()

        await fireEvent.update(search, 'nord')
        expect(screen.getByRole('row', { name: /Schule Nord/ })).toBeVisible()

        await fireEvent.update(search, 'unbekannt')
        expect(screen.getByText('Keine Schulen gefunden.')).toBeVisible()

        await fireEvent.update(search, '')
        expect(screen.getByRole('status')).toHaveTextContent('2 von 2 Schulen')
    })

    it('does not present a failed request as an empty list and allows retrying', async () => {
        vi.mocked(axios.get).mockRejectedValue(new Error('network error'))
        renderOverview()

        expect(await screen.findByRole('alert')).toHaveTextContent('konnten nicht geladen werden')
        expect(screen.queryByText('Keine Schulen vorhanden.')).not.toBeInTheDocument()

        vi.mocked(axios.get).mockResolvedValue({ data: { data: [], meta: { last_page: 1 } } })
        await fireEvent.click(screen.getByRole('button', { name: 'Erneut versuchen' }))

        expect(await screen.findByText('Keine Schulen vorhanden.')).toBeVisible()
        expect(screen.queryByRole('alert')).not.toBeInTheDocument()
    })

    it('offers only school licences not already attached to the selected school and refreshes the row after assigning', async () => {
        const school = {
            id: 1, long_name: 'Schule Nord', short_name: 'SN',
            licences: [
                { id: 10, name: 'Stundenplan', school_licence_enabled: true },
                { id: 12, name: 'Moduleinstellung', school_licence_enabled: false },
            ],
        }
        vi.mocked(axios.get)
            .mockResolvedValueOnce(schoolList([school]))
            .mockResolvedValueOnce(schoolList([{ ...school, licences: [
                ...school.licences, { id: 11, name: 'Unterricht', school_licence_enabled: true },
            ] }]))
        vi.mocked(axios.post)
            .mockResolvedValueOnce({ data: [
                { id: 10, long_name: 'Stundenplan', school_licence_assignable: true },
                { id: 11, long_name: 'Unterricht', school_licence_assignable: true },
                { id: 12, long_name: 'Moduleinstellung', school_licence_assignable: true },
                { id: 13, long_name: 'Userlizenz', school_licence_assignable: false },
            ] })
            .mockResolvedValueOnce({ data: [] })
        renderOverview()

        await fireEvent.click(await screen.findByRole('button', { name: 'Lizenz hinzufügen: Schule Nord' }))
        const select = await screen.findByRole('combobox', { name: 'Schullizenz' })
        expect(within(select).getAllByRole('option').map((option) => option.textContent)).toEqual([
            'Bitte wählen', 'Unterricht',
        ])
        await fireEvent.update(select, '11')
        await fireEvent.click(screen.getByRole('button', { name: 'Lizenz zuweisen' }))

        expect(axios.post).toHaveBeenLastCalledWith('/api/admin/schools/add_licence', {
            data: { school_id: 1, licence_id: 11, valid_until: null, only_unassigned: true },
        })
        const row = within(await screen.findByRole('row', { name: /Schule Nord.*Unterricht/ }))
        expect(row.getByText('Unterricht')).toBeVisible()
    })

    it('shows the saved validity and opens the prefilled date field only when requested', async () => {
        const school = mockAssignedLicence()
        vi.mocked(axios.post).mockResolvedValue({ data: [] })
        vi.mocked(axios.get).mockResolvedValueOnce(schoolList([{
            ...school, licences: [{ ...school.licences[0], valid_until: '2099-07-31' }],
        }]))
        renderOverview()

        await fireEvent.click(await screen.findByRole('button', { name: /Lizenz bearbeiten: Unterricht.*Schule Süd/ }))
        const dialog = within(screen.getByRole('dialog', { name: 'Schullizenz bearbeiten' }))
        expect(dialog.queryByText('Erweiterte Vergabeeinstellungen')).not.toBeInTheDocument()
        expect(dialog.queryByLabelText('Datum')).not.toBeInTheDocument()
        expect(dialog.getByRole('button', { name: 'Speichern' })).toBeDisabled()

        await fireEvent.click(dialog.getByRole('button', { name: 'Gültig bis: 31.07.2020' }))
        await fireEvent.click(dialog.getByRole('menuitem', { name: 'Bis Datum' }))
        const validity = dialog.getByLabelText('Datum')
        expect(validity).toHaveValue('2020-07-31')
        await fireEvent.update(validity, '')
        expect(dialog.getByRole('button', { name: 'Speichern' })).toBeDisabled()

        await fireEvent.update(validity, '2099-07-31')
        await fireEvent.click(dialog.getByRole('button', { name: 'Speichern' }))

        expect(axios.post).toHaveBeenCalledExactlyOnceWith('/api/admin/schools/add_licence', {
            data: { school_id: 2, licence_id: 11, school_licence_id: 91, valid_until: '2099-07-31' },
        })
        expect(await screen.findByText('Aktiv')).toBeVisible()
        expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    })

    it.each([
        ['2027-07-31T12:00:00Z', '31.07.2027', '2027-07-31'],
        ['2027-07-31T22:00:00Z', '31.07.2028', '2028-07-31'],
    ])('offers the correct schoolyear end at %s', async (now, label, date) => {
        vi.useFakeTimers({ toFake: ['Date'] })
        vi.setSystemTime(new Date(now))
        const school = mockAssignedLicence()
        vi.mocked(axios.get).mockResolvedValueOnce(schoolList([school]))
        vi.mocked(axios.post).mockResolvedValue({ data: [] })
        renderOverview()

        await fireEvent.click(await screen.findByRole('button', { name: /Lizenz bearbeiten: Unterricht.*Schule Süd/ }))
        const dialog = within(screen.getByRole('dialog', { name: 'Schullizenz bearbeiten' }))
        await fireEvent.click(dialog.getByRole('button', { name: 'Gültig bis: 31.07.2020' }))
        await fireEvent.click(dialog.getByRole('menuitem', { name: `Bis Schuljahresende ${label}` }))
        expect(dialog.getByRole('button', { name: `Gültig bis: Bis Schuljahresende · ${label}` })).toBeVisible()
        expect(dialog.queryByLabelText('Datum')).not.toBeInTheDocument()
        await fireEvent.click(dialog.getByRole('button', { name: 'Speichern' }))

        expect(axios.post).toHaveBeenCalledExactlyOnceWith('/api/admin/schools/add_licence', {
            data: { school_id: 2, licence_id: 11, school_licence_id: 91, valid_until: date },
        })
    })

    it('does not remove an assignment before confirmation, and shows a blocked removal without changing the list', async () => {
        const school = mockAssignedLicence()
        vi.mocked(axios.get).mockResolvedValueOnce(schoolList([{ ...school, licences: [] }]))
        const message = 'Lizenz kann nicht entfernt werden, solange noch Benutzerlizenzen vorhanden sind.'
        vi.mocked(axios.post)
            .mockRejectedValueOnce({ response: { status: 422, data: { message } } })
            .mockResolvedValueOnce({ data: [] })
        renderOverview()

        const edit = await screen.findByRole('button', { name: /Lizenz bearbeiten: Unterricht.*Schule Süd/ })
        await fireEvent.click(edit)
        await fireEvent.click(screen.getByRole('button', { name: 'Lizenz entfernen' }))
        expect(axios.post).not.toHaveBeenCalled()
        await fireEvent.click(screen.getByRole('button', { name: 'Abbrechen' }))
        expect(axios.post).not.toHaveBeenCalled()

        await fireEvent.click(edit)
        await fireEvent.click(screen.getByRole('button', { name: 'Lizenz entfernen' }))
        await fireEvent.click(screen.getByRole('button', { name: 'Endgültig entfernen' }))
        expect(axios.post).toHaveBeenLastCalledWith('/api/admin/schools/delete_licence', { school_licence_id: 91 })
        expect(await screen.findByRole('alert')).toHaveTextContent(message)
        expect(screen.getByText('Abgelaufen')).toBeVisible()

        await fireEvent.click(screen.getByRole('button', { name: 'Endgültig entfernen' }))
        expect(await screen.findByText('Keine Schullizenzen')).toBeVisible()
        expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    })

    it('creates a school with the selected licence only after security confirmation', async () => {
        vi.mocked(axios.get)
            .mockResolvedValueOnce(schoolList([]))
            .mockResolvedValueOnce(schoolList([{
                id: 2, long_name: 'Schule Süd', short_name: 'SS',
                licences: [{ id: 11, name: 'Unterricht', school_licence_enabled: true, valid_until: '2028-07-31' }],
            }]))
        vi.mocked(axios.post)
            .mockResolvedValueOnce({ data: [{ id: 11, long_name: 'Unterricht', school_licence_assignable: true }] })
            .mockResolvedValueOnce({ data: { setup_account_email: 'admin@example.test', setup_password: 'synthetic-result' } })
        renderOverview()

        await fireEvent.click(screen.getByRole('button', { name: 'Schule + Lizenz hinzufügen' }))
        await fireEvent.update(screen.getByLabelText('Schulname'), 'Schule Süd')
        await fireEvent.update(screen.getByLabelText('Kürzel'), 'SS')
        await fireEvent.update(screen.getByLabelText('E-Mail der Schule'), 'school@example.test')
        await fireEvent.update(await screen.findByRole('combobox', { name: 'Schullizenz' }), '11')
        await fireEvent.update(screen.getByLabelText('Gültig bis (optional)'), '2028-07-31')
        await fireEvent.click(screen.getByRole('button', { name: 'Schule anlegen' }))
        expect(axios.post).toHaveBeenCalledTimes(1)

        await fireEvent.click(screen.getByRole('button', { name: 'Bestätigen' }))

        expect(axios.post).toHaveBeenLastCalledWith('/api/admin/schools', {
            long_name: 'Schule Süd', short_name: 'SS', email: 'school@example.test', is_selectable: true,
            initial_licence: { licence_id: 11, valid_until: '2028-07-31' },
        })
        expect(await screen.findByText('Startkennwort verfügbar')).toBeVisible()
        expect(await screen.findByRole('row', { name: /Schule Süd.*Unterricht/ })).toBeVisible()
    })
})
