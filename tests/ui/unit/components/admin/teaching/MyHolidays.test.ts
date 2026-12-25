import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import { setActivePinia } from 'pinia'
import { afterEach, describe, expect, it, vi } from 'vitest'
import MyHolidays from '@/pages/admin/teaching/settings/components/MyHolidays.vue'
import { useCourseStore } from '@/stores/admin/teaching/CourseStore'
import { useHolidayStore } from '@/stores/admin/teaching/HolidayStore'

type HolidayItem = {
    id: number
    date: string
    scope: 'teacher' | 'school'
    reason: string | null
}

const stubs = {
    'v-form': {
        props: ['modelValue', 'disabled'],
        emits: ['update:modelValue', 'submit'],
        template: '<form :data-disabled="disabled ? \'true\' : \'false\'" @submit.prevent="$emit(\'submit\', $event)"><slot /></form>',
    },
    'v-date-input': {
        props: ['modelValue', 'label', 'disabled'],
        emits: ['update:modelValue'],
        template: '<input type="date" :value="modelValue" :aria-label="label" :disabled="disabled" @input="$emit(\'update:modelValue\', $event.target.value)" />',
    },
    'v-text-field': {
        props: ['modelValue', 'label', 'disabled'],
        emits: ['update:modelValue'],
        template: '<input type="text" :value="modelValue" :aria-label="label" :disabled="disabled" @input="$emit(\'update:modelValue\', $event.target.value)" />',
    },
    'v-btn': {
        inheritAttrs: false,
        props: ['disabled', 'loading', 'type'],
        template: '<button :type="type || \'button\'" :disabled="disabled" :aria-busy="loading ? \'true\' : undefined" v-bind="$attrs"><slot /></button>',
    },
    'v-chip': {
        inheritAttrs: false,
        template: '<span v-bind="$attrs"><slot /></span>',
    },
    'v-dialog': {
        inheritAttrs: false,
        props: ['modelValue'],
        template: '<div v-if="modelValue" role="dialog" v-bind="$attrs"><slot /></div>',
    },
    'v-card': { template: '<div><slot /></div>' },
    'v-card-title': { template: '<h3><slot /></h3>' },
    'v-card-text': { template: '<div><slot /></div>' },
    'v-card-actions': { template: '<div><slot /></div>' },
    'v-spacer': true,
}

let wrapper: VueWrapper | null = null

afterEach(() => {
    wrapper?.unmount()
    wrapper = null
    vi.restoreAllMocks()
})

function syntheticHolidays(): HolidayItem[] {
    return [
        { id: 31, date: '2027-03-10', scope: 'teacher', reason: 'Persönlicher Testtermin' },
        { id: 32, date: '2027-01-06', scope: 'school', reason: 'Allgemeiner Testtag' },
        { id: 33, date: '2027-02-01', scope: 'teacher', reason: '' },
    ]
}

async function mountHolidays(
    initialHolidays: HolidayItem[] = syntheticHolidays(),
    configure?: (holidayStore: ReturnType<typeof useHolidayStore>, courseStore: ReturnType<typeof useCourseStore>) => void,
) {
    const pinia = createTestingPinia({ createSpy: vi.fn })
    setActivePinia(pinia)
    const holidayStore = useHolidayStore()
    const courseStore = useCourseStore()

    holidayStore.my_holidays = initialHolidays.map((holiday) => ({ ...holiday }))
    vi.mocked(holidayStore.indexMine).mockImplementation(async () => true)
    vi.mocked(holidayStore.storeMine).mockResolvedValue({ data: [] })
    vi.mocked(holidayStore.destroyMine).mockResolvedValue(true)
    vi.mocked(holidayStore.updateMineReason).mockResolvedValue(true)
    vi.mocked(courseStore.index).mockResolvedValue(true)

    configure?.(holidayStore, courseStore)

    wrapper = mount(MyHolidays, {
        global: {
            plugins: [pinia],
            stubs,
        },
    })

    return { wrapper, holidayStore, courseStore }
}

function buttonByText(text: string) {
    const button = wrapper!.findAll('button').find((candidate) => candidate.text().trim() === text)
    if (!button) throw new Error(`Button nicht gefunden: ${text}`)
    return button
}

function filterButton(label: string) {
    const group = wrapper!.get('[role="group"][aria-label="Freie Tage filtern"]')
    const button = group.findAll('button').find((candidate) => candidate.text().trim() === label)
    if (!button) throw new Error(`Filter-Button nicht gefunden: ${label}`)
    return button
}

function rows() {
    return wrapper!.findAll('.holiday-rows > li')
}

function rowDates() {
    return rows().map((row) => row.get('.holiday-date__value').text())
}

describe('MyHolidays overview (Variante A)', () => {
    it('renders panel heading, create area and compact overview in store order with scope chips and scoped actions', async () => {
        const longReason = 'Sehr langer synthetischer Grund mit mehreren Wörtern '.repeat(12).trim()
        const entries: HolidayItem[] = [
            { id: 31, date: '2027-03-10', scope: 'teacher', reason: longReason },
            { id: 32, date: '2027-01-06', scope: 'school', reason: 'Allgemeiner Testtag' },
            { id: 33, date: '2027-02-01', scope: 'teacher', reason: '' },
        ]
        await mountHolidays(entries)
        await flushPromises()

        expect(wrapper!.get('h2').text()).toBe('Eigene freie Tage')
        expect(wrapper!.text()).toContain('Persönliche freie Tage eintragen und allgemeine freie Tage der Schule einsehen.')
        expect(wrapper!.text()).toContain('Freie Tage eintragen')
        expect(wrapper!.text()).toContain('Für einen einzelnen Tag genügt das Startdatum.')
        expect(wrapper!.text()).toContain('Übersicht der freien Tage')

        expect(wrapper!.find('input[aria-label="Startdatum"]').exists()).toBe(true)
        expect(wrapper!.find('input[aria-label="Enddatum (optional)"]').exists()).toBe(true)
        expect(wrapper!.find('input[aria-label="Grund (optional)"]').exists()).toBe(true)

        expect(filterButton('Alle').attributes('aria-pressed')).toBe('true')
        expect(filterButton('Eigene').attributes('aria-pressed')).toBe('false')
        expect(filterButton('Allgemeine').attributes('aria-pressed')).toBe('false')
        expect(wrapper!.text()).toContain('3 Einträge')

        expect(rowDates()).toEqual(['10.03.2027', '06.01.2027', '01.02.2027'])
        expect(wrapper!.get('.holiday-column-head').text()).toBe('DatumArtGrund')

        const firstRow = rows()[0]
        expect(firstRow.get('.holiday-weekday').text()).toBe(
            new Date(2027, 2, 10).toLocaleDateString('de-DE', { weekday: 'long' }),
        )
        expect(firstRow.text()).toContain('Eigener Tag')
        expect(firstRow.text()).toContain(longReason)
        expect(firstRow.text()).not.toContain('Kein Grund angegeben')

        const schoolRow = rows()[1]
        expect(schoolRow.text()).toContain('Allgemein')
        expect(schoolRow.text()).not.toContain('Eigener Tag')
        expect(schoolRow.findAll('button')).toHaveLength(0)
        expect(schoolRow.text()).not.toContain('Bearbeiten')
        expect(schoolRow.text()).not.toContain('Löschen')

        const emptyReasonRow = rows()[2]
        expect(emptyReasonRow.text()).toContain('Kein Grund angegeben')
        const ownButtons = firstRow.findAll('button').map((button) => button.text().trim())
        expect(ownButtons).toEqual(['Bearbeiten', 'Löschen'])
    })

    it('filters by scope with default Alle and updates count with singular/plural labels without reordering', async () => {
        await mountHolidays()
        await flushPromises()

        await filterButton('Eigene').trigger('click')
        expect(filterButton('Eigene').attributes('aria-pressed')).toBe('true')
        expect(filterButton('Alle').attributes('aria-pressed')).toBe('false')
        expect(wrapper!.text()).toContain('2 Einträge')
        expect(rowDates()).toEqual(['10.03.2027', '01.02.2027'])
        rows().forEach((row) => {
            expect(row.text()).toContain('Eigener Tag')
            expect(row.findAll('button')).toHaveLength(2)
        })

        await filterButton('Allgemeine').trigger('click')
        expect(filterButton('Allgemeine').attributes('aria-pressed')).toBe('true')
        expect(wrapper!.text()).toContain('1 Eintrag')
        expect(wrapper!.text()).not.toContain('1 Einträge')
        expect(rowDates()).toEqual(['06.01.2027'])
        expect(rows()[0].text()).toContain('Allgemein')
        expect(rows()[0].findAll('button')).toHaveLength(0)

        await filterButton('Alle').trigger('click')
        expect(rowDates()).toEqual(['10.03.2027', '06.01.2027', '01.02.2027'])
        expect(wrapper!.text()).toContain('3 Einträge')
    })

    it('distinguishes overall empty from filter empty states', async () => {
        await mountHolidays([])
        await flushPromises()
        expect(wrapper!.text()).toContain('Es sind noch keine freien Tage eingetragen.')
        expect(wrapper!.text()).toContain('0 Einträge')
        expect(wrapper!.find('.holiday-rows').exists()).toBe(false)

        wrapper!.unmount()
        await mountHolidays([{ id: 40, date: '2027-01-06', scope: 'school', reason: 'Allgemeiner Testtag' }])
        await flushPromises()
        await filterButton('Eigene').trigger('click')
        expect(wrapper!.text()).toContain('Keine eigenen freien Tage vorhanden.')
        expect(wrapper!.text()).not.toContain('Es sind noch keine freien Tage eingetragen.')
        expect(wrapper!.text()).toContain('0 Einträge')

        wrapper!.unmount()
        await mountHolidays([{ id: 41, date: '2027-03-10', scope: 'teacher', reason: 'Eigener Testtag' }])
        await flushPromises()
        await filterButton('Allgemeine').trigger('click')
        expect(wrapper!.text()).toContain('Keine allgemeinen freien Tage vorhanden.')
        expect(wrapper!.text()).not.toContain('Es sind noch keine freien Tage eingetragen.')
        expect(wrapper!.text()).not.toContain('Keine eigenen freien Tage vorhanden.')
    })

    it('shows a local loading state and then entries without flashing empty', async () => {
        let finishLoad!: (value: boolean) => void
        const pending = new Promise<boolean>((resolve) => {
            finishLoad = resolve
        })
        const initial = syntheticHolidays()
        await mountHolidays(initial, (store) => {
            vi.mocked(store.indexMine).mockImplementationOnce(() => pending)
        })
        await wrapper!.vm.$nextTick()

        expect(wrapper!.get('[role="status"]').text()).toContain('Freie Tage werden geladen')
        expect(wrapper!.text()).not.toContain('Einträge')
        expect(wrapper!.text()).not.toContain('Es sind noch keine freien Tage eingetragen.')

        finishLoad(true)
        await flushPromises()

        expect(wrapper!.find('[role="status"]').exists()).toBe(false)
        expect(wrapper!.text()).toContain('3 Einträge')
        expect(rows()).toHaveLength(3)
    })

    it('shows an error state without misleading empty text and retries only the existing indexMine', async () => {
        const initial = syntheticHolidays()
        const { holidayStore, courseStore } = await mountHolidays([], (store) => {
            vi.mocked(store.indexMine).mockImplementationOnce(async () => false)
            vi.mocked(store.indexMine).mockImplementationOnce(async () => {
                store.my_holidays = initial.map((holiday) => ({ ...holiday }))
                return true
            })
        })
        await flushPromises()

        expect(wrapper!.find('[role="alert"]').exists()).toBe(true)
        expect(wrapper!.find('[role="alert"]').text()).toContain('Die freien Tage konnten nicht geladen werden.')
        expect(wrapper!.text()).not.toContain('Es sind noch keine freien Tage eingetragen.')
        expect(wrapper!.text()).not.toContain('Keine eigenen freien Tage vorhanden.')
        expect(wrapper!.text()).not.toContain('0 Einträge')
        expect(wrapper!.find('.holiday-rows').exists()).toBe(false)
        expect(holidayStore.indexMine).toHaveBeenCalledTimes(1)

        await buttonByText('Erneut versuchen').trigger('click')
        await flushPromises()

        expect(holidayStore.indexMine).toHaveBeenCalledTimes(2)
        expect(wrapper!.find('[role="alert"]').exists()).toBe(false)
        expect(rows()).toHaveLength(3)
        expect(wrapper!.text()).toContain('3 Einträge')
        expect(courseStore.index).not.toHaveBeenCalled()
    })

    it('treats a thrown initial load failure as an error and recovers on retry', async () => {
        const { holidayStore } = await mountHolidays([], (store) => {
            vi.mocked(store.indexMine)
                .mockRejectedValueOnce(new Error('Netzwerkfehler (synthetisch)'))
                .mockImplementationOnce(async () => {
                    store.my_holidays = [{ id: 50, date: '2027-02-01', scope: 'teacher', reason: null }]
                    return true
                })
        })
        await flushPromises()

        expect(wrapper!.find('[role="alert"]').exists()).toBe(true)
        expect(wrapper!.text()).not.toContain('Es sind noch keine freien Tage eingetragen.')

        await buttonByText('Erneut versuchen').trigger('click')
        await flushPromises()

        expect(holidayStore.indexMine).toHaveBeenCalledTimes(2)
        expect(wrapper!.find('[role="alert"]').exists()).toBe(false)
        expect(rowDates()).toEqual(['01.02.2027'])
    })

    it('keeps Bearbeiten/Löschen on own entries only and runs edit and delete mutations as before', async () => {
        const { holidayStore, courseStore } = await mountHolidays()
        await flushPromises()

        vi.mocked(holidayStore.updateMineReason).mockImplementation(async (id, reason) => {
            holidayStore.my_holidays = holidayStore.my_holidays.map((holiday: HolidayItem) =>
                holiday.id === id ? { ...holiday, reason } : holiday,
            )
            return true
        })
        vi.mocked(holidayStore.destroyMine).mockImplementation(async (id) => {
            holidayStore.my_holidays = holidayStore.my_holidays.filter((holiday: HolidayItem) => holiday.id !== id)
            return true
        })

        expect(wrapper!.find('[role="dialog"]').exists()).toBe(false)
        await rows()[0].findAll('button').find((button) => button.text().trim() === 'Bearbeiten')!.trigger('click')
        await flushPromises()

        expect(wrapper!.find('[role="dialog"]').exists()).toBe(true)
        expect(wrapper!.find('[role="dialog"]').text()).toContain('Grund bearbeiten')
        const editInput = wrapper!.get('[role="dialog"] input[aria-label="Grund"]')
        expect((editInput.element as HTMLInputElement).value).toBe('Persönlicher Testtermin')
        await editInput.setValue('  Aktualisierter Testgrund  ')
        await wrapper!.get('[role="dialog"] form').trigger('submit')
        await flushPromises()

        expect(holidayStore.updateMineReason).toHaveBeenCalledExactlyOnceWith(31, 'Aktualisierter Testgrund')
        expect(courseStore.index).toHaveBeenCalledTimes(1)
        expect(wrapper!.find('[role="dialog"]').exists()).toBe(false)
        expect(rows()[0].text()).toContain('Aktualisierter Testgrund')

        await rows()[0].findAll('button').find((button) => button.text().trim() === 'Löschen')!.trigger('click')
        await flushPromises()

        expect(holidayStore.destroyMine).toHaveBeenCalledExactlyOnceWith(31)
        expect(holidayStore.indexMine).toHaveBeenCalledTimes(2)
        expect(courseStore.index).toHaveBeenCalledTimes(2)
        expect(rowDates()).toEqual(['06.01.2027', '01.02.2027'])
    })

    it('creates holidays with existing payload handling and keeps the current filter without forcing a change', async () => {
        const { holidayStore, courseStore } = await mountHolidays()
        await flushPromises()

        await filterButton('Allgemeine').trigger('click')
        expect(filterButton('Allgemeine').attributes('aria-pressed')).toBe('true')
        expect(rowDates()).toEqual(['06.01.2027'])

        const dateInputs = wrapper!.findAll('input[type="date"]')
        expect(dateInputs).toHaveLength(2)
        await dateInputs[0].setValue('2027-04-12')
        expect((wrapper!.vm as unknown as { data: { date_from: string } }).data.date_from).toBe('2027-04-12')
        await wrapper!.get('input[aria-label="Grund (optional)"]').setValue('  Neuer Testgrund  ')

        vi.mocked(holidayStore.indexMine).mockImplementationOnce(async () => {
            holidayStore.my_holidays = [
                ...holidayStore.my_holidays,
                { id: 34, date: '2027-04-12', scope: 'teacher', reason: 'Neuer Testgrund' },
            ]
            return true
        })

        await wrapper!.get('form.holiday-form').trigger('submit')
        await flushPromises()

        expect(holidayStore.storeMine).toHaveBeenCalledExactlyOnceWith({
            date_from: '2027-04-12',
            date_until: null,
            reason: 'Neuer Testgrund',
        })
        expect(holidayStore.indexMine).toHaveBeenCalledTimes(2)
        expect(courseStore.index).toHaveBeenCalledTimes(1)

        expect(filterButton('Allgemeine').attributes('aria-pressed')).toBe('true')
        expect((wrapper!.vm as unknown as { scopeFilter: string }).scopeFilter).toBe('school')
        expect(rowDates()).toEqual(['06.01.2027'])

        const formData = (wrapper!.vm as unknown as { data: { date_from: string; date_until: string; reason: string } }).data
        expect(formData).toEqual({ date_from: '', date_until: '', reason: '' })
    })

    it('converts Date objects from date inputs and resets form fields via secondary reset', async () => {
        const { holidayStore } = await mountHolidays()
        await flushPromises()
        const vm = wrapper!.vm as unknown as {
            data: { date_from: string | Date; date_until: string | Date; reason: string }
            toDateString: (value: Date) => string
        }

        vm.data.date_from = new Date(2027, 3, 12)
        vm.data.date_until = new Date(2027, 3, 14)
        await wrapper!.vm.$nextTick()

        expect(vm.data.date_from).toBe('2027-04-12')
        expect(vm.data.date_until).toBe('2027-04-14')
        expect(vm.toDateString(new Date(2027, 0, 6))).toBe('2027-01-06')

        await wrapper!.get('input[aria-label="Grund (optional)"]').setValue('Testgrund')
        await buttonByText('Zurücksetzen').trigger('click')
        await wrapper!.vm.$nextTick()

        expect(vm.data).toEqual({ date_from: '', date_until: '', reason: '' })
        expect(holidayStore.storeMine).not.toHaveBeenCalled()
    })

    it('locks form fields and row actions during immediate saving without duplicate mutations', async () => {
        const { holidayStore } = await mountHolidays()
        await flushPromises()
        let finishSave!: (value: object) => void
        vi.mocked(holidayStore.storeMine).mockImplementation(
            () =>
                new Promise((resolve) => {
                    finishSave = resolve
                }),
        )

        await wrapper!.get('input[aria-label="Startdatum"]').setValue('2027-05-10')
        await wrapper!.get('form.holiday-form').trigger('submit')
        await flushPromises()

        expect(holidayStore.storeMine).toHaveBeenCalledTimes(1)
        expect(wrapper!.get('form.holiday-form').attributes('data-disabled')).toBe('true')
        for (const label of ['Startdatum', 'Enddatum (optional)', 'Grund (optional)']) {
            expect(wrapper!.get(`input[aria-label="${label}"]`).attributes('disabled')).toBeDefined()
        }
        expect(buttonByText('Zurücksetzen').attributes('disabled')).toBeDefined()
        expect(buttonByText('Freie Tage eintragen').attributes('disabled')).toBeDefined()
        wrapper!.findAll('.holiday-rows > li').forEach((row) => {
            row.findAll('button').forEach((button) => {
                expect(button.attributes('disabled')).toBeDefined()
            })
        })

        const vm = wrapper!.vm as unknown as {
            createHolidays: () => Promise<void>
            deleteHoliday: (holiday: HolidayItem) => Promise<void>
            my_holidays_save_action: string | null
        }
        await vm.createHolidays()
        await vm.deleteHoliday(syntheticHolidays()[0])
        await flushPromises()

        expect(holidayStore.storeMine).toHaveBeenCalledTimes(1)
        expect(holidayStore.destroyMine).not.toHaveBeenCalled()

        finishSave({ data: {} })
        await flushPromises()

        expect(buttonByText('Zurücksetzen').attributes('disabled')).toBeUndefined()
        expect(wrapper!.get('input[aria-label="Startdatum"]').attributes('disabled')).toBeUndefined()
        expect(vm.my_holidays_save_action).toBeNull()
    })
})
