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
    messages, draft_id: null, ready: false, deliveries: [],
}
const prepared = { ...data, draft_id: draftId, ready: true }
const mountDialog = () => mount(WorkResultNotification, { props: { work, date: '2026-11-20', modelValue: true }, global: { stubs: {
    'v-btn': { props: ['disabled'], template: '<button :disabled="disabled"><slot /></button>' },
    'v-dialog': { props: ['modelValue'], template: '<section v-if="modelValue" role="dialog"><slot /></section>' },
    'v-text-field': { props: ['modelValue', 'label'], emits: ['update:modelValue'], template: '<input :aria-label="label" :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />' },
    'v-textarea': { props: ['modelValue', 'label'], emits: ['update:modelValue'], template: '<textarea :aria-label="label" :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />' },
    'v-select': { props: ['modelValue', 'label', 'items'], emits: ['update:modelValue'], template: '<select :aria-label="label" @change="$emit(\'update:modelValue\', Number($event.target.value))"><option v-for="item in items" :key="item.value" :value="item.value">{{ item.title }}</option></select>' },
} } })
const button = (wrapper: ReturnType<typeof mountDialog>, label: string) => wrapper.findAll('button').find(item => item.text() === label)
const response = (data: object, evidence: object[] = []) => ({ data: { data, work: { result_mail_deliveries: evidence } } })

afterEach(() => vi.unstubAllGlobals())

it('opens read-only, renders the full message and lets the teacher select a different personalized example', async () => {
    const get = vi.fn().mockResolvedValue(response(data))
    const post = vi.fn()
    vi.stubGlobal('axios', { get, post })
    const wrapper = mountDialog()
    try {
        await flushPromises()
        expect(get).toHaveBeenCalledWith(expect.stringContaining('/result-notifications/draft'), { params: { date: '2026-11-20' } })
        expect(post).not.toHaveBeenCalled()
        expect(button(wrapper, 'Benachrichtigung vorbereiten')).toBeDefined()
        expect(button(wrapper, 'Benachrichtigung versenden')).toBeUndefined()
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

it('requires a persisted unchanged draft and submits only its identifier in the separate send action', async () => {
    const next = { ...prepared, draft_id: '4ce0a361-e690-4bdd-b4e4-1328688b0583', subject: 'Neuer Betreff', student_ids: [1],
        messages: [{ ...messages[1], subject: 'Neuer Betreff' }] }
    const evidence = [{ student_id: 1, origin: 'schooltool_postmark' }]
    const sent = { ...next, ready: false, rows: rows.map(row => row.student_id === 1 ? { ...row, eligible: false } : row),
        deliveries: [{ student_id: 1, state: 'accepted' }] }
    const get = vi.fn().mockResolvedValue(response(data))
    const post = vi.fn().mockResolvedValueOnce(response(prepared)).mockResolvedValueOnce(response(next)).mockResolvedValueOnce(response(sent, evidence))
    vi.stubGlobal('axios', { get, post })
    const wrapper = mountDialog()
    try {
        await flushPromises()
        await button(wrapper, 'Benachrichtigung vorbereiten')!.trigger('click'); await flushPromises()
        expect(wrapper.text()).toContain('Nachricht vorbereitet')
        expect(post.mock.calls[0][0]).toContain('/result-notifications/prepare')
        expect(post.mock.calls[0][1]).toMatchObject({ previous_id: null, student_ids: [1, 3] })
        await wrapper.get('[aria-label="Betreff"]').setValue('Neuer Betreff')
        await wrapper.get('[aria-label="Berger, Maria informieren"]').setValue(false)
        expect((button(wrapper, 'Benachrichtigung versenden')!.element as HTMLButtonElement).disabled).toBe(true)
        expect(wrapper.find('iframe').exists()).toBe(false)
        await button(wrapper, 'Erneut vorbereiten')!.trigger('click'); await flushPromises()
        expect(post.mock.calls[1][1]).toMatchObject({ previous_id: draftId, subject: 'Neuer Betreff', student_ids: [1] })
        await button(wrapper, 'Benachrichtigung versenden')!.trigger('click'); await flushPromises()
        expect(post.mock.calls[2][0]).toContain('/result-notifications/send')
        expect(post.mock.calls[2][1]).toEqual({ draft_id: next.draft_id, date: '2026-11-20' })
        expect(wrapper.text()).toContain('1 von 1 Nachrichten von Postmark angenommen')
        expect(button(wrapper, 'Benachrichtigung versenden')).toBeUndefined()
        expect(wrapper.emitted('saved')).toEqual([[{ ...work, result_mail_deliveries: evidence }]])
    } finally { wrapper.unmount() }
})

it('restores the saved draft and distinguishes an unresolved response from acceptance', async () => {
    const unknown = { ...prepared, transport: 'mailpit', ready: false, deliveries: [{ student_id: 1, state: 'uncertain' }] }
    const get = vi.fn().mockResolvedValueOnce(response(prepared)).mockResolvedValueOnce(response(unknown))
    const post = vi.fn().mockResolvedValue(response({ ...unknown, deliveries: [{ student_id: 1, state: 'accepted' }] }))
    vi.stubGlobal('axios', { get, post })
    const wrapper = mountDialog()
    try {
        await flushPromises()
        expect(wrapper.text()).toContain('Nachricht vorbereitet')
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

it('ignores a draft returned for another work', async () => {
    vi.stubGlobal('axios', { get: vi.fn().mockResolvedValue(response({ ...data, work_id: 99 })) })
    const wrapper = mountDialog()
    try {
        await flushPromises()
        expect(wrapper.text()).toContain('gehört nicht zu dieser Arbeit')
        expect(wrapper.find('[aria-label="Persönliche Nachricht"]').exists()).toBe(false)
        expect(button(wrapper, 'Benachrichtigung vorbereiten')).toBeUndefined()
    } finally { wrapper.unmount() }
})
