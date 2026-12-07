import { afterEach, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import WorkAssignmentMail from '@/pages/admin/teaching/overview/components/WorkAssignmentMail.vue'

const work = { id: 113, title: 'Dateiverwaltung', date_for_all_groups: '2026-11-20', groups: [], status: {} }
const stubs = {
    'v-btn': { template: '<button><slot /></button>' },
    'v-dialog': { props: ['modelValue'], template: '<section v-if="modelValue" role="dialog"><slot /></section>' },
    'v-select': { props: ['items', 'modelValue'], emits: ['update:modelValue'], template: '<select :value="modelValue" @change="$emit(\'update:modelValue\', $event.target.value)"><option v-for="item in items" :value="item.value">{{ item.title }}</option></select>' },
}
const m = { a: { to: 'a@example.test', subject: 'Blatt A', html: '<p>Persönlich A</p>', text: 'Text A' },
    b: { to: 'b@example.test', subject: 'Blatt B', html: '<p>Persönlich B</p>', text: 'Text B' } }
const draft = { batch: { id: 'draft', transport: 'postmark', state: 'draft', recipients: [{ key: 'a', state: 'draft' }, { key: 'b', state: 'draft' }] },
    from: 'Lehrkraft', reply_to: 'lehrkraft@example.test', messages: m, attachments: [] }
const response = (preview: unknown) => ({ data: { data: work, preview, local: false } })
const button = (wrapper: ReturnType<typeof mount>, label: string) => wrapper.findAll('button').find(b => b.text() === label)!
afterEach(() => vi.unstubAllGlobals())

it('opens from the workflow and respects a read-only preview', async () => {
    const get = vi.fn().mockResolvedValue(response(draft))
    const post = vi.fn()
    vi.stubGlobal('axios', { get, post })
    const wrapper = mount(WorkAssignmentMail, { props: { work, released: true }, global: { stubs } })
    try {
        expect(wrapper.find('button').exists()).toBe(false)
        expect(get).not.toHaveBeenCalled()
        wrapper.vm.open()
        await flushPromises()
        expect(get).toHaveBeenCalledTimes(1)
        expect(wrapper.get('iframe').attributes('srcdoc')).toBe(m.a.html)
        await button(wrapper, 'Schließen').trigger('click')
        expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
        expect(post).not.toHaveBeenCalled()
    } finally { wrapper.unmount() }
})

it('opens with a saved read, allows inspection of every draft, and queues only on a separate send click', async () => {
    const get = vi.fn().mockResolvedValue(response(null))
    const post = vi.fn().mockResolvedValueOnce(response(draft)).mockResolvedValueOnce(response({ ...draft, batch: { ...draft.batch, state: 'sending' } }))
    vi.stubGlobal('axios', { get, post })
    const wrapper = mount(WorkAssignmentMail, { props: { work, released: true }, global: { stubs } })
    try {
        expect(get).not.toHaveBeenCalled()
        wrapper.vm.open()
        await flushPromises()
        expect(get).toHaveBeenCalledTimes(1)
        expect(post).not.toHaveBeenCalled()
        await button(wrapper, 'Benachrichtigung vorbereiten').trigger('click')
        await flushPromises()
        expect(post).toHaveBeenCalledTimes(1)
        expect(wrapper.get('iframe').attributes('srcdoc')).toBe(m.a.html)
        expect(wrapper.text()).toContain('Keine')
        expect(wrapper.find('a[download]').exists()).toBe(false)
        await wrapper.get('select').setValue('b')
        expect(wrapper.get('iframe').attributes('srcdoc')).toBe(m.b.html)
        expect(wrapper.text()).toContain('Text B')
        await button(wrapper, 'Benachrichtigung senden').trigger('click')
        await flushPromises()
        expect(post.mock.calls[1][1]).toEqual({ date: '2026-11-20', batch_id: 'draft', action: 'send', confirmed: true })
        expect(wrapper.text()).toContain('Versand läuft')
    } finally { wrapper.unmount() }
})

it('does not prepare a notification if the portal release is closed', async () => {
    const post = vi.fn()
    vi.stubGlobal('axios', { get: vi.fn().mockResolvedValue(response(null)), post })
    const wrapper = mount(WorkAssignmentMail, { props: { work, released: false }, global: { stubs } })
    try {
        wrapper.vm.open()
        await flushPromises()
        expect(wrapper.text()).toContain('kein Versand gespeichert')
        expect(button(wrapper, 'Benachrichtigung vorbereiten')).toBeUndefined()
        expect(post).not.toHaveBeenCalled()
    } finally { wrapper.unmount() }
})

it('ignores a legacy preview hint about linked MC release', async () => {
    const pending = { ...draft, mc_release: [{ id: 71, title: 'Fiktiver MC-Test' }], send_block: null }
    const post = vi.fn().mockResolvedValue(response({ ...draft, batch: { ...draft.batch, state: 'sending' } }))
    vi.stubGlobal('axios', { get: vi.fn().mockResolvedValue(response(pending)), post })
    const wrapper = mount(WorkAssignmentMail, { props: { work, released: true }, global: { stubs } })
    try {
        wrapper.vm.open()
        await flushPromises()
        expect(wrapper.text()).not.toContain('Fiktiver MC-Test')
        expect(wrapper.get('iframe').attributes('srcdoc')).toBe(m.a.html)
        expect(post).not.toHaveBeenCalled()
        expect(button(wrapper, 'Test freigeben und senden')).toBeUndefined()
        await button(wrapper, 'Benachrichtigung senden').trigger('click')
        await flushPromises()
        expect(post).toHaveBeenCalledTimes(1)
        expect(post.mock.calls[0][1]).toEqual({
            date: '2026-11-20', batch_id: 'draft', action: 'send', confirmed: true,
        })
    } finally { wrapper.unmount() }
})

it('keeps drafts visible and hides sending while an actual release requirement is unresolved', async () => {
    const blocked = { ...draft, mc_release: [], send_block: 'Bitte zuerst die Arbeit im Schülerportal freigeben.' }
    const post = vi.fn()
    vi.stubGlobal('axios', { get: vi.fn().mockResolvedValue(response(blocked)), post })
    const wrapper = mount(WorkAssignmentMail, { props: { work, released: true }, global: { stubs } })
    try {
        wrapper.vm.open()
        await flushPromises()
        expect(wrapper.text()).toContain(blocked.send_block)
        expect(wrapper.find('iframe').exists()).toBe(true)
        expect(button(wrapper, 'Benachrichtigung senden')).toBeUndefined()
        expect(button(wrapper, 'Test freigeben und senden')).toBeUndefined()
        expect(post).not.toHaveBeenCalled()
    } finally { wrapper.unmount() }
})

it('keeps historical sends and their attachments readable', async () => {
    const completed = { ...draft, attachments: ['Angaben.pdf'],
        batch: { ...draft.batch, state: 'sent', recipients: draft.batch.recipients.map(r => ({ ...r, state: 'accepted' })) } }
    const historicalWork = { ...work, status: { assignment_mail: { batches: { '2026-11-20': completed.batch } } } }
    const get = vi.fn().mockResolvedValue(response(completed))
    const post = vi.fn()
    vi.stubGlobal('axios', { get, post })
    const wrapper = mount(WorkAssignmentMail, { props: { work: historicalWork, released: true }, global: { stubs } })
    try {
        wrapper.vm.open(true)
        await flushPromises()
        expect(get).toHaveBeenCalledWith(expect.stringContaining('/assignment-mail'), expect.objectContaining({ params: { date: '2026-11-20', historical: 1 } }))
        expect(wrapper.text()).toContain('2 von 2', 'Frühere Aufgabenmails')
        expect(wrapper.get('a[download]').attributes('href')).toContain('/assignment-mail/draft/attachments/0')
        expect(button(wrapper, 'Entwürfe verwerfen')).toBeUndefined()
        expect(button(wrapper, 'Benachrichtigung senden')).toBeUndefined()
        expect(button(wrapper, 'Versand stoppen')).toBeUndefined()
        expect(post).not.toHaveBeenCalled()
    } finally { wrapper.unmount() }
})
