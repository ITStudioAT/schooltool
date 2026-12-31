<template>
    <v-app>
        <ImpersonationTransitionOverlay />
        <ImpersonationMfaDialog />
        <v-dialog
            v-if="useTileNavigation"
            v-model="logoutConfirmationOpen"
            persistent
            max-width="420"
            aria-labelledby="admin-logout-title"
            aria-describedby="admin-logout-detail">
            <v-card rounded="lg">
                <v-card-title id="admin-logout-title">Von Schooltool abmelden?</v-card-title>
                <v-card-text id="admin-logout-detail">
                    Möchtest du deine Sitzung beenden?
                </v-card-text>
                <v-card-actions>
                    <v-spacer />
                    <v-btn variant="text" min-height="44" :disabled="logoutPending" @click="logoutConfirmationOpen = false">
                        Abbrechen
                    </v-btn>
                    <v-btn color="primary" variant="flat" min-height="44" :loading="logoutPending" :disabled="logoutPending" @click="confirmLogout">
                        Abmelden
                    </v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>
        <admin-navigation-drawer
            v-model="show_navigation_drawer"
            :is-visible="isAdminShellVisible && !useTileNavigation"
            :config="config"
            :shell-color="adminShellColor"
            :shell-text-color="adminShellTextColor"
            :is-loading="is_loading"
            :is-menu-interaction-disabled="isMenuInteractionDisabled"
            @navigate-menu-route="navigateMenuRoute"
            @call-item-click="callItemClick" />

        <admin-app-bar
            ref="adminAppBar"
            v-model="show_navigation_drawer"
            :is-visible="isAdminShellVisible"
            :selected-school-logo-src="selectedSchoolLogoSrc"
            :shell-color="adminShellColor"
            :shell-text-color="adminShellTextColor"
            :schoolwide-active-schoolyear="config?.schoolwide_active_schoolyear"
            :selected-schoolyear="config?.selected_schoolyear"
            :can-manage-schoolwide-schoolyear="canManageSchoolwideSchoolyear"
            :title="config?.selected_school?.long_name || ''"
            :installed-version="config?.version || ''"
            :tile-navigation="useTileNavigation"
            :tile-dashboard="isTileSurface"
            :preview-title="visibleTilePageTitle"
            :preview-home="visibleTileSurface === 'home'"
            :tile-color-scheme="useTileNavigation ? tileColorScheme : undefined"
            :preview-role="visibleTileSurface === 'home' && config?.roles?.includes('super_admin') ? 'Superadmin' : ''"
            :preview-rolling="isPreviewNavigation"
            :home-disabled="isMenuInteractionDisabled"
            :can-switch-admin-design="canSwitchAdminDesign"
            :admin-design-saving="adminDesignSaving"
            @update:admin-design="setAdminDesign"
            @navigate-home="navigateMenuRoute('/admin')">
            <template v-if="useTileNavigation && hopperMenuItem" #account-switch>
                <AdminMenuTile
                    :item="hopperMenuItem"
                    variant="header"
                    :disabled="isMenuInteractionDisabled"
                    @navigate-menu-route="navigateMenuRoute"
                    @call-item-click="callItemClick" />
            </template>
        </admin-app-bar>

        <v-main
            v-if="config"
            ref="adminMain"
            class="bg-background"
            :class="{
                'admin-workspace': isAdminShellVisible,
                'admin-workspace--tiles': isTileSurface,
                'admin-workspace--home': isTileMenu,
                'admin-workspace--restaurant': isRestaurantTileSurface,
                'admin-workspace--preview-rolling': isPreviewNavigation,
            }"
            :data-admin-color-scheme="useTileNavigation ? tileColorScheme : undefined">
            <v-progress-linear
                :active="is_loading > 0"
                absolute
                color="primary"
                height="3"
                indeterminate
                location="top"
                aria-label="Seite wird geladen" />
            <admin-import-completion-listener
                v-if="config.is_auth && config.user?.id"
                :key="config.user.id"
                :user-id="config.user.id" />
            <AdminRecentPlaces
                v-if="isAdminShellVisible && config.roles?.includes('super_admin')"
                :key="recentPlacesScope"
                :storage-scope="recentPlacesScope"
                :menu="config.menu"
                :show-teaching-preview="isTeachingPreviewEnabled"
                :disabled="isMenuInteractionDisabled"
                @navigate="navigateMenuRoute" />
            <admin-impersonation-alert
                :is-impersonating="isImpersonating"
                :current-impersonated-user-label="currentImpersonatedUserLabel"
                :impersonator-label="impersonatorLabel"
                @stop="stopImpersonationAndReturn" />
            <router-view v-slot="{ Component }">
                <Transition
                    name="admin-preview-roll"
                    :css="isPreviewNavigation"
                    :mode="isPreviewNavigation ? 'out-in' : undefined"
                    @before-leave="lockPreviewDuringLeave"
                    @before-enter="preparePreviewEntrance"
                    @after-enter="finishPreviewEntrance"
                    @enter-cancelled="unlockPreview"
                    @leave-cancelled="unlockPreview">
                    <div
                        v-if="(isTileSurface && tileSurface !== 'games') || isTileTeachingWorkspace"
                        :key="isTileTeachingWorkspace ? 'teaching' : isTileTeachingTools ? 'teaching-tools' : tileSurface"
                        :class="{
                            'admin-v4-surface': isTileSurface,
                            'admin-v4-surface--page': isCenteredTeachingPage || isRestaurantTileSurface || ['overview', 'profile', 'helpers', 'sepp', 'tutoring', 'aba', 'register-system'].includes(tileSurface),
                            'admin-v4-surface--course': tileSurface === 'teaching-course',
                            'admin-teaching-outlet': !isTileSurface && !isCenteredTeachingPage,
                        }">
                        <AdminTileNavigation
                            v-if="isTileMenu"
                            :menu="config.menu || []"
                            :account-email="config.user?.email || ''"
                            :disabled="isMenuInteractionDisabled"
                            :color-scheme="tileColorScheme"
                            :color-scheme-pending="Boolean(pendingTileColorScheme)"
                            :animations-enabled="tileAnimationsEnabled"
                            :animations-pending="pendingTileAnimations === config.user?.id"
                            :show-teaching-preview="isTeachingPreviewEnabled"
                            @update:color-scheme="setTileColorScheme"
                            @update:animations-enabled="setTileAnimations"
                            @navigate-menu-route="navigateTileRoute"
                            @call-item-click="callItemClick" />
                        <AdminTeachingPreview v-else-if="tileSurface === 'lehr-seite'" />
                        <component v-else-if="tileSurface === 'overview'" :is="Component" v4-overview />
                        <component v-else :is="Component" />
                    </div>
                </Transition>
                <KeepAlive include="Games" :max="1">
                    <component
                        v-if="(!isTileSurface || tileSurface === 'games') && !isTileTeachingWorkspace"
                        :is="Component"
                        :class="{ 'admin-v4-surface--page': tileSurface === 'games' }"
                        :key="Component?.type.name === 'Games' ? gamesSession : undefined" />
                </KeepAlive>
            </router-view>
            <its-notification />
        </v-main>

        <v-footer v-if="config" v-show="is_loading === 0" class="flex-grow-0">
            <v-row justify="center" no-gutters>
                <v-col cols="12" class="text-center">
                    <v-btn text variant="text" href="/homepage/impressum">Impressum</v-btn>
                    <v-btn text variant="text" @click="openCookiePrefs">Cookie-Einstellungen</v-btn>
                </v-col>
            </v-row>
        </v-footer>
    </v-app>
</template>

<script>
import AdminAppBar from '@/pages/admin/components/AdminAppBar.vue'
import AdminImportCompletionListener from '@/pages/admin/components/AdminImportCompletionListener.vue'
import AdminImpersonationAlert from '@/pages/admin/components/AdminImpersonationAlert.vue'
import AdminMenuTile from '@/pages/admin/components/AdminMenuTile.vue'
import AdminNavigationDrawer from '@/pages/admin/components/AdminNavigationDrawer.vue'
import AdminRecentPlaces from '@/pages/admin/components/AdminRecentPlaces.vue'
import AdminTeachingPreview from '@/pages/admin/components/AdminTeachingPreview.vue'
import AdminTileNavigation from '@/pages/admin/components/AdminTileNavigation.vue'
import ItsNotification from '@/pages/components/ItsNotification.vue'
import ImpersonationTransitionOverlay from '@/pages/components/ImpersonationTransitionOverlay.vue'
import ImpersonationMfaDialog from '@/pages/admin/components/ImpersonationMfaDialog.vue'
import { useAdminRouteNavigation } from '@/composables/useAdminRouteNavigation'
import { adminTileSurfaceTitle, resolveAdminTileSurface } from '@/composables/adminTeachingPreview'
import { resolveLightSchoolLogoSrc, resolveSelectedSchoolLogoSrc } from '@/helpers/adminSchoolLogo'
import { clearAdminRecentTargets } from '@/helpers/adminRecentPlacesStorage'
import { resolveAdminShellColor, resolveAdminShellTextColor } from '@/helpers/adminShellTheme'
import { normalizeAdminTileColorScheme } from '@/helpers/adminTileColorScheme'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useSchoolStore } from '@/stores/admin/SchoolStore'
import { useSchoolToolStore } from '@/stores/admin/SchoolToolStore'
import { resolveAdminRouteAccess } from '../../../routes/admin.js'
import { mapWritableState } from 'pinia'
import '../../../css/admin-tile-design.css'

export default {
    components: {
        AdminAppBar,
        AdminImportCompletionListener,
        AdminImpersonationAlert,
        AdminMenuTile,
        AdminNavigationDrawer,
        AdminRecentPlaces,
        AdminTeachingPreview,
        AdminTileNavigation,
        ItsNotification,
        ImpersonationTransitionOverlay,
        ImpersonationMfaDialog,
    },

    data() {
        return {
            adminStore: null,
            schoolStore: null,
            routeNavigation: null,
            isPreviewNavigation: false,
            tileSurfaceBeforeRoll: null,
            releasePreviewLayout: null,
            logoutConfirmationOpen: false,
            logoutPending: false,
            gamesSession: 0,
            pendingTileColorScheme: null,
            pendingTileAnimations: null,
            adminDesignSaving: false,
            admins: ['super_admin', 'admin', 'register_admin', 'teaching_admin', 'materials_admin', 'materials_moderator', 'teacher', 'lunch_admin', 'aba_teacher', 'studentstimetables_admin', 'studentstimetables_moderator'],
        }
    },

    computed: {
        ...mapWritableState(useAdminStore, ['config', 'is_loading', 'show_navigation_drawer', 'is_navigation_locked', 'is_struktur_modus', 'load_config']),
        selectedSchoolLogoSrc() {
            const logo = resolveSelectedSchoolLogoSrc(this.config?.selected_school?.logo)
            return this.isTileSurface && this.adminShellTextColor !== '#FFFFFF' ? resolveLightSchoolLogoSrc(logo) : logo
        },
        adminShellColor() {
            return resolveAdminShellColor(this.config?.selected_school, this.config?.user)
        },
        adminShellTextColor() {
            return resolveAdminShellTextColor(this.adminShellColor)
        },
        canManageSchoolwideSchoolyear() {
            const roles = this.config?.roles || []

            return roles.includes('super_admin') || roles.includes('admin')
        },
        canSwitchAdminDesign() {
            return this.config?.roles?.includes('super_admin') === true && !this.isImpersonating
        },
        isMenuInteractionDisabled() {
            return this.is_navigation_locked || this.isRouteNavigationPending || this.is_struktur_modus
        },
        isRouteNavigationPending() {
            return this.routeNavigation?.state?.isRouteNavigationPending || false
        },
        isImpersonating() {
            return !!this.config?.impersonation?.is_impersonating
        },
        isAdminShellVisible() {
            if (!this.config?.is_auth) return false
            if (this.$route.path === '/admin/login') return false
            const roles = this.config?.roles || []
            return roles.some((item) => this.admins.includes(item)) || this.isImpersonating || this.config.admin_tile_navigation_enabled === true
        },
        recentPlacesScope() {
            const userId = this.config?.user?.id

            return userId ? JSON.stringify([userId, this.config?.selected_school?.id, this.isImpersonating]) : null
        },
        useTileNavigation() {
            return this.isAdminShellVisible && this.config.admin_tile_navigation_enabled === true
        },
        tileColorScheme() {
            const user = this.config?.user
            const pending = this.pendingTileColorScheme
            return pending && pending.userId === user?.id
                ? pending.scheme
                : normalizeAdminTileColorScheme(user?.admin_tile_color_scheme)
        },
        isTileMenu() {
            return this.tileSurface === 'home'
        },
        tileAnimationsEnabled() {
            return this.config?.user?.admin_tile_animations_enabled !== false
        },
        isTeachingPreviewEnabled() {
            return this.useTileNavigation && import.meta.env.DEV && ['localhost', '127.0.0.1', '[::1]'].includes(window.location.hostname)
        },
        tileSurface() {
            return this.useTileNavigation ? resolveAdminTileSurface(this.$route, this.isTeachingPreviewEnabled) : null
        },
        isTileSurface() {
            return Boolean(this.tileSurface)
        },
        isRestaurantTileSurface() {
            return this.tileSurface === 'restaurant' || this.tileSurface === 'restaurant-menu-plan'
        },
        isTileTeachingWorkspace() {
            return this.useTileNavigation && this.$route.meta?.teachingWorkspace === true
        },
        isTileTeachingTools() {
            return this.tileSurface?.startsWith('teaching-tools-') === true
        },
        isCenteredTeachingPage() {
            return this.tileSurface?.startsWith('teaching-') === true
        },
        tilePageTitle() {
            return adminTileSurfaceTitle(this.tileSurface)
        },
        visibleTileSurface() {
            return this.tileSurfaceBeforeRoll ?? this.tileSurface
        },
        visibleTilePageTitle() {
            return adminTileSurfaceTitle(this.visibleTileSurface)
        },
        hopperMenuItem() {
            return this.config?.menu?.find((item) => item.children?.some((child) => child.click === 'switchHopperAccount'))
        },
        impersonatorLabel() {
            const impersonator = this.config?.impersonation?.impersonator
            if (!impersonator) return 'meinem Benutzer'
            const name = `${impersonator.last_name || ''} ${impersonator.first_name || ''}`.trim()
            const displayName = name || impersonator.email || 'meinem Benutzer'
            const email = impersonator.email ? String(impersonator.email).trim() : ''
            const schoolName = impersonator.school_name || ''
            const detailParts = [email, schoolName].filter((item) => !!String(item || '').trim())
            return detailParts.length >= 1 ? `${displayName} (${detailParts.join(' | ')})` : displayName
        },
        currentImpersonatedUserLabel() {
            const user = this.config?.user || {}
            const name = `${user.last_name || ''} ${user.first_name || ''}`.trim()
            const displayName = name || user.email || 'Benutzer'
            const email = user.email ? String(user.email).trim() : ''
            const schoolName = this.config?.selected_school?.long_name || this.config?.selected_school?.short_name || ''
            const detailParts = [email, schoolName].filter((item) => !!String(item || '').trim())
            return detailParts.length >= 1 ? `${displayName} (${detailParts.join(' | ')})` : displayName
        },
    },

    watch: {
        $route(to, from) {
            const previousSurface = this.useTileNavigation ? resolveAdminTileSurface(from, this.isTeachingPreviewEnabled) : null
            const withinTeaching = from.meta?.teachingWorkspace && to.meta?.teachingWorkspace
            const withinTeachingTools = previousSurface?.startsWith('teaching-tools-') && this.isTileTeachingTools
            const usesCachedGamesOutlet = previousSurface === 'games' || this.tileSurface === 'games'
            this.isPreviewNavigation = Boolean(this.tileAnimationsEnabled && previousSurface && this.tileSurface && previousSurface !== this.tileSurface
                && !withinTeaching && !withinTeachingTools && !usesCachedGamesOutlet)
            this.tileSurfaceBeforeRoll = this.isPreviewNavigation ? previousSurface : null
            if (!this.isPreviewNavigation) this.stopPreviewLayoutSync()
        },
    },

    async beforeMount() {
        this.adminStore = useAdminStore()
        this.schoolStore = useSchoolStore()
        this.routeNavigation = useAdminRouteNavigation({
            router: this.$router,
            getCurrentRoute: () => this.$route,
            adminStore: this.adminStore,
        })
        this.routeNavigation.registerRouteNavigationHooks()
        this.adminStore.is_loading++
        try {
            this.adminStore.initialize(this.$router)
            if (!this.adminStore.config) {
                const isAdminHomeRoute = this.isAdminHomeRoute()
                await this.adminStore.loadConfig({
                    includeSchoolInfos: isAdminHomeRoute,
                    includeEnvironmentVersions: isAdminHomeRoute,
                })
            }
        } finally {
            this.adminStore.is_loading = Math.max(0, Number(this.adminStore.is_loading || 0) - 1)
        }
    },
    mounted() {
        window.addEventListener('pageshow', this.resetGamesAfterDocumentRestore)
    },
    unmounted() {
        window.removeEventListener('pageshow', this.resetGamesAfterDocumentRestore)
        this.routeNavigation?.unregisterRouteNavigationHooks()
        this.stopPreviewLayoutSync()
    },

    methods: {
        lockPreviewDuringLeave(surface) {
            if (!this.isPreviewNavigation) return
            surface.inert = true
            this.startPreviewLayoutSync()
        },
        startPreviewLayoutSync() {
            if (this.releasePreviewLayout || typeof ResizeObserver === 'undefined') return

            const bar = this.$refs.adminAppBar?.getPreviewBarElement()
            const main = this.$refs.adminMain?.$el
            if (!bar || !main) return

            const border = parseFloat(getComputedStyle(bar).borderBottomWidth) || 0
            const setHeight = height => main.style.setProperty('--admin-preview-bar-height', `${height - border}px`)
            setHeight(bar.getBoundingClientRect().height)
            const observer = new ResizeObserver(([entry]) => {
                setHeight(entry.borderBoxSize?.[0]?.blockSize ?? bar.getBoundingClientRect().height)
            })
            observer.observe(bar, { box: 'border-box' })
            this.releasePreviewLayout = () => {
                observer.disconnect()
                main.style.removeProperty('--admin-preview-bar-height')
            }
        },
        stopPreviewLayoutSync() {
            this.releasePreviewLayout?.()
            this.releasePreviewLayout = null
        },
        preparePreviewEntrance(surface) {
            if (!this.isPreviewNavigation) return
            this.tileSurfaceBeforeRoll = null
            surface.inert = true
            window.scrollTo({ top: 0, behavior: 'instant' })
        },
        unlockPreview(surface) {
            surface.inert = false
        },
        finishPreviewEntrance(surface) {
            this.unlockPreview(surface)
            if (!this.isPreviewNavigation || !surface.isConnected) return

            this.stopPreviewLayoutSync()
            this.isPreviewNavigation = false
            if (this.tilePageTitle) {
                this.$refs.adminAppBar?.focusPreviewTitle()
                return
            }

            const heading = surface.querySelector('h1')
            if (!heading) return
            heading.tabIndex = -1
            heading.focus({ preventScroll: true })
        },
        resetGamesAfterDocumentRestore(event) {
            if (event.persisted) this.gamesSession++
        },
        isAdminHomeRoute() {
            return (this.$route?.path || '').replace(/\/+$/, '') === '/admin'
        },

        async navigateMenuRoute(target) {
            const previousRoute = this.$route?.fullPath
            await this.routeNavigation?.navigateMenuRoute(target, this.isMenuInteractionDisabled)

            if (this.useTileNavigation && !this.isPreviewNavigation && this.isAdminHomeRoute() && this.$route.fullPath !== previousRoute) {
                window.scrollTo({ top: 0, behavior: 'instant' })
            }
        },
        navigateTileRoute(target) {
            return this.navigateMenuRoute(target === '/admin' ? '/admin?view=overview' : target)
        },
        async setAdminDesign(enabled) {
            const userId = this.config?.user?.id
            if (!userId || !this.canSwitchAdminDesign || this.isMenuInteractionDisabled || this.adminDesignSaving || enabled === this.useTileNavigation) return

            this.adminDesignSaving = true
            const schoolTool = useSchoolToolStore()
            try {
                const loaded = await schoolTool.loadConfig()
                if (!loaded || !schoolTool.data?.id || !this.canSwitchAdminDesign || this.config?.user?.id !== userId) return

                await schoolTool.saveModuleStatuses({
                    id: schoolTool.data.id,
                    version_four_features: { admin_design: enabled },
                })
            } finally {
                this.adminDesignSaving = false
            }
        },
        async setTileColorScheme(scheme) {
            const userId = this.config?.user?.id
            if (!userId || this.pendingTileColorScheme || scheme === this.tileColorScheme) return

            this.pendingTileColorScheme = { userId, scheme }
            try {
                await this.adminStore.saveAdminTileColorScheme(scheme)
            } finally {
                this.pendingTileColorScheme = null
            }
        },
        async setTileAnimations(enabled) {
            const userId = this.config?.user?.id
            if (!userId || this.pendingTileAnimations === userId || enabled === this.tileAnimationsEnabled) return

            this.pendingTileAnimations = userId
            try {
                await this.adminStore.saveAdminTileAnimations(enabled)
            } finally {
                if (this.pendingTileAnimations === userId) this.pendingTileAnimations = null
            }
        },
        async logout() {
            if (!(await this.adminStore.executeLogout())) return false
            clearAdminRecentTargets()
            window.location.replace('/admin/login')
            return true
        },
        async confirmLogout() {
            if (!this.logoutConfirmationOpen || this.logoutPending) return
            this.logoutPending = true
            try {
                if (await this.logout()) this.logoutConfirmationOpen = false
            } finally {
                this.logoutPending = false
            }
        },
        async stopImpersonationAndReturn() {
            const returnUrl = await this.adminStore.stopImpersonation()
            if (!returnUrl) return
            window.location.replace(returnUrl)
        },
        openCookiePrefs() {
            if (typeof window.showHideToggleCookiePreferencesModal === 'function') {
                window.showHideToggleCookiePreferencesModal()

                return
            }

            setTimeout(() => {
                if (typeof window.showHideToggleCookiePreferencesModal === 'function') {
                    window.showHideToggleCookiePreferencesModal()

                    return
                }

                console.warn('Cookie consent function not loaded yet.')
            }, 300)
        },
        async switchHopperAccount(item) {
            const targetUserId = Number(item?.target_user_id)
            const currentRouteTarget = this.$route?.fullPath || '/admin'

            if (!Number.isInteger(targetUserId) || targetUserId <= 0 || this.isMenuInteractionDisabled) {
                return
            }

            if (!(await this.schoolStore.switchHopperAccount(targetUserId))) {
                return
            }

            const nextConfig = await this.adminStore.loadConfig({ navigationOnly: true })
            this.redirectToPostHopTarget(currentRouteTarget, nextConfig || {})
        },
        resolvePostHopTarget(target, config = this.adminStore?.config) {
            if (typeof target !== 'string' || target.trim() === '') {
                return '/admin'
            }

            const resolvedRoute = this.$router?.resolve(target)
            const normalizedPath = resolvedRoute?.path || target
            const routeAccess = resolveAdminRouteAccess(normalizedPath)

            if (!routeAccess) {
                return '/admin'
            }

            if (routeAccess.public || !routeAccess.capability) {
                return target
            }

            return config?.capabilities?.[routeAccess.capability] === true ? target : '/admin'
        },
        redirectToPostHopTarget(target, config) {
            window.location.assign(this.resolvePostHopTarget(target, config))
        },
        callItemClick(item) {
            const fnName = item.click
            if (fnName === 'logout' && this.useTileNavigation) {
                this.logoutConfirmationOpen = true
                return
            }
            if (fnName && typeof this[fnName] === 'function') {
                this[fnName](item)
            } else {
                console.warn('menu item click not found:', fnName)
            }
        },
    },
}
</script>

<style scoped>
.admin-workspace--tiles,
.admin-workspace.admin-workspace--restaurant { background-color: var(--v4-canvas) !important; }
.admin-workspace.admin-workspace--home { background-color: var(--v4-home-canvas) !important; }
.admin-teaching-outlet { display: contents; }
.admin-v4-surface--page {
    max-width: 1440px;
    margin-inline: auto;
    padding: 16px clamp(15px, 4vw, 56px) 25px;
}
.admin-v4-surface--course {
    max-width: none;
    padding-inline: clamp(8px, 1.1vw, 16px);
}
.admin-workspace--preview-rolling {
    padding-top: var(--admin-preview-bar-height, var(--v-layout-top));
    transition: none;
    overflow-anchor: none;
}
.admin-preview-roll-enter-active,
.admin-preview-roll-leave-active {
    animation: admin-preview-roll-open var(--preview-roll-duration) var(--preview-roll-easing) both;
}
.admin-preview-roll-leave-active {
    --preview-roll-duration: calc(450ms / 1.69);
    --preview-roll-easing: cubic-bezier(.28, .28, .66, .92);
    animation-direction: reverse;
}
.admin-preview-roll-enter-active {
    --preview-roll-duration: calc(500ms / 1.69);
    --preview-roll-easing: cubic-bezier(.22, .58, .36, 1);
}
@keyframes admin-preview-roll-open {
    from {
        clip-path: inset(0 0 100% 0);
        transform: translateY(clamp(-62px, -7vh, -38px));
    }
    to {
        clip-path: inset(0 0 0 0);
        transform: translateY(0);
    }
}
</style>
