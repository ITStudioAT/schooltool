import axios from 'axios'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, expect, it, vi } from 'vitest'
import WarningOrder from '@/pages/admin/teaching/reports/WarningOrder.vue'

afterEach(() => { vi.restoreAllMocks(); vi.unstubAllGlobals() })

const cases = [1, 2].map(n => ({ course_id: n, membership_id: 10 + n, user_id: 20 + n }))
const items = cases.map((item, index) => ({
    student: { first_name: 'Beispiel', last_name: `Testperson ${index + 1}` }, studentClass: '3Z', studentAccountId: item.user_id,
    membershipId: item.membership_id, course: { id: item.course_id, title: `Fach ${index + 1} - 3Z - 1`, classes: ['3Z'], school_id: 7 },
    school: 'Testschule', schoolyear: '2026/27', date: '2026-12-15', warning: 'Frühwarnung: Mahnung', recipients: [],
}))

function mountOrder() {
    return mount(WarningOrder, { props: { cases, semester: 1, schoolId: 7, schoolyear: { id: 8, from: '2026-09-01', until: '2027-08-31' } },
        global: { stubs: { 'v-btn': { template: '<button :disabled="$attrs.disabled"><slot /></button>' } } } })
}

it('previews all selected cases, records once, and preserves the exact text if copying fails', async () => {
    const clipboard = vi.fn().mockRejectedValue(new Error('blocked'))
    vi.stubGlobal('navigator', { clipboard: { writeText: clipboard } })
    const post = vi.spyOn(axios, 'post').mockResolvedValueOnce({ data: { cases: items, confirmation: 'proof' } }).mockResolvedValueOnce({ data: {} })
    const wrapper = mountOrder()
    await wrapper.get('button').trigger('click')
    await flushPromises()
    expect(post).toHaveBeenCalledTimes(1)
    const preview = wrapper.get('pre').text()
    expect(wrapper.text()).toContain('Die Mahnungen werden erst mit der Schaltfläche unten eingetragen.')
    expect(preview).toContain('nach der bestätigten Erfassung')
    expect(preview).toContain('einen neuen ChatGPT-Chat')
    expect(preview).not.toContain('Falls er schon existiert')
    expect(preview).toContain('Testperson 1')
    expect(preview).toContain('Testperson 2')
    expect(preview).toContain('gesonderte ausdrückliche Freigabe')
    expect(preview).toContain('über das zugeordnete Schulpostfach')
    expect(preview).toContain('in genau einer Sammelmail')
    expect(preview).toContain('samt ihren jeweiligen geprüften Original-PDFs')
    expect(preview.match(/Bündle im gesamten Auftrag/g)).toHaveLength(1)
    expect(clipboard).not.toHaveBeenCalled()
    const save = wrapper.findAll('button').find(button => button.text().includes('Mahnungen eintragen'))!
    await Promise.all([save.trigger('click'), save.trigger('click')])
    await flushPromises()
    await wrapper.setProps({ cases: [] })
    expect(post).toHaveBeenCalledTimes(2)
    expect(wrapper.emitted('saved')).toHaveLength(1)
    expect(wrapper.get('textarea').element.value).toBe(preview)
    expect(wrapper.get('pre').text()).toBe(preview)
    expect(wrapper.text()).toContain('Die ausgewählten Mahnungen sind in Schooltool eingetragen.')
    expect(wrapper.text()).not.toContain('erst mit der Schaltfläche unten')
    expect(clipboard).toHaveBeenCalledWith(preview)
    expect(wrapper.get('a').attributes('href')).toBe('https://chatgpt.com/')
    await wrapper.findAll('button').find(button => button.text().includes('erneut'))!.trigger('click')
    expect(post).toHaveBeenCalledTimes(2)
    wrapper.unmount()
})

it('discards an old preview when selection changes while recipients are loading', async () => {
    let finish!: (value: unknown) => void
    vi.spyOn(axios, 'post').mockImplementation(() => new Promise(resolve => { finish = resolve }))
    const wrapper = mountOrder()
    await wrapper.get('button').trigger('click')
    await wrapper.setProps({ cases: cases.slice(0, 1) })
    finish({ data: { cases: items, confirmation: 'old' } })
    await flushPromises()
    expect(wrapper.find('pre').exists()).toBe(false)
    wrapper.unmount()
})
