import { readFileSync } from 'node:fs'
import { createTestingPinia } from '@pinia/testing'
import { flushPromises, mount } from '@vue/test-utils'
import axios from 'axios'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter, type Router } from 'vue-router'
import Groups from '@/pages/admin/groups/Groups.vue'
import { useAdminStore } from '@/stores/admin/AdminStore'

function deferredResponse() {
    let resolve: (value: any) => void
    let reject: (reason: Error) => void
    const promise = new Promise<any>((resolvePromise, rejectPromise) => {
        resolve = resolvePromise
        reject = rejectPromise
    })

    return { promise, resolve: resolve!, reject: reject! }
}

function mountGroups(embedded = false, router?: Router) {
    return mount(Groups, {
        props: { embedded },
        global: {
            plugins: [createTestingPinia({
                createSpy: vi.fn,
                initialState: {
                    AdminAdminStore: { config: { roles: ['super_admin'] }, is_loading: 0 },
                },
            }), ...(router ? [router] : [])],
            stubs: {
                AdminSectionHero: {
                    props: ['chips'],
                    template: '<div><span v-for="chip in chips" :key="chip.key">{{ chip.text }}</span></div>',
                },
                'v-container': { template: '<div><slot /></div>' },
                'v-dialog': { props: ['modelValue'], template: '<div v-if="modelValue"><slot /></div>' },
                'v-btn': { template: '<button><slot /></button>' },
                'v-expansion-panels': { template: '<div><slot /></div>' },
                'v-expansion-panel': { template: '<div><slot /></div>' },
                'v-expansion-panel-title': { template: '<div><slot /></div>' },
                'v-expansion-panel-text': { template: '<div><slot /></div>' },
                'v-checkbox-btn': true,
                'v-pagination': true,
                'v-textarea': true,
            },
        },
    })
}

describe('Account öffnen in Gruppen', () => {
    it('uses the verified linked account ID and reopens the same automatically managed group', async () => {
        const path = '/admin/groups'
        const makeRouter = () => createRouter({ history: createMemoryHistory(), routes: [{ path, component: Groups }] })
        const router = makeRouter()
        await router.push(path + '?panel=groups_overview#liste')
        const group = { id: 17, type: 'school', name: 'Fiktive Gruppe', can_manage_members: false }
        const member = { id: 511, user_id: 43, name: 'Kontobeispiel', impersonation_account: { id: 43, is_active: true } }
        const get = vi.spyOn(axios, 'get').mockImplementation(async url => ({
            data: url === '/api/admin/groups' ? { data: [group] }
                : { data: [member, { id: 43, name: 'Eintrag ohne Konto' },
                    { id: 512, user_id: 44, name: 'Gesperrtes oder mehrdeutiges Konto' }] },
        }))

        const wrapper = mountGroups(true, router)
        const accountButtons = () => wrapper.findAll('button').filter(button => button.text() === 'Account öffnen')
        let returnUrl = ''
        try {
            const admin = useAdminStore()
            admin.config = { roles: ['super_admin'], user: { id: 7 } } as never
            await flushPromises()
            wrapper.vm.onGroupRowClick('school', group)
            await flushPromises()
            expect(accountButtons()).toHaveLength(1)
            await accountButtons()[0].trigger('click')
            returnUrl = vi.mocked(admin.startImpersonation).mock.lastCall?.[1].returnUrl ?? ''
            expect(admin.startImpersonation).toHaveBeenCalledExactlyOnceWith(43, {
                openAccount: true, returnUrl: path + '?panel=groups_overview&members_group=17&members_page=1#liste',
            })
            admin.config.roles = ['admin']
            await flushPromises()
            expect(accountButtons()).toHaveLength(0)
        } finally { wrapper.unmount() }

        const returnRouter = makeRouter()
        await returnRouter.push(returnUrl)
        const returned = mountGroups(true, returnRouter)
        try {
            useAdminStore().config = { roles: ['super_admin'], user: { id: 7 } } as never
            await flushPromises()
            expect(returned.vm.assignUsersDialog).toMatchObject({ open: true, readOnly: true, group: { id: 17 } })
            expect(get).toHaveBeenCalledWith('/api/admin/groups/17/members')
            expect(get).toHaveBeenCalledWith('/api/admin/groups/17/source-members')
        } finally { returned.unmount(); get.mockRestore() }
    })
})

describe('Groups loading state', () => {
    afterEach(() => {
        vi.restoreAllMocks()
    })

    it.each([false, true])('hides empty groups and counts until a delayed response is complete, embedded: %s', async (embedded) => {
        const response = deferredResponse()
        const get = vi.spyOn(axios, 'get').mockReturnValueOnce(response.promise)
        const wrapper = mountGroups(embedded)

        try {
            expect(get).toHaveBeenCalledWith('/api/admin/groups')
            expect(wrapper.find('[data-testid="groups-loading"]').exists()).toBe(true)
            expect(wrapper.find('.super-admin-overview-shell').exists()).toBe(false)
            expect(wrapper.text()).not.toContain('0 Gruppen')
            expect(wrapper.text()).not.toContain('Keine Gruppen vorhanden.')

            await flushPromises()
            expect(wrapper.find('[data-testid="groups-loading"]').exists()).toBe(true)

            response.resolve({ data: { data: [{ id: 1, type: 'school', name: 'Testgruppe', members_count: 3 }] } })
            await flushPromises()

            expect(wrapper.find('[data-testid="groups-loading"]').exists()).toBe(false)
            if (!embedded) {
                expect(wrapper.text()).toContain('1 Gruppen')
            }
            expect(wrapper.text()).toContain('Testgruppe')
        } finally {
            wrapper.unmount()
        }
    })

    it.each([false, true])('keeps loading through pending synchronization until the final poll, failure: %s', async (fails) => {
        const initialResponse = deferredResponse()
        const finalResponse = deferredResponse()
        vi.spyOn(axios, 'get')
            .mockReturnValueOnce(initialResponse.promise)
            .mockReturnValueOnce(finalResponse.promise)
        const wrapper = mountGroups()

        try {
            initialResponse.resolve({ data: { data: [], meta: { sync: { in_progress: true } } } })
            await flushPromises()

            expect(wrapper.find('[data-testid="groups-loading"]').exists()).toBe(true)
            expect(wrapper.text()).not.toContain('0 Gruppen')
            ;(wrapper.vm as any).clearSyncStatusReload()
            const loading = (wrapper.vm as any).loadGroups()
            await flushPromises()
            expect(wrapper.find('[data-testid="groups-loading"]').exists()).toBe(true)

            if (fails) {
                finalResponse.reject(new Error('Unable to load groups'))
            } else {
                finalResponse.resolve({ data: { data: [{ id: 1, type: 'own', name: 'Fertige Gruppe' }] } })
            }
            await loading
            await flushPromises()

            expect(wrapper.find('[data-testid="groups-loading"]').exists()).toBe(false)
            expect(wrapper.find('[data-testid="groups-load-error"]').exists()).toBe(fails)
            if (fails) {
                expect(wrapper.text()).not.toContain('0 Gruppen')
                expect(wrapper.find('.super-admin-overview-shell').exists()).toBe(false)
                expect((wrapper.vm as any).syncReloadTimer).toBeNull()
            } else {
                expect(wrapper.text()).toContain('Fertige Gruppe')
            }
        } finally {
            wrapper.unmount()
        }
    })

    it.each([false, true])('shows an available snapshot while synchronization and the next request continue, failure: %s', async (fails) => {
        const response = deferredResponse()
        const refreshResponse = deferredResponse()
        vi.spyOn(axios, 'get').mockReturnValueOnce(response.promise).mockReturnValueOnce(refreshResponse.promise)
        const wrapper = mountGroups()

        try {
            response.resolve({
                data: {
                    data: [{ id: 1, type: 'school', name: 'Vorhandene Gruppe', members_count: 12 }],
                    meta: { sync: { in_progress: true } },
                },
            })
            await flushPromises()

            expect(wrapper.find('.super-admin-overview-shell').exists()).toBe(true)
            expect(wrapper.text()).toContain('Vorhandene Gruppe')
            expect(wrapper.text()).toContain('1 Gruppen')
            expect(wrapper.get('[data-testid="groups-loading"]').text()).toContain('Die angezeigten Werte können sich noch ändern.')

            ;(wrapper.vm as any).clearSyncStatusReload()
            const refresh = (wrapper.vm as any).loadGroups()
            await flushPromises()

            expect(wrapper.find('[data-testid="groups-loading"]').exists()).toBe(true)
            expect(wrapper.text()).toContain('Vorhandene Gruppe')
            expect(wrapper.text()).toContain('1 Gruppen')

            if (fails) {
                refreshResponse.reject(new Error('Refresh failed'))
            } else {
                refreshResponse.resolve({ data: { data: [{ id: 2, type: 'school', name: 'Aktualisierte Gruppe' }] } })
            }
            await refresh
            await flushPromises()

            expect(wrapper.find('[data-testid="groups-loading"]').exists()).toBe(false)
            expect(wrapper.find('.super-admin-overview-shell').exists()).toBe(true)
            expect(wrapper.text()).toContain(fails ? 'Vorhandene Gruppe' : 'Aktualisierte Gruppe')
            expect(wrapper.text()).toContain('1 Gruppen')
            if (fails) {
                expect(wrapper.get('[data-testid="groups-load-error"]').text()).toContain('Der zuletzt geladene Stand wird angezeigt.')
                expect(wrapper.text()).toContain('Erneut versuchen')
                expect((wrapper.vm as any).syncReloadTimer).toBeNull()
            } else {
                expect(wrapper.find('[data-testid="groups-load-error"]').exists()).toBe(false)
                expect(wrapper.text()).not.toContain('Vorhandene Gruppe')
            }
        } finally {
            wrapper.unmount()
        }
    })

    it('keeps a snapshot through an empty synchronization response but accepts a completed empty result', async () => {
        vi.spyOn(axios, 'get')
            .mockResolvedValueOnce({ data: { data: [{ id: 1, type: 'school', name: 'Vorhandene Gruppe' }] } })
            .mockResolvedValueOnce({ data: { data: [], meta: { sync: { in_progress: true } } } })
            .mockResolvedValueOnce({ data: { data: [] } })
        const wrapper = mountGroups()

        try {
            await flushPromises()
            await (wrapper.vm as any).loadGroups()
            await flushPromises()

            expect(wrapper.text()).toContain('Vorhandene Gruppe')
            expect(wrapper.text()).toContain('1 Gruppen')
            expect(wrapper.find('[data-testid="groups-loading"]').exists()).toBe(true)

            ;(wrapper.vm as any).clearSyncStatusReload()
            await (wrapper.vm as any).loadGroups()
            await flushPromises()

            expect(wrapper.find('[data-testid="groups-loading"]').exists()).toBe(false)
            expect(wrapper.text()).not.toContain('Vorhandene Gruppe')
            expect(wrapper.text()).toContain('0 Gruppen')
            expect(wrapper.text()).toContain('Keine Gruppen vorhanden.')
        } finally {
            wrapper.unmount()
        }
    })

    it('ends loading on an initial failure and retries without showing empty results', async () => {
        const response = deferredResponse()
        const retryResponse = deferredResponse()
        vi.spyOn(axios, 'get').mockReturnValueOnce(response.promise).mockReturnValueOnce(retryResponse.promise)
        const wrapper = mountGroups()

        try {
            response.reject(new Error('Unable to load groups'))
            await flushPromises()

            expect(wrapper.find('[data-testid="groups-loading"]').exists()).toBe(false)
            expect(wrapper.find('[data-testid="groups-load-error"]').exists()).toBe(true)
            expect(wrapper.text()).not.toContain('0 Gruppen')

            await wrapper.get('[data-testid="groups-load-error"] button').trigger('click')
            expect(wrapper.find('[data-testid="groups-loading"]').exists()).toBe(true)
            expect(wrapper.find('[data-testid="groups-load-error"]').exists()).toBe(false)

            retryResponse.resolve({ data: { data: [] } })
            await flushPromises()

            expect(wrapper.find('[data-testid="groups-loading"]').exists()).toBe(false)
            expect(wrapper.text()).toContain('0 Gruppen')
            expect(wrapper.text()).toContain('Keine Gruppen vorhanden.')
        } finally {
            wrapper.unmount()
        }
    })
})

describe('Groups page header', () => {
    it('builds header chips from school and groups count', () => {
        const ctx = {
            selectedSchoolLabel: 'Christian-Doppler-Gymnasium Salzburg',
            groups: [{ id: 1 }, { id: 2 }, { id: 3 }],
            hasGroupSnapshot: true,
        }

        const chips = (Groups as any).computed.headerChips.call(ctx)

        expect(chips).toEqual([
            { key: 'school', text: 'Christian-Doppler-Gymnasium Salzburg', icon: 'mdi-domain' },
            { key: 'groups', text: '3 Gruppen', icon: 'mdi-account-group-outline' },
        ])
    })

    it('returns reusable active-section metadata for centralized hero', () => {
        const section = (Groups as any).computed.headerActiveSection.call({})

        expect(section).toEqual({
            icon: 'mdi-account-group-outline',
            label: 'Schulgruppen, Materialien, Eigene',
            note: 'Löschen nur ohne Mitglieder möglich.',
        })
    })

    it('keeps all group cards visible for the embedded overview and narrows filtered embeds only', () => {
        const visibleGroupSections = (Groups as any).computed.visibleGroupSections
        const shouldShowGroupCards = (Groups as any).computed.shouldShowGroupCards
        const groupSections = [
            { type: 'school' },
            { type: 'materials' },
            { type: 'own' },
        ]

        const embeddedOverviewContext = {
            embedded: true,
            embeddedFilter: '',
            groupSections,
        }

        embeddedOverviewContext.visibleGroupSections = visibleGroupSections.call(embeddedOverviewContext)

        expect(embeddedOverviewContext.visibleGroupSections.map((section: { type: string }) => section.type)).toEqual([
            'school',
            'materials',
            'own',
        ])
        expect(shouldShowGroupCards.call(embeddedOverviewContext)).toBe(true)

        const filteredEmbedContext = {
            embedded: true,
            embeddedFilter: 'own',
            groupSections,
        }

        filteredEmbedContext.visibleGroupSections = visibleGroupSections.call(filteredEmbedContext)

        expect(filteredEmbedContext.visibleGroupSections.map((section: { type: string }) => section.type)).toEqual(['own'])
        expect(shouldShowGroupCards.call(filteredEmbedContext)).toBe(true)
    })

    it('treats the unfiltered embedded settings view as the read-only overview explorer', () => {
        const isEmbeddedOverview = (Groups as any).computed.isEmbeddedOverview
        const activeEmbeddedGroupSection = (Groups as any).computed.activeEmbeddedGroupSection
        const visibleGroupSections = [
            { type: 'school', label: 'Schulgruppen' },
            { type: 'materials', label: 'Materialgruppen' },
            { type: 'own', label: 'Eigene Gruppen' },
        ]

        expect(isEmbeddedOverview.call({ embedded: true, embeddedFilter: '' })).toBe(true)
        expect(isEmbeddedOverview.call({ embedded: true, embeddedFilter: 'school' })).toBe(false)
        expect(isEmbeddedOverview.call({ embedded: false, embeddedFilter: '' })).toBe(false)

        expect(activeEmbeddedGroupSection.call({
            visibleGroupSections,
            embeddedSelectedGroupType: 'materials',
        })).toEqual({ type: 'materials', label: 'Materialgruppen' })

        expect(activeEmbeddedGroupSection.call({
            visibleGroupSections,
            embeddedSelectedGroupType: 'missing',
        })).toEqual({ type: 'school', label: 'Schulgruppen' })
    })

    it('builds embedded group type buttons with counts and keeps materials in one foldable category', () => {
        const methods = (Groups as any).methods
        const ctx = {
            visibleGroupSections: [
                { type: 'school', label: 'Schulgruppen', eyebrow: 'System' },
                { type: 'materials', label: 'Materialgruppen', eyebrow: 'Materialientool' },
                { type: 'own', label: 'Eigene Gruppen', eyebrow: 'Persönlich' },
            ],
            groups: [
                { id: 1, type: 'school', name: '1A' },
                { id: 2, type: 'school', name: '1B' },
                { id: 3, type: 'materials', name: 'Redaktion' },
                { id: 4, type: 'own', name: 'Freie Gruppe' },
            ],
            groupsByType(type: string) {
                return this.groups.filter((group: any) => group.type === type)
            },
        }

        expect(methods.embeddedGroupTypeButtons.call(ctx)).toEqual([
            { type: 'school', label: 'Schulgruppen', eyebrow: 'System', count: 2 },
            { type: 'materials', label: 'Materialgruppen', eyebrow: 'Materialientool', count: 1 },
            { type: 'own', label: 'Eigene Gruppen', eyebrow: 'Persönlich', count: 1 },
        ])

        expect(methods.materialsSectionPanels.call(ctx)).toEqual([
            {
                key: 'materials-groups',
                title: 'Materialgruppen',
                metaLabel: null,
                icon: 'mdi-folder-multiple-outline',
                groups: [{ id: 3, type: 'materials', name: 'Redaktion' }],
            },
        ])
    })

    it('opens members dialog in read-only mode when clicking a group row', () => {
        const methods = (Groups as any).methods
        const openAssignUsersDialog = vi.fn()
        const ctx = {
            selectedGroupIdsByType: { school: null, materials: null, own: null },
            openAssignUsersDialog,
        }

        methods.onGroupRowClick.call(ctx, 'school', { id: 42, type: 'school' })

        expect(ctx.selectedGroupIdsByType.school).toBe(42)
        expect(openAssignUsersDialog).toHaveBeenCalledTimes(1)
        expect(openAssignUsersDialog).toHaveBeenCalledWith({ id: 42, type: 'school' }, { readOnly: true })
    })

    it('opens the editable members dialog for manually created own groups', () => {
        const methods = (Groups as any).methods
        const openAssignUsersDialog = vi.fn()
        const ctx = {
            selectedGroupIdsByType: { school: null, materials: null, own: null },
            openAssignUsersDialog,
            showInlineMemberManagementButton: methods.showInlineMemberManagementButton,
            isAutomaticOwnCourseGroup: methods.isAutomaticOwnCourseGroup,
        }

        methods.openManageMembersDialog.call(ctx, 'own', { id: 7, type: 'own', can_manage_members: true })

        expect(ctx.selectedGroupIdsByType.own).toBe(7)
        expect(openAssignUsersDialog).toHaveBeenCalledTimes(1)
        expect(openAssignUsersDialog).toHaveBeenCalledWith({ id: 7, type: 'own', can_manage_members: true })
    })

    it('shows the inline member management button for all editable groups only', () => {
        const methods = (Groups as any).methods
        const ctx = {}

        expect(methods.showInlineMemberManagementButton.call(ctx, { id: 1, type: 'own', can_manage_members: true })).toBe(true)
        expect(methods.showInlineMemberManagementButton.call(ctx, { id: 2, type: 'own', can_manage_members: false })).toBe(false)
        expect(methods.showInlineMemberManagementButton.call(ctx, { id: 3, type: 'own', teaching_course_id: 11, can_manage_members: false })).toBe(false)
        expect(methods.showInlineMemberManagementButton.call(ctx, { id: 4, type: 'school', can_manage_members: true })).toBe(true)
        expect(methods.showInlineMemberManagementButton.call(ctx, { id: 5, type: 'materials', can_manage_members: true })).toBe(true)
    })

    it('shows the auto-managed notice only for read-only system-managed groups', () => {
        const methods = (Groups as any).methods

        expect(methods.showReadOnlyAutoManagedNotice.call({
            assignUsersDialog: {
                readOnly: true,
                group: { id: 1, can_manage_members: false },
            },
        })).toBe(true)

        expect(methods.showReadOnlyAutoManagedNotice.call({
            assignUsersDialog: {
                readOnly: true,
                group: { id: 2, can_manage_members: true },
            },
        })).toBe(false)

        expect(methods.showReadOnlyAutoManagedNotice.call({
            assignUsersDialog: {
                readOnly: false,
                group: { id: 3, can_manage_members: false },
            },
        })).toBe(false)
    })

    it('keeps members dialog read-only and loads source-members while skipping assignable-groups', () => {
        const methods = (Groups as any).methods
        const loadAssignedMembers = vi.fn()
        const loadAssignableGroups = vi.fn()
        const loadSourceMembers = vi.fn()
        const showSourceMembersPanel = vi.fn(() => true)
        const notifyError = vi.fn()
        const ctx: any = {
            assignUsersDialog: {
                group: null,
                readOnly: false,
                membersExpanded: false,
                membersPage: 9,
                members: [],
                membersLoading: false,
                selectedMemberIds: [],
                removingUserId: null,
                bulkRemoving: false,
                extraPanel: null,
                userSearchString: 'x',
                userSearchResults: [{ id: 1 }],
                userSearchHasRun: true,
                teacherSearchString: 'x',
                teacherSearchResults: [{ id: 2 }],
                teacherSearchHasRun: true,
                teacherSearchLoading: false,
                selectedTeacherIds: [2],
                teacherShowAll: true,
                myCoursesLoading: false,
                myCoursesLoaded: true,
                myCourses: [{ id: 3 }],
                studentSearchString: 'x',
                studentSearchResults: [{ id: 4 }],
                studentSearchHasRun: true,
                studentSearchLoading: false,
                studentClassesVisible: true,
                studentClassesLoading: false,
                studentClasses: [{ key: '2B' }],
                sourceGroups: [{ id: 5 }],
                sourceGroupCategory: 'classes',
                bulkSourceGroupId: 5,
                sourceGroupId: 5,
                selectedSourceGroupMembers: [{ id: 11 }],
                selectedSourceGroupSourceMembers: [{ id: 12 }],
                selectedSourceGroupMembersLoading: true,
                sourceMembers: [{ id: 9 }],
                sourceMembersLoading: false,
                readOnlyPage: 4,
                readOnlyPanel: 'registered',
                open: false,
            },
            notifyError,
            loadAssignedMembers,
            loadAssignableGroups,
            loadSourceMembers,
            showSourceMembersPanel,
        }

        methods.openAssignUsersDialog.call(ctx, { id: 7, type: 'school', can_manage_members: false }, { readOnly: true })

        expect(ctx.assignUsersDialog.open).toBe(true)
        expect(ctx.assignUsersDialog.readOnly).toBe(true)
        expect(ctx.assignUsersDialog.membersPage).toBe(1)
        expect(ctx.assignUsersDialog.readOnlyPage).toBe(1)
        expect(ctx.assignUsersDialog.sourceGroupCollection).toBeNull()
        expect(ctx.assignUsersDialog.readOnlyPanel).toBeNull()
        expect(ctx.assignUsersDialog.sourceGroupCategory).toBeNull()
        expect(ctx.assignUsersDialog.bulkSourceGroupId).toBeNull()
        expect(ctx.assignUsersDialog.sourceGroupId).toBeNull()
        expect(ctx.assignUsersDialog.selectedSourceGroupMembers).toEqual([])
        expect(ctx.assignUsersDialog.selectedSourceGroupSourceMembers).toEqual([])
        expect(ctx.assignUsersDialog.selectedSourceGroupMembersLoading).toBe(false)
        expect(showSourceMembersPanel).toHaveBeenCalledTimes(1)
        expect(loadAssignedMembers).toHaveBeenCalledTimes(1)
        expect(loadSourceMembers).toHaveBeenCalledTimes(1)
        expect(loadAssignableGroups).not.toHaveBeenCalled()
        expect(notifyError).not.toHaveBeenCalled()
    })

    it('keeps the assigned-members expandable collapsed by default in edit mode', () => {
        const methods = (Groups as any).methods
        const loadAssignedMembers = vi.fn()
        const loadAssignableGroups = vi.fn()
        const ctx: any = {
            assignUsersDialog: {
                group: null,
                readOnly: true,
                membersExpanded: true,
                membersPage: 3,
                members: [{ id: 1 }],
                membersLoading: true,
                selectedMemberIds: [1],
                removingUserId: 1,
                bulkRemoving: true,
                extraPanel: 'group',
                userSearchString: 'abc',
                userSearchResults: [{ id: 1 }],
                userSearchHasRun: true,
                teacherSearchString: 'x',
                teacherSearchResults: [{ id: 2 }],
                teacherSearchHasRun: true,
                teacherSearchLoading: true,
                selectedTeacherIds: [2],
                teacherShowAll: true,
                myCoursesLoading: true,
                myCoursesLoaded: true,
                myCourses: [{ id: 3 }],
                studentSearchString: 'x',
                studentSearchResults: [{ id: 4 }],
                studentSearchHasRun: true,
                studentSearchLoading: true,
                studentClassesVisible: true,
                studentClassesLoading: true,
                studentClasses: [{ key: '2B' }],
                sourceGroups: [{ id: 5 }],
                sourceGroupCategory: 'teachers',
                bulkSourceGroupId: 5,
                sourceGroupId: 5,
                selectedSourceGroupMembers: [{ id: 11 }],
                selectedSourceGroupSourceMembers: [{ id: 12 }],
                selectedSourceGroupMembersLoading: true,
                sourceMembers: [{ id: 9 }],
                sourceMembersLoading: true,
                readOnlyPage: 7,
                readOnlyPanel: 'registered',
                open: false,
            },
            notifyError: vi.fn(),
            loadAssignedMembers,
            loadAssignableGroups,
            loadSourceMembers: vi.fn(),
            showSourceMembersPanel: vi.fn(() => false),
        }

        methods.openAssignUsersDialog.call(ctx, { id: 8, type: 'own', can_manage_members: true })

        expect(ctx.assignUsersDialog.open).toBe(true)
        expect(ctx.assignUsersDialog.readOnly).toBe(false)
        expect(ctx.assignUsersDialog.membersExpanded).toBe(false)
        expect(ctx.assignUsersDialog.membersPage).toBe(1)
        expect(ctx.assignUsersDialog.readOnlyPage).toBe(1)
        expect(ctx.assignUsersDialog.sourceGroupCollection).toBeNull()
        expect(ctx.assignUsersDialog.sourceGroupCategory).toBeNull()
        expect(ctx.assignUsersDialog.bulkSourceGroupId).toBeNull()
        expect(ctx.assignUsersDialog.sourceGroupId).toBeNull()
        expect(ctx.assignUsersDialog.selectedSourceGroupMembers).toEqual([])
        expect(ctx.assignUsersDialog.selectedSourceGroupSourceMembers).toEqual([])
        expect(ctx.assignUsersDialog.selectedSourceGroupMembersLoading).toBe(false)
        expect(loadAssignedMembers).toHaveBeenCalledTimes(1)
        expect(loadAssignableGroups).toHaveBeenCalledTimes(1)
    })

    it('builds school source category buttons from available school source groups only', () => {
        const methods = (Groups as any).methods
        const ctx = {
            assignUsersDialog: {
                sourceGroups: [
                    { id: 1, type: 'school', name: '1A', is_system_default: true },
                    { id: 2, type: 'school', name: 'Lehrer', is_system_default: true },
                    { id: 3, type: 'school', name: '1A Eltern', is_system_default: true, is_parent_group: true },
                    { id: 4, type: 'school', name: 'AG Robotik', is_system_default: false },
                    { id: 5, type: 'school', name: 'Alle Schulmitglieder', is_system_default: true, is_all_school_members_group: true },
                    { id: 6, type: 'own', name: 'Eigene Gruppe' },
                ],
            },
            schoolSourceGroupsPanels: methods.schoolSourceGroupsPanels,
            isAutomaticSchoolGroup: methods.isAutomaticSchoolGroup,
            isTeacherSchoolGroup: methods.isTeacherSchoolGroup,
            isParentSchoolGroup: methods.isParentSchoolGroup,
            isAllSchoolMembersGroup: methods.isAllSchoolMembersGroup,
        }

        const buttons = methods.schoolSourceGroupCategoryButtons.call(ctx)

        expect(buttons.map((button: any) => button.key)).toEqual(['classes', 'teachers', 'parents', 'other-school-groups'])
        expect(buttons.map((button: any) => button.title)).toEqual(['Klassen', 'Lehrer', 'Eltern', 'Weitere Gruppen'])
    })

    it('keeps the four school source categories visible even before concrete groups are chosen', () => {
        const methods = (Groups as any).methods
        const ctx = {
            assignUsersDialog: {
                sourceGroups: [],
            },
            schoolSourceGroupsPanels: methods.schoolSourceGroupsPanels,
            isAutomaticSchoolGroup: methods.isAutomaticSchoolGroup,
            isTeacherSchoolGroup: methods.isTeacherSchoolGroup,
            isParentSchoolGroup: methods.isParentSchoolGroup,
            isAllSchoolMembersGroup: methods.isAllSchoolMembersGroup,
        }

        const buttons = methods.schoolSourceGroupCategoryButtons.call(ctx)

        expect(buttons.map((button: any) => button.title)).toEqual(['Klassen', 'Lehrer', 'Eltern', 'Weitere Gruppen'])
    })

    it('builds own source category buttons from available own source groups only', () => {
        const methods = (Groups as any).methods
        const ctx = {
            assignUsersDialog: {
                sourceGroups: [
                    { id: 1, type: 'own', name: 'Mathematik (1A)', teaching_course_id: 10, teaching_course_group_type: 'students' },
                    { id: 2, type: 'own', name: 'Mathematik (1A) Eltern', teaching_course_id: 10, teaching_course_group_type: 'parents', is_parent_group: true },
                    { id: 3, type: 'own', name: 'Freie Gruppe', teaching_course_id: null },
                    { id: 4, type: 'school', name: '1A', is_system_default: true },
                ],
            },
            ownSourceGroupsPanels: methods.ownSourceGroupsPanels,
            isAutomaticOwnCourseGroup: methods.isAutomaticOwnCourseGroup,
            isAutomaticOwnCourseParentGroup: methods.isAutomaticOwnCourseParentGroup,
        }

        const buttons = methods.ownSourceGroupCategoryButtons.call(ctx)

        expect(buttons.map((button: any) => button.key)).toEqual(['course-groups', 'course-parent-groups', 'own-groups'])
        expect(buttons.map((button: any) => button.title)).toEqual(['Kursgruppen', 'Eltern Kursgruppen', 'Eigene Gruppen'])
    })

    it('builds materials source category buttons from available materials source groups only', () => {
        const methods = (Groups as any).methods
        const ctx = {
            assignUsersDialog: {
                sourceGroups: [
                    { id: 1, type: 'materials', name: 'Materialteam' },
                    { id: 2, type: 'materials', name: 'Redaktion' },
                    { id: 3, type: 'school', name: '1A', is_system_default: true },
                ],
            },
            materialsSourceGroupsPanels: methods.materialsSourceGroupsPanels,
        }

        const buttons = methods.materialsSourceGroupCategoryButtons.call(ctx)

        expect(buttons.map((button: any) => button.key)).toEqual(['materials-groups'])
        expect(buttons.map((button: any) => button.title)).toEqual(['Materialgruppen'])
    })

    it('switches own takeover between school and own source collections', () => {
        const methods = (Groups as any).methods
        const ctx: any = {
            assignUsersDialog: {
                sourceGroupCollection: null,
                sourceGroupCategory: 'classes',
                bulkSourceGroupId: 3,
                sourceGroupId: 9,
                selectedSourceGroupMembers: [{ id: 1 }],
                selectedSourceGroupSourceMembers: [{ id: 2 }],
                selectedSourceGroupMembersLoading: true,
            },
            clearSelectedSourceGroup: methods.clearSelectedSourceGroup,
            defaultSourceGroupCategoryForCollection: methods.defaultSourceGroupCategoryForCollection,
        }

        methods.selectSourceGroupCollection.call(ctx, 'school')

        expect(ctx.assignUsersDialog.sourceGroupCollection).toBe('school')
        expect(ctx.assignUsersDialog.sourceGroupCategory).toBeNull()
        expect(ctx.assignUsersDialog.bulkSourceGroupId).toBeNull()
        expect(ctx.assignUsersDialog.sourceGroupId).toBeNull()
        expect(ctx.assignUsersDialog.selectedSourceGroupMembers).toEqual([])

        methods.selectSourceGroupCollection.call(ctx, 'school')

        expect(ctx.assignUsersDialog.sourceGroupCollection).toBeNull()
        expect(ctx.assignUsersDialog.sourceGroupCategory).toBeNull()
    })

    it('offers school, materials, and own takeover sources for own groups in that order', () => {
        const methods = (Groups as any).methods

        expect(methods.ownSourceGroupCollectionButtons.call({})).toEqual([
            { key: 'school', title: 'Schulgruppen', icon: 'mdi-domain' },
            { key: 'materials', title: 'Materialgruppen', icon: 'mdi-folder-multiple-outline' },
            { key: 'own', title: 'Eigene Gruppen', icon: 'mdi-account-group-outline' },
        ])
    })

    it('auto-selects the materials source category when choosing Materialgruppen', () => {
        const methods = (Groups as any).methods
        const ctx: any = {
            assignUsersDialog: {
                group: { id: 8, type: 'own' },
                sourceGroupCollection: null,
                sourceGroupCategory: null,
                bulkSourceGroupId: 3,
                sourceGroupId: 9,
                selectedSourceGroupMembers: [{ id: 1 }],
                selectedSourceGroupSourceMembers: [{ id: 2 }],
                selectedSourceGroupMembersLoading: true,
            },
            clearSelectedSourceGroup: methods.clearSelectedSourceGroup,
            defaultSourceGroupCategoryForCollection: methods.defaultSourceGroupCategoryForCollection,
        }

        methods.selectSourceGroupCollection.call(ctx, 'materials')

        expect(ctx.assignUsersDialog.sourceGroupCollection).toBe('materials')
        expect(ctx.assignUsersDialog.sourceGroupCategory).toBe('materials-groups')
        expect(ctx.assignUsersDialog.bulkSourceGroupId).toBeNull()
        expect(ctx.assignUsersDialog.sourceGroupId).toBeNull()
        expect(ctx.assignUsersDialog.selectedSourceGroupMembers).toEqual([])
    })

    it('returns the active source category buttons for own groups based on the selected collection', () => {
        const methods = (Groups as any).methods
        const ctx: any = {
            assignUsersDialog: {
                group: { id: 8, type: 'own' },
                sourceGroupCollection: 'own',
            },
            schoolSourceGroupCategoryButtons: vi.fn(() => [{ key: 'classes', title: 'Klassen' }]),
            materialsSourceGroupCategoryButtons: vi.fn(() => [{ key: 'materials-groups', title: 'Materialgruppen' }]),
            ownSourceGroupCategoryButtons: vi.fn(() => [{ key: 'own-groups', title: 'Eigene Gruppen' }]),
        }

        expect(methods.activeSourceGroupCategoryButtons.call(ctx)).toEqual([{ key: 'own-groups', title: 'Eigene Gruppen' }])

        ctx.assignUsersDialog.sourceGroupCollection = 'materials'

        expect(methods.activeSourceGroupCategoryButtons.call(ctx)).toEqual([{ key: 'materials-groups', title: 'Materialgruppen' }])

        ctx.assignUsersDialog.sourceGroupCollection = 'school'

        expect(methods.activeSourceGroupCategoryButtons.call(ctx)).toEqual([{ key: 'classes', title: 'Klassen' }])
    })

    it('returns the active source panel for own groups when Materialgruppen is selected', () => {
        const methods = (Groups as any).methods
        const ctx: any = {
            assignUsersDialog: {
                group: { id: 8, type: 'own' },
                sourceGroupCollection: 'materials',
            },
            activeSchoolSourceGroupsPanel: vi.fn(() => ({ key: 'classes', groups: [{ id: 1 }] })),
            activeMaterialsSourceGroupsPanel: vi.fn(() => ({ key: 'materials-groups', groups: [{ id: 2 }] })),
            activeOwnSourceGroupsPanel: vi.fn(() => ({ key: 'own-groups', groups: [{ id: 3 }] })),
        }

        expect(methods.activeSourceGroupsPanel.call(ctx)).toEqual({ key: 'materials-groups', groups: [{ id: 2 }] })
    })

    it('returns the active source category buttons for materials groups based on the selected collection', () => {
        const methods = (Groups as any).methods
        const ctx: any = {
            assignUsersDialog: {
                group: { id: 8, type: 'materials' },
                sourceGroupCollection: 'materials',
            },
            schoolSourceGroupCategoryButtons: vi.fn(() => [{ key: 'classes', title: 'Klassen' }]),
            materialsSourceGroupCategoryButtons: vi.fn(() => [{ key: 'materials-groups', title: 'Materialgruppen' }]),
        }

        expect(methods.activeSourceGroupCategoryButtons.call(ctx)).toEqual([{ key: 'materials-groups', title: 'Materialgruppen' }])

        ctx.assignUsersDialog.sourceGroupCollection = 'school'

        expect(methods.activeSourceGroupCategoryButtons.call(ctx)).toEqual([{ key: 'classes', title: 'Klassen' }])
    })

    it('returns the active materials source panel and falls back to the first available category', () => {
        const methods = (Groups as any).methods
        const ctx = {
            assignUsersDialog: {
                sourceGroupCategory: 'missing',
            },
            materialsSourceGroupCategoryButtons: vi.fn(() => [
                { key: 'materials-groups', title: 'Materialgruppen', groups: [{ id: 1 }] },
            ]),
        }

        expect(methods.activeMaterialsSourceGroupsPanel.call(ctx)).toEqual({ key: 'materials-groups', title: 'Materialgruppen', groups: [{ id: 1 }] })
    })

    it('hides the extra category buttons when only one source category exists', () => {
        const methods = (Groups as any).methods

        expect(methods.shouldShowSourceCategoryButtons.call({
            activeSourceGroupCategoryButtons: () => [{ key: 'materials-groups', title: 'Materialgruppen' }],
        })).toBe(false)

        expect(methods.shouldShowSourceCategoryButtons.call({
            activeSourceGroupCategoryButtons: () => [
                { key: 'classes', title: 'Klassen' },
                { key: 'teachers', title: 'Lehrer' },
            ],
        })).toBe(true)
    })

    it('returns the active own source panel and falls back to the first available own category', () => {
        const methods = (Groups as any).methods
        const ctx = {
            assignUsersDialog: {
                sourceGroupCategory: 'missing',
            },
            ownSourceGroupCategoryButtons: vi.fn(() => [
                { key: 'course-groups', title: 'Kursgruppen', groups: [{ id: 1 }] },
                { key: 'own-groups', title: 'Eigene Gruppen', groups: [{ id: 2 }] },
            ]),
        }

        expect(methods.activeOwnSourceGroupsPanel.call(ctx)).toEqual({ key: 'course-groups', title: 'Kursgruppen', groups: [{ id: 1 }] })

        ctx.assignUsersDialog.sourceGroupCategory = 'own-groups'

        expect(methods.activeOwnSourceGroupsPanel.call(ctx)).toEqual({ key: 'own-groups', title: 'Eigene Gruppen', groups: [{ id: 2 }] })
    })

    it('returns the active school source panel and falls back to the first available category', () => {
        const methods = (Groups as any).methods
        const ctx = {
            assignUsersDialog: {
                sourceGroupCategory: 'missing',
            },
            schoolSourceGroupCategoryButtons: vi.fn(() => [
                { key: 'classes', title: 'Klassen', groups: [{ id: 1 }] },
                { key: 'teachers', title: 'Lehrer', groups: [{ id: 2 }] },
            ]),
        }

        expect(methods.activeSchoolSourceGroupsPanel.call(ctx)).toEqual({ key: 'classes', title: 'Klassen', groups: [{ id: 1 }] })

        ctx.assignUsersDialog.sourceGroupCategory = 'teachers'

        expect(methods.activeSchoolSourceGroupsPanel.call(ctx)).toEqual({ key: 'teachers', title: 'Lehrer', groups: [{ id: 2 }] })
    })

    it('selects a school source category and clears stale source group selections', () => {
        const methods = (Groups as any).methods
        const ctx: any = {
            assignUsersDialog: {
                sourceGroupCategory: null,
                sourceGroupId: 99,
            },
            activeSourceGroupsPanel: vi.fn(() => ({
                key: 'classes',
                groups: [{ id: 1 }, { id: 2 }],
            })),
            clearSelectedSourceGroup: methods.clearSelectedSourceGroup,
        }

        methods.selectSchoolSourceGroupCategory.call(ctx, 'classes')

        expect(ctx.assignUsersDialog.sourceGroupCategory).toBe('classes')
        expect(ctx.assignUsersDialog.sourceGroupId).toBeNull()
    })

    it('toggles an already selected school source category off again', () => {
        const methods = (Groups as any).methods
        const ctx: any = {
            assignUsersDialog: {
                sourceGroupCategory: 'teachers',
                bulkSourceGroupId: 3,
                sourceGroupId: 9,
                selectedSourceGroupMembers: [{ id: 1 }],
                selectedSourceGroupSourceMembers: [{ id: 2 }],
                selectedSourceGroupMembersLoading: true,
            },
            activeSourceGroupsPanel: vi.fn(() => ({
                key: 'teachers',
                groups: [{ id: 2 }, { id: 3 }],
            })),
            clearSelectedSourceGroup: methods.clearSelectedSourceGroup,
        }

        methods.selectSchoolSourceGroupCategory.call(ctx, 'teachers')

        expect(ctx.assignUsersDialog.sourceGroupCategory).toBeNull()
        expect(ctx.assignUsersDialog.bulkSourceGroupId).toBeNull()
        expect(ctx.assignUsersDialog.sourceGroupId).toBeNull()
        expect(ctx.assignUsersDialog.selectedSourceGroupMembers).toEqual([])
        expect(ctx.assignUsersDialog.selectedSourceGroupSourceMembers).toEqual([])
        expect(ctx.assignUsersDialog.selectedSourceGroupMembersLoading).toBe(false)
    })

    it('loads members when selecting a source group for auswählen and toggles it off on second click', async () => {
        const methods = (Groups as any).methods
        const loadSelectedSourceGroupMembers = vi.fn()
        const ctx: any = {
            assignUsersDialog: {
                sourceGroupId: null,
                selectedSourceGroupMembers: [],
                selectedSourceGroupSourceMembers: [],
                selectedSourceGroupMembersLoading: false,
            },
            loadSelectedSourceGroupMembers,
            clearSelectedSourceGroup: methods.clearSelectedSourceGroup,
        }

        await methods.toggleSelectedSourceGroup.call(ctx, { id: 12, name: '1A' })

        expect(ctx.assignUsersDialog.sourceGroupId).toBe(12)
        expect(loadSelectedSourceGroupMembers).toHaveBeenCalledTimes(1)
        expect(loadSelectedSourceGroupMembers).toHaveBeenCalledWith({ id: 12, name: '1A' })

        await methods.toggleSelectedSourceGroup.call(ctx, { id: 12, name: '1A' })

        expect(ctx.assignUsersDialog.sourceGroupId).toBeNull()
        expect(ctx.assignUsersDialog.selectedSourceGroupMembers).toEqual([])
        expect(ctx.assignUsersDialog.selectedSourceGroupSourceMembers).toEqual([])
        expect(ctx.assignUsersDialog.selectedSourceGroupMembersLoading).toBe(false)
    })

    it('merges selected source-group members into one combined list', () => {
        const methods = (Groups as any).methods
        const ctx = {
            assignUsersDialog: {
                selectedSourceGroupMembers: [
                    { id: 7, user_id: 7, name: 'Registered User', email: 'registered@test.local' },
                ],
                selectedSourceGroupSourceMembers: [
                    { id: 101, user_id: 7, import116_id: 101, name: 'Registered User', email: 'registered@test.local', already_member: true, has_user_account: true },
                    { id: 102, user_id: null, import116_id: 102, name: 'Import Only', email: 'import@test.local', has_user_account: false },
                ],
            },
            readOnlyMemberKey: methods.readOnlyMemberKey,
            memberHasUserAccount: methods.memberHasUserAccount,
            mergeReadOnlyMember: methods.mergeReadOnlyMember,
            sortReadOnlyMembers: methods.sortReadOnlyMembers,
        }

        const rows = methods.selectedSourceGroupCombinedMembers.call(ctx)

        expect(rows).toEqual([
            { id: 102, user_id: null, import116_id: 102, name: 'Import Only', email: 'import@test.local', has_user_account: false, is_registered: false },
            { id: 101, user_id: 7, import116_id: 101, name: 'Registered User', email: 'registered@test.local', already_member: true, has_user_account: true, is_registered: true },
        ])
    })

    it('treats a selected source category as disabling the user search area', () => {
        const methods = (Groups as any).methods

        expect(methods.isSchoolSourceCategorySelected.call({
            assignUsersDialog: {
                group: { id: 1, type: 'school' },
                sourceGroupCategory: 'classes',
            },
        })).toBe(true)

        expect(methods.isSchoolSourceCategorySelected.call({
            assignUsersDialog: {
                group: { id: 2, type: 'school' },
                sourceGroupCategory: null,
            },
        })).toBe(false)

        expect(methods.isSchoolSourceCategorySelected.call({
            assignUsersDialog: {
                group: { id: 3, type: 'own' },
                sourceGroupCategory: 'own-groups',
            },
        })).toBe(true)
    })

    it('shows the source-members panel for automatic own course groups', () => {
        const methods = (Groups as any).methods
        const ctx = {
            assignUsersDialog: {
                group: { id: 10, type: 'own', teaching_course_id: 77 },
            },
            isAutomaticOwnCourseGroup: methods.isAutomaticOwnCourseGroup,
        }

        expect(methods.showSourceMembersPanel.call(ctx)).toBe(true)
    })

    it('shows the source-members panel for teacher school groups', () => {
        const methods = (Groups as any).methods
        const ctx = {
            assignUsersDialog: {
                group: { id: 11, type: 'school', name: 'Lehrer' },
            },
            isAutomaticOwnCourseGroup: methods.isAutomaticOwnCourseGroup,
        }

        expect(methods.showSourceMembersPanel.call(ctx)).toBe(true)
    })

    it('merges registered and all members into one read-only list and marks registered entries', () => {
        const methods = (Groups as any).methods
        const ctx = {
            assignUsersDialog: {
                group: { id: 11, type: 'school', name: '1A' },
                members: [
                    { id: 7, user_id: 7, name: 'Registered User', email: 'registered@test.local' },
                ],
                sourceMembers: [
                    { id: 101, user_id: 7, import116_id: 101, name: 'Registered User', email: 'registered@test.local', already_member: true, has_user_account: true },
                    { id: 102, user_id: null, import116_id: 102, name: 'Import Only', email: 'import@test.local', has_user_account: false },
                ],
            },
            showSourceMembersPanel: vi.fn(() => true),
            readOnlyMemberKey: methods.readOnlyMemberKey,
            memberHasUserAccount: methods.memberHasUserAccount,
            mergeReadOnlyMember: methods.mergeReadOnlyMember,
            sortReadOnlyMembers: methods.sortReadOnlyMembers,
        }

        const rows = methods.readOnlyCombinedMembers.call(ctx)

        expect(rows).toEqual([
            { id: 102, user_id: null, import116_id: 102, name: 'Import Only', email: 'import@test.local', has_user_account: false, is_registered: false },
            { id: 101, user_id: 7, import116_id: 101, name: 'Registered User', email: 'registered@test.local', already_member: true, has_user_account: true, is_registered: true },
        ])
    })

    it('does not mark parent contacts without user account as registered', () => {
        const methods = (Groups as any).methods
        const ctx = {
            assignUsersDialog: {
                group: { id: 12, type: 'school', name: '1A Eltern' },
                members: [
                    { id: 'import116.parent_contact:1:abc', name: 'Parent Contact', email: 'parent@test.local', has_user_account: false },
                ],
                sourceMembers: [
                    { id: 'import116.parent_contact:1:abc', name: 'Parent Contact', email: 'parent@test.local', has_user_account: false },
                ],
            },
            showSourceMembersPanel: vi.fn(() => true),
            readOnlyMemberKey: methods.readOnlyMemberKey,
            memberHasUserAccount: methods.memberHasUserAccount,
            mergeReadOnlyMember: methods.mergeReadOnlyMember,
            sortReadOnlyMembers: methods.sortReadOnlyMembers,
        }

        const rows = methods.readOnlyCombinedMembers.call(ctx)

        expect(rows).toEqual([
            { id: 'import116.parent_contact:1:abc', name: 'Parent Contact', email: 'parent@test.local', has_user_account: false, is_registered: false },
        ])
    })

    it('sorts read-only members by last_name and first_name', () => {
        const methods = (Groups as any).methods

        const rows = methods.sortReadOnlyMembers.call({}, [
            { id: 3, name: 'Zeta User', last_name: 'Zeta', first_name: 'Adam' },
            { id: 1, name: 'Alpha Berta', last_name: 'Alpha', first_name: 'Berta' },
            { id: 2, name: 'Alpha Anton', last_name: 'Alpha', first_name: 'Anton' },
        ])

        expect(rows.map((row: any) => row.id)).toEqual([2, 1, 3])
    })

    it('groups parents below students sorted by the student last name', () => {
        const methods = (Groups as any).methods
        const parents = [
            {
                id: 'parent-b',
                name: 'Berta Elternteil',
                children: [
                    { id: 2, name: 'Zander Anna', last_name: 'Zander', first_name: 'Anna', schoolclass: '1A' },
                    { id: 1, name: 'Adler Zoe', last_name: 'Adler', first_name: 'Zoe', schoolclass: '1A' },
                ],
            },
            {
                id: 'parent-a',
                name: 'Anton Elternteil',
                children: [
                    { id: 1, name: 'Adler Zoe', last_name: 'Adler', first_name: 'Zoe', schoolclass: '1A' },
                ],
            },
        ]
        const ctx = {
            assignUsersDialog: { group: { id: 12, type: 'school', name: '1A Eltern', is_parent_group: true } },
            isParentGroup: vi.fn(() => true),
            readOnlyCombinedMembers: vi.fn(() => parents),
            memberChildren: methods.memberChildren,
            readOnlyMemberKey: methods.readOnlyMemberKey,
            sortReadOnlyMembers: methods.sortReadOnlyMembers,
        }

        const groups = methods.readOnlyParentGroups.call(ctx)

        expect(groups.map((group: any) => group.name)).toEqual(['Adler Zoe', 'Zander Anna'])
        expect(groups[0].parents.map((parent: any) => parent.name)).toEqual(['Anton Elternteil', 'Berta Elternteil'])
        expect(groups[1].parents.map((parent: any) => parent.name)).toEqual(['Berta Elternteil'])
    })

    it('builds provider-based assignment payloads and selected member batches', () => {
        const methods = (Groups as any).methods
        const ctx = {
            memberAssignmentPayload: methods.memberAssignmentPayload,
            memberSelectionValue: methods.memberSelectionValue,
        }

        expect(methods.memberAssignmentPayload.call(ctx, {
            member_provider: 'import116.student',
            member_ref: 'import116.student:11',
        })).toMatchObject({
            member_provider: 'import116.student',
            member_ref: 'import116.student:11',
        })

        expect(methods.memberSelectionValue.call(ctx, {
            member_provider: 'teacher_list.teacher',
            member_ref: 'teacher_list.teacher:9',
        })).toBe('teacher_list.teacher:9')

        expect(methods.buildSelectedAssignableMemberPayloads.call(ctx, [
            { member_provider: 'import116.student', member_ref: 'import116.student:11' },
            { member_provider: 'teacher_list.teacher', member_ref: 'teacher_list.teacher:9' },
            { member_provider: 'user', member_ref: 'user:5' },
        ], [
            'teacher_list.teacher:9',
            'user:5',
        ])).toEqual([
            expect.objectContaining({ member_provider: 'teacher_list.teacher', member_ref: 'teacher_list.teacher:9' }),
            expect.objectContaining({ member_provider: 'user', member_ref: 'user:5' }),
        ])
    })

    it('schedules a reload while group sync is in progress', () => {
        vi.useFakeTimers()

        try {
            const methods = (Groups as any).methods
            const loadGroups = vi.fn()
            const ctx: any = {
                syncStatus: {
                    in_progress: true,
                    refresh_after_seconds: 8,
                },
                syncReloadTimer: null,
                loadGroups,
                clearSyncStatusReload: methods.clearSyncStatusReload,
            }

            methods.scheduleSyncStatusReload.call(ctx)

            expect(ctx.syncReloadTimer).not.toBeNull()

            vi.advanceTimersByTime(8000)

            expect(loadGroups).toHaveBeenCalledTimes(1)
            expect(ctx.syncReloadTimer).toBeNull()
        } finally {
            vi.useRealTimers()
        }
    })

    it('paginates dialog member lists in blocks of 100 entries', () => {
        const methods = (Groups as any).methods
        const members = Array.from({ length: 105 }, (_, index) => ({
            id: index + 1,
            name: `User ${index + 1}`,
            email: `user${index + 1}@test.local`,
        }))
        const ctx = {
            assignUsersDialog: {
                members,
                sourceMembers: [],
                membersPage: 2,
                readOnlyPage: 2,
            },
            showSourceMembersPanel: vi.fn(() => false),
            readOnlyCombinedMembers: methods.readOnlyCombinedMembers,
            readOnlyMemberKey: methods.readOnlyMemberKey,
            memberHasUserAccount: methods.memberHasUserAccount,
            mergeReadOnlyMember: methods.mergeReadOnlyMember,
            sortReadOnlyMembers: (rows: any[]) => rows,
            dialogPaginationSize: methods.dialogPaginationSize,
            shouldPaginateDialogList: methods.shouldPaginateDialogList,
            dialogPaginationPageCount: methods.dialogPaginationPageCount,
            normalizedDialogPage: methods.normalizedDialogPage,
            dialogPaginationSlice: methods.dialogPaginationSlice,
            paginatedAssignedMembers: methods.paginatedAssignedMembers,
            paginatedReadOnlyCombinedMembers: methods.paginatedReadOnlyCombinedMembers,
        }

        const assignedRows = methods.paginatedAssignedMembers.call(ctx)
        const readOnlyRows = methods.paginatedReadOnlyCombinedMembers.call(ctx)

        expect(assignedRows).toHaveLength(5)
        expect(assignedRows[0].id).toBe(101)
        expect(assignedRows[4].id).toBe(105)
        expect(readOnlyRows).toHaveLength(5)
        expect(readOnlyRows[0]).toMatchObject({ id: 101, is_registered: false })
        expect(methods.dialogPaginationSummary.call(ctx, 105, 2)).toBe('101-105 von 105')
    })

    it('clamps dialog pagination to the last available page after list changes', () => {
        const methods = (Groups as any).methods
        const ctx = {
            assignUsersDialog: {
                members: Array.from({ length: 150 }, (_, index) => ({ id: index + 1, name: `User ${index + 1}` })),
                sourceMembers: [],
                membersPage: 4,
                readOnlyPage: 3,
            },
            showSourceMembersPanel: vi.fn(() => false),
            readOnlyCombinedMembers: methods.readOnlyCombinedMembers,
            readOnlyMemberKey: methods.readOnlyMemberKey,
            memberHasUserAccount: methods.memberHasUserAccount,
            mergeReadOnlyMember: methods.mergeReadOnlyMember,
            sortReadOnlyMembers: (rows: any[]) => rows,
            dialogPaginationSize: methods.dialogPaginationSize,
            dialogPaginationPageCount: methods.dialogPaginationPageCount,
            normalizedDialogPage: methods.normalizedDialogPage,
            readOnlyPaginationItemCount: vi.fn(() => 150),
        }

        methods.syncDialogPagination.call(ctx)

        expect(ctx.assignUsersDialog.membersPage).toBe(2)
        expect(ctx.assignUsersDialog.readOnlyPage).toBe(2)
    })

    it('splits school groups into Klassen, Lehrer, Eltern, Gesamtgruppen, and Weitere Gruppen panels', () => {
        const methods = (Groups as any).methods
        const ctx = {
            groups: [
                { id: 1, type: 'school', name: '1A', is_system_default: true },
                { id: 2, type: 'school', name: 'Lehrer', is_system_default: true },
                { id: 3, type: 'school', name: '1A Eltern', is_parent_group: true, is_system_default: true },
                { id: 4, type: 'school', name: '6A', is_system_default: true },
                { id: 5, type: 'school', name: 'Alle Schulmitglieder', is_system_default: true, is_all_school_members_group: true },
                { id: 6, type: 'school', name: 'AG Robotik', is_system_default: false },
                { id: 7, type: 'materials', name: 'Materialteam' },
            ],
            groupsByType(type: string) {
                return this.groups.filter((group: any) => group.type === type)
            },
            isTeacherSchoolGroup: methods.isTeacherSchoolGroup,
            isParentSchoolGroup: methods.isParentSchoolGroup,
            isAllSchoolMembersGroup: methods.isAllSchoolMembersGroup,
            isAutomaticSchoolGroup: methods.isAutomaticSchoolGroup,
        }

        const panels = methods.schoolSectionPanels.call(ctx)

        expect(panels).toEqual([
            {
                key: 'classes',
                title: 'Klassen',
                metaLabel: '(automatisch erstellt)',
                icon: 'mdi-google-classroom',
                groups: [
                    { id: 1, type: 'school', name: '1A', is_system_default: true },
                    { id: 4, type: 'school', name: '6A', is_system_default: true },
                ],
            },
            {
                key: 'teachers',
                title: 'Lehrer',
                metaLabel: '(automatisch erstellt)',
                icon: 'mdi-account-tie',
                groups: [
                    { id: 2, type: 'school', name: 'Lehrer', is_system_default: true },
                ],
            },
            {
                key: 'parents',
                title: 'Eltern',
                metaLabel: '(automatisch erstellt)',
                icon: 'mdi-account-multiple-outline',
                groups: [
                    { id: 3, type: 'school', name: '1A Eltern', is_parent_group: true, is_system_default: true },
                ],
            },
            {
                key: 'school-members',
                title: 'Gesamtgruppen',
                metaLabel: '(automatisch erstellt)',
                icon: 'mdi-account-school-outline',
                groups: [
                    { id: 5, type: 'school', name: 'Alle Schulmitglieder', is_system_default: true, is_all_school_members_group: true },
                ],
            },
            {
                key: 'other-school-groups',
                title: 'Weitere Gruppen',
                metaLabel: null,
                icon: 'mdi-shape-outline',
                groups: [
                    { id: 6, type: 'school', name: 'AG Robotik', is_system_default: false },
                ],
            },
        ])
    })

    it('keeps school expandable panels closed by default', () => {
        const data = (Groups as any).data()

        expect(data.schoolSectionPanelsOpen).toEqual([])
    })

    it('keeps own expandable panels closed by default', () => {
        const data = (Groups as any).data()

        expect(data.ownSectionPanelsOpen).toEqual([])
    })

    it('splits own groups into Kursgruppen, Eltern Kursgruppen, and Eigene Gruppen panels', () => {
        const methods = (Groups as any).methods
        const ctx = {
            groups: [
                { id: 1, type: 'own', name: 'Mathematik (1A)', teaching_course_id: 10, teaching_course_group_type: 'students' },
                { id: 2, type: 'own', name: 'Freie Gruppe', teaching_course_id: null },
                { id: 3, type: 'own', name: 'Mathematik (1A) Eltern', teaching_course_id: 10, teaching_course_group_type: 'parents', is_parent_group: true },
                { id: 4, type: 'own', name: 'Deutsch (2B)', teaching_course_id: 11, teaching_course_group_type: 'students' },
                { id: 5, type: 'materials', name: 'Materialteam' },
            ],
            groupsByType(type: string) {
                return this.groups.filter((group: any) => group.type === type)
            },
            isAutomaticOwnCourseGroup: methods.isAutomaticOwnCourseGroup,
            isAutomaticOwnCourseParentGroup: methods.isAutomaticOwnCourseParentGroup,
        }

        const panels = methods.ownSectionPanels.call(ctx)

        expect(panels).toEqual([
            {
                key: 'course-groups',
                title: 'Kursgruppen',
                metaLabel: '(automatisch erstellt)',
                icon: 'mdi-google-classroom',
                groups: [
                    { id: 1, type: 'own', name: 'Mathematik (1A)', teaching_course_id: 10, teaching_course_group_type: 'students' },
                    { id: 4, type: 'own', name: 'Deutsch (2B)', teaching_course_id: 11, teaching_course_group_type: 'students' },
                ],
            },
            {
                key: 'course-parent-groups',
                title: 'Eltern Kursgruppen',
                metaLabel: '(automatisch erstellt)',
                icon: 'mdi-account-multiple-outline',
                groups: [
                    { id: 3, type: 'own', name: 'Mathematik (1A) Eltern', teaching_course_id: 10, teaching_course_group_type: 'parents', is_parent_group: true },
                ],
            },
            {
                key: 'own-groups',
                title: 'Eigene Gruppen',
                metaLabel: null,
                icon: 'mdi-account-group-outline',
                groups: [
                    { id: 2, type: 'own', name: 'Freie Gruppe', teaching_course_id: null },
                ],
            },
        ])
    })

    it('keeps the group counter chip in a right-aligned meta area', () => {
        const source = readFileSync('resources/js/pages/admin/groups/Groups.vue', 'utf8')

        expect(source).toContain('class="groups-row-meta"')
        expect(source).toContain('class="groups-row-counter-chip"')
        expect(source).toContain('v-model="schoolSectionPanelsOpen"')
        expect(source).toContain('v-model="ownSectionPanelsOpen"')
        expect(source).toContain('showSourceUsersCounter(group)')
        expect(source).toContain('schoolSectionPanels()')
        expect(source).toContain('ownSectionPanels()')
        expect(source).toContain('isParentSchoolGroup(group)')
        expect(source).toContain('isAllSchoolMembersGroup(group)')
        expect(source).toContain('isAutomaticSchoolGroup(group)')
        expect(source).toContain('class="groups-panel-title-wrap"')
        expect(source).toContain('class="groups-panel-title-meta"')
        expect(source).toContain("title: 'Klassen'")
        expect(source).toContain("title: 'Lehrer'")
        expect(source).toContain("title: 'Eltern'")
        expect(source).toContain("title: 'Gesamtgruppen'")
        expect(source).toContain("title: 'Weitere Gruppen'")
        expect(source).toContain("title: 'Kursgruppen'")
        expect(source).toContain("title: 'Eltern Kursgruppen'")
        expect(source).toContain("metaLabel: '(automatisch erstellt)'")
        expect(source).toContain('readOnlyCombinedMembers()')
        expect(source).toContain('paginatedReadOnlyCombinedMembers()')
        expect(source).toContain('paginatedReadOnlyParentGroups()')
        expect(source).toContain('paginatedAssignedMembers()')
        expect(source).toContain('readOnlyCombinedMembersLoading()')
        expect(source).toContain("return 'Lade Mitglieder ...'")
        expect(source).toContain("return 'Keine Schulmitglieder gefunden.'")
        expect(source).toContain('dialogPaginationSize()')
        expect(source).toContain('shouldPaginateDialogList(readOnlyPaginationItemCount())')
        expect(source).toContain('shouldPaginateDialogList(assignUsersDialog.members.length)')
        expect(source).toContain('dialogPaginationSummary(')
        expect(source).toContain('v-model="assignUsersDialog.readOnlyPage"')
        expect(source).toContain('v-model="assignUsersDialog.membersPage"')
        expect(source).toContain('class="groups-list-pagination"')
        expect(source).toContain('Synchronisierung läuft')
        expect(source).toContain('syncStatus.in_progress')
        expect(source).toContain('scheduleSyncStatusReload()')
        expect(source).toContain('clearSyncStatusReload()')
        expect(source).toContain('groups-embedded-explorer')
        expect(source).toContain('grid-template-columns: minmax(280px, 360px) minmax(0, 1fr);')
        expect(source).toContain('embeddedSelectedGroupType')
        expect(source).toContain('embeddedGroupTypeButtons()')
        expect(source).toContain('activeEmbeddedGroupPanels()')
        expect(source).toContain('embeddedPanelsOpen(activeEmbeddedGroupSection.type)')
        expect(source).toContain('updateEmbeddedPanelsOpen(activeEmbeddedGroupSection.type, $event)')
        expect(source).toContain('Alle Gruppen lesen')
        expect(source).toContain('Nur lesbar')
        expect(source).toContain('Materialgruppen')
        expect(source).toContain('memberAssignmentPayload(member)')
        expect(source).toContain('memberSelectionValue(memberOrValue)')
        expect(source).toContain('buildSelectedAssignableMemberPayloads(rows = [], selectedValues = [])')
        expect(source).toContain('members: normalizedMembers')
        expect(source).toContain('member_ids: memberIds')
        expect(source).toContain('member_provider')
        expect(source).toContain('member_ref')
        expect(source).toContain('member.member_type_label')
        expect(source).toContain('user.member_type_label')
        expect(source).toContain('member.is_registered')
        expect(source).toContain('mdi-check-circle')
        expect(source).toContain('title="Registriert"')
        expect(source).toContain('.groups-panel-title-meta {')
        expect(source).toContain('isDeleteDisabled(group)')
        expect(source).toContain('deleteButtonTitle(group)')
        expect(source).toContain('showInlineMemberManagementButton(group)')
        expect(source).toContain('showReadOnlyAutoManagedNotice()')
        expect(source).toContain('openManageMembersDialog(section.type, group)')
        expect(source).toContain('mdi-account-edit-outline')
        expect(source).toContain('membersExpanded: false')
        expect(source).toContain('toggleAssignedMembersExpanded()')
        expect(source).toContain('collapseTakeoverSection()')
        expect(source).toContain('isTakeoverSectionDisabled()')
        expect(source).toContain('schoolSourceGroupCategoryButtons()')
        expect(source).toContain('ownSourceGroupCategoryButtons()')
        expect(source).toContain('ownSourceGroupCollectionButtons()')
        expect(source).toContain('materialsSourceGroupCategoryButtons()')
        expect(source).toContain('materialsSourceGroupCollectionButtons()')
        expect(source).toContain('activeMaterialsSourceGroupsPanel()')
        expect(source).toContain('activeSourceGroupCategoryButtons()')
        expect(source).toContain('shouldShowSourceCategoryButtons()')
        expect(source).toContain('activeSourceGroupsPanel()')
        expect(source).toContain('selectSourceGroupCollection(collection.key)')
        expect(source).toContain('defaultSourceGroupCategoryForCollection(collectionKey)')
        expect(source).toContain('selectSourceGroupCategory(panel.key)')
        expect(source).toContain('source-collection-')
        expect(source).toContain('source-category-')
        expect(source).toContain('sourceGroupCollection: null')
        expect(source).toContain('sourceGroupCategory: null')
        expect(source).toContain("assignUsersDialog.sourceGroupCategory === panel.key ? 'primary' : 'grey-lighten-1'")
        expect(source).toContain("2. Von Gruppe übernehmen")
        expect(source).toContain("v-else-if=\"!assignUsersDialog.readOnly && assignUsersDialog.group?.type === 'own'\"")
        expect(source).toContain("v-else-if=\"!assignUsersDialog.readOnly && assignUsersDialog.group?.type === 'materials'\"")
        expect(source).toContain('Schulgruppen')
        expect(source).toContain('Eigene Gruppen')
        expect(source).toContain('Materialgruppen')
        expect(source).toContain("title: 'Kursgruppen'")
        expect(source).toContain("title: 'Eltern Kursgruppen'")
        expect(source).toContain("title: 'Materialgruppen'")
        expect(source).toContain(":class=\"{ 'groups-assign-section--disabled': isSchoolSourceCategorySelected() }\"")
        expect(source).toContain(":disabled=\"isSchoolSourceCategorySelected()\"")
        expect(source).toContain(":class=\"{ 'groups-assign-section--disabled': isTakeoverSectionDisabled() }\"")
        expect(source).toContain('isSchoolSourceCategorySelected()')
        expect(source).toContain('school-source-group-')
        expect(source).toContain('Keine Gruppen in dieser Kategorie.')
        expect(source).toContain('Alle übernehmen')
        expect(source).toContain('toggleSelectedSourceGroup(sourceGroup)')
        expect(source).toContain('selectedSourceGroup()')
        expect(source).toContain('selectedSourceGroupCombinedMembers()')
        expect(source).toContain('selectedSourceGroupMembersLoading')
        expect(source).toContain('loadSelectedSourceGroupMembers(sourceGroup)')
        expect(source).toContain('clearSelectedSourceGroup()')
        expect(source).toContain('selectedSourceMemberAssignedRecord(member)')
        expect(source).toContain('Hinzufügen')
        expect(source).toContain('Entfernen')
        expect(source).toContain('display_name: member.display_name ?? member.name ?? null')
        expect(source).toContain('showSourceUsersCounter(sourceGroup)')
        expect(source).toContain('Number(sourceGroup.source_users_count || 0) }}/{{ Number(sourceGroup.members_count || 0)')
        expect(source).toContain('activeSchoolSourceGroupsPanel() && !selectedSourceGroup()')
        expect(source).toContain('Andere Gruppe wählen')
        expect(source).toContain('selectSchoolSourceGroupCategory(panel.key)')
        expect(source).toContain("title: 'Klassen'")
        expect(source).toContain("title: 'Lehrer'")
        expect(source).toContain("title: 'Eltern'")
        expect(source).toContain("title: 'Weitere Gruppen'")
        expect(source).not.toContain('Keine Schulgruppen verfügbar.')
        expect(source).not.toContain('>Weiter<')
        expect(source).not.toContain('>Zurück<')
        expect(source).not.toContain('3. Von Lehrer:innen übernehmen')
        expect(source).not.toContain('4. Von Schüler:innen übernehmen')
        expect(source).not.toContain('openAssignUsersDialog(selectedGroupByType(section.type))')
        expect(source).not.toContain('mdi-account-plus-outline')
        expect(source).toContain('.groups-row-meta {')
        expect(source).toContain('.groups-list-pagination {')
        expect(source).toContain('justify-content: flex-end;')
        expect(source).toContain('margin-left: auto;')
    })
})
