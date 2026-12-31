import { createTestingPinia } from '@pinia/testing'
import { fireEvent, render, screen, waitFor, within } from '@testing-library/vue'
import axios from 'axios'
import { defineComponent, h, inject, provide, toRef } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import FeatureRollouts from '@/pages/admin/settings/FeatureRollouts.vue'

vi.mock('axios', () => ({
    default: {
        get: vi.fn(),
        put: vi.fn(),
        isCancel: () => false,
    },
}))

type PilotUser = { id: number, label: string, school_id: number, school_label: string }
type AudienceState = {
    key: 'admin' | 'public',
    label: string,
    mode: 'legacy' | 'off' | 'super_admin' | 'pilot' | 'all',
    effective_mode: 'off' | 'super_admin' | 'pilot' | 'all',
    status_note: string | null,
    revision: number,
    pilots: PilotUser[],
    role_names: string[] | null,
}
type FeatureState = {
    key: string,
    label: string,
    mode: 'legacy' | 'off' | 'super_admin' | 'pilot' | 'all',
    effective_mode: 'off' | 'super_admin' | 'pilot' | 'all',
    status_note: string | null,
    revision: number,
    pilots: PilotUser[],
    scope?: string,
    audiences?: AudienceState[],
    role_options?: Array<{ name: string, label: string }>,
}

const schools = [
    { id: 1, label: 'Schule A' },
    { id: 2, label: 'Schule B' },
]

const anna = { id: 11, label: 'Anna Beispiel', school_id: 1, school_label: 'Schule A' }
const ben = { id: 12, label: 'Ben Beispiel', school_id: 1, school_label: 'Schule A' }
const clara = { id: 21, label: 'Clara Beispiel', school_id: 2, school_label: 'Schule B' }

function makeFeature(overrides: Partial<FeatureState> = {}): FeatureState {
    const mode = overrides.mode ?? 'legacy'

    return {
        key: 'elections',
        label: 'Klassensprecherwahl',
        mode,
        revision: 1,
        pilots: [],
        ...overrides,
        effective_mode: overrides.effective_mode ?? (mode === 'legacy' ? 'off' : mode),
        status_note: overrides.status_note ?? null,
    }
}

function makeAudience(key: 'admin' | 'public', overrides: Partial<AudienceState> = {}): AudienceState {
    const mode = overrides.mode ?? 'off'

    return {
        key,
        label: key === 'admin' ? 'Verwaltung' : 'Schüler & öffentliche Zugänge',
        mode,
        revision: 4,
        pilots: [],
        role_names: null,
        ...overrides,
        effective_mode: overrides.effective_mode ?? (mode === 'legacy' ? 'off' : mode),
        status_note: overrides.status_note ?? null,
    }
}

function deferred<T>() {
    let resolve!: (value: T) => void
    let reject!: (reason?: unknown) => void
    const promise = new Promise<T>((res, rej) => {
        resolve = res
        reject = rej
    })
    return { promise, resolve, reject }
}

const VBtnStub = defineComponent({
    props: ['type', 'disabled', 'loading'],
    emits: ['click'],
    setup(props, { slots, emit }) {
        return () => h('button', {
            type: props.type || 'button',
            disabled: Boolean(props.disabled),
            onClick: (event: MouseEvent) => emit('click', event),
        }, slots.default ? slots.default() : [])
    },
})

const VRadioGroupStub = defineComponent({
    props: ['modelValue'],
    emits: ['update:modelValue'],
    setup(props, { slots, emit }) {
        provide('rolloutRadioModel', toRef(props, 'modelValue'))
        provide('rolloutRadioUpdate', (value: unknown) => emit('update:modelValue', value))

        return () => h('div', { role: 'radiogroup', 'aria-label': 'Neue Freigabe' }, slots.default ? slots.default() : [])
    },
})

const VRadioStub = defineComponent({
    props: ['value', 'label'],
    setup(props) {
        const model = inject<{ value: unknown }>('rolloutRadioModel')
        const update = inject<(value: unknown) => void>('rolloutRadioUpdate')

        return () => h('label', { class: 'radio-option' }, [
            h('input', {
                type: 'radio',
                name: 'rollout-mode',
                value: String(props.value),
                checked: model?.value === props.value,
                onChange: () => update && update(props.value),
            }),
            h('span', props.label),
        ])
    },
})

const VSelectStub = defineComponent({
    props: ['modelValue', 'items', 'label'],
    emits: ['update:modelValue'],
    setup(props, { emit }) {
        return () => h('select', {
            'aria-label': props.label,
            value: props.modelValue ?? '',
            onChange: (event: Event) => emit('update:modelValue', Number((event.target as HTMLSelectElement).value)),
        }, [
            h('option', { value: '' }, 'Schule wählen'),
            ...(props.items || []).map((item: { title: string, value: number }) =>
                h('option', { key: item.value, value: item.value }, item.title)),
        ])
    },
})

const VTextFieldStub = defineComponent({
    props: ['modelValue', 'label'],
    emits: ['update:modelValue'],
    setup(props, { emit }) {
        return () => h('input', {
            type: 'text',
            'aria-label': props.label,
            value: props.modelValue ?? '',
            onInput: (event: Event) => emit('update:modelValue', (event.target as HTMLInputElement).value),
        })
    },
})

const VCheckboxStub = defineComponent({
    props: ['modelValue', 'label', 'value'],
    emits: ['update:modelValue'],
    setup(props, { emit }) {
        return () => h('label', { class: 'checkbox-option' }, [
            h('input', {
                type: 'checkbox',
                value: String(props.value ?? ''),
                checked: Boolean(props.modelValue),
                onChange: (event: Event) => emit('update:modelValue', (event.target as HTMLInputElement).checked),
            }),
            h('span', props.label),
        ])
    },
})

const globalStubs = {
    'v-container': { template: '<div><slot /></div>' },
    'v-sheet': { template: '<div><slot /></div>' },
    'v-btn': VBtnStub,
    'v-radio-group': VRadioGroupStub,
    'v-radio': VRadioStub,
    'v-checkbox': VCheckboxStub,
    'v-select': VSelectStub,
    'v-text-field': VTextFieldStub,
}

function renderPage() {
    return render(FeatureRollouts, {
        global: {
            plugins: [
                createTestingPinia({
                    stubActions: true,
                    initialState: {
                        AdminAdminStore: {
                            config: { is_auth: true, admin_tile_navigation_enabled: false, roles: ['super_admin'] },
                        },
                    },
                }),
            ],
            stubs: globalStubs,
        },
    })
}

function mockIndexSequence(...responses: Array<{ features: FeatureState[], schools: typeof schools } | Error>) {
    const queue = [...responses]
    return (url: string) => {
        if (String(url).startsWith('/api/admin/feature-rollouts/pilot-users')) {
            return Promise.resolve({ data: { users: [] } })
        }
        const next = queue.length > 1 ? queue.shift() : queue[0]
        if (next instanceof Error) {
            return Promise.reject(next)
        }
        return Promise.resolve({ data: next })
    }
}

beforeEach(() => {
    vi.mocked(axios.get).mockReset()
    vi.mocked(axios.put).mockReset()
    vi.mocked(axios.put).mockResolvedValue({ data: { feature: makeFeature({ mode: 'off' }) } })
})

afterEach(() => {
    vi.useRealTimers()
})

describe('FeatureRollouts page', () => {
    it('blendet integrierte V4-Funktionen aus und lässt die SEPP-Freigabe auswählbar', async () => {
        vi.mocked(axios.get).mockImplementation(mockIndexSequence({
            features: [
                makeFeature({ key: 'admin_design', label: 'Adminbereich – Kachelnavigation' }),
                makeFeature({ key: 'homepage', label: 'Homepage – neues Design' }),
                makeFeature({ key: 'sepp', label: 'SEPP – Kachel im V4-Dashboard' }),
                makeFeature({ key: 'students_timetables', label: 'SEPP' }),
                makeFeature({ key: 'matura', label: 'Matura (00-Manager)' }),
            ],
            schools,
        }))

        renderPage()

        await screen.findByRole('heading', { name: 'Matura (00-Manager)' })
        expect(screen.queryByText('Adminbereich – Kachelnavigation')).not.toBeInTheDocument()
        expect(screen.queryByText('Homepage – neues Design')).not.toBeInTheDocument()
        expect(screen.queryByText('SEPP – Kachel im V4-Dashboard')).not.toBeInTheDocument()
        await fireEvent.click(screen.getByRole('button', { name: /^SEPP\b/ }))
        expect(screen.getByRole('heading', { name: 'SEPP' })).toBeInTheDocument()
    })

    it('zeigt aktuellen Status ohne Legacy-Text, wählt bei Legacy keinen Entwurf und speichert erst auf Klick', async () => {
        vi.mocked(axios.get).mockImplementation(mockIndexSequence({
            features: [makeFeature({
                mode: 'legacy',
                effective_mode: 'off',
                status_note: 'Nur Super-Admins.',
                revision: 3,
            })],
            schools,
        }))

        renderPage()

        expect(await screen.findByRole('heading', { name: 'Klassensprecherwahl' })).toBeInTheDocument()
        expect(screen.getByText('Diese Freigabe ergänzt Rollen und Lizenzen. Sie ersetzt sie nicht.')).toBeInTheDocument()
        expect(screen.getByText('Aktueller Status:')).toBeInTheDocument()
        expect(screen.getByTestId('saved-status-chip').textContent?.trim()).toBe('Aus')
        expect(screen.getByTestId('feature-status-note').textContent).toBe('Nur Super-Admins.')
        expect(screen.queryByText('Bisherige Freigabe')).not.toBeInTheDocument()
        expect(screen.queryByText(/bisherige Einstellung/i)).not.toBeInTheDocument()
        expect(screen.queryByTestId('configured-mode-note')).not.toBeInTheDocument()

        expect(screen.getByRole('radio', { name: 'Aus' })).toBeInTheDocument()
        expect(screen.getByRole('radio', { name: 'Nur für Super-Admins' })).toBeInTheDocument()
        expect(screen.getByRole('radio', { name: 'Pilot für ausgewählte Konten' })).toBeInTheDocument()
        expect(screen.getByRole('radio', { name: 'Für alle Berechtigten' })).toBeInTheDocument()
        expect(screen.getAllByRole('radio').map((radio) => (radio as HTMLInputElement).value)).toEqual([
            'off',
            'super_admin',
            'pilot',
            'all',
        ])
        expect(screen.queryByRole('radio', { name: /Bisherige Freigabe/ })).not.toBeInTheDocument()
        expect(screen.getByRole('radio', { name: 'Aus' })).not.toBeChecked()
        expect(screen.getByRole('radio', { name: 'Nur für Super-Admins' })).not.toBeChecked()
        expect(screen.getByRole('radio', { name: 'Pilot für ausgewählte Konten' })).not.toBeChecked()
        expect(screen.getByRole('radio', { name: 'Für alle Berechtigten' })).not.toBeChecked()

        const saveButton = screen.getByRole('button', { name: 'Freigabe speichern' })
        expect(saveButton).toBeDisabled()

        await fireEvent.click(screen.getByRole('radio', { name: 'Für alle Berechtigten' }))

        const allInfo = screen.getByTestId('all-mode-explanation')
        expect(allInfo.textContent).toMatch(/passender Rolle\s+und, falls erforderlich, gültiger Lizenz/)
        expect(allInfo.textContent).not.toContain('Wahldaten')
        expect(axios.put).not.toHaveBeenCalled()
        expect(saveButton).toBeEnabled()

        const updated = makeFeature({ mode: 'all', effective_mode: 'all', status_note: null, revision: 4 })
        vi.mocked(axios.put).mockResolvedValueOnce({ data: { feature: updated } })
        await fireEvent.click(saveButton)

        await waitFor(() => expect(axios.put).toHaveBeenCalledTimes(1))
        expect(axios.put).toHaveBeenCalledWith('/api/admin/feature-rollouts/elections', {
            mode: 'all',
            revision: 3,
            pilot_user_ids: [],
        }, expect.any(Object))
        expect(await screen.findByText('Freigabe gespeichert.')).toBeInTheDocument()
        await waitFor(() => expect(screen.getByTestId('saved-status-chip').textContent?.trim()).toBe('Für alle Berechtigten'))
        expect(screen.queryByTestId('feature-status-note')).not.toBeInTheDocument()
    })

    it('wählt Nur für Super-Admins aus einem Legacy-Status explizit und speichert erst auf Klick ohne Pilotsuche', async () => {
        vi.mocked(axios.get).mockImplementation(mockIndexSequence({
            features: [makeFeature({
                mode: 'legacy',
                effective_mode: 'super_admin',
                status_note: 'Nur Super-Admins.',
                revision: 8,
            })],
            schools,
        }))
        vi.mocked(axios.put).mockResolvedValueOnce({
            data: {
                feature: makeFeature({
                    mode: 'super_admin',
                    effective_mode: 'super_admin',
                    status_note: null,
                    revision: 9,
                }),
            },
        })

        renderPage()
        await screen.findByRole('heading', { name: 'Klassensprecherwahl' })

        const list = screen.getByRole('list', { name: 'Funktionsliste' })
        expect(within(list).getByRole('button').textContent).toContain('Nur für Super-Admins')
        expect(screen.getByTestId('saved-status-chip').textContent?.trim()).toBe('Nur für Super-Admins')
        expect(screen.getByRole('radio', { name: 'Nur für Super-Admins' })).not.toBeChecked()
        expect(screen.getByRole('button', { name: 'Freigabe speichern' })).toBeDisabled()
        expect(axios.put).not.toHaveBeenCalled()

        await fireEvent.click(screen.getByRole('radio', { name: 'Nur für Super-Admins' }))

        expect(screen.getByRole('radio', { name: 'Nur für Super-Admins' })).toBeChecked()
        expect(screen.getByTestId('super-admin-mode-explanation').textContent).toMatch(/aktive Konten.*super_admin/)
        expect(screen.getByTestId('super-admin-mode-explanation').textContent).toMatch(/Rollen und Lizenzen bleiben Voraussetzung/)
        expect(screen.getByTestId('super-admin-mode-explanation').textContent).toMatch(/öffentliche Gäste.*ausgeschlossen/)
        expect(screen.queryByLabelText('Konten suchen')).not.toBeInTheDocument()
        expect(axios.put).not.toHaveBeenCalled()
        expect(vi.mocked(axios.get).mock.calls.filter(([url]) => String(url).includes('/pilot-users'))).toHaveLength(0)

        await fireEvent.click(screen.getByRole('button', { name: 'Freigabe speichern' }))

        await waitFor(() => expect(axios.put).toHaveBeenCalledTimes(1))
        expect(axios.put).toHaveBeenCalledWith('/api/admin/feature-rollouts/elections', {
            mode: 'super_admin',
            revision: 8,
            pilot_user_ids: [],
        }, expect.any(Object))
        expect(await screen.findByText('Freigabe gespeichert.')).toBeInTheDocument()
        await waitFor(() => expect(screen.getByTestId('saved-status-chip').textContent?.trim()).toBe('Nur für Super-Admins'))
        expect(within(list).getByRole('button').textContent).toContain('Nur für Super-Admins')
        expect(screen.getByRole('radio', { name: 'Nur für Super-Admins' })).toBeChecked()
        expect(screen.getByRole('button', { name: 'Freigabe speichern' })).toBeDisabled()
        expect(vi.mocked(axios.get).mock.calls.filter(([url]) => String(url).includes('/pilot-users'))).toHaveLength(0)
    })

    it('zeigt effektive Labels für Legacy, Pilot und abweichende Modi in Liste und Detail samt Statusnotiz', async () => {
        const legacyOff = makeFeature({
            key: 'legacy_off',
            label: 'Legacy Aus Funktion',
            mode: 'legacy',
            effective_mode: 'off',
            status_note: 'Nur Super-Admins.',
        })
        const legacyAll = makeFeature({
            key: 'legacy_all',
            label: 'Legacy All Funktion',
            mode: 'legacy',
            effective_mode: 'all',
            status_note: 'Adminbereich: Für alle Berechtigten. Schüler und Öffentlichkeit: Aus.',
        })
        const configuredPilot = makeFeature({
            key: 'configured_pilot',
            label: 'Pilot Funktion',
            mode: 'pilot',
            effective_mode: 'pilot',
            pilots: [anna],
        })
        const modeMismatch = makeFeature({
            key: 'mode_mismatch',
            label: 'Abweichende Funktion',
            mode: 'all',
            effective_mode: 'off',
        })
        vi.mocked(axios.get).mockImplementation(mockIndexSequence({
            features: [legacyOff, configuredPilot, legacyAll, modeMismatch],
            schools,
        }))

        renderPage()
        await screen.findByRole('heading', { name: 'Abweichende Funktion' })

        const list = screen.getByRole('list', { name: 'Funktionsliste' })
        const buttons = within(list).getAllByRole('button')
        expect(buttons.map((button) => button.querySelector('.feature-list-item__label')?.textContent?.trim())).toEqual([
            'Abweichende Funktion',
            'Legacy All Funktion',
            'Legacy Aus Funktion',
            'Pilot Funktion',
        ])
        const expectedListStatuses = ['Aus', 'Für alle Berechtigten', 'Aus', 'Pilot']
        buttons.forEach((button, index) => {
            expect(button.textContent).not.toContain('Gespeichert')
            expect(button.querySelector('.feature-list-item__status')?.textContent?.trim()).toBe(expectedListStatuses[index])
        })

        expect(screen.getByText('Aktueller Status:')).toBeInTheDocument()
        expect(screen.getByTestId('saved-status-chip').textContent?.trim()).toBe('Aus')
        expect(screen.getByTestId('configured-mode-note').textContent?.replace(/\s+/g, ' ').trim())
            .toBe('Eingestellte Freigabe: Für alle Berechtigten')
        expect(screen.getByRole('radio', { name: 'Für alle Berechtigten' })).toBeChecked()

        await fireEvent.click(within(list).getByRole('button', { name: /Legacy Aus Funktion/ }))
        await screen.findByRole('heading', { name: 'Legacy Aus Funktion' })
        expect(screen.getByTestId('saved-status-chip').textContent?.trim()).toBe('Aus')
        expect(screen.getByTestId('feature-status-note').textContent).toBe('Nur Super-Admins.')
        expect(screen.queryByTestId('configured-mode-note')).not.toBeInTheDocument()
        expect(screen.getByRole('radio', { name: 'Aus' })).not.toBeChecked()

        await fireEvent.click(within(list).getByRole('button', { name: /Legacy All Funktion/ }))
        await screen.findByRole('heading', { name: 'Legacy All Funktion' })
        expect(screen.getByTestId('saved-status-chip').textContent?.trim()).toBe('Für alle Berechtigten')
        expect(screen.getByTestId('feature-status-note').textContent)
            .toBe('Adminbereich: Für alle Berechtigten. Schüler und Öffentlichkeit: Aus.')
        expect(screen.queryByTestId('configured-mode-note')).not.toBeInTheDocument()
        expect(screen.getByRole('radio', { name: 'Für alle Berechtigten' })).not.toBeChecked()

        await fireEvent.click(within(list).getByRole('button', { name: /Pilot Funktion/ }))
        await screen.findByRole('heading', { name: 'Pilot Funktion' })
        expect(screen.getByTestId('saved-status-chip').textContent?.trim()).toBe('Pilot')
        expect(screen.getByRole('radio', { name: 'Pilot für ausgewählte Konten' })).toBeChecked()
        expect(screen.getByText('Anna Beispiel')).toBeInTheDocument()
        expect(screen.queryByTestId('feature-status-note')).not.toBeInTheDocument()
        expect(screen.queryByTestId('configured-mode-note')).not.toBeInTheDocument()
        expect(document.body.textContent).not.toContain('Bisherige Freigabe')
        expect(document.body.textContent).not.toContain('bisherige Einstellung')
    })

    it('sucht Pilotkonten erst ab 2 Zeichen und Schule, merkt über Schulen hinweg vor und sendet korrektes Payload', async () => {
        const savedFeature = makeFeature({ mode: 'off', revision: 5 })
        vi.mocked(axios.get).mockImplementation((url: string) => {
            const rawUrl = String(url)
            if (rawUrl.includes('/pilot-users')) {
                const params = new URL(rawUrl, 'https://example.test').searchParams
                const search = params.get('search')
                const schoolId = Number(params.get('school_id'))
                if (search === 'offen') {
                    return new Promise(() => {})
                }
                if (schoolId === 2) {
                    return Promise.resolve({ data: { users: [clara] } })
                }
                if (search === 'anna') {
                    return Promise.resolve({ data: { users: [anna] } })
                }
                if (search === 'ben') {
                    return Promise.resolve({ data: { users: [ben] } })
                }
                return new Promise(() => {})
            }
            return Promise.resolve({ data: { features: [savedFeature], schools } })
        })
        vi.mocked(axios.put).mockResolvedValueOnce({
            data: { feature: makeFeature({ mode: 'pilot', revision: 6, pilots: [anna, clara] }) },
        })

        renderPage()
        await screen.findByRole('heading', { name: 'Klassensprecherwahl' })

        await fireEvent.click(screen.getByRole('radio', { name: 'Pilot für ausgewählte Konten' }))
        const saveButton = screen.getByRole('button', { name: 'Freigabe speichern' })
        expect(saveButton).toBeDisabled()
        expect(screen.getByText('Mindestens ein Pilotkonto ist erforderlich.')).toBeInTheDocument()
        expect(axios.get).toHaveBeenCalledTimes(1)

        const searchInput = screen.getByLabelText('Konten suchen')
        await fireEvent.update(searchInput, 'a')
        expect(vi.mocked(axios.get).mock.calls.filter(([url]) => String(url).includes('/pilot-users'))).toHaveLength(0)

        await fireEvent.update(searchInput, 'anna')
        await screen.findByRole('button', { name: 'Anna Beispiel vormerken' })
        const firstSearchUrl = String(
            vi.mocked(axios.get).mock.calls.find(([url]) => String(url).includes('/pilot-users'))?.[0],
        )
        expect(new URL(firstSearchUrl, 'https://example.test').searchParams.get('feature')).toBe('elections')
        await fireEvent.click(screen.getByRole('button', { name: 'Anna Beispiel vormerken' }))

        const selectedList = screen.getByRole('list', { name: 'Vorgemerkte Pilotkonten' })
        expect(within(selectedList).getByText('Anna Beispiel')).toBeInTheDocument()
        expect(within(selectedList).getByText('Schule A')).toBeInTheDocument()
        expect(axios.put).not.toHaveBeenCalled()

        // Filterwechsel im Suchfeld behält die Vormerkung
        await fireEvent.update(searchInput, 'ben')
        await screen.findByRole('button', { name: 'Ben Beispiel vormerken' })
        expect(within(selectedList).getByText('Anna Beispiel')).toBeInTheDocument()

        // Zweites Konto derselben Schule merken, dann Schulwechsel
        await fireEvent.click(screen.getByRole('button', { name: 'Ben Beispiel vormerken' }))
        await fireEvent.update(screen.getByLabelText('Schule für die Suche'), '2')
        await fireEvent.update(searchInput, 'clara')
        await screen.findByRole('button', { name: 'Clara Beispiel vormerken' })
        await fireEvent.click(screen.getByRole('button', { name: 'Clara Beispiel vormerken' }))

        expect(within(selectedList).getByText('Anna Beispiel')).toBeInTheDocument()
        expect(within(selectedList).getByText('Ben Beispiel')).toBeInTheDocument()
        expect(within(selectedList).getByText('Clara Beispiel')).toBeInTheDocument()
        expect(within(selectedList).getByText('Schule B')).toBeInTheDocument()

        await fireEvent.click(screen.getByLabelText('Ben Beispiel entfernen'))
        expect(within(selectedList).queryByText('Ben Beispiel')).not.toBeInTheDocument()

        // Während laufender Suche darf nicht gespeichert werden
        await fireEvent.update(searchInput, 'offen')
        await waitFor(() => expect(screen.getByText('Konten werden gesucht …')).toBeInTheDocument())
        expect(saveButton).toBeDisabled()
        await fireEvent.click(saveButton)
        expect(axios.put).not.toHaveBeenCalled()

        // Laufende Suche über Filterwechsel abbrechen/entwerten
        await fireEvent.update(searchInput, '')
        await waitFor(() => expect(saveButton).toBeEnabled())
        await fireEvent.click(saveButton)

        await waitFor(() => expect(axios.put).toHaveBeenCalledTimes(1))
        expect(axios.put).toHaveBeenCalledWith('/api/admin/feature-rollouts/elections', {
            mode: 'pilot',
            revision: 5,
            pilot_user_ids: [11, 21],
        }, expect.any(Object))
        expect(await screen.findByText('Freigabe gespeichert.')).toBeInTheDocument()
    })

    it('verwirft die Pilot-Vormerkung beim Funktionswechsel, nicht aber beim Suchfilterwechsel', async () => {
        const otherFeature: FeatureState = makeFeature({ key: 'second_tool', label: 'Zweitfunktion', mode: 'off' })
        vi.mocked(axios.get).mockImplementation((url: string) => {
            if (String(url).includes('/pilot-users')) {
                return Promise.resolve({ data: { users: [clara] } })
            }
            return Promise.resolve({
                data: {
                    features: [makeFeature({ mode: 'pilot', pilots: [anna] }), otherFeature],
                    schools,
                },
            })
        })

        renderPage()
        await screen.findByText('Zweitfunktion')

        await fireEvent.update(screen.getByLabelText('Konten suchen'), 'clara')
        await screen.findByRole('button', { name: 'Clara Beispiel vormerken' })
        await fireEvent.click(screen.getByRole('button', { name: 'Clara Beispiel vormerken' }))

        const selectedList = screen.getByRole('list', { name: 'Vorgemerkte Pilotkonten' })
        expect(within(selectedList).getByText('Clara Beispiel')).toBeInTheDocument()

        // Anderer Suchfilter: Auswahl bleibt
        await fireEvent.update(screen.getByLabelText('Konten suchen'), 'cla')
        expect(within(selectedList).getByText('Clara Beispiel')).toBeInTheDocument()

        // Anderer Modus und zurück / andere Funktion: Entwurf wird verworfen
        await fireEvent.click(screen.getByRole('button', { name: /Zweitfunktion/ }))
        await waitFor(() => expect(screen.queryByRole('list', { name: 'Vorgemerkte Pilotkonten' })).not.toBeInTheDocument())

        await fireEvent.click(screen.getByRole('button', { name: /Klassensprecherwahl/ }))
        const resetList = await screen.findByRole('list', { name: 'Vorgemerkte Pilotkonten' })
        expect(within(resetList).getByText('Anna Beispiel')).toBeInTheDocument()
        expect(within(resetList).queryByText('Clara Beispiel')).not.toBeInTheDocument()
    })

    it('ignoriert veraltete Antworten der Kontosuche', async () => {
        const staleSearch = deferred<{ data: { users: PilotUser[] } }>()
        const freshSearch = deferred<{ data: { users: PilotUser[] } }>()

        vi.mocked(axios.get).mockImplementation((url: string) => {
            const rawUrl = String(url)
            if (rawUrl.includes('/pilot-users')) {
                const params = new URL(rawUrl, 'https://example.test').searchParams
                return params.get('search') === 'ma' ? staleSearch.promise : freshSearch.promise
            }
            return Promise.resolve({ data: { features: [makeFeature({ mode: 'pilot' })], schools } })
        })

        renderPage()
        await screen.findByRole('heading', { name: 'Klassensprecherwahl' })

        const searchInput = screen.getByLabelText('Konten suchen')
        await fireEvent.update(searchInput, 'ma')
        await fireEvent.update(searchInput, 'max')

        freshSearch.resolve({ data: { users: [{ id: 30, label: 'Max Neu', school_id: 1, school_label: 'Schule A' }] } })
        expect(await screen.findByRole('button', { name: 'Max Neu vormerken' })).toBeInTheDocument()

        staleSearch.resolve({ data: { users: [{ id: 31, label: 'Alt Treffer', school_id: 1, school_label: 'Schule A' }] } })
        await new Promise((resolve) => setTimeout(resolve, 20))
        expect(screen.queryByText('Alt Treffer')).not.toBeInTheDocument()
        expect(screen.getByText('Max Neu')).toBeInTheDocument()
    })

    it('zeigt 409-Konflikt sichtbar ohne blindes Überschreiben und lädt auf Anforderung neu', async () => {
        const initialFeature = makeFeature({ mode: 'off', revision: 2 })
        const serverFeature = makeFeature({ mode: 'pilot', revision: 3, pilots: [anna] })
        vi.mocked(axios.get).mockImplementation(mockIndexSequence(
            { features: [initialFeature], schools },
            { features: [serverFeature], schools },
        ))
        vi.mocked(axios.put).mockRejectedValueOnce({ response: { status: 409, data: { message: 'Konflikt' } } })

        renderPage()
        await screen.findByRole('heading', { name: 'Klassensprecherwahl' })

        await fireEvent.click(screen.getByRole('radio', { name: 'Für alle Berechtigten' }))
        await fireEvent.click(screen.getByRole('button', { name: 'Freigabe speichern' }))

        await waitFor(() => expect(axios.put).toHaveBeenCalledTimes(1))
        const conflictAlert = (await screen.findAllByRole('alert')).find((alert) => alert.textContent?.includes('zwischenzeitlich geändert'))
        expect(conflictAlert).toBeTruthy()
        expect(screen.getByRole('button', { name: 'Freigabe speichern' })).toBeDisabled()

        await fireEvent.click(screen.getByRole('button', { name: 'Gespeicherten Stand neu laden' }))

        await waitFor(() => expect(screen.getByTestId('saved-status-chip').textContent?.trim()).toBe('Pilot'))
        expect(axios.put).toHaveBeenCalledTimes(1)
        expect(screen.getByText('Anna Beispiel')).toBeInTheDocument()
    })

    it('zeigt Ladefehler mit Wiederholung und 422-Speicherfehler sichtbar an', async () => {
        const initialFeature = makeFeature({ mode: 'pilot', revision: 7, pilots: [anna] })
        vi.mocked(axios.get).mockImplementation(mockIndexSequence(
            new Error('Network down'),
            { features: [initialFeature], schools },
        ))

        renderPage()

        expect(await screen.findByText(/Funktionsfreigaben konnten nicht geladen werden/)).toBeInTheDocument()
        expect(axios.get).toHaveBeenCalledTimes(1)

        await fireEvent.click(screen.getByRole('button', { name: 'Erneut laden' }))
        await screen.findByRole('heading', { name: 'Klassensprecherwahl' })

        vi.mocked(axios.put).mockRejectedValueOnce({
            response: { status: 422, data: { errors: { mode: ['Dieser Modus ist hier nicht erlaubt.'] } } },
        })
        await fireEvent.click(screen.getByRole('radio', { name: 'Für alle Berechtigten' }))
        await fireEvent.click(screen.getByRole('button', { name: 'Freigabe speichern' }))

        await waitFor(() => expect(axios.put).toHaveBeenCalledTimes(1))
        expect(await screen.findByText(/Dieser Modus ist hier nicht erlaubt\./)).toBeInTheDocument()
        expect(screen.getByTestId('saved-status-chip').textContent?.trim()).toBe('Pilot')
    })

    it('sendet im Nicht-Pilotmodus keine Pilot-IDs auch nach früherer Auswahl', async () => {
        vi.mocked(axios.get).mockImplementation((url: string) => {
            if (String(url).includes('/pilot-users')) {
                return Promise.resolve({ data: { users: [anna] } })
            }
            return Promise.resolve({ data: { features: [makeFeature({ mode: 'pilot', revision: 4, pilots: [] })], schools } })
        })
        vi.mocked(axios.put).mockResolvedValueOnce({
            data: { feature: makeFeature({ mode: 'off', revision: 5, pilots: [] }) },
        })

        renderPage()
        await screen.findByRole('heading', { name: 'Klassensprecherwahl' })

        await fireEvent.update(screen.getByLabelText('Konten suchen'), 'ann')
        await screen.findByRole('button', { name: 'Anna Beispiel vormerken' })
        await fireEvent.click(screen.getByRole('button', { name: 'Anna Beispiel vormerken' }))

        await fireEvent.click(screen.getByRole('radio', { name: 'Aus' }))
        await fireEvent.click(screen.getByRole('button', { name: 'Freigabe speichern' }))

        await waitFor(() => expect(axios.put).toHaveBeenCalledTimes(1))
        expect(axios.put).toHaveBeenCalledWith('/api/admin/feature-rollouts/elections', {
            mode: 'off',
            revision: 4,
            pilot_user_ids: [],
        }, expect.any(Object))
    })

    it('listet alle Funktionen gleichwertig in einer semantischen Liste, wählt neutral vor und speichert nur die ausgewählte Funktion', async () => {
        const originalScrollIntoView = HTMLElement.prototype.scrollIntoView
        const scrollIntoViewMock = vi.fn()
        HTMLElement.prototype.scrollIntoView = scrollIntoViewMock

        try {
            const publicModule = makeFeature({
                key: 'public_module',
                label: 'Öffentliches Lizenzmodul',
                scope: 'public_access',
                mode: 'off',
                revision: 4,
            })
            const homepageDesign = makeFeature({
                key: 'homepage_design',
                label: 'Homepage-Design',
                scope: 'public_design',
                mode: 'legacy',
                effective_mode: 'all',
                revision: 2,
            })
            const elections = makeFeature({
                key: 'elections',
                label: 'Klassensprecherwahl',
                scope: 'admin',
                mode: 'all',
                revision: 7,
            })
            vi.mocked(axios.get).mockImplementation(mockIndexSequence({
                features: [publicModule, homepageDesign, elections],
                schools,
            }))
            vi.mocked(axios.put).mockResolvedValueOnce({
                data: { feature: { ...homepageDesign, mode: 'off', effective_mode: 'off', revision: 3 } },
            })

            renderPage()

            await screen.findByRole('heading', { name: 'Homepage-Design' })
            const list = screen.getByRole('list', { name: 'Funktionsliste' })
            const items = within(list).getAllByRole('listitem')
            expect(items).toHaveLength(3)
            items.forEach((item) => {
                const buttons = within(item).getAllByRole('button')
                expect(buttons).toHaveLength(1)
                expect(buttons[0]).toBeEnabled()
                expect(item.textContent).not.toContain('Gespeichert:')
                expect(item.textContent).not.toContain('Bisherige Freigabe')
            })

            // Neutraler Initialeintrag: erster in der alphabetisch sortierten Liste, kein elections-Fallback
            expect(within(list).getAllByRole('button').map((button) =>
                button.querySelector('.feature-list-item__label')?.textContent?.trim())).toEqual([
                'Homepage-Design',
                'Klassensprecherwahl',
                'Öffentliches Lizenzmodul',
            ])
            expect(screen.getByRole('heading', { name: 'Homepage-Design' })).toBeInTheDocument()
            expect(within(list).getAllByRole('button')[0]).toHaveAttribute('aria-pressed', 'true')
            expect(screen.getByTestId('saved-status-chip').textContent?.trim()).toBe('Für alle Berechtigten')
            expect(screen.getByTestId('public-design-explanation').textContent).toContain('bisherige Design')
            expect(screen.queryByTestId('public-access-explanation')).not.toBeInTheDocument()

            // Kein Scrollen/Fokussieren beim automatischen Laden
            expect(scrollIntoViewMock).not.toHaveBeenCalled()
            expect(document.activeElement).not.toBe(screen.getByTestId('feature-work-card'))

            await fireEvent.click(within(list).getByRole('button', { name: /Öffentliches Lizenzmodul/ }))
            await screen.findByRole('heading', { name: 'Öffentliches Lizenzmodul' })
            expect(screen.getByTestId('public-access-explanation').textContent).toMatch(/Aus.*sperrt auch die öffentlichen Zugänge/)
            expect(screen.getByTestId('public-access-explanation').textContent).toMatch(/Pilot.*ausgewählten Konten anmelden/)
            expect(screen.queryByTestId('public-design-explanation')).not.toBeInTheDocument()
            await waitFor(() => expect(document.activeElement).toBe(screen.getByTestId('feature-work-card')))
            await waitFor(() => expect(scrollIntoViewMock).toHaveBeenCalledTimes(1))
            scrollIntoViewMock.mockClear()

            // Expliziter Wechsel zurück auf Homepage-Design mit eigenem Scope-Hinweis
            await fireEvent.click(within(list).getByRole('button', { name: /Homepage-Design/ }))
            expect(await screen.findByRole('heading', { name: 'Homepage-Design' })).toBeInTheDocument()
            expect(screen.getByTestId('public-design-explanation').textContent).toContain('bisherige Design')
            expect(screen.getByTestId('public-design-explanation').textContent).toContain('nicht gesperrt')
            expect(screen.getByTestId('public-design-explanation').textContent).toContain('angemeldete Pilotkonten')
            expect(screen.queryByTestId('public-access-explanation')).not.toBeInTheDocument()
            expect(screen.getByTestId('saved-status-chip').textContent?.trim()).toBe('Für alle Berechtigten')
            expect(screen.getByRole('radio', { name: 'Aus' })).not.toBeChecked()
            expect(screen.queryByText(/bisherige Einstellung/i)).not.toBeInTheDocument()
            expect(axios.put).not.toHaveBeenCalled()
            await waitFor(() => expect(scrollIntoViewMock).toHaveBeenCalledWith({ block: 'start', behavior: 'auto' }))
            expect(document.activeElement).toBe(screen.getByTestId('feature-work-card'))

            // PUT geht ausschließlich auf die gewählte Funktion mit deren Revision
            await fireEvent.click(screen.getByRole('radio', { name: 'Aus' }))
            await fireEvent.click(screen.getByRole('button', { name: 'Freigabe speichern' }))

            await waitFor(() => expect(axios.put).toHaveBeenCalledTimes(1))
            expect(axios.put).toHaveBeenCalledWith('/api/admin/feature-rollouts/homepage_design', {
                mode: 'off',
                revision: 2,
                pilot_user_ids: [],
            }, expect.any(Object))
            expect(await screen.findByText('Freigabe gespeichert.')).toBeInTheDocument()
        } finally {
            if (originalScrollIntoView) {
                HTMLElement.prototype.scrollIntoView = originalScrollIntoView
            } else {
                delete (HTMLElement.prototype as { scrollIntoView?: unknown }).scrollIntoView
            }
        }
    })

    it('sperrt Funktionswechsel während des Speicherns und sendet den Funktionsschlüssel in der Pilotsuche', async () => {
        const first = makeFeature({
            key: 'public_alpha',
            label: 'Alpha Funktion',
            scope: 'public_access',
            mode: 'off',
            revision: 5,
        })
        const second = makeFeature({ key: 'elections', label: 'Klassensprecherwahl', mode: 'off', revision: 9 })
        vi.mocked(axios.get).mockImplementation((url: string) => {
            if (String(url).includes('/pilot-users')) {
                return Promise.resolve({ data: { users: [anna] } })
            }
            return Promise.resolve({ data: { features: [first, second], schools } })
        })
        const pendingSave = deferred<{ data: { feature: FeatureState } }>()
        vi.mocked(axios.put).mockImplementationOnce(() => pendingSave.promise)

        renderPage()
        await screen.findByRole('heading', { name: 'Alpha Funktion' })

        await fireEvent.click(screen.getByRole('radio', { name: 'Pilot für ausgewählte Konten' }))
        await fireEvent.update(screen.getByLabelText('Konten suchen'), 'ann')
        await screen.findByRole('button', { name: 'Anna Beispiel vormerken' })
        await fireEvent.click(screen.getByRole('button', { name: 'Anna Beispiel vormerken' }))

        const searchUrls = vi.mocked(axios.get).mock.calls
            .map(([url]) => String(url))
            .filter((url) => url.includes('/pilot-users'))
        expect(searchUrls.length).toBeGreaterThan(0)
        for (const url of searchUrls) {
            expect(new URL(url, 'https://example.test').searchParams.get('feature')).toBe('public_alpha')
        }

        await fireEvent.click(screen.getByRole('button', { name: 'Freigabe speichern' }))
        await waitFor(() => expect(axios.put).toHaveBeenCalledTimes(1))
        const electionsButton = screen.getByRole('button', { name: /Klassensprecherwahl/ })
        expect(electionsButton).toBeDisabled()
        await fireEvent.click(electionsButton)
        expect(screen.getByRole('heading', { name: 'Alpha Funktion' })).toBeInTheDocument()

        pendingSave.resolve({
            data: { feature: { ...first, mode: 'pilot', effective_mode: 'pilot', revision: 6, pilots: [anna] } },
        })
        await screen.findByText('Freigabe gespeichert.')
        await waitFor(() => expect(electionsButton).toBeEnabled())
        expect(screen.getByRole('heading', { name: 'Alpha Funktion' })).toBeInTheDocument()
        expect(axios.put).toHaveBeenCalledTimes(1)
        expect(axios.put).toHaveBeenCalledWith('/api/admin/feature-rollouts/public_alpha', {
            mode: 'pilot',
            revision: 5,
            pilot_user_ids: [11],
        }, expect.any(Object))
    })

    it('sortiert unsortierte Funktionen alphabetisch mit deutschem Collator und deutscher Umlautreihenfolge', async () => {
        const unsorted = [
            ['z', 'Zebra'],
            ['oe', 'Öffentliches Modul'],
            ['ae', 'Äpfel'],
            ['b', 'Banane'],
            ['a', 'Apfel'],
            ['n', 'Natur'],
        ] as const
        vi.mocked(axios.get).mockImplementation(mockIndexSequence({
            features: unsorted.map(([key, label]) => makeFeature({ key, label, mode: 'off' })),
            schools,
        }))

        renderPage()
        await screen.findByRole('heading', { name: 'Apfel' })

        const list = screen.getByRole('list', { name: 'Funktionsliste' })
        const labels = within(list).getAllByRole('button')
            .map((button) => button.querySelector('.feature-list-item__label')?.textContent?.trim())
        expect(labels).toEqual([
            'Apfel',
            'Äpfel',
            'Banane',
            'Natur',
            'Öffentliches Modul',
            'Zebra',
        ])
    })

    it('speichert Verwaltung und öffentliche Zugänge getrennt mit eigenen Rollen, Revisionen und Status', async () => {
        const adminAudience = makeAudience('admin', {
            label: 'Verwaltung',
            mode: 'off',
            effective_mode: 'off',
            revision: 5,
            role_names: null,
        })
        const publicAudience = makeAudience('public', {
            label: 'Schüler & öffentliche Zugänge',
            mode: 'pilot',
            effective_mode: 'pilot',
            revision: 2,
            pilots: [anna],
            role_names: null,
        })
        const initialFeature = makeFeature({
            key: 'students_timetables',
            label: 'SEPP',
            mode: 'all',
            effective_mode: 'all',
            revision: 20,
            role_options: [
                { name: 'admin', label: 'Administrator' },
                { name: 'moderator', label: 'Moderator' },
            ],
            audiences: [publicAudience, adminAudience],
        })
        vi.mocked(axios.get).mockImplementation((url: string) => {
            if (String(url).includes('/pilot-users')) {
                return Promise.resolve({ data: { users: [ben] } })
            }
            return Promise.resolve({ data: { features: [initialFeature], schools } })
        })

        renderPage()
        await screen.findByRole('heading', { name: 'SEPP' })

        const adminSwitch = screen.getByTestId('audience-switch-admin')
        const publicSwitch = screen.getByTestId('audience-switch-public')
        expect(adminSwitch.textContent).toContain('Verwaltung')
        expect(adminSwitch.textContent).toContain('Aus')
        expect(publicSwitch.textContent).toContain('Schüler & öffentliche Zugänge')
        expect(publicSwitch.textContent).toContain('Pilot')
        expect(adminSwitch).toHaveAttribute('aria-pressed', 'true')
        expect(publicSwitch).toHaveAttribute('aria-pressed', 'false')
        expect(screen.queryByRole('checkbox')).not.toBeInTheDocument()

        // role_names: null wählt alle angebotenen Rollen vor, speichert aber erst auf Klick
        await fireEvent.click(screen.getByRole('radio', { name: 'Für alle Berechtigten' }))
        const adminCheckbox = screen.getByRole('checkbox', { name: 'Administrator' })
        const moderatorCheckbox = screen.getByRole('checkbox', { name: 'Moderator' })
        expect(adminCheckbox).toBeChecked()
        expect(moderatorCheckbox).toBeChecked()
        expect(axios.put).not.toHaveBeenCalled()

        await fireEvent.click(adminCheckbox)
        expect(adminCheckbox).not.toBeChecked()
        expect(moderatorCheckbox).toBeChecked()

        const seppListButton = screen.getByRole('button', { name: /SEPP/ })
        expect(seppListButton.textContent).toContain('Verwaltung: Aus')
        expect(seppListButton.textContent).toContain('Schüler/öffentlich: Pilot')

        const afterAdminSave = makeFeature({
            ...initialFeature,
            mode: 'off',
            effective_mode: 'off',
            audiences: [
                publicAudience,
                { ...adminAudience, mode: 'all', effective_mode: 'all', revision: 6, role_names: ['moderator'] },
            ],
        })
        vi.mocked(axios.put).mockResolvedValueOnce({ data: { feature: afterAdminSave } })
        await fireEvent.click(screen.getByRole('button', { name: 'Freigabe speichern' }))

        await waitFor(() => expect(axios.put).toHaveBeenCalledTimes(1))
        expect(axios.put).toHaveBeenNthCalledWith(1, '/api/admin/feature-rollouts/students_timetables', {
            audience: 'admin',
            mode: 'all',
            revision: 5,
            pilot_user_ids: [],
            role_names: ['moderator'],
        }, expect.any(Object))
        expect(await screen.findByText('Freigabe gespeichert.')).toBeInTheDocument()
        await waitFor(() => expect(adminSwitch.textContent).toContain('Für alle Berechtigten'))
        expect(publicSwitch.textContent).toContain('Pilot')
        expect(publicSwitch.textContent).not.toContain('Für alle Berechtigten')
        expect(seppListButton.textContent).toContain('Verwaltung: Für alle Berechtigten')
        expect(seppListButton.textContent).toContain('Schüler/öffentlich: Pilot')
        expect(seppListButton.textContent).not.toContain('Verwaltung: Aus')
        expect(screen.getByRole('checkbox', { name: 'Administrator' })).not.toBeChecked()
        expect(screen.getByRole('checkbox', { name: 'Moderator' })).toBeChecked()

        // Öffentlicher Bereich: kein Rollen-Editor, eigenes Speichern auf Aus
        await fireEvent.click(publicSwitch)
        expect(publicSwitch).toHaveAttribute('aria-pressed', 'true')
        expect(adminSwitch).toHaveAttribute('aria-pressed', 'false')
        expect(screen.getByRole('radio', { name: 'Pilot für ausgewählte Konten' })).toBeChecked()
        expect(screen.queryByTestId('role-panel')).not.toBeInTheDocument()
        expect(screen.queryByRole('checkbox')).not.toBeInTheDocument()

        await fireEvent.update(screen.getByLabelText('Konten suchen'), 'ben')
        await screen.findByRole('button', { name: 'Ben Beispiel vormerken' })
        const searchUrls = vi.mocked(axios.get).mock.calls
            .map(([url]) => String(url))
            .filter((url) => url.includes('/pilot-users'))
        expect(searchUrls.length).toBeGreaterThan(0)
        for (const url of searchUrls) {
            expect(new URL(url, 'https://example.test').searchParams.get('feature')).toBe('students_timetables')
            expect(new URL(url, 'https://example.test').searchParams.get('audience')).toBe('public')
        }

        await fireEvent.click(screen.getByRole('radio', { name: 'Aus' }))
        expect(screen.queryByRole('checkbox')).not.toBeInTheDocument()

        const afterPublicSave = makeFeature({
            ...afterAdminSave,
            mode: 'pilot',
            effective_mode: 'pilot',
            audiences: [
                { ...adminAudience, mode: 'all', effective_mode: 'all', revision: 6, role_names: ['moderator'] },
                { ...publicAudience, mode: 'off', effective_mode: 'off', revision: 3, pilots: [] },
            ],
        })
        vi.mocked(axios.put).mockResolvedValueOnce({ data: { feature: afterPublicSave } })
        await fireEvent.click(screen.getByRole('button', { name: 'Freigabe speichern' }))

        await waitFor(() => expect(axios.put).toHaveBeenCalledTimes(2))
        expect(axios.put).toHaveBeenNthCalledWith(2, '/api/admin/feature-rollouts/students_timetables', {
            audience: 'public',
            mode: 'off',
            revision: 2,
            pilot_user_ids: [],
        }, expect.any(Object))
        await waitFor(() => expect(publicSwitch.textContent).toContain('Aus'))
        expect(adminSwitch.textContent).toContain('Für alle Berechtigten')
        expect(seppListButton.textContent).toContain('Verwaltung: Für alle Berechtigten')
        expect(seppListButton.textContent).toContain('Schüler/öffentlich: Aus')
        expect(screen.getByTestId('saved-status-chip').textContent?.trim()).toBe('Aus')
    })

    it('verhindert Speichern ohne Rolle im Verwaltungskanal bei all/pilot und übernimmt role_names-Auswahl', async () => {
        const feature = makeFeature({
            key: 'students_timetables',
            label: 'SEPP',
            mode: 'off',
            effective_mode: 'off',
            role_options: [
                { name: 'admin', label: 'Administrator' },
                { name: 'moderator', label: 'Moderator' },
            ],
            audiences: [
                makeAudience('admin', { mode: 'all', effective_mode: 'all', role_names: ['admin'] }),
                makeAudience('public', { mode: 'all', effective_mode: 'all' }),
            ],
        })
        vi.mocked(axios.get).mockImplementation(mockIndexSequence({ features: [feature], schools }))

        renderPage()
        await screen.findByRole('heading', { name: 'SEPP' })

        expect(screen.getByRole('radio', { name: 'Für alle Berechtigten' })).toBeChecked()
        expect(screen.getByRole('checkbox', { name: 'Administrator' })).toBeChecked()
        expect(screen.getByRole('checkbox', { name: 'Moderator' })).not.toBeChecked()

        await fireEvent.click(screen.getByRole('checkbox', { name: 'Administrator' }))

        const saveButton = screen.getByRole('button', { name: 'Freigabe speichern' })
        expect(saveButton).toBeDisabled()
        expect(screen.getByText('Mindestens eine Rolle ist erforderlich.')).toBeInTheDocument()
        await fireEvent.click(saveButton)
        expect(axios.put).not.toHaveBeenCalled()

        // Öffentlicher Editor bietet trotz mode=all keine Rollen an
        await fireEvent.click(screen.getByTestId('audience-switch-public'))
        expect(screen.getByRole('radio', { name: 'Für alle Berechtigten' })).toBeChecked()
        expect(screen.queryByRole('checkbox')).not.toBeInTheDocument()
        expect(screen.queryByTestId('role-panel')).not.toBeInTheDocument()
    })

    it('bearbeitet bei Single-Kanal nur den vorhandenen Kanal auch aus Legacy-Modus', async () => {
        const publicAudience = makeAudience('public', {
            label: 'Schüler & öffentliche Zugänge',
            mode: 'legacy',
            effective_mode: 'off',
            status_note: 'Nur Bestandsnutzung.',
            revision: 12,
        })
        const feature = makeFeature({
            key: 'public_tool',
            label: 'Öffentliches Werkzeug',
            mode: 'legacy',
            effective_mode: 'off',
            revision: 99,
            role_options: [],
            audiences: [publicAudience],
        })
        vi.mocked(axios.get).mockImplementation(mockIndexSequence({ features: [feature], schools }))
        vi.mocked(axios.put).mockResolvedValueOnce({
            data: {
                feature: makeFeature({
                    ...feature,
                    audiences: [{ ...publicAudience, mode: 'all', effective_mode: 'all', status_note: null, revision: 13 }],
                }),
            },
        })

        renderPage()
        await screen.findByRole('heading', { name: 'Öffentliches Werkzeug' })

        const switchesGroup = screen.getByRole('group', { name: 'Freigabebereich' })
        const switches = within(switchesGroup).getAllByRole('button')
        expect(switches).toHaveLength(1)
        expect(switches[0].textContent).toContain('Schüler & öffentliche Zugänge')
        expect(switches[0]).toHaveAttribute('aria-pressed', 'true')
        const singleListStatus = screen.getByRole('button', { name: /Öffentliches Werkzeug/ }).querySelector('.feature-list-item__status')
        expect(singleListStatus?.textContent?.trim()).toBe('Aus')
        expect(screen.getByTestId('saved-status-chip').textContent?.trim()).toBe('Aus')
        expect(screen.getByTestId('feature-status-note').textContent).toBe('Nur Bestandsnutzung.')
        expect(screen.getAllByRole('radio')).toHaveLength(4)
        screen.getAllByRole('radio').forEach((radio) => expect(radio).not.toBeChecked())

        await fireEvent.click(screen.getByRole('radio', { name: 'Für alle Berechtigten' }))
        await fireEvent.click(screen.getByRole('button', { name: 'Freigabe speichern' }))

        await waitFor(() => expect(axios.put).toHaveBeenCalledTimes(1))
        expect(axios.put).toHaveBeenCalledWith('/api/admin/feature-rollouts/public_tool', {
            audience: 'public',
            mode: 'all',
            revision: 12,
            pilot_user_ids: [],
        }, expect.any(Object))
        await waitFor(() => expect(switches[0].textContent).toContain('Für alle Berechtigten'))
        expect(screen.getByTestId('saved-status-chip').textContent?.trim()).toBe('Für alle Berechtigten')
    })
})
