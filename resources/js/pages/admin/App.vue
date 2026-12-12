<template>
    <v-app>
        <ImpersonationTransitionOverlay />
        <ImpersonationMfaDialog />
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
            :tile-dashboard="isTileMenu"
            :schoolyear-target="tileSchoolyearTarget"
            :home-disabled="isMenuInteractionDisabled"
            @navigate-home="navigateMenuRoute('/admin')">
            <template v-if="useTileNavigation && !isTileMenu && hopperMenuItem" #account-switch>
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
            class="bg-background"
            :class="{ 'admin-workspace': isAdminShellVisible, 'admin-workspace--tiles': isTileMenu }"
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
            <admin-impersonation-alert
                :is-impersonating="isImpersonating"
                :current-impersonated-user-label="currentImpersonatedUserLabel"
                :impersonator-label="impersonatorLabel"
                @stop="stopImpersonationAndReturn" />
            <AdminTileNavigation
                v-if="isTileMenu"
                :menu="config.menu || []"
                :account-email="config.user?.email || ''"
                :super-admin="config.roles?.includes('super_admin')"
                :disabled="isMenuInteractionDisabled"
                :color-scheme="tileColorScheme"
                :color-scheme-pending="Boolean(pendingTileColorScheme)"
                @update:color-scheme="setTileColorScheme"
                @set-schoolyear-target="tileSchoolyearTarget = $event"
                @navigate-menu-route="navigateTileRoute"
                @call-item-click="callItemClick" />
            <router-view v-slot="{ Component }">
                <KeepAlive include="Games" :max="1">
                    <component
                        v-if="!isTileMenu"
                        :is="Component"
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
import AdminTileNavigation from '@/pages/admin/components/AdminTileNavigation.vue'
import ItsNotification from '@/pages/components/ItsNotification.vue'
import ImpersonationTransitionOverlay from '@/pages/components/ImpersonationTransitionOverlay.vue'
import ImpersonationMfaDialog from '@/pages/admin/components/ImpersonationMfaDialog.vue'
import { useAdminRouteNavigation } from '@/composables/useAdminRouteNavigation'
import { resolveLightSchoolLogoSrc, resolveSelectedSchoolLogoSrc } from '@/helpers/adminSchoolLogo'
import { resolveAdminShellColor, resolveAdminShellTextColor } from '@/helpers/adminShellTheme'
import { normalizeAdminTileColorScheme } from '@/helpers/adminTileColorScheme'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useSchoolStore } from '@/stores/admin/SchoolStore'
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
            gamesSession: 0,
            tileSchoolyearTarget: null,
            pendingTileColorScheme: null,
            admins: ['super_admin', 'admin', 'register_admin', 'teaching_admin', 'materials_admin', 'materials_moderator', 'teacher', 'lunch_admin', 'aba_teacher', 'studentstimetables_admin', 'studentstimetables_moderator'],
        }
    },

    computed: {
        ...mapWritableState(useAdminStore, ['config', 'is_loading', 'show_navigation_drawer', 'is_navigation_locked', 'is_struktur_modus', 'load_config']),
        selectedSchoolLogoSrc() {
            const logo = resolveSelectedSchoolLogoSrc(this.config?.selected_school?.logo)
            return this.isTileMenu && this.adminShellTextColor !== '#FFFFFF' ? resolveLightSchoolLogoSrc(logo) : logo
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
            const view = this.$route?.query?.view
            return this.useTileNavigation && this.isAdminHomeRoute() && !['overview', 'home'].includes(view)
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
    },

    methods: {
        resetGamesAfterDocumentRestore(event) {
            if (event.persisted) this.gamesSession++
        },
        isAdminHomeRoute() {
            return (this.$route?.path || '').replace(/\/+$/, '') === '/admin'
        },

        async navigateMenuRoute(target) {
            const previousRoute = this.$route?.fullPath
            await this.routeNavigation?.navigateMenuRoute(target, this.isMenuInteractionDisabled)

            if (this.useTileNavigation && this.isAdminHomeRoute() && this.$route.fullPath !== previousRoute) {
                window.scrollTo({ top: 0, behavior: 'instant' })
            }
        },
        navigateTileRoute(target) {
            return this.navigateMenuRoute(target === '/admin' ? '/admin?view=overview' : target)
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
        async logout() {
            if (!(await this.adminStore.executeLogout())) return
            window.location.replace('/admin/login')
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
.admin-workspace--tiles { background-color: var(--v4-canvas) !important; }
</style>
