import { webcrypto } from 'node:crypto'
import { afterEach, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import NetworkTestTextPrompt from '@/pages/admin/teachingTools/NetworkTestTextPrompt.vue'

const route = '/api/admin/teaching-tools/tests/networks/exams/21'
const rule = 'equal_partial_half_v1'
const areas = [
    { section: 'device', criterion: 'Fragen zu Geräten', question_count: 3, maximum_minor: 300, full_minor: 100, partial_minor: 50 },
    { section: 'additional', criterion: 'Weitere Fragen', question_count: 2, maximum_minor: 200, full_minor: 100, partial_minor: 50 },
]
const exercise = { title: 'Fiktiver Netzwerktest', checkpoint: 'network-test:21:31:41' }
const context = {
    test_id: 21, work_id: 31, course_id: 41, exercise_id: exercise.checkpoint, exercise, maximum_minor: 3500,
    practical_maximum: 30, target: { id: 'id:fictional', path: '/Prüfungen/Fiktiv' }, artifact_folders_ready: true,
    rubric: [{ criterion: 'Praxis', maximum_minor: 3000 }, ...areas.map(({ criterion, maximum_minor }) => ({ criterion, maximum_minor }))],
    people: [
        { participant_id: 'p1', person: 'Person 1', source_key: 'fictional-key-1', practical: {}, submission_state: 'received',
            submission_note: 'Mit Fristablauf abgeschlossen', scoreable_criteria: ['Fragen zu Geräten', 'Weitere Fragen'],
            areas: [
                { bereich: 'Fragen zu Geräten', aufgaben: [
                    { nummer_im_bereich: 1, frage: 'Was ist die Aufgabe des Switchs?', antwort: 'Verbindet Geräte im LAN.' },
                    { nummer_im_bereich: 2, frage: 'Was ist die Aufgabe eines Routers?', antwort: 'Verbindet Netze.' },
                    { nummer_im_bereich: 3, frage: 'Was ist die Aufgabe eines Servers?', antwort: null },
                ] },
                { bereich: 'Weitere Fragen', aufgaben: [
                    { nummer_im_bereich: 1, frage: 'Was bedeutet LAN?', antwort: 'Local Area Network.' },
                    { nummer_im_bereich: 2, frage: 'Welches Gerät leitet Daten zwischen Netzen weiter?', antwort: 'Router.' },
                ] },
            ] },
        { participant_id: 'p2', person: 'Person 2', source_key: 'fictional-key-2', practical: null,
            submission_state: 'not_received', submission_note: 'Keine Abgabe', scoreable_criteria: [], areas: [] },
    ],
}
const required = { status: 'confirmation_required', rule, areas, confirmation_token: 'fictitious-confirmation' }
const confirmed = { status: 'confirmed', rule, areas }

afterEach(() => vi.unstubAllGlobals())

function render(scoring: object) {
    let active = scoring
    const axios = {
        get: vi.fn(async () => ({ data: { ...context, question_scoring: active } })),
        put: vi.fn(async () => { active = confirmed }),
    }
    const writeText = vi.fn().mockResolvedValue(undefined)
    vi.stubGlobal('axios', axios)
    vi.stubGlobal('navigator', { clipboard: { writeText } })
    vi.stubGlobal('crypto', webcrypto)
    vi.stubGlobal('ClipboardItem', undefined)
    const wrapper = mount(NetworkTestTextPrompt, { props: { testId: 21 }, global: { stubs: {
        'v-btn': { props: ['disabled'], template: '<button :disabled="disabled"><slot /></button>' },
        'v-dialog': { props: ['modelValue'], template: '<section v-if="modelValue" role="dialog"><slot /></section>' },
        NetworkTestPracticalAssessment: { emits: ['score-ready'], template: '<span />',
            mounted() { this.$emit('score-ready', 30, ['Praxisnachweis']) } },
    } } })
    const action = (label: string) => wrapper.findAll('button').find(button => button.text() === label)!
    return { wrapper, axios, writeText, action }
}

function parsePrompt(text: string) {
    return JSON.parse(text.split('Bewertungsdaten (JSON)\n')[1])
}

it('confirms the exact test rule once and then copies directly on the next click', async () => {
    const { wrapper, axios, writeText, action } = render(required)
    try {
        await action('Bewertungskontext kopieren').trigger('click')
        await flushPromises()
        expect(wrapper.get('[role="dialog"]').text()).toContain('Fiktiver Netzwerktest')
            .toContain('3 Fragen, je 1 Punkt, 0,5 Punkte').toContain('2 Fragen, je 1 Punkt, 0,5 Punkte')
        expect(writeText).not.toHaveBeenCalled()
        expect(axios.put).not.toHaveBeenCalled()

        await action('Bestätigen und kopieren').trigger('click')
        await vi.waitFor(() => expect(writeText).toHaveBeenCalledOnce())
        expect(axios.put).toHaveBeenCalledExactlyOnceWith(route + '/question-scoring',
            { rule, confirmation_token: 'fictitious-confirmation' }, expect.objectContaining({ signal: expect.any(AbortSignal) }))
        expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
        const text = writeText.mock.calls[0][0]
        expect(text).toContain('auch wenn sie mit Fristablauf abgeschlossen wurden').toContain('0 für falsch oder tatsächlich unbeantwortet')
            .toContain('Einzelbeurteilungen und Gesamtübersicht ohne eigene Rubrik „Rückmeldung“, ohne persönliche Ansprache')
            .toContain('ohne Verbesserungs- oder Lernempfehlungen').toContain('knappe sachliche Begründung je Frage oder Kriterium')
            .toContain('Die Pflichtfelder evaluation_note und comment enthalten kurze sachliche Angaben')
            .toContain('„Der Switch erstellt das Netzwerk.“ ist teilweise richtig und erhält bei 1 Punkt Maximum 0,5 Punkte')
            .toContain('Fragenbereiche belegte Werte').not.toContain('fictitious-confirmation').not.toContain('fictional-key')
        const exported = parsePrompt(text)
        expect(exported.fragen_punkteschluessel).toEqual({ rule, areas })
        expect(exported.schulaufgabe.dropbox_folder).toEqual(context.target)
        expect(exported.paketkopf).toMatchObject({ maximum_minor: 3500, rubric: context.rubric })
        expect(exported.paketkopf).not.toHaveProperty('fragen_punkteschluessel')
        expect(exported.personen).toMatchObject([
            { practice_minor: 3000, practice_criteria: ['Praxisnachweis'], source_fingerprint: expect.stringMatching(/^[a-f0-9]{64}$/),
                submission_note: 'Mit Fristablauf abgeschlossen' },
            { practice_minor: null, submission_state: 'not_received', scoreable_criteria: [] },
        ])

        await action('Bewertungskontext kopieren').trigger('click')
        await vi.waitFor(() => expect(writeText).toHaveBeenCalledTimes(2))
        expect(axios.put).toHaveBeenCalledOnce()
        expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
    } finally { wrapper.unmount() }
})

it('cancels the proposal without saving or copying', async () => {
    const { wrapper, axios, writeText, action } = render(required)
    try {
        await action('Bewertungskontext kopieren').trigger('click')
        await flushPromises()
        await action('Abbrechen').trigger('click')
        expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
        expect(axios.put).not.toHaveBeenCalled()
        expect(writeText).not.toHaveBeenCalled()
    } finally { wrapper.unmount() }
})

it('keeps question totals open if the split is unavailable and does not ask for confirmation', async () => {
    const reason = 'Eine exakte Punkteteilung ist nicht möglich.'
    const { wrapper, axios, writeText, action } = render({ status: 'unavailable', reason })
    try {
        await action('Bewertungskontext kopieren').trigger('click')
        await vi.waitFor(() => expect(writeText).toHaveBeenCalledOnce())
        expect(writeText.mock.calls[0][0]).toContain('Ohne bestätigten Fragen-Punkteschlüssel bleiben numerische Fragen-')
            .toContain('ohne Verbesserungs- oder Lernempfehlungen').not.toContain('Teilpunkte-Beispiel')
        expect(parsePrompt(writeText.mock.calls[0][0])).toMatchObject({
            fragen_punkteschluessel: null, hinweis_fragenpunkte: reason,
        })
        expect(wrapper.get('[role="status"]').text()).toContain('Fragenpunkte bleiben offen. ' + reason)
        expect(axios.put).not.toHaveBeenCalled()
        expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
    } finally { wrapper.unmount() }
})
