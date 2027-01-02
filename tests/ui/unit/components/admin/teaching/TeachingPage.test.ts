import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import Teaching from '@/pages/admin/teaching/Teaching.vue'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useSchoolStore } from '@/stores/admin/SchoolStore'
import { useCourseStore } from '@/stores/admin/teaching/CourseStore'
import { useSchoolHourStore } from '@/stores/admin/teaching/SchoolHourStore'

vi.mock('@/stores/admin/AdminStore', () => ({
    useAdminStore: vi.fn(),
}))

vi.mock('@/stores/admin/SchoolStore', () => ({
    useSchoolStore: vi.fn(),
}))

vi.mock('@/stores/admin/teaching/CourseStore', () => ({
    useCourseStore: vi.fn(),
}))

vi.mock('@/stores/admin/teaching/SchoolHourStore', () => ({
    useSchoolHourStore: vi.fn(),
}))

describe('Teaching page navigation', () => {
    it('treats a selected curriculum as a detail page until the route returns to the list', () => {
        const isCurriculumDetail = (Teaching as any).computed.isCurriculumDetail
        const context = {
            curriculaEnabled: true,
            main_action: 'curricula',
            $route: { query: { curriculum: '5' } },
        }

        expect(isCurriculumDetail.call(context)).toBe(true)
        expect(isCurriculumDetail.call({ ...context, main_action: 'search' })).toBe(false)
        expect(isCurriculumDetail.call({ ...context, $route: { query: {} } })).toBe(false)
    })

    it('removes the curricula menu and redirects direct navigation when disabled', () => {
        const methods = (Teaching as any).methods
        const computed = (Teaching as any).computed
        const context = {
            config: { roles: ['teacher'], user: { teaching_curricula_enabled: false } },
            curriculaEnabled: false,
            hasAnyRole: methods.hasAnyRole,
            normalizedSection: methods.normalizedSection,
            main_action: 'curricula',
            $router: { replace: vi.fn() },
        }

        expect(computed.curriculaEnabled.call(context)).toBe(false)
        expect(computed.visibleNavigationItems.call(context).some((item: { key: string }) => item.key === 'curricula')).toBe(false)
        methods.syncSection.call(context, 'curricula')
        expect(context.main_action).toBe('overview')
        expect(context.$router.replace).toHaveBeenCalledWith({ path: '/admin/teaching', query: { panel: 'table' } })

        context.curriculaEnabled = true
        expect(computed.visibleNavigationItems.call(context).some((item: { key: string }) => item.key === 'curricula')).toBe(true)
    })

    beforeEach(() => {
        vi.mocked(useAdminStore).mockReset()
        vi.mocked(useSchoolStore).mockReset()
        vi.mocked(useCourseStore).mockReset()
        vi.mocked(useSchoolHourStore).mockReset()
    })

    it('loads only courses and school hours on beforeMount', async () => {
        const adminStoreMock = { config: {} }
        const schoolStoreMock = {
            loadHopperAccounts: vi.fn().mockResolvedValue([]),
        }
        const courseStoreMock = {
            courses: [],
            index: vi.fn().mockResolvedValue(true),
        }
        const schoolHourStoreMock = {
            school_hours: [],
            index: vi.fn().mockResolvedValue(true),
        }

        vi.mocked(useAdminStore).mockReturnValue(adminStoreMock as never)
        vi.mocked(useSchoolStore).mockReturnValue(schoolStoreMock as never)
        vi.mocked(useCourseStore).mockReturnValue(courseStoreMock as never)
        vi.mocked(useSchoolHourStore).mockReturnValue(schoolHourStoreMock as never)

        const ctx: Record<string, unknown> = {
            ensureCourseStore: (Teaching as any).methods.ensureCourseStore,
        }
        await (Teaching as any).beforeMount.call(ctx)

        expect(ctx.adminStore).toBe(adminStoreMock)
        expect(ctx.schoolStore).toBe(schoolStoreMock)
        expect(schoolStoreMock.loadHopperAccounts).not.toHaveBeenCalled()
        expect(courseStoreMock.index).toHaveBeenCalledTimes(1)
        expect(schoolHourStoreMock.index).toHaveBeenCalledTimes(1)
    })

    it('loads independent teaching page data concurrently', async () => {
        let resolveCourses: () => void = () => {}
        const coursesPromise = new Promise<void>((resolve) => {
            resolveCourses = resolve
        })
        const schoolStoreMock = {
            loadHopperAccounts: vi.fn(),
        }
        const courseStoreMock = {
            courses: [],
            index: vi.fn().mockReturnValue(coursesPromise),
        }
        const schoolHourStoreMock = {
            school_hours: [],
            index: vi.fn().mockResolvedValue(true),
        }

        vi.mocked(useAdminStore).mockReturnValue({ config: {} } as never)
        vi.mocked(useSchoolStore).mockReturnValue(schoolStoreMock as never)
        vi.mocked(useCourseStore).mockReturnValue(courseStoreMock as never)
        vi.mocked(useSchoolHourStore).mockReturnValue(schoolHourStoreMock as never)

        const ctx: Record<string, unknown> = {
            ensureCourseStore: (Teaching as any).methods.ensureCourseStore,
        }
        const beforeMountPromise = (Teaching as any).beforeMount.call(ctx)

        expect(schoolStoreMock.loadHopperAccounts).not.toHaveBeenCalled()
        expect(courseStoreMock.index).toHaveBeenCalledTimes(1)
        expect(schoolHourStoreMock.index).toHaveBeenCalledTimes(1)

        resolveCourses()
        await beforeMountPromise
    })

    it('skips loading courses and school hours when already present', async () => {
        const adminStoreMock = { config: {} }
        const schoolStoreMock = {
            loadHopperAccounts: vi.fn().mockResolvedValue([]),
        }
        const courseStoreMock = {
            courses: [{ id: 7 }],
            index: vi.fn(),
        }
        const schoolHourStoreMock = {
            school_hours: [{ id: 3 }],
            index: vi.fn(),
        }

        vi.mocked(useAdminStore).mockReturnValue(adminStoreMock as never)
        vi.mocked(useSchoolStore).mockReturnValue(schoolStoreMock as never)
        vi.mocked(useCourseStore).mockReturnValue(courseStoreMock as never)
        vi.mocked(useSchoolHourStore).mockReturnValue(schoolHourStoreMock as never)

        const ctx: Record<string, unknown> = {
            ensureCourseStore: (Teaching as any).methods.ensureCourseStore,
        }
        await (Teaching as any).beforeMount.call(ctx)

        expect(ctx.adminStore).toBe(adminStoreMock)
        expect(ctx.schoolStore).toBe(schoolStoreMock)
        expect(schoolStoreMock.loadHopperAccounts).not.toHaveBeenCalled()
        expect(courseStoreMock.index).not.toHaveBeenCalled()
        expect(schoolHourStoreMock.index).not.toHaveBeenCalled()
    })

    it('builds role-based navigation items', () => {
        const ctx = {
            config: {
                roles: ['teacher'],
                selected_schoolyear: { name: '2025/26' },
            },
            hasAnyRole(requiredRoles: string[]) {
                return (Teaching as any).methods.hasAnyRole.call(this, requiredRoles)
            },
            selectedSchoolyearLabel: '2025/26',
        }

        const items = (Teaching as any).computed.visibleNavigationItems.call(ctx)

        expect(items.map((item: { key: string }) => item.key)).toEqual([
            'overview',
            'search',
            'webuntis',
            'curricula',
            'reports',
            'settings',
            'display',
        ])
        expect(items.slice(0, 3).map((item: { label: string }) => item.label)).toEqual(['Unterricht', 'Suche', 'WebUntis'])
        expect(items.find((item: { key: string }) => item.key === 'settings')).toMatchObject({
            icon: 'mdi-cog-outline',
            label: 'Einstellungen',
        })
        expect(items.every((item: object) => !('meta' in item))).toBe(true)
    })

    it('shows the teaching settings in admin navigation', () => {
        const ctx = {
            canManageTeachingAdministration: true,
            config: {
                roles: ['teaching_admin'],
                selected_schoolyear: { name: '2025/26' },
            },
            hasAnyRole(requiredRoles: string[]) {
                return (Teaching as any).methods.hasAnyRole.call(this, requiredRoles)
            },
            selectedSchoolyearLabel: '2025/26',
        }

        const items = (Teaching as any).computed.visibleNavigationItems.call(ctx)

        expect(items.map((item: { key: string }) => item.key)).toEqual([
            'overview',
            'search',
            'webuntis',
            'curricula',
            'reports',
            'settings',
            'display',
            'administration',
        ])
    })

    it('updates the reports menu when the saved calculations preference changes', () => {
        const context = {
            config: { roles: ['teacher'], user: { teaching_calculations_enabled: false } },
            hasAnyRole: (Teaching as any).methods.hasAnyRole,
        }
        const visibleItems = () => (Teaching as any).computed.visibleNavigationItems.call(context)
            .map((item: { key: string }) => item.key)

        expect(visibleItems()).not.toContain('reports')
        expect(visibleItems()).toContain('display')

        context.config.user.teaching_calculations_enabled = true
        expect(visibleItems()).toContain('reports')
    })

    it.each([
        ['admin', true],
        ['super_admin', true],
        ['teaching_admin', true],
        ['teacher', false],
        ['register_admin', false],
    ])('restricts the Admin menu for role %s', (role, allowed) => {
        const methods = (Teaching as any).methods
        const computed = (Teaching as any).computed
        const context = {
            config: { roles: [role] },
            hasAnyRole: methods.hasAnyRole,
            canManageTeachingAdministration: false,
        }
        context.canManageTeachingAdministration = computed.canManageTeachingAdministration.call(context)
        const items = computed.visibleNavigationItems.call(context)
        const keys = items.map((item: { key: string }) => item.key)

        expect(context.canManageTeachingAdministration).toBe(allowed)
        expect(keys.includes('administration')).toBe(allowed)
        if (allowed) {
            expect(keys.slice(-3)).toEqual(['settings', 'display', 'administration'])
        }
    })

    it.each(['initial', 'changed'])('rejects an unauthorized %s Admin URL', (navigation) => {
        const methods = (Teaching as any).methods
        const context = {
            main_action: 'administration',
            canManageTeachingAdministration: false,
            $route: { params: { section: 'administration' } },
            $router: { replace: vi.fn() },
            normalizedSection: methods.normalizedSection,
            syncSection: methods.syncSection,
        }

        if (navigation === 'initial') {
            ;(Teaching as any).created.call(context)
        } else {
            ;(Teaching as any).watch['$route.params.section'].call(context, 'administration')
        }

        expect(context.main_action).toBe('overview')
        expect(context.$router.replace).toHaveBeenCalledWith({ path: '/admin/teaching', query: { panel: 'table' } })
    })

    it('opens the Lehrer submenu with a clean panel query', () => {
        const context = {
            canManageTeachingAdministration: true,
            main_action: 'settings',
            $route: { query: { panel: 'basic' } },
            $router: { replace: vi.fn() },
        }

        ;(Teaching as any).methods.navigateTo.call(context, 'administration')

        expect(context.main_action).toBe('administration')
        expect(context.$router.replace).toHaveBeenCalledWith({
            path: '/admin/teaching/administration',
            query: { panel: 'teachers' },
        })
    })

    it('rejects Admin navigation when the role is missing', () => {
        const context = {
            canManageTeachingAdministration: false,
            main_action: 'settings',
            $router: { replace: vi.fn() },
        }

        ;(Teaching as any).methods.navigateTo.call(context, 'administration')

        expect(context.main_action).toBe('settings')
        expect(context.$router.replace).not.toHaveBeenCalled()
    })

    it('leaves Admin when its access role is removed', () => {
        const methods = (Teaching as any).methods
        const context = {
            main_action: 'administration',
            canManageTeachingAdministration: false,
            normalizedSection: methods.normalizedSection,
            syncSection: methods.syncSection,
            $router: { replace: vi.fn() },
        }

        ;(Teaching as any).watch.canManageTeachingAdministration.call(context, false)

        expect(context.main_action).toBe('overview')
        expect(context.$router.replace).toHaveBeenCalledOnce()
    })

    it('opens the teaching table URL from the Unterricht navigation item', () => {
        const routerReplace = vi.fn()
        const resetTeachingOverviewSelection = vi.fn()
        const ctx = {
            isNavigationLocked: false,
            main_action: 'search',
            $router: { replace: routerReplace },
            resetTeachingOverviewSelection,
            openTeachingTable: (Teaching as any).methods.openTeachingTable,
        }

        ;(Teaching as any).methods.handleNavigation.call(ctx, 'overview')

        expect(resetTeachingOverviewSelection).toHaveBeenCalledOnce()
        expect(ctx.main_action).toBe('overview')
        expect(routerReplace).toHaveBeenCalledWith({
            path: '/admin/teaching',
            query: { panel: 'table' },
        })
    })

    it('opens a selected course in the table view', () => {
        const routerReplace = vi.fn().mockResolvedValue(undefined)
        const course = { id: 16, title: 'Mathematik' }
        const ctx = {
            selected_course: null,
            selected_course_id: null,
            selected_courseDate: { id: 44 },
            isStudentDetailActive: false,
            $route: { query: {} },
            $router: { replace: routerReplace },
        }

        ;(Teaching as any).methods.handleCourseSelect.call(ctx, course)

        expect(ctx.selected_course).toBe(course)
        expect(ctx.selected_course_id).toBe(16)
        expect(ctx.selected_courseDate).toBeNull()
        expect(routerReplace).toHaveBeenCalledWith({
            query: { course: '16', panel: 'table' },
        })
    })

    it('forwards V4 course picker changes to course selection without resetting the same course', () => {
        const handleCourseSelect = vi.fn()
        const courses = [{ id: 16, title: 'Mathematik' }, { id: 21, title: 'Deutsch' }]
        const ctx = {
            selected_course: courses[0],
            displayedCourses: courses,
            isNavigationLocked: false,
            isStudentDetailActive: false,
            handleCourseSelect,
        }

        ;(Teaching as any).methods.handleCoursePickerChange.call(ctx, { target: { value: '16' } })
        expect(handleCourseSelect).not.toHaveBeenCalled()

        ;(Teaching as any).methods.handleCoursePickerChange.call(ctx, { target: { value: '21' } })
        expect(handleCourseSelect).toHaveBeenCalledTimes(1)
        expect(handleCourseSelect).toHaveBeenCalledWith(courses[1])

        handleCourseSelect.mockClear()
        ctx.isNavigationLocked = true
        ;(Teaching as any).methods.handleCoursePickerChange.call(ctx, { target: { value: '16' } })
        expect(handleCourseSelect).not.toHaveBeenCalled()
    })

    it('keeps legacy course buttons outside V4 courses and wires V4 head slots to existing handlers', () => {
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/Teaching.vue'), 'utf8')
        expect(source).toContain('v-if="main_action === \'overview\' && !v4TeachingCourse"')
        expect(source).toContain('#course-picker')
        expect(source).toContain('#course-actions')
        expect(source).toContain('aria-label="Kurs"')
        expect(source).toContain('data-testid="teaching-course-back"')
        expect(source).toContain('@click="handleCourseClear"')
        expect(source).toContain('@change="handleCoursePickerChange"')
        expect(source).toContain('@click="handleEditCourse"')
        expect(source).toContain('@click="show_delete_confirm = true"')
        expect(source).toContain('courseStore?.courseHasProblems(course)')
    })

    it('does not aggregate courses without a selected teaching context', () => {
        const ctx = {
            lessonContextKey: null,
            courses: [{ id: 1, user_id: 7 }],
        }

        expect((Teaching as any).computed.myCourses.call(ctx)).toEqual([])
    })

    it('builds the teaching header title with the active schoolyear', () => {
        const schoolyearContext = {
            config: {
                selected_schoolyear: {
                    name: 'Schuljahr 2026/27',
                    from: '2026-09-14',
                    until: '2027-07-09',
                },
            },
        }
        const selectedSchoolyearShortLabel = (Teaching as any).computed.selectedSchoolyearShortLabel.call(schoolyearContext)
        const titleContext = { selectedSchoolyearShortLabel }

        expect(selectedSchoolyearShortLabel).toBe('26/27')
        expect((Teaching as any).computed.teachingHeaderTitle.call(titleContext)).toBe('Lehrerbereich 26/27')
    })

    it('uses the plain teaching header title without a selected schoolyear', () => {
        const selectedSchoolyearShortLabel = (Teaching as any).computed.selectedSchoolyearShortLabel.call({ config: {} })
        const titleContext = { selectedSchoolyearShortLabel }

        expect(selectedSchoolyearShortLabel).toBe('')
        expect((Teaching as any).computed.teachingHeaderTitle.call(titleContext)).toBe('Lehrerbereich')
    })

    it('positions the semester marker within the active schoolyear', () => {
        const context = {
            config: {
                selected_schoolyear: {
                    from: '2026-09-01',
                    until: '2027-07-01',
                    sem_2_start: '2027-02-01',
                },
            },
        }

        const progress = (Teaching as any).computed.schoolyearSemesterStartProgress.call(context)

        expect(progress).toBeCloseTo(50.5, 2)
    })

    it('hides the semester marker when its date is missing or outside the schoolyear', () => {
        const missingDateContext = {
            config: {
                selected_schoolyear: {
                    from: '2026-09-01',
                    until: '2027-07-01',
                },
            },
        }
        const outsideSchoolyearContext = {
            config: {
                selected_schoolyear: {
                    from: '2026-09-01',
                    until: '2027-07-01',
                    sem_2_start: '2027-08-01',
                },
            },
        }

        expect((Teaching as any).computed.schoolyearSemesterStartProgress.call(missingDateContext)).toBeNull()
        expect((Teaching as any).computed.schoolyearSemesterStartProgress.call(outsideSchoolyearContext)).toBeNull()
    })

    it('shows progress for the current first semester', () => {
        const context = {
            config: {
                selected_schoolyear: {
                    from: '2026-09-01',
                    until: '2027-07-01',
                    sem_2_start: '2027-02-01',
                },
            },
            nowTs: new Date(2026, 10, 15).getTime(),
        }

        const currentSemesterStats = (Teaching as any).computed.currentSemesterStats.call(context)
        const label = (Teaching as any).computed.currentSemesterProgressLabel.call({ currentSemesterStats })

        expect(currentSemesterStats).toEqual({ semester: 1, progress: 50 })
        expect(label).toBe('1. Sem. 50% abgeschlossen')
    })

    it('shows progress for the current second semester', () => {
        const context = {
            config: {
                selected_schoolyear: {
                    from: '2026-09-01',
                    until: '2027-07-01',
                    sem_2_start: '2027-02-01',
                },
            },
            nowTs: new Date(2027, 2, 15).getTime(),
        }

        const currentSemesterStats = (Teaching as any).computed.currentSemesterStats.call(context)
        const label = (Teaching as any).computed.currentSemesterProgressLabel.call({ currentSemesterStats })

        expect(currentSemesterStats).toEqual({ semester: 2, progress: 28 })
        expect(label).toBe('2. Sem. 28% abgeschlossen')
    })

    it('opens settings through handleNavigation', () => {
        const routerReplace = vi.fn()
        const ctx = {
            isNavigationLocked: false,
            main_action: 'overview',
            settings_view_key: 0,
            $router: { replace: routerReplace },
            $route: { query: {} },
            navigateTo(section: string) {
                return (Teaching as any).methods.navigateTo.call(this, section)
            },
            openSettings: (Teaching as any).methods.openSettings,
        }

        ;(Teaching as any).methods.handleNavigation.call(ctx, 'settings')

        expect(ctx.main_action).toBe('settings')
        expect(ctx.settings_view_key).toBe(1)
        expect(routerReplace).toHaveBeenCalledWith({ path: '/admin/teaching/settings', query: {} })
    })

    it('opens Anzeige through the existing direct link and returns to regular settings', () => {
        const { computed, methods } = Teaching as any
        const routerReplace = vi.fn()
        const context = {
            isNavigationLocked: false,
            main_action: 'settings',
            settings_view_key: 0,
            $route: { query: {} },
            $router: { replace: routerReplace },
            openSettings: methods.openSettings,
            closeMobileNavigation: vi.fn(),
            handleNavigation: methods.handleNavigation,
            get activeNavigationKey() { return computed.activeNavigationKey.call(this) },
        }

        methods.selectMobileNavigation.call(context, 'display')
        expect(routerReplace).toHaveBeenLastCalledWith({ path: '/admin/teaching/settings', query: { panel: 'display' } })

        context.$route.query = { panel: 'display' }
        expect(context.activeNavigationKey).toBe('display')
        methods.selectMobileNavigation.call(context, 'settings')
        expect(routerReplace).toHaveBeenLastCalledWith({ path: '/admin/teaching/settings', query: {} })
    })

    it('does not render a redundant settings cog shortcut', () => {
        const source = readFileSync(
            resolve(process.cwd(), 'resources/js/pages/admin/teaching/Teaching.vue'),
            'utf8',
        )

        expect(source).not.toContain('class="teaching-nav__settings-btn"')
        expect(source).not.toContain('title="Unterricht-Einstellungen"')
        expect(source).toContain('@update:model-value="handleNavigation"')
    })

    it('does not navigate when controls are locked', () => {
        const routerReplace = vi.fn()
        const ctx = {
            isNavigationLocked: true,
            main_action: 'overview',
            settings_view_key: 0,
            $router: { replace: routerReplace },
            $route: { query: {} },
            navigateTo(section: string) {
                return (Teaching as any).methods.navigateTo.call(this, section)
            },
            openSettings: (Teaching as any).methods.openSettings,
        }

        ;(Teaching as any).methods.handleNavigation.call(ctx, 'search')

        expect(ctx.main_action).toBe('overview')
        expect(ctx.settings_view_key).toBe(0)
        expect(routerReplace).not.toHaveBeenCalled()
    })

    it('restores Offene Einträge from its URL and puts the default panel into a bare WebUntis URL', () => {
        const methods = (Teaching as any).methods
        const ctx = {
            main_action: 'overview',
            normalizedSection: methods.normalizedSection,
            $route: { query: {}, hash: '' },
            $router: { replace: vi.fn() },
        }

        methods.syncSection.call(ctx, 'webuntis')
        expect(ctx.main_action).toBe('webuntis')
        expect(ctx.$router.replace).toHaveBeenCalledOnce()
        expect(ctx.$router.replace).toHaveBeenCalledWith({
            path: '/admin/teaching/webuntis', query: { panel: 'open-entries' }, hash: '',
        })

        ctx.$route.query = { panel: 'open-entries' }
        methods.syncSection.call(ctx, 'webuntis')
        expect(ctx.$router.replace).toHaveBeenCalledOnce()
    })

    it.each([
        ['search', { panel: 'basic' }, { panel: 'basic' }],
        ['reports', { panel: 'basic' }, {}],
        ['webuntis', { course: '9', panel: 'table' }, { panel: 'open-entries' }],
    ])('switches to %s when unlocked', (section, fromQuery, expectedQuery) => {
        const routerReplace = vi.fn()
        const ctx = {
            isNavigationLocked: false,
            main_action: 'settings',
            settings_view_key: 0,
            $router: { replace: routerReplace },
            $route: { query: fromQuery },
            navigateTo(section: string) {
                return (Teaching as any).methods.navigateTo.call(this, section)
            },
            openSettings: (Teaching as any).methods.openSettings,
        }

        ;(Teaching as any).methods.handleNavigation.call(ctx, section)

        expect(ctx.main_action).toBe(section)
        expect(ctx.settings_view_key).toBe(0)
        expect(routerReplace).toHaveBeenCalledWith({ path: `/admin/teaching/${section}`, query: expectedQuery })
    })

    it('opens the clean teaching route on the overview instead of a previously selected course', () => {
        const courseStore = {
            selected_course: { id: 9, title: 'Mathematik' },
            selected_course_id: 9,
            selected_course_student: { id: 17 },
            show_students: false,
            show_infos: false,
            show_works: true,
            show_print: false,
            show_dates: false,
            show_table: false,
            show_curriculum: false,
            show_attendance: false,
            show_performances: false,
            show_performances_plus: false,
        }
        const ctx = {
            _urlRestored: false,
            courseStore,
            selected_courseDate: { id: 44 },
            action_2: 'course_student_view',
            $route: { query: {} },
            ensureCourseStore() {
                return courseStore
            },
            resetTeachingOverviewSelection: (Teaching as any).methods.resetTeachingOverviewSelection,
            restoreCourseFromRoute: (Teaching as any).methods.restoreCourseFromRoute,
        }

        ;(Teaching as any).watch.courses.handler.call(ctx, [{ id: 9, title: 'Mathematik' }])

        expect(ctx._urlRestored).toBe(true)
        expect(courseStore.selected_course).toBeNull()
        expect(courseStore.selected_course_id).toBeNull()
        expect(courseStore.selected_course_student).toBeNull()
        expect(courseStore.show_students).toBe(true)
        expect(courseStore.show_works).toBe(false)
        expect(ctx.selected_courseDate).toBeNull()
        expect(ctx.action_2).toBe('')
    })

    it('opens the clean teaching route during client navigation when courses are already cached', () => {
        const courseStore = {
            selected_course: { id: 9, title: 'Mathematik' },
            selected_course_id: 9,
            selected_course_student: { id: 17 },
            show_students: false,
            show_infos: false,
            show_works: true,
            show_print: false,
            show_dates: false,
            show_table: false,
            show_curriculum: false,
            show_attendance: false,
            show_performances: false,
            show_performances_plus: false,
        }
        const ctx: Record<string, any> = {
            _urlRestored: false,
            courseStore: null,
            selected_courseDate: { id: 44 },
            action_2: 'course_student_view',
            $route: { query: {} },
            ensureCourseStore: (Teaching as any).methods.ensureCourseStore,
            resetTeachingOverviewSelection: (Teaching as any).methods.resetTeachingOverviewSelection,
            restoreCourseFromRoute: (Teaching as any).methods.restoreCourseFromRoute,
        }

        vi.mocked(useCourseStore).mockReturnValue(courseStore as never)

        ;(Teaching as any).watch.courses.handler.call(ctx, [{ id: 9, title: 'Mathematik' }])

        expect(ctx.courseStore).toBe(courseStore)
        expect(ctx._urlRestored).toBe(true)
        expect(courseStore.selected_course).toBeNull()
        expect(courseStore.selected_course_id).toBeNull()
        expect(courseStore.selected_course_student).toBeNull()
        expect(courseStore.show_students).toBe(true)
        expect(courseStore.show_works).toBe(false)
        expect(ctx.selected_courseDate).toBeNull()
        expect(ctx.action_2).toBe('')
    })

    it('uses the branded header and keeps lesson information in the section below', async () => {
        const source = await import('node:fs/promises').then((fs) =>
            fs.readFile('resources/js/pages/admin/teaching/Teaching.vue', 'utf8')
        )

        expect(source).toContain('<AdminPageHeader')
        expect(source).toContain('aria-label="Unterricht und Schuljahr"')
        expect(source).toContain('{{ schoolyearProgressLabel }}')
        expect(source).not.toContain('<AdminSectionHero')
        expect(source).not.toContain('Hopper-Schulen')
        expect(source).not.toContain('<template #chips>')
    })

    it('switches to a teaching hopper account and redirects to teaching', async () => {
        const switchHopperAccount = vi.fn().mockResolvedValue(true)
        const redirectToTeachingAfterHopperSwitch = vi.fn()
        const ctx = {
            isNavigationLocked: false,
            hopper_switching_id: null,
            schoolStore: { switchHopperAccount },
            redirectToTeachingAfterHopperSwitch,
        }

        await (Teaching as any).methods.switchTeachingHopperAccount.call(ctx, { id: 42 })

        expect(ctx.hopper_switching_id).toBeNull()
        expect(switchHopperAccount).toHaveBeenCalledWith(42)
        expect(redirectToTeachingAfterHopperSwitch).toHaveBeenCalledTimes(1)
    })

    it('does not switch hopper accounts while teaching controls are locked', async () => {
        const switchHopperAccount = vi.fn()
        const redirectToTeachingAfterHopperSwitch = vi.fn()
        const ctx = {
            isNavigationLocked: true,
            hopper_switching_id: null,
            schoolStore: { switchHopperAccount },
            redirectToTeachingAfterHopperSwitch,
        }

        await (Teaching as any).methods.switchTeachingHopperAccount.call(ctx, { id: 42 })

        expect(ctx.hopper_switching_id).toBeNull()
        expect(switchHopperAccount).not.toHaveBeenCalled()
        expect(redirectToTeachingAfterHopperSwitch).not.toHaveBeenCalled()
    })

    it('opens a fresh new-course flow from the teaching subnav plus button', () => {
        const routerReplace = vi.fn()
        const ctx = {
            selected_course: { id: 9, title: 'Mathematik' },
            selected_course_id: 9,
            selected_course_student: { id: 77 },
            pending_edit_course_id: 9,
            pending_new_course_token: 2,
            action_2: 'course_student_view',
            action: '',
            $router: { replace: routerReplace },
            $route: { query: { course: '9' } },
            navigateTo(section: string) {
                return (Teaching as any).methods.navigateTo.call(this, section)
            },
        }

        ;(Teaching as any).methods.handleNewCourse.call(ctx)

        expect(ctx.selected_course).toBeNull()
        expect(ctx.selected_course_id).toBeNull()
        expect(ctx.selected_course_student).toBeNull()
        expect(ctx.pending_edit_course_id).toBeNull()
        expect(ctx.pending_new_course_token).toBe(3)
        expect(ctx.action_2).toBe('')
        expect(ctx.main_action).toBe('overview')
        expect(ctx.action).toBe('teaching_course_new_or_edit')
        expect(routerReplace).toHaveBeenCalledWith({ path: '/admin/teaching', query: { course: '9' } })
    })

    it('mounts the course editor when editing the selected course', () => {
        const navigateTo = vi.fn()
        const ctx = {
            selected_course: { id: 16, title: '2B - DGB' },
            pending_edit_course_id: null,
            action: '',
            navigateTo,
        }

        ;(Teaching as any).methods.handleEditCourse.call(ctx)

        expect(navigateTo).toHaveBeenCalledWith('overview')
        expect(ctx.pending_edit_course_id).toBe(16)
        expect(ctx.action).toBe('teaching_course_new_or_edit')
    })

    it('keeps Anwesenheiten between Tabelle and Termine and print last in the overview panel menu', async () => {
        const source = await import('node:fs/promises').then((fs) =>
            fs.readFile('resources/js/pages/admin/teaching/overview/Overview.vue', 'utf8')
        )

        expect(source).toContain("panels.push({ id: 'students', label: 'Schüler:innen', icon: 'mdi-account-group' })")
        expect(source).toContain("panels.push({ id: 'infos', label: 'Infos', icon: 'mdi-information-outline' })")
        expect(source).toContain("panels.push({ id: 'works', label: 'Arbeiten', icon: 'mdi-brain' })")
        expect(source).toContain("panels.push({ id: 'dates', label: 'Termine', icon: 'mdi-calendar-clock-outline' })")
        expect(source).toContain("panels.push({ id: 'table', label: 'Tabelle', icon: 'mdi-table-large' })")
        expect(source).not.toContain("panels.push({ id: 'curriculum', label: 'Curriculum', icon: 'mdi-book-open-variant' })")
        expect(source).toContain("panels.push({ id: 'attendance', label: 'Anwesenheiten', icon: 'mdi-account-check' })")
        expect(source).not.toContain("panels.push({ id: 'performances', label: 'Leistungen', icon: 'mdi-chart-line' })")
        expect(source).not.toContain("panels.push({ id: 'performances_plus', label: 'Leistungen Plus', icon: 'mdi-chart-bar' })")
        expect(source).toContain("panels.push({ id: 'print', label: 'Druck', icon: 'mdi-printer-outline' })")
        expect(source.indexOf("panels.push({ id: 'table', label: 'Tabelle', icon: 'mdi-table-large' })"))
            .toBeLessThan(source.indexOf("panels.push({ id: 'attendance', label: 'Anwesenheiten', icon: 'mdi-account-check' })"))
        expect(source.indexOf("panels.push({ id: 'attendance', label: 'Anwesenheiten', icon: 'mdi-account-check' })"))
            .toBeLessThan(source.indexOf("panels.push({ id: 'dates', label: 'Termine', icon: 'mdi-calendar-clock-outline' })"))
        expect(source.indexOf("panels.push({ id: 'dates', label: 'Termine', icon: 'mdi-calendar-clock-outline' })"))
            .toBeLessThan(source.indexOf("panels.push({ id: 'students', label: 'Schüler:innen', icon: 'mdi-account-group' })"))
        expect(source.indexOf("panels.push({ id: 'students', label: 'Schüler:innen', icon: 'mdi-account-group' })"))
            .toBeLessThan(source.indexOf("panels.push({ id: 'infos', label: 'Infos', icon: 'mdi-information-outline' })"))
        expect(source.indexOf("panels.push({ id: 'infos', label: 'Infos', icon: 'mdi-information-outline' })"))
            .toBeLessThan(source.indexOf("panels.push({ id: 'works', label: 'Arbeiten', icon: 'mdi-brain' })"))
        expect(source.indexOf("panels.push({ id: 'works', label: 'Arbeiten', icon: 'mdi-brain' })"))
            .toBeLessThan(source.indexOf("panels.push({ id: 'print', label: 'Druck', icon: 'mdi-printer-outline' })"))
        expect(source).toMatch(/<CoursePrint\b/)
        const validPanels = source.match(/const validPanels = \[([\s\S]*?)\]/)?.[1] || ''
        expect(validPanels).toContain("'table'")
        expect(validPanels).toContain("'attendance'")
        expect(source).toContain("secondaryOverviewPanelSelection && (action !== 'teaching_course_new_or_edit' || editGradingSchemaOnly)")
        expect(source).toContain(`v-if="['table', 'attendance'].includes(secondaryOverviewPanelSelection)"`)
        expect(source).not.toContain('v-if="secondaryOverviewPanelSelection === \'curriculum\'"')
        expect(source).not.toContain('data-testid="teaching-curriculum-card"')
    })

    it('removes the performance menu items from More as well', () => {
        const source = readFileSync('resources/js/pages/admin/teaching/more/More.vue', 'utf8')
        const menuItems = source.match(/menu_items: \[([\s\S]*?)\]/)?.[1] || ''
        expect(menuItems).toContain("label: 'Anwesenheiten'")
        expect(menuItems).not.toContain("label: 'Leistungen'")
        expect(menuItems).not.toContain("label: 'Leistungen Plus'")
    })

    it('keeps the overview panel menu at full width', async () => {
        const source = await import('node:fs/promises').then((fs) =>
            fs.readFile('resources/js/pages/admin/teaching/overview/Overview.vue', 'utf8')
        )

        expect(source).toContain('<div class="teaching-overview-toolbar-width">')
        expect(source).toContain('.teaching-overview-toolbar-width {\n    width: 100%;\n}')
        expect(source).not.toContain('toolbarWidthClass')
        expect(source).not.toContain('toolbar-width-xl-')
    })

    it('lets the students, attendance, dates, and table panels use the full content width', async () => {
        const source = await import('node:fs/promises').then((fs) =>
            fs.readFile('resources/js/pages/admin/teaching/overview/Overview.vue', 'utf8')
        )

        expect(source.match(/class="teaching-overview-card-col"/g)).toHaveLength(2)
        expect(source).toMatch(/<v-col\s+cols="12"\s+class="teaching-overview-card-col"[^>]+v-if="show_students \|\| !selected_course">/)
        expect(source).toContain(':md="[\'attendance\', \'dates\', \'table\'].includes(secondaryOverviewPanelSelection) ? 12 : 8"')
        expect(source).toContain(':lg="[\'attendance\', \'dates\', \'table\'].includes(secondaryOverviewPanelSelection) ? 12 : 7"')
        expect(source).toContain(':xl="[\'attendance\', \'dates\', \'table\'].includes(secondaryOverviewPanelSelection) ? 12 : 6"')
        expect(source).not.toContain('isGradesMode')
        expect(source).toContain('.teaching-overview-card-col {')
        expect(source).toContain('flex-grow: 0;')
    })

    it('renders course date contents in normal font weight', async () => {
        const source = await import('node:fs/promises').then((fs) =>
            fs.readFile('resources/js/pages/admin/teaching/overview/components/CourseDates.vue', 'utf8')
        )

        expect(source).toContain('.content-readonly,')
        expect(source).toContain('.content-readonly :deep(p),')
        expect(source).toContain('.content-readonly :deep(li),')
        expect(source).toContain('font-weight: 400;')
    })

    it('renders the course clear action as a colored tonal button', async () => {
        const source = await import('node:fs/promises').then((fs) =>
            fs.readFile('resources/js/pages/admin/teaching/Teaching.vue', 'utf8')
        )

        expect(source).toContain('prepend-icon="mdi-arrow-left"')
        expect(source).toContain('variant="tonal"')
        expect(source).toContain('teaching-subnav__course-btn--overview')
        expect(source).toContain('Übersicht')
        expect(source).not.toContain('icon="mdi-close"\n                    variant="tonal"\n                    color="secondary"\n                    density="compact"')
        expect(source).not.toContain('v-if="selected_course"\n                    size="small"\n                    icon="mdi-close"')
    })

    it('renders the teaching subnav action colors as configured', async () => {
        const source = await import('node:fs/promises').then((fs) =>
            fs.readFile('resources/js/pages/admin/teaching/Teaching.vue', 'utf8')
        )

        expect(source).toContain('icon="mdi-pencil-outline"')
        expect(source).toContain('color="primary"')
        expect(source).toContain('title="Fach bearbeiten"')
        expect(source).toContain('icon="mdi-delete-outline"')
        expect(source).toContain('color="warning"')
        expect(source).toContain('title="Fach löschen"')
        expect(source).toContain('icon="mdi-plus"')
        expect(source).toContain('color="success"')
        expect(source).toContain('title="Neues Fach anlegen"')
        expect(source).toMatch(/<v-btn\s+v-if="!selected_course"\s+icon="mdi-plus"/u)
    })

    it('keeps the course list visible with an empty state when no courses exist', async () => {
        const source = await import('node:fs/promises').then((fs) =>
            fs.readFile('resources/js/pages/admin/teaching/Teaching.vue', 'utf8')
        )

        expect(source).toContain('v-if="main_action === \'overview\' && !v4TeachingCourse"')
        expect(source).not.toContain('v-if="courses.length && main_action === \'overview\'"')
        expect(source).toContain('v-if="!courses.length" class="teaching-subnav__empty" role="status"')
        expect(source).toContain('Noch keine Fächer vorhanden.')
        expect(source).toContain('.teaching-subnav__empty {')
    })

    it('shows a problem marker beside course names in the teaching subnav', async () => {
        const source = await import('node:fs/promises').then((fs) =>
            fs.readFile('resources/js/pages/admin/teaching/Teaching.vue', 'utf8')
        )

        expect(source).toContain('v-if="courseStore?.courseHasProblems(course)"')
        expect(source).toContain('aria-label="Probleme im Fach">!</span>')
    })

    it('stacks subnav actions below a two-column course grid on small screens', async () => {
        const source = await import('node:fs/promises').then((fs) =>
            fs.readFile('resources/js/pages/admin/teaching/Teaching.vue', 'utf8')
        )

        expect(source).toContain('@media (max-width: 960px)')
        expect(source).toContain('.teaching-subnav__inner {')
        expect(source).toContain('flex-direction: column;')
        expect(source).toContain('.teaching-subnav__courses {')
        expect(source).toContain('display: grid;')
        expect(source).toContain('grid-template-columns: repeat(2, minmax(0, 1fr));')
        expect(source).toContain('.teaching-subnav__course-btn--overview {')
        expect(source).toContain('grid-column: 1 / -1;')
        expect(source).toContain('.teaching-subnav__actions {')
        expect(source).toContain('margin-left: 0 !important;')
        expect(source).toContain('width: 100%;')
    })

    it('uses the shared divided menu appearance and keeps Admin aligned right', async () => {
        const source = await import('node:fs/promises').then((fs) =>
            fs.readFile('resources/js/pages/admin/teaching/Teaching.vue', 'utf8')
        )

        expect(source).toContain('<v-btn-toggle')
        expect(source).toContain('divided')
        expect(source).toContain('@update:model-value="handleNavigation"')
        expect(source).toContain(":class=\"{ 'teaching-nav__button--admin': item.key === 'administration' }\"")
        expect(source).toContain('margin-inline-start: auto !important;')
        expect(source).toContain('justify-self: end;')
    })

    it('uses higher-contrast classes for the overview panel switcher', async () => {
        const source = await import('node:fs/promises').then((fs) =>
            fs.readFile('resources/js/pages/admin/teaching/overview/Overview.vue', 'utf8')
        )

        expect(source).toContain('.teaching-overview-panel-switcher {')
        expect(source).toContain('flex-wrap: wrap;')
        expect(source).toContain('@media (max-width: 700px)')
        expect(source).toContain('display: grid !important;')
        expect(source).toContain('grid-template-columns: repeat(2, minmax(0, 1fr));')
        expect(source).toContain('.teaching-overview-toolbar-btn {')
        expect(source).toContain('width: 100%;')
        expect(source).toContain('.teaching-overview-toolbar-btn :deep(.v-btn__content)')
        expect(source).toContain('.teaching-overview-toolbar-btn.v-btn--selected {')
        expect(source).toContain('.teaching-overview-toolbar-btn:hover {')
    })
})

describe('Course lesson counts', () => {
    it('counts each appointment once and skips free, cancelled and running appointments', () => {
        const { computed, methods } = Teaching as any
        const schoolyear = { id: 3, from: '2026-09-07', until: '2027-07-02', sem_2_start: '2026-10-21' }
        const lesson = (date: string, hours: number[], extra = {}) => ({ date, hours, ...extra })
        const context = {
            ...methods,
            config: { selected_schoolyear: schoolyear },
            selected_course: {
                schoolyear_id: 3,
                details_loaded: false,
                course_dates: [
                    lesson('2026-09-01', [1]),
                    lesson('2026-10-19', [1, 2]),
                    lesson('2026-10-19', [3]),
                    lesson('2026-10-19', [4], { cancelled_hours: [4] }),
                    lesson('2026-10-20', [1, 2, 3], { cancelled_hours: [1] }),
                    lesson('2026-10-20', [5]),
                    lesson('2026-10-21', [1]),
                    lesson('2026-10-22', [1], { status: ['free'], free_reason: 'Eigener freier Tag' }),
                    lesson('2026-10-23', [2], { status: ['entfaellt'] }),
                    lesson('2026-10-26', [1, 2], { status: ['free'], free_reason: 'Feiertag' }),
                    lesson('2026-10-27', [1], { status: ['free'], free_reason: 'Ferien' }),
                    lesson('2026-10-28', [4]),
                    lesson('2026-10-29', [1, 2], { cancelled_hours: [1, 2] }),
                ],
            },
            schoolHoursByHour: {
                1: { from: '09:00:00', until: '09:50:00' },
                2: { from: '10:00:00', until: '10:50:00' },
                3: { from: '11:00:00', until: '11:50:00' },
                5: { from: '14:00:00', until: '14:50:00' },
            },
            nowTs: Date.parse('2026-10-20T08:15:00Z'),
        }

        const selectedCourseUnits = computed.selectedCourseUnits.call(context)
        expect(selectedCourseUnits.filter((unit: { date: string }) => unit.date === '2026-10-19')).toHaveLength(2)
        const counts = computed.courseUnitCounts.call({ ...context, selectedCourseUnits })
        expect(counts).toEqual({
            periods: [
                { label: '1. Sem', past: 2, future: 1, unknown: 0 },
                { label: '2. Sem', past: 0, future: 2, unknown: 0 },
            ],
            note: '',
        })

        const overall = computed.courseUnitCounts.call({
            ...context, selectedCourseUnits, config: { selected_schoolyear: { ...schoolyear, sem_2_start: null } },
        })
        expect(overall).toEqual({
            periods: [{ label: 'Gesamt', past: 2, future: 3, unknown: 0 }],
            note: 'Semestergrenze nicht verfügbar',
        })

        context.nowTs = Date.parse('2026-10-20T08:50:00Z')
        expect(computed.courseUnitCounts.call({ ...context, selectedCourseUnits }).periods[0].past).toBe(2)
        context.nowTs = Date.parse('2026-10-20T09:50:00Z')
        expect(computed.courseUnitCounts.call({ ...context, selectedCourseUnits }).periods[0].past).toBe(3)

        context.nowTs = Date.parse('2026-10-21T07:50:00Z')
        expect(computed.courseUnitCounts.call({ ...context, selectedCourseUnits }).periods[1].past).toBe(1)
    })

    it('uses the active schoolyear boundary even for a course with single-semester grading', () => {
        const { courseUnitCounts } = (Teaching as any).computed
        const context = {
            config: {
                selected_schoolyear: { id: 3 },
                schoolwide_active_schoolyear: { id: '3', sem_2_start: '2026-10-21' },
                user: { teaching_count_for_semester_2_date: '2026-11-01' },
            },
            selected_course: { semester_count: 1 },
            selectedCourseUnits: [{
                date: '2026-10-21',
                start: new Date('2026-10-21T07:00:00Z'),
                end: new Date('2026-10-21T07:50:00Z'),
            }],
            nowTs: Date.parse('2026-10-20T12:00:00Z'),
        }

        expect(courseUnitCounts.call(context).periods.map((period: { future: number }) => period.future)).toEqual([0, 1])
        context.config.schoolwide_active_schoolyear.id = '4'
        expect(courseUnitCounts.call(context)).toEqual({
            periods: [{ label: 'Gesamt', past: 0, future: 1, unknown: 0 }],
            note: 'Semestergrenze nicht verfügbar',
        })
    })

    it('never counts a date before today in Vienna as upcoming when its times are missing', () => {
        const { courseUnitCounts } = (Teaching as any).computed
        const dateOnly = (date: string) => ({ date, start: null, end: null })
        const timedToday = (start: string, end: string) => ({
            date: '2026-10-21', start: new Date(start), end: new Date(end),
        })
        const counts = courseUnitCounts.call({
            config: { selected_schoolyear: { id: 3, sem_2_start: '2026-10-21' } },
            nowTs: Date.parse('2026-10-20T22:30:00Z'),
            selectedCourseUnits: [
                dateOnly('2026-10-20'),
                dateOnly('2026-10-21'),
                dateOnly('2026-10-22'),
                timedToday('2026-10-20T22:00:00Z', '2026-10-20T22:20:00Z'),
                timedToday('2026-10-20T22:20:00Z', '2026-10-20T23:00:00Z'),
                timedToday('2026-10-20T23:05:00Z', '2026-10-20T23:50:00Z'),
            ],
        })

        expect(counts.periods).toEqual([
            { label: '1. Sem', past: 0, future: 0, unknown: 1 },
            { label: '2. Sem', past: 1, future: 3, unknown: 0 },
        ])
    })
})
