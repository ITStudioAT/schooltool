import { createTestingPinia } from '@pinia/testing'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter, RouterView } from 'vue-router'
import Teaching from '@/pages/admin/teaching/Teaching.vue'
import Overview from '@/pages/admin/teaching/overview/Overview.vue'
import { useCourseStore } from '@/stores/admin/teaching/CourseStore'
import { useSchoolHourStore } from '@/stores/admin/teaching/SchoolHourStore'

vi.mock('@/pages/admin/teaching/settings/Settings.vue', () => ({ default: { template: '<div />' } }))

const summary = { id: 42, title: 'Synthetischer Kurs', school_id: 21, schoolyear_id: 22, details_loaded: false }
const details = { ...summary, details_loaded: true, course_dates: [{ id: 90, date: '2026-12-10', hours: [1] }] }
const root = '/admin/teaching'
const direct = root + '?course=42&panel=table'
const tableStub = { template: '<div data-test="rendered-course-table">Tabelle</div>' }
const stubs = {
    'v-autocomplete': true, 'v-btn-toggle': { template: '<div><slot /></div>' },
    'v-btn': { template: '<button><slot /></button>' }, 'v-card-actions': true, 'v-card-title': true,
    'v-card-text': true, 'v-card': true, 'v-col': { template: '<div><slot /></div>' },
    'v-container': { template: '<div><slot /></div>' }, 'v-dialog': true, 'v-icon': true, 'v-progress-linear': true,
    'v-row': { template: '<div><slot /></div>' }, 'v-sheet': { template: '<div><slot /></div>' }, 'v-spacer': true,
    CourseTable: tableStub, MyTimetable: true, Settings: true, AdminPageHeader: true, TeachingDueReminders: true,
}

async function setup(path: string, initialCourse: typeof summary = summary) {
    const pinia = createTestingPinia({
        createSpy: vi.fn,
        stubActions: name => !['loadCourseDetails', 'ensureCourseStudentCollections'].includes(name),
        initialState: {
            AdminAdminStore: { config: {
                roles: ['teacher'], user: { id: 7 }, selected_school: { id: 21 }, selected_schoolyear: { id: 22 },
            } },
            AdminTeachingStore: { settings: {} },
        },
    })
    const courseStore = useCourseStore(pinia)
    courseStore.courses = [initialCourse] as never
    useSchoolHourStore(pinia).school_hours = [{ id: 1 }] as never
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: root + '/:section?', component: Teaching }] })
    await router.push(path)
    return { courseStore, router, global: { plugins: [pinia, router], stubs } }
}

afterEach(() => vi.unstubAllGlobals())

describe('Einstieg in die Unterrichtstabelle', () => {
    it('shows loading and a usable retry when the first course details request fails', async () => {
        const request = Promise.withResolvers()
        const get = vi.fn().mockReturnValueOnce(request.promise).mockResolvedValueOnce({ data: { data: details } })
        vi.stubGlobal('axios', { get })
        const { global, courseStore } = await setup(direct)
        const wrapper = mount(RouterView, { global })
        try {
            await flushPromises()
            expect(wrapper.get('[role="status"]').text()).toContain('Kursdaten werden geladen')
            expect(wrapper.find('[data-test="rendered-course-table"]').exists()).toBe(false)
            request.reject(new Error('Verbindung kurz unterbrochen'))
            await flushPromises()
            expect(wrapper.get('[role="alert"]').text()).toContain('Kursdaten konnten nicht geladen werden')
            await wrapper.get('[role="alert"] button').trigger('click')
            await flushPromises()
            expect(wrapper.get('[data-test="rendered-course-table"]').text()).toBe('Tabelle')
            expect(wrapper.find('[role="alert"]').exists()).toBe(false)
            expect(courseStore.selected_course).toMatchObject(details)
            expect(get.mock.calls.map(([url]) => url)).toEqual(['/api/admin/teaching/courses/42', '/api/admin/teaching/courses/42'])
        } finally { wrapper.unmount() }
    })

    it('restores a warm course when returning to the table from teaching settings', async () => {
        const get = vi.fn()
        vi.stubGlobal('axios', { get })
        const { global, router, courseStore } = await setup(root + '/settings', details)
        const wrapper = mount(RouterView, { global })
        try {
            await flushPromises()
            expect(wrapper.find('[data-test="rendered-course-table"]').exists()).toBe(false)
            await router.push(direct)
            await flushPromises()
            expect(wrapper.get('[data-test="rendered-course-table"]').text()).toBe('Tabelle')
            expect(courseStore.selected_course).toMatchObject(details)
            expect(get).not.toHaveBeenCalled()
        } finally { wrapper.unmount() }
    })

    it('renders the table when the selection is a summary and its details are already stored', async () => {
        const get = vi.fn()
        vi.stubGlobal('axios', { get })
        const { global, courseStore } = await setup(direct, details)
        courseStore.selected_course = summary as never
        const wrapper = mount(Overview, { global })
        try {
            await flushPromises()
            expect(wrapper.get('[data-test="rendered-course-table"]').text()).toBe('Tabelle')
            expect(get).not.toHaveBeenCalled()
        } finally { wrapper.unmount() }
    })
})
