import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import StudentNetworkTest from '@/pages/homepage/student/overview/myCourse/StudentNetworkTest.vue'

vi.mock('vue-router', () => ({ onBeforeRouteLeave: vi.fn() }))

const testPath = '/api/homepage/student/courses/18/network-tests/81'
const serverTime = Date.parse('2026-11-30T08:00:00Z')

function testState(duration = 25 * 60_000) {
    return { title: 'Netzwerkprüfung', status: 'running', answers: [], room_plan_state: null, revision: 0,
        server_time: new Date(serverTime).toISOString(), ends_at: new Date(serverTime + duration).toISOString() }
}

function mountTest() {
    return mount(StudentNetworkTest, {
        props: { courseId: '18', networkTest: '81' },
        global: { stubs: {
            'v-btn': { props: ['disabled'], template: '<button :disabled="disabled"><slot /></button>' },
            'v-dialog': { props: ['modelValue'], template: '<div v-if="modelValue"><slot /></div>' },
            'v-alert': { template: '<div><slot /></div>' },
            'v-card': { template: '<div><slot /></div>' },
            'v-card-title': { template: '<div><slot /></div>' },
            'v-card-text': { template: '<div><slot /></div>' },
            'v-card-actions': { template: '<div><slot /></div>' },
            NetworkTestWork: { props: ['answers', 'readOnly', 'showPracticalResult'], emits: ['answer'],
                template: '<textarea :data-practical-visible="showPracticalResult" :readonly="readOnly" :value="answers[101]" @input="$emit(\'answer\', 101, $event.target.value)" />' },
        } },
    })
}

beforeEach(() => {
    vi.useFakeTimers({ toFake: ['performance', 'setInterval', 'clearInterval', 'setTimeout', 'clearTimeout'] })
})

afterEach(() => {
    vi.useRealTimers()
    vi.unstubAllGlobals()
})

it('saves the draft with its revision and ends editing after an explicit submission', async () => {
    const running = testState()
    const answer = { question_id: 101, answer: 'Switch verbindet Geräte.' }
    const completed = { ...running, answers: [answer], revision: 2, completion_reason: 'submitted',
        completed_at: running.server_time, saved_at: running.server_time }
    const post = vi.fn().mockResolvedValueOnce({ data: running }).mockResolvedValueOnce({ data: completed })
    const put = vi.fn().mockResolvedValue({ data: { revision: 1, saved_at: running.server_time } })
    vi.stubGlobal('axios', { post, put })
    const wrapper = mountTest()
    const button = (text: string) => wrapper.findAll('button').find(item => item.text() === text)

    try {
        await flushPromises()
        expect(wrapper.get('[role="timer"]').text()).toBe('25:00')
        await wrapper.get('textarea').setValue(answer.answer)
        await vi.advanceTimersByTimeAsync(500)
        expect(put).toHaveBeenCalledExactlyOnceWith(testPath + '/draft',
            { revision: 0, answers: [answer], room_plan_state: null }, { timeout: 8000 })
        expect(wrapper.text()).toContain('Gespeichert')

        await button('Test abgeben')!.trigger('click')
        expect(post).toHaveBeenCalledTimes(1)
        await button('Verbindlich abgeben')!.trigger('click')
        await flushPromises()
        expect(post).toHaveBeenLastCalledWith(testPath + '/submit',
            { revision: 1, answers: [answer], room_plan_state: null }, { timeout: 8000 })
        expect(wrapper.text()).toContain('Abgegeben')
        expect(wrapper.get('textarea').attributes()).toHaveProperty('readonly')
        expect(button('Test abgeben')).toBeUndefined()
    } finally {
        wrapper.unmount()
    }
})

it('closes input at the server deadline and reloads the last accepted draft', async () => {
    const running = testState(250)
    const answer = { question_id: 101, answer: 'Gespeicherte Antwort' }
    const ended = { ...running, status: 'ended', answers: [answer], completion_reason: 'timeout',
        completed_at: running.ends_at, server_time: running.ends_at }
    const post = vi.fn().mockResolvedValueOnce({ data: running }).mockResolvedValueOnce({ data: ended })
    const put = vi.fn()
    vi.stubGlobal('axios', { post, put })
    const wrapper = mountTest()

    try {
        await flushPromises()
        await wrapper.get('textarea').setValue('Nicht mehr gespeichert')
        await vi.advanceTimersByTimeAsync(500)
        expect(put).not.toHaveBeenCalled()
        expect(post).toHaveBeenCalledTimes(2)
        expect(post).toHaveBeenLastCalledWith(testPath + '/open', {}, { timeout: 8000 })
        expect(wrapper.text()).toContain('Bearbeitungszeit abgelaufen')
        expect(wrapper.get('textarea').attributes()).toHaveProperty('readonly')
        expect(wrapper.get<HTMLTextAreaElement>('textarea').element.value).toBe(answer.answer)
    } finally {
        wrapper.unmount()
    }
})

it('follows an individual reopening from a closed student tab and locks at its new deadline', async () => {
    const answer = { question_id: 101, answer: 'Bisheriger Stand' }
    const original = { ...testState(), status: 'ended', clock_version: 3, stopped_at: testState().server_time,
        completed_at: testState().server_time, completion_reason: 'stopped', answers: [answer] }
    const waiting = { ...original, status: 'waiting', reopened: true, stopped_at: null, completed_at: null,
        completion_reason: null, starts_at: null, ends_at: null, duration_minutes: 7, revision: 2 }
    const reopened = { ...waiting, ...testState(2000), reopened: true, duration_minutes: 7,
        revision: 3, clock_version: 3, answers: [answer] }
    const expired = { ...reopened, status: 'ended', completed_at: reopened.ends_at,
        completion_reason: 'timeout', server_time: reopened.ends_at }
    const get = vi.fn().mockResolvedValueOnce({ data: waiting }).mockResolvedValueOnce({ data: reopened })
    const post = vi.fn().mockResolvedValueOnce({ data: original }).mockResolvedValueOnce({ data: waiting })
        .mockResolvedValueOnce({ data: reopened }).mockResolvedValueOnce({ data: expired })
    const put = vi.fn()
    vi.stubGlobal('axios', { get, post, put })
    const wrapper = mountTest()
    const draft = () => wrapper.get<HTMLTextAreaElement>('textarea')

    try {
        await flushPromises()
        expect(wrapper.text()).toContain('Test beendet')
        await vi.advanceTimersByTimeAsync(3000)
        expect(wrapper.text()).toContain('Persönliches Zeitfenster steht bevor')
        expect(draft().attributes()).toHaveProperty('readonly')
        await vi.advanceTimersByTimeAsync(3000)
        expect(wrapper.get('[role="timer"]').text()).toBe('00:02')
        expect(draft().attributes()).not.toHaveProperty('readonly')
        expect(draft().element.value).toBe(answer.answer)
        await vi.advanceTimersByTimeAsync(2000)
        expect(wrapper.text()).toContain('Bearbeitungszeit abgelaufen')
        expect(draft().attributes()).toHaveProperty('readonly')
        expect(put).not.toHaveBeenCalled()
        expect(post).toHaveBeenCalledTimes(4)
    } finally {
        wrapper.unmount()
    }
})

it('follows release and withdrawal of the finished practical result without changing the saved answers', async () => {
    const running = testState()
    const completed = { ...running, work_id: 65, completed_at: running.server_time,
        completion_reason: 'submitted', practical_result_visible: false, answers: [{ question_id: 101, answer: 'Gespeichert' }] }
    const get = vi.fn()
        .mockResolvedValueOnce({ data: { ...completed, practical_result_visible: true } })
        .mockResolvedValueOnce({ data: completed })
    vi.stubGlobal('axios', { get, post: vi.fn().mockResolvedValue({ data: completed }) })
    const wrapper = mountTest()
    const result = () => wrapper.get<HTMLTextAreaElement>('textarea')
    try {
        await flushPromises()
        expect(result().attributes('data-practical-visible')).toBe('false')
        expect(wrapper.text()).toContain('Das Praxisergebnis ist noch nicht freigegeben.')
        await vi.advanceTimersByTimeAsync(3000)
        expect(get).toHaveBeenCalledOnce()
        expect(result().attributes('data-practical-visible')).toBe('true')
        await vi.advanceTimersByTimeAsync(15000)
        expect(result().attributes('data-practical-visible')).toBe('false')
        expect(result().element.value).toBe('Gespeichert')
    } finally {
        wrapper.unmount()
    }
})
