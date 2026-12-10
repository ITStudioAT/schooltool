import { createTestingPinia } from '@pinia/testing'
import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import ImpersonateAccountButton from '@/pages/admin/components/ImpersonateAccountButton.vue'
import RegisterDetails from '@/pages/admin/registerSystem/RegisterDetails.vue'
import TimetableTeachers from '@/pages/admin/settings/components/StudentsTimetablesTeachers.vue'
import Teachers from '@/pages/admin/superAdmin/components/Teachers.vue'
import Users from '@/pages/admin/superAdmin/components/Users.vue'
import CourseStudent from '@/pages/admin/teaching/overview/components/CourseStudent.vue'
import CourseOverview from '@/pages/admin/teaching/overview/Overview.vue'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useRegisterUserStore } from '@/stores/admin/RegisterUserStore'
import { useTeacherStore } from '@/stores/admin/TeacherStore'
import { useUserStore } from '@/stores/admin/UserStore20'
import { useCourseStore } from '@/stores/admin/teaching/CourseStore'
import { useStudentsTimetablesTeachersListStore } from '@/stores/admin/studentsTimetables/TeachersListStore'

const actor = { id: 8, is_active: true }
const target = { id: 42, is_active: true, first_name: 'Kim', last_name: 'Testkonto', email: 'account@example.test', roles: [] }

async function setup(path: string, origin: string = path) {
    const pinia = createTestingPinia({ createSpy: vi.fn })
    const admin = useAdminStore(pinia)
    admin.config = { user: actor, roles: ['super_admin'], impersonation: { is_impersonating: false } } as never
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path, component: { template: '<div />' } }] })
    await router.push(origin)
    return {
        admin, pinia,
        global: {
            plugins: [pinia, router],
            stubs: {
                'v-btn': { props: ['disabled'], template: '<button :disabled="disabled"><slot /></button>' },
                'v-dialog': { props: ['modelValue'], template: '<section v-if="modelValue" role="dialog"><slot /></section>' },
                'v-list': { template: '<div><slot /></div>' },
                'v-list-item': { template: '<div><slot name="title" /><slot /></div>' },
                'v-divider': true, 'v-icon': true, 'v-chip': true, 'v-switch': true, 'v-checkbox': true,
                'v-textarea': true,
                SearchField: true, Pagination: true, FileUpload: true, TeachersListImportDialog: true,
            },
        },
    }
}

describe('Account öffnen in Benutzeransichten', () => {
    it('requires a superadmin, an active account with another ID, and no active takeover', async () => {
        const { global, admin } = await setup('/admin/users/all_users')
        const wrapper = mount(ImpersonateAccountButton, { props: { account: target }, global })
        try {
            expect(wrapper.get('button').text()).toBe('Account öffnen')
            for (const account of [{ ...target, id: actor.id }, { ...target, is_active: false }, { ...target, id: null }]) {
                await wrapper.setProps({ account })
                expect(wrapper.find('button').exists()).toBe(false)
            }
            await wrapper.setProps({ account: target })
            admin.config.roles = ['admin']
            await flushPromises()
            expect(wrapper.find('button').exists()).toBe(false)
            admin.config.roles = ['super_admin']
            admin.config.impersonation.is_impersonating = true
            await flushPromises()
            expect(wrapper.find('button').exists()).toBe(false)
            expect(admin.startImpersonation).not.toHaveBeenCalled()
        } finally { wrapper.unmount() }
    })

    it.each([
        { component: Users, path: '/admin/settings', panel: 'users', getStore: useUserStore, list: 'users', selected: 'selected_users', dialog: 'Benutzer ändern' },
        { component: Teachers, path: '/admin/teaching/administration', panel: 'teachers', getStore: useTeacherStore, list: 'teachers', selected: 'selected_teachers', dialog: 'Lehrer:in ändern' },
    ])('starts the exact selected account and restores its detail in $path', async ({ component, path, panel, getStore, list, selected, dialog }) => {
        const origin = path + '?panel=' + panel + '#list'
        const { global, admin, pinia } = await setup(path, origin)
        const store = getStore(pinia) as any
        store.editDetails?.mockResolvedValue({ ...target, roles: [...target.roles] })
        store[list] = [{ ...target, id: 41, last_name: 'Anderes Konto' }, target]
        store.meta = { current_page: 2, total: 45 }
        store.search_string = 'Testkonto'
        const wrapper = mount(component, { global })
        let returnUrl = ''
        try {
            await flushPromises()
            store[selected] = [target.id]
            await flushPromises()
            const button = () => wrapper.findAll('button').find(item => item.text() === 'Ändern')!
            await wrapper.getComponent(ImpersonateAccountButton).get('button').trigger('click')
            expect(admin.startImpersonation).toHaveBeenLastCalledWith(42, {
                openAccount: true, returnUrl: path + '?panel=' + panel + '&account=42&account_page=2&account_search=Testkonto#list',
            })
            await button().trigger('click')
            const openDialog = wrapper.get('[role="dialog"]')
            expect(openDialog.text()).toContain(dialog)
            await openDialog.findAll('button').find(item => item.text() === 'Account öffnen')!.trigger('click')
            const lastCall = vi.mocked(admin.startImpersonation).mock.lastCall!
            expect(lastCall[0]).toBe(42)
            returnUrl = lastCall[1].returnUrl
            expect(returnUrl).toContain('account_detail=1')
        } finally { wrapper.unmount() }

        const returned = await setup(path, returnUrl)
        const returnedStore = getStore(returned.pinia) as any
        returnedStore.editDetails?.mockResolvedValue({ ...target, roles: [...target.roles] })
        returnedStore[list] = store[list]
        const reopened = mount(component, { global: returned.global })
        try {
            await flushPromises()
            expect(returnedStore.search_string).toBe('Testkonto')
            expect(returnedStore.index).toHaveBeenCalledWith(2)
            expect(returnedStore[selected]).toEqual([42])
            expect(reopened.get('[role="dialog"]').text()).toContain(dialog)
            expect(reopened.findAllComponents(ImpersonateAccountButton).at(-1)?.props('account')).toMatchObject({ id: 42 })
        } finally { reopened.unmount() }
    })

    it('uses the linked user ID for a timetable roster item and omits unlinked records', async () => {
        const path = '/admin/students-timetables'
        const { global, admin, pinia } = await setup(path, path + '?panel=teachers')
        const roster = useStudentsTimetablesTeachersListStore(pinia)
        roster.teachers = [
            { ...target, id: 99, user_id: 42 },
            { ...target, id: 100, user_id: null, last_name: 'Ohne Konto' },
            { ...target, id: 101, user_id: 43, is_active: false, last_name: 'Gesperrt' },
        ] as never
        const wrapper = mount(TimetableTeachers, { global })
        try {
            await flushPromises()
            const buttons = wrapper.findAll('button').filter(item => item.text() === 'Account öffnen')
            expect(buttons).toHaveLength(1)
            await buttons[0].trigger('click')
            expect(admin.startImpersonation).toHaveBeenCalledExactlyOnceWith(42, {
                openAccount: true, returnUrl: path + '?panel=teachers',
            })
        } finally { wrapper.unmount() }
    })

    it('opens the actual registration account and restores the register, filter and page', async () => {
        const path = '/admin/register_system/details'
        const origin = path + '#users'
        const buildView = async (url: string, registerId = 19) => {
            const { admin, global, pinia } = await setup(path, url)
            admin.selected_register = { id: registerId, schoolyear_id: 1, is_active: true } as never
            const store = useRegisterUserStore(pinia)
            store.register_users = [target, { ...target, id: actor.id }, { ...target, id: 43, is_active: false }] as never
            store.meta = { current_page: 2, total: 45 } as never
            Object.assign(global.stubs, {
                AdminPageHeader: true, Overview: true, MainMenu: true, DatesWithMenu: true,
                'v-container': { template: '<main><slot /></main>' },
                'v-list-item': { template: '<div><slot name="title" /><slot name="append" /></div>' },
            })
            return { admin, store, wrapper: mount(RegisterDetails, { global }) }
        }

        const initial = await buildView(origin)
        const destination = path + '?account=42&account_page=2&account_search=Testkonto&register_accounts=19#users'
        try {
            initial.admin.main_menu = 'register_users'
            await flushPromises()
            initial.store.search_string = 'Testkonto'
            await flushPromises()
            const buttons = initial.wrapper.findAll('button').filter(item => item.text() === 'Account öffnen')
            expect(buttons).toHaveLength(1)
            await buttons[0].trigger('click')
            expect(initial.admin.startImpersonation).toHaveBeenCalledExactlyOnceWith(42, {
                openAccount: true, returnUrl: destination,
            })
        } finally { initial.wrapper.unmount() }

        const returned = await buildView(destination)
        try {
            await flushPromises()
            expect(returned.admin.main_menu).toBe('register_users')
            expect(returned.store.register_id).toBe(19)
            expect(returned.store.search_string).toBe('Testkonto')
            expect(returned.store.index).toHaveBeenCalledExactlyOnceWith(2)
            returned.admin.config.roles = ['register_admin']
            await flushPromises()
            expect(returned.wrapper.findAll('button').filter(item => item.text() === 'Account öffnen')).toHaveLength(0)
        } finally { returned.wrapper.unmount() }

        const otherRegister = await buildView(destination, 20)
        try {
            expect(otherRegister.admin.main_menu).not.toBe('register_users')
            expect(otherRegister.store.index).not.toHaveBeenCalled()
        } finally { otherRegister.wrapper.unmount() }
    })

    it('opens the exact school account from the course student detail and returns to that student', async () => {
        const path = '/admin/teaching/overview'
        const { global, admin, pinia } = await setup(path, path + '?course=7&panel=students#list')
        const courseStore = useCourseStore(pinia)
        const student = { ...target, id: 901, user_id: 42, course_student_id: 31 }
        const course = { id: 7, students_info: [{ ...student, id: 42, user_id: 99 }, student] }
        courseStore.selected_course = course as never
        courseStore.selected_course_student = student as never
        Object.assign(global.stubs, {
            ItsGridBox: { template: '<div><slot name="header-actions" /></div>' },
            CourseStudentIndicators: true, CourseStudentNotes: true, WorkEvaluationPdf: true,
            'v-alert': true, 'v-btn-toggle': true, 'v-card-actions': true, 'v-card-title': true,
            'v-date-input': true, 'v-list-item-title': true, 'v-menu': true, 'v-spacer': true,
            'v-text-field': true, 'v-textarea': true,
        })
        const wrapper = mount(CourseStudent, { global })
        try {
            await flushPromises()
            const button = wrapper.getComponent(ImpersonateAccountButton)
            await button.get('button').trigger('click')
            const returnUrl = path + '?course=7&panel=students&student_account=42#list'
            expect(admin.startImpersonation).toHaveBeenCalledExactlyOnceWith(42, {
                openAccount: true, teachingCourseId: 7, returnUrl,
            })
            const route = { query: { course: '7', panel: 'students', student_account: '42' } }
            const context = { $route: route, selected_course_student: null, action_2: '' }
            const restore = (CourseOverview as any).methods.restoreReturnedStudent
            restore.call(context, { ...course, id: 8 })
            expect(context.selected_course_student).toBeNull()
            restore.call(context, course)
            expect(context.selected_course_student).toBe(student)
            expect(context.action_2).toBe('course_student_view')
            courseStore.selected_course_student = { ...student, is_active: false } as never
            await flushPromises()
            expect(button.find('button').exists()).toBe(false)
        } finally { wrapper.unmount() }

    })
})
