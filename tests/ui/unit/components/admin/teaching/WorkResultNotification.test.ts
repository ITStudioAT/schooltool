import { afterEach, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import WorkResultNotification from '@/pages/admin/teaching/overview/components/WorkResultNotification.vue'

const work = { id: 86, teaching_course_id: 16, title: 'Wordtest – Fiktiv' }
const draftId = 'af6798c8-d756-4b25-9aaa-3bc897005619'
const rows = [
    { student_id: 1, first_name: 'Anna', last_name: 'Zeller', email: 'anna@example.test', eligible: true, status: 'Ergebnis verfügbar' },
    { student_id: 2, first_name: 'Emil', last_name: 'Alpha', email: 'emil@example.test', eligible: false, status: 'Bewertung noch offen' },
    { student_id: 3, first_name: 'Maria', last_name: 'Berger', email: 'maria@example.test', eligible: true, status: 'Ergebnis verfügbar' },
]
const messages = [rows[2], rows[0]].map(row => ({
    student_id: row.student_id, name: `${row.first_name} ${row.last_name}`, email: row.email, subject: 'Ergebnisse zum Wordtest',
    text: `Sehr geehrte Frau ${row.last_name},\n\nAnhänge: keine`, html: `<p>Sehr geehrte Frau ${row.last_name},</p><p>Anhänge: keine</p>`,
}))
const data = {
    work_id: work.id, course_id: work.teaching_course_id, transport: 'postmark', subject: messages[0].subject, body: 'Ihre Ergebnisse sind verfügbar.',
    sender: 'schule@example.test', sender_name: 'Schooltool', reply_to: 'lehrer@example.test', rows, student_ids: [1, 3],
    messages, draft_id: null, preview_hash: 'a'.repeat(64), deliveries: [],
}
const mountDialog = (currentWork = work) => mount(WorkResultNotification, { props: { work: currentWork, date: '2026-11-20', modelValue: true }, global: { stubs: {
    'v-btn': { props: ['disabled'], template: '<button :disabled="disabled"><slot /></button>' },
    'v-dialog': { props: { modelValue: Boolean, persistent: Boolean }, template: '<section v-if="modelValue" role="dialog" :data-persistent="persistent"><slot /></section>' },
    'v-text-field': { props: ['modelValue', 'label'], emits: ['update:modelValue'], template: '<input :aria-label="label" :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />' },
    'v-textarea': { props: ['modelValue', 'label'], emits: ['update:modelValue'], template: '<textarea :aria-label="label" :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />' },
    'v-select': { props: ['modelValue', 'label', 'items'], emits: ['update:modelValue'], template: '<select :aria-label="label" @change="$emit(\'update:modelValue\', Number($event.target.value))"><option v-for="item in items" :key="item.value" :value="item.value">{{ item.title }}</option></select>' },
} } })
const button = (wrapper: ReturnType<typeof mountDialog>, label: string) => wrapper.findAll('button').find(item => item.text() === label)
const response = (data: object, evidence: object[] = []) => ({ data: { data, work: { result_mail_deliveries: evidence } } })

afterEach(() => vi.unstubAllGlobals())

it('shows verified Vienna timestamps and keeps earlier network delivery evidence separate from the current status', async () => {
    const studentRows = [
        { ...rows[0], eligible: false, delivery: { state: 'accepted', postmark_status: 'delivered',
            accepted_at: '2026-11-20T08:55:00Z', postmark_event_at: '2026-11-20T09:00:00Z' } },
        { ...rows[1], eligible: false, delivery: { state: 'queued', updated_at: '2026-11-20T09:15:00Z' } },
        { ...rows[2], eligible: false, delivery: { state: 'accepted', postmark_status: 'bounced', postmark_event_at: '2026-11-20T09:25:00Z' },
            previous_delivery: { state: 'accepted', postmark_status: 'delivered', postmark_event_at: '2026-11-19T07:30:00Z' } },
    ]
    const get = vi.fn().mockResolvedValue(response({ ...data, rows: studentRows, student_ids: [], preview_hash: null, messages: [] }))
    const post = vi.fn().mockResolvedValue(response({ ...data, student_ids: [], messages: [] }))
    vi.stubGlobal('axios', { get, post })
    const network = { ...work, network_test: { id: 8 } }
    const wrapper = mountDialog(network)
    const rowFor = (name: string) => wrapper.get('[aria-label="Empfänger der Ergebnisbenachrichtigung"]')
        .findAll('tbody tr').find(row => row.text().includes(name))!
    try {
        await flushPromises()
        expect(rowFor('Zeller').text()).toContain('Vom Empfängerserver angenommen')
        expect(rowFor('Zeller').text()).toContain('20.11.2026 um 10:00 Uhr')
        expect(rowFor('Zeller').get('input').attributes('disabled')).toBeDefined()
        expect(rowFor('Alpha').text()).toContain('Für den Versand vorgemerkt')
        expect(rowFor('Alpha').text()).toContain('20.11.2026 um 10:15 Uhr')
        expect(rowFor('Berger').text()).toContain('Unzustellbar')
        expect(rowFor('Berger').text()).toContain('20.11.2026 um 10:25 Uhr')
        expect(rowFor('Berger').text()).toContain('Vorheriger Bewertungsstand')
        expect(rowFor('Berger').text()).toContain('19.11.2026 um 08:30 Uhr')
        expect(button(wrapper, 'Benachrichtigung versenden')).toBeUndefined()
        expect(post).not.toHaveBeenCalled()
        await button(wrapper, 'Versandstatus prüfen')?.trigger('click')
        await flushPromises()
        expect(post).toHaveBeenCalledExactlyOnceWith(expect.stringContaining('/result-notifications/delivery-status'),
            { date: '2026-11-20' })
        expect(get).toHaveBeenCalledTimes(2)
    } finally { wrapper.unmount() }
})

it('shows the confirmed Mailpit time and offers a read-only refresh for network results', async () => {
    const get = vi.fn().mockResolvedValue(response({ ...data, transport: 'mailpit', student_ids: [], messages: [], rows: [
        { ...rows[0], eligible: false, result_label: '0', delivery: { state: 'accepted', accepted_at: '2026-11-20T08:45:00Z' } },
    ] }))
    const post = vi.fn()
    vi.stubGlobal('axios', { get, post })
    const network = { ...work, network_test: { id: 8 } }
    const wrapper = mountDialog(network)
    try {
        await flushPromises()
        const table = wrapper.get('[aria-label="Empfänger der Ergebnisbenachrichtigung"]')
        expect(table.text()).toContain('In Mailpit bestätigt')
        expect(table.get('tbody td .font-weight-bold').text()).toBe('0')
        expect(table.text()).toContain('20.11.2026 um 09:45 Uhr')
        await button(wrapper, 'Stand aktualisieren')?.trigger('click')
        await flushPromises()
        expect(get).toHaveBeenCalledTimes(2)
        expect(post).not.toHaveBeenCalled()
    } finally { wrapper.unmount() }
})

it('opens read-only, renders the full message and lets the teacher select a different personalized example', async () => {
    const get = vi.fn().mockResolvedValue(response(data))
    const post = vi.fn()
    vi.stubGlobal('axios', { get, post })
    const wrapper = mountDialog()
    try {
        await flushPromises()
        expect(get).toHaveBeenCalledWith(expect.stringContaining('/result-notifications/draft'), { params: { date: '2026-11-20', review: 1 } })
        expect(post).not.toHaveBeenCalled()
        expect(wrapper.text()).not.toMatch(/vorbereiten|Klartext anzeigen/)
        expect(button(wrapper, 'Benachrichtigung versenden')?.attributes('disabled')).toBeUndefined()
        const mail = wrapper.get('[aria-label="Persönliche Nachricht"]')
        expect(mail.text()).toContain('Maria Berger <maria@example.test>')
        expect(mail.text()).toContain('lehrer@example.test')
        const iframe = mail.get('iframe')
        expect(iframe.attributes('sandbox')).toBe('')
        expect(iframe.attributes('srcdoc')).toBe(messages[0].html)
        await wrapper.get('[aria-label="Persönliche Vorschau"]').setValue('1')
        expect(iframe.attributes('srcdoc')).toBe(messages[1].html)
        const recipients = wrapper.get('[aria-label="Empfänger der Ergebnisbenachrichtigung"]').findAll('tbody tr')
        expect(recipients[0].text()).toContain('Alpha, Emil')
        expect(recipients[0].get('input').attributes('disabled')).toBeDefined()
        expect(wrapper.text()).not.toContain('Office-Auftrag')
    } finally { wrapper.unmount() }
})

it('refreshes the draft, cancels without sending, and confirms the visible scope once', async () => {
    const next = { ...data, preview_hash: 'b'.repeat(64), subject: 'Neuer Betreff', student_ids: [1],
        messages: [{ ...messages[1], subject: 'Neuer Betreff', html: '<p>Neue gerenderte Fassung</p>' }] }
    const evidence = [{ student_id: 1, origin: 'schooltool_postmark' }]
    const sent = { ...next, draft_id: draftId, preview_hash: null, rows: rows.map(row => ({ ...row, eligible: false })),
        deliveries: [{ student_id: 1, state: 'accepted' }] }
    const get = vi.fn().mockResolvedValue(response(data))
    const post = vi.fn().mockResolvedValueOnce(response(next)).mockResolvedValueOnce(response(sent, evidence))
    vi.stubGlobal('axios', { get, post })
    const wrapper = mountDialog()
    try {
        await flushPromises()
        await wrapper.get('[aria-label="Betreff"]').setValue('Neuer Betreff')
        await wrapper.get('[aria-label="Berger, Maria informieren"]').setValue(false)
        expect((button(wrapper, 'Benachrichtigung versenden')!.element as HTMLButtonElement).disabled).toBe(true)
        expect(wrapper.find('iframe').exists()).toBe(false)
        await vi.waitFor(() => expect(wrapper.get('iframe').attributes('srcdoc')).toBe(next.messages[0].html))
        expect(post.mock.calls[0][0]).toContain('/result-notifications/preview')
        expect(post.mock.calls[0][1]).toMatchObject({ subject: 'Neuer Betreff', student_ids: [1] })
        await button(wrapper, 'Benachrichtigung versenden')!.trigger('click')
        const confirmation = wrapper.get('[aria-label="Versand bestätigen"]')
        expect(confirmation.attributes('data-persistent')).toBe('true')
        expect(confirmation.text()).toContain('Anna Zeller <anna@example.test>')
        expect(confirmation.text()).not.toContain('Maria Berger')
        await button(wrapper, 'Abbrechen')!.trigger('click')
        expect(wrapper.find('[aria-label="Versand bestätigen"]').exists()).toBe(false)
        expect(post).toHaveBeenCalledTimes(1)
        await button(wrapper, 'Benachrichtigung versenden')!.trigger('click')
        const send = button(wrapper, 'Versenden')!
        await Promise.all([send.trigger('click'), send.trigger('click')]); await flushPromises()
        expect(post).toHaveBeenCalledTimes(2)
        expect(post.mock.calls[1][0]).toContain('/result-notifications/confirm')
        expect(post.mock.calls[1][1]).toEqual({ previous_id: null, preview_hash: next.preview_hash, student_ids: [1],
            subject: next.subject, body: next.body, date: '2026-11-20' })
        expect(wrapper.text()).toContain('1 von 1 Nachrichten von Postmark angenommen')
        expect(button(wrapper, 'Benachrichtigung versenden')).toBeUndefined()
        expect(wrapper.emitted('saved')).toEqual([[{ ...work, result_mail_deliveries: evidence }]])
    } finally { wrapper.unmount() }
})

it('restores the saved draft and distinguishes an unresolved response from acceptance', async () => {
    const saved = { ...data, draft_id: draftId }
    const unknown = { ...saved, transport: 'mailpit', preview_hash: null, deliveries: [{ student_id: 1, state: 'uncertain' }] }
    const get = vi.fn().mockResolvedValueOnce(response(saved)).mockResolvedValueOnce(response(unknown))
    const post = vi.fn().mockResolvedValue(response({ ...unknown, deliveries: [{ student_id: 1, state: 'accepted' }] }))
    vi.stubGlobal('axios', { get, post })
    const wrapper = mountDialog()
    try {
        await flushPromises()
        expect(button(wrapper, 'Benachrichtigung versenden')).toBeDefined()
        expect(wrapper.get('iframe').attributes('srcdoc')).toBe(messages[0].html)
        await wrapper.setProps({ modelValue: false })
        await wrapper.setProps({ modelValue: true }); await flushPromises()
        expect(wrapper.text()).toContain('Lokaler Versand über Mailpit')
        expect(wrapper.text()).toContain('Versandstatus ungeklärt')
        expect(button(wrapper, 'Benachrichtigung versenden')).toBeUndefined()
        expect(button(wrapper, 'Erneut vorbereiten')).toBeUndefined()
        expect(post).not.toHaveBeenCalled()
        await button(wrapper, 'Versandbeleg prüfen')!.trigger('click'); await flushPromises()
        expect(post.mock.calls[0][0]).toContain('/result-notifications/reconcile')
        expect(wrapper.text()).toContain('in Mailpit bestätigt')
    } finally { wrapper.unmount() }
})

it('reads current Postmark results across drafts and refreshes the selected date without resending', async () => {
    const accepted = [{ student_id: 1, state: 'accepted', postmark_status: 'queued' },
        { student_id: 3, state: 'accepted', postmark_status: 'sent' }]
    const pending = { ...data, preview_hash: null, student_ids: [], messages: [], rows: rows.map(row => ({ ...row, eligible: false })),
        postmark_deliveries: accepted }
    const completed = { ...pending, postmark_deliveries: [{ ...accepted[0], postmark_status: 'delivered' }, accepted[1]] }
    const bounced = { ...pending, postmark_deliveries: [{ ...accepted[0], postmark_status: 'bounced' }, accepted[1]] }
    const get = vi.fn().mockResolvedValueOnce(response(pending)).mockResolvedValueOnce(response(completed)).mockResolvedValueOnce(response(bounced))
    const post = vi.fn().mockResolvedValue({ data: {} })
    vi.stubGlobal('axios', { get, post })
    const wrapper = mountDialog()
    try {
        await flushPromises()
        expect(wrapper.get('[role="status"]').text()).toContain('1 von 2 Nachrichten von Postmark angenommen')
        expect(wrapper.get('[role="status"]').text()).toContain('1 von 2 Nachrichten von Postmark versandt')
        expect(post).not.toHaveBeenCalled()
        await button(wrapper, 'Versandstatus prüfen')!.trigger('click'); await flushPromises()
        expect(post).toHaveBeenCalledWith(expect.stringContaining('/result-notifications/delivery-status'), { date: '2026-11-20' })
        expect(wrapper.get('[role="status"]').text()).toBe('2 von 2 Nachrichten von Postmark versandt.')
        expect(wrapper.text()).toContain('Vom Empfängerserver angenommen')
        await button(wrapper, 'Versandstatus prüfen')!.trigger('click'); await flushPromises()
        expect(wrapper.get('[role="status"]').text()).toContain('1 von 2 Nachrichten unzustellbar.')
        expect(button(wrapper, 'Benachrichtigung versenden')).toBeUndefined()
        expect(post.mock.calls.every(([url]) => url.endsWith('/delivery-status'))).toBe(true)
    } finally { wrapper.unmount() }
})

it('refreshes permission state after a refused confirmation', async () => {
    const blocked = { ...data, preview_hash: null, student_ids: [], messages: [], rows: rows.map(row => ({ ...row, eligible: false })) }
    const get = vi.fn().mockResolvedValueOnce(response(data)).mockResolvedValueOnce(response(blocked))
    const post = vi.fn().mockRejectedValue({ response: { status: 409, data: { message: 'Die Vorschau hat sich geändert.' } } })
    vi.stubGlobal('axios', { get, post })
    const wrapper = mountDialog()
    try {
        await flushPromises()
        await button(wrapper, 'Benachrichtigung versenden')!.trigger('click')
        await button(wrapper, 'Versenden')!.trigger('click'); await flushPromises()
        expect(post).toHaveBeenCalledTimes(1)
        expect(get).toHaveBeenCalledTimes(2)
        expect(wrapper.text()).toContain('Die Vorschau hat sich geändert.')
        expect(button(wrapper, 'Benachrichtigung versenden')).toBeUndefined()
    } finally { wrapper.unmount() }
})

it('ignores a draft returned for another work', async () => {
    vi.stubGlobal('axios', { get: vi.fn().mockResolvedValue(response({ ...data, work_id: 99 })) })
    const wrapper = mountDialog()
    try {
        await flushPromises()
        expect(wrapper.text()).toContain('gehört nicht zu dieser Arbeit')
        expect(wrapper.find('[aria-label="Persönliche Nachricht"]').exists()).toBe(false)
        expect(button(wrapper, 'Benachrichtigung versenden')).toBeUndefined()
    } finally { wrapper.unmount() }
})
