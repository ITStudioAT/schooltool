<template>
    <v-col cols="12" xl="11">
        <section class="crud-shell admin-card ai-glass-panel" :class="{ 'is-disabled': action != '' }">
            <div class="admin-card-head crud-head mb-4">
                <div>
                    <div class="admin-card-eyebrow">Verwaltung</div>
                    <h2 class="admin-card-title crud-title">Lehrer</h2>
                </div>

                <div class="admin-kpi-grid crud-kpis">
                    <div class="kpi-card ai-glass-panel">
                        <div class="kpi-label">Gesamt</div>
                        <div class="kpi-value">{{ totalTeachersCount }}</div>
                    </div>
                </div>
            </div>

            <div class="crud-content-grid">
                <section class="admin-card ai-glass-panel crud-main-card pa-3">
                    <div class="d-grid ga-3 mb-3">
                        <div class="empty-state crud-search-panel">
                            <SearchField :store="teacherStore" selected_field="selected_teachers" />
                        </div>
                    </div>

                    <div class="empty-state pa-2" v-if="teachers.length === 0">Keine Lehrer gefunden.</div>
                    <div class="empty-state pa-2" v-else>
                        <v-list
                            dense
                            variant="flat"
                            class="crud-list teacher-list"
                            select-strategy="single-leaf"
                            v-model:selected="selected_teachers"
                            color="success-lighten-2">
                            <v-list-item
                                v-for="item in teachers"
                                :key="item.id"
                                :value="item.id"
                                class="crud-list-item"
                                :class="{ 'is-selected': isSelectedTeacher(item.id) }">
                                <template #title>
                                    <div class="person-row crud-item-row teacher-person-row">
                                        <div class="teacher-summary">
                                            <div class="person-name d-flex align-center ga-1">
                                                <v-icon v-if="!item.is_active" color="error" size="14" icon="mdi-lock" />
                                                <span>
                                                    {{ item.last_name }} {{ item.first_name }}
                                                    <span v-if="item.short">({{ item.short }})</span>
                                                </span>
                                            </div>
                                            <div v-if="item.roles?.length" class="person-roles d-flex flex-wrap ga-1 mt-1">
                                                <v-chip
                                                    v-for="role in item.roles"
                                                    :key="role"
                                                    size="x-small"
                                                    rounded="lg"
                                                    color="primary"
                                                    variant="tonal">
                                                    {{ role }}
                                                </v-chip>
                                            </div>
                                            <div class="person-roles"><CopyEmailButton :email="item.email" /></div>
                                        </div>
                                        <div class="teacher-class-head" @click.stop @mousedown.stop>
                                            <label class="teacher-class-head__label" :for="`class-head-${item.id}`">Klassenvorstand</label>
                                            <v-autocomplete
                                                :id="`class-head-${item.id}`"
                                                class="teacher-class-head__select"
                                                :model-value="item.class_head_classes"
                                                :items="classes"
                                                placeholder="Klassen auswählen"
                                                multiple
                                                chips
                                                closable-chips
                                                density="compact"
                                                variant="outlined"
                                                hide-details
                                                clearable
                                                autocomplete="off"
                                                :loading="savingClassHeadIds.includes(item.id)"
                                                :disabled="savingClassHeadIds.includes(item.id) || !config?.selected_schoolyear"
                                                @update:model-value="saveClassHeads(item, $event)" />
                                        </div>
                                    </div>
                                </template>
                            </v-list-item>
                        </v-list>
                    </div>

                    <div class="empty-state crud-pagination mt-3 pa-3">
                        <Pagination :meta="meta" :store="teacherStore" selected_field="selected_teachers" />
                    </div>
                </section>

                <aside class="crud-side-stack">
                    <section class="admin-card ai-glass-panel">
                        <div class="admin-card-head mb-2">
                            <div>
                                <div class="admin-card-eyebrow">Aktionen</div>
                                <h3 class="admin-card-title">Lehrer verwalten</h3>
                            </div>
                        </div>
                        <div class="kpi-sub" style="margin-top: -2px">Verfügbare Schritte für die aktuelle Auswahl.</div>

                        <div class="crud-actions-primary">
                            <v-btn block color="primary" variant="flat" rounded="lg" prepend-icon="mdi-plus" @click="createTeacher">
                                Hinzufügen
                            </v-btn>
                            <v-btn
                                block
                                color="primary"
                                variant="tonal"
                                rounded="lg"
                                class="crud-action-btn-offset"
                                prepend-icon="mdi-import"
                                @click="importDialog = true">
                                Importieren
                            </v-btn>
                            <v-btn
                                block
                                color="primary"
                                variant="tonal"
                                rounded="lg"
                                class="crud-action-btn-offset"
                                prepend-icon="mdi-download"
                                :loading="exporting"
                                :disabled="exporting"
                                @click="exportTeachers">
                                Exportieren
                            </v-btn>
                            <div class="kpi-sub">CSV mit allen Lehrern dieser Schule, einschließlich inaktiver Einträge.</div>
                        </div>

                        <template v-if="selected_teachers.length >= 1">
                            <v-divider class="crud-actions-divider" />
                            <div class="crud-actions-secondary">
                                <template v-if="selected_teachers.length == 1">
                                    <v-btn
                                        block
                                        color="primary"
                                        variant="tonal"
                                        rounded="lg"
                                        prepend-icon="mdi-pencil"
                                        @click="editTeacher(selected_teachers[0])">
                                        Ändern
                                    </v-btn>
                                    <ImpersonateAccountButton block :account="selectedTeacher(selected_teachers[0])"
                                        :return-query="returnAccountQuery(selected_teachers[0])" />

                                    <v-btn
                                        v-if="selectedTeacher(selected_teachers[0])?.is_active"
                                        block
                                        color="error"
                                        variant="tonal"
                                        rounded="lg"
                                        class="crud-action-btn-offset"
                                        prepend-icon="mdi-lock"
                                        @click="requestStatusChange(selected_teachers[0], false)">
                                        Sperren
                                    </v-btn>
                                    <v-btn
                                        v-else
                                        block
                                        color="success"
                                        variant="tonal"
                                        rounded="lg"
                                        class="crud-action-btn-offset"
                                        prepend-icon="mdi-lock-open"
                                        @click="requestStatusChange(selected_teachers[0], true)">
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
                                    :loading="deletePreviewPending"
                                    @click="deleteTeacher">
                                    Löschen
                                </v-btn>
                            </div>
                        </template>

                        <template v-if="!hideBackButton">
                            <v-divider class="crud-actions-divider" />
                            <div class="crud-actions-secondary">
                                <v-btn block color="secondary" variant="tonal" rounded="lg" prepend-icon="mdi-arrow-left" @click="abortReturn">
                                    Zur Übersicht
                                </v-btn>
                            </div>
                        </template>
                    </section>
                </aside>
            </div>
        </section>
    </v-col>

    <TeachersListImportDialog v-model="importDialog" />

    <v-dialog v-model="teacherDialogOpen" persistent :max-width="teacherDialogMaxWidth" scrollable>
        <v-card class="crud-dialog-card ai-glass-panel">
            <div class="crud-dialog-head">
                <div>
                    <div class="admin-card-eyebrow" :class="{ 'crud-delete-eyebrow': action == 'delete_teacher' }">
                        {{ action == 'delete_teacher' ? 'Achtung' : 'Lehrer:in' }}
                    </div>
                    <div class="admin-card-title" style="margin-top: 4px">{{ teacherDialogTitle }}</div>
                </div>

                <div class="d-flex flex-wrap align-center ga-2">
                    <ImpersonateAccountButton v-if="action === 'edit_teacher'" :account="selectedTeacher(data.id)"
                        :return-query="returnAccountQuery(data.id, true)" />
                    <v-btn icon="mdi-close" variant="text" rounded="lg" @click="abort" />
                </div>
            </div>

            <v-card-text class="crud-dialog-body">
                <template v-if="action == 'create_teacher' || action == 'edit_teacher'">
                    <v-form ref="form" v-model="is_valid" @submit.prevent="saveTeacher(data)" class="mb-2 crud-form">
                        <div class="empty-state crud-form-section">
                            <v-row dense>
                                <v-col cols="12">
                                    <v-text-field
                                        autofocus
                                        v-model="data.short"
                                        label="Lehrer:in (Kurzzeichen)"
                                        :rules="[required(), maxLength(10)]"
                                        @input="data.short = data.short?.toUpperCase()" />
                                </v-col>
                                <v-col cols="12">
                                    <v-text-field v-model="data.last_name" label="Nachname" :rules="[required(), maxLength(255)]" />
                                </v-col>
                                <v-col cols="12">
                                    <v-text-field v-model="data.first_name" label="Vorname" :rules="[maxLength(255)]" />
                                </v-col>
                                <v-col cols="12">
                                    <v-text-field v-model="data.email" label="E-Mail" :rules="[required(), mail(), maxLength(255)]" />
                                </v-col>
                            </v-row>
                        </div>

                        <div class="crud-form-actions d-flex flex-row align-center justify-space-between mt-4">
                            <v-btn color="warning" variant="text" rounded="lg" @click="abort">Abbruch</v-btn>
                            <v-btn color="success" variant="flat" rounded="lg" type="submit">Speichern</v-btn>
                        </div>
                    </v-form>
                </template>

                <template v-else-if="action == 'delete_teacher'">
                    <v-form v-if="deletePreview" @submit.prevent="deleteConfirmation = true" class="crud-form">
                        <div class="empty-state crud-delete-alert">
                            <div class="admin-card-eyebrow crud-delete-eyebrow">Achtung</div>
                            <div class="admin-card-title crud-delete-title">Lehrer:in löschen</div>
                            <p class="kpi-sub mt-2">{{ deletePreview.deletable_count }} von {{ deletePreview.ids.length }} ausgewählten Konten können gelöscht werden.</p>
                            <ul class="mt-2 pl-4">
                                <li v-for="account in deletePreview.accounts" :key="account.id">
                                    {{ account.last_name }} {{ account.first_name }}{{ account.deletable ? '' : ' (bleibt erhalten)' }}
                                </li>
                            </ul>
                        </div>

                        <div class="crud-form-actions d-flex flex-row align-center justify-space-between mt-4">
                            <v-btn color="success" variant="text" rounded="lg" @click="abort">Abbruch</v-btn>
                            <v-btn color="error" variant="flat" rounded="lg" type="submit" prepend-icon="mdi-delete"
                                :disabled="deletePreview.deletable_count === 0">Löschen</v-btn>
                        </div>
                    </v-form>
                </template>
            </v-card-text>
        </v-card>
    </v-dialog>
    <ProfileSecurityConfirmation v-if="pendingStatusChange" v-model="statusConfirmation"
        purpose="admin-account-status" :context="pendingStatusChange"
        :title="pendingStatusChange.active ? 'Entsperren bestätigen' : 'Sperren bestätigen'"
        @confirmed="applyConfirmedStatusChange" />
    <ProfileSecurityConfirmation v-if="pendingEmailChange" v-model="emailConfirmation"
        purpose="timetable-account-change" :target-id="pendingEmailChange.id"
        :context="{ action: 'teacher-email', email: pendingEmailChange.email }"
        title="Neue Login-E-Mail bestätigen" @confirmed="applyConfirmedEmailChange" />
    <ProfileSecurityConfirmation v-if="deletePreview" v-model="deleteConfirmation"
        purpose="admin-account-delete"
        :context="{ ids: deletePreview.ids, scope: 'teachers', preview: deletePreview.preview }"
        title="Löschen der Lehrkräfte-Konten bestätigen" @confirmed="applyConfirmedDeletion" />
</template>

<script>
import { useValidationRulesSetup } from '@/helpers/rules'
import { mapWritableState } from 'pinia'
import { useAdminStore } from '@/stores/admin/AdminStore'
import SearchField from '@/pages/components/SearchField.vue'
import Pagination from '@/pages/components/Pagination.vue'
import TeachersListImportDialog from '@/pages/admin/superAdmin/components/TeachersListImportDialog.vue'
import CopyEmailButton from '@/pages/admin/superAdmin/components/CopyEmailButton.vue'
import { useTeacherStore } from '@/stores/admin/TeacherStore'
import { useNotificationStore } from '@/stores/spa/NotificationStore'
import { exportCsv } from '@/actions/App/Http/Controllers/Admin/TeacherController'
import ImpersonateAccountButton from '@/pages/admin/components/ImpersonateAccountButton.vue'
import ProfileSecurityConfirmation from '@/pages/admin/profile/components/ProfileSecurityConfirmation.vue'
import { accountReturnQuery, accountReturnSelection } from '@/helpers/accountReturn'

export default {
    props: {
        hideBackButton: {
            type: Boolean,
            default: false,
        },
    },

    setup() {
        return useValidationRulesSetup()
    },

    components: { Pagination, SearchField, TeachersListImportDialog, CopyEmailButton, ImpersonateAccountButton, ProfileSecurityConfirmation },

    async beforeMount() {
        this.adminStore = useAdminStore()
        this.teacherStore = useTeacherStore()
        this.selected_teachers = []
        const selection = accountReturnSelection(this.$route?.query)
        if (selection) {
            this.teacherStore.search_string = selection.search
            await this.teacherStore.index(selection.page)
        } else await this.teacherStore.index()
        if (selection && this.selectedTeacher(selection.id)) {
            this.selected_teachers = [selection.id]
            if (selection.editing) this.editTeacher(selection.id)
        }
    },

    data() {
        return {
            adminStore: null,
            teacherStore: null,
            is_valid: false,
            importDialog: false,
            savingClassHeadIds: [],
            exporting: false,
            statusConfirmation: false,
            pendingStatusChange: null,
            emailConfirmation: false,
            pendingEmailChange: null,
            deleteConfirmation: false,
            deletePreview: null,
            deletePreviewPending: false,
        }
    },

    computed: {
        ...mapWritableState(useAdminStore, ['action', 'config', 'main_action']),
        ...mapWritableState(useTeacherStore, ['teachers', 'classes', 'meta', 'selected_teachers', 'search_string', 'data', 'answer']),
        teacherDialogOpen: {
            get() {
                return ['create_teacher', 'edit_teacher', 'delete_teacher'].includes(this.action)
            },
            set(value) {
                if (!value) { this.action = '' }
            },
        },
        teacherDialogMaxWidth() {
            return this.action == 'delete_teacher' ? 640 : 640
        },
        teacherDialogTitle() {
            if (this.action == 'create_teacher') { return 'Neue:r Lehrer:in' }
            if (this.action == 'edit_teacher') { return 'Lehrer:in ändern' }
            if (this.action == 'delete_teacher') { return 'Löschen bestätigen' }
            return 'Lehrer:in'
        },
        totalTeachersCount() {
            const total = Number(this.meta?.total)
            return Number.isFinite(total) && total >= 0 ? total : this.teachers.length
        },
        teacherScopeKey() {
            return `${this.config?.selected_school?.id ?? this.config?.user?.school_id ?? ''}:${this.config?.selected_schoolyear?.id ?? ''}`
        },
    },

    watch: {
        async teacherScopeKey() {
            if (this.teacherStore) {
                this.selected_teachers = []
                await this.teacherStore.index()
            }
        },
    },

    methods: {
        returnAccountQuery(id, editing = false) {
            return accountReturnQuery(id, this.teacherStore, editing)
        },
        async exportTeachers() {
            if (this.exporting) {
                return
            }

            this.exporting = true
            try {
                const response = await axios.get(exportCsv.url(), { responseType: 'blob' })
                const objectUrl = URL.createObjectURL(response.data)
                const link = document.createElement('a')
                link.href = objectUrl
                link.download = response.headers['content-disposition']?.match(/filename="?([^";]+)"?/)?.[1] || 'Lehrer.csv'
                document.body.appendChild(link)
                try {
                    link.click()
                } finally {
                    link.remove()
                    URL.revokeObjectURL(objectUrl)
                }
            } catch (error) {
                useNotificationStore().notify({
                    status: error.response?.status,
                    message: 'Die Lehrer konnten nicht exportiert werden. Bitte versuchen Sie es erneut.',
                    type: 'error',
                    timeout: 3000,
                })
            } finally {
                this.exporting = false
            }
        },
        async saveClassHeads(teacher, classNames) {
            if (this.savingClassHeadIds.includes(teacher.id)) {
                return
            }

            this.savingClassHeadIds.push(teacher.id)
            try {
                if (!(await this.teacherStore.saveClassHeads(teacher.id, classNames))) {
                    await this.teacherStore.index(this.meta.current_page)
                }
            } finally {
                this.savingClassHeadIds = this.savingClassHeadIds.filter((id) => id !== teacher.id)
            }
        },
        async abortReturn() {
            await this.teacherStore.index()
            this.main_action = 'teachers'
        },

        async saveTeacher(data) {
            this.is_valid = false
            await this.$refs.form.validate()
            if (!this.is_valid) { return }

            const values = { ...data, email: data.email.trim() }
            if (values.id && values.email !== this.selectedTeacher(values.id)?.email) {
                this.pendingEmailChange = values
                this.emailConfirmation = true
                return
            }
            await this.persistTeacher(values)
        },

        async applyConfirmedEmailChange() {
            const values = this.pendingEmailChange
            this.pendingEmailChange = null
            if (values) await this.persistTeacher(values)
        },

        async persistTeacher(data) {
            if (data.id) {
                if (!(await this.teacherStore.update(data))) { return }
            } else {
                if (!(await this.teacherStore.store(data))) { return }
            }

            this.selected_teachers = []
            await this.teacherStore.index()
            this.data = {}
            this.action = ''
        },

        createTeacher() {
            this.data = { is_selectable: true }
            this.action = 'create_teacher'
        },

        async deleteTeacher() {
            if (this.deletePreviewPending) return

            const ids = this.selected_teachers.map(Number)
            this.deletePreviewPending = true
            try {
                const preview = await this.teacherStore.previewTeacherDeletion(ids)
                if (!preview) return

                this.deletePreview = preview
                this.action = 'delete_teacher'
            } finally {
                this.deletePreviewPending = false
            }
        },

        async applyConfirmedDeletion() {
            if (!this.deletePreview) return

            const { ids, preview } = this.deletePreview
            this.deletePreview = null
            this.action = ''
            if (!(await this.teacherStore.deleteTeachers(ids, preview))) { return }
            this.selected_teachers = []
            await this.teacherStore.index()
        },

        editTeacher(teacher_id) {
            const teacher = this.teachers.find((s) => s.id === teacher_id)
            this.data = JSON.parse(JSON.stringify(teacher))
            this.action = 'edit_teacher'
        },

        abort() {
            this.emailConfirmation = false
            this.pendingEmailChange = null
            this.deleteConfirmation = false
            this.deletePreview = null
            this.action = ''
        },

        isSelectedTeacher(id) {
            return this.selected_teachers.includes(id)
        },

        selectedTeacher(teacher_id) {
            return this.teachers.find((s) => s.id === teacher_id)
        },

        requestStatusChange(userId, active) {
            this.pendingStatusChange = { ids: [Number(userId)], active }
            this.statusConfirmation = true
        },

        async applyConfirmedStatusChange() {
            if (!this.pendingStatusChange) return

            const { ids, active } = this.pendingStatusChange
            this.pendingStatusChange = null
            await this.teacherStore.toggleIsActive(ids[0], active)
            await this.teacherStore.index(this.meta.current_page)
        },
    },
}
</script>

<style scoped src="../../../../../css/admin-index-page.css"></style>
<style scoped src="../../../../../css/admin-crud-panel.css"></style>
<style scoped>
.teacher-list :deep(.v-list-item-title) {
    overflow: visible;
    white-space: normal;
}

.teacher-person-row {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(255px, 295px);
    align-items: center;
    gap: 20px;
    width: 100%;
}

.teacher-summary,
.teacher-class-head {
    min-width: 0;
}

.teacher-class-head {
    border-left: 1px solid rgba(16, 38, 58, 0.12);
    padding-left: 18px;
}

.teacher-class-head__label {
    display: block;
    margin-bottom: 6px;
    color: rgba(16, 38, 58, 0.75);
    font-size: 0.75rem;
    font-weight: 700;
    line-height: 1.3;
}

.teacher-class-head__select {
    width: 100%;
}

.teacher-class-head :deep(.v-field__input) {
    flex-wrap: wrap;
}

@media (max-width: 1050px) {
    .teacher-person-row {
        grid-template-columns: minmax(0, 1fr);
        gap: 12px;
    }

    .teacher-class-head {
        border-top: 1px solid rgba(16, 38, 58, 0.12);
        border-left: 0;
        padding-top: 12px;
        padding-left: 0;
    }
}
</style>
