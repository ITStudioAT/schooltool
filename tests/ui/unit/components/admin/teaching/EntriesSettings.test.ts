import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it, vi } from 'vitest'
import { defineComponent } from 'vue'
import { shallowMount as mountShallow } from '@vue/test-utils'
import Entries from '@/pages/admin/teaching/settings/components/Entries.vue'
import { gradingAdjustmentState, gradingAdjustmentChangeError } from '@/helpers/gradingAdjustmentStructure'
import { courseExamGradingRows } from '@/helpers/courseGradingComparison'
import { simulationEntryGrade, simulationPartGrade, simulationPartSummary, simulationPartExplanation, simulationStructure } from '@/helpers/gradingSimulation'
import { createPinia, setActivePinia } from 'pinia'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useTeachingStore } from '@/stores/admin/teaching/TeachingStore'
import { useNotificationStore } from '@/stores/spa/NotificationStore'

function shallowMount(component, options: any = {}) {
    // GradingOverviewList and GradingOverallSummary are intentionally unstubbed so real overview slots/rendering run.
    return mountShallow(component, { ...options, global: { ...options.global,
        stubs: { ...options.global?.stubs, GradingGroupFrame: false, GradingOverviewList: false, GradingOverallSummary: false },
    } })
}

function overviewDirectBlocks(container: any) {
    return container.findAll('.grading-overview-card, .grading-overview-subgroup, .grading-overview-part-row')
        .filter((node: any) => node.element.parentElement === container.element)
}

function overviewBlockTitle(node: any) {
    return node.get('.grading-overview-group-title, .grading-overview-part-title').text()
}

function overviewBlockByTitle(container: any, title: string) {
    const match = overviewDirectBlocks(container).find((node: any) => overviewBlockTitle(node) === title)
    expect(match, `Expected overview block "${title}"`).toBeTruthy()
    return match
}

function overviewEntryNames(partRow: any) {
    return partRow.findAll('.grading-overview-part-content > ul.grading-overview-entries > li').map((item: any) => item.text())
}

function legacySemesternote(wrapper: any) {
    return wrapper.get('[aria-label="Semesternote"]')
}

function legacyGroupHeaderByName(scope: any, name: string) {
    const header = scope.findAll('header.calculation-group-header')
        .find((candidate: any) => candidate.get('h3').text() === name)
    expect(header, `Expected legacy group header "${name}"`).toBeTruthy()
    return header
}

function legacyPartCardById(wrapper: any, partId: number) {
    const area = (wrapper.vm as any).calculationAreas.find((part: any) => part.gradingPartId === partId)
    expect(area, `Expected calculation part ${partId}`).toBeTruthy()
    const title = (wrapper.vm as any).gradingPartDisplayName(area)
    const card = legacySemesternote(wrapper).findAll('.calculation-part-card')
        .find((candidate: any) => candidate.get('.grading-part-title > span').text() === title)
    expect(card, `Expected legacy part card "${title}"`).toBeTruthy()
    return card
}

function entryFixture(overrides = {}) {
    return {
        id: 1,
        teaching_entry_area_id: 10,
        teaching_entry_grading_part_id: null,
        short_name: 'M',
        name: 'Mitarbeit',
        description: null,
        category: 'Benotung',
        has_properties: true,
        properties_mode: 'fixed',
        fixed_properties: ['+', '-'],
        has_notifications: false,
        notification_recipients: [],
        has_table_marking: false,
        table_marking_color: null,
        ...overrides,
    }
}

describe('Teaching entries settings', () => {
    it('submits intermediate sign levels in draft order and restores them by their decimal values', async () => {
        const methods = (Entries as any).methods
        const update = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { id: 1, ...payload } } }))
        const context: any = {
            entries: [], canSaveEntry: true, normalizeShortName: methods.normalizeShortName,
            closeEditDialog: methods.closeEditDialog, notifyError: vi.fn(),
        }

        vi.stubGlobal('axios', { put: update })
        try {
            methods.openEditDialog.call(context, entryFixture({ properties_mode: 'plus_minus', sign_scale: null }))
            expect(context.signScaleWasLegacy).toBe(true)
            context.signScaleRows = [
                { id: 1, property: ' halb− ', value: '−0,5' },
                { id: 2, property: 'knapp+', value: '0,75' },
            ]
            await methods.saveEntry.call(context)
            expect(update).toHaveBeenCalledWith('/api/admin/teaching/entry_definitions/1', expect.objectContaining({
                properties_mode: 'plus_minus',
                sign_scale: [{ property: 'halb−', evaluation: -0.5 }, { property: 'knapp+', evaluation: 0.75 }],
            }))

            methods.openEditDialog.call(context, context.entries[0])
            expect(context.signScaleWasLegacy).toBe(false)
            expect(context.signScaleRows.map((row) => [row.property, row.value])).toEqual([['knapp+', '0,75'], ['halb−', '-0,5']])
            context.signScaleRows[0].value = '0,2'
            expect(context.entries[0].sign_scale[1].evaluation).toBe(0.75)
        } finally {
            vi.unstubAllGlobals()
        }
    })

    it.each([
        [{ property: 'NA', value: '0' }],
        [{ property: 'vl', value: '-1' }],
        [{ property: 'F', value: '0,5' }],
        [{ property: '+', value: '0' }],
        [{ property: '-', value: '0' }],
        [{ property: '−', value: '0' }],
        [{ property: 'knapp+', value: '2,000001' }],
        [{ property: 'knapp+', value: '−2,5' }],
        [{ property: '~', value: '3' }],
        [{ property: 'halb', value: '0,0000001' }],
        [{ property: 'halb', value: 'Infinity' }],
        [{ property: 'halb', value: '' }],
        [{ property: 'halb', value: '0,5' }, { property: ' HALB ', value: '-0,5' }],
    ])('does not save an invalid scale: %j', async (...rows) => {
        const methods = (Entries as any).methods
        const update = vi.fn()
        const context: any = {
            canSaveEntry: true, normalizeShortName: methods.normalizeShortName, entryForm: entryFixture({ properties_mode: 'plus_minus' }),
            signScaleRows: rows, selectedEntryId: 1, notifyError: vi.fn(),
        }

        vi.stubGlobal('axios', { put: update })
        try {
            await methods.saveEntry.call(context)
            expect(update).not.toHaveBeenCalled()
        } finally {
            vi.unstubAllGlobals()
        }
    })

    it('saves freely named labels including double signs with values from -2 to +2 inclusive without renaming them', async () => {
        const methods = (Entries as any).methods
        const update = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { id: 1, ...payload } } }))
        const context: any = {
            entries: [], canSaveEntry: true, normalizeShortName: methods.normalizeShortName,
            closeEditDialog: methods.closeEditDialog, notifyError: vi.fn(),
        }

        vi.stubGlobal('axios', { put: update })
        try {
            methods.openEditDialog.call(context, entryFixture({ properties_mode: 'plus_minus', sign_scale: [] }))
            context.signScaleRows = [
                { id: 1, property: ' ++ ', value: '1,5' },
                { id: 2, property: '2+', value: '+2' },
                { id: 3, property: '−−', value: '−2' },
                { id: 4, property: '0', value: '0,25' },
                { id: 5, property: '~', value: '0,75' },
                { id: 6, property: '--', value: '-2' },
            ]
            await methods.saveEntry.call(context)
            expect(update).toHaveBeenCalledWith(expect.any(String), expect.objectContaining({
                sign_scale: [
                    { property: '++', evaluation: 1.5 },
                    { property: '2+', evaluation: 2 },
                    { property: '−−', evaluation: -2 },
                    { property: '0', evaluation: 0.25 },
                    { property: '~', evaluation: 0.75 },
                    { property: '--', evaluation: -2 },
                ],
            }))
        } finally {
            vi.unstubAllGlobals()
        }
    })

    const scaleTextFieldStub = defineComponent({
        inheritAttrs: false,
        props: {
            modelValue: { type: [String, Number], default: '' },
            errorMessages: { type: [String, Array], default: '' },
        },
        emits: ['update:modelValue'],
        computed: {
            errorText(): string {
                return Array.isArray(this.errorMessages) ? this.errorMessages.join(' ') : String(this.errorMessages || '')
            },
        },
        template: '<div class="scale-field-stub"><input v-bind="$attrs" :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" /><div v-if="errorText" class="stub-error" role="alert">{{ errorText }}</div></div>',
    })

    const scaleButtonStub = defineComponent({
        inheritAttrs: false,
        props: {
            disabled: { type: Boolean, default: false },
            type: { type: String, default: 'button' },
        },
        emits: ['click'],
        template: '<button :type="type" v-bind="$attrs" :disabled="disabled" @click="$emit(\'click\', $event)"><slot /></button>',
    })

    function mountScaleEditor(scale: Array<{ property: string, evaluation: number }> = []) {
        const entry = entryFixture({ properties_mode: 'plus_minus', sign_scale: scale, fixed_properties: ['+', '-'] })
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            attachTo: document.body,
            data: () => ({
                areas: [{ id: 10, name: 'Unterstufe' }],
                activeAreaId: 10,
                activeCategory: 'Benotung',
                entries: [entry],
            }),
            global: {
                plugins: [createPinia()],
                stubs: {
                    ItsGridBox: { template: '<div><slot /></div>' },
                    'v-text-field': scaleTextFieldStub,
                    'v-btn': scaleButtonStub,
                    'v-tabs': true, 'v-tab': true, 'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true,
                },
            },
        })
        return { wrapper, entry, vm: wrapper.vm as any }
    }

    function scaleSequence(scale: any): string[] {
        return scale.findAll('.sign-scale-entry').map((item: any) => {
            const anchor = item.find('.sign-scale-mark')
            if (anchor.exists()) return anchor.text()
            const property = item.find('.sign-scale-row-property')
            if (property.exists()) return property.text()
            return (item.find('input[id^="sign-scale-property-"]').element as HTMLInputElement).value
        })
    }

    it('shows saved scale rows as compact text with edit and remove actions, opens one row at a time and confirms back to compact text', async () => {
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({
            data: { data: { ...entryFixture({ properties_mode: 'plus_minus' }), ...payload } },
        }))
        vi.stubGlobal('axios', { put })
        const { wrapper, entry, vm } = mountScaleEditor([
            { property: 'halb', evaluation: 0.5 },
            { property: 'knapp', evaluation: -0.5 },
        ])
        try {
            vm.openEditDialog(entry)
            await vm.$nextTick()
            let scale = wrapper.get('.sign-scale')
            expect(scale.findAll('input')).toHaveLength(0)
            expect(scaleSequence(scale)).toEqual(['+', 'halb', 'knapp', '−'])
            expect(scale.findAll('.sign-scale-row-value').map((value: any) => value.text())).toEqual(['+0,5', '−0,5'])
            expect(scale.text()).toContain('−2 bis +2')
            expect(scale.text()).not.toContain('Zwischenstufe')

            const pencils = scale.findAll('.sign-scale-edit')
            expect(pencils).toHaveLength(2)
            for (const pencil of pencils) {
                expect(pencil.attributes('icon')).toBe('mdi-pencil-outline')
                expect(Number(pencil.attributes('min-height'))).toBeGreaterThanOrEqual(40)
                expect(pencil.attributes('aria-label')).toContain('bearbeiten')
            }
            const actionGroups = scale.findAll('.sign-scale-row-actions')
            expect(actionGroups).toHaveLength(2)
            for (const group of actionGroups) {
                expect(group.element.parentElement?.classList.contains('sign-scale-row--compact')).toBe(true)
                expect(group.findAll('.sign-scale-edit')).toHaveLength(1)
                expect(group.findAll('.sign-scale-remove-compact')).toHaveLength(1)
            }
            const removeButtons = scale.findAll('.sign-scale-remove-compact')
            expect(removeButtons.map((button: any) => button.attributes('aria-label'))).toEqual([
                'Stufe halb entfernen',
                'Stufe knapp entfernen',
            ])
            for (const removeButton of removeButtons) {
                expect(removeButton.attributes('icon')).toBe('mdi-delete-outline')
                expect(removeButton.attributes('color')).toBe('error')
                expect(removeButton.attributes('variant')).toBe('text')
                expect(Number(removeButton.attributes('min-height'))).toBeGreaterThanOrEqual(44)
                expect(Number(removeButton.attributes('min-width'))).toBeGreaterThanOrEqual(44)
                expect(removeButton.attributes('title')).toBe('Stufe entfernen')
            }
            expect(scale.findAll('.sign-scale-anchor')).toHaveLength(2)
            for (const anchor of scale.findAll('.sign-scale-anchor')) {
                expect(anchor.find('.sign-scale-edit').exists()).toBe(false)
                expect(anchor.find('.sign-scale-remove-compact').exists()).toBe(false)
                expect(anchor.find('button').exists()).toBe(false)
                expect(anchor.find('input').exists()).toBe(false)
            }

            await pencils[0].trigger('click')
            await vm.$nextTick()
            scale = wrapper.get('.sign-scale')
            expect(scale.findAll('.sign-scale-row--editing')).toHaveLength(1)
            expect(scale.findAll('input')).toHaveLength(2)
            expect(vm.signScaleEditingId).not.toBeNull()

            const otherPencil = scale.findAll('.sign-scale-edit')[0]
            expect(otherPencil.attributes('disabled')).toBeDefined()
            await otherPencil.trigger('click')
            await vm.$nextTick()
            expect(wrapper.get('.sign-scale').findAll('.sign-scale-row--editing')).toHaveLength(1)

            const otherRemove = scale.findAll('.sign-scale-remove-compact')
            expect(otherRemove).toHaveLength(1)
            expect(otherRemove[0].attributes('disabled')).toBeDefined()
            await otherRemove[0].trigger('click')
            await vm.$nextTick()
            expect(vm.signScaleRows).toHaveLength(2)
            expect(wrapper.get('.sign-scale').findAll('.sign-scale-row--editing')).toHaveLength(1)

            const inputs = scale.findAll('input')
            expect(document.activeElement).toBe(inputs[0].element)
            await inputs[1].setValue('1,5')
            expect(vm.entries[0].sign_scale[0].evaluation).toBe(0.5)

            await wrapper.get('.sign-scale-confirm').trigger('click')
            await vm.$nextTick()
            scale = wrapper.get('.sign-scale')
            expect(vm.signScaleEditingId).toBeNull()
            expect(scale.findAll('input')).toHaveLength(0)
            expect(scale.findAll('.sign-scale-row-value').map((value: any) => value.text())).toEqual(['+1,5', '−0,5'])
            expect(scaleSequence(scale)).toEqual(['halb', '+', 'knapp', '−'])
            expect(vm.entries[0].sign_scale[0].evaluation).toBe(0.5)

            await vm.saveEntry()
            await vm.$nextTick()
            expect(put).toHaveBeenCalledOnce()
            expect(vm.editDialogOpen).toBe(false)

            vm.openEditDialog(vm.entries[0])
            await vm.$nextTick()
            scale = wrapper.get('.sign-scale')
            expect(scale.findAll('input')).toHaveLength(0)
            expect(scale.findAll('.sign-scale-row-value').map((value: any) => value.text())).toEqual(['+1,5', '−0,5'])
            expect(scale.findAll('.sign-scale-edit')).toHaveLength(2)

            // Zero has no sign, Kürzel stays verbatim and the stored draft string is not reformatted by display.
            vm.signScaleRows[0].value = '0'
            await vm.$nextTick()
            const firstRow = wrapper.get('.sign-scale').findAll('.sign-scale-row--compact')[0]
            expect(firstRow.get('.sign-scale-row-value').text()).toBe('0')
            expect(firstRow.get('.sign-scale-row-property').text()).toBe('halb')
            expect(vm.signScaleRows[0].value).toBe('0')
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it.each([
        ['0,5', '+0,5'],
        ['0.5', '+0,5'],
        ['+2', '+2'],
        ['-2', '−2'],
        ['−0,5', '−0,5'],
        ['0', '0'],
        [0, '0'],
    ])('formats compact scale value %s as %s with an explicit sign', (input, expected) => {
        expect((Entries as any).methods.signScaleValueLabel(input)).toBe(expected)
    })

    it('restores values on cancel, drops unconfirmed new rows, removes confirmed rows and keeps focus stable', async () => {
        const { wrapper, entry, vm } = mountScaleEditor([
            { property: 'halb', evaluation: 0.5 },
            { property: 'knapp', evaluation: -0.5 },
        ])
        try {
            vm.openEditDialog(entry)
            await vm.$nextTick()

            await wrapper.get('[aria-label="Stufe halb bearbeiten"]').trigger('click')
            await vm.$nextTick()
            let inputs = wrapper.get('.sign-scale').findAll('input')
            await inputs[0].setValue('anders')
            await inputs[1].setValue('1,25')
            await wrapper.get('.sign-scale-cancel').trigger('click')
            await vm.$nextTick()
            expect(vm.signScaleRows.map((row: any) => [row.property, row.value])).toEqual([['halb', '0,5'], ['knapp', '-0,5']])
            expect(wrapper.get('.sign-scale').findAll('input')).toHaveLength(0)
            expect(document.activeElement?.id).toBe(`sign-scale-edit-${vm.signScaleRows[0].id}`)

            await wrapper.get('#sign-scale-add-button').trigger('click')
            await vm.$nextTick()
            expect(wrapper.get('.sign-scale').findAll('.sign-scale-row--editing')).toHaveLength(1)
            expect(wrapper.get('#sign-scale-add-button').attributes('disabled')).toBeDefined()
            const editingEntry = wrapper.get('.sign-scale-entry--editing')
            const entriesList = wrapper.findAll('.sign-scale-entry')
            expect(entriesList.at(-1).element).toBe(editingEntry.element)

            inputs = editingEntry.findAll('input')
            await inputs[0].setValue('neu')
            await inputs[1].setValue('0,75')
            await wrapper.get('.sign-scale-cancel').trigger('click')
            await vm.$nextTick()
            expect(vm.signScaleRows).toHaveLength(2)
            expect(wrapper.get('.sign-scale').findAll('input')).toHaveLength(0)
            expect(document.activeElement?.id).toBe('sign-scale-add-button')

            await wrapper.get('[aria-label="Stufe knapp bearbeiten"]').trigger('click')
            await vm.$nextTick()
            await wrapper.get('.sign-scale-remove').trigger('click')
            await vm.$nextTick()
            expect(vm.signScaleRows.map((row: any) => row.property)).toEqual(['halb'])
            expect(wrapper.get('.sign-scale').findAll('input')).toHaveLength(0)
            expect(scaleSequence(wrapper.get('.sign-scale'))).toEqual(['+', 'halb', '−'])
        } finally {
            wrapper.unmount()
        }
    })

    it('removes custom compact scale rows directly without opening the editor, keeps anchors and saves only via dialog save', async () => {
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({
            data: { data: { ...entryFixture({ properties_mode: 'plus_minus' }), ...payload } },
        }))
        vi.stubGlobal('axios', { put })
        const { wrapper, entry, vm } = mountScaleEditor([
            { property: 'stark', evaluation: 0.8 },
            { property: 'halb', evaluation: 0.3 },
            { property: 'knapp', evaluation: -0.4 },
        ])
        try {
            vm.openEditDialog(entry)
            await vm.$nextTick()
            expect(scaleSequence(wrapper.get('.sign-scale'))).toEqual(['+', 'stark', 'halb', 'knapp', '−'])

            vm.isSaving = true
            await vm.$nextTick()
            const removeWhileSaving = wrapper.get('[aria-label="Stufe halb entfernen"]')
            expect(removeWhileSaving.attributes('disabled')).toBeDefined()
            await removeWhileSaving.trigger('click')
            expect(vm.signScaleRows).toHaveLength(3)
            vm.isSaving = false
            await vm.$nextTick()

            await wrapper.get('[aria-label="Stufe halb entfernen"]').trigger('click')
            await vm.$nextTick()
            expect(vm.signScaleEditingId).toBeNull()
            expect(wrapper.get('.sign-scale').findAll('input')).toHaveLength(0)
            expect(scaleSequence(wrapper.get('.sign-scale'))).toEqual(['+', 'stark', 'knapp', '−'])
            expect(document.activeElement?.getAttribute('aria-label')).toBe('Stufe knapp bearbeiten')
            expect(put).not.toHaveBeenCalled()
            expect(entry.sign_scale).toHaveLength(3)

            const cancelDialogButton = wrapper.findAll('.entry-dialog button').find((button) => button.text() === 'Abbrechen')
            expect(cancelDialogButton).toBeTruthy()
            await cancelDialogButton!.trigger('click')
            await vm.$nextTick()
            expect(vm.editDialogOpen).toBe(false)
            expect(entry.sign_scale.map((level: any) => level.property)).toEqual(['stark', 'halb', 'knapp'])

            vm.openEditDialog(entry)
            await vm.$nextTick()
            expect(scaleSequence(wrapper.get('.sign-scale'))).toEqual(['+', 'stark', 'halb', 'knapp', '−'])

            await wrapper.get('[aria-label="Stufe knapp entfernen"]').trigger('click')
            await vm.$nextTick()
            expect(scaleSequence(wrapper.get('.sign-scale'))).toEqual(['+', 'stark', 'halb', '−'])
            expect(document.activeElement?.getAttribute('aria-label')).toBe('Stufe halb bearbeiten')

            await wrapper.get('[aria-label="Stufe stark entfernen"]').trigger('click')
            await vm.$nextTick()
            await wrapper.get('[aria-label="Stufe halb entfernen"]').trigger('click')
            await vm.$nextTick()
            expect(scaleSequence(wrapper.get('.sign-scale'))).toEqual(['+', '−'])
            expect(wrapper.get('.sign-scale').findAll('.sign-scale-remove-compact')).toHaveLength(0)
            expect(wrapper.get('.sign-scale').findAll('.sign-scale-anchor')).toHaveLength(2)
            expect(document.activeElement?.id).toBe('sign-scale-add-button')
            expect(put).not.toHaveBeenCalled()

            await wrapper.get('#sign-scale-add-button').trigger('click')
            await vm.$nextTick()
            const inputs = wrapper.get('.sign-scale').findAll('input')
            await inputs[0].setValue('neu')
            await inputs[1].setValue('0,75')
            await wrapper.get('.sign-scale-confirm').trigger('click')
            await vm.$nextTick()
            expect(scaleSequence(wrapper.get('.sign-scale'))).toEqual(['+', 'neu', '−'])

            await vm.saveEntry()
            await vm.$nextTick()
            expect(put).toHaveBeenCalledOnce()
            expect(put).toHaveBeenCalledWith('/api/admin/teaching/entry_definitions/1', expect.objectContaining({
                properties_mode: 'plus_minus',
                sign_scale: [{ property: 'neu', evaluation: 0.75 }],
            }))
            expect(vm.editDialogOpen).toBe(false)
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('sorts confirmed rows by numeric value around fixed anchors and keeps editing rows position stable', async () => {
        const { wrapper, entry, vm } = mountScaleEditor([
            { property: 'halb', evaluation: 0.5 },
            { property: 'knapp', evaluation: -0.5 },
        ])
        try {
            vm.openEditDialog(entry)
            await vm.$nextTick()
            expect(scaleSequence(wrapper.get('.sign-scale'))).toEqual(['+', 'halb', 'knapp', '−'])

            await wrapper.get('#sign-scale-add-button').trigger('click')
            await vm.$nextTick()
            let inputs = wrapper.get('.sign-scale').findAll('input')
            await inputs[0].setValue('2+')
            await inputs[1].setValue('2')
            expect(scaleSequence(wrapper.get('.sign-scale')).at(-1)).toBe('2+')

            await wrapper.get('.sign-scale-confirm').trigger('click')
            await vm.$nextTick()
            expect(scaleSequence(wrapper.get('.sign-scale'))).toEqual(['2+', '+', 'halb', 'knapp', '−'])

            await wrapper.get('#sign-scale-add-button').trigger('click')
            await vm.$nextTick()
            inputs = wrapper.get('.sign-scale').findAll('input')
            await inputs[0].setValue('--')
            await inputs[1].setValue('-2')
            await wrapper.get('.sign-scale-confirm').trigger('click')
            await vm.$nextTick()
            expect(scaleSequence(wrapper.get('.sign-scale'))).toEqual(['2+', '+', 'halb', 'knapp', '−', '--'])

            await wrapper.get('[aria-label="Stufe halb bearbeiten"]').trigger('click')
            await vm.$nextTick()
            await wrapper.get('.sign-scale').get('input[id^="sign-scale-value-"]').setValue('1,8')
            expect(scaleSequence(wrapper.get('.sign-scale'))).toEqual(['2+', '+', 'halb', 'knapp', '−', '--'])

            await wrapper.get('.sign-scale-confirm').trigger('click')
            await vm.$nextTick()
            expect(scaleSequence(wrapper.get('.sign-scale'))).toEqual(['2+', 'halb', '+', 'knapp', '−', '--'])
            expect(vm.signScaleRows.map((row: any) => row.property)).toEqual(['halb', 'knapp', '2+', '--'])
        } finally {
            wrapper.unmount()
        }
    })

    it('maps server field errors by payload index onto collapsed or active rows and saves valid active input', async () => {
        const put = vi.fn()
        vi.stubGlobal('axios', { put })
        const { wrapper, entry, vm } = mountScaleEditor([
            { property: 'a', evaluation: 0.5 },
            { property: 'b', evaluation: 0.2 },
        ])
        try {
            put.mockRejectedValueOnce({ response: { status: 422, data: { errors: {
                'sign_scale.1.evaluation': ['Serverwert für b abgelehnt'],
            } } } })
            vm.openEditDialog(entry)
            await vm.$nextTick()

            await wrapper.get('[aria-label="Stufe b bearbeiten"]').trigger('click')
            await vm.$nextTick()
            const valueInput = wrapper.get('#sign-scale-value-2')
            await valueInput.setValue('1,75')
            expect(vm.canSaveEntry).toBe(true)
            const submitButton = wrapper.get('.entry-dialog button[type="submit"]')
            expect(submitButton.attributes('disabled')).toBeUndefined()

            await vm.saveEntry()
            await vm.$nextTick()
            expect(put).toHaveBeenCalledTimes(1)
            const sentScale = put.mock.calls[0][1].sign_scale
            expect(sentScale).toEqual([
                { property: 'a', evaluation: 0.5 },
                { property: 'b', evaluation: 1.75 },
            ])
            expect(wrapper.get('.sign-scale-row--editing').text()).toContain('Serverwert für b abgelehnt')

            // Cancel restores 0,2 and clears its stale server error; a later failed save surfaces it on collapsed rows.
            await wrapper.get('.sign-scale-cancel').trigger('click')
            await vm.$nextTick()
            expect(scaleSequence(wrapper.get('.sign-scale'))).toEqual(['+', 'a', 'b', '−'])
            expect(wrapper.get('.sign-scale').text()).not.toContain('Serverwert für b abgelehnt')

            put.mockRejectedValueOnce({ response: { status: 422, data: { errors: {
                'sign_scale.1.evaluation': ['Serverwert für b abgelehnt'],
            } } } })
            await vm.saveEntry()
            await vm.$nextTick()
            let rowsByProperty = Object.fromEntries(wrapper.get('.sign-scale').findAll('.sign-scale-row--compact').map((row: any) => [row.get('.sign-scale-row-property').text(), row]))
            expect(rowsByProperty.b.text()).toContain('Serverwert für b abgelehnt')
            expect(rowsByProperty.a.text()).not.toContain('Serverwert für b abgelehnt')

            // Diverge display order from payload order and verify lookup still uses payload index.
            vm.signScaleRows[0].value = '0,5'
            vm.signScaleRows[1].value = '1,75'
            vm.formErrors = { 'sign_scale.1.evaluation': ['Serverfehler nur für Index 1'] }
            await vm.$nextTick()
            expect(scaleSequence(wrapper.get('.sign-scale'))).toEqual(['b', '+', 'a', '−'])
            rowsByProperty = Object.fromEntries(wrapper.get('.sign-scale').findAll('.sign-scale-row--compact').map((row: any) => [row.get('.sign-scale-row-property').text(), row]))
            expect(rowsByProperty.b.text()).toContain('Serverfehler nur für Index 1')
            expect(rowsByProperty.a.text()).not.toContain('Serverfehler nur für Index 1')

            // Invalid active input blocks dialog save and confirm.
            put.mockClear()
            await wrapper.get('[aria-label="Stufe a bearbeiten"]').trigger('click')
            await vm.$nextTick()
            const aId = vm.signScaleRows[0].id
            await wrapper.get(`#sign-scale-value-${aId}`).setValue('2,5')
            await vm.$nextTick()
            expect(vm.canSaveEntry).toBe(false)
            expect(wrapper.get('.entry-dialog button[type="submit"]').attributes('disabled')).toBeDefined()
            expect(wrapper.get('.sign-scale-confirm').attributes('disabled')).toBeDefined()
            expect(wrapper.get('.sign-scale').text()).toContain('−2 bis +2')
            await vm.saveEntry()
            expect(put).not.toHaveBeenCalled()
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('rejects + and − labels dynamically in the open row while allowing ++ with 1,5 and arbitrary labels', async () => {
        const { wrapper, entry, vm } = mountScaleEditor([{ property: 'halb', evaluation: 0.5 }])
        try {
            vm.openEditDialog(entry)
            await vm.$nextTick()
            await wrapper.get('#sign-scale-add-button').trigger('click')
            await vm.$nextTick()

            const propertyInput = wrapper.get('.sign-scale').find('input[id^="sign-scale-property-"]')
            const valueInput = wrapper.get('.sign-scale').find('input[id^="sign-scale-value-"]')
            for (const reserved of ['+', '-', '−', 'NA', 'F']) {
                await propertyInput.setValue(reserved)
                await valueInput.setValue('1')
                await vm.$nextTick()
                expect(vm.signScaleErrors.at(-1).property).toBeTruthy()
                expect(wrapper.get('.sign-scale-confirm').attributes('disabled')).toBeDefined()
            }

            await propertyInput.setValue('++')
            await valueInput.setValue('1,5')
            await vm.$nextTick()
            expect(vm.signScaleErrors.at(-1)).toEqual({ property: '', value: '' })
            expect(wrapper.get('.sign-scale-confirm').attributes('disabled')).toBeUndefined()
            await wrapper.get('.sign-scale-confirm').trigger('click')
            await vm.$nextTick()
            expect(scaleSequence(wrapper.get('.sign-scale'))).toEqual(['++', '+', 'halb', '−'])
        } finally {
            wrapper.unmount()
        }
    })

    it('moves focus between compact pencils with arrow keys without losing focus in text inputs', async () => {
        const { wrapper, entry, vm } = mountScaleEditor([
            { property: 'eins', evaluation: 0.8 },
            { property: 'zwei', evaluation: 0.4 },
        ])
        try {
            vm.openEditDialog(entry)
            await vm.$nextTick()
            const firstPencil = wrapper.get('[aria-label="Stufe eins bearbeiten"]')
            ;(firstPencil.element as HTMLButtonElement).focus()
            await firstPencil.trigger('keydown', { key: 'ArrowDown' })
            expect(document.activeElement?.getAttribute('aria-label')).toBe('Stufe zwei bearbeiten')
            await wrapper.get('[aria-label="Stufe zwei bearbeiten"]').trigger('keydown', { key: 'ArrowUp' })
            expect(document.activeElement?.getAttribute('aria-label')).toBe('Stufe eins bearbeiten')

            await firstPencil.trigger('click')
            await vm.$nextTick()
            const kuerzelInput = wrapper.get('#sign-scale-property-' + vm.signScaleEditingId)
            ;(kuerzelInput.element as HTMLInputElement).focus()
            await kuerzelInput.trigger('keydown', { key: 'ArrowRight' })
            await kuerzelInput.trigger('keydown', { key: 'ArrowLeft' })
            expect(document.activeElement).toBe(kuerzelInput.element)

            await wrapper.get('.sign-scale-row--editing').trigger('keydown', { key: 'Escape' })
            await vm.$nextTick()
            expect(vm.signScaleEditingId).toBeNull()
            expect(document.activeElement?.getAttribute('aria-label')).toBe('Stufe eins bearbeiten')
        } finally {
            wrapper.unmount()
        }
    })

    it('blocks the delete action only for used performance types and keeps it blocked after calculation edits', async () => {
        const used = entryFixture({ is_in_use: true, enabled_special_properties: ['NA', 'VL', 'F'] })
        const unused = entryFixture({ id: 2, short_name: 'T', name: 'Test', is_in_use: false })
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({ areas: [{ id: 10, name: 'Unterstufe' }], activeAreaId: 10, entries: [used, unused] }),
            global: { plugins: [createPinia()], stubs: { ItsGridBox: { template: '<div><slot /></div>' },
                'v-tabs': true, 'v-tab': true, 'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })

        try {
            const vm = wrapper.vm as any
            expect(wrapper.get('[aria-label="Mitarbeit löschen"]').attributes('disabled')).toBe('true')
            expect(wrapper.get('[aria-label="Mitarbeit bearbeiten"]').attributes('disabled')).toBe('false')
            expect(wrapper.get('[aria-label="Test löschen"]').attributes('disabled')).toBe('false')
            expect(wrapper.get('.entry-row').text()).not.toContain('Zusatzoptionen')
            await wrapper.get('[aria-label="Mitarbeit löschen"]').trigger('click')
            expect(vm.deleteDialogOpen).toBe(false)

            const { is_in_use: _status, ...savedCalculation } = used
            vm.replaceGradingEntry(savedCalculation)
            await vm.$nextTick()
            expect(wrapper.get('[aria-label="Mitarbeit löschen"]').attributes('disabled')).toBe('true')

            await wrapper.get('[aria-label="Test löschen"]').trigger('click')
            expect(vm.deleteDialogOpen).toBe(true)
        } finally {
            wrapper.unmount()
        }
    })

    it('shows the color separately and lists custom values but not the standard notes', () => {
        const standard = entryFixture({
            name: 'Standardbeurteilung', fixed_properties: ['1', '2', '3', '4', '5'],
            has_table_marking: true, table_marking_color: 'blue',
        })
        const custom = entryFixture({ id: 2, short_name: 'T', name: 'Test', fixed_properties: ['Erledigt', 'Offen', 'NA'] })
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({ areas: [{ id: 10, name: 'Unterstufe' }], activeAreaId: 10, entries: [standard, custom] }),
            global: { plugins: [createPinia()], stubs: { ItsGridBox: { template: '<div><slot /></div>' },
                'v-tabs': true, 'v-tab': true, 'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })

        try {
            const [standardRow, customRow] = wrapper.findAll('.entry-row')
            expect(standardRow.get('.entry-properties').text()).toContain('Standardnoten')
            expect(standardRow.get('.entry-properties').text()).not.toContain('Werte')
            expect(standardRow.find('.entry-title [aria-label="Farbmarkierung: Blau"]').exists()).toBe(false)
            expect(standardRow.get('.entry-color [aria-label="Farbmarkierung: Blau"]').exists()).toBe(true)
            expect(customRow.get('.entry-properties').text()).toContain('Erledigt')
            expect(customRow.get('.entry-properties').text()).not.toContain('NA')
        } finally {
            wrapper.unmount()
        }
    })

    it('refreshes the usage state if an entry became used after opening the delete dialog', async () => {
        const entry = entryFixture({ is_in_use: false })
        const error = { response: { status: 409 } }
        const remove = vi.fn().mockRejectedValue(error)
        const methods = (Entries as any).methods
        const context = {
            entryPendingDeletion: entry,
            deleteDialogOpen: true,
            deleteEntryId: entry.id,
            entries: [entry],
            isDeleting: false,
            closeDeleteDialog: methods.closeDeleteDialog,
            loadData: vi.fn(),
            notifyError: vi.fn(),
        }

        vi.stubGlobal('axios', { delete: remove })
        try {
            await methods.confirmDelete.call(context)
            expect(remove).toHaveBeenCalledWith(`/api/admin/teaching/entry_definitions/${entry.id}`)
            expect(context.entries).toEqual([entry])
            expect(context.notifyError).toHaveBeenCalledWith(error)
            expect(context.deleteDialogOpen).toBe(false)
            expect(context.loadData).toHaveBeenCalledOnce()
        } finally {
            vi.unstubAllGlobals()
        }
    })

    it('hides the calculation category and redirects its direct link while calculations are disabled', () => {
        setActivePinia(createPinia())
        const store = useTeachingStore()
        store.settings = { teaching_calculations_enabled: false } as any
        const categoryOptions = (Entries as any).computed.categoryOptions.call({ calculationsEnabled: (Entries as any).computed.calculationsEnabled() })
        expect(categoryOptions).toEqual(['Benotung', 'Verhalten', 'Weitere'])

        const methods = (Entries as any).methods
        const replace = vi.fn().mockResolvedValue(undefined)
        const context: any = {
            activeCategory: 'Berechnung', categoryOptions,
            $route: { query: { panel: 'entries', entry_category: 'Berechnung' } },
            $router: { replace },
            normalizeCategoryQuery: methods.normalizeCategoryQuery,
            isEntriesPanelActive: methods.isEntriesPanelActive,
            syncCategoryQuery: methods.syncCategoryQuery,
        }
        methods.restoreCategoryFromRoute.call(context)
        expect(context.activeCategory).toBe('Benotung')
        expect(replace).toHaveBeenCalledWith({ query: { panel: 'entries', entry_category: 'Benotung' } })
        store.settings = { teaching_calculations_enabled: true } as any
        expect((Entries as any).computed.categoryOptions.call({ calculationsEnabled: (Entries as any).computed.calculationsEnabled() })).toContain('Berechnung')
    })

    const overviewMountOptions = (replace: ReturnType<typeof vi.fn>, initialCategory = 'Benotung') => ({
        global: {
            mocks: { $route: { query: { panel: 'entries', entry_category: initialCategory } }, $router: { replace } },
            stubs: {
                ItsGridBox: { template: '<div><slot /></div>' },
                'v-tabs': { template: '<div><slot /></div>' },
                'v-tab': { template: '<button type="button" role="tab"><slot /></button>' },
                'v-btn': { template: '<button type="button"><slot /></button>' },
                'v-alert': { template: '<div role="alert"><slot /></div>' },
                'v-dialog': defineComponent({
                    props: { modelValue: { type: Boolean, default: false } },
                    template: '<div v-if="modelValue" class="dialog-stub" role="dialog"><slot /></div>',
                }),
                'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true,
            },
        },
    })

    const openDialog = (wrapper: any) => wrapper.get('.dialog-stub')
    const buttonWithText = (scope: any, text: string) => {
        const button = scope.findAll('button').find((candidate: any) => candidate.text() === text)
        expect(button, `Expected button "${text}"`).toBeTruthy()
        return button
    }
    const contributorButtonByName = (scope: any, name: string) => {
        const button = scope.findAll('button.grading-overall-contributor')
            .find((candidate: any) => candidate.get('.grading-overall-contributor-name').text() === name)
        expect(button, `Expected contributor button "${name}"`).toBeTruthy()
        return button
    }
    const targetCardSection = (dialog: any) => dialog.get('section[aria-labelledby="partial-note-target-title"]')
    const targetCardButtons = (dialog: any) => targetCardSection(dialog).findAll('button.partial-note-target-option')
    const targetCardByName = (dialog: any, name: string) => {
        const button = targetCardButtons(dialog)
            .find((candidate: any) => candidate.get('.grading-group-option-name').text() === name)
        expect(button, `Expected target card "${name}"`).toBeTruthy()
        return button
    }
    const adjustmentSection = (dialog: any) => dialog.find('section[aria-labelledby="partial-note-adjustment-title"]')
    const adjustmentMethodCard = (dialog: any) => {
        const section = adjustmentSection(dialog)
        expect(section.exists(), 'Expected adjustment section').toBe(true)
        const cards = section.findAll('button.partial-note-adjustment-option')
        expect(cards).toHaveLength(1)
        return cards[0]
    }
    const adjustmentPercentInput = (dialog: any) => dialog.find<HTMLInputElement>('input[aria-label="Prozentpunkte pro Saldopunkt"]')
    const adjustmentPercentPencil = (dialog: any) => adjustmentSection(dialog).find('button[aria-label="Prozentpunkte bearbeiten"]')
    const adjustmentPercentValue = (dialog: any) => adjustmentSection(dialog).find('.partial-note-adjustment-value')
    const expectDraftWeightLabel = (button: any, weightText: string | null) => {
        expect(button.find('.grading-overall-contributor-role-weight').exists()).toBe(false)
        expect(button.text()).not.toContain('Gewicht')
        const row = button.element.closest('.grading-overall-weighted-row') as HTMLElement | null
        if (weightText === null) {
            expect(row).toBeNull()
            return
        }
        expect(row).not.toBeNull()
        const weightButton = row!.querySelector('button.grading-overall-weight-button')
        expect(weightButton).not.toBeNull()
        expect(weightButton!.textContent?.trim()).toBe(weightText)
        expect(button.element.contains(weightButton)).toBe(false)
        expect(weightButton!.getAttribute('aria-label')).toContain(button.get('.grading-overall-contributor-name').text())
        const connector = row!.querySelector('.grading-overall-weight-connector')
        expect(connector).not.toBeNull()
        expect(connector!.getAttribute('aria-hidden')).toBe('true')
    }
    const rowControl = (scope: any, name: string, selector: string) => {
        const item = contributorButtonByName(scope, name).element.closest('li') as HTMLElement
        const matches = scope.findAll(selector).filter((candidate: any) => candidate.element.closest('li') === item)
        expect(matches, `Expected "${selector}" in row "${name}"`).toHaveLength(1)
        return matches[0]
    }
    const groupOptionByName = (dialog: any, name: string) => {
        const row = dialog.findAll('button.grading-group-option')
            .find((candidate: any) => candidate.get('.grading-group-option-name').text() === name)
        expect(row, `Expected Baustein row "${name}"`).toBeTruthy()
        return row
    }
    const groupOptionNames = (dialog: any) =>
        dialog.findAll('button.grading-group-option .grading-group-option-name').map((node: any) => node.text())

    function overviewActionFixture() {
        return {
            areas: [{
                id: 10,
                name: 'Unterstufe',
                grading_part_groups: [
                    { id: 'g-main', name: 'Gesamtnote', parent_group_id: null, part_ids: [] },
                    { id: 'g-basis', name: 'Basisnote', parent_group_id: 'g-main', part_ids: [20, 21] },
                    { id: 'g-sub', name: 'Vertiefung', parent_group_id: 'g-basis', part_ids: [22] },
                ],
            }],
            gradingParts: [
                { id: 20, teaching_entry_area_id: 10, name: 'Leistungsfeststellungen', points_assessment_mode: 'individual', allowed_entry_types: 'all', weight: 1 },
                { id: 21, teaching_entry_area_id: 10, name: 'Mitarbeit', points_assessment_mode: 'individual', allowed_entry_types: 'all', weight: 1 },
                { id: 22, teaching_entry_area_id: 10, name: 'Bonusaufgaben', points_assessment_mode: 'individual', allowed_entry_types: 'all', weight: 1 },
                { id: 23, teaching_entry_area_id: 10, name: 'Schularbeiten', points_assessment_mode: 'individual', allowed_entry_types: 'all', weight: 1 },
            ],
            entries: [
                entryFixture({ id: 101, name: 'Kurztest', teaching_entry_grading_part_id: 20 }),
                entryFixture({ id: 102, name: 'Praktischer Auftrag', teaching_entry_grading_part_id: 20 }),
                entryFixture({ id: 103, name: 'Mündliche Mitarbeit', teaching_entry_grading_part_id: 21 }),
                entryFixture({ id: 104, name: 'Schularbeit', teaching_entry_grading_part_id: 23 }),
                entryFixture({ id: 105, name: 'Projektpräsentation', teaching_entry_grading_part_id: null }),
                entryFixture({ id: 106, name: 'Verhaltensnotiz', category: 'Verhalten', teaching_entry_grading_part_id: null }),
            ],
        }
    }

    it('shows Berechnung neu next to Berechnung with overview actions while keeping query, old tab and CRUD checks', async () => {
        setActivePinia(createPinia())
        const replace = vi.fn().mockResolvedValue(undefined)
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({ areas: [{ id: 10, name: 'Unterstufe' }], activeAreaId: 10 }),
            ...overviewMountOptions(replace),
        })

        try {
            expect(wrapper.findAll('[role="tab"]').map((tab) => tab.text())).toEqual([
                'Leistungsarten', 'Berechnung', 'Berechnung neu', 'Simulation', 'Verhalten', 'Weitere',
            ])
            expect(wrapper.get('[role="alert"]').text()).toContain('Benotung')

            await wrapper.setData({ activeCategory: 'Berechnung neu' })

            expect(replace).toHaveBeenLastCalledWith({ query: { panel: 'entries', entry_category: 'Berechnung neu' } })
            expect(wrapper.find('[role="alert"]').exists()).toBe(false)
            expect(wrapper.findAll('button').map((button) => button.text())).not.toContain('Eintrag')
            expect(wrapper.findAll('button').map((button) => button.text())).not.toContain('Übernehmen')
            expect(wrapper.find('[aria-label="Semester-Einstellungen"]').exists()).toBe(false)

            const overview = wrapper.get('.grading-overview')
            expect(overview.get('#grading-overview-title').text()).toBe('Berechnung')
            expect(overview.text()).not.toContain('Leistungsarten können direkt zählen. Gruppen sind optional.')
            expect(overview.find('.grading-overview-empty').exists()).toBe(false)
            expect(overview.get('.grading-overall-copy p').text()).toBe('Noch keine Leistungsarten ausgewählt.')
            const available = overview.get('.grading-available-panel')
            expect(available.get('#grading-available-title').text()).toBe('Verfügbare Leistungsarten')
            expect(available.get('.grading-available-hint').text()).toBe('Noch keiner neuen Teilnote zugeordnet.')
            expect(available.get('.grading-available-empty').text()).toBe('Für diesen Bereich gibt es noch keine Leistungsarten.')
            expect(available.find('button').exists()).toBe(false)
            expect(overview.find('input, select, textarea').exists()).toBe(false)
            expect(overview.findAll('button').map((button) => button.text())).not.toContain('Gruppe anlegen')
            expect(overview.get('.grading-overall').find('button').exists()).toBe(false)
            expect(overview.findAll('button').map((button) => button.text())).not.toContain('Gruppen bündeln')
            expect(overview.findAll('button').map((button) => button.text())).not.toContain('Gruppe bilden')

            await wrapper.setData({ activeCategory: 'Berechnung' })
            expect(wrapper.find('[aria-label="Semester-Einstellungen"]').exists()).toBe(true)
            expect(wrapper.find('.grading-overview').exists()).toBe(false)
            expect(replace).toHaveBeenLastCalledWith({ query: { panel: 'entries', entry_category: 'Berechnung' } })

            // $route.query mock stays on entry_category=Benotung, so returning to Benotung needs no replace.
            await wrapper.setData({ activeCategory: 'Benotung' })
            expect(wrapper.get('[role="alert"]').text()).toContain('Benotung')
            expect(wrapper.findAll('button').map((button) => button.text())).toContain('Eintrag')
            expect(replace).toHaveBeenCalledTimes(2)
        } finally {
            wrapper.unmount()
        }
    })

    it('restores the Simulation menu from entry_category without rendering calculation setup', async () => {
        setActivePinia(createPinia())
        const replace = vi.fn().mockResolvedValue(undefined)
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({ areas: [{ id: 10, name: 'Unterstufe' }], activeAreaId: 10 }),
            ...overviewMountOptions(replace, 'Simulation'),
        })

        try {
            ;(wrapper.vm as any).restoreCategoryFromRoute()
            await wrapper.vm.$nextTick()
            expect(replace).not.toHaveBeenCalled()
            expect(wrapper.find('course-grading-simulation-stub').exists()).toBe(true)
            expect(wrapper.find('.grading-overview-layout').exists()).toBe(false)
            expect(wrapper.find('.bereich-neu-btn').exists()).toBe(false)
            expect(wrapper.find('.entry-row').exists()).toBe(false)
        } finally {
            wrapper.unmount()
        }
    })

    it('derives the group LF type automatically from entries, locks mismatches and saves only structure', async () => {
        setActivePinia(createPinia())
        const longNeutralName = 'Projektabgabe mit ausführlicher schriftlicher Begründung und Reflexion'
        const area = {
            id: 10,
            name: 'Unterstufe',
            grading_part_groups: [
                { id: 'g-target', name: 'LF-Punkte', parent_group_id: null, part_ids: [20], lf_type: 'grades' },
                { id: 'g-sub', name: 'Unterpunkte', parent_group_id: null, part_ids: [26], lf_type: 'grades' },
                { id: 'g-mixed-sub', name: 'Gemischte Untergruppe', parent_group_id: null, part_ids: [27, 28] },
            ],
        }
        const gradingParts = [
            { id: 20, teaching_entry_area_id: 10, name: 'Kurzauftrag', points_assessment_mode: 'sum_percent', weight: 1 },
            { id: 21, teaching_entry_area_id: 10, name: 'Vertiefungsauftrag', points_assessment_mode: 'individual', weight: 1 },
            { id: 22, teaching_entry_area_id: 10, name: 'Mündliche Prüfung', points_assessment_mode: 'grade_each', weight: 1 },
            { id: 23, teaching_entry_area_id: 10, name: 'Mitarbeit', points_assessment_mode: 'individual', weight: 1 },
            { id: 24, teaching_entry_area_id: 10, name: longNeutralName, points_assessment_mode: 'individual', weight: 1 },
            { id: 26, teaching_entry_area_id: 10, name: 'Teilaufgabe Punkte', points_assessment_mode: 'sum_percent', weight: 1 },
            { id: 27, teaching_entry_area_id: 10, name: 'Mischteil Punkte', points_assessment_mode: 'sum_percent', weight: 1 },
            { id: 28, teaching_entry_area_id: 10, name: 'Mischteil Noten', points_assessment_mode: 'grade_each', weight: 1 },
        ]
        const points = { properties_mode: 'points', fixed_properties: [] }
        const grades = { properties_mode: 'grades', fixed_properties: ['1', '2', '3', '4', '5'] }
        const entries = [
            entryFixture({ id: 101, name: 'Kurzauftrag 1', teaching_entry_grading_part_id: 20, ...points }),
            entryFixture({ id: 102, name: 'Vertiefung 1', teaching_entry_grading_part_id: 21, ...points }),
            entryFixture({ id: 103, name: 'Prüfung 1', teaching_entry_grading_part_id: 22, ...grades }),
            entryFixture({ id: 104, name: 'Mitarbeit Plus', teaching_entry_grading_part_id: 23, properties_mode: 'plus_minus', fixed_properties: ['+', '-'] }),
            entryFixture({ id: 105, name: 'Teilaufgabe 1', teaching_entry_grading_part_id: 26, ...points }),
            entryFixture({ id: 106, name: 'Misch Punkte', teaching_entry_grading_part_id: 27, ...points }),
            entryFixture({ id: 107, name: 'Misch Noten', teaching_entry_grading_part_id: 28, ...grades }),
        ]
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({
            data: {
                data: {
                    ...area,
                    ...payload,
                    grading_part_groups: payload.grading_part_groups.map((group) => ({ ...group, lf_type: 'grades' })),
                },
            },
        }))
        vi.stubGlobal('axios', { put })
        const replace = vi.fn().mockResolvedValue(undefined)
        const options = overviewMountOptions(replace, 'Berechnung')
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            attachTo: document.body,
            data: () => ({
                areas: [area],
                gradingParts,
                entries,
                activeAreaId: 10,
                activeCategory: 'Berechnung',
            }),
            ...options,
        })

        try {
            const vm = wrapper.vm as any
            const overview = () => legacySemesternote(wrapper)

            // Stored manual lf_type is ignored; groups derive from their own and descendant entries.
            expect(vm.gradingGroupLfTypeLabel(vm.gradingGroupDerivedType(vm.gradingGroups[0]))).toBe('Punkte')
            expect(vm.gradingGroupLfTypeLabel(vm.gradingGroupDerivedType(vm.gradingGroups[1]))).toBe('Punkte')

            // Create dialog: no manual LF-Typ select and no checkboxes, neutral LF-Typ pill and live hint.
            await buttonWithText(overview(), 'Gruppe bilden').trigger('click')
            let dialog = openDialog(wrapper)
            expect(dialog.text()).toContain('Gruppe bilden')
            expect(dialog.find('select').exists()).toBe(false)
            expect(dialog.findAll('input[type="checkbox"]')).toHaveLength(0)
            expect(dialog.find('[label="LF-Typ"]').exists()).toBe(false)
            expect(dialog.find('[label="Gruppenname"]').attributes('variant')).toBe('outlined')
            expect(dialog.get('.grading-group-lf-type-value').text()).toBe('Nicht festgelegt')
            expect(dialog.get('[aria-live="polite"]').text()).toBe('Die erste Leistungsart legt den LF-Typ fest.')
            expect(dialog.get('.grading-group-items-heading').text()).toContain('Bausteine')
            expect(dialog.get('.grading-group-items-heading').text()).toContain('0 ausgewählt')

            // Even with an empty or neutral-only selection, an inherently mixed Baustein cannot be newly added.
            expect(groupOptionNames(dialog)).not.toContain('Gemischte Untergruppe')
            vm.toggleGradingGroupItem(vm.gradingGroupDialogItems.find((item) => item.group_id === 'g-mixed-sub'), true)
            expect(vm.gradingGroupForm.child_group_ids).toEqual([])
            expect(vm.gradingGroupFormLfType).toBe(null)

            const createRow = groupOptionByName(dialog, 'Vertiefungsauftrag')
            expect(createRow.element.tagName).toBe('BUTTON')
            expect(createRow.attributes('type')).toBe('button')
            expect(createRow.attributes('aria-pressed')).toBe('false')
            expect(createRow.get('.grading-group-option-icon').attributes('icon')).toBe('mdi-plus')
            ;(createRow.element as HTMLButtonElement).focus()
            await createRow.trigger('click')
            await vm.$nextTick()
            expect(document.activeElement).toBe(createRow.element)
            dialog = openDialog(wrapper)
            expect(createRow.attributes('aria-pressed')).toBe('true')
            expect(createRow.get('.grading-group-option-icon').attributes('icon')).toBe('mdi-check')
            expect(groupOptionByName(dialog, 'Vertiefungsauftrag').attributes('aria-pressed')).toBe('true')

            expect(groupOptionNames(dialog)).not.toContain('Mündliche Prüfung')
            expect(dialog.get('.grading-group-lf-type-value').text()).toBe('Punkte')
            expect(dialog.get('[aria-live="polite"]').text()).toBe('Nur Punktetypen können hinzugefügt werden.')
            expect(dialog.get('.grading-group-items-heading').text()).toContain('1 ausgewählt')
            expect(groupOptionByName(dialog, longNeutralName).get('.grading-group-option-type').text()).toBe('Ohne Leistungsart')

            await buttonWithText(dialog, 'Abbrechen').trigger('click')
            expect(vm.gradingGroupDialogOpen).toBe(false)
            expect(put).not.toHaveBeenCalled()

            // Edit dialog locks to Punkte, rejects manipulated handler calls, resets on full typed deselection.
            await buttonWithText(legacyGroupHeaderByName(overview(), 'LF-Punkte'), 'Gruppe bearbeiten').trigger('click')
            dialog = openDialog(wrapper)
            expect(dialog.text()).toContain('Gruppe bearbeiten')
            expect(dialog.get('[aria-live="polite"]').text()).toBe('Nur Punktetypen können hinzugefügt werden.')
            expect(groupOptionByName(dialog, 'Kurzauftrag').attributes('aria-pressed')).toBe('true')
            expect(groupOptionByName(dialog, 'Kurzauftrag').get('.grading-group-option-icon').attributes('icon')).toBe('mdi-check')
            expect(groupOptionByName(dialog, 'Unterpunkte').get('.grading-group-option-type').text()).toBe('Punkte')

            const orderBefore = groupOptionNames(dialog)
            expect(orderBefore).toEqual(expect.arrayContaining(['Kurzauftrag', 'Unterpunkte', 'Vertiefungsauftrag', longNeutralName]))
            expect(orderBefore).not.toContain('Mitarbeit')

            const gradesCanonical = vm.gradingGroupDialogItems.find((item) => item.part_id === 22)
            vm.toggleGradingGroupItem(gradesCanonical, true)
            vm.toggleGradingGroupItem({ ...gradesCanonical, lfTypes: ['points'], typeLabel: 'Punkte' }, true)
            vm.toggleGradingGroupItem({ key: 'part:999', part_id: 999, name: 'Unbekannt', lfTypes: ['points'] }, true)
            expect(vm.gradingGroupForm.part_ids).toEqual([20])
            expect(vm.gradingGroupForm.child_group_ids).toEqual([])

            await groupOptionByName(dialog, 'Vertiefungsauftrag').trigger('click')
            await groupOptionByName(dialog, longNeutralName).trigger('click')
            expect(vm.gradingGroupForm.part_ids).toEqual([20, 21, 24])
            expect(groupOptionNames(openDialog(wrapper))).toEqual(orderBefore)

            // Remove both typed parts while the neutral empty part stays selected -> choice becomes free again.
            await groupOptionByName(openDialog(wrapper), 'Vertiefungsauftrag').trigger('click')
            await groupOptionByName(openDialog(wrapper), 'Kurzauftrag').trigger('click')
            dialog = openDialog(wrapper)
            expect(vm.gradingGroupForm.part_ids).toEqual([24])
            expect(dialog.get('.grading-group-lf-type-value').text()).toBe('Nicht festgelegt')
            expect(dialog.get('[aria-live="polite"]').text()).toBe('Die erste Leistungsart legt den LF-Typ fest.')
            expect(groupOptionByName(dialog, 'Mündliche Prüfung').attributes('disabled')).toBeUndefined()
            expect(groupOptionByName(dialog, 'Mitarbeit').attributes('disabled')).toBeUndefined()
            expect(groupOptionNames(dialog)).not.toContain('Gemischte Untergruppe')

            // A typed subgroup locks the selection through its nested entries.
            await groupOptionByName(dialog, 'Unterpunkte').trigger('click')
            expect(vm.gradingGroupForm.child_group_ids).toEqual(['g-sub'])
            expect(openDialog(wrapper).get('.grading-group-lf-type-value').text()).toBe('Punkte')
            expect(groupOptionNames(openDialog(wrapper))).not.toContain('Mündliche Prüfung')

            await buttonWithText(openDialog(wrapper), 'Abbrechen').trigger('click')
            expect(put).not.toHaveBeenCalled()
            expect(vm.areas[0].grading_part_groups.find((group) => group.id === 'g-target').part_ids).toEqual([20])

            // Reopen resets to stored structure and sends structure without manual LF type.
            await buttonWithText(legacyGroupHeaderByName(overview(), 'LF-Punkte'), 'Gruppe bearbeiten').trigger('click')
            expect(vm.gradingGroupForm.part_ids).toEqual([20])
            expect(vm.gradingGroupForm.child_group_ids).toEqual([])
            await groupOptionByName(openDialog(wrapper), 'Vertiefungsauftrag').trigger('click')
            await groupOptionByName(openDialog(wrapper), longNeutralName).trigger('click')
            await groupOptionByName(openDialog(wrapper), 'Unterpunkte').trigger('click')
            vm.gradingGroupForm.name = 'Punktegruppe'
            await vm.$nextTick()
            expect(openDialog(wrapper).get('.grading-group-items-heading').text()).toContain('4 ausgewählt')
            expect(buttonWithText(openDialog(wrapper), 'Speichern').attributes('disabled')).toBeUndefined()
            await buttonWithText(openDialog(wrapper), 'Speichern').trigger('click')
            await vi.waitFor(() => expect(vm.gradingGroupDialogOpen).toBe(false))

            expect(put).toHaveBeenCalledTimes(1)
            expect(put.mock.calls[0][0]).toBe('/api/admin/teaching/entry_areas/10')
            const payload = put.mock.calls[0][1]
            expect(Object.keys(payload).sort()).toEqual(['grading_part_groups', 'name'])
            for (const group of payload.grading_part_groups) {
                expect(group).not.toHaveProperty('lf_type')
            }
            const savedGroups = payload.grading_part_groups
            expect(savedGroups).toHaveLength(3)
            expect(savedGroups.find((group) => group.id === 'g-target')).toEqual({
                id: 'g-target',
                name: 'Punktegruppe',
                parent_group_id: null,
                part_ids: [20, 21, 24],
            })
            for (const id of ['g-sub', 'g-mixed-sub']) {
                const other = savedGroups.find((group) => group.id === id)
                expect(other).not.toHaveProperty('preset_pass_threshold')
                expect(other).not.toHaveProperty('calculation_type')
                expect(Object.keys(other).sort()).toEqual(['id', 'name', 'parent_group_id', 'part_ids'])
            }
            expect(savedGroups.find((group) => group.id === 'g-sub')).toEqual({
                id: 'g-sub',
                name: 'Unterpunkte',
                parent_group_id: 'g-target',
                part_ids: [26],
            })
            expect(savedGroups.find((group) => group.id === 'g-mixed-sub')).toEqual({
                id: 'g-mixed-sub',
                name: 'Gemischte Untergruppe',
                parent_group_id: null,
                part_ids: [27, 28],
            })

            expect(legacyGroupHeaderByName(overview(), 'Punktegruppe')).toBeTruthy()
            const savedTargetGroup = vm.gradingGroups.find((group) => group.name === 'Punktegruppe')
            const savedSubGroup = vm.gradingGroups.find((group) => group.id === 'g-sub')
            expect(savedTargetGroup.part_ids).toEqual([20, 21, 24])
            expect(savedSubGroup.parent_group_id).toBe(savedTargetGroup.id)
            expect(vm.gradingGroupLfTypeLabel(vm.gradingGroupDerivedType(savedTargetGroup))).toBe('Punkte')
            expect(overview().text()).toContain('Punktegruppe')
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('edits and renames a legacy group in Berechnung without changing stored calculation defaults', async () => {
        setActivePinia(createPinia())
        const fixture = overviewActionFixture()
        const area = fixture.areas[0]
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { ...area, ...payload } } }))
        vi.stubGlobal('axios', { put })
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            ...overviewMountOptions(vi.fn(), 'Berechnung'),
            data: () => ({ ...fixture, activeAreaId: area.id, activeCategory: 'Berechnung' }),
        })
        const vm = wrapper.vm as any
        const reopen = () => buttonWithText(legacyGroupHeaderByName(legacySemesternote(wrapper), 'Basisnote'), 'Gruppe bearbeiten').trigger('click')

        try {
            await reopen()
            const dialog = openDialog(wrapper)
            expect(vm.gradingGroupForm.name).toBe('Basisnote')
            expect(dialog.find('#group-calculation-label').exists()).toBe(false)
            vm.gradingGroupForm.name = 'Basis umbenannt'
            await vm.$nextTick()
            await buttonWithText(openDialog(wrapper), 'Abbrechen').trigger('click')
            expect(put).not.toHaveBeenCalled()

            await reopen()
            vm.gradingGroupForm.name = 'Basis neu'
            await vm.$nextTick()
            await buttonWithText(openDialog(wrapper), 'Speichern').trigger('click')
            await vi.waitFor(() => expect(wrapper.find('.dialog-stub').exists()).toBe(false))
            const groups = put.mock.lastCall?.[1].grading_part_groups
            const saved = groups.find((group: any) => group.id === 'g-basis')
            expect(saved).toMatchObject({ name: 'Basis neu', part_ids: [20, 21] })
            expect(saved).not.toHaveProperty('calculation_type')
            expect(legacyGroupHeaderByName(legacySemesternote(wrapper), 'Basis neu')).toBeTruthy()
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('creates a legacy group in Berechnung via Gruppe bilden with Bausteine validation and atomic save', async () => {
        setActivePinia(createPinia())
        const fixture = overviewActionFixture()
        const area = fixture.areas[0]
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { ...area, ...payload } } }))
        vi.stubGlobal('axios', { put })
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            ...overviewMountOptions(vi.fn(), 'Berechnung'),
            data: () => ({
                ...fixture,
                gradingParts: [
                    ...fixture.gradingParts,
                    { id: 24, teaching_entry_area_id: 10, name: 'Vertiefung', points_assessment_mode: 'individual', allowed_entry_types: 'all', weight: 1 },
                    { id: 25, teaching_entry_area_id: 10, name: 'Projektwoche', points_assessment_mode: 'individual', allowed_entry_types: 'all', weight: 1 },
                ],
                entries: fixture.entries.map((entry) => entry.teaching_entry_grading_part_id === null
                    ? entry : { ...entry, properties_mode: 'points', fixed_properties: [], maximum_points: 10 }),
                activeAreaId: area.id,
                activeCategory: 'Berechnung',
            }),
        })
        const vm = wrapper.vm as any
        const save = () => buttonWithText(openDialog(wrapper), 'Speichern')

        try {
            await buttonWithText(legacySemesternote(wrapper), 'Gruppe bilden').trigger('click')
            let dialog = openDialog(wrapper)
            expect(dialog.text()).toContain('Gruppe bilden')
            expect(vm.gradingGroupForm.calculation_type).toBe('preset')
            expect(vm.gradingGroupForm.preset_pass_threshold).toBe('at_50')
            expect(vm.gradingGroupSelectedCount).toBe(0)
            expect(save().attributes('disabled')).toBeDefined()

            await groupOptionByName(dialog, 'Schularbeiten').trigger('click')
            expect(vm.gradingGroupSelectedCount).toBe(1)
            expect(save().attributes('disabled')).toBeDefined()

            await groupOptionByName(openDialog(wrapper), 'Vertiefung').trigger('click')
            expect(vm.gradingGroupSelectedCount).toBe(2)
            expect(save().attributes('disabled')).toBeUndefined()
            vm.gradingGroupForm.name = 'Neue Altgruppe'
            await vm.$nextTick()
            await save().trigger('click')
            await vi.waitFor(() => expect(wrapper.find('.dialog-stub').exists()).toBe(false))

            expect(put).toHaveBeenCalledTimes(1)
            const payloadGroups = put.mock.lastCall?.[1].grading_part_groups
            const created = payloadGroups.find((group: any) => group.name === 'Neue Altgruppe')
            expect(created).toBeTruthy()
            expect(created.part_ids).toEqual(expect.arrayContaining([23, 24]))
            expect(created).not.toHaveProperty('preset_pass_threshold')
            expect(legacyGroupHeaderByName(legacySemesternote(wrapper), 'Neue Altgruppe')).toBeTruthy()

            // Dissolve in Berechnung keeps parts and entries and removes only the group.
            await buttonWithText(legacyGroupHeaderByName(legacySemesternote(wrapper), 'Neue Altgruppe'), 'Gruppe auflösen').trigger('click')
            expect(openDialog(wrapper).text()).toContain('Gruppe auflösen')
            await buttonWithText(openDialog(wrapper), 'Auflösen').trigger('click')
            await vi.waitFor(() => expect(wrapper.find('.dialog-stub').exists()).toBe(false))
            expect(put).toHaveBeenCalledTimes(2)
            expect(put.mock.lastCall?.[1].grading_part_groups.some((group: any) => group.name === 'Neue Altgruppe')).toBe(false)
            expect(vm.gradingParts.some((part: any) => part.id === 24)).toBe(true)
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('renders stored group limits in 5-to-1 order for active rules, omits them without one and updates reactively', async () => {
        setActivePinia(createPinia())
        const points = { properties_mode: 'points', fixed_properties: [], maximum_points: 20 }
        const groups = [
            { id: 'g-preset', name: 'Vorgabe-Punkte', parent_group_id: null, part_ids: [20], calculation_type: 'preset', preset_pass_threshold: 'over_50' },
            { id: 'g-custom', name: 'Eigene-Untergruppe', parent_group_id: 'g-preset', part_ids: [21], calculation_type: 'custom', custom_grade_thresholds: { 1: 90, 2: 75, 3: 62.5, 4: 60 } },
            { id: 'g-open', name: 'Punkte ohne aktive Regel', parent_group_id: null, part_ids: [22] },
        ]
        const gradingParts = [20, 21, 22].map((id) => ({
            id, teaching_entry_area_id: 10, name: `Punktepart ${id}`, points_assessment_mode: 'sum_percent', weight: 1,
        }))
        const entries = [
            entryFixture({ id: 101, name: 'Punkte A', teaching_entry_grading_part_id: 20, ...points }),
            entryFixture({ id: 102, name: 'Punkte B', teaching_entry_grading_part_id: 21, ...points }),
            entryFixture({ id: 103, name: 'Punkte C', teaching_entry_grading_part_id: 22, ...points }),
        ]
        const http = { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() }
        const wrapper = mountNeuOverview({
            area: { id: 10, name: 'Unterstufe', grading_part_groups: groups },
            gradingParts,
            entries,
        }, vi.fn(), http)

        const expectLimitsInOrder = (limitsText: string, labels: string[]) => {
            expect(limitsText).toBeTruthy()
            let previousIndex = -1
            for (const label of labels) {
                const index = limitsText.indexOf(label)
                expect(index, `Expected limits "${limitsText}" to contain "${label}" in 5-to-1 order`).toBeGreaterThan(previousIndex)
                previousIndex = index
            }
        }
        const over50Labels = ['5 bis einschließlich 50 %', '4 über 50 %', '3 ab 62,5 %', '2 ab 75 %', '1 ab 87,5 %']
        const at50Labels = ['5 unter 50 %', '4 ab 50 %', '3 ab 62,5 %', '2 ab 75 %', '1 ab 87,5 %']
        const customLabels = ['5 unter 60 %', '4 ab 60 %', '3 ab 62,5 %', '2 ab 75 %', '1 ab 90 %']

        try {
            const vm = wrapper.vm as any
            // Legacy group cards/limits are no longer rendered in Berechnung neu; computed limits remain reactive.
            expect(wrapper.find('.grading-overview-blocks').exists()).toBe(false)
            expect(wrapper.find('.grading-overview-calculation-limits').exists()).toBe(false)
            const limitsOf = (id: string) => vm.gradingOverviewLimits[id] as string
            const groupById = (id: string) => vm.gradingGroups.find((group: any) => group.id === id)
            const replaceGroup = (id: string, patch: Record<string, unknown>) => {
                const storedGroups = (wrapper.vm as any).areas[0].grading_part_groups
                const index = storedGroups.findIndex((group: any) => group.id === id)
                storedGroups.splice(index, 1, { ...storedGroups[index], ...patch })
            }

            expect(vm.gradingGroupLfTypeLabel(vm.gradingGroupDerivedType(groupById('g-preset')))).toBe('Punkte')
            expectLimitsInOrder(limitsOf('g-preset'), over50Labels)

            // Subgroup keeps its own stored rule, separate from the parent rule.
            expect(vm.gradingGroupLfTypeLabel(vm.gradingGroupDerivedType(groupById('g-custom')))).toBe('Punkte')
            expectLimitsInOrder(limitsOf('g-custom'), customLabels)
            expect(limitsOf('g-preset')).not.toContain(customLabels[0])

            // Pure points group without a stored active rule has no limits text.
            expect(limitsOf('g-open')).toBeFalsy()

            // Stored preset boundary change updates the computed limits reactively.
            replaceGroup('g-preset', { preset_pass_threshold: 'at_50' })
            await wrapper.vm.$nextTick()
            expectLimitsInOrder(limitsOf('g-preset'), at50Labels)

            // Stored custom thresholds update reactively in 5-to-1 order with German decimal formatting.
            replaceGroup('g-custom', { custom_grade_thresholds: { 1: 92, 2: 78, 3: 64.5, 4: 57.5 } })
            await wrapper.vm.$nextTick()
            expectLimitsInOrder(limitsOf('g-custom'), [
                '5 unter 57,5 %', '4 ab 57,5 %', '3 ab 64,5 %', '2 ab 78 %', '1 ab 92 %',
            ])

            // Adding then clearing a stored preset rule adds and clears the computed limits text.
            replaceGroup('g-open', { calculation_type: 'preset', preset_pass_threshold: 'over_50' })
            await wrapper.vm.$nextTick()
            expectLimitsInOrder(limitsOf('g-open'), over50Labels)

            replaceGroup('g-open', { preset_pass_threshold: null })
            await wrapper.vm.$nextTick()
            expect(limitsOf('g-open')).toBeFalsy()

            expect(http.get).not.toHaveBeenCalled()
            expect(http.post).not.toHaveBeenCalled()
            expect(http.put).not.toHaveBeenCalled()
            expect(http.delete).not.toHaveBeenCalled()
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('marks saved mixed groups as Gemischt and keeps unchanged save and removals working', async () => {
        setActivePinia(createPinia())
        const area = {
            id: 10,
            name: 'Unterstufe',
            grading_part_groups: [
                { id: 'g-mixed', name: 'Mischbestand', parent_group_id: null, part_ids: [20, 21], lf_type: 'points' },
            ],
        }
        const gradingParts = [
            { id: 20, teaching_entry_area_id: 10, name: 'Punkte Bestand', points_assessment_mode: 'sum_percent', weight: 1 },
            { id: 21, teaching_entry_area_id: 10, name: 'Noten Bestand', points_assessment_mode: 'grade_each', weight: 1 },
            { id: 22, teaching_entry_area_id: 10, name: 'Punkte offen', points_assessment_mode: 'individual', weight: 1 },
            { id: 23, teaching_entry_area_id: 10, name: 'Noten offen', points_assessment_mode: 'grade_each', weight: 1 },
            { id: 24, teaching_entry_area_id: 10, name: 'Leer offen', points_assessment_mode: 'individual', weight: 1 },
        ]
        const entries = [
            entryFixture({ id: 101, teaching_entry_grading_part_id: 20, properties_mode: 'points', fixed_properties: [] }),
            entryFixture({ id: 102, teaching_entry_grading_part_id: 21, properties_mode: 'grades', fixed_properties: ['1', '2', '3'] }),
            entryFixture({ id: 103, teaching_entry_grading_part_id: 22, properties_mode: 'points', fixed_properties: [] }),
            entryFixture({ id: 104, teaching_entry_grading_part_id: 23, properties_mode: 'grades', fixed_properties: ['1', '2'] }),
        ]
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({
            data: { data: { ...area, grading_part_groups: payload.grading_part_groups } },
        }))
        vi.stubGlobal('axios', { put })
        const replace = vi.fn().mockResolvedValue(undefined)
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({ areas: [area], gradingParts, entries, activeAreaId: 10, activeCategory: 'Berechnung' }),
            ...overviewMountOptions(replace, 'Berechnung'),
        })

        try {
            const vm = wrapper.vm as any
            const groupKind = () => vm.gradingGroupLfTypeLabel(vm.gradingGroupDerivedType(vm.gradingGroups.find((group: any) => group.id === 'g-mixed')))
            expect(groupKind()).toBe('Gemischt')

            // Unchanged saved mixed group can be saved without a client-side type block and without lf_type.
            await buttonWithText(legacyGroupHeaderByName(legacySemesternote(wrapper), 'Mischbestand'), 'Gruppe bearbeiten').trigger('click')
            let dialog = openDialog(wrapper)
            expect(dialog.get('.grading-group-lf-type-value').text()).toBe('Gemischt')
            expect(groupOptionByName(dialog, 'Punkte Bestand').attributes('disabled')).toBeUndefined()
            expect(groupOptionByName(dialog, 'Noten Bestand').attributes('disabled')).toBeUndefined()
            expect(groupOptionByName(dialog, 'Punkte Bestand').attributes('aria-pressed')).toBe('true')
            expect(groupOptionByName(dialog, 'Noten Bestand').attributes('aria-pressed')).toBe('true')
            expect(groupOptionNames(dialog)).not.toContain('Punkte offen')
            expect(groupOptionNames(dialog)).not.toContain('Noten offen')

            const openPoints = vm.gradingGroupDialogItems.find((item) => item.part_id === 22)
            vm.toggleGradingGroupItem(openPoints, true)
            expect(vm.gradingGroupForm.part_ids).toEqual([20, 21])

            await buttonWithText(dialog, 'Speichern').trigger('click')
            await vi.waitFor(() => expect(vm.gradingGroupDialogOpen).toBe(false))
            expect(put).toHaveBeenCalledTimes(1)
            expect(put.mock.calls[0][1].grading_part_groups.every((group) => !('lf_type' in group))).toBe(true)
            expect(groupKind()).toBe('Gemischt')

            // Selected rows remain removable; after removing grades only matching points can be added.
            await buttonWithText(legacyGroupHeaderByName(legacySemesternote(wrapper), 'Mischbestand'), 'Gruppe bearbeiten').trigger('click')
            await groupOptionByName(openDialog(wrapper), 'Noten Bestand').trigger('click')
            expect(vm.gradingGroupForm.part_ids).toEqual([20])
            expect(openDialog(wrapper).get('.grading-group-lf-type-value').text()).toBe('Punkte')
            expect(groupOptionByName(openDialog(wrapper), 'Punkte offen').attributes('disabled')).toBeUndefined()
            await groupOptionByName(openDialog(wrapper), 'Punkte offen').trigger('click')
            await buttonWithText(openDialog(wrapper), 'Speichern').trigger('click')
            await vi.waitFor(() => expect(vm.gradingGroupDialogOpen).toBe(false))

            expect(put).toHaveBeenCalledTimes(2)
            expect(put.mock.calls[1][1].grading_part_groups[0].part_ids).toEqual([20, 22])
            expect(groupKind()).toBe('Punkte')
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('treats note and point adjustments as neutral and derives group types cycle-safely', async () => {
        setActivePinia(createPinia())
        const area = {
            id: 10,
            name: 'Unterstufe',
            grading_part_groups: [
                { id: 'g-adj', name: 'Punkte mit Anpassung', parent_group_id: null, part_ids: [25, 28], lf_type: 'plus_minus' },
                { id: 'g-notes', name: 'Noten mit Anpassung', parent_group_id: null, part_ids: [29, 30, 31] },
            ],
        }
        const gradingParts = [
            { id: 25, teaching_entry_area_id: 10, name: 'Notenanpassung', points_assessment_mode: 'sign_adjust', weight: 1 },
            { id: 28, teaching_entry_area_id: 10, name: 'Punktebasis', points_assessment_mode: 'sum_percent', weight: 1 },
            { id: 29, teaching_entry_area_id: 10, name: 'Punkteanpassung', points_assessment_mode: 'sign_points', weight: 1 },
            { id: 30, teaching_entry_area_id: 10, name: 'Schularbeit', points_assessment_mode: 'grade_each', weight: 1 },
            { id: 31, teaching_entry_area_id: 10, name: 'Noch leerer Teil', points_assessment_mode: 'individual', weight: 1 },
        ]
        const entries = [
            entryFixture({ id: 101, teaching_entry_grading_part_id: 25, properties_mode: 'plus_minus', fixed_properties: ['+', '-'] }),
            entryFixture({ id: 102, teaching_entry_grading_part_id: 28, properties_mode: 'points', fixed_properties: [] }),
            entryFixture({ id: 103, teaching_entry_grading_part_id: 29, properties_mode: 'plus_minus', fixed_properties: ['+', '-'] }),
            entryFixture({ id: 104, teaching_entry_grading_part_id: 30, properties_mode: 'grades', fixed_properties: ['1', '2', '3'] }),
        ]
        vi.stubGlobal('axios', { get: vi.fn(), put: vi.fn() })
        const replace = vi.fn().mockResolvedValue(undefined)
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({ areas: [area], gradingParts, entries, activeAreaId: 10, activeCategory: 'Berechnung' }),
            ...overviewMountOptions(replace, 'Berechnung'),
        })

        try {
            const vm = wrapper.vm as any
            const kindOf = (id: string) => vm.gradingGroupLfTypeLabel(vm.gradingGroupDerivedType(vm.gradingGroups.find((group: any) => group.id === id)))
            expect(kindOf('g-adj')).toBe('Punkte')
            expect(kindOf('g-notes')).toBe('Standardnoten')

            await buttonWithText(legacyGroupHeaderByName(legacySemesternote(wrapper), 'Punkte mit Anpassung'), 'Gruppe bearbeiten').trigger('click')
            expect(openDialog(wrapper).get('[aria-live="polite"]').text()).not.toContain('Punkte werden addiert!')
            await buttonWithText(openDialog(wrapper), 'Abbrechen').trigger('click')

            await buttonWithText(legacyGroupHeaderByName(legacySemesternote(wrapper), 'Noten mit Anpassung'), 'Gruppe bearbeiten').trigger('click')
            const dialog = openDialog(wrapper)
            expect(groupOptionByName(dialog, 'Punkteanpassung').get('.grading-group-option-type').text()).toBe('Notenanpassung')
            expect(groupOptionByName(dialog, 'Noch leerer Teil').get('.grading-group-option-type').text()).toBe('Ohne Leistungsart')
            expect(groupOptionByName(dialog, 'Schularbeit').get('.grading-group-option-type').text()).toBe('Standardnoten')
            expect(dialog.get('.grading-group-lf-type-value').text()).toBe('Standardnoten')

            // Neutral adjustment Bausteine can still be added beside a typed LF selection.
            const adjustItem = vm.gradingGroupDialogItems.find((item) => item.part_id === 29)
            vm.toggleGradingGroupItem(adjustItem, true)
            expect(vm.gradingGroupForm.part_ids).toContain(29)
            expect(vm.gradingGroupFormLfType).toBe('grades')

            // Cycle-safe recursive derivation over group parent links.
            area.grading_part_groups.push(
                { id: 'g-cycle-a', name: 'Zyklus A', parent_group_id: 'g-cycle-b', part_ids: [28] },
                { id: 'g-cycle-b', name: 'Zyklus B', parent_group_id: 'g-cycle-a', part_ids: [30] },
            )
            await vm.$nextTick()
            expect(vm.gradingGroupDerivedType(area.grading_part_groups[2])).toBe('mixed')
            expect(vm.gradingGroupLfTypeLabel(vm.gradingGroupDerivedType(area.grading_part_groups[2]))).toBe('Gemischt')
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('offers unassigned Leistungsarten in the group dialog with shared LF lock, cancel and one atomic save', async () => {
        setActivePinia(createPinia())
        const area = { id: 10, name: 'Unterstufe', grading_part_groups: [] }
        const gradingParts = [
            { id: 20, teaching_entry_area_id: 10, name: 'Punkte Bestandteil', points_assessment_mode: 'sum_percent', allowed_entry_types: 'all', weight: 1 },
            { id: 21, teaching_entry_area_id: 10, name: 'Noten Bestandteil', points_assessment_mode: 'grade_each', allowed_entry_types: 'all', weight: 1 },
            { id: 22, teaching_entry_area_id: 10, name: 'Plus Bestandteil', points_assessment_mode: 'individual', allowed_entry_types: 'all', weight: 1 },
        ]
        const entries = [
            entryFixture({ id: 101, name: 'Kurztest', teaching_entry_grading_part_id: 20, properties_mode: 'points', fixed_properties: [] }),
            entryFixture({ id: 102, name: 'Prüfung', teaching_entry_grading_part_id: 21, properties_mode: 'grades', fixed_properties: ['1', '2', '3', '4', '5'] }),
            entryFixture({ id: 103, name: 'Mitarbeit', teaching_entry_grading_part_id: 22, properties_mode: 'plus_minus', fixed_properties: ['+', '-'] }),
            entryFixture({ id: 201, name: 'Projektmappe Punkte', teaching_entry_grading_part_id: null, properties_mode: 'points', fixed_properties: [] }),
            entryFixture({ id: 202, name: 'Mündliches Referat', teaching_entry_grading_part_id: null, properties_mode: 'grades', fixed_properties: ['1', '2', '3', '4', '5'] }),
            entryFixture({ id: 203, name: 'Verwaister Auftrag', teaching_entry_grading_part_id: 999, properties_mode: 'points', fixed_properties: [] }),
            entryFixture({ id: 204, name: 'Verhaltensnotiz', teaching_entry_grading_part_id: null, category: 'Verhalten' }),
        ]
        const newPartsByEntry = {
            201: { id: 50, teaching_entry_area_id: 10, name: 'Projektmappe Punkte', is_direct_grading: true, points_assessment_mode: 'individual', allowed_entry_types: 'all', weight: 1 },
            203: { id: 51, teaching_entry_area_id: 10, name: 'Verwaister Auftrag', is_direct_grading: true, points_assessment_mode: 'individual', allowed_entry_types: 'all', weight: 1 },
        }
        const put = vi.fn().mockImplementation((_url, payload) => {
            const targetGroup = payload.grading_part_groups.find((group) => group.direct_entry_definition_ids?.length)
            const directIds = targetGroup?.direct_entry_definition_ids || []
            const createdParts = directIds.map((entryId) => newPartsByEntry[entryId])
            const updatedEntries = directIds.map((entryId, index) => ({
                ...entries.find((entry) => entry.id === entryId),
                teaching_entry_grading_part_id: createdParts[index].id,
            }))
            const storedGroups = payload.grading_part_groups.map((group) => {
                if (group !== targetGroup) return group
                const { direct_entry_definition_ids: _sent, ...rest } = group
                return { ...rest, part_ids: [...group.part_ids, ...createdParts.map((part) => part.id)] }
            })
            return Promise.resolve({
                data: {
                    data: { ...area, grading_part_groups: storedGroups },
                    grading_parts: createdParts,
                    entry_definitions: updatedEntries,
                },
            })
        })
        const http = { get: vi.fn(), post: vi.fn(), put, delete: vi.fn() }
        vi.stubGlobal('axios', http)
        const replace = vi.fn().mockResolvedValue(undefined)
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({ areas: [area], gradingParts, entries, activeAreaId: 10, activeCategory: 'Berechnung' }),
            ...overviewMountOptions(replace, 'Berechnung'),
        })

        const unassignedRowByName = (scope: any, name: string) => {
            const row = scope.get('[aria-label="Noch nicht zugeordnete Leistungsarten"]').findAll('button.grading-group-option')
                .find((candidate: any) => candidate.get('.grading-group-option-name').text() === name)
            expect(row, `Expected unassigned Leistungsart "${name}"`).toBeTruthy()
            return row
        }

        try {
            const vm = wrapper.vm as any
            expect(vm.unassignedCalculationEntries.map((entry) => entry.id)).toEqual([201, 202, 203])
            const availableNamesBefore = () => vm.unassignedCalculationEntries.map((entry: any) => entry.name)
            expect(availableNamesBefore()).toEqual(['Projektmappe Punkte', 'Mündliches Referat', 'Verwaister Auftrag'])

            await buttonWithText(legacySemesternote(wrapper), 'Gruppe bilden').trigger('click')
            let dialog = openDialog(wrapper)
            expect(dialog.attributes('scrollable')).toBeDefined()
            expect(dialog.text()).toContain('Noch nicht zugeordnete Leistungsarten')
            expect(vm.gradingGroupUnassignedItems.map((item) => item.key)).toEqual(['entry:201', 'entry:202', 'entry:203'])
            expect(unassignedRowByName(dialog, 'Projektmappe Punkte').attributes('disabled')).toBeUndefined()
            expect(unassignedRowByName(dialog, 'Mündliches Referat').attributes('disabled')).toBeUndefined()
            expect(unassignedRowByName(dialog, 'Verwaister Auftrag').attributes('disabled')).toBeDefined()
            expect(unassignedRowByName(dialog, 'Verwaister Auftrag').get('.grading-group-option-reason').text()).toBe('Bestehende Zuordnung prüfen')
            vm.toggleGradingGroupItem({ key: 'entry:203', entry_definition_id: 203 }, true)
            expect(vm.gradingGroupForm.entry_definition_ids).toEqual([])
            expect(dialog.get('[aria-label="Noch nicht zugeordnete Leistungsarten"]').text()).not.toContain('Verhaltensnotiz')

            // First selected entry LF sets the shared group type across both sections; count includes entries.
            await unassignedRowByName(dialog, 'Projektmappe Punkte').trigger('click')
            dialog = openDialog(wrapper)
            expect(vm.gradingGroupForm.entry_definition_ids).toEqual([201])
            expect(vm.gradingGroupForm.part_ids).toEqual([])
            expect(vm.gradingGroupForm.child_group_ids).toEqual([])
            expect(dialog.get('.grading-group-items-heading').text()).toContain('1 ausgewählt')
            expect(dialog.get('.grading-group-lf-type-value').text()).toBe('Punkte')
            expect(buttonWithText(dialog, 'Speichern').attributes('disabled')).toBeDefined()

            const selectedEntryRow = unassignedRowByName(dialog, 'Projektmappe Punkte')
            expect(selectedEntryRow.attributes('aria-pressed')).toBe('true')
            expect(selectedEntryRow.get('.grading-group-option-icon').attributes('icon')).toBe('mdi-check')
            expect(selectedEntryRow.attributes('disabled')).toBeUndefined()
            const blockedOrphanRow = unassignedRowByName(dialog, 'Verwaister Auftrag')
            expect(blockedOrphanRow.attributes('disabled')).toBeDefined()
            expect(blockedOrphanRow.get('.grading-group-option-reason').text()).toBe('Bestehende Zuordnung prüfen')
            vm.toggleGradingGroupItem({ key: 'entry:203', entry_definition_id: 203 }, true)
            expect(vm.gradingGroupForm.entry_definition_ids).toEqual([201])
            expect(dialog.get('[aria-label="Noch nicht zugeordnete Leistungsarten"]').text()).not.toContain('Mündliches Referat')
            expect(groupOptionNames(dialog)).not.toContain('Noten Bestandteil')
            expect(http.put).not.toHaveBeenCalled()

            await groupOptionByName(dialog, 'Punkte Bestandteil').trigger('click')
            dialog = openDialog(wrapper)
            expect(vm.gradingGroupForm.part_ids).toEqual([20])
            expect(vm.gradingGroupForm.entry_definition_ids).toEqual([201])
            expect(dialog.get('.grading-group-items-heading').text()).toContain('2 ausgewählt')
            expect(buttonWithText(dialog, 'Speichern').attributes('disabled')).toBeUndefined()

            // Cancel discards the draft without any HTTP.
            await buttonWithText(openDialog(wrapper), 'Abbrechen').trigger('click')
            expect(vm.gradingGroupDialogOpen).toBe(false)
            expect(http.put).not.toHaveBeenCalled()
            expect(http.post).not.toHaveBeenCalled()
            expect(http.delete).not.toHaveBeenCalled()
            expect(availableNamesBefore()).toEqual(['Projektmappe Punkte', 'Mündliches Referat', 'Verwaister Auftrag'])

            // Explicit save performs one atomic PUT with direct_entry_definition_ids only on the target group.
            await buttonWithText(legacySemesternote(wrapper), 'Gruppe bilden').trigger('click')
            expect(vm.gradingGroupForm.entry_definition_ids).toEqual([])
            expect(vm.gradingGroupForm.part_ids).toEqual([])
            await unassignedRowByName(openDialog(wrapper), 'Projektmappe Punkte').trigger('click')
            await groupOptionByName(openDialog(wrapper), 'Punkte Bestandteil').trigger('click')
            await buttonWithText(openDialog(wrapper), 'Speichern').trigger('click')
            await vi.waitFor(() => expect(vm.gradingGroupDialogOpen).toBe(false))
            await vm.$nextTick()

            expect(http.put).toHaveBeenCalledTimes(1)
            expect(http.put.mock.calls[0][0]).toBe('/api/admin/teaching/entry_areas/10')
            const payloadGroups = http.put.mock.calls[0][1].grading_part_groups
            expect(payloadGroups).toHaveLength(1)
            expect(payloadGroups[0].part_ids).toEqual([20])
            expect(payloadGroups[0].direct_entry_definition_ids).toEqual([201])
            expect(http.post).not.toHaveBeenCalled()
            expect(http.delete).not.toHaveBeenCalled()
            expect(http.get).not.toHaveBeenCalled()

            expect(vm.gradingParts.map((part) => part.id)).toEqual(expect.arrayContaining([20, 21, 22, 50]))
            expect(vm.entries.find((entry) => entry.id === 201).teaching_entry_grading_part_id).toBe(50)
            expect(vm.entries.find((entry) => entry.id === 203).teaching_entry_grading_part_id).toBe(999)
            expect(vm.unassignedCalculationEntries.map((entry) => entry.id)).toEqual([202, 203])
            expect(availableNamesBefore()).toEqual(['Mündliches Referat', 'Verwaister Auftrag'])

            expect(legacyGroupHeaderByName(legacySemesternote(wrapper), 'Basisgruppe')).toBeTruthy()
            const directCard = legacyPartCardById(wrapper, 50)
            expect(directCard.get('.grading-part-title > span').text()).toBe('Projektmappe Punkte')
            expect(directCard.text()).not.toContain('Einzel-Leistungsart')
            expect(legacyPartCardById(wrapper, 20).text()).toContain('Kurztest')
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('keeps legacy group blocks out of Berechnung neu, lists all non-draft entries as available and switches areas', async () => {
        setActivePinia(createPinia())
        const axiosGet = vi.fn()
        const axiosPost = vi.fn()
        vi.stubGlobal('axios', { get: axiosGet, post: axiosPost })
        const replace = vi.fn().mockResolvedValue(undefined)
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({
                areas: [
                    {
                        id: 10,
                        name: 'Unterstufe',
                        grading_part_groups: [
                            { id: 'g-main', name: 'Gesamtnote', parent_group_id: null, part_ids: [] },
                            { id: 'g-basis', name: 'Basisnote', parent_group_id: 'g-main', part_ids: [20, 21] },
                            { id: 'g-sub', name: 'Vertiefung', parent_group_id: 'g-main', part_ids: [22] },
                            { id: 'g-empty', name: 'Leere Gruppe', parent_group_id: null, part_ids: [] },
                        ],
                    },
                    {
                        id: 11,
                        name: 'Oberstufe',
                        grading_part_groups: [
                            { id: 'g-ober', name: 'Oberstufengruppe', parent_group_id: null, part_ids: [30] },
                        ],
                    },
                ],
                activeAreaId: 10,
                activeCategory: 'Berechnung neu',
                gradingParts: [
                    { id: 20, teaching_entry_area_id: 10, name: 'Leistungsfeststellungen', points_assessment_mode: 'sum_percent', weight: 2 },
                    { id: 21, teaching_entry_area_id: 10, name: 'Mitarbeit', points_assessment_mode: 'sign_adjust', weight: 1 },
                    { id: 22, teaching_entry_area_id: 10, name: 'Punkteanpassung', points_assessment_mode: 'sign_points', weight: 1 },
                    { id: 23, teaching_entry_area_id: 10, name: 'Projektteil', points_assessment_mode: 'individual', weight: 1 },
                    { id: 30, teaching_entry_area_id: 11, name: 'Oberstufenteil', points_assessment_mode: 'individual' },
                ],
                entries: [
                    entryFixture({ id: 101, name: 'Kurztest', teaching_entry_grading_part_id: 20 }),
                    entryFixture({ id: 102, name: 'Praktischer Auftrag mit schriftlicher Begründung', teaching_entry_grading_part_id: 20 }),
                    entryFixture({ id: 103, name: 'Mündliche Mitarbeit', teaching_entry_grading_part_id: 21 }),
                    entryFixture({ id: 104, name: 'Zusatzpunkte', teaching_entry_grading_part_id: 22 }),
                    entryFixture({ id: 105, name: 'Projektpräsentation', teaching_entry_grading_part_id: null, properties_mode: 'points', fixed_properties: [] }),
                    entryFixture({ id: 106, name: 'Verwaiste Abgabe', teaching_entry_grading_part_id: 999 }),
                    entryFixture({ id: 107, name: 'Fremder Teil Bezug', teaching_entry_grading_part_id: 30, properties_mode: 'points', fixed_properties: [] }),
                    entryFixture({ id: 108, name: 'Ruhezeiten einhalten', category: 'Verhalten', teaching_entry_grading_part_id: null }),
                    entryFixture({ id: 109, name: 'Sokrates-Freitext', category: 'Weitere', teaching_entry_grading_part_id: null }),
                    entryFixture({ id: 110, name: 'Maturaaufgabe', teaching_entry_area_id: 11, teaching_entry_grading_part_id: 30 }),
                    entryFixture({ id: 111, name: 'Offene Frage Oberstufe', teaching_entry_area_id: 11, teaching_entry_grading_part_id: null }),
                    entryFixture({ id: 112, name: 'Offene Prüfung', fixed_properties: ['1', '2', '3', '4', '5'] }),
                ],
            }),
            ...overviewMountOptions(replace, 'Berechnung neu'),
        })

        try {
            const vm = wrapper.vm as any
            const overview = wrapper.get('.grading-overview')
            const overall = overview.get('.grading-overall')
            expect(overview.find('.grading-overview-empty').exists()).toBe(false)
            expect(overview.find('input:not([type="checkbox"]), select, textarea').exists()).toBe(false)
            expect(overview.text()).not.toContain('%')
            expect(overview.text()).not.toContain('Simulation')

            // Legacy blocks, header bundle action, Details/Auflösen/Entfernen/Zuordnung actions and legacy contributors are all gone.
            expect(overview.find('.grading-overview-header-actions').exists()).toBe(false)
            expect(overview.find('.grading-overview-blocks').exists()).toBe(false)
            expect(overview.find('[aria-label^="Details:"]').exists()).toBe(false)
            expect(overview.find('[aria-label^="Auflösen:"]').exists()).toBe(false)
            expect(overview.find('[aria-label^="Entfernen:"]').exists()).toBe(false)
            expect(overview.find('[aria-label^="Leistungsarten zuordnen:"]').exists()).toBe(false)
            expect(overview.findAll('button').map((button) => button.text())).not.toContain('Gruppen bündeln')
            expect(overall.find('.grading-overall-header button').exists()).toBe(false)
            expect(overall.findAll('button.grading-overall-contributor')).toHaveLength(0)
            expect(vm.neuOverallContributors).toEqual([])

            // Available Leistungsarten include legacy-assigned entries (all Benotung entries of the area not in a draft).
            const available = overview.get('.grading-available-panel')
            expect(available.get('.grading-available-title').text()).toBe('Verfügbare Leistungsarten')
            expect(available.get('.grading-available-hint').text()).toBe('Noch keiner neuen Teilnote zugeordnet.')
            const availableNames = () => available.findAll('.grading-available-name').map((item) => item.text())
            expect(availableNames()).toEqual([
                'Projektpräsentation', 'Fremder Teil Bezug',
                'Kurztest', 'Praktischer Auftrag mit schriftlicher Begründung', 'Mündliche Mitarbeit', 'Zusatzpunkte', 'Verwaiste Abgabe',
                'Offene Prüfung',
            ])
            expect(available.findAll('.grading-available-type').map((item) => item.text())).toEqual(['Punkte', 'Plus/Minus', 'Noten'])
            const checkboxByName = (name: string) => available.findAll('label.grading-available-option')
                .find((row: any) => row.get('.grading-available-name').text() === name)!.get<HTMLInputElement>('input[type="checkbox"]')

            const pointsCheckbox = checkboxByName('Projektpräsentation')
            const secondPointsCheckbox = checkboxByName('Fremder Teil Bezug')
            const signsCheckbox = checkboxByName('Kurztest')
            const gradesCheckbox = checkboxByName('Offene Prüfung')
            for (const checkbox of [pointsCheckbox, secondPointsCheckbox, signsCheckbox, gradesCheckbox]) {
                expect(checkbox.element.checked).toBe(false)
                expect(checkbox.element.disabled).toBe(false)
            }

            await pointsCheckbox.setValue(true)
            expect(buttonWithText(available, '(Teil-)Note erstellen')).toBeTruthy()
            expect(secondPointsCheckbox.element.disabled).toBe(false)
            expect(signsCheckbox.element.disabled).toBe(true)
            expect(gradesCheckbox.element.disabled).toBe(true)

            signsCheckbox.element.checked = true
            signsCheckbox.element.dispatchEvent(new Event('change', { bubbles: true }))
            await wrapper.vm.$nextTick()
            expect(signsCheckbox.element.checked).toBe(false)

            await secondPointsCheckbox.setValue(true)
            expect(pointsCheckbox.element.checked).toBe(true)
            expect(secondPointsCheckbox.element.checked).toBe(true)
            await secondPointsCheckbox.setValue(false)
            await pointsCheckbox.setValue(false)

            // A legacy-assigned sign entry is selectable directly as a draft candidate.
            await signsCheckbox.setValue(true)
            expect(signsCheckbox.element.checked).toBe(true)
            expect(pointsCheckbox.element.disabled).toBe(true)
            expect(gradesCheckbox.element.disabled).toBe(true)
            expect(buttonWithText(available, '(Teil-)Note erstellen').element.disabled).toBe(false)
            await signsCheckbox.setValue(false)
            await gradesCheckbox.setValue(true)
            expect(buttonWithText(available, '(Teil-)Note erstellen').element.disabled).toBe(true)
            await gradesCheckbox.setValue(false)
            expect(axiosPost).not.toHaveBeenCalled()

            for (const hiddenText of ['Ruhezeiten einhalten', 'Sokrates-Freitext', 'Oberstufenteil']) {
                expect(overview.text()).not.toContain(hiddenText)
            }

            await wrapper.findAll('.entry-area-select')[1].trigger('click')
            await wrapper.vm.$nextTick()

            expect(vm.activeAreaId).toBe(11)
            expect(vm.activeCategory).toBe('Berechnung neu')
            expect(replace).not.toHaveBeenCalled()

            const switchedOverview = wrapper.get('.grading-overview')
            expect(switchedOverview.find('.grading-overview-blocks').exists()).toBe(false)
            expect(switchedOverview.find('.grading-overall-header button').exists()).toBe(false)
            const switchedAvailable = switchedOverview.get('.grading-available-panel')
            expect(switchedAvailable.findAll('ul.grading-available-list .grading-available-name').map((item) => item.text())).toEqual([
                'Maturaaufgabe', 'Offene Frage Oberstufe',
            ])
            for (const hiddenText of [
                'Basisnote', 'Kurztest', 'Projektteil', 'Projektpräsentation', 'Verwaiste Abgabe', 'Fremder Teil Bezug',
            ]) {
                expect(switchedOverview.text()).not.toContain(hiddenText)
            }

            await wrapper.findAll('.entry-area-select')[0].trigger('click')
            const restoredCheckboxes = wrapper.findAll<HTMLInputElement>('.grading-available-list input[type="checkbox"]')
            expect(restoredCheckboxes).toHaveLength(8)
            expect(restoredCheckboxes.every((checkbox) => !checkbox.element.checked && !checkbox.element.disabled)).toBe(true)
            expect(axiosGet).not.toHaveBeenCalled()
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('keeps Berechnung neu and its available column free of false empty states while loading and when all assigned', async () => {
        setActivePinia(createPinia())
        const replace = vi.fn().mockResolvedValue(undefined)
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({
                areas: [{ id: 10, name: 'Unterstufe', grading_part_groups: [] }],
                activeAreaId: 10,
                activeCategory: 'Berechnung neu',
                isLoading: true,
                gradingParts: [],
                entries: [],
            }),
            ...overviewMountOptions(replace, 'Berechnung neu'),
        })

        try {
            const overview = wrapper.get('.grading-overview')
            expect(overview.get('#grading-overview-title').text()).toBe('Berechnung')
            expect(overview.find('.grading-overview-empty').exists()).toBe(false)
            expect(overview.find('.grading-overview-blocks').exists()).toBe(false)

            const loadingPanel = overview.get('.grading-available-panel')
            expect(loadingPanel.get('.grading-available-title').text()).toBe('Verfügbare Leistungsarten')
            expect(loadingPanel.get('.grading-available-hint').text()).toBe('Noch keiner neuen Teilnote zugeordnet.')
            expect(loadingPanel.find('.grading-available-empty').exists()).toBe(false)
            expect(loadingPanel.find('.grading-available-list').exists()).toBe(false)

            // After loading with zero entries of any kind: both columns stay visible with neutral messages, no group demand.
            await wrapper.setData({ isLoading: false })
            expect(wrapper.find('.grading-overview-empty').exists()).toBe(false)
            expect(wrapper.get('.grading-overall-copy p').text()).toBe('Noch keine Leistungsarten ausgewählt.')
            expect(wrapper.get('.grading-available-empty').text()).toBe('Für diesen Bereich gibt es noch keine Leistungsarten.')

            // Legacy assignment alone does not remove a Leistungsart from the draft candidates.
            await wrapper.setData({
                gradingParts: [{ id: 20, teaching_entry_area_id: 10, name: 'Teil A' }],
                entries: [
                    entryFixture({ id: 200, name: 'Zugeordnete Prüfung', category: 'Benotung', teaching_entry_grading_part_id: 20 }),
                    entryFixture({ id: 202, name: 'Verhaltenseintrag', category: 'Verhalten', teaching_entry_grading_part_id: null }),
                ],
            })
            let availablePanel = wrapper.get('.grading-available-panel')
            expect(availablePanel.findAll('.grading-available-name').map((item) => item.text())).toEqual(['Zugeordnete Prüfung'])
            expect(availablePanel.text()).not.toContain('Verhaltenseintrag')

            // Once every Benotung entry is claimed by a draft, the panel shows its neutral exhausted message.
            await wrapper.setData({
                areas: [{ id: 10, name: 'Unterstufe', grading_part_groups: [], partial_note_drafts: [
                    { id: 'draft-200', name: 'Teilnote Prüfung', entry_definition_ids: [200], mode: 'at_50' },
                ] }],
            })
            availablePanel = wrapper.get('.grading-available-panel')
            expect(availablePanel.get('.grading-available-empty').text()).toBe('Keine weiteren Leistungsarten verfügbar.')
            expect(availablePanel.find('.grading-available-list').exists()).toBe(false)
            expect(wrapper.find('.grading-overview-blocks').exists()).toBe(false)

            // A second unassigned Benotung entry remains available and is the only checkbox shown.
            await wrapper.setData({
                entries: [
                    entryFixture({ id: 200, name: 'Zugeordnete Prüfung', category: 'Benotung', teaching_entry_grading_part_id: 20 }),
                    entryFixture({ id: 201, name: 'Lose Leistungsart', category: 'Benotung', teaching_entry_grading_part_id: null }),
                    entryFixture({ id: 202, name: 'Verhaltenseintrag', category: 'Verhalten', teaching_entry_grading_part_id: null }),
                ],
            })
            const availableList = wrapper.get('.grading-available-panel .grading-available-list')
            expect(availableList.findAll('li .grading-available-name').map((item) => item.text())).toEqual(['Lose Leistungsart'])
            expect(wrapper.find('.grading-available-empty').exists()).toBe(false)
        } finally {
            wrapper.unmount()
        }
    })

    it('saves a separate partial note on the server and opens its settings from the new overall grade', async () => {
        const pinia = createPinia()
        setActivePinia(pinia)
        const adminStore = useAdminStore(pinia)
        adminStore.config = { user: { id: 7 }, selected_school: { id: 8 }, selected_schoolyear: { id: 9 } } as any
        let browserDraft: string | null = null
        let serverDrafts: any[] = []
        const draftId = 'c48c7783-151b-4f4c-ab07-d9f851a86746'
        const setItem = vi.fn()
        const post = vi.fn()
        const put = vi.fn(async (_url, payload) => {
            serverDrafts = [{ ...payload, id: draftId, entry_definition_ids: [...payload.entry_definition_ids].sort() }]
            return { data: { data: { id: 10, partial_note_drafts: serverDrafts } } }
        })
        vi.stubGlobal('localStorage', { getItem: () => browserDraft, setItem })
        vi.stubGlobal('axios', { post, put })
        const replace = vi.fn().mockResolvedValue(undefined)
        const options = overviewMountOptions(replace, 'Berechnung neu')
        const mountDraft = () => shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({
                activeCategory: 'Berechnung neu',
                activeAreaId: 10,
                simulationAdminStore: adminStore,
                areas: [{ id: 10, name: 'Unterstufe', grading_part_groups: [], partial_note_drafts: serverDrafts }],
                entries: [
                    entryFixture({ id: 101, name: 'Auftrag A', properties_mode: 'points', maximum_points: 10 }),
                    entryFixture({ id: 102, name: 'Auftrag B', properties_mode: 'points', maximum_points: 15 }),
                    entryFixture({ id: 103, name: 'Aufgabe C', properties_mode: 'points', maximum_points: 15 }),
                    entryFixture({ id: 104, name: 'Mitarbeit', properties_mode: 'plus_minus' }),
                ],
            }),
            global: {
                ...options.global,
                stubs: {
                    ...options.global.stubs,
                    'v-dialog': defineComponent({
                        props: { modelValue: Boolean, persistent: Boolean },
                        template: '<div v-if="modelValue" role="dialog" :data-persistent="persistent"><slot /></div>',
                    }),
                    'v-text-field': defineComponent({
                            props: { modelValue: [String, Number] },
                        emits: ['update:modelValue'],
                        template: '<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)">',
                    }),
                },
            },
        })
        let wrapper = mountDraft()
        const open = async () => buttonWithText(wrapper.get('.grading-available-panel'), '(Teil-)Note erstellen').trigger('click')
        const openSaved = async () => contributorButtonByName(wrapper.get('.grading-overall'), 'Aufträge').trigger('click')
        const checkbox = (id: number) => wrapper.get<HTMLInputElement>(`.grading-available-panel input[value="${id}"]`)
        const dialog = () => wrapper.get('[role="dialog"]')
        const entryToggle = (name: string) => buttonWithText(dialog().get('[aria-labelledby="partial-note-entries-title"] [role="group"]'), name)
        const mode = (name: string) => {
            const label = dialog().findAll('label').find((item) => item.text().includes(name))
            expect(label, `Expected mode "${name}"`).toBeDefined()
            return label!.get<HTMLInputElement>('input[type="radio"]')
        }
        const percentage = () => dialog().get<HTMLInputElement>('[aria-label="Positivgrenze in Prozent"], [label="Positivgrenze in Prozent"]')
        const percentGrade = (grade: number) => dialog().get<HTMLInputElement>(
            `[aria-label="Untergrenze für Note ${grade} in Prozent"], [label="Untergrenze für Note ${grade} in Prozent"]`,
        )
        const points = (grade: number) => dialog().get<HTMLInputElement>(
            `[aria-label="Untergrenze für Note ${grade} in Punkten"], [label="Untergrenze für Note ${grade} in Punkten"]`,
        )
        const save = async () => {
            const saveButton = buttonWithText(dialog(), 'Speichern')
            expect(saveButton.element.disabled).toBe(false)
            await saveButton.trigger('click')
        }

        try {
            await checkbox(102).setValue(true)
            await checkbox(101).setValue(true)
            browserDraft = JSON.stringify({ mode: 'custom_percent', percent: 40 })
            await open()
            expect(dialog().find('section[aria-labelledby="partial-note-rule-summary-title"]').exists()).toBe(false)
            expect(dialog().find('button[aria-label="Berechnungsregel bearbeiten"]').exists()).toBe(false)
            expect(percentage().element.value).toBe('40')
            expect(percentGrade(3).element.value).toBe('55')
            expect(percentGrade(2).element.value).toBe('70')
            expect(percentGrade(1).element.value).toBe('85')
            await percentGrade(1).setValue('')
            await percentGrade(2).setValue('')
            await percentGrade(3).setValue('60')
            await buttonWithText(dialog(), 'Rest berechnen').trigger('click')
            expect(percentGrade(1).element.value).toBe('86,67')
            expect(percentGrade(2).element.value).toBe('73,33')
            expect(percentGrade(3).element.value).toBe('60')
            expect(percentage().element.value).toBe('40')
            await buttonWithText(dialog(), 'Abbrechen').trigger('click')
            browserDraft = null
            await open()
            expect(dialog().attributes('data-persistent')).toBe('true')
            expect(dialog().find('section[aria-labelledby="partial-note-rule-summary-title"]').exists()).toBe(false)
            const nameInput = dialog().get<HTMLInputElement>('input[aria-label="Name der Teilnote"]')
            expect(nameInput.element.value).toBe('')
            expect(buttonWithText(dialog(), 'Speichern').element.disabled).toBe(true)
            await nameInput.setValue('Aufträge')
            expect(entryToggle('Auftrag A').attributes('aria-pressed')).toBe('true')
            expect(entryToggle('Aufgabe C').attributes('aria-pressed')).toBe('false')
            expect(dialog().text()).not.toContain('Mitarbeit')
            expect(mode('Positiv ab 50 %').element.checked).toBe(true)
            await mode('Positiv über 50 %').setValue(true)
            expect(mode('Positiv über 50 %').element.checked).toBe(true)
            await mode('Positiv ab eigener Prozentgrenze').setValue(true)
            expect(percentGrade(1).element.value).toBe('85')
            expect(percentGrade(2).element.value).toBe('70')
            expect(percentGrade(3).element.value).toBe('55')
            expect(percentage().element.value).toBe('40')
            expect(buttonWithText(dialog(), 'Rest berechnen').element.disabled).toBe(true)
            await percentGrade(1).setValue('')
            await percentGrade(3).setValue('')
            await percentage().setValue('101')
            expect(buttonWithText(dialog(), 'Speichern').element.disabled).toBe(true)
            expect(setItem).not.toHaveBeenCalled()
            await percentage().setValue('52,5')
            await percentGrade(2).setValue('0x50')
            expect(buttonWithText(dialog(), 'Rest berechnen').element.disabled).toBe(true)
            await percentGrade(2).setValue('51')
            expect(dialog().text()).toContain('Die Untergrenze für Note 4 muss niedriger sein als die für Note 2.')
            expect(buttonWithText(dialog(), 'Rest berechnen').element.disabled).toBe(true)
            await percentGrade(2).setValue('82,5')
            expect(buttonWithText(dialog(), 'Speichern').element.disabled).toBe(true)
            await buttonWithText(dialog(), 'Rest berechnen').trigger('click')
            expect(percentGrade(1).element.value).toBe('91,25')
            expect(percentGrade(2).element.value).toBe('82,5')
            expect(percentGrade(3).element.value).toBe('67,5')
            expect(percentage().element.value).toBe('52,5')
            expect(buttonWithText(dialog(), 'Rest berechnen').element.disabled).toBe(true)
            expect(setItem).not.toHaveBeenCalled()
            await percentGrade(1).setValue('93')
            await percentGrade(3).setValue('')
            await mode('Positiv über 50 %').setValue(true)
            await mode('Positiv ab eigener Prozentgrenze').setValue(true)
            expect(percentGrade(1).element.value).toBe('93')
            expect(percentGrade(3).element.value).toBe('67,5')
            put.mockRejectedValueOnce(new Error('Server unavailable'))
            await save()
            expect(dialog().text()).toContain('Die Teilnote konnte nicht gespeichert werden.')
            expect(percentage().element.value).toBe('52,5')
            expect(wrapper.get('.grading-overall').text()).toContain('Noch keine Leistungsarten ausgewählt.')
            await save()
            await vi.waitFor(() => expect(wrapper.find('[role="dialog"]').exists()).toBe(false))
            expect(put).toHaveBeenCalledTimes(2)
            expect(put).toHaveBeenLastCalledWith('/api/admin/teaching/entry_areas/10/partial-note-drafts', {
                name: 'Aufträge',
                entry_definition_ids: [102, 101],
                mode: 'custom_percent',
                thresholds: { 1: 93, 2: 82.5, 3: 67.5, 4: 52.5 },
            })
            expect(contributorButtonByName(wrapper.get('.grading-overall'), 'Aufträge')).toBeTruthy()
            expect(wrapper.get('.grading-overall').text()).not.toContain('Teilnoten für die neue Berechnung vorbereitet.')
            expect(wrapper.get('.grading-overall-contributor-entries').text()).toBe('Auftrag A · Auftrag B')
            expect(wrapper.find('.grading-available-list input[value="101"]').exists()).toBe(false)
            expect(wrapper.find('.grading-available-list input[value="103"]').exists()).toBe(true)

            wrapper.unmount()
            wrapper = mountDraft()
            const ruleSummary = () => dialog().get('section[aria-labelledby="partial-note-rule-summary-title"]')
            const rulePencil = () => ruleSummary().get('button[aria-label="Berechnungsregel bearbeiten"]')
            await openSaved()
            expect(dialog().text()).toContain('Typ: Punkte')
            expect(ruleSummary().get('h3').text()).toBe('Positiv ab eigener Prozentgrenze')
            expect(ruleSummary().findAll('dl > div').map((row) => [row.get('dt').text(), row.get('dd').text()])).toEqual([
                ['Note 1', 'ab 93 %'],
                ['Note 2', 'ab 82,5 %'],
                ['Note 3', 'ab 67,5 %'],
                ['Note 4', 'ab 52,5 %'],
                ['Note 5', 'unter 52,5 %'],
            ])
            expect(ruleSummary().findAll('button')).toHaveLength(1)
            const modeRadios = dialog().findAll<HTMLInputElement>('input[name="partial-note-mode"]')
            expect(modeRadios).toHaveLength(4)
            expect(modeRadios.every((radio) => !radio.element.disabled)).toBe(true)
            expect(mode('Positiv ab eigener Prozentgrenze').element.checked).toBe(true)
            const radiosElement = dialog().get('[aria-label="Variante der Notengrenzen"]').element
            expect(radiosElement.compareDocumentPosition(ruleSummary().element) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
            expect(dialog().text()).not.toContain('Rest berechnen')
            expect(dialog().find('[aria-label="Positivgrenze in Prozent"]').exists()).toBe(false)
            expect(dialog().get<HTMLInputElement>('input[aria-label="Name der Teilnote"]').element.disabled).toBe(false)
            await rulePencil().trigger('click')
            expect(dialog().find('section[aria-labelledby="partial-note-rule-summary-title"]').exists()).toBe(false)
            expect(mode('Positiv ab eigener Prozentgrenze').element.checked).toBe(true)
            expect(percentGrade(1).element.value).toBe('93')
            expect(percentGrade(2).element.value).toBe('82,5')
            expect(percentGrade(3).element.value).toBe('67,5')
            expect(percentage().element.value).toBe('52,5')
            await percentage().setValue('65')
            await buttonWithText(dialog(), 'Abbrechen').trigger('click')
            await openSaved()
            expect(ruleSummary().findAll('dd').map((item) => item.text())[3]).toBe('ab 52,5 %')
            expect(dialog().find('[aria-label="Positivgrenze in Prozent"]').exists()).toBe(false)
            await rulePencil().trigger('click')
            expect(percentage().element.value).toBe('52,5')
            await entryToggle('Auftrag A').trigger('click')
            await entryToggle('Auftrag B').trigger('click')
            expect(dialog().text()).toContain('Typ: Punkte')
            expect(buttonWithText(dialog(), 'Speichern').element.disabled).toBe(true)
            await entryToggle('Auftrag A').trigger('click')
            await entryToggle('Aufgabe C').trigger('click')
            expect(entryToggle('Auftrag B').attributes('aria-pressed')).toBe('false')
            expect(entryToggle('Aufgabe C').attributes('aria-pressed')).toBe('true')

            await mode('Eigene Punktegrenzen').setValue(true)
            await points(4).setValue('abc')
            expect(dialog().text()).toContain('Gib für Note 4 eine gültige Punktzahl über 0 ein.')
            await points(4).setValue('26')
            expect(dialog().text()).toContain('Die Untergrenze für Note 4 darf 25 Punkte nicht überschreiten.')
            await points(3).setValue('18')
            await points(4).setValue('20')
            expect(dialog().text()).toContain('Die Untergrenze für Note 4 muss niedriger sein als die für Note 3.')
            await points(3).setValue('')
            await points(1).setValue('20')
            expect(dialog().text()).toContain('Die Untergrenze für Note 4 muss niedriger sein als die für Note 1.')
            await points(4).setValue('14')
            expect(dialog().text()).toContain('Bitte die Untergrenzen für alle vier Noten eingeben.')
            for (const [grade, value] of [[1, '24,5'], [2, '21'], [3, '18'], [4, '14']] as const) {
                await points(grade).setValue(value)
            }
            await points(2).setValue('24,5')
            expect(buttonWithText(dialog(), 'Speichern').element.disabled).toBe(true)
            await points(2).setValue('21')
            await points(1).setValue('26')
            expect(buttonWithText(dialog(), 'Speichern').element.disabled).toBe(true)
            await points(1).setValue('24,5')
            await save()
            await vi.waitFor(() => expect(wrapper.find('[role="dialog"]').exists()).toBe(false))
            expect(put).toHaveBeenLastCalledWith('/api/admin/teaching/entry_areas/10/partial-note-drafts', {
                id: draftId,
                name: 'Aufträge',
                entry_definition_ids: [101, 103],
                mode: 'custom_points',
                thresholds: { 1: 24.5, 2: 21, 3: 18, 4: 14 },
            })
            expect(wrapper.get('.grading-overall-contributor-entries').text()).toBe('Aufgabe C · Auftrag A')
            await openSaved()
            expect(ruleSummary().get('h3').text()).toBe('Eigene Punktegrenzen')
            expect(ruleSummary().findAll('dt').map((item) => item.text())).toEqual(['Note 1', 'Note 2', 'Note 3', 'Note 4', 'Note 5'])
            expect(ruleSummary().findAll('dd').map((item) => item.text())).toEqual([
                'ab 24,5 Punkte', 'ab 21 Punkte', 'ab 18 Punkte', 'ab 14 Punkte', 'unter 14 Punkte',
            ])
            expect(entryToggle('Auftrag B').attributes('aria-pressed')).toBe('false')
            expect(entryToggle('Aufgabe C').attributes('aria-pressed')).toBe('true')
            expect(dialog().findAll('input[name="partial-note-mode"]')).toHaveLength(4)
            expect(mode('Eigene Punktegrenzen').element.checked).toBe(true)
            expect(dialog().find('[aria-label="Untergrenze für Note 1 in Punkten"]').exists()).toBe(false)
            await rulePencil().trigger('click')
            expect(mode('Eigene Punktegrenzen').element.checked).toBe(true)
            expect(points(1).element.value).toBe('24,5')
            expect(points(4).element.value).toBe('14')
            await buttonWithText(dialog(), 'Abbrechen').trigger('click')

            await wrapper.setData({ activeCategory: 'Berechnung' })
            expect(wrapper.find('.grading-overall').exists()).toBe(false)
            expect(serverDrafts).toHaveLength(1)
            expect(post).not.toHaveBeenCalled()
            expect(setItem).not.toHaveBeenCalled()
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('offers and persists the two Plus-Minus roles without showing percentage settings or other entry types', async () => {
        setActivePinia(createPinia())
        const draftId = 'c48c7783-151b-4f4c-ab07-d9f851a86746'
        const targetDraft = { id: 'target-role-note', name: 'Bestehende Zielnote', entry_definition_ids: [104], mode: 'at_50' }
        const serverDrafts: any[] = [{ ...targetDraft }]
        const put = vi.fn(async (_url, payload) => {
            const saved = { ...payload, id: payload.id ?? draftId }
            const index = serverDrafts.findIndex((draft) => draft.id === saved.id)
            if (index >= 0) serverDrafts.splice(index, 1, saved)
            else serverDrafts.push(saved)
            return { data: { data: { id: 10, partial_note_drafts: serverDrafts.map((draft) => ({ ...draft })) } } }
        })
        vi.stubGlobal('axios', { put })
        const { global } = overviewMountOptions(vi.fn(), 'Berechnung neu')
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({
                activeCategory: 'Berechnung neu',
                activeAreaId: 10,
                areas: [{ id: 10, name: 'Unterstufe', partial_note_drafts: serverDrafts }],
                entries: [
                    entryFixture({ id: 101, name: 'Mitarbeit', properties_mode: 'plus_minus' }),
                    entryFixture({ id: 102, name: 'Typewriter', properties_mode: 'free', fixed_properties: ['+', '−', '0'] }),
                    entryFixture({ id: 103, name: 'Punkteauftrag', properties_mode: 'points', maximum_points: 10 }),
                    entryFixture({ id: 104, name: 'Basisaufgabe', properties_mode: 'points', maximum_points: 20 }),
                ],
            }),
            global: {
                ...global,
                stubs: {
                    ...global.stubs,
                    'v-text-field': defineComponent({
                        props: { modelValue: [String, Number] },
                        emits: ['update:modelValue'],
                        template: '<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)">',
                    }),
                },
            },
        })

        try {
            const available = wrapper.get('.grading-available-panel')
            await available.get('input[value="101"]').setValue(true)
            await available.get('input[value="102"]').setValue(true)
            await buttonWithText(available, '(Teil-)Note erstellen').trigger('click')

            const dialog = () => wrapper.get('[role="dialog"]')
            const roles = () => dialog().get('[aria-label="Rolle der Plus-Minus-Bewertung"]')
            expect(roles().findAll('label').map((label) => label.text())).toEqual(['Eigene Note', 'Beeinflusst andere Note'])
            expect(dialog().text()).not.toContain('Punkteauftrag')
            expect(dialog().text()).not.toContain('Positiv ab 50 %')
            expect(dialog().find('#partial-note-target-title').exists()).toBe(false)
            await dialog().get('input[aria-label="Name der Teilnote"]').setValue('Mitarbeitsregel')
            await roles().get('input[value="sign_adjust"]').setValue(true)
            expect(dialog().get('#partial-note-target-title').text()).toBe('Welche Note soll beeinflusst werden?')
            expect(dialog().find('input[name="partial-note-target"]').exists()).toBe(false)
            const targetCard = () => targetCardByName(dialog(), 'Bestehende Zielnote')
            expect(targetCardSection(dialog()).get('[role="group"]').classes()).toContain('grading-group-options')
            expect(targetCard().element.tagName).toBe('BUTTON')
            expect(targetCard().attributes('type')).toBe('button')
            expect(targetCard().attributes('aria-pressed')).toBe('false')
            expect(targetCard().get('.grading-group-option-icon').attributes('icon')).toBe('mdi-target')
            expect(adjustmentSection(dialog()).exists()).toBe(false)
            expect(buttonWithText(dialog(), 'Speichern').element.disabled).toBe(true)
            await targetCard().trigger('click')
            expect(targetCard().attributes('aria-pressed')).toBe('true')
            expect(targetCard().classes()).toContain('grading-group-option--selected')
            expect(targetCard().get('.grading-group-option-icon').attributes('icon')).toBe('mdi-check')
            expect(adjustmentMethodCard(dialog()).attributes('aria-pressed')).toBe('false')
            expect(adjustmentPercentInput(dialog()).exists()).toBe(false)
            expect(adjustmentPercentPencil(dialog()).exists()).toBe(false)
            expect(buttonWithText(dialog(), 'Speichern').element.disabled).toBe(true)
            await adjustmentMethodCard(dialog()).trigger('click')
            expect(adjustmentMethodCard(dialog()).attributes('aria-pressed')).toBe('true')
            expect(adjustmentPercentValue(dialog()).text()).toBe('5 Prozentpunkte')
            expect(adjustmentPercentInput(dialog()).exists()).toBe(false)
            expect(dialog().text()).not.toContain('18 von 30')
            expect(dialog().text()).not.toContain('Der Saldo wirkt')
            expect(buttonWithText(dialog(), 'Speichern').element.disabled).toBe(false)
            await buttonWithText(dialog(), 'Speichern').trigger('click')

            const endpoint = '/api/admin/teaching/entry_areas/10/partial-note-drafts'
            const draft = {
                name: 'Mitarbeitsregel',
                entry_definition_ids: [101, 102],
                mode: 'sign_adjust',
                target_partial_note_id: 'target-role-note',
                adjustment_method: 'earned_points_percent',
                adjustment_percent: 5,
            }
            await vi.waitFor(() => expect(wrapper.find('[role="dialog"]').exists()).toBe(false))
            expect(put).toHaveBeenLastCalledWith(endpoint, draft)
            await contributorButtonByName(wrapper.get('.grading-overall'), 'Mitarbeitsregel').trigger('click')
            expect(dialog().text()).toContain('Typ: Plus/Minus')
            expect(dialog().find('section[aria-labelledby="partial-note-rule-summary-title"]').exists()).toBe(false)
            expect(dialog().find('button[aria-label="Berechnungsregel bearbeiten"]').exists()).toBe(false)
            expect(roles().get<HTMLInputElement>('input[value="sign_adjust"]').element.checked).toBe(true)
            expect(targetCard().attributes('aria-pressed')).toBe('true')
            expect(adjustmentMethodCard(dialog()).attributes('aria-pressed')).toBe('true')
            expect(adjustmentPercentValue(dialog()).text()).toBe('5 Prozentpunkte')
            expect(adjustmentPercentInput(dialog()).exists()).toBe(false)
            expect(buttonWithText(dialog(), 'Speichern').element.disabled).toBe(false)
            await roles().get('input[value="sign_grade"]').setValue(true)
            expect(dialog().find('#partial-note-target-title').exists()).toBe(false)
            expect(adjustmentSection(dialog()).exists()).toBe(false)
            expect(buttonWithText(dialog(), 'Speichern').element.disabled).toBe(true)
            await dialog().get('input[name="partial-note-sign-method"][value="balance_thresholds"]').setValue(true)
            expect(dialog().text()).not.toContain('Beispiel mit +1/-1:')
            for (const [grade, value] of [[1, '5'], [2, '4'], [3, '3'], [4, '2']] as const) {
                await dialog().get(`input[aria-label="Untergrenze für Note ${grade} im Saldo"]`).setValue(value)
            }
            expect(dialog().text()).toContain('Beispiel mit +1/-1: 3 Plus und 2 Minus → Saldo +1 · Note 5')
            await dialog().get('input[aria-label="Untergrenze für Note 4 im Saldo"]').setValue('1')
            expect(dialog().text()).toContain('Beispiel mit +1/-1: 3 Plus und 2 Minus → Saldo +1 · Note 4')
            await buttonWithText(dialog(), 'Speichern').trigger('click')
            await vi.waitFor(() => expect(wrapper.find('[role="dialog"]').exists()).toBe(false))
            expect(put).toHaveBeenLastCalledWith(endpoint, {
                id: draftId,
                name: 'Mitarbeitsregel',
                entry_definition_ids: [101, 102],
                mode: 'sign_grade',
                thresholds: { 1: 5, 2: 4, 3: 3, 4: 1 },
            })
            expect(put.mock.calls.at(-1)?.[1]).not.toHaveProperty('adjustment_method')
            expect(put.mock.calls.at(-1)?.[1]).not.toHaveProperty('adjustment_percent')
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('requires selecting Saldo mit Notengrenzen and only edits saved thresholds after clicking the pencil', async () => {
        setActivePinia(createPinia())
        const draftId = 'a6d23c80-3d0e-4d58-8b79-1f62f41f0d11'
        const legacyDraft = { id: 'legacy-sign', name: 'Alte Saldo-Regel', entry_definition_ids: [101], mode: 'sign_grade' }
        const targetDraft = {
            id: 'target-saldo-note',
            name: 'Saldo Zielnote',
            entry_definition_ids: [103],
            mode: 'sign_grade',
            thresholds: { 1: 4, 2: 2, 3: 0, 4: -2 },
        }
        const pointTargetDraft = {
            id: 'target-point-note',
            name: 'Punkt Zielnote',
            entry_definition_ids: [104],
            mode: 'at_50',
        }
        const serverDrafts: any[] = [{ ...legacyDraft }, targetDraft, pointTargetDraft]
        const put = vi.fn(async (_url, payload) => {
            const saved = { ...payload, id: payload.id ?? draftId }
            const index = serverDrafts.findIndex((draft) => draft.id === saved.id)
            if (index >= 0) serverDrafts.splice(index, 1, saved)
            else serverDrafts.push(saved)
            return { data: { data: { id: 10, partial_note_drafts: serverDrafts.map((draft) => ({ ...draft })) } } }
        })
        vi.stubGlobal('axios', { put })
        const { global } = overviewMountOptions(vi.fn(), 'Berechnung neu')
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({
                activeCategory: 'Berechnung neu',
                activeAreaId: 10,
                areas: [{ id: 10, name: 'Unterstufe', partial_note_drafts: serverDrafts }],
                entries: [
                    entryFixture({ id: 101, name: 'Mitarbeit', properties_mode: 'plus_minus' }),
                    entryFixture({ id: 102, name: 'Typewriter', properties_mode: 'free', fixed_properties: ['+', '−', '0'] }),
                    entryFixture({ id: 103, name: 'Kursplus', properties_mode: 'plus_minus' }),
                    entryFixture({ id: 104, name: 'Punktaufgabe', properties_mode: 'points', maximum_points: 20 }),
                ],
            }),
            global: {
                ...global,
                stubs: {
                    ...global.stubs,
                    'v-text-field': defineComponent({
                        props: { modelValue: [String, Number] },
                        emits: ['update:modelValue'],
                        template: '<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)">',
                    }),
                },
            },
        })

        const endpoint = '/api/admin/teaching/entry_areas/10/partial-note-drafts'
        const dialog = () => wrapper.get('[role="dialog"]')
        const roles = () => dialog().get('[aria-label="Rolle der Plus-Minus-Bewertung"]')
        const saldoChoice = () => dialog().find<HTMLInputElement>('input[name="partial-note-sign-method"][value="balance_thresholds"]')
        const saldoSection = () => dialog().find('section[aria-labelledby="partial-note-sign-thresholds-title"]')
        const saldoSummary = () => dialog().get('section[aria-labelledby="partial-note-rule-summary-title"]')
        const saldoSummaryPencil = () => saldoSummary().get('button[aria-label="Berechnungsregel bearbeiten"]')
        const openSaved = () => contributorButtonByName(wrapper.get('.grading-overall'), 'Alte Saldo-Regel').trigger('click')
        const saldo = (grade: number) => dialog().get<HTMLInputElement>(`input[aria-label="Untergrenze für Note ${grade} im Saldo"]`)
        const saveButton = () => buttonWithText(dialog(), 'Speichern')
        const fillSaldo = async (values: string[]) => {
            for (const [index, value] of values.entries()) {
                await saldo(index + 1).setValue(value)
            }
        }

        try {
            // Existing drafts without thresholds require a method selection before opening the fields.
            await contributorButtonByName(wrapper.get('.grading-overall'), 'Alte Saldo-Regel').trigger('click')
            expect(dialog().find('section[aria-labelledby="partial-note-rule-summary-title"]').exists()).toBe(false)
            expect(dialog().text()).toContain('Typ: Plus/Minus')
            expect(roles().get<HTMLInputElement>('input[value="sign_grade"]').element.checked).toBe(true)
            expect(saldoChoice().element.checked).toBe(false)
            expect(saldoSection().exists()).toBe(false)
            expect(dialog().text()).toContain('Wähle eine Berechnungsart für die eigene Note.')
            expect(saveButton().element.disabled).toBe(true)

            // A sign_grade target stays visible and selectable, but blocks the earned-points method and saving.
            await roles().get('input[value="sign_adjust"]').setValue(true)
            expect(saldoChoice().exists()).toBe(false)
            const saldoTargetCard = () => targetCardByName(dialog(), 'Saldo Zielnote')
            const pointTargetCard = () => targetCardByName(dialog(), 'Punkt Zielnote')
            expect(saldoTargetCard().attributes('aria-pressed')).toBe('false')
            expect(adjustmentSection(dialog()).exists()).toBe(false)
            expect(saveButton().element.disabled).toBe(true)
            await saldoTargetCard().trigger('click')
            expect(saldoTargetCard().attributes('aria-pressed')).toBe('true')
            expect(adjustmentSection(dialog()).exists()).toBe(true)
            expect(adjustmentMethodCard(dialog()).element.disabled).toBe(true)
            expect(adjustmentMethodCard(dialog()).attributes('aria-pressed')).toBe('false')
            expect(adjustmentPercentInput(dialog()).exists()).toBe(false)
            expect(adjustmentPercentPencil(dialog()).exists()).toBe(false)
            expect(adjustmentSection(dialog()).text()).not.toContain('Nur mit einer Punkte-Teilnote als Ziel.')
            expect(dialog().text().split('Nur mit einer Punkte-Teilnote als Ziel.').length - 1).toBe(1)
            expect(dialog().get('p.form-error').text()).toBe('Nur mit einer Punkte-Teilnote als Ziel.')
            expect(saveButton().element.disabled).toBe(true)
            await (wrapper.vm as any).savePartialNote()
            expect(put).not.toHaveBeenCalled()

            // A point target enables the explicitly selectable adjustment method and saves without thresholds.
            await pointTargetCard().trigger('click')
            expect(pointTargetCard().attributes('aria-pressed')).toBe('true')
            expect(saldoTargetCard().attributes('aria-pressed')).toBe('false')
            expect(adjustmentMethodCard(dialog()).element.disabled).toBe(false)
            expect(adjustmentMethodCard(dialog()).attributes('aria-pressed')).toBe('false')
            expect(adjustmentPercentInput(dialog()).exists()).toBe(false)
            expect(adjustmentPercentPencil(dialog()).exists()).toBe(false)
            expect(saveButton().element.disabled).toBe(true)
            await adjustmentMethodCard(dialog()).trigger('click')
            expect(adjustmentMethodCard(dialog()).attributes('aria-pressed')).toBe('true')
            expect(adjustmentPercentValue(dialog()).text()).toBe('5 Prozentpunkte')
            expect(adjustmentPercentInput(dialog()).exists()).toBe(false)
            expect(saveButton().element.disabled).toBe(false)
            await saveButton().trigger('click')
            await vi.waitFor(() => expect(wrapper.find('[role="dialog"]').exists()).toBe(false))
            expect(put).toHaveBeenLastCalledWith(endpoint, {
                id: 'legacy-sign',
                name: 'Alte Saldo-Regel',
                entry_definition_ids: [101],
                mode: 'sign_adjust',
                target_partial_note_id: 'target-point-note',
                adjustment_method: 'earned_points_percent',
                adjustment_percent: 5,
            })
            expect(put.mock.calls.at(-1)?.[1]).not.toHaveProperty('thresholds')

            // Saved sign_adjust never shows a summary; switching back to sign_grade lets the user choose the balance method.
            await contributorButtonByName(wrapper.get('.grading-overall'), 'Alte Saldo-Regel').trigger('click')
            expect(dialog().find('section[aria-labelledby="partial-note-rule-summary-title"]').exists()).toBe(false)
            expect(dialog().find('button[aria-label="Berechnungsregel bearbeiten"]').exists()).toBe(false)
            expect(roles().get<HTMLInputElement>('input[value="sign_adjust"]').element.checked).toBe(true)
            expect(pointTargetCard().attributes('aria-pressed')).toBe('true')
            expect(adjustmentMethodCard(dialog()).attributes('aria-pressed')).toBe('true')
            expect(adjustmentPercentValue(dialog()).text()).toBe('5 Prozentpunkte')
            expect(adjustmentPercentInput(dialog()).exists()).toBe(false)
            await roles().get('input[value="sign_grade"]').setValue(true)
            expect(dialog().find('#partial-note-target-title').exists()).toBe(false)
            expect(saldoChoice().element.checked).toBe(false)
            await saldoChoice().setValue(true)
            expect(saldoSection().exists()).toBe(true)

            // Missing, equal, wrongly ordered and non-integer boundaries block saving.
            expect(saveButton().element.disabled).toBe(true)
            await fillSaldo(['3', '0', '-1', ''])
            expect(dialog().text()).toContain('Bitte alle vier Saldo-Grenzen eingeben.')
            expect(saveButton().element.disabled).toBe(true)
            await fillSaldo(['3', '0', '0', '-1'])
            expect(dialog().text()).toContain('mehr Saldo')
            expect(saveButton().element.disabled).toBe(true)
            await fillSaldo(['1', '3', '0', '-1'])
            expect(saveButton().element.disabled).toBe(true)
            await fillSaldo(['3', '1,5', '0', '-1'])
            expect(dialog().text()).toContain('ganze Saldo-Zahlen')
            expect(saveButton().element.disabled).toBe(true)

            // Valid negative and zero values pass and survive role switches inside the dialog.
            await fillSaldo(['3', '0', '-1', '-3'])
            expect(saveButton().element.disabled).toBe(false)
            await roles().get('input[value="sign_adjust"]').setValue(true)
            expect(saldoSection().exists()).toBe(false)
            await roles().get('input[value="sign_grade"]').setValue(true)
            expect(saldo(1).element.value).toBe('3')
            expect(saldo(2).element.value).toBe('0')
            expect(saldo(3).element.value).toBe('-1')
            expect(saldo(4).element.value).toBe('-3')
            await saveButton().trigger('click')
            await vi.waitFor(() => expect(wrapper.find('[role="dialog"]').exists()).toBe(false))
            expect(put).toHaveBeenLastCalledWith(endpoint, {
                id: 'legacy-sign',
                name: 'Alte Saldo-Regel',
                entry_definition_ids: [101],
                mode: 'sign_grade',
                thresholds: { 1: 3, 2: 0, 3: -1, 4: -3 },
            })
            expect(put.mock.calls.at(-1)?.[1]).not.toHaveProperty('target_partial_note_id')
            expect(put.mock.calls.at(-1)?.[1]).not.toHaveProperty('adjustment_method')
            expect(put.mock.calls.at(-1)?.[1]).not.toHaveProperty('adjustment_percent')

            // Saved Saldo summary sits below the unchanged role radios and hides only method/fields until pencil click.
            await openSaved()
            expect(dialog().text()).toContain('Typ: Plus/Minus')
            expect(saldoSummary().get('h3').text()).toBe('Saldo mit Notengrenzen')
            expect(roles().get<HTMLInputElement>('input[value="sign_grade"]').element.checked).toBe(true)
            expect(roles().get<HTMLInputElement>('input[value="sign_adjust"]').element.checked).toBe(false)
            expect(roles().element.compareDocumentPosition(saldoSummary().element) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
            expect(saldoChoice().exists()).toBe(false)
            expect(saldoSection().exists()).toBe(false)
            expect(saldoSummary().findAll('dd').map((item) => item.text())).toEqual(['ab +3', 'ab 0', 'ab -1', 'ab -3', 'unter -3'])

            await saldoSummaryPencil().trigger('click')
            expect(roles().get<HTMLInputElement>('input[value="sign_grade"]').element.checked).toBe(true)
            expect(roles().get<HTMLInputElement>('input[value="sign_adjust"]').element.checked).toBe(false)
            expect(saldoChoice().element.checked).toBe(true)
            expect(saldoSection().exists()).toBe(true)
            expect(saldo(1).element.value).toBe('3')
            expect(saldo(2).element.value).toBe('0')
            expect(saldo(3).element.value).toBe('-1')
            expect(saldo(4).element.value).toBe('-3')
            await saldo(1).setValue('4')
            await saveButton().trigger('click')
            await vi.waitFor(() => expect(wrapper.find('[role="dialog"]').exists()).toBe(false))
            await openSaved()
            expect(saldoSummary().findAll('dd')[0].text()).toBe('ab +4')
            expect(saldoSection().exists()).toBe(false)

            await roles().get('input[value="sign_adjust"]').setValue(true)
            expect(dialog().find('#partial-note-target-title').exists()).toBe(true)
            expect(adjustmentSection(dialog()).exists()).toBe(false)
            expect(saveButton().element.disabled).toBe(true)
            expect(saldoTargetCard().attributes('aria-pressed')).toBe('false')
            await saldoTargetCard().trigger('click')
            expect(saldoTargetCard().attributes('aria-pressed')).toBe('true')
            expect(adjustmentMethodCard(dialog()).element.disabled).toBe(true)
            expect(saveButton().element.disabled).toBe(true)
            await pointTargetCard().trigger('click')
            expect(pointTargetCard().attributes('aria-pressed')).toBe('true')
            expect(adjustmentMethodCard(dialog()).attributes('aria-pressed')).toBe('false')
            expect(saveButton().element.disabled).toBe(true)
            await adjustmentMethodCard(dialog()).trigger('click')
            expect(saveButton().element.disabled).toBe(false)
            await saveButton().trigger('click')
            await vi.waitFor(() => expect(wrapper.find('[role="dialog"]').exists()).toBe(false))
            expect(put).toHaveBeenLastCalledWith(endpoint, {
                id: 'legacy-sign',
                name: 'Alte Saldo-Regel',
                entry_definition_ids: [101],
                mode: 'sign_adjust',
                target_partial_note_id: 'target-point-note',
                adjustment_method: 'earned_points_percent',
                adjustment_percent: 5,
            })

            // Creating a new Plus-Minus note defaults to Eigene Note, but does not choose a calculation method.
            const available = wrapper.get('.grading-available-panel')
            await available.get('input[value="102"]').setValue(true)
            await buttonWithText(available, '(Teil-)Note erstellen').trigger('click')
            expect(dialog().find('section[aria-labelledby="partial-note-rule-summary-title"]').exists()).toBe(false)
            expect(roles().get<HTMLInputElement>('input[value="sign_grade"]').element.checked).toBe(true)
            expect(saldoChoice().element.checked).toBe(false)
            expect(saldoSection().exists()).toBe(false)
            await saldoChoice().setValue(true)
            for (const grade of [1, 2, 3, 4]) {
                expect(saldo(grade).element.value).toBe('')
            }
            expect(saveButton().element.disabled).toBe(true)
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it.each([
        { mode: 'at_50', typeLabel: 'Punkte', propertiesMode: 'points', otherMode: 'over_50' },
        { mode: 'over_50', typeLabel: 'Punkte', propertiesMode: 'points', otherMode: 'at_50' },
        { mode: 'sign_adjust', typeLabel: 'Plus/Minus', propertiesMode: 'plus_minus', otherMode: 'sign_adjust' },
    ])('keeps saved partial note mode $mode directly selectable without summary or pencil', async ({ mode, typeLabel, propertiesMode, otherMode }) => {
        setActivePinia(createPinia())
        const draft = { id: `static-${mode}`, name: 'Statische Regel', entry_definition_ids: [101], mode }
        const serverDrafts: any[] = [{ ...draft }, {
            id: 'static-target-note',
            name: 'Statische Zielnote',
            entry_definition_ids: [103],
            mode: 'at_50',
        }]
        const put = vi.fn(async (_url, payload) => {
            const saved = { ...payload, id: payload.id ?? draft.id }
            const index = serverDrafts.findIndex((item) => item.id === saved.id)
            if (index >= 0) serverDrafts.splice(index, 1, saved)
            else serverDrafts.push(saved)
            return { data: { data: { id: 10, partial_note_drafts: serverDrafts.map((item) => ({ ...item })) } } }
        })
        vi.stubGlobal('axios', { put })
        const { global } = overviewMountOptions(vi.fn(), 'Berechnung neu')
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({
                activeCategory: 'Berechnung neu',
                activeAreaId: 10,
                areas: [{ id: 10, name: 'Unterstufe', partial_note_drafts: serverDrafts }],
                entries: [
                    entryFixture({ id: 101, name: 'Auftrag A', properties_mode: propertiesMode, maximum_points: 10 }),
                    entryFixture({ id: 102, name: 'Auftrag B', properties_mode: propertiesMode, maximum_points: 20 }),
                    entryFixture({ id: 103, name: 'Zielaufgabe', properties_mode: 'points', maximum_points: 20 }),
                ],
            }),
            global: {
                ...global,
                stubs: {
                    ...global.stubs,
                    'v-text-field': defineComponent({
                        props: { modelValue: [String, Number] },
                        emits: ['update:modelValue'],
                        template: '<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)">',
                    }),
                },
            },
        })

        const endpoint = '/api/admin/teaching/entry_areas/10/partial-note-drafts'
        const dialog = () => wrapper.get('[role="dialog"]')
        const openSaved = () => contributorButtonByName(wrapper.get('.grading-overall'), 'Statische Regel').trigger('click')
        const expectNoSummaryOrThresholds = () => {
            expect(dialog().find('section[aria-labelledby="partial-note-rule-summary-title"]').exists()).toBe(false)
            expect(dialog().find('button[aria-label="Berechnungsregel bearbeiten"]').exists()).toBe(false)
            expect(dialog().findAll('input:not([type="radio"])').map((input) => input.attributes('aria-label'))).toEqual(['Name der Teilnote'])
            expect(dialog().text()).not.toContain('Rest berechnen')
        }

        try {
            await openSaved()
            expect(dialog().text()).toContain('Teilnote bearbeiten')
            expect(dialog().text()).toContain(`Typ: ${typeLabel}`)
            const radios = dialog().findAll<HTMLInputElement>('input[name="partial-note-mode"]')
            expect(radios.length).toBe(propertiesMode === 'points' ? 4 : 2)
            expect(radios.every((radio) => !radio.element.disabled)).toBe(true)
            expect(radios.find((radio) => radio.element.checked)?.attributes('value')).toBe(mode)
            expectNoSummaryOrThresholds()

            // Radios stay directly selectable without pencil and save unchanged payloads without thresholds.
            if (otherMode !== mode) {
                await dialog().get(`input[name="partial-note-mode"][value="${otherMode}"]`).setValue(true)
            } else {
                // Legacy sign_adjust without a target stays visible but requires choosing a target and adjustment method before saving.
                expect(dialog().get('#partial-note-target-title').text()).toBe('Welche Note soll beeinflusst werden?')
                expect(adjustmentSection(dialog()).exists()).toBe(false)
                expect(buttonWithText(dialog(), 'Speichern').element.disabled).toBe(true)
                // Sign roles stay directly switchable and never summarize sign_adjust.
                await dialog().get('input[name="partial-note-mode"][value="sign_grade"]').setValue(true)
                expect(dialog().find('section[aria-labelledby="partial-note-rule-summary-title"]').exists()).toBe(false)
                expect(dialog().find('#partial-note-target-title').exists()).toBe(false)
                expect(adjustmentSection(dialog()).exists()).toBe(false)
                await dialog().get(`input[name="partial-note-mode"][value="${mode}"]`).setValue(true)
                expect(dialog().find('#partial-note-target-title').exists()).toBe(true)
                await targetCardByName(dialog(), 'Statische Zielnote').trigger('click')
                expect(targetCardByName(dialog(), 'Statische Zielnote').attributes('aria-pressed')).toBe('true')
                expect(adjustmentMethodCard(dialog()).attributes('aria-pressed')).toBe('false')
                expect(adjustmentPercentInput(dialog()).exists()).toBe(false)
                expect(adjustmentPercentPencil(dialog()).exists()).toBe(false)
                expect(buttonWithText(dialog(), 'Speichern').element.disabled).toBe(true)
                await adjustmentMethodCard(dialog()).trigger('click')
                expect(adjustmentMethodCard(dialog()).attributes('aria-pressed')).toBe('true')
                expect(adjustmentPercentValue(dialog()).text()).toBe('5 Prozentpunkte')
                expect(adjustmentPercentInput(dialog()).exists()).toBe(false)
                expect(buttonWithText(dialog(), 'Speichern').element.disabled).toBe(false)
            }
            expectNoSummaryOrThresholds()
            await buttonWithText(dialog(), 'Speichern').trigger('click')
            await vi.waitFor(() => expect(wrapper.find('[role="dialog"]').exists()).toBe(false))
            expect(put).toHaveBeenLastCalledWith(endpoint, {
                id: draft.id,
                name: 'Statische Regel',
                entry_definition_ids: [101],
                mode: otherMode,
                ...(otherMode === 'sign_adjust'
                    ? {
                        target_partial_note_id: 'static-target-note',
                        adjustment_method: 'earned_points_percent',
                        adjustment_percent: 5,
                    }
                    : {}),
            })
            if (otherMode !== 'sign_adjust') {
                expect(put.mock.calls.at(-1)?.[1]).not.toHaveProperty('adjustment_method')
                expect(put.mock.calls.at(-1)?.[1]).not.toHaveProperty('adjustment_percent')
            }

            await openSaved()
            const reopenedChecked = dialog().findAll<HTMLInputElement>('input[name="partial-note-mode"]')
                .find((radio) => radio.element.checked)
            expect(reopenedChecked?.attributes('value')).toBe(otherMode)
            expectNoSummaryOrThresholds()
            if (otherMode === 'sign_adjust') {
                expect(targetCardByName(dialog(), 'Statische Zielnote').attributes('aria-pressed')).toBe('true')
                expect(adjustmentMethodCard(dialog()).attributes('aria-pressed')).toBe('true')
                expect(adjustmentPercentValue(dialog()).text()).toBe('5 Prozentpunkte')
            } else {
                expect(adjustmentSection(dialog()).exists()).toBe(false)
            }
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('zeigt eine einzelne Zielnote ohne Vorauswahl, speichert sie wieder ausgewählt und lässt sie bei eigener Note weg', async () => {
        setActivePinia(createPinia())
        const targetDraft = {
            id: 'target-uuid-1',
            name: 'Notenfundament',
            entry_definition_ids: [103],
            mode: 'at_50',
        }
        const serverDrafts: any[] = [{ ...targetDraft }]
        let resolveFirstPut: (() => void) | null = null
        const put = vi.fn((_url: string, payload: any) => {
            const saved = { ...payload, id: payload.id ?? 'created-adjust-note' }
            const applySaved = () => {
                const index = serverDrafts.findIndex((draft) => draft.id === saved.id)
                if (index >= 0) serverDrafts.splice(index, 1, saved)
                else serverDrafts.push(saved)
                return { data: { data: { id: 10, partial_note_drafts: serverDrafts.map((draft) => ({ ...draft })) } } }
            }
            if (!resolveFirstPut) {
                return new Promise((resolve) => {
                    resolveFirstPut = () => resolve(applySaved())
                })
            }
            return Promise.resolve(applySaved())
        })
        vi.stubGlobal('axios', { put })
        const { global } = overviewMountOptions(vi.fn(), 'Berechnung neu')
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({
                activeCategory: 'Berechnung neu',
                activeAreaId: 10,
                areas: [{ id: 10, name: 'Unterstufe', partial_note_drafts: serverDrafts }],
                entries: [
                    entryFixture({ id: 101, name: 'Mitarbeit Basis', properties_mode: 'plus_minus' }),
                    entryFixture({ id: 102, name: 'Bonusplus', properties_mode: 'plus_minus' }),
                    entryFixture({ id: 103, name: 'Punktfundament', properties_mode: 'points', maximum_points: 20 }),
                ],
            }),
            global: {
                ...global,
                stubs: {
                    ...global.stubs,
                    'v-text-field': defineComponent({
                        props: { modelValue: [String, Number] },
                        emits: ['update:modelValue'],
                        template: '<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)">',
                    }),
                },
            },
        })

        const endpoint = '/api/admin/teaching/entry_areas/10/partial-note-drafts'
        const dialog = () => wrapper.get('[role="dialog"]')
        const vm = wrapper.vm as any
        const roles = () => dialog().get('[aria-label="Rolle der Plus-Minus-Bewertung"]')
        const targetSection = () => dialog().find('section[aria-labelledby="partial-note-target-title"]')
        const targetOptions = () => dialog().findAll<HTMLButtonElement>('section[aria-labelledby="partial-note-target-title"] button.partial-note-target-option')
        const saveButton = () => buttonWithText(dialog(), 'Speichern')

        try {
            await wrapper.get('.grading-available-panel input[value="102"]').setValue(true)
            await buttonWithText(wrapper.get('.grading-available-panel'), '(Teil-)Note erstellen').trigger('click')
            await dialog().get('input[aria-label="Name der Teilnote"]').setValue('Notenanpassung Kurs')
            await roles().get('input[value="sign_adjust"]').setValue(true)

            // Heading and wide target cards sit directly below the unchanged role radios; a single option is not preselected.
            expect(roles().attributes('role')).toBe('radiogroup')
            expect(targetSection().exists()).toBe(true)
            expect(roles().element.compareDocumentPosition(targetSection().element) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
            expect(targetSection().get('h3').text()).toBe('Welche Note soll beeinflusst werden?')
            const targetGroup = targetSection().get('[role="group"]')
            expect(targetGroup.classes()).toContain('grading-group-options')
            expect(targetSection().find('[role="radiogroup"]').exists()).toBe(false)
            expect(targetSection().find('.partial-note-option').exists()).toBe(false)
            expect(dialog().find('input[name="partial-note-target"]').exists()).toBe(false)
            expect(targetOptions()).toHaveLength(1)
            expect(targetOptions()[0].element.tagName).toBe('BUTTON')
            expect(targetOptions()[0].attributes('type')).toBe('button')
            expect(targetOptions()[0].classes()).toContain('grading-group-option')
            expect(targetOptions()[0].get('.grading-group-option-name').text()).toBe('Notenfundament')
            expect(targetOptions()[0].attributes('aria-pressed')).toBe('false')
            expect(targetOptions()[0].element.disabled).toBe(false)
            expect(targetSection().text()).toContain('Notenfundament')

            // Missing target blocks saving via button and method guard.
            expect(saveButton().element.disabled).toBe(true)
            expect(dialog().text()).toContain('Wähle aus, welche Note beeinflusst werden soll.')
            await vm.savePartialNote()
            expect(put).not.toHaveBeenCalled()

            await targetOptions()[0].trigger('click')
            expect(vm.partialNoteForm.targetPartialNoteId).toBe('target-uuid-1')
            expect(targetOptions()[0].attributes('aria-pressed')).toBe('true')
            expect(adjustmentSection(dialog()).exists()).toBe(true)
            expect(adjustmentMethodCard(dialog()).attributes('aria-pressed')).toBe('false')
            expect(adjustmentSection(dialog()).findAll('button')).toHaveLength(1)
            expect(adjustmentPercentInput(dialog()).exists()).toBe(false)
            expect(adjustmentPercentPencil(dialog()).exists()).toBe(false)
            expect(saveButton().element.disabled).toBe(true)
            await adjustmentMethodCard(dialog()).trigger('click')
            expect(adjustmentMethodCard(dialog()).attributes('aria-pressed')).toBe('true')
            expect(adjustmentPercentValue(dialog()).text()).toBe('5 Prozentpunkte')
            expect(adjustmentPercentInput(dialog()).exists()).toBe(false)
            const percentPencil = adjustmentPercentPencil(dialog())
            expect(percentPencil.attributes('icon')).toBe('mdi-pencil-outline')
            expect(percentPencil.attributes('variant')).toBe('tonal')
            expect(percentPencil.attributes('color')).toBe('primary')
            expect(percentPencil.attributes('width')).toBe('44')
            expect(percentPencil.attributes('height')).toBe('44')
            expect(percentPencil.element.disabled).toBe(false)
            expect(saveButton().element.disabled).toBe(false)

            // Switching to own grade hides the target UI; switching back preserves the chosen target and method.
            await roles().get('input[value="sign_grade"]').setValue(true)
            expect(targetSection().exists()).toBe(false)
            expect(adjustmentSection(dialog()).exists()).toBe(false)
            expect(dialog().text()).not.toContain('Welche Note soll beeinflusst werden?')
            await roles().get('input[value="sign_adjust"]').setValue(true)
            expect(targetOptions()[0].attributes('aria-pressed')).toBe('true')
            expect(adjustmentMethodCard(dialog()).attributes('aria-pressed')).toBe('true')
            expect(adjustmentPercentValue(dialog()).text()).toBe('5 Prozentpunkte')
            expect(adjustmentPercentInput(dialog()).exists()).toBe(false)

            // While saving, target and method buttons are disabled and ignore further clicks.
            await saveButton().trigger('click')
            await vi.waitFor(() => expect(vm.isSavingPartialNote).toBe(true))
            expect(targetOptions().every((button) => button.element.disabled)).toBe(true)
            expect(adjustmentMethodCard(dialog()).element.disabled).toBe(true)
            expect(adjustmentPercentPencil(dialog()).element.disabled).toBe(true)
            await vm.selectPartialNoteTarget('other-target-id')
            expect(vm.partialNoteForm.targetPartialNoteId).toBe('target-uuid-1')
            await vm.selectPartialNoteAdjustmentMethod('other-method')
            expect(vm.partialNoteForm.adjustmentMethod).toBe('earned_points_percent')
            await vm.editPartialNoteAdjustmentPercent()
            expect(adjustmentPercentInput(dialog()).exists()).toBe(false)
            resolveFirstPut!()
            await vi.waitFor(() => expect(wrapper.find('[role="dialog"]').exists()).toBe(false))

            expect(put).toHaveBeenNthCalledWith(1, endpoint, {
                name: 'Notenanpassung Kurs',
                entry_definition_ids: [102],
                mode: 'sign_adjust',
                target_partial_note_id: 'target-uuid-1',
                adjustment_method: 'earned_points_percent',
                adjustment_percent: 5,
            })
            expect(typeof put.mock.calls[0][1].target_partial_note_id).toBe('string')
            expect(typeof put.mock.calls[0][1].adjustment_percent).toBe('number')

            // Reloading the saved partial note restores target_partial_note_id and compact adjustment method/value.
            await contributorButtonByName(wrapper.get('.grading-overall'), 'Notenanpassung Kurs').trigger('click')
            expect(roles().get<HTMLInputElement>('input[value="sign_adjust"]').element.checked).toBe(true)
            expect(targetSection().get('h3').text()).toBe('Welche Note soll beeinflusst werden?')
            expect(targetOptions()).toHaveLength(1)
            expect(targetOptions()[0].attributes('aria-pressed')).toBe('true')
            expect(targetOptions()[0].get('.grading-group-option-name').text()).toBe('Notenfundament')
            expect(adjustmentMethodCard(dialog()).attributes('aria-pressed')).toBe('true')
            expect(adjustmentPercentValue(dialog()).text()).toBe('5 Prozentpunkte')
            expect(adjustmentPercentInput(dialog()).exists()).toBe(false)
            expect(saveButton().element.disabled).toBe(false)

            // Switching to own grade (sign_grade) shows Saldo rules instead and saves without target or adjustment fields.
            await roles().get('input[value="sign_grade"]').setValue(true)
            expect(targetSection().exists()).toBe(false)
            expect(adjustmentSection(dialog()).exists()).toBe(false)
            expect(targetOptions()).toHaveLength(0)
            await dialog().get('input[name="partial-note-sign-method"][value="balance_thresholds"]').setValue(true)
            for (const [grade, value] of [[1, '4'], [2, '2'], [3, '0'], [4, '-2']] as const) {
                await dialog().get(`input[aria-label="Untergrenze für Note ${grade} im Saldo"]`).setValue(value)
            }
            await saveButton().trigger('click')
            await vi.waitFor(() => expect(wrapper.find('[role="dialog"]').exists()).toBe(false))
            expect(put).toHaveBeenLastCalledWith(endpoint, {
                id: 'created-adjust-note',
                name: 'Notenanpassung Kurs',
                entry_definition_ids: [102],
                mode: 'sign_grade',
                thresholds: { 1: 4, 2: 2, 3: 0, 4: -2 },
            })
            expect(put.mock.calls.at(-1)?.[1]).not.toHaveProperty('target_partial_note_id')
            expect(put.mock.calls.at(-1)?.[1]).not.toHaveProperty('adjustment_method')
            expect(put.mock.calls.at(-1)?.[1]).not.toHaveProperty('adjustment_percent')
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('zeigt als Zielnote nur zulässige gespeicherte Teilnoten des aktiven Bereichs ohne sich selbst oder andere sign_adjust', async () => {
        setActivePinia(createPinia())
        const serverDrafts: any[] = [
            { id: 'self-adjust-draft', name: 'Selbstregel Plus', entry_definition_ids: [101], mode: 'sign_adjust', target_partial_note_id: 'target-at-50' },
            { id: 'other-adjust-draft', name: 'Andere Anpassung', entry_definition_ids: [102], mode: 'sign_adjust', target_partial_note_id: 'target-at-50' },
            { id: 'target-at-50', name: 'Ziel At 50', entry_definition_ids: [201], mode: 'at_50' },
            { id: 'target-over-50', name: 'Ziel Over 50', entry_definition_ids: [202], mode: 'over_50' },
            { id: 'target-custom-percent', name: 'Ziel Eigene Prozente', entry_definition_ids: [203], mode: 'custom_percent', thresholds: { 1: 90, 2: 75, 3: 60, 4: 40 } },
            { id: 'target-custom-points', name: 'Ziel Eigene Punkte', entry_definition_ids: [204], mode: 'custom_points', thresholds: { 1: 20, 2: 15, 3: 10, 4: 5 } },
            { id: 'target-sign-grade', name: 'Ziel Eigene Saldonote', entry_definition_ids: [103], mode: 'sign_grade', thresholds: { 1: 5, 2: 3, 3: 1, 4: -1 } },
            { id: 'disallowed-sum-draft', name: 'Summenmodus Note', entry_definition_ids: [205], mode: 'sum_percent' },
        ]
        const put = vi.fn(async (_url, payload) => {
            const saved = { ...payload, id: payload.id ?? 'new-adjust-draft' }
            const index = serverDrafts.findIndex((draft) => draft.id === saved.id)
            if (index >= 0) serverDrafts.splice(index, 1, saved)
            else serverDrafts.push(saved)
            return { data: { data: { id: 10, partial_note_drafts: serverDrafts.map((draft) => ({ ...draft })) } } }
        })
        vi.stubGlobal('axios', { put })
        const { global } = overviewMountOptions(vi.fn(), 'Berechnung neu')
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({
                activeCategory: 'Berechnung neu',
                activeAreaId: 10,
                areas: [
                    { id: 10, name: 'Unterstufe', partial_note_drafts: serverDrafts },
                    { id: 11, name: 'Oberstufe', partial_note_drafts: [
                        { id: 'foreign-area-draft', name: 'Fremdbereich Zielnote', entry_definition_ids: [301], mode: 'at_50' },
                    ] },
                ],
                gradingParts: [
                    { id: 20, teaching_entry_area_id: 10, name: 'Gesamtnote Schriftlich', points_assessment_mode: 'sum_percent', allowed_entry_types: 'points', weight: 1 },
                ],
                entries: [
                    entryFixture({ id: 101, name: 'Eigene Plusleistung', properties_mode: 'plus_minus' }),
                    entryFixture({ id: 102, name: 'Fremde Plusleistung', properties_mode: 'plus_minus' }),
                    entryFixture({ id: 103, name: 'Saldo Plusleistung', properties_mode: 'plus_minus' }),
                    entryFixture({ id: 201, name: 'Punktaufgabe A', properties_mode: 'points', maximum_points: 20 }),
                    entryFixture({ id: 202, name: 'Punktaufgabe B', properties_mode: 'points', maximum_points: 20 }),
                    entryFixture({ id: 203, name: 'Punktaufgabe C', properties_mode: 'points', maximum_points: 20 }),
                    entryFixture({ id: 204, name: 'Punktaufgabe D', properties_mode: 'points', maximum_points: 20 }),
                    entryFixture({ id: 205, name: 'Punktaufgabe E', properties_mode: 'points', maximum_points: 20 }),
                    entryFixture({ id: 105, name: 'Gruppenleistung', properties_mode: 'points', maximum_points: 20, teaching_entry_grading_part_id: 20 }),
                    entryFixture({ id: 106, name: 'Freie Plusleistung', properties_mode: 'plus_minus' }),
                    entryFixture({ id: 301, name: 'Fremdbereich Plus', properties_mode: 'plus_minus', teaching_entry_area_id: 11 }),
                ],
            }),
            global: {
                ...global,
                stubs: {
                    ...global.stubs,
                    'v-text-field': defineComponent({
                        props: { modelValue: [String, Number] },
                        emits: ['update:modelValue'],
                        template: '<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)">',
                    }),
                },
            },
        })

        const dialog = () => wrapper.get('[role="dialog"]')
        const targetLabels = () => targetCardButtons(dialog()).map((card: any) => card.get('.grading-group-option-name').text())
        const pressedTargets = () => targetCardSection(dialog()).findAll('button[aria-pressed="true"]')
        const expectedTargets = [
            'Ziel At 50', 'Ziel Over 50', 'Ziel Eigene Prozente', 'Ziel Eigene Punkte', 'Ziel Eigene Saldonote',
        ]

        try {
            await contributorButtonByName(wrapper.get('.grading-overall'), 'Selbstregel Plus').trigger('click')
            expect(dialog().get('input[name="partial-note-mode"][value="sign_adjust"]').element.checked).toBe(true)
            expect(targetCardByName(dialog(), 'Ziel At 50').attributes('aria-pressed')).toBe('true')
            expect(pressedTargets()).toHaveLength(1)
            expect(targetLabels()).toEqual(expectedTargets)
            for (const forbidden of [
                'Selbstregel Plus', 'Andere Anpassung', 'Gesamtnote Schriftlich', 'Freie Plusleistung', 'Summenmodus Note', 'Fremdbereich Zielnote',
            ]) {
                expect(targetCardSection(dialog()).text()).not.toContain(forbidden)
            }

            // Exclusive aria-pressed on target buttons.
            await targetCardByName(dialog(), 'Ziel Over 50').trigger('click')
            expect(pressedTargets()).toHaveLength(1)
            expect(targetCardByName(dialog(), 'Ziel Over 50').attributes('aria-pressed')).toBe('true')
            expect(targetCardByName(dialog(), 'Ziel At 50').attributes('aria-pressed')).toBe('false')
            await targetCardByName(dialog(), 'Ziel At 50').trigger('click')
            expect(targetCardByName(dialog(), 'Ziel At 50').attributes('aria-pressed')).toBe('true')

            // Legacy sign_adjust without a stored rule needs an explicit method choice; default 5 % can then be saved directly.
            expect(adjustmentMethodCard(dialog()).attributes('aria-pressed')).toBe('false')
            expect(adjustmentPercentPencil(dialog()).exists()).toBe(false)
            expect(buttonWithText(dialog(), 'Speichern').element.disabled).toBe(true)
            await adjustmentMethodCard(dialog()).trigger('click')
            expect(adjustmentPercentValue(dialog()).text()).toBe('5 Prozentpunkte')
            expect(buttonWithText(dialog(), 'Speichern').element.disabled).toBe(false)
            await buttonWithText(dialog(), 'Speichern').trigger('click')
            await vi.waitFor(() => expect(wrapper.find('[role="dialog"]').exists()).toBe(false))
            expect(put).toHaveBeenLastCalledWith('/api/admin/teaching/entry_areas/10/partial-note-drafts', {
                id: 'self-adjust-draft',
                name: 'Selbstregel Plus',
                entry_definition_ids: [101],
                mode: 'sign_adjust',
                target_partial_note_id: 'target-at-50',
                adjustment_method: 'earned_points_percent',
                adjustment_percent: 5,
            })

            // A new dialog starts without preselected target and still excludes sign_adjust drafts and unassigned entries as targets.
            await wrapper.get('.grading-available-panel input[value="106"]').setValue(true)
            await buttonWithText(wrapper.get('.grading-available-panel'), '(Teil-)Note erstellen').trigger('click')
            expect(buttonWithText(dialog().get('[aria-labelledby="partial-note-entries-title"] [role="group"]'), 'Freie Plusleistung')).toBeTruthy()
            await dialog().get('input[name="partial-note-mode"][value="sign_adjust"]').setValue(true)
            expect(targetLabels()).toEqual(expectedTargets)
            expect(pressedTargets()).toHaveLength(0)
            expect(adjustmentSection(dialog()).exists()).toBe(false)
            expect(buttonWithText(dialog(), 'Speichern').element.disabled).toBe(true)
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('lässt ältere Teilnoten ohne Zielnote sichtbar, verlangt eine Auswahl und zeigt bei leerem Zielbestand einen Hinweis', async () => {
        setActivePinia(createPinia())
        const legacyAdjust = { id: 'legacy-adjust-no-target', name: 'Unvollständige Anpassung', entry_definition_ids: [101], mode: 'sign_adjust' }
        const onlyTarget = {
            id: 'only-target-note',
            name: 'Retter Note',
            entry_definition_ids: [102],
            mode: 'custom_points',
            thresholds: { 1: 18, 2: 14, 3: 10, 4: 6 },
        }
        const serverDrafts: any[] = [{ ...legacyAdjust }, onlyTarget]
        const put = vi.fn(async (_url, payload) => {
            const saved = { ...payload }
            const index = serverDrafts.findIndex((draft) => draft.id === saved.id)
            if (index >= 0) serverDrafts.splice(index, 1, saved)
            else serverDrafts.push(saved)
            return { data: { data: { id: 10, partial_note_drafts: serverDrafts.map((draft) => ({ ...draft })) } } }
        })
        vi.stubGlobal('axios', { put })
        const { global } = overviewMountOptions(vi.fn(), 'Berechnung neu')
        const mountWithDrafts = (drafts: any[]) => shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({
                activeCategory: 'Berechnung neu',
                activeAreaId: 10,
                areas: [{ id: 10, name: 'Unterstufe', partial_note_drafts: drafts }],
                entries: [
                    entryFixture({ id: 101, name: 'Plusleistung Eins', properties_mode: 'plus_minus' }),
                    entryFixture({ id: 102, name: 'Plusleistung Zwei', properties_mode: 'plus_minus' }),
                ],
            }),
            global: {
                ...global,
                stubs: {
                    ...global.stubs,
                    'v-text-field': defineComponent({
                        props: { modelValue: [String, Number] },
                        emits: ['update:modelValue'],
                        template: '<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)">',
                    }),
                },
            },
        })

        let wrapper = mountWithDrafts(serverDrafts)
        try {
            // Legacy sign_adjust without target stays visible in Gesamtnote with hint and must be given a target before saving again.
            expect(wrapper.get('.grading-overall').text()).toContain('Keine gültige Zielnote zugeordnet')
            expect(contributorButtonByName(wrapper.get('.grading-overall'), 'Unvollständige Anpassung').get('.grading-overall-contributor-role').text())
                .toBe('Beeinflusst andere Note')
            await contributorButtonByName(wrapper.get('.grading-overall'), 'Unvollständige Anpassung').trigger('click')
            const dialog = () => wrapper.get('[role="dialog"]')
            expect(dialog().get('input[name="partial-note-mode"][value="sign_adjust"]').element.checked).toBe(true)
            expect(targetCardButtons(dialog())).toHaveLength(1)
            expect(targetCardByName(dialog(), 'Retter Note').attributes('aria-pressed')).toBe('false')
            expect(buttonWithText(dialog(), 'Speichern').element.disabled).toBe(true)
            await (wrapper.vm as any).savePartialNote()
            expect(put).not.toHaveBeenCalled()

            await targetCardByName(dialog(), 'Retter Note').trigger('click')
            expect(targetCardByName(dialog(), 'Retter Note').attributes('aria-pressed')).toBe('true')
            expect(adjustmentSection(dialog()).exists()).toBe(true)
            expect(adjustmentMethodCard(dialog()).attributes('aria-pressed')).toBe('false')
            expect(adjustmentPercentPencil(dialog()).exists()).toBe(false)
            expect(buttonWithText(dialog(), 'Speichern').element.disabled).toBe(true)
            expect(dialog().get('p.form-error').text()).toBe('Wähle eine Anpassung aus.')
            await (wrapper.vm as any).savePartialNote()
            expect(put).not.toHaveBeenCalled()

            await adjustmentMethodCard(dialog()).trigger('click')
            expect(adjustmentPercentValue(dialog()).text()).toBe('5 Prozentpunkte')
            expect(buttonWithText(dialog(), 'Speichern').element.disabled).toBe(false)
            await buttonWithText(dialog(), 'Speichern').trigger('click')
            await vi.waitFor(() => expect(wrapper.find('[role="dialog"]').exists()).toBe(false))
            expect(put).toHaveBeenLastCalledWith('/api/admin/teaching/entry_areas/10/partial-note-drafts', {
                id: 'legacy-adjust-no-target',
                name: 'Unvollständige Anpassung',
                entry_definition_ids: [101],
                mode: 'sign_adjust',
                target_partial_note_id: 'only-target-note',
                adjustment_method: 'earned_points_percent',
                adjustment_percent: 5,
            })
            expect(wrapper.get('.grading-overall').text()).not.toContain('Keine gültige Zielnote zugeordnet')
            expect(contributorButtonByName(wrapper.get('.grading-overall'), 'Unvollständige Anpassung').get('.grading-overall-contributor-role').text())
                .toBe('Beeinflusst andere Note · ±5 Prozentpunkte pro Saldopunkt')
            wrapper.unmount()

            // Empty state: only self and other sign_adjust exist -> hint instead of an empty target button group, saving blocked.
            serverDrafts.splice(0, serverDrafts.length,
                { ...legacyAdjust },
                { id: 'other-only-adjust', name: 'Zweitanpassung', entry_definition_ids: [102], mode: 'sign_adjust', target_partial_note_id: 'legacy-adjust-no-target' },
            )
            wrapper = mountWithDrafts(serverDrafts)
            await contributorButtonByName(wrapper.get('.grading-overall'), 'Unvollständige Anpassung').trigger('click')
            const emptyDialog = wrapper.get('[role="dialog"]')
            const targetSection = emptyDialog.get('section[aria-labelledby="partial-note-target-title"]')
            expect(targetSection.get('h3').text()).toBe('Welche Note soll beeinflusst werden?')
            expect(targetSection.find('.partial-note-options').exists()).toBe(false)
            expect(targetSection.find('.grading-group-options').exists()).toBe(false)
            expect(targetSection.find('[role="radiogroup"]').exists()).toBe(false)
            expect(targetSection.find('[role="group"]').exists()).toBe(false)
            expect(targetSection.find('p.text-body-2').text()).toContain('keine andere Teilnote')
            expect(targetSection.findAll('button').length).toBe(0)
            expect(emptyDialog.findAll('input[name="partial-note-target"]')).toHaveLength(0)
            expect(buttonWithText(emptyDialog, 'Speichern').element.disabled).toBe(true)
            await (wrapper.vm as any).savePartialNote()
            expect(put).toHaveBeenCalledTimes(1)
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('ordnet gespeicherte sign_adjust-Teilnote unter der gültigen Zielnote ein und zeigt fehlerhafte Ziele sichtbar', async () => {
        setActivePinia(createPinia())
        const serverDrafts: any[] = [
            { id: 'target-a', name: 'Basis Zielnote', entry_definition_ids: [201], mode: 'at_50' },
            {
                id: 'adjust-1', name: 'Anpassung Eins', entry_definition_ids: [101], mode: 'sign_adjust',
                target_partial_note_id: 'target-a', adjustment_method: 'earned_points_percent', adjustment_percent: 5,
            },
            { id: 'adjust-2', name: 'Anpassung Zwei', entry_definition_ids: [102], mode: 'sign_adjust', target_partial_note_id: 'target-a' },
            { id: 'own-saldo', name: 'Eigene Saldo Teilnote', entry_definition_ids: [105], mode: 'sign_grade', thresholds: { 1: 5, 2: 3, 3: 1, 4: -1 } },
            { id: 'adjust-missing', name: 'Anpassung ohne Ziel', entry_definition_ids: [103], mode: 'sign_adjust' },
            { id: 'adjust-self', name: 'Anpassung Selbstziel', entry_definition_ids: [104], mode: 'sign_adjust', target_partial_note_id: 'adjust-self' },
            { id: 'adjust-on-adjust', name: 'Anpassung auf Anpassung', entry_definition_ids: [106], mode: 'sign_adjust', target_partial_note_id: 'adjust-1' },
            {
                id: 'adjust-unknown', name: 'Anpassung Unbekanntes Ziel', entry_definition_ids: [107], mode: 'sign_adjust',
                target_partial_note_id: 'missing-target-id', adjustment_method: 'earned_points_percent', adjustment_percent: 5,
            },
            { id: 'target-sum-mode', name: 'Alter Summenmodus', entry_definition_ids: [202], mode: 'sum_percent' },
            { id: 'adjust-bad-mode', name: 'Anpassung Unzulaessiger Modus', entry_definition_ids: [108], mode: 'sign_adjust', target_partial_note_id: 'target-sum-mode' },
        ]
        const put = vi.fn(async (_url: string, payload: any) => {
            const saved = { ...payload }
            const index = serverDrafts.findIndex((draft) => draft.id === saved.id)
            if (index >= 0) serverDrafts.splice(index, 1, saved)
            else serverDrafts.push(saved)
            return { data: { data: { id: 10, partial_note_drafts: serverDrafts.map((draft) => ({ ...draft })) } } }
        })
        vi.stubGlobal('axios', { put })
        const { global } = overviewMountOptions(vi.fn(), 'Berechnung neu')
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            attachTo: document.body,
            data: () => ({
                activeCategory: 'Berechnung neu',
                activeAreaId: 10,
                areas: [{ id: 10, name: 'Unterstufe', partial_note_drafts: serverDrafts }],
                gradingParts: [
                    { id: 20, teaching_entry_area_id: 10, name: 'Klassenarbeit', points_assessment_mode: 'sum_percent', allowed_entry_types: 'points', weight: 1 },
                ],
                entries: [
                    entryFixture({ id: 101, name: 'Plus Alpha', properties_mode: 'plus_minus' }),
                    entryFixture({ id: 102, name: 'Plus Beta', properties_mode: 'plus_minus' }),
                    entryFixture({ id: 103, name: 'Plus Gamma', properties_mode: 'plus_minus' }),
                    entryFixture({ id: 104, name: 'Plus Delta', properties_mode: 'plus_minus' }),
                    entryFixture({ id: 105, name: 'Plus Epsilon', properties_mode: 'plus_minus' }),
                    entryFixture({ id: 106, name: 'Plus Zeta', properties_mode: 'plus_minus' }),
                    entryFixture({ id: 107, name: 'Plus Eta', properties_mode: 'plus_minus' }),
                    entryFixture({ id: 108, name: 'Plus Theta', properties_mode: 'plus_minus' }),
                    entryFixture({ id: 201, name: 'Aufgabe Basis', properties_mode: 'points', maximum_points: 20 }),
                    entryFixture({ id: 202, name: 'Aufgabe Summe', properties_mode: 'points', maximum_points: 20 }),
                    entryFixture({ id: 301, name: 'Schularbeit A', properties_mode: 'points', maximum_points: 20, teaching_entry_grading_part_id: 20 }),
                ],
            }),
            global: {
                ...global,
                stubs: {
                    ...global.stubs,
                    'v-text-field': defineComponent({
                        props: { modelValue: [String, Number] },
                        emits: ['update:modelValue'],
                        template: '<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)">',
                    }),
                },
            },
        })

        const vm = wrapper.vm as any
        const overall = () => wrapper.get('.grading-overall')
        const rootList = () => overall().get('ul.grading-overall-contributors')
        const directItems = (list: any) => list.findAll('li').filter((item: any) => item.element.parentElement === list.element)
        const itemByName = (list: any, name: string) => {
            const item = directItems(list).find((candidate: any) => {
                const button = candidate.find('button.grading-overall-contributor')
                return button.exists() && button.get('.grading-overall-contributor-name').text() === name
            })
            expect(item, `Expected top-level contributor item "${name}"`).toBeTruthy()
            return item
        }
        const buttonsNamed = (name: string) => overall().findAll('button.grading-overall-contributor')
            .filter((button: any) => button.get('.grading-overall-contributor-name').text() === name)
        const childNamesOf = (targetName: string) => {
            const targetItem = itemByName(rootList(), targetName)
            const subList = targetItem.find('ul.grading-overall-subcontributors')
            if (!subList.exists()) return []
            return directItems(subList).map((item: any) => item.get('button.grading-overall-contributor .grading-overall-contributor-name').text())
        }
        const dialog = () => wrapper.get('[role="dialog"]')

        try {
            // Valid saved assignments sit in one semantic sublist under their target in original order, once each.
            expect(childNamesOf('Basis Zielnote')).toEqual(['Anpassung Eins', 'Anpassung Zwei'])
            expectDraftWeightLabel(itemByName(rootList(), 'Basis Zielnote').get('button.grading-overall-contributor'), 'Gewicht 1')
            expect(buttonsNamed('Anpassung Eins')).toHaveLength(1)
            expect(buttonsNamed('Anpassung Zwei')).toHaveLength(1)
            for (const name of ['Anpassung Eins', 'Anpassung Zwei']) {
                const expectedEntry = name === 'Anpassung Eins' ? 'Plus Alpha' : 'Plus Beta'
                const item = directItems(itemByName(rootList(), 'Basis Zielnote').get('ul.grading-overall-subcontributors'))
                    .find((candidate: any) => candidate.get('button.grading-overall-contributor .grading-overall-contributor-name').text() === name)
                expect(item.get('v-icon.grading-overall-subitem-arrow').attributes('icon')).toBe('mdi-arrow-up-left')
                expect(item.get('v-icon.grading-overall-subitem-arrow').attributes('aria-hidden')).toBe('true')
                expect(item.text()).not.toContain('Beeinflusst diese Note')
                expect(item.find('.grading-overall-weight').exists()).toBe(false)
                expect(item.find('.grading-overall-contributor-hint').exists()).toBe(false)
                const button = item.get('button.grading-overall-contributor')
                expect(button.get('.grading-overall-contributor-entries').text()).toBe(expectedEntry)
                if (name === 'Anpassung Eins') {
                    expect(button.get('.grading-overall-contributor-role').text()).toBe('Beeinflusst andere Note · ±5 Prozentpunkte pro Saldopunkt')
                    expect(button.get('.grading-overall-contributor-adjustment').text()).toBe('· ±5 Prozentpunkte pro Saldopunkt')
                } else {
                    expect(button.get('.grading-overall-contributor-role').text()).toBe('Beeinflusst andere Note')
                    expect(button.find('.grading-overall-contributor-adjustment').exists()).toBe(false)
                }
            }

            // Invalid targets (missing, self, other sign_adjust, unknown id, disallowed mode) stay editable at top level with hint.
            const invalidNames = [
                'Anpassung ohne Ziel', 'Anpassung Selbstziel', 'Anpassung auf Anpassung', 'Anpassung Unbekanntes Ziel', 'Anpassung Unzulaessiger Modus',
            ]
            for (const name of invalidNames) {
                expect(buttonsNamed(name)).toHaveLength(1)
                const item = itemByName(rootList(), name)
                expect(item.get('.grading-overall-contributor-hint').text()).toBe('Keine gültige Zielnote zugeordnet')
                expect(item.get('button.grading-overall-contributor .grading-overall-contributor-role').text()).toBe('Beeinflusst andere Note')
                expect(item.find('ul.grading-overall-subcontributors').exists()).toBe(false)
            }
            expect(overall().findAll('.grading-overall-contributor-hint')).toHaveLength(5)
            expectDraftWeightLabel(itemByName(rootList(), 'Eigene Saldo Teilnote').get('button.grading-overall-contributor'), 'Gewicht 1')

            // Legacy contributors never render in Berechnung neu; only draft contributors are listed.
            expect(vm.neuOverallSummary.contributors.length).toBeGreaterThan(0)
            expect(vm.neuOverallContributors.every((contributor: any) => contributor.key.startsWith('partial-note-'))).toBe(true)
            for (const legacyContributor of vm.neuOverallSummary.contributors) {
                expect(overall().findAll('button.grading-overall-contributor')
                    .filter((button: any) => button.get('.grading-overall-contributor-name').text() === legacyContributor.name)).toHaveLength(0)
            }

            // Clicking an indented child opens the normal edit dialog for that child; legacy rule stays unsaved until method chosen.
            await buttonsNamed('Anpassung Zwei')[0].trigger('click')
            expect(vm.partialNoteDialogOpen).toBe(true)
            expect(vm.editingPartialNoteId).toBe('adjust-2')
            expect(dialog().get('#partial-note-dialog-title').text()).toBe('Teilnote bearbeiten')
            expect(targetCardByName(dialog(), 'Basis Zielnote').attributes('aria-pressed')).toBe('true')
            expect(adjustmentMethodCard(dialog()).attributes('aria-pressed')).toBe('false')
            expect(adjustmentPercentPencil(dialog()).exists()).toBe(false)
            expect(buttonWithText(dialog(), 'Speichern').element.disabled).toBe(true)
            await buttonWithText(dialog(), 'Abbrechen').trigger('click')

            // Clicking an invalid-target row opens it too; selecting a target changes nothing in summary before Save.
            await contributorButtonByName(overall(), 'Anpassung ohne Ziel').trigger('click')
            expect(vm.editingPartialNoteId).toBe('adjust-missing')
            expect(targetCardByName(dialog(), 'Basis Zielnote').attributes('aria-pressed')).toBe('false')
            await targetCardByName(dialog(), 'Basis Zielnote').trigger('click')
            expect(vm.partialNoteForm.targetPartialNoteId).toBe('target-a')
            expect(buttonWithText(dialog(), 'Speichern').element.disabled).toBe(true)
            expect(childNamesOf('Basis Zielnote')).toEqual(['Anpassung Eins', 'Anpassung Zwei'])
            expect(itemByName(rootList(), 'Anpassung ohne Ziel').get('.grading-overall-contributor-hint').text())
                .toBe('Keine gültige Zielnote zugeordnet')
            await buttonWithText(dialog(), 'Abbrechen').trigger('click')
            expect(itemByName(rootList(), 'Anpassung ohne Ziel').exists()).toBe(true)

            // Only the server-confirmed save updates nesting, overview suffix and sends the adjustment contract.
            await contributorButtonByName(overall(), 'Anpassung ohne Ziel').trigger('click')
            await targetCardByName(dialog(), 'Basis Zielnote').trigger('click')
            await adjustmentMethodCard(dialog()).trigger('click')
            expect(adjustmentPercentValue(dialog()).text()).toBe('5 Prozentpunkte')
            await adjustmentPercentPencil(dialog()).trigger('click')
            await vi.waitFor(() => expect(document.activeElement).toBe(adjustmentPercentInput(dialog()).element))
            await adjustmentPercentInput(dialog()).setValue('2,5')
            const saveButton = buttonWithText(dialog(), 'Speichern')
            expect(saveButton.element.disabled).toBe(false)
            await saveButton.trigger('click')
            await vi.waitFor(() => expect(wrapper.find('[role="dialog"]').exists()).toBe(false))
            expect(put).toHaveBeenLastCalledWith('/api/admin/teaching/entry_areas/10/partial-note-drafts', {
                id: 'adjust-missing',
                name: 'Anpassung ohne Ziel',
                entry_definition_ids: [103],
                mode: 'sign_adjust',
                target_partial_note_id: 'target-a',
                adjustment_method: 'earned_points_percent',
                adjustment_percent: 2.5,
            })
            expect(childNamesOf('Basis Zielnote')).toEqual(['Anpassung Eins', 'Anpassung Zwei', 'Anpassung ohne Ziel'])
            expect(buttonsNamed('Anpassung ohne Ziel')).toHaveLength(1)
            expect(contributorButtonByName(overall(), 'Anpassung ohne Ziel').get('.grading-overall-contributor-role').text())
                .toBe('Beeinflusst andere Note · ±2,5 Prozentpunkte pro Saldopunkt')
            expect(contributorButtonByName(overall(), 'Anpassung Zwei').get('.grading-overall-contributor-role').text())
                .toBe('Beeinflusst andere Note')
            expect(overall().findAll('.grading-overall-contributor-hint')).toHaveLength(4)

            // Reopening the saved decimal rule shows compact value and selection again.
            await contributorButtonByName(overall(), 'Anpassung ohne Ziel').trigger('click')
            expect(targetCardByName(dialog(), 'Basis Zielnote').attributes('aria-pressed')).toBe('true')
            expect(adjustmentMethodCard(dialog()).attributes('aria-pressed')).toBe('true')
            expect(adjustmentPercentValue(dialog()).text()).toBe('2,5 Prozentpunkte')
            expect(adjustmentPercentInput(dialog()).exists()).toBe(false)
            expect(buttonWithText(dialog(), 'Speichern').element.disabled).toBe(false)
            await buttonWithText(dialog(), 'Abbrechen').trigger('click')
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('bearbeitet Prozentpunkte pro Saldopunkt bei sign_adjust per Pencil mit Default 5, Komma und Grenzen und lädt Werte beim Wiederöffnen', async () => {
        setActivePinia(createPinia())
        const serverDrafts: any[] = [
            { id: 'target-at-50', name: 'Ziel At 50', entry_definition_ids: [104], mode: 'at_50' },
            { id: 'target-saldo', name: 'Ziel Eigene Saldonote', entry_definition_ids: [105], mode: 'sign_grade', thresholds: { 1: 4, 2: 2, 3: 0, 4: -2 } },
            {
                id: 'saved-adjust', name: 'Bestehende Anpassung', entry_definition_ids: [103], mode: 'sign_adjust',
                target_partial_note_id: 'target-at-50', adjustment_method: 'earned_points_percent', adjustment_percent: 2.5,
            },
        ]
        const put = vi.fn(async (_url: string, payload: any) => {
            const saved = { ...payload, id: payload.id ?? 'created-percent-adjust' }
            const index = serverDrafts.findIndex((draft) => draft.id === saved.id)
            if (index >= 0) serverDrafts.splice(index, 1, saved)
            else serverDrafts.push(saved)
            return { data: { data: { id: 10, partial_note_drafts: serverDrafts.map((draft) => ({ ...draft })) } } }
        })
        vi.stubGlobal('axios', { put })
        const { global } = overviewMountOptions(vi.fn(), 'Berechnung neu')
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            attachTo: document.body,
            data: () => ({
                activeCategory: 'Berechnung neu',
                activeAreaId: 10,
                areas: [{ id: 10, name: 'Unterstufe', partial_note_drafts: serverDrafts }],
                entries: [
                    entryFixture({ id: 103, name: 'Bestehende Plusleistung', properties_mode: 'plus_minus' }),
                    entryFixture({ id: 102, name: 'Freie Plusleistung', properties_mode: 'plus_minus' }),
                    entryFixture({ id: 104, name: 'Punktaufgabe A', properties_mode: 'points', maximum_points: 30 }),
                    entryFixture({ id: 105, name: 'Saldo Plusleistung', properties_mode: 'plus_minus' }),
                ],
            }),
            global: {
                ...global,
                stubs: {
                    ...global.stubs,
                    'v-text-field': defineComponent({
                        props: { modelValue: [String, Number] },
                        emits: ['update:modelValue'],
                        template: '<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)">',
                    }),
                },
            },
        })

        const endpoint = '/api/admin/teaching/entry_areas/10/partial-note-drafts'
        const dialog = () => wrapper.get('[role="dialog"]')
        const vm = wrapper.vm as any
        const saveButton = () => buttonWithText(dialog(), 'Speichern')
        const openNamed = (name: string) => contributorButtonByName(wrapper.get('.grading-overall'), name).trigger('click')
        const percentLabel = () => adjustmentSection(dialog()).get('.partial-note-adjustment-label').text()

        try {
            // Reopening a saved rule shows method selection and compact current percent without input or explanation text.
            await openNamed('Bestehende Anpassung')
            expect(targetCardByName(dialog(), 'Ziel At 50').attributes('aria-pressed')).toBe('true')
            expect(adjustmentMethodCard(dialog()).attributes('aria-pressed')).toBe('true')
            expect(percentLabel()).toContain('Pro Saldopunkt')
            expect(percentLabel()).toContain('Prozentpunkte')
            expect(adjustmentPercentValue(dialog()).text()).toBe('2,5 Prozentpunkte')
            expect(adjustmentPercentInput(dialog()).exists()).toBe(false)
            for (const absentText of ['18 von 30', '18,9', 'Der Saldo wirkt', 'Plus addiert', 'Minus zieht']) {
                expect(dialog().text()).not.toContain(absentText)
            }
            expect(saveButton().element.disabled).toBe(false)
            await buttonWithText(dialog(), 'Abbrechen').trigger('click')

            // New flow: target first, explicit method card second, compact 5 % default without input.
            await wrapper.get('.grading-available-panel input[value="102"]').setValue(true)
            await buttonWithText(wrapper.get('.grading-available-panel'), '(Teil-)Note erstellen').trigger('click')
            await dialog().get('input[aria-label="Name der Teilnote"]').setValue('Prozentregel Neu')
            await dialog().get('input[name="partial-note-mode"][value="sign_adjust"]').setValue(true)
            expect(adjustmentSection(dialog()).exists()).toBe(false)

            await targetCardByName(dialog(), 'Ziel At 50').trigger('click')
            const targetSection = targetCardSection(dialog())
            expect(targetSection.element.compareDocumentPosition(adjustmentSection(dialog()).element) & Node.DOCUMENT_POSITION_FOLLOWING)
                .toBeTruthy()
            expect(adjustmentSection(dialog()).get('h3').text()).toBe('Anpassung')
            const methodButton = adjustmentMethodCard(dialog())
            expect(methodButton.element.tagName).toBe('BUTTON')
            expect(methodButton.attributes('type')).toBe('button')
            expect(methodButton.classes()).toContain('grading-group-option')
            expect(methodButton.get('.grading-group-option-name').text()).toBe('± Prozentpunkte pro Saldopunkt')
            expect(methodButton.attributes('aria-pressed')).toBe('false')
            expect(adjustmentPercentPencil(dialog()).exists()).toBe(false)
            expect(saveButton().element.disabled).toBe(true)
            expect(dialog().get('p.form-error').text()).toBe('Wähle eine Anpassung aus.')
            await vm.savePartialNote()
            expect(put).not.toHaveBeenCalled()

            await methodButton.trigger('click')
            expect(adjustmentMethodCard(dialog()).attributes('aria-pressed')).toBe('true')
            expect(adjustmentMethodCard(dialog()).get('.grading-group-option-icon').attributes('icon')).toBe('mdi-check')
            expect(adjustmentPercentValue(dialog()).text()).toBe('5 Prozentpunkte')
            expect(adjustmentPercentInput(dialog()).exists()).toBe(false)
            const adjustmentHint = adjustmentSection(dialog()).get('.partial-note-adjustment-hint').text()
            expect(adjustmentHint).toContain('Prozentpunkte pro Saldopunkt')
            expect(adjustmentHint).toContain('erreichbaren Höchstpunkte')
            expect(adjustmentHint).toContain('Saldo +2 ergeben +10 Prozentpunkte')
            expect(adjustmentHint).toContain('0–100 %')
            expect(saveButton().element.disabled).toBe(false)

            // Pencil opens and focuses the field; invalid bounds, non-numbers and >4 decimals block button and method save.
            await adjustmentPercentPencil(dialog()).trigger('click')
            await vi.waitFor(() => expect(adjustmentPercentInput(dialog()).exists()).toBe(true))
            await vi.waitFor(() => expect(document.activeElement).toBe(adjustmentPercentInput(dialog()).element))
            expect(adjustmentPercentPencil(dialog()).exists()).toBe(false)
            expect(adjustmentPercentInput(dialog()).element.value).toBe('5')
            expect(adjustmentPercentInput(dialog()).attributes('suffix')).toBe('Prozentpunkte')
            expect(adjustmentPercentInput(dialog()).attributes('aria-label')).toBe('Prozentpunkte pro Saldopunkt')
            expect(adjustmentPercentInput(dialog()).attributes('inputmode')).toBe('decimal')

            const invalidValues = ['', '0', '0,0000', '-5', '100,5', '1,23456', '5.', 'abc']
            for (const invalid of invalidValues) {
                await adjustmentPercentInput(dialog()).setValue(invalid)
                expect(saveButton().element.disabled).toBe(true)
                expect(dialog().get('p.form-error').text()).toBe('Gib Prozentpunkte über 0 bis 100 mit höchstens vier Nachkommastellen ein.')
                await vm.savePartialNote()
                expect(put).not.toHaveBeenCalled()
            }

            // Boundary min and inclusive max are valid; four decimal places with comma convert to Number.
            await adjustmentPercentInput(dialog()).setValue('0,0001')
            expect(saveButton().element.disabled).toBe(false)
            await adjustmentPercentInput(dialog()).setValue('12,3456')
            expect(saveButton().element.disabled).toBe(false)
            await saveButton().trigger('click')
            await vi.waitFor(() => expect(wrapper.find('[role="dialog"]').exists()).toBe(false))
            expect(put).toHaveBeenLastCalledWith(endpoint, {
                name: 'Prozentregel Neu',
                entry_definition_ids: [102],
                mode: 'sign_adjust',
                target_partial_note_id: 'target-at-50',
                adjustment_method: 'earned_points_percent',
                adjustment_percent: 12.3456,
            })
            expect(typeof put.mock.calls.at(-1)?.[1].adjustment_percent).toBe('number')
            expect(contributorButtonByName(wrapper.get('.grading-overall'), 'Prozentregel Neu').get('.grading-overall-contributor-role').text())
                .toBe('Beeinflusst andere Note · ±12,3456 Prozentpunkte pro Saldopunkt')

            // Reopening after save is compact again and saves the unchanged current value.
            await openNamed('Prozentregel Neu')
            expect(adjustmentPercentValue(dialog()).text()).toBe('12,3456 Prozentpunkte')
            expect(adjustmentPercentInput(dialog()).exists()).toBe(false)
            await saveButton().trigger('click')
            await vi.waitFor(() => expect(wrapper.find('[role="dialog"]').exists()).toBe(false))
            expect(put.mock.calls.at(-1)?.[1]).toMatchObject({ id: 'created-percent-adjust', adjustment_percent: 12.3456 })

            // Switching to an incompatible sign_grade target disables the method and blocks save with one short hint.
            const callsBefore = put.mock.calls.length
            await openNamed('Prozentregel Neu')
            await targetCardByName(dialog(), 'Ziel Eigene Saldonote').trigger('click')
            expect(targetCardByName(dialog(), 'Ziel Eigene Saldonote').attributes('aria-pressed')).toBe('true')
            expect(adjustmentSection(dialog()).exists()).toBe(true)
            expect(adjustmentMethodCard(dialog()).element.disabled).toBe(true)
            expect(adjustmentMethodCard(dialog()).attributes('aria-pressed')).toBe('false')
            expect(adjustmentPercentPencil(dialog()).exists()).toBe(false)
            expect(adjustmentPercentInput(dialog()).exists()).toBe(false)
            expect(adjustmentSection(dialog()).text()).toBe('Anpassung± Prozentpunkte pro Saldopunkt')
            expect(dialog().text().split('Nur mit einer Punkte-Teilnote als Ziel.').length - 1).toBe(1)
            expect(dialog().get('p.form-error').text()).toBe('Nur mit einer Punkte-Teilnote als Ziel.')
            expect(saveButton().element.disabled).toBe(true)
            await vm.selectPartialNoteAdjustmentMethod('earned_points_percent')
            await vm.savePartialNote()
            expect(put.mock.calls.length).toBe(callsBefore)

            // Switching back to a compatible point target restores the selected method and current value.
            await targetCardByName(dialog(), 'Ziel At 50').trigger('click')
            expect(adjustmentMethodCard(dialog()).element.disabled).toBe(false)
            expect(adjustmentMethodCard(dialog()).attributes('aria-pressed')).toBe('true')
            expect(adjustmentPercentValue(dialog()).text()).toBe('12,3456 Prozentpunkte')

            await adjustmentPercentPencil(dialog()).trigger('click')
            await adjustmentPercentInput(dialog()).setValue('100')
            expect(saveButton().element.disabled).toBe(false)
            await saveButton().trigger('click')
            await vi.waitFor(() => expect(wrapper.find('[role="dialog"]').exists()).toBe(false))
            expect(put.mock.calls.at(-1)?.[1]).toMatchObject({
                mode: 'sign_adjust',
                adjustment_method: 'earned_points_percent',
                adjustment_percent: 100,
            })
            expect(contributorButtonByName(wrapper.get('.grading-overall'), 'Prozentregel Neu').get('.grading-overall-contributor-role').text())
                .toBe('Beeinflusst andere Note · ±100 Prozentpunkte pro Saldopunkt')
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('zeigt im eingerückten Übersichtsbutton nur gültige gespeicherte Regeln als Zusatz und lässt alte Zuordnungen ohne Regel lesbar', async () => {
        setActivePinia(createPinia())
        const childDrafts = [
            { id: 'rule-int', name: 'Regel Sieben', adjustment_method: 'earned_points_percent', adjustment_percent: 7 },
            { id: 'rule-dec', name: 'Regel Dezimal', adjustment_method: 'earned_points_percent', adjustment_percent: 0.25 },
            { id: 'rule-max', name: 'Regel Maximum', adjustment_method: 'earned_points_percent', adjustment_percent: 100 },
            { id: 'rule-none', name: 'Ohne Regel' },
            { id: 'rule-bad-method', name: 'Fremde Methode', adjustment_method: 'other_method', adjustment_percent: 5 },
            { id: 'rule-zero', name: 'Regel Null', adjustment_method: 'earned_points_percent', adjustment_percent: 0 },
            { id: 'rule-over', name: 'Regel Über 100', adjustment_method: 'earned_points_percent', adjustment_percent: 120 },
            { id: 'rule-5dec', name: 'Regel Fünf Stellen', adjustment_method: 'earned_points_percent', adjustment_percent: 1.23456 },
        ].map((draft, index) => ({
            entry_definition_ids: [101 + index],
            mode: 'sign_adjust',
            target_partial_note_id: 'target-a',
            ...draft,
        }))
        const expectedRoles: Record<string, string> = {
            'Regel Sieben': 'Beeinflusst andere Note · ±7 Prozentpunkte pro Saldopunkt',
            'Regel Dezimal': 'Beeinflusst andere Note · ±0,25 Prozentpunkte pro Saldopunkt',
            'Regel Maximum': 'Beeinflusst andere Note · ±100 Prozentpunkte pro Saldopunkt',
            'Ohne Regel': 'Beeinflusst andere Note',
            'Fremde Methode': 'Beeinflusst andere Note',
            'Regel Null': 'Beeinflusst andere Note',
            'Regel Über 100': 'Beeinflusst andere Note',
            'Regel Fünf Stellen': 'Beeinflusst andere Note',
        }
        const serverDrafts: any[] = [
            { id: 'target-a', name: 'Punkt Basis', entry_definition_ids: [201], mode: 'at_50' },
            { id: 'target-saldo', name: 'Saldo Basis', entry_definition_ids: [202], mode: 'sign_grade', thresholds: { 1: 4, 2: 2, 3: 0, 4: -2 } },
            ...childDrafts,
            {
                id: 'rule-on-saldo-target', name: 'Regel Auf Saldo', entry_definition_ids: [110], mode: 'sign_adjust',
                target_partial_note_id: 'target-saldo', adjustment_method: 'earned_points_percent', adjustment_percent: 5,
            },
            {
                id: 'own-note-with-stray-fields', name: 'Eigene Note Mit Feldern', entry_definition_ids: [203], mode: 'at_50',
                adjustment_method: 'earned_points_percent', adjustment_percent: 5,
            },
        ]
        const { global } = overviewMountOptions(vi.fn(), 'Berechnung neu')
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({
                activeCategory: 'Berechnung neu',
                activeAreaId: 10,
                areas: [{ id: 10, name: 'Unterstufe', partial_note_drafts: serverDrafts }],
                entries: [
                    ...childDrafts.map((draft, index) => entryFixture({ id: 101 + index, name: `Plus ${index + 1}`, properties_mode: 'plus_minus' })),
                    entryFixture({ id: 110, name: 'Plus Ziel Saldo', properties_mode: 'plus_minus' }),
                    entryFixture({ id: 201, name: 'Punkt A', properties_mode: 'points', maximum_points: 20 }),
                    entryFixture({ id: 202, name: 'Punkt B', properties_mode: 'points', maximum_points: 20 }),
                    entryFixture({ id: 203, name: 'Punkt C', properties_mode: 'points', maximum_points: 20 }),
                ],
            }),
            global,
        })

        try {
            const overall = wrapper.get('.grading-overall')
            for (const [name, expectedRole] of Object.entries(expectedRoles)) {
                const button = contributorButtonByName(overall, name)
                expect(button.get('.grading-overall-contributor-role').text()).toBe(expectedRole)
                expect(button.find('.grading-overall-contributor-adjustment').exists())
                    .toBe(expectedRole.includes('·'))
                const copy = button.get('.grading-overall-contributor-copy').element
                expect(copy.children[0].classList.contains('grading-overall-contributor-name')).toBe(true)
                expect(copy.children[1].classList.contains('grading-overall-contributor-role')).toBe(true)
            }
            // Incompatible sign_grade target and non-sign_adjust modes never show the rule suffix.
            expect(contributorButtonByName(overall, 'Regel Auf Saldo').get('.grading-overall-contributor-role').text())
                .toBe('Beeinflusst andere Note')
            expectDraftWeightLabel(contributorButtonByName(overall, 'Eigene Note Mit Feldern'), 'Gewicht 1')
            expect(contributorButtonByName(overall, 'Eigene Note Mit Feldern').find('.grading-overall-contributor-adjustment').exists())
                .toBe(false)
            expect(overall.findAll('.grading-overall-contributor-adjustment')).toHaveLength(3)
        } finally {
            wrapper.unmount()
        }
    })

    it('gewichtet zwei eigene Teilnoten inline rechts atomar und speichert ohne name', async () => {
        setActivePinia(createPinia())
        const ownDrafts = [
            { id: 'own-1', name: 'Eigene Eins', entry_definition_ids: [101], mode: 'at_50' },
            { id: 'own-2', name: 'Eigene Zwei', entry_definition_ids: [102], mode: 'sign_grade', thresholds: { 1: 4, 2: 2, 3: 0, 4: -2 } },
            {
                id: 'adjust-child', name: 'Anpassung Kind', entry_definition_ids: [103], mode: 'sign_adjust',
                target_partial_note_id: 'own-1', adjustment_method: 'earned_points_percent', adjustment_percent: 5,
            },
        ]
        const area11Drafts = [{ id: 'other-area-own', name: 'Fremdbereich Eigene', entry_definition_ids: [301], mode: 'at_50', weight: 9 }]
        const areas = [
            { id: 10, name: 'Unterstufe', semester_count: 2, partial_note_drafts: ownDrafts },
            { id: 11, name: 'Oberstufe', partial_note_drafts: area11Drafts },
        ]
        const put = vi.fn(async (_url: string, payload: any) => {
            const weightsById = new Map(payload.partial_note_weights.map((row: any) => [row.id, row.weight]))
            const nextDrafts = areas[0].partial_note_drafts.map((draft: any) => weightsById.has(draft.id)
                ? { ...draft, weight: weightsById.get(draft.id) }
                : draft)
            return {
                data: {
                    data: {
                        id: 10,
                        name: 'NICHT ÜBERNEHMEN',
                        semester_count: 1,
                        partial_note_drafts: nextDrafts.map((draft: any) => ({ ...draft })),
                    },
                },
            }
        })
        vi.stubGlobal('axios', { put })
        const { global } = overviewMountOptions(vi.fn(), 'Berechnung neu')
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            attachTo: document.body,
            data: () => ({
                activeCategory: 'Berechnung neu',
                activeAreaId: 10,
                areas,
                gradingParts: [
                    { id: 20, teaching_entry_area_id: 10, name: 'Klassenarbeit', points_assessment_mode: 'sum_percent', allowed_entry_types: 'points', weight: 1 },
                ],
                entries: [
                    entryFixture({ id: 101, name: 'Plus A', properties_mode: 'plus_minus' }),
                    entryFixture({ id: 102, name: 'Plus B', properties_mode: 'plus_minus' }),
                    entryFixture({ id: 103, name: 'Plus C', properties_mode: 'plus_minus' }),
                    entryFixture({ id: 201, name: 'Punkt A', properties_mode: 'points', maximum_points: 20, teaching_entry_grading_part_id: 20 }),
                    entryFixture({ id: 301, name: 'Fremd A', properties_mode: 'points', maximum_points: 20, teaching_entry_area_id: 11 }),
                ],
            }),
            global,
        })

        const vm = wrapper.vm as any
        const overall = () => wrapper.get('.grading-overall')
        const inlineInput = (name: string) => rowControl(overall(), name, 'input.grading-overall-weight-input')

        try {
            // No draft header button or dialog; each own draft has its own right-side weight button, adjustment and legacy rows have none.
            expect(overall().find('.partial-note-weight-action').exists()).toBe(false)
            expect(overall().text()).not.toContain('Teilnoten gewichten')
            expect(overall().find('.grading-overall-header button').exists()).toBe(false)
            expect(wrapper.find('[aria-labelledby="partial-note-weight-dialog-title"]').exists()).toBe(false)
            expectDraftWeightLabel(contributorButtonByName(overall(), 'Eigene Eins'), 'Gewicht 1')
            expectDraftWeightLabel(contributorButtonByName(overall(), 'Eigene Zwei'), 'Gewicht 1')
            expect(contributorButtonByName(overall(), 'Anpassung Kind').get('.grading-overall-contributor-role').text())
                .toBe('Beeinflusst andere Note · ±5 Prozentpunkte pro Saldopunkt')
            expectDraftWeightLabel(contributorButtonByName(overall(), 'Anpassung Kind'), null)
            // Legacy contributors are not rendered in Berechnung neu, so only draft rows carry weight buttons.
            for (const legacyContributor of vm.neuOverallSummary.contributors) {
                expect(overall().findAll('button.grading-overall-contributor')
                    .filter((button: any) => button.get('.grading-overall-contributor-name').text() === legacyContributor.name)).toHaveLength(0)
            }
            expect(overall().findAll('button.grading-overall-weight-button')).toHaveLength(2)
            expect(overall().findAll('.grading-overall-contributor-entries')[0].text()).toBe('Plus A')

            // Weight button click replaces only that weight button, focuses the input and never opens the partial note dialog.
            await rowControl(overall(), 'Eigene Eins', 'button.grading-overall-weight-button').trigger('click')
            expect(vm.partialNoteDialogOpen).toBe(false)
            expect(vm.editingPartialNoteWeightKey).toBe('partial-note-own-1')
            expect(overall().find('input.grading-overall-weight-input').element.value).toBe('1')
            expect(inlineInput('Eigene Eins').attributes('aria-label')).toBe('Gewicht Eigene Eins')
            expect(inlineInput('Eigene Eins').attributes('inputmode')).toBe('decimal')
            expect(inlineInput('Eigene Eins').attributes('type')).toBe('text')
            expect(overall().findAll('button.grading-overall-weight-button')).toHaveLength(1)
            expect(rowControl(overall(), 'Eigene Zwei', 'button.grading-overall-weight-button').element.disabled).toBe(true)
            expect(contributorButtonByName(overall(), 'Eigene Eins').element.disabled).toBe(true)
            await vi.waitFor(() => expect(document.activeElement).toBe(inlineInput('Eigene Eins').element))

            // Only one inline editor at a time; blur never saves.
            vm.startPartialNoteWeightEdit('partial-note-own-2')
            expect(vm.editingPartialNoteWeightKey).toBe('partial-note-own-1')
            await inlineInput('Eigene Eins').setValue('2')
            await inlineInput('Eigene Eins').trigger('blur')
            expect(put).not.toHaveBeenCalled()
            expect(inlineInput('Eigene Eins').element.value).toBe('2')

            // Confirm via check button sends one atomic PUT for all own drafts and only updates partial_note_drafts.
            await rowControl(overall(), 'Eigene Eins', 'button.grading-overall-weight-save').trigger('click')
            await vi.waitFor(() => expect(vm.editingPartialNoteWeightKey).toBeNull())
            expect(vm.isSavingPartialNoteWeights).toBe(false)
            expect(vm.partialNoteDialogOpen).toBe(false)
            expect(put).toHaveBeenCalledTimes(1)
            expect(put).toHaveBeenCalledWith('/api/admin/teaching/entry_areas/10', {
                partial_note_weights: [
                    { id: 'own-1', weight: 2 },
                    { id: 'own-2', weight: 1 },
                ],
            })
            expect(put.mock.calls[0][1]).not.toHaveProperty('name')
            expect(Object.keys(put.mock.calls[0][1])).toEqual(['partial_note_weights'])

            const currentArea10 = vm.areas.find((area: any) => area.id === 10)
            const currentArea11 = vm.areas.find((area: any) => area.id === 11)
            expect(currentArea10.name).toBe('Unterstufe')
            expect(currentArea10.semester_count).toBe(2)
            expect(currentArea10.partial_note_drafts.find((draft: any) => draft.id === 'own-1').weight).toBe(2)
            expect(currentArea10.partial_note_drafts.find((draft: any) => draft.id === 'own-2').weight).toBe(1)
            expect(currentArea10.partial_note_drafts.find((draft: any) => draft.id === 'adjust-child').weight).toBeUndefined()
            expect(currentArea11.partial_note_drafts).toEqual(area11Drafts)

            expectDraftWeightLabel(contributorButtonByName(overall(), 'Eigene Eins'), 'Gewicht 2')
            expectDraftWeightLabel(contributorButtonByName(overall(), 'Eigene Zwei'), 'Gewicht 1')

            // Separate Teilnoten button still opens the Teilnoten dialog when no inline weight editor is active.
            await contributorButtonByName(overall(), 'Eigene Eins').trigger('click')
            expect(vm.partialNoteDialogOpen).toBe(true)
            expect(vm.editingPartialNoteId).toBe('own-1')
            expect(openDialog(wrapper).text()).toContain('Teilnote bearbeiten')
            vm.closePartialNoteDialog()
            await vm.$nextTick()

            // Decimal comma via Enter saves 2.5 and formats back to Gewicht 2,5; Abbrechen discards without request.
            await rowControl(overall(), 'Eigene Eins', 'button.grading-overall-weight-button').trigger('click')
            expect(inlineInput('Eigene Eins').element.value).toBe('2')
            await inlineInput('Eigene Eins').setValue('2,5')
            await inlineInput('Eigene Eins').trigger('keydown', { key: 'Enter' })
            await vi.waitFor(() => expect(vm.editingPartialNoteWeightKey).toBeNull())
            expect(put).toHaveBeenCalledTimes(2)
            expect(put).toHaveBeenLastCalledWith('/api/admin/teaching/entry_areas/10', {
                partial_note_weights: [
                    { id: 'own-1', weight: 2.5 },
                    { id: 'own-2', weight: 1 },
                ],
            })
            expectDraftWeightLabel(contributorButtonByName(overall(), 'Eigene Eins'), 'Gewicht 2,5')

            await rowControl(overall(), 'Eigene Eins', 'button.grading-overall-weight-button').trigger('click')
            expect(inlineInput('Eigene Eins').element.value).toBe('2,5')
            await inlineInput('Eigene Eins').setValue('8')
            await rowControl(overall(), 'Eigene Eins', 'button.grading-overall-weight-cancel').trigger('click')
            await vm.$nextTick()
            expect(vm.editingPartialNoteWeightKey).toBeNull()
            expect(overall().find('input.grading-overall-weight-input').exists()).toBe(false)
            expect(put).toHaveBeenCalledTimes(2)
            expectDraftWeightLabel(contributorButtonByName(overall(), 'Eigene Eins'), 'Gewicht 2,5')
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('zeigt inline Teilnoten-Gewichte erst ab zwei eigenen Drafts, getrennt von Legacy-Gewichtung und auch in PROD', async () => {
        setActivePinia(createPinia())
        const twoOwnDrafts = [
            { id: 'own-a', name: 'Eigene A', entry_definition_ids: [101], mode: 'custom_points', thresholds: { 1: 18, 2: 14, 3: 10, 4: 6 } },
            { id: 'own-b', name: 'Eigene B', entry_definition_ids: [102], mode: 'at_50', weight: 3 },
        ]
        const baseFixture = (drafts: any[]) => ({
            activeCategory: 'Berechnung neu',
            activeAreaId: 10,
            areas: [{ id: 10, name: 'Unterstufe', partial_note_drafts: drafts }],
            entries: [
                entryFixture({ id: 101, name: 'Aufgabe A', properties_mode: 'points', maximum_points: 20 }),
                entryFixture({ id: 102, name: 'Aufgabe B', properties_mode: 'points', maximum_points: 20 }),
                entryFixture({ id: 103, name: 'Plus A', properties_mode: 'plus_minus' }),
            ],
        })
        const mountCase = (drafts: any[], legacyDisabled = false) => shallowMount({
            ...Entries,
            beforeMount() {},
            computed: { ...(Entries as any).computed, legacyNeuCalculationMutationsDisabled: () => legacyDisabled },
        }, {
            attachTo: document.body,
            data: () => baseFixture(drafts),
            global: overviewMountOptions(vi.fn(), 'Berechnung neu').global,
        })

        const cases = [
            [],
            [twoOwnDrafts[0]],
            [
                twoOwnDrafts[0],
                { id: 'only-adjust', name: 'Nur Anpassung', entry_definition_ids: [103], mode: 'sign_adjust', target_partial_note_id: 'own-a' },
            ],
            [
                { id: 'adjust-a', name: 'Anpassung A', entry_definition_ids: [103], mode: 'sign_adjust' },
                { id: 'adjust-b', name: 'Anpassung B', entry_definition_ids: [103], mode: 'sign_adjust' },
            ],
        ]
        for (const drafts of cases) {
            const wrapper = mountCase(drafts)
            try {
                const overall = wrapper.get('.grading-overall')
                expect(overall.find('.partial-note-weight-action').exists()).toBe(false)
                expect(overall.find('button.grading-overall-weight-button').exists()).toBe(false)
                expect(overall.find('.grading-overall-weight-connector').exists()).toBe(false)
                expect(overall.text()).not.toContain('Gewicht ')
                if (drafts.some((draft) => draft.id === 'own-a')) {
                    expect(contributorButtonByName(overall, 'Eigene A').get('.grading-overall-contributor-role').text())
                        .toBe('Eigene Note')
                    expectDraftWeightLabel(contributorButtonByName(overall, 'Eigene A'), null)
                }
                for (const draft of drafts.filter((item) => item.mode === 'sign_adjust')) {
                    expectDraftWeightLabel(contributorButtonByName(overall, draft.name), null)
                }
                ;(wrapper.vm as any).startPartialNoteWeightEdit('partial-note-own-a')
                expect((wrapper.vm as any).editingPartialNoteWeightKey).toBeNull()
                expect(overall.find('input.grading-overall-weight-input').exists()).toBe(false)
            } finally {
                wrapper.unmount()
            }
        }

        // PROD disables legacy mutation actions, but draft contributors and their inline weight buttons stay usable.
        const put = vi.fn(async (_url: string, payload: any) => ({
            data: {
                data: {
                    id: 10,
                    partial_note_drafts: twoOwnDrafts.map((draft) => ({
                        ...draft,
                        weight: payload.partial_note_weights.find((row: any) => row.id === draft.id)?.weight ?? draft.weight,
                    })),
                },
            },
        }))
        vi.stubGlobal('axios', { put })
        const prodWrapper = mountCase(twoOwnDrafts, true)
        try {
            const prodOverall = prodWrapper.get('.grading-overall')
            expect((prodWrapper.vm as any).legacyNeuCalculationMutationsDisabled).toBe(true)
            expect(prodOverall.get('.grading-overall-header').findAll('button')).toHaveLength(0)
            expect(contributorButtonByName(prodOverall, 'Eigene A').element.disabled).toBe(false)
            expectDraftWeightLabel(contributorButtonByName(prodOverall, 'Eigene B'), 'Gewicht 3')

            await rowControl(prodOverall, 'Eigene A', 'button.grading-overall-weight-button').trigger('click')
            expect((prodWrapper.vm as any).partialNoteDialogOpen).toBe(false)
            expect(rowControl(prodWrapper.get('.grading-overall'), 'Eigene A', 'input.grading-overall-weight-input').attributes('inputmode')).toBe('decimal')
            await rowControl(prodWrapper.get('.grading-overall'), 'Eigene A', 'input.grading-overall-weight-input').setValue('4')
            await rowControl(prodWrapper.get('.grading-overall'), 'Eigene A', 'button.grading-overall-weight-save').trigger('click')
            await vi.waitFor(() => expect((prodWrapper.vm as any).editingPartialNoteWeightKey).toBeNull())
            expect(put).toHaveBeenCalledWith('/api/admin/teaching/entry_areas/10', {
                partial_note_weights: [
                    { id: 'own-a', weight: 4 },
                    { id: 'own-b', weight: 3 },
                ],
            })
            expectDraftWeightLabel(contributorButtonByName(prodWrapper.get('.grading-overall'), 'Eigene A'), 'Gewicht 4')
            expect(put.mock.calls[0][1]).toEqual({
                partial_note_weights: [
                    { id: 'own-a', weight: 4 },
                    { id: 'own-b', weight: 3 },
                ],
            })
        } finally {
            prodWrapper.unmount()
        }

        // Legacy actionLabel 'Gewichtung bearbeiten' and legacy dialog stay separate from inline draft weights.
        const legacyCollisionWrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            attachTo: document.body,
            data: () => {
                const fixture = berechnungNeuLockFixture()
                fixture.areas[0].grading_part_groups = []
                fixture.areas[0].partial_note_drafts = [
                    ...twoOwnDrafts,
                    { id: 'adjust-under', name: 'Angeschoben', entry_definition_ids: [103], mode: 'sign_adjust', target_partial_note_id: 'own-a' },
                ]
                return {
                    ...fixture,
                    activeCategory: 'Berechnung neu',
                    activeAreaId: 10,
                }
            },
            global: overviewMountOptions(vi.fn().mockResolvedValue(undefined), 'Berechnung neu').global,
        })
        try {
            const vm = legacyCollisionWrapper.vm as any
            // Berechnung neu never offers the legacy weight action; inline draft weights stay independent.
            expect(vm.neuOverallSummary.actionLabel).toBe('Gewichtung bearbeiten')
            const header = legacyCollisionWrapper.get('.grading-overall-header')
            expect(header.findAll('button')).toHaveLength(0)
            expect(header.find('.partial-note-weight-action').exists()).toBe(false)

            const legacyOverall = legacyCollisionWrapper.get('.grading-overall')
            expectDraftWeightLabel(contributorButtonByName(legacyOverall, 'Eigene A'), 'Gewicht 1')
            expectDraftWeightLabel(contributorButtonByName(legacyOverall, 'Angeschoben'), null)
            expect(legacyOverall.findAll('button.grading-overall-contributor').some((button: any) => button.text().includes('Schularbeiten'))).toBe(false)

            await rowControl(legacyOverall, 'Eigene A', 'button.grading-overall-weight-button').trigger('click')
            expect(vm.editingPartialNoteWeightKey).toBe('partial-note-own-a')
            expect(vm.gradingWeightDialogOpen).toBe(false)
            expect(vm.partialNoteDialogOpen).toBe(false)
            await rowControl(legacyOverall, 'Eigene A', 'input.grading-overall-weight-input').trigger('keydown', { key: 'Escape' })
            await legacyCollisionWrapper.vm.$nextTick()
            expect(vm.editingPartialNoteWeightKey).toBeNull()
            expect(put).toHaveBeenCalledTimes(1)

            // Alte Gewichtung remains available and unchanged in the Berechnung tab.
            await legacyCollisionWrapper.setData({ activeCategory: 'Berechnung' })
            const weightTrigger = legacyCollisionWrapper.findAll('button.grading-block-weight')[0]
            expect(weightTrigger).toBeTruthy()
            await weightTrigger.trigger('click')
            expect(vm.gradingWeightDialogOpen).toBe(true)
            expect(vm.partialNoteDialogOpen).toBe(false)
            expect(vm.editingPartialNoteWeightKey).toBeNull()
            vm.closeGradingWeightDialog()
        } finally {
            legacyCollisionWrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('prüft inline Gewichtsgrenzen, Komma, Retry, Escape-Fokus und Kontextschutz auch bei A-B-A-Wechsel', async () => {
        setActivePinia(createPinia())
        const initialDrafts = [
            { id: 'own-a', name: 'Alpha', entry_definition_ids: [101], mode: 'at_50' },
            { id: 'own-b', name: 'Beta', entry_definition_ids: [102], mode: 'over_50', weight: 2.5 },
            { id: 'own-c', name: 'Gamma', entry_definition_ids: [103], mode: 'sign_grade', weight: 50 },
            { id: 'adjust-x', name: 'Nebenanpassung', entry_definition_ids: [104], mode: 'sign_adjust', target_partial_note_id: 'own-a' },
        ]
        const otherAreaDrafts = [{ id: 'area11-own', name: 'Elf A', entry_definition_ids: [201], mode: 'at_50' }, { id: 'area11-own2', name: 'Elf B', entry_definition_ids: [202], mode: 'at_50' }]
        const area10 = { id: 10, name: 'Unterstufe', partial_note_drafts: initialDrafts.map((draft) => ({ ...draft })) }
        const area11 = { id: 11, name: 'Oberstufe', partial_note_drafts: otherAreaDrafts.map((draft) => ({ ...draft })) }
        let resolvePending: (() => void) | null = null
        let rejectPending: ((reason: any) => void) | null = null
        let nextBehavior: 'ok' | 'reject' | 'network' | 'incomplete' | 'deferred-ok' | 'deferred-reject' = 'ok'
        const put = vi.fn((_url: string, payload: any) => {
            if (nextBehavior === 'reject') {
                return Promise.reject({ response: { data: { message: 'Serverfehler', errors: { partial_note_weights: ['Ungültige Gewichtung'] } } } })
            }
            if (nextBehavior === 'network') {
                return Promise.reject(new Error('Network Error'))
            }
            if (nextBehavior === 'incomplete') {
                return Promise.resolve({ data: { data: { id: 10, name: 'Unterstufe' } } })
            }
            const drafts = area10.partial_note_drafts.map((draft: any) => {
                const row = payload.partial_note_weights.find((item: any) => item.id === draft.id)
                return row ? { ...draft, weight: row.weight } : { ...draft }
            })
            const response = { data: { data: { id: 10, partial_note_drafts: drafts } } }
            if (nextBehavior === 'deferred-ok') {
                return new Promise((resolve) => { resolvePending = () => resolve(response) })
            }
            if (nextBehavior === 'deferred-reject') {
                return new Promise((_resolve, reject) => {
                    rejectPending = () => reject({ response: { data: { message: 'Später Serverfehler' } } })
                })
            }
            return Promise.resolve(response)
        })
        vi.stubGlobal('axios', { put })
        const { global } = overviewMountOptions(vi.fn().mockResolvedValue(undefined), 'Berechnung neu')
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            attachTo: document.body,
            data: () => ({
                activeCategory: 'Berechnung neu',
                activeAreaId: 10,
                areas: [area10, area11],
                entries: [
                    entryFixture({ id: 101, name: 'P1', properties_mode: 'points', maximum_points: 20 }),
                    entryFixture({ id: 102, name: 'P2', properties_mode: 'points', maximum_points: 20 }),
                    entryFixture({ id: 103, name: 'S1', properties_mode: 'plus_minus' }),
                    entryFixture({ id: 104, name: 'S2', properties_mode: 'plus_minus' }),
                    entryFixture({ id: 201, name: 'P11', properties_mode: 'points', maximum_points: 20, teaching_entry_area_id: 11 }),
                    entryFixture({ id: 202, name: 'P12', properties_mode: 'points', maximum_points: 20, teaching_entry_area_id: 11 }),
                ],
            }),
            global,
        })

        const vm = wrapper.vm as any
        const overall = () => wrapper.get('.grading-overall')
        const inputFor = (name: string) => rowControl(overall(), name, 'input.grading-overall-weight-input')
        const saveFor = (name: string) => rowControl(overall(), name, 'button.grading-overall-weight-save')
        const weightButtonFor = (name: string) => rowControl(overall(), name, 'button.grading-overall-weight-button')
        const openInline = async (name: string) => {
            await weightButtonFor(name).trigger('click')
            await vi.waitFor(() => expect(inputFor(name).exists()).toBe(true))
        }

        try {
            // Three own draft weight buttons (default 1, stored 2,5, stored 50); sign_adjust never gets one.
            expect(overall().findAll('button.grading-overall-weight-button')).toHaveLength(3)
            expectDraftWeightLabel(contributorButtonByName(overall(), 'Alpha'), 'Gewicht 1')
            expectDraftWeightLabel(contributorButtonByName(overall(), 'Beta'), 'Gewicht 2,5')
            expectDraftWeightLabel(contributorButtonByName(overall(), 'Gamma'), 'Gewicht 50')
            expectDraftWeightLabel(contributorButtonByName(overall(), 'Nebenanpassung'), null)

            await openInline('Alpha')
            expect(inputFor('Alpha').element.value).toBe('1')
            expect(overall().findAll('input.grading-overall-weight-input')).toHaveLength(1)
            expect(put).not.toHaveBeenCalled()

            // >0 to 1000 inclusive, max 4 decimals, comma allowed; zero and invalid values block Enter and check button.
            for (const invalid of ['', '0', '0,0000', '-1', '1000,5', '1001', '1,23456', 'abc']) {
                await inputFor('Alpha').setValue(invalid)
                expect(saveFor('Alpha').element.disabled).toBe(true)
                expect(rowControl(overall(), 'Alpha', '.grading-overall-weight-error').text())
                    .toContain('über 0 bis 1000 mit höchstens vier Nachkommastellen')
                await inputFor('Alpha').trigger('keydown', { key: 'Enter' })
                await vm.savePartialNoteWeight()
                expect(put).not.toHaveBeenCalled()
                expect(vm.editingPartialNoteWeightKey).toBe('partial-note-own-a')
            }
            for (const valid of ['0,0001', '1000', '12,3456']) {
                await inputFor('Alpha').setValue(valid)
                expect(saveFor('Alpha').element.disabled).toBe(false)
                expect(overall().find('.grading-overall-weight-error').exists()).toBe(false)
            }

            // Server validation error stays inline, keeps typed input and allows retry via check button.
            const draftsBeforeError = area10.partial_note_drafts
            nextBehavior = 'reject'
            await inputFor('Alpha').setValue('2,5')
            await inputFor('Alpha').trigger('keydown', { key: 'Enter' })
            await vi.waitFor(() => expect(overall().find('.grading-overall-weight-error').exists()).toBe(true))
            expect(rowControl(overall(), 'Alpha', '.grading-overall-weight-error').text()).toBe('Ungültige Gewichtung')
            expect(inputFor('Alpha').element.value).toBe('2,5')
            expect(vm.isSavingPartialNoteWeights).toBe(false)
            expect(vm.editingPartialNoteWeightKey).toBe('partial-note-own-a')
            expect(area10.partial_note_drafts).toBe(draftsBeforeError)
            expect(put).toHaveBeenCalledTimes(1)
            expect(put).toHaveBeenLastCalledWith('/api/admin/teaching/entry_areas/10', {
                partial_note_weights: [
                    { id: 'own-a', weight: 2.5 },
                    { id: 'own-b', weight: 2.5 },
                    { id: 'own-c', weight: 50 },
                ],
            })

            expect(saveFor('Alpha').element.disabled).toBe(false)
            nextBehavior = 'ok'
            await saveFor('Alpha').trigger('click')
            await vi.waitFor(() => expect(vm.editingPartialNoteWeightKey).toBeNull())
            expect(put).toHaveBeenCalledTimes(2)
            expect(area10.partial_note_drafts.find((draft: any) => draft.id === 'own-a').weight).toBe(2.5)
            expectDraftWeightLabel(contributorButtonByName(overall(), 'Alpha'), 'Gewicht 2,5')

            // Incomplete response and network error keep input value and inline message; Escape discards without new request and restores focus.
            await openInline('Alpha')
            expect(inputFor('Alpha').element.value).toBe('2,5')
            nextBehavior = 'incomplete'
            await inputFor('Alpha').setValue('3,25')
            await saveFor('Alpha').trigger('click')
            await vi.waitFor(() => expect(overall().find('.grading-overall-weight-error').text()).toContain('Die Gewichtungen konnten nicht gespeichert werden.'))
            expect(inputFor('Alpha').element.value).toBe('3,25')

            nextBehavior = 'network'
            await inputFor('Alpha').setValue('4,5')
            await inputFor('Alpha').trigger('keydown', { key: 'Enter' })
            await vi.waitFor(() => expect(overall().find('.grading-overall-weight-error').text()).toContain('Die Gewichtungen konnten nicht gespeichert werden.'))
            expect(inputFor('Alpha').element.value).toBe('4,5')
            expect(put).toHaveBeenCalledTimes(4)
            const callsBeforeEscape = put.mock.calls.length
            await inputFor('Alpha').trigger('keydown', { key: 'Escape' })
            await vi.waitFor(() => expect(overall().find('input.grading-overall-weight-input').exists()).toBe(false))
            expect(put.mock.calls.length).toBe(callsBeforeEscape)
            expectDraftWeightLabel(contributorButtonByName(overall(), 'Alpha'), 'Gewicht 2,5')
            expect(document.activeElement).toBe(weightButtonFor('Alpha').element)
            expect(weightButtonFor('Alpha').attributes('data-weight-key')).toBe('partial-note-own-a')

            // Escape on Beta restores focus to Beta's own weight button.
            await openInline('Beta')
            expect(inputFor('Beta').element.value).toBe('2,5')
            await inputFor('Beta').setValue('9')
            await inputFor('Beta').trigger('keydown', { key: 'Escape' })
            await vi.waitFor(() => expect(overall().find('input.grading-overall-weight-input').exists()).toBe(false))
            expect(put).toHaveBeenCalledTimes(4)
            expectDraftWeightLabel(contributorButtonByName(overall(), 'Beta'), 'Gewicht 2,5')
            expect(document.activeElement).toBe(weightButtonFor('Beta').element)
            expect(weightButtonFor('Beta').attributes('data-weight-key')).toBe('partial-note-own-b')

            // Changing category discards open editor without request and without reopening when returning.
            await openInline('Alpha')
            await inputFor('Alpha').setValue('7')
            await wrapper.setData({ activeCategory: 'Benotung' })
            await vm.$nextTick()
            expect(vm.editingPartialNoteWeightKey).toBeNull()
            await wrapper.setData({ activeCategory: 'Berechnung neu' })
            await vm.$nextTick()
            expect(overall().find('input.grading-overall-weight-input').exists()).toBe(false)
            expect(put).toHaveBeenCalledTimes(4)

            // A -> B -> A during pending PUT discards editor state and ignores retired success response.
            const draftsBeforeContextChange = area10.partial_note_drafts
            const area11DraftsBefore = area11.partial_note_drafts
            await openInline('Alpha')
            nextBehavior = 'deferred-ok'
            await inputFor('Alpha').setValue('6')
            await inputFor('Alpha').trigger('keydown', { key: 'Enter' })
            await vi.waitFor(() => expect(vm.isSavingPartialNoteWeights).toBe(true))
            expect(inputFor('Alpha').element.disabled).toBe(true)
            expect(saveFor('Alpha').element.disabled).toBe(true)
            expect(overall().get<HTMLButtonElement>('button[aria-label="Abbrechen"]').element.disabled).toBe(true)
            await inputFor('Alpha').trigger('keydown', { key: 'Escape' })
            expect(inputFor('Alpha').exists()).toBe(true)
            expect(put).toHaveBeenCalledTimes(5)

            await wrapper.setData({ activeAreaId: 11 })
            await vm.$nextTick()
            expect(vm.editingPartialNoteWeightKey).toBeNull()
            expect(vm.isSavingPartialNoteWeights).toBe(false)
            expect(overall().find('input.grading-overall-weight-input').exists()).toBe(false)
            expect(overall().findAll('button.grading-overall-weight-button')).toHaveLength(2)

            await wrapper.setData({ activeAreaId: 10 })
            await vm.$nextTick()
            expect(vm.editingPartialNoteWeightKey).toBeNull()
            expect(overall().find('input.grading-overall-weight-input').exists()).toBe(false)

            resolvePending!()
            await vm.$nextTick()
            await new Promise((resolve) => setTimeout(resolve, 0))
            expect(area10.partial_note_drafts).toBe(draftsBeforeContextChange)
            expect(area10.partial_note_drafts.find((draft: any) => draft.id === 'own-a').weight).toBe(2.5)
            expect(area11.partial_note_drafts).toBe(area11DraftsBefore)
            expect(vm.editingPartialNoteWeightKey).toBeNull()
            expect(vm.isSavingPartialNoteWeights).toBe(false)
            expect(overall().find('.grading-overall-weight-error').exists()).toBe(false)

            // Retired rejection after A -> B -> A is also ignored and does not surface an error.
            await openInline('Gamma')
            nextBehavior = 'deferred-reject'
            await inputFor('Gamma').trigger('keydown', { key: 'Enter' })
            await vi.waitFor(() => expect(vm.isSavingPartialNoteWeights).toBe(true))
            await wrapper.setData({ activeAreaId: 11 })
            await vm.$nextTick()
            await wrapper.setData({ activeAreaId: 10 })
            await vm.$nextTick()
            rejectPending!(null)
            await new Promise((resolve) => setTimeout(resolve, 0))
            await vm.$nextTick()
            expect(vm.editingPartialNoteWeightKey).toBeNull()
            expect(vm.isSavingPartialNoteWeights).toBe(false)
            expect(overall().find('.grading-overall-weight-error').exists()).toBe(false)
            expect(area10.partial_note_drafts).toBe(draftsBeforeContextChange)
            expect(put).toHaveBeenCalledTimes(6)

            // Loading guard prevents opening and saving inline weights while isLoading.
            nextBehavior = 'ok'
            await wrapper.setData({ isLoading: true })
            await vm.$nextTick()
            expect(overall().findAll('button.grading-overall-weight-button').every((button: any) => button.element.disabled)).toBe(true)
            vm.startPartialNoteWeightEdit('partial-note-own-a')
            expect(vm.editingPartialNoteWeightKey).toBeNull()
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('gruppiert eigene Teilnoten mit getrennten Gewichtsebenen, zeigt eine Prüfung ohne Gewicht und löst nur den Rahmen auf', async () => {
        setActivePinia(createPinia())
        const own1Id = '11111111-1111-4111-8111-111111111111'
        const own2Id = '22222222-2222-4222-8222-222222222222'
        const adjustId = '33333333-3333-4333-8333-333333333333'
        const groupId = '44444444-4444-4444-8444-444444444444'
        const pruefungId = '55555555-5555-4555-8555-555555555555'
        const serverDrafts: any[] = [
            { id: own1Id, name: 'Aufträge', entry_definition_ids: [101], mode: 'at_50', weight: 60 },
            { id: own2Id, name: 'Mitarbeit', entry_definition_ids: [102], mode: 'at_50', weight: 40 },
            {
                id: adjustId, name: 'Plus-Anpassung', entry_definition_ids: [103], mode: 'sign_adjust',
                target_partial_note_id: own1Id, adjustment_method: 'earned_points_percent', adjustment_percent: 5,
            },
        ]
        const put = vi.fn(async (url: string, payload: any) => {
            if (url === '/api/admin/teaching/entry_areas/10/partial-note-drafts') {
                serverDrafts.push({ ...payload, id: payload.id ?? pruefungId })
            } else if (url === '/api/admin/teaching/entry_areas/10') {
                if (payload.partial_note_group) {
                    const groupPayload = payload.partial_note_group
                    const index = serverDrafts.findIndex((draft) => draft.id === groupPayload.id && draft.mode === 'draft_group')
                    if (groupPayload.member_ids.length === 0) {
                        if (index >= 0) serverDrafts.splice(index, 1)
                    } else if (index >= 0) {
                        serverDrafts[index] = { ...serverDrafts[index], name: groupPayload.name, member_ids: [...groupPayload.member_ids] }
                    } else {
                        serverDrafts.push({
                            id: groupId,
                            name: groupPayload.name,
                            mode: 'draft_group',
                            entry_definition_ids: [],
                            member_ids: [...groupPayload.member_ids],
                        })
                    }
                } else if (payload.partial_note_weights) {
                    const weightsById = new Map(payload.partial_note_weights.map((row: any) => [row.id, row.weight]))
                    for (let index = 0; index < serverDrafts.length; index++) {
                        if (weightsById.has(serverDrafts[index].id)) {
                            serverDrafts[index] = { ...serverDrafts[index], weight: weightsById.get(serverDrafts[index].id) }
                        }
                    }
                }
            }
            return {
                data: {
                    data: {
                        id: 10,
                        name: 'Servername bleibt außen vor',
                        partial_note_drafts: serverDrafts.map((draft) => ({ ...draft })),
                    },
                },
            }
        })
        vi.stubGlobal('axios', { put })
        const { global } = overviewMountOptions(vi.fn(), 'Berechnung neu')
        const mountScenario = () => shallowMount({ ...Entries, beforeMount() {} }, {
            attachTo: document.body,
            data: () => ({
                activeCategory: 'Berechnung neu',
                activeAreaId: 10,
                areas: [{ id: 10, name: 'Unterstufe', semester_count: 2, partial_note_drafts: serverDrafts.map((draft) => ({ ...draft })) }],
                entries: [
                    entryFixture({ id: 101, name: 'Auftrag A', properties_mode: 'points', fixed_properties: [], maximum_points: 20 }),
                    entryFixture({ id: 102, name: 'Mitarbeit A', properties_mode: 'points', fixed_properties: [], maximum_points: 10 }),
                    entryFixture({ id: 103, name: 'Plus A', properties_mode: 'plus_minus' }),
                    entryFixture({ id: 105, name: 'Prüfung', properties_mode: 'fixed', fixed_properties: ['1', '2', '3', '4', '5'] }),
                    entryFixture({ id: 106, name: 'Freitextnotiz', properties_mode: 'free', fixed_properties: ['1', '2', '3'] }),
                    entryFixture({ id: 107, name: 'Dreierliste', properties_mode: 'fixed', fixed_properties: ['1', '2', '3'] }),
                    entryFixture({ id: 109, name: 'Nachschreibeprüfung', properties_mode: 'fixed', fixed_properties: ['1', '2', '3', '4', '5'] }),
                ],
            }),
            global: {
                ...global,
                stubs: {
                    ...global.stubs,
                    'v-text-field': defineComponent({
                        props: { modelValue: [String, Number] },
                        emits: ['update:modelValue'],
                        template: '<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)">',
                    }),
                },
            },
        })

        let wrapper = mountScenario()
        const vm = () => wrapper.vm as any
        const overall = () => wrapper.get('.grading-overall')
        const rootList = () => overall().get('ul.grading-overall-contributors')
        const directItems = (list: any) => list.findAll('li').filter((item: any) => item.element.parentElement === list.element)
        const rootItemByName = (name: string) => {
            const match = directItems(rootList()).find((item: any) => {
                const label = item.find('button.grading-overall-contributor .grading-overall-contributor-name')
                return label.exists() && label.text() === name
            })
            expect(match, `Expected root contributor "${name}"`).toBeTruthy()
            return match
        }
        const buttonsNamed = (name: string) => overall().findAll('button.grading-overall-contributor')
            .filter((button: any) => button.get('.grading-overall-contributor-name').text() === name)
        const weightOf = (name: string) => {
            const button = contributorButtonByName(overall(), name)
            const row = button.element.closest('.grading-overall-weighted-row')
            const weightButton = row?.querySelector('button.grading-overall-weight-button')
            return weightButton?.textContent?.trim() ?? null
        }
        const childNamesUnder = (parentButton: any) => {
            const li = parentButton.element.closest('li')
            const directList = Array.from(li?.children ?? []).find((node) => node.tagName === 'UL')
            const content = Array.from(li?.children ?? []).find((node) => node.classList?.contains('grading-overall-subitem-content'))
            const subList = directList ?? Array.from(content?.children ?? []).find((node) => node.tagName === 'UL')
            if (!subList) return []
            return Array.from(subList.children).map((child) =>
                (child as HTMLElement).querySelector('button.grading-overall-contributor .grading-overall-contributor-name')?.textContent?.trim())
        }
        const groupDialog = () => wrapper.get('[aria-labelledby="partial-note-group-dialog-title"]')
        const groupDialogOpen = () => wrapper.find('[aria-labelledby="partial-note-group-dialog-title"]').exists()
        const noteDialog = () => wrapper.get('[aria-labelledby="partial-note-dialog-title"]')
        const directNoteAction = () => wrapper.find('.grading-available-panel .grading-available-direct-note')

        try {
            // Initial weights 60/40 inline at top level; button offered for two ungrouped own notes.
            expectDraftWeightLabel(contributorButtonByName(overall(), 'Aufträge'), 'Gewicht 60')
            expectDraftWeightLabel(contributorButtonByName(overall(), 'Mitarbeit'), 'Gewicht 40')
            expect(buttonWithText(overall(), 'Teilnoten gruppieren')).toBeTruthy()

            // Direct action only for exactly one genuine 1-5 standard grade LF, never free text or partial fixed lists.
            expect(directNoteAction().exists()).toBe(false)
            await wrapper.get('.grading-available-panel input[value="106"]').setValue(true)
            expect(directNoteAction().exists()).toBe(false)
            await wrapper.get('.grading-available-panel input[value="106"]').setValue(false)
            await wrapper.get('.grading-available-panel input[value="107"]').setValue(true)
            expect(directNoteAction().exists()).toBe(false)
            await wrapper.get('.grading-available-panel input[value="107"]').setValue(false)
            await wrapper.get('.grading-available-panel input[value="105"]').setValue(true)
            expect(directNoteAction().exists()).toBe(true)
            await wrapper.get('.grading-available-panel input[value="109"]').setValue(true)
            expect(directNoteAction().exists()).toBe(false)
            await wrapper.get('.grading-available-panel input[value="109"]').setValue(false)
            await wrapper.get('.grading-available-panel input[value="105"]').setValue(false)
            expect(directNoteAction().exists()).toBe(false)

            // Create group dialog: name required, own partial notes only, at least two selected.
            await buttonWithText(overall(), 'Teilnoten gruppieren').trigger('click')
            expect(groupDialogOpen()).toBe(true)
            const memberCard = (name: string) => groupDialog().findAll('button.partial-note-group-member-option')
                .find((card: any) => card.get('.grading-group-option-name').text() === name)
            expect(groupDialog().findAll('button.partial-note-group-member-option .grading-group-option-name').map((node: any) => node.text()))
                .toEqual(['Aufträge', 'Mitarbeit'])
            expect(memberCard('Aufträge')!.attributes('aria-pressed')).toBe('true')
            expect(memberCard('Mitarbeit')!.attributes('aria-pressed')).toBe('true')
            expect(buttonWithText(groupDialog(), 'Speichern').element.disabled).toBe(true)
            await groupDialog().get('input[aria-label="Name der Gruppe"]').setValue('Leistungsblock')
            await memberCard('Mitarbeit')!.trigger('click')
            expect(buttonWithText(groupDialog(), 'Speichern').element.disabled).toBe(true)
            await memberCard('Mitarbeit')!.trigger('click')
            expect(buttonWithText(groupDialog(), 'Speichern').element.disabled).toBe(false)
            await buttonWithText(groupDialog(), 'Speichern').trigger('click')
            await vi.waitFor(() => expect(groupDialogOpen()).toBe(false))

            expect(put).toHaveBeenCalledTimes(1)
            expect(put).toHaveBeenLastCalledWith('/api/admin/teaching/entry_areas/10', {
                partial_note_group: { name: 'Leistungsblock', member_ids: [own1Id, own2Id] },
            })

            // Remount from server list proves the group and its nesting are persisted and restored, not local-only state.
            wrapper.unmount()
            wrapper = mountScenario()

            const groupButton = contributorButtonByName(overall(), 'Leistungsblock')
            expect(groupButton.get('.grading-overall-contributor-role').text()).toBe('Gruppennote')
            expect(groupButton.element.closest('.grading-overall-contributor-row')?.classList.contains('grading-overall-group-row')).toBe(true)
            expect(buttonsNamed('Leistungsblock')).toHaveLength(1)
            expect(buttonsNamed('Aufträge')).toHaveLength(1)
            expect(buttonsNamed('Mitarbeit')).toHaveLength(1)
            const rootNames = directItems(rootList()).map((item: any) => item.find('button.grading-overall-contributor .grading-overall-contributor-name').text())
            expect(rootNames).toContain('Leistungsblock')
            expect(rootNames).not.toContain('Aufträge')
            expect(rootNames).not.toContain('Mitarbeit')
            expect(childNamesUnder(groupButton)).toEqual(['Aufträge', 'Mitarbeit'])

            // Only one root sibling -> no root weight yet; members keep inner weights 60 and 40 on their own level.
            expectDraftWeightLabel(groupButton, null)
            expectDraftWeightLabel(contributorButtonByName(overall(), 'Aufträge'), 'Gewicht 60')
            expectDraftWeightLabel(contributorButtonByName(overall(), 'Mitarbeit'), 'Gewicht 40')
            expect(childNamesUnder(contributorButtonByName(overall(), 'Aufträge'))).toEqual(['Plus-Anpassung'])
            expect(contributorButtonByName(overall(), 'Plus-Anpassung').get('.grading-overall-contributor-role').text())
                .toBe('Beeinflusst andere Note · ±5 Prozentpunkte pro Saldopunkt')
            expectDraftWeightLabel(contributorButtonByName(overall(), 'Plus-Anpassung'), null)
            expect(vm().startPartialNoteWeightEdit(`partial-note-${groupId}`)).toBeUndefined()
            expect(vm().editingPartialNoteWeightKey).toBeNull()
            expect(overall().find('.grading-overall-group-action').exists()).toBe(false)

            // Adopt standard Prüfung directly: fixed Prüfungstabelle rule, never a weight input or weight sibling.
            await wrapper.get('.grading-available-panel input[value="105"]').setValue(true)
            await buttonWithText(wrapper.get('.grading-available-panel'), 'Als eigene Note übernehmen').trigger('click')
            expect(vm().partialNoteDialogOpen).toBe(true)
            expect(noteDialog().get<HTMLInputElement>('input[aria-label="Name der Teilnote"]').element.value).toBe('Prüfung')
            const noteEntryCard = noteDialog().findAll('button.grading-group-option')
                .find((card: any) => card.get('.grading-group-option-name').text() === 'Prüfung')
            expect(noteEntryCard?.attributes('aria-pressed')).toBe('true')
            expect(noteDialog().findAll('input[name="partial-note-mode"]')).toHaveLength(0)
            expect(noteDialog().find('input[aria-label*="Prozent"]').exists()).toBe(false)
            expect(noteDialog().find('input[aria-label*="Saldo"]').exists()).toBe(false)
            expect(noteDialog().text()).not.toContain('Saldo')
            expect(noteDialog().text()).not.toContain('Positivgrenze')
            expect(noteDialog().get('[data-testid="course-exam-rule"]').text()).toContain('Prüfungstabelle, kein Gewicht')
            expect(noteDialog().findAll('.partial-note-exam-table tbody tr')).toHaveLength(6)
            expect(buttonWithText(noteDialog(), 'Speichern').element.disabled).toBe(false)
            await buttonWithText(noteDialog(), 'Speichern').trigger('click')
            await vi.waitFor(() => expect(vm().partialNoteDialogOpen).toBe(false))

            expect(put).toHaveBeenCalledTimes(2)
            expect(put).toHaveBeenLastCalledWith('/api/admin/teaching/entry_areas/10/partial-note-drafts', {
                name: 'Prüfung',
                entry_definition_ids: [105],
                mode: 'direct_grade',
            })
            const examRow = () => contributorButtonByName(overall(), 'Prüfung').element.closest('.grading-overall-contributor-row') as HTMLElement
            expect(contributorButtonByName(overall(), 'Prüfung').get('.grading-overall-contributor-role').text())
                .toBe('Prüfungstabelle · ohne Gewichtung')
            expect(examRow().classList.contains('grading-overall-weighted-row')).toBe(false)
            expect(examRow().querySelector('button.grading-overall-weight-button')).toBeNull()
            expect(examRow().querySelector('input.grading-overall-weight-input')).toBeNull()
            // Prüfung does not count toward the weighted root items: Leistungsblock is the only weighted root item left.
            expectDraftWeightLabel(contributorButtonByName(overall(), 'Leistungsblock'), null)
            expect(weightOf('Aufträge')).toBe('Gewicht 60')
            expect(weightOf('Mitarbeit')).toBe('Gewicht 40')
            vm().startPartialNoteWeightEdit(`partial-note-${pruefungId}`)
            expect(vm().editingPartialNoteWeightKey).toBeNull()

            // Reopening Prüfung details shows the fixed table without weight and keeps single-LF direct mode.
            await contributorButtonByName(overall(), 'Prüfung').trigger('click')
            expect(vm().editingPartialNoteId).toBe(pruefungId)
            expect(noteDialog().text()).toContain('Typ: Noten')
            expect(noteDialog().text()).toContain('Prüfungstabelle, kein Gewicht')
            expect(noteDialog().findAll('input[name="partial-note-mode"]')).toHaveLength(0)
            await buttonWithText(noteDialog(), 'Abbrechen').trigger('click')

            // Inner member weight edit carries the stored Prüfung weight compatibly for the backend without changing it.
            await rowControl(overall(), 'Aufträge', 'button.grading-overall-weight-button').trigger('click')
            expect(vm().editingPartialNoteWeightKey).toBe(`partial-note-${own1Id}`)
            await rowControl(overall(), 'Aufträge', 'input.grading-overall-weight-input').setValue('70')
            await rowControl(overall(), 'Aufträge', 'button.grading-overall-weight-save').trigger('click')
            await vi.waitFor(() => expect(vm().editingPartialNoteWeightKey).toBeNull())
            const innerWeightCall = put.mock.calls.at(-1)
            expect(innerWeightCall?.[0]).toBe('/api/admin/teaching/entry_areas/10')
            expect(Object.keys(innerWeightCall?.[1] ?? {})).toEqual(['partial_note_weights'])
            const innerWeights = innerWeightCall?.[1].partial_note_weights
            expect(innerWeights).toHaveLength(4)
            expect(innerWeights).toEqual(expect.arrayContaining([
                { id: own1Id, weight: 70 },
                { id: own2Id, weight: 40 },
                { id: groupId, weight: 1 },
                { id: pruefungId, weight: 1 },
            ]))
            expect(innerWeights.some((row: any) => row.id === adjustId)).toBe(false)
            expect(weightOf('Aufträge')).toBe('Gewicht 70')
            expect(weightOf('Mitarbeit')).toBe('Gewicht 40')
            expect(examRow().querySelector('button.grading-overall-weight-button')).toBeNull()

            // Edit via pencil on group opens group dialog, never Teilnoten dialog; dissolve removes only group frame.
            await contributorButtonByName(overall(), 'Leistungsblock').trigger('click')
            expect(vm().partialNoteGroupDialogOpen).toBe(true)
            expect(vm().partialNoteDialogOpen).toBe(false)
            expect(groupDialog().get('#partial-note-group-dialog-title').text()).toBe('Teilnotengruppe bearbeiten')
            expect(groupDialog().get<HTMLInputElement>('input[aria-label="Name der Gruppe"]').element.value).toBe('Leistungsblock')
            expect(memberCard('Aufträge')!.attributes('aria-pressed')).toBe('true')
            expect(memberCard('Mitarbeit')!.attributes('aria-pressed')).toBe('true')
            await buttonWithText(groupDialog(), 'Auflösen').trigger('click')
            await vi.waitFor(() => expect(groupDialogOpen()).toBe(false))

            expect(put).toHaveBeenLastCalledWith('/api/admin/teaching/entry_areas/10', {
                partial_note_group: { id: groupId, member_ids: [] },
            })
            expect(buttonsNamed('Leistungsblock')).toHaveLength(0)
            expect(rootItemByName('Aufträge')).toBeTruthy()
            expect(rootItemByName('Mitarbeit')).toBeTruthy()
            expect(rootItemByName('Prüfung')).toBeTruthy()
            expectDraftWeightLabel(contributorButtonByName(overall(), 'Aufträge'), 'Gewicht 70')
            expectDraftWeightLabel(contributorButtonByName(overall(), 'Mitarbeit'), 'Gewicht 40')
            expect(examRow().querySelector('button.grading-overall-weight-button')).toBeNull()
            expect(childNamesUnder(contributorButtonByName(overall(), 'Aufträge'))).toEqual(['Plus-Anpassung'])
            expect(contributorButtonByName(overall(), 'Plus-Anpassung').get('.grading-overall-contributor-role').text())
                .toBe('Beeinflusst andere Note · ±5 Prozentpunkte pro Saldopunkt')
            expectDraftWeightLabel(contributorButtonByName(overall(), 'Plus-Anpassung'), null)
            expect(buttonWithText(overall(), 'Teilnoten gruppieren')).toBeTruthy()
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('erkennt Prüfungen an der Standardnoten-Leistungsart, zeigt sie ohne Gewicht und zählt sie nicht bei Root-Gewichten', async () => {
        setActivePinia(createPinia())
        const examDraft = { id: 'exam-draft', name: 'Umbenannter Entwurf', entry_definition_ids: [105], mode: 'direct_grade', weight: 4 }
        const ownDraft = { id: 'own-draft', name: 'Aufträge', entry_definition_ids: [101], mode: 'at_50', weight: 3 }
        const directDraftNamedPruefung = { id: 'direct-named', name: 'Prüfung', entry_definition_ids: [106], mode: 'direct_grade', weight: 2 }
        const area = { id: 10, name: 'Unterstufe', partial_note_drafts: [ownDraft, examDraft, directDraftNamedPruefung] }
        const { global } = overviewMountOptions(vi.fn(), 'Berechnung neu')
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            attachTo: document.body,
            data: () => ({
                activeCategory: 'Berechnung neu',
                activeAreaId: 10,
                areas: [area],
                entries: [
                    entryFixture({ id: 101, name: 'Auftrag A', properties_mode: 'points', fixed_properties: [], maximum_points: 20 }),
                    entryFixture({ id: 105, name: 'Schriftliche Leistung', short_name: ' prüfung ', properties_mode: 'fixed', fixed_properties: ['1', '2', '3', '4', '5'] }),
                    entryFixture({ id: 106, name: 'Nachschreibeprüfung', short_name: 'NP', properties_mode: 'fixed', fixed_properties: ['1', '2', '3', '4', '5'] }),
                    entryFixture({ id: 107, name: 'Zusatzauftrag', properties_mode: 'points', fixed_properties: [], maximum_points: 10 }),
                ],
            }),
            global,
        })
        const vm = wrapper.vm as any
        const overall = () => wrapper.get('.grading-overall')

        try {
            expect(vm.isCourseExamDraft(examDraft)).toBe(true)
            expect(vm.isCourseExamDraft(ownDraft)).toBe(false)
            expect(vm.isCourseExamDraft(directDraftNamedPruefung)).toBe(false)
            expect(vm.isCourseExamDraft({ ...examDraft, entry_definition_ids: [105, 106] })).toBe(false)

            // Normal direct note keeps its weight even when its free draft name is 'Prüfung'.
            expect(contributorButtonByName(overall(), 'Prüfung').get('.grading-overall-contributor-role').text()).toBe('Eigene Note')
            expectDraftWeightLabel(contributorButtonByName(overall(), 'Prüfung'), 'Gewicht 2')
            expectDraftWeightLabel(contributorButtonByName(overall(), 'Aufträge'), 'Gewicht 3')

            const examButton = contributorButtonByName(overall(), 'Umbenannter Entwurf')
            expect(examButton.get('.grading-overall-contributor-role').text()).toBe('Prüfungstabelle · ohne Gewichtung')
            const examRow = examButton.element.closest('.grading-overall-contributor-row') as HTMLElement
            expect(examRow.classList.contains('grading-overall-weighted-row')).toBe(false)
            expect(examRow.querySelector('button.grading-overall-weight-button')).toBeNull()

            // New group selection excludes Prüfung and preselects only weighted own drafts.
            expect(vm.partialNoteGroupMemberOptions.map((option: any) => option.name)).toEqual(['Aufträge', 'Prüfung'])
            vm.openPartialNoteGroupDialog()
            await vm.$nextTick()
            expect(vm.partialNoteGroupDialogOpen).toBe(true)
            expect(vm.partialNoteGroupForm.memberIds).toEqual(['own-draft', 'direct-named'])
            expect(wrapper.get('[aria-labelledby="partial-note-group-dialog-title"]').text()).not.toContain('Umbenannter Entwurf')
            vm.closePartialNoteGroupDialog()
            await vm.$nextTick()

            // Prüfung also renders the shared table rows in its details dialog.
            await examButton.trigger('click')
            expect(vm.partialNoteDialogOpen).toBe(true)
            const dialog = wrapper.get('[aria-labelledby="partial-note-dialog-title"]')
            expect(dialog.get('[data-testid="course-exam-rule"]').text()).toContain('Prüfungstabelle, kein Gewicht')
            const tableRows = dialog.findAll('.partial-note-exam-table tbody tr')
            expect(tableRows).toHaveLength(courseExamGradingRows.length)
            tableRows.forEach((row: any, index: number) => {
                expect(row.text()).toContain(courseExamGradingRows[index].label)
                expect(row.findAll('td').map((cell: any) => cell.text())).toEqual(courseExamGradingRows[index].grades.map(String))
            })
            await buttonWithText(dialog, 'Abbrechen').trigger('click')

            // Only one non-exam root contributor left: no weighted root buttons, Prüfung still unweighted.
            await wrapper.setData({
                areas: [{ ...area, partial_note_drafts: [ownDraft, examDraft] }],
            })
            expectDraftWeightLabel(contributorButtonByName(overall(), 'Aufträge'), null)
            expect(vm.partialNoteWeightSiblingsForKey('partial-note-own-draft').map((draft: any) => draft.id)).toEqual(['own-draft'])
            vm.startPartialNoteWeightEdit('partial-note-own-draft')
            expect(vm.editingPartialNoteWeightKey).toBeNull()
            const reducedExamRow = contributorButtonByName(overall(), 'Umbenannter Entwurf').element.closest('.grading-overall-contributor-row') as HTMLElement
            expect(reducedExamRow.querySelector('button.grading-overall-weight-button')).toBeNull()
            // Only one non-exam ungrouped note cannot form a new group even though Prüfung is also ungrouped.
            expect(vm.ungroupedOwnGradeDrafts).toHaveLength(2)
            expect(vm.canGroupPartialNotes).toBe(false)
        } finally {
            wrapper.unmount()
        }
    })

    it('stellt Prüfung aus Bestandsgruppen separat dar, erhält gespeicherte IDs/Gewichte und liefert Altgewichte im Payload mit', async () => {
        setActivePinia(createPinia())
        const ids = {
            own1: 'aaaaaaaa-1111-4111-8111-111111111111',
            own2: 'bbbbbbbb-2222-4222-8222-222222222222',
            own3: 'cccccccc-3333-4333-8333-333333333333',
            exam: 'dddddddd-4444-4444-8444-444444444444',
            group: 'eeeeeeee-5555-4555-8555-555555555555',
        }
        const serverDrafts: any[] = [
            { id: ids.own1, name: 'Aufträge', entry_definition_ids: [101], mode: 'at_50', weight: 60 },
            { id: ids.own2, name: 'Mitarbeit', entry_definition_ids: [102], mode: 'at_50', weight: 40 },
            { id: ids.exam, name: 'Prüfung', entry_definition_ids: [105], mode: 'direct_grade', weight: 7.5 },
            { id: ids.own3, name: 'Referat', entry_definition_ids: [103], mode: 'at_50', weight: 4 },
            { id: ids.group, name: 'Bestandsgruppe', mode: 'draft_group', entry_definition_ids: [], member_ids: [ids.own1, ids.exam, ids.own2], weight: 1 },
        ]
        const put = vi.fn(async (url: string, payload: any) => {
            if (url === '/api/admin/teaching/entry_areas/10/partial-note-drafts') {
                const index = serverDrafts.findIndex((draft) => draft.id === payload.id)
                serverDrafts[index] = { ...serverDrafts[index], ...payload }
            } else if (payload.partial_note_group) {
                const groupPayload = payload.partial_note_group
                const index = serverDrafts.findIndex((draft) => draft.id === groupPayload.id)
                serverDrafts[index] = { ...serverDrafts[index], name: groupPayload.name, member_ids: [...groupPayload.member_ids] }
            } else if (payload.partial_note_weights) {
                const weightsById = new Map(payload.partial_note_weights.map((row: any) => [row.id, row.weight]))
                for (let index = 0; index < serverDrafts.length; index++) {
                    if (weightsById.has(serverDrafts[index].id)) {
                        serverDrafts[index] = { ...serverDrafts[index], weight: weightsById.get(serverDrafts[index].id) }
                    }
                }
            }
            return { data: { data: { id: 10, name: 'Unterstufe', partial_note_drafts: serverDrafts.map((draft) => ({ ...draft })) } } }
        })
        vi.stubGlobal('axios', { put })
        const { global } = overviewMountOptions(vi.fn(), 'Berechnung neu')
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            attachTo: document.body,
            data: () => ({
                activeCategory: 'Berechnung neu',
                activeAreaId: 10,
                areas: [{ id: 10, name: 'Unterstufe', partial_note_drafts: serverDrafts.map((draft) => ({ ...draft })) }],
                entries: [
                    entryFixture({ id: 101, name: 'Auftrag A', properties_mode: 'points', fixed_properties: [], maximum_points: 20 }),
                    entryFixture({ id: 102, name: 'Mitarbeit A', properties_mode: 'points', fixed_properties: [], maximum_points: 10 }),
                    entryFixture({ id: 103, name: 'Referat A', properties_mode: 'points', fixed_properties: [], maximum_points: 10 }),
                    entryFixture({ id: 105, name: 'Prüfung', short_name: 'P', properties_mode: 'fixed', fixed_properties: ['1', '2', '3', '4', '5'] }),
                    entryFixture({ id: 108, name: 'Offener Auftrag', properties_mode: 'points', fixed_properties: [], maximum_points: 5 }),
                ],
            }),
            global: {
                ...global,
                stubs: {
                    ...global.stubs,
                    'v-text-field': defineComponent({
                        props: { modelValue: [String, Number] },
                        emits: ['update:modelValue'],
                        template: '<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)">',
                    }),
                },
            },
        })
        const vm = wrapper.vm as any
        const overall = () => wrapper.get('.grading-overall')
        const rootList = () => overall().get('ul.grading-overall-contributors')

        try {
            const groupButton = contributorButtonByName(overall(), 'Bestandsgruppe')
            const groupItem = groupButton.element.closest('li') as HTMLElement
            const groupChildren = Array.from(groupItem.querySelectorAll(':scope > ul > li button.grading-overall-contributor .grading-overall-contributor-name'))
                .map((node) => node.textContent?.trim())
            expect(groupChildren).toEqual(['Aufträge', 'Mitarbeit'])

            // Exam is emitted once at root, without weight, while stored member_ids remain untouched.
            expect(overall().findAll('button.grading-overall-contributor')
                .filter((button: any) => button.get('.grading-overall-contributor-name').text() === 'Prüfung')).toHaveLength(1)
            const examButton = contributorButtonByName(overall(), 'Prüfung')
            expect(examButton.element.closest('li')?.parentElement).toBe(rootList().element)
            expect(examButton.get('.grading-overall-contributor-role').text()).toBe('Prüfungstabelle · ohne Gewichtung')
            expect((examButton.element.closest('.grading-overall-contributor-row') as HTMLElement).querySelector('.grading-overall-weight-button')).toBeNull()
            expect(vm.areas[0].partial_note_drafts.find((draft: any) => draft.id === ids.group).member_ids)
                .toEqual([ids.own1, ids.exam, ids.own2])
            expectDraftWeightLabel(groupButton, 'Gewicht 1')
            expectDraftWeightLabel(contributorButtonByName(overall(), 'Referat'), 'Gewicht 4')

            // Saving a rename of the legacy mixed group keeps its stored member IDs, including Prüfung.
            await groupButton.trigger('click')
            expect(vm.partialNoteGroupDialogOpen).toBe(true)
            expect(vm.partialNoteGroupValidationError).toBe('')
            expect(vm.partialNoteGroupMemberOptions.map((option: any) => option.id)).not.toContain(ids.exam)
            const groupDialog = wrapper.get('[aria-labelledby="partial-note-group-dialog-title"]')
            await groupDialog.get('input[aria-label="Name der Gruppe"]').setValue('Bestandsgruppe umbenannt')
            await buttonWithText(groupDialog, 'Speichern').trigger('click')
            await vi.waitFor(() => expect(vm.partialNoteGroupDialogOpen).toBe(false))
            expect(put).toHaveBeenLastCalledWith('/api/admin/teaching/entry_areas/10', {
                partial_note_group: { id: ids.group, name: 'Bestandsgruppe umbenannt', member_ids: [ids.own1, ids.exam, ids.own2] },
            })
            expect(vm.areas[0].partial_note_drafts.find((draft: any) => draft.id === ids.group).member_ids)
                .toEqual([ids.own1, ids.exam, ids.own2])

            // Editing another root weight carries the old exam weight in the complete backend payload without changing it.
            await rowControl(overall(), 'Referat', 'button.grading-overall-weight-button').trigger('click')
            await rowControl(overall(), 'Referat', 'input.grading-overall-weight-input').setValue('6')
            await rowControl(overall(), 'Referat', 'button.grading-overall-weight-save').trigger('click')
            await vi.waitFor(() => expect(vm.editingPartialNoteWeightKey).toBeNull())
            const weightPayload = put.mock.calls.at(-1)?.[1].partial_note_weights
            expect(weightPayload).toHaveLength(5)
            expect(weightPayload).toEqual(expect.arrayContaining([
                { id: ids.exam, weight: 7.5 },
                { id: ids.own3, weight: 6 },
                { id: ids.group, weight: 1 },
            ]))
            expect(vm.areas[0].partial_note_drafts.find((draft: any) => draft.id === ids.exam).weight).toBe(7.5)

            // Saving an unrelated partial note never sends or changes exam weights.
            await contributorButtonByName(overall(), 'Referat').trigger('click')
            const noteDialog = wrapper.get('[aria-labelledby="partial-note-dialog-title"]')
            expect(noteDialog.find('[data-testid="course-exam-rule"]').exists()).toBe(false)
            expect(noteDialog.text()).not.toContain('Prüfungstabelle, kein Gewicht')
            await noteDialog.get('input[aria-label="Name der Teilnote"]').setValue('Referat neu')
            await buttonWithText(noteDialog, 'Speichern').trigger('click')
            await vi.waitFor(() => expect(vm.partialNoteDialogOpen).toBe(false))
            const noteSaveCall = put.mock.calls.at(-1)
            expect(noteSaveCall?.[0]).toBe('/api/admin/teaching/entry_areas/10/partial-note-drafts')
            expect(noteSaveCall?.[1]).not.toHaveProperty('weight')
            expect(vm.areas[0].partial_note_drafts.find((draft: any) => draft.id === ids.exam).weight).toBe(7.5)
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('hält Gruppen und Mitglieder getrennt, verhindert Doppelmitgliedschaft und bietet Gruppen nie als sign_adjust-Ziel an', async () => {
        setActivePinia(createPinia())
        const ids = {
            o1: 'aaaaaaaa-1111-4111-8111-aaaaaaaaaaaa',
            o2: 'bbbbbbbb-2222-4222-8222-bbbbbbbbbbbb',
            o3: 'cccccccc-3333-4333-8333-cccccccccccc',
            o4: 'dddddddd-4444-4444-8444-dddddddddddd',
            adjust: 'eeeeeeee-5555-4555-8555-eeeeeeeeeeee',
            g1: 'ffffffff-6666-4666-8666-ffffffffffff',
            g2: '99999999-7777-4777-8777-999999999999',
        }
        const serverDrafts: any[] = [
            { id: ids.o1, name: 'Eins', entry_definition_ids: [101], mode: 'at_50', weight: 10 },
            { id: ids.o2, name: 'Zwei', entry_definition_ids: [102], mode: 'over_50', weight: 20 },
            { id: ids.o3, name: 'Drei', entry_definition_ids: [103], mode: 'at_50', weight: 30 },
            { id: ids.o4, name: 'Vier', entry_definition_ids: [104], mode: 'at_50', weight: 40 },
            {
                id: ids.adjust, name: 'Plus auf Drei', entry_definition_ids: [105], mode: 'sign_adjust',
                target_partial_note_id: ids.o3, adjustment_method: 'earned_points_percent', adjustment_percent: 3,
            },
            { id: ids.g1, name: 'Gruppe Eins', mode: 'draft_group', entry_definition_ids: [], member_ids: [ids.o3, ids.o4], weight: 1 },
        ]
        const put = vi.fn(async (_url: string, payload: any) => {
            if (payload.partial_note_group) {
                const incoming = payload.partial_note_group
                const index = serverDrafts.findIndex((draft) => draft.mode === 'draft_group' && draft.id === incoming.id)
                if (incoming.member_ids.length === 0) {
                    if (index >= 0) serverDrafts.splice(index, 1)
                } else if (index >= 0) {
                    serverDrafts[index] = { ...serverDrafts[index], name: incoming.name, member_ids: [...incoming.member_ids] }
                } else {
                    serverDrafts.push({
                        id: ids.g2, name: incoming.name, mode: 'draft_group', entry_definition_ids: [], member_ids: [...incoming.member_ids], weight: 1,
                    })
                }
            } else if (payload.partial_note_weights) {
                const byId = new Map(payload.partial_note_weights.map((row: any) => [row.id, row.weight]))
                for (let index = 0; index < serverDrafts.length; index++) {
                    if (byId.has(serverDrafts[index].id)) {
                        serverDrafts[index] = { ...serverDrafts[index], weight: byId.get(serverDrafts[index].id) }
                    }
                }
            }
            return { data: { data: { id: 10, partial_note_drafts: serverDrafts.map((draft) => ({ ...draft })) } } }
        })
        vi.stubGlobal('axios', { put })
        const { global } = overviewMountOptions(vi.fn(), 'Berechnung neu')
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            attachTo: document.body,
            data: () => ({
                activeCategory: 'Berechnung neu',
                activeAreaId: 10,
                areas: [{ id: 10, name: 'Unterstufe', partial_note_drafts: serverDrafts.map((draft) => ({ ...draft })) }],
                entries: [
                    entryFixture({ id: 101, name: 'P1', properties_mode: 'points', fixed_properties: [], maximum_points: 20 }),
                    entryFixture({ id: 102, name: 'P2', properties_mode: 'points', fixed_properties: [], maximum_points: 20 }),
                    entryFixture({ id: 103, name: 'P3', properties_mode: 'points', fixed_properties: [], maximum_points: 20 }),
                    entryFixture({ id: 104, name: 'P4', properties_mode: 'points', fixed_properties: [], maximum_points: 20 }),
                    entryFixture({ id: 105, name: 'S1', properties_mode: 'plus_minus' }),
                ],
            }),
            global: {
                ...global,
                stubs: {
                    ...global.stubs,
                    'v-text-field': defineComponent({
                        props: { modelValue: [String, Number] },
                        emits: ['update:modelValue'],
                        template: '<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)">',
                    }),
                },
            },
        })
        const vm = wrapper.vm as any
        const overall = () => wrapper.get('.grading-overall')
        const buttonsNamed = (name: string) => overall().findAll('button.grading-overall-contributor')
            .filter((button: any) => button.get('.grading-overall-contributor-name').text() === name)
        const weightOf = (name: string) => {
            const row = contributorButtonByName(overall(), name).element.closest('.grading-overall-weighted-row')
            return row?.querySelector('button.grading-overall-weight-button')?.textContent?.trim() ?? null
        }
        const openDialogRoot = () => wrapper.findAll('.dialog-stub').at(-1)!

        try {
            // Existing group + two ungrouped notes: weights on root level are group 1 and notes 10/20; inner weights stay 30/40.
            expect(buttonsNamed('Drei')).toHaveLength(1)
            expect(buttonsNamed('Vier')).toHaveLength(1)
            expect(weightOf('Gruppe Eins')).toBe('Gewicht 1')
            expect(weightOf('Eins')).toBe('Gewicht 10')
            expect(weightOf('Zwei')).toBe('Gewicht 20')
            expect(weightOf('Drei')).toBe('Gewicht 30')
            expect(weightOf('Vier')).toBe('Gewicht 40')
            expect(weightOf('Plus auf Drei')).toBeNull()
            expect(contributorButtonByName(overall(), 'Plus auf Drei').text()).toContain('Plus auf Drei')
            const groupOneEntry = vm.neuOverallContributors.find((item: any) => item.name === 'Gruppe Eins')
            expect(groupOneEntry.children.find((item: any) => item.name === 'Drei').children.map((child: any) => child.name))
                .toEqual(['Plus auf Drei'])

            expect(overall().text()).not.toContain('Teilnoten gruppieren')
            await wrapper.setData({
                entries: [
                    ...vm.entries,
                    entryFixture({ id: 106, name: 'Weitere Punkte', properties_mode: 'points', fixed_properties: [], maximum_points: 20 }),
                ],
            })

            // Create second group from remaining ungrouped notes; members of group one and groups themselves are not selectable.
            await buttonWithText(overall(), 'Teilnoten gruppieren').trigger('click')
            let groupDlg = wrapper.get('[aria-labelledby="partial-note-group-dialog-title"]')
            expect(groupDlg.findAll('button.partial-note-group-member-option .grading-group-option-name').map((node: any) => node.text()))
                .toEqual(['Eins', 'Zwei'])
            await groupDlg.get('input[aria-label="Name der Gruppe"]').setValue('Gruppe Zwei')
            await buttonWithText(groupDlg, 'Speichern').trigger('click')
            await vi.waitFor(() => expect(wrapper.find('[aria-labelledby="partial-note-group-dialog-title"]').exists()).toBe(false))

            // Two groups at root: each shows its own root weight 1, inner levels stay 30/40 and 10/20.
            expect(weightOf('Gruppe Eins')).toBe('Gewicht 1')
            expect(weightOf('Gruppe Zwei')).toBe('Gewicht 1')
            expect(weightOf('Drei')).toBe('Gewicht 30')
            expect(weightOf('Vier')).toBe('Gewicht 40')
            expect(weightOf('Eins')).toBe('Gewicht 10')
            expect(weightOf('Zwei')).toBe('Gewicht 20')
            expect(weightOf('Plus auf Drei')).toBeNull()

            // Group inline weight PUT includes every own note (incl. all members) and every group, only changing group two.
            await rowControl(overall(), 'Gruppe Zwei', 'button.grading-overall-weight-button').trigger('click')
            await rowControl(overall(), 'Gruppe Zwei', 'input.grading-overall-weight-input').setValue('5')
            await rowControl(overall(), 'Gruppe Zwei', 'button.grading-overall-weight-save').trigger('click')
            await vi.waitFor(() => expect(vm.editingPartialNoteWeightKey).toBeNull())
            const sentWeights = put.mock.calls.at(-1)?.[1].partial_note_weights
            expect(sentWeights).toHaveLength(6)
            expect(sentWeights).toEqual(expect.arrayContaining([
                { id: ids.o1, weight: 10 },
                { id: ids.o2, weight: 20 },
                { id: ids.o3, weight: 30 },
                { id: ids.o4, weight: 40 },
                { id: ids.g1, weight: 1 },
                { id: ids.g2, weight: 5 },
            ]))
            expect(weightOf('Gruppe Zwei')).toBe('Gewicht 5')
            expect(weightOf('Gruppe Eins')).toBe('Gewicht 1')

            // sign_adjust dialog never offers groups or direct groups as adjustment targets.
            await contributorButtonByName(overall(), 'Plus auf Drei').trigger('click')
            const targetNames = wrapper.findAll('.partial-note-target-option .grading-group-option-name').map((node) => node.text())
            expect(targetNames).toEqual(['Eins', 'Zwei', 'Drei', 'Vier'])
            expect(targetNames).not.toContain('Gruppe Eins')
            expect(targetNames).not.toContain('Gruppe Zwei')
            expect(openDialogRoot().text()).not.toContain('Gruppe Eins')
            expect(openDialogRoot().text()).not.toContain('Gruppe Zwei')
            vm.closePartialNoteDialog()
            await vm.$nextTick()
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('prüft Retry und Kontextschutz bei Teilnotengruppen und bei Gruppengewichten auch bei A-B-A-Wechsel', async () => {
        setActivePinia(createPinia())
        const ids = {
            a1: 'a1111111-1111-4111-8111-111111111111',
            a2: 'a2222222-2222-4222-8222-222222222222',
            a3: 'a3333333-3333-4333-8333-333333333333',
            group: 'a4444444-4444-4444-8444-444444444444',
            b1: 'b1111111-1111-4111-8111-111111111111',
            b2: 'b2222222-2222-4222-8222-222222222222',
        }
        const area10Drafts: any[] = [
            { id: ids.a1, name: 'Alpha', entry_definition_ids: [101], mode: 'at_50' },
            { id: ids.a2, name: 'Beta', entry_definition_ids: [102], mode: 'at_50' },
        ]
        const area11Drafts: any[] = [
            { id: ids.b1, name: 'Elf A', entry_definition_ids: [201], mode: 'at_50' },
            { id: ids.b2, name: 'Elf B', entry_definition_ids: [202], mode: 'at_50' },
        ]
        let failNext = true
        let failMessage = 'Doppelter Serverhinweis'
        let deferNext = false
        let deferredResolve: (() => void) | null = null
        const put = vi.fn((_url: string, payload: any) => {
            if (failNext) {
                failNext = false
                return Promise.reject({ response: { data: { errors: { member_ids: [failMessage] }, message: 'Allgemein' } } })
            }
            const applyPayload = () => {
                let nextDrafts = area10Drafts.map((draft) => ({ ...draft }))
                if (payload.partial_note_group) {
                    const groupPayload = payload.partial_note_group
                    const index = nextDrafts.findIndex((draft) => draft.mode === 'draft_group' && draft.id === groupPayload.id)
                    if (groupPayload.member_ids.length === 0) {
                        if (index >= 0) nextDrafts.splice(index, 1)
                    } else if (index >= 0) {
                        nextDrafts[index] = { ...nextDrafts[index], name: groupPayload.name, member_ids: [...groupPayload.member_ids] }
                    } else {
                        nextDrafts.push({
                            id: ids.group, name: groupPayload.name, mode: 'draft_group', entry_definition_ids: [], member_ids: [...groupPayload.member_ids], weight: 1,
                        })
                    }
                } else if (payload.partial_note_weights) {
                    const byId = new Map(payload.partial_note_weights.map((row: any) => [row.id, row.weight]))
                    nextDrafts = nextDrafts.map((draft) => byId.has(draft.id) ? { ...draft, weight: byId.get(draft.id) } : draft)
                }
                area10Drafts.splice(0, area10Drafts.length, ...nextDrafts)
                return { data: { data: { id: 10, partial_note_drafts: area10Drafts.map((draft) => ({ ...draft })) } } }
            }
            if (deferNext) {
                deferNext = false
                const response = applyPayload()
                return new Promise((resolve) => {
                    deferredResolve = () => resolve(response)
                })
            }
            return Promise.resolve(applyPayload())
        })
        vi.stubGlobal('axios', { put })
        const { global } = overviewMountOptions(vi.fn(), 'Berechnung neu')
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            attachTo: document.body,
            data: () => ({
                activeCategory: 'Berechnung neu',
                activeAreaId: 10,
                areas: [
                    { id: 10, name: 'Zehn', partial_note_drafts: area10Drafts.map((draft) => ({ ...draft })) },
                    { id: 11, name: 'Elf', partial_note_drafts: area11Drafts.map((draft) => ({ ...draft })) },
                ],
                entries: [
                    entryFixture({ id: 101, name: 'A1', properties_mode: 'points', fixed_properties: [], maximum_points: 20 }),
                    entryFixture({ id: 102, name: 'A2', properties_mode: 'points', fixed_properties: [], maximum_points: 20 }),
                    entryFixture({ id: 104, name: 'Weitere Punkte', properties_mode: 'points', fixed_properties: [], maximum_points: 20 }),
                    entryFixture({ id: 201, name: 'B1', properties_mode: 'points', fixed_properties: [], maximum_points: 20, teaching_entry_area_id: 11 }),
                    entryFixture({ id: 202, name: 'B2', properties_mode: 'points', fixed_properties: [], maximum_points: 20, teaching_entry_area_id: 11 }),
                ],
            }),
            global: {
                ...global,
                stubs: {
                    ...global.stubs,
                    'v-text-field': defineComponent({
                        props: { modelValue: [String, Number] },
                        emits: ['update:modelValue'],
                        template: '<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)">',
                    }),
                },
            },
        })
        const vm = wrapper.vm as any
        const groupDialog = () => wrapper.get('[aria-labelledby="partial-note-group-dialog-title"]')
        const groupDialogOpen = () => wrapper.find('[aria-labelledby="partial-note-group-dialog-title"]').exists()

        try {
            // Group dialog failure keeps inputs and shows server field error, then retry saves.
            await buttonWithText(wrapper.get('.grading-overall'), 'Teilnoten gruppieren').trigger('click')
            await groupDialog().get('input[aria-label="Name der Gruppe"]').setValue('Behaltene Gruppe')
            await buttonWithText(groupDialog(), 'Speichern').trigger('click')
            await vi.waitFor(() => expect(groupDialog().text()).toContain('Doppelter Serverhinweis'))
            expect(vm.partialNoteGroupDialogOpen).toBe(true)
            expect(vm.isSavingPartialNoteGroup).toBe(false)
            expect(groupDialog().get<HTMLInputElement>('input[aria-label="Name der Gruppe"]').element.value).toBe('Behaltene Gruppe')
            expect(buttonWithText(groupDialog(), 'Speichern').element.disabled).toBe(false)

            await buttonWithText(groupDialog(), 'Speichern').trigger('click')
            await vi.waitFor(() => expect(groupDialogOpen()).toBe(false))
            expect(vm.areas[0].partial_note_drafts.some((draft: any) => draft.mode === 'draft_group' && draft.name === 'Behaltene Gruppe')).toBe(true)
            expect(wrapper.get('.grading-overall').text()).not.toContain('Doppelter Serverhinweis')

            // Add a second root sibling so the group itself gets an inline weight button at root level.
            const extraOwn = { id: ids.a3, name: 'Gamma', entry_definition_ids: [103], mode: 'at_50', weight: 2 }
            area10Drafts.push({ ...extraOwn })
            await wrapper.setData({
                areas: [
                    { ...vm.areas[0], partial_note_drafts: [...vm.areas[0].partial_note_drafts, extraOwn] },
                    vm.areas[1],
                ],
            })
            const overall = () => wrapper.get('.grading-overall')
            const groupRowControl = (selector: string) => rowControl(overall(), 'Behaltene Gruppe', selector)
            expectDraftWeightLabel(contributorButtonByName(overall(), 'Behaltene Gruppe'), 'Gewicht 1')
            expectDraftWeightLabel(contributorButtonByName(overall(), 'Gamma'), 'Gewicht 2')

            // Inline group weight failure keeps typed input inline and retries atomically.
            failNext = true
            failMessage = 'Gewicht serverseitig abgelehnt'
            await groupRowControl('button.grading-overall-weight-button').trigger('click')
            await groupRowControl('input.grading-overall-weight-input').setValue('3')
            await groupRowControl('button.grading-overall-weight-save').trigger('click')
            await vi.waitFor(() => expect(overall().text()).toContain('Gewicht serverseitig abgelehnt'))
            expect(vm.editingPartialNoteWeightKey).toBe(`partial-note-${ids.group}`)
            expect((groupRowControl('input.grading-overall-weight-input').element as HTMLInputElement).value).toBe('3')
            await groupRowControl('button.grading-overall-weight-save').trigger('click')
            await vi.waitFor(() => expect(vm.editingPartialNoteWeightKey).toBeNull())
            expectDraftWeightLabel(contributorButtonByName(overall(), 'Behaltene Gruppe'), 'Gewicht 3')
            expectDraftWeightLabel(contributorButtonByName(overall(), 'Gamma'), 'Gewicht 2')

            // A-B-A area switch during a pending group rename closes dialog, invalidates token and ignores late response.
            await contributorButtonByName(overall(), 'Behaltene Gruppe').trigger('click')
            expect(groupDialogOpen()).toBe(true)
            await groupDialog().get('input[aria-label="Name der Gruppe"]').setValue('Verspätete Umbenennung')
            deferNext = true
            await buttonWithText(groupDialog(), 'Speichern').trigger('click')
            await vi.waitFor(() => expect(vm.isSavingPartialNoteGroup).toBe(true))
            const area11Before = vm.areas[1].partial_note_drafts
            const area10DraftsBefore = vm.areas[0].partial_note_drafts

            await wrapper.setData({ activeAreaId: 11 })
            await vm.$nextTick()
            expect(groupDialogOpen()).toBe(false)
            expect(vm.isSavingPartialNoteGroup).toBe(false)
            await wrapper.setData({ activeAreaId: 10 })
            await vm.$nextTick()

            expect(deferredResolve).toBeTruthy()
            deferredResolve!()
            await new Promise((resolve) => setTimeout(resolve, 0))
            await vm.$nextTick()
            expect(vm.areas[0].partial_note_drafts).toBe(area10DraftsBefore)
            expect(vm.areas[0].partial_note_drafts.some((draft: any) => draft.name === 'Verspätete Umbenennung')).toBe(false)
            expect(vm.areas[1].partial_note_drafts).toBe(area11Before)
            expect(vm.partialNoteGroupSaveError).toBe('')
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('re-summarizes the saved custom partial note mode on return until pencil is clicked and edits other modes directly', async () => {
        setActivePinia(createPinia())
        const draft = {
            id: 'custom-switch',
            name: 'Prozentwechsel',
            entry_definition_ids: [101],
            mode: 'custom_percent',
            thresholds: { 1: 90.5, 2: 75, 3: 60, 4: 40 },
        }
        const serverDrafts: any[] = [{ ...draft }]
        const put = vi.fn(async (_url, payload) => ({
            data: { data: { id: 10, partial_note_drafts: [{ ...payload, id: draft.id }] } },
        }))
        vi.stubGlobal('axios', { put })
        const { global } = overviewMountOptions(vi.fn(), 'Berechnung neu')
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            attachTo: document.body,
            data: () => ({
                activeCategory: 'Berechnung neu',
                activeAreaId: 10,
                areas: [{ id: 10, name: 'Unterstufe', partial_note_drafts: serverDrafts }],
                entries: [
                    entryFixture({ id: 101, name: 'Auftrag A', properties_mode: 'points', maximum_points: 30 }),
                ],
            }),
            global: {
                ...global,
                stubs: {
                    ...global.stubs,
                    'v-text-field': defineComponent({
                        props: { modelValue: [String, Number] },
                        emits: ['update:modelValue'],
                        template: '<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)">',
                    }),
                },
            },
        })

        const dialog = () => wrapper.get('[role="dialog"]')
        const summary = () => dialog().find('section[aria-labelledby="partial-note-rule-summary-title"]')
        const pencil = () => dialog().find('button[aria-label="Berechnungsregel bearbeiten"]')
        const points = (grade: number) => dialog().find<HTMLInputElement>(`input[aria-label="Untergrenze für Note ${grade} in Punkten"]`)
        const percentInput = (grade: number) => dialog().find<HTMLInputElement>(
            `input[aria-label="${grade === 4 ? 'Positivgrenze in Prozent' : `Untergrenze für Note ${grade} in Prozent`}"]`,
        )
        const chooseMode = (mode: string) => dialog().get(`input[name="partial-note-mode"][value="${mode}"]`).setValue(true)
        const openSaved = () => contributorButtonByName(wrapper.get('.grading-overall'), 'Prozentwechsel').trigger('click')
        const savedSummaryValues = ['ab 90,5 %', 'ab 75 %', 'ab 60 %', 'ab 40 %', 'unter 40 %']

        try {
            await openSaved()
            const radios = dialog().findAll<HTMLInputElement>('input[name="partial-note-mode"]')
            expect(radios.map((radio) => radio.element.disabled)).toEqual([false, false, false, false])
            expect(radios.find((radio) => radio.element.checked)?.attributes('value')).toBe('custom_percent')
            expect(summary().exists()).toBe(true)
            expect(summary().get('h3').text()).toBe('Positiv ab eigener Prozentgrenze')
            expect(summary().findAll('dd').map((item) => item.text())).toEqual(savedSummaryValues)
            expect(dialog().find('[role="radiogroup"]').element.compareDocumentPosition(summary().element) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
            expect(percentInput(1).exists()).toBe(false)

            // Switching to another custom mode shows its own empty values directly, never summarized.
            await chooseMode('custom_points')
            expect(summary().exists()).toBe(false)
            expect(pencil().exists()).toBe(false)
            for (const grade of [1, 2, 3, 4]) {
                expect(points(grade).exists()).toBe(true)
                expect(points(grade).element.disabled).toBe(false)
                expect(points(grade).element.value).toBe('')
            }

            // Filling valid unsaved values in the other custom mode still does not summarize them.
            for (const [grade, value] of [[1, '22'], [2, '18'], [3, '15'], [4, '12']] as const) {
                await points(grade).setValue(value)
            }
            expect(summary().exists()).toBe(false)
            expect(buttonWithText(dialog(), 'Speichern').element.disabled).toBe(false)

            // Returning to the saved mode without pencil re-summarizes the unchanged saved rule.
            await chooseMode('custom_percent')
            expect(summary().exists()).toBe(true)
            expect(summary().findAll('dd').map((item) => item.text())).toEqual(savedSummaryValues)
            expect(percentInput(1).exists()).toBe(false)

            // The unsaved other-mode values survive inside the session and remain directly editable.
            await chooseMode('custom_points')
            expect([1, 2, 3, 4].map((grade) => points(grade).element.value)).toEqual(['22', '18', '15', '12'])

            // Static at_50 shows nothing below the radios.
            await chooseMode('at_50')
            expect(summary().exists()).toBe(false)
            expect(pencil().exists()).toBe(false)
            expect(points(1).exists()).toBe(false)
            expect(percentInput(1).exists()).toBe(false)

            await chooseMode('custom_percent')
            expect(summary().exists()).toBe(true)

            // Once pencil was clicked, returning to the saved mode shows editable fields instead of the summary.
            await pencil().trigger('click')
            await wrapper.vm.$nextTick()
            expect(summary().exists()).toBe(false)
            expect(percentInput(1).exists()).toBe(true)
            await vi.waitFor(() => expect(document.activeElement).toBe(percentInput(1).element))
            expect([1, 2, 3, 4].map((grade) => percentInput(grade).element.value)).toEqual(['90,5', '75', '60', '40'])

            await chooseMode('custom_points')
            expect(summary().exists()).toBe(false)
            await chooseMode('custom_percent')
            expect(summary().exists()).toBe(false)
            expect(percentInput(1).element.value).toBe('90,5')

            // Reopening after cancel starts summarized again.
            await buttonWithText(dialog(), 'Abbrechen').trigger('click')
            await openSaved()
            expect(summary().exists()).toBe(true)
            expect(summary().findAll('dd').map((item) => item.text())).toEqual(savedSummaryValues)
            expect(put).not.toHaveBeenCalled()
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('keeps stored partial note rules summarized across point maximum changes and leaves incomplete rules unlocked', async () => {
        setActivePinia(createPinia())
        const serverDrafts: any[] = [
            { id: 'stored-points', name: 'Punkteregel', entry_definition_ids: [101, 103], mode: 'custom_points', thresholds: { 1: 24.5, 2: 21, 3: 18, 4: 14 } },
            { id: 'incomplete-percent', name: 'Unvollständige Prozente', entry_definition_ids: [104], mode: 'custom_percent', thresholds: { 1: 90, 2: 75 } },
        ]
        const put = vi.fn(async (_url, payload) => {
            const saved = { ...payload, id: payload.id }
            const index = serverDrafts.findIndex((draft) => draft.id === saved.id)
            if (index >= 0) serverDrafts.splice(index, 1, saved)
            else serverDrafts.push(saved)
            return { data: { data: { id: 10, partial_note_drafts: serverDrafts.map((draft) => ({ ...draft })) } } }
        })
        vi.stubGlobal('axios', { put })
        const { global } = overviewMountOptions(vi.fn(), 'Berechnung neu')
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            attachTo: document.body,
            data: () => ({
                activeCategory: 'Berechnung neu',
                activeAreaId: 10,
                areas: [{ id: 10, name: 'Unterstufe', partial_note_drafts: serverDrafts }],
                entries: [
                    entryFixture({ id: 101, name: 'Auftrag A', properties_mode: 'points', maximum_points: 20 }),
                    entryFixture({ id: 103, name: 'Zusatz B', properties_mode: 'points', maximum_points: 12 }),
                    entryFixture({ id: 104, name: 'Punkteteil C', properties_mode: 'points', maximum_points: 30 }),
                ],
            }),
            global: {
                ...global,
                stubs: {
                    ...global.stubs,
                    'v-text-field': defineComponent({
                        props: { modelValue: [String, Number] },
                        emits: ['update:modelValue'],
                        template: '<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)">',
                    }),
                },
            },
        })

        const endpoint = '/api/admin/teaching/entry_areas/10/partial-note-drafts'
        const dialog = () => wrapper.get('[role="dialog"]')
        const summary = () => dialog().find('section[aria-labelledby="partial-note-rule-summary-title"]')
        const pencil = () => dialog().find('button[aria-label="Berechnungsregel bearbeiten"]')
        const saveButton = () => buttonWithText(dialog(), 'Speichern')
        const points = (grade: number) => dialog().get<HTMLInputElement>(`input[aria-label="Untergrenze für Note ${grade} in Punkten"]`)
        const percentInput = (grade: number) => dialog().get<HTMLInputElement>(
            `input[aria-label="${grade === 4 ? 'Positivgrenze in Prozent' : `Untergrenze für Note ${grade} in Prozent`}"]`,
        )
        const entryToggle = (name: string) => buttonWithText(dialog().get('[aria-labelledby="partial-note-entries-title"] [role="group"]'), name)
        const openNamed = (name: string) => contributorButtonByName(wrapper.get('.grading-overall'), name).trigger('click')

        try {
            // Structural check ignores current point maximum: 24.5 is valid structurally and below 20 + 12 = 32.
            await openNamed('Punkteregel')
            expect(summary().exists()).toBe(true)
            expect(summary().findAll('dd').map((item) => item.text())).toEqual([
                'ab 24,5 Punkte', 'ab 21 Punkte', 'ab 18 Punkte', 'ab 14 Punkte', 'unter 14 Punkte',
            ])
            const radios = dialog().findAll<HTMLInputElement>('input[name="partial-note-mode"]')
            expect(radios).toHaveLength(4)
            expect(radios.every((radio) => !radio.element.disabled)).toBe(true)
            expect(radios.find((radio) => radio.element.checked)?.attributes('value')).toBe('custom_points')
            expect(dialog().get('[aria-label="Variante der Notengrenzen"]').element.compareDocumentPosition(summary().element) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
            expect(dialog().text()).not.toContain('darf')
            expect(saveButton().element.disabled).toBe(false)

            // Pencil focuses the first threshold input.
            await pencil().trigger('click')
            await wrapper.vm.$nextTick()
            expect(summary().exists()).toBe(false)
            await vi.waitFor(() => expect(document.activeElement).toBe(points(1).element))
            await buttonWithText(dialog(), 'Abbrechen').trigger('click')

            // Changing Leistungsarten while summarized invalidates the current maximum: error visible, pencil reachable.
            await openNamed('Punkteregel')
            expect(summary().exists()).toBe(true)
            await entryToggle('Auftrag A').trigger('click')
            expect(dialog().text()).toContain('Die Untergrenze für Note 1 darf 12 Punkte nicht überschreiten.')
            expect(summary().exists()).toBe(true)
            expect(summary().findAll('dd')[0].text()).toBe('ab 24,5 Punkte')
            expect(pencil().exists()).toBe(true)
            expect(pencil().element.disabled).toBe(false)
            expect(saveButton().element.disabled).toBe(true)
            await pencil().trigger('click')
            expect(summary().exists()).toBe(false)
            expect(points(1).element.value).toBe('24,5')
            expect(dialog().text()).toContain('Die Untergrenze für Note 1 darf 12 Punkte nicht überschreiten.')
            await buttonWithText(dialog(), 'Abbrechen').trigger('click')

            // Incomplete old server percent rule opens unlocked without summary or pencil.
            await openNamed('Unvollständige Prozente')
            expect(summary().exists()).toBe(false)
            expect(pencil().exists()).toBe(false)
            expect(percentInput(1).element.value).toBe('90')
            expect(percentInput(2).element.value).toBe('75')
            expect(percentInput(3).element.value).toBe('')
            expect(percentInput(4).element.value).toBe('')
            expect(dialog().text()).toContain('Bitte die Untergrenzen für alle vier Noten eingeben.')
            expect(saveButton().element.disabled).toBe(true)

            await percentInput(3).setValue('60')
            await percentInput(4).setValue('40,5')
            expect(saveButton().element.disabled).toBe(false)
            await saveButton().trigger('click')
            await vi.waitFor(() => expect(wrapper.find('[role="dialog"]').exists()).toBe(false))
            expect(put).toHaveBeenLastCalledWith(endpoint, {
                id: 'incomplete-percent',
                name: 'Unvollständige Prozente',
                entry_definition_ids: [104],
                mode: 'custom_percent',
                thresholds: { 1: 90, 2: 75, 3: 60, 4: 40.5 },
            })

            // Once saved completely, reopening shows the decimal-comma summary without plus signs.
            await openNamed('Unvollständige Prozente')
            expect(summary().get('h3').text()).toBe('Positiv ab eigener Prozentgrenze')
            expect(summary().findAll('dd').map((item) => item.text())).toEqual([
                'ab 90 %', 'ab 75 %', 'ab 60 %', 'ab 40,5 %', 'unter 40,5 %',
            ])
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('shows only draft partial notes in Berechnung neu for a mixed Alt/Neu dataset while keeping legacy-assigned entries selectable', async () => {
        setActivePinia(createPinia())
        const own1 = { id: 'own-1', name: 'Neue Auftragsnote', entry_definition_ids: [101], mode: 'at_50', weight: 2 }
        const own2 = { id: 'own-2', name: 'Neue Zweitnote', entry_definition_ids: [104], mode: 'at_50', weight: 1 }
        const serverDrafts: any[] = [own1, own2]
        const legacyGroups = [
            { id: 'g-alt', name: 'Schriftliches Alt', parent_group_id: null, part_ids: [20, 21] },
            { id: 'g-alt2', name: 'Referat Altgruppe', parent_group_id: null, part_ids: [22] },
        ]
        const legacyWeights = [{ group_id: 'g-alt', weight: 3 }, { group_id: 'g-alt2', weight: 1 }]
        const area = { id: 10, name: 'Unterstufe', partial_note_drafts: [own1, own2], grading_part_groups: legacyGroups, grading_level_weights: legacyWeights }
        const gradingParts = [
            { id: 20, teaching_entry_area_id: 10, name: 'Schularbeiten', points_assessment_mode: 'sum_percent', allowed_entry_types: 'all', weight: 1 },
            { id: 21, teaching_entry_area_id: 10, name: 'Gruppenarbeit', points_assessment_mode: 'sum_percent', allowed_entry_types: 'all', weight: 1 },
            { id: 22, teaching_entry_area_id: 10, name: 'Referatsteil', points_assessment_mode: 'individual', allowed_entry_types: 'all', weight: 1 },
        ]
        const points = { properties_mode: 'points', fixed_properties: [], maximum_points: 20 }
        const put = vi.fn(async (url: string, payload: any) => {
            if (url === '/api/admin/teaching/entry_areas/10/partial-note-drafts') {
                const index = serverDrafts.findIndex((draft) => draft.id === payload.id)
                const stored = { ...payload, id: payload.id ?? 'own-new' }
                if (index >= 0) serverDrafts.splice(index, 1, stored)
                else serverDrafts.push(stored)
            }
            return { data: { data: { id: 10, name: 'Unterstufe', partial_note_drafts: serverDrafts.map((draft) => ({ ...draft })) } } }
        })
        const http = { get: vi.fn(), post: vi.fn(), put, delete: vi.fn() }
        vi.stubGlobal('axios', http)
        const replace = vi.fn().mockResolvedValue(undefined)
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            ...overviewMountOptions(replace, 'Berechnung neu'),
            data: () => ({
                areas: [area],
                gradingParts,
                entries: [
                    entryFixture({ id: 101, name: 'Auftrag A', teaching_entry_grading_part_id: 20, ...points }),
                    entryFixture({ id: 102, name: 'Auftrag B', teaching_entry_grading_part_id: 20, ...points }),
                    entryFixture({ id: 103, name: 'Auftrag C', teaching_entry_grading_part_id: 21, ...points }),
                    entryFixture({ id: 104, name: 'Auftrag D', teaching_entry_grading_part_id: null, ...points }),
                    entryFixture({ id: 105, name: 'Auftrag E', teaching_entry_grading_part_id: 22, ...points }),
                ],
                activeAreaId: 10,
                activeCategory: 'Berechnung neu',
            }),
        })
        const vm = wrapper.vm as any

        try {
            const legacySnapshot = JSON.stringify({
                groups: vm.areas[0].grading_part_groups,
                weights: vm.areas[0].grading_level_weights,
                parts: vm.gradingParts,
                entryParts: vm.entries.map((entry: any) => [entry.id, entry.teaching_entry_grading_part_id]),
            })
            const currentSnapshot = () => JSON.stringify({
                groups: vm.areas[0].grading_part_groups,
                weights: vm.areas[0].grading_level_weights,
                parts: vm.gradingParts,
                entryParts: vm.entries.map((entry: any) => [entry.id, entry.teaching_entry_grading_part_id]),
            })

            // Only draft partial notes are contributors; no legacy cards, buttons, dialogs or weights are reachable.
            expect(vm.neuOverallContributors.map((item: any) => item.name)).toEqual(['Neue Auftragsnote', 'Neue Zweitnote'])
            const overview = wrapper.get('.grading-overview')
            const overall = overview.get('.grading-overall')
            const contributorNames = () => overall.findAll('button.grading-overall-contributor')
                .map((button: any) => button.get('.grading-overall-contributor-name').text())
            expect(contributorNames()).toEqual(['Neue Auftragsnote', 'Neue Zweitnote'])
            expect(wrapper.find('[aria-label="Unterstufe löschen"]').exists()).toBe(false)
            expect(overview.find('.grading-overview-blocks').exists()).toBe(false)
            expect(overview.find('.grading-overview-header-actions').exists()).toBe(false)
            for (const selector of ['[aria-label^="Details:"]', '[aria-label^="Auflösen:"]', '[aria-label^="Entfernen:"]', '[aria-label^="Leistungsarten zuordnen:"]']) {
                expect(overview.find(selector).exists()).toBe(false)
            }
            for (const text of ['Gruppen bündeln', 'Gruppe bilden', 'Gewichtung bearbeiten', 'Gewichtung festlegen', 'Schriftliches Alt', 'Schularbeiten']) {
                expect(overview.findAll('button').map((button) => button.text())).not.toContain(text)
                expect(overview.text()).not.toContain(text)
            }
            // Draft inline weights are kept; legacy root weight labels are not.
            expect(overall.findAll('.grading-overall-weight')).toHaveLength(0)
            expect(overall.findAll('button.grading-overall-weight-button')).toHaveLength(2)
            expect(overall.get('button[data-weight-key="partial-note-own-1"]').attributes('aria-label')).toBe('Gewicht 2 für Neue Auftragsnote bearbeiten')

            // Opening contributor details only works for draft ids; legacy delete and legacy save paths are blocked.
            vm.openGradingContributorDetails('g-alt')
            vm.openGradingContributorDetails('ungrouped-20')
            vm.openDeleteGradingPartDialog(vm.calculationAreas[0])
            await vm.$nextTick()
            expect(vm.gradingGroupDialogOpen).toBe(false)
            expect(vm.gradingPartDialogOpen).toBe(false)
            expect(vm.gradingPartDeleteDialogOpen).toBe(false)
            expect(vm.deleteGradingPartId).toBeNull()

            vm.deleteGradingPartId = 20
            await vm.confirmGradingPartDelete()
            vm.deleteGradingPartId = null
            vm.deleteAreaId = 10
            vm.deleteEntryId = 101
            await vm.confirmAreaDelete()
            await vm.confirmDelete()
            vm.deleteAreaId = null
            vm.deleteEntryId = null
            await vm.saveGradingGroup()
            await vm.saveGradingGroupWeights()
            await vm.saveGradingPart()
            await vm.saveGradingEntryAssignments()
            expect(http.delete).not.toHaveBeenCalled()
            expect(http.post).not.toHaveBeenCalled()
            expect(http.put).not.toHaveBeenCalled()
            expect(currentSnapshot()).toBe(legacySnapshot)

            // Legacy-assigned entries NOT in a draft remain selectable; draft-claimed entries stay exclusive.
            const availableNames = () => overview.findAll('.grading-available-name').map((node: any) => node.text())
            expect(availableNames()).toEqual(['Auftrag B', 'Auftrag C', 'Auftrag E'])
            expect(overview.get('.grading-available-panel').text()).not.toContain('Auftrag A')
            expect(overview.get('.grading-available-panel').text()).not.toContain('Auftrag D')

            await overview.get('.grading-available-panel input[value="102"]').setValue(true)
            const createButton = buttonWithText(overview.get('.grading-available-panel'), '(Teil-)Note erstellen')
            expect(createButton.element.disabled).toBe(false)
            await createButton.trigger('click')
            expect(vm.partialNoteDialogOpen).toBe(true)
            expect(vm.editingPartialNoteId).toBeNull()
            expect(vm.partialNoteEntryIds).toEqual([102])
            vm.partialNoteForm.name = 'Neue B-Note'
            await vm.$nextTick()
            expect(vm.partialNoteValidationError).toBe('')
            await vm.savePartialNote()
            await vm.$nextTick()

            expect(http.put).toHaveBeenCalledTimes(1)
            expect(http.put.mock.calls[0][0]).toBe('/api/admin/teaching/entry_areas/10/partial-note-drafts')
            expect(http.put.mock.calls[0][1]).toEqual({
                name: 'Neue B-Note', entry_definition_ids: [102], mode: expect.any(String),
            })
            expect(http.post).not.toHaveBeenCalled()
            expect(http.delete).not.toHaveBeenCalled()

            // Legacy assignment of entry 102 stays on part 20; the new draft claims it exclusively in the draft list.
            expect(vm.entries.find((entry: any) => entry.id === 102).teaching_entry_grading_part_id).toBe(20)
            expect(contributorNames()).toEqual(['Neue Auftragsnote', 'Neue Zweitnote', 'Neue B-Note'])
            expect(availableNames()).toEqual(['Auftrag C', 'Auftrag E'])
            expect(currentSnapshot()).toBe(legacySnapshot)

            // Switching to Berechnung shows the unchanged Altbestand (Semester, groups, parts, weights, legacy actions).
            await wrapper.setData({ activeCategory: 'Berechnung' })
            expect(wrapper.find('.grading-overview').exists()).toBe(false)
            expect(wrapper.find('[aria-label="Unterstufe löschen"]').exists()).toBe(true)
            expect(wrapper.find('[aria-label="Semester-Einstellungen"]').exists()).toBe(true)
            expect(legacyGroupHeaderByName(legacySemesternote(wrapper), 'Schriftliches Alt')).toBeTruthy()
            expect(legacyGroupHeaderByName(legacySemesternote(wrapper), 'Referat Altgruppe').text()).toContain('Referat Altgruppe')
            expect(legacySemesternote(wrapper).find('[aria-label="Gewichtung äußere Ebene: Schriftliches Alt"]').exists()).toBe(true)
            for (const partId of [20, 21, 22]) {
                const card = legacyPartCardById(wrapper, partId)
                expect(card.get('[aria-label="Zuordnung"]').exists()).toBe(true)
                expect(card.get('[aria-label="Einstellungen des Benotungsteils"]').exists()).toBe(true)
                expect(card.get('[title="Benotungsteil löschen"]').exists()).toBe(true)
            }
            expect(legacyPartCardById(wrapper, 20).text()).toContain('Auftrag A')
            expect(legacyPartCardById(wrapper, 20).text()).toContain('Auftrag B')
            expect(legacyGroupHeaderByName(legacySemesternote(wrapper), 'Schriftliches Alt').text()).not.toContain('Neue B-Note')
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('löst eine eigene Teilnotengruppe nur über den separaten Draft-Request auf und lässt den Altstand unverändert', async () => {
        setActivePinia(createPinia())
        const ownA = { id: 'own-a', name: 'Teilnote Alpha', entry_definition_ids: [101], mode: 'at_50', weight: 3 }
        const ownB = { id: 'own-b', name: 'Teilnote Beta', entry_definition_ids: [102], mode: 'at_50', weight: 1 }
        const draftGroup = { id: 'grp-1', name: 'Eigene Gruppe', mode: 'draft_group', entry_definition_ids: [], member_ids: ['own-a', 'own-b'], weight: 2 }
        const serverDrafts: any[] = [ownA, ownB, draftGroup]
        const legacyGroups = [{ id: 'g-alt', name: 'Alte Schrift', parent_group_id: null, part_ids: [20, 21] }]
        const legacyWeights = [{ group_id: 'g-alt', weight: 5 }]
        const put = vi.fn(async (_url: string, payload: any) => {
            if (payload.partial_note_group && payload.partial_note_group.member_ids.length === 0) {
                const index = serverDrafts.findIndex((draft) => draft.id === payload.partial_note_group.id)
                if (index >= 0) serverDrafts.splice(index, 1)
            }
            return {
                data: {
                    data: {
                        id: 10,
                        name: 'Unterstufe',
                        partial_note_drafts: serverDrafts.map((draft) => ({ ...draft })),
                    },
                },
            }
        })
        const http = { get: vi.fn(), post: vi.fn(), put, delete: vi.fn() }
        vi.stubGlobal('axios', http)
        const replace = vi.fn().mockResolvedValue(undefined)
        const points = { properties_mode: 'points', fixed_properties: [], maximum_points: 20 }
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            ...overviewMountOptions(replace, 'Berechnung neu'),
            data: () => ({
                areas: [{
                    id: 10, name: 'Unterstufe',
                    partial_note_drafts: serverDrafts.map((draft) => ({ ...draft, member_ids: draft.member_ids ? [...draft.member_ids] : undefined })),
                    grading_part_groups: JSON.parse(JSON.stringify(legacyGroups)),
                    grading_level_weights: legacyWeights.map((row) => ({ ...row })),
                }],
                gradingParts: [
                    { id: 20, teaching_entry_area_id: 10, name: 'Klausur', points_assessment_mode: 'sum_percent', allowed_entry_types: 'all', weight: 1 },
                    { id: 21, teaching_entry_area_id: 10, name: 'Projekt', points_assessment_mode: 'sum_percent', allowed_entry_types: 'all', weight: 1 },
                ],
                entries: [
                    entryFixture({ id: 101, name: 'Klausur A', teaching_entry_grading_part_id: 20, ...points }),
                    entryFixture({ id: 102, name: 'Klausur B', teaching_entry_grading_part_id: 20, ...points }),
                    entryFixture({ id: 103, name: 'Projekt A', teaching_entry_grading_part_id: 21, ...points }),
                ],
                activeAreaId: 10,
                activeCategory: 'Berechnung neu',
            }),
        })
        const vm = wrapper.vm as any
        const legacySnapshot = () => JSON.stringify({
            groups: vm.areas[0].grading_part_groups,
            weights: vm.areas[0].grading_level_weights,
            parts: vm.gradingParts,
            entryParts: vm.entries.map((entry: any) => [entry.id, entry.teaching_entry_grading_part_id]),
        })
        const before = legacySnapshot()

        try {
            const overall = wrapper.get('.grading-overall')
            expect(contributorButtonByName(overall, 'Eigene Gruppe').text()).toContain('Gruppennote')
            expect(contributorButtonByName(overall, 'Teilnote Alpha')).toBeTruthy()
            expect(contributorButtonByName(overall, 'Teilnote Beta')).toBeTruthy()
            expect(overall.findAll('button.grading-overall-contributor').some((button: any) => button.text().includes('Alte Schrift'))).toBe(false)

            // Open the draft group through its contributor button and dissolve via its own dialog action.
            await contributorButtonByName(overall, 'Eigene Gruppe').trigger('click')
            expect(vm.partialNoteGroupDialogOpen).toBe(true)
            expect(vm.editingPartialNoteGroupId).toBe('grp-1')
            const groupDialog = () => wrapper.get('[aria-labelledby="partial-note-group-dialog-title"]')
            expect(groupDialog().get('#partial-note-group-dialog-title').text()).toBe('Teilnotengruppe bearbeiten')
            expect(groupDialog().text()).toContain('Auflösen entfernt nur die Gruppe')
            await groupDialog().get('.partial-note-group-dissolve-action').trigger('click')
            await vi.waitFor(() => expect(vm.partialNoteGroupDialogOpen).toBe(false))

            // Only one draft-group request to the area endpoint; no legacy group/weight payload or DELETE/POST.
            expect(http.put).toHaveBeenCalledTimes(1)
            expect(http.put.mock.calls[0][0]).toBe('/api/admin/teaching/entry_areas/10')
            expect(http.put.mock.calls[0][1]).toEqual({ partial_note_group: { id: 'grp-1', member_ids: [] } })
            expect(http.delete).not.toHaveBeenCalled()
            expect(http.post).not.toHaveBeenCalled()
            expect(http.get).not.toHaveBeenCalled()

            // Members survive as ungrouped own drafts; legacy state in memory is byte-for-byte unchanged.
            expect(vm.activePartialNoteDrafts.map((draft: any) => draft.id)).toEqual(['own-a', 'own-b'])
            expect(vm.partialNoteGroupDrafts).toEqual([])
            expect(vm.ungroupedOwnGradeDrafts.map((draft: any) => draft.id)).toEqual(['own-a', 'own-b'])
            expect(overall.findAll('button.grading-overall-contributor .grading-overall-contributor-name').map((node: any) => node.text()))
                .toEqual(['Teilnote Alpha', 'Teilnote Beta'])
            expect(legacySnapshot()).toBe(before)

            // Switching to Berechnung shows the legacy stock and its working edit/dissolve dialogs unchanged.
            await wrapper.setData({ activeCategory: 'Berechnung' })
            const semesternote = legacySemesternote(wrapper)
            expect(semesternote.text()).toContain('Alte Schrift')
            expect(semesternote.find('[aria-label="Gewichtung äußere Ebene: Alte Schrift"]').exists()).toBe(true)
            expect(legacyPartCardById(wrapper, 20).text()).toContain('Klausur A')
            expect(legacyPartCardById(wrapper, 20).text()).toContain('Klausur B')
            expect(legacyPartCardById(wrapper, 21).text()).toContain('Projekt A')

            await buttonWithText(legacyGroupHeaderByName(semesternote, 'Alte Schrift'), 'Gruppe bearbeiten').trigger('click')
            expect(vm.gradingGroupDialogOpen).toBe(true)
            expect(vm.editingGradingGroupId).toBe('g-alt')
            expect(openDialog(wrapper).text()).toContain('Gruppe bearbeiten')
            await buttonWithText(openDialog(wrapper), 'Abbrechen').trigger('click')
            expect(vm.gradingGroupDialogOpen).toBe(false)
            expect(http.put).toHaveBeenCalledTimes(1)
            expect(http.delete).not.toHaveBeenCalled()
            expect(legacySnapshot()).toBe(before)
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    function berechnungNeuLockFixture() {
        return {
            areas: [{
                id: 10,
                name: 'Unterstufe',
                grading_part_groups: [{ id: 'g-schriftlich', name: 'Schriftlich', parent_group_id: null, part_ids: [20, 21] }],
                partial_note_drafts: [{ id: 'draft-1', name: 'Klausur-Entwurf', mode: 'at_50', entry_definition_ids: [105] }],
            }],
            gradingParts: [
                { id: 20, teaching_entry_area_id: 10, name: 'Schularbeiten', points_assessment_mode: 'sum_percent', allowed_entry_types: 'all', weight: 1 },
                { id: 21, teaching_entry_area_id: 10, name: 'Mitarbeit', points_assessment_mode: 'individual', allowed_entry_types: 'all', weight: 1 },
                { id: 22, teaching_entry_area_id: 10, name: 'Mündlich', points_assessment_mode: 'individual', allowed_entry_types: 'all', weight: 1 },
                { id: 23, teaching_entry_area_id: 10, name: 'Projekt', points_assessment_mode: 'individual', allowed_entry_types: 'all', weight: 1 },
            ],
            entries: [
                entryFixture({ id: 101, name: 'Schularbeit 1', properties_mode: 'points', fixed_properties: [], maximum_points: 20, teaching_entry_grading_part_id: 20 }),
                entryFixture({ id: 102, name: 'Mitarbeit 1', properties_mode: 'points', fixed_properties: [], maximum_points: 10, teaching_entry_grading_part_id: 21 }),
                entryFixture({ id: 103, name: 'Mündliche Prüfung', properties_mode: 'points', fixed_properties: [], maximum_points: 20, teaching_entry_grading_part_id: 22 }),
                entryFixture({ id: 104, name: 'Projektaufgabe', properties_mode: 'points', fixed_properties: [], maximum_points: 30, teaching_entry_grading_part_id: 23 }),
                entryFixture({ id: 105, name: 'Referat', properties_mode: 'points', fixed_properties: [], maximum_points: 20 }),
                entryFixture({ id: 106, name: 'Aufsatz', properties_mode: 'points', fixed_properties: [], maximum_points: 15 }),
            ],
        }
    }

    function mountBerechnungNeuWithLegacyLock(legacyMutationsDisabled: boolean, initialCategory = 'Berechnung neu') {
        setActivePinia(createPinia())
        const put = vi.fn(async (_url: string, payload: any) => ({
            data: { data: { id: 10, name: 'Unterstufe', partial_note_drafts: [{ ...payload }] } },
        }))
        const http = { get: vi.fn(), post: vi.fn(), put, delete: vi.fn() }
        vi.stubGlobal('axios', http)
        const replace = vi.fn().mockResolvedValue(undefined)
        const options = overviewMountOptions(replace, initialCategory)
        const wrapper = shallowMount({
            ...Entries,
            beforeMount() {},
            computed: {
                ...(Entries as any).computed,
                legacyNeuCalculationMutationsDisabled: () => legacyMutationsDisabled,
            },
        }, {
            data: () => ({
                ...berechnungNeuLockFixture(),
                activeAreaId: 10,
                activeCategory: initialCategory,
            }),
            ...options,
        })
        return { wrapper, http }
    }

    it('keeps legacy Berechnung neu actions out of production while partial note drafts stay editable', async () => {
        const { wrapper, http } = mountBerechnungNeuWithLegacyLock(true)

        try {
            const vm = wrapper.vm as any
            const overview = wrapper.get('.grading-overview')
            const overall = overview.get('.grading-overall')
            expect(vm.legacyNeuCalculationMutationsDisabled).toBe(true)
            expect(vm.neuOverallSummary.actionLabel).toBe('Gewichtung festlegen')

            expect(wrapper.findAll('button').map((button) => button.text())).not.toContain('Gruppen bündeln')
            expect(overview.find('.grading-overview-header-actions').exists()).toBe(false)
            expect(overview.find('.grading-overview-blocks').exists()).toBe(false)
            expect(overview.find('[aria-label^="Details:"]').exists()).toBe(false)
            expect(overview.find('[aria-label^="Auflösen:"]').exists()).toBe(false)

            expect(overall.find('.grading-overall-header button').exists()).toBe(false)
            expect(overall.findAll('button.grading-overall-contributor').map((button: any) => button.get('.grading-overall-contributor-name').text()))
                .toEqual(['Klausur-Entwurf'])
            for (const name of ['Schriftlich', 'Mündlich-Note', 'Projekt-Note']) {
                expect(overall.findAll('button').map((button) => button.text())).not.toContain(name)
            }
            const draftContributor = vm.neuOverallContributors.find((contributor: any) => contributor.key === 'partial-note-draft-1')
            expect(draftContributor.disabled).toBeFalsy()

            await contributorButtonByName(overall, 'Klausur-Entwurf').trigger('click')
            expect(vm.partialNoteDialogOpen).toBe(true)
            expect(vm.editingPartialNoteId).toBe('draft-1')
            expect(vm.partialNoteForm.name).toBe('Klausur-Entwurf')
            expect(openDialog(wrapper).text()).toContain('Teilnote bearbeiten')
            expect(vm.gradingGroupDialogOpen).toBe(false)
            expect(vm.gradingPartDialogOpen).toBe(false)

            await vm.savePartialNote()
            expect(http.put).toHaveBeenCalledTimes(1)
            expect(http.put).toHaveBeenCalledWith('/api/admin/teaching/entry_areas/10/partial-note-drafts', {
                id: 'draft-1',
                name: 'Klausur-Entwurf',
                entry_definition_ids: [105],
                mode: 'at_50',
            })
            expect(vm.partialNoteDialogOpen).toBe(false)

            vm.openGradingContributorDetails('g-schriftlich')
            vm.openGradingContributorDetails('ungrouped-22')
            await vm.$nextTick()
            expect(vm.gradingGroupDialogOpen).toBe(false)
            expect(vm.gradingPartDialogOpen).toBe(false)
            expect(vm.gradingWeightDialogOpen).toBe(false)
            expect(vm.gradingPartDeleteDialogOpen).toBe(false)

            await overview.get('.grading-available-panel input[value="106"]').setValue(true)
            const createDraftButton = buttonWithText(overview.get('.grading-available-panel'), '(Teil-)Note erstellen')
            expect(createDraftButton.element.disabled).toBe(false)
            await createDraftButton.trigger('click')
            expect(vm.partialNoteDialogOpen).toBe(true)
            expect(vm.editingPartialNoteId).toBeNull()
            vm.closePartialNoteDialog()
            await vm.$nextTick()

            await wrapper.setData({ activeCategory: 'Berechnung' })
            const classic = wrapper.get('[aria-label="Semesternote"]')
            expect(buttonWithText(classic, 'Gruppe bilden')).toBeTruthy()
            expect(wrapper.find('[aria-label="Zuordnung"]').exists()).toBe(true)
            expect(wrapper.find('[aria-label="Einstellungen des Benotungsteils"]').exists()).toBe(true)
            expect(wrapper.find('[aria-label="Entfernen: Schularbeiten"]').exists()).toBe(false)
            expect(http.post).not.toHaveBeenCalled()
            expect(http.delete).not.toHaveBeenCalled()
            expect(http.put).toHaveBeenCalledTimes(1)
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('closes open legacy calculation dialogs and assignment state on category changes in production', async () => {
        const { wrapper, http } = mountBerechnungNeuWithLegacyLock(true, 'Berechnung')

        try {
            const vm = wrapper.vm as any
            await wrapper.get('[aria-label="Einstellungen des Benotungsteils"]').trigger('click')
            expect(vm.gradingPartDialogOpen).toBe(true)
            await wrapper.setData({ activeCategory: 'Berechnung neu' })
            expect(vm.gradingPartDialogOpen).toBe(false)
            expect(wrapper.find('.dialog-stub').exists()).toBe(false)

            await wrapper.setData({ activeCategory: 'Berechnung' })
            await buttonWithText(wrapper, 'Gruppe bearbeiten').trigger('click')
            expect(vm.gradingGroupDialogOpen).toBe(true)
            await wrapper.setData({ activeCategory: 'Berechnung neu' })
            expect(vm.gradingGroupDialogOpen).toBe(false)

            await wrapper.setData({ activeCategory: 'Berechnung' })
            await wrapper.get('.grading-block-weight').trigger('click')
            expect(vm.gradingWeightDialogOpen).toBe(true)
            await wrapper.setData({ activeCategory: 'Berechnung neu' })
            expect(vm.gradingWeightDialogOpen).toBe(false)

            await wrapper.setData({ activeCategory: 'Berechnung' })
            await wrapper.get('[title="Benotungsteil löschen"]').trigger('click')
            expect(vm.gradingPartDeleteDialogOpen).toBe(true)
            await wrapper.setData({ activeCategory: 'Berechnung neu' })
            expect(vm.gradingPartDeleteDialogOpen).toBe(false)
            expect(vm.deleteGradingPartId).toBeNull()

            await wrapper.setData({ activeCategory: 'Berechnung' })
            await wrapper.get('[aria-label="Zuordnung"]').trigger('click')
            expect(vm.assignGradingPartId).not.toBeNull()
            expect(wrapper.find('.calculation-entry-selection-card').exists()).toBe(true)
            await wrapper.setData({ activeCategory: 'Berechnung neu' })
            expect(vm.assignGradingPartId).toBeNull()
            expect(wrapper.find('.entry-assignment-panel').exists()).toBe(false)
            expect(wrapper.findAll('button').map((button) => button.text())).not.toContain('Zuordnung speichern')

            await contributorButtonByName(wrapper.get('.grading-overall'), 'Klausur-Entwurf').trigger('click')
            expect(vm.partialNoteDialogOpen).toBe(true)
            expect(vm.partialNoteContextMismatch).toBe(false)
            await wrapper.setData({ activeCategory: 'Berechnung' })
            expect(vm.partialNoteContextMismatch).toBe(true)
            await vm.savePartialNote()
            expect(http.put).not.toHaveBeenCalled()
            expect(vm.partialNoteSaveError).toBe('Auswahl oder Kontext wurde geändert. Die Eingaben konnten nicht gespeichert werden.')
            expect(http.post).not.toHaveBeenCalled()
            expect(http.delete).not.toHaveBeenCalled()
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('moves legacy calculation actions out of Berechnung neu into Berechnung regardless of production lock', async () => {
        expect((Entries as any).computed.legacyNeuCalculationMutationsDisabled()).toBe(import.meta.env.PROD)
        const { wrapper, http } = mountBerechnungNeuWithLegacyLock(false)

        try {
            const vm = wrapper.vm as any
            const overview = wrapper.get('.grading-overview')
            expect(overview.text()).not.toContain('Gruppen bündeln')
            expect(wrapper.find('[aria-label="Details: Schriftlich"]').exists()).toBe(false)
            expect(wrapper.find('[aria-label="Auflösen: Schriftlich"]').exists()).toBe(false)
            expect(wrapper.find('[aria-label^="Leistungsarten zuordnen:"]').exists()).toBe(false)
            expect(wrapper.find('[aria-label^="Entfernen:"]').exists()).toBe(false)
            expect(overview.get('.grading-overall-header').findAll('button')).toHaveLength(0)
            expect(overview.get('.grading-overall').findAll('button.grading-overall-contributor').map((button: any) => button.get('.grading-overall-contributor-name').text()))
                .toEqual(['Klausur-Entwurf'])

            // In Berechnung the same legacy objects keep their real actions via the Semesternote UI.
            await wrapper.setData({ activeCategory: 'Berechnung' })
            await buttonWithText(legacySemesternote(wrapper), 'Gruppe bilden').trigger('click')
            expect(vm.gradingGroupDialogOpen).toBe(true)
            vm.closeGradingGroupDialog()
            await vm.$nextTick()

            await buttonWithText(legacyGroupHeaderByName(legacySemesternote(wrapper), 'Schriftlich'), 'Gruppe bearbeiten').trigger('click')
            expect(vm.editingGradingGroupId).toBe('g-schriftlich')
            await buttonWithText(openDialog(wrapper), 'Abbrechen').trigger('click')
            expect(legacyGroupHeaderByName(legacySemesternote(wrapper), 'Schriftlich').findAll('button').map((button) => button.text())).toContain('Gruppe auflösen')

            await legacyPartCardById(wrapper, 20).get('[aria-label="Zuordnung"]').trigger('click')
            expect(vm.assignGradingPartId).toBe(20)
            await buttonWithText(wrapper, 'Abbrechen').trigger('click')
            expect(vm.assignGradingPartId).toBeNull()

            await legacyPartCardById(wrapper, 22).get('[aria-label="Einstellungen des Benotungsteils"]').trigger('click')
            expect(vm.gradingPartDialogOpen).toBe(true)
            expect(vm.editingGradingPartId).toBe(22)
            expect(vm.partialNoteDialogOpen).toBe(false)
            expect(http.put).not.toHaveBeenCalled()
            expect(http.post).not.toHaveBeenCalled()
            expect(http.delete).not.toHaveBeenCalled()
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('wires Berechnung header and part/group buttons to legacy dialogs without unconfirmed HTTP calls', async () => {
        setActivePinia(createPinia())
        const fixture = overviewActionFixture()
        const http = { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn().mockResolvedValue({}) }
        vi.stubGlobal('axios', http)
        const replace = vi.fn().mockResolvedValue(undefined)
        const groupDialogCalls: any[] = []
        const wrapper = shallowMount({
            ...Entries,
            beforeMount() {},
            methods: {
                ...(Entries as any).methods,
                openGradingGroupDialog(...args: any[]) {
                    groupDialogCalls.push(args)
                    return (Entries as any).methods.openGradingGroupDialog.apply(this, args)
                },
            },
        }, {
            data: () => ({
                areas: fixture.areas,
                gradingParts: fixture.gradingParts,
                entries: fixture.entries,
                activeAreaId: 10,
                activeCategory: 'Berechnung',
            }),
            ...overviewMountOptions(replace, 'Berechnung'),
        })

        try {
            const vm = wrapper.vm as any
            expect(vm.calculationBlocks).toHaveLength(2)

            // Gruppe bilden appears only at calculationBlocks.length >= 3 and calls openGradingGroupDialog() without event.
            expect(legacySemesternote(wrapper).findAll('button').map((button) => button.text())).not.toContain('Gruppe bilden')
            await wrapper.setData({
                gradingParts: [...fixture.gradingParts, { id: 24, teaching_entry_area_id: 10, name: 'Zusatzteil', allowed_entry_types: 'all' }],
            })
            await buttonWithText(legacySemesternote(wrapper), 'Gruppe bilden').trigger('click')
            expect(groupDialogCalls.at(-1)).toEqual([])
            expect(vm.gradingGroupDialogOpen).toBe(true)
            expect(vm.editingGradingGroupId).toBeNull()
            expect(vm.gradingGroupForm.name).toBe('Basisgruppe')
            await buttonWithText(openDialog(wrapper), 'Abbrechen').trigger('click')
            expect(vm.gradingGroupDialogOpen).toBe(false)

            // Top-level ungrouped part settings (Schularbeiten, id 23).
            await legacyPartCardById(wrapper, 23).get('[aria-label="Einstellungen des Benotungsteils"]').trigger('click')
            expect(vm.gradingPartDialogOpen).toBe(true)
            expect(vm.editingGradingPartId).toBe(23)
            expect(vm.gradingPartDialogMode).toBe('settings')
            expect(vm.gradingPartForm.name).toBe('Schularbeiten')
            expect(vm.gradingPartDialogOpen && openDialog(wrapper).text()).toContain('Schularbeiten')
            vm.closeGradingPartDialog()
            await vm.$nextTick()
            expect(vm.gradingPartDialogOpen).toBe(false)

            // Nested part settings (Bonusaufgaben, id 22, two group levels deep).
            await legacyPartCardById(wrapper, 22).get('[aria-label="Einstellungen des Benotungsteils"]').trigger('click')
            expect(vm.gradingPartDialogOpen).toBe(true)
            expect(vm.editingGradingPartId).toBe(22)
            expect(vm.gradingPartForm.name).toBe('Bonusaufgaben')
            await buttonWithText(openDialog(wrapper), 'Abbrechen').trigger('click')
            expect(vm.gradingPartDialogOpen).toBe(false)

            // Group edit at top level and nested level pass original group objects.
            await buttonWithText(legacyGroupHeaderByName(legacySemesternote(wrapper), 'Gesamtnote'), 'Gruppe bearbeiten').trigger('click')
            expect(vm.gradingGroupDialogOpen).toBe(true)
            expect(vm.editingGradingGroupId).toBe('g-main')
            expect(vm.gradingGroupDissolving).toBe(false)
            expect(vm.gradingGroupForm.name).toBe('Gesamtnote')
            expect(vm.gradingGroupForm.child_group_ids).toEqual(['g-basis'])
            await buttonWithText(openDialog(wrapper), 'Abbrechen').trigger('click')

            await buttonWithText(legacyGroupHeaderByName(legacySemesternote(wrapper), 'Basisnote'), 'Gruppe bearbeiten').trigger('click')
            expect(vm.editingGradingGroupId).toBe('g-basis')
            expect(vm.gradingGroupForm.name).toBe('Basisnote')
            expect(vm.gradingGroupForm.part_ids).toEqual([20, 21])
            await buttonWithText(openDialog(wrapper), 'Abbrechen').trigger('click')

            // Group dissolve asks confirmation via existing dialog, deletes nothing without submit.
            await buttonWithText(legacyGroupHeaderByName(legacySemesternote(wrapper), 'Basisnote'), 'Gruppe auflösen').trigger('click')
            expect(vm.gradingGroupDialogOpen).toBe(true)
            expect(vm.gradingGroupDissolving).toBe(true)
            expect(vm.editingGradingGroupId).toBe('g-basis')
            expect(openDialog(wrapper).text()).toContain('Gruppe auflösen')
            expect(openDialog(wrapper).text()).toContain('bleiben erhalten')
            await buttonWithText(openDialog(wrapper), 'Abbrechen').trigger('click')
            expect(vm.gradingGroupDialogOpen).toBe(false)

            // Benotungsteil löschen: confirmation dialog preserves Leistungsarten, cancel sends no request.
            await legacyPartCardById(wrapper, 23).get('[title="Benotungsteil löschen"]').trigger('click')
            expect(vm.gradingPartDeleteDialogOpen).toBe(true)
            expect(vm.deleteGradingPartId).toBe(23)
            expect(openDialog(wrapper).text()).toContain('Schularbeiten')
            expect(openDialog(wrapper).text()).toContain('Die Benotungseinträge bleiben erhalten.')
            expect(http.delete).not.toHaveBeenCalled()
            await buttonWithText(openDialog(wrapper), 'Abbrechen').trigger('click')
            expect(vm.gradingPartDeleteDialogOpen).toBe(false)
            expect(vm.deleteGradingPartId).toBeNull()
            expect(vm.gradingParts.map((part: any) => part.id)).toContain(23)
            expect(http.delete).not.toHaveBeenCalled()
            expect(http.post).not.toHaveBeenCalled()
            expect(http.put).not.toHaveBeenCalled()
            expect(http.get).not.toHaveBeenCalled()

            // Explicit confirm uses existing delete endpoint and frees Leistungsarten for the new draft candidates.
            await legacyPartCardById(wrapper, 23).get('[title="Benotungsteil löschen"]').trigger('click')
            await buttonWithText(openDialog(wrapper), 'Löschen').trigger('click')
            await vi.waitFor(() => expect(vm.gradingPartDeleteDialogOpen).toBe(false))
            expect(http.delete).toHaveBeenCalledTimes(1)
            expect(http.delete).toHaveBeenCalledWith('/api/admin/teaching/entry_grading_parts/23')
            expect(vm.gradingParts.map((part: any) => part.id)).not.toContain(23)
            expect(vm.entries.find((entry: any) => entry.id === 104)).toMatchObject({ name: 'Schularbeit', teaching_entry_grading_part_id: null })

            await wrapper.setData({ activeCategory: 'Berechnung neu' })
            expect(wrapper.get('.grading-available-panel .grading-available-list').text()).toContain('Schularbeit')
            expect(vm.activeCategory).toBe('Berechnung neu')
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    function mountNeuOverview({ area, gradingParts, entries }: any, replace: ReturnType<typeof vi.fn>, http?: any, category = 'Berechnung neu') {
        if (http) vi.stubGlobal('axios', http)
        return shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({
                areas: [{ ...area }],
                gradingParts: gradingParts.map((part: any) => ({ ...part })),
                entries: entries.map((entry: any) => ({ ...entry })),
                activeAreaId: 10,
                activeCategory: category,
            }),
            ...overviewMountOptions(replace, category),
        })
    }

    it('creates a grading part in the legacy calculation tab via the existing form and explicit POST', async () => {
        setActivePinia(createPinia())
        const post = vi.fn().mockImplementation((_url, payload) => Promise.resolve({
            data: {
                data: {
                    id: 25, teaching_entry_area_id: 10, name: payload.name, weight: payload.weight,
                    is_required: payload.is_required, allowed_entry_types: payload.allowed_entry_types,
                    points_assessment_mode: 'sum_percent',
                },
            },
        }))
        const http = { get: vi.fn(), post, put: vi.fn(), delete: vi.fn(), postCount: 0 }
        vi.stubGlobal('axios', http)
        const replace = vi.fn().mockResolvedValue(undefined)
        const options = overviewMountOptions(replace, 'Berechnung neu')
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({
                areas: [{ id: 10, name: 'Unterstufe', grading_part_groups: [] }],
                gradingParts: [{ id: 20, teaching_entry_area_id: 10, name: 'Leistungsfeststellungen', points_assessment_mode: 'individual', allowed_entry_types: 'all', weight: 1 }],
                entries: [entryFixture({ id: 101, name: 'Kurztest', teaching_entry_grading_part_id: 20 })],
                activeAreaId: 10,
                activeCategory: 'Berechnung neu',
            }),
            global: {
                ...options.global,
                stubs: {
                    ...options.global.stubs,
                    'v-btn': {
                        inheritAttrs: false,
                        props: { type: { type: String, default: 'button' }, disabled: { type: Boolean, default: false } },
                        template: '<button :type="type" :disabled="disabled" v-bind="$attrs"><slot /></button>',
                    },
                    'v-card': {
                        inheritAttrs: false,
                        props: { tag: { type: String, default: 'div' } },
                        template: '<form v-if="tag === \'form\'" v-bind="$attrs"><slot /></form><div v-else v-bind="$attrs"><slot /></div>',
                    },
                },
            },
        })

        try {
            const vm = wrapper.vm as any
            expect(wrapper.findAll('button').map((button: any) => button.text())).not.toContain('Gruppe anlegen')
            await wrapper.setData({ activeCategory: 'Berechnung' })
            expect(wrapper.find('.grading-overall').exists()).toBe(false)
            expect(wrapper.findAll('button').map((button: any) => button.text())).not.toContain('Gruppen bündeln')
            await buttonWithText(wrapper, 'Benotungsteil hinzufügen').trigger('click')
            expect(vm.gradingPartDialogOpen).toBe(true)
            expect(vm.editingGradingPartId).toBeNull()
            expect(openDialog(wrapper).text()).toContain('Benotungsteil hinzufügen')
            expect(openDialog(wrapper).find('[label="Name des Benotungsteils"]').exists()).toBe(true)
            expect(openDialog(wrapper).find('[label="Gruppenname"]').exists()).toBe(false)
            expect(post).not.toHaveBeenCalled()

            vm.gradingPartForm.name = 'Projektwoche'
            await vm.$nextTick()
            expect(http.put).not.toHaveBeenCalled()
            const submitButton = buttonWithText(openDialog(wrapper), 'Speichern')
            expect(submitButton.attributes('type')).toBe('submit')
            expect(submitButton.attributes('disabled')).toBeUndefined()
            await openDialog(wrapper).get('form').trigger('submit')
            await vi.waitFor(() => expect(vm.gradingPartDialogOpen).toBe(false))

            expect(post).toHaveBeenCalledTimes(1)
            expect(post).toHaveBeenCalledWith('/api/admin/teaching/entry_grading_parts', expect.objectContaining({
                teaching_entry_area_id: 10, name: 'Projektwoche', weight: 1,
            }))
            expect(http.put).not.toHaveBeenCalled()
            expect(http.delete).not.toHaveBeenCalled()
            expect(vm.gradingParts.map((part: any) => part.name)).toContain('Projektwoche')
            expect(legacyPartCardById(wrapper, 25).get('.grading-part-title > span').text()).toBe('Projektwoche')
            await wrapper.setData({ activeCategory: 'Berechnung neu' })
            expect(wrapper.find('.grading-overview-blocks').exists()).toBe(false)
            expect(wrapper.get('.grading-overview').text()).not.toContain('Projektwoche')
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('shows overall summary contributors from root blocks with explicit weights and opens and saves the existing root weight dialog', async () => {
        setActivePinia(createPinia())
        const area = {
            id: 10,
            name: 'Unterstufe',
            grading_part_groups: [
                { id: 'g-root', name: 'Basisnote', parent_group_id: null, part_ids: [20] },
                { id: 'g-child', name: 'Mündlichgruppe', parent_group_id: 'g-root', part_ids: [21] },
            ],
            grading_level_weights: [{ group_id: 'g-root', weight: 2 }, { part_id: 22, weight: 1.5 }],
        }
        const gradingParts = [
            { id: 20, teaching_entry_area_id: 10, name: 'Schularbeiten', points_assessment_mode: 'sum_percent', weight: 1, is_required: true },
            { id: 21, teaching_entry_area_id: 10, name: 'Mitarbeit', points_assessment_mode: 'sum_percent', weight: 1, is_required: true },
            { id: 22, teaching_entry_area_id: 10, name: 'Projekte', points_assessment_mode: 'individual', weight: 1, is_required: true },
        ]
        const entries = [
            entryFixture({ id: 101, name: 'Schularbeit', teaching_entry_grading_part_id: 20 }),
            entryFixture({ id: 102, name: 'Mündlich', teaching_entry_grading_part_id: 21 }),
            entryFixture({ id: 103, name: 'Projektmappe', teaching_entry_grading_part_id: 22, properties_mode: 'points', fixed_properties: [] }),
        ]
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({
            data: { data: { ...area, grading_level_weights: payload.grading_level_weights } },
        }))
        const http = { get: vi.fn(), post: vi.fn(), put, delete: vi.fn() }
        vi.stubGlobal('axios', http)
        const replace = vi.fn().mockResolvedValue(undefined)
        const wrapper = mountNeuOverview({ area, gradingParts, entries }, replace, undefined, 'Berechnung')

        try {
            const vm = wrapper.vm as any
            expect(wrapper.find('.grading-overview-blocks').exists()).toBe(false)
            expect(vm.neuOverallSummary.contributors).toEqual([
                { key: 'g-root', name: 'Basisnote', weightLabel: 'Gewicht 2' },
                { key: 'ungrouped-22', name: 'Projekte-Note', weightLabel: 'Gewicht 1,5' },
            ])
            expect(legacyGroupHeaderByName(legacySemesternote(wrapper), 'Basisnote')).toBeTruthy()
            expect(legacyPartCardById(wrapper, 22).text()).toContain('Projektmappe')

            // Legacy group edit and part settings remain reachable in Berechnung.
            await buttonWithText(legacyGroupHeaderByName(legacySemesternote(wrapper), 'Basisnote'), 'Gruppe bearbeiten').trigger('click')
            expect(openDialog(wrapper).text()).toContain('Gruppe bearbeiten')
            expect(vm.editingGradingGroupId).toBe('g-root')
            await buttonWithText(openDialog(wrapper), 'Abbrechen').trigger('click')

            await legacyPartCardById(wrapper, 22).get('[aria-label="Einstellungen des Benotungsteils"]').trigger('click')
            expect(openDialog(wrapper).text()).toContain('Einstellungen des Benotungsteils')
            expect(vm.editingGradingPartId).toBe(22)
            await buttonWithText(openDialog(wrapper), 'Abbrechen').trigger('click')
            expect(http.put).not.toHaveBeenCalled()
            expect(http.post).not.toHaveBeenCalled()

            // Root weighting opens through the existing outer weight button in Semesternote.
            const weightTrigger = legacySemesternote(wrapper).find('button.grading-block-weight')
            expect(weightTrigger.exists()).toBe(true)
            await weightTrigger.trigger('click')
            expect(vm.gradingWeightDialogOpen).toBe(true)
            expect(vm.gradingWeightLevel).toBe(true)
            const weightDialog = wrapper.get('[aria-labelledby="grading-weight-dialog-title"]')
            expect(weightDialog.get('#grading-weight-dialog-title').text()).toBe('Gewichtung der äußeren Ebene')
            expect(vm.gradingWeightGroup).toEqual({ name: 'Semesternote' })
            expect(vm.gradingGroupWeightRows.map((row: any) => row.name)).toEqual(['Basisnote', 'Projekte-Note'])
            expect(http.put).not.toHaveBeenCalled()

            vm.gradingGroupWeightRows[0].weight = '4'
            await vm.$nextTick()
            await buttonWithText(weightDialog, 'Speichern').trigger('click')
            await vi.waitFor(() => expect(vm.gradingWeightDialogOpen).toBe(false))

            expect(put).toHaveBeenCalledTimes(1)
            expect(put).toHaveBeenCalledWith('/api/admin/teaching/entry_areas/10', {
                name: 'Unterstufe',
                grading_level_weights: [{ group_id: 'g-root', weight: 4 }, { part_id: 22, weight: 1.5 }],
            })
            expect(http.post).not.toHaveBeenCalled()

            // Berechnung neu does not render legacy root contributors or weight buttons.
            await wrapper.setData({ activeCategory: 'Berechnung neu' })
            expect(wrapper.get('.grading-overall').findAll('.grading-overall-weight')).toHaveLength(0)
            expect(wrapper.get('.grading-overall').find('.grading-overall-header button').exists()).toBe(false)
            expect(vm.neuOverallContributors).toEqual([])
            expect(vm.neuOverallSummary.contributors).toEqual([
                { key: 'g-root', name: 'Basisnote', weightLabel: 'Gewicht 4' },
                { key: 'ungrouped-22', name: 'Projekte-Note', weightLabel: 'Gewicht 1,5' },
            ])
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('distinguishes empty, single-group, missing-weight and flat legacy overall summary states', async () => {
        setActivePinia(createPinia())
        const part20 = { id: 20, teaching_entry_area_id: 10, name: 'Schularbeiten', points_assessment_mode: 'sum_percent', weight: 3, is_required: true, fixed_percentage: 40 }
        const part21 = { id: 21, teaching_entry_area_id: 10, name: 'Mitarbeit', points_assessment_mode: 'individual', weight: 1, is_required: true, fixed_percentage: 60 }
        const area = { id: 10, name: 'Unterstufe', grading_part_groups: [], grading_level_weights: null }
        const http = {
            get: vi.fn(),
            post: vi.fn(),
            put: vi.fn().mockImplementation((_url, payload) => Promise.resolve({
                data: { data: { ...area, grading_level_weights: payload.grading_level_weights } },
            })),
            delete: vi.fn(),
        }
        const replace = vi.fn().mockResolvedValue(undefined)
        const wrapper = mountNeuOverview({
            area, gradingParts: [part20, part21],
            entries: [entryFixture({ id: 101, teaching_entry_grading_part_id: 20 }), entryFixture({ id: 102, teaching_entry_grading_part_id: 21 })],
        }, replace, http, 'Berechnung')
        vi.stubGlobal('axios', http)

        try {
            const vm = wrapper.vm as any
            // Berechnung neu renders neither legacy contributors nor legacy weight buttons even when legacy state exists.
            await wrapper.setData({ activeCategory: 'Berechnung neu' })
            expect(wrapper.get('.grading-overall').find('.grading-overall-header button').exists()).toBe(false)
            expect(vm.neuOverallContributors).toEqual([])
            await wrapper.setData({ activeCategory: 'Berechnung' })

            // Flat legacy: computed summary exposes state; root weights open from the outer weight button in Berechnung.
            expect(vm.neuOverallSummary.message).toBe('Die Gruppennoten werden nach ihrer bisherigen Gewichtung zusammengeführt.')
            expect(vm.neuOverallSummary.actionLabel).toBe('Gewichtung bearbeiten')

            await legacySemesternote(wrapper).find('button.grading-block-weight').trigger('click')
            let weightDialog = wrapper.get('[aria-labelledby="grading-weight-dialog-title"]')
            expect(weightDialog.get('#grading-weight-dialog-title').text()).toBe('Gewichtung der äußeren Ebene')
            expect(http.put).not.toHaveBeenCalled()
            expect(vm.gradingParts[0].weight).toBe(3)
            expect(vm.gradingParts[0].fixed_percentage).toBe(40)

            vm.gradingGroupWeightRows[0].weight = '2'
            await vm.$nextTick()
            await buttonWithText(weightDialog, 'Speichern').trigger('click')
            await vi.waitFor(() => expect(vm.gradingWeightDialogOpen).toBe(false))
            expect(http.put).toHaveBeenCalledTimes(1)
            expect(http.put).toHaveBeenCalledWith('/api/admin/teaching/entry_areas/10', {
                name: 'Unterstufe',
                grading_level_weights: [{ part_id: 20, weight: 2 }, { part_id: 21, weight: 1 }],
            })
            expect(http.post).not.toHaveBeenCalled()

            // One group: computed summary reports single-group note without weight action label.
            await wrapper.setData({ gradingParts: [part20], areas: [{ ...area, grading_level_weights: null }] })
            expect(vm.neuOverallSummary.message).toBe('Aus der Gruppennote entsteht die Gesamtnote.')
            expect(vm.neuOverallSummary.actionLabel).toBe('')

            // Empty stock: computed summary keeps neutral short hint and empty contributors.
            await wrapper.setData({ gradingParts: [], entries: [] })
            expect(vm.neuOverallSummary.message).toBe('Noch keine Leistungsarten ausgewählt.')
            expect(vm.neuOverallSummary.contributors).toEqual([])

            // Structured multiple groups without explicit positive weights report missing weights.
            const groups = [
                { id: 'g-a', name: 'Gruppe A', parent_group_id: null, part_ids: [20] },
                { id: 'g-b', name: 'Gruppe B', parent_group_id: null, part_ids: [21] },
            ]
            await wrapper.setData({
                gradingParts: [part20, part21],
                areas: [{ ...area, grading_part_groups: groups, grading_level_weights: null }],
            })
            expect(vm.neuOverallSummary.message).toBe('Lege fest, wie stark die Gruppennoten zählen.')
            expect(vm.neuOverallSummary.actionLabel).toBe('Gewichtung festlegen')
            await legacySemesternote(wrapper).find('button.grading-block-weight').trigger('click')
            weightDialog = wrapper.get('[aria-labelledby="grading-weight-dialog-title"]')
            expect(weightDialog.get('#grading-weight-dialog-title').text()).toBe('Gewichtung der äußeren Ebene')
            await buttonWithText(weightDialog, 'Schließen').trigger('click')
            expect(vm.gradingWeightDialogOpen).toBe(false)
            expect(http.put).toHaveBeenCalledTimes(1)

            // Non-positive configured weight also counts as missing valid weights (no invented default labels).
            await wrapper.setData({
                areas: [{ ...area, grading_part_groups: groups, grading_level_weights: [{ group_id: 'g-a', weight: 1 }, { group_id: 'g-b', weight: 0 }] }],
            })
            expect(vm.neuOverallSummary.message).toBe('Lege fest, wie stark die Gruppennoten zählen.')
            expect(vm.neuOverallSummary.contributors).toEqual([
                { key: 'g-a', name: 'Gruppe A' },
                { key: 'g-b', name: 'Gruppe B' },
            ])
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('shows direct adjustment summary without root weight action and excludes adjustment from contributors', async () => {
        setActivePinia(createPinia())
        const area = { id: 10, name: 'Unterstufe', grading_part_groups: [], grading_level_weights: null }
        const basePart = { id: 20, teaching_entry_area_id: 10, name: 'Schularbeiten', points_assessment_mode: 'sum_percent', weight: 1, is_required: true }
        const adjustPart = {
            id: 21, teaching_entry_area_id: 10, name: 'Plusminus', points_assessment_mode: 'sign_adjust', weight: 1, is_required: true,
            sign_adjustment: { improvement_factor: '1', max_improvement: '1', deterioration_factor: '1', max_deterioration: '1' },
        }
        const http = { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() }
        vi.stubGlobal('axios', http)
        const replace = vi.fn().mockResolvedValue(undefined)
        const wrapper = mountNeuOverview({
            area, gradingParts: [basePart, adjustPart],
            entries: [entryFixture({ id: 101, teaching_entry_grading_part_id: 20 }), entryFixture({ id: 102, properties_mode: 'plus_minus', fixed_properties: [], teaching_entry_grading_part_id: 21 })],
        }, replace, http)

        try {
            const vm = wrapper.vm as any
            expect(vm.isGradingAdjustmentContext()).toBe(true)
            expect(vm.neuOverallSummary.message).toBe('Die Basisnote wird durch eine andere Gruppe angepasst.')
            expect(vm.neuOverallSummary.actionLabel).toBe('')
            expect(vm.neuOverallSummary.contributors).toEqual([{ key: 'ungrouped-20', name: 'Schularbeiten-Note' }])

            // Berechnung neu shows neither legacy contributors nor legacy adjustment cards.
            const overall = wrapper.get('.grading-overall')
            expect(overall.find('.grading-overall-header button').exists()).toBe(false)
            expect(overall.findAll('button.grading-overall-contributor')).toHaveLength(0)
            expect(wrapper.find('.grading-overview-blocks').exists()).toBe(false)

            // Berechnung keeps the legacy adjustment structure and connection indicator.
            await wrapper.setData({ activeCategory: 'Berechnung' })
            expect(legacyPartCardById(wrapper, 20)).toBeTruthy()
            expect(legacyPartCardById(wrapper, 21)).toBeTruthy()
            expect(wrapper.find('.grading-adjustment-connection').exists()).toBe(true)

            // Invalid adjustment (three siblings at root) stays neutral and also offers no root weight action.
            await wrapper.setData({
                activeCategory: 'Berechnung neu',
                gradingParts: [basePart, adjustPart, { id: 22, teaching_entry_area_id: 10, name: 'Zusatz', points_assessment_mode: 'individual' }],
            })
            expect(vm.neuOverallSummary.actionLabel).toBe('')
            expect(wrapper.get('.grading-overall').find('.grading-overall-header button').exists()).toBe(false)
            expect(vm.neuOverallSummary.message).toBe('Die Gesamtnote wird über die bestehende Anpassungsstruktur gebildet.')
            expect(http.put).not.toHaveBeenCalled()
            expect(http.post).not.toHaveBeenCalled()
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    function directPartFixture(overrides: Record<string, unknown> = {}) {
        return {
            teaching_entry_area_id: 10,
            points_assessment_mode: 'individual',
            allowed_entry_types: 'all',
            weight: 1,
            is_direct_grading: true,
            ...overrides,
        }
    }

    it('keeps direct-part helpers intact, hides legacy direct cards in Berechnung neu and keeps Berechnung controls', async () => {
        setActivePinia(createPinia())
        const http = { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() }
        vi.stubGlobal('axios', http)
        const replace = vi.fn().mockResolvedValue(undefined)
        const wrapper = mountNeuOverview({
            area: {
                id: 10, name: 'Unterstufe', exclude_unassigned_from_grade: false,
                grading_part_groups: [{ id: 'g-schrift', name: 'Schriftliches', parent_group_id: null, part_ids: [20] }],
            },
            gradingParts: [
                directPartFixture({ id: 31, name: 'Kurztest' }),
                directPartFixture({ id: 32, name: 'Mündliche Mitarbeit' }),
                directPartFixture({ id: 33, name: 'Leerer Direktteil' }),
                directPartFixture({ id: 34, name: 'Direkt mit zwei' }),
                { id: 20, teaching_entry_area_id: 10, name: 'Schularbeiten', points_assessment_mode: 'individual', weight: 1 },
                { id: 23, teaching_entry_area_id: 10, name: 'Projekte', points_assessment_mode: 'individual', weight: 1 },
            ],
            entries: [
                entryFixture({ id: 101, name: 'Kurztest', teaching_entry_grading_part_id: 31, fixed_properties: ['-', '0'] }),
                entryFixture({ id: 102, name: 'Mündliche Mitarbeit', teaching_entry_grading_part_id: 32, properties_mode: 'plus_minus' }),
                entryFixture({ id: 103, name: 'Schularbeit', teaching_entry_grading_part_id: 20 }),
                entryFixture({ id: 104, name: 'Projektmappe', teaching_entry_grading_part_id: 23 }),
                entryFixture({ id: 105, name: 'Präsentation', teaching_entry_grading_part_id: null }),
                entryFixture({ id: 106, name: 'Zweitteil A', teaching_entry_grading_part_id: 34 }),
                entryFixture({ id: 107, name: 'Zweitteil B', teaching_entry_grading_part_id: 34 }),
            ],
        }, replace, http)

        try {
            const vm = wrapper.vm as any
            const overview = wrapper.get('.grading-overview')
            expect(overview.get('#grading-overview-title').text()).toBe('Berechnung')
            expect(overview.find('.grading-overview-empty').exists()).toBe(false)
            expect(overview.text()).not.toContain('Zählt direkt')
            expect(overview.find('.grading-overview-blocks').exists()).toBe(false)
            expect(vm.neuOverallContributors).toEqual([])

            const hintBefore = overview.get('.grading-available-hint').text()
            expect(hintBefore).toBe('Noch keiner neuen Teilnote zugeordnet.')
            expect(hintBefore).not.toContain('zählen nicht mit')
            expect(hintBefore).not.toContain('ausgeschlossen')

            // Direct-part detection helper stays exact, including defensive zero/multiple-entry cases.
            for (const partId of [31, 32]) {
                expect(vm.isDirectGradingPart({ id: partId, gradingPartId: partId, is_direct_grading: true })).toBe(true)
            }
            for (const partId of [33, 34]) {
                expect(vm.isDirectGradingPart({ id: partId, gradingPartId: partId, is_direct_grading: true })).toBe(false)
            }

            // Berechnung renders all legacy part cards without Zählt direkt rows and keeps their controls.
            await wrapper.setData({ activeCategory: 'Berechnung' })
            expect(wrapper.find('.grading-overview').exists()).toBe(false)
            expect(wrapper.text()).not.toContain('Zählt direkt')
            for (const partId of [31, 32, 33, 34, 20, 23]) {
                expect(legacyPartCardById(wrapper, partId)).toBeTruthy()
            }
            expect(legacyPartCardById(wrapper, 20).text()).toContain('Schularbeit')

            // Settings and Benotungsteil löschen open existing dialogs without HTTP before explicit confirm.
            await legacyPartCardById(wrapper, 32).get('[aria-label="Einstellungen des Benotungsteils"]').trigger('click')
            expect(vm.gradingPartDialogOpen).toBe(true)
            expect(vm.editingGradingPartId).toBe(32)
            expect(vm.gradingPartDialogMode).toBe('settings')
            expect(openDialog(wrapper).text()).toContain('Mündliche Mitarbeit')
            vm.closeGradingPartDialog()
            await vm.$nextTick()
            expect(vm.gradingPartDialogOpen).toBe(false)

            await legacyPartCardById(wrapper, 31).get('[title="Benotungsteil löschen"]').trigger('click')
            expect(vm.gradingPartDeleteDialogOpen).toBe(true)
            expect(vm.deleteGradingPartId).toBe(31)
            expect(openDialog(wrapper).text()).toContain('Die Benotungseinträge bleiben erhalten.')
            expect(http.delete).not.toHaveBeenCalled()
            await buttonWithText(openDialog(wrapper), 'Abbrechen').trigger('click')
            expect(vm.gradingPartDeleteDialogOpen).toBe(false)
            expect(http.delete).not.toHaveBeenCalled()

            // Group parts keep Zuordnung workflow with existing rules.
            await legacyPartCardById(wrapper, 20).get('[aria-label="Zuordnung"]').trigger('click')
            expect(vm.assignGradingPartId).toBe(20)
            expect(wrapper.find('.grading-overview').exists()).toBe(false)
            await buttonWithText(wrapper, 'Abbrechen').trigger('click')
            expect(vm.assignGradingPartId).toBeNull()
            expect(wrapper.find('[aria-label="Semesternote"]').exists()).toBe(true)
            expect(wrapper.find('[aria-label="Simulation"]').exists()).toBe(true)
            expect(http.get).not.toHaveBeenCalled()
            expect(http.post).not.toHaveBeenCalled()
            expect(http.put).not.toHaveBeenCalled()
            expect(http.delete).not.toHaveBeenCalled()
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('shows a direct part bundled inside a group nested under that group without a subtitle or Zählt direkt', async () => {
        setActivePinia(createPinia())
        const http = { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() }
        vi.stubGlobal('axios', http)
        const replace = vi.fn().mockResolvedValue(undefined)
        const wrapper = mountNeuOverview({
            area: {
                id: 10, name: 'Unterstufe',
                grading_part_groups: [{ id: 'g-bundle', name: 'Bündelnote', parent_group_id: null, part_ids: [31, 20] }],
            },
            gradingParts: [
                directPartFixture({ id: 31, name: 'Kurztest' }),
                { id: 20, teaching_entry_area_id: 10, name: 'Schularbeiten', points_assessment_mode: 'individual', weight: 1 },
            ],
            entries: [
                entryFixture({ id: 101, name: 'Kurztest', teaching_entry_grading_part_id: 31 }),
                entryFixture({ id: 102, name: 'Schularbeit', teaching_entry_grading_part_id: 20 }),
            ],
        }, replace, http)

        try {
            const vm = wrapper.vm as any
            // Berechnung neu hides the legacy bundle entirely.
            expect(wrapper.find('.grading-overview-blocks').exists()).toBe(false)
            expect(wrapper.get('.grading-overview').text()).not.toContain('Zählt direkt')
            expect(wrapper.get('.grading-overview').text()).not.toContain('Bündelnote')

            // Bundled direct part is not a direct root contributor in the computed legacy summary either.
            expect(vm.neuOverallSummary.message).toBe('Aus der Gruppennote entsteht die Gesamtnote.')
            expect(vm.neuOverallSummary.contributors).toEqual([{ key: 'g-bundle', name: 'Bündelnote' }])

            // In Berechnung the bundle keeps its group and part cards and existing group edit dialog.
            await wrapper.setData({ activeCategory: 'Berechnung' })
            expect(legacyGroupHeaderByName(legacySemesternote(wrapper), 'Bündelnote')).toBeTruthy()
            expect(legacyPartCardById(wrapper, 31).get('.grading-part-title > span').text()).toBe('Kurztest')
            expect(legacyPartCardById(wrapper, 20).get('.grading-part-title > span').text()).toBe('Schularbeiten')
            expect(vm.isDirectGradingPart({ id: 31, gradingPartId: 31, is_direct_grading: true })).toBe(true)

            await buttonWithText(legacyGroupHeaderByName(legacySemesternote(wrapper), 'Bündelnote'), 'Gruppe bearbeiten').trigger('click')
            expect(vm.gradingGroupDialogOpen).toBe(true)
            expect(vm.editingGradingGroupId).toBe('g-bundle')
            expect(openDialog(wrapper).text()).toContain('Gruppe bearbeiten')
            await buttonWithText(openDialog(wrapper), 'Abbrechen').trigger('click')
            expect(vm.gradingGroupDialogOpen).toBe(false)
            expect(http.put).not.toHaveBeenCalled()
            expect(http.delete).not.toHaveBeenCalled()
            expect(http.post).not.toHaveBeenCalled()
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('adds an unassigned Leistungsart via one POST without optimistic update, blocks double click and area switch, and applies response', async () => {
        setActivePinia(createPinia())
        let resolvePost: ((value: unknown) => void) | null = null
        const post = vi.fn().mockImplementation(() => new Promise((resolve) => { resolvePost = resolve }))
        const http = { get: vi.fn(), post, put: vi.fn(), delete: vi.fn() }
        vi.stubGlobal('axios', http)
        const replace = vi.fn().mockResolvedValue(undefined)
        const area = { id: 10, name: 'Unterstufe', exclude_unassigned_from_grade: false, grading_part_groups: [] }
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({
                areas: [area, { id: 11, name: 'Oberstufe', grading_part_groups: [] }],
                gradingParts: [{ id: 20, teaching_entry_area_id: 10, name: 'Schularbeiten', points_assessment_mode: 'individual', allowed_entry_types: 'all', weight: 1 }],
                entries: [
                    entryFixture({ id: 101, name: 'Schularbeit', teaching_entry_grading_part_id: 20, is_in_use: true }),
                    entryFixture({ id: 105, name: 'Projektpräsentation', teaching_entry_grading_part_id: null, is_in_use: true }),
                    entryFixture({ id: 106, name: 'Referat', teaching_entry_grading_part_id: null }),
                ],
                activeAreaId: 10,
                activeCategory: 'Berechnung',
            }),
            ...overviewMountOptions(replace, 'Berechnung'),
        })

        try {
            const vm = wrapper.vm as any
            expect(vm.unassignedCalculationEntries.map((entry: any) => entry.id)).toEqual([105, 106])

            const addRequest = vm.addDirectGradingEntry(vm.entries.find((entry: any) => entry.id === 105))
            await vm.$nextTick()
            await vm.addDirectGradingEntry(vm.entries.find((entry: any) => entry.id === 105))
            await vm.addDirectGradingEntry(vm.entries.find((entry: any) => entry.id === 106))

            expect(post).toHaveBeenCalledTimes(1)
            expect(post).toHaveBeenCalledWith('/api/admin/teaching/entry_grading_parts', {
                teaching_entry_area_id: 10,
                direct_entry_definition_id: 105,
            })
            expect(post.mock.calls[0][1]).toEqual({ teaching_entry_area_id: 10, direct_entry_definition_id: 105 })

            // No optimistic update: part, entry assignment and area flag stay untouched until response.
            expect(vm.gradingParts).toHaveLength(1)
            expect(vm.entries.find((entry: any) => entry.id === 105).teaching_entry_grading_part_id).toBeNull()
            expect(vm.areas.find((item: any) => item.id === 10).exclude_unassigned_from_grade).toBe(false)

            // Loading/disabled state protects area switching.
            for (const areaButton of wrapper.findAll('.entry-area-select')) {
                expect(areaButton.attributes('disabled')).toBeDefined()
            }

            const savedPart = directPartFixture({ id: 50, name: 'Projektpräsentation' })
            const savedEntry = entryFixture({ id: 105, name: 'Projektpräsentation', teaching_entry_grading_part_id: 50 })
            const savedArea = {
                ...area,
                exclude_unassigned_from_grade: true,
                grading_level_weights: [{ part_id: 20, weight: 2 }, { part_id: 50, weight: 1 }],
            }
            resolvePost!({ status: 201, data: { data: savedPart, entry_definitions: [savedEntry], entry_area: savedArea } })
            await addRequest
            expect(vm.isAddingDirectGrading).toBe(false)
            await vm.$nextTick()

            // Exactly one request happened; response parts, entries (via replaceGradingEntry) and area replaced local state.
            expect(post).toHaveBeenCalledTimes(1)
            expect(http.get).not.toHaveBeenCalled()
            expect(http.put).not.toHaveBeenCalled()
            expect(http.delete).not.toHaveBeenCalled()

            expect(vm.gradingParts.map((part: any) => part.id)).toEqual([20, 50])
            const replacedEntry = vm.entries.find((entry: any) => entry.id === 105)
            expect(replacedEntry.teaching_entry_grading_part_id).toBe(50)
            expect(replacedEntry.is_in_use).toBe(true)
            expect(vm.areas.find((item: any) => item.id === 10).exclude_unassigned_from_grade).toBe(true)
            expect(legacyPartCardById(wrapper, 50).get('.grading-part-title > span').text()).toBe('Projektpräsentation')

            // Direct-add helper is blocked in Berechnung neu, while entries stay available for drafts regardless of Altstand.
            await wrapper.setData({ activeCategory: 'Berechnung neu' })
            await vm.addDirectGradingEntry(vm.entries.find((entry: any) => entry.id === 106))
            expect(post).toHaveBeenCalledTimes(1)
            expect(wrapper.get('.grading-available-hint').text()).toBe('Noch keiner neuen Teilnote zugeordnet.')
            expect(wrapper.findAll('.grading-available-name').map((node: any) => node.text()))
                .toEqual(['Schularbeit', 'Projektpräsentation', 'Referat'])
            expect(wrapper.find('.grading-overview-blocks').exists()).toBe(false)
            expect(vm.neuOverallContributors).toEqual([])
            expect(vm.neuOverallSummary.contributors).toEqual([
                { key: 'ungrouped-20', name: 'Schularbeiten-Note', weightLabel: 'Gewicht 2' },
                { key: 'ungrouped-50', name: 'Projektpräsentation', weightLabel: 'Gewicht 1' },
            ])
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('reports direct-add failure via existing notifyError without optimistic changes or extra requests', async () => {
        setActivePinia(createPinia())
        const failure = { response: { status: 422, data: { message: 'Leistungsart konnte nicht hinzugefügt werden.' } } }
        const post = vi.fn().mockRejectedValue(failure)
        const http = { get: vi.fn(), post, put: vi.fn(), delete: vi.fn() }
        vi.stubGlobal('axios', http)
        const replace = vi.fn().mockResolvedValue(undefined)
        const wrapper = mountNeuOverview({
            area: { id: 10, name: 'Unterstufe', grading_part_groups: [] },
            gradingParts: [],
            entries: [entryFixture({ id: 105, name: 'Projektpräsentation', teaching_entry_grading_part_id: null })],
        }, replace, http, 'Berechnung')
        const vm = wrapper.vm as any
        const errorSpy = vi.spyOn(vm, 'notifyError')
        const notificationStore = useNotificationStore()

        try {
            await vm.addDirectGradingEntry(vm.entries[0])
            expect(errorSpy).toHaveBeenCalledTimes(1)
            expect(vm.isAddingDirectGrading).toBe(false)
            await vm.$nextTick()

            expect(errorSpy).toHaveBeenCalledWith(failure)
            expect(notificationStore.show).toBe(true)
            expect(notificationStore.type).toBe('error')
            expect(notificationStore.status).toBe(422)
            expect(notificationStore.message).toBe('Leistungsart konnte nicht hinzugefügt werden.')

            expect(post).toHaveBeenCalledTimes(1)
            expect(http.get).not.toHaveBeenCalled()
            expect(http.put).not.toHaveBeenCalled()
            expect(http.delete).not.toHaveBeenCalled()

            expect(vm.gradingParts).toHaveLength(0)
            expect(vm.entries[0].teaching_entry_grading_part_id).toBeNull()
            expect(vm.unassignedCalculationEntries.map((entry: any) => entry.name)).toEqual(['Projektpräsentation'])
            expect(vm.areas[0].exclude_unassigned_from_grade).toBeUndefined()

            // Entry outside active area or non-Benotung is refused before any request.
            await vm.addDirectGradingEntry(entryFixture({ id: 999, teaching_entry_area_id: 11 }))
            await vm.addDirectGradingEntry(entryFixture({ id: 998, category: 'Verhalten' }))
            expect(post).toHaveBeenCalledTimes(1)
        } finally {
            errorSpy.mockRestore()
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('integrates direct parts into existing calculationBlocks root weighting and adapts direct/mixed texts', async () => {
        setActivePinia(createPinia())
        const area = {
            id: 10, name: 'Unterstufe', exclude_unassigned_from_grade: true, grading_part_groups: [],
            grading_level_weights: [{ part_id: 31, weight: 2 }, { part_id: 32, weight: 1 }],
        }
        const gradingParts = [
            directPartFixture({ id: 31, name: 'Kurztest' }),
            directPartFixture({ id: 32, name: 'Mitarbeit' }),
        ]
        const entries = [
            entryFixture({ id: 101, name: 'Kurztest', teaching_entry_grading_part_id: 31 }),
            entryFixture({ id: 102, name: 'Mitarbeit', teaching_entry_grading_part_id: 32 }),
        ]
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({
            data: { data: { ...area, grading_level_weights: payload.grading_level_weights } },
        }))
        const http = { get: vi.fn(), post: vi.fn(), put, delete: vi.fn() }
        vi.stubGlobal('axios', http)
        const replace = vi.fn().mockResolvedValue(undefined)
        const wrapper = mountNeuOverview({ area, gradingParts, entries }, replace, http, 'Berechnung')

        try {
            const vm = wrapper.vm as any
            expect(vm.neuOverallSummary.message).toBe('Diese Leistungsarten zählen direkt in die Gesamtnote ein.')
            expect(vm.neuOverallSummary.contributors).toEqual([
                { key: 'ungrouped-31', name: 'Kurztest', weightLabel: 'Gewicht 2' },
                { key: 'ungrouped-32', name: 'Mitarbeit', weightLabel: 'Gewicht 1' },
            ])

            // Outer weights open via the Semesternote weight button in Berechnung and save via existing PUT.
            await legacySemesternote(wrapper).find('button.grading-block-weight').trigger('click')
            expect(vm.gradingWeightDialogOpen).toBe(true)
            expect(wrapper.get('#grading-weight-dialog-title').text()).toBe('Gewichtung der äußeren Ebene')
            expect(vm.gradingGroupWeightRows.map((row: any) => row.part_id)).toEqual([31, 32])

            vm.gradingGroupWeightRows[0].weight = '3'
            await vm.$nextTick()
            await buttonWithText(wrapper.get('[aria-labelledby="grading-weight-dialog-title"]'), 'Speichern').trigger('click')
            await vi.waitFor(() => expect(vm.gradingWeightDialogOpen).toBe(false))

            expect(put).toHaveBeenCalledTimes(1)
            expect(put).toHaveBeenCalledWith('/api/admin/teaching/entry_areas/10', {
                name: 'Unterstufe',
                grading_level_weights: [{ part_id: 31, weight: 3 }, { part_id: 32, weight: 1 }],
            })
            expect(http.post).not.toHaveBeenCalled()

            // Without explicit weights yet, computed mixed/direct summary texts stay intact.
            await wrapper.setData({
                areas: [{ ...area, grading_part_groups: [{ id: 'g-1', name: 'Prüfungen', parent_group_id: null, part_ids: [] }], grading_level_weights: null }],
                gradingParts: [...gradingParts, { id: 20, teaching_entry_area_id: 10, name: 'Gruppenteil', weight: 1 }],
            })
            expect(vm.neuOverallSummary.message).toBe('Lege fest, wie stark Leistungsarten und Gruppennoten zählen.')
            expect(vm.neuOverallSummary.actionLabel).toBe('Gewichtung festlegen')

            await wrapper.setData({
                gradingParts: [gradingParts[0]],
                entries: [entries[0]],
                areas: [{ ...area, grading_part_groups: [], grading_level_weights: null }],
            })
            expect(vm.neuOverallSummary.message).toBe('Aus dieser Leistungsart entsteht die Gesamtnote.')

            // Berechnung neu never surfaces those legacy summaries or weight buttons.
            await wrapper.setData({ activeCategory: 'Berechnung neu' })
            expect(wrapper.find('.grading-overview-header button').exists()).toBe(false)
            expect(vm.neuOverallContributors).toEqual([])
            expect(put).toHaveBeenCalledTimes(1)
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('filters only the direct part root weight locally on confirmed delete and nulls only when filter is empty', async () => {
        setActivePinia(createPinia())
        const area = {
            id: 10,
            name: 'Unterstufe',
            exclude_unassigned_from_grade: true,
            grading_part_groups: [],
            grading_level_weights: [{ part_id: 20, weight: 2 }, { part_id: 50, weight: 1 }, { part_id: 51, weight: 4 }],
        }
        const gradingParts = [
            { id: 20, teaching_entry_area_id: 10, name: 'Schularbeiten', weight: 1 },
            directPartFixture({ id: 50, name: 'Projektpräsentation' }),
            directPartFixture({ id: 51, name: 'Referat' }),
        ]
        const entries = [
            entryFixture({ id: 101, name: 'Schularbeit', teaching_entry_grading_part_id: 20 }),
            entryFixture({ id: 105, name: 'Projektpräsentation', teaching_entry_grading_part_id: 50 }),
            entryFixture({ id: 106, name: 'Referat', teaching_entry_grading_part_id: 51 }),
        ]
        const remove = vi.fn().mockResolvedValue({ status: 204 })
        const http = { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: remove }
        vi.stubGlobal('axios', http)
        const replace = vi.fn().mockResolvedValue(undefined)
        const wrapper = mountNeuOverview({ area, gradingParts, entries }, replace, http, 'Berechnung')

        try {
            const vm = wrapper.vm as any
            await legacyPartCardById(wrapper, 50)
                .get('[title="Benotungsteil löschen"]').trigger('click')
            expect(vm.gradingPartDeleteDialogOpen).toBe(true)
            expect(remove).not.toHaveBeenCalled()
            await buttonWithText(openDialog(wrapper), 'Löschen').trigger('click')
            await vi.waitFor(() => expect(vm.gradingPartDeleteDialogOpen).toBe(false))

            expect(remove).toHaveBeenCalledTimes(1)
            expect(remove).toHaveBeenCalledWith('/api/admin/teaching/entry_grading_parts/50')
            expect(vm.areas[0].grading_level_weights).toEqual([{ part_id: 20, weight: 2 }, { part_id: 51, weight: 4 }])
            expect(vm.unassignedCalculationEntries.map((entry: any) => entry.id)).toContain(105)

            // Remove non-direct part 20: legacy behavior nulls complete root weights unchanged.
            await legacyPartCardById(wrapper, 20)
                .get('[title="Benotungsteil löschen"]').trigger('click')
            await buttonWithText(openDialog(wrapper), 'Löschen').trigger('click')
            await vi.waitFor(() => expect(vm.gradingPartDeleteDialogOpen).toBe(false))
            expect(vm.areas[0].grading_level_weights).toBeNull()

            // Restore only direct weight for part 51, then delete it -> filtered list empty -> null.
            vm.areas[0].grading_level_weights = [{ part_id: 51, weight: 4 }]
            await vm.$nextTick()
            await legacyPartCardById(wrapper, 51)
                .get('[title="Benotungsteil löschen"]').trigger('click')
            await buttonWithText(openDialog(wrapper), 'Löschen').trigger('click')
            await vi.waitFor(() => expect(vm.gradingPartDeleteDialogOpen).toBe(false))

            expect(vm.areas[0].grading_level_weights).toBeNull()
            expect(remove).toHaveBeenCalledTimes(3)
            expect(http.post).not.toHaveBeenCalled()
            expect(http.put).not.toHaveBeenCalled()
            expect(http.get).not.toHaveBeenCalled()
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    const assignmentCardByName = (wrapper: any, name: string) => {
        const card = wrapper.findAll('.calculation-entry-selection-card')
            .find((candidate: any) => candidate.get('.calculation-entry-name').text() === name)
        expect(card, `Expected assignment card "${name}"`).toBeTruthy()
        return card
    }
    const assignmentCardNames = (wrapper: any) =>
        wrapper.findAll('.calculation-entry-selection-card .calculation-entry-name').map((node: any) => node.text())

    const openClassicAssignment = async (wrapper: any, partId: number) => {
        await legacyPartCardById(wrapper, partId).get('[aria-label="Zuordnung"]').trigger('click')
        expect((wrapper.vm as any).assignGradingPartId).toBe(partId)
    }

    function mountClassicAssignment({ areas, gradingParts, entries }: any, replace: ReturnType<typeof vi.fn>, http: any) {
        vi.stubGlobal('axios', http)
        return shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({
                areas,
                gradingParts: gradingParts.map((part: any) => ({ ...part })),
                entries: entries.map((entry: any) => ({ ...entry })),
                activeAreaId: 10,
                activeCategory: 'Berechnung',
            }),
            ...overviewMountOptions(replace, 'Berechnung'),
        })
    }

    function mockAssignmentHttp(entries: any[], gradingParts: any[] = []) {
        const post = vi.fn().mockImplementation((url: string, payload: any) => {
            const partId = Number(url.match(/entry_grading_parts\/(\d+)\/entries/)?.[1])
            const found = entries.find((entry) => entry.id === payload.teaching_entry_definition_id)
            return Promise.resolve({ data: { data: { ...found, teaching_entry_grading_part_id: partId } } })
        })
        const put = vi.fn().mockImplementation((url: string, payload: any) => {
            const partId = Number(url.match(/entry_grading_parts\/(\d+)/)?.[1])
            const existing = gradingParts.find((part) => part.id === partId) ?? {}
            return Promise.resolve({ data: { data: { teaching_entry_area_id: 10, weight: 1, ...existing, ...payload } } })
        })
        return { get: vi.fn(), post, put, delete: vi.fn().mockResolvedValue({}) }
    }

    it('opens classic card assignment in Berechnung and returns on cancel and explicit save', async () => {
        setActivePinia(createPinia())
        const fixture = overviewActionFixture()
        const entries = fixture.entries.map((entry: any) => ({ ...entry }))
        const http = mockAssignmentHttp(entries, fixture.gradingParts)
        const replace = vi.fn().mockResolvedValue(undefined)
        const wrapper = mountClassicAssignment({ ...fixture, entries }, replace, http)

        try {
            const vm = wrapper.vm as any

            // Classic Zuordnung opens the shared card panel in Berechnung and hides the overview surfaces.
            await openClassicAssignment(wrapper, 21)
            expect(vm.assignGradingPartId).toBe(21)
            expect(vm.activeCategory).toBe('Berechnung')
            expect(vm.selectedGradingEntryIds).toEqual([103])
            expect(wrapper.find('.grading-overview').exists()).toBe(false)
            expect(wrapper.find('[aria-label="Semester-Einstellungen"]').exists()).toBe(false)
            expect(wrapper.find('[aria-label="Semesternote"]').exists()).toBe(false)
            expect(wrapper.find('[aria-label="Simulation"]').exists()).toBe(false)
            expect(wrapper.find('[role="tab"]').exists()).toBe(false)
            expect(wrapper.text()).toContain('Zuordnung: Mitarbeit')
            expect(wrapper.text()).not.toContain('Verhaltensnotiz')
            expect(http.get).not.toHaveBeenCalled()

            expect(wrapper.find('[aria-label="Zulässige Eintragstypen"]').exists()).toBe(true)
            expect(wrapper.get('.calculation-entry-selection-grid').exists()).toBe(true)
            expect(wrapper.findAll('.calculation-entry-selection-card')).toHaveLength(5)
            expect(wrapper.text()).toContain('Wählen Sie alle Einträge aus')
            expect(assignmentCardNames(wrapper)).toEqual([
                'Kurztest', 'Praktischer Auftrag', 'Mündliche Mitarbeit', 'Schularbeit', 'Projektpräsentation',
            ])

            for (const card of wrapper.findAll('.calculation-entry-selection-card')) {
                expect(card.element.tagName).toBe('BUTTON')
                expect(card.attributes('type')).toBe('button')
                expect(card.attributes('disabled')).toBeUndefined()
            }
            expect(assignmentCardByName(wrapper, 'Mündliche Mitarbeit').attributes('aria-pressed')).toBe('true')
            expect(assignmentCardByName(wrapper, 'Projektpräsentation').attributes('aria-pressed')).toBe('false')
            expect(assignmentCardByName(wrapper, 'Kurztest').get('.calculation-entry-current-assignment').text()).toBe('Aktuell: Leistungsfeststellungen')
            expect(assignmentCardByName(wrapper, 'Projektpräsentation').find('.calculation-entry-current-assignment').exists()).toBe(false)

            await assignmentCardByName(wrapper, 'Projektpräsentation').trigger('click')
            expect(vm.selectedGradingEntryIds).toEqual([103, 105])
            expect(assignmentCardByName(wrapper, 'Projektpräsentation').attributes('aria-pressed')).toBe('true')
            expect(vm.hasGradingEntryAssignmentChanges).toBe(true)

            // Cancel returns to Berechnung without any HTTP mutation.
            await buttonWithText(wrapper, 'Abbrechen').trigger('click')
            expect(vm.assignGradingPartId).toBeNull()
            expect(vm.selectedGradingEntryIds).toEqual([])
            expect(vm.activeCategory).toBe('Berechnung')
            expect(wrapper.find('[aria-label="Semesternote"]').exists()).toBe(true)
            expect(http.post).not.toHaveBeenCalled()
            expect(http.put).not.toHaveBeenCalled()
            expect(http.delete).not.toHaveBeenCalled()

            // Top-level ungrouped part Zuordnung works too; explicit Save posts only the change and returns to tab.
            await openClassicAssignment(wrapper, 23)
            expect(assignmentCardByName(wrapper, 'Schularbeit').attributes('aria-pressed')).toBe('true')
            await assignmentCardByName(wrapper, 'Projektpräsentation').trigger('click')
            await buttonWithText(wrapper, 'Zuordnung speichern').trigger('click')
            await vi.waitFor(() => expect(vm.assignGradingPartId).toBeNull())

            expect(http.post).toHaveBeenCalledTimes(1)
            expect(http.post).toHaveBeenCalledWith('/api/admin/teaching/entry_grading_parts/23/entries', { teaching_entry_definition_id: 105 })
            expect(http.put).not.toHaveBeenCalled()
            expect(http.delete).not.toHaveBeenCalled()
            expect(vm.activeCategory).toBe('Berechnung')
            expect(legacyPartCardById(wrapper, 23).text()).toContain('Projektpräsentation')
            expect(replace).not.toHaveBeenCalled()
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('updates classic assignment cards on click without premature save requests', async () => {
        setActivePinia(createPinia())
        const fixture = overviewActionFixture()
        const entries = fixture.entries.map((entry) => ({ ...entry }))
        const http = mockAssignmentHttp(entries, fixture.gradingParts)
        const replace = vi.fn().mockResolvedValue(undefined)
        const wrapper = mountClassicAssignment({ ...fixture, entries }, replace, http)

        try {
            const vm = wrapper.vm as any
            await openClassicAssignment(wrapper, 21)

            const kurztest = assignmentCardByName(wrapper, 'Kurztest')
            await kurztest.trigger('click')
            expect(assignmentCardByName(wrapper, 'Kurztest').attributes('aria-pressed')).toBe('true')
            expect(vm.selectedGradingEntryIds).toContain(101)
            expect(vm.hasGradingEntryAssignmentChanges).toBe(true)
            expect(buttonWithText(wrapper, 'Zuordnung speichern').attributes('disabled')).toBeUndefined()
            expect(http.post).not.toHaveBeenCalled()
            expect(http.delete).not.toHaveBeenCalled()
            expect(http.put).not.toHaveBeenCalled()

            await assignmentCardByName(wrapper, 'Mündliche Mitarbeit').trigger('click')
            expect(assignmentCardByName(wrapper, 'Mündliche Mitarbeit').attributes('aria-pressed')).toBe('false')
            expect(vm.selectedGradingEntryIds).not.toContain(103)
            expect(http.post).not.toHaveBeenCalled()
            expect(http.delete).not.toHaveBeenCalled()

            await buttonWithText(wrapper, 'Zuordnung speichern').trigger('click')
            await vi.waitFor(() => expect(vm.assignGradingPartId).toBeNull())

            expect(http.delete).toHaveBeenCalledTimes(2)
            expect(http.delete).toHaveBeenCalledWith('/api/admin/teaching/entry_grading_parts/20/entries/101')
            expect(http.delete).toHaveBeenCalledWith('/api/admin/teaching/entry_grading_parts/21/entries/103')
            expect(http.post).toHaveBeenCalledTimes(1)
            expect(http.post).toHaveBeenCalledWith('/api/admin/teaching/entry_grading_parts/21/entries', { teaching_entry_definition_id: 101 })
            expect(http.put).not.toHaveBeenCalled()
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('enforces saved points type setting on classic cards and saves cross-part point moves without PUT when unchanged', async () => {
        setActivePinia(createPinia())
        const gradingParts = [
            { id: 20, teaching_entry_area_id: 10, name: 'Schriftlich', points_assessment_mode: 'individual', allowed_entry_types: 'all', weight: 1 },
            { id: 21, teaching_entry_area_id: 10, name: 'Reine Punkte', points_assessment_mode: 'individual', allowed_entry_types: 'points', weight: 1 },
            { id: 23, teaching_entry_area_id: 10, name: 'Projekte', points_assessment_mode: 'individual', allowed_entry_types: 'all', weight: 1 },
        ]
        const entries = [
            entryFixture({ id: 101, name: 'Punkte gespeichert', properties_mode: 'points', fixed_properties: [], teaching_entry_grading_part_id: 20 }),
            entryFixture({ id: 102, name: 'Plus offen', properties_mode: 'plus_minus', fixed_properties: [], teaching_entry_grading_part_id: null }),
            entryFixture({ id: 103, name: 'Noten offen', properties_mode: 'fixed', fixed_properties: ['1', '2', '3', '4', '5'], teaching_entry_grading_part_id: null }),
            entryFixture({ id: 104, name: 'Punkte in Projekte', properties_mode: 'points', fixed_properties: [], teaching_entry_grading_part_id: 23 }),
            entryFixture({ id: 105, name: 'Punkte offen', properties_mode: 'points', fixed_properties: [], teaching_entry_grading_part_id: null }),
        ]
        const http = mockAssignmentHttp(entries, gradingParts)
        const replace = vi.fn().mockResolvedValue(undefined)
        const wrapper = mountClassicAssignment({
            areas: [{ id: 10, name: 'Unterstufe', grading_part_groups: [] }], gradingParts, entries,
        }, replace, http)

        try {
            const vm = wrapper.vm as any
            await openClassicAssignment(wrapper, 21)

            expect(vm.assignmentAllowedEntryTypes).toBe('points')
            expect(assignmentCardByName(wrapper, 'Punkte gespeichert').attributes('aria-pressed')).toBe('false')
            expect(assignmentCardByName(wrapper, 'Punkte gespeichert').text()).toContain('Aktuell: Schriftlich')
            expect(assignmentCardByName(wrapper, 'Plus offen').attributes('disabled')).toBeDefined()
            expect(assignmentCardByName(wrapper, 'Noten offen').attributes('disabled')).toBeDefined()
            expect(assignmentCardByName(wrapper, 'Punkte in Projekte').text()).toContain('Aktuell: Projekte')

            // Off-type programmatic toggles are refused by gradingPartAllowsEntry; valid point moves are drafted.
            vm.toggleGradingEntrySelection(vm.entries.find((entry: any) => entry.id === 102))
            expect(vm.selectedGradingEntryIds).toEqual([])
            await assignmentCardByName(wrapper, 'Punkte in Projekte').trigger('click')
            await assignmentCardByName(wrapper, 'Punkte offen').trigger('click')
            await buttonWithText(wrapper, 'Zuordnung speichern').trigger('click')
            await vi.waitFor(() => expect(vm.assignGradingPartId).toBeNull())

            expect(http.delete).toHaveBeenCalledTimes(1)
            expect(http.delete).toHaveBeenCalledWith('/api/admin/teaching/entry_grading_parts/23/entries/104')
            expect(http.post).toHaveBeenCalledTimes(2)
            expect(http.post).toHaveBeenCalledWith('/api/admin/teaching/entry_grading_parts/21/entries', { teaching_entry_definition_id: 104 })
            expect(http.post).toHaveBeenCalledWith('/api/admin/teaching/entry_grading_parts/21/entries', { teaching_entry_definition_id: 105 })
            expect(http.put).not.toHaveBeenCalled()
            expect(vm.gradingParts.find((part: any) => part.id === 21).allowed_entry_types).toBe('points')
            expect(legacyPartCardById(wrapper, 21).text()).toContain('Punkte offen')
            expect(legacyPartCardById(wrapper, 21).text()).toContain('Punkte in Projekte')
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('filters classic assignment by chosen type groups and persists a changed type setting via PUT', async () => {
        setActivePinia(createPinia())
        const gradingParts = [
            { id: 20, teaching_entry_area_id: 10, name: 'Bestand', points_assessment_mode: 'individual', allowed_entry_types: 'all', weight: 1 },
            { id: 22, teaching_entry_area_id: 10, name: 'Leere Gruppe', points_assessment_mode: 'individual', allowed_entry_types: 'all', weight: 1 },
        ]
        const entries = [
            entryFixture({ id: 101, name: 'Plus offen', properties_mode: 'plus_minus', fixed_properties: [], teaching_entry_grading_part_id: null }),
            entryFixture({ id: 102, name: 'Punkte offen', properties_mode: 'points', fixed_properties: [], teaching_entry_grading_part_id: null }),
            entryFixture({ id: 103, name: 'Noten offen', properties_mode: 'fixed', fixed_properties: ['1', '2', '3', '4', '5'], teaching_entry_grading_part_id: null }),
            entryFixture({ id: 104, name: 'Plus aus Bestand', properties_mode: 'plus_minus', fixed_properties: [], teaching_entry_grading_part_id: 20 }),
            entryFixture({ id: 105, name: 'Punkte aus Bestand', properties_mode: 'points', fixed_properties: [], teaching_entry_grading_part_id: 20 }),
            entryFixture({ id: 106, name: 'Verhaltenspunkt', category: 'Verhalten', properties_mode: 'points', teaching_entry_grading_part_id: null }),
            entryFixture({ id: 107, name: 'Fremder Bereich', teaching_entry_area_id: 99, properties_mode: 'points', teaching_entry_grading_part_id: null }),
        ]
        const http = mockAssignmentHttp(entries, gradingParts)
        const replace = vi.fn().mockResolvedValue(undefined)
        const wrapper = mountClassicAssignment({
            areas: [{ id: 10, name: 'Unterstufe', grading_part_groups: [] }], gradingParts, entries,
        }, replace, http)

        try {
            const vm = wrapper.vm as any
            await openClassicAssignment(wrapper, 22)

            expect(assignmentCardNames(wrapper)).toEqual(['Plus offen', 'Punkte offen', 'Noten offen', 'Plus aus Bestand', 'Punkte aus Bestand'])
            expect(assignmentCardByName(wrapper, 'Plus aus Bestand').text()).toContain('Aktuell: Bestand')

            // Narrowing the type selector disables non-matching cards immediately and persists on save.
            vm.assignmentEntryTypeGroups = ['points']
            await vm.$nextTick()
            expect(vm.assignmentAllowedEntryTypes).toBe('points')
            expect(assignmentCardByName(wrapper, 'Noten offen').attributes('disabled')).toBeDefined()
            expect(assignmentCardByName(wrapper, 'Plus offen').attributes('disabled')).toBeDefined()
            expect(assignmentCardByName(wrapper, 'Punkte offen').attributes('disabled')).toBeUndefined()

            await assignmentCardByName(wrapper, 'Punkte offen').trigger('click')
            await assignmentCardByName(wrapper, 'Punkte aus Bestand').trigger('click')
            expect(vm.selectedGradingEntryIds).toEqual([102, 105])

            await buttonWithText(wrapper, 'Zuordnung speichern').trigger('click')
            await vi.waitFor(() => expect(vm.assignGradingPartId).toBeNull())

            expect(http.post).toHaveBeenCalledTimes(2)
            expect(http.post).toHaveBeenCalledWith('/api/admin/teaching/entry_grading_parts/22/entries', { teaching_entry_definition_id: 102 })
            expect(http.post).toHaveBeenCalledWith('/api/admin/teaching/entry_grading_parts/22/entries', { teaching_entry_definition_id: 105 })
            expect(http.delete).toHaveBeenCalledTimes(1)
            expect(http.delete).toHaveBeenCalledWith('/api/admin/teaching/entry_grading_parts/20/entries/105')
            expect(http.put).toHaveBeenCalledTimes(1)
            expect(http.put).toHaveBeenCalledWith('/api/admin/teaching/entry_grading_parts/22', { name: 'Leere Gruppe', allowed_entry_types: 'points' })
            expect(vm.gradingParts.find((part: any) => part.id === 22).allowed_entry_types).toBe('points')
            expect(legacyPartCardById(wrapper, 22).text()).toContain('Punkte aus Bestand')
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('drafts deselections and cross-part additions in classic assignment without HTTP until explicit save', async () => {
        setActivePinia(createPinia())
        const gradingParts = [
            { id: 20, teaching_entry_area_id: 10, name: 'Gemischt', points_assessment_mode: 'individual', allowed_entry_types: 'all', weight: 1 },
            { id: 21, teaching_entry_area_id: 10, name: 'Anderer Teil', points_assessment_mode: 'individual', allowed_entry_types: 'all', weight: 1 },
        ]
        const entries = [
            entryFixture({ id: 101, name: 'Punkte Bestand', properties_mode: 'points', fixed_properties: [], teaching_entry_grading_part_id: 20 }),
            entryFixture({ id: 102, name: 'Noten Bestand', properties_mode: 'fixed', fixed_properties: ['1', '2', '3'], teaching_entry_grading_part_id: 20 }),
            entryFixture({ id: 103, name: 'Punkte offen', properties_mode: 'points', fixed_properties: [], teaching_entry_grading_part_id: null }),
            entryFixture({ id: 104, name: 'Punkte fremd zugeordnet', properties_mode: 'points', fixed_properties: [], teaching_entry_grading_part_id: 21 }),
        ]
        const http = mockAssignmentHttp(entries, gradingParts)
        const replace = vi.fn().mockResolvedValue(undefined)
        const wrapper = mountClassicAssignment({
            areas: [{ id: 10, name: 'Unterstufe', grading_part_groups: [] }], gradingParts, entries,
        }, replace, http)

        try {
            const vm = wrapper.vm as any
            await openClassicAssignment(wrapper, 20)

            expect(assignmentCardNames(wrapper)).toEqual([
                'Punkte Bestand', 'Noten Bestand', 'Punkte offen', 'Punkte fremd zugeordnet',
            ])
            expect(assignmentCardByName(wrapper, 'Punkte Bestand').attributes('aria-pressed')).toBe('true')
            expect(assignmentCardByName(wrapper, 'Noten Bestand').attributes('aria-pressed')).toBe('true')
            expect(assignmentCardByName(wrapper, 'Punkte fremd zugeordnet').text()).toContain('Aktuell: Anderer Teil')

            // Deselecting and adding only changes the draft until save.
            await assignmentCardByName(wrapper, 'Noten Bestand').trigger('click')
            await assignmentCardByName(wrapper, 'Punkte offen').trigger('click')
            expect(vm.selectedGradingEntryIds).toEqual([101, 103])
            expect(http.delete).not.toHaveBeenCalled()
            expect(http.post).not.toHaveBeenCalled()

            await buttonWithText(wrapper, 'Zuordnung speichern').trigger('click')
            await vi.waitFor(() => expect(vm.assignGradingPartId).toBeNull())

            expect(http.delete).toHaveBeenCalledTimes(1)
            expect(http.delete).toHaveBeenCalledWith('/api/admin/teaching/entry_grading_parts/20/entries/102')
            expect(http.post).toHaveBeenCalledTimes(1)
            expect(http.post).toHaveBeenCalledWith('/api/admin/teaching/entry_grading_parts/20/entries', { teaching_entry_definition_id: 103 })
            expect(http.put).not.toHaveBeenCalled()
            expect(vm.entries.find((entry: any) => entry.id === 102).teaching_entry_grading_part_id).toBeNull()
            expect(vm.entries.find((entry: any) => entry.id === 101).teaching_entry_grading_part_id).toBe(20)
            expect(vm.entries.find((entry: any) => entry.id === 103).teaching_entry_grading_part_id).toBe(20)
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('enforces pts_notes type filter on classic cards and rejects manipulated off-type saves without HTTP', async () => {
        setActivePinia(createPinia())
        const gradingParts = [
            { id: 20, teaching_entry_area_id: 10, name: 'Punkte oder Noten', points_assessment_mode: 'grade_each', allowed_entry_types: 'pts_notes', weight: 1 },
        ]
        const entries = [
            entryFixture({ id: 101, name: 'Punkte A', properties_mode: 'points', fixed_properties: [], teaching_entry_grading_part_id: null }),
            entryFixture({ id: 102, name: 'Noten A', properties_mode: 'fixed', fixed_properties: ['1', '2', '3'], teaching_entry_grading_part_id: null }),
            entryFixture({ id: 103, name: 'Punkte B', properties_mode: 'points', fixed_properties: [], teaching_entry_grading_part_id: null }),
            entryFixture({ id: 104, name: 'Plus offen', properties_mode: 'plus_minus', fixed_properties: [], teaching_entry_grading_part_id: null }),
        ]
        const http = mockAssignmentHttp(entries, gradingParts)
        const replace = vi.fn().mockResolvedValue(undefined)
        const wrapper = mountClassicAssignment({
            areas: [{ id: 10, name: 'Unterstufe', grading_part_groups: [] }], gradingParts, entries,
        }, replace, http)

        try {
            const vm = wrapper.vm as any
            const notifyError = vi.spyOn(vm, 'notifyError').mockImplementation(() => {})

            await openClassicAssignment(wrapper, 20)

            // pts_notes keeps points and grades selectable while Plus/Minus stays disabled.
            expect(vm.assignmentEntryTypeGroups).toEqual(['points', 'grades'])
            expect(assignmentCardByName(wrapper, 'Punkte A').attributes('disabled')).toBeUndefined()
            expect(assignmentCardByName(wrapper, 'Noten A').attributes('disabled')).toBeUndefined()
            expect(assignmentCardByName(wrapper, 'Plus offen').attributes('disabled')).toBeDefined()
            vm.toggleGradingEntrySelection(vm.entries.find((entry: any) => entry.id === 104))
            expect(vm.selectedGradingEntryIds).toEqual([])

            // Manipulated off-type draft is rejected before any HTTP and leaves state untouched.
            vm.selectedGradingEntryIds = [101, 104]
            await vm.$nextTick()
            await buttonWithText(wrapper, 'Zuordnung speichern').trigger('click')
            expect(notifyError).toHaveBeenCalledTimes(1)
            expect(http.post).not.toHaveBeenCalled()
            expect(http.delete).not.toHaveBeenCalled()
            expect(http.put).not.toHaveBeenCalled()
            expect(vm.assignGradingPartId).toBe(20)
            expect(vm.selectedGradingEntryIds).toEqual([101, 104])

            // Valid points selection saves via POST only and never changes the stored type setting.
            await buttonWithText(wrapper, 'Abbrechen').trigger('click')
            expect(vm.assignGradingPartId).toBeNull()
            await openClassicAssignment(wrapper, 20)
            await assignmentCardByName(wrapper, 'Punkte A').trigger('click')
            await assignmentCardByName(wrapper, 'Punkte B').trigger('click')
            expect(vm.selectedGradingEntryIds).toEqual([101, 103])
            await buttonWithText(wrapper, 'Zuordnung speichern').trigger('click')
            await vi.waitFor(() => expect(vm.assignGradingPartId).toBeNull())

            expect(http.post).toHaveBeenCalledTimes(2)
            expect(http.post).toHaveBeenCalledWith('/api/admin/teaching/entry_grading_parts/20/entries', { teaching_entry_definition_id: 101 })
            expect(http.post).toHaveBeenCalledWith('/api/admin/teaching/entry_grading_parts/20/entries', { teaching_entry_definition_id: 103 })
            expect(http.delete).not.toHaveBeenCalled()
            expect(http.put).not.toHaveBeenCalled()
            expect(vm.gradingParts[0].allowed_entry_types).toBe('pts_notes')
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('handles stored entries outside the saved type setting via explicit type widening in classic assignment', async () => {
        setActivePinia(createPinia())
        const gradingParts = [
            { id: 20, teaching_entry_area_id: 10, name: 'Punktepflicht', points_assessment_mode: 'individual', allowed_entry_types: 'points', weight: 1 },
        ]
        const entries = [
            entryFixture({ id: 101, name: 'Alter Noteneintrag', properties_mode: 'fixed', fixed_properties: ['1', '2', '3'], teaching_entry_grading_part_id: 20 }),
            entryFixture({ id: 102, name: 'Neuer Punkteeintrag', properties_mode: 'points', fixed_properties: [], teaching_entry_grading_part_id: null }),
        ]
        const http = mockAssignmentHttp(entries, gradingParts)
        const replace = vi.fn().mockResolvedValue(undefined)
        const wrapper = mountClassicAssignment({
            areas: [{ id: 10, name: 'Unterstufe', grading_part_groups: [] }], gradingParts, entries,
        }, replace, http)

        try {
            const vm = wrapper.vm as any
            const notifyError = vi.spyOn(vm, 'notifyError').mockImplementation(() => {})
            await openClassicAssignment(wrapper, 20)

            // Stored off-type entry remains visible and preselected, but locked while its type group is off.
            expect(assignmentCardByName(wrapper, 'Alter Noteneintrag').attributes('aria-pressed')).toBe('true')
            expect(assignmentCardByName(wrapper, 'Alter Noteneintrag').attributes('disabled')).toBeDefined()

            await vm.saveGradingEntryAssignments()
            expect(notifyError).toHaveBeenCalledTimes(1)
            expect(http.put).not.toHaveBeenCalled()
            expect(http.delete).not.toHaveBeenCalled()

            // Widening the allowed type groups unlocks deselection and persists type setting + removal together.
            vm.assignmentEntryTypeGroups = ['points', 'grades']
            await vm.$nextTick()
            expect(vm.assignmentAllowedEntryTypes).toBe('pts_notes')
            await assignmentCardByName(wrapper, 'Alter Noteneintrag').trigger('click')
            expect(vm.selectedGradingEntryIds).toEqual([])
            await buttonWithText(wrapper, 'Zuordnung speichern').trigger('click')
            await vi.waitFor(() => expect(vm.assignGradingPartId).toBeNull())

            expect(http.delete).toHaveBeenCalledTimes(1)
            expect(http.delete).toHaveBeenCalledWith('/api/admin/teaching/entry_grading_parts/20/entries/101')
            expect(http.put).toHaveBeenCalledTimes(1)
            expect(http.put).toHaveBeenCalledWith('/api/admin/teaching/entry_grading_parts/20', { name: 'Punktepflicht', allowed_entry_types: 'pts_notes' })
            expect(http.post).not.toHaveBeenCalled()
            expect(vm.gradingParts[0].allowed_entry_types).toBe('pts_notes')
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('blocks manipulated or type-incompatible classic assignment drafts before any DELETE, POST or PUT', async () => {
        setActivePinia(createPinia())
        const gradingParts = [
            { id: 20, teaching_entry_area_id: 10, name: 'Punktebestand', points_assessment_mode: 'individual', allowed_entry_types: 'all', weight: 1 },
            { id: 22, teaching_entry_area_id: 10, name: 'Leer', points_assessment_mode: 'individual', allowed_entry_types: 'all', weight: 1 },
        ]
        const entries = [
            entryFixture({ id: 101, name: 'Punkte Bestand', properties_mode: 'points', fixed_properties: [], teaching_entry_grading_part_id: 20 }),
            entryFixture({ id: 102, name: 'Punkte offen', properties_mode: 'points', fixed_properties: [], teaching_entry_grading_part_id: null }),
            entryFixture({ id: 103, name: 'Plus offen', properties_mode: 'plus_minus', fixed_properties: [], teaching_entry_grading_part_id: null }),
            entryFixture({ id: 106, name: 'Fremder Bereich', teaching_entry_area_id: 99, properties_mode: 'points', teaching_entry_grading_part_id: null }),
        ]
        const http = mockAssignmentHttp(entries, gradingParts)
        const replace = vi.fn().mockResolvedValue(undefined)
        const wrapper = mountClassicAssignment({
            areas: [{ id: 10, name: 'Unterstufe', grading_part_groups: [] }], gradingParts, entries,
        }, replace, http)

        try {
            const vm = wrapper.vm as any
            const notifyError = vi.spyOn(vm, 'notifyError').mockImplementation(() => {})

            // Off-group draft entry is rejected by classic save before any DELETE or POST.
            await openClassicAssignment(wrapper, 20)
            vm.assignmentEntryTypeGroups = ['points']
            vm.selectedGradingEntryIds = [103]
            await vm.$nextTick()
            await buttonWithText(wrapper, 'Zuordnung speichern').trigger('click')

            expect(notifyError).toHaveBeenCalledTimes(1)
            expect(http.delete).not.toHaveBeenCalled()
            expect(http.post).not.toHaveBeenCalled()
            expect(http.put).not.toHaveBeenCalled()
            expect(vm.assignGradingPartId).toBe(20)
            expect(vm.entries.find((entry: any) => entry.id === 101).teaching_entry_grading_part_id).toBe(20)

            // Inconsistent draft selection for a narrowed two-group filter is rejected as well.
            await buttonWithText(wrapper, 'Abbrechen').trigger('click')
            await openClassicAssignment(wrapper, 22)
            vm.assignmentEntryTypeGroups = ['signs', 'grades']
            vm.selectedGradingEntryIds = [102]
            await vm.$nextTick()
            await vm.saveGradingEntryAssignments()

            expect(notifyError).toHaveBeenCalledTimes(2)
            expect(http.delete).not.toHaveBeenCalled()
            expect(http.post).not.toHaveBeenCalled()
            expect(http.put).not.toHaveBeenCalled()

            // Foreign-area IDs produce no assignment mutations on an empty part with unchanged type setting.
            vm.assignmentAllowedEntryTypes = 'all'
            vm.selectedGradingEntryIds = [106]
            await vm.saveGradingEntryAssignments()
            expect(http.delete).not.toHaveBeenCalled()
            expect(http.post).not.toHaveBeenCalled()
            expect(http.put).not.toHaveBeenCalled()
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('blocks off-LF-group additions in classic assignment on a saved points group without HTTP', async () => {
        setActivePinia(createPinia())
        const gradingParts = [
            { id: 20, teaching_entry_area_id: 10, name: 'Punkte Bestandsteil', points_assessment_mode: 'sum_percent', allowed_entry_types: 'all', weight: 1 },
            { id: 21, teaching_entry_area_id: 10, name: 'Leerer Teil in Punktegruppe', points_assessment_mode: 'individual', allowed_entry_types: 'all', weight: 1 },
            { id: 30, teaching_entry_area_id: 10, name: 'Fremder Notenteil', points_assessment_mode: 'grade_each', allowed_entry_types: 'all', weight: 1 },
        ]
        const entries = [
            entryFixture({ id: 101, name: 'Punkte gespeichert', properties_mode: 'points', fixed_properties: [], teaching_entry_grading_part_id: 20 }),
            entryFixture({ id: 102, name: 'Punkte offen', properties_mode: 'points', fixed_properties: [], teaching_entry_grading_part_id: null }),
            entryFixture({ id: 103, name: 'Noten fremd zugeordnet', properties_mode: 'grades', fixed_properties: ['1', '2', '3'], teaching_entry_grading_part_id: 30 }),
            entryFixture({ id: 104, name: 'Noten offen', properties_mode: 'grades', fixed_properties: ['1', '2', '3'], teaching_entry_grading_part_id: null }),
        ]
        const areas = [{ id: 10, name: 'Unterstufe', grading_part_groups: [{ id: 'g-points', name: 'Punktegruppe', parent_group_id: null, part_ids: [20, 21] }] }]
        const http = mockAssignmentHttp(entries, gradingParts)
        const replace = vi.fn().mockResolvedValue(undefined)
        const wrapper = mountClassicAssignment({ areas, gradingParts, entries }, replace, http)

        try {
            const vm = wrapper.vm as any
            const notifyError = vi.spyOn(vm, 'notifyError').mockImplementation(() => {})

            expect(vm.gradingParts.find((part: any) => part.id === 21)).not.toHaveProperty('grading_group_id')
            expect(vm.gradingGroups.find((group: any) => group.id === 'g-points').part_ids).toContain(21)

            // Manipulated draft moves grades into a saved points group: rejected before any HTTP, twice including type change.
            await openClassicAssignment(wrapper, 21)
            vm.selectedGradingEntryIds = [103, 104]
            await vm.$nextTick()
            await buttonWithText(wrapper, 'Zuordnung speichern').trigger('click')

            expect(notifyError).toHaveBeenCalledTimes(1)
            expect(notifyError.mock.calls[0][0].message).toContain('passen nicht zum LF-Typ der Gruppe. Es wurden keine Änderungen gespeichert.')
            expect(http.delete).not.toHaveBeenCalled()
            expect(http.post).not.toHaveBeenCalled()
            expect(http.put).not.toHaveBeenCalled()
            expect(vm.assignGradingPartId).toBe(21)
            expect(vm.entries.find((entry: any) => entry.id === 103).teaching_entry_grading_part_id).toBe(30)

            vm.assignmentAllowedEntryTypes = 'grades'
            vm.selectedGradingEntryIds = [104]
            await vm.$nextTick()
            await vm.saveGradingEntryAssignments()

            expect(notifyError).toHaveBeenCalledTimes(2)
            expect(notifyError.mock.calls[1][0].message).toContain('passen nicht zum LF-Typ der Gruppe. Es wurden keine Änderungen gespeichert.')
            expect(http.delete).not.toHaveBeenCalled()
            expect(http.post).not.toHaveBeenCalled()
            expect(http.put).not.toHaveBeenCalled()
            expect(vm.entries.find((entry: any) => entry.id === 104).teaching_entry_grading_part_id).toBeNull()

            // Matching point additions save cleanly via the existing POST endpoint.
            await buttonWithText(wrapper, 'Abbrechen').trigger('click')
            await openClassicAssignment(wrapper, 21)
            await assignmentCardByName(wrapper, 'Punkte offen').trigger('click')
            await buttonWithText(wrapper, 'Zuordnung speichern').trigger('click')
            await vi.waitFor(() => expect(vm.assignGradingPartId).toBeNull())

            expect(notifyError).toHaveBeenCalledTimes(2)
            expect(http.post).toHaveBeenCalledTimes(1)
            expect(http.post).toHaveBeenCalledWith('/api/admin/teaching/entry_grading_parts/21/entries', { teaching_entry_definition_id: 102 })
            expect(http.delete).not.toHaveBeenCalled()
            expect(http.put).not.toHaveBeenCalled()
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('keeps the classic Berechnung assignment panel manual with cards, type selector and type PUT', async () => {
        setActivePinia(createPinia())
        const replace = vi.fn().mockResolvedValue(undefined)
        const entries = [
            entryFixture({ id: 101, name: 'Punkte Bestand', properties_mode: 'points', fixed_properties: [], teaching_entry_grading_part_id: 20 }),
            entryFixture({ id: 102, name: 'Plus offen', properties_mode: 'plus_minus', fixed_properties: [], teaching_entry_grading_part_id: null }),
        ]
        const updatedPart = { id: 20, teaching_entry_area_id: 10, name: 'Aufträge', allowed_entry_types: 'points' }
        const put = vi.fn().mockResolvedValue({ data: { data: updatedPart } })
        const http = { get: vi.fn(), post: vi.fn(), put, delete: vi.fn().mockResolvedValue({}) }
        vi.stubGlobal('axios', http)
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({
                areas: [{ id: 10, name: 'Unterstufe' }],
                gradingParts: [{ id: 20, teaching_entry_area_id: 10, name: 'Aufträge', allowed_entry_types: 'all', weight: 1 }],
                entries,
                activeAreaId: 10,
                activeCategory: 'Berechnung',
            }),
            ...overviewMountOptions(replace, 'Berechnung'),
        })

        try {
            const vm = wrapper.vm as any
            await wrapper.get('[title="Zuordnung"]').trigger('click')
            expect(vm.assignGradingPartId).toBe(20)

            expect(wrapper.find('.entry-assignment-row').exists()).toBe(false)
            expect(wrapper.find('input.entry-assignment-checkbox').exists()).toBe(false)
            expect(wrapper.find('.entry-assignment-type-line').exists()).toBe(false)
            expect(wrapper.get('[aria-label="Zulässige Eintragstypen"]').exists()).toBe(true)
            expect(wrapper.text()).toContain('Eine oder zwei Typengruppen auswählen')
            expect(wrapper.text()).toContain('Wählen Sie alle Einträge aus')
            expect(wrapper.findAll('.calculation-entry-selection-card')).toHaveLength(2)

            // Manual type picker still changes allowed_entry_types and saves it through the existing PUT.
            vm.assignmentEntryTypeGroups = ['points']
            await vm.$nextTick()
            expect(vm.assignmentAllowedEntryTypes).toBe('points')
            const plusCard = wrapper.findAll('.calculation-entry-selection-card')
                .find((card: any) => card.text().includes('Plus offen'))
            expect(plusCard?.attributes('disabled')).toBeDefined()
            await buttonWithText(wrapper, 'Zuordnung speichern').trigger('click')
            await vi.waitFor(() => expect(vm.assignGradingPartId).toBeNull())

            expect(put).toHaveBeenCalledTimes(1)
            expect(put).toHaveBeenCalledWith('/api/admin/teaching/entry_grading_parts/20', { name: 'Aufträge', allowed_entry_types: 'points' })
            expect(http.post).not.toHaveBeenCalled()
            expect(http.delete).not.toHaveBeenCalled()
        } finally {
            wrapper.unmount()
            vi.unstubAllGlobals()
        }
    })

    it('labels optional grading parts without changing or duplicating their stored name', () => {
        const name = (Entries as any).methods.gradingPartDisplayName
        const entries = [entryFixture({ fixed_properties: ['1', '2', '3', '4', '5'] })]
        expect(name({ name: 'Prüfung', entries, is_required: false })).toBe('Prüfung (optional)')
        expect(name({ name: 'Prüfung', entries, is_required: true })).toBe('Prüfung')
        expect(name({ name: 'Prüfung (optional)', entries, is_required: false })).toBe('Prüfung (optional)')
    })

    it.each([
        ['points', { properties_mode: 'points' }, false],
        ['participation', { properties_mode: 'plus_minus' }, false],
        ['free values', { properties_mode: 'free' }, true],
        ['disabled properties', { has_properties: false, properties_mode: 'grades' }, false],
        ['unassigned part', null, false],
    ])('omits requirement labels for %s without a requirement selector', (_label, entry, required) => {
        const methods = (Entries as any).methods
        const part = { name: 'Benotungsteil', is_required: required, entries: entry ? [entryFixture(entry)] : [] }
        expect(methods.gradingPartDisplayName(part)).toBe('Benotungsteil')
        expect(methods.gradingLevelBlockName({ parts: [part] })).toBe('Benotungsteil-Note')
        const context = { ...methods, calculationEntries: [], gradingPartFormErrors: {} }
        methods.openEditGradingPartDialog.call(context, part)
        expect((context as any).gradingPartOnlyStandardGrades).toBe(false)
    })

    it('retains the requirement label for standard grade parts at both calculation levels', () => {
        const methods = (Entries as any).methods
        const part = { name: 'Prüfung', is_required: false, entries: [entryFixture({ fixed_properties: ['1', '2', '3', '4', '5'] })] }
        expect(methods.gradingLevelBlockName({ parts: [part] })).toBe('Prüfung-Note (optional)')
        const context = { ...methods, calculationEntries: [], gradingPartFormErrors: {} }
        methods.openEditGradingPartDialog.call(context, part)
        expect((context as any).gradingPartOnlyStandardGrades).toBe(true)
        part.is_required = true
        expect(methods.gradingLevelBlockName({ parts: [part] })).toBe('Prüfung-Note')
    })

    it('keeps a configured optional adjustment neutral when no signs have been entered', () => {
        const base = { id: 1, points_assessment_mode: 'sum_percent', entries: [entryFixture({ properties_mode: 'points', maximum_points: 5 })] }
        const adjustment = { id: 2, is_required: false, points_assessment_mode: 'sign_adjust', entries: [entryFixture({ id: 2 })], sign_adjustment: { improvement_factor: '0.25', max_improvement: '1.25', deterioration_factor: '0.25', max_deterioration: '1' } }
        expect(simulationStructure([base, adjustment], [], null, { 1: ['4.6'] }).total).toBe('1')
        adjustment.is_required = true
        expect(simulationStructure([base, adjustment], [], null, { 1: ['4.6'] }).total).toBeNull()
        adjustment.is_required = false
        adjustment.sign_adjustment = null as any
        expect(simulationStructure([base, adjustment], [], null, { 1: ['4.6'] }).total).toBe('1')
        expect(simulationStructure([base, adjustment], [], null, { 1: ['4.6'], 2: ['+'] }).total).toBeNull()
    })

    it('simulates point adjustments with the original maximum and grade boundaries', () => {
        const base = { id: 1, is_required: true, points_assessment_mode: 'sum_percent', entries: [entryFixture({ properties_mode: 'points', maximum_points: 20 })] }
        const adjustment = { id: 2, is_required: true, points_assessment_mode: 'sign_points', entries: [entryFixture({ id: 2, properties_mode: 'plus_minus' })], sign_adjustment: { improvement_factor: '5', deterioration_factor: '5' } }
        expect(simulationStructure([base, adjustment], [], null, { 1: ['12'], 2: ['+'] }).total).toBe('2')
        expect(simulationStructure([base, adjustment], [], null, { 1: ['19'], 2: ['+'] }).partSteps[2]).toContain('20 / 20 Punkte')
        expect(simulationStructure([base, adjustment], [], null, { 1: ['2'], 2: ['-'] }).partSteps[2]).toContain('0 / 20 Punkte')
        expect(simulationStructure([base, adjustment], [], null, { 1: ['12'], 2: ['~'] }).total).toBe('3')
        expect(simulationStructure([{ ...base, points_assessment_mode: 'individual' }, adjustment], [], null, { 1: ['12'], 2: ['+'] }).total).toBeNull()
        expect(simulationStructure([{ ...base, points_assessment_mode: 'overall', overall_points_grade_thresholds: { 1: 19, 2: 16, 3: 14, 4: 9 } }, adjustment], [], null, { 1: ['12'], 2: ['+'] }).total).toBe('2')
        expect(gradingAdjustmentChangeError([], [base, adjustment], [], [{ ...base, points_assessment_mode: 'individual' }, adjustment])).toContain('direkten Benotungsteil')
    })

    it('shows adjusted points as the single grade without a one-item weighted average', () => {
        const points = { id: 1, is_required: true, points_assessment_mode: 'sum_percent', entries: [entryFixture({ properties_mode: 'points', maximum_points: 20 })] }
        const participation = { id: 2, is_required: true, points_assessment_mode: 'sign_points', entries: [entryFixture({ id: 2, properties_mode: 'plus_minus' })], sign_adjustment: { improvement_factor: '5', deterioration_factor: '5' } }
        const groups = [{ id: 'basis', part_ids: [1, 2] }]
        const result = simulationStructure([points, participation], groups, [{ group_id: 'basis', weight: 2 }], { 1: ['15.45'], 2: ['++'] })
        expect(result.pointSummaries[1]).toBe('20 / 20 Punkte · 100 % · Note 1')
        expect(result.partSteps[2]).toContain('Saldo 2 × 5 = 10')
        expect(result.total).toBe('1')
        expect(result.totalStep).toBe('')
    })

    it('uses one symmetric factor as fixed points or a percentage of the maximum', () => {
        const points = { id: 1, is_required: true, points_assessment_mode: 'sum_percent', entries: [entryFixture({ properties_mode: 'points', maximum_points: 20 })] }
        const signs = { id: 2, is_required: true, points_assessment_mode: 'sign_points', entries: [entryFixture({ id: 2, properties_mode: 'plus_minus' })], sign_adjustment: { mode: 'percentage', value: '10' } }
        expect(simulationStructure([points, signs], [], null, { 1: ['12'], 2: ['+'] }).pointSummaries[1]).toContain('14 / 20 Punkte')
        expect(simulationStructure([points, signs], [], null, { 1: ['12'], 2: ['-'] }).pointSummaries[1]).toContain('10 / 20 Punkte')
        expect(simulationStructure([points, signs], [], null, { 1: ['12'], 2: ['~'] }).pointSummaries[1]).toContain('13 / 20 Punkte')
        signs.sign_adjustment = { mode: 'fixed', value: '5' }
        expect(simulationStructure([points, signs], [], null, { 1: ['12'], 2: ['-'] }).pointSummaries[1]).toContain('7 / 20 Punkte')
    })

    it('preserves existing point rules until the teacher saves a single new value', async () => {
        const methods = (Entries as any).methods
        const original = { id: 20, gradingPartId: 20, name: 'Mitarbeit', teaching_entry_area_id: 10, points_assessment_mode: 'sign_points',
            sign_adjustment: { improvement_factor: '5', deterioration_factor: '3' }, entries: [entryFixture({ properties_mode: 'plus_minus' })] }
        const target = { id: 21, name: 'Punkte', teaching_entry_area_id: 10, points_assessment_mode: 'sum_percent' }
        const put = vi.fn().mockResolvedValue({ data: { data: original } })
        vi.stubGlobal('axios', { put })
        try {
            const ctx: any = { activeAreaId: 10, gradingParts: [original, target], gradingGroups: [], calculationEntries: [],
                gradingPartFormErrors: {}, closeGradingPartDialog: vi.fn(), notifyError: vi.fn() }
            methods.openEditGradingPartDialog.call(ctx, original)
            expect(ctx.gradingPartPointsLegacyDifferent).toBe(true)
            expect(ctx.gradingPartPointsValue).toBeNull()
            await methods.saveGradingPart.call(ctx, true)
            expect(put).not.toHaveBeenCalled()
            ctx.gradingPartPointsMode = 'percentage'
            ctx.gradingPartPointsValue = '2,5'
            await methods.saveGradingPart.call(ctx, true)
            expect(put).toHaveBeenCalledWith(expect.any(String), expect.objectContaining({ sign_adjustment: { mode: 'percentage', value: '2.5' } }))
            methods.openEditGradingPartDialog.call(ctx, { ...original, sign_adjustment: { improvement_factor: '5', deterioration_factor: '5.0' } })
            expect(ctx.gradingPartPointsValue).toBe('5')
            expect(ctx.gradingPartPointsLegacyDifferent).toBe(false)
        } finally { vi.unstubAllGlobals() }
    })

    it('keeps simulated points and final grades unchanged when an additional point type is still untouched', () => {
        const part = { id: 1, is_required: true, points_assessment_mode: 'sum_percent', entries: [entryFixture({ properties_mode: 'points', maximum_points: 5 })] }
        const values = { 1: ['4.1'] }
        const baseline = simulationStructure([part], [], null, values)
        part.entries.push(entryFixture({ id: 2, properties_mode: 'points', maximum_points: 100, grading_part_weight: 9 }))
        expect(simulationPartSummary(part, values)).toBe('4,1 / 5 Punkte · 82 % · Note 2')
        expect(simulationStructure([part], [], null, values)).toEqual(baseline)
        expect(simulationStructure([part], [], null, { ...values, 2: [''] }).total).toBeNull()
        expect(simulationStructure([part], [], null, { ...values, 2: ['0'] }).total).toBe('5')
    })

    it('shows points totals only for actual entered assessments and preserves invalid input', () => {
        const part = { points_assessment_mode: 'sum_percent', entries: [entryFixture({ properties_mode: 'points', maximum_points: 10 }), entryFixture({ id: 2, properties_mode: 'points', maximum_points: 100 })] }
        expect(simulationPartSummary(part, { 1: ['5', '10'] })).toBe('15 / 20 Punkte · 75 % · Note 2')
        expect(simulationPartSummary(part, { 1: ['8.749999'] })).toBe('8,749999 / 10 Punkte · 87,49999 % · Note 2')
        expect(simulationPartSummary(part, {})).toBe('–')
        expect(simulationPartSummary(part, { 1: [''] })).toBe('–')
    })

    it('shows signed half balances even when an adjustment has no complete configuration', () => {
        const part = { id: 20, points_assessment_mode: 'sign_adjust', entries: [entryFixture()] }
        expect(simulationPartSummary(part, { 1: ['++', '-', '~', '0'] })).toBe('Saldo +1,5')
        expect(simulationPartSummary(part, { 1: ['-', '~'] })).toBe('Saldo −0,5')
        expect(simulationPartSummary(part, { 1: ['+', '-'] })).toBe('Saldo 0')
    })

    it('explains actual note weights and adjustment numbers', () => {
        const entry = entryFixture({ properties_mode: 'grades', standard_grade_occurrences: { mode: 'fixed', count: 2, mean: { mode: 'weighted', weights: [70, 30] } } })
        const part = { id: 1, points_assessment_mode: 'grade_mean', entries: [entry] }
        expect(simulationPartExplanation(part, { 1: ['1', '3'] })).toBe('(1 × 70 + 3 × 30) / 100 = 1,6')
        const adjustment = { id: 2, points_assessment_mode: 'sign_adjust', entries: [entryFixture({ id: 2 })], sign_adjustment: { improvement_factor: '0.25', max_improvement: '0.5', deterioration_factor: '0.25', max_deterioration: '0.5' } }
        const result = simulationStructure([part, adjustment], [], null, { 1: ['1', '3'], 2: ['++++'] })
        expect(result.partSteps[2]).toBe('Basisnote 1,6; Saldo 4 × 0,25 = 1; angewandt 0,5. 1,6 − 0,5 = 1,1')
        expect(result.parts[2]).toBe('1,1')
        expect(result.total).toBe('1')
    })

    it.each([[45, 55, '1,9'], ['1,5', '1,3', '≈ 2,0714']])('uses saved relative child weights %s / %s without intermediate rounding', (firstWeight, secondWeight, expected) => {
        const parts = [1, 2].map((id) => ({ id, points_assessment_mode: 'grade_each', is_required: true, entries: [entryFixture({ id, properties_mode: 'grades', standard_grade_occurrences: { mode: 'single' } })] }))
        const groups = [{ id: 'basis', part_ids: [1, 2], weights: [{ part_id: 1, weight: firstWeight }, { part_id: 2, weight: secondWeight }] }]
        expect(simulationStructure(parts, groups, null, { 1: ['3'], 2: ['1'] }).groups.basis).toBe(expected)
        expect(simulationStructure(parts, groups, null, { 1: ['3'] }).total).toBeNull()
    })

    it('explains the complete root calculation with actual weights and final commercial rounding', () => {
        const basis = { id: 1, points_assessment_mode: 'grade_mean', entries: [entryFixture({ properties_mode: 'grades', standard_grade_occurrences: { mode: 'fixed', count: 2, mean: { mode: 'weighted', weights: [68, 32] } } })] }
        const exam = { id: 2, points_assessment_mode: 'grade_each', entries: [entryFixture({ id: 2, properties_mode: 'grades', standard_grade_occurrences: { mode: 'single' } })] }
        const groups = [{ id: 'basis', part_ids: [1], weights: [{ part_id: 1, weight: 1 }] }]
        const weights = [{ group_id: 'basis', weight: 2 }, { part_id: 2, weight: 1 }]
        const result = simulationStructure([basis, exam], groups, weights, { 1: ['2', '1'], 2: ['1'] })
        expect(result.totalStep).toBe('(2 × 1,68 + 1 × 1) / 3 = 4,36 / 3 ≈ 1,453333…; kaufmännisch → Note 1')
        expect(result.total).toBe('1')
        basis.entries[0].standard_grade_occurrences.mean = { mode: 'equal' } as any
        basis.entries[0].standard_grade_occurrences.count = 3
        const repeating = simulationStructure([basis, exam], groups, weights, { 1: ['2', '1', '1'], 2: ['1'] })
        expect(repeating.groups.basis).toBe('≈ 1,3333')
        expect(repeating.totalStep).toBe('(2 × (4/3) + 1 × 1) / 3 = (11/3) / 3 ≈ 1,222222…; kaufmännisch → Note 1')
    })

    it('omits only absent optional standard grades and their weights in root and nested contexts', () => {
        const optional = { id: 1, points_assessment_mode: 'grade_each', is_required: false, entries: [entryFixture({ properties_mode: 'grades', standard_grade_occurrences: { mode: 'single' } })] }
        const exam = { id: 2, points_assessment_mode: 'grade_each', is_required: true, entries: [entryFixture({ id: 2, properties_mode: 'grades', standard_grade_occurrences: { mode: 'single' } })] }
        const weights = [{ part_id: 1, weight: 2 }, { part_id: 2, weight: 1 }]
        const evaluate = (values = { 2: ['3'] }, groups = [], rootWeights = weights) => simulationStructure([optional, exam], groups, rootWeights, values)
        expect(evaluate().total).toBe('3')
        expect(evaluate().totalStep).toBe('')
        expect(evaluate({ 1: ['1'], 2: ['3'] }).total).toBe('2')
        for (const invalid of ['11', '', 'F']) expect(evaluate({ 1: [invalid], 2: ['3'] }).total).toBeNull()
        expect(evaluate({} as any).total).toBeNull()
        optional.is_required = true
        expect(evaluate().total).toBeNull()
        optional.is_required = false
        const nested = [{ id: 'basis', part_ids: [1, 2], weights }]
        const nestedResult = evaluate(undefined, nested as any, [{ group_id: 'basis', weight: 4 }] as any)
        expect(nestedResult.groups.basis).toBe('3')
        expect(nestedResult.total).toBe('3')
        expect(evaluate({} as any, nested as any, [{ group_id: 'basis', weight: 4 }] as any).total).toBeNull()
        const onlyOptionalGroup = [{ id: 'optional', part_ids: [1], weights: [{ part_id: 1, weight: 2 }] }]
        expect(evaluate(undefined, onlyOptionalGroup as any, [{ group_id: 'optional', weight: 4 }, { part_id: 2, weight: 1 }] as any).total).toBe('3')
        expect(evaluate({ 1: ['11'], 2: ['3'] }, onlyOptionalGroup as any, [{ group_id: 'optional', weight: 4 }, { part_id: 2, weight: 1 }] as any).total).toBeNull()
        expect(simulationStructure([optional], onlyOptionalGroup, [{ group_id: 'optional', weight: 4 }], {}).total).toBeNull()
        expect(evaluate(undefined, [{ id: 'basis', part_ids: [1, 2] }] as any, [{ group_id: 'basis', weight: 4 }] as any).total).toBeNull()
        expect(evaluate(undefined, [], [{ part_id: 2, weight: 1 }] as any).total).toBeNull()
    })

    it.each(['individual', 'grade_each'])('omits an empty optional %s exam beside the points and participation basis', (mode) => {
        const points = { id: 1, points_assessment_mode: 'sum_percent', entries: [entryFixture({ properties_mode: 'points', maximum_points: 5 })] }
        const adjustment = { id: 2, is_required: false, points_assessment_mode: 'sign_adjust', entries: [entryFixture({ id: 2, properties_mode: 'plus_minus' })], sign_adjustment: { improvement_factor: '0.25', max_improvement: '1.25', deterioration_factor: '0.25', max_deterioration: '1' } }
        const exam = { id: 3, is_required: false, points_assessment_mode: mode, entries: [entryFixture({ id: 3, fixed_properties: ['1', '2', '3', '4', '5'], standard_grade_occurrences: mode === 'individual' ? null : { mode: 'single', count: null } })] }
        const groups = [{ id: 'basis', part_ids: [1, 2] }]
        const weights = [{ group_id: 'basis', weight: 2 }, { part_id: 3, weight: 1 }]
        const values = { 1: ['3.5'], 2: ['+'] }
        const calculate = (input = values) => simulationStructure([points, adjustment, exam], groups, weights, input)

        expect(calculate().total).toBe('3')
        expect(calculate().groups.basis).toBe('2,75')
        exam.is_required = true
        expect(calculate().total).toBeNull()
        exam.is_required = false
        expect(calculate({ ...values, 3: ['5'] } as any).total).toBe('4')
        expect(calculate({ ...values, 3: ['invalid'] } as any).total).toBeNull()
    })

    it('omits missing optional points but keeps missing required bases and adjustments blocking', () => {
        const points = { id: 1, points_assessment_mode: 'sum_percent', is_required: false, entries: [entryFixture({ properties_mode: 'points', maximum_points: 10 })] }
        const exam = { id: 2, points_assessment_mode: 'grade_each', is_required: false, entries: [entryFixture({ id: 2, properties_mode: 'grades', standard_grade_occurrences: { mode: 'single' } })] }
        expect(simulationStructure([points, exam], [], [{ part_id: 1, weight: 1 }, { part_id: 2, weight: 1 }], { 2: ['3'] }).total).toBe('3')
        points.is_required = true
        expect(simulationStructure([points, exam], [], [{ part_id: 1, weight: 1 }, { part_id: 2, weight: 1 }], { 2: ['3'] }).total).toBeNull()
        points.is_required = false
        const adjustment = { id: 3, points_assessment_mode: 'sign_adjust', is_required: true, entries: [entryFixture({ id: 3 })], sign_adjustment: { improvement_factor: 0.25, max_improvement: 0.5, deterioration_factor: 0.25, max_deterioration: 0.5 } }
        expect(simulationStructure([points, adjustment], [], null, { 3: ['+'] }).total).toBeNull()
        expect(simulationStructure([exam, adjustment], [], null, { 2: ['3'] }).total).toBeNull()
    })

    it.each(['individual', 'grade_each', 'grade_mean', 'overall', 'sign_grade'])('omits an absent optional %s part without count or calculation rules in nested groups', (mode) => {
        const optional = { id: 1, is_required: false, points_assessment_mode: mode, entries: [entryFixture({ properties_mode: 'grades' })] }
        const base = { id: 2, is_required: true, points_assessment_mode: 'grade_each', entries: [entryFixture({ id: 2, properties_mode: 'grades', standard_grade_occurrences: { mode: 'single' } })] }
        const groups = [{ id: 'optional', part_ids: [1], weights: [{ part_id: 1, weight: 3 }] }]
        const weights = [{ group_id: 'optional', weight: 2 }, { part_id: 2, weight: 1 }]
        expect(simulationStructure([optional, base], groups, weights, { 2: ['3'] }).total).toBe('3')
        optional.is_required = true
        expect(simulationStructure([optional, base], groups, weights, { 2: ['3'] }).total).toBeNull()
    })

    it('omits a completely absent optional points and adjustment group beside an existing exam', () => {
        const points = { id: 1, is_required: false, points_assessment_mode: 'sum_percent', entries: [entryFixture({ properties_mode: 'points', maximum_points: 5 })] }
        const adjustment = { id: 2, is_required: false, points_assessment_mode: 'sign_adjust', entries: [entryFixture({ id: 2, properties_mode: 'plus_minus' })] }
        const exam = { id: 3, points_assessment_mode: 'individual', entries: [entryFixture({ id: 3, properties_mode: 'grades' })] }
        const groups = [{ id: 'basis', part_ids: [1, 2] }]
        const weights = [{ group_id: 'basis', weight: 2 }, { part_id: 3, weight: 1 }]
        expect(simulationStructure([points, adjustment, exam], groups, weights, { 3: ['3'] }).total).toBe('3')
        points.is_required = true
        expect(simulationStructure([points, adjustment, exam], groups, weights, { 3: ['3'] }).total).toBeNull()
    })

    it('omits empty optional grade means but keeps partially entered means incomplete', () => {
        const mean = { id: 1, points_assessment_mode: 'grade_mean', is_required: false, entries: [entryFixture({ properties_mode: 'grades', standard_grade_occurrences: { mode: 'fixed', count: 2, mean: { mode: 'equal' } } })] }
        const exam = { id: 2, points_assessment_mode: 'grade_each', is_required: true, entries: [entryFixture({ id: 2, properties_mode: 'grades', standard_grade_occurrences: { mode: 'single' } })] }
        const weights = [{ part_id: 1, weight: 2 }, { part_id: 2, weight: 1 }]
        expect(simulationStructure([mean, exam], [], weights, { 2: ['3'] }).total).toBe('3')
        expect(simulationStructure([mean, exam], [], weights, { 1: ['1'], 2: ['3'] }).total).toBeNull()
        expect(simulationStructure([mean, exam], [], weights, { 1: ['1', '2'], 2: ['3'] }).total).toBe('2')
        mean.is_required = true
        expect(simulationStructure([mean, exam], [], weights, { 2: ['3'] }).total).toBeNull()
    })

    it('removes the named static descriptions only from simulation summaries', () => {
        const summary = (Entries as any).methods.gradingPartSummary
        const part = { points_assessment_mode: 'sum_percent', entries: [] }
        expect(summary(part, false)).toEqual([])
        expect(summary(part, true)).toEqual(['Benotung aufgrund der addierten Punkte.'])
        const adjustment = { points_assessment_mode: 'sign_adjust', sign_adjustment: { improvement_factor: 1, max_improvement: 1, deterioration_factor: 1, max_deterioration: 1 }, entries: [] }
        expect(summary(adjustment, false)).toEqual([])
        expect(summary(adjustment, true)).toEqual(['Bestehende Note anhand des Netto-Saldos, der Faktoren und maximalen Notenwertänderungen anpassen.'])
        const exam = { points_assessment_mode: 'grade_each', entries: [entryFixture({ name: 'Prüfung', properties_mode: 'grades', standard_grade_occurrences: { mode: 'single' } })] }
        expect(summary(exam, false)).toEqual([])
        expect(summary(exam, true)).toEqual(['Eine Prüfung pro Semester.'])
        expect(simulationPartExplanation({ ...part, entries: [entryFixture({ properties_mode: 'points', maximum_points: 10 })] }, { 1: ['10'] })).toBe('ab 87,5 % → Note 1')
    })

    it.each([['+', '2'], ['~', '2'], ['-', '3'], ['0', '3']])('adjusts the unrounded nested basis with balance %s and half-up rounding', (sign, expected) => {
        const parts = [1, 2].map((id) => ({ id, points_assessment_mode: 'grade_each', entries: [entryFixture({ id, properties_mode: 'grades', standard_grade_occurrences: { mode: 'single' } })] }))
        parts.push({ id: 3, is_required: true, points_assessment_mode: 'sign_adjust', sign_adjustment: { improvement_factor: '0.25', max_improvement: '0.5', deterioration_factor: '0.25', max_deterioration: '0.5' }, entries: [entryFixture({ id: 3 })] } as any)
        const groups = [{ id: 'inner', parent_group_id: 'basis', part_ids: [1, 2], weights: [{ part_id: 1, weight: 1 }, { part_id: 2, weight: 1 }] }, { id: 'basis', part_ids: [], weights: [{ group_id: 'inner', weight: 40 }] }]
        expect(simulationStructure(parts, groups, null, { 1: ['3'], 2: ['2'], 3: [sign] }).total).toBe(expected)
        expect(simulationStructure(parts, groups, null, { 1: ['3'], 2: ['2'], 3: ['++++++'] }).total).toBe('2')
        expect(simulationStructure(parts, groups, null, { 1: ['3'], 2: ['2'] }).total).toBeNull()
    })

    it('keeps exact near-half values until final rounding and uses complete root child weights', () => {
        const base = { id: 1, points_assessment_mode: 'grade_mean', entries: [entryFixture({ properties_mode: 'grades', standard_grade_occurrences: { mode: 'fixed', count: 2, mean: { mode: 'weighted', weights: ['50.0001', '49.9999'] } } })] }
        const adjustment = { id: 2, points_assessment_mode: 'sign_adjust', entries: [entryFixture({ id: 2 })], sign_adjustment: { improvement_factor: '0', max_improvement: '0', deterioration_factor: '0', max_deterioration: '0' } }
        const result = simulationStructure([base, adjustment], [], null, { 1: ['2', '3'], 2: ['0'] })
        expect(result.parts[2]).toBe('2,499999')
        expect(result.total).toBe('2')
        const third = { id: 3, points_assessment_mode: 'grade_each', is_required: true, entries: [entryFixture({ id: 3, properties_mode: 'grades', standard_grade_occurrences: { mode: 'single' } })] }
        const groups = [{ id: 'basis', part_ids: [1, 2] }]
        const weights = [{ group_id: 'basis', weight: 2 }, { part_id: 3, weight: 1 }]
        expect(simulationStructure([base, adjustment, third], groups, weights, { 1: ['2', '3'], 2: ['0'] }).total).toBeNull()
        expect(simulationStructure([base, adjustment, third], groups, weights, { 1: ['2', '3'], 2: ['0'], 3: ['4'] }).total).toBe('3')
    })

    it.each([
        ['0', '5'], ['4,999', '5'], ['5', '4'], ['6,25', '3'], ['7,5', '2'], ['8,75', '1'], ['10', '1'],
        ['', null], ['11', null], ['F', null],
    ])('calculates the fixed point scale exactly for %s points (%s)', (value, expected) => {
        const entry = entryFixture({ properties_mode: 'points', maximum_points: 10 })
        const part = { points_assessment_mode: 'sum_percent', entries: [entry] }
        expect(simulationEntryGrade(entry, part, { 1: [value] })).toBe(expected)
        expect(simulationPartGrade(part, { 1: [value] })).toBe(expected)
    })

    it('adds possible points only for entered assessments across point types', () => {
        const first = entryFixture({ properties_mode: 'points', maximum_points: 5 })
        const second = entryFixture({ id: 2, properties_mode: 'points', maximum_points: 15 })
        const part = { points_assessment_mode: 'sum_percent', entries: [first, second] }
        expect(simulationPartGrade(part, {})).toBeNull()
        expect(simulationPartGrade(part, { 1: ['5'] })).toBe('1')
        expect(simulationPartGrade(part, { 1: ['5'], 2: ['5'] })).toBe('4')
        expect(simulationPartGrade(part, { 1: ['5', '0'], 2: ['5'] })).toBe('5')
        expect(simulationPartGrade({ ...part, entries: [{ ...first, maximum_points: null }] }, { 1: ['5'] })).toBeNull()
    })

    it('uses saved increasing sign thresholds for the complete part balance including neutral and half plus', () => {
        const part = { points_assessment_mode: 'sign_grade', sign_grade_thresholds: { 4: -2, 3: 0, 2: 2, 1: 4 },
            entries: [entryFixture({ properties_mode: 'plus_minus' }), entryFixture({ id: 2, properties_mode: 'plus_minus' })] }
        expect(simulationPartGrade(part, {})).toBeNull()
        expect(simulationPartGrade(part, { 1: ['--', '0'], 2: ['~'] })).toBe('4')
        expect(simulationPartGrade(part, { 1: ['--', '0', '++++'], 2: ['~'] })).toBe('2')
        expect(simulationPartGrade(part, { 1: ['---'] })).toBe('5')
        expect(simulationPartGrade(part, { 1: ['+-'] })).toBeNull()
        expect(simulationPartGrade({ ...part, sign_grade_thresholds: { 4: 0, 3: 0, 2: 2, 1: 4 } }, { 1: ['++++'] })).toBeNull()
        expect(simulationPartGrade({ ...part, points_assessment_mode: 'sign_adjust' }, { 1: ['++++'] })).toBeNull()
        expect(simulationPartGrade({ ...part, sign_grade_thresholds: null }, { 1: ['++++'] })).toBeNull()
    })

    it('simulates configured intermediate values per performance type without changing old signs', () => {
        const first = entryFixture({ properties_mode: 'plus_minus', sign_scale: [{ property: 'halb', evaluation: -0.500001 }] })
        const second = entryFixture({ id: 2, properties_mode: 'plus_minus', sign_scale: [{ property: 'halb', evaluation: 0.5 }] })
        const part = {
            points_assessment_mode: 'sign_grade', sign_grade_thresholds: { 4: 0, 3: 1, 2: 2, 1: 3 },
            entries: [first, second],
        }
        const options = (Entries as any).computed.simulationEntryOptions
        expect(options.call({ simulationEntryMode: 'plus_minus', simulationEntryDefinition: first })).toEqual(['+', 'halb', '-'])
        expect(options.call({ simulationEntryMode: 'plus_minus', simulationEntryDefinition: { ...first, sign_scale: [] } })).toEqual(['+', '-'])
        expect(simulationPartGrade(part, { 1: ['++', 'halb'], 2: ['halb'] })).toBe('3')
        expect(simulationPartGrade(part, { 1: ['++', 'halb', '~'], 2: ['halb'] })).toBe('2')
        expect(simulationPartGrade(part, { 1: ['unbekannt'] })).toBeNull()
    })

    it('uses only complete configured standard means and keeps exact values without new rounding', () => {
        const entry = entryFixture({ properties_mode: 'grades', standard_grade_occurrences: { mode: 'fixed', count: 2, mean: { mode: 'weighted', weights: [40, 60] } } })
        const part = { points_assessment_mode: 'grade_mean', entries: [entry] }
        expect(simulationPartGrade(part, { 1: ['2'] })).toBeNull()
        expect(simulationPartGrade(part, { 1: ['2', '3'] })).toBe('2,6')
        expect(simulationPartGrade(part, { 1: ['2', '3', '4'] })).toBeNull()
        expect(simulationPartGrade(part, { 1: ['2', 'F'] })).toBeNull()
        entry.standard_grade_occurrences.mean.weights = [40, 50]
        expect(simulationPartGrade(part, { 1: ['2', '3'] })).toBeNull()
        entry.standard_grade_occurrences = { mode: 'fixed', count: 3, mean: { mode: 'equal' } } as any
        expect(simulationPartGrade(part, { 1: ['2', '3', '3'] })).toBe('8/3')
        expect(simulationPartGrade({ ...part, points_assessment_mode: 'grade_each' }, { 1: ['2', '3', '3'] })).toBeNull()
        entry.standard_grade_occurrences = { mode: 'single' } as any
        expect(simulationPartGrade(part, { 1: ['3'] })).toBe('3')
        expect(simulationPartGrade(part, { 1: ['3', '2'] })).toBeNull()
        expect(simulationPartGrade({ ...part, entries: [entry, { ...entry, id: 2 }] }, { 1: ['3'], 2: ['2'] })).toBeNull()
    })

    it('updates the point summary only on the parent while groups without weights stay undefined', async () => {
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({ areas: [{ id: 10, name: 'Unterstufe', grading_part_groups: [{ id: 'basis', name: 'Basisnote', part_ids: [20] }] }], activeAreaId: 10, activeCategory: 'Berechnung',
                gradingParts: [{ id: 20, name: 'Punkte', teaching_entry_area_id: 10, points_assessment_mode: 'sum_percent' }],
                entries: [entryFixture({ name: 'Auftrag', properties_mode: 'points', maximum_points: 5, teaching_entry_grading_part_id: 20 })] }),
            global: { stubs: { ItsGridBox: { template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true, 'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        try {
            const simulation = wrapper.get('[aria-label="Simulation"]')
            const vm = wrapper.vm as any
            expect(simulation.find('[aria-label="Simulationsnote: Auftrag"]').exists()).toBe(false)
            vm.openSimulationEntry(vm.entries[0]); vm.simulationEntryValue = '5'; vm.addSimulationEntry()
            await vm.$nextTick()
            expect(simulation.find('[aria-label="Simulationsnote: Auftrag"]').exists()).toBe(false)
            expect(simulation.get('[aria-label="Simulationsnote: Punkte"]').text()).toBe('5 / 5 Punkte · 100 % · Note 1')
            expect(simulation.get('[aria-label="Simulationsnote: Basisnote"]').text()).toBe('–')
            vm.openSimulationEntry(vm.entries[0]); vm.simulationEntryValue = '0'; vm.addSimulationEntry()
            await vm.$nextTick()
            expect(simulation.get('[aria-label="Simulationsnote: Punkte"]').text()).toBe('5 / 10 Punkte · 50 % · Note 4')
            await simulation.get('[aria-label="Simulationseintrag entfernen: M, 0, Eintrag 2"]').trigger('click')
            expect(simulation.get('[aria-label="Simulationsnote: Punkte"]').text()).toBe('5 / 5 Punkte · 100 % · Note 1')
        } finally { wrapper.unmount() }
    })

    it('restores browser values after remount, persists removal and isolates user, year and area contexts', async () => {
        const saved = new Map()
        vi.stubGlobal('localStorage', { getItem: (key) => saved.get(key) ?? null, setItem: (key, value) => saved.set(key, value) })
        const pinia = createPinia()
        const adminStore = useAdminStore(pinia)
        adminStore.config = { user: { id: 7 }, selected_school: { id: 8 }, selected_schoolyear: { id: 9 } } as any
        const mountSimulation = () => shallowMount({ ...Entries, methods: { ...(Entries as any).methods, loadData() {} } }, {
            data: () => ({
                areas: [{ id: 10, name: 'Unterstufe', grading_part_groups: [] }, { id: 11, name: 'Oberstufe', grading_part_groups: [] }], activeAreaId: 10, activeCategory: 'Berechnung',
                gradingParts: [{ id: 20, name: 'Noten', teaching_entry_area_id: 10 }],
                entries: [entryFixture({ properties_mode: 'grades', teaching_entry_grading_part_id: 20, standard_grade_occurrences: { mode: 'single' } })] }),
            global: { plugins: [pinia], stubs: { ItsGridBox: { template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true, 'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        let wrapper = mountSimulation()
        try {
            let vm = wrapper.vm as any
            await vm.$nextTick()
            vm.openSimulationEntry(vm.entries[0]); vm.simulationEntryValue = '3'; vm.addSimulationEntry()
            const firstKey = vm.simulationStorageKey
            wrapper.unmount(); wrapper = mountSimulation(); vm = wrapper.vm as any
            vm.restoreSimulationEntries()
            expect(vm.simulationEntries).toEqual({ 1: ['3'] })
            vm.activeAreaId = 11
            await vm.$nextTick()
            expect(vm.simulationEntries).toEqual({})
            vm.activeAreaId = 10
            await vm.$nextTick()
            expect(vm.simulationEntries).toEqual({ 1: ['3'] })
            adminStore.config.user.id = 99
            await vm.$nextTick()
            expect(vm.simulationEntries).toEqual({})
            adminStore.config.user.id = 7
            adminStore.config.selected_schoolyear.id = 99
            await vm.$nextTick()
            expect(vm.simulationEntries).toEqual({})
            adminStore.config.selected_schoolyear.id = 9
            await vm.$nextTick()
            vm.removeSimulationEntry(1, 0)
            vm.restoreSimulationEntries()
            expect(vm.simulationEntries).toEqual({ 1: [] })
            saved.set(firstKey, '{broken')
            expect(() => vm.restoreSimulationEntries()).not.toThrow()
            expect(vm.simulationEntries).toEqual({})
            saved.set(firstKey, JSON.stringify({ 1: ['2', '3', null, 4, 'bad'], 999: ['4'] }))
            vm.restoreSimulationEntries()
            expect(vm.simulationEntries).toEqual({ 1: ['2', '3'] })
            expect(vm.simulationEntryLimitReached(vm.entries[0])).toBe(true)
        } finally { wrapper.unmount(); vi.unstubAllGlobals() }
    })
    it.each([
        [{ mode: 'single' }, 1],
        [{ mode: 'fixed', count: 2, mean: { mode: 'weighted', weights: [40, 60] } }, 2],
        [{ mode: 'fixed', count: 3 }, 3],
        [{ mode: 'unlimited' }, null],
    ])('limits standard grade simulation occurrences using %j and frees a slot after removal', async (configuration, limit) => {
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({ areas: [{ id: 10, name: 'Unterstufe', grading_part_groups: [] }], activeAreaId: 10, activeCategory: 'Berechnung',
                gradingParts: [{ id: 20, name: 'Standardnoten', teaching_entry_area_id: 10 }],
                entries: [entryFixture({ properties_mode: 'grades', teaching_entry_grading_part_id: 20, standard_grade_occurrences: configuration }),
                    entryFixture({ id: 2, short_name: 'P', properties_mode: 'fixed', fixed_properties: ['1', '2', '3', '4', '5'], teaching_entry_grading_part_id: 20, standard_grade_occurrences: { mode: 'single' } })],
                simulationEntries: { 2: ['3'] } }),
            global: { stubs: { ItsGridBox: { template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true, 'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        try {
            const vm = wrapper.vm as any
            const entry = vm.entries[0]
            for (let index = 0; index < (limit ?? 4); index++) {
                vm.openSimulationEntry(entry)
                vm.simulationEntryValue = '2'
                vm.addSimulationEntry()
            }
            await vm.$nextTick()
            expect(vm.simulationEntryLimitReached(entry)).toBe(limit !== null)
            expect(wrapper.get('[aria-label="Simulationseintrag hinzufügen: M"]').attributes('disabled')).toBe(String(limit !== null))
            if (limit !== null) {
                vm.openSimulationEntry(entry)
                expect(vm.simulationEntryDialogOpen).toBe(false)
                vm.simulationEntryId = entry.id
                vm.simulationEntryValue = '4'
                vm.simulationEntryDialogOpen = true
                vm.addSimulationEntry()
                expect(vm.simulationEntries[1]).toHaveLength(limit)
                vm.closeSimulationEntry()
                await wrapper.get('[aria-label="Simulationseintrag entfernen: M, 2, Eintrag 1"]').trigger('click')
                expect(wrapper.get('[aria-label="Simulationseintrag hinzufügen: M"]').attributes('disabled')).toBe('false')
                vm.openSimulationEntry(entry)
                vm.simulationEntryValue = '4'
                vm.addSimulationEntry()
                expect(vm.simulationEntries[1]).toHaveLength(limit)
                expect(vm.simulationEntries[1].at(-1)).toBe('4')
            } else {
                vm.openSimulationEntry(entry)
                vm.simulationEntryValue = '4'
                vm.addSimulationEntry()
                expect(vm.simulationEntries[1]).toHaveLength(5)
            }
            expect(vm.simulationEntries[2]).toEqual(['3'])
        } finally { wrapper.unmount() }
    })

    it('rechecks an occurrence limit changed while a simulation dialog is open without deleting saved values', async () => {
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({ areas: [{ id: 10, name: 'Unterstufe', grading_part_groups: [] }], activeAreaId: 10, activeCategory: 'Berechnung',
                gradingParts: [{ id: 20, name: 'Schularbeiten', teaching_entry_area_id: 10 }],
                entries: [entryFixture({ properties_mode: 'grades', teaching_entry_grading_part_id: 20, standard_grade_occurrences: { mode: 'fixed', count: 3 } })],
                simulationEntries: { 1: ['2', '3'] } }),
            global: { stubs: { ItsGridBox: { template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true, 'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        try {
            const vm = wrapper.vm as any
            vm.openSimulationEntry(vm.entries[0])
            vm.simulationEntryValue = '1'
            vm.entries[0].standard_grade_occurrences = { mode: 'single' }
            await vm.$nextTick()
            expect(wrapper.get('[aria-label="Simulationseintrag übernehmen"]').attributes('disabled')).toBeDefined()
            vm.addSimulationEntry()
            expect(vm.simulationEntries[1]).toEqual(['2', '3'])
        } finally { wrapper.unmount() }
    })
    it('removes exactly one local simulation occurrence while retaining other values and entry types', async () => {
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({ areas: [{ id: 10, name: 'Unterstufe', grading_part_groups: [] }], activeAreaId: 10, activeCategory: 'Berechnung',
                gradingParts: [{ id: 20, name: 'Mitarbeit', teaching_entry_area_id: 10 }],
                entries: [entryFixture({ teaching_entry_grading_part_id: 20 }), entryFixture({ id: 2, short_name: 'P', teaching_entry_grading_part_id: 20 })],
                simulationEntries: { 1: ['+', '-', '+'], 2: ['~'] } }),
            global: { stubs: { ItsGridBox: { template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true, 'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        const write = vi.fn()
        vi.stubGlobal('axios', { post: write, put: write, patch: write, delete: write })
        try {
            const vm = wrapper.vm as any
            const original = JSON.stringify({ entries: vm.entries, areas: vm.areas, parts: vm.gradingParts })
            const simulation = wrapper.get('[aria-label="Simulation"]')
            await simulation.get('[aria-label="Simulationseintrag entfernen: M, +, Eintrag 3"]').trigger('click')
            expect(vm.simulationEntries).toEqual({ 1: ['+', '-'], 2: ['~'] })
            expect(simulation.findAll('[aria-label^="Simulationseintrag entfernen:"]')).toHaveLength(3)
            await simulation.get('[aria-label="Simulationseintrag entfernen: P, ~, Eintrag 1"]').trigger('click')
            expect(vm.simulationEntries).toEqual({ 1: ['+', '-'], 2: [] })
            expect(simulation.findAll('[aria-label="Simulationseinträge"]')).toHaveLength(1)
            expect(wrapper.get('[aria-label="Semesternote"]').find('[aria-label^="Simulationseintrag entfernen:"]').exists()).toBe(false)
            expect(JSON.stringify({ entries: vm.entries, areas: vm.areas, parts: vm.gradingParts })).toBe(original)
            expect(write).not.toHaveBeenCalled()
        } finally { wrapper.unmount(); vi.unstubAllGlobals() }
    })
    it.each([
        ['points', '0', true], ['points', '5', true], ['points', '2,5', true],
        ['points', '6', false], ['points', '-1', false], ['points', 'Infinity', false], ['points', '', false],
        ['plus_minus', '+++', true], ['plus_minus', '--', true], ['plus_minus', '0', true], ['plus_minus', '~', true],
        ['plus_minus', '+-', false], ['plus_minus', '+'.repeat(51), false],
        ['plus', '++', true], ['plus', '-', false],
        ['grades', '1', true], ['grades', '5', true], ['grades', '6', false],
        ['fixed', 'gut', true], ['fixed', 'unbekannt', false],
    ])('keeps a %s simulation value %s local and validates it before adding (%s)', async (mode, value, valid) => {
        const entry = entryFixture({ teaching_entry_grading_part_id: 20, properties_mode: mode, maximum_points: 5, fixed_properties: ['gut', 'offen'] })
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({ areas: [{ id: 10, name: 'Unterstufe', grading_part_groups: [] }], activeAreaId: 10, activeCategory: 'Berechnung',
                gradingParts: [{ id: 20, name: 'Mitarbeit', teaching_entry_area_id: 10 }], entries: [entry] }),
            global: { stubs: { ItsGridBox: { template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true, 'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        const write = vi.fn()
        vi.stubGlobal('axios', { post: write, put: write, patch: write, delete: write })
        try {
            const vm = wrapper.vm as any
            const original = JSON.stringify({ entries: vm.entries, areas: vm.areas, parts: vm.gradingParts })
            const simulation = wrapper.get('[aria-label="Simulation"]')
            expect(wrapper.get('[aria-label="Semesternote"]').find('[aria-label^="Simulationseintrag hinzufügen:"]').exists()).toBe(false)
            await simulation.get('[aria-label="Simulationseintrag hinzufügen: M"]').trigger('click')
            expect(vm.simulationEntryDialogOpen).toBe(true)
            vm.simulationEntryValue = value
            await vm.$nextTick()
            expect(Boolean(vm.simulationEntryError)).toBe(!valid)
            await wrapper.get('[aria-label="Simulationseintrag übernehmen"]').trigger('click')
            expect(vm.simulationEntries[entry.id] || []).toEqual(valid ? [value] : [])
            if (valid) {
                expect(simulation.get('[aria-label="Simulationseinträge"]').text()).toBe(value)
                expect(wrapper.get('[aria-label="Semesternote"]').find('[aria-label="Simulationseinträge"]').exists()).toBe(false)
                expect(vm.simulationEntryDialogOpen).toBe(false)
            }
            expect(JSON.stringify({ entries: vm.entries, areas: vm.areas, parts: vm.gradingParts })).toBe(original)
            expect(write).not.toHaveBeenCalled()
        } finally { wrapper.unmount(); vi.unstubAllGlobals() }
    })

    it('cancels a simulation draft and rechecks changed definitions before adding', () => {
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({ areas: [{ id: 10, name: 'Unterstufe', grading_part_groups: [] }], activeAreaId: 10, activeCategory: 'Berechnung',
                gradingParts: [{ id: 20, name: 'Punkte', teaching_entry_area_id: 10 }],
                entries: [entryFixture({ teaching_entry_grading_part_id: 20, properties_mode: 'points', maximum_points: 5 })] }),
            global: { stubs: { ItsGridBox: { template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true, 'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        try {
            const vm = wrapper.vm as any
            vm.openSimulationEntry(vm.entries[0])
            vm.simulationEntryValue = '4'
            vm.closeSimulationEntry()
            expect(vm.simulationEntries).toEqual({})
            vm.openSimulationEntry(vm.entries[0])
            expect(vm.simulationEntryValue).toBe('')
            vm.simulationEntryValue = '4'
            vm.entries[0].maximum_points = 3
            vm.addSimulationEntry()
            expect(vm.simulationEntries).toEqual({})
            vm.entries[0].teaching_entry_grading_part_id = null
            vm.addSimulationEntry()
            expect(vm.simulationEntries).toEqual({})
        } finally { wrapper.unmount() }
    })
    it('mirrors the current nested structure in Simulation without mutation controls or weights', async () => {
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({
                areas: [{ id: 10, name: 'Unterstufe', grading_level_weights: [{ group_id: 'outer', weight: 73 }], grading_part_groups: [
                    { id: 'outer', name: 'Gesamtnote', part_ids: [20] },
                    { id: 'basis', name: 'Basisnote', parent_group_id: 'outer', part_ids: [] },
                    { id: 'inner', name: 'Prüfungsgruppe', parent_group_id: 'basis', part_ids: [21, 22], weights: [{ part_id: 21, weight: 45 }, { part_id: 22, weight: 55 }] },
                ] }],
                activeAreaId: 10, activeCategory: 'Berechnung',
                gradingParts: [
                    { id: 20, name: 'Mitarbeit', teaching_entry_area_id: 10, points_assessment_mode: 'sign_adjust' },
                    { id: 21, name: 'Prüfung', teaching_entry_area_id: 10, points_assessment_mode: 'grade_mean' },
                    { id: 22, name: 'Punktearbeit', teaching_entry_area_id: 10, points_assessment_mode: 'sum_percent' },
                ],
                entries: [entryFixture({ name: 'Prüfung', short_name: 'P', teaching_entry_grading_part_id: 21,
                    properties_mode: 'grades', standard_grade_occurrences: { mode: 'fixed', count: 2, mean: { mode: 'weighted', weights: [37, 63] } } })],
            }),
            global: { stubs: { ItsGridBox: { template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true, 'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        try {
            const simulation = wrapper.get('[aria-label="Simulation"]')
            expect(simulation.get('[aria-label="Gruppe Gesamtnote"] [aria-label="Gruppe Basisnote"] [aria-label="Gruppe Prüfungsgruppe"]').exists()).toBe(true)
            expect(simulation.findAll('.calculation-part-card')).toHaveLength(3)
            expect(simulation.get('.calculation-entry-code').text()).toBe('P')
            expect(simulation.text()).not.toContain('Zwei Prüfungen pro Semester.')
            expect(simulation.text()).not.toContain('Benotung aufgrund der addierten Punkte.')
            expect(simulation.text()).not.toContain('Bestehende Note anhand des')
            expect(simulation.get('[aria-label="Mitarbeit passt Basisnote an"]').exists()).toBe(true)
            expect(simulation.findAll('[aria-label^="Simulationseintrag hinzufügen:"]')).toHaveLength(1)
            expect(simulation.get('[aria-label="Simulationseintrag hinzufügen: P"]').exists()).toBe(true)
            expect(simulation.find('button, input, select, textarea, [tabindex], [role="button"], [contenteditable]').exists()).toBe(false)
            expect(simulation.text()).not.toMatch(/Gewicht|37|63|45|55|73/)
            expect(wrapper.get('[aria-label="Semesternote"]').text()).toContain('gewichtet (37 % / 63 %)')

            const vm = wrapper.vm as any
            vm.areas[0].grading_part_groups[2].name = 'Neue Prüfungsgruppe'
            vm.gradingParts[1].name = 'Mündliche Prüfung'
            vm.entries[0].short_name = 'MP'
            await vm.$nextTick()
            expect(simulation.get('[aria-label="Gruppe Neue Prüfungsgruppe"]').exists()).toBe(true)
            expect(simulation.text()).toContain('Mündliche Prüfung')
            expect(simulation.get('.calculation-entry-code').text()).toBe('MP')
        } finally { wrapper.unmount() }
    })
    it('places a connector between a direct target part and its adjustment inside a group', () => {
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({ areas: [{ id: 10, name: 'Unterstufe', grading_part_groups: [{ id: 'pair', name: 'Gesamtnote', part_ids: [20, 21] }] }], activeAreaId: 10,
                activeCategory: 'Berechnung', entries: [], gradingParts: [
                    { id: 20, name: 'Mitarbeit', teaching_entry_area_id: 10, points_assessment_mode: 'sign_adjust' },
                    { id: 21, name: 'Prüfung', teaching_entry_area_id: 10 },
                ] }),
            global: { stubs: { ItsGridBox: { template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true, 'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        const children = wrapper.find('.calculation-group-parts').element.children
        expect(children[0].textContent).toContain('Prüfung')
        expect(children[1].getAttribute('aria-label')).toBe('Mitarbeit passt Prüfung an')
        expect(children[2].textContent).toContain('Mitarbeit')
        wrapper.unmount()
    })
    it.each([0, 1, 2, 3])('offers group creation only with three direct candidates, currently %s', (count) => {
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({ areas: [{ id: 10, name: 'Unterstufe', grading_part_groups: [] }], activeAreaId: 10,
                activeCategory: 'Berechnung', entries: [], gradingParts: Array.from({ length: count }, (_, index) => ({ id: 20 + index, name: `Teil ${index}`, teaching_entry_area_id: 10 })) }),
            global: { stubs: { ItsGridBox: { template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true, 'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        expect(wrapper.find('.calculation-semester-grade-header').text().includes('Gruppe bilden')).toBe(count >= 3)
        wrapper.unmount()
    })

    it('counts an existing group as one creation candidate and keeps its edit and dissolve actions', () => {
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({ areas: [{ id: 10, name: 'Unterstufe', grading_part_groups: [{ id: 'basis', name: 'Basisnote', part_ids: [20, 21, 22] }] }], activeAreaId: 10,
                activeCategory: 'Berechnung', entries: [], gradingParts: [20, 21, 22, 23].map((id) => ({ id, name: `Teil ${id}`, teaching_entry_area_id: 10 })) }),
            global: { stubs: { ItsGridBox: { template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true, 'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        expect(wrapper.find('.calculation-semester-grade-header').text()).not.toContain('Gruppe bilden')
        expect(wrapper.find('[aria-label="Gruppe Basisnote"]').text()).toContain('Gruppe bearbeiten')
        expect(wrapper.find('[aria-label="Gruppe Basisnote"]').text()).toContain('Gruppe auflösen')
        wrapper.unmount()
    })
    it('hides adjustment context weights at nested depth while retaining the target group inner and higher weights', () => {
        const groups = [{ id: 'outer', name: 'Gesamtnote', part_ids: [20], weights: [{ group_id: 'basis', weight: 2 }, { part_id: 20, weight: 1 }] },
            { id: 'basis', name: 'Basisnote', parent_group_id: 'outer', part_ids: [21, 22], weights: [{ part_id: 21, weight: 45 }, { part_id: 22, weight: 55 }] }]
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({ areas: [{ id: 10, name: 'Unterstufe', grading_part_groups: groups, grading_level_weights: [{ group_id: 'outer', weight: 3 }] }], activeAreaId: 10,
                activeCategory: 'Berechnung', entries: [], gradingParts: [20, 21, 22].map((id) => ({ id, name: `Teil ${id}`, teaching_entry_area_id: 10, points_assessment_mode: id === 20 ? 'sign_adjust' : 'individual' })) }),
            global: { stubs: { ItsGridBox: { template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true, 'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        expect(wrapper.find('[aria-label="Gewichtung innerhalb der Gruppe: Basisnote"]').exists()).toBe(false)
        expect(wrapper.find('[aria-label="Gewichtung 1: Teil 20"]').exists()).toBe(false)
        expect(wrapper.find('[aria-label="Gewichtung 45: Teil 21"]').exists()).toBe(true)
        expect(wrapper.find('[aria-label="Gewichtung 55: Teil 22"]').exists()).toBe(true)
        expect(wrapper.find('[aria-label="Gewichtung äußere Ebene: Gesamtnote"]').exists()).toBe(true)
        expect(wrapper.find('[aria-label="Teil 20 passt Basisnote an"]').exists()).toBe(true)
        const frame = wrapper.find('[aria-label="Gruppe Gesamtnote"]')
        expect(frame.element.children[1].textContent).toContain('Basisnote')
        expect(frame.element.children[2].children[0].getAttribute('aria-label')).toBe('Teil 20 passt Basisnote an')
        wrapper.unmount()
    })

    it('rechecks adjustment context before saving an already open weight dialog', async () => {
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({ areas: [{ id: 10, name: 'Unterstufe', grading_part_groups: [] }], activeAreaId: 10,
                activeCategory: 'Berechnung', entries: [], gradingParts: [20, 21].map((id) => ({ id, name: `Teil ${id}`, teaching_entry_area_id: 10 })) }),
            global: { stubs: { ItsGridBox: { template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true, 'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        const put = vi.fn()
        vi.stubGlobal('axios', { put })
        try {
            const vm = wrapper.vm as any
            vm.openGradingLevelWeightDialog()
            expect(vm.gradingWeightDialogOpen).toBe(true)
            vm.gradingParts[0].points_assessment_mode = 'sign_adjust'
            await vm.saveGradingGroupWeights()
            expect(put).not.toHaveBeenCalled()
            expect(vm.gradingGroupWeightError).toContain('wird nicht gewichtet')
            vm.closeGradingWeightDialog()
            vm.openGradingLevelWeightDialog()
            expect(vm.gradingWeightDialogOpen).toBe(false)
        } finally { vi.unstubAllGlobals(); wrapper.unmount() }
    })
    it('blocks a purpose change for three siblings without writing', async () => {
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({ areas: [{ id: 10, name: 'Unterstufe', grading_part_groups: [] }], activeAreaId: 10,
                activeCategory: 'Berechnung', entries: [entryFixture({ teaching_entry_grading_part_id: 20, properties_mode: 'plus_minus' })],
                gradingParts: [20, 21, 22].map((id) => ({ id, name: `Teil ${id}`, teaching_entry_area_id: 10, points_assessment_mode: 'plus_minus', allowed_entry_types: 'all' })) }),
            global: { stubs: { ItsGridBox: { template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true, 'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        const put = vi.fn()
        vi.stubGlobal('axios', { put })
        try {
            const vm = wrapper.vm as any
            vm.openEditGradingPartDialog(vm.calculationAreas.find((part: any) => part.gradingPartId === 20))
            vm.gradingPartSignPurpose = 'sign_adjust'
            await vm.saveGradingPart(true)
            await vm.$nextTick()
            expect(put).not.toHaveBeenCalled()
            expect(vm.gradingPartFormErrors.points_assessment_mode[0]).toContain('insgesamt genau zwei direkte Bausteine')
            expect(wrapper.find('.grading-part-sign-readonly').exists()).toBe(true)
        } finally { vi.unstubAllGlobals(); wrapper.unmount() }
    })
    it('shows adjustment targets, warns for a third sibling and removes the warning after grouping the base parts', async () => {
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({ areas: [{ id: 10, name: 'Unterstufe', grading_part_groups: [] }], activeAreaId: 10,
                activeCategory: 'Berechnung', entries: [], gradingParts: [
                    { id: 20, name: 'Mitarbeit', teaching_entry_area_id: 10, points_assessment_mode: 'sign_adjust' },
                    { id: 21, name: 'Basisnote', teaching_entry_area_id: 10 },
                ] }),
            global: { stubs: { ItsGridBox: { template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true, 'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        const vm = wrapper.vm as any
        expect(wrapper.find('[aria-label="Mitarbeit passt Basisnote an"]').exists()).toBe(true)
        expect(wrapper.get('[aria-label="Semesternote"]').findAll('.calculation-level-frame').map((frame) => frame.find('h3').text())).toEqual(['Basisnote', 'Mitarbeit-Note'])
        vm.gradingParts.push({ id: 22, name: 'Prüfung', teaching_entry_area_id: 10 })
        await vm.$nextTick()
        expect(wrapper.text()).toContain('insgesamt genau zwei direkte Bausteine')
        expect(wrapper.findAll('.grading-adjustment-connection')).toHaveLength(0)
        expect(wrapper.find('[aria-label*="Berechnung unvollständig: „Bestehende Note anpassen“"]').exists()).toBe(true)
        vm.areas[0].grading_part_groups = [{ id: 'basis', name: 'Basisgruppe', part_ids: [21, 22] }]
        await vm.$nextTick()
        expect(wrapper.find('[aria-label="Mitarbeit passt Basisgruppe an"]').exists()).toBe(true)
        expect(wrapper.text()).not.toContain('insgesamt genau zwei direkte Bausteine')
        vm.gradingParts = vm.gradingParts.filter((part: any) => part.id !== 21 && part.id !== 22)
        vm.areas[0].grading_part_groups = []
        await vm.$nextTick()
        expect(wrapper.text()).toContain('insgesamt genau zwei direkte Bausteine')
        wrapper.unmount()
    })

    it('blocks dissolving the target group into several siblings before sending the request', async () => {
        const group = { id: 'basis', name: 'Basisnote', part_ids: [21, 22] }
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({ areas: [{ id: 10, name: 'Unterstufe', grading_part_groups: [group] }], activeAreaId: 10,
                activeCategory: 'Berechnung', entries: [], gradingParts: [20, 21, 22].map((id) => ({ id, name: `Teil ${id}`, teaching_entry_area_id: 10, points_assessment_mode: id === 20 ? 'sign_adjust' : 'individual' })) }),
            global: { stubs: { ItsGridBox: { template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true, 'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        const put = vi.fn()
        vi.stubGlobal('axios', { put })
        try {
            const vm = wrapper.vm as any
            vm.openDissolveGradingGroupDialog(group)
            await vm.saveGradingGroup()
            expect(put).not.toHaveBeenCalled()
            expect(vm.gradingGroupError).toContain('insgesamt genau zwei direkte Bausteine')
            expect(vm.gradingGroupDialogOpen).toBe(true)
        } finally { vi.unstubAllGlobals(); wrapper.unmount() }
    })

    it('counts a nested group once and rejects two adjustment siblings without blocking unchanged legacy errors', () => {
        const groups = [{ id: 'outer', name: 'Gesamtnote', part_ids: [20] }, { id: 'basis', name: 'Basisnote', parent_group_id: 'outer', part_ids: [21, 22, 23] }]
        const parts = [20, 21, 22, 23].map((id) => ({ id, name: `Teil ${id}`, points_assessment_mode: id === 20 ? 'sign_adjust' : 'individual' }))
        expect(gradingAdjustmentState(groups, parts)[20]).toMatchObject({ target: 'Basisnote', message: '' })
        const pair = [parts[0], { ...parts[1], points_assessment_mode: 'sign_adjust' }]
        expect(gradingAdjustmentState([], pair)[20].message).toContain('einander nicht als Ziel')
        expect(gradingAdjustmentState([], pair)[21].message).toContain('einander nicht als Ziel')
        expect(gradingAdjustmentChangeError([], pair, [], pair.map((part) => ({ ...part, name: 'Umbenannt' })))).toBe('')
        expect(gradingAdjustmentChangeError([], [pair[0], parts[1]], [], pair)).toContain('einander nicht als Ziel')
        expect(gradingAdjustmentChangeError([], pair, [], [pair[0], parts[1]])).toBe('')
        expect(gradingAdjustmentChangeError([], [...pair, parts[2]], [], [pair[0], parts[1], parts[2]])).toBe('')
    })
    it('offers complete top level blocks for grouping and requires two direct selections', async () => {
        const group = { id: 'basis', name: 'Basisnote', part_ids: [20, 21], weights: [{ part_id: 20, weight: 40 }, { part_id: 21, weight: 60 }] }
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({ areas: [{ id: 10, name: 'Unterstufe', grading_part_groups: [group] }], activeAreaId: 10,
                activeCategory: 'Berechnung', entries: [], gradingParts: ['Leistungsfeststellungen', 'Schularbeiten', 'Mitarbeit', 'Prüfung'].map((name, index) => ({ id: 20 + index, teaching_entry_area_id: 10, name })) }),
            global: { stubs: { ItsGridBox: { template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true,
                'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        const put = vi.fn().mockResolvedValue({ data: { data: { id: 10 } } })
        vi.stubGlobal('axios', { put })
        try {
            const vm = wrapper.vm as any
            vm.openGradingGroupDialog()
            expect(vm.gradingGroupSelectionItems.map((item) => item.name)).toEqual(['Basisnote', 'Mitarbeit', 'Prüfung'])
            vm.toggleGradingGroupItem(vm.gradingGroupSelectionItems[0], true)
            await vm.saveGradingGroup()
            expect(put).not.toHaveBeenCalled()
            vm.toggleGradingGroupItem(vm.gradingGroupSelectionItems[1], true)
            await vm.saveGradingGroup()
            const groups = put.mock.calls[0][1].grading_part_groups
            const parent = groups.find((item) => item.id !== 'basis')
            expect(parent.part_ids).toEqual([22])
            expect(groups.find((item) => item.id === 'basis')).toEqual({ id: 'basis', name: 'Basisnote', part_ids: [20, 21], parent_group_id: parent.id })
        } finally { vi.unstubAllGlobals(); wrapper.unmount() }
    })

    it('renders nested groups and opens the direct parent weight context without flattening children', async () => {
        const groups = [{ id: 'basis', name: 'Basisnote', parent_group_id: 'outer', part_ids: [20, 21] },
            { id: 'outer', name: 'Gesamtnote', part_ids: [22] }]
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({ areas: [{ id: 10, name: 'Unterstufe', grading_part_groups: groups }], activeAreaId: 10,
                activeCategory: 'Berechnung', entries: [], gradingParts: ['Leistungsfeststellungen', 'Schularbeiten', 'Mitarbeit', 'Prüfung'].map((name, index) => ({ id: 20 + index, teaching_entry_area_id: 10, name })) }),
            global: { stubs: { ItsGridBox: { template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true,
                'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        try {
            const vm = wrapper.vm as any
            expect(vm.calculationBlocks.map((block) => block.group?.name || block.parts[0].name)).toEqual(['Gesamtnote', 'Prüfung'])
            expect(wrapper.get('[aria-label="Gruppe Gesamtnote"]').get('[aria-label="Gruppe Basisnote"]').exists()).toBe(true)
            await wrapper.get('button[aria-label="Gewichtung innerhalb der Gruppe: Basisnote"]').trigger('click')
            expect(vm.gradingGroupWeightRows.map((row) => row.name)).toEqual(['Mitarbeit', 'Basisnote'])
            vm.closeGradingWeightDialog()
            vm.openGradingGroupWeightDialog(groups[0])
            expect(vm.gradingGroupWeightRows.map((row) => row.name)).toEqual(['Leistungsfeststellungen', 'Schularbeiten'])
        } finally { wrapper.unmount() }
    })
    it('opens outer blocks once and saves their weights independently of member ratios', async () => {
        const methods = (Entries as any).methods
        const area: any = { id: 10, name: 'Unterstufe', grading_part_groups: [{ id: 'group', name: 'Basisnote', part_ids: [20], weights: [{ part_id: 20, weight: 40 }] }] }
        const ctx: any = { areas: [area], activeAreaId: 10, gradingLevelBlockWeight: methods.gradingLevelBlockWeight, gradingLevelBlockName: methods.gradingLevelBlockName,
            gradingGroupWeightsValidationError: '', closeGradingWeightDialog: methods.closeGradingWeightDialog,
            calculationBlocks: [{ group: area.grading_part_groups[0], parts: [{ gradingPartId: 20, name: 'Schularbeiten' }] },
                { group: null, parts: [{ gradingPartId: 21, name: 'Mitarbeit' }] }, { group: null, parts: [{ gradingPartId: 22, name: 'Prüfung' }] }] }
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { ...area, grading_level_weights: payload.grading_level_weights } } }))
        vi.stubGlobal('axios', { put })
        try {
            methods.openGradingLevelWeightDialog.call(ctx)
            expect(ctx.gradingGroupWeightRows.map((row) => row.name)).toEqual(['Basisnote', 'Mitarbeit-Note', 'Prüfung-Note'])
            expect(ctx.gradingGroupWeightRows.map((row) => row.weight)).toEqual([1, 1, 1])
            expect(put).not.toHaveBeenCalled()
            ctx.gradingGroupWeightRows[0].weight = '1,5'
            await methods.saveGradingGroupWeights.call(ctx)
            expect(put.mock.calls[0][1]).toEqual({ name: 'Unterstufe', grading_level_weights: [{ group_id: 'group', weight: 1.5 }, { part_id: 21, weight: 1 }, { part_id: 22, weight: 1 }] })
            expect(ctx.areas[0].grading_part_groups[0].weights[0].weight).toBe(40)
            methods.openGradingLevelWeightDialog.call(ctx)
            expect(ctx.gradingGroupWeightRows[0].weight).toBe(1.5)
            await methods.saveGradingGroupWeights.call(ctx, true)
            expect(put.mock.calls[1][1].grading_level_weights).toBeNull()
            expect(ctx.areas[0].grading_part_groups[0].weights[0].weight).toBe(40)
        } finally { vi.unstubAllGlobals() }
    })
    it('opens persistent group weights with draft defaults and closes explicitly without changing grading data', async () => {
        const gradingParts = [{ id: 20, teaching_entry_area_id: 10, name: 'Schularbeiten', weight: 3 }]
        const group = { id: 'group', name: 'Basisnote', part_ids: [20] }
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({ areas: [{ id: 10, name: 'Unterstufe', grading_part_groups: [group] }], activeAreaId: 10,
                activeCategory: 'Berechnung', gradingParts, entries: [] }),
            global: { stubs: { ItsGridBox: { template: '<div><slot /></div>' },
                'v-dialog': { props: { modelValue: Boolean, persistent: Boolean }, template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true,
                'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        try {
            const original = JSON.stringify((wrapper.vm as any).gradingParts)
            const trigger = wrapper.get('button[aria-label="Gewichtung: Schularbeiten"]')
            expect(trigger.attributes('type')).toBe('button')
            await trigger.trigger('click')
            expect((wrapper.vm as any).gradingWeightDialogOpen).toBe(true)
            expect((wrapper.vm as any).gradingWeightGroup).toEqual({ id: 'group', name: 'Basisnote' })
            expect((wrapper.vm as any).gradingGroupWeightRows).toEqual([{ part_id: 20, name: 'Schularbeiten', weight: 1 }])
            expect((wrapper.vm as any).activeEdit).toBe('dialog')
            const dialog = wrapper.getComponent('[aria-labelledby="grading-weight-dialog-title"]')
            expect(dialog.props('persistent')).toBe(true)
            expect(dialog.props('modelValue')).toBe(true)
            expect(dialog.text()).toContain('Basisnote')
            expect(dialog.findAll('input')).toHaveLength(0)
            await dialog.get('[aria-label="Gewichtungsdialog schließen"]').trigger('click')
            expect((wrapper.vm as any).gradingWeightDialogOpen).toBe(false)
            expect((wrapper.vm as any).gradingWeightGroup).toBeNull()
            expect((wrapper.vm as any).activeEdit).toBeNull()
            expect(JSON.stringify((wrapper.vm as any).gradingParts)).toBe(original)
        } finally { wrapper.unmount() }
    })

    it('saves decimal group ratios reloads them and removes only group weights', async () => {
        const methods = (Entries as any).methods
        const group = { id: 'group', name: 'Basisnote', part_ids: [20, 21] }
        const area = { id: 10, name: 'Unterstufe', grading_part_groups: [group] }
        const ctx: any = { areas: [area], activeAreaId: 10, gradingGroups: [group], gradingGroupWeightsValidationError: '',
            calculationAreas: [{ gradingPartId: 20, name: 'Leistungsfeststellungen' }, { gradingPartId: 21, name: 'Schularbeiten' }],
            gradingGroupMemberWeight: methods.gradingGroupMemberWeight, closeGradingWeightDialog: methods.closeGradingWeightDialog }
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { ...area,
            grading_part_groups: [{ ...group, ...(payload.grading_group_weights.weights ? { weights: payload.grading_group_weights.weights } : {}) }] } } }))
        vi.stubGlobal('axios', { put })
        try {
            methods.openGradingGroupWeightDialog.call(ctx, group)
            expect(put).not.toHaveBeenCalled()
            ctx.gradingGroupWeightRows[0].weight = '1,5'
            ctx.gradingGroupWeightRows[1].weight = '1,3'
            await methods.saveGradingGroupWeights.call(ctx)
            expect(put.mock.calls[0][1]).toEqual({ name: 'Unterstufe', grading_group_weights: { group_id: 'group',
                weights: [{ part_id: 20, weight: 1.5 }, { part_id: 21, weight: 1.3 }] } })
            ctx.gradingGroups = ctx.areas[0].grading_part_groups
            methods.openGradingGroupWeightDialog.call(ctx, ctx.gradingGroups[0])
            expect(ctx.gradingGroupWeightRows.map((row) => row.weight)).toEqual([1.5, 1.3])
            await methods.saveGradingGroupWeights.call(ctx, true)
            expect(put.mock.calls[1][1].grading_group_weights.weights).toBeNull()
            expect(ctx.gradingWeightDialogOpen).toBe(false)
            ctx.gradingGroups = ctx.areas[0].grading_part_groups
            expect(ctx.gradingGroups[0]).not.toHaveProperty('weights')
            methods.openGradingGroupWeightDialog.call(ctx, ctx.gradingGroups[0])
            expect(ctx.gradingGroupWeightRows.map((row) => row.weight)).toEqual([1, 1])
        } finally { vi.unstubAllGlobals() }
    })

    it.each(['0', '-1', '', 'Infinity', 'invalid', true])('blocks invalid relative group weight %s', (weight) => {
        expect((Entries as any).computed.gradingGroupWeightsValidationError.call({ gradingGroupWeightRows: [{ weight }] })).toBeTruthy()
    })

    it('offers weight access only for actual group members', async () => {
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({ areas: [{ id: 10, name: 'Unterstufe', grading_part_groups: [{ id: 'group', name: 'Basisnote', part_ids: [20], weights: [{ part_id: 20, weight: 1.5 }] }] }],
                activeAreaId: 10, activeCategory: 'Berechnung', entries: [], gradingParts: [
                    { id: 20, teaching_entry_area_id: 10, name: 'Schularbeiten' }, { id: 21, teaching_entry_area_id: 10, name: 'Mitarbeit' }] }),
            global: { stubs: { ItsGridBox: { template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true,
                'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        try {
            expect(wrapper.find('button[aria-label="Gewichtung äußere Ebene: Basisnote"]').exists()).toBe(true)
            expect(wrapper.find('button[aria-label="Gewichtung 1,5: Schularbeiten"]').exists()).toBe(true)
            expect(wrapper.find('button[aria-label="Gewichtung: Mitarbeit"]').exists()).toBe(false)
            expect(wrapper.find('button[aria-label="Gewichtung äußere Ebene: Mitarbeit"]').exists()).toBe(true)
            await wrapper.setData({ areas: [{ id: 10, name: 'Unterstufe', grading_part_groups: [] }] })
            expect(wrapper.findAll('button[aria-label^="Gewichtung:"]')).toHaveLength(0)
            expect(wrapper.findAll('button[aria-label^="Gewichtung äußere Ebene:"]')).toHaveLength(2)
        } finally { wrapper.unmount() }
    })

    it.each(['points', 'weighted'])('inherits individual point weighting %s from the part and saves only applicable entry settings', async (mode) => {
        const methods = (Entries as any).methods
        const computed = (Entries as any).computed
        const part = { id: 20, allowed_entry_types: 'points', points_assessment_mode: 'individual', individual_points_weighting_mode: mode }
        const entry = entryFixture({ properties_mode: 'points', maximum_points: 10, points_grade_thresholds: { 1: 9, 2: 8, 3: 7, 4: 5 },
            teaching_entry_grading_part_id: 20, grading_part_assessment_mode: 'other', grading_part_other_assessment_mode: 'points', grading_part_weight: null })
        const ctx: any = { gradingParts: [part], calculationEntries: [entry], calculationDialogHasPartAssessment: true,
            replaceGradingEntry: vi.fn(), closeCalculationDialog: methods.closeCalculationDialog, notifyError: vi.fn() }
        const put = vi.fn().mockResolvedValue({ data: { data: entry } })
        vi.stubGlobal('axios', { put })
        try {
            methods.openCalculationDialog.call(ctx, entry)
            expect(computed.calculationDialogHasPartAssessment.call(ctx)).toBe(true)
            expect(computed.calculationDialogIndividualPointWeighting.call(ctx)).toBe(mode)
            expect(computed.calculationDialogUsesPartWeight.call(ctx)).toBe(mode === 'weighted')
            if (mode === 'weighted') {
                expect(ctx.calculationDialogPartWeight).toBeNull()
                expect(methods.entryCalculationIssue.call(ctx, entry)).toContain('positive ganze Zahl')
                expect(methods.gradingPartCalculationIssue.call(ctx, { ...part, entries: [entry] })).toContain('positive ganze Zahl')
                await methods.saveCalculationDialog.call(ctx)
                expect(put).not.toHaveBeenCalled()
                ctx.calculationDialogPartWeight = '3'
                expect(methods.entryCalculationIssue.call(ctx, { ...entry, grading_part_weight: 3 })).toBe('')
                expect(methods.entryWeightLabel.call(ctx, { ...entry, grading_part_weight: 3 }, 1)).toBe('3')
            } else {
                expect(methods.entryCalculationIssue.call(ctx, entry)).toBe('')
                expect(methods.entryWeightLabel.call(ctx, { ...entry, grading_part_weight: 3 }, 1)).toBe('')
            }
            await methods.saveCalculationDialog.call(ctx)
            const payload = put.mock.calls.at(-1)[1]
            expect(payload).not.toHaveProperty('grading_part_assessment_mode')
            expect(payload).not.toHaveProperty('grading_part_other_assessment_mode')
            if (mode === 'weighted') expect(payload.grading_part_weight).toBe(3)
            else expect(payload).not.toHaveProperty('grading_part_weight')
        } finally { vi.unstubAllGlobals() }
    })

    it.each(['points', 'weighted'])('saves and restores individual point weighting %s on the part', async (mode) => {
        const methods = (Entries as any).methods
        const ctx: any = { activeAreaId: 10, gradingParts: [], gradingPartWeightValid: true,
            closeGradingPartDialog: methods.closeGradingPartDialog, notifyError: vi.fn() }
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { id: 20, ...payload } } }))
        vi.stubGlobal('axios', { put })
        try {
            methods.openEditGradingPartDialog.call(ctx, { gradingPartId: 20, name: 'Tests', allowed_entry_types: 'points', points_assessment_mode: 'individual' })
            ctx.gradingPartForm.individual_points_weighting_mode = mode
            await methods.saveGradingPart.call(ctx)
            expect(put.mock.calls.at(-1)[1].individual_points_weighting_mode).toBe(mode)
            const saved = { ...ctx.gradingParts[0], gradingPartId: 20 }
            methods.openEditGradingPartDialog.call(ctx, saved)
            expect(ctx.gradingPartForm.individual_points_weighting_mode).toBe(mode)
            ctx.gradingPartForm.individual_points_weighting_mode = mode === 'points' ? 'weighted' : 'points'
            methods.closeGradingPartDialog.call(ctx)
            methods.openEditGradingPartDialog.call(ctx, saved)
            expect(ctx.gradingPartForm.individual_points_weighting_mode).toBe(mode)
            ctx.gradingPartForm.points_assessment_mode = 'overall'
            await methods.saveGradingPart.call(ctx)
            expect(put.mock.calls.at(-1)[1]).not.toHaveProperty('individual_points_weighting_mode')
        } finally { vi.unstubAllGlobals() }
    })

    it('saves and restores the weight under Andere Beurteilung for points', async () => {
        const methods = (Entries as any).methods
        const entry = entryFixture({ properties_mode: 'points', teaching_entry_grading_part_id: 20, grading_part_assessment_mode: 'other' })
        const ctx: any = { calculationDialogHasPartAssessment: true, calculationDialogOverallPart: { id: 20 },
            replaceGradingEntry: vi.fn(), closeCalculationDialog: methods.closeCalculationDialog, notifyError: vi.fn() }
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { ...entry, ...payload } } }))
        vi.stubGlobal('axios', { put })
        try {
            methods.openCalculationDialog.call(ctx, entry)
            ctx.calculationDialogPartOtherAssessmentMode = 'weighted'
            expect((Entries as any).computed.calculationDialogUsesPartWeight.call(ctx)).toBe(true)
            for (const invalid of ['0', '-2', '1,5', '', true]) {
                ctx.calculationDialogPartWeight = invalid
                await methods.saveCalculationDialog.call(ctx)
                expect(put).not.toHaveBeenCalled()
                expect(ctx.calculationDialogErrors.grading_part_weight).toBeTruthy()
            }
            ctx.calculationDialogPartWeight = '6'
            await methods.saveCalculationDialog.call(ctx)
            expect(put).toHaveBeenCalledWith(expect.any(String), {
                grading_part_assessment_mode: 'other', grading_part_other_assessment_mode: 'weighted', grading_part_weight: 6,
            })
            const saved = ctx.replaceGradingEntry.mock.calls[0][0]
            methods.openCalculationDialog.call(ctx, saved)
            expect(ctx.calculationDialogPartOtherAssessmentMode).toBe('weighted')
            expect(ctx.calculationDialogPartWeight).toBe(6)
            expect(methods.entryWeightLabel(saved, 2)).toBe('6')
            ctx.calculationDialogPartOtherAssessmentMode = 'points'
            expect((Entries as any).computed.calculationDialogUsesPartWeight.call(ctx)).toBe(false)
            await methods.saveCalculationDialog.call(ctx)
            expect(put.mock.calls.at(-1)[1]).not.toHaveProperty('grading_part_weight')
        } finally { vi.unstubAllGlobals() }
    })

    it('uses distinct overview symbols for the saved plus-minus assessment methods', () => {
        const symbol = (Entries as any).methods.entryAssessmentSymbol
        const entry = entryFixture({ properties_mode: 'plus_minus', grading_part_assessment_mode: 'other' })
        const rounding = symbol({ ...entry, grading_part_other_assessment_mode: 'balance_rounding' })
        const adjustment = symbol({ ...entry, grading_part_other_assessment_mode: 'balance_adjustment' })
        expect(rounding.icon).toBe('mdi-arrow-up-down-bold')
        expect(rounding.label).toContain('Gesamtbeurteilung aufrunden')
        expect(adjustment.icon).toBe('mdi-plus-minus')
        expect(adjustment.label).toContain('überschüssigem Plus oder Minus')
        for (const overrides of [{ grading_part_assessment_mode: 'weighted' }, { properties_mode: 'points' }, { grading_part_other_assessment_mode: null }]) {
            expect(symbol({ ...entry, grading_part_other_assessment_mode: 'balance_adjustment', ...overrides })).toBeNull()
        }
    })

    it('saves decimal surplus adjustments and restores them after closing without saving', async () => {
        const methods = (Entries as any).methods
        const entry = entryFixture({ properties_mode: 'plus_minus', teaching_entry_grading_part_id: 20, grading_part_assessment_mode: 'other' })
        const ctx: any = { calculationDialogHasPartAssessment: true, replaceGradingEntry: vi.fn(), closeCalculationDialog: methods.closeCalculationDialog, notifyError: vi.fn() }
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { ...entry, ...payload } } }))
        vi.stubGlobal('axios', { put })
        try {
            methods.openCalculationDialog.call(ctx, entry)
            ctx.calculationDialogPartOtherAssessmentMode = 'balance_adjustment'
            ctx.calculationDialogPlusAdjustment = '0,25'
            ctx.calculationDialogMinusAdjustment = '0,5'
            await methods.saveCalculationDialog.call(ctx)
            expect(put).toHaveBeenCalledWith(expect.any(String), {
                grading_part_assessment_mode: 'other', grading_part_other_assessment_mode: 'balance_adjustment',
                grading_part_plus_adjustment: 0.25, grading_part_minus_adjustment: 0.5,
            })
            const saved = ctx.replaceGradingEntry.mock.calls[0][0]
            methods.openCalculationDialog.call(ctx, saved)
            expect(ctx.calculationDialogPlusAdjustment).toBe(0.25)
            expect(ctx.calculationDialogMinusAdjustment).toBe(0.5)
            ctx.calculationDialogPlusAdjustment = '9,5'
            methods.closeCalculationDialog.call(ctx)
            methods.openCalculationDialog.call(ctx, saved)
            expect(ctx.calculationDialogPlusAdjustment).toBe(0.25)
            ctx.calculationDialogPartOtherAssessmentMode = 'balance_rounding'
            await methods.saveCalculationDialog.call(ctx)
            expect(put.mock.calls.at(-1)[1]).not.toHaveProperty('grading_part_plus_adjustment')
            expect(put.mock.calls.at(-1)[1]).not.toHaveProperty('grading_part_minus_adjustment')
        } finally { vi.unstubAllGlobals() }
    })

    it.each([null, '', '-0,1', 'invalid', Infinity, true])('blocks invalid adjustment %s in either field', async (invalid) => {
        const methods = (Entries as any).methods
        const entry = entryFixture({ properties_mode: 'plus_minus', teaching_entry_grading_part_id: 20,
            grading_part_assessment_mode: 'other', grading_part_other_assessment_mode: 'balance_adjustment' })
        const ctx: any = { calculationDialogHasPartAssessment: true }
        const put = vi.fn()
        vi.stubGlobal('axios', { put })
        try {
            for (const [plus, minus] of [[invalid, 0], [0, invalid]]) {
                methods.openCalculationDialog.call(ctx, entry)
                ctx.calculationDialogPlusAdjustment = plus
                ctx.calculationDialogMinusAdjustment = minus
                await methods.saveCalculationDialog.call(ctx)
                expect(ctx.calculationDialogErrors.grading_part_plus_adjustment).toBeTruthy()
                expect(put).not.toHaveBeenCalled()
            }
        } finally { vi.unstubAllGlobals() }
    })

    it('flags incomplete adjustments while accepting zero and decimal values', () => {
        const entry = entryFixture({ properties_mode: 'plus_minus', teaching_entry_grading_part_id: 20,
            grading_part_assessment_mode: 'other', grading_part_other_assessment_mode: 'balance_adjustment',
            grading_part_plus_adjustment: 0, grading_part_minus_adjustment: 0.25 })
        const ctx = { gradingParts: [], calculationEntries: [entry] }
        expect((Entries as any).methods.entryCalculationIssue.call(ctx, entry)).toBe('')
        entry.grading_part_minus_adjustment = null
        expect((Entries as any).methods.entryCalculationIssue.call(ctx, entry)).toContain('Kommazahlen')
    })

    it('saves the combined plus-minus rounding option and preserves it across reopening', async () => {
        const methods = (Entries as any).methods
        const entry = entryFixture({ properties_mode: 'plus_minus', teaching_entry_grading_part_id: 20, grading_part_assessment_mode: 'other' })
        const ctx: any = { calculationDialogHasPartAssessment: true, replaceGradingEntry: vi.fn(), closeCalculationDialog: methods.closeCalculationDialog, notifyError: vi.fn() }
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { ...entry, ...payload } } }))
        vi.stubGlobal('axios', { put })
        try {
            methods.openCalculationDialog.call(ctx, entry)
            ctx.calculationDialogPartOtherAssessmentMode = 'balance_rounding'
            await methods.saveCalculationDialog.call(ctx)
            expect(put).toHaveBeenCalledWith(expect.any(String), { grading_part_assessment_mode: 'other', grading_part_other_assessment_mode: 'balance_rounding' })
            const saved = ctx.replaceGradingEntry.mock.calls[0][0]
            methods.openCalculationDialog.call(ctx, saved)
            expect(ctx.calculationDialogPartOtherAssessmentMode).toBe('balance_rounding')
            ctx.calculationDialogPartOtherAssessmentMode = null
            methods.closeCalculationDialog.call(ctx)
            methods.openCalculationDialog.call(ctx, saved)
            expect(ctx.calculationDialogPartOtherAssessmentMode).toBe('balance_rounding')
            methods.openCalculationDialog.call(ctx, { ...saved, properties_mode: 'points' })
            expect(ctx.calculationDialogPartOtherAssessmentMode).toBeNull()
        } finally { vi.unstubAllGlobals() }
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/settings/components/Entries.vue'), 'utf8')
        expect(source).toContain('<v-btn-toggle v-if="calculationDialogPartAssessmentMode === \'other\' && calculationDialogEntry?.properties_mode === \'plus_minus\'"')
        expect(source).toContain('Mehr Plus als Minus: Gesamtbeurteilung aufrunden')
        expect(source).toContain('Mehr Minus als Plus: Gesamtbeurteilung abrunden')
    })

    it('hides Nach Punkten entirely for types without the Punkte property', () => {
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/settings/components/Entries.vue'), 'utf8')
        expect(source).toContain('<v-btn-toggle v-if="!calculationDialogIndividualPointWeighting && calculationDialogPartAssessmentMode === \'other\' && calculationDialogEntry?.properties_mode === \'points\'"')
        expect(source).not.toContain('„Nach Punkten“ ist nur für Eintragstypen')
    })

    it.each(['plus_minus', 'fixed'])('does not restore or submit Nach Punkten for non-point mode %s', async (mode) => {
        const methods = (Entries as any).methods
        const entry = entryFixture({ properties_mode: mode, fixed_properties: ['1', '2', '3', '4', '5'], teaching_entry_grading_part_id: 20,
            grading_part_assessment_mode: 'other', grading_part_other_assessment_mode: 'points' })
        const ctx: any = { calculationDialogHasPartAssessment: true, replaceGradingEntry: vi.fn(), closeCalculationDialog: methods.closeCalculationDialog, notifyError: vi.fn() }
        const put = vi.fn().mockResolvedValue({ data: { data: entry } })
        vi.stubGlobal('axios', { put })
        try {
            methods.openCalculationDialog.call(ctx, entry)
            expect(ctx.calculationDialogPartOtherAssessmentMode).toBeNull()
            ctx.calculationDialogPartOtherAssessmentMode = 'points'
            await methods.saveCalculationDialog.call(ctx)
            expect(put).toHaveBeenCalledWith(expect.any(String), { grading_part_assessment_mode: 'other' })
        } finally { vi.unstubAllGlobals() }
    })

    it('saves and restores Nach Punkten only for Andere Beurteilung', async () => {
        const methods = (Entries as any).methods
        const entry = entryFixture({ properties_mode: 'points', teaching_entry_grading_part_id: 20 })
        const ctx: any = { calculationDialogHasPartAssessment: true, calculationDialogOverallPart: { id: 20 }, replaceGradingEntry: vi.fn(), closeCalculationDialog: methods.closeCalculationDialog, notifyError: vi.fn() }
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { ...entry, ...payload } } }))
        vi.stubGlobal('axios', { put })
        try {
            methods.openCalculationDialog.call(ctx, entry)
            expect(ctx.calculationDialogPartOtherAssessmentMode).toBeNull()
            ctx.calculationDialogPartAssessmentMode = 'other'
            ctx.calculationDialogPartOtherAssessmentMode = 'points'
            await methods.saveCalculationDialog.call(ctx)
            expect(put).toHaveBeenCalledWith(expect.any(String), { grading_part_assessment_mode: 'other', grading_part_other_assessment_mode: 'points' })
            const saved = ctx.replaceGradingEntry.mock.calls[0][0]
            methods.openCalculationDialog.call(ctx, saved)
            expect(ctx.calculationDialogPartOtherAssessmentMode).toBe('points')
            ctx.calculationDialogPartOtherAssessmentMode = null
            methods.closeCalculationDialog.call(ctx)
            methods.openCalculationDialog.call(ctx, saved)
            expect(ctx.calculationDialogPartOtherAssessmentMode).toBe('points')
            ctx.calculationDialogPartAssessmentMode = 'weighted'
            await methods.saveCalculationDialog.call(ctx)
            expect(put.mock.calls.at(-1)[1]).not.toHaveProperty('grading_part_other_assessment_mode')
        } finally { vi.unstubAllGlobals() }
    })

    it('shows the stored short code before entry details without an internal weight', () => {
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/settings/components/Entries.vue'), 'utf8')
        const card = source.slice(source.indexOf('<ul v-if="area.entries.length"'), source.indexOf('</ul>', source.indexOf('<ul v-if="area.entries.length"')))
        expect(card.indexOf('class="calculation-entry-code"')).toBeLessThan(card.indexOf('class="calculation-entry-details"'))
        expect(card).toContain('{{ entry.short_name }}')
        expect(card).not.toContain('entryWeightLabel')
    })

    it.each([
        [{}, 3, '1'], [{ grading_part_weight: 6, grading_part_assessment_mode: 'weighted' }, 3, '6'],
        [{ grading_part_weight: 4 }, 2, '4'], [{ grading_part_weight: 6, grading_part_assessment_mode: 'other' }, 3, ''],
        [{ grading_part_weight: 6 }, 1, ''],
    ])('shows the saved internal weight %j for a part with %s types', (entry, count, label) => {
        expect((Entries as any).methods.entryWeightLabel(entry, count)).toBe(label)
    })

    it('offers part assessment only when multiple entry types belong to the same part', () => {
        const entry = entryFixture({ teaching_entry_grading_part_id: 20 })
        const ctx: any = { calculationDialogEntry: entry, calculationEntries: [entry] }
        const enabled = (Entries as any).computed.calculationDialogHasPartAssessment
        expect(enabled.call(ctx)).toBe(false)
        ctx.calculationEntries.push(entryFixture({ id: 2, teaching_entry_grading_part_id: 30 }))
        expect(enabled.call(ctx)).toBe(false)
        ctx.calculationEntries.push(entryFixture({ id: 3, teaching_entry_grading_part_id: 20 }))
        expect(enabled.call(ctx)).toBe(true)
        ctx.calculationDialogEntry = entryFixture()
        expect(enabled.call(ctx)).toBe(false)
    })

    it('marks previously saved fractional internal weights as requiring correction', () => {
        const entry = entryFixture({ properties_mode: 'plus_minus', teaching_entry_grading_part_id: 20, grading_part_weight: 2.5 })
        const ctx = { gradingParts: [], calculationEntries: [entry, entryFixture({ id: 2, teaching_entry_grading_part_id: 20 })] }
        expect((Entries as any).methods.entryCalculationIssue.call(ctx, entry)).toContain('positive ganze Zahl')
        entry.grading_part_weight = 3
        expect((Entries as any).methods.entryCalculationIssue.call(ctx, entry)).toBe('')
    })

    it.each(['fixed', 'plus_minus', 'points'])('saves internal weighting for %s without adding unrelated calculation settings', async (propertyMode) => {
        const methods = (Entries as any).methods
        const entry = entryFixture({ properties_mode: propertyMode, fixed_properties: ['1', '2', '3', '4', '5'], teaching_entry_grading_part_id: 20 })
        const ctx: any = { calculationDialogHasPartAssessment: true, calculationDialogOverallPart: propertyMode === 'points' ? { id: 20 } : null,
            replaceGradingEntry: vi.fn(), closeCalculationDialog: methods.closeCalculationDialog, notifyError: vi.fn() }
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { ...entry, ...payload } } }))
        vi.stubGlobal('axios', { put })
        try {
            methods.openCalculationDialog.call(ctx, entry)
            expect(ctx.calculationDialogPartWeight).toBe(1)
            expect(ctx.calculationDialogPartAssessmentMode).toBe('weighted')
            ctx.calculationDialogPartWeight = '3'
            await methods.saveCalculationDialog.call(ctx)
            expect(put).toHaveBeenCalledWith(expect.any(String), { grading_part_assessment_mode: 'weighted', grading_part_weight: 3 })
            const saved = ctx.replaceGradingEntry.mock.calls[0][0]
            methods.openCalculationDialog.call(ctx, saved)
            expect(ctx.calculationDialogPartWeight).toBe(3)
            ctx.calculationDialogPartWeight = 10
            methods.closeCalculationDialog.call(ctx)
            methods.openCalculationDialog.call(ctx, saved)
            expect(ctx.calculationDialogPartWeight).toBe(3)
            ctx.calculationDialogPartAssessmentMode = 'other'
            await methods.saveCalculationDialog.call(ctx)
            expect(put).toHaveBeenLastCalledWith(expect.any(String), { grading_part_assessment_mode: 'other' })
        } finally { vi.unstubAllGlobals() }
    })

    it.each(['', '0', '-1', '2,5', '2.5', '1,0001', 'Infinity'])('blocks invalid internal weighting %s', async (weight) => {
        const ctx: any = { calculationDialogHasPartAssessment: true, calculationDialogPartAssessmentMode: 'weighted', calculationDialogPartWeight: weight }
        expect((Entries as any).computed.calculationDialogPartWeightError.call(ctx)).toContain('positive ganze Zahl')
        const put = vi.fn()
        vi.stubGlobal('axios', { put })
        try {
            await (Entries as any).methods.saveCalculationDialog.call(ctx)
            expect(put).not.toHaveBeenCalled()
            expect(ctx.calculationDialogErrors.grading_part_weight[0]).toContain('positive ganze Zahl')
        } finally { vi.unstubAllGlobals() }
    })

    it.each([
        [{ properties_mode: 'plus', allows_maximum_plus: false }, true],
        [{ properties_mode: 'plus', allows_maximum_plus: true, maximum_plus_grading_mode: 'standard_percentage' }, false],
        [{ properties_mode: 'plus', allows_maximum_plus: false, maximum_plus_grade_thresholds: { 1: 8, 2: 6, 3: 4, 4: 2 } }, false],
        [{ properties_mode: 'plus', maximum_plus_grade_thresholds: { 1: 8.5, 2: 6, 3: 4, 4: 2 } }, true],
        [{ properties_mode: 'plus_minus' }, false],
        [{ properties_mode: 'fixed', fixed_properties: ['1', '2', '3', '4', '5'] }, false],
        [{ properties_mode: 'points', maximum_points: 20 }, true],
        [{ properties_mode: 'points', maximum_points: 20, points_grade_thresholds: { 1: 18, 2: 15, 3: 12, 4: 10 } }, false],
        [{ properties_mode: 'points', maximum_points: 10, points_grade_thresholds: { 1: 18, 2: 15, 3: 12, 4: 10 } }, true],
    ])('flags missing calculation configuration for %j: %s', (settings, incomplete) => {
        expect(Boolean((Entries as any).methods.entryCalculationIssue.call({ gradingParts: [], calculationEntries: [] }, entryFixture(settings)))).toBe(incomplete)
    })

    it('checks free value mappings and the active thresholds while leaving special codes optional', () => {
        const entry = entryFixture({ properties_mode: 'free', fixed_properties: ['erledigt', 'nicht erledigt'], free_grading_mode: 'points',
            enabled_special_properties: ['NA', 'VL', 'F'], property_evaluations: [{ property: 'erledigt', evaluation: 'positive' }],
            free_points_grade_thresholds: { 1: 2.5, 2: 1, 3: 0, 4: -1 } })
        const issue = (Entries as any).methods.entryCalculationIssue
        const ctx = { gradingParts: [], calculationEntries: [entry] }
        expect(issue.call(ctx, entry)).toContain('Wertezuordnung')
        entry.property_evaluations.push({ property: 'nicht erledigt', evaluation: 'ignored' })
        expect(issue.call(ctx, entry)).toBe('')
        entry.free_grading_mode = 'deficit_points'
        expect(issue.call(ctx, entry)).toContain('alle vier')
        Object.assign(entry, { free_deficit_grade_thresholds: { 1: 0, 2: 0.5, 3: 1, 4: 2 } })
        expect(issue.call(ctx, entry)).toBe('')
    })

    it('uses overall thresholds for child warnings and clears warnings after the shared configuration is complete', () => {
        const entry = entryFixture({ properties_mode: 'points', maximum_points: 20, teaching_entry_grading_part_id: 20 })
        const part: any = { id: 20, name: 'Gesamt', allowed_entry_types: 'points', points_assessment_mode: 'overall' }
        const ctx = { gradingParts: [part], calculationEntries: [entry] }
        const methods = (Entries as any).methods
        expect(methods.entryCalculationIssue.call(ctx, entry)).toContain('alle vier')
        expect(methods.gradingPartCalculationIssue.call(ctx, { ...part, gradingPartId: 20, entries: [entry] })).toContain('alle vier')
        part.overall_points_grade_thresholds = { 1: 18, 2: 15, 3: 12, 4: 10 }
        expect(methods.entryCalculationIssue.call(ctx, entry)).toBe('')
        expect(methods.gradingPartCalculationIssue.call(ctx, { ...part, gradingPartId: 20, entries: [entry] })).toBe('')
        entry.maximum_points = 0
        expect(methods.entryCalculationIssue.call(ctx, entry)).toContain('maximale Punktzahl')
        expect(methods.gradingPartCalculationIssue.call(ctx, { ...part, gradingPartId: 20, entries: [entry] })).toContain('Höchstpunktzahl')
    })

    it('flags an unconfigured overall part but not an empty optional ordinary part', () => {
        const method = (Entries as any).methods.gradingPartCalculationIssue
        const ctx = { gradingParts: [], calculationEntries: [] }
        expect(method.call(ctx, { id: 20, entries: [], allowed_entry_types: 'all', is_required: false })).toBe('')
        expect(method.call(ctx, { id: 20, entries: [], allowed_entry_types: 'points', points_assessment_mode: 'overall' })).toContain('zugeordnete Punktetypen')
    })

    it('aggregates child configuration failures on the parent card', () => {
        const entry = entryFixture({ name: 'Auftrag', properties_mode: 'plus', allows_maximum_plus: false })
        const ctx = { gradingParts: [], calculationEntries: [entry] }
        expect((Entries as any).methods.gradingPartCalculationIssue.call(ctx, { id: 20, entries: [entry] })).toContain('Auftrag:')
        Object.assign(entry, { maximum_plus_grade_thresholds: { 1: 8, 2: 6, 3: 4, 4: 2 } })
        expect((Entries as any).methods.gradingPartCalculationIssue.call(ctx, { id: 20, entries: [entry] })).toBe('')
    })

    it('shows overall assessment for assigned point entries and prevents individual threshold changes', async () => {
        const computed = (Entries as any).computed
        const part = { id: 20, name: 'Gesamt', allowed_entry_types: 'points', points_assessment_mode: 'overall' }
        const entry = entryFixture({ properties_mode: 'points', teaching_entry_grading_part_id: 20, maximum_points: 15 })
        const ctx: any = { gradingParts: [part], calculationDialogEntry: entry, calculationDialogPointThresholds: { 1: 13, 2: 11, 3: 9, 4: 8 } }
        ctx.calculationDialogOverallPart = computed.calculationDialogOverallPart.call(ctx)
        expect(ctx.calculationDialogOverallPart).toBe(part)
        expect(computed.calculationDialogUsesPoints.call(ctx)).toBe(false)
        expect(computed.calculationDialogPointThresholdError.call({ ...ctx, calculationDialogUsesPoints: false })).toBe('')
        const put = vi.fn()
        vi.stubGlobal('axios', { put })
        try {
            await (Entries as any).methods.saveCalculationDialog.call(ctx)
            ;(Entries as any).methods.applyStandardPointThresholds.call(ctx)
            expect(put).not.toHaveBeenCalled()
            expect(ctx.calculationDialogPointThresholds).toEqual({ 1: 13, 2: 11, 3: 9, 4: 8 })
        } finally { vi.unstubAllGlobals() }
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/settings/components/Entries.vue'), 'utf8')
        expect(source).toContain('<section v-if="calculationDialogOverallPart"')
        expect(source).not.toContain('Punkte in Noten umrechnen')
        expect(source).toContain('id="entry-overall-grading-title" class="text-h5 font-weight-bold">Gesamtbeurteilung</h3>')
    })

    it.each([
        ['points', 20, 'points', 'individual'], ['points', null, 'points', 'overall'],
        ['points', 30, 'points', 'overall'], ['points', 20, 'all', 'overall'], ['plus', 20, 'points', 'overall'],
    ])('does not suppress individual grading for entry mode %s in part %s with %s / %s', (mode, assigned, allowed, assessment) => {
        const ctx: any = { gradingParts: [{ id: 20, allowed_entry_types: allowed, points_assessment_mode: assessment }],
            calculationDialogEntry: entryFixture({ properties_mode: mode, teaching_entry_grading_part_id: assigned }) }
        ctx.calculationDialogOverallPart = (Entries as any).computed.calculationDialogOverallPart.call(ctx)
        expect(ctx.calculationDialogOverallPart).toBeNull()
        expect((Entries as any).computed.calculationDialogUsesPoints.call(ctx)).toBe(mode === 'points')
    })

    it('sums maxima only from point types assigned to the edited grading part', () => {
        const calculationEntries = [
            entryFixture({ id: 1, properties_mode: 'points', maximum_points: 12.5, teaching_entry_grading_part_id: 20 }),
            entryFixture({ id: 2, properties_mode: 'points', maximum_points: 7.5, teaching_entry_grading_part_id: 20 }),
            entryFixture({ id: 3, properties_mode: 'points', maximum_points: 100, teaching_entry_grading_part_id: 30 }),
            entryFixture({ id: 4, properties_mode: 'plus', maximum_points: 100, teaching_entry_grading_part_id: 20 }),
        ]
        const maximum = (Entries as any).computed.gradingPartOverallMaximumPoints
        expect(maximum.call({ editingGradingPartId: 20, calculationEntries })).toBe(20)
        expect(maximum.call({ editingGradingPartId: null, calculationEntries })).toBe(0)
    })

    it('generates editable overall thresholds from the total maximum and saves decimal commas', async () => {
        const methods = (Entries as any).methods
        const ctx: any = { activeAreaId: 10, gradingParts: [], gradingPartWeightValid: true,
            gradingPartOverallMaximumPoints: 20, closeGradingPartDialog: methods.closeGradingPartDialog, notifyError: vi.fn() }
        const part = { gradingPartId: 20, name: 'Tests', allowed_entry_types: 'points', points_assessment_mode: 'overall' }
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { id: 20, ...payload } } }))
        vi.stubGlobal('axios', { put })
        try {
            methods.openEditGradingPartDialog.call(ctx, part)
            methods.applyStandardOverallPointThresholds.call(ctx)
            expect(ctx.gradingPartOverallThresholds).toEqual({ 1: 18, 2: 15, 3: 13, 4: 10 })
            ctx.gradingPartOverallThresholds[1] = '18,25'
            expect((Entries as any).computed.gradingPartOverallThresholdError.call(ctx)).toBe('')
            await methods.saveGradingPart.call(ctx)
            expect(put).toHaveBeenCalledWith(expect.any(String), expect.objectContaining({
                overall_points_grade_thresholds: { 1: 18.25, 2: 15, 3: 13, 4: 10 },
            }))
            const saved = { ...ctx.gradingParts[0], gradingPartId: 20 }
            methods.openEditGradingPartDialog.call(ctx, saved)
            expect(ctx.gradingPartOverallThresholds[1]).toBe(18.25)
            ctx.gradingPartOverallThresholds[1] = 19
            methods.closeGradingPartDialog.call(ctx)
            methods.openEditGradingPartDialog.call(ctx, saved)
            expect(ctx.gradingPartOverallThresholds[1]).toBe(18.25)
            expect((Entries as any).computed.gradingPartOverallFailingGradeLabel.call(ctx)).toBe('Weniger als 10 Punkte')
        } finally { vi.unstubAllGlobals() }
    })

    it.each([
        [{ 1: 21, 2: 15, 3: 12, 4: 10 }, 'zwischen'],
        [{ 1: 20, 2: 20, 3: 12, 4: 10 }, 'kleiner'],
        [{ 1: null, 2: 15, 3: 12, 4: 10 }, 'alle vier'],
        [{ 1: 20, 2: 15, 3: 12, 4: -1 }, 'zwischen'],
    ])('rejects invalid overall grade thresholds %j', async (thresholds, message) => {
        const ctx: any = { activeAreaId: 10, gradingPartWeightValid: true, gradingPartOverallMaximumPoints: 20,
            gradingPartForm: { name: 'Tests', allowed_entry_types: 'points', points_assessment_mode: 'overall' }, gradingPartOverallThresholds: thresholds }
        ctx.gradingPartOverallThresholdError = (Entries as any).computed.gradingPartOverallThresholdError.call(ctx)
        expect(ctx.gradingPartOverallThresholdError).toContain(message)
        const put = vi.fn()
        vi.stubGlobal('axios', { put })
        try {
            await (Entries as any).methods.saveGradingPart.call(ctx)
            expect(put).not.toHaveBeenCalled()
            expect(ctx.gradingPartFormErrors.overall_points_grade_thresholds).toEqual([ctx.gradingPartOverallThresholdError])
        } finally { vi.unstubAllGlobals() }
    })

    it('allows creating an empty overall part before assigning its point types', async () => {
        const methods = (Entries as any).methods
        const ctx: any = { activeAreaId: 10, gradingParts: [], gradingPartWeightValid: true, gradingPartOverallMaximumPoints: 0,
            closeGradingPartDialog: methods.closeGradingPartDialog, notifyError: vi.fn() }
        const post = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { id: 20, ...payload } } }))
        vi.stubGlobal('axios', { post })
        try {
            methods.openCreateGradingPartDialog.call(ctx)
            Object.assign(ctx.gradingPartForm, { name: 'Tests', allowed_entry_types: 'points', points_assessment_mode: 'overall' })
            expect((Entries as any).computed.gradingPartOverallThresholdError.call(ctx)).toBe('')
            methods.applyStandardOverallPointThresholds.call(ctx)
            expect(ctx.gradingPartOverallThresholds[1]).toBeNull()
            await methods.saveGradingPart.call(ctx)
            expect(post).toHaveBeenCalledWith(expect.any(String), expect.objectContaining({ overall_points_grade_thresholds: null }))
        } finally { vi.unstubAllGlobals() }
    })

    it.each([[13.125, '13,125'], [0.5, '0,5'], ['0,', '0,'], [null, null]])('displays decimal field value %s with a comma without changing text drafts', (value, expected) => {
        expect((Entries as any).methods.gradingNumberInput(value)).toBe(expected)
    })

    it('sorts relative grading parts by descending weight before fixed percentages without mutating their source', () => {
        const gradingParts = [
            { id: 1, teaching_entry_area_id: 10, weight: 1, fixed_percentage: 30 },
            { id: 2, teaching_entry_area_id: 10, weight: 4, fixed_percentage: null },
            { id: 3, teaching_entry_area_id: 10, weight: 6 },
            { id: 4, teaching_entry_area_id: 20, weight: 20 },
            { id: 5, teaching_entry_area_id: 10, weight: 4, fixed_percentage: null },
            { id: 6, teaching_entry_area_id: 10, weight: 2, fixed_percentage: 20 },
        ]
        const ctx = { gradingParts, activeAreaId: 10, calculationEntries: [] }
        expect((Entries as any).computed.calculationAreas.call(ctx).map((part) => part.gradingPartId)).toEqual([3, 2, 5, 1, 6])
        expect(gradingParts.map((part) => part.id)).toEqual([1, 2, 3, 4, 5, 6])
        gradingParts[1].weight = 8
        expect((Entries as any).computed.calculationAreas.call(ctx).map((part) => part.gradingPartId)).toEqual([2, 3, 5, 1, 6])
    })

    it.each([[{ weight: 6 }, '6'], [{ weight: 4 }, '4'], [{ weight: 1, fixed_percentage: 30 }, '30 %'], [{ weight: 1.5 }, '1,5']])('preserves existing weight formatting without claiming a weight on the main card %j', (part, expected) => {
        expect((Entries as any).methods.gradingPartWeightValue(part)).toBe(expected)
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/settings/components/Entries.vue'), 'utf8')
        expect(source).not.toContain('{{ gradingPartWeightValue(area) }}')
        expect(source).not.toContain(':aria-label="gradingPartWeightLabel(area)"')
        expect(source).toContain('icon="mdi-weight"')
    })

    it.each([null, '', '0', '-1', 'invalid', 'Infinity'])('requires a positive maximum for points: %s', async (maximum) => {
        const methods = (Entries as any).methods
        const ctx: any = { canSaveEntry: true, entryForm: entryFixture({ properties_mode: 'points', maximum_points: maximum }) }
        expect((Entries as any).computed.entryMaximumPointsError.call(ctx)).toContain('größer als 0')
        const put = vi.fn()
        vi.stubGlobal('axios', { put })
        try {
            await methods.saveEntry.call(ctx)
            expect(put).not.toHaveBeenCalled()
            expect(ctx.formErrors.maximum_points[0]).toContain('größer als 0')
        } finally { vi.unstubAllGlobals() }
    })

    it('saves and restores a decimal point maximum and clears it when switching away', async () => {
        const methods = (Entries as any).methods
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { id: 1, ...payload } } }))
        const ctx: any = { entries: [], canSaveEntry: true, normalizeShortName: methods.normalizeShortName, closeEditDialog: methods.closeEditDialog, notifyError: vi.fn() }
        vi.stubGlobal('axios', { put })
        try {
            methods.openEditDialog.call(ctx, entryFixture())
            methods.selectPropertyMode.call(ctx, 'points')
            ctx.entryForm.maximum_points = '12,5'
            expect((Entries as any).computed.entryMaximumPointsError.call(ctx)).toBe('')
            await methods.saveEntry.call(ctx)
            expect(put).toHaveBeenLastCalledWith(expect.any(String), expect.objectContaining({ properties_mode: 'points', maximum_points: 12.5, fixed_properties: [] }))
            methods.openEditDialog.call(ctx, ctx.entries[0])
            expect(ctx.entryForm.maximum_points).toBe(12.5)
            expect(methods.entryPropertyTypeLabel(ctx.entryForm)).toBe('Punkte · maximal 12,5')
            expect((Entries as any).computed.calculationDialogPropertyLabel.call({ calculationDialogEntry: ctx.entryForm })).toBe('Punkte · maximal 12,5')
            methods.selectPropertyMode.call(ctx, 'plus')
            await methods.saveEntry.call(ctx)
            expect(put).toHaveBeenLastCalledWith(expect.any(String), expect.objectContaining({ properties_mode: 'plus', maximum_points: null }))
        } finally { vi.unstubAllGlobals() }
    })

    it.each([[20, { 1: 18, 2: 15, 3: 13, 4: 10 }], [12.5, { 1: 11, 2: 9, 3: 8, 4: 6 }], [90, { 1: 79, 2: 68, 3: 56, 4: 45 }]])('calculates editable whole-point standard percentage thresholds for max %s', (maximum, expected) => {
        const methods = (Entries as any).methods
        const ctx: any = {}
        methods.openCalculationDialog.call(ctx, entryFixture({ properties_mode: 'points', maximum_points: maximum }))
        expect(ctx.calculationDialogPointThresholds).toEqual({ 1: null, 2: null, 3: null, 4: null })
        methods.applyStandardPointThresholds.call(ctx)
        expect(ctx.calculationDialogPointThresholds).toEqual(expected)
        expect((Entries as any).computed.calculationDialogPointThresholdError.call({ ...ctx, calculationDialogUsesPoints: true })).toBe('')
    })

    it('saves manually adjusted standard point thresholds and restores the saved version', async () => {
        const methods = (Entries as any).methods
        const entry = entryFixture({ properties_mode: 'points', maximum_points: 20 })
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { ...entry, ...payload } } }))
        const ctx: any = { replaceGradingEntry: vi.fn(), closeCalculationDialog: methods.closeCalculationDialog, notifyError: vi.fn() }
        vi.stubGlobal('axios', { put })
        try {
            methods.openCalculationDialog.call(ctx, entry)
            methods.applyStandardPointThresholds.call(ctx)
            ctx.calculationDialogPointThresholds[1] = '18,25'
            await methods.saveCalculationDialog.call(ctx)
            expect(put).toHaveBeenCalledWith(expect.any(String), { points_grade_thresholds: { 1: 18.25, 2: 15, 3: 13, 4: 10 } })
            const saved = ctx.replaceGradingEntry.mock.calls[0][0]
            methods.openCalculationDialog.call(ctx, saved)
            expect(ctx.calculationDialogPointThresholds[1]).toBe(18.25)
            ctx.calculationDialogPointThresholds[1] = 19
            methods.closeCalculationDialog.call(ctx)
            methods.openCalculationDialog.call(ctx, saved)
            expect(ctx.calculationDialogPointThresholds[1]).toBe(18.25)
        } finally { vi.unstubAllGlobals() }
    })

    it('requires manual correction if whole-point rounding produces identical thresholds for a small maximum', () => {
        const methods = (Entries as any).methods
        const ctx: any = {}
        methods.openCalculationDialog.call(ctx, entryFixture({ properties_mode: 'points', maximum_points: 2 }))
        methods.applyStandardPointThresholds.call(ctx)
        expect(ctx.calculationDialogPointThresholds).toEqual({ 1: 2, 2: 2, 3: 1, 4: 1 })
        expect((Entries as any).computed.calculationDialogPointThresholdError.call({ ...ctx, calculationDialogUsesPoints: true })).toContain('kleiner')
        ctx.calculationDialogPointThresholds = { 1: '1,75', 2: '1,5', 3: '1,25', 4: '1' }
        expect((Entries as any).computed.calculationDialogPointThresholdError.call({ ...ctx, calculationDialogUsesPoints: true })).toBe('')
    })

    it.each([
        [{ 1: 21, 2: 15, 3: 12, 4: 10 }, 'zwischen 0'],
        [{ 1: 17, 2: 15, 3: 12, 4: -1 }, 'zwischen 0'],
        [{ 1: 17, 2: 17, 3: 12, 4: 10 }, 'kleiner'],
        [{ 1: 10, 2: 12, 3: 15, 4: 17 }, 'kleiner'],
        [{ 1: null, 2: 15, 3: 12, 4: 10 }, 'alle vier'],
    ])('rejects invalid points thresholds %j', async (thresholds, message) => {
        const methods = (Entries as any).methods
        const ctx: any = {}
        methods.openCalculationDialog.call(ctx, entryFixture({ properties_mode: 'points', maximum_points: 20, points_grade_thresholds: thresholds }))
        const put = vi.fn()
        vi.stubGlobal('axios', { put })
        try {
            await methods.saveCalculationDialog.call(ctx)
            expect(put).not.toHaveBeenCalled()
            expect(ctx.calculationDialogErrors.points_grade_thresholds[0]).toContain(message)
        } finally { vi.unstubAllGlobals() }
    })

    it('shows all reserved codes with their assigned values, regardless of old selections', () => {
        const entry = entryFixture({ properties_mode: 'fixed', fixed_properties: ['1', '2', '3', '4', '5'], calculation_mode: 'grades',
            enabled_special_properties: ['NA', 'F'], property_evaluations: [{ property: 'F', evaluation: 'ignored' }, { property: 'VL', evaluation: 5 }],
        })
        const ctx = { calculationDialogEntry: entry, propertyEvaluationLabel: (Entries as any).methods.propertyEvaluationLabel }
        expect((Entries as any).computed.calculationDialogUsesStandardGrades.call(ctx)).toBe(true)
        const options = (Entries as any).computed.calculationDialogAdditionalProperties.call(ctx)
        expect(options.map((option) => option.value)).toEqual(['NA', 'VL', 'F'])
        expect(options[0].evaluation).toBe('')
        expect(options[1].evaluation).toBe('Note 5')
        expect(options[2].evaluation).toContain('Nicht berücksichtigen')
        expect((Entries as any).computed.calculationDialogAdditionalProperties.call({
            ...ctx, calculationDialogEntry: { ...entry, enabled_special_properties: [], property_evaluations: [] },
        }).map((option) => option.value)).toEqual(['NA', 'VL', 'F'])
    })

    it.each(['deficit_points', 'points'])('saves decimal comma thresholds for %s and preserves the inactive draft', async (mode) => {
        const methods = (Entries as any).methods
        const missing = { 1: '0', 2: '0,5', 3: '1,5', 4: '3,25' }
        const points = { 1: '8,5', 2: '6,25', 3: '4', 4: '-0,5' }
        const key = mode === 'deficit_points' ? 'free_deficit_grade_thresholds' : 'free_points_grade_thresholds'
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { ...entryFixture({ properties_mode: 'free' }), ...payload } } }))
        const ctx: any = { replaceGradingEntry: vi.fn(), closeCalculationDialog: methods.closeCalculationDialog, notifyError: vi.fn() }
        vi.stubGlobal('axios', { put })
        try {
            methods.openCalculationDialog.call(ctx, entryFixture({ properties_mode: 'free' }))
            expect(ctx.calculationDialogFreeGradingMode).toBe('deficit_points')
            ctx.calculationDialogFreeDeficitThresholds = missing
            ctx.calculationDialogFreePointThresholds = points
            ctx.calculationDialogFreeGradingMode = mode
            const thresholds = (Entries as any).computed.calculationDialogFreeThresholds.call(ctx)
            expect((Entries as any).computed.calculationDialogFreeThresholdError.call({ ...ctx, calculationDialogUsesFreeGrading: true, calculationDialogFreeThresholds: thresholds })).toBe('')
            await methods.saveCalculationDialog.call(ctx)
            expect(put).toHaveBeenCalledWith(expect.any(String), { free_grading_mode: mode,
                [key]: mode === 'deficit_points' ? { 1: 0, 2: 0.5, 3: 1.5, 4: 3.25 } : { 1: 8.5, 2: 6.25, 3: 4, 4: -0.5 },
            })
            expect(ctx.calculationDialogFreeDeficitThresholds).toEqual(missing)
            expect(ctx.calculationDialogFreePointThresholds).toEqual(points)
        } finally { vi.unstubAllGlobals() }
    })

    it.each([
        ['deficit_points', { 1: 0, 2: 0, 3: 2, 4: 3 }, 'größer'],
        ['deficit_points', { 1: -0.5, 2: 1, 3: 2, 4: 3 }, 'ab 0'],
        ['deficit_points', { 1: 3, 2: 2, 3: 1, 4: 0 }, 'größer'],
        ['points', { 1: 0, 2: 1, 3: 2, 4: 3 }, 'kleiner'],
        ['points', { 1: 3, 2: 2, 3: 2, 4: 0 }, 'kleiner'],
        ['points', { 1: 'x', 2: 2, 3: 1, 4: 0 }, 'Zahlen'],
        ['points', { 1: 3, 2: '', 3: 1, 4: 0 }, 'alle vier'],
    ])('blocks invalid %s thresholds %j', async (mode, thresholds, error) => {
        const methods = (Entries as any).methods
        const ctx: any = {}
        methods.openCalculationDialog.call(ctx, entryFixture({ properties_mode: 'free' }))
        ctx.calculationDialogFreeGradingMode = mode
        ctx.calculationDialogFreeDeficitThresholds = thresholds
        ctx.calculationDialogFreePointThresholds = thresholds
        const put = vi.fn()
        vi.stubGlobal('axios', { put })
        try {
            await methods.saveCalculationDialog.call(ctx)
            expect(put).not.toHaveBeenCalled()
            expect(Object.values(ctx.calculationDialogErrors).flat().join(' ')).toContain(error)
        } finally { vi.unstubAllGlobals() }
    })

    it('allows free grading for custom legacy choices and keeps draft changes isolated', () => {
        const methods = (Entries as any).methods
        const original = entryFixture({ fixed_properties: ['erledigt', 'nicht erledigt', 'teilweise'], free_grading_mode: 'points', free_points_grade_thresholds: { 1: 8.5, 2: 6, 3: 3, 4: 1 } })
        const ctx: any = {}
        methods.openCalculationDialog.call(ctx, original)
        expect((Entries as any).computed.calculationDialogUsesFreeGrading.call(ctx)).toBe(true)
        ctx.calculationDialogFreePointThresholds[1] = '10,5'
        expect(original.free_points_grade_thresholds[1]).toBe(8.5)
        methods.closeCalculationDialog.call(ctx)
        methods.openCalculationDialog.call(ctx, original)
        expect(ctx.calculationDialogFreePointThresholds[1]).toBe(8.5)
        for (const entry of [entryFixture({ properties_mode: 'plus' }), entryFixture({ fixed_properties: ['1', '2', '3', '4', '5'] })]) {
            expect((Entries as any).computed.calculationDialogUsesFreeGrading.call({ calculationDialogEntry: entry })).toBe(false)
        }
    })

    it('keeps decimal comma drafts while entering property values and saves numeric mappings', async () => {
        const methods = (Entries as any).methods
        const ctx: any = { entries: [], canSaveEntry: true, normalizeShortName: methods.normalizeShortName, closeEditDialog: methods.closeEditDialog, notifyError: vi.fn() }
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { id: 1, ...payload } } }))
        vi.stubGlobal('axios', { put })
        try {
            methods.openEditDialog.call(ctx, entryFixture({ properties_mode: 'free', fixed_properties: ['teilweise'] }))
            methods.setEntryPropertyValue.call(ctx, 'teilweise', '0,')
            expect(methods.entryPropertyValue.call(ctx, 'teilweise')).toBe('0,')
            methods.setEntryPropertyValue.call(ctx, 'teilweise', '0,25')
            expect((Entries as any).computed.entryPropertyValuesError.call({ ...ctx, editableEntryProperties: ['teilweise'] })).toBe('')
            await methods.saveEntry.call(ctx)
            expect(put).toHaveBeenCalledWith(expect.any(String), expect.objectContaining({ property_evaluations: [{ property: 'teilweise', evaluation: 0.25 }] }))
        } finally { vi.unstubAllGlobals() }
    })

    it('shows five contiguous standard-percentage bands with equal passing widths and clear boundaries', () => {
        const bands = (Entries as any).data().standardPercentageGrades
        expect(bands.map((band) => [band.min, band.max, band.grade])).toEqual([
            [87.5, 100, 1], [75, 87.5, 2], [62.5, 75, 3], [50, 62.5, 4], [0, 50, 5],
        ])
        expect(bands.filter((band) => band.grade < 5).every((band) => band.max - band.min === 12.5)).toBe(true)
        expect(bands.map((band) => (Entries as any).methods.standardPercentageRange(band))).toEqual([
            '87,5 % bis 100 %', '75 % bis unter 87,5 %', '62,5 % bis unter 75 %', '50 % bis unter 62,5 %', 'Unter 50 %',
        ])
        expect(bands.map((band) => band.label)).toEqual(['Sehr gut', 'Gut', 'Befriedigend', 'Genügend', 'Nicht genügend'])
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/settings/components/Entries.vue'), 'utf8')
        expect(source).toContain('<table v-if="calculationDialogMaximumPlusGradingMode === \'standard_percentage\'"')
        expect(source).toContain('v-for="band in standardPercentageGrades"')
    })

    it.each(['fixed', 'free', 'plus_minus', 'plus', 'points'])('does not send an editable list of reserved codes for %s', async (mode) => {
        const methods = (Entries as any).methods
        const original = entryFixture({
            properties_mode: mode, fixed_properties: mode === 'fixed' ? ['1', '2', '3', '4', '5'] : [],
            maximum_points: mode === 'points' ? 10 : null, enabled_special_properties: ['NA', 'F'],
        })
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { id: 1, ...payload } } }))
        const ctx: any = { entries: [], canSaveEntry: true, normalizeShortName: methods.normalizeShortName,
            closeEditDialog: methods.closeEditDialog, notifyError: vi.fn(),
        }
        vi.stubGlobal('axios', { put })
        try {
            methods.openEditDialog.call(ctx, original)
            await methods.saveEntry.call(ctx)
            expect(put).toHaveBeenCalledOnce()
            expect(put.mock.calls[0][1]).not.toHaveProperty('enabled_special_properties')
            if (mode === 'plus_minus') expect(put.mock.calls[0][1]).toHaveProperty('sign_scale', [])
            else expect(put.mock.calls[0][1]).not.toHaveProperty('sign_scale')
        } finally {
            vi.unstubAllGlobals()
        }
    })

    it('offers Plus und Minus while preserving a legacy Nur Plus entry during unrelated edits', async () => {
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            global: { stubs: { ItsGridBox: { template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true,
                'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        const original = entryFixture({ properties_mode: 'plus', allows_maximum_plus: true, maximum_plus: 8 })
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { id: 1, ...payload } } }))
        vi.stubGlobal('axios', { put })
        try {
            ;(wrapper.vm as any).openEditDialog(original)
            await wrapper.vm.$nextTick()
            expect(wrapper.find('v-btn[value="plus"]').exists()).toBe(false)
            expect(wrapper.find('v-btn[value="plus_minus"]').exists()).toBe(true)
            expect((wrapper.vm as any).entryForm.properties_mode).toBe('plus')
            expect(wrapper.text()).toContain('Bestehender Typ „Nur Plus“')
            const methods = (Entries as any).methods
            const ctx: any = { entries: [original], canSaveEntry: true, normalizeShortName: methods.normalizeShortName,
                closeEditDialog: methods.closeEditDialog, notifyError: vi.fn() }
            methods.openEditDialog.call(ctx, original)
            ctx.entryForm.description = 'Neue Beschreibung'
            await methods.saveEntry.call(ctx)
            expect(put).toHaveBeenCalledWith(expect.any(String), expect.objectContaining({ properties_mode: 'plus', allows_maximum_plus: true, maximum_plus: 8, description: 'Neue Beschreibung' }))
        } finally { wrapper.unmount(); vi.unstubAllGlobals() }
    })

    it('hides new free-input selection but preserves legacy free values during editing', async () => {
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            global: { stubs: { ItsGridBox: { template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true,
                'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        const original = entryFixture({ properties_mode: 'free', fixed_properties: ['+', '0', '~'],
            property_evaluations: [{ property: '~', evaluation: 0.5 }] })
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { id: 1, ...payload } } }))
        vi.stubGlobal('axios', { put })
        try {
            ;(wrapper.vm as any).openEditDialog(original)
            await wrapper.vm.$nextTick()
            expect(wrapper.find('v-btn[value="free"]').exists()).toBe(false)
            expect(wrapper.text()).toContain('Bestehender Typ „Freie Eingabe“')
            const methods = (Entries as any).methods
            const ctx: any = { entries: [original], canSaveEntry: true, normalizeShortName: methods.normalizeShortName,
                closeEditDialog: methods.closeEditDialog, notifyError: vi.fn() }
            methods.openEditDialog.call(ctx, original)
            ctx.entryForm.description = 'Neue Beschreibung'
            await methods.saveEntry.call(ctx)
            expect(put).toHaveBeenCalledWith(expect.any(String), expect.objectContaining({ properties_mode: 'free', fixed_properties: ['+', '0', '~'], property_evaluations: [{ property: '~', evaluation: 0.5 }] }))
            expect(methods.createEmptyEntry.call({ activeCategory: 'Benotung', activeAreaId: 10 }).properties_mode).toBe('fixed')
            expect(methods.createEmptyEntry.call({ activeCategory: 'Verhalten', activeAreaId: 10 }).properties_mode).toBe('free')
        } finally { wrapper.unmount(); vi.unstubAllGlobals() }
    })

    it.each([['single', null], ['fixed', 2], ['fixed', 3], ['unlimited', null]])('saves and restores planned standard grade occurrences %s through the part cog', async (mode, count) => {
        const methods = (Entries as any).methods
        const original = entryFixture({ properties_mode: 'fixed', fixed_properties: ['1', '2', '3', '4', '5'] })
        const part = { id: 20, gradingPartId: 20, name: 'Prüfung', entries: [original] }
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { ...part, ...payload }, entry_definitions: [{ ...original, standard_grade_occurrences: { mode, count } }] } }))
        const ctx: any = { activeAreaId: 10, entries: [original], gradingParts: [part], gradingPartWeightValid: true,
            closeGradingPartDialog: methods.closeGradingPartDialog, replaceGradingEntry: methods.replaceGradingEntry, gradingPartOccurrenceError: methods.gradingPartOccurrenceError, notifyError: vi.fn() }
        vi.stubGlobal('axios', { put })
        try {
            methods.openEditGradingPartDialog.call(ctx, part)
            methods.setGradingPartOccurrenceMode.call(ctx, ctx.gradingPartStandardOccurrences[0], mode)
            ctx.gradingPartStandardOccurrences[0].count = count
            await methods.saveGradingPart.call(ctx, true)
            expect(put).toHaveBeenCalledWith(expect.any(String), expect.objectContaining({ entry_standard_grade_occurrences: [{ entry_definition_id: 1, configuration: { mode, count } }] }))
            methods.openEditGradingPartDialog.call(ctx, { ...part, entries: ctx.entries })
            expect(ctx.gradingPartStandardOccurrences[0]).toMatchObject({ mode, count })
        } finally { vi.unstubAllGlobals() }
    })

    it.each([['single', 1, false], ['fixed', 1, true], ['unlimited', 1, true], ['single', 2, true], [null, 1, false]])('only offers the method choice for multiple planned notes (%s, %s types)', async (mode, count, choice) => {
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            global: { stubs: { ItsGridBox: { template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true,
                'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        try {
            ;(wrapper.vm as any).openEditGradingPartDialog({ gradingPartId: 20, name: 'Prüfung', entries: Array.from({ length: count }, (_, index) =>
                entryFixture({ id: index + 1, properties_mode: 'fixed', fixed_properties: ['1', '2', '3', '4', '5'], standard_grade_occurrences: mode ? { mode, count: mode === 'fixed' ? 2 : null } : null })) })
            await wrapper.vm.$nextTick()
            expect(wrapper.find('[aria-label="Berechnungsmethode"]').exists()).toBe(choice)
            if (!choice) expect(wrapper.text()).toContain('Die erfasste Note wird direkt übernommen')
        } finally { wrapper.unmount() }
    })

    it('shows occurrences only in the part cog and switches methods immediately', async () => {
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            global: { stubs: { ItsGridBox: { template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true, 'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        try {
            const entry = entryFixture({ properties_mode: 'fixed', fixed_properties: ['1', '2', '3', '4', '5'] })
            const vm = wrapper.vm as any
            vm.openEditDialog(entry)
            await vm.$nextTick()
            expect(wrapper.text()).not.toContain('Anzahl der Leistungsfeststellungen')
            vm.closeEditDialog()
            vm.openEditGradingPartDialog({ gradingPartId: 20, name: 'Prüfung', entries: [entry] })
            await vm.$nextTick()
            expect(wrapper.find('[aria-label="Anzahl der Leistungsfeststellungen"]').text()).toContain('Eine')
            expect(vm.gradingPartStandardOccurrences[0].mode).toBe('single')
            const occurrence = vm.gradingPartStandardOccurrences[0]
            vm.setGradingPartOccurrenceMode(occurrence, 'fixed')
            expect(occurrence.count).toBe(2)
            occurrence.count = 1
            await vm.$nextTick()
            expect(wrapper.find('[aria-label="Berechnungsmethode"]').exists()).toBe(true)
            expect(vm.gradingPartOccurrenceError(occurrence)).toContain('ab 2')
            occurrence.count = 3
            expect(vm.gradingPartOccurrenceError(occurrence)).toBe('')
            vm.setGradingPartOccurrenceMode(occurrence, 'single')
            await vm.$nextTick()
            expect(wrapper.find('[aria-label="Berechnungsmethode"]').exists()).toBe(false)
            vm.setGradingPartOccurrenceMode(occurrence, 'fixed')
            expect(occurrence.count).toBe(3)
        } finally { wrapper.unmount() }
    })

    it('renders grouped parts once, retains their controls and leaves other parts outside', async () => {
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({ areas: [{ id: 10, name: 'Unterstufe', grading_part_groups: [{ id: 'basis', name: 'Basisgruppe', part_ids: [20, 21] }] }], activeAreaId: 10, activeCategory: 'Berechnung',
                gradingParts: [20, 21, 22].map((id) => ({ id, teaching_entry_area_id: 10, name: `Teil ${id}` })), entries: [entryFixture({ teaching_entry_grading_part_id: 20 })] }),
            global: { stubs: { ItsGridBox: { template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true, 'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        try {
            const frame = wrapper.find('[aria-label="Gruppe Basisgruppe"]')
            expect(frame.findAll('.calculation-part-card')).toHaveLength(2)
            expect(frame.find('h3').text()).toBe('Basisgruppe')
            expect(frame.findAll('[aria-label="Zuordnung"]')).toHaveLength(2)
            expect(wrapper.find('[aria-label="Ungruppierte Benotungsteile"]').text()).toContain('Teil 22')
            expect(wrapper.get('[aria-label="Semesternote"]').findAll('.calculation-part-card')).toHaveLength(3)
            await frame.find('[aria-label="Einstellungen des Benotungsteils"]').trigger('click')
            expect((wrapper.vm as any).editingGradingPartId).toBe(20)
        } finally { wrapper.unmount() }
    })

    it('saves group renames and dissolution as structure without changing entries', async () => {
        const methods = (Entries as any).methods
        const group = { id: '18b12f8d-a9a2-4c09-bca4-664e89c6c941', name: 'Alt', part_ids: [20, 21] }
        const area = { id: 10, name: 'Unterstufe', grading_part_groups: [group] }
        const ctx: any = { areas: [area], activeAreaId: 10, gradingGroups: [group], openGradingGroupDialog: methods.openGradingGroupDialog, closeGradingGroupDialog: methods.closeGradingGroupDialog }
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { ...area, ...payload } } }))
        vi.stubGlobal('axios', { put })
        try {
            methods.openGradingGroupDialog.call(ctx, group)
            ctx.gradingGroupForm = { name: 'Basis', part_ids: [21, 22] }
            await methods.saveGradingGroup.call(ctx)
            expect(put.mock.calls.at(-1)[1]).toEqual({ name: 'Unterstufe', grading_part_groups: [{ id: group.id, name: 'Basis', parent_group_id: null, part_ids: [21, 22] }] })
            ctx.gradingGroups = ctx.areas[0].grading_part_groups
            methods.openDissolveGradingGroupDialog.call(ctx, ctx.gradingGroups[0])
            await methods.saveGradingGroup.call(ctx)
            expect(put.mock.calls.at(-1)[1]).toEqual({ name: 'Unterstufe', grading_part_groups: [] })
        } finally { vi.unstubAllGlobals() }
    })

    it('shows exactly N percentage fields only for fixed-count averages and preserves saved values', async () => {
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            global: { stubs: { ItsGridBox: { template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true, 'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        try {
            const vm = wrapper.vm as any
            vm.openEditGradingPartDialog({ gradingPartId: 20, name: 'Schularbeiten', points_assessment_mode: 'grade_mean', entries: [entryFixture({ fixed_properties: ['1', '2', '3', '4', '5'], standard_grade_occurrences: { mode: 'fixed', count: 3, mean: { mode: 'weighted', weights: [20, 30, 50] } } })] })
            await vm.$nextTick()
            const section = wrapper.get('[aria-label="Gewichtung der Arbeiten"]')
            expect(section.findAll('[label^="Arbeit "]')).toHaveLength(3)
            const occurrence = vm.gradingPartStandardOccurrences[0]
            expect(vm.gradingPartWeightTotal(occurrence)).toBe('100')
            expect(vm.gradingPartMeanError(occurrence)).toBe('')
            occurrence.mean_weights[2] = 49
            expect(vm.gradingPartMeanError(occurrence)).toContain('100 %')
            occurrence.mean_weights[2] = 'Infinity'
            expect(vm.gradingPartMeanError(occurrence)).toContain('endliche')
            occurrence.mean_weights[2] = null
            expect(vm.gradingPartMeanError(occurrence)).toContain('jede Arbeit')
            vm.gradingPartCalculationMethod = 'grade_each'
            await vm.$nextTick()
            expect(wrapper.find('[aria-label="Gewichtung der Arbeiten"]').exists()).toBe(false)
            vm.gradingPartCalculationMethod = 'grade_mean'
            vm.setGradingPartOccurrenceMode(occurrence, 'unlimited')
            await vm.$nextTick()
            expect(wrapper.find('[aria-label="Gewichtung der Arbeiten"]').exists()).toBe(false)
        } finally { wrapper.unmount() }
    })

    it.each([[2, [50, 50]], [3, [33.33, 33.33, 33.34]], [4, [25, 25, 25, 25]]])('prefills exactly 100 percent for %s works and preserves entered weights', (count, weights) => {
        const methods = (Entries as any).methods
        const occurrence = { count, mean_mode: 'equal', mean_weights: [] }
        methods.setGradingPartMeanMode(occurrence, 'weighted')
        expect(occurrence.mean_weights).toEqual(weights)
        expect(methods.gradingPartMeanError(occurrence)).toBe('')
        occurrence.mean_weights[0] = 70
        methods.setGradingPartMeanMode(occurrence, 'equal')
        methods.setGradingPartMeanMode(occurrence, 'weighted')
        expect(occurrence.mean_weights[0]).toBe(70)
    })

    it('saves percentage weighting from the cog and retains it when changing methods', async () => {
        const methods = (Entries as any).methods
        const entry = entryFixture({ fixed_properties: ['1', '2', '3', '4', '5'], standard_grade_occurrences: { mode: 'fixed', count: 2, mean: { mode: 'weighted', weights: [70, 30] } } })
        const part = { id: 20, gradingPartId: 20, name: 'Schularbeiten', entries: [entry], points_assessment_mode: 'grade_mean' }
        const ctx: any = { activeAreaId: 10, entries: [entry], gradingParts: [part], gradingPartWeightValid: true,
            closeGradingPartDialog: methods.closeGradingPartDialog, replaceGradingEntry: methods.replaceGradingEntry, gradingPartOccurrenceError: methods.gradingPartOccurrenceError, notifyError: vi.fn() }
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { ...part, ...payload }, entry_definitions: [{ ...entry, standard_grade_occurrences: payload.entry_standard_grade_occurrences[0].configuration }] } }))
        vi.stubGlobal('axios', { put })
        try {
            methods.openEditGradingPartDialog.call(ctx, part)
            await methods.saveGradingPart.call(ctx, true)
            expect(put.mock.calls.at(-1)[1].entry_standard_grade_occurrences[0].configuration).toEqual(entry.standard_grade_occurrences)
            methods.openEditGradingPartDialog.call(ctx, { ...part, entries: ctx.entries })
            ctx.gradingPartCalculationMethod = 'grade_each'
            await methods.saveGradingPart.call(ctx, true)
            expect(put.mock.calls.at(-1)[1].entry_standard_grade_occurrences[0].configuration.mean).toEqual({ mode: 'weighted', weights: [70, 30] })
            methods.openEditGradingPartDialog.call(ctx, { ...part, entries: ctx.entries })
            ctx.gradingPartCalculationMethod = 'grade_mean'
            methods.setGradingPartMeanMode(ctx.gradingPartStandardOccurrences[0], 'equal')
            await methods.saveGradingPart.call(ctx, true)
            expect(put.mock.calls.at(-1)[1].entry_standard_grade_occurrences[0].configuration.mean).toEqual({ mode: 'equal', weights: [70, 30] })
        } finally { vi.unstubAllGlobals() }
    })

    it('summarizes saved assessment per part without treating draft defaults as persisted choices', () => {
        const summary = (Entries as any).methods.gradingPartSummary
        expect(summary({ entries: [entryFixture({ properties_mode: 'points' })], points_assessment_mode: 'sum_percent' })).toEqual(['Benotung aufgrund der addierten Punkte.'])
        const entry = entryFixture({ name: 'Schularbeit', fixed_properties: ['1', '2', '3', '4', '5'] })
        expect(summary({ entries: [entry], points_assessment_mode: 'grade_mean' })[0]).toContain('noch nicht festgelegt')
        expect(summary({ entries: [{ ...entry, standard_grade_occurrences: { mode: 'single', count: null } }], points_assessment_mode: 'grade_mean' })[0]).toBe('Eine Schularbeit pro Semester.')
        expect(summary({ entries: [{ ...entry, standard_grade_occurrences: { mode: 'fixed', count: 2, mean: { mode: 'weighted', weights: [70, 30] } } }], points_assessment_mode: 'grade_mean' })[0]).toContain('Zwei Schularbeiten pro Semester. Notendurchschnitt · gewichtet (70 % / 30 %)')
        expect(summary({ entries: [{ ...entry, standard_grade_occurrences: { mode: 'unlimited' } }], points_assessment_mode: 'grade_each' })[0]).toContain('Beliebig viele Schularbeiten pro Semester. Jede Note wird extra berechnet')
        expect(summary({ entries: [], points_assessment_mode: 'sign_adjust' })[0]).toContain('Anpassungsregel ist noch offen')
    })

    it('keeps new and edited drafts free of legacy special-code settings', () => {
        const methods = (Entries as any).methods
        const draft = methods.createEmptyEntry.call({ activeCategory: 'Benotung', activeAreaId: 10 })
        expect(draft).not.toHaveProperty('enabled_special_properties')
        const original = entryFixture({ enabled_special_properties: ['F'] })
        const ctx: any = {}
        methods.openEditDialog.call(ctx, original)
        expect(ctx.entryForm).not.toHaveProperty('enabled_special_properties')
        expect(original.enabled_special_properties).toEqual(['F'])
    })

    it('preserves reserved mappings even when they are not part of the custom values', async () => {
        const methods = (Entries as any).methods
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { id: 1, ...payload } } }))
        const ctx: any = { entries: [], canSaveEntry: true, normalizeShortName: methods.normalizeShortName,
            closeEditDialog: methods.closeEditDialog, notifyError: vi.fn(),
        }
        vi.stubGlobal('axios', { put })
        try {
            methods.openEditDialog.call(ctx, entryFixture({ properties_mode: 'free', fixed_properties: ['erledigt'], enabled_special_properties: [],
                property_evaluations: [{ property: 'F', evaluation: 0 }, { property: 'erledigt', evaluation: 1 }],
            }))
            ctx.entryForm.fixed_properties = ['erledigt']
            await methods.saveEntry.call(ctx)
            expect(put).toHaveBeenCalledWith(expect.any(String), expect.objectContaining({
                property_evaluations: [{ property: 'F', evaluation: 0 }, { property: 'erledigt', evaluation: 1 }],
            }))
        } finally {
            vi.unstubAllGlobals()
        }
    })

    it.each([
        ['free', ['erledigt', 'nicht erledigt', 'gefehlt'], 'Freie Eingabe'],
        ['fixed', ['erledigt', 'nicht erledigt', 'gefehlt'], 'Freie Eingabe'],
        ['fixed', ['1', '2', '3', '4', '5'], 'Standardnoten'],
        ['plus', [], 'Nur Plus'], ['plus_minus', [], 'Plus und Minus'],
    ])('labels the overview property type %s independently of its values', (mode, properties, label) => {
        expect((Entries as any).methods.entryPropertyTypeLabel.call((Entries as any).methods,
            entryFixture({ properties_mode: mode, fixed_properties: properties }))).toBe(label)
    })

    it.each([
        ['Auftrag', 'plus', 'Nur Plus'], ['Mitarbeit', 'plus_minus', 'Plus und Minus'],
    ])('labels %s from its allowed properties rather than the shared sign calculation', (name, mode, label) => {
        const entry = entryFixture({ name, properties_mode: mode, calculation_mode: 'plus_minus', fixed_properties: [] })
        expect((Entries as any).methods.standardCalculationLabel(entry)).toBe(label)
        expect((Entries as any).computed.calculationDialogPropertyLabel.call({ calculationDialogEntry: entry })).toBe(label)
    })

    it('does not show a standard calculation label for free input or disabled properties', () => {
        const label = (Entries as any).methods.standardCalculationLabel
        expect(label(entryFixture({ properties_mode: 'free', calculation_mode: 'grades' }))).toBe('')
        expect(label(entryFixture({ properties_mode: 'plus', has_properties: false }))).toBe('')
    })

    it.each([
        ['fixed', 'Standardnoten', ['1', '2', '3', '4', '5']],
        ['free', 'Freie Eingabe', []], ['plus', 'Nur Plus', []], ['plus_minus', 'Plus und Minus', []],
    ])('retains the calculation dialog logic for %s entries without an overview click trigger', (mode, label, properties) => {
        const ctx: any = {}
        const entry = entryFixture({ properties_mode: mode, fixed_properties: properties })
        ;(Entries as any).methods.openCalculationDialog.call(ctx, entry)
        expect(ctx.calculationDialogOpen).toBe(true)
        expect(ctx.calculationDialogEntry).toBe(entry)
        expect((Entries as any).computed.calculationDialogPropertyLabel.call(ctx)).toBe(label)
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/settings/components/Entries.vue'), 'utf8')
        expect(source).toContain('<v-dialog v-model="calculationDialogOpen" persistent')
        expect(source).not.toContain('@click="openCalculationDialog(entry)"')
        expect(source).toContain('v-if="calculationDialogEntry?.properties_mode === \'plus\'"')
    })

    it.each([true, false])('saves the maximum-plus permission as %s without property mappings', async (allowed) => {
        const methods = (Entries as any).methods
        const thresholds = { 1: 8, 2: 6, 3: 4, 4: 2 }
        const saved = entryFixture({ properties_mode: 'plus', allows_maximum_plus: allowed, maximum_plus_grade_thresholds: thresholds })
        const put = vi.fn().mockResolvedValue({ data: { data: saved } })
        vi.stubGlobal('axios', { put })
        const ctx: any = { replaceGradingEntry: vi.fn(), closeCalculationDialog: methods.closeCalculationDialog, notifyError: vi.fn() }
        try {
            methods.openCalculationDialog.call(ctx, { ...saved, allows_maximum_plus: !allowed })
            ctx.calculationDialogAllowsMaximumPlus = allowed
            await methods.saveCalculationDialog.call(ctx)
            expect(put).toHaveBeenCalledWith('/api/admin/teaching/entry_definitions/1/calculation-settings', {
                allows_maximum_plus: allowed, maximum_plus_grading_mode: allowed ? 'standard_percentage' : 'other',
                sum_plus_evaluations: false,
                ...(!allowed ? { maximum_plus_grade_thresholds: thresholds } : {}),
            })
            expect(ctx.replaceGradingEntry).toHaveBeenCalledWith(saved)
            expect(ctx.calculationDialogOpen).toBe(false)
            expect(ctx.isSavingCalculationDialog).toBe(false)
        } finally {
            vi.unstubAllGlobals()
        }
    })

    it('discards unsaved maximum-plus changes when the dialog is closed', () => {
        const methods = (Entries as any).methods
        const entry = entryFixture({ properties_mode: 'plus', allows_maximum_plus: false })
        const ctx: any = {}
        methods.openCalculationDialog.call(ctx, entry)
        ctx.calculationDialogAllowsMaximumPlus = true
        methods.closeCalculationDialog.call(ctx)
        methods.openCalculationDialog.call(ctx, entry)
        expect(ctx.calculationDialogAllowsMaximumPlus).toBe(false)
        expect(entry.allows_maximum_plus).toBe(false)
    })

    it.each([[false, false], [false, true], [true, false], [true, true]])('saves summing %s independently of maximum-plus %s and restores it', async (sum, maximum) => {
        const methods = (Entries as any).methods
        const original = entryFixture({ properties_mode: 'plus', allows_maximum_plus: maximum,
            maximum_plus_grade_thresholds: { 1: 8, 2: 6, 3: 4, 4: 2 } })
        const ctx: any = { replaceGradingEntry: vi.fn(), closeCalculationDialog: methods.closeCalculationDialog, notifyError: vi.fn() }
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { ...original, ...payload } } }))
        vi.stubGlobal('axios', { put })
        try {
            methods.openCalculationDialog.call(ctx, original)
            expect(ctx.calculationDialogSumPlusEvaluations).toBe(false)
            ctx.calculationDialogSumPlusEvaluations = sum
            await methods.saveCalculationDialog.call(ctx)
            expect(put).toHaveBeenCalledWith(expect.any(String), expect.objectContaining({
                sum_plus_evaluations: sum, allows_maximum_plus: maximum,
            }))
            const saved = ctx.replaceGradingEntry.mock.calls[0][0]
            methods.openCalculationDialog.call(ctx, saved)
            expect(ctx.calculationDialogSumPlusEvaluations).toBe(sum)
            ctx.calculationDialogSumPlusEvaluations = !sum
            methods.closeCalculationDialog.call(ctx)
            methods.openCalculationDialog.call(ctx, saved)
            expect(ctx.calculationDialogSumPlusEvaluations).toBe(sum)
            expect(saved.sum_plus_evaluations).toBe(sum)
        } finally { vi.unstubAllGlobals() }
    })

    it('offers summing and individual grading as two exclusive fields using the existing grading selector design', () => {
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/settings/components/Entries.vue'), 'utf8')
        expect(source).toMatch(/<v-btn-toggle\s+v-model="calculationDialogSumPlusEvaluations"\s+class="maximum-plus-grading-options"[\s\S]*?\smandatory\s/)
        expect(source).toContain('<v-btn :value="true">Einzelbewertungen zusammenzählen</v-btn>')
        expect(source).toContain('<v-btn :value="false">Jede Einzelbewertung extra werten</v-btn>')
    })

    it.each(['standard_percentage', 'other'])('persists and restores maximum-plus grading choice %s', async (mode) => {
        const methods = (Entries as any).methods
        const thresholds = { 1: 8, 2: 6, 3: 4, 4: 2 }
        const entry = entryFixture({ properties_mode: 'plus', allows_maximum_plus: true, maximum_plus_grading_mode: mode, maximum_plus_grade_thresholds: thresholds })
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { ...entry, ...payload } } }))
        const ctx: any = { replaceGradingEntry: vi.fn(), closeCalculationDialog: methods.closeCalculationDialog, notifyError: vi.fn() }
        vi.stubGlobal('axios', { put })
        try {
            methods.openCalculationDialog.call(ctx, { ...entry, maximum_plus_grading_mode: null })
            expect(ctx.calculationDialogMaximumPlusGradingMode).toBe('standard_percentage')
            ctx.calculationDialogMaximumPlusGradingMode = mode
            await methods.saveCalculationDialog.call(ctx)
            expect(put).toHaveBeenCalledWith(expect.any(String), { allows_maximum_plus: true, maximum_plus_grading_mode: mode,
                sum_plus_evaluations: false,
                ...(mode === 'other' ? { maximum_plus_grade_thresholds: thresholds } : {}),
            })
            const saved = ctx.replaceGradingEntry.mock.calls[0][0]
            methods.openCalculationDialog.call(ctx, saved)
            expect(ctx.calculationDialogMaximumPlusGradingMode).toBe(mode)
            ctx.calculationDialogMaximumPlusGradingMode = mode === 'other' ? 'standard_percentage' : 'other'
            methods.closeCalculationDialog.call(ctx)
            methods.openCalculationDialog.call(ctx, saved)
            expect(ctx.calculationDialogMaximumPlusGradingMode).toBe(mode)
        } finally {
            vi.unstubAllGlobals()
        }
    })

    it('only offers mutually exclusive grading options when maximum plus is enabled', () => {
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/settings/components/Entries.vue'), 'utf8')
        expect(source).toContain('v-if="calculationDialogEntry?.properties_mode === \'plus\' && calculationDialogAllowsMaximumPlus"')
        expect(source).toContain('v-model="calculationDialogMaximumPlusGradingMode"')
        expect(source).toContain('<v-btn value="standard_percentage">Benotung durch Standardprozent</v-btn>')
        expect(source).toContain('<v-btn value="other">Andere Benotung</v-btn>')
        expect(source).toMatch(/<v-btn-toggle\s+v-model="calculationDialogMaximumPlusGradingMode"[\s\S]*?\smandatory\s/)
        expect(source).toMatch(/\.maximum-plus-grading-options \{[^}]*grid-template-columns: repeat\(2, minmax\(0, 1fr\)\)/)
    })

    it.each([
        ['plus', false, 'standard_percentage', true], ['plus', false, 'other', true],
        ['plus', true, 'other', true], ['plus', true, 'standard_percentage', false],
        ['free', false, 'other', false], ['plus_minus', false, 'other', false],
    ])('selects custom thresholds for %s with maximum %s and mode %s', (mode, allowed, gradingMode, expected) => {
        expect((Entries as any).computed.calculationDialogUsesOtherGrading.call({
            calculationDialogEntry: entryFixture({ properties_mode: mode }), calculationDialogAllowsMaximumPlus: allowed,
            calculationDialogMaximumPlusGradingMode: gradingMode,
        })).toBe(expected)
    })

    it.each([[null, 'Unter der Grenze für Genügend'], ['', 'Unter der Grenze für Genügend'], [2, 'Weniger als 2 Plus'], ['12', 'Weniger als 12 Plus']])('previews the failing grade for minimum %s', (minimum, label) => {
        expect((Entries as any).computed.calculationDialogFailingGradeLabel.call({ calculationDialogGradeThresholds: { 4: minimum } })).toBe(label)
    })

    it.each([
        [{ 1: null, 2: 6, 3: 4, 4: 2 }, 'alle vier'],
        [{ 1: '', 2: 6, 3: 4, 4: 2 }, 'alle vier'],
        [{ 1: 8.5, 2: 6, 3: 4, 4: 2 }, 'ganze Zahlen'],
        [{ 1: 8, 2: 6, 3: 4, 4: -1 }, 'ganze Zahlen'],
        [{ 1: 8, 2: 8, 3: 4, 4: 2 }, 'kleiner'],
        [{ 1: 2, 2: 4, 3: 6, 4: 8 }, 'kleiner'],
    ])('rejects invalid custom thresholds %j without saving', async (thresholds, message) => {
        const methods = (Entries as any).methods
        const put = vi.fn()
        vi.stubGlobal('axios', { put })
        try {
            const ctx: any = {}
            methods.openCalculationDialog.call(ctx, entryFixture({ properties_mode: 'plus', allows_maximum_plus: false, maximum_plus_grade_thresholds: thresholds }))
            expect((Entries as any).computed.calculationDialogThresholdError.call({ ...ctx, calculationDialogUsesOtherGrading: true })).toContain(message)
            await methods.saveCalculationDialog.call(ctx)
            expect(put).not.toHaveBeenCalled()
            expect(ctx.calculationDialogErrors.maximum_plus_grade_thresholds[0]).toContain(message)
        } finally {
            vi.unstubAllGlobals()
        }
    })

    it('saves threshold inputs numerically without maximum and discards unsaved changes', async () => {
        const methods = (Entries as any).methods
        const original = entryFixture({ properties_mode: 'plus', allows_maximum_plus: false, maximum_plus_grade_thresholds: { 1: 8, 2: 6, 3: 4, 4: 2 } })
        const ctx: any = { replaceGradingEntry: vi.fn(), closeCalculationDialog: methods.closeCalculationDialog, notifyError: vi.fn() }
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { ...original, ...payload } } }))
        vi.stubGlobal('axios', { put })
        try {
            methods.openCalculationDialog.call(ctx, original)
            ctx.calculationDialogGradeThresholds[1] = '10'
            expect(original.maximum_plus_grade_thresholds[1]).toBe(8)
            methods.closeCalculationDialog.call(ctx)
            methods.openCalculationDialog.call(ctx, original)
            expect(ctx.calculationDialogGradeThresholds[1]).toBe(8)
            ctx.calculationDialogGradeThresholds = { 1: '10', 2: '7', 3: '3', 4: '0' }
            await methods.saveCalculationDialog.call(ctx)
            expect(put).toHaveBeenCalledWith(expect.any(String), {
                allows_maximum_plus: false, maximum_plus_grading_mode: 'other',
                sum_plus_evaluations: false,
                maximum_plus_grade_thresholds: { 1: 10, 2: 7, 3: 3, 4: 0 },
            })
            methods.openCalculationDialog.call(ctx, ctx.replaceGradingEntry.mock.calls[0][0])
            expect(ctx.calculationDialogGradeThresholds).toEqual({ 1: 10, 2: 7, 3: 3, 4: 0 })
        } finally {
            vi.unstubAllGlobals()
        }
    })

    it('marks legacy Typewriter choices as free input and saves their inline values together', async () => {
        const methods = (Entries as any).methods
        const original = entryFixture({ name: 'Typewriter', fixed_properties: ['erledigt', 'nicht erledigt', 'gefehlt'],
            property_evaluations: [{ property: 'erledigt', evaluation: 1 }],
        })
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { id: 1, ...payload } } }))
        const ctx: any = { entries: [], canSaveEntry: true, normalizeShortName: methods.normalizeShortName,
            closeEditDialog: methods.closeEditDialog, notifyError: vi.fn(),
        }
        vi.stubGlobal('axios', { put })
        try {
            methods.openEditDialog.call(ctx, original)
            expect((Entries as any).computed.selectedPropertyMode.call(ctx)).toBe('free')
            expect(ctx.entryForm.properties_mode).toBe('free')
            expect(methods.entryPropertyValue.call(ctx, 'erledigt')).toBe(1)
            methods.setEntryPropertyValue.call(ctx, 'erledigt', '2')
            methods.setEntryPropertyValue.call(ctx, 'nicht erledigt', '-1')
            methods.setEntryPropertyValue.call(ctx, 'gefehlt', 'ignored')
            expect(original.property_evaluations).toEqual([{ property: 'erledigt', evaluation: 1 }])
            await methods.saveEntry.call(ctx)
            expect(put).toHaveBeenCalledTimes(1)
            expect(put).toHaveBeenCalledWith(expect.any(String), expect.objectContaining({
                properties_mode: 'free', property_evaluations: [
                    { property: 'erledigt', evaluation: 2 }, { property: 'nicht erledigt', evaluation: -1 },
                    { property: 'gefehlt', evaluation: 'ignored' },
                ],
            }))
            expect(ctx.notifyError).not.toHaveBeenCalled()
        } finally {
            vi.unstubAllGlobals()
        }
    })

    it('allows clearing an inline value and rejects invalid numeric input', () => {
        const methods = (Entries as any).methods
        const ctx: any = { entryForm: entryFixture({ properties_mode: 'free' }), editableEntryProperties: ['+'] }
        methods.setEntryPropertyValue.call(ctx, '+', 'invalid')
        expect((Entries as any).computed.entryPropertyValuesError.call(ctx)).toBe('Bitte gültige Zahlenwerte eingeben.')
        methods.setEntryPropertyValue.call(ctx, '+', '')
        expect(methods.entryPropertyValue.call(ctx, '+')).toBeNull()
        expect((Entries as any).computed.entryPropertyValuesError.call(ctx)).toBe('')
    })

    it('saves free properties and makes them available for value assignments', async () => {
        const methods = (Entries as any).methods
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { id: 1, ...payload } } }))
        vi.stubGlobal('axios', { put })
        const ctx: any = {
            areas: [{ id: 10 }], entries: [], activeAreaId: 10, activeCategory: 'Benotung',
            canSaveEntry: true, isSaving: false,
            normalizeShortName: methods.normalizeShortName,
            closeEditDialog: methods.closeEditDialog,
            notifyError: vi.fn(), replaceGradingEntry: vi.fn(),
        }
        try {
            methods.openEditDialog.call(ctx, entryFixture({ properties_mode: 'free', has_properties: false }))
            expect(ctx.entryForm.has_properties).toBe(true)
            ctx.entryForm.fixed_properties = [' Erledigt ', 'Fehlt', 'Erledigt']
            await methods.saveEntry.call(ctx)
            expect(put).toHaveBeenLastCalledWith(expect.any(String), expect.objectContaining({
                has_properties: true, properties_mode: 'free', fixed_properties: ['Erledigt', 'Fehlt'],
            }))
            methods.openEditDialog.call(ctx, ctx.entries[0])
            expect(methods.entryPropertyValue.call(ctx, 'Erledigt')).toBeNull()
            expect(methods.entryPropertyValue.call(ctx, 'Fehlt')).toBeNull()
            methods.setEntryPropertyValue.call(ctx, 'Erledigt', 2)
            methods.setEntryPropertyValue.call(ctx, 'Fehlt', -1)
            await methods.saveEntry.call(ctx)
            expect(put).toHaveBeenLastCalledWith(expect.stringContaining('entry_definitions/1'), expect.objectContaining({
                property_evaluations: [{ property: 'Erledigt', evaluation: 2 }, { property: 'Fehlt', evaluation: -1 }],
            }))
            expect(ctx.notifyError).not.toHaveBeenCalled()
        } finally {
            vi.unstubAllGlobals()
        }
    })

    it('merges free property suggestions with existing value mappings without duplicates', () => {
        const ctx: any = {}
        const entry = entryFixture({ properties_mode: 'free', fixed_properties: ['Erledigt', 'Fehlt'],
            property_evaluations: [{ property: 'Erledigt', evaluation: 2 }, { property: 'Extra', evaluation: 3 }],
        })
        ;(Entries as any).methods.openEditDialog.call(ctx, entry)
        expect(ctx.entryForm.fixed_properties).toEqual(['Erledigt', 'Fehlt', 'Extra'])
        expect((Entries as any).methods.entryPropertyValue.call(ctx, 'Erledigt')).toBe(2)
        expect((Entries as any).methods.entryPropertyValue.call(ctx, 'Fehlt')).toBeNull()
        expect((Entries as any).methods.entryPropertyValue.call(ctx, 'Extra')).toBe(3)
        expect((Entries as any).methods.calculationProperties(entry)).toEqual(['Erledigt', 'Fehlt', 'Extra'])
    })

    it.each([
        [['+', '++', '-'], ['++', '+', '-']],
        [['--', '0', '+', '−', '++++', '++'], ['++++', '++', '+', '0', '−', '--']],
        [['F', '-', 'Extra', '++', '0'], ['F', '++', 'Extra', '0', '-']],
        [['Erledigt', 'Fehlt'], ['Erledigt', 'Fehlt']],
        [['1', '2', '3', '4', '5'], ['1', '2', '3', '4', '5']],
    ])('sorts interpretable display signs %j without changing stored values', (properties, expected) => {
        const entry = entryFixture({ properties_mode: 'free', fixed_properties: [...properties] })
        expect((Entries as any).methods.calculationProperties(entry)).toEqual(expected)
        expect(entry.fixed_properties).toEqual(properties)
        const ctx: any = {}
        ;(Entries as any).methods.openEditDialog.call(ctx, entry)
        expect(ctx.entryForm.fixed_properties).toEqual(properties)
    })

    it.each(['Benotung', 'Verhalten', 'Weitere'])('enables properties only for new Benotung entries (%s)', (category) => {
        const entry = (Entries as any).methods.createEmptyEntry.call({ activeCategory: category, activeAreaId: 10 })
        expect(entry.has_properties).toBe(category === 'Benotung')
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/settings/components/Entries.vue'), 'utf8')
        expect(source).not.toContain('<v-switch v-model="entryForm.has_properties"')
    })

    it('does not offer a second calculation mode selection', () => {
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/settings/components/Entries.vue'), 'utf8')
        expect(source).not.toContain('calculation-mode-options')
        expect(source).not.toContain("@click=\"calculationMode =")
        expect(source).not.toContain('calculationEntryDialogOpen')
        expect(source).not.toContain('openCalculationEntryDialog')
        expect(source).toContain('setEntryPropertyValue(property, $event)')
        expect(source).toContain('entryPropertyValuesError')
    })

    it.each([
        ['plus', 'plus_minus'], ['plus_minus', 'plus_minus'], ['fixed', 'grades'],
    ])('uses the derived %s calculation with a read-only summary', (propertyMode, calculationMode) => {
        const methods = (Entries as any).methods
        const ctx: any = {}
        const entry = entryFixture({
            properties_mode: propertyMode, calculation_mode: calculationMode,
            fixed_properties: ['1', '2', '3', '4', '5'],
        })
        methods.openEditDialog.call(ctx, entry)
        expect(ctx.entryForm.properties_mode).toBe(propertyMode)
        expect(methods.standardCalculationLabel.call({}, entry)).toBe(
            propertyMode === 'plus' ? 'Nur Plus' : propertyMode === 'plus_minus' ? 'Plus und Minus' : 'Standardnoten 1 bis 5'
        )
    })

    it('selects exactly the five standard grades and restores the selection when reopened', () => {
        const methods = (Entries as any).methods
        const ctx: any = { entryForm: entryFixture() }
        methods.selectPropertyMode.call(ctx, 'grades')
        expect(ctx.entryForm.properties_mode).toBe('fixed')
        expect(ctx.entryForm.fixed_properties).toEqual(['1', '2', '3', '4', '5'])
        methods.openEditDialog.call(ctx, entryFixture({ ...ctx.entryForm }))
        expect((Entries as any).computed.selectedPropertyMode.call(ctx)).toBe('grades')
        methods.selectPropertyMode.call(ctx, 'plus')
        expect((Entries as any).computed.selectedPropertyMode.call(ctx)).toBe('plus')
    })

    it('marks existing custom choices as free input while preserving their properties', () => {
        const ctx: any = { entryForm: entryFixture({ fixed_properties: ['Gut', 'Sehr gut'] }) }
        expect((Entries as any).computed.selectedPropertyMode.call(ctx)).toBe('free')
        expect(ctx.entryForm.fixed_properties).toEqual(['Gut', 'Sehr gut'])
    })

    it.each(['plus', 'plus_minus'])('preserves the %s property mode when editing and saving', async (mode) => {
        const methods = (Entries as any).methods
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { id: 1, ...payload } } }))
        ;(globalThis as any).axios = { put }
        const ctx: any = {
            areas: [{ id: 10, name: 'Unterstufe' }],
            entries: [],
            activeAreaId: 10,
            activeCategory: 'Benotung',
            canSaveEntry: true,
            isSaving: false,
            normalizeShortName: methods.normalizeShortName,
            closeEditDialog: methods.closeEditDialog,
            notifyError: vi.fn(),
        }
        methods.openEditDialog.call(ctx, entryFixture({ properties_mode: mode }))
        expect(ctx.entryForm.properties_mode).toBe(mode)
        await methods.saveEntry.call(ctx)
        expect(put).toHaveBeenCalledWith(expect.any(String), expect.objectContaining({
            properties_mode: mode, has_properties: true, fixed_properties: [],
        }))
        expect(ctx.notifyError).not.toHaveBeenCalled()
    })

    it.each([
        ['plus', 'Nur Plus'], ['plus_minus', 'Plus und Minus'],
        ['free', 'Freie Eingabe'], ['fixed', 'Feste Auswahl'],
    ])('labels the %s property mode as %s', (mode, label) => {
        expect((Entries as any).methods.propertyModeLabel(mode)).toBe(label)
    })

    it.each([
        ['plus', '+++'], ['plus', '--'], ['plus', '+-'],
        ['plus_minus', '+++'], ['plus_minus', '---'],
        ['plus_minus', '+-'], ['plus_minus', 'Text'],
    ])('keeps %s standard mode separate from legacy mapping %s', (mode, property) => {
        const methods = (Entries as any).methods
        const ctx: any = {}
        methods.openEditDialog.call(ctx, entryFixture({
            properties_mode: mode, fixed_properties: [],
            property_evaluations: [{ property, evaluation: 1 }],
        }))
        expect((Entries as any).computed.selectedPropertyMode.call(ctx)).toBe(mode)
        expect((Entries as any).computed.entryPropertyValuesError.call(ctx)).toBe('')
    })

    it('shows an extra mapped to grade 5 as a negative grade without a plus sign', () => {
        const entry = { calculation_mode: 'grades', property_evaluations: [{ property: 'F', evaluation: 5 }] }
        expect((Entries as any).methods.propertyEvaluationLabel.call({}, entry, 'F')).toBe('Note 5')
        expect((Entries as any).methods.propertyEvaluationClass.call({}, entry, 'F')).toBe('calculation-evaluation--negative')
    })

    it('does not label a custom property list as standard grades even with stale calculation metadata', () => {
        const methods = (Entries as any).methods
        const ctx: any = {}
        const entry = entryFixture({ calculation_mode: 'grades', fixed_properties: ['1', '2', '3', '4', '5', 'F'], property_evaluations: [] })
        methods.openEditDialog.call(ctx, entry)
        expect(ctx.entryForm.fixed_properties).toContain('F')
        expect(methods.entryPropertyValue.call(ctx, 'F')).toBeNull()
        expect(methods.standardCalculationLabel.call({}, entry)).toBe('')
    })


    it('keeps predefined extras available for inline editing without retyping them', () => {
        const methods = (Entries as any).methods
        const ctx: any = {}
        const entry = entryFixture({
            calculation_mode: 'plus_minus', properties_mode: 'fixed',
            fixed_properties: ['++++', '+++', '++', '+', '0', 'F'], property_evaluations: [],
        })
        methods.openEditDialog.call(ctx, entry)
        expect(ctx.entryForm.fixed_properties).toEqual(entry.fixed_properties)
        expect(methods.entryPropertyValue.call(ctx, 'F')).toBeNull()
        methods.openEditDialog.call(ctx, { ...entry, property_evaluations: [{ property: 'F', evaluation: 'ignored' }] })
        expect(methods.entryPropertyValue.call(ctx, 'F')).toBe('ignored')
    })


    it('loads free input mappings only from the selected entry', () => {
        const ctx: any = {}
        const mappings = [{ property: '++++', evaluation: 4 }, { property: '~', evaluation: 0 }, { property: 'x', evaluation: 'ignored' }]
        const open = (Entries as any).methods.openEditDialog
        open.call(ctx, entryFixture({ properties_mode: 'free', fixed_properties: [], property_evaluations: mappings }))
        expect(ctx.entryForm.property_evaluations).toEqual(mappings)
        open.call(ctx, entryFixture({ id: 2, properties_mode: 'free', fixed_properties: [], property_evaluations: [] }))
        expect(ctx.entryForm.property_evaluations).toEqual([])
    })

    it.each([
        [[{ property: '++++', evaluation: 4 }, { property: '~', evaluation: 0 }], true],
        [[{ property: 'x', evaluation: 'ignored' }], true],
        [[{ property: '+', evaluation: 'invalid' }], false],
        [[{ property: '+', evaluation: null }], true],
        [[{ property: '+', evaluation: 1 }, { property: '-', evaluation: -2 }], true],
        [[{ property: '+', evaluation: Infinity }], false],
    ])('validates free input mappings %j', (form, valid) => {
        const result = (Entries as any).computed.entryPropertyValuesError.call({
            entryForm: entryFixture({ properties_mode: 'free', property_evaluations: form }),
            editableEntryProperties: form.map((item) => item.property),
        })
        expect(result === '').toBe(valid)
    })

    it.each([
        ['positive', '+1'], ['negative', '-1'], ['neutral', '0'], [0, '0'], [4, '+4'], [-2.5, '-2,5'],
        ['ignored', 'NB'], [null, ''],
    ])('shows the configured evaluation %s in the overview', (evaluation, expected) => {
        const entry = { property_evaluations: evaluation !== null ? [{ property: 'erledigt', evaluation }] : [] }
        expect((Entries as any).methods.propertyEvaluationLabel.call({}, entry, 'erledigt')).toBe(expected)
    })

    it('loads classifications without guessing from property names and discards unsaved edits when reopened', () => {
        const ctx: any = {}
        const entry = entryFixture({
            properties_mode: 'fixed', fixed_properties: ['erledigt', 'nicht erledigt', 'gefehlt'],
            property_evaluations: [{ property: 'gefehlt', evaluation: 'neutral' }],
        })
        const open = (Entries as any).methods.openEditDialog
        open.call(ctx, entry)
        expect((Entries as any).methods.entryPropertyValue.call(ctx, 'erledigt')).toBeNull()
        expect((Entries as any).methods.entryPropertyValue.call(ctx, 'nicht erledigt')).toBeNull()
        expect((Entries as any).methods.entryPropertyValue.call(ctx, 'gefehlt')).toBe(0)
        ;(Entries as any).methods.setEntryPropertyValue.call(ctx, 'erledigt', 1)
        open.call(ctx, entry)
        expect((Entries as any).methods.entryPropertyValue.call(ctx, 'erledigt')).toBeNull()
        expect(ctx.editDialogOpen).toBe(true)
    })

    it('saves only explicitly selected property classifications with the entry', async () => {
        const methods = (Entries as any).methods
        const saved = entryFixture({ properties_mode: 'free', fixed_properties: ['+', '-', 'gefehlt'] })
        const put = vi.fn().mockResolvedValue({ data: { data: saved } })
        vi.stubGlobal('axios', { put })
        const ctx: any = { ...methods, entries: [], canSaveEntry: true, notifyError: vi.fn() }
        methods.openEditDialog.call(ctx, saved)
        methods.setEntryPropertyValue.call(ctx, '+', 1)
        methods.setEntryPropertyValue.call(ctx, '-', null)
        methods.setEntryPropertyValue.call(ctx, 'gefehlt', 0)
        try {
            await methods.saveEntry.call(ctx)
            expect(put).toHaveBeenCalledWith('/api/admin/teaching/entry_definitions/1', expect.objectContaining({
                property_evaluations: [{ property: '+', evaluation: 1 }, { property: 'gefehlt', evaluation: 0 }],
            }))
            expect(ctx.entries).toEqual([saved])
            expect(ctx.editDialogOpen).toBe(false)
        } finally {
            vi.unstubAllGlobals()
        }
    })


    it('loads saved semester settings for the selected area and keeps drafts separate', () => {
        const ctx: any = {
            activeAreaId: 10,
            areas: [{ id: 10, semester_count: 2, semester_1_weight: 40, semester_2_weight: 60 }, { id: 20 }],
            semesterDrafts: {},
        }
        const form = (Entries as any).computed.semesterForm
        ctx.semesterForm = form.call(ctx)
        expect(ctx.semesterForm).toEqual({ semester_count: 2, semester_1_weight: 40, semester_2_weight: 60 })
        ;(Entries as any).methods.updateSemesterField.call(ctx, 'semester_2_weight', '30')
        expect(form.call(ctx).semester_2_weight).toBe('30')
        expect(form.call(ctx).semester_1_weight).toBe(70)
        ctx.activeAreaId = 20
        expect(form.call(ctx)).toEqual({ semester_count: 1, semester_1_weight: 50, semester_2_weight: 50 })
    })

    it.each([
        ['0', 100], ['100', 0], ['40', 60], ['', ''], [null, ''], ['101', ''], ['-1', ''], ['40.5', ''],
    ])('automatically complements the second semester percentage %s', (value, expected) => {
        const ctx: any = {
            activeAreaId: 10,
            semesterDrafts: {},
            semesterForm: { semester_count: 2, semester_1_weight: 50, semester_2_weight: 50 },
        }
        ;(Entries as any).methods.updateSemesterField.call(ctx, 'semester_2_weight', value)
        expect(ctx.semesterDrafts[10].semester_1_weight).toBe(expected)
    })

    it.each([
        [2, 40, 60, true],
        [2, 0, 100, true],
        [2, 100, 0, true],
        [2, 30, 60, false],
        [2, '', 100, false],
        [2, -1, 101, false],
        [2, 40.5, 59.5, false],
        [1, '', '', true],
    ])('validates semester count %s with weights %s/%s', (count, first, second, valid) => {
        const message = (Entries as any).computed.semesterValidationMessage.call({
            semesterForm: { semester_count: count, semester_1_weight: first, semester_2_weight: second },
        })
        expect(message === '').toBe(valid)
    })

    it.each([1, 2])('saves %s semester configuration for its original area', async (count) => {
        const saved = { id: 10, name: 'Unterstufe', semester_count: count, semester_1_weight: count === 1 ? 100 : 40, semester_2_weight: count === 1 ? 0 : 60 }
        const put = vi.fn().mockResolvedValue({ data: { data: saved } })
        vi.stubGlobal('axios', { put })
        const ctx: any = {
            activeAreaId: 10,
            areas: [{ id: 10, name: 'Unterstufe' }],
            semesterForm: { semester_count: count, semester_1_weight: '40', semester_2_weight: '60' },
            semesterDrafts: { 10: {} },
            semesterValidationMessage: '',
            isSavingSemesters: false,
            courseStore: { courses: [{ id: 1, teaching_entry_area_id: 10, semester_count: 2 }, { id: 2, teaching_entry_area_id: 20, semester_count: 2 }],
                selected_course: { id: 1, teaching_entry_area_id: 10, semester_count: 2 } },
            notifyError: vi.fn(),
        }
        try {
            await (Entries as any).methods.saveSemesterSettings.call(ctx)
            expect(put).toHaveBeenCalledWith('/api/admin/teaching/entry_areas/10', {
                name: saved.name,
                semester_count: count,
                semester_1_weight: saved.semester_1_weight,
                semester_2_weight: saved.semester_2_weight,
            })
            expect(ctx.areas[0]).toEqual(saved)
            expect(ctx.courseStore.courses[0].semester_count).toBe(count)
            expect(ctx.courseStore.selected_course.semester_count).toBe(count)
            expect(ctx.courseStore.courses[1].semester_count).toBe(2)
            expect(ctx.semesterDrafts[10]).toBeUndefined()
            expect(ctx.isSavingSemesters).toBe(false)
        } finally {
            vi.unstubAllGlobals()
        }
    })

    it('retains semester inputs when saving fails', async () => {
        const error = new Error('Save failed')
        vi.stubGlobal('axios', { put: vi.fn().mockRejectedValue(error) })
        const draft = { semester_count: 2, semester_1_weight: 40, semester_2_weight: 60 }
        const ctx: any = {
            activeAreaId: 10,
            areas: [{ id: 10, name: 'Unterstufe' }],
            semesterForm: draft,
            semesterDrafts: { 10: draft },
            semesterValidationMessage: '',
            isSavingSemesters: false,
            notifyError: vi.fn(),
        }
        try {
            await (Entries as any).methods.saveSemesterSettings.call(ctx)
            expect(ctx.semesterDrafts[10]).toEqual(draft)
            expect(ctx.notifyError).toHaveBeenCalledWith(error)
            expect(ctx.isSavingSemesters).toBe(false)
        } finally {
            vi.unstubAllGlobals()
        }
    })

    it('filters entries by area and category', () => {
        const ctx = {
            activeAreaId: 20,
            activeCategory: 'Verhalten',
            entries: [entryFixture(), entryFixture({ id: 2, teaching_entry_area_id: 20, category: 'Verhalten' })],
        }

        expect((Entries as any).computed.filteredEntries.call(ctx).map((entry: any) => entry.id)).toEqual([2])
    })

    it('sorts overview entries by short name without changing the source order', () => {
        const entries = [
            entryFixture({ id: 1, short_name: 'Z', name: 'Erste Mitarbeit' }),
            entryFixture({ id: 2, short_name: 'A', name: 'Zweite Mitarbeit' }),
            entryFixture({ id: 3, category: 'Verhalten', name: 'Andere Kategorie' }),
        ]
        const ctx = {
            activeAreaId: 10,
            activeCategory: 'Benotung',
            entries,
        }

        expect((Entries as any).computed.filteredEntries.call(ctx).map((entry: any) => entry.id)).toEqual([2, 1])
        expect(entries.map((entry) => entry.id)).toEqual([1, 2, 3])
    })

    it('restores the selected entry category from the URL', () => {
        const methods = (Entries as any).methods
        const replace = vi.fn().mockResolvedValue(undefined)
        const ctx: any = {
            activeCategory: 'Benotung',
            categoryOptions: ['Benotung', 'Berechnung', 'Verhalten', 'Weitere'],
            $route: { query: { panel: 'entries', entry_category: 'Verhalten' } },
            $router: { replace },
            normalizeCategoryQuery: methods.normalizeCategoryQuery,
            isEntriesPanelActive: methods.isEntriesPanelActive,
            syncCategoryQuery: methods.syncCategoryQuery,
        }

        methods.restoreCategoryFromRoute.call(ctx)

        expect(ctx.activeCategory).toBe('Verhalten')
        expect(replace).not.toHaveBeenCalled()
    })

    it('writes the selected entry category to the URL and preserves the settings panel', () => {
        const methods = (Entries as any).methods
        const replace = vi.fn().mockResolvedValue(undefined)
        const ctx: any = {
            categoryOptions: ['Benotung', 'Berechnung', 'Verhalten', 'Weitere'],
            $route: { query: { panel: 'entries', existing: 'value' } },
            $router: { replace },
            normalizeCategoryQuery: methods.normalizeCategoryQuery,
            isEntriesPanelActive: methods.isEntriesPanelActive,
        }

        methods.syncCategoryQuery.call(ctx, 'Weitere')

        expect(replace).toHaveBeenCalledWith({
            query: {
                panel: 'entries',
                existing: 'value',
                entry_category: 'Weitere',
            },
        })
    })

    it('replaces an invalid entry category with Benotung', () => {
        const methods = (Entries as any).methods
        const replace = vi.fn().mockResolvedValue(undefined)
        const ctx: any = {
            activeCategory: 'Weitere',
            categoryOptions: ['Benotung', 'Berechnung', 'Verhalten', 'Weitere'],
            $route: { query: { panel: 'entries', entry_category: 'Unbekannt' } },
            $router: { replace },
            normalizeCategoryQuery: methods.normalizeCategoryQuery,
            isEntriesPanelActive: methods.isEntriesPanelActive,
            syncCategoryQuery: methods.syncCategoryQuery,
        }

        methods.restoreCategoryFromRoute.call(ctx)

        expect(ctx.activeCategory).toBe('Benotung')
        expect(replace).toHaveBeenCalledWith({
            query: { panel: 'entries', entry_category: 'Benotung' },
        })
    })

    it('does not restore the entry category after leaving the entries panel', () => {
        const methods = (Entries as any).methods
        const replace = vi.fn().mockResolvedValue(undefined)
        const ctx: any = {
            activeCategory: 'Benotung',
            categoryOptions: ['Benotung', 'Berechnung', 'Verhalten', 'Weitere'],
            $route: { query: { panel: 'basic' } },
            $router: { replace },
            normalizeCategoryQuery: methods.normalizeCategoryQuery,
            isEntriesPanelActive: methods.isEntriesPanelActive,
            syncCategoryQuery: methods.syncCategoryQuery,
        }

        methods.restoreCategoryFromRoute.call(ctx)

        expect(replace).not.toHaveBeenCalled()
    })

    it('restores the current category when returning to the entries panel', () => {
        const methods = (Entries as any).methods
        const restoreCategoryFromRoute = vi.fn()
        const ctx: any = {
            activeCategory: 'Berechnung',
            $route: { query: { panel: 'entries' } },
            isEntriesPanelActive: methods.isEntriesPanelActive,
            restoreCategoryFromRoute,
        }

        ;(Entries as any).watch['$route.query.panel'].call(ctx, 'entries')

        expect(restoreCategoryFromRoute).toHaveBeenCalledWith('Berechnung')
    })

    it('shows calculation entries only for the selected area', () => {
        const ctx = {
            activeAreaId: 20,
            entries: [
                entryFixture(),
                entryFixture({ id: 2, category: 'Verhalten' }),
                entryFixture({ id: 3, teaching_entry_area_id: 20 }),
            ],
        }

        expect((Entries as any).computed.calculationEntries.call(ctx)).toEqual([expect.objectContaining({ id: 3 })])
    })

    it('shows all grading entries and their properties independently from grading parts', () => {
        const entries = [
            entryFixture({ id: 3, teaching_entry_area_id: 20, fixed_properties: ['+', '++', '-'] }),
            entryFixture({ id: 4, teaching_entry_area_id: 20, properties_mode: 'free', fixed_properties: [] }),
            entryFixture({ id: 5, teaching_entry_area_id: 20, category: 'Verhalten' }),
        ]
        const ctx = {
            activeAreaId: 20,
            entries,
        }

        expect((Entries as any).computed.calculationEntries.call(ctx)).toEqual([entries[0], entries[1]])
    })

    it('renders assigned grading entries in their grading part card', () => {
        const assignedEntry = entryFixture({
            id: 3,
            teaching_entry_area_id: 20,
            teaching_entry_grading_part_id: 100,
        })
        const ctx = {
            activeAreaId: 20,
            calculationEntries: [assignedEntry, entryFixture({ id: 4, teaching_entry_area_id: 20 })],
            gradingParts: [
                { id: 100, teaching_entry_area_id: 20, name: 'Mündlich' },
                { id: 200, teaching_entry_area_id: 10, name: 'Schriftlich' },
            ],
        }

        expect((Entries as any).computed.calculationAreas.call(ctx)).toEqual([{
            id: 'grading-part-100',
            gradingPartId: 100,
            teaching_entry_area_id: 20,
            name: 'Mündlich',
            entries: [assignedEntry],
        }])
    })

    it('keeps assigned entry cards informational while retaining part settings and assignment controls', async () => {
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            global: { stubs: { ItsGridBox: { template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true,
                'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        try {
            await wrapper.setData({ activeAreaId: 10, activeCategory: 'Berechnung', areas: [{ id: 10, name: 'Bereich' }],
                gradingParts: [{ id: 20, teaching_entry_area_id: 10, name: 'Mitarbeit' }],
                entries: [entryFixture({ short_name: 'MA', teaching_entry_grading_part_id: 20, grading_part_weight: 2 })] })
            const card = wrapper.get('.calculation-entry-list li > div')
            expect(card.get('.calculation-entry-code').text()).toBe('MA')
            expect(card.text()).not.toContain('Gewichtung innerhalb')
            expect(card.find('button, [role="button"], [tabindex]').exists()).toBe(false)
            await card.trigger('click')
            await card.trigger('keydown', { key: 'Enter' })
            expect((wrapper.vm as any).calculationDialogOpen).toBe(false)
            await wrapper.get('[aria-label="Einstellungen des Benotungsteils"]').trigger('click')
            expect((wrapper.vm as any).gradingPartDialogOpen).toBe(true)
            ;(wrapper.vm as any).closeGradingPartDialog()
            await wrapper.vm.$nextTick()
            await wrapper.get('[title="Zuordnung"]').trigger('click')
            expect((wrapper.vm as any).assignGradingPartId).toBe(20)
            expect(wrapper.find('.calculation-entry-selection-card').exists()).toBe(true)
        } finally { wrapper.unmount() }
    })

    it('preselects the entries already assigned to the selected grading part', () => {
        const methods = (Entries as any).methods
        const ctx: any = {
            calculationEntries: [
                entryFixture({ id: 1, short_name: 'M', name: 'Mitarbeit' }),
                entryFixture({ id: 2, short_name: 'S', name: 'Schularbeit', teaching_entry_grading_part_id: 100 }),
                entryFixture({ id: 3, short_name: 'P', name: 'Prüfung', teaching_entry_grading_part_id: 200 }),
            ],
            assignGradingPartId: null,
            selectedGradingEntryIds: [],
        }

        methods.toggleGradingEntryAssignment.call(ctx, { gradingPartId: 100 })

        expect(ctx.selectedGradingEntryIds).toEqual([2])
    })

    it('shows the possible values for every calculation entry type', () => {
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/settings/components/Entries.vue'), 'utf8')

        expect(source).not.toContain('Mögliche Werte:')
        expect(source).toContain('v-for="entry in assignableCalculationEntries"')
        expect(source).toContain('Benotungsteil hinzufügen')
        expect(source).toContain('@click="openCreateGradingPartDialog"')
        expect(source).toContain("entry.has_properties && entry.properties_mode !== 'fixed'")
        expect(source).toContain('Freie Eingabe')
        expect(source).toContain('Keine zusätzlichen Werte')
    })

    it('opens a blank entry in the selected area', () => {
        const methods = (Entries as any).methods
        expect((Entries as any).data().entryForm.description).toBe('')

        const ctx: any = {
            areas: [{ id: 10, name: 'Unterstufe' }],
            activeAreaId: 10,
            activeCategory: 'Weitere',
            selectedEntryId: 8,
            entryForm: null,
            formErrors: {},
            editDialogOpen: false,
            createEmptyEntry: methods.createEmptyEntry,
        }

        methods.openCreateDialog.call(ctx)

        expect(ctx.entryForm.teaching_entry_area_id).toBe(10)
        expect(ctx.entryForm.category).toBe('Weitere')
        expect(ctx.entryForm.description).toBe('')
        expect(ctx.entryForm.has_table_marking).toBe(false)
        expect(ctx.entryForm.table_marking_color).toBeNull()
        expect(ctx.editDialogOpen).toBe(true)
    })

    it('loads an existing description when editing an entry', () => {
        const methods = (Entries as any).methods
        const ctx: any = {
            selectedEntryId: null,
            entryForm: null,
            formErrors: { description: ['Veraltet'] },
            editDialogOpen: false,
        }

        methods.openEditDialog.call(ctx, entryFixture({ description: 'Hinweise zur Verwendung' }))

        expect(ctx.selectedEntryId).toBe(1)
        expect(ctx.entryForm.description).toBe('Hinweise zur Verwendung')
        expect(ctx.formErrors).toEqual({})
        expect(ctx.editDialogOpen).toBe(true)
    })

    it('shows an entry description below its title in the overview', () => {
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/settings/components/Entries.vue'), 'utf8')
        const titleIndex = source.indexOf('<span class="entry-name"')
        const descriptionIndex = source.indexOf('class="entry-description"')

        expect(titleIndex).toBeGreaterThan(-1)
        expect(descriptionIndex).toBeGreaterThan(titleIndex)
        expect(source).toContain('{{ formatEntryDescription(entry.description) }}')
        expect(source).toContain('font-size: 0.78rem')
        expect(source).toContain('white-space: pre-line')
    })

    it('renders line feeds and br markers as description line breaks', () => {
        const formatEntryDescription = (Entries as any).methods.formatEntryDescription

        expect(formatEntryDescription('Erste Zeile\nZweite Zeile')).toBe('Erste Zeile\nZweite Zeile')
        expect(formatEntryDescription('Erste Zeile<br>Zweite Zeile<BR />Dritte Zeile')).toBe(
            'Erste Zeile\nZweite Zeile\nDritte Zeile',
        )
    })

    it('saves notifications instead of properties for behaviour and other entries', async () => {
        const methods = (Entries as any).methods
        const post = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { id: 2, ...payload } } }))
        ;(globalThis as any).axios = { post }

        for (const category of ['Verhalten', 'Weitere']) {
            const ctx: any = {
                areas: [{ id: 10, name: 'Unterstufe' }],
                entries: [],
                entryForm: entryFixture({
                    category,
                    has_notifications: true,
                    notification_recipients: ['class_teacher', 'parents'],
                    eduflow_info: true,
                    has_table_marking: false,
                    table_marking_color: null,
                }),
                selectedEntryId: null,
                activeAreaId: 10,
                activeCategory: category,
                canSaveEntry: true,
                formErrors: {},
                isSaving: false,
                normalizeShortName: methods.normalizeShortName,
                closeEditDialog: methods.closeEditDialog,
                notifyError: vi.fn(),
            }

            await methods.saveEntry.call(ctx)

            expect(post).toHaveBeenLastCalledWith(
                '/api/admin/teaching/entry_definitions',
                expect.objectContaining({
                    category,
                    has_properties: false,
                    properties_mode: 'free',
                    fixed_properties: [],
                    has_notifications: true,
                    notification_recipients: ['class_teacher', 'parents'],
                    eduflow_info: true,
                }),
            )
        }
    })

    it('saves table marking and clears stale notification recipients for grading entries', async () => {
        const methods = (Entries as any).methods
        const post = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { id: 2, ...payload } } }))
        const syncEntryDefinition = vi.fn()
        ;(globalThis as any).axios = { post }
        const ctx: any = {
            areas: [{ id: 10, name: 'Unterstufe' }],
            entries: [],
            entryForm: entryFixture({
                description: '  Für Wiederholungen.  ',
                has_notifications: true,
                notification_recipients: ['student'],
                eduflow_info: true,
                has_table_marking: true,
                table_marking_color: 'purple',
            }),
            selectedEntryId: null,
            activeAreaId: 10,
            activeCategory: 'Benotung',
            canSaveEntry: true,
            formErrors: {},
            isSaving: false,
            normalizeShortName: methods.normalizeShortName,
            closeEditDialog: methods.closeEditDialog,
            notifyError: vi.fn(),
            courseStore: { syncEntryDefinition },
        }

        await methods.saveEntry.call(ctx)

        expect(post).toHaveBeenCalledWith(
            '/api/admin/teaching/entry_definitions',
            expect.objectContaining({
                has_notifications: false,
                notification_recipients: [],
                eduflow_info: false,
                has_table_marking: true,
                table_marking_color: 'purple',
                description: 'Für Wiederholungen.',
            }),
        )
        expect(syncEntryDefinition).toHaveBeenCalledWith(expect.objectContaining({
            table_marking_color: 'purple',
        }))
    })

    it('requires a configured color when table marking is enabled', () => {
        const canSaveEntry = (Entries as any).computed.canSaveEntry
        const ctx: any = {
            areas: [{ id: 10, name: 'Unterstufe' }],
            entryForm: entryFixture({ teaching_entry_area_id: 10, has_table_marking: true, table_marking_color: null }),
        }

        expect(canSaveEntry.call(ctx)).toBe(false)

        ctx.entryForm.table_marking_color = 'green'
        expect(canSaveEntry.call(ctx)).toBe(true)
    })

    it('offers exactly five table marking colors', () => {
        expect((Entries as any).data().tableMarkingColors).toEqual([
            expect.objectContaining({ value: 'blue', label: 'Blau' }),
            expect.objectContaining({ value: 'green', label: 'Grün' }),
            expect.objectContaining({ value: 'orange', label: 'Orange' }),
            expect.objectContaining({ value: 'purple', label: 'Violett' }),
            expect.objectContaining({ value: 'red', label: 'Rot' }),
        ])
    })

    it('creates and renames areas through their API', async () => {
        const methods = (Entries as any).methods
        const initialGradingPart = { id: 20, teaching_entry_area_id: 10, name: 'Unterstufe' }
        const post = vi.fn().mockResolvedValue({
            data: { data: { id: 10, name: 'Unterstufe', entry_count: 0 }, grading_part: initialGradingPart },
        })
        const put = vi.fn().mockResolvedValue({ data: { data: { id: 10, name: 'Mittelstufe', entry_count: 0 } } })
        ;(globalThis as any).axios = { post, put }
        const ctx: any = {
            areas: [],
            gradingParts: [],
            activeAreaId: null,
            editingAreaId: null,
            areaForm: { name: '  Unterstufe  ' },
            areaFormErrors: {},
            areaDialogOpen: true,
            isSavingArea: false,
            closeAreaDialog: methods.closeAreaDialog,
            notifyError: vi.fn(),
        }

        await methods.saveArea.call(ctx)
        expect(ctx.areas[0].name).toBe('Unterstufe')
        expect(ctx.gradingParts).toEqual([initialGradingPart])
        expect(post).toHaveBeenCalledWith('/api/admin/teaching/entry_areas', { name: 'Unterstufe' })

        ctx.editingAreaId = 10
        ctx.areaForm = { name: 'Mittelstufe' }
        await methods.saveArea.call(ctx)
        expect(ctx.areas[0].name).toBe('Mittelstufe')
        expect(put).toHaveBeenCalledWith('/api/admin/teaching/entry_areas/10', { name: 'Mittelstufe' })
    })

    it('keeps the selected area visible after adding a grading part', async () => {
        const methods = (Entries as any).methods
        const post = vi.fn().mockResolvedValue({ data: { data: { id: 20, teaching_entry_area_id: 10, name: 'Mündlich' } } })
        ;(globalThis as any).axios = { post }
        const ctx: any = {
            gradingParts: [],
            activeAreaId: 10,
            gradingPartForm: { name: 'Mündlich', weight: 6, is_required: false },
            gradingPartWeightValid: true,
            gradingPartFormErrors: {},
            gradingPartDialogOpen: true,
            isSavingGradingPart: false,
            closeGradingPartDialog: methods.closeGradingPartDialog,
            notifyError: vi.fn(),
        }

        await methods.saveGradingPart.call(ctx)

        expect(ctx.activeAreaId).toBe(10)
        expect(ctx.gradingParts).toContainEqual(expect.objectContaining({ id: 20, name: 'Mündlich' }))
        expect(post).toHaveBeenCalledWith('/api/admin/teaching/entry_grading_parts', {
            teaching_entry_area_id: 10,
            allowed_entry_types: 'all',
            name: 'Mündlich',
            weight: 6,
            is_required: false,
            fixed_percentage: null,
        })
    })

    it('prefills and updates an existing grading part', async () => {
        const methods = (Entries as any).methods
        const updatedGradingPart = { id: 20, teaching_entry_area_id: 10, name: 'Mitarbeit', weight: 2.5, is_required: false }
        const put = vi.fn().mockResolvedValue({ data: { data: updatedGradingPart } })
        ;(globalThis as any).axios = { put }
        const ctx: any = {
            gradingParts: [{ id: 20, teaching_entry_area_id: 10, name: 'Mündlich' }],
            activeAreaId: 10,
            editingGradingPartId: null,
            gradingPartForm: { name: '' },
            gradingPartWeightValid: true,
            gradingPartFormErrors: {},
            gradingPartDialogOpen: false,
            isSavingGradingPart: false,
            closeGradingPartDialog: methods.closeGradingPartDialog,
            notifyError: vi.fn(),
        }

        methods.openEditGradingPartDialog.call(ctx, {
            gradingPartId: 20,
            name: 'Mündlich',
            weight: 6,
            is_required: true,
        })

        expect(ctx.editingGradingPartId).toBe(20)
        expect(ctx.gradingPartForm.name).toBe('Mündlich')
        expect(ctx.gradingPartForm.weight).toBe(6)
        expect(ctx.gradingPartForm.is_required).toBe(true)
        expect(ctx.gradingPartDialogOpen).toBe(true)

        ctx.gradingPartForm.name = 'Mitarbeit'
        ctx.gradingPartForm.weight = '2.5'
        ctx.gradingPartForm.is_required = false
        await methods.saveGradingPart.call(ctx)

        expect(put).toHaveBeenCalledWith('/api/admin/teaching/entry_grading_parts/20', {
            name: 'Mitarbeit',
            weight: 2.5,
            is_required: false,
            fixed_percentage: null,
            allowed_entry_types: 'all',
        })
        expect(ctx.gradingParts).toEqual([updatedGradingPart])
        expect(ctx.editingGradingPartId).toBeNull()
    })

    it.each([['6', true], ['2.5', true], ['0.001', true], ['', false], [null, false], ['0', false], ['-1', false], ['1.0001', false], ['Infinity', false], ['10000000', false]])('validates grading weight %s', (weight, valid) => {
        expect((Entries as any).computed.gradingPartWeightValid.call({ gradingPartForm: { weight } })).toBe(valid)
    })

    it('starts new and legacy grading parts with equal weight', () => {
        const methods = (Entries as any).methods
        const ctx: any = { activeAreaId: 10 }
        methods.openCreateGradingPartDialog.call(ctx)
        expect(ctx.gradingPartForm.weight).toBe(1)
        expect(ctx.gradingPartForm.is_required).toBe(false)
        methods.openEditGradingPartDialog.call(ctx, { gradingPartId: 20, name: 'Mitarbeit' })
        expect(ctx.gradingPartForm.weight).toBe(1)
        expect(ctx.gradingPartForm.is_required).toBe(false)
    })

    it('creates a grading part without choosing the new point-sum method', async () => {
        const methods = (Entries as any).methods
        const ctx: any = { activeAreaId: 10, gradingParts: [], gradingPartWeightValid: true,
            closeGradingPartDialog: methods.closeGradingPartDialog, notifyError: vi.fn() }
        const post = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { id: 20, ...payload } } }))
        vi.stubGlobal('axios', { post })
        try {
            methods.openCreateGradingPartDialog.call(ctx)
            expect((Entries as any).computed.gradingPartUsesPointSum.call(ctx)).toBe(false)
            ctx.gradingPartForm.name = ' Neuer Teil '
            await methods.saveGradingPart.call(ctx, true)
            expect(post).toHaveBeenCalledWith('/api/admin/teaching/entry_grading_parts', {
                teaching_entry_area_id: 10, name: 'Neuer Teil', is_required: false, fixed_percentage: null, allowed_entry_types: 'all', weight: 1,
            })
            methods.openEditGradingPartDialog.call(ctx, { gradingPartId: 20, name: 'Neuer Teil' })
            expect((Entries as any).computed.gradingPartUsesPointSum.call(ctx)).toBe(true)
        } finally { vi.unstubAllGlobals() }
    })

    it.each(['all', 'points'])('saves and restores allowed entry types %s', async (allowed) => {
        const methods = (Entries as any).methods
        const ctx: any = { activeAreaId: 10, gradingParts: [], gradingPartWeightValid: true,
            closeGradingPartDialog: methods.closeGradingPartDialog, notifyError: vi.fn() }
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { id: 20, ...payload } } }))
        vi.stubGlobal('axios', { put })
        try {
            methods.openCreateGradingPartDialog.call(ctx)
            expect(ctx.gradingPartForm.allowed_entry_types).toBe('all')
            methods.openEditGradingPartDialog.call(ctx, { gradingPartId: 20, name: 'Prüfung' })
            expect(ctx.gradingPartForm.allowed_entry_types).toBe('all')
            ctx.gradingPartForm.allowed_entry_types = allowed
            await methods.saveGradingPart.call(ctx)
            expect(put).toHaveBeenCalledWith(expect.any(String), expect.objectContaining({ allowed_entry_types: allowed }))
            methods.openEditGradingPartDialog.call(ctx, { ...ctx.gradingParts[0], gradingPartId: 20 })
            expect(ctx.gradingPartForm.allowed_entry_types).toBe(allowed)
        } finally { vi.unstubAllGlobals() }
    })

    it.each(['overall', 'individual'])('saves point assessment %s, restores it and excludes it for unrestricted parts', async (mode) => {
        const methods = (Entries as any).methods
        const ctx: any = { activeAreaId: 10, gradingParts: [], gradingPartWeightValid: true,
            closeGradingPartDialog: methods.closeGradingPartDialog, notifyError: vi.fn() }
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { id: 20, ...payload } } }))
        vi.stubGlobal('axios', { put })
        try {
            methods.openCreateGradingPartDialog.call(ctx)
            expect(ctx.gradingPartForm.points_assessment_mode).toBe('individual')
            methods.openEditGradingPartDialog.call(ctx, { gradingPartId: 20, name: 'Prüfung', allowed_entry_types: 'points' })
            expect(ctx.gradingPartForm.points_assessment_mode).toBe('individual')
            ctx.gradingPartForm.points_assessment_mode = mode
            await methods.saveGradingPart.call(ctx)
            expect(put).toHaveBeenLastCalledWith(expect.any(String), expect.objectContaining({ allowed_entry_types: 'points', points_assessment_mode: mode }))
            const saved = { ...ctx.gradingParts[0], gradingPartId: 20 }
            methods.openEditGradingPartDialog.call(ctx, saved)
            expect(ctx.gradingPartForm.points_assessment_mode).toBe(mode)
            ctx.gradingPartForm.points_assessment_mode = mode === 'overall' ? 'individual' : 'overall'
            methods.closeGradingPartDialog.call(ctx)
            methods.openEditGradingPartDialog.call(ctx, saved)
            expect(ctx.gradingPartForm.points_assessment_mode).toBe(mode)
            ctx.gradingPartForm.allowed_entry_types = 'all'
            await methods.saveGradingPart.call(ctx)
            expect(put.mock.calls.at(-1)[1]).not.toHaveProperty('points_assessment_mode')
        } finally { vi.unstubAllGlobals() }
    })

    it('keeps legacy per-entry weights and thresholds inactive under the new point sum', () => {
        const entry = entryFixture({ properties_mode: 'points', maximum_points: 5, teaching_entry_grading_part_id: 20,
            points_grade_thresholds: null, grading_part_weight: null })
        const part = { id: 20, allowed_entry_types: 'points', points_assessment_mode: 'sum_percent' }
        const ctx = { gradingParts: [part], calculationDialogEntry: entry, calculationEntries: [entry, { ...entry, id: 2 }] }

        expect((Entries as any).computed.calculationDialogHasPartAssessment.call(ctx)).toBe(false)
        expect((Entries as any).methods.entryCalculationIssue.call(ctx, entry)).toBe('')
    })

    it.each(['sum_percent', 'plus_minus', 'grade_each', 'grade_mean', 'sign_grade', 'sign_adjust'])('saves method %s without changing the assignment filter or requiring old thresholds', async (method) => {
        const methods = (Entries as any).methods
        const original = { id: 20, gradingPartId: 20, name: 'Aufträge', allowed_entry_types: 'points',
            points_assessment_mode: 'overall', weight: 3, is_required: true }
        if (method.startsWith('grade_')) Object.assign(original, { entries: [entryFixture({ properties_mode: 'fixed', fixed_properties: ['1', '2', '3', '4', '5'] })] })
        if (method.startsWith('sign_')) Object.assign(original, { entries: [entryFixture({ properties_mode: 'free', fixed_properties: ['+', '0'] })] })
        const updated = { ...original, points_assessment_mode: method }
        const put = vi.fn().mockResolvedValue({ data: { data: updated } })
        vi.stubGlobal('axios', { put })
        try {
            const ctx: any = { activeAreaId: 10, gradingParts: [original], gradingPartWeightValid: false,
                gradingPartOverallThresholdError: 'Notengrenzen fehlen', closeGradingPartDialog: methods.closeGradingPartDialog,
                gradingPartOccurrenceError: methods.gradingPartOccurrenceError, notifyError: vi.fn() }
            methods.openEditGradingPartDialog.call(ctx, original)
            ctx.gradingPartCalculationMethod = method
            if (method.startsWith('sign_')) ctx.gradingPartSignPurpose = method
            if (method === 'sign_grade') ctx.gradingPartSignThresholds = { 4: -2, 3: 0, 2: 2, 1: 4 }

            await methods.saveGradingPart.call(ctx, true)

            expect(put).toHaveBeenCalledWith('/api/admin/teaching/entry_grading_parts/20', {
                name: 'Aufträge', points_assessment_mode: method,
                ...(method.startsWith('grade_') ? { is_required: true, entry_standard_grade_occurrences: [{ entry_definition_id: 1, configuration: { mode: 'single', count: null } }] } : {}),
                ...(method === 'sign_grade' ? { sign_grade_thresholds: { 4: -2, 3: 0, 2: 2, 1: 4 } } : {}),
                ...(method === 'sign_adjust' ? { sign_adjustment: { improvement_factor: null, max_improvement: null, deterioration_factor: null, max_deterioration: null } } : {}),
            })
            expect(ctx.gradingParts).toEqual([updated])
        } finally { vi.unstubAllGlobals() }
    })

    it.each([false, true, undefined])('restores and saves the standard grade requirement %s through the existing setting', async (required) => {
        const methods = (Entries as any).methods
        const entries = [entryFixture({ properties_mode: 'grades', fixed_properties: ['1', '2', '3', '4', '5'], standard_grade_occurrences: { mode: 'single' } })]
        const original = { id: 20, gradingPartId: 20, name: 'Prüfung', points_assessment_mode: 'grade_each', is_required: required, entries }
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { ...original, ...payload } } }))
        vi.stubGlobal('axios', { put })
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            global: { stubs: { ItsGridBox: { template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true,
                'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        try {
            const vm = wrapper.vm as any
            vm.activeAreaId = 10
            vm.gradingParts = [original]
            vm.openEditGradingPartDialog(original)
            await vm.$nextTick()
            expect(vm.gradingPartForm.is_required).toBe(required ?? false)
            const choices = wrapper.get('[aria-label="Verbindlichkeit der Standardnote"]')
            expect(choices.text()).toContain('Optional')
            expect(choices.text()).toContain('Verpflichtend')
            const section = wrapper.get('[aria-labelledby="grading-part-calculation-title"]')
            expect(section.element.firstElementChild).toBe(choices.element)
            vm.gradingPartForm.is_required = !(required ?? false)
            await vm.saveGradingPart(true)
            expect(put).toHaveBeenLastCalledWith('/api/admin/teaching/entry_grading_parts/20', { name: 'Prüfung', points_assessment_mode: 'grade_each', is_required: !(required ?? false), entry_standard_grade_occurrences: [{ entry_definition_id: 1, configuration: { mode: 'single', count: null } }] })
            vm.openEditGradingPartDialog({ ...vm.gradingParts[0], gradingPartId: 20 })
            expect(vm.gradingPartForm.is_required).toBe(!(required ?? false))
        } finally { wrapper.unmount(); vi.unstubAllGlobals() }
    })

    it.each(['points', 'all', 'non_points'])('saves assignment filter %s without changing existing assignments or calculation mode', async (allowed) => {
        const methods = (Entries as any).methods
        const original = { id: 20, name: 'Aufträge', allowed_entry_types: allowed === 'all' ? 'points' : 'all', points_assessment_mode: 'sum_percent' }
        const updated = { ...original, allowed_entry_types: allowed }
        const put = vi.fn().mockResolvedValue({ data: { data: updated } })
        const post = vi.fn()
        const remove = vi.fn()
        vi.stubGlobal('axios', { put, post, delete: remove })
        try {
            const ctx: any = { assignGradingPartId: 20, selectedGradingEntryIds: [1], assignmentAllowedEntryTypes: allowed,
                gradingParts: [original], calculationEntries: [entryFixture({ properties_mode: allowed === 'non_points' ? 'plus_minus' : 'points', teaching_entry_grading_part_id: 20 })],
                cancelGradingEntryAssignment: methods.cancelGradingEntryAssignment, notifyError: vi.fn() }

            await methods.saveGradingEntryAssignments.call(ctx)

            expect(put).toHaveBeenCalledWith('/api/admin/teaching/entry_grading_parts/20', { name: 'Aufträge', allowed_entry_types: allowed })
            expect(ctx.gradingParts).toEqual([updated])
            expect(post).not.toHaveBeenCalled()
            expect(remove).not.toHaveBeenCalled()
            expect(ctx.assignmentAllowedEntryTypes).toBeNull()
        } finally { vi.unstubAllGlobals() }
    })

    it('rejects a filter switch with incompatible selected assignments without changing saved data', async () => {
        const put = vi.fn()
        const remove = vi.fn()
        vi.stubGlobal('axios', { put, delete: remove })
        try {
            const ctx: any = { assignGradingPartId: 20, selectedGradingEntryIds: [1], assignmentAllowedEntryTypes: 'points',
                gradingParts: [{ id: 20, allowed_entry_types: 'all' }],
                calculationEntries: [entryFixture({ properties_mode: 'free', teaching_entry_grading_part_id: 20 })], notifyError: vi.fn() }

            await (Entries as any).methods.saveGradingEntryAssignments.call(ctx)

            expect(put).not.toHaveBeenCalled()
            expect(remove).not.toHaveBeenCalled()
            expect(ctx.notifyError).toHaveBeenCalled()
            expect(ctx.selectedGradingEntryIds).toEqual([1])
        } finally { vi.unstubAllGlobals() }
    })

    it('renames a grading part without changing its calculation settings or requiring thresholds', async () => {
        const methods = (Entries as any).methods
        const original = { id: 20, gradingPartId: 20, name: 'Aufträge', weight: 6, fixed_percentage: 30,
            is_required: true, allowed_entry_types: 'points', points_assessment_mode: 'overall',
            individual_points_weighting_mode: 'points', overall_points_grade_thresholds: null }
        const updated = { ...original, name: 'Arbeitsaufträge' }
        const put = vi.fn().mockResolvedValue({ data: { data: updated } })
        vi.stubGlobal('axios', { put })
        const ctx: any = { activeAreaId: 10, gradingParts: [original], gradingPartWeightValid: false,
            gradingPartOverallThresholdError: 'Notengrenzen fehlen', gradingPartHasNonPointEntries: true,
            closeGradingPartDialog: methods.closeGradingPartDialog, notifyError: vi.fn() }

        methods.openEditGradingPartDialog.call(ctx, original, 'name')
        expect(ctx.gradingPartDialogMode).toBe('name')
        ctx.gradingPartForm.name = '  Arbeitsaufträge  '
        await methods.saveGradingPart.call(ctx)

        expect(put).toHaveBeenCalledWith('/api/admin/teaching/entry_grading_parts/20', { name: 'Arbeitsaufträge' })
        expect(ctx.gradingParts).toEqual([updated])
        expect(ctx.gradingPartDialogOpen).toBe(false)
        methods.openEditGradingPartDialog.call(ctx, updated)
        expect(ctx.gradingPartDialogMode).toBe('settings')
        expect(ctx.gradingPartForm.weight).toBe(6)
        expect(ctx.gradingPartForm.fixed_percentage).toBe(30)
        expect(ctx.gradingPartForm.is_required).toBe(true)
        expect(ctx.gradingPartForm.points_assessment_mode).toBe('overall')
    })

    it('keeps incompatible assignment options visible and disables them', async () => {
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({ areas: [{ id: 10, name: 'Unterstufe' }], activeAreaId: 10,
                activeCategory: 'Berechnung', assignGradingPartId: 20,
                gradingParts: [{ id: 20, teaching_entry_area_id: 10, name: 'Aufträge', allowed_entry_types: 'points' }],
                entries: [entryFixture({ id: 1, name: 'Punkteauftrag', properties_mode: 'points', maximum_points: 5 }),
                    ...['fixed', 'free', 'plus', 'plus_minus'].map((mode, index) =>
                        entryFixture({ id: index + 2, name: `Anderer Typ ${mode}`, properties_mode: mode }))] }),
            global: { stubs: { ItsGridBox: { template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true,
                'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        try {
            expect(wrapper.findAll('.calculation-entry-selection-card')).toHaveLength(5)
            expect(wrapper.find('.calculation-entry-selection-card').text()).toContain('Punkteauftrag')
            expect(wrapper.findAll('.calculation-entry-selection-card:disabled')).toHaveLength(4)
            expect(wrapper.text()).toContain('Nicht zulässig für die gewählten Typengruppen')
            expect(wrapper.text()).toContain('5 Eintragstypen')

            await wrapper.setData({ assignmentAllowedEntryTypes: 'all' })

            expect(wrapper.findAll('.calculation-entry-selection-card')).toHaveLength(5)
            expect(wrapper.text()).toContain('Anderer Typ fixed')
            expect(wrapper.findAll('.calculation-entry-selection-card:disabled')).toHaveLength(0)
            ;(wrapper.vm as any).assignmentEntryTypeGroups = ['signs', 'grades']
            await wrapper.vm.$nextTick()
            expect(wrapper.findAll('.calculation-entry-selection-card')).toHaveLength(5)
            expect(wrapper.findAll('.calculation-entry-selection-card:disabled')).toHaveLength(1)
            expect((wrapper.vm as any).assignmentAllowedEntryTypes).toBe('signs_note')
            ;(wrapper.vm as any).assignmentEntryTypeGroups = ['signs', 'points', 'grades']
            expect((wrapper.vm as any).assignmentAllowedEntryTypes).toBe('signs_note')
            ;(wrapper.vm as any).assignmentEntryTypeGroups = []
            await wrapper.vm.$nextTick()
            expect(wrapper.findAll('.calculation-entry-selection-card')).toHaveLength(5)
            expect(wrapper.findAll('.calculation-entry-selection-card:disabled')).toHaveLength(5)
            expect((wrapper.vm as any).hasGradingEntryAssignmentChanges).toBe(false)
        } finally { wrapper.unmount() }
    })

    it.each([
        [['plus_minus'], true], [['plus_minus', 'plus_minus'], true], [['points'], false], [['points', 'points'], false], [['plus_minus', 'points'], false], [[], false], [['free'], false],
    ])('uses actual assigned modes %j to restrict pure plus-minus parts', async (modes, pure) => {
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            global: { stubs: { ItsGridBox: { template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true, 'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        try {
            const onlyPoints = modes.length > 0 && modes.every((mode) => mode === 'points')
            ;(wrapper.vm as any).openEditGradingPartDialog({ gradingPartId: 20, name: 'Mitarbeit', allowed_entry_types: 'all', points_assessment_mode: onlyPoints ? 'plus_minus' : 'individual', entries: (modes as string[]).map((properties_mode) => ({ properties_mode })) })
            await wrapper.vm.$nextTick()
            expect((wrapper.vm as any).gradingPartOnlyPlusMinus).toBe(pure)
            expect((wrapper.vm as any).gradingPartCalculationMethod).toBe(pure ? 'plus_minus' : 'sum_percent')
            if (pure) {
                expect((wrapper.vm as any).gradingPartSignPurpose).toBeNull()
                expect(wrapper.find('.grading-part-sign-readonly').exists()).toBe(true)
                expect(wrapper.find('[aria-labelledby="grading-part-calculation-title"]').exists()).toBe(false)
                expect(wrapper.find('[aria-label="Verwendung des Plus-Minus-Saldos"]').exists()).toBe(false)
                expect(wrapper.find('[aria-label="Berechnungsmethode"]').exists()).toBe(false)
            } else {
                const section = wrapper.get('[aria-labelledby="grading-part-calculation-title"]')
                expect(section.text().includes('Alle Punkte addieren')).toBe(true)
                expect(section.text().includes('Plus und Minus gegenrechnen')).toBe(!onlyPoints)
                expect(wrapper.find('.grading-part-sign-readonly').exists()).toBe(false)
            }
        } finally { wrapper.unmount() }
    })

    it.each([
        [[{ has_properties: true, properties_mode: 'fixed', fixed_properties: ['5', '3', '1', '2', '4'], standard_grade_occurrences: { mode: 'fixed', count: 2 } }], true],
        [[{ has_properties: true, properties_mode: 'free', fixed_properties: ['1', '2', '3', '4', '5'] }], false],
        [[{ has_properties: true, properties_mode: 'fixed', fixed_properties: ['1', '2', '3', '4', '5', 'NB'] }], false],
        [[{ has_properties: true, properties_mode: 'fixed', fixed_properties: ['1', '2', '3', '4', '5'] }, { properties_mode: 'points' }], false],
        [[], false],
    ])('offers the two grade methods only for actual standard grade types %j', async (entries, pure) => {
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            global: { stubs: { ItsGridBox: { template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true,
                'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        try {
            ;(wrapper.vm as any).openEditGradingPartDialog({ gradingPartId: 20, name: 'Prüfung', points_assessment_mode: 'grade_mean', entries })
            await wrapper.vm.$nextTick()
            const section = wrapper.get('[aria-labelledby="grading-part-calculation-title"]')
            expect(section.text().includes('Jede Note extra rechnen')).toBe(pure)
            expect(section.text().includes('Notendurchschnitt')).toBe(pure)
            expect(section.text().includes('Alle Punkte addieren')).toBe(!pure)
            expect(section.text().includes('Plus und Minus gegenrechnen')).toBe(!pure)
            expect((wrapper.vm as any).gradingPartCalculationMethod).toBe(pure ? 'grade_mean' : 'sum_percent')
            if (pure) expect(section.find('.point-sum-grade-scale').exists()).toBe(false)
        } finally { wrapper.unmount() }
    })

    it.each([
        ['free', ['+', '++', '---', '−−'], true], ['fixed', ['++++', '-'], true],
        ['free', ['+', '0'], true], ['fixed', ['-', '0'], true], ['free', ['0'], false],
        ['fixed', ['+', '-', 'F'], false], ['free', [], false],
    ])('recognizes configured %s signs %j without treating mixed lists as pure', async (properties_mode, fixed_properties, pure) => {
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            global: { stubs: { ItsGridBox: { template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true,
                'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        try {
            ;(wrapper.vm as any).openEditGradingPartDialog({ gradingPartId: 20, name: 'Mitarbeit', allowed_entry_types: 'all', entries: [{ properties_mode, fixed_properties }] })
            await wrapper.vm.$nextTick()
            expect((wrapper.vm as any).gradingPartOnlyPlusMinus).toBe(pure)
            expect((wrapper.vm as any).gradingPartCalculationMethod).toBe(pure ? 'plus_minus' : 'sum_percent')
            if (pure) {
                expect(wrapper.find('.grading-part-sign-readonly').exists()).toBe(true)
                expect(wrapper.find('[aria-labelledby="grading-part-calculation-title"]').exists()).toBe(false)
            } else {
                expect(wrapper.get('[aria-labelledby="grading-part-calculation-title"]').text().includes('Alle Punkte addieren')).toBe(true)
            }
        } finally { wrapper.unmount() }
    })

    it.each([['plus_minus', null], ['sign_grade', 'sign_grade'], ['sign_adjust', 'sign_adjust'], ['sign_points', 'sign_points']])('opens saved sign mode %s read-only without automatic conversion of its stored purpose %s', async (mode, purpose) => {
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            global: { stubs: { ItsGridBox: { template: '<div><slot /></div>' }, 'v-tabs': true, 'v-tab': true,
                'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true } },
        })
        try {
            ;(wrapper.vm as any).openEditGradingPartDialog({ gradingPartId: 20, name: 'Mitarbeit', points_assessment_mode: mode,
                entries: [{ properties_mode: 'free', fixed_properties: ['+', '0'] }] })
            await wrapper.vm.$nextTick()
            expect((wrapper.vm as any).gradingPartOnlyPlusMinus).toBe(true)
            expect((wrapper.vm as any).gradingPartCalculationMethod).toBe('plus_minus')
            expect((wrapper.vm as any).gradingPartSignPurpose).toBe(purpose)
            const card = wrapper.get('.grading-part-sign-readonly')
            expect(card.get('.dialog-header').text()).toBe('Mitarbeit')
            expect(card.find('[aria-label="Dialog schließen"]').exists()).toBe(true)
            expect(card.find('[aria-labelledby="grading-part-calculation-title"]').exists()).toBe(false)
            expect(card.find('[aria-label="Berechnungsmethode"]').exists()).toBe(false)
            expect(card.find('[aria-label="Verwendung des Plus-Minus-Saldos"]').exists()).toBe(false)
            expect(card.findAll('v-text-field')).toHaveLength(0)
            expect(card.find('[type="submit"]').exists()).toBe(false)
            expect(card.text()).not.toContain('Speichern')
            expect(card.text()).not.toContain('Abbrechen')
            expect(card.text()).not.toContain('Plus und Minus werden gegengerechnet')
            expect(card.text()).not.toContain('Verbesserungsfaktor')
            expect(card.text()).not.toContain('Mindest-Saldo')
            expect(card.text()).not.toContain('Fixe Punkte')
        } finally { wrapper.unmount() }
    })

    const gradingPartDialogStubs = {
        ItsGridBox: { template: '<div><slot /></div>' },
        'v-tabs': true, 'v-tab': true, 'v-checkbox': true, 'v-switch': true, 'v-textarea': true, 'v-combobox': true,
        'v-dialog': defineComponent({
            props: { modelValue: { type: Boolean, default: false } },
            template: '<div v-if="modelValue" class="grading-part-dialog" role="dialog"><slot /></div>',
        }),
    }

    it('shows fixed and stored symbol values per assigned entry and closes without writing', async () => {
        const put = vi.fn()
        const post = vi.fn()
        vi.stubGlobal('axios', { put, post })
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({
                activeAreaId: 10,
                activeCategory: 'Berechnung',
                gradingParts: [{ id: 20, teaching_entry_area_id: 10, name: 'Mitarbeit', points_assessment_mode: 'sign_adjust',
                    sign_adjustment: { improvement_factor: '0.5', max_improvement: '1', deterioration_factor: '0.5', max_deterioration: '1' } }],
                entries: [
                    entryFixture({ id: 1, name: 'Mitarbeit Zeichen', properties_mode: 'free', calculation_mode: 'plus_minus',
                        fixed_properties: ['+', '0', '~'], teaching_entry_grading_part_id: 20,
                        property_evaluations: [
                            { property: '0', evaluation: 0 }, { property: '~', evaluation: 0.25 },
                            { property: '+', evaluation: 2 }, { property: 'F', evaluation: 'ignored' },
                            { property: 'leer', evaluation: null },
                        ],
                        sign_scale: [{ property: 'historisch', evaluation: 1.5 }] }),
                    entryFixture({ id: 2, name: 'Kurzmitarbeit', properties_mode: 'plus_minus', calculation_mode: 'plus_minus',
                        fixed_properties: ['+', '-'], teaching_entry_grading_part_id: 20,
                        property_evaluations: [{ property: '-', evaluation: -1 }, { property: 'knapp−', evaluation: -0.5 }] }),
                    entryFixture({ id: 3, name: 'Anderer Teil', properties_mode: 'plus_minus', calculation_mode: 'plus_minus',
                        fixed_properties: ['+', 'fremd'], teaching_entry_grading_part_id: 99,
                        property_evaluations: [{ property: 'fremd', evaluation: 2 }] }),
                ],
            }),
            global: { stubs: gradingPartDialogStubs },
        })
        try {
            const vm = wrapper.vm as any
            vm.openEditGradingPartDialog(vm.calculationAreas.find((part: any) => part.gradingPartId === 20))
            await vm.$nextTick()

            const dialog = wrapper.get('[role="dialog"]')
            const card = dialog.get('.grading-part-sign-readonly')
            expect(card.get('.dialog-header').text()).toBe('Mitarbeit')
            expect(dialog.find('v-card[tag="form"]').exists()).toBe(false)
            expect(card.findAll('v-text-field')).toHaveLength(0)
            expect(card.find('[type="submit"]').exists()).toBe(false)
            expect(card.find('[aria-label="Verwendung des Plus-Minus-Saldos"]').exists()).toBe(false)
            expect(card.text()).not.toContain('Zweck')
            expect(card.text()).not.toContain('Verbesserungsfaktor')
            expect(card.text()).not.toContain('Speichern')
            expect(card.text()).not.toContain('Abbrechen')
            expect(card.text()).not.toContain('Plus und Minus werden gegengerechnet')

            const sections = card.findAll('section')
            expect(sections.map((section: any) => section.attributes('aria-label'))).toEqual(['Mitarbeit Zeichen', 'Kurzmitarbeit'])
            const pairs = (scope: any) => scope.findAll('li.calculation-property').map((item: any) => [
                item.get('.calculation-property-name').text(), item.get('.calculation-evaluation').text(),
            ])
            expect(pairs(sections[0])).toHaveLength(5)
            expect(pairs(sections[0])).toEqual(expect.arrayContaining([
                ['+', '+1'], ['-', '-1'], ['0', '0'], ['~', '+0,25'], ['F', 'NB'],
            ]))
            expect(pairs(sections[1])).toEqual(expect.arrayContaining([['+', '+1'], ['-', '-1'], ['knapp−', '-0,5']]))
            expect(card.text()).not.toContain('historisch')
            expect(card.text()).not.toContain('leer')
            expect(card.text()).not.toContain('fremd')
            expect(card.text()).not.toContain('Keine gespeicherten Werte.')

            await card.get('[aria-label="Dialog schließen"]').trigger('click')
            await vm.$nextTick()
            expect(vm.gradingPartDialogOpen).toBe(false)
            expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
            expect(put).not.toHaveBeenCalled()
            expect(post).not.toHaveBeenCalled()
        } finally { wrapper.unmount(); vi.unstubAllGlobals() }
    })

    it.each([
        ['Berechnung neu', 'plus_minus', null],
        ['Berechnung neu', 'plus', [['+', '+1']]],
        ['Berechnung', 'plus_minus', [['+', '+1'], ['-', '-1']]],
        ['Berechnung', 'plus', [['+', '+1']]],
    ])('shows the read-only sign details in %s for %s without stored custom values', async (activeCategory, properties_mode, expectedValues) => {
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({
                activeAreaId: 10,
                activeCategory,
                entries: [entryFixture({ id: 1, name: 'Mitarbeit', properties_mode, calculation_mode: 'plus_minus',
                    fixed_properties: ['+', '-', '0'], teaching_entry_grading_part_id: 20,
                    property_evaluations: [{ property: '~', evaluation: null }],
                    sign_scale: [{ property: '~', evaluation: 0.5 }] })],
                gradingParts: [{ id: 20, teaching_entry_area_id: 10, name: 'Mitarbeit', points_assessment_mode: 'plus_minus' }],
            }),
            global: { stubs: gradingPartDialogStubs },
        })
        try {
            const vm = wrapper.vm as any
            vm.openEditGradingPartDialog(vm.calculationAreas[0])
            await vm.$nextTick()

            if (activeCategory === 'Berechnung neu') {
                // Legacy part dialogs are not rendered in Berechnung neu; read-only helper data stays computable.
                expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
                expect(vm.gradingPartShowsSignSummary).toBe(expectedValues === null)
                const groups = vm.gradingPartReadonlySignGroups
                expect(groups).toHaveLength(1)
                const pairs = groups[0].entry.property_evaluations
                    .filter((item: any) => item.property !== '-' || properties_mode !== 'plus')
                    .map((item: any) => [item.property, item.evaluation])
                expect(pairs).toEqual(expect.arrayContaining(
                    expectedValues === null
                        ? [['+', 1], ['-', -1]]
                        : expectedValues.map(([property, value]: string[]) => [property, Number(value.replace('+', ''))]),
                ))
                return
            }

            const card = wrapper.get('[role="dialog"] .grading-part-sign-readonly')
            expect(card.get('.dialog-header').text()).toBe('Mitarbeit')
            if (expectedValues === null) {
                expect(card.text()).toContain('LF-Typ')
                expect(card.text()).toContain('Plus/Minus')
                expect(card.text()).toContain('Plus und Minus werden addiert.')
                expect(card.find('li.calculation-property').exists()).toBe(false)
            } else {
                expect(card.findAll('li.calculation-property').map((item) => [
                    item.get('.calculation-property-name').text(), item.get('.calculation-evaluation').text(),
                ])).toEqual(expectedValues)
            }
            expect(card.text()).not.toContain('Keine gespeicherten Werte.')
            expect(card.find('[aria-label="Verwendung des Plus-Minus-Saldos"]').exists()).toBe(false)
            expect(card.find('[type="submit"]').exists()).toBe(false)
        } finally { wrapper.unmount() }
    })

    it.each([
        ['sum_percent', [entryFixture({ id: 1, properties_mode: 'points', maximum_points: 20, teaching_entry_grading_part_id: 20 })]],
        ['sum_percent', [entryFixture({ id: 1, properties_mode: 'plus_minus', teaching_entry_grading_part_id: 20 }), entryFixture({ id: 2, properties_mode: 'points', maximum_points: 10, teaching_entry_grading_part_id: 20 })]],
        ['grade_each', [
            entryFixture({ id: 1, properties_mode: 'fixed', fixed_properties: ['1', '2', '3', '4', '5'], teaching_entry_grading_part_id: 20 }),
            entryFixture({ id: 2, properties_mode: 'fixed', fixed_properties: ['1', '2', '3', '4', '5'], teaching_entry_grading_part_id: 20 }),
        ]],
    ])('keeps non-pure settings for saved mode %s editable', async (mode, entries) => {
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            global: { stubs: gradingPartDialogStubs },
        })
        try {
            const vm = wrapper.vm as any
            vm.openEditGradingPartDialog({ gradingPartId: 20, name: 'Prüfung', points_assessment_mode: mode, entries })
            await vm.$nextTick()

            const dialog = wrapper.get('[role="dialog"]')
            expect(dialog.find('.grading-part-sign-readonly').exists()).toBe(false)
            expect(dialog.find('v-card[tag="form"]').exists()).toBe(true)
            expect(dialog.get('#grading-part-calculation-title').text()).toBe('Notenberechnung')
            expect(dialog.find('[aria-label="Berechnungsmethode"]').exists()).toBe(true)
            expect(dialog.findAll('v-btn').some((button: any) => button.text() === 'Abbrechen')).toBe(true)
            expect(dialog.get('[type="submit"]').text()).toBe('Speichern')
        } finally { wrapper.unmount() }
    })

    it('keeps rename and create dialogs of pure sign parts editable and saves only the renamed name', async () => {
        const put = vi.fn().mockImplementation((_url, payload) => Promise.resolve({ data: { data: { id: 20, ...payload } } }))
        vi.stubGlobal('axios', { put })
        const wrapper = shallowMount({ ...Entries, beforeMount() {} }, {
            data: () => ({
                activeAreaId: 10,
                activeCategory: 'Berechnung',
                entries: [entryFixture({ id: 1, properties_mode: 'plus_minus', teaching_entry_grading_part_id: 20,
                    property_evaluations: [{ property: '+', evaluation: 1 }] })],
                gradingParts: [{ id: 20, teaching_entry_area_id: 10, name: 'Mitarbeit', points_assessment_mode: 'plus_minus', weight: 1 }],
            }),
            global: { stubs: gradingPartDialogStubs },
        })
        try {
            const vm = wrapper.vm as any
            vm.openEditGradingPartDialog(vm.calculationAreas[0], 'name')
            await vm.$nextTick()
            let dialog = wrapper.get('[role="dialog"]')
            expect(dialog.find('.grading-part-sign-readonly').exists()).toBe(false)
            expect(dialog.find('v-card[tag="form"]').exists()).toBe(true)
            expect(dialog.find('[label="Name des Benotungsteils"]').exists()).toBe(true)
            vm.gradingPartForm.name = 'Engagement'
            await vm.saveGradingPart(vm.gradingPartUsesPointSum)
            expect(put).toHaveBeenCalledTimes(1)
            expect(put).toHaveBeenCalledWith('/api/admin/teaching/entry_grading_parts/20', { name: 'Engagement' })

            vm.openEditGradingPartDialog({ ...vm.gradingParts[0], gradingPartId: 20 }, 'settings')
            await vm.$nextTick()
            expect(wrapper.get('[role="dialog"] .grading-part-sign-readonly').exists()).toBe(true)
            vm.closeGradingPartDialog()
            vm.openCreateGradingPartDialog()
            await vm.$nextTick()
            dialog = wrapper.get('[role="dialog"]')
            expect(dialog.find('.grading-part-sign-readonly').exists()).toBe(false)
            expect(dialog.find('v-card[tag="form"]').exists()).toBe(true)
            expect(dialog.find('[label="Name des Benotungsteils"]').exists()).toBe(true)
            expect(dialog.get('[type="submit"]').text()).toBe('Speichern')
        } finally { wrapper.unmount(); vi.unstubAllGlobals() }
    })

    it.each([
        [{ 4: -2, 3: 0, 2: 2, 1: 4 }, ''],
        [{ 4: 0, 3: 0, 2: 2, 1: 4 }, 'mehr Saldo'],
        [{ 4: 1, 3: 0, 2: 2, 1: 4 }, 'mehr Saldo'],
        [{ 4: null, 3: 0, 2: 2, 1: 4 }, 'alle vier'],
        [{ 4: 0.5, 3: 1, 2: 2, 1: 4 }, 'ganze'],
        [{ 4: -Infinity, 3: 1, 2: 2, 1: 4 }, 'ganze'],
    ])('validates signed integer grade thresholds %j', (thresholds, error) => {
        const validate = (Entries as any).computed.gradingPartSignThresholdError
        expect(validate.call({ gradingPartOnlyPlusMinus: true, gradingPartSignPurpose: 'sign_grade', gradingPartSignThresholds: thresholds })).toContain(error)
        expect(validate.call({ gradingPartOnlyPlusMinus: true, gradingPartSignPurpose: 'sign_adjust', gradingPartSignThresholds: thresholds })).toBe('')
    })

    it.each(['fixed', 'free', 'plus', 'plus_minus', 'points'])('restricts assignment based on property mode %s', (mode) => {
        const methods = (Entries as any).methods
        const entry = entryFixture({ properties_mode: mode })
        const part = { id: 20, allowed_entry_types: 'points' }
        const ctx: any = { gradingParts: [part], gradingPartPendingAssignment: part, assignGradingPartId: 20, selectedGradingEntryIds: [] }
        expect(methods.canAssignGradingEntry.call(ctx, entry)).toBe(mode === 'points')
        methods.toggleGradingEntrySelection.call(ctx, entry)
        expect(ctx.selectedGradingEntryIds).toEqual(mode === 'points' ? [1] : [])
        expect(methods.canAssignGradingEntry.call({ gradingPartPendingAssignment: { allowed_entry_types: 'all' } }, entry)).toBe(true)
    })

    it('blocks restriction changes when the current part contains other types but ignores other parts', async () => {
        const computed = (Entries as any).computed.gradingPartHasNonPointEntries
        const entries = [entryFixture({ properties_mode: 'points', teaching_entry_grading_part_id: 20 }),
            entryFixture({ id: 2, properties_mode: 'free', teaching_entry_grading_part_id: 30 })]
        expect(computed.call({ editingGradingPartId: 20, calculationEntries: entries })).toBe(false)
        expect(computed.call({ editingGradingPartId: null, calculationEntries: entries })).toBe(false)
        entries[1].teaching_entry_grading_part_id = 20
        expect(computed.call({ editingGradingPartId: 20, calculationEntries: entries })).toBe(true)
        const put = vi.fn()
        vi.stubGlobal('axios', { put })
        try {
            const ctx: any = { activeAreaId: 10, gradingPartForm: { name: 'Prüfung', allowed_entry_types: 'points' },
                gradingPartWeightValid: true, gradingPartHasNonPointEntries: true }
            await (Entries as any).methods.saveGradingPart.call(ctx)
            expect(put).not.toHaveBeenCalled()
            expect(ctx.gradingPartFormErrors.allowed_entry_types[0]).toContain('andere Eintragstypen')
        } finally { vi.unstubAllGlobals() }
    })

    it('rejects incompatible pending assignments before removing any existing assignment', async () => {
        const post = vi.fn()
        const remove = vi.fn()
        vi.stubGlobal('axios', { post, delete: remove })
        try {
            const ctx: any = { assignGradingPartId: 20, selectedGradingEntryIds: [1],
                gradingParts: [{ id: 20, allowed_entry_types: 'points' }],
                calculationEntries: [entryFixture({ properties_mode: 'free', teaching_entry_grading_part_id: 30 })], notifyError: vi.fn() }
            await (Entries as any).methods.saveGradingEntryAssignments.call(ctx)
            expect(post).not.toHaveBeenCalled()
            expect(remove).not.toHaveBeenCalled()
            expect(ctx.notifyError).toHaveBeenCalled()
        } finally { vi.unstubAllGlobals() }
    })

    it('does not submit an invalid grading weight', async () => {
        const post = vi.fn()
        ;(globalThis as any).axios = { post }
        await (Entries as any).methods.saveGradingPart.call({ activeAreaId: 10, gradingPartForm: { name: 'Mitarbeit', weight: '' }, gradingPartWeightValid: false })
        expect(post).not.toHaveBeenCalled()
    })

    it('loads, saves and clears a fixed percentage without replacing the saved relative weight', async () => {
        const methods = (Entries as any).methods
        const put = vi.fn().mockResolvedValue({ data: { data: { id: 20, name: 'Prüfung', weight: 3, fixed_percentage: 30 } } })
        ;(globalThis as any).axios = { put }
        const ctx: any = { activeAreaId: 10, gradingParts: [], gradingPartWeightValid: true, closeGradingPartDialog: vi.fn(), notifyError: vi.fn() }
        methods.openEditGradingPartDialog.call(ctx, { gradingPartId: 20, name: 'Prüfung', weight: 3, fixed_percentage: 30 })
        expect(ctx.gradingPartForm.weighting_mode).toBe('fixed')
        expect(ctx.gradingPartForm.fixed_percentage).toBe(30)
        await methods.saveGradingPart.call(ctx)
        expect(put).toHaveBeenLastCalledWith('/api/admin/teaching/entry_grading_parts/20', { name: 'Prüfung', fixed_percentage: 30, is_required: false, allowed_entry_types: 'all' })
        ctx.gradingPartForm.weighting_mode = 'relative'
        await methods.saveGradingPart.call(ctx)
        expect(put).toHaveBeenLastCalledWith('/api/admin/teaching/entry_grading_parts/20', { name: 'Prüfung', weight: 3, fixed_percentage: null, is_required: false, allowed_entry_types: 'all' })
    })

    it.each([['30', false], ['100', false], ['0.001', false], ['', true], ['0', true], ['101', true], ['1.0001', true]])('validates fixed percentage %s', (fixedPercentage, invalid) => {
        const ctx = { gradingPartForm: { weighting_mode: 'fixed', fixed_percentage: fixedPercentage }, gradingParts: [], activeAreaId: 10 }
        const error = (Entries as any).computed.gradingPartPercentageError.call(ctx)
        expect(Boolean(error)).toBe(invalid)
        expect((Entries as any).computed.gradingPartWeightValid.call({ ...ctx, gradingPartPercentageError: error })).toBe(!invalid)
    })

    it('limits fixed percentages to 100 in the active area and excludes the edited part', () => {
        const ctx: any = { activeAreaId: 10, editingGradingPartId: 20, gradingPartForm: { weighting_mode: 'fixed', fixed_percentage: 30 }, gradingParts: [
            { id: 20, teaching_entry_area_id: 10, fixed_percentage: 50 },
            { id: 21, teaching_entry_area_id: 10, fixed_percentage: 70 },
            { id: 22, teaching_entry_area_id: 11, fixed_percentage: 100 },
        ] }
        expect((Entries as any).computed.gradingPartPercentageError.call(ctx)).toBe('')
        ctx.gradingPartForm.fixed_percentage = 30.001
        expect((Entries as any).computed.gradingPartPercentageError.call(ctx)).toContain('100 %')
    })

    it('distinguishes fixed percentages from weights in the overview', () => {
        const label = (Entries as any).methods.gradingPartWeightLabel
        expect(label({ weight: 3, fixed_percentage: 30 })).toBe('30 % fest')
        expect(label({ weight: 6, fixed_percentage: null })).toBe('Gewicht 6')
    })

    it('deletes a grading part without removing entries', async () => {
        const methods = (Entries as any).methods
        const deleteRequest = vi.fn().mockResolvedValue({})
        ;(globalThis as any).axios = { delete: deleteRequest }
        const entries = [entryFixture()]
        const ctx: any = {
            gradingParts: [{ id: 20, teaching_entry_area_id: 10, name: 'Mündlich' }],
            entries,
            deleteGradingPartId: 20,
            areas: [{ id: 10, grading_part_groups: [{ id: 'group', part_ids: [20, 21], weights: [{ part_id: 20, weight: 40 }, { part_id: 21, weight: 60 }] }], grading_level_weights: [{ group_id: 'group', weight: 2 }] }],
            gradingPartDeleteDialogOpen: true,
            isDeletingGradingPart: false,
            closeDeleteGradingPartDialog: methods.closeDeleteGradingPartDialog,
            notifyError: vi.fn(),
        }

        await methods.confirmGradingPartDelete.call(ctx)

        expect(deleteRequest).toHaveBeenCalledWith('/api/admin/teaching/entry_grading_parts/20')
        expect(ctx.gradingParts).toEqual([])
        expect(ctx.entries).toEqual(entries)
        expect(ctx.areas[0].grading_part_groups[0].part_ids).toEqual([21])
        expect(ctx.areas[0].grading_part_groups[0]).not.toHaveProperty('weights')
        expect(ctx.areas[0].grading_level_weights).toEqual([{ group_id: 'group', weight: 2 }])
    })

    it('loads all grading entries and saves selected and deselected assignments', async () => {
        const methods = (Entries as any).methods
        const entries = [
            entryFixture({ id: 1, name: 'Mitarbeit' }),
            entryFixture({ id: 2, name: 'Prüfung', teaching_entry_grading_part_id: 20 }),
            entryFixture({ id: 3, name: 'Auftrag', teaching_entry_grading_part_id: 30 }),
        ]
        const post = vi.fn().mockImplementation((_url, payload) => Promise.resolve({
            data: {
                data: {
                    ...entries.find((entry) => entry.id === payload.teaching_entry_definition_id),
                    teaching_entry_grading_part_id: 20,
                },
            },
        }))
        const deleteRequest = vi.fn().mockResolvedValue({})
        ;(globalThis as any).axios = { delete: deleteRequest, post }
        const ctx: any = {
            entries,
            calculationEntries: entries,
            gradingParts: [
                { id: 20, name: 'Mündlich' },
                { id: 30, name: 'Schriftlich' },
            ],
            assignGradingPartId: null,
            selectedGradingEntryIds: [],
            isAssigningGradingEntry: false,
            cancelGradingEntryAssignment: methods.cancelGradingEntryAssignment,
            replaceGradingEntry: methods.replaceGradingEntry,
            notifyError: vi.fn(),
        }

        methods.toggleGradingEntryAssignment.call(ctx, { gradingPartId: 20 })
        expect(ctx.selectedGradingEntryIds).toEqual([2])

        methods.toggleGradingEntrySelection.call(ctx, entries[0])
        methods.toggleGradingEntrySelection.call(ctx, entries[1])
        methods.toggleGradingEntrySelection.call(ctx, entries[2])
        expect(ctx.selectedGradingEntryIds).toEqual([1, 3])

        await methods.saveGradingEntryAssignments.call(ctx)

        expect(post).toHaveBeenNthCalledWith(1, '/api/admin/teaching/entry_grading_parts/20/entries', {
            teaching_entry_definition_id: 1,
        })
        expect(post).toHaveBeenNthCalledWith(2, '/api/admin/teaching/entry_grading_parts/20/entries', {
            teaching_entry_definition_id: 3,
        })
        expect(deleteRequest).toHaveBeenNthCalledWith(1, '/api/admin/teaching/entry_grading_parts/20/entries/2')
        expect(deleteRequest).toHaveBeenNthCalledWith(2, '/api/admin/teaching/entry_grading_parts/30/entries/3')
        expect(ctx.entries).toEqual([
            expect.objectContaining({ id: 1, teaching_entry_grading_part_id: 20 }),
            expect.objectContaining({ id: 2, teaching_entry_grading_part_id: null }),
            expect.objectContaining({ id: 3, teaching_entry_grading_part_id: 20 }),
        ])
        expect(ctx.assignGradingPartId).toBeNull()
        expect(ctx.selectedGradingEntryIds).toEqual([])
    })

    it('allows saving an empty selection to remove every assignment', () => {
        const hasChanges = (Entries as any).computed.hasGradingEntryAssignmentChanges
        const ctx: any = {
            assignGradingPartId: 20,
            isAssigningGradingEntry: false,
            calculationEntries: [entryFixture({ teaching_entry_grading_part_id: 20 })],
            selectedGradingEntryIds: [],
        }

        expect(hasChanges.call(ctx)).toBe(true)
    })

    it('removes only empty areas after confirmation', async () => {
        const methods = (Entries as any).methods
        const deleteRequest = vi.fn().mockResolvedValue({})
        ;(globalThis as any).axios = { delete: deleteRequest }
        const ctx: any = {
            areas: [
                { id: 10, name: 'Leer' },
                { id: 20, name: 'Unterstufe' },
            ],
            entries: [entryFixture({ teaching_entry_area_id: 20 })],
            activeAreaId: 10,
            deleteAreaId: null,
            areaDeleteDialogOpen: false,
            isDeletingArea: false,
            entryCountForArea: methods.entryCountForArea,
            closeAreaDeleteDialog: methods.closeAreaDeleteDialog,
            notifyError: vi.fn(),
        }

        methods.openDeleteAreaDialog.call(ctx, ctx.areas[0])
        await methods.confirmAreaDelete.call(ctx)

        expect(ctx.areas.map((area: any) => area.id)).toEqual([20])
        expect(deleteRequest).toHaveBeenCalledWith('/api/admin/teaching/entry_areas/10')
    })

    it('copies every returned entry from a source area into the active area', async () => {
        const methods = (Entries as any).methods
        const copiedEntries = [entryFixture({ id: 20, teaching_entry_area_id: 10 }), entryFixture({ id: 21, teaching_entry_area_id: 10, short_name: 'A' })]
        const post = vi.fn().mockResolvedValue({ data: { data: copiedEntries, copied_count: 2 } })
        ;(globalThis as any).axios = { post }
        const ctx: any = {
            entries: [entryFixture({ teaching_entry_area_id: 20 })],
            activeAreaId: 10,
            selectedSourceAreaId: 20,
            entryCopyDialogOpen: true,
            entryCopyErrors: {},
            isCopyingEntries: false,
            closeEntryCopyDialog: methods.closeEntryCopyDialog,
            notifyError: vi.fn(),
            notifySuccess: vi.fn(),
        }

        await methods.copyEntriesFromArea.call(ctx)

        expect(post).toHaveBeenCalledWith('/api/admin/teaching/entry_areas/10/entry-copies', { source_area_id: 20 })
        expect(ctx.entries.slice(-2)).toEqual(copiedEntries)
        expect(ctx.entryCopyDialogOpen).toBe(false)
        expect(ctx.notifySuccess).toHaveBeenCalledWith('2 Einträge wurden übernommen.')
    })

    it('loads the previous schoolyear offer without opening the dialog', async () => {
        const methods = (Entries as any).methods
        const previousYearImport = {
            schoolyear: { id: 5, label: '2025/26' },
            area_count: 2,
            entry_count: 7,
        }
        const get = vi.fn().mockImplementation((url: string) => {
            if (url === '/api/admin/teaching/entry_areas') {
                return Promise.resolve({ data: { data: [], meta: { previous_year_import: previousYearImport } } })
            }

            return Promise.resolve({ data: { data: [] } })
        })
        ;(globalThis as any).axios = { get }
        const ctx: any = {
            areas: [],
            entries: [],
            gradingParts: [],
            activeAreaId: null,
            isLoading: false,
            previousYearImportOffer: null,
            previousYearImportDialogOpen: false,
            notifyError: vi.fn(),
        }

        await methods.loadData.call(ctx)

        expect(ctx.previousYearImportOffer).toEqual(previousYearImport)
        expect(ctx.previousYearImportDialogOpen).toBe(false)

        methods.openPreviousYearImport.call(ctx)
        expect(ctx.previousYearImportDialogOpen).toBe(true)
    })

    it('imports previous schoolyear areas and entries into the local view', async () => {
        const methods = (Entries as any).methods
        const areas = [{ id: 30, name: 'Unterstufe', entry_count: 1 }]
        const entries = [entryFixture({ id: 40, teaching_entry_area_id: 30 })]
        const gradingParts = [{ id: 50, teaching_entry_area_id: 30, name: 'Unterstufe' }]
        const post = vi.fn().mockResolvedValue({
            data: {
                data: { areas, entries, grading_parts: gradingParts },
                imported_area_count: 1,
                imported_entry_count: 1,
            },
        })
        ;(globalThis as any).axios = { post }
        const ctx: any = {
            areas: [],
            entries: [],
            gradingParts: [],
            activeAreaId: null,
            previousYearImportOffer: { schoolyear: { id: 5, label: '2025/26' } },
            previousYearImportDialogOpen: true,
            isImportingPreviousYear: false,
            notifyError: vi.fn(),
            notifySuccess: vi.fn(),
        }

        await methods.importPreviousYearAreas.call(ctx)

        expect(post).toHaveBeenCalledWith('/api/admin/teaching/entry-area-imports')
        expect(ctx.areas).toEqual(areas)
        expect(ctx.entries).toEqual(entries)
        expect(ctx.gradingParts).toEqual(gradingParts)
        expect(ctx.activeAreaId).toBe(30)
        expect(ctx.previousYearImportDialogOpen).toBe(false)
        expect(ctx.notifySuccess).toHaveBeenCalledWith('1 Bereich und 1 Eintrag wurden übernommen.')
    })

    it('renders all area cards in a wrapping grid and persistent CRUD dialogs without dropdowns', () => {
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/settings/components/Entries.vue'), 'utf8')
        const areasTitleIndex = source.indexOf(':title="assignGradingPartId ? \'Zuordnung\' : \'Bereiche\'"')
        const selectedAreaTitleIndex = source.indexOf('<div class="text-h6 font-weight-bold">{{ activeAreaName }}</div>')
        const entryListIndex = source.indexOf('<v-list class="bg-transparent pa-0 mt-2">')
        const addEntryButtonIndex = source.indexOf('@click="openCreateDialog"')
        const designationCardIndex = source.indexOf('<strong>Bezeichnung</strong>')
        const descriptionFieldIndex = source.indexOf('v-model="entryForm.description"')
        const tableMarkingCardIndex = source.indexOf('<strong>Ganzen Tag bei Verwendung dieses Eintrags markieren</strong>')
        const propertiesCardIndex = source.indexOf('<strong>Eigenschaften</strong>')
        const calculationPageIndex = source.indexOf('<template v-if="activeCategory === \'Berechnung\'">')
        const semesterGradeTitleIndex = source.indexOf("{{ simulation ? 'Simulation' : 'Semesternote' }}")
        const calculationAreaListIndex = source.indexOf('class="calculation-area-list mt-3"')
        const addGradingPartButtonIndex = source.indexOf('Benotungsteil hinzufügen')
        const assignGradingPartButtonIndex = source.indexOf('@click="toggleGradingEntryAssignment(area)"')
        const editGradingPartButtonIndex = source.indexOf('@click="openEditGradingPartDialog(area)"')
        const deleteGradingPartButtonIndex = source.indexOf('@click="openDeleteGradingPartDialog(area)"')

        expect(areasTitleIndex).toBeGreaterThanOrEqual(0)
        expect(selectedAreaTitleIndex).toBeGreaterThan(areasTitleIndex)
        expect(addEntryButtonIndex).toBeGreaterThan(entryListIndex)
        expect(descriptionFieldIndex).toBeGreaterThan(designationCardIndex)
        expect(tableMarkingCardIndex).toBeGreaterThan(descriptionFieldIndex)
        expect(propertiesCardIndex).toBeGreaterThan(tableMarkingCardIndex)
        expect(semesterGradeTitleIndex).toBeGreaterThan(calculationPageIndex)
        expect(addGradingPartButtonIndex).toBeGreaterThan(calculationAreaListIndex)
        expect(assignGradingPartButtonIndex).toBeLessThan(editGradingPartButtonIndex)
        expect(deleteGradingPartButtonIndex).toBeGreaterThan(editGradingPartButtonIndex)
        expect(source).toContain('label="Beschreibung"')
        expect(source).toContain(':error-messages="formErrors.description"')
        expect(source).not.toContain('Aktiver Bereich: {{ activeAreaName }}')
        expect(source).toContain('class="entry-list-actions mt-4"')
        expect(source).toContain('@click="openEntryCopyDialog"')
        expect(source).toContain('v-if="entryCountForArea(activeAreaId) === 0"')
        expect(source).toContain('v-model="entryCopyDialogOpen"')
        expect(source).toContain('Einträge übernehmen')
        expect(source).toContain('Quellbereich auswählen')
        expect(source).toContain('@click="copyEntriesFromArea"')
        expect(source).toContain('class="entry-area-grid mt-4"')
        expect(source).toContain('v-for="category in categoryOptions"')
        expect(source).toContain('v-for="area in block.parts"')
        expect(source).toContain('v-for="entry in area.entries"')
        expect(source).toContain('class="calculation-area-list mt-3"')
        expect(source).toContain('class="calculation-entry-selection-grid"')
        expect(source).toContain('<section v-if="assignGradingPartId" class="calculation-area-card mt-3">')
        expect(source).toContain('v-for="entry in assignableCalculationEntries"')
        expect(source).toContain('class="calculation-entry-selection-card"')
        expect(source).toContain("'calculation-entry-selection-card--selected': selectedGradingEntryIds.includes(entry.id)")
        expect(source).toContain(':aria-pressed="selectedGradingEntryIds.includes(entry.id)"')
        expect(source).toContain('grid-template-columns: repeat(auto-fit, minmax(180px, 1fr))')
        expect(source).toContain('@click="toggleGradingEntryAssignment(area)"')
        expect(source).toContain('title="Einstellungen"')
        expect(source).toContain('@click="openEditGradingPartDialog(area)"')
        expect(source).toContain('@click="toggleGradingEntrySelection(entry)"')
        expect(source).toContain('@click="saveGradingEntryAssignments"')
        expect(source).toContain('Zuordnung speichern')
        expect(source).toContain('title="Zuordnung" aria-label="Zuordnung"')
        expect(source).not.toContain('@click="assignGradingEntry(entry)"')
        expect(source).not.toContain('calculation-entry-list--source')
        expect(source).not.toContain('v-model="assignGradingEntryDialogOpen"')
        expect(source).not.toContain('v-model="selectedGradingEntryId"')
        expect(source).not.toContain('mdi-link-off')
        expect(source).not.toContain('@click="unassignGradingEntry(area, entry)"')
        expect(source).toContain('title="Benotungsteil löschen"')
        expect(source).toContain('class="calculation-area-card calculation-part-card"')
        expect(source).toContain('@click="openDeleteGradingPartDialog(area)"')
        expect(source).toContain('@click="confirmGradingPartDelete"')
        expect(source).toContain('grid-template-columns: repeat(auto-fit, minmax(220px, 1fr))')
        expect(source).toContain('class="entry-area-card"')
        expect(source).toContain('@click="activeAreaId = area.id"')
        expect(source).not.toContain('class="entry-area-count"')
        expect(source).not.toContain('<v-slide-group')
        expect(source).toContain('@click="openCreateAreaDialog"')
        expect(source).toContain('class="entry-area-actions"')
        expect(source).toContain('@click="openEditAreaDialog(area)"')
        expect(source).toContain('class="entry-area-action-button entry-area-action-button--edit"')
        expect(source).toContain('class="entry-area-action-button entry-area-action-button--delete"')
        expect(source).toContain('<v-icon icon="mdi-pencil-outline" size="18" />')
        expect(source).toContain('<v-icon icon="mdi-delete-outline" size="18" />')
        expect(source).toContain('<span>Bearbeiten</span>')
        expect(source).toContain('<span>Löschen</span>')
        expect(source).toContain('grid-template-columns: repeat(2, minmax(0, 1fr))')
        expect(source).toContain('margin-top: auto')
        expect(source).toContain('text-transform: none')
        expect(source).toContain('@click="confirmAreaDelete"')
        expect(source).toContain("axios.get('/api/admin/teaching/entry_areas')")
        expect(source).toContain('v-model="previousYearImportDialogOpen"')
        expect(source).toContain('@click="openPreviousYearImport"')
        expect(source).toContain('Aus Vorjahr übernehmen')
        expect(source).toContain('Aus dem Vorjahr übernehmen?')
        expect(source).toContain("axios.post('/api/admin/teaching/entry-area-imports')")
        expect(source).not.toContain('v-model="entryForm.teaching_entry_area_id"')
        expect(source).not.toContain('v-model="entryForm.category"')
        expect(source).not.toContain('categorySelectionOptions')
        expect(source).not.toContain('<strong>Bereich / Oberbegriff</strong>')
        expect(source).not.toContain('<strong>Kategorie</strong>')
        expect(source).toContain('<section v-if="entryForm.category === \'Benotung\'" class="form-section">\n                        <div class="properties-heading">')
        expect(source).toContain('v-model="entryForm.has_table_marking"')
        expect(source).toContain('v-model="entryForm.table_marking_color"')
        expect(source).toContain('<span>Nein</span>')
        expect(source).toContain('<span>Ja</span>')
        expect(source).toContain('<section v-else class="form-section">')
        expect(source).toContain('<strong>Verständigungen</strong>')
        expect(source).toContain('v-model="entryForm.has_notifications"')
        expect(source).toContain('label="Klassenvorstand"')
        expect(source).toContain('label="Eltern"')
        expect(source).toContain('label="Schüler:in"')
        expect(source).toContain('<span class="entry-short">{{ entry.short_name }}</span>')
        expect(source).not.toContain('<v-chip class="entry-short-chip"')
        expect(source).toContain('<div v-if="entry.category === \'Benotung\' && entry.has_properties" class="entry-properties">')
        expect(source).not.toContain('<span>Eigenschaften:</span>')
        expect(source).toContain('class="entry-property-chip"')
        expect(source).toContain('size="x-small"')
        expect(source).toContain('class="entry-property-type"><span>Eigenschaftstyp</span><strong>{{ entryPropertyTypeLabel(entry) }}</strong>')
        expect(source).toContain('class="entry-property-caption">Werte</span>')
        expect(source).not.toContain('entry-property-chip--free')
        expect(source).not.toContain('v-model="entryForm.enabled_special_properties"')
        expect(source).not.toContain('mdi-tag-outline')
        expect(source).toContain('class="entry-properties-combobox mt-4"')
        expect(source).toContain('.entry-properties-combobox :deep(.v-chip)')
        expect(source).toContain('height: 42px !important')
        expect(source).not.toContain('teaching_schema_id')
        const entryEditor = source.split('<v-dialog v-model="editDialogOpen"')[1].split('</v-dialog>')[0]
        expect(entryEditor).not.toContain('<v-select')
        expect(source).not.toContain('Feste Eigenschaften')
        expect(source).not.toContain('areaExamples')
        expect(source).not.toContain('area-example-row')
    })
})
