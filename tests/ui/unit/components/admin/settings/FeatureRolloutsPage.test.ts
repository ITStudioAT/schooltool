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
type FeatureState = {
    key: string,
    label: string,
    mode: 'legacy' | 'off' | 'pilot' | 'all',
    revision: number,
    pilots: PilotUser[],
}

const schools = [
    { id: 1, label: 'Schule A' },
    { id: 2, label: 'Schule B' },
]

const anna = { id: 11, label: 'Anna Beispiel', school_id: 1, school_label: 'Schule A' }
const ben = { id: 12, label: 'Ben Beispiel', school_id: 1, school_label: 'Schule A' }
const clara = { id: 21, label: 'Clara Beispiel', school_id: 2, school_label: 'Schule B' }

function makeFeature(overrides: Partial<FeatureState> = {}): FeatureState {
    return {
        key: 'elections',
        label: 'Klassensprecherwahl',
        mode: 'legacy',
        revision: 1,
        pilots: [],
        ...overrides,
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

const globalStubs = {
    'v-container': { template: '<div><slot /></div>' },
    'v-sheet': { template: '<div><slot /></div>' },
    'v-btn': VBtnStub,
    'v-radio-group': VRadioGroupStub,
    'v-radio': VRadioStub,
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
    it('zeigt Legacy-Status ohne Legacy-Radio und speichert einen Entwurf erst auf ausdrücklichen Klick', async () => {
        vi.mocked(axios.get).mockImplementation(mockIndexSequence({
            features: [makeFeature({ mode: 'legacy', revision: 3 })],
            schools,
        }))

        renderPage()

        expect(await screen.findByRole('heading', { name: 'Klassensprecherwahl' })).toBeInTheDocument()
        expect(screen.getByText('Diese Freigabe ergänzt Rollen und Lizenzen. Sie ersetzt sie nicht.')).toBeInTheDocument()
        expect(screen.getByTestId('saved-status-chip').textContent).toContain('Bisherige Freigabe')
        expect(screen.getByText(/bisherige Einstellung bis zum ersten Speichern wirksam/i)).toBeInTheDocument()

        expect(screen.getByRole('radio', { name: 'Aus' })).toBeInTheDocument()
        expect(screen.getByRole('radio', { name: 'Pilot für ausgewählte Konten' })).toBeInTheDocument()
        expect(screen.getByRole('radio', { name: 'Für alle Berechtigten' })).toBeInTheDocument()
        expect(screen.queryByRole('radio', { name: /Bisherige Freigabe/ })).not.toBeInTheDocument()

        const saveButton = screen.getByRole('button', { name: 'Freigabe speichern' })
        expect(saveButton).toBeDisabled()

        await fireEvent.click(screen.getByRole('radio', { name: 'Für alle Berechtigten' }))

        const allInfo = screen.getByTestId('all-mode-explanation')
        expect(allInfo.textContent).toMatch(/passender Rolle\s+und, falls erforderlich, gültiger Lizenz/)
        expect(allInfo.textContent).toContain('Vorhandene Wahldaten bleiben erhalten.')
        expect(axios.put).not.toHaveBeenCalled()
        expect(saveButton).toBeEnabled()

        const updated = makeFeature({ mode: 'all', revision: 4 })
        vi.mocked(axios.put).mockResolvedValueOnce({ data: { feature: updated } })
        await fireEvent.click(saveButton)

        await waitFor(() => expect(axios.put).toHaveBeenCalledTimes(1))
        expect(axios.put).toHaveBeenCalledWith('/api/admin/feature-rollouts/elections', {
            mode: 'all',
            revision: 3,
            pilot_user_ids: [],
        }, expect.any(Object))
        expect(await screen.findByText('Freigabe gespeichert.')).toBeInTheDocument()
        await waitFor(() => expect(screen.getByTestId('saved-status-chip').textContent).toContain('Für alle Berechtigten'))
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

        await waitFor(() => expect(screen.getByTestId('saved-status-chip').textContent).toContain('Pilot für ausgewählte Konten'))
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
        expect(screen.getByTestId('saved-status-chip').textContent).toContain('Pilot für ausgewählte Konten')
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
})
