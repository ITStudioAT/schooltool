import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia } from 'pinia'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import RegisterPage from '@/pages/homepage/register/Register.vue'
import StudentPage from '@/pages/homepage/student/Student.vue'
import ParentAccessPanel from '@/pages/homepage/student/components/ParentAccessPanel.vue'
import StudentNavigationDrawer from '@/pages/homepage/student/components/StudentNavigationDrawer.vue'
import { studentLoginReturn } from '@/pages/homepage/student/studentTasksNavigation'

describe('code login availability guards', () => {
    it('returns to the selected tutoring board and refuses arbitrary return destinations', () => {
        expect(studentLoginReturn({ next: 'nachhilfe', school: 'Süd', layout: '2027', token: 'discard' })).toEqual({
            path: '/homepage/nachhilfe', query: { school: 'Süd', layout: '2027' },
        })
        expect(studentLoginReturn({ next: '//outside.example', school: 'Süd' })).toBe('/student/overview')
        expect(studentLoginReturn({ next: 'nachhilfe', school: ['A', 'B'] })).toBe('/student/overview')
        for (const offer of ['new', '15']) {
            expect(studentLoginReturn({ next: 'nachhilfe', school: 'ABC', offer })).toEqual({
                path: '/homepage/nachhilfe', query: { school: 'ABC', offer },
            })
        }
        expect(studentLoginReturn({ next: 'nachhilfe', school: 'ABC', offer: '//outside.example' })).toEqual({
            path: '/homepage/nachhilfe', query: { school: 'ABC' },
        })
    })

    it('returns to the task selection after login without carrying the former test link', () => {
        expect(studentLoginReturn({ panel: 'tasks', course: '22', access: 'former-test' })).toBe('/student/overview?panel=tasks&course=22')
        expect(studentLoginReturn({ panel: 'tasks', course: '//outside.example' })).toBe('/student/overview?panel=tasks')
    })

    it('register page marks code login unavailable when queue is down', () => {
        const isCodeLoginAvailable = (RegisterPage as any).computed.isCodeLoginAvailable.call({
            config: { health: { queue_working: false } },
        })

        expect(isCodeLoginAvailable).toBe(false)
    })

    it('student page blocks continueWithoutPassword when queue is down', async () => {
        const loginStepEmail = vi.fn()
        const context: Record<string, any> = {
            isCodeLoginAvailable: false,
            studentStore: {
                loginStepEmail,
            },
        }

        await (StudentPage as any).methods.continueWithoutPassword.call(context)

        expect(loginStepEmail).not.toHaveBeenCalled()
    })

    it('student page blocks submitCode when queue is down', async () => {
        const loginStepCode = vi.fn()
        const context: Record<string, any> = {
            isCodeLoginAvailable: false,
            canSubmitCode: true,
            studentStore: {
                loginStepCode,
            },
            data: {},
        }

        await (StudentPage as any).methods.submitCode.call(context)

        expect(loginStepCode).not.toHaveBeenCalled()
    })

    it('student page preselects the school from the login URL', () => {
        const componentPath = resolve(process.cwd(), 'resources/js/pages/homepage/student/Student.vue')
        const source = readFileSync(componentPath, 'utf8')

        expect(source).toContain("const schoolShortName = String(this.$route.query.school || '').trim()")
        expect(source).toContain('const selectedSchoolFromUrl = schoolShortName')
        expect(source).toContain('this.selected_school_id = selectedSchoolFromUrl.id')
        expect(source).toContain('this.school = selectedSchoolFromUrl')
    })

    it('student page opens child selection after a parent code is verified', async () => {
        const context: Record<string, any> = {
            isCodeLoginAvailable: true,
            canSubmitCode: true,
            data: { login_code: '123456' },
            login_step: 'code_sent',
            selected_parent_student_id: 99,
            studentStore: {
                data: { status: 'select_student' },
                loginStepCode: vi.fn().mockResolvedValue(true),
            },
        }

        await (StudentPage as any).methods.submitCode.call(context)

        expect(context.login_step).toBe('select_student')
        expect(context.selected_parent_student_id).toBeNull()
    })

    it('student page submits the selected child and opens the overview', async () => {
        const push = vi.fn()
        const loginStepParentStudent = vi.fn().mockResolvedValue(true)
        const context: Record<string, any> = {
            selected_parent_student_id: 42,
            studentStore: {
                data: { status: 'login_ok' },
                loginStepParentStudent,
            },
            $router: { push },
        }

        await (StudentPage as any).methods.submitParentStudent.call(context)

        expect(loginStepParentStudent).toHaveBeenCalledWith(42)
        expect(push).toHaveBeenCalledWith('/student/overview')
    })

    it('student drawer hides password changes for parent viewers', () => {
        const componentPath = resolve(
            process.cwd(),
            'resources/js/pages/homepage/student/components/StudentNavigationDrawer.vue',
        )
        const source = readFileSync(componentPath, 'utf8')

        expect(source).toContain("viewer_type !== 'parent' && currentRoute !== 'password'")
    })

    it('student drawer lets a parent return to child selection', () => {
        const push = vi.fn()
        const context: Record<string, any> = {
            drawerModel: true,
            $router: { push },
        }

        ;(StudentNavigationDrawer as any).methods.handleParentStudentChange.call(context)

        expect(context.drawerModel).toBe(false)
        expect(push).toHaveBeenCalledWith({ path: '/student', query: { select_child: '1' } })
    })

    it('student drawer returns to subjects and closes the menu', () => {
        const push = vi.fn()
        const context: Record<string, any> = {
            drawerModel: true,
            $router: { push },
        }

        ;(StudentNavigationDrawer as any).methods.handleCoursesView.call(context)

        expect(context.drawerModel).toBe(false)
        expect(push).toHaveBeenCalledWith('/student/overview')
    })

    it('parent access panel offers child selection directly', () => {
        const push = vi.fn()

        ;(ParentAccessPanel as any).methods.changeChild.call({ $router: { push } })

        expect(push).toHaveBeenCalledWith({ path: '/student', query: { select_child: '1' } })
    })

    it('student pages display the parent access panel outside the navigation drawer', () => {
        const pagePaths = [
            'resources/js/pages/homepage/student/overview/Overview.vue',
            'resources/js/pages/homepage/student/overview/myCourse/MyCourse.vue',
            'resources/js/pages/homepage/student/profile/Profile.vue',
        ]

        pagePaths.forEach((pagePath) => {
            const source = readFileSync(resolve(process.cwd(), pagePath), 'utf8')

            expect(source).toContain('<ParentAccessPanel />')
        })
    })

    it('student page reloads and preselects eligible children when a parent switches child', async () => {
        const selectSchool = vi.fn(function (this: Record<string, any>) {
            this.school = { id: 5 }
        })
        const context: Record<string, any> = {
            studentStore: {
                data: {
                    school_id: 5,
                    selected_student_import_id: 77,
                    students: [{ id: 77, name: 'Anna Adler' }, { id: 88, name: 'Berta Bauer' }],
                },
                loadParentStudents: vi.fn().mockResolvedValue(true),
                loadConfig: vi.fn().mockResolvedValue(true),
            },
            school: null,
            login_step: 'email',
            selected_parent_student_id: null,
            selectSchool,
        }

        const opened = await (StudentPage as any).methods.openParentStudentSelection.call(context)

        expect(opened).toBe(true)
        expect(selectSchool).toHaveBeenCalledWith(5)
        expect(context.login_step).toBe('select_student')
        expect(context.selected_parent_student_id).toBe(77)
    })

    it('does not register a tutoring login alongside the remaining public logins', () => {
        const source = readFileSync(resolve(process.cwd(), 'resources/routes/homepage.js'), 'utf8')

        expect(source).not.toContain('/homepage/tutoring')
        expect(source).toContain("path: '/homepage/register'")
        expect(source).toContain("path: '/student'")
        expect(source).toContain("path: '/students-timetables'")
    })
})

describe('student login entry presentation', () => {
    const school = { id: 7, long_name: 'Beispielschule Süd', short_name: 'BSA' }
    const mountedWrappers: Array<ReturnType<typeof mount>> = []

    afterEach(() => {
        mountedWrappers.splice(0).forEach((wrapper) => wrapper.unmount())
        document.querySelector('meta[name="schooltool-local-admin-login-v4"]')?.remove()
        vi.unstubAllGlobals()
    })

    async function renderStudentLogin({
        version,
        homepageDesignEnabled,
        query = {},
        withPreviewMeta = false,
        schools = [school],
    }: {
        version?: string
        homepageDesignEnabled: boolean
        query?: Record<string, string>
        withPreviewMeta?: boolean
        schools?: Array<typeof school>
    }) {
        if (withPreviewMeta) {
            const marker = document.createElement('meta')
            marker.name = 'schooltool-local-admin-login-v4'
            marker.content = 'enabled'
            document.head.append(marker)
        }

        const axiosMock = {
            get: vi.fn((url: string) => {
                if (url === '/api/homepage/student/user') {
                    return Promise.reject({ response: { status: 401, data: {} } })
                }
                if (url === '/api/homepage/student/config') {
                    return Promise.resolve({
                        data: {
                            schools,
                            homepage_design_enabled: homepageDesignEnabled,
                            config: {
                                schooltool: {
                                    version,
                                    teaching_max_schools_shown: 20,
                                },
                            },
                            health: { queue_working: true },
                        },
                    })
                }
                return Promise.reject(new Error(`Unexpected student request: ${url}`))
            }),
            post: vi.fn(),
        }
        vi.stubGlobal('axios', axiosMock)

        const router = createRouter({
            history: createMemoryHistory(),
            routes: [
                { path: '/homepage/student', component: StudentPage },
                { path: '/', component: { template: '<div />' } },
            ],
        })
        await router.push({ path: '/homepage/student', query })
        await router.isReady()

        const wrapper = mount(StudentPage, {
            global: {
                plugins: [createPinia(), router],
                stubs: { 'v-otp-input': true },
            },
        })
        mountedWrappers.push(wrapper)
        await flushPromises()

        return { wrapper, router, axiosMock }
    }

    function expectNoAuthRequest(axiosMock: { get: ReturnType<typeof vi.fn>; post: ReturnType<typeof vi.fn> }) {
        expect(axiosMock.get.mock.calls.map(([url]) => url).sort()).toEqual([
            '/api/homepage/student/config',
            '/api/homepage/student/user',
        ])
        expect(axiosMock.post).not.toHaveBeenCalled()
    }

    function expectSingleEmailForm(wrapper: ReturnType<typeof mount>) {
        expect(wrapper.findAll('[data-testid="student-login-email"]')).toHaveLength(1)
        expect(wrapper.findAll('[data-testid="student-login-continue-password"]')).toHaveLength(1)
        expect(wrapper.findAll('[data-testid="student-login-continue-code"]')).toHaveLength(1)
    }

    function expectHistoricalLightEntry(wrapper: ReturnType<typeof mount>) {
        expect(wrapper.classes()).toEqual(expect.arrayContaining(['school-entry', 'student-entry']))
        expect(wrapper.classes()).not.toContain('student-entry--lichtglas')
        expect(wrapper.attributes('data-user-preview-layout')).toBeUndefined()
        expect(wrapper.find('.school-entry-header').exists()).toBe(true)
        expect(wrapper.find('.lichtglas').exists()).toBe(false)
        expect(wrapper.find('.hero').exists()).toBe(false)
        expect(wrapper.find('.student-entry-login-head').exists()).toBe(true)
        expect(wrapper.find('.school-selected').exists()).toBe(false)

        const hero = wrapper.get('.student-entry-hero.school-entry-hero--compact')
        expect(hero.get('h1').text()).toBe('Unterricht')
        expectSingleEmailForm(wrapper)

        const emailInput = wrapper.get('[data-testid="student-login-email"]')
        expect(hero.element.compareDocumentPosition(emailInput.element) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
    }

    it.each([
        ['3.59.4', true, 'historical'],
        ['3.59.4', false, 'stock'],
        ['4.0.0', true, 'lichtglas'],
        ['4.2.1', true, 'lichtglas'],
        ['4.0.0', false, 'stock'],
        [undefined, true, 'historical'],
        [undefined, false, 'stock'],
        ['x.x.x', true, 'historical'],
    ])(
        'renders pre-login student entry for version %s with design flag %s as %s',
        async (version, homepageDesignEnabled, variant) => {
            const { wrapper, router, axiosMock } = await renderStudentLogin({
                version,
                homepageDesignEnabled,
                query: { school: 'BSA' },
            })

            expectSingleEmailForm(wrapper)
            expectNoAuthRequest(axiosMock)

            if (variant === 'lichtglas') {
                expect(wrapper.classes()).toContain('school-entry')
                expect(wrapper.find('.lichtglas--lichtglas').exists()).toBe(true)
                expect(wrapper.find('.lichtglas--2027').exists()).toBe(false)
                expect(wrapper.get('.lichtglas-panel').find('[data-testid="student-login-email"]').exists()).toBe(true)
                expect(wrapper.find('.student-entry-hero').exists()).toBe(false)
                expect(wrapper.find('.hero').exists()).toBe(false)

                await wrapper.get('.school-entry-header .school-entry-back').trigger('click')
                await flushPromises()
                expect(router.currentRoute.value.path).toBe('/')
                expect(router.currentRoute.value.query).toEqual({})
                return
            }

            if (variant === 'historical') {
                expectHistoricalLightEntry(wrapper)
                expect(wrapper.get('.student-entry-content').classes()).toContain('student-entry-content--login')
                expect(wrapper.get('.student-entry-hero .student-entry-school').text()).toContain('Beispielschule Süd')

                await wrapper.get('.school-entry-header .school-entry-back').trigger('click')
                await flushPromises()
                expect(router.currentRoute.value.path).toBe('/')
                expect(router.currentRoute.value.query).toEqual({})
                return
            }

            expect(wrapper.classes()).toEqual(expect.arrayContaining(['lernportal-page', 'student-workspace']))
            expect(wrapper.find('.school-entry-header').exists()).toBe(false)
            expect(wrapper.find('.lichtglas').exists()).toBe(false)
            expect(wrapper.find('.student-entry-hero').exists()).toBe(false)
            expect(wrapper.get('.hero-card .hero-title').text()).toBe('Unterricht')
            expect(wrapper.get('.school-selected-name').text()).toBe('Beispielschule Süd')
            expect(wrapper.find('.student-entry-login-head').exists()).toBe(false)
            expect(wrapper.get('[data-testid="student-login-continue-password"]').attributes('color')).toBe('warning')
            expect(wrapper.get('[data-testid="student-login-continue-password"]').attributes('rounded')).toBe('pill')

            await wrapper.get('.hero-card .back-btn').trigger('click')
            await flushPromises()
            expect(router.currentRoute.value.path).toBe('/')
        },
    )

    it.each([
        [
            'loopback meta without layout query enables the 2027 design on 3.x',
            true, {}, '3.59.4', true, '2027',
        ],
        [
            'layout query without loopback meta is ignored on 3.x with flag',
            false, { layout: '2027' }, '3.59.4', true, 'historical',
        ],
        [
            'layout query without loopback meta is ignored on 4.x flag off',
            false, { layout: '2027' }, '4.0.0', false, 'stock',
        ],
        ['loopback meta enables the 2027 design with the public flag off', true, {}, '4.0.0', false, '2027'],
    ])(
        'gates local previews for %s',
        async (_label, withPreviewMeta, query, version, homepageDesignEnabled, expected) => {
            const { wrapper, router, axiosMock } = await renderStudentLogin({
                version,
                homepageDesignEnabled,
                query,
                withPreviewMeta,
            })

            expectNoAuthRequest(axiosMock)
            if (expected === '2027') {
                expect(wrapper.find('.lichtglas--2027 .login-2027-art').exists()).toBe(true)
                expectSingleEmailForm(wrapper)
                await wrapper.get('.school-entry-header .school-entry-back').trigger('click')
            } else if (expected === 'historical') {
                expectHistoricalLightEntry(wrapper)
                await wrapper.get('.school-entry-header .school-entry-back').trigger('click')
            } else {
                expect(wrapper.find('.lichtglas').exists()).toBe(false)
                expect(wrapper.find('.hero-card').exists()).toBe(true)
                expect(wrapper.attributes('data-user-preview-layout')).toBeUndefined()
                await wrapper.get('.hero-card .back-btn').trigger('click')
            }

            await flushPromises()
            expect(router.currentRoute.value.path).toBe('/')
            expect(router.currentRoute.value.query).toEqual({})
        },
    )

    it('renders explicit 2027 Lichtglas only behind loopback meta and layout query and keeps preview on back link', async () => {
        const { wrapper, router, axiosMock } = await renderStudentLogin({
            version: '3.59.4',
            homepageDesignEnabled: false,
            query: { layout: '2027' },
            withPreviewMeta: true,
        })

        expect(wrapper.attributes('data-user-preview-layout')).toBe('2027')
        expect(wrapper.find('.lichtglas--2027').exists()).toBe(true)
        expect(wrapper.find('.login-2027-art').exists()).toBe(true)
        expect(wrapper.get('.lichtglas-panel').find('[data-testid="student-login-email"]').exists()).toBe(true)
        expect(wrapper.find('.student-entry-hero').exists()).toBe(false)
        expect(wrapper.find('.hero').exists()).toBe(false)
        expectSingleEmailForm(wrapper)
        expectNoAuthRequest(axiosMock)

        await wrapper.get('.school-entry-header .school-entry-back').trigger('click')
        await flushPromises()

        expect(router.currentRoute.value.path).toBe('/')
        expect(router.currentRoute.value.query).toEqual({ layout: '2027' })
    })

    it('keeps historical school selection above the single login form without duplicating auth markup', async () => {
        const schools = [
            school,
            { id: 8, long_name: 'Zweite Beispielschule', short_name: 'ZBS' },
        ]
        const { wrapper, axiosMock } = await renderStudentLogin({
            version: '3.59.4',
            homepageDesignEnabled: true,
            schools,
        })

        const hero = wrapper.get('.student-entry-hero.school-entry-hero--compact')
        const selection = wrapper.get('.school-entry-selection')
        expect(selection.find('.school-entry-card').exists()).toBe(true)
        expect(wrapper.find('.schools-cover').exists()).toBe(false)
        expect(wrapper.find('.lichtglas').exists()).toBe(false)
        expect(hero.element.compareDocumentPosition(selection.element) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
        expect(wrapper.find('[data-testid="student-login-email"]').exists()).toBe(false)
        expect(wrapper.get('.student-entry-content').classes()).not.toContain('student-entry-content--login')

        await wrapper.findAll('.school-entry-card')[1].trigger('click')
        await flushPromises()

        expect(wrapper.find('.school-entry-selection').exists()).toBe(false)
        expectSingleEmailForm(wrapper)
        expectNoAuthRequest(axiosMock)
    })

    it('keeps stock school selection cards when the design flag is off on version 4', async () => {
        const schools = [
            school,
            { id: 8, long_name: 'Zweite Beispielschule', short_name: 'ZBS' },
        ]
        const { wrapper, axiosMock } = await renderStudentLogin({
            version: '4.0.0',
            homepageDesignEnabled: false,
            schools,
        })

        expect(wrapper.classes()).toContain('lernportal-page')
        expect(wrapper.find('.hero-card').exists()).toBe(true)
        expect(wrapper.find('.schools-cover').exists()).toBe(true)
        expect(wrapper.find('.school-entry-selection').exists()).toBe(false)
        expect(wrapper.find('.lichtglas').exists()).toBe(false)
        expect(wrapper.find('[data-testid="student-login-email"]').exists()).toBe(false)
        expectNoAuthRequest(axiosMock)
    })
})
