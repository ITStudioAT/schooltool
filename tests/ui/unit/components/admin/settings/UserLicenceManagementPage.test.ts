import { createTestingPinia } from '@pinia/testing'
import { fireEvent, render, screen, waitFor, within } from '@testing-library/vue'
import { flushPromises } from '@vue/test-utils'
import axios from 'axios'
import { defineComponent, h } from 'vue'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import UserLicenceManagement from '@/pages/admin/settings/UserLicenceManagement.vue'
import UserLicenceOverview from '@/pages/admin/settings/UserLicenceOverview.vue'

vi.mock('axios', () => ({
    default: {
        get: vi.fn(),
        post: vi.fn(),
        put: vi.fn(),
        delete: vi.fn(),
        isCancel: vi.fn(() => false),
    },
}))

// Wayfinder-Modul wird echt (generiert von Sols Routen) verwendet; nur HTTP wird gemockt.

type GrantPeriod = { valid_from: string, valid_until: string } | null
type MockUser = { id: number, name: string, email: string, eligible: boolean, grant: GrantPeriod }
type MockModel = { id: number, licence_id: number, module_name: string, name: string, role_names: string[] }

function deferred<T>() {
    let resolve!: (value: T) => void
    let reject!: (reason?: unknown) => void
    const promise = new Promise<T>((res, rej) => {
        resolve = res
        reject = rej
    })
    return { promise, resolve, reject }
}

function indexFixture() {
    return {
        models: [
            { id: 5, licence_id: 10, module_name: 'Mentoring', name: 'Mentor Pool', role_names: ['mentor'] },
        ] as MockModel[],
        modules: [
            { id: 10, name: 'Mentoring' },
            { id: 11, name: 'Beratung' },
        ],
        roles: ['teacher', 'admin', 'mentor'],
        schools: [
            { id: 1, name: 'Synthetische Schule Nord' },
            { id: 2, name: 'Beispielschule Süd' },
        ],
    }
}

let usersBySchool: Record<number, MockUser[]> = {}

function seedUsers() {
    usersBySchool = {
        1: [
            { id: 101, name: 'Ada Synthese', email: 'ada@example.test', eligible: true, grant: null },
            {
                id: 102,
                name: 'Ben Beispiel',
                email: 'ben@example.test',
                eligible: true,
                grant: { valid_from: '2026-09-01', valid_until: '2027-07-31' },
            },
            { id: 103, name: 'Cem OhneRolle', email: 'cem@example.test', eligible: false, grant: null },
            {
                id: 104,
                name: 'Dora Wechsel',
                email: 'dora@example.test',
                eligible: false,
                grant: { valid_from: '2026-08-01', valid_until: '2027-01-31' },
            },
        ],
        2: [
            { id: 201, name: 'Clara Nord', email: 'clara@example.test', eligible: true, grant: null },
            {
                id: 202,
                name: 'Paul Sued',
                email: 'paul@example.test',
                eligible: true,
                grant: { valid_from: '2026-01-15', valid_until: '2026-12-31' },
            },
        ],
    }
}

function defaultGetImplementation(rawUrl: unknown) {
    const url = String(rawUrl)
    if (url.includes('/users')) {
        const parsed = new URL(url, 'http://localhost')
        const segments = parsed.pathname.split('/')
        const schoolId = Number(segments[segments.indexOf('schools') + 1])
        const search = (parsed.searchParams.get('search') || '').toLowerCase()
        const filtered = (usersBySchool[schoolId] || []).filter(
            (user) => !search || user.name.toLowerCase().includes(search) || user.email.toLowerCase().includes(search),
        )
        return Promise.resolve({
            data: {
                data: filtered.map((user) => ({ ...user, grant: user.grant ? { ...user.grant } : null })),
                meta: { current_page: Number(parsed.searchParams.get('page') || 1), last_page: 1 },
            },
        })
    }

    return Promise.resolve({ data: indexFixture() })
}

function defaultPutImplementation(rawUrl: unknown, body?: unknown) {
    const url = String(rawUrl)
    const grantMatch = url.match(/\/api\/admin\/user-licences\/\d+\/schools\/(\d+)\/users\/(\d+)$/)
    if (grantMatch) {
        const schoolId = Number(grantMatch[1])
        const userId = Number(grantMatch[2])
        const target = usersBySchool[schoolId]?.find((user) => user.id === userId)
        if (target) {
            const dates = body as GrantPeriod
            target.grant = { valid_from: dates!.valid_from, valid_until: dates!.valid_until }
        }
        return Promise.resolve({ data: { ok: true } })
    }

    return Promise.resolve({ data: null })
}

function defaultDeleteImplementation(rawUrl: unknown) {
    const url = String(rawUrl)
    const revokeMatch = url.match(/\/api\/admin\/user-licences\/\d+\/schools\/(\d+)\/users\/(\d+)$/)
    if (revokeMatch) {
        const schoolId = Number(revokeMatch[1])
        const userId = Number(revokeMatch[2])
        const target = usersBySchool[schoolId]?.find((user) => user.id === userId)
        if (target) target.grant = null
    }
    return Promise.resolve({ data: { ok: true } })
}

const VBtnStub = defineComponent({
    inheritAttrs: false,
    props: {
        type: { type: String, default: 'button' },
        disabled: Boolean,
        loading: Boolean,
        icon: { type: String, default: '' },
    },
    emits: ['click'],
    setup(props, { slots, attrs, emit }) {
        return () => h('button', {
            ...attrs,
            type: props.type,
            disabled: Boolean(props.disabled || props.loading),
            onClick: (event: MouseEvent) => emit('click', event),
        }, slots.default ? slots.default() : props.icon || '')
    },
})

const VSelectStub = defineComponent({
    inheritAttrs: false,
    props: {
        modelValue: { type: [String, Number, Array], default: null },
        items: { type: Array, default: () => [] },
        label: { type: String, default: '' },
        multiple: Boolean,
        disabled: Boolean,
    },
    emits: ['update:modelValue'],
    setup(props, { emit }) {
        const itemValue = (item: any) => (item && typeof item === 'object' ? item.value : item)
        const itemTitle = (item: any) => (item && typeof item === 'object' ? item.title : item)

        return () => {
            if (props.multiple) {
                const selected = Array.isArray(props.modelValue) ? props.modelValue : []
                return h('div', { role: 'group', 'aria-label': props.label }, props.items.map((item: any) => {
                    const value = itemValue(item)
                    return h('label', { key: String(value) }, [
                        h('input', {
                            type: 'checkbox',
                            value: String(value),
                            checked: selected.includes(value),
                            disabled: props.disabled,
                            onChange: () => {
                                const next = selected.includes(value)
                                    ? selected.filter((entry) => entry !== value)
                                    : [...selected, value]
                                emit('update:modelValue', next)
                            },
                        }),
                        ` ${itemTitle(item)}`,
                    ])
                }))
            }

            return h('select', {
                'aria-label': props.label,
                disabled: props.disabled,
                value: props.modelValue === null || props.modelValue === undefined ? '' : String(props.modelValue),
                onChange: (event: Event) => {
                    const rawValue = (event.target as HTMLSelectElement).value
                    const match = props.items.find((item: any) => String(itemValue(item)) === rawValue)
                    emit('update:modelValue', match !== undefined ? itemValue(match) : rawValue)
                },
            }, [
                h('option', { value: '' }, 'Bitte wählen'),
                ...props.items.map((item: any) =>
                    h('option', { key: String(itemValue(item)), value: String(itemValue(item)) }, itemTitle(item))),
            ])
        }
    },
})

const VTextFieldStub = defineComponent({
    inheritAttrs: false,
    props: {
        modelValue: { type: String, default: '' },
        label: { type: String, default: '' },
        type: { type: String, default: 'text' },
        placeholder: { type: String, default: '' },
        disabled: Boolean,
    },
    emits: ['update:modelValue'],
    setup(props, { emit }) {
        return () => h('input', {
            type: props.type,
            'aria-label': props.label,
            placeholder: props.placeholder,
            disabled: props.disabled,
            value: props.modelValue ?? '',
            onInput: (event: Event) => emit('update:modelValue', (event.target as HTMLInputElement).value),
        })
    },
})

const VDialogStub = defineComponent({
    inheritAttrs: false,
    props: { modelValue: Boolean },
    setup(props, { slots, attrs }) {
        return () => props.modelValue
            ? h('div', { ...attrs, role: 'dialog', 'aria-modal': 'true' }, slots.default ? slots.default() : [])
            : null
    },
})

const globalStubs = {
    RouterLink: { template: '<a><slot /></a>' },
    'v-container': { template: '<div><slot /></div>' },
    'v-sheet': { template: '<div><slot /></div>' },
    'v-card': { template: '<div><slot /></div>' },
    'v-card-text': { template: '<div><slot /></div>' },
    'v-alert': { template: '<div><slot /></div>' },
    'v-chip': { template: '<span><slot /></span>' },
    'v-icon': { template: '<i />' },
    'v-btn': VBtnStub,
    'v-select': VSelectStub,
    'v-text-field': VTextFieldStub,
    'v-dialog': VDialogStub,
    'v-pagination': true,
    AdminSectionHero: { props: ['title'], template: '<header class="hero-stub"><h1>{{ title }}</h1></header>' },
    AdminTilePageHeader: { props: ['title'], template: '<header class="tile-header-stub"><h1>{{ title }}</h1></header>' },
}

function renderPage(options: { tileNavigation?: boolean, fromOverview?: boolean } = {}) {
    return render(options.fromOverview ? UserLicenceOverview : UserLicenceManagement, {
        global: {
            plugins: [
                createTestingPinia({
                    stubActions: true,
                    initialState: {
                        AdminAdminStore: {
                            config: {
                                is_auth: true,
                                roles: ['super_admin'],
                                admin_tile_navigation_enabled: Boolean(options.tileNavigation),
                            },
                        },
                    },
                }),
            ],
            stubs: globalStubs,
        },
    })
}

beforeEach(() => {
    vi.clearAllMocks()
    seedUsers()
    vi.mocked(axios.get).mockImplementation(defaultGetImplementation)
    vi.mocked(axios.put).mockImplementation(defaultPutImplementation)
    vi.mocked(axios.delete).mockImplementation(defaultDeleteImplementation)
    vi.mocked(axios.post).mockResolvedValue({ data: null })
})

describe('UserLicenceManagement page', () => {
    it('zeigt die beiden gleichrangigen Tabs immer sichtbar mit Vergabe als Standard und bestehenden Vergaben ohne Suchtext', async () => {
        renderPage({ tileNavigation: true })

        expect(screen.getByRole('heading', { name: 'User-Lizenzen', level: 1 })).toBeInTheDocument()
        const modelsTab = screen.getByRole('tab', { name: 'Lizenzmodelle' })
        const assignmentTab = screen.getByRole('tab', { name: 'Vergabe' })
        expect(modelsTab).toBeVisible()
        expect(assignmentTab).toBeVisible()
        expect(assignmentTab).toHaveAttribute('aria-selected', 'true')
        expect(modelsTab).toHaveAttribute('aria-selected', 'false')

        expect(await screen.findByText('Ben Beispiel')).toBeInTheDocument()
        expect(screen.getByText('Gültig von 01.09.2026 bis 31.07.2027')).toBeInTheDocument()

        const userRequests = vi.mocked(axios.get).mock.calls
            .map((call) => String(call[0]))
            .filter((url) => url.includes('/users'))
        expect(userRequests[0]).toContain('/api/admin/user-licences/5/schools/1/users')
        expect(userRequests[0]).toContain('include_eligible=1')
        expect(userRequests[0]).not.toMatch(/[?&]search=[^&]/)
    })

    it('vergibt eine User-Lizenz an die markierten berechtigten Konten, auch wenn noch keine Vergabe vorhanden ist', async () => {
        usersBySchool[1] = [
            usersBySchool[1][0],
            { id: 105, name: 'Eva Muster', email: 'eva@example.test', eligible: true, grant: null },
            usersBySchool[1][2],
        ]
        renderPage()

        const ada = await screen.findByRole('checkbox', { name: 'Ada Synthese für die Lizenzvergabe auswählen' })
        const eva = screen.getByRole('checkbox', { name: 'Eva Muster für die Lizenzvergabe auswählen' })
        expect(screen.getAllByRole('checkbox')).toHaveLength(2)
        expect(screen.getByRole('button', { name: 'Auswahl vergeben (0)' })).toBeDisabled()
        await fireEvent.click(ada)
        await fireEvent.click(eva)
        await fireEvent.click(screen.getByRole('button', { name: 'Auswahl vergeben (2)' }))

        const dialog = screen.getByRole('dialog', { name: 'User-Lizenzen vergeben' })
        expect(within(dialog).getByRole('list', { name: 'Ausgewählte Konten' })).toHaveTextContent('Ada Synthese')
        expect(within(dialog).getByRole('list', { name: 'Ausgewählte Konten' })).toHaveTextContent('Eva Muster')
        await fireEvent.update(within(dialog).getByLabelText('Gültig von'), '2027-01-01')
        await fireEvent.update(within(dialog).getByLabelText('Gültig bis'), '2027-12-31')
        const submit = within(dialog).getByRole('button', { name: 'Lizenzen vergeben' })
        vi.mocked(axios.post).mockRejectedValueOnce({ response: { data: { message: 'Vergabe nicht möglich.' } } })
        await fireEvent.click(submit)
        expect(await within(dialog).findByRole('alert')).toHaveTextContent('Vergabe nicht möglich.')

        vi.mocked(axios.post).mockImplementationOnce(async () => {
            usersBySchool[1][0].grant = { valid_from: '2027-01-01', valid_until: '2027-12-31' }
            usersBySchool[1][1].grant = { ...usersBySchool[1][0].grant }
            return { data: { granted: 2 } }
        })
        await fireEvent.click(submit)

        expect(await screen.findByText('2 User-Lizenzen vergeben.')).toBeVisible()
        expect(axios.post).toHaveBeenLastCalledWith(
            '/api/admin/user-licences/5/schools/1/users',
            { user_ids: [101, 105], valid_from: '2027-01-01', valid_until: '2027-12-31' },
            expect.anything(),
        )
        await waitFor(() => expect(screen.queryByRole('checkbox')).not.toBeInTheDocument())
        expect(screen.getByRole('button', { name: 'Lizenz ändern: Ada Synthese' })).toBeEnabled()
    })

    it('legt ein Lizenzmodell mit Modul, Namen und bestehenden Rollen an und verhindert doppelte Schreibaktionen', async () => {
        const pendingPost = deferred<any>()
        vi.mocked(axios.post).mockReturnValue(pendingPost.promise)

        renderPage()
        await fireEvent.click(screen.getByRole('tab', { name: 'Lizenzmodelle' }))
        expect(await screen.findByText('Mentor Pool')).toBeInTheDocument()

        await fireEvent.click(screen.getByRole('button', { name: 'Neues Lizenzmodell' }))
        const dialog = screen.getByRole('dialog', { name: 'Neues Lizenzmodell' })

        const moduleSelect = within(dialog).getByLabelText('Modul') as HTMLSelectElement
        expect(Array.from(moduleSelect.options).map((option) => option.textContent)).toEqual(['Bitte wählen', 'Beratung'])
        await fireEvent.update(moduleSelect, '11')
        await fireEvent.update(within(dialog).getByLabelText('Name des Lizenzmodells'), 'Beratung Plus')

        const rolesGroup = within(dialog).getByRole('group', { name: 'Freigegebene Rollen' })
        expect(within(rolesGroup).getAllByRole('checkbox')).toHaveLength(3)
        const saveButton = within(dialog).getByRole('button', { name: 'Anlegen' })
        expect(saveButton).toBeDisabled()

        await fireEvent.click(within(rolesGroup).getByRole('checkbox', { name: 'teacher' }))
        await fireEvent.click(within(rolesGroup).getByRole('checkbox', { name: 'mentor' }))
        expect(saveButton).toBeEnabled()
        await fireEvent.click(saveButton)
        await fireEvent.click(saveButton)

        expect(axios.post).toHaveBeenCalledTimes(1)
        expect(vi.mocked(axios.post).mock.calls[0][0]).toBe('/api/admin/user-licences')
        expect(vi.mocked(axios.post).mock.calls[0][1]).toEqual({
            licence_id: 11,
            name: 'Beratung Plus',
            role_names: ['teacher', 'mentor'],
        })

        pendingPost.resolve({
            data: { id: 6, licence_id: 11, module_name: 'Beratung', name: 'Beratung Plus', role_names: ['teacher', 'mentor'] },
        })
        await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Neues Lizenzmodell' })).not.toBeInTheDocument())
        expect(screen.getByText('Beratung Plus')).toBeInTheDocument()
    })

    it('aktualisiert ein Modell nur mit Name und Rollen und zeigt Serverfehler im geöffneten Dialog', async () => {
        renderPage()
        await fireEvent.click(screen.getByRole('tab', { name: 'Lizenzmodelle' }))
        await fireEvent.click(await screen.findByRole('button', { name: 'Lizenzmodell Mentor Pool bearbeiten' }))

        const dialog = screen.getByRole('dialog', { name: 'Lizenzmodell bearbeiten' })
        expect(within(dialog).getByLabelText('Modul')).toBeDisabled()

        await fireEvent.update(within(dialog).getByLabelText('Name des Lizenzmodells'), 'Mentor Pool Plus')
        await fireEvent.click(within(dialog).getByRole('checkbox', { name: 'admin' }))

        vi.mocked(axios.put).mockResolvedValueOnce({
            data: { id: 5, licence_id: 10, module_name: 'Mentoring', name: 'Mentor Pool Plus', role_names: ['mentor', 'admin'] },
        })
        await fireEvent.click(within(dialog).getByRole('button', { name: 'Speichern' }))

        await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Lizenzmodell bearbeiten' })).not.toBeInTheDocument())
        expect(axios.put).toHaveBeenCalledWith(
            '/api/admin/user-licences/5',
            { name: 'Mentor Pool Plus', role_names: ['mentor', 'admin'] },
            expect.anything(),
        )
        expect(screen.getByText('Mentor Pool Plus')).toBeInTheDocument()

        await fireEvent.click(screen.getByRole('button', { name: 'Lizenzmodell Mentor Pool Plus bearbeiten' }))
        const reopenDialog = screen.getByRole('dialog', { name: 'Lizenzmodell bearbeiten' })
        vi.mocked(axios.put).mockRejectedValueOnce({ response: { data: { message: 'Name wird bereits verwendet.' } } })
        await fireEvent.click(within(reopenDialog).getByRole('button', { name: 'Speichern' }))

        expect(await within(reopenDialog).findByRole('alert')).toHaveTextContent('Name wird bereits verwendet.')
        expect(screen.getByRole('dialog', { name: 'Lizenzmodell bearbeiten' })).toBeInTheDocument()
        expect(within(reopenDialog).getByRole('button', { name: 'Speichern' })).toBeEnabled()
    })

    it('ordnet aus der Übersicht nach Schule und Name eine User-Lizenz zu und lädt die Übersicht neu', async () => {
        const oldOverview = deferred<any>()
        const emptyOverview = { data: { data: [], meta: { total: 0 } } }
        vi.mocked(axios.get)
            .mockReturnValueOnce(oldOverview.promise)
            .mockImplementation((url) => {
                if (!String(url).includes('/assigned-users')) return defaultGetImplementation(url)

                const user = usersBySchool[2].find(({ id }) => id === 201)
                return Promise.resolve({
                    data: {
                        data: user?.grant ? [{ id: user.id, name: user.name, school_name: 'Beispielschule Süd' }] : [],
                        meta: { current_page: 1, last_page: 1, total: 1, from: 1, to: 1 },
                    },
                })
            })

        renderPage({ fromOverview: true })
        await fireEvent.click(screen.getByRole('button', { name: 'User-Lizenz zuordnen' }))
        await screen.findByText('Ben Beispiel')
        expect(screen.getByLabelText('Lizenzmodell')).toHaveValue('5')

        await fireEvent.update(screen.getByLabelText('Schule'), '2')
        expect(await screen.findByText('Clara Nord')).toBeInTheDocument()
        expect(screen.getByText('Paul Sued')).toBeInTheDocument()

        await fireEvent.update(screen.getByLabelText('Konto suchen'), 'Clara')
        await fireEvent.click(screen.getByRole('button', { name: 'Suchen' }))

        await waitFor(() => expect(screen.queryByText('Paul Sued')).not.toBeInTheDocument())
        expect(screen.getByText('Clara Nord')).toBeInTheDocument()
        const searchedUrl = vi.mocked(axios.get).mock.calls
            .map((call) => String(call[0]))
            .filter((url) => url.includes('/schools/2/users'))
            .pop() || ''
        expect(searchedUrl).toContain('search=Clara')
        expect(searchedUrl).toContain('page=1')

        await fireEvent.click(screen.getByRole('button', { name: 'Lizenz vergeben: Clara Nord' }))
        const dialog = screen.getByRole('dialog', { name: 'Userlizenz vergeben' })
        await fireEvent.update(within(dialog).getByLabelText('Gültig von'), '2027-01-01')
        await fireEvent.update(within(dialog).getByLabelText('Gültig bis'), '2027-12-31')
        await fireEvent.click(within(dialog).getByRole('button', { name: 'Lizenz vergeben' }))

        await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Userlizenz vergeben' })).not.toBeInTheDocument())
        expect(axios.put).toHaveBeenCalledWith(
            '/api/admin/user-licences/5/schools/2/users/201',
            { valid_from: '2027-01-01', valid_until: '2027-12-31' },
            expect.anything(),
        )
        // Refreshed row from the reloaded list, not optimistic local guesswork.
        await screen.findByText('Gültig von 01.01.2027 bis 31.12.2027')
        expect(screen.getByRole('button', { name: 'Lizenz ändern: Clara Nord' })).toBeEnabled()

        await fireEvent.click(screen.getByRole('button', { name: 'Zurück zur Übersicht' }))
        expect(await screen.findByRole('rowheader', { name: 'Clara Nord' })).toBeVisible()
        oldOverview.resolve(emptyOverview)
        await flushPromises()
        expect(screen.getByRole('rowheader', { name: 'Clara Nord' })).toBeVisible()
    })

    it('sperrt nur nicht vergebbare Zeilen ohne zugewiesene Rolle und lässt vorhandene Vergaben nach Rückfrage widerrufen', async () => {
        renderPage()
        await screen.findByText('Dora Wechsel')

        expect(screen.getByRole('button', { name: 'Lizenz vergeben: Cem OhneRolle' })).toBeDisabled()
        expect(screen.getByRole('button', { name: 'Lizenz vergeben: Ada Synthese' })).toBeEnabled()

        const revokeDoraButton = screen.getByRole('button', { name: 'Lizenz widerrufen: Dora Wechsel' })
        expect(revokeDoraButton).toBeEnabled()

        await fireEvent.click(revokeDoraButton)
        let dialog = screen.getByRole('dialog', { name: 'Userlizenz widerrufen' })
        expect(dialog).toHaveTextContent('Dora Wechsel')
        expect(dialog).toHaveTextContent('Synthetische Schule Nord')
        await fireEvent.click(within(dialog).getByRole('button', { name: 'Abbrechen' }))
        expect(screen.queryByRole('dialog', { name: 'Userlizenz widerrufen' })).not.toBeInTheDocument()
        expect(axios.delete).not.toHaveBeenCalled()

        await fireEvent.click(screen.getByRole('button', { name: 'Lizenz widerrufen: Dora Wechsel' }))
        dialog = screen.getByRole('dialog', { name: 'Userlizenz widerrufen' })
        const pendingDelete = deferred<any>()
        vi.mocked(axios.delete).mockImplementationOnce(async (rawUrl) => {
            await pendingDelete.promise
            return defaultDeleteImplementation(rawUrl)
        })

        const confirmButton = within(dialog).getByRole('button', { name: 'Widerrufen' })
        await fireEvent.click(confirmButton)
        await fireEvent.click(confirmButton)
        expect(axios.delete).toHaveBeenCalledTimes(1)
        expect(vi.mocked(axios.delete).mock.calls[0][0]).toBe('/api/admin/user-licences/5/schools/1/users/104')

        pendingDelete.resolve({ data: { ok: true } })
        await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Userlizenz widerrufen' })).not.toBeInTheDocument())
        await waitFor(() => expect(screen.queryByRole('button', { name: 'Lizenz widerrufen: Dora Wechsel' })).not.toBeInTheDocument())
        expect(screen.getByRole('button', { name: 'Lizenz vergeben: Dora Wechsel' })).toBeDisabled()
    })

    it('verhindert doppelte Vergabe-Requests und erholt sich nach einem Speicherfehler für einen erneuten Versuch', async () => {
        renderPage()
        await screen.findByText('Ada Synthese')
        await fireEvent.click(screen.getByRole('button', { name: 'Lizenz vergeben: Ada Synthese' }))

        const dialog = screen.getByRole('dialog', { name: 'Userlizenz vergeben' })
        await fireEvent.update(within(dialog).getByLabelText('Gültig von'), '2027-02-01')
        await fireEvent.update(within(dialog).getByLabelText('Gültig bis'), '2027-11-30')

        const pendingPut = deferred<any>()
        vi.mocked(axios.put).mockReturnValueOnce(pendingPut.promise)
        const submitButton = within(dialog).getByRole('button', { name: 'Lizenz vergeben' })
        await fireEvent.click(submitButton)
        await fireEvent.click(submitButton)
        expect(axios.put).toHaveBeenCalledTimes(1)

        pendingPut.reject({ response: { data: { errors: { valid_until: ['Zeitraum nicht freigeschaltet.'] } } } })
        expect(await within(dialog).findByRole('alert')).toHaveTextContent('Zeitraum nicht freigeschaltet.')
        expect(submitButton).toBeEnabled()

        vi.mocked(axios.put).mockImplementationOnce(defaultPutImplementation)
        await fireEvent.click(submitButton)
        await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Userlizenz vergeben' })).not.toBeInTheDocument())
        await screen.findByText('Gültig von 01.02.2027 bis 30.11.2027')
    })

    it('ignoriert eine alte Antwort nach dem Wechsel des Schulfilters', async () => {
        const slowRequest = deferred<any>()
        let slowRequested = false

        vi.mocked(axios.get).mockImplementation((rawUrl) => {
            const url = String(rawUrl)
            if (url.includes('/schools/2/users')) {
                slowRequested = true
                return slowRequest.promise
            }
            if (url.includes('/schools/1/users') && slowRequested) {
                return Promise.resolve({
                    data: {
                        data: [{ id: 888, name: 'Schnelle Antwort', email: 'schnell@example.test', eligible: true, grant: null }],
                        meta: { current_page: 1, last_page: 1 },
                    },
                })
            }
            return defaultGetImplementation(rawUrl)
        })

        renderPage()
        await screen.findByText('Ben Beispiel')

        await fireEvent.update(screen.getByLabelText('Schule'), '2')
        await waitFor(() => expect(slowRequested).toBe(true))
        await fireEvent.update(screen.getByLabelText('Schule'), '1')
        expect(await screen.findByText('Schnelle Antwort')).toBeInTheDocument()

        slowRequest.resolve({
            data: {
                data: [{ id: 777, name: 'Verspätete Antwort Süd', email: 'alt@example.test', eligible: true, grant: null }],
                meta: { current_page: 1, last_page: 1 },
            },
        })
        await flushPromises()

        expect(screen.queryByText('Verspätete Antwort Süd')).not.toBeInTheDocument()
        expect(screen.getByText('Schnelle Antwort')).toBeInTheDocument()
        expect(screen.queryByText('Konten werden geladen …')).not.toBeInTheDocument()
    })

    it('zeigt klare Fehler- und Leerzustände mit funktionierendem erneutem Laden', async () => {
        vi.mocked(axios.get).mockRejectedValueOnce(new Error('Netzwerkfehler'))
        renderPage()

        const indexAlert = await screen.findByRole('alert')
        expect(indexAlert).toHaveTextContent('Lizenzmodelle und Schulen konnten nicht geladen werden')
        await fireEvent.click(screen.getByRole('button', { name: 'Erneut laden' }))
        expect(await screen.findByText('Ben Beispiel')).toBeInTheDocument()

        vi.mocked(axios.get).mockImplementation((rawUrl) => {
            if (String(rawUrl).includes('/users')) {
                return Promise.reject(new Error('Users down'))
            }
            return defaultGetImplementation(rawUrl)
        })
        await fireEvent.update(screen.getByLabelText('Schule'), '2')
        const usersAlert = await screen.findByRole('alert')
        expect(usersAlert).toHaveTextContent('Die Konten konnten nicht geladen werden')

        vi.mocked(axios.get).mockImplementation(defaultGetImplementation)
        await fireEvent.click(screen.getByRole('button', { name: 'Erneut versuchen' }))
        expect(await screen.findByText('Clara Nord')).toBeInTheDocument()
    })

    it('bietet ohne Modelle einen direkten Weg zur ersten Modellanlage', async () => {
        vi.mocked(axios.get).mockImplementation(async (rawUrl) => {
            if (String(rawUrl).includes('/users')) {
                return { data: { data: [], meta: { current_page: 1, last_page: 1 } } }
            }
            return { data: { ...indexFixture(), models: [] } }
        })
        renderPage()

        await flushPromises()
        expect(screen.getByText('Es gibt noch kein Lizenzmodell für User-Lizenzen.')).toBeInTheDocument()
        await fireEvent.click(screen.getByRole('button', { name: 'Erstes Modell anlegen' }))
        expect(screen.getByRole('dialog', { name: 'Neues Lizenzmodell' })).toBeInTheDocument()
    })
})
