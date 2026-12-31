<template>
    <v-col cols="12" xl="11">
        <section class="crud-shell admin-card roles-overview" :class="{ 'is-disabled': action != '' }">
            <header class="roles-overview__header">
                <div class="roles-overview__heading">
                    <h2 class="admin-card-title crud-title">Rollen</h2>
                    <span class="roles-overview__count">{{ totalRolesCount }} gesamt</span>
                </div>

                <v-btn
                    color="primary"
                    variant="flat"
                    rounded="lg"
                    prepend-icon="mdi-plus"
                    min-height="44"
                    aria-label="Rolle hinzufügen"
                    class="text-none"
                    @click="createRole">
                    Hinzufügen
                </v-btn>
            </header>

            <div class="roles-overview__toolbar">
                <div class="roles-overview__search">
                    <SearchField :store="roleStore" selected_field="selected_roles" />
                </div>

                <div class="roles-overview__actions">
                    <v-btn color="primary" variant="tonal" rounded="lg" min-height="44" class="text-none" @click="selectAll">
                        Alle auswählen ({{ Math.max(0, roles.length - selected_roles.length) }})
                    </v-btn>
                    <v-btn color="primary" variant="text" rounded="lg" min-height="44" class="text-none" @click="unselectAll">
                        Alle abwählen ({{ selected_roles.length }})
                    </v-btn>
                </div>

                <div v-if="selected_roles.length > 0" class="roles-overview__actions">
                    <v-btn
                        v-if="selected_roles.length === 1"
                        color="primary"
                        variant="tonal"
                        rounded="lg"
                        prepend-icon="mdi-pencil"
                        min-height="44"
                        class="text-none"
                        @click="editRole(selected_roles[0])">
                        Ändern
                    </v-btn>
                    <v-btn
                        color="warning"
                        variant="tonal"
                        rounded="lg"
                        prepend-icon="mdi-delete"
                        min-height="44"
                        class="text-none"
                        @click="deleteRole">
                        Löschen
                    </v-btn>
                </div>
            </div>

            <div v-if="roles.length === 0" class="roles-overview__empty">Keine Rollen gefunden.</div>
            <v-list
                v-else
                v-model:selected="selected_roles"
                aria-label="Rollenliste"
                select-strategy="leaf"
                variant="flat"
                color="success-lighten-2"
                class="crud-list roles-overview__list">
                <v-list-item
                    v-for="item in roles"
                    :key="item.id"
                    :value="item.id"
                    class="roles-overview__item"
                    :class="{ 'is-selected': isSelectedRole(item.id) }">
                    <template #title>
                        <div class="roles-overview__row">
                            <span class="roles-overview__name">{{ item.name }}</span>
                            <span v-if="item.is_admin" class="roles-overview__status" @click.stop>
                                Darf <code>/admin</code> öffnen
                            </span>
                            <span v-else class="roles-overview__status" @click.stop>Kein Dashboard</span>
                            <div class="roles-overview__dashboard" @click.stop>
                                <v-switch
                                    :model-value="!!item.is_admin"
                                    :aria-label="`Dashboard-Zugriff: ${item.name}`"
                                    color="success"
                                    density="compact"
                                    hide-details
                                    inset
                                    @update:modelValue="toggleRoleAdminAccess(item, $event)" />
                            </div>
                        </div>
                    </template>
                </v-list-item>
            </v-list>

            <footer class="crud-pagination roles-overview__pagination">
                <Pagination :meta="meta" :store="roleStore" selected_field="selected_roles" />
            </footer>
        </section>
    </v-col>

    <v-dialog v-model="roleDialogOpen" persistent :max-width="roleDialogMaxWidth" scrollable>
        <v-card class="crud-dialog-card ai-glass-panel">
            <div class="crud-dialog-head">
                <div>
                    <div class="admin-card-eyebrow" :class="{ 'crud-delete-eyebrow': action == 'delete_role' }">
                        {{ action == 'delete_role' ? 'Achtung' : 'Rolle' }}
                    </div>
                    <div class="admin-card-title" style="margin-top: 4px">{{ roleDialogTitle }}</div>
                </div>

                <v-btn icon="mdi-close" variant="text" rounded="lg" @click="abort" />
            </div>

            <v-card-text class="crud-dialog-body">
                <template v-if="action == 'create_role' || action == 'edit_role'">
                    <v-form ref="form" v-model="is_valid" @submit.prevent="saveRole(data)" class="mb-2 crud-form">
                        <div class="empty-state crud-form-section">
                            <v-row dense>
                                <v-col cols="12">
                                    <v-text-field autofocus v-model="data.name" label="Rollenname" :rules="[required(), maxLength(255)]" />
                                </v-col>
                                <v-col cols="12">
                                    <v-checkbox
                                        v-model="data.is_admin"
                                        color="primary"
                                        label="Dashboard (/admin)"
                                        hide-details />
                                    <div class="kpi-sub mt-1">
                                        Wenn diese Eigenschaft aktiv ist, dürfen Benutzer mit dieser Rolle den Adminbereich unter
                                        <code>/admin</code> öffnen.
                                    </div>
                                </v-col>
                            </v-row>
                        </div>

                        <div class="crud-form-actions d-flex flex-row align-center justify-space-between mt-4">
                            <v-btn color="warning" variant="text" rounded="lg" @click="abort">Abbruch</v-btn>
                            <v-btn color="success" variant="flat" rounded="lg" type="submit">Speichern</v-btn>
                        </div>
                    </v-form>
                </template>

                <template v-else-if="action == 'delete_role'">
                    <v-form ref="form" v-model="is_valid" @submit.prevent="doDeleteRoles(selected_roles)" class="crud-form">
                        <div class="empty-state crud-delete-alert">
                            <div class="admin-card-eyebrow crud-delete-eyebrow">Achtung</div>
                            <div class="admin-card-title crud-delete-title">Rolle löschen</div>
                            <div class="kpi-sub mt-2" v-if="selected_roles.length == 1">
                                Es soll eine Rolle gelöscht werden. Sind Sie sicher, dass Sie die markierte Rolle löschen möchten?
                            </div>
                            <div class="kpi-sub mt-2" v-if="selected_roles.length > 1">
                                Es sollen {{ selected_roles.length }} Rollen gelöscht werden. Sind Sie sicher, dass Sie die markierten Rollen löschen möchten?
                            </div>
                            <div class="kpi-sub mt-2">Hinweis: Zugeordnete Rollen und die Rolle <code>super_admin</code> können nicht gelöscht werden.</div>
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
</template>

<script>
import { useValidationRulesSetup } from '@/helpers/rules'
import { mapWritableState } from 'pinia'
import { useAdminStore } from '@/stores/admin/AdminStore'
import SearchField from '@/pages/components/SearchField.vue'
import Pagination from '@/pages/components/Pagination.vue'
import { useSuperAdminRoleStore } from '@/stores/admin/SuperAdminRoleStore'

export default {
    setup() {
        return useValidationRulesSetup()
    },

    components: { Pagination, SearchField },

    async beforeMount() {
        this.adminStore = useAdminStore()
        this.roleStore = useSuperAdminRoleStore()
        await this.roleStore.index()
    },

    data() {
        return {
            adminStore: null,
            roleStore: null,
            is_valid: false,
        }
    },

    computed: {
        ...mapWritableState(useAdminStore, ['action']),
        ...mapWritableState(useSuperAdminRoleStore, ['roles', 'meta', 'selected_roles', 'search_string', 'data']),
        roleDialogOpen: {
            get() {
                return ['create_role', 'edit_role', 'delete_role'].includes(this.action)
            },
            set(value) {
                if (!value) { this.action = '' }
            },
        },
        roleDialogMaxWidth() {
            return this.action == 'delete_role' ? 640 : 600
        },
        roleDialogTitle() {
            if (this.action == 'create_role') { return 'Neue Rolle' }
            if (this.action == 'edit_role') { return 'Rolle ändern' }
            if (this.action == 'delete_role') { return 'Löschen bestätigen' }
            return 'Rolle'
        },
        totalRolesCount() {
            const total = Number(this.meta?.total)
            return Number.isFinite(total) && total >= 0 ? total : this.roles.length
        },
    },

    methods: {
        deleteRole() {
            this.action = 'delete_role'
        },

        async doDeleteRoles(selected_roles) {
            if (!(await this.roleStore.deleteRoles(selected_roles))) { return }
            this.selected_roles = []
            await this.roleStore.index()
            this.action = ''
        },

        async saveRole(data) {
            this.is_valid = false
            await this.$refs.form.validate()
            if (!this.is_valid) { return }

            if (data.id) {
                if (!(await this.roleStore.update(data))) { return }
            } else {
                if (!(await this.roleStore.store(data))) { return }
            }
            this.data = {}
            this.action = ''
        },

        async toggleRoleAdminAccess(role, nextValue) {
            const previousValue = !!role.is_admin
            role.is_admin = !!nextValue

            const updated = await this.roleStore.update({
                ...role,
                is_admin: !!nextValue,
            })

            if (!updated) {
                role.is_admin = previousValue
            }
        },

        createRole() {
            this.data = { is_admin: false }
            this.action = 'create_role'
        },

        editRole(role_id) {
            const role = this.roles.find((item) => item.id === role_id)
            this.data = JSON.parse(JSON.stringify(role))
            this.action = 'edit_role'
        },

        abort() {
            this.action = ''
        },

        selectAll() {
            this.selected_roles = this.roles.map((item) => item.id)
        },

        unselectAll() {
            this.selected_roles = []
        },

        isSelectedRole(id) {
            return this.selected_roles.includes(id)
        },
    },
}
</script>

<style scoped src="../../../../../css/admin-index-page.css"></style>
<style scoped src="../../../../../css/admin-crud-panel.css"></style>

<style scoped>
.roles-overview {
    --roles-border: var(--admin-page-border, #dfe5ec);
    --roles-muted: var(--admin-page-muted, #49586a);
    padding: 12px 16px;
}

.roles-overview__header,
.roles-overview__heading,
.roles-overview__toolbar,
.roles-overview__actions,
.roles-overview__pagination {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
}

.roles-overview__header,
.roles-overview__pagination {
    justify-content: space-between;
}

.roles-overview__heading {
    column-gap: 12px;
}

.roles-overview__count {
    padding: 2px 8px;
    border: 1px solid var(--roles-border);
    border-radius: 6px;
    color: var(--roles-muted);
    font-size: 0.8125rem;
    font-variant-numeric: tabular-nums;
}

.roles-overview__toolbar {
    padding-block: 8px;
}

.roles-overview__header :deep(.v-btn),
.roles-overview__actions :deep(.v-btn) {
    padding-inline: 10px;
    letter-spacing: normal;
}

.roles-overview__search {
    flex: 1 1 16rem;
    min-width: 0;
    max-width: 26rem;
}

.roles-overview__search :deep(.v-input:not(.v-input--error) .v-input__details) {
    display: none;
}

.roles-overview__list,
.roles-overview__empty,
.roles-overview__pagination {
    border-top: 1px solid var(--roles-border);
}

.roles-overview__list {
    padding: 0;
}

.roles-overview__item {
    padding: 2px 8px;
}

.roles-overview__item + .roles-overview__item {
    border-top: 1px solid var(--roles-border);
}

.roles-overview__item.is-selected {
    background: rgba(var(--v-theme-primary), 0.09);
}

.roles-overview__item:focus-visible {
    outline: 2px solid rgb(var(--v-theme-primary));
    outline-offset: -2px;
}

.roles-overview__item :deep(.v-list-item-title) {
    white-space: normal;
}

.roles-overview__row {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto auto;
    align-items: center;
    gap: 8px;
}

.roles-overview__name {
    font-size: 0.9375rem;
    font-weight: 600;
    overflow-wrap: anywhere;
}

.roles-overview__dashboard :deep(.v-selection-control),
.roles-overview__dashboard :deep(.v-selection-control__input) {
    min-height: 44px;
}

.roles-overview__status {
    max-inline-size: 8rem;
    color: var(--roles-muted);
    font-size: 0.75rem;
    line-height: 1.25;
    text-align: end;
}

.roles-overview__empty {
    padding: 16px 8px;
    color: var(--roles-muted);
}

.roles-overview__pagination {
    padding-block-start: 8px;
}

.roles-overview__pagination :deep(> div) {
    gap: 8px;
}

.roles-overview__pagination :deep(.v-btn) {
    margin: 0 !important;
    min-width: 44px;
    min-height: 44px;
}

@media (max-width: 640px) {
    .roles-overview {
        padding-inline: 10px;
    }

    .roles-overview__status {
        max-inline-size: 6rem;
    }
}
</style>
