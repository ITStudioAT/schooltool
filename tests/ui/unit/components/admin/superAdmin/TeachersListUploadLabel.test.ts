import { readFileSync } from 'node:fs'
import { createTestingPinia } from '@pinia/testing'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import ProfileSecurityConfirmation from '@/pages/admin/profile/components/ProfileSecurityConfirmation.vue'
import TeachersListImportDialog from '@/pages/admin/superAdmin/components/TeachersListImportDialog.vue'
import FileUpload from '@/pages/components/FileUpload.vue'

afterEach(() => {
    vi.unstubAllGlobals()
})

describe('Teachers list upload label', () => {
    it('labels the import upload as a file upload', () => {
        const importDialogSource = readFileSync(
            'resources/js/pages/admin/superAdmin/components/TeachersListImportDialog.vue',
            'utf8',
        )
        const fileUploadSource = readFileSync('resources/js/pages/components/FileUpload.vue', 'utf8')

        expect(importDialogSource).toMatch(/<FileUpload[\s\S]*?:path="teachersListUploadPath"[\s\S]*?fileLabel[\s\S]*?\/>/)
        expect(importDialogSource).toContain('Excel- oder CSV-Datei (*.xlsx, *.xls, *.csv)')
        expect(importDialogSource).toContain('Nachname/Familienname, Vorname, Email/EMail')
        expect(importDialogSource).toContain('Optional:')
        expect(importDialogSource).toContain('Kurz/Kürzel')
        expect(fileUploadSource).toContain('Ziehen Sie eine Datei hierher oder <i>klicken Sie hier.</i>')
    })

    it('shows a running state until the backend import completion arrives', async () => {
        const index = vi.fn().mockResolvedValue(undefined)
        const context = {
            is_import_running: false,
            is_import_finished: false,
            is_upload_finished: false,
            import_status: null,
            import_message: '',
            startImportStatusPolling: vi.fn(),
            stopImportStatusPolling: vi.fn(),
            teacherStore: { index: vi.fn().mockResolvedValue(true) },
            teachersListStore: { index },
            $emit: vi.fn(),
        }
        const methods = (TeachersListImportDialog as any).methods

        methods.importStarted.call(context)

        expect(context.is_import_running).toBe(true)
        expect(context.is_import_finished).toBe(false)

        methods.fileUploadFinished.call(context)

        expect(context.is_upload_finished).toBe(true)
        expect(context.is_import_running).toBe(true)

        await methods.applyImportCompletion.call(context, {
            status: 200,
            message: 'Lehrerliste importiert.',
        })

        expect(context.is_import_running).toBe(false)
        expect(context.is_import_finished).toBe(true)
        expect(context.import_status).toBe(200)
        expect(context.import_message).toBe('Lehrerliste importiert.')
        expect(index).toHaveBeenCalledOnce()
    })

    it('uses the backend status as a fallback when the Echo event is missing', async () => {
        const get = vi.fn().mockResolvedValue({
            data: {
                state: 'finished',
                status: 200,
                message: 'Lehrerliste importiert.',
            },
        })
        const applyImportCompletion = vi.fn().mockResolvedValue(undefined)
        vi.stubGlobal('axios', { get })

        const context = {
            is_import_running: true,
            import_status: null,
            import_status_poll_in_flight: false,
            applyImportCompletion,
        }

        await (TeachersListImportDialog as any).methods.pollImportStatus.call(context)

        expect(get).toHaveBeenCalledWith('/api/admin/teachers_list_import_status')
        expect(applyImportCompletion).toHaveBeenCalledWith({
            state: 'finished',
            status: 200,
            message: 'Lehrerliste importiert.',
        })
        expect(context.import_status_poll_in_flight).toBe(false)
    })

    it('shows progress for the preview and the confirmed import until the backend finishes', async () => {
        const preview = 'a'.repeat(64)
        const previewResponse = Promise.withResolvers<{ data: unknown }>()
        const get = vi.fn().mockReturnValueOnce(previewResponse.promise).mockResolvedValue({ data: { state: 'running' } })
        const post = vi.fn().mockResolvedValue({ data: { state: 'running' } })
        vi.stubGlobal('axios', { get, post })
        const removeListener = vi.spyOn(window, 'removeEventListener')
        const wrapper = mount(TeachersListImportDialog, {
            props: { modelValue: true },
            global: {
                plugins: [createTestingPinia({ stubActions: true })],
                stubs: {
                    FileUpload: true,
                    ProfileSecurityConfirmation: true,
                    'v-alert': { props: ['title'], template: '<div role="status">{{ title }} <slot /></div>' },
                    'v-btn': {
                        props: { disabled: Boolean },
                        emits: ['click'],
                        template: '<button type="button" :disabled="disabled" @click="$emit(\'click\')"><slot /></button>',
                    },
                    'v-progress-linear': {
                        props: { indeterminate: Boolean },
                        template: '<div role="progressbar" :aria-busy="indeterminate" />',
                    },
                },
            },
        })

        try {
            const upload = wrapper.getComponent(FileUpload)
            upload.vm.$emit('uploadStart')
            upload.vm.$emit('fileUploadFinished')
            await flushPromises()
            expect(get).toHaveBeenCalledWith('/api/admin/teachers_list_import_status')
            expect(wrapper.get('[role="status"]').text()).toContain('Datei wird geprüft')
            expect(wrapper.get('[role="progressbar"]').attributes('aria-busy')).toBe('true')
            expect(post).not.toHaveBeenCalled()

            previewResponse.resolve({ data: { state: 'preview', data: { preview, rows: 1, activations: [], source_activations: [] } } })
            await flushPromises()
            expect(wrapper.get('[role="status"]').text()).toContain('Importvorschau')
            expect(wrapper.find('[role="progressbar"]').exists()).toBe(false)
            await wrapper.findAll('button').find((button) => button.text() === 'Import bestätigen')!.trigger('click')
            const confirmation = wrapper.getComponent(ProfileSecurityConfirmation)
            expect(confirmation.props()).toMatchObject({ modelValue: true, purpose: 'teacher-roster-import', context: { preview } })
            expect(post).not.toHaveBeenCalled()

            confirmation.vm.$emit('update:modelValue', false)
            confirmation.vm.$emit('confirmed')
            await flushPromises()
            expect(post).toHaveBeenCalledExactlyOnceWith('/api/admin/teachers_list/confirm_import', { preview })
            expect(wrapper.get('[role="status"]').text()).toContain('Import läuft')
            expect(wrapper.get('[role="progressbar"]').attributes('aria-busy')).toBe('true')

            window.dispatchEvent(new CustomEvent('teachers-list-import-finished', { detail: { status: 200, message: 'Lehrerliste importiert.' } }))
            await flushPromises()
            expect(wrapper.get('[role="status"]').text()).toContain('Import abgeschlossen')
            expect(wrapper.find('[role="progressbar"]').exists()).toBe(false)
        } finally {
            wrapper.unmount()
            expect(removeListener).toHaveBeenCalledWith('teachers-list-import-finished', expect.any(Function))
            removeListener.mockRestore()
        }
    })

    it('places the import action in Lehrer instead of Lehrerliste', () => {
        const teachersSource = readFileSync('resources/js/pages/admin/superAdmin/components/Teachers.vue', 'utf8')
        const teachersListSource = readFileSync('resources/js/pages/admin/superAdmin/components/TeachersList.vue', 'utf8')

        expect(teachersSource).toContain('prepend-icon="mdi-import"')
        expect(teachersSource).toContain('Importieren')
        expect(teachersSource).toContain('<TeachersListImportDialog v-model="importDialog"')
        expect(teachersListSource).not.toContain('prepend-icon="mdi-import"')
        expect(teachersListSource).not.toContain('@click="is_upload = true"')
    })
})
