import { createTestingPinia } from '@pinia/testing'
import { fireEvent, render, screen } from '@testing-library/vue'
import { describe, expect, it, vi } from 'vitest'
import Schools from '@/pages/admin/superAdmin/components/Schools.vue'
import { useSchoolStore } from '@/stores/admin/SchoolStore'

const buttonStub = {
    emits: ['click'],
    template: '<button type="button" @click="$emit(\'click\', $event)"><slot /></button>',
}

const colorPickerStub = {
    props: ['modelValue'],
    emits: ['update:modelValue'],
    template: `
        <button
            type="button"
            aria-label="Schulfarbe auswählen"
            @click="$emit('update:modelValue', '#336699')">
            {{ modelValue }}
        </button>
    `,
}

const textFieldStub = {
    props: ['label', 'modelValue', 'disabled'],
    emits: ['update:modelValue'],
    template: '<label>{{ label }}<input :value="modelValue" :disabled="disabled" @input="$emit(\'update:modelValue\', $event.target.value)" /></label>',
}

const checkboxStub = {
    props: ['label', 'modelValue', 'disabled'],
    emits: ['update:modelValue'],
    template: '<label>{{ label }}<input type="checkbox" :checked="modelValue" :disabled="disabled" @change="$emit(\'update:modelValue\', $event.target.checked)" /></label>',
}

const vuetifyStubs = {
    'v-col': { template: '<div><slot /></div>' },
    VCol: { template: '<div><slot /></div>' },
    'v-row': { template: '<div><slot /></div>' },
    VRow: { template: '<div><slot /></div>' },
    'v-btn': buttonStub,
    VBtn: buttonStub,
    'v-list': { template: '<div><slot /></div>' },
    VList: { template: '<div><slot /></div>' },
    'v-list-item': { template: '<div><slot name="title" /><slot /></div>' },
    VListItem: { template: '<div><slot name="title" /><slot /></div>' },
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
    'v-form': { template: '<form><slot /></form>' },
    VForm: { template: '<form><slot /></form>' },
    'v-text-field': textFieldStub,
    VTextField: textFieldStub,
    'v-checkbox': checkboxStub,
    VCheckbox: checkboxStub,
    'v-switch': checkboxStub,
    VSwitch: checkboxStub,
    'v-alert': { template: '<div><slot /></div>' },
    VAlert: { template: '<div><slot /></div>' },
    'v-color-picker': colorPickerStub,
    VColorPicker: colorPickerStub,
}

const schoolPageStubs = {
    ...vuetifyStubs,
    SearchField: true,
    Pagination: true,
    FileUpload: true,
    ProfileSecurityConfirmation: true,
    SchoolAdminSetupPassword: true,
}

describe('School color settings', () => {
    it('lets an admin select a color for their own school', async () => {
        render(Schools, {
            global: {
                plugins: [
                    createTestingPinia({
                        stubActions: true,
                        initialState: {
                            AdminAdminStore: {
                                action: 'edit_school',
                                config: {
                                    roles: ['admin'],
                                    selected_school: {
                                        id: 7,
                                        long_name: 'Testschule',
                                        short_name: 'TS',
                                        email: 'school@example.com',
                                        logo: 'test-school.png',
                                        color: '#1976D2',
                                        is_selectable: true,
                                    },
                                },
                            },
                            AdminSchoolStore: {
                                schools: [],
                                selected_schools: [],
                                meta: {},
                                data: {
                                    id: 7,
                                    long_name: 'Testschule',
                                    short_name: 'TS',
                                    email: 'school@example.com',
                                    color: '#1976D2',
                                    is_selectable: true,
                                },
                            },
                        },
                    }),
                ],
                stubs: schoolPageStubs,
            },
        })

        const schoolStore = useSchoolStore()

        expect(screen.getByRole('button', { name: 'Schulfarbe auswählen' })).toHaveTextContent('#1976D2')
        expect(screen.getByRole('img', { name: 'Logo von Testschule' })).toHaveAttribute('src', '/storage/images/logos/test-school.png')
        expect(screen.queryByText('Hinzufügen')).not.toBeInTheDocument()
        expect(screen.queryByRole('button', { name: 'Cloudways-Struktur' })).not.toBeInTheDocument()

        await fireEvent.click(screen.getByRole('button', { name: 'Schulfarbe auswählen' }))

        expect(schoolStore.data.color).toBe('#336699')
    })

    it('reloads admin config after saving so the shell color changes immediately', async () => {
        const context: any = {
            is_uploading: false,
            is_valid: false,
            $refs: {
                form: {
                    validate: vi.fn(async () => {
                        context.is_valid = true
                    }),
                },
            },
            schoolStore: {
                update: vi.fn().mockResolvedValue(true),
                index: vi.fn().mockResolvedValue(true),
            },
            adminStore: {
                loadConfig: vi.fn().mockResolvedValue(true),
            },
            canManageAllSchools: true,
            selected_schools: [7],
            action: 'edit_school',
            reloadSchoolsAfterChanges: (Schools as any).methods.reloadSchoolsAfterChanges,
            data: {
                id: 7,
                color: '#22aaff',
            },
        }

        await (Schools as any).methods.saveSchool.call(context, context.data)

        expect(context.schoolStore.update).toHaveBeenCalledExactlyOnceWith({ id: 7, color: '#22AAFF' })
        expect(context.schoolStore.index).toHaveBeenCalledOnce()
        expect(context.adminStore.loadConfig).toHaveBeenCalledOnce()
        expect(context.schoolStore.update).toHaveBeenCalledBefore(context.adminStore.loadConfig)
        expect(context.selected_schools).toEqual([])
        expect(context.action).toBe('')
    })
})

describe('Cloudways school structure', () => {
    it('requires a valid preview, the exact school name and confirmation before copying structure', async () => {
        const school = { id: 7, long_name: 'Testschule', short_name: 'TS', color: '#1976D2' }
        const pinia = createTestingPinia({
            stubActions: true,
            initialState: {
                AdminAdminStore: { config: { roles: ['super_admin'] } },
                AdminSchoolStore: { schools: [school], selected_schools: [school.id] },
            },
        })
        const schoolStore = useSchoolStore(pinia)
        const preview = { counts: { schoolyears: 2, teaching_school_hours: 3, teaching_holidays: 4 } }
        const copyPlan = '7c'.repeat(32)
        vi.mocked(schoolStore.previewCloudwaysSchoolSynchronization)
            .mockResolvedValueOnce(preview)
            .mockResolvedValueOnce({ ...preview, copy_plan: copyPlan })
        vi.mocked(schoolStore.synchronizeCloudwaysSchool).mockResolvedValueOnce({ rows: 9 })
        render(Schools, { global: { plugins: [pinia], stubs: schoolPageStubs } })

        const open = screen.getByRole('button', { name: 'Cloudways-Struktur' })
        await fireEvent.click(open)
        expect(schoolStore.previewCloudwaysSchoolSynchronization).toHaveBeenNthCalledWith(1, school.id)
        expect(screen.queryByRole('button', { name: 'Schulstruktur lokal ergänzen' })).not.toBeInTheDocument()

        await fireEvent.click(open)
        const apply = await screen.findByRole('button', { name: 'Schulstruktur lokal ergänzen' })
        const confirm = screen.getByRole('checkbox', { name: 'Ich bestätige die lokale Ergänzung der angezeigten Schulstruktur.' })
        const name = screen.getByRole('textbox', { name: 'Zur Bestätigung exakt eingeben: Testschule' })
        expect(schoolStore.previewCloudwaysSchoolSynchronization).toHaveBeenNthCalledWith(2, school.id)
        expect(screen.getByText('Vorschau aus Cloudways: 2 Schuljahre, 3 Stundenzeiten, 4 schulfreie Tage')).toBeInTheDocument()
        expect(screen.getByText(/Personendaten, Freitexte und Dateien sind ausgeschlossen/)).toBeInTheDocument()
        expect(screen.queryByRole('checkbox', { name: /personen|freitexte|dateien/i })).not.toBeInTheDocument()
        expect(apply).toBeDisabled()

        await fireEvent.update(name, 'Testschule')
        expect(apply).toBeDisabled()
        await fireEvent.update(name, 'testschule')
        await fireEvent.click(confirm)
        expect(apply).toBeDisabled()
        expect(schoolStore.synchronizeCloudwaysSchool).not.toHaveBeenCalled()

        await fireEvent.update(name, 'Testschule')
        expect(apply).toBeEnabled()
        await fireEvent.click(apply)
        expect(schoolStore.synchronizeCloudwaysSchool).toHaveBeenCalledExactlyOnceWith(7, 'Testschule', copyPlan, true)
        expect(await screen.findByText('9 fehlende Einträge wurden lokal ergänzt.')).toBeInTheDocument()
    })
})
