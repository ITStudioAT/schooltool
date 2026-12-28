import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { createTestingPinia } from '@pinia/testing'
import { afterAll, afterEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createVuetify } from 'vuetify'
import { VTooltip } from 'vuetify/components/VTooltip'
import CurriculumDetail from '@/pages/admin/teaching/curricula/CurriculumDetail.vue'

const { notify } = vi.hoisted(() => ({ notify: vi.fn() }))

vi.mock('@/stores/spa/NotificationStore', () => ({
    useNotificationStore: () => ({
        notify,
    }),
}))

const loadDocumentsSpy = vi.spyOn((CurriculumDetail as any).methods, 'loadDocuments').mockResolvedValue(undefined)
const loadSelectedUnitFilesSpy = vi
    .spyOn((CurriculumDetail as any).methods, 'loadSelectedUnitFiles')
    .mockResolvedValue(undefined)
const openMaterialAttachmentDialogSpy = vi.spyOn((CurriculumDetail as any).methods, 'openMaterialAttachmentDialog').mockResolvedValue(undefined)

function buildCurriculum(overrides: Record<string, unknown> = {}) {
    return {
        id: 15,
        title: 'Deutsch',
        description: 'Lehrplan',
        is_finished: false,
        semester_count: 2,
        free_weeks: [],
        topics: [],
        ...overrides,
    }
}

function mountCurriculumDetail(
    curriculumOverrides: Record<string, unknown> = {},
    adminConfigOverrides: Record<string, unknown> = {},
    renderTooltip = false,
) {
    const { selected_schoolyear: selectedSchoolyearOverride, ...configOverrides } = adminConfigOverrides
    const pinia = createTestingPinia({
        stubActions: false,
        createSpy: vi.fn,
        initialState: {
            AdminAdminStore: {
                config: {
                    roles: ['teacher'],
                    selected_schoolyear: {
                        from: '2025-09-01',
                        ...((selectedSchoolyearOverride as Record<string, unknown> | undefined) || {}),
                    },
                    ...configOverrides,
                },
            },
        },
    })

    return mount(CurriculumDetail, {
        attachTo: renderTooltip ? document.body : undefined,
        props: {
            curriculum: buildCurriculum(curriculumOverrides),
        },
        global: {
            plugins: [pinia, ...(renderTooltip ? [createVuetify()] : [])],
            components: renderTooltip ? { 'v-tooltip': VTooltip } : {},
            stubs: {
                ...(renderTooltip
                    ? { 'v-tooltip': false, VTooltip: false }
                    : { 'v-tooltip': { template: '<div><slot name="activator" :props="{}" /></div>' } }),
                CurriculumUnitFilesDialog: {
                    name: 'CurriculumUnitFilesDialog',
                    props: ['modelValue', 'curriculumId', 'topicId', 'unitId', 'unitTitle'],
                    emits: ['update:modelValue', 'changed'],
                    template: '<div class="curriculum-unit-files-dialog-stub" />',
                },
                FileUpload: { name: 'FileUpload', props: ['allowMultiple', 'allowedFileTypes', 'path'], template: '<div class="file-upload-stub" />' },
                'v-btn': { template: '<button><slot /></button>' },
                'v-btn-toggle': { template: '<div class="v-btn-toggle"><slot /></div>' },
                'v-card': { template: '<div><slot /></div>' },
                'v-card-actions': { template: '<div><slot /></div>' },
                'v-card-text': { template: '<div><slot /></div>' },
                'v-card-title': { template: '<div><slot /></div>' },
                'v-checkbox': { template: '<input type="checkbox" />' },
                'v-chip': { template: '<span class="v-chip"><slot /></span>' },
                'v-dialog': {
                    props: ['modelValue'],
                    template: `<div v-if="modelValue || !['curriculum-documents-heading', 'curriculum-notes-heading', 'curriculum-print-heading'].includes($attrs['aria-labelledby'])"><slot /></div>`,
                },
                'v-divider': { template: '<hr />' },
                'v-autocomplete': { template: '<div><slot /></div>' },
                'v-alert': { template: '<div><slot /><slot name="append" /></div>' },
                'v-form': { template: '<form><slot /></form>' },
                'v-icon': { template: '<i><slot /></i>' },
                'v-list': { template: '<div><slot /></div>' },
                'v-list-item': {
                    props: ['title'],
                    template: '<div>{{ title }}<slot name="prepend" /><slot /><slot name="append" /></div>',
                },
                'v-list-item-subtitle': { template: '<div><slot /></div>' },
                'v-list-item-title': { template: '<div><slot /></div>' },
                'v-menu': { template: '<div><slot name="activator" :props="{}" /><slot /></div>' },
                'v-progress-circular': { template: '<div />' },
                'v-sheet': { template: '<div v-bind="$attrs"><slot /></div>' },
                'v-spacer': { template: '<div />' },
                'v-select': { template: '<select v-bind="$attrs" />' },
                'v-text-field': {
                    props: ['modelValue', 'suffix', 'maxlength'],
                    template: '<input class="v-text-field-stub" :data-suffix="suffix" :maxlength="maxlength" />',
                },
                'v-textarea': {
                    props: ['modelValue'],
                    emits: ['update:modelValue'],
                    template: '<textarea :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
                },
            },
        },
    })
}

describe('CurriculumDetail preview layout', () => {
    it('keeps the export choice open and shows the server error when the download fails', async () => {
        const originalAxios = (globalThis as any).axios
        const data = new Blob()
        Object.defineProperty(data, 'text', { value: async () => JSON.stringify({ message: 'Eine Materialdatei fehlt.' }) })
        ;(globalThis as any).axios = { get: vi.fn().mockRejectedValue({ response: { status: 422, data } }) }
        const context = { curriculum: buildCurriculum(), exportDialogOpen: true, isExportingCurriculum: false }

        try {
            await (CurriculumDetail as any).methods.exportCurriculum.call(context, true)
            expect(context.exportDialogOpen).toBe(true)
            expect(context.isExportingCurriculum).toBe(false)
            expect(notify).toHaveBeenCalledWith(expect.objectContaining({ message: 'Eine Materialdatei fehlt.', type: 'error' }))
        } finally {
            ;(globalThis as any).axios = originalAxios
        }
    })

    it('asks about materials before starting an export and can cancel', async () => {
        const wrapper = mountCurriculumDetail()
        const exportSpy = vi.spyOn(wrapper.vm as any, 'exportCurriculum')
        const exportButton = wrapper.findAll('button').find(button => button.text() === 'Curriculum exportieren')!

        await exportButton.trigger('click')

        expect((wrapper.vm as any).exportDialogOpen).toBe(true)
        expect(exportSpy).not.toHaveBeenCalled()
        const cancel = wrapper.findAll('button').find(button => button.text() === 'Abbrechen' && button.element.closest('[max-width="560"]'))!
        await cancel.trigger('click')
        expect((wrapper.vm as any).exportDialogOpen).toBe(false)
        expect(exportSpy).not.toHaveBeenCalled()
        wrapper.unmount()
    })

    it('downloads a ZIP when materials are requested and prevents duplicate exports', async () => {
        const originalAxios = (globalThis as any).axios
        let finish: (response: unknown) => void = () => {}
        const get = vi.fn(() => new Promise(resolve => { finish = resolve }))
        ;(globalThis as any).axios = { get }
        const context = {
            curriculum: buildCurriculum(),
            exportDialogOpen: true,
            isExportingCurriculum: false,
            downloadCurriculumResponse: vi.fn(),
        }
        try {
            const pending = (CurriculumDetail as any).methods.exportCurriculum.call(context, true)
            await (CurriculumDetail as any).methods.exportCurriculum.call(context, true)
            expect(get).toHaveBeenCalledTimes(1)
            expect(get).toHaveBeenCalledWith('/api/admin/teaching/curricula/15/export/json?include_materials=1', { responseType: 'blob' })
            const response = { data: new Blob(['zip']), headers: {} }
            finish(response)
            await pending
            expect(context.downloadCurriculumResponse).toHaveBeenCalledWith(response, 'Curriculum_Deutsch.zip', 'application/zip')
            expect(context.exportDialogOpen).toBe(false)
            expect(context.isExportingCurriculum).toBe(false)
        } finally {
            ;(globalThis as any).axios = originalAxios
        }
    })

    it('returns to the curriculum overview', async () => {
        const wrapper = mountCurriculumDetail()
        await wrapper.find('.curriculum-detail__back-btn').trigger('click')

        expect(wrapper.emitted('back')).toHaveLength(1)
    })

    afterEach(() => {
        loadDocumentsSpy.mockClear()
        loadSelectedUnitFilesSpy.mockClear()
        openMaterialAttachmentDialogSpy.mockClear()
        window.localStorage.clear()
    })

    it.each([false, true])('opens only the selected topic’s numbered units (v4=%s)', async (v4Layout) => {
        const wrapper = mountCurriculumDetail({
            topics: [
                {
                    id: 1,
                    title: 'Grundlagen',
                    materials: [],
                    units: [
                        { id: 11, title: 'Anmelden', materials: [] },
                        { id: 12, title: 'E-Mails', materials: [] },
                    ],
                },
                {
                    id: 2,
                    title: 'Textverarbeitung',
                    materials: [],
                    units: [
                        { id: 21, title: 'Zeichenformate', materials: [] },
                    ],
                },
            ],
        })

        await wrapper.setProps({ v4Layout })

        expect(wrapper.find('.curriculum-detail__preview').exists()).toBe(true)
        expect(wrapper.get('.curriculum-detail__summary').text()).toBe('2 Themen · 3 Einheiten')
        expect(wrapper.findAll('.curriculum-detail__topic-item')).toHaveLength(2)
        expect(wrapper.findAll('.curriculum-detail__topic-title').map((topic) => topic.text())).toEqual([
            '1. Grundlagen',
            '2. Textverarbeitung',
        ])
        expect(wrapper.findAll('.curriculum-detail__topic-title-row').map((titleRow) => (
            titleRow.find('.curriculum-detail__topic-unit-count').text()
        ))).toEqual([
            '2 Einheiten',
            '1 Einheit',
        ])
        expect(wrapper.find('.curriculum-detail__unit-list').exists()).toBe(false)
        expect(wrapper.get('[data-topic-id="1"]').attributes('aria-expanded')).toBeUndefined()

        await wrapper.get('[data-topic-id="1"]').trigger('click')

        expect(wrapper.find('.curriculum-detail__topic-list').exists()).toBe(false)
        expect(wrapper.get('.curriculum-detail__unit-section-title').text()).toBe('1. Grundlagen')
        expect(wrapper.findAll('.curriculum-detail__unit-title').map((unit) => unit.text())).toEqual([
            '1.1 Anmelden',
            '1.2 E-Mails',
        ])

        await wrapper.get('.curriculum-detail__back-to-topics').trigger('click')
        await wrapper.get('[data-topic-id="2"]').trigger('click')

        expect(wrapper.get('.curriculum-detail__unit-section-title').text()).toBe('2. Textverarbeitung')
        expect(wrapper.findAll('.curriculum-detail__unit-title').map((unit) => unit.text())).toEqual(['2.1 Zeichenformate'])
        expect(wrapper.text()).not.toContain('Verteilen')
        expect(wrapper.find('.curriculum-detail__side-card--documents').exists()).toBe(false)
        expect(wrapper.get('.curriculum-detail').classes().includes('curriculum-detail--v4')).toBe(v4Layout)
    })

    it('prominently styles the back-to-overview action', () => {
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/curricula/CurriculumDetail.vue'), 'utf8')

        expect(source).toContain('class="text-none curriculum-detail__back-btn"')
        expect(source).toContain('.curriculum-detail__back-btn {\n    min-height: 44px;')
        expect(source).toContain('.curriculum-detail__back-btn:focus-visible {')
        expect(source).toContain('.curriculum-detail__header-actions :deep(.v-btn) {')
    })

    it('shows and updates the curriculum status marker', async () => {
        const wrapper = mountCurriculumDetail({ id: 15, is_finished: false })
        const originalAxios = (globalThis as any).axios
        const putMock = vi.fn().mockResolvedValue({
            data: {
                data: buildCurriculum({ id: 15, is_finished: true }),
            },
        })

        ;(globalThis as any).axios = { put: putMock }

        try {
            const statusMarker = wrapper.find('.curriculum-detail__status-marker')

            expect(statusMarker.text()).toBe('In Arbeit')

            await statusMarker.trigger('click')

            await vi.waitFor(() => {
                expect(putMock).toHaveBeenCalledWith(
                    '/api/admin/teaching/curricula/15',
                    expect.objectContaining({ is_finished: true }),
                )
            })

            expect(wrapper.emitted('updated')?.[0]?.[0]).toMatchObject({
                id: 15,
                is_finished: true,
            })
        } finally {
            ;(globalThis as any).axios = originalAxios
        }

        const finishedWrapper = mountCurriculumDetail({ is_finished: true })

        expect(finishedWrapper.find('.curriculum-detail__status-marker').text()).toBe('Fertig')
    })

    it('adds clear vertical spacing between curriculum themes', () => {
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/curricula/CurriculumDetail.vue'), 'utf8')

        expect(source).toContain('.curriculum-detail__topic-list {\n    display: flex;\n    flex-direction: column;\n    gap: 12px;')
    })

    it('uses the default cursor in the topic title input', () => {
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/curricula/CurriculumDetail.vue'), 'utf8')

        expect(source).toContain('@after-enter="focusTopicTitleField"')
        expect(source).toContain('ref="topicTitleField"')
        expect(source).toContain('autofocus')
        expect(source).toContain('class="mb-3 curriculum-detail__topic-title-field"')
        expect(source).toContain(`.curriculum-detail__topic-title-field :deep(input) {
    cursor: default;
}`)
    })

    it('focuses the topic title input after the dialog opens', () => {
        const focus = vi.fn()
        const methods = (CurriculumDetail as any).methods
        const context = {
            $nextTick: (callback: () => void) => callback(),
            $refs: {
                topicTitleField: {
                    $el: {
                        querySelector: () => ({ focus }),
                    },
                },
            },
        }

        methods.focusTopicTitleField.call(context)

        expect(focus).toHaveBeenCalledOnce()
    })

    it('cancels the topic dialog when Escape is pressed in the title input', async () => {
        const wrapper = mountCurriculumDetail()

        await wrapper.setData({
            showTopicForm: true,
            topicForm: {
                id: null,
                title: 'Schreiben',
            },
        })

        await wrapper.find('.curriculum-detail__topic-title-field').trigger('keydown', { key: 'Escape' })

        expect((wrapper.vm as any).showTopicForm).toBe(false)
        expect((wrapper.vm as any).topicForm).toMatchObject({ id: null, title: '' })
    })

    it('resizes the content and unit details with an accessible splitter', async () => {
        const wrapper = mountCurriculumDetail({
            topics: [{ id: 'topic-1', title: 'Grundlagen', units: [{ id: 'unit-1', title: 'Anmelden' }] }],
        })
        expect(wrapper.find('.curriculum-detail__card-splitter').exists()).toBe(false)
        await wrapper.get('.curriculum-detail__topic-open').trigger('click')
        await wrapper.get('.curriculum-detail__unit-item').trigger('click')
        const splitter = wrapper.find('.curriculum-detail__card-splitter')

        expect(splitter.exists()).toBe(true)
        expect(splitter.attributes('role')).toBe('separator')
        expect(splitter.attributes('aria-orientation')).toBe('vertical')
        expect(splitter.attributes('aria-valuenow')).toBe('64')
        expect(wrapper.find('.curriculum-detail__body').attributes('style')).toContain('grid-template-columns: 64fr 36px 36fr')

        await splitter.trigger('keydown', { key: 'ArrowLeft' })

        expect((wrapper.vm as any).curriculumContentWidthPercent).toBe(62)
        expect(splitter.attributes('aria-valuenow')).toBe('62')

        await splitter.trigger('keydown', { key: 'ArrowRight' })
        await splitter.trigger('dblclick')

        expect((wrapper.vm as any).curriculumContentWidthPercent).toBe(64)

        const source = readFileSync(resolve('resources/js/pages/admin/teaching/curricula/CurriculumDetail.vue'), 'utf8')

        expect(source).toContain('@pointerdown="startCurriculumCardResize"')
        expect(source).toContain('touch-action: none;')
        expect(source).toContain('.curriculum-detail__card-splitter {\n        display: none;')
        expect(source).toContain('grid-template-columns: 1fr !important;')
    })

    it('keeps both curriculum cards above their minimum drag width', () => {
        const methods = (CurriculumDetail as any).methods
        const resizeBounds = methods.curriculumCardResizeBounds(1200)
        const context = {
            $refs: {
                curriculumBody: {
                    getBoundingClientRect: () => ({ left: 100, width: 1200 }),
                },
            },
            curriculumCardResizeBounds: methods.curriculumCardResizeBounds,
            curriculumCardResizePointerId: 7,
            curriculumContentWidthPercent: 64,
            isCurriculumCardResizing: true,
        }

        methods.resizeCurriculumCards.call(context, { clientX: -100, pointerId: 7 })
        expect(context.curriculumContentWidthPercent).toBe(resizeBounds.minimumPercent)

        methods.resizeCurriculumCards.call(context, { clientX: 2000, pointerId: 7 })
        expect(context.curriculumContentWidthPercent).toBe(resizeBounds.maximumPercent)
    })

    it('remembers the curriculum card width separately for each user', async () => {
        window.localStorage.setItem('schooltool.admin.teaching.curriculum-card-width.user.42', '58')

        const firstUserWrapper = mountCurriculumDetail({
            topics: [{ id: 'topic-1', title: 'Grundlagen', units: [{ id: 'unit-1', title: 'Anmelden' }] }],
        }, { user: { id: 42 } })
        await firstUserWrapper.get('.curriculum-detail__topic-open').trigger('click')
        await firstUserWrapper.get('.curriculum-detail__unit-item').trigger('click')
        const firstUserSplitter = firstUserWrapper.find('.curriculum-detail__card-splitter')

        expect((firstUserWrapper.vm as any).curriculumContentWidthPercent).toBe(58)

        await firstUserSplitter.trigger('keydown', { key: 'ArrowRight' })

        expect(window.localStorage.getItem('schooltool.admin.teaching.curriculum-card-width.user.42')).toBe('60')

        firstUserWrapper.unmount()

        const restoredWrapper = mountCurriculumDetail({}, { user: { id: 42 } })
        const otherUserWrapper = mountCurriculumDetail({}, { user: { id: 43 } })

        expect((restoredWrapper.vm as any).curriculumContentWidthPercent).toBe(60)
        expect((otherUserWrapper.vm as any).curriculumContentWidthPercent).toBe(64)
    })

    it('accepts multiple attachments without a document-format filter and refreshes the list after each upload', async () => {
        const wrapper = mountCurriculumDetail()
        await wrapper.get('.curriculum-detail__attachments-button').trigger('click')
        await wrapper.findAll('button').find((button) => button.text() === 'Dateien hinzufügen')!.trigger('click')

        const upload = wrapper.getComponent({ name: 'FileUpload' })
        expect(upload.props()).toMatchObject({
            allowMultiple: true,
            allowedFileTypes: undefined,
            path: '/api/admin/teaching/curricula/15/documents/upload',
        })

        loadDocumentsSpy.mockClear()
        upload.vm.$emit('fileUploadFinished', { id: 'first' })
        await wrapper.vm.$nextTick()
        expect(wrapper.findComponent({ name: 'FileUpload' }).exists()).toBe(true)
        upload.vm.$emit('fileUploadFinished', { id: 'second' })

        expect(loadDocumentsSpy).toHaveBeenCalledTimes(2)
    })

    it('previews only saved V4 notes on hover and keyboard focus', async () => {
        vi.stubGlobal('visualViewport', Object.assign(new EventTarget(), {
            width: 1024, height: 768, offsetLeft: 0, offsetTop: 0, scale: 1,
        }))
        const wrapper = mountCurriculumDetail({ notes: '  ' }, {}, true)
        const preview = () => document.querySelector('.v-overlay--active .curriculum-detail__notes-preview')
        try {
            await wrapper.setProps({ v4Layout: true })
            const button = wrapper.get<HTMLButtonElement>('.curriculum-detail__notes-button')
            expect(button.attributes('aria-describedby')).toBeUndefined()
            const notes = 'Nächstes Semester ergänzen.\nDateien aktualisieren.'
            await wrapper.setProps({ curriculum: buildCurriculum({ notes }) })
            expect(preview()).toBeNull()
            await vi.waitFor(() => expect(button.attributes('aria-describedby')).toMatch(/^v-tooltip-/))

            button.element.focus()
            await vi.waitFor(() => expect(preview()?.textContent).toBe(notes))
            wrapper.get<HTMLButtonElement>('.curriculum-detail__attachments-button').element.focus()
            await vi.waitFor(() => expect(preview()).toBeNull())

            await button.trigger('mouseenter')
            await vi.waitFor(() => expect(preview()?.textContent).toBe(notes))
            await button.trigger('click')
            expect(wrapper.get<HTMLTextAreaElement>('textarea.curriculum-detail__notes').element.value).toBe(notes)
            await vi.waitFor(() => expect(preview()).toBeNull())
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('edits the existing note and saves it without submitting curriculum content', async () => {
        const originalAxios = (globalThis as any).axios
        const patch = vi.fn().mockResolvedValue({ data: { data: { id: 15, notes: 'Nächstes Semester ergänzen.' } } })
        ;(globalThis as any).axios = { patch }

        try {
            const wrapper = mountCurriculumDetail({ notes: 'Erste Notiz' })
            expect(wrapper.find('textarea.curriculum-detail__notes').exists()).toBe(false)
            await wrapper.get('.curriculum-detail__notes-button').trigger('click')
            const notes = wrapper.get('textarea.curriculum-detail__notes')
            expect((notes.element as HTMLTextAreaElement).value).toBe('Erste Notiz')

            await notes.setValue('Nächstes Semester ergänzen.')
            await wrapper.get('form.curriculum-detail__notes-form').trigger('submit')

            await vi.waitFor(() => {
                expect(patch).toHaveBeenCalledWith('/api/admin/teaching/curricula/15', { notes: 'Nächstes Semester ergänzen.' })
                expect(wrapper.emitted('updated')?.[0]?.[0]).toMatchObject({ id: 15, notes: 'Nächstes Semester ergänzen.' })
            })
        } finally {
            ;(globalThis as any).axios = originalAxios
        }
    })

    it('lists every upload with a separate preview link for previewable files and never opens a document automatically', async () => {
        window.localStorage.setItem('schooltool.admin.teaching.curriculum-document-preview.user.42.curriculum.15', '902')
        const openSpy = vi.spyOn(window, 'open').mockImplementation(() => null)
        const wrapper = mountCurriculumDetail({}, { user: { id: 42 } })
        await wrapper.setData({
            documents: [
                { id: 902, source_type: 'upload', name: 'Deutsch Lehrplan.pdf', size_bytes: 4096,
                    preview_url: '/documents/902/preview', download_url: '/documents/902/download' },
                { id: 903, source_type: 'upload', name: 'Anhang ohne Vorschau', download_url: '/documents/903/download' },
            ],
        })

        try {
            expect(wrapper.find('.curriculum-attachments__list').exists()).toBe(false)
            expect(openSpy).not.toHaveBeenCalled()
            const button = wrapper.get('.curriculum-detail__attachments-button')
            expect(button.text()).toBe('Anhänge (2)')
            await button.trigger('click')

            const list = wrapper.get('.curriculum-attachments__list')
            expect(list.findAll('li')).toHaveLength(2)
            expect(list.text()).toContain('Deutsch Lehrplan.pdf')
            expect(list.text()).toContain('Hochgeladen')
            expect(list.text()).toContain('Anhang ohne Vorschau')

            const previewLink = list.get('[aria-label="Vorschau für Deutsch Lehrplan.pdf öffnen"]')
            expect(previewLink.attributes('href')).toBe('/documents/902/preview')
            expect(previewLink.attributes('target')).toBe('_blank')
            expect(previewLink.attributes('rel')).toBe('noopener')
            expect(list.get('[aria-label="Deutsch Lehrplan.pdf herunterladen"]').attributes('href')).toBe('/documents/902/download')
            expect(list.find('[aria-label="Vorschau für Anhang ohne Vorschau öffnen"]').exists()).toBe(false)
            expect(list.get('[aria-label="Anhang ohne Vorschau herunterladen"]').attributes('href')).toBe('/documents/903/download')

            const infoBox = wrapper.get('[aria-labelledby="curriculum-documents-heading"]')
            expect(infoBox.find('iframe, canvas, img').exists()).toBe(false)

            await list.get('li').trigger('click')
            await list.get('.curriculum-attachments__item-name').trigger('click')

            expect(openSpy).not.toHaveBeenCalled()
            expect(infoBox.find('iframe, canvas, img').exists()).toBe(false)
        } finally {
            openSpy.mockRestore()
            wrapper.unmount()
        }
    })

    it('distinguishes an empty document list from a loading error', async () => {
        const wrapper = mountCurriculumDetail()
        await wrapper.get('.curriculum-detail__attachments-button').trigger('click')
        expect(wrapper.text()).toContain('Noch keine Dateien angehängt.')

        await wrapper.setData({ documentsLoadError: 'Anhänge konnten nicht geladen werden.' })

        expect(wrapper.text()).toContain('Anhänge konnten nicht geladen werden.')
        expect(wrapper.text()).not.toContain('Noch keine Dateien angehängt.')
        await wrapper.get('[aria-label="Anhänge erneut laden"]').trigger('click')
        expect(loadDocumentsSpy).toHaveBeenCalledTimes(2)
    })

    it('lists material attachments with preview links only when preview_url exists and offers a separate attachment selector', async () => {
        const wrapper = mountCurriculumDetail()
        const selectedDocument = {
            id: 901,
            source_type: 'material',
            name: 'Lehrplan aus Materialien',
            material_card_attachment_id: 55,
            selected_attachment_name: 'Lehrplan.pdf',
            preview_url: '/documents/901/preview',
            download_url: '/documents/901/download',
        }
        const unselectedDocument = { id: 902, source_type: 'material', name: 'Noch ohne Anhang' }

        await wrapper.setData({ documents: [selectedDocument, unselectedDocument] })
        await wrapper.get('.curriculum-detail__attachments-button').trigger('click')

        const list = wrapper.get('.curriculum-attachments__list')
        expect(list.text()).toContain('Material · Lehrplan.pdf')
        expect(list.text()).toContain('Kein Anhang ausgewählt')

        const materialPreviewLink = list.get('[aria-label="Vorschau für Lehrplan aus Materialien öffnen"]')
        expect(materialPreviewLink.attributes('href')).toBe('/documents/901/preview')
        expect(list.get('[aria-label="Lehrplan aus Materialien herunterladen"]').attributes('href')).toBe('/documents/901/download')

        expect(list.find('[aria-label="Vorschau für Noch ohne Anhang öffnen"]').exists()).toBe(false)
        expect(list.find('[aria-label="Noch ohne Anhang herunterladen"]').exists()).toBe(false)
        expect(list.find('iframe, canvas, img').exists()).toBe(false)

        await list.get('[aria-label="Anhang für Noch ohne Anhang auswählen"]').trigger('click')

        expect(openMaterialAttachmentDialogSpy).toHaveBeenCalledWith(unselectedDocument)
    })

    it('requires confirmation before removing a curriculum document', async () => {
        const wrapper = mountCurriculumDetail()
        const originalAxios = (globalThis as any).axios
        const deleteMock = vi.fn().mockResolvedValue({ data: null })
        ;(globalThis as any).axios = {
            delete: deleteMock,
        }

        const document = {
            id: 903,
            source_type: 'upload',
            name: 'Deutsch Lehrplan.pdf',
            preview_url: '/api/admin/teaching/curricula/15/documents/903/preview',
            download_url: '/api/admin/teaching/curricula/15/documents/903/download',
        }

        try {
            await wrapper.setData({
                documents: [document],
            })

            ;(wrapper.vm as any).removeDocument(document)

            expect(deleteMock).not.toHaveBeenCalled()
            expect((wrapper.vm as any).documentDeleteDialogOpen).toBe(true)
            expect((wrapper.vm as any).documentToDelete).toEqual(document)

            await (wrapper.vm as any).confirmDocumentDelete()

            expect(deleteMock).toHaveBeenCalledWith('/api/admin/teaching/curricula/15/documents/903')
            expect((wrapper.vm as any).documentDeleteDialogOpen).toBe(false)
            expect((wrapper.vm as any).documentToDelete).toBeNull()
            expect((wrapper.vm as any).documents).toEqual([])
        } finally {
            ;(globalThis as any).axios = originalAxios
        }
    })

    it('keeps topic actions compact', () => {
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/curricula/CurriculumDetail.vue'), 'utf8')

        expect(source).toContain(`.curriculum-detail__topic-actions :deep(.v-btn) {
    width: 28px;
    min-width: 28px;
    height: 28px;`)
    })

    it('uses a square red marker for exam units', async () => {
        const wrapper = mountCurriculumDetail({
            topics: [
                {
                    id: 'topic-1',
                    title: 'Dateimanagement',
                    materials: [],
                    units: [
                        {
                            id: 'unit-1',
                            title: 'PÜ: Dateimanagement',
                            is_exam: true,
                            materials: [],
                        },
                    ],
                },
            ],
        })

        await wrapper.get('.curriculum-detail__topic-open').trigger('click')

        const examUnit = wrapper.find('.curriculum-detail__unit-item--exam')
        const examMarker = examUnit.find('.curriculum-detail__unit-exam-chip')

        expect(examUnit.exists()).toBe(true)
        expect(examMarker.text()).toBe('Leistungsfeststellung')
        expect(examMarker.attributes('variant')).toBe('flat')
        expect(examMarker.attributes('color')).toBe('error')
        expect(examMarker.attributes()).toHaveProperty('tile')
        expect(examMarker.attributes('prepend-icon')).toBe('mdi-clipboard-text-outline')

        const source = readFileSync(resolve('resources/js/pages/admin/teaching/curricula/CurriculumDetail.vue'), 'utf8')

        expect(source).toContain(`.curriculum-detail__unit-item--exam > .curriculum-detail__topic-row {
    align-items: center;`)
    })

    it('opens an empty topic and lets the user create its first unit', async () => {
        const wrapper = mountCurriculumDetail({
            topics: [{ id: 'topic-1', title: 'Grundlagen', units: [] }],
        })

        await wrapper.get('.curriculum-detail__topic-open').trigger('click')

        expect(wrapper.get('.curriculum-detail__unit-empty').text()).toBe('Noch keine Einheiten angelegt.')
        const addButton = wrapper.get('.curriculum-detail__content-toolbar .curriculum-detail__content-add-btn')
        expect(addButton.text()).toBe('Einheit')
        await addButton.trigger('click')

        expect((wrapper.vm as any).unitForm).toMatchObject({ topicId: 'topic-1', id: null })
        expect((wrapper.vm as any).showUnitForm).toBe(true)
    })

    it.each([
        [0, 3, ['unit-2', 'unit-3', 'unit-4', 'unit-1']],
        [3, 0, ['unit-4', 'unit-1', 'unit-2', 'unit-3']],
    ] as const)('saves the order when dragging a unit from position %i onto position %i', async (sourceIndex, targetIndex, expectedOrder) => {
        const units = [
            { id: 'unit-1', title: 'Anmelden', is_exam: true },
            { id: 'unit-2', title: 'E-Mails' },
            { id: 'unit-3', title: 'Dateien' },
            { id: 'unit-4', title: 'Textverarbeitung' },
        ]
        const curriculum = buildCurriculum({
            topics: [{
                id: 'topic-1',
                title: 'Grundlagen',
                units,
            }, {
                id: 'topic-2',
                title: 'Netzwerke',
                units: [{ id: 'unit-5', title: 'IP-Adressen' }],
            }],
            unit_files: { 'topic-1': { 'unit-1': [{ id: 21, name: 'Arbeitsblatt.pdf' }] } },
            unit_file_counts: { 'topic-1': { 'unit-1': 1 } },
        })
        const originalAxios = (globalThis as any).axios
        const put = vi.fn(async (_url, payload) => ({ data: { data: { ...curriculum, ...payload } } }))
        ;(globalThis as any).axios = { put }

        try {
            const wrapper = mountCurriculumDetail(curriculum)
            await wrapper.get('[data-topic-id="topic-1"]').trigger('click')
            const cards = wrapper.findAll('.curriculum-detail__unit-item')
            const handle = cards[sourceIndex].get('[draggable="true"]')
            const dataTransfer = { setData: vi.fn(), effectAllowed: '', dropEffect: '' }

            await cards[targetIndex].trigger('drop', { dataTransfer })
            expect(put).not.toHaveBeenCalled()

            await handle.trigger('dragstart', { dataTransfer })
            await cards[targetIndex].trigger('dragover', { dataTransfer })
            expect(cards[targetIndex].classes()).toContain('curriculum-detail__unit-item--drop-target')

            await handle.trigger('dragend')
            expect(cards[targetIndex].classes()).not.toContain('curriculum-detail__unit-item--drop-target')
            expect(put).not.toHaveBeenCalled()

            await handle.trigger('dragstart', { dataTransfer })
            await cards[targetIndex].trigger('dragover', { dataTransfer })
            await cards[targetIndex].trigger('drop', { dataTransfer })

            expect(put).toHaveBeenCalledExactlyOnceWith('/api/admin/teaching/curricula/15', expect.objectContaining({
                topics: [
                    expect.objectContaining({ id: 'topic-1', units: expectedOrder.map((id) => expect.objectContaining({ id })) }),
                    expect.objectContaining({ id: 'topic-2', units: [expect.objectContaining({ id: 'unit-5' })] }),
                ],
            }))
            const updatedCurriculum = wrapper.emitted('updated')?.at(-1)?.[0]
            expect(updatedCurriculum).toBeDefined()
            await wrapper.setProps({ curriculum: updatedCurriculum as typeof curriculum })
            expect(wrapper.findAll('.curriculum-detail__unit-title').map((title) => title.text())).toEqual(
                expectedOrder.map((id, index) => `1.${index + 1} ${units.find((unit) => unit.id === id)?.title}`),
            )
            expect(wrapper.get('.curriculum-detail__unit-item--exam').text()).toContain('Arbeitsblatt.pdf')
            expect(wrapper.find('.curriculum-detail__unit-item--dragging').exists()).toBe(false)
        } finally {
            ;(globalThis as any).axios = originalAxios
        }
    })

    it('clears the topic and selected unit when changing curricula', async () => {
        const wrapper = mountCurriculumDetail({
            topics: [{ id: 'topic-1', title: 'Grundlagen', units: [{ id: 'unit-1', title: 'Anmelden' }] }],
        })

        await wrapper.get('.curriculum-detail__topic-open').trigger('click')
        await wrapper.get('.curriculum-detail__unit-item').trigger('click')
        await wrapper.setProps({
            curriculum: buildCurriculum({
                id: 16,
                topics: [{ id: 'topic-1', title: 'Textverarbeitung', units: [{ id: 'unit-1', title: 'Formatieren' }] }],
            }),
        })

        expect(wrapper.get('.curriculum-detail__topic-list').text()).toContain('Textverarbeitung')
        expect(wrapper.find('.curriculum-detail__unit-section').exists()).toBe(false)
        expect(wrapper.find('.curriculum-detail__side-card--unit-actions').exists()).toBe(false)
    })

    it.each([false, true])('shows the topic actions for V4 %s', async (v4Layout) => {
        const wrapper = mountCurriculumDetail({
            topics: [
                {
                    id: 1,
                    title: 'Grundlagen',
                    materials: [],
                    units: [],
                },
            ],
        })

        await wrapper.setProps({ v4Layout })

        const actionMenu = wrapper.find('.curriculum-detail__topic-action-menu')

        expect(actionMenu.exists()).toBe(true)
        expect(actionMenu.text()).not.toContain('Material hinzufügen')
        expect(actionMenu.text()).toContain('Bearbeiten')
        expect(actionMenu.text()).toContain('Löschen')
        expect(actionMenu.text().includes('Einheit hinzufügen')).toBe(!v4Layout)
        expect(wrapper.find('[title="Nach oben verschieben"]').exists()).toBe(!v4Layout)
        expect(wrapper.findAll('.curriculum-detail__content-add-btn')).toHaveLength(v4Layout ? 1 : 2)

        await wrapper.get('[data-topic-id="1"]').trigger('click')
        expect(wrapper.get('.curriculum-detail__content-add-btn').text()).toBe('Einheit')
    })

    it('saves the reordered V4 topics with their units using drag and drop and the keyboard', async () => {
        const curriculum = buildCurriculum({
            topics: [
                { id: 'topic-a', title: 'Grundlagen', units: [{ id: 'unit-a', title: 'Anmelden' }] },
                { id: 'topic-b', title: 'Netzwerke', units: [{ id: 'unit-b', title: 'IP-Adressen' }] },
                { id: 'topic-c', title: 'Dateien', units: [{ id: 'unit-c', title: 'Ordner' }] },
            ],
        })
        const originalAxios = globalThis.axios
        const put = vi.fn(async (_url, payload) => ({ data: { data: { ...curriculum, ...payload } } }))
        ;(globalThis as any).axios = { put }
        const wrapper = mountCurriculumDetail(curriculum)
        try {
            await wrapper.setProps({ v4Layout: true })
            const cards = wrapper.findAll('.curriculum-detail__topic-item')
            const handle = cards[0].get('[draggable="true"]')
            const dataTransfer = { setData: vi.fn(), effectAllowed: '', dropEffect: '' }

            await cards[2].trigger('drop', { dataTransfer })
            expect(put).not.toHaveBeenCalled()
            await handle.trigger('dragstart', { dataTransfer })
            await cards[2].trigger('dragover', { dataTransfer })
            expect(cards[2].classes()).toContain('curriculum-detail__topic-item--drop-target')
            await handle.trigger('dragend')
            expect(put).not.toHaveBeenCalled()

            await handle.trigger('dragstart', { dataTransfer })
            await cards[2].trigger('dragover', { dataTransfer })
            await cards[2].trigger('drop', { dataTransfer })
            expect(put).toHaveBeenCalledExactlyOnceWith('/api/admin/teaching/curricula/15', expect.objectContaining({
                topics: [
                    expect.objectContaining({ id: 'topic-b', units: [expect.objectContaining({ id: 'unit-b' })] }),
                    expect.objectContaining({ id: 'topic-c', units: [expect.objectContaining({ id: 'unit-c' })] }),
                    expect.objectContaining({ id: 'topic-a', units: [expect.objectContaining({ id: 'unit-a' })] }),
                ],
            }))
            await wrapper.setProps({ curriculum: wrapper.emitted('updated')?.at(-1)?.[0] as typeof curriculum })
            expect(wrapper.findAll('.curriculum-detail__topic-title').map((title) => title.text())).toEqual([
                '1. Netzwerke', '2. Dateien', '3. Grundlagen',
            ])

            await wrapper.get('[data-topic-id="topic-a"]').trigger('keydown.up')
            const reordered = put.mock.calls.at(-1)?.[1].topics
            expect(reordered.map((topic: { id: string }) => topic.id)).toEqual(['topic-b', 'topic-a', 'topic-c'])
        } finally {
            wrapper.unmount()
            globalThis.axios = originalAxios
        }
    })

    it('summarizes unit files on V4 cards and shows the file names in the selected unit', async () => {
        const files = [{ id: 21, name: 'Lernmodul_01_Was_ist_KI.pdf', size_bytes: 4096 }]
        const wrapper = mountCurriculumDetail({
            topics: [{
                id: 'topic-ki',
                title: 'Künstliche Intelligenz',
                units: [{ id: 'unit-1', title: 'Funktionsweise', is_exam: true }, { id: 'unit-2', title: 'Praxis' }],
            }],
            unit_file_counts: { 'topic-ki': { 'unit-1': 1 } },
            unit_files: { 'topic-ki': { 'unit-1': files } },
        })
        try {
            await wrapper.setProps({ v4Layout: true })
            await wrapper.get('[data-topic-id="topic-ki"]').trigger('click')
            const cards = wrapper.get('.curriculum-detail__unit-list')
            expect(cards.get('.curriculum-detail__unit-file-count').text()).toContain('1 Anhang')
            expect(cards.text()).toContain('Leistungsfeststellung')
            expect(cards.text()).not.toContain(files[0].name)
            expect(cards.text()).not.toContain('Keine Anhänge')
            expect(cards.find('[title="Nach unten verschieben"]').exists()).toBe(false)

            await cards.get('.curriculum-detail__unit-item').trigger('click')
            await wrapper.setData({ selectedUnitFiles: files })
            expect(wrapper.get('.curriculum-detail__side-card--unit-actions').text()).toContain(files[0].name)
            expect(cards.text()).not.toContain(files[0].name)
        } finally {
            wrapper.unmount()
        }
    })

    it('shows a second panel with unit actions only when a unit is selected', async () => {
        const wrapper = mountCurriculumDetail({
            unit_files: {
                'topic-1': {
                    'unit-1': [
                        { id: 21, name: 'Arbeitsblatt.pdf', mime_type: 'application/pdf', size_bytes: 2048 },
                        { id: 22, name: 'Netzwerke', explanation_key: 'networks' },
                    ],
                },
            },
            unit_file_counts: {
                'topic-1': {
                    'unit-1': 2,
                },
            },
            topics: [
                {
                    id: 'topic-1',
                    title: 'Grundlagen',
                    materials: [],
                    units: [
                        {
                            id: 'unit-1',
                            title: 'Anmelden',
                            materials: [],
                        },
                    ],
                },
            ],
        })

        await wrapper.get('.curriculum-detail__topic-open').trigger('click')

        expect(wrapper.find('.curriculum-detail__unit-file-count-value').text()).toBe('2')
        expect(wrapper.find('.curriculum-detail__unit-file-count').attributes('aria-label')).toBe('2 angehängte Dateien')
        const cardFiles = wrapper.get('.curriculum-detail__unit-file-list')
        expect(cardFiles.findAll('li').map((file) => file.text())).toEqual([
            'Arbeitsblatt.pdf2.0 KB',
            'NetzwerkeInteraktive Erklärung',
        ])

        expect(wrapper.find('.curriculum-detail__card-splitter').exists()).toBe(false)
        expect(wrapper.find('.curriculum-detail__side-card--unit-actions').exists()).toBe(false)

        await wrapper.find('.curriculum-detail__unit-item').trigger('click')

        expect(wrapper.findAll('.curriculum-detail__unit-item .curriculum-detail__topic-actions button')).toHaveLength(2)
        expect(wrapper.find('[title="Einheit bearbeiten"]').exists()).toBe(false)
        expect((wrapper.vm as any).selectedUnitId).toBe('unit-1')
        expect(loadSelectedUnitFilesSpy).toHaveBeenCalledOnce()
        expect((wrapper.vm as any).showUnitForm).toBe(false)
        expect(wrapper.find('.curriculum-detail__card-splitter').exists()).toBe(true)
        expect(wrapper.find('.curriculum-detail__side-card--unit-actions').exists()).toBe(true)
        expect(wrapper.find('.curriculum-detail__side-card--unit-actions').text()).toContain('Anmelden')
        expect(wrapper.find('.curriculum-detail__unit-action-edit').text()).toBe('Ändern')
        expect(wrapper.find('.curriculum-detail__unit-action-material').text()).toBe('Material hinzufügen')
        const explanationAction = wrapper.get('.curriculum-detail__unit-action-explanation')
        await explanationAction.trigger('click')
        expect((wrapper.vm as any).unitFilesExplanationMode).toBe(true)
        expect((wrapper.vm as any).unitFilesDialogOpen).toBe(true)
        await wrapper.setData({ unitFilesDialogOpen: false })
        expect(wrapper.find('.curriculum-detail__unit-action-delete').text()).toBe('Einheit löschen')

        await wrapper.setData({
            selectedUnitFiles: [
                {
                    id: 21,
                    name: 'Arbeitsblatt.pdf',
                    mime_type: 'application/pdf',
                    size_bytes: 2048,
                    preview_url: '/preview/21',
                    download_url: '/download/21',
                },
                {
                    id: 22,
                    name: 'Notizen.txt',
                    mime_type: 'text/plain',
                    size_bytes: 512,
                    preview_url: '/preview/22',
                    download_url: '/download/22',
                },
            ],
        })

        expect(wrapper.findAll('.curriculum-detail__unit-file')).toHaveLength(2)
        expect(wrapper.find('.curriculum-detail__unit-files-list').text()).toContain('Arbeitsblatt.pdf')
        expect(wrapper.find('.curriculum-detail__unit-files-list').text()).toContain('Notizen.txt')
        expect(wrapper.find('.curriculum-detail__unit-files-list').text()).toContain('2.0 KB')
        expect(wrapper.find('.curriculum-detail__unit-files-list').text()).not.toContain('application/pdf')
        expect(wrapper.find('.curriculum-detail__unit-files-list').text()).not.toContain('text/plain')
        expect(wrapper.findAll('.curriculum-detail__unit-file-preview')).toHaveLength(2)
        expect(wrapper.findAll('.curriculum-detail__unit-file-preview')[1].attributes('href')).toBe('/preview/22')

        await wrapper.find('.curriculum-detail__unit-action-material').trigger('click')

        expect((wrapper.vm as any).unitFilesDialogOpen).toBe(true)
        expect(wrapper.getComponent({ name: 'CurriculumUnitFilesDialog' }).props()).toMatchObject({
            modelValue: true,
            curriculumId: 15,
            topicId: 'topic-1',
            unitId: 'unit-1',
            unitTitle: 'Anmelden',
        })

        wrapper.getComponent({ name: 'CurriculumUnitFilesDialog' }).vm.$emit('changed', [
            {
                id: 23,
                name: 'Neu.pdf',
                mime_type: 'application/pdf',
                size_bytes: 1024,
                preview_url: '/preview/23',
                download_url: '/download/23',
            },
        ])
        await wrapper.vm.$nextTick()

        expect((wrapper.vm as any).selectedUnitFiles).toHaveLength(1)
        expect(wrapper.find('.curriculum-detail__unit-files-list').text()).toContain('Neu.pdf')
        expect(wrapper.find('.curriculum-detail__unit-file-count-value').text()).toBe('1')
        expect(wrapper.find('.curriculum-detail__unit-file-count').attributes('aria-label')).toBe('1 angehängte Datei')
        const updatedCurriculum = wrapper.emitted('updated')?.at(-1)?.[0]
        expect(updatedCurriculum).toMatchObject({
            id: 15,
            unit_files: { 'topic-1': { 'unit-1': [{ id: 23, name: 'Neu.pdf' }] } },
        })
        await wrapper.setProps({ curriculum: { ...wrapper.props('curriculum'), ...updatedCurriculum as object } })
        expect(cardFiles.text()).toContain('Neu.pdf')
        expect(cardFiles.text()).not.toContain('Arbeitsblatt.pdf')

        await wrapper.find('.curriculum-detail__unit-action-delete').trigger('click')

        expect((wrapper.vm as any).contentDeleteDialogOpen).toBe(true)
        expect((wrapper.vm as any).contentToDelete).toEqual({
            type: 'unit',
            title: 'Anmelden',
            topicId: 'topic-1',
            unitId: 'unit-1',
        })

        ;(wrapper.vm as any).closeTopicDeleteDialog()
        await wrapper.find('.curriculum-detail__unit-action-edit').trigger('click')

        expect((wrapper.vm as any).showUnitForm).toBe(true)
        expect(wrapper.find('.curriculum-detail__unit-dialog-material-btn').exists()).toBe(false)
        expect(wrapper.find('.curriculum-detail__unit-dialog-delete-btn').exists()).toBe(false)
        expect((wrapper.vm as any).showUnitFormForTopicId).toBe('topic-1')
        expect((wrapper.vm as any).unitForm).toMatchObject({
            id: 'unit-1',
            topicId: 'topic-1',
            title: 'Anmelden',
        })

        ;(wrapper.vm as any).cancelUnitForm()
        await wrapper.find('.curriculum-detail__unit-item').trigger('click')

        expect((wrapper.vm as any).selectedUnitId).toBeNull()
        expect(wrapper.find('.curriculum-detail__side-card--unit-actions').exists()).toBe(false)
        expect(wrapper.find('.curriculum-detail__card-splitter').exists()).toBe(false)
    })

    it('submits the unit form with Enter and cancels it with Escape', async () => {
        const wrapper = mountCurriculumDetail({
            topics: [
                {
                    id: 'topic-1',
                    title: 'Grundlagen',
                    materials: [],
                    units: [{ id: 'unit-1', title: 'Anmelden', materials: [] }],
                },
            ],
        })

        await wrapper.get('.curriculum-detail__topic-open').trigger('click')
        await wrapper.find('.curriculum-detail__unit-item').trigger('click')
        await wrapper.find('.curriculum-detail__unit-action-edit').trigger('click')

        const persistCurriculum = vi.spyOn(wrapper.vm as any, 'persistCurriculum').mockResolvedValue(null)
        const saveButton = wrapper.find(
            '.curriculum-detail__unit-dialog-form .curriculum-detail__editor-dialog-save-btn',
        )

        expect(saveButton.attributes('type')).toBe('submit')

        await wrapper.find('.curriculum-detail__unit-dialog-form').trigger('submit')

        await vi.waitFor(() => {
            expect(persistCurriculum).toHaveBeenCalledOnce()
        })

        await wrapper.find('.curriculum-detail__unit-dialog-card').trigger('keydown', { key: 'Escape' })

        expect((wrapper.vm as any).showUnitForm).toBe(false)
        expect((wrapper.vm as any).showUnitFormForTopicId).toBeNull()
        expect((wrapper.vm as any).unitForm).toMatchObject({
            id: null,
            topicId: null,
            title: '',
        })
    })

    it('requires confirmation before removing a selected unit material file', async () => {
        const wrapper = mountCurriculumDetail({
            topics: [
                {
                    id: 'topic-1',
                    title: 'Grundlagen',
                    materials: [],
                    units: [{ id: 'unit-1', title: 'Anmelden', materials: [] }],
                },
            ],
        })
        const originalAxios = (globalThis as any).axios
        const deleteMock = vi.fn().mockResolvedValue({ data: null })
        ;(globalThis as any).axios = { delete: deleteMock }

        try {
            await wrapper.get('.curriculum-detail__topic-open').trigger('click')
            await wrapper.find('.curriculum-detail__unit-item').trigger('click')
            await wrapper.setData({
                selectedUnitFiles: [
                    {
                        id: 27,
                        name: 'Arbeitsblatt.docx',
                        mime_type: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                        size_bytes: 4096,
                        preview_url: '/preview/27',
                        download_url: '/download/27',
                    },
                ],
            })

            expect(wrapper.find('.curriculum-detail__unit-file-preview').attributes('href')).toBe('/preview/27')

            await wrapper.find('.curriculum-detail__unit-file-remove').trigger('click')

            expect(deleteMock).not.toHaveBeenCalled()
            expect((wrapper.vm as any).selectedUnitFileToDelete).toMatchObject({
                id: 27,
                name: 'Arbeitsblatt.docx',
            })

            await (wrapper.vm as any).confirmSelectedUnitFileDelete()

            expect(deleteMock).toHaveBeenCalledWith(
                '/api/admin/teaching/curricula/15/topics/topic-1/units/unit-1/files/27',
            )
            expect((wrapper.vm as any).selectedUnitFiles).toEqual([])
            expect((wrapper.vm as any).selectedUnitFileToDelete).toBeNull()
            expect(wrapper.find('.curriculum-detail__unit-file-count').exists()).toBe(false)
        } finally {
            ;(globalThis as any).axios = originalAxios
        }
    })

    it('renames a selected unit material file from a persistent dialog', async () => {
        const wrapper = mountCurriculumDetail({
            topics: [
                {
                    id: 'topic-1',
                    title: 'Grundlagen',
                    materials: [],
                    units: [{ id: 'unit-1', title: 'Anmelden', materials: [] }],
                },
            ],
        })
        const originalAxios = (globalThis as any).axios
        const patchMock = vi.fn().mockResolvedValue({
            data: {
                data: {
                    id: 28,
                    name: 'Umbenannt.pdf',
                    mime_type: 'application/pdf',
                    size_bytes: 2048,
                    preview_url: '/preview/28',
                    download_url: '/download/28',
                },
            },
        })
        ;(globalThis as any).axios = { patch: patchMock }

        try {
            await wrapper.get('.curriculum-detail__topic-open').trigger('click')
            await wrapper.find('.curriculum-detail__unit-item').trigger('click')
            await wrapper.setData({
                selectedUnitFiles: [
                    {
                        id: 28,
                        name: 'Original.pdf',
                        mime_type: 'application/pdf',
                        size_bytes: 2048,
                        preview_url: '/preview/28',
                        download_url: '/download/28',
                    },
                ],
            })

            await wrapper.find('.curriculum-detail__unit-file-rename').trigger('click')

            expect((wrapper.vm as any).selectedUnitFileToRename).toMatchObject({ id: 28 })
            expect((wrapper.vm as any).selectedUnitFileRenameName).toBe('Original')
            expect((wrapper.vm as any).selectedUnitFileRenameExtension).toBe('.pdf')
            expect(
                wrapper.find('.curriculum-detail__unit-file-rename-dialog .v-text-field-stub').attributes('data-suffix'),
            ).toBe('.pdf')

            await wrapper.setData({ selectedUnitFileRenameName: 'Umbenannt' })
            await (wrapper.vm as any).confirmSelectedUnitFileRename()

            expect(patchMock).toHaveBeenCalledWith(
                '/api/admin/teaching/curricula/15/topics/topic-1/units/unit-1/files/28',
                { basename: 'Umbenannt' },
            )
            expect(wrapper.find('.curriculum-detail__unit-files-list').text()).toContain('Umbenannt.pdf')
            expect((wrapper.vm as any).selectedUnitFileToRename).toBeNull()
        } finally {
            ;(globalThis as any).axios = originalAxios
        }
    })
})

describe('Curriculum content copy', () => {
    it('shows content copy instead of PDF printing when the curriculum is empty', () => {
        const emptyCurriculumWrapper = mountCurriculumDetail({ topics: [] })
        const filledCurriculumWrapper = mountCurriculumDetail({
            topics: [
                {
                    id: 'topic-1',
                    title: 'Grammatik',
                    units: [],
                },
            ],
        })

        expect(emptyCurriculumWrapper.find('.curriculum-detail__copy-content-btn').exists()).toBe(true)
        expect(emptyCurriculumWrapper.find('.curriculum-detail__print-btn').exists()).toBe(false)
        expect(filledCurriculumWrapper.find('.curriculum-detail__copy-content-btn').exists()).toBe(false)
        expect(filledCurriculumWrapper.find('.curriculum-detail__print-btn').exists()).toBe(true)
    })

    it('loads only other curricula containing content for the persistent copy dialog', async () => {
        const wrapper = mountCurriculumDetail({ id: 6, topics: [] })
        const originalAxios = (globalThis as any).axios
        const getMock = vi.fn().mockResolvedValue({
            data: {
                data: [
                    { id: 6, title: 'DGB 3', topics: [] },
                    {
                        id: 3,
                        title: 'DGB 1',
                        topics: [
                            {
                                id: 'topic-1',
                                title: 'Grundlagen',
                                units: [{ id: 'unit-1', title: 'Anmeldung' }],
                            },
                        ],
                    },
                    { id: 7, title: 'DGB 4', topics: [] },
                ],
            },
        })

        ;(globalThis as any).axios = { get: getMock }

        try {
            await (wrapper.vm as any).openCurriculumContentCopyDialog()

            expect(getMock).toHaveBeenCalledWith('/api/admin/teaching/curricula', {
                params: {
                    page: 1,
                    per_page: 100,
                },
            })
            expect((wrapper.vm as any).curriculumContentCopyDialogOpen).toBe(true)
            expect((wrapper.vm as any).curriculumContentSources.map((curriculum: any) => curriculum.id)).toEqual([3])
            expect((wrapper.vm as any).curriculumContentSourceOptions).toEqual([
                {
                    title: 'DGB 1 (1 Thema · 1 Einheit)',
                    value: 3,
                },
            ])

            const source = readFileSync(resolve('resources/js/pages/admin/teaching/curricula/CurriculumDetail.vue'), 'utf8')
            expect(source).toContain('<v-dialog v-model="curriculumContentCopyDialogOpen" max-width="640" persistent>')
        } finally {
            ;(globalThis as any).axios = originalAxios
        }
    })

    it('copies the selected curriculum content into the empty curriculum', async () => {
        const wrapper = mountCurriculumDetail({ id: 6, title: 'DGB 3', topics: [] })
        const originalAxios = (globalThis as any).axios
        const updatedCurriculum = {
            id: 6,
            title: 'DGB 3',
            topics: [
                {
                    id: 'copied-topic',
                    title: 'Grundlagen',
                    units: [],
                },
            ],
        }
        const postMock = vi.fn().mockResolvedValue({
            data: {
                data: updatedCurriculum,
            },
        })

        ;(globalThis as any).axios = { post: postMock }
        await wrapper.setData({
            curriculumContentCopyDialogOpen: true,
            selectedCurriculumContentSourceId: 3,
        })
        await wrapper.setData({
            selectedCurriculumContentTopicIds: ['topic-1'],
        })

        try {
            await (wrapper.vm as any).copyCurriculumContent()

            expect(postMock).toHaveBeenCalledWith('/api/admin/teaching/curricula/6/copy-content', {
                source_curriculum_id: 3,
                selected_topic_ids: ['topic-1'],
            })
            expect(wrapper.emitted('updated')?.[0]).toEqual([updatedCurriculum])
            expect((wrapper.vm as any).curriculumContentCopyDialogOpen).toBe(false)
            expect((wrapper.vm as any).selectedCurriculumContentSourceId).toBeNull()
            expect((wrapper.vm as any).selectedCurriculumContentTopicIds).toEqual([])
        } finally {
            ;(globalThis as any).axios = originalAxios
        }
    })

    it('copies the selected curriculum content when Enter is pressed', async () => {
        const wrapper = mountCurriculumDetail({ id: 6, title: 'DGB 3', topics: [] })
        const originalAxios = (globalThis as any).axios
        const postMock = vi.fn().mockResolvedValue({
            data: {
                data: {
                    id: 6,
                    title: 'DGB 3',
                    topics: [{ id: 'copied-topic', title: 'Grundlagen', units: [] }],
                },
            },
        })

        ;(globalThis as any).axios = { post: postMock }
        await wrapper.setData({
            curriculumContentCopyDialogOpen: true,
            selectedCurriculumContentSourceId: 3,
        })
        await wrapper.setData({
            selectedCurriculumContentTopicIds: ['topic-1'],
        })

        try {
            await wrapper.find('.curriculum-detail__copy-content-dialog-card').trigger('keydown', { key: 'Enter' })

            await vi.waitFor(() => {
                expect(postMock).toHaveBeenCalledWith('/api/admin/teaching/curricula/6/copy-content', {
                    source_curriculum_id: 3,
                    selected_topic_ids: ['topic-1'],
                })
            })
        } finally {
            ;(globalThis as any).axios = originalAxios
        }
    })

    it('cancels curriculum content copying when Escape is pressed', async () => {
        const wrapper = mountCurriculumDetail({ id: 6, topics: [] })

        await wrapper.setData({
            curriculumContentCopyDialogOpen: true,
            selectedCurriculumContentSourceId: 3,
        })
        await wrapper.setData({
            selectedCurriculumContentTopicIds: ['topic-1'],
            curriculumContentCopyError: 'Fehler',
        })

        await wrapper.find('.curriculum-detail__copy-content-dialog-card').trigger('keydown', { key: 'Escape' })

        expect((wrapper.vm as any).curriculumContentCopyDialogOpen).toBe(false)
        expect((wrapper.vm as any).selectedCurriculumContentSourceId).toBeNull()
        expect((wrapper.vm as any).selectedCurriculumContentTopicIds).toEqual([])
        expect((wrapper.vm as any).curriculumContentCopyError).toBeNull()
    })

    it('selects individual themes or toggles all themes for copying', async () => {
        const wrapper = mountCurriculumDetail({ id: 6, topics: [] })

        await wrapper.setData({
            curriculumContentSources: [
                {
                    id: 3,
                    title: 'DGB 1',
                    topics: [
                        {
                            id: 'topic-1',
                            title: 'Grundlagen',
                            units: [{ id: 'unit-1', title: 'Anmeldung' }],
                        },
                        {
                            id: 'topic-2',
                            title: 'Vertiefung',
                            units: [],
                        },
                    ],
                },
            ],
            selectedCurriculumContentSourceId: 3,
        })
        await wrapper.vm.$nextTick()

        expect((wrapper.vm as any).curriculumContentSourceTopics).toEqual([
            { id: 'topic-1', title: 'Grundlagen', unitCount: 1 },
            { id: 'topic-2', title: 'Vertiefung', unitCount: 0 },
        ])
        expect((wrapper.vm as any).allCurriculumContentTopicsSelected).toBe(false)
        expect((wrapper.vm as any).someCurriculumContentTopicsSelected).toBe(false)

        await wrapper.setData({ selectedCurriculumContentTopicIds: ['topic-1'] })

        expect((wrapper.vm as any).someCurriculumContentTopicsSelected).toBe(true)

        ;(wrapper.vm as any).toggleAllCurriculumContentTopics(true)
        await wrapper.vm.$nextTick()

        expect((wrapper.vm as any).selectedCurriculumContentTopicIds).toEqual(['topic-1', 'topic-2'])
        expect((wrapper.vm as any).allCurriculumContentTopicsSelected).toBe(true)

        ;(wrapper.vm as any).toggleAllCurriculumContentTopics(false)
        await wrapper.vm.$nextTick()

        expect((wrapper.vm as any).selectedCurriculumContentTopicIds).toEqual([])
        expect(wrapper.text()).toContain('Themen auswählen')
        expect(wrapper.text()).toContain('0 von 2 ausgewählt')
    })
})

describe.skip('CurriculumDetail removed calendar behavior', () => {
    afterEach(() => {
        loadDocumentsSpy.mockClear()
        openMaterialAttachmentDialogSpy.mockClear()
    })

    afterAll(() => {
        loadDocumentsSpy.mockRestore()
        openMaterialAttachmentDialogSpy.mockRestore()
    })

    it('switches between weekday and compact week cards', async () => {
        const wrapper = mountCurriculumDetail()

        expect(loadDocumentsSpy).toHaveBeenCalledTimes(1)
        expect(wrapper.text()).toContain('Mit Tagen')
        expect(wrapper.text()).toContain('Ohne Tage')
        expect(wrapper.text()).toContain('Immer zeigen')
        expect(wrapper.text()).toContain('Einklappen')
        expect(wrapper.vm.showWeekdays).toBe(true)
        expect((wrapper.vm as any).collapseFullMonths).toBe(true)
        expect(wrapper.findAll('.curriculum-detail__week-days').length).toBeGreaterThan(0)
        expect(wrapper.find('.curriculum-detail__calendar-scroll').exists()).toBe(true)
        expect(wrapper.find('.curriculum-detail__side-card--content').exists()).toBe(true)
        expect(wrapper.find('.curriculum-detail__side-card--content.curriculum-detail__side-card--scrollable').exists()).toBe(false)
        expect(wrapper.find('.curriculum-detail__side-card--documents.curriculum-detail__side-card--scrollable').exists()).toBe(true)
        expect(wrapper.findAll('button').filter((button) => button.text().trim() === 'Thema')).toHaveLength(2)
        expect(wrapper.find('.curriculum-detail__calendar').classes()).not.toContain('curriculum-detail__calendar--compact')

        await wrapper.setData({ weekDisplayMode: 'compact' })

        expect(wrapper.vm.showWeekdays).toBe(false)
        expect(wrapper.findAll('.curriculum-detail__week-days')).toHaveLength(0)
        expect(wrapper.find('.curriculum-detail__body').classes()).toContain('curriculum-detail__body--compact-calendar')
        expect(wrapper.find('.curriculum-detail__calendar').classes()).toContain('curriculum-detail__calendar--compact')
        expect(wrapper.find('.curriculum-detail__week').classes()).toContain('curriculum-detail__week--compact')
    })

    it('keeps the compact width rules in the component source', () => {
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/curricula/CurriculumDetail.vue'), 'utf8')

        expect(source).toContain("v-if=\"showWeekdays\"")
        expect(source).toContain("'curriculum-detail__body--compact-calendar': isCompactWeekView")
        expect(source).toContain('class="curriculum-detail__calendar-scroll pa-2"')
        expect(source).toContain('ref="calendarScroll"')
        expect(source).toContain(':data-month-key="month.assignmentKey"')
        expect(source).toContain(':data-week-key="week.weekKey"')
        expect(source).toContain("'curriculum-detail__calendar--compact': isCompactWeekView")
        expect(source).toContain('v-model="collapseFullMonths"')
        expect(source).toContain('Volle Monate')
        expect(source).toContain('Freie Tage übernehmen')
        expect(source).toContain('v-if="hasFreeWeeksTemplate"')
        expect(source).toContain(':disabled="!canApplyFreeWeeksTemplate"')
        expect(source).toContain('@click="applyFreeWeeksTemplate"')
        expect(source).toContain('Curriculum exportieren')
        expect(source).toContain('@click="exportDialogOpen = true"')
        expect(source).toContain('curriculumExport.url')
        expect(source).toContain('class="curriculum-detail__side-card curriculum-detail__side-card--documents curriculum-detail__side-card--scrollable"')
        expect(source).toContain('class="curriculum-detail__side-card curriculum-detail__side-card--content"')
        expect(source).toContain('class="curriculum-detail__content-footer"')
        expect(source).not.toContain('>Verteilen')
        expect(source).toContain('.curriculum-detail__calendar-scroll {')
        expect(source).toContain('.curriculum-detail__side-card--scrollable {')
        expect(source).toContain('overflow-y: auto;')
        expect(source).toContain('.curriculum-detail__body--compact-calendar {')
        expect(source).toContain('grid-template-columns: auto clamp(420px, 36vw, 640px) minmax(420px, 1fr);')
        expect(source).toContain(".curriculum-detail__calendar--compact {")
        expect(source).toContain('width: clamp(250px, 18vw, 300px);')
        expect(source).toContain('.curriculum-detail__calendar--compact .curriculum-detail__month {')
        expect(source).toContain('class="curriculum-detail__week-status"')
        expect(source).toContain('class="curriculum-detail__week-status-icon"')
        expect(source).toContain('mdi-check-circle')
        expect(source).toContain('class="curriculum-detail__topic-entry"')
        expect(source).toContain(":aria-expanded=\"topic.units.length ? !isTopicCollapsed(topic.id) : undefined\"")
        expect(source).toContain('@click="topic.units.length && toggleTopicCollapse(topic.id)"')
        expect(source).not.toContain('class="curriculum-detail__topic-collapse-toggle"')
        expect(source).toContain('v-if="!isTopicCollapsed(topic.id)"')
        expect(source).toContain("'curriculum-detail__month--collapsed': shouldCollapseMonth(month)")
        expect(source).toContain('@click="toggleMonthCollapse(month)"')
        expect(source).toContain('v-if="!shouldCollapseMonth(month)" class="curriculum-detail__weeks"')
        expect(source).toContain('v-if="!shouldCollapseMonth(month)" class="curriculum-detail__month-topics-label"')
        expect(source).toContain('.curriculum-detail__week--with-topics {')
        expect(source).toContain(':style="calendarHighlightStyle"')
        expect(source).toContain("'--calendar-highlight-accent': this.highlightedTopicAccentColor")
        expect(source).toContain('.curriculum-detail__week-status-icon {')
        expect(source).toContain('color: #16a34a !important;')
        expect(source).toContain('class="curriculum-detail__week-topic-label"')
        expect(source).toContain('class="curriculum-detail__week-topic-label-topic"')
        expect(source).toContain('class="curriculum-detail__week-topic-label-unit"')
        expect(source).toContain('.curriculum-detail__week-topic-label {')
        expect(source).toContain('display: inline-block;')
        expect(source).toContain('background: rgba(250, 204, 21, 0.82);')
        expect(source).toContain('line-height: 1;')
        expect(source).toContain('.curriculum-detail__week-topic-label-topic {')
        expect(source).toContain('.curriculum-detail__week-topic-label-unit {')
        expect(source).toContain('.curriculum-detail__overview-entry--exam {')
        expect(source).toContain('color: #4f46e5;')
        expect(source).toContain('v-for="group in monthOverviewGroups(month)"')
        expect(source).toContain('class="curriculum-detail__month-topic-line"')
        expect(source).toContain('.curriculum-detail__month-topic-name {')
        expect(source).toContain('.curriculum-detail__month-topic-units .curriculum-detail__overview-entry:not(:last-child) {')
        expect(source).toContain('margin-right: 0.3rem;')
        expect(source).toContain('class="curriculum-detail__unit-title-row"')
        expect(source).toContain('class="curriculum-detail__unit-exam-chip"')
        expect(source).toContain('Leistungsfeststellung')
        expect(source).toContain("'curriculum-detail__unit-item--exam': unit.is_exam")
        expect(source).toContain('.curriculum-detail__unit-item--exam {')
        expect(source).toContain('rgba(245, 158, 11')
        expect(source).toContain('.curriculum-detail__month-topic-unit {')
        expect(source).toContain('font-weight: 500;')
        expect(source).toContain('.curriculum-detail__unit-item--selected {')
        expect(source).toContain('border-color: rgba(129, 140, 248, 0.52);')
        expect(source).toContain('linear-gradient(180deg, rgba(224, 231, 255, 0.98), rgba(199, 210, 254, 0.94));')
        expect(source).toContain('0 0 22px rgba(79, 70, 229, 0.24);')
        expect(source).toContain('border-color: rgba(79, 70, 229, 0.62);')
        expect(source).toContain('background: rgba(79, 70, 229, 0.3);')
        expect(source).toContain('color: #1e1b4b !important;')
        expect(source).toContain('@click="toggleSelectedUnit(topic.id, unit.id)"')
        expect(source).toContain('class="curriculum-detail__topic-actions" @click.stop')
        expect(source).toContain('.curriculum-detail__topic-entry {')
        expect(source).toContain('justify-content: space-between;')
        expect(source).toContain('align-self: center;')
        expect(source).toContain('flex-shrink: 0;')
        expect(source).toContain('width: 100%;')
        expect(source).toContain('.curriculum-detail__topic-item > .curriculum-detail__topic-row--collapsible {')
        expect(source).toContain('class="curriculum-detail__topic-assignment-panel"')
        expect(source).toContain('@click.stop>')
        expect(source).toContain(":variant=\"activeTopicAssignmentType === 'weeks' ? 'flat' : 'tonal'\"")
        expect(source).toContain(":variant=\"activeTopicAssignmentType === 'month' ? 'flat' : 'tonal'\"")
        expect(source).toContain(":variant=\"activeTopicAssignmentType === 'none' ? 'flat' : 'tonal'\"")
        expect(source).toContain('.curriculum-detail__week--with-topics:hover {')
        expect(source).toContain('.curriculum-detail__week--with-exams {')
        expect(source).toContain('.curriculum-detail__week--with-exams .curriculum-detail__week-topics {')
        expect(source).toContain('.curriculum-detail__month--collapsed .curriculum-detail__month-topics {')
        expect(source).toContain('.curriculum-detail__month--collapsed .curriculum-detail__month-topic-unit {')
        expect(source).toContain('.curriculum-detail__topic-assignment-options :deep(.v-btn) {')
        expect(source).toContain('color: #cbd5e1 !important;')
        expect(source).toContain('.curriculum-detail__topic-assignment-options :deep(.v-btn--variant-flat) {')
        expect(source).toContain('border: 1px solid rgba(199, 210, 254, 0.42) !important;')
        expect(source).toContain('0 8px 18px rgba(79, 70, 229, 0.28);')
        expect(source).toContain('.curriculum-detail__assignment-week-controls :deep(.v-btn) {')
        expect(source).toContain('scrollHighlightedCalendarIntoView() {')
        expect(source).toContain('const topOffset = Math.min(Math.round(containerRect.height * 0.22), 180)')
        expect(source).toContain('this.$nextTick(() => this.scrollHighlightedCalendarIntoView())')
        expect(source).toContain('this.activeTopicAssignmentType = assignmentType ?? topic.assignment_type')
        expect(source).toContain('this.activeTopicAssignmentType = assignmentType ?? unit.assignment_type')
        expect(source.lastIndexOf('.curriculum-detail__week--topic-selected,')).toBeGreaterThan(source.indexOf('.curriculum-detail__week--with-exams {'))
        expect(source).not.toContain('.curriculum-detail__body--compact-calendar .curriculum-detail__side-card--content {')
    })

    it('allows selecting and deselecting units independently inside a topic', async () => {
        const wrapper = mountCurriculumDetail({
            topics: [
                {
                    id: 'topic-1',
                    title: 'Grammatik',
                    assignment_type: 'none',
                    month_keys: [],
                    week_keys: [],
                    units: [
                        {
                            id: 'unit-1',
                            title: 'Satzbau',
                            is_exam: false,
                            assignment_type: 'none',
                            month_keys: [],
                            week_keys: [],
                        },
                    ],
                },
            ],
        })

        const unitItem = wrapper.find('.curriculum-detail__unit-item')
        const topicItem = wrapper.find('.curriculum-detail__topic-item')

        expect(unitItem.exists()).toBe(true)
        expect(topicItem.exists()).toBe(true)
        expect(topicItem.classes()).not.toContain('curriculum-detail__topic-item--selected')
        expect(unitItem.classes()).not.toContain('curriculum-detail__unit-item--selected')

        await unitItem.trigger('click')

        expect((wrapper.vm as any).selectedTopicId).toBe('topic-1')
        expect((wrapper.vm as any).selectedUnitTopicId).toBe('topic-1')
        expect((wrapper.vm as any).selectedUnitId).toBe('unit-1')
        expect(topicItem.classes()).not.toContain('curriculum-detail__topic-item--selected')
        expect(unitItem.classes()).toContain('curriculum-detail__unit-item--selected')

        await unitItem.trigger('click')

        expect((wrapper.vm as any).selectedTopicId).toBeNull()
        expect((wrapper.vm as any).selectedUnitTopicId).toBeNull()
        expect((wrapper.vm as any).selectedUnitId).toBeNull()
        expect(topicItem.classes()).not.toContain('curriculum-detail__topic-item--selected')
        expect(unitItem.classes()).not.toContain('curriculum-detail__unit-item--selected')
    })

    it('opens the topic editor without toggling topic selection', async () => {
        const wrapper = mountCurriculumDetail({
            topics: [
                {
                    id: 'topic-1',
                    title: 'Grammatik',
                    assignment_type: 'none',
                    month_keys: [],
                    week_keys: [],
                    units: [],
                },
            ],
        })

        const topicItem = wrapper.find('.curriculum-detail__topic-item')
        const topicActionButtons = wrapper.findAll('.curriculum-detail__topic-actions button')

        expect(topicItem.exists()).toBe(true)
        expect(topicActionButtons).toHaveLength(6)
        expect((wrapper.vm as any).selectedTopicId).toBeNull()
        expect((wrapper.vm as any).showTopicForm).toBe(false)

        await topicActionButtons[4].trigger('click')

        expect((wrapper.vm as any).showTopicForm).toBe(true)
        expect((wrapper.vm as any).topicForm).toMatchObject({
            id: 'topic-1',
            title: 'Grammatik',
        })
        expect((wrapper.vm as any).selectedTopicId).toBeNull()
        expect(topicItem.classes()).not.toContain('curriculum-detail__topic-item--selected')
    })

    it('collapses a topic from its card header without selecting it', async () => {
        const wrapper = mountCurriculumDetail({
            topics: [
                {
                    id: 'topic-1',
                    title: 'Grammatik',
                    assignment_type: 'none',
                    month_keys: [],
                    week_keys: [],
                    units: [
                        {
                            id: 'unit-1',
                            title: 'Satzbau',
                            is_exam: false,
                            assignment_type: 'none',
                            month_keys: [],
                            week_keys: [],
                        },
                    ],
                },
            ],
        })

        const topicItem = wrapper.find('.curriculum-detail__topic-item')
        const topicHeader = topicItem.find('.curriculum-detail__topic-row')

        expect(topicItem.find('.curriculum-detail__unit-section').exists()).toBe(true)
        expect((wrapper.vm as any).isTopicCollapsed('topic-1')).toBe(false)

        await topicHeader.trigger('click')

        expect((wrapper.vm as any).isTopicCollapsed('topic-1')).toBe(true)
        expect((wrapper.vm as any).selectedTopicId).toBeNull()
        expect(topicItem.find('.curriculum-detail__unit-section').exists()).toBe(false)

        await topicHeader.trigger('click')

        expect((wrapper.vm as any).isTopicCollapsed('topic-1')).toBe(false)
        expect(topicItem.find('.curriculum-detail__unit-section').exists()).toBe(true)
    })

    it('hides the external collapse toggle for topics without units', () => {
        const wrapper = mountCurriculumDetail({
            topics: [
                {
                    id: 'topic-1',
                    title: 'Grammatik',
                    assignment_type: 'none',
                    month_keys: [],
                    week_keys: [],
                    units: [],
                },
            ],
        })

        expect(wrapper.find('.curriculum-detail__topic-collapse-toggle').exists()).toBe(false)
    })

    it('shows the unit count in the topic title row', () => {
        const wrapper = mountCurriculumDetail({
            topics: [
                {
                    id: 'topic-1',
                    title: 'Grammatik',
                    assignment_type: 'none',
                    month_keys: [],
                    week_keys: [],
                    units: [
                        {
                            id: 'unit-1',
                            title: 'Satzbau',
                            is_exam: false,
                            assignment_type: 'none',
                            month_keys: [],
                            week_keys: [],
                        },
                        {
                            id: 'unit-2',
                            title: 'Nomen',
                            is_exam: false,
                            assignment_type: 'none',
                            month_keys: [],
                            week_keys: [],
                        },
                    ],
                },
            ],
        })

        const titleRow = wrapper.find('.curriculum-detail__topic-title-row')

        expect(titleRow.find('.curriculum-detail__topic-unit-count').text()).toBe('2 Einheiten')
        expect(wrapper.find('.curriculum-detail__topic-collapse-toggle .curriculum-detail__topic-unit-count').exists()).toBe(false)
    })

    it('renders the topic editor dialog while the attachments card is visible', async () => {
        const wrapper = mountCurriculumDetail({
            topics: [
                {
                    id: 'topic-1',
                    title: 'Grammatik',
                    assignment_type: 'none',
                    month_keys: [],
                    week_keys: [],
                    units: [],
                },
            ],
        })

        expect(wrapper.find('.curriculum-detail__side-card--documents').exists()).toBe(true)
        expect(wrapper.text()).not.toContain('Thema bearbeiten')

        await wrapper.setData({
            showTopicForm: true,
            topicForm: {
                id: 'topic-1',
                title: 'Grammatik',
            },
        })

        expect(wrapper.text()).toContain('Thema bearbeiten')
        expect(wrapper.text()).toContain('Thema speichern')
    })

    it('creates a topic with Enter and cancels the dialog with Escape', async () => {
        const wrapper = mountCurriculumDetail()
        const saveTopicSpy = vi.spyOn(wrapper.vm as any, 'saveTopic').mockResolvedValue(undefined)

        await wrapper.setData({
            showTopicForm: true,
            topicForm: {
                id: null,
                title: 'Schreiben',
            },
        })

        const topicForm = wrapper.find('form.curriculum-detail__topic-form')

        expect(topicForm.exists()).toBe(true)
        expect(topicForm.find('button[type="submit"]').text()).toContain('Thema anlegen')

        await topicForm.trigger('submit')

        expect(saveTopicSpy).toHaveBeenCalledOnce()

        await topicForm.trigger('keydown', { key: 'Escape' })

        expect((wrapper.vm as any).showTopicForm).toBe(false)
        expect((wrapper.vm as any).topicForm).toMatchObject({ id: null, title: '' })
    })

    it('does not open the material selector for topics', async () => {
        const wrapper = mountCurriculumDetail({
            topics: [
                {
                    id: 'topic-1',
                    title: 'Grammatik',
                    assignment_type: 'none',
                    month_keys: [],
                    week_keys: [],
                    materials: [],
                    units: [],
                },
            ],
        })

        await (wrapper.vm as any).openContentMaterialDialog({
            type: 'topic',
            topicId: 'topic-1',
        })

        expect((wrapper.vm as any).contentMaterialDialogOpen).toBe(false)
        expect((wrapper.vm as any).contentMaterialTarget).toBeNull()
    })

    it('loads the workspace tree through curriculum material endpoints', async () => {
        const wrapper = mountCurriculumDetail()
        const originalAxios = (globalThis as any).axios
        const getMock = vi.fn().mockResolvedValue({
            data: {
                classification_tree: [
                    {
                        id: 11,
                        name: 'Deutsch',
                        topics: [
                            {
                                id: 21,
                                name: 'Grammatik',
                                units: [
                                    {
                                        id: 31,
                                        name: 'Nebensätze',
                                    },
                                ],
                            },
                        ],
                    },
                ],
            },
        })
        ;(globalThis as any).axios = {
            get: getMock,
        }

        try {
            await (wrapper.vm as any).ensureContentMaterialClassificationTree()

            expect(getMock).toHaveBeenCalledWith('/api/admin/teaching/curricula/15/materials/config')
            expect((wrapper.vm as any).contentMaterialClassificationTree).toEqual([
                expect.objectContaining({
                    name: 'Deutsch',
                    topics: [
                        expect.objectContaining({
                            name: 'Grammatik',
                            units: [
                                expect.objectContaining({
                                    name: 'Nebensätze',
                                }),
                            ],
                        }),
                    ],
                }),
            ])
        } finally {
            ;(globalThis as any).axios = originalAxios
        }
    })

    it('rewrites preview attachment urls to curriculum material routes', () => {
        const wrapper = mountCurriculumDetail()

        const normalizedMaterial = (wrapper.vm as any).normalizeAttachedMaterial({
            id: 77,
            title: 'Nebensätze Arbeitsblatt',
            subject: 'Deutsch',
            area: 'Grammatik',
            unit: 'Nebensätze',
            attachments_count: 1,
            attachments: [
                {
                    id: 501,
                    name: 'Nebensaetze.pdf',
                    mime_type: 'application/pdf',
                    preview_url: '/api/admin/materials/attachments/501/preview',
                    download_url: '/api/admin/materials/attachments/501/download',
                },
            ],
        })

        expect(normalizedMaterial.attachments).toEqual([
            expect.objectContaining({
                id: 501,
                name: 'Nebensaetze.pdf',
                preview_url: '/api/admin/teaching/curricula/15/materials/attachments/501/preview',
                download_url: '/api/admin/teaching/curricula/15/materials/attachments/501/download',
            }),
        ])
    })

    it('opens content material previews in fullscreen by default', () => {
        const wrapper = mountCurriculumDetail()
        const material = (wrapper.vm as any).normalizeAttachedMaterial({
            id: 77,
            title: 'Nebensätze Arbeitsblatt',
            subject: 'Deutsch',
            area: 'Grammatik',
            unit: 'Nebensätze',
            attachments_count: 2,
            attachments: [
                {
                    id: 501,
                    name: 'Nebensaetze.pdf',
                    mime_type: 'application/pdf',
                },
                {
                    id: 502,
                    name: 'Nebensaetze.png',
                    mime_type: 'image/png',
                },
            ],
        })

        ;(wrapper.vm as any).selectContentMaterialPreview(material)

        expect((wrapper.vm as any).contentMaterialPreviewAttachment).toBeNull()
        expect((wrapper.vm as any).contentMaterialPreviewDialogOpen).toBe(false)

        ;(wrapper.vm as any).openContentMaterialPreview(material.attachments[1])

        expect((wrapper.vm as any).contentMaterialPreviewDialogOpen).toBe(true)
        expect((wrapper.vm as any).contentMaterialPreviewFullscreen).toBe(true)
        expect((wrapper.vm as any).contentMaterialPreviewAttachment).toEqual(
            expect.objectContaining({
                id: 502,
                name: 'Nebensaetze.png',
            }),
        )
        expect((wrapper.vm as any).contentMaterialPreviewIsImage).toBe(true)
    })

    it('shows download actions for content material attachments', async () => {
        const wrapper = mountCurriculumDetail()
        const material = (wrapper.vm as any).normalizeAttachedMaterial({
            id: 77,
            title: 'Nebensätze Arbeitsblatt',
            subject: 'Deutsch',
            area: 'Grammatik',
            unit: 'Nebensätze',
            attachments_count: 1,
            attachments: [
                {
                    id: 501,
                    name: 'Nebensaetze.pdf',
                    mime_type: 'application/pdf',
                    preview_url: '/api/admin/materials/attachments/501/preview',
                    download_url: '/api/admin/materials/attachments/501/download',
                },
            ],
        })

        await wrapper.setData({
            contentMaterialDialogOpen: true,
            contentMaterialPreviewCard: material,
        })

        const attachmentButtons = wrapper.findAll('button').map((button) => button.text().trim())

        expect(attachmentButtons).toContain('Vorschau')
        expect(attachmentButtons).toContain('Herunterladen')
    })

    it('keeps the selected content material attachment downloadable in fullscreen preview', async () => {
        const wrapper = mountCurriculumDetail()
        const material = (wrapper.vm as any).normalizeAttachedMaterial({
            id: 77,
            title: 'Nebensätze Arbeitsblatt',
            subject: 'Deutsch',
            area: 'Grammatik',
            unit: 'Nebensätze',
            attachments_count: 1,
            attachments: [
                {
                    id: 501,
                    name: 'Nebensaetze.pdf',
                    mime_type: 'application/pdf',
                    preview_url: '/api/admin/materials/attachments/501/preview',
                    download_url: '/api/admin/materials/attachments/501/download',
                },
            ],
        })

        await wrapper.setData({
            contentMaterialPreviewCard: material,
            contentMaterialPreviewAttachmentId: 501,
            contentMaterialPreviewDialogOpen: true,
        })

        expect((wrapper.vm as any).contentMaterialPreviewDownloadUrl).toBe('/api/admin/teaching/curricula/15/materials/attachments/501/download')
        expect(wrapper.findAll('button').map((button) => button.text().trim())).toContain('Herunterladen')
    })

    it('downloads content material attachments via axios instead of navigating to the route', async () => {
        const wrapper = mountCurriculumDetail()
        const originalAxios = (globalThis as any).axios
        const getMock = vi.fn().mockResolvedValue({
            data: new Blob(['pdf-content'], { type: 'application/pdf' }),
            headers: {
                'content-disposition': 'attachment; filename="Lehrplan.pdf"',
            },
        })
        const originalCreateObjectURL = URL.createObjectURL
        const originalRevokeObjectURL = URL.revokeObjectURL
        const originalCreateElement = document.createElement.bind(document)
        const createObjectURLMock = vi.fn(() => 'blob:preview')
        const revokeObjectURLMock = vi.fn()
        const linkClick = vi.fn()
        let createdLink: HTMLAnchorElement | null = null

        const createElementSpy = vi.spyOn(document, 'createElement').mockImplementation(((tagName: string) => {
            const element = originalCreateElement(tagName)
            if (tagName.toLowerCase() === 'a') {
                createdLink = element as HTMLAnchorElement
                ;(createdLink as any).click = linkClick
            }

            return element
        }) as typeof document.createElement)

        ;(globalThis as any).axios = { get: getMock }
        URL.createObjectURL = createObjectURLMock
        URL.revokeObjectURL = revokeObjectURLMock

        try {
            await (wrapper.vm as any).downloadContentMaterialAttachment({
                id: 501,
                name: 'Fallback.pdf',
                download_url: '/api/admin/teaching/curricula/15/materials/attachments/501/download',
            })

            expect(getMock).toHaveBeenCalledWith('/api/admin/teaching/curricula/15/materials/attachments/501/download', {
                responseType: 'blob',
            })
            expect(createObjectURLMock).toHaveBeenCalledTimes(1)
            expect(createdLink?.download).toBe('Lehrplan.pdf')
            expect(linkClick).toHaveBeenCalledTimes(1)
            expect(revokeObjectURLMock).toHaveBeenCalledWith('blob:preview')
        } finally {
            ;(globalThis as any).axios = originalAxios
            URL.createObjectURL = originalCreateObjectURL
            URL.revokeObjectURL = originalRevokeObjectURL
            createElementSpy.mockRestore()
        }
    })

    it('passes the selected shared source when loading content material results', async () => {
        const wrapper = mountCurriculumDetail()
        const originalAxios = (globalThis as any).axios
        const getMock = vi.fn().mockResolvedValue({
            data: {
                data: [],
            },
        })

        ;(globalThis as any).axios = { get: getMock }

        try {
            await wrapper.setData({
                contentMaterialDialogMode: 'shared',
                selectedContentMaterialSource: {
                    user_id: 42,
                    user_name: 'Quelle',
                },
            })

            await (wrapper.vm as any).loadContentMaterialWorkspaceResults({
                subject: 'Mathematik',
                topic: 'Stundenplan',
                unit: '',
            })

            expect(getMock).toHaveBeenCalledWith('/api/admin/teaching/curricula/15/materials/cards', {
                params: {
                    subject: 'Mathematik',
                    topic: 'Stundenplan',
                    unit: '',
                    per_page: 20,
                    shared_only: 1,
                    source_user_id: 42,
                },
            })
        } finally {
            ;(globalThis as any).axios = originalAxios
        }
    })

    it('downloads the curriculum export json via axios instead of navigating to the route', async () => {
        const wrapper = mountCurriculumDetail({
            title: 'Deutsch 5A',
        })
        const originalAxios = (globalThis as any).axios
        const getMock = vi.fn().mockResolvedValue({
            data: new Blob(['{"curriculum_key":"abc"}'], { type: 'application/json' }),
            headers: {
                'content-disposition': 'attachment; filename="Curriculum_Deutsch_5A.json"',
            },
        })
        const originalCreateObjectURL = URL.createObjectURL
        const originalRevokeObjectURL = URL.revokeObjectURL
        const originalCreateElement = document.createElement.bind(document)
        const createObjectURLMock = vi.fn(() => 'blob:curriculum-export')
        const revokeObjectURLMock = vi.fn()
        const linkClick = vi.fn()
        let createdLink: HTMLAnchorElement | null = null

        const createElementSpy = vi.spyOn(document, 'createElement').mockImplementation(((tagName: string) => {
            const element = originalCreateElement(tagName)
            if (tagName.toLowerCase() === 'a') {
                createdLink = element as HTMLAnchorElement
                ;(createdLink as any).click = linkClick
            }

            return element
        }) as typeof document.createElement)

        ;(globalThis as any).axios = { get: getMock }
        URL.createObjectURL = createObjectURLMock
        URL.revokeObjectURL = revokeObjectURLMock

        try {
            await (wrapper.vm as any).exportCurriculum()

            expect(getMock).toHaveBeenCalledWith('/api/admin/teaching/curricula/15/export/json', {
                responseType: 'blob',
            })
            expect(createObjectURLMock).toHaveBeenCalledTimes(1)
            expect(createdLink?.download).toBe('Curriculum_Deutsch_5A.json')
            expect(linkClick).toHaveBeenCalledTimes(1)
            expect(revokeObjectURLMock).toHaveBeenCalledWith('blob:curriculum-export')
            expect((wrapper.vm as any).isExportingCurriculum).toBe(false)
        } finally {
            ;(globalThis as any).axios = originalAxios
            URL.createObjectURL = originalCreateObjectURL
            URL.revokeObjectURL = originalRevokeObjectURL
            createElementSpy.mockRestore()
        }
    })

    it.each([
        ['PDF', 'pdf', 'pdf', 'application/pdf'],
        ['Word', 'word', 'docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
    ])('downloads %s only after choosing it in the curriculum print dialog', async (buttonLabel, routeFormat, extension, mimeType) => {
        const wrapper = mountCurriculumDetail({
            title: 'Deutsch 5A',
            topics: [{ id: 'lesen', title: 'Lesen', units: [] }],
        })
        const originalAxios = (globalThis as any).axios
        const response = {
            data: new Blob(['document'], { type: mimeType }),
            headers: {
                'content-disposition': `attachment; filename="Curriculum_Deutsch_5A.${extension}"`,
            },
        }
        const getMock = vi.fn().mockResolvedValue(response)
        const downloadSpy = vi.spyOn(wrapper.vm as any, 'downloadCurriculumResponse').mockImplementation(() => {})

        ;(globalThis as any).axios = { get: getMock }

        try {
            const dialogSelector = '[aria-labelledby="curriculum-print-heading"]'
            expect(wrapper.find(dialogSelector).exists()).toBe(false)
            expect(wrapper.text()).not.toContain('Druckvorlagen')
            await wrapper.get('.curriculum-detail__print-btn').trigger('click')
            expect(getMock).not.toHaveBeenCalled()

            const dialog = wrapper.get(dialogSelector)
            const formatButtons = dialog.findAll('button')
            expect(formatButtons.map((button) => button.text())).toEqual(['Abbrechen', 'Word', 'PDF'])
            await formatButtons.find((button) => button.text() === buttonLabel)!.trigger('click')

            expect(getMock).toHaveBeenCalledExactlyOnceWith(`/api/admin/teaching/curricula/15/export/${routeFormat}`, {
                responseType: 'blob',
            })
            expect(downloadSpy).toHaveBeenCalledWith(response, `Curriculum_Deutsch 5A.${extension}`, mimeType)
            expect(wrapper.find(dialogSelector).exists()).toBe(false)
        } finally {
            ;(globalThis as any).axios = originalAxios
            wrapper.unmount()
        }
    })

    it('does not render legacy topic materials in the overview', () => {
        const wrapper = mountCurriculumDetail({
            topics: [
                {
                    id: 'topic-1',
                    title: 'Grammatik',
                    assignment_type: 'none',
                    month_keys: [],
                    week_keys: [],
                    materials: [
                        {
                            id: 77,
                            title: 'Nebensätze Arbeitsblatt',
                            subject: 'Deutsch',
                            topic: 'Grammatik',
                            unit: 'Nebensätze',
                            attachments_count: 2,
                        },
                    ],
                    units: [],
                },
            ],
        })

        const materialActions = wrapper.find('.curriculum-detail__attached-material-actions')

        expect(materialActions.exists()).toBe(false)
    })

    it('loads attachments for a linked material from the curriculum overview', async () => {
        const wrapper = mountCurriculumDetail()
        const originalAxios = (globalThis as any).axios
        const getMock = vi.fn().mockResolvedValue({
            data: {
                data: {
                    id: 77,
                    title: 'Nebensätze Arbeitsblatt',
                    subject: 'Deutsch',
                    area: 'Grammatik',
                    unit: 'Nebensätze',
                    attachments_count: 2,
                    attachments: [
                        {
                            id: 501,
                            name: 'Teil A.pdf',
                            mime_type: 'application/pdf',
                            size_bytes: 1024,
                        },
                        {
                            id: 502,
                            name: 'Teil B.png',
                            mime_type: 'image/png',
                            size_bytes: 2048,
                        },
                    ],
                },
            },
        })
        ;(globalThis as any).axios = {
            get: getMock,
        }

        try {
            await (wrapper.vm as any).openAttachedMaterialDialog({
                id: 77,
                title: 'Nebensätze Arbeitsblatt',
                subject: 'Deutsch',
                topic: 'Grammatik',
                unit: 'Nebensätze',
                attachments_count: 2,
            })

            expect(getMock).toHaveBeenCalledWith('/api/admin/teaching/curricula/15/materials/cards/77')
            expect((wrapper.vm as any).attachedMaterialDialogOpen).toBe(true)
            expect((wrapper.vm as any).attachedMaterialDialogLoading).toBe(false)
            expect((wrapper.vm as any).contentMaterialPreviewAttachments).toEqual([
                expect.objectContaining({
                    id: 501,
                    name: 'Teil A.pdf',
                    preview_url: '/api/admin/teaching/curricula/15/materials/attachments/501/preview',
                    download_url: '/api/admin/teaching/curricula/15/materials/attachments/501/download',
                }),
                expect.objectContaining({
                    id: 502,
                    name: 'Teil B.png',
                }),
            ])
            expect(wrapper.text()).toContain('Für jeden Anhang stehen Vorschau und Download zur Verfügung.')
            expect(wrapper.findAll('button').map((button) => button.text().trim())).toEqual(
                expect.arrayContaining(['Vorschau', 'Herunterladen']),
            )

            ;(wrapper.vm as any).openContentMaterialPreview((wrapper.vm as any).contentMaterialPreviewAttachments[1], { fullscreen: false })

            expect((wrapper.vm as any).contentMaterialPreviewDialogOpen).toBe(true)
            expect((wrapper.vm as any).contentMaterialPreviewFullscreen).toBe(false)
            expect((wrapper.vm as any).contentMaterialPreviewIsImage).toBe(true)
        } finally {
            ;(globalThis as any).axios = originalAxios
        }
    })

    it('scrolls the calendar to the assigned week when selecting a unit', async () => {
        const scrollTo = vi.fn()
        const originalScrollTo = HTMLElement.prototype.scrollTo

        Object.defineProperty(HTMLElement.prototype, 'scrollTo', {
            configurable: true,
            value: scrollTo,
        })

        try {
            const wrapper = mountCurriculumDetail({
                topics: [
                    {
                        id: 'topic-1',
                        title: 'Grammatik',
                        assignment_type: 'none',
                        month_keys: [],
                        week_keys: [],
                        units: [
                            {
                                id: 'unit-1',
                                title: 'Satzbau',
                                is_exam: false,
                                assignment_type: 'weeks',
                                month_keys: [],
                                week_keys: ['2025-09-15'],
                            },
                        ],
                    },
                ],
            })

            const unitItem = wrapper.find('.curriculum-detail__unit-item')

            expect(unitItem.exists()).toBe(true)

            await unitItem.trigger('click')
            await wrapper.vm.$nextTick()

            expect(scrollTo).toHaveBeenCalledTimes(1)
            expect(scrollTo).toHaveBeenCalledWith({
                top: expect.any(Number),
                behavior: 'smooth',
            })
        } finally {
            Object.defineProperty(HTMLElement.prototype, 'scrollTo', {
                configurable: true,
                value: originalScrollTo,
            })
        }
    })

    it('opens unit date assignment editing without forcing a calendar scroll', async () => {
        const scrollTo = vi.fn()
        const originalScrollTo = HTMLElement.prototype.scrollTo

        Object.defineProperty(HTMLElement.prototype, 'scrollTo', {
            configurable: true,
            value: scrollTo,
        })

        try {
            const wrapper = mountCurriculumDetail({
                topics: [
                    {
                        id: 'topic-1',
                        title: 'Grammatik',
                        assignment_type: 'none',
                        month_keys: [],
                        week_keys: [],
                        units: [
                            {
                                id: 'unit-1',
                                title: 'Satzbau',
                                is_exam: false,
                                assignment_type: 'weeks',
                                month_keys: [],
                                week_keys: ['2025-09-15'],
                            },
                        ],
                    },
                ],
            })

            const topic = (wrapper.vm as any).curriculumTopics[0]
            const unit = topic.units[0]

            ;(wrapper.vm as any).openUnitAssignmentEditor(topic, unit, 'weeks')
            await wrapper.vm.$nextTick()

            expect((wrapper.vm as any).activeTopicAssignmentId).toBe('topic-1')
            expect((wrapper.vm as any).activeTopicAssignmentUnitId).toBe('unit-1')
            expect((wrapper.vm as any).activeTopicAssignmentType).toBe('weeks')
            expect(scrollTo).not.toHaveBeenCalled()
        } finally {
            Object.defineProperty(HTMLElement.prototype, 'scrollTo', {
                configurable: true,
                value: originalScrollTo,
            })
        }
    })

    it('keeps whole-year assignment mode when opening the date editor', () => {
        const methods = (CurriculumDetail as any).methods

        expect(methods.defaultAssignmentEditorType('all_weeks')).toBe('all_weeks')
        expect(methods.defaultAssignmentEditorType('month')).toBe('month')
        expect(methods.defaultAssignmentEditorType('weeks')).toBe('none')
        expect(methods.defaultAssignmentEditorType('none')).toBe('none')
    })

    it('opens the unit calendar icon without entering week-selection mode for existing week assignments', () => {
        const wrapper = mountCurriculumDetail({
            topics: [
                {
                    id: 'topic-1',
                    title: 'Grammatik',
                    assignment_type: 'none',
                    month_keys: [],
                    week_keys: [],
                    units: [
                        {
                            id: 'unit-1',
                            title: 'Satzbau',
                            is_exam: false,
                            assignment_type: 'weeks',
                            month_keys: [],
                            week_keys: ['2025-09-15'],
                        },
                    ],
                },
            ],
        })
        const topic = (wrapper.vm as any).curriculumTopics[0]
        const unit = topic.units[0]

        ;(wrapper.vm as any).toggleUnitAssignmentEditor(topic, unit)

        expect((wrapper.vm as any).activeTopicAssignmentId).toBe('topic-1')
        expect((wrapper.vm as any).activeTopicAssignmentUnitId).toBe('unit-1')
        expect((wrapper.vm as any).activeTopicAssignmentType).toBe('none')
        expect((wrapper.vm as any).isWeekSelectionActive).toBe(false)
    })

    it('does not highlight the whole calendar when editing whole-year assignments', () => {
        const methods = (CurriculumDetail as any).methods
        const ctx: Record<string, any> = {
            activeTopicAssignmentId: 'topic-1',
            activeTopicAssignmentType: 'all_weeks',
            highlightedAssignmentItems: [
                {
                    assignment_type: 'all_weeks',
                    month_keys: [],
                    week_keys: [],
                },
            ],
        }

        Object.assign(ctx, methods)

        expect(methods.shouldSuppressActiveAssignmentCalendarHighlight.call(ctx)).toBe(true)
        expect(methods.isMonthAssignedToHighlightedItem.call(ctx, { assignmentKey: '2025-09' })).toBe(false)
        expect(methods.isWeekAssignedToHighlightedItem.call(ctx, '2025-09-15')).toBe(false)
    })

    it('shows a Leistungsfeststellung marker for exam units in the Inhalte card', () => {
        const wrapper = mountCurriculumDetail({
            topics: [
                {
                    id: 'topic-1',
                    title: 'Dateimanagement',
                    assignment_type: 'none',
                    month_keys: [],
                    week_keys: [],
                    units: [
                        {
                            id: 'unit-1',
                            title: 'PÜ: Dateimanagement',
                            is_exam: true,
                            assignment_type: 'none',
                            month_keys: [],
                            week_keys: [],
                        },
                        {
                            id: 'unit-2',
                            title: 'Übung',
                            is_exam: false,
                            assignment_type: 'none',
                            month_keys: [],
                            week_keys: [],
                        },
                    ],
                },
            ],
        })

        const unitItems = wrapper.findAll('.curriculum-detail__unit-item')

        expect(unitItems).toHaveLength(2)
        expect(unitItems[0].text()).toContain('Leistungsfeststellung')
        expect(unitItems[0].find('.curriculum-detail__unit-exam-chip').exists()).toBe(true)
        expect(unitItems[0].classes()).toContain('curriculum-detail__unit-item--exam')
        expect(unitItems[1].text()).not.toContain('Leistungsfeststellung')
        expect(unitItems[1].find('.curriculum-detail__unit-exam-chip').exists()).toBe(false)
        expect(unitItems[1].classes()).not.toContain('curriculum-detail__unit-item--exam')
    })

    it('distributes unassigned units to the next visible weeks while skipping free and occupied weeks', async () => {
        const wrapper = mountCurriculumDetail({
            free_weeks: ['2025-09-22'],
            topics: [
                {
                    id: 'topic-1',
                    title: 'Grammatik',
                    assignment_type: 'none',
                    month_keys: [],
                    week_keys: [],
                    units: [
                        {
                            id: 'unit-1',
                            title: 'Nomen',
                            is_exam: false,
                            assignment_type: 'weeks',
                            month_keys: [],
                            week_keys: ['2025-09-08'],
                        },
                        {
                            id: 'unit-2',
                            title: 'Verben',
                            is_exam: false,
                            assignment_type: 'none',
                            month_keys: [],
                            week_keys: [],
                        },
                        {
                            id: 'unit-3',
                            title: 'Satzbau',
                            is_exam: false,
                            assignment_type: 'none',
                            month_keys: [],
                            week_keys: [],
                        },
                    ],
                },
                {
                    id: 'topic-2',
                    title: 'Literatur',
                    assignment_type: 'none',
                    month_keys: [],
                    week_keys: [],
                    units: [
                        {
                            id: 'unit-4',
                            title: 'Textanalyse',
                            is_exam: false,
                            assignment_type: 'weeks',
                            month_keys: [],
                            week_keys: ['2025-09-15'],
                        },
                    ],
                },
            ],
        })
        const persistCurriculumMock = vi.spyOn(wrapper.vm as any, 'persistCurriculum').mockResolvedValue({
            id: 15,
        })
        const topic = (wrapper.vm as any).curriculumTopics[0]

        try {
            expect((wrapper.vm as any).canDistributeTopicUnits(topic)).toBe(true)

            await (wrapper.vm as any).distributeTopicUnits(topic)

            expect(persistCurriculumMock).toHaveBeenCalledTimes(1)
            expect(persistCurriculumMock).toHaveBeenCalledWith({
                topics: expect.arrayContaining([
                    expect.objectContaining({
                        id: 'topic-1',
                        units: expect.arrayContaining([
                            expect.objectContaining({
                                id: 'unit-1',
                                assignment_type: 'weeks',
                                week_keys: ['2025-09-08'],
                            }),
                            expect.objectContaining({
                                id: 'unit-2',
                                assignment_type: 'weeks',
                                week_keys: ['2025-09-29'],
                            }),
                            expect.objectContaining({
                                id: 'unit-3',
                                assignment_type: 'weeks',
                                week_keys: ['2025-10-06'],
                            }),
                        ]),
                    }),
                ]),
            }, 'Einheiten konnten nicht verteilt werden.')
            expect((wrapper.vm as any).topicSaving).toBe(false)
        } finally {
            persistCurriculumMock.mockRestore()
        }
    })

    it('opens Datumszuordnung bearbeiten in the current assignment mode before week selection is requested', () => {
        const wrapper = mountCurriculumDetail({
            topics: [
                {
                    id: 'topic-1',
                    title: 'Grammatik',
                    assignment_type: 'none',
                    month_keys: [],
                    week_keys: [],
                    units: [
                        {
                            id: 'unit-1',
                            title: 'Satzbau',
                            is_exam: false,
                            assignment_type: 'none',
                            month_keys: [],
                            week_keys: [],
                        },
                    ],
                },
            ],
        })

        const topic = (wrapper.vm as any).curriculumTopics[0]
        const unit = topic.units[0]

        ;(wrapper.vm as any).toggleTopicAssignmentEditor(topic)

        expect((wrapper.vm as any).activeTopicAssignmentType).toBe('none')
        expect((wrapper.vm as any).isWeekSelectionActive).toBe(false)

        ;(wrapper.vm as any).closeTopicAssignmentEditor()
        ;(wrapper.vm as any).toggleUnitAssignmentEditor(topic, unit)

        expect((wrapper.vm as any).activeTopicAssignmentType).toBe('none')
        expect((wrapper.vm as any).isWeekSelectionActive).toBe(false)

        ;(wrapper.vm as any).activateUnitAssignmentMode(topic, unit, 'weeks')

        expect((wrapper.vm as any).activeTopicAssignmentType).toBe('weeks')
        expect((wrapper.vm as any).isWeekSelectionActive).toBe(true)
    })

    it('highlights the assigned month and week area when selecting a topic or unit', async () => {
        const wrapper = mountCurriculumDetail({
            topics: [
                {
                    id: 'topic-1',
                    title: 'Grammatik',
                    assignment_type: 'month',
                    month_keys: ['2025-09'],
                    week_keys: [],
                    units: [
                        {
                            id: 'unit-1',
                            title: 'Satzbau',
                            is_exam: false,
                            assignment_type: 'weeks',
                            month_keys: [],
                            week_keys: ['2025-09-15'],
                        },
                    ],
                },
            ],
        })

        const septemberMonth = wrapper.findAll('.curriculum-detail__month')[0]
        const septemberWeeks = septemberMonth.findAll('.curriculum-detail__week')
        const topicRow = wrapper.find('.curriculum-detail__topic-item .curriculum-detail__topic-row')
        const unitRow = wrapper.find('.curriculum-detail__unit-item .curriculum-detail__topic-row')

        expect(septemberMonth.exists()).toBe(true)
        expect(septemberWeeks).toHaveLength(5)
        expect(septemberMonth.classes()).not.toContain('curriculum-detail__month--topic-selected')
        expect(septemberWeeks[2].classes()).not.toContain('curriculum-detail__week--topic-selected')

        await topicRow.trigger('click')

        expect(septemberMonth.classes()).toContain('curriculum-detail__month--topic-selected')
        expect(septemberWeeks[0].classes()).toContain('curriculum-detail__week--topic-selected')
        expect(septemberWeeks[4].classes()).toContain('curriculum-detail__week--topic-selected')
        expect(septemberWeeks[0].find('.curriculum-detail__week-range-label').classes()).toContain('curriculum-detail__week-range-label--selected')

        await unitRow.trigger('click')

        expect(septemberMonth.classes()).toContain('curriculum-detail__month--topic-selected')
        expect(septemberWeeks[0].classes()).not.toContain('curriculum-detail__week--topic-selected')
        expect(septemberWeeks[2].classes()).toContain('curriculum-detail__week--topic-selected')
        expect(septemberWeeks[4].classes()).not.toContain('curriculum-detail__week--topic-selected')
        expect(septemberWeeks[0].find('.curriculum-detail__week-range-label').classes()).not.toContain('curriculum-detail__week-range-label--selected')
        expect(septemberWeeks[2].find('.curriculum-detail__week-range-label').classes()).toContain('curriculum-detail__week-range-label--selected')
    })

    it('includes unit assignments when highlighting a selected topic', async () => {
        const wrapper = mountCurriculumDetail({
            topics: [
                {
                    id: 'topic-1',
                    title: 'Grammatik',
                    assignment_type: 'none',
                    month_keys: [],
                    week_keys: [],
                    units: [
                        {
                            id: 'unit-1',
                            title: 'Satzbau',
                            is_exam: false,
                            assignment_type: 'weeks',
                            month_keys: [],
                            week_keys: ['2025-09-15'],
                        },
                    ],
                },
            ],
        })

        const septemberMonth = wrapper.findAll('.curriculum-detail__month')[0]
        const septemberWeeks = septemberMonth.findAll('.curriculum-detail__week')
        const topicRow = wrapper.find('.curriculum-detail__topic-item .curriculum-detail__topic-row')

        await topicRow.trigger('click')

        expect(septemberMonth.classes()).toContain('curriculum-detail__month--topic-selected')
        expect(septemberWeeks[0].classes()).not.toContain('curriculum-detail__week--topic-selected')
        expect(septemberWeeks[2].classes()).toContain('curriculum-detail__week--topic-selected')
        expect(septemberWeeks[4].classes()).not.toContain('curriculum-detail__week--topic-selected')
    })

    it('shows a green check icon for assigned weeks', () => {
        const wrapper = mountCurriculumDetail({
            topics: [
                {
                    id: 'topic-1',
                    title: 'Grammatik',
                    assignment_type: 'weeks',
                    month_keys: [],
                    week_keys: ['2025-09-08'],
                    units: [],
                },
                {
                    id: 'topic-2',
                    title: 'Rechtschreibung',
                    assignment_type: 'none',
                    month_keys: [],
                    week_keys: [],
                    units: [
                        {
                            id: 'unit-1',
                            title: 'Kommasetzung',
                            is_exam: false,
                            assignment_type: 'weeks',
                            month_keys: [],
                            week_keys: ['2025-09-15'],
                        },
                    ],
                },
            ],
        })

        const firstAssignedWeek = wrapper.find('[data-week-key="2025-09-08"]')
        const secondAssignedWeek = wrapper.find('[data-week-key="2025-09-15"]')
        const unassignedWeek = wrapper.find('[data-week-key="2025-09-22"]')

        expect(firstAssignedWeek.find('.curriculum-detail__week-status').exists()).toBe(true)
        expect(firstAssignedWeek.text()).toContain('mdi-check-circle')
        expect(secondAssignedWeek.find('.curriculum-detail__week-status').exists()).toBe(true)
        expect(unassignedWeek.find('.curriculum-detail__week-status').exists()).toBe(false)
    })

    it('renders inherited units as one merged week entry when a topic is assigned to a week', () => {
        const wrapper = mountCurriculumDetail({
            topics: [
                {
                    id: 'topic-1',
                    title: 'Einleitung',
                    assignment_type: 'weeks',
                    month_keys: [],
                    week_keys: ['2025-09-08'],
                    units: [
                        {
                            id: 'unit-1',
                            title: 'Begrüßung, Complience',
                            is_exam: false,
                            assignment_type: 'none',
                            month_keys: [],
                            week_keys: [],
                            checked_week_keys: [],
                        },
                        {
                            id: 'unit-2',
                            title: 'Stoffübersicht, Beurteilung',
                            is_exam: false,
                            assignment_type: 'none',
                            month_keys: [],
                            week_keys: [],
                            checked_week_keys: [],
                        },
                    ],
                },
            ],
        })

        expect((wrapper.vm as any).topicsForWeek('2025-09-08')).toEqual(expect.arrayContaining([
            expect.objectContaining({
                topicId: 'topic-1',
            }),
        ]))
        expect(wrapper.find('.curriculum-detail__unit-item').text()).toContain('Über Thema')
        expect(wrapper.find('.curriculum-detail__unit-item').text()).not.toContain('Keine Zuordnung')

        const assignedWeek = wrapper.find('[data-week-key="2025-09-08"]')
        expect(assignedWeek.findAll('.curriculum-detail__overview-entry')).toHaveLength(1)
        expect(assignedWeek.text()).toContain('Einleitung:')
        expect(assignedWeek.text()).toContain('Complience, Stoff')
        expect(assignedWeek.text()).not.toContain('EinleitungEinleitung:')

        const topicPart = assignedWeek.find('.curriculum-detail__week-topic-label-topic')
        const unitPart = assignedWeek.find('.curriculum-detail__week-topic-label-unit')
        expect(topicPart.exists()).toBe(true)
        expect(topicPart.text()).toBe('Einleitung:')
        expect(unitPart.exists()).toBe(true)
        expect(unitPart.text()).toContain('Complience, Stoff')
    })

    it('wraps assigned week topic text in a marker-style label', () => {
        const wrapper = mountCurriculumDetail({
            topics: [
                {
                    id: 'topic-1',
                    title: 'Grammatik',
                    assignment_type: 'weeks',
                    month_keys: [],
                    week_keys: ['2025-09-08'],
                    units: [],
                },
            ],
        })

        const assignedWeek = wrapper.find('[data-week-key="2025-09-08"]')
        const topicLabel = assignedWeek.find('.curriculum-detail__week-topic-label')

        expect(topicLabel.exists()).toBe(true)
        expect(topicLabel.text()).toBe('Grammatik')
    })

    it('renders week topic text bold and unit text normal inside the marker label', () => {
        const wrapper = mountCurriculumDetail({
            topics: [
                {
                    id: 'topic-1',
                    title: 'Grundlagen',
                    assignment_type: 'none',
                    month_keys: [],
                    week_keys: [],
                    units: [
                        {
                            id: 'unit-1',
                            title: 'Office 365',
                            is_exam: false,
                            assignment_type: 'weeks',
                            month_keys: [],
                            week_keys: ['2025-09-08'],
                        },
                    ],
                },
            ],
        })

        const assignedWeek = wrapper.find('[data-week-key="2025-09-08"]')
        const topicPart = assignedWeek.find('.curriculum-detail__week-topic-label-topic')
        const unitPart = assignedWeek.find('.curriculum-detail__week-topic-label-unit')

        expect(topicPart.exists()).toBe(true)
        expect(topicPart.text()).toBe('Grundlagen:')
        expect(unitPart.exists()).toBe(true)
        expect(unitPart.text()).toBe('Office 365')
    })

    it('groups month overview entries by topic and renders units inline', () => {
        const wrapper = mountCurriculumDetail({
            topics: [
                {
                    id: 'topic-1',
                    title: 'Textverarbeitung',
                    assignment_type: 'none',
                    month_keys: [],
                    week_keys: [],
                    units: [
                        {
                            id: 'unit-1',
                            title: 'Einführung in Word',
                            is_exam: false,
                            assignment_type: 'month',
                            month_keys: ['2025-10'],
                            week_keys: [],
                        },
                        {
                            id: 'unit-2',
                            title: 'Zeichenformate',
                            is_exam: false,
                            assignment_type: 'month',
                            month_keys: ['2025-10'],
                            week_keys: [],
                        },
                        {
                            id: 'unit-3',
                            title: 'Absatzformate',
                            is_exam: false,
                            assignment_type: 'month',
                            month_keys: ['2025-10'],
                            week_keys: [],
                        },
                    ],
                },
            ],
        })

        const octoberMonth = wrapper.findAll('.curriculum-detail__month')[1]
        const lines = octoberMonth.findAll('.curriculum-detail__month-topic-line')

        expect(lines).toHaveLength(1)
        expect(lines[0].find('.curriculum-detail__month-topic-name').text()).toBe('Textverarbeitung:')
        expect(lines[0].findAll('.curriculum-detail__month-topic-unit')).toHaveLength(3)
        expect(lines[0].find('.curriculum-detail__month-topic-unit').text()).toBe('Einführung in Word,')
        expect(lines[0].find('.curriculum-detail__month-topic-units').text()).toContain('Einführung in Word,Zeichenformate,Absatzformate')
    })

    it('collapses fully assigned months when enabled', async () => {
        const wrapper = mountCurriculumDetail({
            free_weeks: ['2025-09-29'],
            topics: [
                {
                    id: 'topic-1',
                    title: 'Grammatik',
                    assignment_type: 'none',
                    month_keys: [],
                    week_keys: [],
                    units: [
                        {
                            id: 'unit-1',
                            title: 'Satzbau',
                            is_exam: false,
                            assignment_type: 'weeks',
                            month_keys: [],
                            week_keys: ['2025-09-01', '2025-09-08', '2025-09-15', '2025-09-22'],
                        },
                    ],
                },
                {
                    id: 'topic-2',
                    title: 'Lesen',
                    assignment_type: 'weeks',
                    month_keys: [],
                    week_keys: ['2025-10-06'],
                    units: [],
                },
            ],
        })

        await wrapper.setData({ collapseFullMonths: false })

        const monthsBeforeCollapse = wrapper.findAll('.curriculum-detail__month')

        expect(monthsBeforeCollapse[0].findAll('.curriculum-detail__week')).toHaveLength(5)
        expect(monthsBeforeCollapse[0].classes()).not.toContain('curriculum-detail__month--collapsed')
        expect(monthsBeforeCollapse[0].find('.curriculum-detail__month-topics').exists()).toBe(false)

        await wrapper.setData({ collapseFullMonths: true })

        const monthsAfterCollapse = wrapper.findAll('.curriculum-detail__month')

        expect(monthsAfterCollapse[0].classes()).toContain('curriculum-detail__month--collapsed')
        expect(monthsAfterCollapse[0].find('.curriculum-detail__weeks').exists()).toBe(false)
        expect(monthsAfterCollapse[0].find('.curriculum-detail__month-topics').exists()).toBe(true)
        expect(monthsAfterCollapse[0].find('.curriculum-detail__month-topics-label').exists()).toBe(false)
        expect(monthsAfterCollapse[0].find('.curriculum-detail__month-topic-name').text()).toBe('Grammatik:')
        expect(monthsAfterCollapse[0].find('.curriculum-detail__month-topic-units').text()).toContain('Satzbau')
        expect(monthsAfterCollapse[1].classes()).not.toContain('curriculum-detail__month--collapsed')
        expect(monthsAfterCollapse[1].find('.curriculum-detail__weeks').exists()).toBe(true)
    })

    it('opens a collapsed assigned month when a matching unit is selected', async () => {
        const wrapper = mountCurriculumDetail({
            free_weeks: ['2025-09-29'],
            topics: [
                {
                    id: 'topic-1',
                    title: 'Grammatik',
                    assignment_type: 'none',
                    month_keys: [],
                    week_keys: [],
                    units: [
                        {
                            id: 'unit-1',
                            title: 'Satzbau',
                            is_exam: false,
                            assignment_type: 'weeks',
                            month_keys: [],
                            week_keys: ['2025-09-01', '2025-09-08', '2025-09-15', '2025-09-22'],
                        },
                    ],
                },
            ],
        })

        const septemberMonthBeforeSelection = wrapper.findAll('.curriculum-detail__month')[0]

        expect(septemberMonthBeforeSelection.classes()).toContain('curriculum-detail__month--collapsed')
        expect(septemberMonthBeforeSelection.find('.curriculum-detail__weeks').exists()).toBe(false)

        await (wrapper.vm as any).toggleSelectedUnit('topic-1', 'unit-1')
        await wrapper.vm.$nextTick()

        const septemberMonthAfterSelection = wrapper.findAll('.curriculum-detail__month')[0]

        expect(septemberMonthAfterSelection.classes()).not.toContain('curriculum-detail__month--collapsed')
        expect(septemberMonthAfterSelection.classes()).toContain('curriculum-detail__month--topic-selected')
        expect(septemberMonthAfterSelection.find('.curriculum-detail__weeks').exists()).toBe(true)
        expect(septemberMonthAfterSelection.findAll('.curriculum-detail__week')[0].classes()).toContain('curriculum-detail__week--topic-selected')
    })

    it('toggles a month collapsed state from its header', async () => {
        const wrapper = mountCurriculumDetail({
            free_weeks: ['2025-09-29'],
            topics: [
                {
                    id: 'topic-1',
                    title: 'Grammatik',
                    assignment_type: 'none',
                    month_keys: [],
                    week_keys: [],
                    units: [
                        {
                            id: 'unit-1',
                            title: 'Satzbau',
                            is_exam: false,
                            assignment_type: 'weeks',
                            month_keys: [],
                            week_keys: ['2025-09-01', '2025-09-08', '2025-09-15', '2025-09-22'],
                        },
                    ],
                },
            ],
        })

        const septemberMonth = wrapper.findAll('.curriculum-detail__month')[0]
        const septemberHeader = septemberMonth.find('.curriculum-detail__month-header')

        expect(septemberMonth.classes()).toContain('curriculum-detail__month--collapsed')
        expect(septemberMonth.find('.curriculum-detail__weeks').exists()).toBe(false)

        await septemberHeader.trigger('click')

        expect(septemberMonth.classes()).not.toContain('curriculum-detail__month--collapsed')
        expect(septemberMonth.find('.curriculum-detail__weeks').exists()).toBe(true)

        await septemberHeader.trigger('click')

        expect(septemberMonth.classes()).toContain('curriculum-detail__month--collapsed')
        expect(septemberMonth.find('.curriculum-detail__weeks').exists()).toBe(false)
    })

    it('collapses a fully assigned month immediately after the last week is assigned', async () => {
        const initialTopics = [
            {
                id: 'topic-1',
                title: 'Grammatik',
                assignment_type: 'none',
                month_keys: [],
                week_keys: [],
                units: [
                    {
                        id: 'unit-1',
                        title: 'Satzbau',
                        is_exam: false,
                        assignment_type: 'weeks',
                        month_keys: [],
                        week_keys: ['2025-09-01', '2025-09-08', '2025-09-15', '2025-09-22'],
                    },
                ],
            },
        ]
        const updatedTopics = [
            {
                ...initialTopics[0],
                units: [
                    {
                        ...initialTopics[0].units[0],
                        week_keys: ['2025-09-01', '2025-09-08', '2025-09-15', '2025-09-22', '2025-09-29'],
                    },
                ],
            },
        ]
        const wrapper = mountCurriculumDetail({
            topics: initialTopics,
        })
        const persistUnitAssignmentMock = vi.spyOn(wrapper.vm as any, 'persistUnitAssignment').mockImplementation(async () => {
            await wrapper.setProps({
                curriculum: buildCurriculum({
                    topics: updatedTopics,
                }),
            })

            return buildCurriculum({
                topics: updatedTopics,
            })
        })

        try {
            const septemberMonthBeforeClick = wrapper.findAll('.curriculum-detail__month')[0]

            expect(septemberMonthBeforeClick.classes()).not.toContain('curriculum-detail__month--collapsed')

            await wrapper.setData({
                activeTopicAssignmentId: 'topic-1',
                activeTopicAssignmentUnitId: 'unit-1',
                activeTopicAssignmentType: 'weeks',
            })

            await (wrapper.vm as any).handleWeekClick('2025-09-29')
            await wrapper.vm.$nextTick()

            const septemberMonthAfterClick = wrapper.findAll('.curriculum-detail__month')[0]

            expect(persistUnitAssignmentMock).toHaveBeenCalledTimes(1)
            expect((wrapper.vm as any).activeTopicAssignmentId).toBeNull()
            expect((wrapper.vm as any).activeTopicAssignmentUnitId).toBeNull()
            expect((wrapper.vm as any).activeTopicAssignmentType).toBeNull()
            expect(septemberMonthAfterClick.classes()).toContain('curriculum-detail__month--collapsed')
            expect(septemberMonthAfterClick.find('.curriculum-detail__weeks').exists()).toBe(false)
        } finally {
            persistUnitAssignmentMock.mockRestore()
        }
    })

    it('shows attachment counts and a selection hint for materials with multiple files', async () => {
        const wrapper = mountCurriculumDetail()
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/curricula/CurriculumDetail.vue'), 'utf8')

        await wrapper.setData({
            materialDialogOpen: true,
            materialResults: [
                {
                    id: 77,
                    title: 'Biologie Lehrplan',
                    subject: 'Biologie',
                    attachments_count: 3,
                },
            ],
            materialAttachmentDialogOpen: true,
            materialAttachmentDocument: {
                id: 77,
                name: 'Biologie Lehrplan',
            },
            materialAttachmentOptions: [
                { id: 1, name: 'Teil A.pdf', mime_type: 'application/pdf', size_bytes: 10 },
                { id: 2, name: 'Teil B.pdf', mime_type: 'application/pdf', size_bytes: 10 },
            ],
            materialAttachmentLoading: false,
            materialAttachmentError: null,
        })

        expect((wrapper.vm as any).materialFileAttachmentCount({ attachments_count: 3 })).toBe(3)
        expect((wrapper.vm as any).materialAttachmentCountLabel({ attachments_count: 3 })).toBe('3 Anhänge')
        expect((wrapper.vm as any).materialPickerSubtitle({
            subject: 'Biologie',
            attachments_count: 3,
        })).toBe('Biologie · 3 Anhänge')
        expect(source).toContain('Dieses Material hat mehrere Anhänge. Bitte den Anhang auswählen, der angezeigt werden soll.')
    })

    it('remaps topic and unit assignments to the selected year by month and kw', async () => {
        const wrapper = mountCurriculumDetail({
            free_weeks: ['2025-09-15'],
            topics: [
                {
                    id: 'topic-1',
                    title: 'Grammatik',
                    assignment_type: 'month',
                    month_keys: ['2025-09'],
                    week_keys: [],
                    units: [
                        {
                            id: 'unit-1',
                            title: 'Satzbau',
                            is_exam: false,
                            assignment_type: 'weeks',
                            month_keys: [],
                            week_keys: ['2025-09-08'],
                            checked_week_keys: ['2025-09-08'],
                        },
                    ],
                },
            ],
        })

        await wrapper.setData({ selectedYear: 2026 })

        const remappedTopic = (wrapper.vm as any).curriculumTopics[0]
        const remappedUnit = remappedTopic.units[0]
        const expectedWeekKey = (wrapper.vm as any).allMonths
            .flatMap((month: { weeks: Array<{ kw: number, weekKey: string }> }) => month.weeks)
            .find((week: { kw: number, weekKey: string }) => week.kw === (wrapper.vm as any).getISOWeek(new Date('2025-09-08T00:00:00')))
            ?.weekKey
        const expectedFreeWeekKey = (wrapper.vm as any).allMonths
            .flatMap((month: { weeks: Array<{ kw: number, weekKey: string }> }) => month.weeks)
            .find((week: { kw: number, weekKey: string }) => week.kw === (wrapper.vm as any).getISOWeek(new Date('2025-09-15T00:00:00')))
            ?.weekKey

        expect(remappedTopic.month_keys).toEqual(['2026-09'])
        expect(remappedTopic.month_key).toBe('2026-09')
        expect(remappedUnit.week_keys).toEqual([expectedWeekKey])
        expect(remappedUnit.checked_week_keys).toEqual([expectedWeekKey])
        expect((wrapper.vm as any).freeWeekKeys).toEqual([expectedFreeWeekKey])
        expect((wrapper.vm as any).isFreeWeek(expectedFreeWeekKey)).toBe(true)
        expect(expectedWeekKey).toBeTruthy()
        expect(expectedFreeWeekKey).toBeTruthy()
        expect(remappedUnit.week_keys[0]).not.toBe('2025-09-08')
        expect((wrapper.vm as any).freeWeekKeys[0]).not.toBe('2025-09-15')
    })

    it('shows the free-days template action only when a user template exists and disables it for curricula with free weeks', async () => {
        const wrapper = mountCurriculumDetail(
            {},
            {
                user: {
                    teaching_curriculum_free_weeks_template: {
                        week_keys: ['2025-09-15'],
                        named_ranges: [],
                    },
                },
            },
        )

        expect(wrapper.text()).toContain('Freie Tage übernehmen')
        expect((wrapper.vm as any).hasFreeWeeksTemplate).toBe(true)
        expect((wrapper.vm as any).canApplyFreeWeeksTemplate).toBe(true)

        await wrapper.setProps({
            curriculum: buildCurriculum({
                free_weeks: ['2025-09-15'],
            }),
        })

        expect((wrapper.vm as any).freeWeeksCount).toBe(1)
        expect((wrapper.vm as any).canApplyFreeWeeksTemplate).toBe(false)
    })

    it('applies the user free-days template to the selected year', async () => {
        const wrapper = mountCurriculumDetail(
            {},
            {
                user: {
                    teaching_curriculum_free_weeks_template: {
                        week_keys: ['2025-09-15'],
                        named_ranges: [],
                    },
                },
            },
        )

        await wrapper.setData({ selectedYear: 2026 })

        const expectedWeekKey = (wrapper.vm as any).allMonths
            .flatMap((month: { weeks: Array<{ kw: number, weekKey: string }> }) => month.weeks)
            .find((week: { kw: number, weekKey: string }) => week.kw === (wrapper.vm as any).getISOWeek(new Date('2025-09-15T00:00:00')))
            ?.weekKey

        const persistCurriculumMock = vi.spyOn((wrapper.vm as any), 'persistCurriculum')
            .mockResolvedValue({ ...buildCurriculum(), free_weeks: [expectedWeekKey] })

        try {
            await (wrapper.vm as any).applyFreeWeeksTemplate()

            expect(persistCurriculumMock).toHaveBeenCalledWith({
                free_weeks: [expectedWeekKey],
            }, 'Freie Tage konnten nicht übernommen werden.')
            expect((wrapper.vm as any).isApplyingFreeWeeksTemplate).toBe(false)
        } finally {
            persistCurriculumMock.mockRestore()
        }
    })
})
