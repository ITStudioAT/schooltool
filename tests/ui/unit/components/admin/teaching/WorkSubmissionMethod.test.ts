import { afterEach, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import WorkSubmissionMethod from '@/pages/admin/teaching/overview/components/WorkSubmissionMethod.vue'

afterEach(() => vi.unstubAllGlobals())

it.each([false, true])('lets the teacher change the return channel and preserves conflicts (standalone: %s)', async (standalone) => {
    const method = { channel: 'email', email: 'abgabe@example.test' }
    const saved = { id: 18, status: { submission_method: method } }
    const work = { id: 18, title: 'Übung', status: { submission_method: { channel: 'portal', email: null } } }
    const put = vi.fn().mockRejectedValueOnce({ response: { data: { message: 'Die Arbeit wurde inzwischen geändert.' } } }).mockResolvedValueOnce({ data: { data: saved } })
    vi.stubGlobal('axios', { put })
    const wrapper = mount(WorkSubmissionMethod, { props: { work, standalone }, global: { stubs: {
        'v-btn': { template: '<button><slot /></button>' },
        'v-text-field': { props: ['modelValue'], emits: ['update:modelValue'], template: '<input type="email" :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />' },
    } } })
    const click = (name: string) => wrapper.findAll('button')
        .find(button => button.attributes('aria-label') === name || button.text() === name)!.trigger('click')
    await click('Abgabeweg verwalten')
    await wrapper.get('input[value=email]').setValue(true)
    await wrapper.get('input[type=email]').setValue(method.email)
    await click('Speichern')
    await flushPromises()
    expect(wrapper.text()).toContain('Die Arbeit wurde inzwischen geändert.')
    expect(wrapper.emitted('saved')).toBeUndefined()
    await click('Speichern')
    await flushPromises()
    expect(put).toHaveBeenCalledWith('/api/admin/teaching/course_works/18/submission-method', { ...method, expected: work.status.submission_method })
    expect(wrapper.emitted('saved')?.[0]).toEqual([saved])
    await wrapper.setProps({ work: saved })
    await click('Abgabeweg verwalten')
    expect(wrapper.text()).not.toContain('Abgabeweg entfernen')
    expect(wrapper.text().includes('erst nach „Freigabe beenden“')).toBe(!standalone)
    expect(put).toHaveBeenCalledTimes(2)
})

it('shows the current address and locks editing when a stale dialog learns that the work started', async () => {
    const current = { channel: 'email', email: 'abgabe@example.test' }
    const put = vi.fn().mockRejectedValue({ response: { status: 409, data: { submission_lock_reason: 'started', current_submission: current } } })
    vi.stubGlobal('axios', { put })
    const wrapper = mount(WorkSubmissionMethod, { props: { work: { id: 18, title: 'Übung', status: { submission_method: current } } }, global: { stubs: {
        'v-btn': { template: '<button><slot /></button>' },
        'v-text-field': { props: ['modelValue'], template: '<input type="email" :value="modelValue" />' },
    } } })
    await wrapper.get('button').trigger('click')
    await wrapper.get('input[value=portal]').setValue(true)
    await wrapper.findAll('button').find(button => button.text() === 'Speichern')!.trigger('click')
    await flushPromises()
    expect(wrapper.get('fieldset').attributes()).toHaveProperty('disabled')
    expect(wrapper.get('input[type=email]').element.value).toBe(current.email)
    expect(wrapper.text()).toContain('Die Bearbeitung hat bereits begonnen.')
    expect(wrapper.text()).not.toContain('Speichern')
})

it('lists students by surname and shows missing portal submissions for the selected date', async () => {
    const date = '2026-12-10'
    const submittedAt = `${date}T10:14:00+01:00`
    const students = [
        { id: 101, user_id: 1, first_name: 'Lina', last_name: 'Palm' },
        { id: 102, user_id: null, resolved_user_id: 2, first_name: 'Ada Marie', last_name: 'van Berg' },
        { id: 103, user_id: 3, first_name: 'Veit', last_name: 'Altmeppen' },
        { id: 104, user_id: 4, first_name: 'Johanna', last_name: 'Karl' },
    ]
    const work = {
        id: 18, title: 'Übung',
        groups: [{ date, student_ids: [1, 102, 3] }, { date: '2026-12-11', student_ids: [4] }],
        status: {
            student_distribution: { ended_at: submittedAt },
            submission_method: { channel: 'portal' },
            portal_submissions: [
                { id: 'one', student_id: '1', name: 'Antwort.pdf', submitted_at: submittedAt },
                { id: 'two', student_id: 3, name: 'Zurückgezogen.pdf', submitted_at: submittedAt, withdrawn_at: submittedAt },
                { id: 'three', student_id: 1, name: 'Anhang.pdf', submitted_at: submittedAt },
                { id: 'four', student_id: 4, name: 'Anderer Termin.pdf', submitted_at: submittedAt },
            ],
        },
    }
    const wrapper = mount(WorkSubmissionMethod, { props: { work, date, students }, global: { stubs: {
        'v-btn': { template: '<button><slot /></button>' },
    } } })

    await wrapper.get('button[aria-label="Abgabeweg verwalten"]').trigger('click')

    const rows = wrapper.findAll('li')
    expect(rows.map(row => row.get('strong').text())).toEqual(['Altmeppen, Veit', 'Palm, Lina', 'van Berg, Ada Marie'])
    expect(rows[0].text()).toContain('keine Abgabe')
    expect(rows[0].text()).toContain('Zurückgezogen')
    expect(rows[0].find('button').exists()).toBe(false)
    expect(rows[1].findAll('button').map(button => button.attributes('download'))).toEqual(['Anhang.pdf', 'Antwort.pdf'])
    expect(rows[2].get('small').text()).toBe('keine Abgabe')
})

it('shows missing submissions even when no work has been uploaded to the portal', async () => {
    const work = {
        id: 18, title: 'Übung', groups: [{ student_ids: [1] }],
        status: { submission_method: { channel: 'portal' } },
    }
    const students = [{ id: 1, first_name: 'Ada', last_name: 'Muster' }]
    const wrapper = mount(WorkSubmissionMethod, { props: { work, students, standalone: true }, global: { stubs: {
        'v-btn': { template: '<button><slot /></button>' },
    } } })

    await wrapper.get('button').trigger('click')

    expect(wrapper.get('li strong').text()).toBe('Muster, Ada')
    expect(wrapper.get('li small').text()).toBe('keine Abgabe')
})

it('recognizes a group submission for a student without a personal upload', async () => {
    const students = [
        { id: 1, first_name: 'Ada', last_name: 'Muster' },
        { id: 2, first_name: 'Ben', last_name: 'Muster' },
    ]
    const work = {
        id: 18, title: 'Übung', is_group_work: true, groups: [{ student_ids: [1, 2] }],
        status: {
            submission_method: { channel: 'portal' },
            portal_submissions: [{ id: 'one', student_id: 2, group_key: '1,2', name: 'Gruppe.pdf', submitted_at: '2026-12-10T10:14:00+01:00' }],
        },
    }
    const wrapper = mount(WorkSubmissionMethod, { props: { work, students, standalone: true }, global: { stubs: {
        'v-btn': { template: '<button><slot /></button>' },
    } } })

    await wrapper.get('button').trigger('click')

    const rows = wrapper.findAll('li')
    expect(rows[0].get('small').text()).toBe('Gruppenabgabe vorhanden')
    expect(rows[1].get('button').attributes('download')).toBe('Gruppe.pdf')
})
