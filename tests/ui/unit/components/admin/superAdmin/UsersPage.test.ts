import { afterEach, describe, expect, it, vi } from 'vitest'
import { createTestingPinia } from '@pinia/testing'
import { fireEvent, render, screen, waitFor } from '@testing-library/vue'
import Users from '@/pages/admin/superAdmin/components/Users.vue'
import { useUserStore } from '@/stores/admin/UserStore20'

const vBtnStub = {
    emits: ['click'],
    template: '<button type="button" v-bind="$attrs" @click="$emit(\'click\', $event)"><slot /></button>',
}

const vTextareaStub = {
    props: ['modelValue', 'label'],
    emits: ['update:modelValue'],
    template: '<textarea :aria-label="label" :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
}

const vSelectStub = {
    props: ['modelValue', 'items', 'itemTitle', 'label'],
    emits: ['update:modelValue'],
    template: `<select :aria-label="label" :value="modelValue" @change="$emit('update:modelValue', Number($event.target.value))">
        <option v-for="item in items" :key="item.id" :value="item.id">{{ itemTitle(item) }}</option>
    </select>`,
}

const vCheckboxStub = {
    props: ['modelValue', 'label', 'disabled'],
    emits: ['update:modelValue'],
    template: `<label><input type="checkbox" :checked="modelValue" :disabled="disabled"
        @change="$emit('update:modelValue', $event.target.checked)" /><span>{{ label }}</span></label>`,
}

const vuetifyStubs = {
    'v-col': { template: '<div><slot /></div>' },
    VCol: { template: '<div><slot /></div>' },
    'v-btn': vBtnStub,
    VBtn: vBtnStub,
    'v-list': { template: '<div><slot /></div>' },
    VList: { template: '<div><slot /></div>' },
    'v-list-item': { template: '<div><slot name="title" /><slot /></div>' },
    VListItem: { template: '<div><slot name="title" /><slot /></div>' },
    'v-icon': { template: '<i><slot /></i>' },
    VIcon: { template: '<i><slot /></i>' },
    'v-chip': { template: '<span><slot /></span>' },
    VChip: { template: '<span><slot /></span>' },
    'v-divider': { template: '<hr />' },
    VDivider: { template: '<hr />' },
    'v-dialog': { props: ['modelValue'], template: '<div v-if="modelValue"><slot /></div>' },
    VDialog: { props: ['modelValue'], template: '<div v-if="modelValue"><slot /></div>' },
    'v-card': { template: '<div><slot /></div>' },
    VCard: { template: '<div><slot /></div>' },
    'v-card-text': { template: '<div><slot /></div>' },
    VCardText: { template: '<div><slot /></div>' },
    'v-card-actions': { template: '<div><slot /></div>' },
    VCardActions: { template: '<div><slot /></div>' },
    'v-row': { template: '<div><slot /></div>' },
    VRow: { template: '<div><slot /></div>' },
    'v-form': { template: '<form><slot /></form>' },
    VForm: { template: '<form><slot /></form>' },
    'v-text-field': { template: '<input />' },
    VTextField: { template: '<input />' },
    'v-textarea': vTextareaStub,
    VTextarea: vTextareaStub,
    'v-select': vSelectStub,
    VSelect: vSelectStub,
    'v-checkbox': vCheckboxStub,
    VCheckbox: vCheckboxStub,
}

afterEach(() => vi.unstubAllGlobals())

it('confirms password recovery and authenticator enrollment separately for the selected school account', async () => {
    const get = vi.fn(async (url: string) => {
        if (url === '/api/admin/users20/schools') {
            return { data: { current_school_id: 1, schools: [{ id: 1, long_name: 'Eigene Schule' }, { id: 2, long_name: 'Andere Schule' }] } }
        }
        return { data: { id: 22, email: 'account@example.test', roles: ['super_admin'], can_recover_account: true, can_recover_authenticator: true } }
    })
    const post = vi.fn().mockResolvedValue({ data: { message: 'E-Mail angefordert' } })
    vi.stubGlobal('axios', { get, post })
    const pinia = createTestingPinia({
        createSpy: vi.fn,
        stubActions: true,
        initialState: {
            AdminAdminStore: { action: '', config: { roles: ['super_admin'] } },
            AdminUser20Store: { selected_users: [11] },
        },
    })
    const store = useUserStore(pinia)
    vi.mocked(store.selectManagementSchool).mockImplementation((schoolId) => {
        if (store.managementSchoolId === schoolId) return
        store.managementSchoolId = schoolId
        store.selected_users = []
    })
    vi.mocked(store.index).mockImplementation(async () => {
        store.users = store.managementSchoolId
            ? [{ id: 22, last_name: 'Anderes Testkonto', is_active: true, roles: ['super_admin'] }]
            : [{ id: 11, last_name: 'Eigenes Testkonto', is_active: true, roles: [] }]
        return true
    })
    vi.mocked(store.editDetails).mockImplementation(async (id) => (await get(`/test/${id}`)).data)

    render(Users, {
        global: {
            plugins: [pinia],
            stubs: {
                ...vuetifyStubs,
                SearchField: true,
                Pagination: true,
                ProfileSecurityConfirmation: {
                    props: ['modelValue', 'purpose', 'targetId', 'context'],
                    emits: ['confirmed', 'update:modelValue'],
                    template: `<div v-if="modelValue">
                        <slot />
                        <button @click="$emit('update:modelValue', false); $emit('confirmed')">{{ purpose }} {{ targetId }} {{ context.school_id }}</button>
                    </div>`,
                },
            },
        },
    })
    await screen.findByText('Eigenes Testkonto')
    await fireEvent.update(await screen.findByLabelText('Schule für die Benutzerverwaltung'), '2')
    await screen.findByText('Anderes Testkonto')
    expect(store.selected_users).toEqual([])
    expect(store.managementSchoolId).toBe(2)
    expect(screen.queryByText('Eigenes Testkonto')).not.toBeInTheDocument()
    store.selected_users = [22]

    await fireEvent.click(await screen.findByRole('button', { name: 'Ändern' }))
    await fireEvent.click(await screen.findByRole('button', { name: 'Konto wiederherstellen' }))
    expect(post).not.toHaveBeenCalled()
    await fireEvent.click(screen.getByRole('button', { name: 'managed-account-recovery 22 2' }))
    expect(post).toHaveBeenCalledWith('/api/admin/users20/22/recovery', { school_id: 2 })

    await fireEvent.click(screen.getByRole('button', { name: 'Authenticator neu einrichten' }))
    const reason = screen.getByLabelText('Begründung ohne personenbezogene Angaben')
    const form = reason.closest('form')!
    await fireEvent.update(reason, '  Verlust des App-Eintrags geprüft  ')
    expect(screen.getByRole('button', { name: 'Weiter' })).toBeDisabled()
    await fireEvent.submit(form)
    expect(screen.queryByRole('button', { name: 'managed-authenticator-recovery 22 2' })).not.toBeInTheDocument()
    await fireEvent.click(screen.getByRole('checkbox', { name: /Identität des Kontoinhabers/ }))
    expect(screen.getByRole('button', { name: 'Weiter' })).toBeEnabled()
    await fireEvent.submit(form)
    expect(post).toHaveBeenCalledTimes(1)
    await fireEvent.click(screen.getByRole('button', { name: 'managed-authenticator-recovery 22 2' }))
    expect(post).toHaveBeenLastCalledWith('/api/admin/users20/22/authenticator-recovery', {
        context: { school_id: 2, owner_confirmed: true, reason: 'Verlust des App-Eintrags geprüft' },
    })
})

describe('Users roles list item UI helpers', () => {
    it('renders role chips and fallback state in user list items', async () => {
        const writeText = vi.fn().mockResolvedValue(undefined)
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: { writeText },
        })

        const pinia = createTestingPinia({
            createSpy: vi.fn,
            stubActions: true,
            initialState: {
                AdminAdminStore: {
                    action: '',
                    config: {
                        roles: ['super_admin'],
                        impersonation: { is_impersonating: false },
                    },
                },
                AdminUser20Store: {
                    users: [
                        {
                            id: 11,
                            first_name: 'Anna',
                            last_name: 'Muster',
                            email: 'anna@test.local',
                            schoolclass: '7B',
                            is_active: true,
                            email_verified_at: '01.04.2026',
                            confirmed_at: '02.04.2026',
                            login_at: '03.04.2026  08:15',
                            login_ip: '127.0.0.1',
                            roles: ['super_admin', 'teaching_admin'],
                        },
                        {
                            id: 12,
                            first_name: 'Ben',
                            last_name: 'Leer',
                            email: 'ben@test.local',
                            schoolclass: '   ',
                            is_active: true,
                            roles: [],
                        },
                    ],
                    selected_users: [],
                    meta: { total: 2 },
                    data: {},
                    search_string: '',
                    answer: null,
                    role: '',
                },
                AdminRoleStore: {
                    roles: [],
                    selected_role: null,
                },
            },
        })

        render(Users, {
            global: {
                plugins: [pinia],
                stubs: {
                    ...vuetifyStubs,
                    SearchField: { template: '<div />' },
                    Pagination: { template: '<div />' },
                },
            },
        })

        await waitFor(() => {
            expect(screen.getByText('Super Admin')).toBeInTheDocument()
        })
        expect(screen.getByText('Teaching Admin')).toBeInTheDocument()
        expect(screen.getByText('Keine Rolle')).toBeInTheDocument()
        expect(screen.getByText('Klasse 7B')).toBeInTheDocument()
        expect(screen.getByText('E-Mail: 01.04.2026')).toBeInTheDocument()
        expect(screen.getByText('Bestätigt: 02.04.2026')).toBeInTheDocument()
        expect(screen.getByText('Letztes Login: 03.04.2026 08:15')).toBeInTheDocument()
        expect(screen.queryByText(/Login-IP/)).not.toBeInTheDocument()
        expect(screen.getAllByText('E-Mail: Nein')).toHaveLength(1)
        expect(screen.getAllByText('Bestätigt: Nein')).toHaveLength(1)
        expect(screen.getAllByText('Letztes Login: Nie')).toHaveLength(1)
        expect(screen.getByText('Letztes Login: Nie')).not.toHaveClass('is-missing')
        expect(screen.queryByText(/^Klasse\s+$/)).not.toBeInTheDocument()

        await fireEvent.click(screen.getByRole('button', { name: 'E-Mail-Adresse kopieren: anna@test.local' }))

        expect(writeText).toHaveBeenCalledWith('anna@test.local')

        const userStore = useUserStore(pinia)
        vi.mocked(userStore.editDetails).mockResolvedValue({
            id: 11,
            roles: ['super_admin', 'teaching_admin'],
            login_ip: '127.0.0.1',
        })
        userStore.selected_users = [11]
        await fireEvent.click(await screen.findByRole('button', { name: 'Ändern' }))
        expect(userStore.editDetails).toHaveBeenCalledWith(11)
        expect(await screen.findByText('Letzte Login-IP: 127.0.0.1')).toBeInTheDocument()
    })

    it('does not offer locking an active super admin', async () => {
        render(Users, {
            global: {
                plugins: [
                    createTestingPinia({
                        createSpy: vi.fn,
                        stubActions: true,
                        initialState: {
                            AdminAdminStore: {
                                action: '',
                                config: {
                                    roles: ['super_admin'],
                                    impersonation: { is_impersonating: false },
                                },
                            },
                            AdminUser20Store: {
                                users: [
                                    {
                                        id: 11,
                                        first_name: 'Anna',
                                        last_name: 'Muster',
                                        email: 'anna@test.local',
                                        is_active: true,
                                        roles: ['super_admin'],
                                    },
                                ],
                                selected_users: [11],
                                meta: { total: 1, current_page: 1 },
                                data: {},
                                search_string: '',
                                answer: null,
                                role: '',
                            },
                            AdminRoleStore: {
                                roles: [],
                                selected_role: null,
                            },
                        },
                    }),
                ],
                stubs: {
                    ...vuetifyStubs,
                    SearchField: { template: '<div />' },
                    Pagination: { template: '<div />' },
                },
            },
        })

        await waitFor(() => {
            expect(screen.getByRole('button', { name: 'Ändern' })).toBeInTheDocument()
        })

        expect(screen.queryByRole('button', { name: 'Sperren' })).not.toBeInTheDocument()
        expect(screen.queryByRole('button', { name: 'Entsperren' })).not.toBeInTheDocument()
    })

    it('marks selected user account status from the actions panel', async () => {
        const pinia = createTestingPinia({
            createSpy: vi.fn,
            stubActions: true,
            initialState: {
                AdminAdminStore: {
                    action: '',
                    config: {
                        roles: ['super_admin'],
                        impersonation: { is_impersonating: false },
                    },
                },
                AdminUser20Store: {
                    users: [
                        {
                            id: 12,
                            first_name: 'Ben',
                            last_name: 'Leer',
                            email: 'ben@test.local',
                            is_active: true,
                            roles: [],
                        },
                    ],
                    selected_users: [12],
                    meta: { total: 1, current_page: 1 },
                    data: {},
                    search_string: '',
                    answer: null,
                    role: '',
                },
                AdminRoleStore: {
                    roles: [],
                    selected_role: null,
                },
            },
        })

        render(Users, {
            global: {
                plugins: [pinia],
                stubs: {
                    ...vuetifyStubs,
                    SearchField: { template: '<div />' },
                    Pagination: { template: '<div />' },
                    ProfileSecurityConfirmation: {
                        props: ['modelValue'],
                        template: '<button v-if="modelValue" @click="$emit(\'confirmed\')">Sicherheitsbestätigung</button>',
                    },
                },
            },
        })

        const userStore = useUserStore()

        await waitFor(() => {
            expect(screen.getByRole('button', { name: 'Bestätigungslink' })).toBeInTheDocument()
        })

        await fireEvent.click(screen.getByRole('button', { name: 'Bestätigungslink' }))
        const reason = screen.getByRole('textbox', { name: 'Begründung' })
        expect(userStore.markAccountStatus).not.toHaveBeenCalled()
        await fireEvent.update(reason, 'Support hat das Schulkonto geprüft.')
        await fireEvent.submit(reason.closest('form')!)
        expect(userStore.markAccountStatus).not.toHaveBeenCalled()
        userStore.selected_users = [99]
        await fireEvent.click(screen.getByRole('button', { name: 'Sicherheitsbestätigung' }))

        expect(userStore.markAccountStatus).toHaveBeenCalledWith([12], 'verification_link', 'Support hat das Schulkonto geprüft.')
        expect(userStore.index).toHaveBeenCalledWith(1)
    })

    it('normalizes role names from arrays and comma-separated strings', () => {
        const methods = (Users as any).methods

        expect(methods.normalizeRoleNames(['admin', 'teacher', 'admin'])).toEqual(['admin', 'teacher'])
        expect(methods.normalizeRoleNames('admin, teacher,admin')).toEqual(['admin', 'teacher'])
        expect(methods.normalizeRoleNames(null)).toEqual([])
    })

    it('sends only the accounts and state captured by the security confirmation', async () => {
        const pinia = createTestingPinia({
            createSpy: vi.fn,
            stubActions: true,
            initialState: {
                AdminAdminStore: { action: '', config: { roles: ['super_admin'] } },
                AdminUser20Store: {
                    users: [
                        { id: 12, first_name: 'Ben', last_name: 'Leer', is_active: true, roles: [] },
                        { id: 13, first_name: 'Ada', last_name: 'Leer', is_active: true, roles: [] },
                    ],
                    selected_users: [12],
                    meta: { total: 2, current_page: 1 },
                },
                AdminRoleStore: { roles: [], selected_role: null },
            },
        })
        const userStore = useUserStore(pinia)
        const capturedConfirmation = vi.fn()

        render(Users, {
            global: {
                plugins: [pinia],
                stubs: {
                    ...vuetifyStubs,
                    SearchField: { template: '<div />' },
                    Pagination: { template: '<div />' },
                    ProfileSecurityConfirmation: {
                        props: ['modelValue', 'purpose', 'context', 'title'],
                        emits: ['update:modelValue', 'confirmed'],
                        methods: {
                            approve() {
                                capturedConfirmation(this.purpose, this.context)
                                this.$emit('update:modelValue', false)
                                this.$emit('confirmed')
                            },
                        },
                        template: '<button v-if="modelValue" @click="approve">{{ title }}</button>',
                    },
                },
            },
        })

        await fireEvent.click(await screen.findByRole('button', { name: 'Sperren' }))
        expect(userStore.toggleIsActive).not.toHaveBeenCalled()
        userStore.selected_users = [13]
        await fireEvent.click(screen.getByRole('button', { name: 'Sperren bestätigen' }))

        expect(capturedConfirmation).toHaveBeenLastCalledWith('admin-account-status', { ids: [12], active: false })
        expect(userStore.toggleIsActive).toHaveBeenCalledWith(12, false)

        userStore.selected_users = [12, 13]
        await fireEvent.click(await screen.findByRole('button', { name: 'Löschen' }))
        await fireEvent.submit(screen.getByText('Benutzer löschen').closest('form')!)
        expect(userStore.deleteUsers).not.toHaveBeenCalled()
        userStore.selected_users = [13]
        await fireEvent.click(screen.getByRole('button', { name: 'Löschen bestätigen' }))

        expect(capturedConfirmation).toHaveBeenLastCalledWith('admin-account-delete', { ids: [12, 13] })
        expect(userStore.deleteUsers).toHaveBeenCalledWith([12, 13])
    })

    it('formats role labels with title case and spaces', () => {
        const methods = (Users as any).methods

        expect(methods.formatRoleLabel('teaching_admin')).toBe('Teaching Admin')
        expect(methods.formatRoleLabel('super_admin')).toBe('Super Admin')
    })

    it('normalizes school classes before rendering them', () => {
        const methods = (Users as any).methods

        expect(methods.normalizedSchoolclass(' 7B ')).toBe('7B')
        expect(methods.normalizedSchoolclass('')).toBe('')
        expect(methods.normalizedSchoolclass(null)).toBe('')
    })

    it('lets admin manage regular roles while keeping super_admin locked', async () => {
        render(Users, {
            global: {
                plugins: [
                    createTestingPinia({
                        stubActions: true,
                        initialState: {
                            AdminAdminStore: {
                                action: 'edit_user',
                                config: {
                                    roles: ['admin'],
                                    impersonation: { is_impersonating: false },
                                },
                            },
                            AdminUser20Store: {
                                users: [],
                                selected_users: [],
                                meta: { total: 0 },
                                data: {
                                    id: 77,
                                    first_name: 'Admin',
                                    last_name: 'Editor',
                                    email: 'editor@test.local',
                                    roles: [
                                        { name: 'super_admin', checked: true },
                                        { name: 'teacher', checked: false },
                                    ],
                                },
                                search_string: '',
                                answer: null,
                                role: '',
                            },
                            AdminRoleStore: {
                                roles: [],
                                selected_role: null,
                            },
                        },
                    }),
                ],
                stubs: {
                    ...vuetifyStubs,
                    SearchField: { template: '<div />' },
                    Pagination: { template: '<div />' },
                },
            },
        })

        await waitFor(() => {
            expect(screen.getByText(/können alle Rollen außer/i)).toBeInTheDocument()
        })

        expect(screen.getByLabelText('teacher')).toBeEnabled()
        expect(screen.getByLabelText('super_admin')).toBeDisabled()
        expect(screen.getAllByRole('checkbox')).toHaveLength(2)
    })

})
