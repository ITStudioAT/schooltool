import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, nextTick } from 'vue'
import Settings from '@/pages/admin/teaching/settings/Settings.vue'
import BasicSettings from '@/pages/admin/teaching/settings/components/BasicSettings.vue'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useTeachingStore } from '@/stores/admin/teaching/TeachingStore'
import { parseLocalDate } from '@/helpers/date'

const DateInputStub = defineComponent({
    props: {
        modelValue: { type: Date, default: null },
        readonly: { type: Boolean, default: false },
        label: { type: String, default: '' },
    },
    emits: ['update:modelValue'],
    computed: {
        isoValue(): string {
            if (!this.modelValue) return ''
            const date = parseLocalDate(this.modelValue)
            if (Number.isNaN(date.getTime())) return ''
            const month = String(date.getMonth() + 1).padStart(2, '0')
            const day = String(date.getDate()).padStart(2, '0')
            return `${date.getFullYear()}-${month}-${day}`
        },
    },
    methods: {
        onInput(event: Event) {
            const value = (event.target as HTMLInputElement).value
            this.$emit('update:modelValue', value ? parseLocalDate(value) : null)
        },
    },
    template: '<input type="date" class="stub-date-input" :readonly="readonly" :aria-label="label" :value="isoValue" @input="onInput" />',
})

const BehaviourToggleStub = defineComponent({
    props: {
        modelValue: { type: String, default: 'yes' },
        disabled: { type: Boolean, default: false },
    },
    emits: ['update:modelValue'],
    template: `
        <div role="group" aria-label="Verhalten anzeigen">
            <button type="button" class="stub-behaviour-yes" :disabled="disabled" @click="$emit('update:modelValue', 'yes')">JA</button>
            <button type="button" class="stub-behaviour-no" :disabled="disabled" @click="$emit('update:modelValue', 'no')">NEIN</button>
        </div>
    `,
})

function deferred<T>() {
    let resolve!: (value: T) => void
    let reject!: (reason?: unknown) => void
    const promise = new Promise<T>((res, rej) => {
        resolve = res
        reject = rej
    })
    return { promise, resolve, reject }
}

function mountBasicSettings(settings: Record<string, unknown> | null = { teaching_calculations_enabled: true }) {
    const pinia = createPinia()
    setActivePinia(pinia)

    const adminStore = useAdminStore()
    adminStore.config = {
        user: { teaching_count_for_semester_2_date: '2027-02-20' },
        selected_schoolyear: { sem_2_start: '2027-02-15' },
    } as any

    const teachingStore = useTeachingStore()
    teachingStore.settings = settings ? { ...settings } : null

    const wrapper = mount(BasicSettings, {
        global: {
            plugins: [pinia],
            stubs: {
                'v-date-input': DateInputStub,
                'v-btn-toggle': BehaviourToggleStub,
            },
        },
    })

    return { wrapper, teachingStore, adminStore }
}

function gradeRadio(wrapper: ReturnType<typeof mount>, mode: string) {
    return wrapper.get(`input[name="teaching_grade_calculation_mode"][value="${mode}"]`)
}

afterEach(() => {
    vi.restoreAllMocks()
})

describe('BasicSettings grade calculation mode', () => {
    it('defaults to legacy, renders both labelled options and the configuration hints', () => {
        const { wrapper } = mountBasicSettings({ teaching_calculations_enabled: true })

        expect((gradeRadio(wrapper, 'legacy').element as HTMLInputElement).checked).toBe(true)
        expect((gradeRadio(wrapper, 'proposed').element as HTMLInputElement).checked).toBe(false)

        expect(wrapper.text()).toContain('Notenberechnung')
        expect(wrapper.text()).toContain('Berechnung')
        expect(wrapper.text()).toContain('Bisherige Regeln und Gewichtungen.')
        expect(wrapper.text()).toContain('Berechnung neu')
        expect(wrapper.text()).toContain('Teilnoten nach der neuen Berechnung. Prüfungen wirken über die Prüfungstabelle.')
        expect(wrapper.text()).toContain('Manuell eingetragene Noten bleiben unverändert.')
        expect(wrapper.text()).toContain('Unvollständig konfigurierte Kurse')
        expect(wrapper.text()).toContain('keine berechnete Note')
        expect(wrapper.text()).not.toContain('Notenberechnungen sind deaktiviert.')
    })

    it('keeps the confirmed value until the server confirms the save, then shows the saved mode', async () => {
        const { wrapper, teachingStore } = mountBasicSettings({ teaching_grade_calculation_mode: 'legacy', teaching_calculations_enabled: true })
        const pendingSave = deferred<boolean>()

        const saveSettings = vi.fn().mockImplementation(async (payload: Record<string, unknown>) => {
            const saved = await pendingSave.promise
            if (saved) {
                teachingStore.settings = { ...teachingStore.settings, ...payload }
            }
            return saved
        })
        teachingStore.saveSettings = saveSettings

        await gradeRadio(wrapper, 'proposed').setValue(true)
        await nextTick()

        expect(saveSettings).toHaveBeenCalledExactlyOnceWith({ teaching_grade_calculation_mode: 'proposed' })
        // No premature selection while the request is still running.
        expect((gradeRadio(wrapper, 'legacy').element as HTMLInputElement).checked).toBe(true)
        expect((gradeRadio(wrapper, 'proposed').element as HTMLInputElement).checked).toBe(false)
        expect((gradeRadio(wrapper, 'legacy').element as HTMLInputElement).disabled).toBe(true)
        expect((gradeRadio(wrapper, 'proposed').element as HTMLInputElement).disabled).toBe(true)

        pendingSave.resolve(true)
        await flushPromises()
        await nextTick()

        expect((gradeRadio(wrapper, 'proposed').element as HTMLInputElement).checked).toBe(true)
        expect((gradeRadio(wrapper, 'legacy').element as HTMLInputElement).checked).toBe(false)
        expect((gradeRadio(wrapper, 'legacy').element as HTMLInputElement).disabled).toBe(false)
        expect((gradeRadio(wrapper, 'proposed').element as HTMLInputElement).disabled).toBe(false)
    })

    it('restores the previous mode when saving fails or the store rejects', async () => {
        const { wrapper, teachingStore } = mountBasicSettings({ teaching_grade_calculation_mode: 'legacy', teaching_calculations_enabled: true })
        const failedSave = deferred<boolean>()
        const saveSettings = vi.fn().mockReturnValueOnce(failedSave.promise).mockRejectedValueOnce(new Error('Serverfehler'))
        teachingStore.saveSettings = saveSettings

        await gradeRadio(wrapper, 'proposed').setValue(true)
        await nextTick()
        expect((gradeRadio(wrapper, 'proposed').element as HTMLInputElement).checked).toBe(false)

        failedSave.resolve(false)
        await flushPromises()
        await nextTick()

        expect(teachingStore.settings?.teaching_grade_calculation_mode ?? 'legacy').toBe('legacy')
        expect((gradeRadio(wrapper, 'legacy').element as HTMLInputElement).checked).toBe(true)
        expect((gradeRadio(wrapper, 'proposed').element as HTMLInputElement).checked).toBe(false)
        expect((gradeRadio(wrapper, 'proposed').element as HTMLInputElement).disabled).toBe(false)

        await gradeRadio(wrapper, 'proposed').setValue(true)
        await flushPromises()
        await nextTick()

        expect(saveSettings).toHaveBeenCalledTimes(2)
        expect((gradeRadio(wrapper, 'legacy').element as HTMLInputElement).checked).toBe(true)
        expect((gradeRadio(wrapper, 'proposed').element as HTMLInputElement).checked).toBe(false)
        expect((gradeRadio(wrapper, 'proposed').element as HTMLInputElement).disabled).toBe(false)
    })

    it('is disabled with a visible reason when calculations are disabled and blocks saves', async () => {
        const { wrapper, teachingStore } = mountBasicSettings({ teaching_grade_calculation_mode: 'legacy', teaching_calculations_enabled: false })
        const saveSettings = vi.fn()
        teachingStore.saveSettings = saveSettings

        const legacy = gradeRadio(wrapper, 'legacy').element as HTMLInputElement
        const proposed = gradeRadio(wrapper, 'proposed').element as HTMLInputElement
        expect(legacy.disabled).toBe(true)
        expect(proposed.disabled).toBe(true)
        expect(wrapper.text()).toContain('Notenberechnungen sind deaktiviert.')
        expect(wrapper.get('#basic-settings-calculations-disabled').text().length).toBeGreaterThan(0)

        proposed.checked = true
        await gradeRadio(wrapper, 'proposed').trigger('change')
        expect(saveSettings).not.toHaveBeenCalled()
    })

    it('is disabled while initial settings are null', () => {
        const { wrapper } = mountBasicSettings(null)

        expect((gradeRadio(wrapper, 'legacy').element as HTMLInputElement).disabled).toBe(true)
        expect((gradeRadio(wrapper, 'proposed').element as HTMLInputElement).disabled).toBe(true)
        expect(wrapper.text()).not.toContain('Notenberechnungen sind deaktiviert.')
    })

    it('does not save when the already selected mode is chosen', async () => {
        const { wrapper, teachingStore } = mountBasicSettings({ teaching_grade_calculation_mode: 'proposed', teaching_calculations_enabled: true })
        const saveSettings = vi.fn()
        teachingStore.saveSettings = saveSettings

        await gradeRadio(wrapper, 'proposed').setValue(true)

        expect(saveSettings).not.toHaveBeenCalled()
        expect((gradeRadio(wrapper, 'proposed').element as HTMLInputElement).checked).toBe(true)
    })
})

describe('BasicSettings existing semester and behaviour actions', () => {
    it('keeps semester fallback editing, saving and cancelling working with labelled icon buttons', async () => {
        const { wrapper, teachingStore } = mountBasicSettings({ teaching_calculations_enabled: true })
        const saveSemester2Date = vi.fn().mockResolvedValue(true)
        teachingStore.saveSemester2Date = saveSemester2Date

        expect(wrapper.text()).toContain('15.02.2027')
        expect((wrapper.get('input.stub-date-input').element as HTMLInputElement).readOnly).toBe(true)

        await wrapper.get('[aria-label="Persönliches Ersatzdatum bearbeiten"]').trigger('click')
        expect((wrapper.get('input.stub-date-input').element as HTMLInputElement).readOnly).toBe(false)

        await wrapper.get('input.stub-date-input').setValue('2027-02-25')
        await wrapper.get('[aria-label="Persönliches Ersatzdatum speichern"]').trigger('click')

        expect(saveSemester2Date).toHaveBeenCalledExactlyOnceWith('2027-02-25')
        expect(wrapper.find('[aria-label="Persönliches Ersatzdatum bearbeiten"]').exists()).toBe(true)

        await wrapper.get('[aria-label="Persönliches Ersatzdatum bearbeiten"]').trigger('click')
        await wrapper.get('input.stub-date-input').setValue('2027-03-01')
        await wrapper.get('[aria-label="Bearbeitung abbrechen"]').trigger('click')

        expect(saveSemester2Date).toHaveBeenCalledTimes(1)
        expect((wrapper.get('input.stub-date-input').element as HTMLInputElement).value).toBe('2027-02-25')
    })

    it('keeps saving the behaviour visibility setting', async () => {
        const { wrapper, teachingStore } = mountBasicSettings({ teaching_calculations_enabled: true, teaching_show_behaviour: true })
        const saveSettings = vi.fn().mockResolvedValue(true)
        teachingStore.saveSettings = saveSettings

        await wrapper.get('button.stub-behaviour-no').trigger('click')
        await flushPromises()

        expect(saveSettings).toHaveBeenCalledExactlyOnceWith({ teaching_show_behaviour: false })
    })
})

describe('Settings page basic panel layout', () => {
    it('uses a full-width panel without an extra content shell or ItsGridBox frame', () => {
        const fullWidthPanel = (Settings as any).computed.fullWidthPanel
        expect(fullWidthPanel.call({ active_panel: 'basic' })).toBe(true)
        expect(fullWidthPanel.call({ active_panel: 'schemas' })).toBe(false)

        const source = readFileSync(
            resolve(process.cwd(), 'resources/js/pages/admin/teaching/settings/Settings.vue'),
            'utf8',
        )
        expect(source).toContain("!['basic', 'backup', 'display'].includes(active_panel)")
        expect(source).toMatch(/<v-window-item value="basic">\s*<BasicSettings \/>\s*<\/v-window-item>/)
    })
})
