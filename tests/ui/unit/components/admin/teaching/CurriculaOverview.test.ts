import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia } from 'pinia'
import CurriculaOverview from '@/pages/admin/teaching/curricula/CurriculaOverview.vue'
import { useCurriculumStore } from '@/stores/admin/teaching/CurriculumStore'

vi.mock('@/stores/admin/teaching/CurriculumStore', () => ({
    useCurriculumStore: vi.fn(),
}))

function buildStore() {
    return {
        curricula: [
            {
                id: 15,
                title: 'Deutsch',
                description: 'Lehrplan',
                is_finished: false,
                semester_count: 2,
                free_weeks: [],
                topics: [],
            },
        ],
        imported_curricula: [],
        meta: {
            current_page: 1,
            last_page: 1,
            per_page: 10,
            total: 1,
        },
        search: '',
        is_loading: false,
        index: vi.fn().mockResolvedValue(true),
        loadImportedCurricula: vi.fn().mockResolvedValue(true),
        store: vi.fn(),
        update: vi.fn(),
        destroy: vi.fn(),
    }
}

function mountCurriculaOverview(store = buildStore()) {
    vi.mocked(useCurriculumStore).mockReturnValue(store as never)

    return {
        store,
        wrapper: mount(CurriculaOverview, {
            global: {
                plugins: [createPinia()],
                stubs: {
                    FilePond: { name: 'FilePond', props: ['acceptedFileTypes'], template: '<div />' },
                    'v-btn': { template: '<button @click="$emit(\'click\', $event)"><slot /></button>' },
                    'v-card': { template: '<div><slot /></div>' },
                    'v-card-actions': { template: '<div><slot /></div>' },
                    'v-card-text': { template: '<div><slot /></div>' },
                    'v-card-title': { template: '<div><slot /></div>' },
                    'v-chip': { template: '<span><slot /></span>' },
                    'v-dialog': { template: '<div><slot /></div>' },
                    'v-icon': { template: '<i><slot /></i>' },
                    'v-list': { template: '<div><slot /></div>' },
                    'v-list-item': { template: '<div class="v-list-item" @click="$emit(\'click\', $event)"><slot name="prepend" /><slot /><slot name="append" /></div>' },
                    'v-list-item-subtitle': { template: '<div><slot /></div>' },
                    'v-list-item-title': { template: '<div><slot /></div>' },
                    'v-pagination': { template: '<div />' },
                    'v-progress-circular': { template: '<div />' },
                    'v-sheet': { template: '<div><slot /></div>' },
                    'v-spacer': { template: '<div />' },
                    'v-text-field': { template: '<input />' },
                    'v-textarea': { template: '<textarea></textarea>' },
                    'v-btn-toggle': { template: '<div><slot /></div>' },
                },
            },
        }),
    }
}

describe('Teaching curricula overview actions', () => {
    it('places rectangular create and import buttons together in the toolbar', async () => {
        const { wrapper } = mountCurriculaOverview()
        const buttons = wrapper.findAll('.curricula-overview__toolbar-inner button')

        expect(buttons.map(button => button.text())).toEqual(['Neues Curriculum', 'Curriculum importieren'])
        expect(buttons.every(button => button.attributes('rounded') === '0')).toBe(true)
        await buttons[1].trigger('click')
        expect((wrapper.vm as any).importDialogOpen).toBe(true)
        wrapper.unmount()
    })

    it('accepts both curriculum JSON files and material ZIP archives', () => {
        const { wrapper } = mountCurriculaOverview()
        const acceptedTypes = wrapper.findComponent({ name: 'FilePond' }).props('acceptedFileTypes')

        expect(acceptedTypes).toContain('application/json')
        expect(acceptedTypes).toContain('application/zip')
        expect(acceptedTypes).toContain('application/x-zip-compressed')
        wrapper.unmount()
    })

    beforeEach(() => {
        vi.mocked(useCurriculumStore).mockReset()
    })

    it('opens the edit dialog without selecting the curriculum row', async () => {
        const { wrapper, store } = mountCurriculaOverview()

        await wrapper.vm.$nextTick()

        expect(store.index).toHaveBeenCalledTimes(1)

        const editButton = wrapper.find('.curricula-overview__item-actions button')

        expect(editButton.exists()).toBe(true)
        expect((wrapper.vm as any).dialogOpen).toBe(false)

        await editButton.trigger('click')

        expect(wrapper.emitted('select')).toBeUndefined()
        expect((wrapper.vm as any).dialogOpen).toBe(true)
        expect((wrapper.vm as any).editing).toMatchObject({
            id: 15,
            title: 'Deutsch',
        })
    })

    it('creates a curriculum when the dialog form is submitted', async () => {
        const store = buildStore()
        store.store.mockResolvedValue({ id: 16 })
        const { wrapper } = mountCurriculaOverview(store)
        const component = wrapper.vm as any

        await wrapper.vm.$nextTick()

        component.openCreateDialog()
        component.form = {
            title: ' INF 5+ TAG ',
            description: ' Tagescurriculum ',
        }
        await wrapper.vm.$nextTick()

        await wrapper.get('form.curricula-overview__form').trigger('submit')
        await flushPromises()

        expect(store.store).toHaveBeenCalledWith({
            title: 'INF 5+ TAG',
            description: 'Tagescurriculum',
        })
        expect(component.dialogOpen).toBe(false)
    })

    it('loads the personal list before requesting the imported curricula', async () => {
        const store = buildStore()
        let completeIndex!: (result: boolean) => void
        store.index.mockReturnValue(new Promise<boolean>(resolve => { completeIndex = resolve }))
        const { wrapper } = mountCurriculaOverview(store)

        expect(store.index).toHaveBeenCalledOnce()
        expect(store.loadImportedCurricula).not.toHaveBeenCalled()

        completeIndex(true)
        await flushPromises()

        expect(wrapper.text()).toContain('Deutsch')
        expect(store.loadImportedCurricula).toHaveBeenCalledOnce()
        wrapper.unmount()
    })

    it('keeps the action container click-stopped in the component source', async () => {
        const source = await import('node:fs/promises').then((fs) =>
            fs.readFile('resources/js/pages/admin/teaching/curricula/CurriculaOverview.vue', 'utf8')
        )

        expect(source).toContain('<div class="curricula-overview__item-actions" @click.stop>')
        expect(source).toContain('<v-dialog v-model="dialogOpen" max-width="560" persistent>')
    })

    it('shows the curriculum status markers in the overview', async () => {
        const store = buildStore()
        store.curricula = [
            { ...store.curricula[0], id: 15, title: 'Deutsch', is_finished: false },
            { ...store.curricula[0], id: 16, title: 'Mathematik', is_finished: true },
        ]
        store.meta.total = 2
        const { wrapper } = mountCurriculaOverview(store)

        await wrapper.vm.$nextTick()

        expect(wrapper.findAll('.curricula-overview__status-marker').map((marker) => marker.text())).toEqual([
            'In Arbeit',
            'Fertig',
        ])
    })
})
