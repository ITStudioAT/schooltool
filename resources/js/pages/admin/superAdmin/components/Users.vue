<template>
    <v-col cols="12" xl="11" v-if="users">
        <section class="crud-shell admin-card ai-glass-panel" :class="{ 'is-disabled': action != '' }">
            <div class="admin-card-head crud-head mb-4">
                <div>
                    <div class="admin-card-eyebrow">Verwaltung</div>
                    <h2 class="admin-card-title crud-title">Benutzer Accounts</h2>
                </div>

                <div class="admin-kpi-grid crud-kpis">
                    <div class="kpi-card ai-glass-panel">
                        <div class="kpi-label">Gesamt</div>
                        <div class="kpi-value">{{ totalUsersCount }}</div>
                    </div>
                </div>
            </div>

            <div class="crud-content-grid">
                <section class="admin-card ai-glass-panel crud-main-card pa-3">
                    <div class="d-grid ga-3 mb-3">
                        <div class="empty-state crud-search-panel">
                            <v-select
                                v-if="isCurrentUserSuperAdmin() && managementSchools.length"
                                :model-value="userStore.managementSchoolId ?? homeSchoolId"
                                :items="managementSchools"
                                :item-title="school => school.long_name || school.short_name || String(school.id)"
                                item-value="id"
                                label="Schule für die Benutzerverwaltung"
                                :disabled="Boolean(action) || approvalDialog || accountConfirmation || recoveryBusy"
                                @update:model-value="changeManagementSchool" />
                            <SearchField :store="userStore" selected_field="selected_users" />
                        </div>

                        <div class="d-flex flex-wrap ga-2" :disabled="action != ''">
                            <v-btn
                                :color="selected_role == null ? 'primary' : 'secondary'"
                                variant="tonal"
                                rounded="lg"
                                class="text-caption"
                                @click="selected_role = null">
                                Alle
                            </v-btn>
                            <v-btn
                                v-for="role in roles"
                                :key="role.name"
                                :color="selected_role == role.name ? 'primary' : 'secondary'"
                                variant="tonal"
                                rounded="lg"
                                class="text-caption"
                                @click="changeSelectedRole(role.name)">
                                {{ role.name }}
                            </v-btn>
                        </div>

                        <div class="d-flex flex-wrap ga-2" :disabled="action != ''">
                            <v-btn color="primary" variant="tonal" rounded="lg" class="text-caption" @click="selectAll">
                                Alle auswählen [{{ Math.max(0, users.length - selected_users.length) }}]
                            </v-btn>
                            <v-btn color="primary" variant="text" rounded="lg" class="text-caption" @click="unselectAll">
                                Alle abwählen [{{ selected_users.length }}]
                            </v-btn>
                        </div>
                    </div>

                    <div class="empty-state pa-2" v-if="users.length === 0">Keine Benutzer gefunden.</div>
                    <div class="empty-state pa-2" v-else>
                        <v-list
                            dense
                            variant="flat"
                            class="crud-list"
                            select-strategy="leaf"
                            v-model:selected="selected_users"
                            color="success-lighten-2">
                            <v-list-item
                                v-for="item in users"
                                :key="item.id"
                                :value="item.id"
                                class="crud-list-item"
                                :class="{ 'is-selected': isSelectedUser(item.id) }">
                                <template #title>
                                    <div class="person-row crud-item-row">
                                        <div class="d-flex align-start" style="min-width: 0">
                                            <div class="person-body" style="min-width: 0">
                                                <div class="person-name d-flex align-center ga-1">
                                                    <v-icon v-if="!item.is_active" color="error" size="14" icon="mdi-lock" />
                                                    {{ item.last_name }} {{ item.first_name }}
                                                </div>
                                                <div class="person-roles person-roles-chips">
                                                    <v-chip
                                                        v-for="roleName in normalizeRoleNames(item.roles)"
                                                        :key="`${item.id}-${roleName}`"
                                                        size="x-small"
                                                        rounded="lg"
                                                        class="person-role-chip"
                                                        color="primary"
                                                        variant="tonal">
                                                        {{ formatRoleLabel(roleName) }}
                                                    </v-chip>
                                                    <v-chip
                                                        v-if="normalizeRoleNames(item.roles).length === 0"
                                                        size="x-small"
                                                        rounded="lg"
                                                        class="person-role-chip"
                                                        color="primary"
                                                        variant="outlined">
                                                        Keine Rolle
                                                    </v-chip>
                                                </div>
                                                <div v-if="normalizedSchoolclass(item.schoolclass)" class="person-schoolclass">
                                                    Klasse {{ normalizedSchoolclass(item.schoolclass) }}
                                                </div>
                                                <div class="person-email-row">
                                                    <span class="person-email">{{ item.email }}</span>
                                                    <v-btn
                                                        v-if="item.email"
                                                        icon="mdi-content-copy"
                                                        variant="text"
                                                        density="compact"
                                                        size="x-small"
                                                        class="person-email-copy"
                                                        :aria-label="`E-Mail-Adresse kopieren: ${item.email}`"
                                                        :title="`E-Mail-Adresse kopieren: ${item.email}`"
                                                        @click.stop="copyText(item.email)" />
                                                </div>
                                                <div class="person-account-meta">
                                                    <span class="person-account-meta__item" :class="{ 'is-missing': !item.email_verified_at }">
                                                        E-Mail: {{ item.email_verified_at || 'Nein' }}
                                                    </span>
                                                    <span class="person-account-meta__item" :class="{ 'is-missing': !item.confirmed_at }">
                                                        Bestätigt: {{ item.confirmed_at || 'Nein' }}
                                                    </span>
                                                    <span class="person-account-meta__item">
                                                        Letztes Login: {{ item.login_at || 'Nie' }}
                                                    </span>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </template>
                            </v-list-item>
                        </v-list>
                    </div>

                    <div class="empty-state crud-pagination mt-3 pa-3">
                        <Pagination :meta="meta" :store="userStore" selected_field="selected_users" />
                    </div>
                </section>

                <aside class="crud-side-stack">
                    <section class="admin-card ai-glass-panel">
                        <div class="admin-card-head mb-2">
                            <div>
                                <div class="admin-card-eyebrow">Aktionen</div>
                                <h3 class="admin-card-title">Benutzer verwalten</h3>
                            </div>
                        </div>
                        <div class="kpi-sub" style="margin-top: -2px">Verfügbare Schritte für die aktuelle Auswahl.</div>

                        <div class="crud-actions-primary">
                            <v-btn block color="primary" variant="flat" rounded="lg" prepend-icon="mdi-plus" @click="createUser">
                                Hinzufügen
                            </v-btn>
                        </div>

                        <template v-if="selected_users.length >= 1">
                            <v-divider class="crud-actions-divider" />
                            <div class="crud-actions-secondary">
                                <template v-if="selected_users.length == 1">
                                    <v-btn
                                        v-if="isCurrentUserSuperAdmin() || !hasSuperAdminRole(selectedUser(selected_users[0]))"
                                        block
                                        color="primary"
                                        variant="tonal"
                                        rounded="lg"
                                        prepend-icon="mdi-pencil"
                                        @click="editUser(selected_users[0])">
                                        Ändern
                                    </v-btn>
                                    <ImpersonateAccountButton v-if="!userStore.managementSchoolId" block :account="selectedUser(selected_users[0])"
                                        :return-query="returnAccountQuery(selected_users[0])" />

                                    <v-btn
                                        v-if="
                                            selectedUser(selected_users[0])?.is_active &&
                                            !hasProtectedAdminRole(selectedUser(selected_users[0]))
                                        "
                                        block
                                        color="error"
                                        variant="tonal"
                                        rounded="lg"
                                        class="crud-action-btn-offset"
                                        prepend-icon="mdi-lock"
                                        @click="requestStatusChange(selected_users[0], false)">
                                        Sperren
                                    </v-btn>
                                    <v-btn
                                        v-else-if="!selectedUser(selected_users[0])?.is_active &&
                                            (isCurrentUserSuperAdmin() || !hasSuperAdminRole(selectedUser(selected_users[0])))"
                                        block
                                        color="success"
                                        variant="tonal"
                                        rounded="lg"
                                        class="crud-action-btn-offset"
                                        prepend-icon="mdi-lock-open"
                                        @click="requestStatusChange(selected_users[0], true)">
                                        Entsperren
                                    </v-btn>
                                </template>

                                    <v-btn
                                        block
                                        color="warning"
                                        variant="tonal"
                                        rounded="lg"
                                        class="crud-action-btn-offset"
                                        prepend-icon="mdi-delete"
                                        @click="deleteUser">
                                        Löschen
                                    </v-btn>

                                    <v-btn
                                        block
                                        color="primary"
                                        variant="tonal"
                                        rounded="lg"
                                        class="crud-action-btn-offset"
                                        prepend-icon="mdi-email-check"
                                        @click="markSelectedAccountStatus('verification_link')">
                                        Bestätigungslink
                                    </v-btn>

                                    <v-btn
                                        block
                                        color="primary"
                                        variant="tonal"
                                        rounded="lg"
                                        class="crud-action-btn-offset"
                                        prepend-icon="mdi-account-check"
                                        @click="markSelectedAccountStatus('confirmed_at')">
                                        Bestätigen
                                    </v-btn>
                                </div>
                            </template>
                        </section>
                </aside>
            </div>
        </section>
    </v-col>

    <v-dialog v-model="userDialogOpen" persistent :max-width="userDialogMaxWidth" scrollable>
        <v-card class="crud-dialog-card ai-glass-panel">
            <div class="crud-dialog-head">
                <div>
                    <div class="admin-card-eyebrow" :class="{ 'crud-delete-eyebrow': action == 'delete_user' }">
                        {{ action == 'delete_user' ? 'Achtung' : 'Benutzer' }}
                    </div>
                    <div class="admin-card-title" style="margin-top: 4px">{{ userDialogTitle }}</div>
                </div>

                <div class="d-flex flex-wrap align-center ga-2">
                    <ImpersonateAccountButton v-if="action === 'edit_user' && !userStore.managementSchoolId" :account="selectedUser(data.id)"
                        :return-query="returnAccountQuery(data.id, true)" :disabled="is_uploading" />
                    <v-btn icon="mdi-close" variant="text" rounded="lg" @click="abort" />
                </div>
            </div>

            <v-card-text class="crud-dialog-body">
                <template v-if="action == 'create_user' || action == 'edit_user'">
                    <div v-if="action === 'edit_user' && (data.can_recover_account || data.can_release_password_throttle || canRecoverAuthenticator)" class="d-flex flex-wrap ga-2 mb-4">
                        <v-btn v-if="data.can_recover_account" variant="tonal" color="primary" min-height="44" prepend-icon="mdi-lock-reset"
                            :loading="recoveryBusy" @click="recoveryConfirmation = true">
                            Konto wiederherstellen
                        </v-btn>
                        <v-btn v-if="data.can_release_password_throttle" variant="tonal" color="primary" min-height="44"
                            :loading="recoveryBusy" @click="passwordThrottleConfirmation = true">
                            Kennwortanmeldung freigeben
                        </v-btn>
                        <v-btn v-if="canRecoverAuthenticator" variant="tonal" color="primary" min-height="44" prepend-icon="mdi-cellphone-key"
                            :loading="authenticatorRecoveryBusy" @click="openAuthenticatorRecovery">
                            Authenticator neu einrichten
                        </v-btn>
                    </div>
                    <v-alert v-if="action === 'edit_user' && passwordThrottleToken" type="info" class="mb-4">
                        Der Code gilt zehn Minuten. Geben Sie ihn direkt an die überprüfte Person weiter.
                        <v-btn variant="text" min-height="44" @click="copyText(passwordThrottleToken)">Freigabecode kopieren</v-btn>
                    </v-alert>
                    <div v-if="action === 'edit_user' && data.can_invite_specialist" class="mb-4">
                        <v-btn variant="tonal" color="primary" :loading="invitationBusy" @click="inviteConfirmation = true">
                            Einladung zur Ersteinrichtung erstellen
                        </v-btn>
                        <v-alert v-if="invitationUrl" type="info" class="mt-2">
                            Geben Sie die Einladung innerhalb von 30 Minuten direkt an die überprüfte Person weiter.
                            <v-btn variant="text" @click="copyText(invitationUrl)">Einladungslink kopieren</v-btn>
                        </v-alert>
                    </div>
                    <v-form ref="form" v-model="is_valid" @submit.prevent="saveUser(data)" class="mb-2 crud-form" :disabled="is_uploading">
                        <div class="empty-state crud-form-section">
                            <v-row dense>
                                <v-col cols="12">
                                    <v-text-field autofocus v-model="data.last_name" label="Nachname" :rules="[required(), maxLength(255)]" />
                                </v-col>
                                <v-col cols="12">
                                    <v-text-field v-model="data.first_name" label="Vorname" :rules="[maxLength(255)]" />
                                </v-col>
                                <v-col cols="12">
                                    <v-text-field v-model="data.email" label="E-Mail" :readonly="hasSuperAdminRole(selectedUser(data.id))" :rules="[mail(), maxLength(255)]" />
                                </v-col>
                                <v-col cols="12">
                                    <v-text-field v-model="data.phone" label="Telefon" :rules="[maxLength(255)]" />
                                </v-col>
                                <v-col v-if="action === 'edit_user' && data.login_ip" cols="12" class="text-body-small">
                                    Letzte Login-IP: {{ data.login_ip }}
                                </v-col>
                            </v-row>
                        </div>

                        <div class="empty-state crud-form-section mt-3">
                            <div class="admin-card-eyebrow">Rollen</div>
                            <template v-if="canManageRoles()">
                                <div class="kpi-sub mt-1 mb-2">
                                    <template v-if="isCurrentUserSuperAdmin()">
                                        Hinweis: Bei der Vergabe von Rollen gibt es Einschränkungen. Zum Beispiel kann einem Benutzer, der im Anmeldetool registriert ist, der register_user nicht entzogen werden.
                                    </template>
                                    <template v-else>
                                        Mit der Rolle <code>admin</code> können alle Rollen außer <code>super_admin</code> vergeben oder entzogen werden.
                                    </template>
                                </div>
                                <div class="d-flex flex-row flex-wrap align-center ga-2">
                                    <v-checkbox
                                        v-for="role in data.roles"
                                        :key="role.name"
                                        v-model="role.checked"
                                        :label="role.name"
                                        :disabled="isRoleLocked(role)"
                                        hide-details
                                        color="success"
                                        dense />
                                </div>
                            </template>
                            <div class="kpi-sub mt-1" v-else>Rollen dürfen nur von <code>admin</code> oder <code>super_admin</code> verwaltet werden.</div>
                        </div>

                        <div class="crud-form-actions d-flex flex-row align-center justify-space-between mt-4">
                            <v-btn color="warning" variant="text" rounded="lg" @click="abort">Abbruch</v-btn>
                            <v-btn color="success" variant="flat" rounded="lg" type="submit" :loading="is_uploading">Speichern</v-btn>
                        </div>
                    </v-form>
                </template>

                <template v-else-if="action == 'delete_user'">
                    <v-form ref="form" v-model="is_valid" @submit.prevent="requestDeletion(selected_users)" class="crud-form">
                        <div class="empty-state crud-delete-alert">
                            <div class="admin-card-eyebrow crud-delete-eyebrow">Achtung</div>
                            <div class="admin-card-title crud-delete-title">Benutzer löschen</div>
                            <div class="kpi-sub mt-2" v-if="selected_users.length == 1">
                                Es soll ein Benutzer gelöscht werden. Sind Sie sicher, dass Sie den markierten Benutzer löschen möchten?
                            </div>
                            <div class="kpi-sub mt-2" v-if="selected_users.length > 1">
                                Es sollen {{ selected_users.length }} Benutzer gelöscht werden. Sind Sie sicher, dass Sie die markierten Benutzer löschen möchten?
                            </div>
                        </div>

                        <div class="crud-form-actions d-flex flex-row align-center justify-space-between mt-4">
                            <v-btn color="success" variant="text" rounded="lg" @click="abort">Abbruch</v-btn>
                            <v-btn color="error" variant="flat" rounded="lg" type="submit" prepend-icon="mdi-delete">Löschen</v-btn>
                        </div>
                    </v-form>
                </template>
            </v-card-text>
        </v-card>
    </v-dialog>
    <v-dialog v-model="authenticatorRecoveryDialog" max-width="500">
        <v-card>
            <v-card-title>Authenticator-Neueinrichtung freigeben</v-card-title>
            <v-form @submit.prevent="confirmAuthenticatorRecovery">
                <v-card-text>
                    <p class="mb-3">Das Konto {{ data.email }} erhält einen Link an seine bestätigte E-Mail-Adresse.</p>
                    <v-checkbox v-model="authenticatorOwnerConfirmed"
                        label="Ich habe die Identität des Kontoinhabers und seinen Antrag auf Neueinrichtung geprüft." />
                    <v-textarea v-model="authenticatorRecoveryReason" label="Begründung ohne personenbezogene Angaben"
                        counter="250" maxlength="250" rows="2" />
                </v-card-text>
                <v-card-actions>
                    <v-spacer />
                    <v-btn variant="text" min-height="44" @click="authenticatorRecoveryDialog = false">Abbrechen</v-btn>
                    <v-btn type="submit" color="primary" min-height="44" :disabled="!canConfirmAuthenticatorRecovery">Weiter</v-btn>
                </v-card-actions>
            </v-form>
        </v-card>
    </v-dialog>
    <v-dialog v-model="approvalDialog" max-width="480">
        <v-card>
            <v-card-title>{{ pendingApproval?.title }}</v-card-title>
            <v-form @submit.prevent="confirmAccountApproval">
                <v-card-text>
                    <p class="mb-3">{{ pendingApproval?.ids.length }} ausgewählte Konten</p>
                    <ul v-if="pendingApproval" class="mb-3 pl-5">
                        <li v-for="account in pendingApproval.accounts" :key="account.id">{{ account.label }}</li>
                    </ul>
                    <v-textarea v-model="approvalReason" label="Begründung" counter="500" maxlength="500" />
                </v-card-text>
                <v-card-actions>
                    <v-spacer />
                    <v-btn variant="text" @click="approvalDialog = false">Abbrechen</v-btn>
                    <v-btn type="submit" color="primary" :disabled="approvalReason.trim().length < 8">Weiter</v-btn>
                </v-card-actions>
            </v-form>
        </v-card>
    </v-dialog>
    <ProfileSecurityConfirmation v-model="inviteConfirmation" purpose="specialist-admin-invitation"
        :context="userStore?.managementSchoolId ? { ...userStore.schoolScope, user_id: data.id } : null"
        title="Einladung bestätigen" @confirmed="createSpecialistInvitation" />
    <ProfileSecurityConfirmation v-if="data.can_recover_account" v-model="recoveryConfirmation"
        purpose="managed-account-recovery" :target-id="data.id" :context="userStore.schoolScope"
        title="Kontowiederherstellung bestätigen" @confirmed="requestRecovery">
        <p class="mb-4">Der Kontoinhaber erhält eine E-Mail an die bestätigte Adresse und setzt das neue Kennwort selbst.</p>
    </ProfileSecurityConfirmation>
    <ProfileSecurityConfirmation v-if="data.can_release_password_throttle" v-model="passwordThrottleConfirmation"
        purpose="managed-password-throttle-recovery" :target-id="data.id" :context="userStore.schoolScope"
        title="Freigabe der Kennwortanmeldung bestätigen" @confirmed="requestPasswordThrottleRecovery" />
    <ProfileSecurityConfirmation v-if="pendingAuthenticatorRecovery" v-model="authenticatorRecoveryConfirmation"
        purpose="managed-authenticator-recovery" :target-id="pendingAuthenticatorRecovery.id"
        :context="pendingAuthenticatorRecovery.context" title="Authenticator-Neueinrichtung bestätigen"
        @confirmed="requestAuthenticatorRecovery">
        <p class="mb-4">Der Kontoinhaber benötigt sein bisheriges Kennwort und einen Code aus der neuen App.</p>
    </ProfileSecurityConfirmation>
    <ProfileSecurityConfirmation v-model="administrationConfirmation" purpose="user-administration"
        :context="pendingAdministration?.context" title="Benutzeränderung bestätigen"
        @confirmed="saveUser(pendingAdministration?.data, true)" />
    <ProfileSecurityConfirmation v-if="pendingAccountChange" v-model="accountConfirmation"
        :purpose="pendingAccountChange.purpose" :context="pendingAccountChange.context"
        :title="pendingAccountChange.title" @confirmed="applyConfirmedAccountChange" />
</template>

<script>
import { useValidationRulesSetup } from '@/helpers/rules'
import { mapWritableState } from 'pinia'
import { useAdminStore } from '@/stores/admin/AdminStore'
import SearchField from '@/pages/components/SearchField.vue'
import Pagination from '@/pages/components/Pagination.vue'
import { useUserStore } from '@/stores/admin/UserStore20'
import { useRoleStore } from '@/stores/admin/RoleStore'
import ImpersonateAccountButton from '@/pages/admin/components/ImpersonateAccountButton.vue'
import ProfileSecurityConfirmation from '@/pages/admin/profile/components/ProfileSecurityConfirmation.vue'
import { inviteSpecialist, managementSchools } from '@/actions/App/Http/Controllers/Admin/UserController'
import { issue as issueRecovery } from '@/actions/App/Http/Controllers/Admin/ManagedAccountRecoveryController'
import { issue as issueAuthenticatorRecovery } from '@/actions/App/Http/Controllers/Admin/ManagedAuthenticatorRecoveryController'
import { useNotificationStore } from '@/stores/spa/NotificationStore'
import { accountReturnQuery, accountReturnSelection } from '@/helpers/accountReturn'

export default {
    setup() {
        return useValidationRulesSetup()
    },

    components: { Pagination, SearchField, ImpersonateAccountButton, ProfileSecurityConfirmation },

    async beforeMount() {
        this.adminStore = useAdminStore()
        this.userStore = useUserStore()
        this.roleStore = useRoleStore()
        this.userStore.selectManagementSchool(null)
        if (this.isCurrentUserSuperAdmin()) await this.loadManagementSchools()
        if (this.pageLeaving) return
        const selection = accountReturnSelection(this.$route?.query)
        if (selection) {
            this.userStore.search_string = selection.search
            this.userStore.role = selection.role || null
            this.selected_role = this.userStore.role
        }
        if (selection) await this.userStore.index(selection.page)
        else await this.userStore.index()
        await this.roleStore.loadRoles()
        if (selection && this.selectedUser(selection.id)) {
            this.selected_users = [selection.id]
            if (selection.editing) await this.editUser(selection.id)
        }
    },

    beforeUnmount() {
        this.pageLeaving = true
        this.userStore.selectManagementSchool(null)
    },

    data() {
        return {
            adminStore: null,
            userStore: null,
            roleStore: null,
            is_valid: false,
            is_uploading: false,
            inviteConfirmation: false,
            administrationConfirmation: false,
            pendingAdministration: null,
            accountConfirmation: false,
            pendingAccountChange: null,
            approvalDialog: false,
            pendingApproval: null,
            approvalReason: '',
            invitationBusy: false,
            invitationUrl: '',
            managementSchools: [],
            homeSchoolId: null,
            recoveryConfirmation: false,
            passwordThrottleConfirmation: false,
            passwordThrottleToken: null,
            recoveryBusy: false,
            authenticatorRecoveryDialog: false,
            authenticatorRecoveryConfirmation: false,
            authenticatorRecoveryBusy: false,
            authenticatorOwnerConfirmed: false,
            authenticatorRecoveryReason: '',
            pendingAuthenticatorRecovery: null,
            pageLeaving: false,
        }
    },

    computed: {
        ...mapWritableState(useAdminStore, ['action', 'config']),
        ...mapWritableState(useUserStore, ['users', 'meta', 'selected_users', 'search_string', 'data', 'answer', 'role']),
        ...mapWritableState(useRoleStore, ['roles', 'selected_role']),
        canRecoverAuthenticator() {
            return this.isCurrentUserSuperAdmin() && !this.config?.impersonation?.is_impersonating && this.data.can_recover_authenticator
        },
        canConfirmAuthenticatorRecovery() {
            const length = this.authenticatorRecoveryReason.trim().length
            return this.authenticatorOwnerConfirmed && length >= 8 && length <= 250
        },
        userDialogOpen: {
            get() {
                return ['create_user', 'edit_user', 'delete_user'].includes(this.action)
            },
            set(value) {
                if (!value) { this.abort() }
            },
        },
        userDialogMaxWidth() {
            return this.action == 'delete_user' ? 640 : 760
        },
        userDialogTitle() {
            if (this.action == 'create_user') { return 'Neuer Benutzer' }
            if (this.action == 'edit_user') { return 'Benutzer ändern' }
            if (this.action == 'delete_user') { return 'Löschen bestätigen' }
            return 'Benutzer'
        },
        totalUsersCount() {
            const total = Number(this.meta?.total)
            return Number.isFinite(total) && total >= 0 ? total : this.users.length
        },
    },

    watch: {
        async selected_role() {
            if (this.userStore.role === this.selected_role) return
            this.userStore.role = this.selected_role
            await this.userStore.index()
        },
    },

    methods: {
        async loadManagementSchools() {
            try {
                const { data } = await axios.get(managementSchools.url())
                if (this.pageLeaving) return
                this.managementSchools = data.schools || []
                this.homeSchoolId = data.current_school_id
                if (!this.homeSchoolId && this.managementSchools.length) {
                    this.userStore.selectManagementSchool(this.managementSchools[0].id)
                }
            } catch (error) {
                useNotificationStore().notify({
                    status: error.response?.status,
                    message: 'Die Schulen konnten nicht geladen werden.',
                    type: 'error',
                })
            }
        },

        async changeManagementSchool(schoolId) {
            if (!schoolId) return
            this.userStore.selectManagementSchool(schoolId === this.homeSchoolId ? null : schoolId)
            await this.userStore.index()
        },

        returnAccountQuery(id, editing = false) {
            return accountReturnQuery(id, this.userStore, editing)
        },

        hasProtectedAdminRole(user) {
            return this.normalizeRoleNames(user?.roles).some(role => ['admin', 'super_admin'].includes(role))
        },
        changeSelectedRole(role_name) {
            this.selected_users = []
            this.selected_role = role_name
        },

        requestStatusChange(userId, active) {
            const id = Number(userId)
            this.pendingAccountChange = {
                purpose: 'admin-account-status',
                context: { ids: [id], active, ...this.userStore.schoolScope },
                title: active ? 'Entsperren bestätigen' : 'Sperren bestätigen',
            }
            this.accountConfirmation = true
        },

        requestDeletion(userIds) {
            this.pendingAccountChange = {
                purpose: 'admin-account-delete',
                context: { ids: userIds.map(Number), ...this.userStore.schoolScope },
                title: 'Löschen bestätigen',
            }
            this.accountConfirmation = true
        },

        async applyConfirmedAccountChange() {
            const change = this.pendingAccountChange
            this.pendingAccountChange = null
            if (!change) return

            const { ids, active } = change.context
            if (change.purpose === 'admin-account-delete') {
                await this.doDeleteUsers(ids)
                return
            }

            if (change.purpose === 'admin-account-approval') {
                await this.userStore.markAccountStatus(ids, change.context.field, change.context.reason)
                await this.userStore.index(this.meta.current_page)
                return
            }
            await this.userStore.toggleIsActive(ids[0], active)
            await this.userStore.index(this.meta.current_page)
        },

        markSelectedAccountStatus(field) {
            if (this.selected_users.length === 0) { return }
            const title = field === 'verification_link' ? 'Bestätigungslink anfordern' : 'Konten freigeben'
            const ids = this.selected_users.map(Number)
            const accounts = ids.map(id => {
                const user = this.selectedUser(id)
                const name = [user?.first_name, user?.last_name].filter(Boolean).join(' ')
                return { id, label: name ? `${name} (Konto ${id})` : `Konto ${id}` }
            })
            this.pendingApproval = { ids, accounts, field, title }
            this.approvalReason = ''
            this.approvalDialog = true
        },

        confirmAccountApproval() {
            const reason = this.approvalReason.trim()
            const approval = this.pendingApproval
            if (!approval || reason.length < 8 || reason.length > 500) return

            this.pendingAccountChange = {
                purpose: 'admin-account-approval',
                context: { ids: approval.ids, field: approval.field, reason, ...this.userStore.schoolScope },
                title: approval.title,
            }
            this.approvalDialog = false
            this.accountConfirmation = true
        },

        async copyText(value) {
            const text = (value || '').toString().trim()
            if (!text) { return }

            if (typeof navigator !== 'undefined' && navigator.clipboard?.writeText) {
                await navigator.clipboard.writeText(text)
                return
            }

            const textArea = document.createElement('textarea')
            textArea.value = text
            textArea.setAttribute('readonly', '')
            textArea.style.position = 'fixed'
            textArea.style.opacity = '0'
            document.body.appendChild(textArea)
            textArea.select()
            document.execCommand('copy')
            document.body.removeChild(textArea)
        },

        async createSpecialistInvitation() {
            const userId = this.data.id
            if (this.action !== 'edit_user' || !this.data.can_invite_specialist || this.invitationBusy) return

            this.invitationBusy = true
            try {
                const { data } = await axios.post(inviteSpecialist.url(userId), this.userStore.schoolScope)
                if (this.action === 'edit_user' && this.data.id === userId) {
                    const url = new URL('/admin/login', window.location.origin)
                    url.hash = `onboarding=${userId}.${data.token}`
                    this.invitationUrl = url.href
                }
            } catch (error) {
                useNotificationStore().notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Die Einladung konnte nicht erstellt werden.',
                    type: 'error',
                    timeout: 3000,
                })
            } finally {
                this.invitationBusy = false
            }
        },

        async requestRecovery() {
            const userId = this.data.id
            if (this.action !== 'edit_user' || !this.data.can_recover_account || this.recoveryBusy) return
            const notifications = useNotificationStore()
            this.recoveryBusy = true
            try {
                const { data } = await axios.post(issueRecovery.url(userId), this.userStore.schoolScope)
                notifications.notify({ message: data.message, type: 'success' })
            } catch (error) {
                notifications.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Die Wiederherstellungs-E-Mail konnte nicht angefordert werden.',
                    type: 'error',
                })
            } finally {
                this.recoveryBusy = false
            }
        },

        async requestPasswordThrottleRecovery() {
            const userId = this.data.id
            if (this.action !== 'edit_user' || !this.data.can_release_password_throttle || this.recoveryBusy) return

            this.recoveryBusy = true
            this.passwordThrottleToken = null
            try {
                const { data } = await axios.post(issueRecovery.url(userId), {
                    ...this.userStore.schoolScope,
                    mode: 'password-throttle',
                })
                if (this.action === 'edit_user' && this.data.id === userId) this.passwordThrottleToken = data.token
            } catch (error) {
                useNotificationStore().notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Der Freigabecode konnte nicht erstellt werden.',
                    type: 'error',
                })
            } finally {
                this.recoveryBusy = false
            }
        },

        openAuthenticatorRecovery() {
            this.authenticatorOwnerConfirmed = false
            this.authenticatorRecoveryReason = ''
            this.pendingAuthenticatorRecovery = null
            this.authenticatorRecoveryDialog = true
        },

        confirmAuthenticatorRecovery() {
            if (!this.canRecoverAuthenticator || !this.canConfirmAuthenticatorRecovery) return
            this.pendingAuthenticatorRecovery = {
                id: this.data.id,
                context: {
                    ...this.userStore.schoolScope,
                    owner_confirmed: true,
                    reason: this.authenticatorRecoveryReason.trim(),
                },
            }
            this.authenticatorRecoveryDialog = false
            this.authenticatorRecoveryConfirmation = true
        },

        async requestAuthenticatorRecovery() {
            const pending = this.pendingAuthenticatorRecovery
            if (!pending || this.action !== 'edit_user' || this.data.id !== pending.id || this.authenticatorRecoveryBusy) return
            this.pendingAuthenticatorRecovery = null
            const notifications = useNotificationStore()
            this.authenticatorRecoveryBusy = true
            try {
                const { data } = await axios.post(issueAuthenticatorRecovery.url(pending.id), { context: pending.context })
                notifications.notify({ message: data.message, type: 'success' })
            } catch (error) {
                notifications.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Die Authenticator-Neueinrichtung konnte nicht angefordert werden.',
                    type: 'error',
                })
            } finally {
                this.authenticatorRecoveryBusy = false
            }
        },

        selectedUser(user_id) {
            return this.users.find((s) => s.id === user_id)
        },

        isSelectedUser(id) {
            return this.selected_users.includes(id)
        },

        normalizeRoleNames(roles) {
            const rawRoles = Array.isArray(roles) ? roles : typeof roles === 'string' ? roles.split(',') : []
            const names = rawRoles
                .map((role) => (typeof role === 'string' ? role : role?.name))
                .map((name) => (name || '').toString().trim())
                .filter((name) => name.length > 0)

            return [...new Set(names)]
        },

        hasSuperAdminRole(user) {
            return this.normalizeRoleNames(user?.roles).includes('super_admin')
        },

        formatRoleLabel(roleName) {
            return roleName
                .toString()
                .replaceAll('_', ' ')
                .replace(/\b\w/g, (char) => char.toUpperCase())
        },

        normalizedSchoolclass(schoolclass) {
            return (schoolclass || '').toString().trim()
        },

        async saveUser(data, confirmed = false) {
            if (!data || this.is_uploading) { return }
            this.is_valid = false
            await this.$refs.form.validate()
            if (!this.is_valid) { return }
            if (!this.canManageRoles()) {
                delete data.roles
            }

            const existing = data.id ? this.selectedUser(data.id) : null
            const rolesBefore = this.normalizeRoleNames(existing?.roles)
            const rolesChanged = (data.roles || []).some((role) => Boolean(role.checked) !== rolesBefore.includes(role.name))
            if (!confirmed && (rolesChanged || (data.id && data.email !== existing?.email))) {
                this.pendingAdministration = {
                    data: JSON.parse(JSON.stringify(data)),
                    context: {
                        action: data.id ? 'update' : 'create',
                        id: data.id || undefined,
                        email: data.email,
                        roles: (data.roles || []).map(role => ({ name: role.name, checked: Boolean(role.checked) })),
                        ...this.userStore.schoolScope,
                    },
                }
                this.administrationConfirmation = true
                return
            }

            this.pendingAdministration = null
            if (data.id) {
                if (!(await this.userStore.update(data))) { return }
                await this.userStore.index(this.meta.current_page)
            } else {
                if (!(await this.userStore.store(data))) { return }
                await this.userStore.index(this.meta.current_page)
            }
            await this.adminStore.loadConfig()
            this.data = {}
            this.action = ''
        },

        createUser() {
            this.data = { is_selectable: true }
            if (this.canManageRoles()) {
                this.data.roles = this.roles.map((role) => ({ ...role }))
            }
            this.action = 'create_user'
        },

        deleteUser() {
            this.action = 'delete_user'
        },

        async doDeleteUsers(data) {
            if (!(await this.userStore.deleteUsers(data))) { return }
            this.selected_users = []
            await this.userStore.index()
            this.action = ''
        },

        async editUser(userId) {
            const schoolId = this.userStore.managementSchoolId
            const user = await this.userStore.editDetails(userId)
            if (!user || this.userStore.managementSchoolId !== schoolId
                || this.selected_users.length !== 1 || this.selected_users[0] !== userId) return

            this.data = user
            this.invitationUrl = ''
            this.passwordThrottleToken = null

            if (this.canManageRoles()) {
                this.data.roles = this.roles.map((role) => ({
                    ...role,
                    checked: user.roles.includes(role.name),
                }))
            }

            this.action = 'edit_user'
        },

        isCurrentUserSuperAdmin() {
            return (this.config?.roles || []).includes('super_admin')
        },
        canManageRoles() {
            return (this.config?.roles || []).some((role) => ['super_admin', 'admin'].includes(role))
        },

        isEditingSelf() {
            return this.data?.id && this.data.id === this.config?.user?.id
        },

        isSuperAdminRoleLocked(role) {
            if (role?.name !== 'super_admin') { return false }
            if (!this.isCurrentUserSuperAdmin()) { return true }
            return this.hasSuperAdminRole(this.selectedUser(this.data?.id))
        },

        isRoleLocked(role) {
            if (this.isSuperAdminRoleLocked(role)) { return true }
            if (['super_admin', 'admin'].includes(role?.name) && this.isEditingSelf()) { return true }
            return false
        },

        abort() {
            this.inviteConfirmation = false
            this.recoveryConfirmation = false
            this.passwordThrottleConfirmation = false
            this.passwordThrottleToken = null
            this.authenticatorRecoveryDialog = false
            this.authenticatorRecoveryConfirmation = false
            this.pendingAuthenticatorRecovery = null
            this.administrationConfirmation = false
            this.accountConfirmation = false
            this.pendingAccountChange = null
            this.invitationUrl = ''
            this.action = ''
        },

        selectAll() {
            this.selected_users = this.users.map((item) => item.id)
        },

        unselectAll() {
            this.selected_users = []
        },
    },
}
</script>

<style scoped src="../../../../../css/admin-index-page.css"></style>
<style scoped src="../../../../../css/admin-crud-panel.css"></style>
<style scoped>
.person-roles-chips {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-top: 2px;
}

.person-role-chip {
    font-size: 0.69rem;
    font-weight: 400;
    letter-spacing: 0.03em;
    border: 1px solid color-mix(in srgb, currentColor 28%, transparent);
    background-color: color-mix(in srgb, currentColor 14%, transparent);
    opacity: 0.98;
}

.person-schoolclass {
    margin-top: 4px;
    font-size: 0.78rem;
    font-weight: 600;
    color: rgb(var(--v-theme-primary));
}

.person-email-row {
    display: flex;
    align-items: center;
    gap: 4px;
    min-width: 0;
}

.person-email {
    min-width: 0;
    overflow-wrap: anywhere;
}

.person-email-copy {
    flex: 0 0 auto;
    opacity: 0.72;
}

.person-email-copy:hover {
    opacity: 1;
}

.person-account-meta {
    display: flex;
    flex-wrap: wrap;
    gap: 5px 10px;
    margin-top: 6px;
    color: rgba(var(--v-theme-on-surface), 0.68);
    font-size: 0.74rem;
    line-height: 1.25;
}

.person-account-meta__item {
    white-space: nowrap;
}

.person-account-meta__item.is-missing {
    color: rgb(var(--v-theme-warning));
    font-weight: 600;
}
</style>
