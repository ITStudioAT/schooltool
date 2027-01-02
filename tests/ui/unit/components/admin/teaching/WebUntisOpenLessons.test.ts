import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import axios from 'axios'
import { generateKeyPairSync, webcrypto } from 'node:crypto'
import { afterEach, expect, it, vi } from 'vitest'
import WebUntisOpenLessons from '@/pages/admin/teaching/webuntis/WebUntisOpenLessons.vue'
import WebUntisOpenLessonsLogin from '@/pages/admin/teaching/webuntis/WebUntisOpenLessonsLogin.vue'
import WebUntisStatusIcon from '@/pages/admin/teaching/webuntis/WebUntisStatusIcon.vue'
import { webUntisTopicDifference } from '@/helpers/webUntisTopicDifference'
import webUntisFavicon from '/resources/images/webuntis-favicon.svg'

vi.mock('axios', () => ({ default: { post: vi.fn() } }))

enableAutoUnmount(afterEach)
afterEach(() => {
    vi.mocked(axios.post).mockReset()
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
})

it('opens and focuses one Schooltool login window and displays only its results', async () => {
    const popup = { focus: vi.fn(), close: vi.fn() } as unknown as Window
    const open = vi.spyOn(window, 'open').mockReturnValue(popup)
    const wrapper = mount(WebUntisOpenLessons)

    await wrapper.get('v-btn').trigger('click')
    await wrapper.get('v-btn').trigger('click')
    expect(open).toHaveBeenCalledExactlyOnceWith(
        '/admin/teaching/webuntis/open-lessons/login', '_blank', expect.stringContaining('popup'),
    )
    expect(popup.focus).toHaveBeenCalledOnce()

    const data = {
        type: 'webuntis-open-lessons',
        result: {
            from: '2026-09-07',
            checked: 5,
            topicChecked: 5,
            attendanceChecked: 4,
            differences: [{
                courseId: 17,
                course: 'Testkurs',
                date: '2026-09-08',
                schooltoolTopic: 'Aufbau einer Podcast Trennwand',
                webUntisTopics: [
                    { text: 'Aufbau einer Podcast-Ternnwand', hours: [2] },
                    { text: 'WebUntis-Stoff B', hours: [3, 4] },
                ],
            }],
            headers: ['Datum', 'Fach', 'Lehrstoff'],
            rows: [['08.09.2026', 'Fach A', 'Offen'], ['09.09.2026', 'Fach B', 'Erfasst']],
        },
    }
    window.dispatchEvent(new MessageEvent('message', { origin: 'https://other.invalid', source: popup, data }))
    await flushPromises()
    expect(wrapper.find('[role="status"]').exists()).toBe(false)

    window.dispatchEvent(new MessageEvent('message', { origin: window.location.origin, source: popup, data }))
    await flushPromises()

    expect(popup.close).toHaveBeenCalledOnce()
    expect(wrapper.findAll('[role="status"]').map(item => item.text())).toEqual([
        'WebUntis geprüft · Stoff 5/5 · Abwesenheiten 4/5',
        expect.stringContaining('2 offene Einträge seit'),
    ])
    const comparison = wrapper.get('section[aria-label="Abweichender Stoff"]')
    expect(comparison.findAll('th').map(item => item.text())).toEqual(['Kurs', 'Datum', 'Stoff in Schooltool', 'Stoff in WebUntis'])
    const schooltool = comparison.get('tr:nth-child(1) td:nth-child(3)')
    expect(schooltool.text()).toBe('Aufbau einer Podcast Trennwand')
    expect(schooltool.get('mark').text()).toBe('re')
    const webUntis = comparison.get('tr:nth-child(1) td:nth-child(4)')
    expect(webUntis.findAll('.text-caption').map(item => item.text())).toEqual(['Stunde 2', 'Stunden 3, 4'])
    expect(webUntis.findAll('.webuntis-topic-text').map(item => item.text()))
        .toEqual(['Aufbau einer Podcast-Ternnwand', 'WebUntis-Stoff B'])
    expect(webUntis.findAll('mark')[0].text()).toBe('er')
    expect(wrapper.findAll('v-table').at(-1)?.findAll('tbody tr').map(row => row.findAll('td').map(cell => cell.text()))).toEqual([
        ['08.09.2026', 'Fach A', 'Offen'],
        ['09.09.2026', 'Fach B', 'Erfasst'],
    ])
})

it('does not highlight compound hyphens, whitespace or blank lines as differences', () => {
    const parts = webUntisTopicDifference('Podcast Trennwand\n\n1 x', 'Podcast-Trennwand 1x')
    expect(parts.schooltool.changed).toBe('')
    expect(parts.webUntis.changed).toBe('')
})

it('reports when the browser blocks the login window', async () => {
    vi.spyOn(window, 'open').mockReturnValue(null)
    const wrapper = mount(WebUntisOpenLessons)

    await wrapper.get('v-btn').trigger('click')
    expect(wrapper.get('[role="alert"]').text()).toContain('vom Browser blockiert')
    expect(wrapper.find('[role="status"]').exists()).toBe(false)
})

it('opens a course-scoped query and reports the persisted course result', async () => {
    const popup = { focus: vi.fn(), close: vi.fn() } as unknown as Window
    const open = vi.spyOn(window, 'open').mockReturnValue(popup)
    const wrapper = mount(WebUntisOpenLessons, { props: { courseId: 17 } })

    await wrapper.get('v-btn').trigger('click')
    expect(open).toHaveBeenCalledWith(
        '/admin/teaching/webuntis/open-lessons/login?course_id=17', '_blank', expect.stringContaining('popup'),
    )
    window.dispatchEvent(new MessageEvent('message', {
        origin: window.location.origin, source: popup, data: {
            type: 'webuntis-open-lessons', result: { courseId: 17, topicChecked: 36, attendanceChecked: 34, checked: 36 },
        },
    }))
    await flushPromises()

    expect(wrapper.emitted('course-status')).toEqual([[17]])
    expect(wrapper.get('[role="status"]').text()).toContain('Stoff 36/36 · Abwesenheiten 34/36')
})

it('uses the original favicon with distinct status marks and hides it for cancelled lessons', async () => {
    const wrapper = mount(WebUntisStatusIcon, {
        props: { kind: 'Anwesenheit', status: 'partial', checkedAt: '2027-01-02T08:30:00Z' },
    })
    expect(wrapper.attributes('aria-label')).toContain('Anwesenheit: teilweise eingetragen')
    expect(wrapper.get('img').attributes('src')).toBe(webUntisFavicon)
    expect(wrapper.get('.webuntis-status-badge').text()).toBe('◐')
    await wrapper.setProps({ status: 'entered' })
    expect(wrapper.get('.webuntis-status-badge').text()).toBe('✓')
    await wrapper.setProps({ status: 'missing' })
    expect(wrapper.get('.webuntis-status-badge').text()).toBe('!')
    await wrapper.setProps({ status: 'differs' })
    expect(wrapper.get('.webuntis-status-badge').text()).toBe('?')
    expect(wrapper.attributes('aria-label')).toContain('weicht vom Schooltool-Stoff ab')
    await wrapper.setProps({ status: undefined })
    expect(wrapper.attributes('aria-label')).toContain('nicht eindeutig feststellbar')
    expect(wrapper.get('.webuntis-status-badge').text()).toBe('?')
    await wrapper.setProps({ checkedAt: undefined })
    expect(wrapper.attributes('aria-label')).toContain('noch nicht abgefragt')
    await wrapper.setProps({ cancelled: true })
    expect(wrapper.find('img').exists()).toBe(false)
})

it('closes the window as soon as the credentials arrive, before WebUntis answers', async () => {
    const popup = { focus: vi.fn(), close: vi.fn() } as unknown as Window
    vi.spyOn(window, 'open').mockReturnValue(popup)
    let respond: (value: unknown) => void = () => {}
    vi.mocked(axios.post).mockImplementation(() => {
        expect(popup.close).toHaveBeenCalledOnce()
        return new Promise(resolve => { respond = resolve })
    })
    const wrapper = mount(WebUntisOpenLessons)
    await wrapper.get('v-btn').trigger('click')

    const login = { id: 'login-challenge', encryptedUsername: ['encrypted'], encryptedPassword: ['encrypted'] }
    window.dispatchEvent(new MessageEvent('message', {
        origin: window.location.origin, source: popup, data: { type: 'webuntis-open-lessons-login', login },
    }))
    expect(popup.close).toHaveBeenCalledOnce()
    expect(axios.post).toHaveBeenCalledExactlyOnceWith(
        '/admin/teaching/webuntis/open-lessons', { login }, expect.objectContaining({ signal: expect.anything() }),
    )
    expect(wrapper.find('[role="status"]').exists()).toBe(false)

    respond({ data: { from: '2026-09-14', headers: [], rows: [] } })
    await flushPromises()
    expect(wrapper.get('[role="status"]').text()).toContain('0 offene Einträge seit')
})

it('shows neutral input fields and passes only encrypted credentials to the Schooltool opener', async () => {
    vi.stubGlobal('crypto', webcrypto)
    const opener = { postMessage: vi.fn(), closed: false }
    vi.stubGlobal('opener', opener)
    const focus = vi.spyOn(window, 'focus').mockImplementation(() => {})
    const { publicKey } = generateKeyPairSync('rsa', { modulusLength: 2048 })
    const key = publicKey.export({ type: 'spki', format: 'der' }).toString('base64')
    vi.mocked(axios.post).mockResolvedValueOnce({ data: { login: { id: 'login-challenge', key } } })
    const wrapper = mount(WebUntisOpenLessonsLogin)
    await flushPromises()

    expect(focus).toHaveBeenCalledOnce()
    await wrapper.get('input[name="webuntis-username"]').setValue('Testkonto')
    const password = wrapper.get<HTMLInputElement>('input[name="webuntis-password"]')
    await password.setValue('Testpasswort')
    await wrapper.get('form').trigger('submit')

    await vi.waitFor(() => {
        expect(opener.postMessage).toHaveBeenCalledWith({
            type: 'webuntis-open-lessons-login',
            login: {
                id: 'login-challenge',
                encryptedUsername: [expect.stringMatching(/^[A-Za-z0-9+/]{342}==$/)],
                encryptedPassword: [expect.stringMatching(/^[A-Za-z0-9+/]{342}==$/)],
            },
        }, window.location.origin)
    })
    expect(password.element.value).toBe('')
    expect(axios.post).toHaveBeenCalledOnce()
})
