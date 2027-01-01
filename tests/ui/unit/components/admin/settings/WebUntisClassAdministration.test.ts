import { fireEvent, render, screen, waitFor } from '@testing-library/vue'
import axios from 'axios'
import { beforeEach, expect, it, vi } from 'vitest'
import WebUntisClassAdministration from '@/pages/admin/settings/components/WebUntisClassAdministration.vue'

vi.mock('axios', () => ({
    default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), isCancel: () => false, isAxiosError: () => false },
}))

const overview = {
    class_name: '3A',
    head_classes: ['3A', '3B'],
    contact_classes: ['3A', '3B'],
    can_import: true,
    can_queue_import: true,
    webuntis_reasons: [{ id: '21', label: 'Krankheit' }],
    schoolyear: {},
    students: [{ id: 1, name: 'Ava Beispiel', contacts: [{ name: 'Testkontakt', role: 'mother', email: 'parent@example.test' }] }],
    current_absences: [
        { id: 1, version: 1, class_name: '3A', student_name: 'Ava Beispiel', absence_date: '2026-12-20', status: 'open', webuntis_open: true, review_status: 'excused' },
        { id: 2, class_name: '3B', student_name: 'Mira Muster', absence_date: '2026-12-21', status: 'open', webuntis_open: null,
            evidence_review: {
                coverage: 'unclear', checked_at: '2027-01-05T11:00:00Z', reason: 'Der Zeitraum fehlt.', evidence: [],
                candidates: [{
                    id: 11, source: 'outlook', sender: 'parent@example.test', subject: 'Möglicher Beleg',
                    text: 'Bitte Anhang beachten.', reason: 'Uhrzeiten fehlen.', date: '2026-12-20T08:30:00Z',
                    attachments_checked: true, attachments: [{ id: 3, name: 'Beleg.pdf', url: '/admin/verwaltung/webuntis/belege/11/anhaenge/3' }],
                }],
            },
        },
    ],
    completed_absences: [
        { id: 1, class_name: '3A', student_name: 'Ava Beispiel', absence_date: '2026-12-20', status: 'open', webuntis_open: true,
            review_status: 'excused', webuntis_status: 'open', webuntis_imported_at: '2027-01-05T11:00:00Z',
            webuntis_parent_notification: { notified: false, at: null } },
        { id: 3, class_name: '3A', student_name: 'Robin Test', absence_date: '2026-12-18', status: 'unexcused', webuntis_open: false, review_status: 'unexcused' },
    ],
    archived_messages: [{ id: 1, class_name: '3A', sender: 'Testkontakt', subject: 'Nachricht über eine Fehlzeit', sent_at: '2026-12-20T08:30:00Z' }],
}

const global = {
    stubs: {
        VCard: { template: '<div><slot /></div>' },
        VBtn: { template: '<button><slot /></button>' },
        VChip: { template: '<span><slot /></span>' },
        VSelect: true,
        VCheckbox: true,
        VTextField: true,
        'v-textarea': true,
        VCardText: true,
        VCardActions: true,
        VSpacer: true,
        VTable: { template: '<table><slot /></table>' },
        VDialog: { template: '<div />' },
    },
}

beforeEach(() => {
    vi.resetAllMocks()
    vi.mocked(axios.get).mockImplementation(async (url: string) => ({
        data: url.endsWith('/abrufstatus') ? { workflow: null } : overview,
    }))
})

it('submits the manual decision with the selected WebUntis category and note', async () => {
    vi.mocked(axios.put).mockResolvedValue({})
    render(WebUntisClassAdministration, {
        global: {
            stubs: {
                ...global.stubs,
                'v-dialog': { props: ['modelValue'], template: '<div v-if="modelValue"><slot /></div>' },
                'v-select': {
                    props: ['label', 'items', 'itemTitle', 'itemValue', 'modelValue'],
                    template: `<label>{{ label }}
                        <select :value="modelValue ?? ''" @change="$emit('update:modelValue', $event.target.value)">
                            <option value=""></option>
                            <option v-for="item in items" :value="item[itemValue || 'value']">{{ item[itemTitle || 'title'] }}</option>
                        </select>
                    </label>`,
                },
                'v-textarea': {
                    props: ['label', 'modelValue'],
                    template: '<label>{{ label }}<textarea :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" /></label>',
                },
            },
        },
    })
    const buttons = await screen.findAllByText('Entscheiden')
    await fireEvent.click(buttons[1])
    await fireEvent.update(screen.getByLabelText('Status'), 'unexcused')
    await fireEvent.update(screen.getByLabelText('WebUntis-Kategorie'), '21')
    await fireEvent.update(screen.getByLabelText('Notiz (optional)'), 'Rücksprache erfolgt')
    await fireEvent.submit(screen.getByText('Speichern').closest('form')!)
    await waitFor(() => expect(axios.put).toHaveBeenCalledWith(
        '/admin/verwaltung/webuntis/fehlzeiten/1',
        expect.objectContaining({ status: 'unexcused', webuntis_reason_id: '21', version: 1, note: 'Rücksprache erfolgt' }),
        expect.any(Object),
    ))
})

it('uses a separate WebUntis update without changing the last download time', async () => {
    vi.mocked(axios.get).mockImplementation(async (url: string) => ({
        data: url.endsWith('/abrufstatus') ? { workflow: null } : { ...overview, last_download_at: '2027-01-05T11:00:00Z' },
    }))
    vi.mocked(axios.post).mockResolvedValue({
        headers: { 'content-type': 'application/json' },
        status: 200,
        data: new ReadableStream({
            start(controller) {
                controller.enqueue(new TextEncoder().encode(JSON.stringify({ confirmed: 1, remaining: 0 })))
                controller.close()
            },
        }),
    })
    render(WebUntisClassAdministration, { global })
    await fireEvent.click(await screen.findByText('Abwesenheiten aktualisieren'))
    await waitFor(() => expect(axios.post).toHaveBeenCalledWith(
        expect.stringContaining('/fehlzeiten/importieren'),
        { class_name: '3A', queued: false, all_classes: true, apply_decisions: true },
        expect.any(Object),
    ))
    expect(await screen.findByText('1 in WebUntis bestätigt. Erledigte Fehlzeiten aktualisiert.')).toBeVisible()
    expect(screen.getByText(/Letzter Download gestartet/)).toHaveTextContent('05.01.2027, 12:00')
})

it('shows the scheduled check date next to the overview counters', async () => {
    vi.mocked(axios.get).mockImplementation(async (url: string) => ({
        data: url.endsWith('/abrufstatus') ? { workflow: null } : {
            ...overview,
            review_date: '2026-12-19T23:00:00Z',
        },
    }))
    render(WebUntisClassAdministration, { global })
    const tile = screen.getByText('Prüfdatum').parentElement!
    await waitFor(() => expect(tile).toHaveTextContent('20.12.2026, 00:00'))
    expect(tile).toHaveTextContent('Nachrichten und E-Mails ab diesem Zeitpunkt prüfen')
})

it('shows open absences with possible evidence below the dashboard counters', async () => {
    const { rerender } = render(WebUntisClassAdministration, { props: { section: 'overview', canShowEmails: true, emailCount: 12 }, global })
    await screen.findByText('2')
    expect(screen.getByText('12')).toBeVisible()
    expect(screen.getByText('Mira Muster')).toBeVisible()
    expect(screen.getByText('Unklar')).toBeVisible()
    expect(screen.getByText('Entschuldigt')).toBeVisible()
    expect(screen.getAllByText('Entscheiden')).toHaveLength(2)
    expect(screen.getByRole('link', { name: 'Beleg.pdf' })).toBeVisible()
    expect(screen.queryByText('Nachricht über eine Fehlzeit')).toBeNull()
    expect(screen.queryByRole('region', { name: 'Elternkontakte aus Import 116' })).toBeNull()

    await rerender({ section: 'contacts' })
    expect(screen.getByText('parent@example.test')).toBeVisible()
    expect(screen.queryByText('Mira Muster')).toBeNull()

    await rerender({ section: 'absences' })
    expect(screen.queryByText('Mira Muster')).toBeNull()
    expect(screen.getByText('Ava Beispiel')).toBeVisible()
    expect(screen.getByText('Robin Test')).toBeVisible()
    const exampleRow = screen.getByText('Ava Beispiel').closest('tr')!
    expect(exampleRow).toHaveTextContent('Offen')
    expect(exampleRow).toHaveTextContent('05.01.2027, 12:00')
    expect(exampleRow).toHaveTextContent('Nein')
    const notificationColumn = (screen.getByText('Eltern informiert') as HTMLTableCellElement).cellIndex
    const rowWithoutNotification = screen.getByText('Robin Test').closest('tr')!
    expect(rowWithoutNotification.cells[notificationColumn]).toHaveTextContent(/^-$/)
    expect(screen.queryByText('Nachricht über eine Fehlzeit')).toBeNull()

    await rerender({ section: 'messages' })
    expect(screen.getByText('Nachricht über eine Fehlzeit')).toBeVisible()
    expect(screen.queryByText('parent@example.test')).toBeNull()
})

it('requests the complete refresh and shows the action currently running', async () => {
    let active = false
    vi.mocked(axios.get).mockImplementation(async (url: string) => ({
        data: url.endsWith('/abrufstatus') ? { workflow: active ? {
            stage: 'webuntis', active_class: '3B', action: 'download', completed: ['WebUntis-Zugang geprüft.'],
            steps: [{ class_name: '3B', action: 'prepare' }, { class_name: '3B', action: 'report' }],
        } : null } : overview,
    }))
    vi.mocked(axios.post).mockImplementation(async () => {
        active = true
        return {
            status: 200, headers: { 'content-type': 'application/json' },
            data: new Response(JSON.stringify({ workflow: { stage: 'queued', completed: [] } })).body,
        }
    })
    render(WebUntisClassAdministration, { props: { section: 'overview' }, global })
    await screen.findByText('2')
    await fireEvent.click(screen.getByText('Neues herunterladen'))
    await waitFor(() => expect(axios.post).toHaveBeenCalledWith(
        expect.stringContaining('/fehlzeiten/importieren'),
        expect.objectContaining({ class_name: '3A', queued: true, all_classes: true, download_started: true }),
        expect.anything(),
    ))
    expect(await screen.findByText(/Klasse 3B.*wird heruntergeladen/)).toBeVisible()
    expect(screen.queryByText('WebUntis-Zugang geprüft.')).not.toBeInTheDocument()
    expect(screen.queryByText(/Fehlzeitenbericht vorbereitet/)).not.toBeInTheDocument()
})
