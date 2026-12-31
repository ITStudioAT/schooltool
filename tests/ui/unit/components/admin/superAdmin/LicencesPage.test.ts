import { flushPromises, mount } from '@vue/test-utils'
import { defineComponent, h, nextTick, watch } from 'vue'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createVuetify } from 'vuetify'
import { VAutocomplete, VBtn, VCheckbox, VChip, VForm, VSelect, VSwitch, VTextField } from 'vuetify/components'
import Licences from '@/pages/admin/superAdmin/components/Licences.vue'
import { maxLength } from '@/helpers/rules'
import { useLicenceStore } from '@/stores/admin/LicenceStore'
import { useRoleStore } from '@/stores/admin/RoleStore'
import { useAdminStore } from '@/stores/admin/AdminStore'

const sampleLicences = () => [
    {
        id: 11,
        name: 'Basismodul',
        long_name: 'Schulweite Grundlage',
        has_school_assignments: true,
        start_day_month: '01.08.',
        end_day_month: '31.07.',
        licence_model: {
            school_licence_enabled: true,
            admin_licence_enabled: false,
            user_licence_enabled: false,
        },
    },
    {
        id: 22,
        name: 'Stundenpläne Pro',
        long_name: 'Planung mit Rollen',
        start_day_month: '01.09.',
        end_day_month: '31.08.',
        licence_model: {
            school_licence_enabled: false,
            school_price_per_year: '199',
            admin_licence_enabled: true,
            admin_price_per_year: '59',
            admin_role_names: ['admin'],
            admin_included_storage_gb: '10',
            admin_extra_storage_step_gb: '50',
            admin_extra_storage_step_price: '5',
            user_licence_enabled: true,
            user_role_names: ['teacher'],
        },
    },
    {
        id: 33,
        name: 'Ungebundenes Modul',
        long_name: '',
        start_day_month: '',
        end_day_month: '',
        licence_model: {
            school_licence_enabled: false,
            admin_licence_enabled: false,
            user_licence_enabled: false,
        },
    },
]

const defaultRoles = [
    { id: 1, name: 'admin' },
    { id: 2, name: 'register_admin' },
    { id: 3, name: 'teacher' },
]

let mountedWrappers: any[] = []

afterEach(() => {
    for (const wrapper of mountedWrappers) wrapper.unmount()
    mountedWrappers = []
    vi.useRealTimers()
    vi.unstubAllGlobals()
})

function mountLicences(options: any = {}) {
    const pinia = createPinia()
    setActivePinia(pinia)
    const licenceStore = useLicenceStore(pinia)
    const roleStore = useRoleStore(pinia)
    const adminStore = useAdminStore(pinia)

    adminStore.action = ''
    licenceStore.licences = options.licences ?? sampleLicences()
    licenceStore.meta = options.meta ?? {
        from: 1,
        to: licenceStore.licences.length,
        total: licenceStore.licences.length,
        current_page: 1,
        last_page: 1,
    }
    licenceStore.selected_licences = []
    licenceStore.search_string = ''
    licenceStore.data = {}
    roleStore.roles = options.roles ?? defaultRoles

    const indexSpy = vi.spyOn(licenceStore, 'index').mockResolvedValue(true)
    const saveModelSpy = vi.spyOn(licenceStore, 'saveLicenceModel').mockImplementation(async (id: number, model: unknown) => ({
        id,
        licence_model: model,
    }) as any)
    const deleteSpy = vi.spyOn(licenceStore, 'deleteLicence').mockResolvedValue(true)
    const storeSpy = vi.spyOn(licenceStore, 'store').mockResolvedValue(true)
    const updateSpy = vi.spyOn(licenceStore, 'update').mockResolvedValue(true)
    if (typeof options.saveLicenceModel === 'function') saveModelSpy.mockImplementation(options.saveLicenceModel)
    const loadRolesSpy = vi.spyOn(roleStore, 'loadRoles').mockImplementation(options.loadRoles ?? (async () => true))
    const loadConfigSpy = vi.spyOn(adminStore, 'loadConfig').mockResolvedValue({} as any)

    const vuetify = createVuetify()

    const DialogStub = defineComponent({
        props: ['modelValue'],
        emits: ['update:modelValue', 'afterLeave'],
        setup(props, { emit, slots }) {
            watch(
                () => props.modelValue,
                async (value, oldValue) => {
                    if (oldValue && !value) {
                        await nextTick()
                        emit('afterLeave')
                    }
                }
            )
            return () => (props.modelValue ? h('div', { class: 'dialog-host', role: 'dialog' }, slots.default?.()) : null)
        },
    })

    const wrapper = mount(Licences, {
        ...(options.attachToBody ? { attachTo: document.body } : {}),
        props: { schoolOnly: options.schoolOnly ?? false },
        global: {
            plugins: [pinia, vuetify],
            stubs: {
                'v-dialog': DialogStub,
                'v-card': { template: '<div><slot /></div>' },
                'v-card-text': { template: '<div><slot /></div>' },
                'v-menu': {
                    data: () => ({ open: false }),
                    template: `<div>
                        <slot name="activator" :props="{ onClick: () => open = !open }" />
                        <div v-if="open" @click="open = false"><slot /></div>
                    </div>`,
                },
                'v-list': { template: '<div><slot /></div>' },
                'v-list-item': {
                    props: ['title', 'subtitle'],
                    template: '<button type="button">{{ title }} {{ subtitle }}</button>',
                },
                'v-row': { template: '<div><slot /></div>' },
                'v-col': { template: '<div><slot /></div>' },
                'v-btn': VBtn,
                'v-text-field': VTextField,
                'v-chip': VChip,
                'v-form': VForm,
                'v-autocomplete': VAutocomplete,
                'v-select': VSelect,
                'v-switch': VSwitch,
                'v-checkbox': VCheckbox,
                Pagination: true,
            },
        },
    })
    mountedWrappers.push(wrapper)

    return { wrapper, licenceStore, roleStore, adminStore, indexSpy, saveModelSpy, deleteSpy, storeSpy, updateSpy, loadRolesSpy, loadConfigSpy }
}

function buttonWithText(scope: any, text: string) {
    const button = scope.findAll('button').find((candidate: any) => candidate.text().trim() === text)
    if (!button) throw new Error(`Button "${text}" nicht gefunden`)
    return button
}

function rowFor(wrapper: any, name: string) {
    const row = wrapper.findAll('.licence-row').find((candidate: any) => candidate.find('.licence-row__title').text() === name)
    if (!row) throw new Error(`Lizenzzeile "${name}" nicht gefunden`)
    return row
}

describe('Super admin licences overview', () => {
    it('shows module-specific roles next to their licence without listing admin or super_admin', async () => {
        const { wrapper } = mountLicences({
            schoolOnly: true,
            licences: [
                {
                    id: 11,
                    name: 'Modul A',
                    licence_type: 'school',
                    module_admin_role_names: ['admin', 'tutoring_admin', 'super_admin'],
                },
                { id: 22, name: 'Modul B', licence_type: 'school', module_admin_role_names: ['teacher', 'teaching_admin'] },
                { id: 33, name: 'Freie Lizenz', licence_type: 'school', module_admin_role_names: null },
                { id: 44, name: 'Modul C', licence_type: 'school', module_admin_role_names: ['admin', 'super_admin'] },
            ],
        })
        await flushPromises()

        expect(rowFor(wrapper, 'Modul A').find('.licence-row__description').text()).toBe('Rolle fürs Adminmenü: tutoring_admin')
        expect(rowFor(wrapper, 'Modul B').text()).toContain('Rollen fürs Adminmenü (eine genügt): teacher, teaching_admin')
        expect(rowFor(wrapper, 'Freie Lizenz').text()).toContain('Kein Modul verknüpft')
        expect(rowFor(wrapper, 'Modul C').text()).not.toMatch(/Adminmenü|Kein Modul verknüpft/)
    })

    it('shows user roles and access notes separately from the admin menu roles', async () => {
        const { wrapper } = mountLicences({
            schoolOnly: true,
            licences: [
                {
                    id: 11,
                    name: 'Modul A',
                    licence_type: 'school',
                    module_admin_role_names: ['tutoring_admin'],
                    module_user_access: { role_names: ['student'], note: 'Gastzugang nur lesend' },
                },
                {
                    id: 22,
                    name: 'Modul B',
                    licence_type: 'school',
                    module_admin_role_names: ['admin'],
                    module_user_access: { role_names: [], note: 'Nur Verwaltungsbereich' },
                },
                { id: 33, name: 'Freie Lizenz', licence_type: 'school', module_user_access: null },
            ],
        })
        await flushPromises()

        expect(rowFor(wrapper, 'Modul A').text()).toContain('Rolle fürs Adminmenü: tutoring_admin')
        expect(rowFor(wrapper, 'Modul A').text()).toContain('Nutzerzugang: student · Gastzugang nur lesend')
        expect(rowFor(wrapper, 'Modul B').text()).toContain('Nutzerzugang: Nur Verwaltungsbereich')
        expect(rowFor(wrapper, 'Freie Lizenz').text()).not.toContain('Nutzerzugang:')
    })

    it('disables the schools button without a school assignment, even when the licence is in use', async () => {
        const get = vi.fn()
        vi.stubGlobal('axios', { get })
        const { wrapper } = mountLicences({
            schoolOnly: true,
            licences: [
                { id: 11, name: 'Schulmodul', licence_type: 'school', has_school_assignments: true, is_in_use: true },
                { id: 22, name: 'Persönlich genutzt', licence_type: 'school', has_school_assignments: false, is_in_use: true },
                { id: 33, name: 'Freies Modul', licence_type: 'school', has_school_assignments: false, is_in_use: false },
            ],
        })

        const assignedRow = rowFor(wrapper, 'Schulmodul')
        expect(buttonWithText(assignedRow, 'Schulen anzeigen').element.disabled).toBe(false)
        expect(assignedRow.text()).not.toContain('Zugeordnet')
        for (const name of ['Persönlich genutzt', 'Freies Modul']) {
            const button = buttonWithText(rowFor(wrapper, name), 'Schulen anzeigen')
            expect(button.element.disabled).toBe(true)
            await button.trigger('click')
        }
        expect(get).not.toHaveBeenCalled()
    })

    it('shows the school assignment count in every licence model row, including zero', () => {
        const { wrapper } = mountLicences({
            schoolOnly: true,
            licences: [
                { id: 11, name: 'Schulmodul', licence_type: 'school', schools_count: 2 },
                { id: 22, name: 'Freies Modul', licence_type: 'school', schools_count: 0 },
            ],
        })

        expect(rowFor(wrapper, 'Schulmodul').text()).toContain('Vergaben: 2')
        expect(rowFor(wrapper, 'Freies Modul').text()).toContain('Vergaben: 0')
    })

    it.each([
        ['Bis Schuljahresende 31.07.2027', '2027-07-31'],
        ['Bis Datum', '2099-07-31'],
    ])('assigns the first school with the selected validity option %s', async (option, date) => {
        vi.useFakeTimers({ toFake: ['Date'] })
        vi.setSystemTime(new Date('2027-01-15T12:00:00Z'))
        const get = vi.fn()
            .mockResolvedValueOnce({ data: {
                data: [{ id: 1, long_name: 'Schule A', licences: [{ id: '11' }] }],
                meta: { last_page: 2 },
            } })
            .mockResolvedValueOnce({ data: {
                data: [{ id: 2, long_name: 'Schule B', short_name: 'SB', licences: [] }],
                meta: { last_page: 2 },
            } })
        const post = vi.fn().mockResolvedValue({})
        vi.stubGlobal('axios', { get, post })
        const { wrapper } = mountLicences({
            schoolOnly: true,
            attachToBody: true,
            licences: [
                { id: 11, name: 'Modul A', licence_type: 'school', school_licence_assignable: true, has_school_assignments: false },
                { id: 12, name: 'Modul B', licence_type: 'school', school_licence_assignable: false },
            ],
        })
        const row = rowFor(wrapper, 'Modul A')
        expect(rowFor(wrapper, 'Modul B').find('button[aria-label^="Schule zuordnen"]').exists()).toBe(false)
        const trigger = buttonWithText(row, 'Schule zuordnen')
        expect(buttonWithText(row, 'Schulen anzeigen').element.disabled).toBe(true)

        await trigger.trigger('click')
        await flushPromises()
        const dialog = wrapper.get('[role="dialog"]')
        const submit = buttonWithText(dialog, 'Schule zuordnen')
        const schoolPicker = dialog.getComponent(VAutocomplete)
        expect(dialog.text()).toContain('Modul A')
        expect(submit.element.disabled).toBe(true)
        expect(schoolPicker.props('items')).toEqual([{ title: 'Schule B (SB)', value: 2 }])
        schoolPicker.vm.$emit('update:modelValue', 2)
        expect(dialog.find('input[type="date"]').exists()).toBe(false)
        await dialog.get('button[aria-label="Gültig bis: Unbefristet"]').trigger('click')
        await buttonWithText(dialog, option).trigger('click')
        if (option === 'Bis Datum') {
            expect(submit.element.disabled).toBe(true)
            await dialog.get('input[type="date"]').setValue(date)
        } else {
            expect(dialog.find('input[type="date"]').exists()).toBe(false)
            expect(dialog.get('button[aria-label="Gültig bis: Bis Schuljahresende · 31.07.2027"]').exists()).toBe(true)
        }
        expect(submit.element.disabled).toBe(false)
        await dialog.get('form').trigger('submit')
        await flushPromises()

        expect(post).toHaveBeenCalledExactlyOnceWith('/api/admin/schools/add_licence', {
            data: { school_id: 2, licence_id: 11, valid_until: date, only_unassigned: true },
        })
        expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
        expect(buttonWithText(row, 'Schulen anzeigen').element.disabled).toBe(false)
        expect(document.activeElement).toBe(trigger.element)
    })

    it('keeps the form open and removes a school that was just assigned elsewhere after a 409', async () => {
        const get = vi.fn()
            .mockResolvedValueOnce({ data: {
                data: [{ id: 2, long_name: 'Schule B', licences: [] }],
                meta: { last_page: 1 },
            } })
            .mockResolvedValueOnce({ data: {
                data: [{ id: 2, long_name: 'Schule B', licences: [{ id: 11 }] }],
                meta: { last_page: 1 },
            } })
        const message = 'Diese Schule hat die Lizenz bereits.'
        const post = vi.fn().mockRejectedValue({ response: { status: 409, data: { message } } })
        vi.stubGlobal('axios', { get, post })
        const { wrapper } = mountLicences({
            schoolOnly: true,
            licences: [{ id: 11, name: 'Modul A', licence_type: 'school', school_licence_assignable: true }],
        })
        await buttonWithText(rowFor(wrapper, 'Modul A'), 'Schule zuordnen').trigger('click')
        await flushPromises()
        const dialog = wrapper.get('[role="dialog"]')
        dialog.getComponent(VAutocomplete).vm.$emit('update:modelValue', 2)
        await nextTick()
        await dialog.get('form').trigger('submit')
        await flushPromises()

        expect(post).toHaveBeenCalledExactlyOnceWith('/api/admin/schools/add_licence', {
            data: { school_id: 2, licence_id: 11, valid_until: null, only_unassigned: true },
        })
        expect(dialog.get('[role="alert"]').text()).toBe(message)
        expect(dialog.text()).toContain('Es sind keine weiteren Schulen für diese Lizenz verfügbar.')
        expect(buttonWithText(dialog, 'Schule zuordnen').element.disabled).toBe(true)
    })

    it('shows all assigned schools for the selected school licence and restores focus on close', async () => {
        const { promise, resolve } = Promise.withResolvers()
        const get = vi.fn().mockReturnValue(promise)
        vi.stubGlobal('axios', { get })
        const { wrapper } = mountLicences({ schoolOnly: true, attachToBody: true })
        const button = buttonWithText(rowFor(wrapper, 'Basismodul'), 'Schulen anzeigen')

        expect(wrapper.find('[aria-label="Schulen für Stundenpläne Pro anzeigen"]').exists()).toBe(false)
        expect(get).not.toHaveBeenCalled()
        await button.trigger('click')
        expect(wrapper.get('[role="status"]').text()).toBe('Schulen werden geladen …')
        resolve({
            data: {
                schools: [
                    { id: 1, long_name: 'Schule A', school_licence_id: 101, valid_until: '2099-07-31', can_revoke: true },
                    { id: 2, long_name: 'Schule B', school_licence_id: 102, valid_until: null, can_revoke: true },
                ],
            },
        })
        await flushPromises()

        const dialog = wrapper.get('[role="dialog"]')
        expect(get).toHaveBeenCalledWith('/api/admin/licences/11', expect.any(Object))
        expect(dialog.text()).toContain('Basismodul')
        expect(dialog.findAll('.licence-school-name').map((school) => school.text())).toEqual(['Schule A', 'Schule B'])
        expect(dialog.findAll('.licence-schools-scanlist li')).toHaveLength(2)

        await buttonWithText(dialog, 'Schließen').trigger('click')
        await flushPromises()
        expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
        expect(document.activeElement).toBe(button.element)
    })

    it('shows each school’s expiry date and remaining calendar days in Vienna', async () => {
        vi.useFakeTimers({ toFake: ['Date'] })
        vi.setSystemTime(new Date('2026-03-28T23:30:00Z'))
        vi.stubGlobal('axios', {
            get: vi.fn().mockResolvedValue({
                data: {
                    schools: ['2026-03-28', '2026-03-29', '2026-03-30', '2026-03-31', null, '2026-02-30'].map(
                        (validUntil, index) => ({
                            id: index + 1,
                            long_name: `Schule ${index + 1}`,
                            school_licence_id: 100 + index,
                            valid_until: validUntil,
                            can_revoke: true,
                        }),
                    ),
                },
            }),
        })
        const { wrapper } = mountLicences({ schoolOnly: true })

        await buttonWithText(rowFor(wrapper, 'Basismodul'), 'Schulen anzeigen').trigger('click')
        await flushPromises()

        const rows = wrapper.get('[aria-label="Liste der zugeordneten Schulen"]').findAll('li')
        expect(rows.map((row) => row.get('.licence-school-status').text())).toEqual([
            'Abgelaufen (bis 28.03.2026)',
            'Läuft heute ab (29.03.2026)',
            'Gültig bis 30.03.2026 · noch 1 Tag',
            'Gültig bis 31.03.2026 · noch 2 Tage',
            'Unbefristet',
            'Laufzeit unbekannt',
        ])
    })

    it.each([
        ['empty', 'Dieser Lizenz ist keine Schule zugeordnet.'],
        ['error', 'Die Schulen konnten nicht geladen werden.'],
    ])('distinguishes an %s school list from loading', async (state, message) => {
        const get = state === 'empty'
            ? vi.fn().mockResolvedValue({ data: { schools: [] } })
            : vi.fn().mockRejectedValue(new Error('Network error'))
        vi.stubGlobal('axios', { get })
        const { wrapper } = mountLicences({ schoolOnly: true })

        await buttonWithText(rowFor(wrapper, 'Basismodul'), 'Schulen anzeigen').trigger('click')
        await flushPromises()

        expect(wrapper.get('[role="dialog"]').text()).toContain(message)
    })

    it('toggles only selectable schools via select-all, shows statuses and locks, and resets selection per dialog', async () => {
        const get = vi.fn().mockResolvedValue({
            data: {
                schools: [
                    { id: 1, long_name: 'Schule A', school_licence_id: 501, valid_until: '2099-07-31', can_revoke: true },
                    { id: 2, long_name: 'Schule B gesperrt', school_licence_id: 502, valid_until: null, can_revoke: false },
                    { id: 3, long_name: 'Schule C ohne ID', school_licence_id: null, valid_until: null, can_revoke: true },
                    { id: 4, long_name: 'Schule D abgelaufen', school_licence_id: 504, valid_until: '2000-07-31', can_revoke: true },
                ],
            },
        })
        const post = vi.fn()
        vi.stubGlobal('axios', { get, post })
        const { wrapper } = mountLicences({ schoolOnly: true })
        await flushPromises()

        const openDialog = async () => {
            await buttonWithText(rowFor(wrapper, 'Basismodul'), 'Schulen anzeigen').trigger('click')
            await flushPromises()
        }

        await openDialog()
        const dialog = () => wrapper.get('[role="dialog"]')
        expect(dialog().text()).toContain('Gültig bis 31.07.2099')
        expect(dialog().text()).toContain('Abgelaufen')
        expect(dialog().text()).toContain('Unbefristet')
        expect(dialog().text()).toContain('Benutzerlizenzen vorhanden')

        const checkboxInput = (label: string) => dialog().get(`input[aria-label="${label} auswählen"]`)
        expect((checkboxInput('Schule B gesperrt').element as HTMLInputElement).disabled).toBe(true)
        expect((checkboxInput('Schule C ohne ID').element as HTMLInputElement).disabled).toBe(true)
        expect(dialog().find('[aria-live="polite"]').text()).toContain('0 ausgewählt')

        const selectAllComponent = () =>
            wrapper.findAllComponents(VCheckbox).find((component) => component.classes('licence-schools-select-all'))!
        expect(selectAllComponent().props('modelValue')).toBe(false)
        expect(selectAllComponent().props('indeterminate')).toBe(false)
        expect(dialog().text()).toContain('Alle auswählen')

        await dialog().get('.licence-schools-select-all input').setValue(true)
        expect((checkboxInput('Schule A').element as HTMLInputElement).checked).toBe(true)
        expect((checkboxInput('Schule B gesperrt').element as HTMLInputElement).checked).toBe(false)
        expect((checkboxInput('Schule C ohne ID').element as HTMLInputElement).checked).toBe(false)
        expect((checkboxInput('Schule D abgelaufen').element as HTMLInputElement).checked).toBe(true)
        expect(dialog().find('[aria-live="polite"]').text()).toContain('2 ausgewählt')
        expect(dialog().text()).toContain('Alle abwählen')
        expect(selectAllComponent().props('modelValue')).toBe(true)
        expect(selectAllComponent().props('indeterminate')).toBe(false)

        await checkboxInput('Schule A').setValue(false)
        expect(selectAllComponent().props('indeterminate')).toBe(true)
        expect(dialog().find('[aria-live="polite"]').text()).toContain('1 ausgewählt')

        await dialog().get('.licence-schools-select-all input').setValue(true)
        expect(dialog().find('[aria-live="polite"]').text()).toContain('2 ausgewählt')
        await dialog().get('.licence-schools-select-all input').setValue(false)
        expect(dialog().find('[aria-live="polite"]').text()).toContain('0 ausgewählt')
        expect(dialog().text()).toContain('Alle auswählen')

        // Neue Auswahl, Schließen und erneutes Öffnen setzen die Auswahl zurück.
        await checkboxInput('Schule A').setValue(true)
        await buttonWithText(dialog(), 'Schließen').trigger('click')
        await flushPromises()
        await openDialog()
        expect((checkboxInput('Schule A').element as HTMLInputElement).checked).toBe(false)
        expect(dialog().find('[aria-live="polite"]').text()).toContain('0 ausgewählt')
        expect(post).not.toHaveBeenCalled()
    })

    it('reviews the fixed licence and selected schools and aborts without any POST request', async () => {
        const get = vi.fn().mockResolvedValue({
            data: {
                schools: [
                    { id: 1, long_name: 'Schule A', school_licence_id: 501, valid_until: null, can_revoke: true },
                    { id: 2, long_name: 'Schule B', school_licence_id: 502, valid_until: null, can_revoke: true },
                    { id: 3, long_name: 'Schule C', school_licence_id: 503, valid_until: null, can_revoke: true },
                ],
            },
        })
        const post = vi.fn().mockResolvedValue({ status: 200, data: [] })
        vi.stubGlobal('axios', { get, post })
        const { wrapper } = mountLicences({ schoolOnly: true })
        await flushPromises()

        await buttonWithText(rowFor(wrapper, 'Basismodul'), 'Schulen anzeigen').trigger('click')
        await flushPromises()
        await wrapper.get('input[aria-label="Schule A auswählen"]').setValue(true)
        await wrapper.get('input[aria-label="Schule C auswählen"]').setValue(true)

        await buttonWithText(wrapper.get('[role="dialog"]'), 'Lizenz entziehen …').trigger('click')
        await flushPromises()

        const review = wrapper.get('[role="dialog"]')
        expect(review.find('#licence-schools-dialog-title').text()).toBe('Zugeordnete Schulen')
        expect(review.find('.licence-dialog-subtitle').text()).toBe('Basismodul')
        expect(review.get('.licence-revoke-review').text()).toContain('Basismodul')
        expect(review.get('.licence-revoke-targets').text()).toContain('Schule A')
        expect(review.get('.licence-revoke-targets').text()).toContain('Schule C')
        expect(review.get('.licence-revoke-targets').text()).not.toContain('Schule B')
        expect(post).not.toHaveBeenCalled()

        await buttonWithText(review, 'Abbrechen').trigger('click')
        await flushPromises()
        expect(wrapper.find('.licence-revoke-review').exists()).toBe(false)
        expect(wrapper.get('[role="dialog"]').text()).toContain('Schule B')
        expect(post).not.toHaveBeenCalled()

        await buttonWithText(wrapper.get('[role="dialog"]'), 'Schließen').trigger('click')
        await flushPromises()
        expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
        expect(post).not.toHaveBeenCalled()
    })

    it('revokes only the confirmed subset sequentially, isolates partial errors and refreshes once', async () => {
        const get = vi.fn().mockResolvedValue({
            data: {
                schools: [
                    { id: 1, long_name: 'Schule A', school_licence_id: 501, valid_until: null, can_revoke: true },
                    { id: 2, long_name: 'Schule B', school_licence_id: 502, valid_until: null, can_revoke: true },
                    { id: 3, long_name: 'Schule C Netzfehler', school_licence_id: 503, valid_until: null, can_revoke: true },
                    { id: 4, long_name: 'Schule D ungewählt', school_licence_id: 505, valid_until: null, can_revoke: true },
                    { id: 5, long_name: 'Schule E gesperrt', school_licence_id: 506, valid_until: null, can_revoke: false },
                ],
            },
        })
        const post = vi.fn().mockImplementation(async (_url: string, payload: any) => {
            if (payload.school_licence_id === 502) {
                throw { response: { status: 422, data: { message: 'Benutzerlizenzen vorhanden.' } } }
            }
            if (payload.school_licence_id === 503) {
                throw new Error('Network Error')
            }
            return { status: 200, data: [] }
        })
        vi.stubGlobal('axios', { get, post })
        const { wrapper, indexSpy, loadConfigSpy } = mountLicences({
            schoolOnly: true,
            meta: { from: 11, to: 20, total: 30, current_page: 3, last_page: 4 },
        })
        await flushPromises()

        await buttonWithText(rowFor(wrapper, 'Basismodul'), 'Schulen anzeigen').trigger('click')
        await flushPromises()
        indexSpy.mockClear()

        await wrapper.get('input[aria-label="Schule A auswählen"]').setValue(true)
        await wrapper.get('input[aria-label="Schule B auswählen"]').setValue(true)
        await wrapper.get('input[aria-label="Schule C Netzfehler auswählen"]').setValue(true)
        await buttonWithText(wrapper.get('[role="dialog"]'), 'Lizenz entziehen …').trigger('click')
        await flushPromises()
        expect(post).not.toHaveBeenCalled()

        await buttonWithText(wrapper.get('[role="dialog"]'), 'Entzug bestätigen').trigger('click')
        await flushPromises()
        await flushPromises()

        expect(post).toHaveBeenCalledTimes(3)
        expect(post.mock.calls.map((call) => call[1].school_licence_id)).toEqual([501, 502, 503])
        expect(post).toHaveBeenNthCalledWith(1, expect.stringContaining('delete_licence'), { school_licence_id: 501 })
        expect(post).toHaveBeenNthCalledWith(2, expect.stringContaining('delete_licence'), { school_licence_id: 502 })

        const list = wrapper.get('.licence-schools-scanlist')
        expect(list.findAll('.licence-school-name').map((item) => item.text())).toEqual([
            'Schule B',
            'Schule C Netzfehler',
            'Schule D ungewählt',
            'Schule E gesperrt',
        ])
        const resultBlock = wrapper.get('.licence-revoke-result')
        expect(resultBlock.get('[role="status"]').text()).toContain('1 Lizenz entzogen')
        expect(resultBlock.get('[role="status"]').text()).toContain('2 Entzüge fehlgeschlagen')
        expect(resultBlock.get('.licence-revoke-failures').text()).toContain('Schule B: Benutzerlizenzen vorhanden.')
        expect(resultBlock.get('.licence-revoke-failures').text()).toContain('Schule C Netzfehler: Entzug fehlgeschlagen.')
        expect(list.text()).toContain('Benutzerlizenzen vorhanden.')
        expect((wrapper.get('input[aria-label="Schule B auswählen"]').element as HTMLInputElement).checked).toBe(false)

        expect(indexSpy).toHaveBeenCalledTimes(1)
        expect(indexSpy).toHaveBeenCalledWith(3)
        expect(loadConfigSpy).toHaveBeenCalledTimes(1)

        // Nach der Ergebnisanzeige bleibt nur der offene Rest neu auswählbar.
        await wrapper.get('.licence-schools-select-all input').setValue(true)
        expect((wrapper.get('input[aria-label="Schule B auswählen"]').element as HTMLInputElement).checked).toBe(true)
        expect((wrapper.get('input[aria-label="Schule C Netzfehler auswählen"]').element as HTMLInputElement).checked).toBe(true)
        expect((wrapper.get('input[aria-label="Schule D ungewählt auswählen"]').element as HTMLInputElement).checked).toBe(true)
        expect((wrapper.get('input[aria-label="Schule E gesperrt auswählen"]').element as HTMLInputElement).checked).toBe(false)
        expect(wrapper.find('input[aria-label="Schule A auswählen"]').exists()).toBe(false)
        await buttonWithText(wrapper.get('[role="dialog"]'), 'Lizenz entziehen …').trigger('click')
        await flushPromises()
        expect(wrapper.get('.licence-revoke-targets').text()).toContain('Schule B')
        expect(wrapper.get('.licence-revoke-targets').text()).not.toContain('Schule A')
    })

    it('prevents double processing and closing while revoke requests are pending and keeps results on refresh failure', async () => {
        const deferred = Promise.withResolvers<{ status: number; data: unknown[] }>()
        const secondDeferred = Promise.withResolvers<{ status: number; data: unknown[] }>()
        const get = vi.fn().mockResolvedValue({
            data: {
                schools: [
                    { id: 1, long_name: 'Schule A', school_licence_id: 601, valid_until: null, can_revoke: true },
                    { id: 2, long_name: 'Schule B', school_licence_id: 602, valid_until: null, can_revoke: true },
                ],
            },
        })
        const post = vi
            .fn()
            .mockReturnValueOnce(deferred.promise)
            .mockReturnValueOnce(secondDeferred.promise)
        vi.stubGlobal('axios', { get, post })
        const { wrapper, indexSpy, loadConfigSpy } = mountLicences({ schoolOnly: true })
        await flushPromises()

        await buttonWithText(rowFor(wrapper, 'Basismodul'), 'Schulen anzeigen').trigger('click')
        await flushPromises()
        await wrapper.get('.licence-schools-select-all input').setValue(true)
        await buttonWithText(wrapper.get('[role="dialog"]'), 'Lizenz entziehen …').trigger('click')
        await flushPromises()

        indexSpy.mockClear()
        indexSpy.mockRejectedValueOnce(new Error('Katalog-Refresh fehlgeschlagen'))
        loadConfigSpy.mockRejectedValueOnce(new Error('Config-Refresh fehlgeschlagen'))

        const confirmButton = () => buttonWithText(wrapper.get('[role="dialog"]'), 'Entzug bestätigen')
        await Promise.all([confirmButton().trigger('click'), confirmButton().trigger('click')])
        expect(post).toHaveBeenCalledTimes(1)
        expect(post).toHaveBeenCalledWith(expect.any(String), { school_licence_id: 601 })

        expect(wrapper.vm.schoolsDialogOpen).toBe(true)
        wrapper.vm.closeSchoolsDialog()
        await flushPromises()
        expect(wrapper.get('[role="dialog"]').exists()).toBe(true)
        expect(confirmButton().attributes('disabled')).toBeDefined()
        expect(buttonWithText(wrapper.get('[role="dialog"]'), 'Abbrechen').attributes('disabled')).toBeDefined()
        expect(wrapper.find('.licence-school-checkbox input:not(:disabled)').exists()).toBe(false)

        deferred.resolve({ status: 200, data: [] })
        await flushPromises()
        expect(post).toHaveBeenCalledTimes(2)
        expect(post).toHaveBeenLastCalledWith(expect.any(String), { school_licence_id: 602 })

        secondDeferred.resolve({ status: 200, data: [] })
        await flushPromises()
        await flushPromises()

        expect(post).toHaveBeenCalledTimes(2)
        expect(indexSpy).toHaveBeenCalledTimes(1)
        expect(loadConfigSpy).toHaveBeenCalledTimes(1)
        expect(wrapper.find('.licence-schools-scanlist').exists()).toBe(false)
        expect(wrapper.get('.licence-revoke-result').text()).toContain('2 Lizenzen entzogen')
    })

    it('opens create/edit licence dialog based on action', () => {
        expect((Licences as any).computed.licenceDialogOpen.get.call({ action: 'create_licence' })).toBe(true)
        expect((Licences as any).computed.licenceDialogOpen.get.call({ action: 'edit_licence' })).toBe(true)
        expect((Licences as any).computed.licenceDialogOpen.get.call({ action: '' })).toBe(false)

        const ctx = { action: 'create_licence' }
        ;(Licences as any).computed.licenceDialogOpen.set.call(ctx, false)
        expect(ctx.action).toBe('')
    })

    it('computes licence dialog title from action', () => {
        expect((Licences as any).computed.licenceDialogTitle.call({ action: 'create_licence' })).toBe('Neue Lizenz')
        expect((Licences as any).computed.licenceDialogTitle.call({ action: 'edit_licence' })).toBe('Lizenz ändern')
        expect((Licences as any).computed.licenceDialogTitle.call({ action: '' })).toBe('Lizenz')
    })

    it('opens licence model dialog based on action', () => {
        expect((Licences as any).computed.licenceModelDialogOpen.get.call({ action: 'licence_model' })).toBe(true)
        expect((Licences as any).computed.licenceModelDialogOpen.get.call({ action: '' })).toBe(false)

        const ctx = { action: 'licence_model' }
        ;(Licences as any).computed.licenceModelDialogOpen.set.call(ctx, false)
        expect(ctx.action).toBe('')
        expect((Licences as any).computed.licenceModelDialogMaxWidth.call({})).toBe(1100)
    })

    it('opens delete dialog based on action', () => {
        expect((Licences as any).computed.licenceDeleteDialogOpen.get.call({ action: 'delete_licence' })).toBe(true)
        expect((Licences as any).computed.licenceDeleteDialogOpen.get.call({ action: '' })).toBe(false)

        const ctx = { action: 'delete_licence' }
        ;(Licences as any).computed.licenceDeleteDialogOpen.set.call(ctx, false)
        expect(ctx.action).toBe('')
    })

    it('computes total count from meta with fallback to local list length', () => {
        const withMeta = {
            meta: { total: 12 },
            licences: [{ id: 1 }, { id: 2 }],
        }
        const withoutMeta = {
            meta: {},
            licences: [{ id: 1 }, { id: 2 }, { id: 3 }],
        }

        expect((Licences as any).computed.totalLicencesCount.call(withMeta)).toBe(12)
        expect((Licences as any).computed.totalLicencesCount.call(withoutMeta)).toBe(3)
    })

    it('builds safe pagination meta defaults', () => {
        const ctx = {
            meta: {
                from: 2,
                to: 5,
                total: 9,
                current_page: 2,
                last_page: 4,
            },
            licences: [{ id: 1 }],
        }

        expect((Licences as any).computed.safeMeta.call(ctx)).toEqual({
            from: 2,
            to: 5,
            total: 9,
            current_page: 2,
            last_page: 4,
        })

        expect(
            (Licences as any).computed.safeMeta.call({
                meta: {},
                licences: [{ id: 10 }, { id: 20 }],
            })
        ).toEqual({
            from: 0,
            to: 0,
            total: 2,
            current_page: 1,
            last_page: 1,
        })
    })

    it('supports single-selection state updates', () => {
        const ctx = {
            selected_licences: [],
        }

        ;(Licences as any).methods.onSelectedLicencesUpdate.call(ctx, [11])
        expect(ctx.selected_licences).toEqual([11])
        expect((Licences as any).methods.isSelectedLicence.call(ctx, 11)).toBe(true)

        ;(Licences as any).methods.onSelectedLicencesUpdate.call(ctx, [])
        expect(ctx.selected_licences).toEqual([])
        expect((Licences as any).methods.isSelectedLicence.call(ctx, 12)).toBe(false)
    })

    it('keeps only the last selected licence when multiple values are emitted', () => {
        const ctx = {
            selected_licences: [],
        }

        ;(Licences as any).methods.onSelectedLicencesUpdate.call(ctx, [11, 12, 13])
        expect(ctx.selected_licences).toEqual([13])

        ;(Licences as any).methods.onSelectedLicencesUpdate.call(ctx, [12])
        expect(ctx.selected_licences).toEqual([12])

        ;(Licences as any).methods.onSelectedLicencesUpdate.call(ctx, null)
        expect(ctx.selected_licences).toEqual([])
    })

    it('normalizes the structured licence editor model with role arrays and prices', () => {
        const methods = (Licences as any).methods
        const ctx = {
            ...methods,
        }

        const normalized = methods.normalizeLicenceModel.call(ctx, {
            school_licence_enabled: true,
            school_price_per_year: '199',
            school_included_storage_gb: '10',
            school_extra_storage_step_gb: '100',
            school_extra_storage_step_price: '5',
            admin_licence_enabled: true,
            admin_price_per_year: '59',
            admin_role_names: ['admin', 'register_admin', 'admin'],
            admin_included_storage_gb: '10',
            admin_extra_storage_step_gb: '100',
            admin_extra_storage_step_price: '5',
            user_licence_enabled: true,
            user_price_per_year: '29',
            user_included_storage_gb: '10',
            user_extra_storage_step_gb: '100',
            user_extra_storage_step_price: '5',
            user_role_names: ['teacher'],
        })

        expect(normalized).toEqual({
            school_licence_enabled: true,
            school_price_per_year: '199',
            school_storage_enabled: true,
            school_included_storage_gb: '10',
            school_extra_storage_step_gb: '100',
            school_extra_storage_step_price: '5',
            admin_licence_enabled: true,
            admin_price_per_year: '59',
            admin_role_names: ['admin', 'register_admin'],
            admin_storage_enabled: true,
            admin_included_storage_gb: '10',
            admin_extra_storage_step_gb: '100',
            admin_extra_storage_step_price: '5',
            user_licence_enabled: true,
            user_price_per_year: '29',
            user_storage_enabled: true,
            user_included_storage_gb: '10',
            user_extra_storage_step_gb: '100',
            user_extra_storage_step_price: '5',
            user_role_names: ['teacher'],
        })
    })

    it('converts boolean-like values while normalizing the licence model', () => {
        const methods = (Licences as any).methods
        const ctx = {
            ...methods,
        }

        expect(methods.toBool.call(ctx, 'ja', false)).toBe(true)
        expect(methods.toBool.call(ctx, 'nein', true)).toBe(false)
        expect(methods.toBool.call(ctx, 1, false)).toBe(true)

        const normalized = methods.normalizeLicenceModel.call(ctx, {
            school_licence_enabled: 'nein',
            admin_licence_enabled: 'ja',
            user_licence_enabled: 0,
            admin_role_names: ['admin'],
        })

        expect(normalized.school_licence_enabled).toBe(false)
        expect(normalized.admin_licence_enabled).toBe(true)
        expect(normalized.user_licence_enabled).toBe(false)
    })

    it('tracks storage tariff opt-in per licence layer and clears values when disabled', () => {
        const methods = (Licences as any).methods
        const ctx = {
            ...methods,
            currentLicenceModel: {
                school_storage_enabled: true,
                school_included_storage_gb: '5',
                school_extra_storage_step_gb: '25',
                school_extra_storage_step_price: '3',
            },
        }

        expect(
            methods.hasStorageTariffConfigured.call(ctx, 'school', {
                school_included_storage_gb: '',
                school_extra_storage_step_gb: '25',
                school_extra_storage_step_price: '',
            })
        ).toBe(true)

        methods.setStorageEnabled.call(ctx, 'school', false)

        expect(ctx.currentLicenceModel.school_storage_enabled).toBe(false)
        expect(ctx.currentLicenceModel.school_included_storage_gb).toBe('')
        expect(ctx.currentLicenceModel.school_extra_storage_step_gb).toBe('')
        expect(ctx.currentLicenceModel.school_extra_storage_step_price).toBe('')

        methods.setStorageEnabled.call(ctx, 'school', true)

        expect(ctx.currentLicenceModel.school_storage_enabled).toBe(true)
    })

    it('validates cost fields as positive integers or empty', () => {
        const methods = (Licences as any).methods
        const rule = methods.positiveIntegerOrNull.call({})

        expect(rule('')).toBe(true)
        expect(rule('199')).toBe(true)
        expect(rule('0')).toBe('Es muss sich um eine positive ganze Zahl handeln oder leer sein.')
        expect(rule('29.5')).toBe('Es muss sich um eine positive ganze Zahl handeln oder leer sein.')
        expect(rule('-3')).toBe('Es muss sich um eine positive ganze Zahl handeln oder leer sein.')
    })

    it('accepts integer values for max length validation on numeric licence fields', () => {
        const rule = maxLength(255)

        expect(rule(200)).toBe(true)
        expect(rule('200')).toBe(true)
    })

    it('validates start and end day-month values in TT.MM. format', () => {
        const methods = (Licences as any).methods
        const ctx = {
            ...methods,
        }
        const validDayMonth = methods.validDayMonth.call(ctx)

        expect(validDayMonth('01.09.')).toBe(true)
        expect(validDayMonth('31.02.')).toBe('Das Datum muss im Format TT.MM. angegeben werden.')
        expect(methods.normalizeDayMonthDisplayValue.call(ctx, '1.9.')).toBe('1.9.')
        expect(methods.normalizeDayMonthDisplayValue.call(ctx, '01.09')).toBe('01.09.')
    })

    it('stores wildcard user role selection with the Alle action', () => {
        const methods = (Licences as any).methods
        const ctx = {
            ...methods,
            currentLicenceModel: {
                user_role_names: ['teacher'],
            },
            availableRoles: [
                { id: 1, name: 'teacher' },
                { id: 2, name: 'student' },
                { id: 3, name: 'teacher' },
                { id: 4, name: ' ' },
            ],
        }

        methods.selectAllUserRoles.call(ctx)

        expect(ctx.currentLicenceModel.user_role_names).toEqual(['*'])
        expect(methods.usesAllUserRoles.call(ctx)).toBe(true)
        expect(methods.displayRoleName.call(ctx, '*')).toBe('Alle')
        expect(methods.formatSelectedRoleNames.call(ctx, ['*'])).toBe('Alle')
        expect(methods.isUserRoleSelected.call(ctx, 'teacher')).toBe(true)
        expect(methods.isUserRoleSelected.call(ctx, 'student')).toBe(true)
    })

    it('formats overview prices for the licence cards', () => {
        const methods = (Licences as any).methods

        expect(methods.overviewPriceLabel.call({}, '199')).toBe('EUR 199 / Jahr')
        expect(methods.overviewPriceLabel.call({}, '59', 'month')).toBe('EUR 59 / Monat')
        expect(methods.overviewPriceLabel.call({}, '')).toBe('')
        expect(methods.overviewPriceLabel.call({}, null)).toBe('')
        expect(
            methods.overviewStorageTariffLabel.call({}, 'user', {
                user_included_storage_gb: '10',
                user_extra_storage_step_gb: '100',
                user_extra_storage_step_price: '5',
            })
        ).toBe('inkl. 10 GB, + EUR 5 / 100 GB')
        expect(
            methods.overviewStorageTariffLabel.call({}, 'user', {
                user_included_storage_gb: '10',
                user_extra_storage_step_gb: '',
                user_extra_storage_step_price: '5',
            })
        ).toBe('')
        expect(methods.overviewDateRangeLabel.call(methods, '01.08.', '31.07.')).toBe('Zeitraum: 01.08. - 31.07.')
        expect(methods.overviewDateRangeLabel.call(methods, '01.08.', '')).toBe('Zeitraum: 01.08. - 31.07.')
        expect(methods.overviewDateRangeLabel.call(methods, '01.08.', '31.08.')).toBe('Zeitraum: 01.08. - 31.08.')
        expect(methods.overviewDateRangeLabel.call(methods, '', '')).toBe('')
        expect(methods.derivePreviousDayMonthDisplayValue.call(methods, '01.08.')).toBe('31.07.')
    })

    it('shows overview badges only for needed licence layers', () => {
        const methods = (Licences as any).methods

        expect(
            methods.hasVisibleOverviewLicenceBadges.call({}, {
                school_licence_enabled: false,
                admin_licence_enabled: false,
                user_licence_enabled: false,
            })
        ).toBe(false)

        expect(
            methods.hasVisibleOverviewLicenceBadges.call({}, {
                school_licence_enabled: false,
                admin_licence_enabled: true,
                user_licence_enabled: false,
            })
        ).toBe(true)
    })

    it('renders compact type chips and opens model, master data and delete directly for the clicked licence', async () => {
        const { wrapper, licenceStore, adminStore, deleteSpy } = mountLicences()
        await flushPromises()

        expect(wrapper.get('#licences-heading').text()).toBe('Lizenzen')
        expect(wrapper.get('.licences-count').text()).toBe('3 Lizenzen')
        expect(wrapper.find('.licences-pagination').exists()).toBe(false)
        expect(wrapper.text()).not.toContain('Admin-Rollen')
        expect(wrapper.text()).not.toContain('User-Rollen')
        expect(wrapper.text()).not.toContain('Keine Rollen hinterlegt')

        const basisRow = rowFor(wrapper, 'Basismodul')
        expect(basisRow.findAll('.licence-type-chip').map((chip: any) => chip.text().trim())).toEqual(['Schullizenz'])
        expect(basisRow.text()).toContain('Zeitraum: 01.08. - 31.07.')

        const proRow = rowFor(wrapper, 'Stundenpläne Pro')
        expect(proRow.findAll('.licence-type-chip').map((chip: any) => chip.text().trim())).toEqual(['Admin', 'User-Lizenz'])
        expect(rowFor(wrapper, 'Ungebundenes Modul').text()).toContain('Kein Lizenztyp aktiv')

        expect(licenceStore.selected_licences).toEqual([])
        await buttonWithText(proRow, 'Lizenzmodell').trigger('click')
        await flushPromises()

        expect(licenceStore.selected_licences).toEqual([22])
        expect(adminStore.action).toBe('licence_model')
        expect(wrapper.get('.licence-dialog-subtitle').text()).toBe('Stundenpläne Pro')
        expect(buttonWithText(wrapper, 'Speichern').attributes('aria-label')).toBeUndefined()

        await buttonWithText(wrapper, 'Abbrechen').trigger('click')
        expect(adminStore.action).toBe('')

        await buttonWithText(rowFor(wrapper, 'Stundenpläne Pro'), 'Stammdaten').trigger('click')
        await flushPromises()
        expect(licenceStore.selected_licences).toEqual([22])
        expect(wrapper.vm.data.id).toBe(22)
        expect(wrapper.vm.data.name).toBe('Stundenpläne Pro')
        expect(wrapper.findAll('input').some((input: any) => input.element.value === 'Stundenpläne Pro')).toBe(true)
        expect(wrapper.text()).toContain('End-Datum wird automatisch auf den Vortag gesetzt.')

        await buttonWithText(wrapper, 'Abbrechen').trigger('click')
        await flushPromises()
        expect(licenceStore.selected_licences).toEqual([22])

        await buttonWithText(rowFor(wrapper, 'Basismodul'), 'Löschen').trigger('click')
        await flushPromises()
        expect(licenceStore.selected_licences).toEqual([11])
        expect(wrapper.get('.licence-delete-copy').text()).toContain('Basismodul')

        await wrapper.get('.licence-dialog-form').trigger('submit')
        await flushPromises()
        expect(deleteSpy).toHaveBeenCalledTimes(1)
        expect(deleteSpy).toHaveBeenCalledWith([11])
    })

    it('offers master data but not the licence model editor in the school-only overview', async () => {
        const { wrapper, adminStore } = mountLicences({ schoolOnly: true })
        await flushPromises()

        expect(wrapper.find('button[aria-label^="Lizenzmodell für"]').exists()).toBe(false)

        adminStore.action = 'licence_model'
        await nextTick()
        expect(wrapper.find('[role="dialog"]').exists()).toBe(false)

        await buttonWithText(rowFor(wrapper, 'Basismodul'), 'Stammdaten').trigger('click')
        await flushPromises()
        const dialog = wrapper.get('[role="dialog"]')
        expect(dialog.text()).toContain('Stammdaten und Lizenzzeitraum')
        expect(dialog.get('input').element.value).toBe('Basismodul')
    })

    it('hides tariff, roles and storage for inactive tiers and keeps them intact when toggled or saved', async () => {
        const { wrapper, saveModelSpy } = mountLicences()
        await flushPromises()

        await buttonWithText(rowFor(wrapper, 'Stundenpläne Pro'), 'Lizenzmodell').trigger('click')
        await flushPromises()

        const schoolTier = () => wrapper.get('[data-tier="school"]')
        const adminTier = () => wrapper.get('[data-tier="admin"]')

        expect(schoolTier().findComponent(VSwitch).props('modelValue')).toBe(false)
        expect(schoolTier().text()).not.toContain('Basis-Tarif pro Jahr')
        expect(schoolTier().findAll('input[inputmode="numeric"]')).toHaveLength(0)

        expect(adminTier().text()).toContain('Wer braucht diese Lizenz?')
        expect(adminTier().text()).toContain('Basis-Tarif pro Monat')
        expect(adminTier().text()).toContain('Inkl. Speicher (GB)')
        expect(adminTier().findComponent(VAutocomplete).props('modelValue')).toEqual(['admin'])

        await adminTier().findComponent(VSwitch).setValue(false)
        await flushPromises()

        expect(adminTier().findComponent(VSwitch).exists()).toBe(true)
        expect(adminTier().findComponent(VAutocomplete).exists()).toBe(false)
        expect(adminTier().text()).not.toContain('Wer braucht diese Lizenz?')
        expect(adminTier().text()).not.toContain('Basis-Tarif pro Monat')
        expect(adminTier().text()).not.toContain('Inkl. Speicher (GB)')

        await adminTier().findComponent(VSwitch).setValue(true)
        await flushPromises()

        expect(adminTier().findComponent(VAutocomplete).props('modelValue')).toEqual(['admin'])
        expect((adminTier().find('input[inputmode="numeric"]').element as HTMLInputElement).value).toBe('59')

        await schoolTier().findComponent(VSwitch).setValue(true)
        await flushPromises()
        expect(schoolTier().text()).toContain('Basis-Tarif pro Jahr')

        await adminTier().findComponent(VSwitch).setValue(false)
        await flushPromises()
        await wrapper.get('.licence-dialog-form').trigger('submit')
        await flushPromises()

        expect(saveModelSpy).toHaveBeenCalledTimes(1)
        const [licenceId, payload] = saveModelSpy.mock.calls[0] as [number, any]
        expect(licenceId).toBe(22)
        expect(payload.school_licence_enabled).toBe(true)
        expect(payload.school_price_per_year).toBe('199')
        expect(payload.admin_licence_enabled).toBe(false)
        expect(payload.admin_role_names).toEqual(['admin'])
        expect(payload.admin_price_per_year).toBe('59')
    })

    it('blocks saving active tiers without roles with an inline hint until valid roles or Alle Rollen are set', async () => {
        const { wrapper, saveModelSpy } = mountLicences({
            licences: [
                {
                    id: 44,
                    name: 'Rollenprüfung',
                    long_name: '',
                    start_day_month: '01.08.',
                    end_day_month: '31.07.',
                    licence_model: {
                        school_licence_enabled: true,
                        admin_licence_enabled: true,
                        admin_role_names: [],
                        user_licence_enabled: false,
                        user_role_names: [],
                    },
                },
            ],
        })
        await flushPromises()

        await buttonWithText(rowFor(wrapper, 'Rollenprüfung'), 'Lizenzmodell').trigger('click')
        await flushPromises()

        const adminTier = () => wrapper.get('[data-tier="admin"]')
        const userTier = () => wrapper.get('[data-tier="user"]')

        expect(adminTier().get('.licence-inline-error').text()).toContain('mindestens eine Rolle')
        await wrapper.get('.licence-dialog-form').trigger('submit')
        await flushPromises()
        expect(saveModelSpy).not.toHaveBeenCalled()

        await adminTier().findComponent(VAutocomplete).setValue(['admin'])
        await flushPromises()
        expect(adminTier().find('.licence-inline-error').exists()).toBe(false)

        await userTier().findComponent(VSwitch).setValue(true)
        await flushPromises()
        expect(userTier().get('.licence-inline-error').text()).toContain('mindestens eine Rolle')

        await buttonWithText(userTier(), 'Alle Rollen').trigger('click')
        await flushPromises()
        expect(userTier().find('.licence-inline-error').exists()).toBe(false)
        expect(userTier().findComponent(VAutocomplete).props('modelValue')).toEqual(['*'])
        expect((userTier().findComponent(VAutocomplete).props('items') as any[])[0]).toEqual({ title: 'Alle Rollen', value: '*' })

        await wrapper.get('.licence-dialog-form').trigger('submit')
        await flushPromises()
        expect(saveModelSpy).toHaveBeenCalledTimes(1)
        const [, payload] = saveModelSpy.mock.calls[0] as [number, any]
        expect(payload.admin_role_names).toEqual(['admin'])
        expect(payload.user_role_names).toEqual(['*'])
    })

    it('keeps edits made while roles are still loading instead of overwriting the draft afterwards', async () => {
        let resolveRoles: (value: boolean) => void = () => {}
        const rolesPromise = new Promise<boolean>((resolve) => {
            resolveRoles = resolve
        })
        const { wrapper, roleStore } = mountLicences({
            roles: [],
            loadRoles: () => rolesPromise,
            licences: [
                {
                    id: 55,
                    name: 'Async-Rollen',
                    long_name: '',
                    licence_model: {
                        school_licence_enabled: true,
                        admin_licence_enabled: false,
                        admin_role_names: [],
                        user_licence_enabled: false,
                        user_role_names: ['teacher'],
                    },
                },
            ],
        })
        await flushPromises()

        await buttonWithText(rowFor(wrapper, 'Async-Rollen'), 'Lizenzmodell').trigger('click')
        await flushPromises()
        expect(roleStore.loadRoles).toHaveBeenCalledTimes(1)

        const userTier = () => wrapper.get('[data-tier="user"]')
        await userTier().findComponent(VSwitch).setValue(true)
        await userTier().findComponent(VAutocomplete).setValue(['register_admin'])
        await flushPromises()

        roleStore.roles = [...defaultRoles]
        resolveRoles(true)
        await flushPromises()

        expect(userTier().findComponent(VSwitch).props('modelValue')).toBe(true)
        expect(userTier().findComponent(VAutocomplete).props('modelValue')).toEqual(['register_admin'])
    })

    it('runs store search with page 1 and clear, shows pagination only on multiple pages and prevents double model saves', async () => {
        let resolveSave: (value: unknown) => void = () => {}
        const savePromise = new Promise((resolve) => {
            resolveSave = resolve
        })
        const { wrapper, licenceStore, indexSpy, saveModelSpy } = mountLicences({
            saveLicenceModel: () => savePromise,
        })
        await flushPromises()

        const searchInput = wrapper.get('.licences-search input')
        await searchInput.setValue('Planung')
        await wrapper.get('form.licences-search').trigger('submit')
        await flushPromises()
        expect(licenceStore.search_string).toBe('Planung')
        expect(indexSpy).toHaveBeenLastCalledWith(1)

        await buttonWithText(wrapper, 'Leeren').trigger('click')
        await flushPromises()
        expect(licenceStore.search_string).toBe('')
        expect(indexSpy).toHaveBeenLastCalledWith(1)

        expect(wrapper.find('.licences-pagination').exists()).toBe(false)
        licenceStore.meta = { ...licenceStore.meta, last_page: 3, current_page: 2 }
        await flushPromises()
        expect(wrapper.find('.licences-pagination').exists()).toBe(true)

        await buttonWithText(rowFor(wrapper, 'Stundenpläne Pro'), 'Lizenzmodell').trigger('click')
        await flushPromises()
        saveModelSpy.mockClear()

        const form = wrapper.get('.licence-dialog-form')
        await form.trigger('submit')
        await flushPromises()
        expect(saveModelSpy).toHaveBeenCalledTimes(1)

        await form.trigger('submit')
        await flushPromises()
        expect(saveModelSpy).toHaveBeenCalledTimes(1)

        resolveSave({ licence_model: {} })
        await flushPromises()
    })

    it('labels all three dialogs via aria-labelledby and restores focus to the trigger or Neue Lizenz after leave', async () => {
        const { wrapper, licenceStore, deleteSpy } = mountLicences({ attachToBody: true })
        await flushPromises()

        const assertDialogLabelled = (expectedTitleId: string, expectedTitleText: string) => {
            const dialog = wrapper.get('[role="dialog"]')
            expect(dialog.attributes('aria-labelledby')).toBe(expectedTitleId)
            expect(wrapper.get(`#${expectedTitleId}`).text()).toBe(expectedTitleText)
        }

        const modelButton = buttonWithText(rowFor(wrapper, 'Stundenpläne Pro'), 'Lizenzmodell')
        await modelButton.trigger('click')
        await flushPromises()
        assertDialogLabelled('licence-model-dialog-title', 'Lizenzmodell')
        await buttonWithText(wrapper, 'Abbrechen').trigger('click')
        await flushPromises()
        expect(document.activeElement).toBe(modelButton.element)

        const editButton = buttonWithText(rowFor(wrapper, 'Stundenpläne Pro'), 'Stammdaten')
        await editButton.trigger('click')
        await flushPromises()
        assertDialogLabelled('licence-form-dialog-title', 'Lizenz ändern')
        await buttonWithText(wrapper, 'Abbrechen').trigger('click')
        await flushPromises()
        expect(document.activeElement).toBe(editButton.element)

        deleteSpy.mockImplementation(async (ids: number[]) => {
            licenceStore.licences = licenceStore.licences.filter((item: any) => !ids.includes(item.id))
            return true
        })
        const deleteButton = buttonWithText(rowFor(wrapper, 'Basismodul'), 'Löschen')
        await deleteButton.trigger('click')
        await flushPromises()
        assertDialogLabelled('licence-delete-dialog-title', 'Lizenz löschen')
        expect(wrapper.get('.licence-delete-copy').text()).toContain('Basismodul')

        await wrapper.get('.licence-dialog-form').trigger('submit')
        await flushPromises()

        expect(deleteButton.element.isConnected).toBe(false)
        expect(document.activeElement).toBe(wrapper.get('#licences-create-btn').element)
    })

    it('sets save busy guards synchronously before pending validation and releases them in finally', async () => {
        const methods = (Licences as any).methods
        const deferred = <T = unknown>() => {
            let resolve!: (value: T) => void
            let reject!: (reason: unknown) => void
            const promise = new Promise<T>((res, rej) => {
                resolve = res
                reject = rej
            })
            return { promise, resolve, reject }
        }

        const formValidation = deferred<any>()
        const formValidate = vi.fn(() => formValidation.promise)
        const updateLicence = vi.fn().mockResolvedValue(true)
        const licenceData = { id: 11, name: 'Basismodul', start_day_month: '01.08.' }
        const licenceCtx: any = {
            is_uploading: false,
            is_valid: false,
            data: licenceData,
            action: 'edit_licence',
            $refs: { form: { validate: formValidate } },
            licenceStore: { update: updateLicence, store: vi.fn() },
            normalizeLicenceDayMonthField: () => {},
        }

        const firstSave = methods.saveLicence.call(licenceCtx, licenceData)
        const secondSave = methods.saveLicence.call(licenceCtx, licenceData)
        expect(licenceCtx.is_uploading).toBe(true)
        expect(formValidate).toHaveBeenCalledTimes(1)

        formValidation.resolve({ valid: true })
        await Promise.all([firstSave, secondSave])
        expect(updateLicence).toHaveBeenCalledTimes(1)
        expect(licenceCtx.is_uploading).toBe(false)

        const modelValidation = deferred<any>()
        const modelValidate = vi.fn(() => modelValidation.promise)
        const saveModelApi = vi.fn().mockResolvedValue({ licence_model: { admin_role_names: ['admin'] } })
        const modelCtx: any = {
            licence_models: {},
            is_saving_licence_model: false,
            is_licence_model_valid: true,
            selectedLicenceId: 22,
            currentLicenceModel: { admin_licence_enabled: true, admin_role_names: ['admin'] },
            missingAdminRoles: false,
            missingUserRoles: false,
            $refs: { licenceModelForm: { validate: modelValidate } },
            licenceStore: { saveLicenceModel: saveModelApi },
            normalizeLicenceModel: (model: unknown) => model,
            closeLicenceModel: vi.fn(),
        }

        const firstModelSave = methods.saveCurrentLicenceModel.call(modelCtx)
        const secondModelSave = methods.saveCurrentLicenceModel.call(modelCtx)
        expect(modelCtx.is_saving_licence_model).toBe(true)
        expect(modelValidate).toHaveBeenCalledTimes(1)

        modelValidation.resolve({ valid: true })
        await Promise.all([firstModelSave, secondModelSave])
        expect(saveModelApi).toHaveBeenCalledTimes(1)
        expect(modelCtx.is_saving_licence_model).toBe(false)
        expect(modelCtx.closeLicenceModel).toHaveBeenCalledTimes(1)

        const failingValidation = deferred<any>()
        modelCtx.$refs.licenceModelForm.validate = vi.fn(() => failingValidation.promise)
        const failingSave = methods.saveCurrentLicenceModel.call(modelCtx)
        expect(modelCtx.is_saving_licence_model).toBe(true)
        failingValidation.reject(new Error('Validation fehlgeschlagen'))
        await expect(failingSave).rejects.toThrow('Validation fehlgeschlagen')
        expect(modelCtx.is_saving_licence_model).toBe(false)
    })

    it('shows masterdata yearly cost including zero and omits missing prices or model and storage prices', async () => {
        const { wrapper } = mountLicences({
            licences: [
                {
                    id: 1,
                    name: 'Tarif 240',
                    start_day_month: '01.08.',
                    end_day_month: '31.07.',
                    price_per_year: 240,
                    licence_model: { school_licence_enabled: true, school_price_per_year: '999' },
                },
                {
                    id: 2,
                    name: 'Tarif 0 Zahl',
                    start_day_month: '01.08.',
                    end_day_month: '31.07.',
                    price_per_year: 0,
                    licence_model: {
                        school_licence_enabled: true,
                        school_price_per_year: '199',
                        admin_licence_enabled: true,
                        admin_price_per_year: '59',
                        admin_extra_storage_step_price: '5',
                    },
                },
                {
                    id: 3,
                    name: 'Tarif 0 Text',
                    price_per_year: '0',
                },
                {
                    id: 4,
                    name: 'Ohne Preis null',
                    price_per_year: null,
                    licence_model: { school_licence_enabled: true, school_price_per_year: '199' },
                },
                {
                    id: 5,
                    name: 'Ohne Preis leer',
                    price_per_year: '   ',
                },
                {
                    id: 6,
                    name: 'Ohne Preis Feld',
                },
            ],
        })
        await flushPromises()

        expect(rowFor(wrapper, 'Tarif 240').text()).toContain('Kosten: EUR 240 / Jahr')
        expect(rowFor(wrapper, 'Tarif 240').text()).not.toContain('999')
        expect(rowFor(wrapper, 'Tarif 0 Zahl').find('.licence-row__price').text()).toBe('Kosten: EUR 0 / Jahr')
        expect(rowFor(wrapper, 'Tarif 0 Zahl').text()).not.toContain('199')
        expect(rowFor(wrapper, 'Tarif 0 Zahl').text()).not.toContain('59')
        expect(rowFor(wrapper, 'Tarif 0 Text').find('.licence-row__price').text()).toBe('Kosten: EUR 0 / Jahr')

        for (const name of ['Ohne Preis null', 'Ohne Preis leer', 'Ohne Preis Feld']) {
            const row = rowFor(wrapper, name)
            expect(row.find('.licence-row__price').exists()).toBe(false)
            expect(row.text()).not.toContain('Kosten:')
        }
        expect(rowFor(wrapper, 'Ohne Preis null').text()).not.toContain('199')
    })

    it('disables delete for assigned licences and keeps master data usable', async () => {
        const { wrapper, adminStore, deleteSpy } = mountLicences({
            licences: [
                {
                    id: 71,
                    name: 'Zugeordnetes Modul',
                    price_per_year: 100,
                    is_in_use: true,
                },
                {
                    id: 72,
                    name: 'Freies Modul',
                    price_per_year: 100,
                    is_in_use: false,
                },
            ],
        })
        await flushPromises()

        const assignedRow = rowFor(wrapper, 'Zugeordnetes Modul')
        const assignedDelete = buttonWithText(assignedRow, 'Löschen')
        expect(assignedDelete.attributes('disabled')).toBeDefined()

        await assignedDelete.trigger('click')
        await flushPromises()
        expect(adminStore.action).toBe('')
        expect(deleteSpy).not.toHaveBeenCalled()

        const assignedMasterData = buttonWithText(assignedRow, 'Stammdaten')
        expect(assignedMasterData.attributes('disabled')).toBeUndefined()
        await assignedMasterData.trigger('click')
        await flushPromises()
        expect(adminStore.action).toBe('edit_licence')
        expect(wrapper.vm.data.id).toBe(71)
        await buttonWithText(wrapper, 'Abbrechen').trigger('click')
        await flushPromises()

        const freeRow = rowFor(wrapper, 'Freies Modul')
        const freeDelete = buttonWithText(freeRow, 'Löschen')
        expect(freeDelete.attributes('disabled')).toBeUndefined()
        await freeDelete.trigger('click')
        await flushPromises()
        expect(adminStore.action).toBe('delete_licence')
    })

    it('blocks delete confirmation when the selected licence becomes assigned while the dialog is open', async () => {
        const { wrapper, licenceStore, adminStore, deleteSpy } = mountLicences({
            licences: [
                {
                    id: 81,
                    name: 'Dialogmodul',
                    is_in_use: false,
                },
            ],
        })
        await flushPromises()

        await buttonWithText(rowFor(wrapper, 'Dialogmodul'), 'Löschen').trigger('click')
        await flushPromises()

        const dialogConfirm = () => buttonWithText(wrapper.get('[role="dialog"]'), 'Löschen')
        expect(dialogConfirm().attributes('disabled')).toBeUndefined()

        licenceStore.licences[0].is_in_use = true
        await nextTick()
        expect(dialogConfirm().attributes('disabled')).toBeDefined()

        await wrapper.get('[role="dialog"] form').trigger('submit')
        await flushPromises()
        expect(deleteSpy).not.toHaveBeenCalled()
        expect(adminStore.action).toBe('delete_licence')

        licenceStore.licences[0].is_in_use = false
        await nextTick()
        expect(dialogConfirm().attributes('disabled')).toBeUndefined()
    })

    it('shows explicit licence types as chips and keeps legacy model badges unchanged', async () => {
        const { wrapper } = mountLicences({
            licences: [
                {
                    id: 101,
                    name: 'Explizite Schullizenz',
                    licence_type: 'school',
                    licence_model: { school_licence_enabled: false, admin_licence_enabled: true, user_licence_enabled: false },
                },
                {
                    id: 102,
                    name: 'Explizite User-Lizenz',
                    licence_type: 'user',
                    licence_model: { school_licence_enabled: true, admin_licence_enabled: false, user_licence_enabled: false },
                },
                {
                    id: 103,
                    name: 'Altbestand null',
                    licence_type: null,
                    licence_model: { school_licence_enabled: true, admin_licence_enabled: false, user_licence_enabled: false },
                },
                {
                    id: 104,
                    name: 'Altbestand ohne Typfeld',
                    licence_model: { school_licence_enabled: false, admin_licence_enabled: false, user_licence_enabled: false },
                },
            ],
        })
        await flushPromises()

        expect(rowFor(wrapper, 'Explizite Schullizenz').findAll('.licence-type-chip').map((chip: any) => chip.text())).toEqual([
            'Schullizenz',
        ])
        expect(rowFor(wrapper, 'Explizite User-Lizenz').findAll('.licence-type-chip').map((chip: any) => chip.text())).toEqual([
            'User-Lizenz',
        ])
        expect(rowFor(wrapper, 'Altbestand null').findAll('.licence-type-chip').map((chip: any) => chip.text())).toEqual(['Schullizenz'])
        expect(rowFor(wrapper, 'Altbestand ohne Typfeld').text()).toContain('Kein Lizenztyp aktiv')
    })

    it('preselects school type on school-only creation and saves explicit school or user choice with role hint', async () => {
        const { wrapper, storeSpy } = mountLicences({ schoolOnly: true })
        await flushPromises()

        await buttonWithText(wrapper, 'Neues Lizenzmodell').trigger('click')
        await flushPromises()

        const select = () => wrapper.getComponent(VSelect)
        expect(select().props('label')).toBe('Lizenztyp')
        expect(select().props('modelValue')).toBe('school')
        expect(select().get('input').element.disabled).toBe(false)
        expect((select().props('items') as any[]).map((item) => item.title)).toEqual(['Schullizenz', 'User-Lizenz'])
        expect(wrapper.find('.licence-type-hint').exists()).toBe(false)

        await wrapper.get('.licence-dialog-body input').setValue('Neues Schulmodell')
        expect(wrapper.get('input[placeholder="TT.MM."]').element.value).toBe('01.08.')
        await flushPromises()
        await wrapper.get('.licence-dialog-form').trigger('submit')
        await flushPromises()

        expect(storeSpy).toHaveBeenCalledTimes(1)
        const firstPayload = storeSpy.mock.calls[0][0] as any
        expect(firstPayload.licence_type).toBe('school')
        expect(firstPayload.name).toBe('Neues Schulmodell')
        expect(firstPayload.start_day_month).toBe('01.08.')

        await buttonWithText(wrapper, 'Neues Lizenzmodell').trigger('click')
        await flushPromises()
        select().vm.$emit('update:modelValue', 'user')
        await flushPromises()

        expect(select().props('modelValue')).toBe('user')
        expect(wrapper.get('.licence-type-hint').text()).toContain('User-Rollen werden separat unter User-Lizenzen konfiguriert.')

        await wrapper.get('.licence-dialog-body input').setValue('Neues Usermodell')
        await wrapper.get('input[placeholder="TT.MM."]').setValue('01.09.')
        await flushPromises()
        await wrapper.get('.licence-dialog-form').trigger('submit')
        await flushPromises()

        expect(storeSpy).toHaveBeenCalledTimes(2)
        expect((storeSpy.mock.calls[1][0] as any).licence_type).toBe('user')
        expect((storeSpy.mock.calls[1][0] as any).name).toBe('Neues Usermodell')
    })

    it('omits licence_type for legacy master data without explicit selection and sends it once chosen', async () => {
        const { wrapper, updateSpy } = mountLicences({
            schoolOnly: true,
            licences: [
                {
                    id: 201,
                    name: 'Altbestand ohne Feld',
                    start_day_month: '01.08.',
                    price_per_year: 100,
                    licence_type_locked: false,
                },
                {
                    id: 202,
                    name: 'Altbestand null',
                    start_day_month: '01.09.',
                    licence_type: null,
                    licence_type_locked: false,
                },
            ],
        })
        await flushPromises()

        await buttonWithText(rowFor(wrapper, 'Altbestand ohne Feld'), 'Stammdaten').trigger('click')
        await flushPromises()
        expect(wrapper.getComponent(VSelect).props('modelValue')).toBeNull()
        expect(wrapper.getComponent(VSelect).get('input').element.disabled).toBe(false)

        wrapper.vm.data.name = 'Altbestand umbenannt'
        await wrapper.get('.licence-dialog-form').trigger('submit')
        await flushPromises()

        expect(updateSpy).toHaveBeenCalledTimes(1)
        const unchangedPayload = updateSpy.mock.calls[0][0] as any
        expect(unchangedPayload).not.toHaveProperty('licence_type')
        expect(unchangedPayload.name).toBe('Altbestand umbenannt')
        expect(unchangedPayload.price_per_year).toBe(100)

        await buttonWithText(rowFor(wrapper, 'Altbestand null'), 'Stammdaten').trigger('click')
        await flushPromises()
        wrapper.getComponent(VSelect).vm.$emit('update:modelValue', 'user')
        await flushPromises()
        await wrapper.get('.licence-dialog-form').trigger('submit')
        await flushPromises()

        expect(updateSpy).toHaveBeenCalledTimes(2)
        expect((updateSpy.mock.calls[1][0] as any).licence_type).toBe('user')
    })

    it('allows free type switching regardless of is_in_use and saves returning to original explicit type', async () => {
        const { wrapper, updateSpy } = mountLicences({
            schoolOnly: true,
            licences: [
                {
                    id: 203,
                    name: 'Freies Usermodell',
                    start_day_month: '01.08.',
                    licence_type: 'user',
                    licence_type_locked: false,
                    is_in_use: true,
                },
            ],
        })
        await flushPromises()

        await buttonWithText(rowFor(wrapper, 'Freies Usermodell'), 'Stammdaten').trigger('click')
        await flushPromises()

        const select = () => wrapper.getComponent(VSelect)
        expect(select().props('modelValue')).toBe('user')
        expect(select().get('input').element.disabled).toBe(false)

        select().vm.$emit('update:modelValue', 'school')
        await flushPromises()
        expect(select().props('modelValue')).toBe('school')
        expect(wrapper.find('.licence-type-hint').exists()).toBe(false)

        select().vm.$emit('update:modelValue', 'user')
        await flushPromises()
        expect(select().props('modelValue')).toBe('user')
        expect(wrapper.get('.licence-type-hint').text()).toContain('User-Lizenzen')

        await wrapper.get('.licence-dialog-form').trigger('submit')
        await flushPromises()

        expect(updateSpy).toHaveBeenCalledTimes(1)
        expect((updateSpy.mock.calls[0][0] as any).licence_type).toBe('user')
    })

    it('preselects an unambiguous legacy school licence without persisting an untouched type', async () => {
        const { wrapper, updateSpy } = mountLicences({
            schoolOnly: true,
            licences: [
                {
                    ...sampleLicences()[0],
                    licence_type: null,
                    licence_type_display: null,
                    licence_type_locked: false,
                },
            ],
        })

        await buttonWithText(rowFor(wrapper, 'Basismodul'), 'Stammdaten').trigger('click')
        expect(wrapper.getComponent(VSelect).props('modelValue')).toBe('school')
        await wrapper.get('.licence-dialog-form').trigger('submit')
        await flushPromises()

        expect(updateSpy).toHaveBeenCalledOnce()
        expect(updateSpy.mock.calls[0][0]).not.toHaveProperty('licence_type')
    })

    it.each([
        ['school', null, 'Schullizenz'],
        [null, 'school', 'Schullizenz'],
        [null, 'user', 'User-Lizenz'],
        [null, 'mixed', 'Schul- und User-Lizenz'],
    ])('shows the locked type (%s, legacy %s) while still saving master data', async (type, displayedType, label) => {
        const { wrapper, updateSpy } = mountLicences({
            schoolOnly: true,
            licences: [
                {
                    id: 204,
                    name: 'Gesperrtes Modell',
                    start_day_month: '01.08.',
                    price_per_year: 120,
                    licence_type: type,
                    licence_type_display: displayedType,
                    licence_type_locked: true,
                    is_in_use: false,
                },
            ],
        })
        await flushPromises()

        await buttonWithText(rowFor(wrapper, 'Gesperrtes Modell'), 'Stammdaten').trigger('click')
        await flushPromises()

        expect(wrapper.findComponent(VSelect).exists()).toBe(false)
        expect(wrapper.get('input[readonly]').element.value).toBe(label)
        const hint = wrapper.get('.licence-type-hint').text()
        expect(hint).toContain('nur vor einer Vergabe geändert werden')
        expect(hint).toContain('Stammdaten bleiben speicherbar')

        const nameInput = wrapper.findAll('input').find((input: any) => input.element.value === 'Gesperrtes Modell')
        expect(nameInput).toBeTruthy()
        expect(nameInput!.attributes('disabled')).toBeUndefined()
        await nameInput!.setValue('Gesperrtes Modell umbenannt')
        wrapper.vm.data.price_per_year = 150
        await flushPromises()

        await wrapper.get('.licence-dialog-form').trigger('submit')
        await flushPromises()

        expect(updateSpy).toHaveBeenCalledTimes(1)
        const payload = updateSpy.mock.calls[0][0] as any
        expect(payload).not.toHaveProperty('licence_type')
        expect(payload.name).toBe('Gesperrtes Modell umbenannt')
        expect(payload.price_per_year).toBe(150)
        expect(wrapper.vm.action).toBe('')
    })

    it('does not offer the licence type select outside school-only master data', async () => {
        const { wrapper } = mountLicences({ schoolOnly: false })
        await flushPromises()

        await buttonWithText(rowFor(wrapper, 'Basismodul'), 'Stammdaten').trigger('click')
        await flushPromises()
        expect(wrapper.findComponent(VSelect).exists()).toBe(false)
        await buttonWithText(wrapper, 'Abbrechen').trigger('click')
        await flushPromises()

        await buttonWithText(wrapper, 'Neue Lizenz').trigger('click')
        await flushPromises()
        expect(wrapper.findComponent(VSelect).exists()).toBe(false)
        expect(wrapper.vm.data.licence_type).toBeNull()
    })
})
