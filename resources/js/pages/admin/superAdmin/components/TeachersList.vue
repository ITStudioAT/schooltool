<template>
    <v-col cols="12" xl="11" v-if="teachers">
        <section class="crud-shell admin-card ai-glass-panel" :class="{ 'is-disabled': action != '' }">
            <div class="admin-card-head crud-head mb-4">
                <div>
                    <div class="admin-card-eyebrow">Verwaltung</div>
                    <h2 class="admin-card-title crud-title">Lehrerliste</h2>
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
                    <div class="empty-state crud-form-section mb-3">
                        <div class="kpi-sub">
                            Diese Liste legt fest, welche Lehrer:innen berechtigt sind, sich am System zu registrieren.
                            Das entspricht nicht unbedingt den tatsächlich registrierten Benutzeraccounts.
                        </div>
                    </div>

                    <div class="d-grid ga-3 mb-3">
                        <div class="empty-state crud-search-panel">
                            <SearchField :store="teachersListStore" selected_field="selected_teachers" />
                        </div>
                    </div>

                    <div class="empty-state pa-2" v-if="teachers.length === 0">
                        <v-alert type="info" variant="tonal" rounded="lg" text="Die Liste ist leer. Importieren Sie Lehrer:innen im Bereich „Lehrer“." />
                    </div>
                    <div class="empty-state pa-2" v-else>
                        <v-list
                            dense
                            variant="flat"
                            class="crud-list"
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
                                    <div class="person-row crud-item-row">
                                        <div class="d-flex align-start" style="min-width: 0">
                                            <div class="person-body" style="min-width: 0">
                                                <div class="person-name">
                                                    {{ item.last_name }} {{ item.first_name }}
                                                </div>
                                                <div v-if="item.short" class="person-roles">Kürzel: {{ item.short }}</div>
                                                <div class="person-roles"><CopyEmailButton :email="item.email" /></div>
                                            </div>
                                        </div>
                                    </div>
                                </template>
                            </v-list-item>
                        </v-list>
                    </div>
                    <div class="empty-state crud-pagination mt-3 pa-3">
                        <Pagination :meta="meta" :store="teachersListStore" selected_field="selected_teachers" />
                    </div>
                </section>

                <aside class="crud-side-stack">
                    <section class="admin-card ai-glass-panel">
                        <div class="admin-card-head mb-2">
                            <div>
                                <div class="admin-card-eyebrow">Aktionen</div>
                                <h3 class="admin-card-title">Liste verwalten</h3>
                            </div>
                        </div>
                        <div class="kpi-sub" style="margin-top: -2px">Verfügbare Schritte für die aktuelle Auswahl.</div>

                        <div class="crud-actions-primary">
                            <v-btn block color="primary" variant="flat" rounded="lg" prepend-icon="mdi-refresh" @click="refresh">
                                Aktualisieren
                            </v-btn>
                            <v-btn block color="primary" variant="tonal" rounded="lg" class="crud-action-btn-offset" prepend-icon="mdi-plus" @click="createTeacher">
                                Hinzufügen
                            </v-btn>
                        </div>

                        <template v-if="selected_teachers.length >= 1">
                            <v-divider class="crud-actions-divider" />
                            <div class="crud-actions-secondary">
                                <v-btn
                                    v-if="selected_teachers.length == 1"
                                    block
                                    color="primary"
                                    variant="tonal"
                                    rounded="lg"
                                    prepend-icon="mdi-pencil"
                                    @click="editTeacher(selected_teachers[0])">
                                    Ändern
                                </v-btn>

                                <v-btn
                                    block
                                    color="warning"
                                    variant="tonal"
                                    rounded="lg"
                                    class="crud-action-btn-offset"
                                    prepend-icon="mdi-delete"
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

    <v-dialog v-model="teacherDialogOpen" persistent :max-width="teacherDialogMaxWidth" scrollable>
        <v-card class="crud-dialog-card ai-glass-panel">
            <div class="crud-dialog-head">
                <div>
                    <div class="admin-card-eyebrow" :class="{ 'crud-delete-eyebrow': action == 'delete_teacher' }">
                        {{ action == 'delete_teacher' ? 'Achtung' : 'Lehrer:in' }}
                    </div>
                    <div class="admin-card-title" style="margin-top: 4px">{{ teacherDialogTitle }}</div>
                </div>

                <v-btn icon="mdi-close" variant="text" rounded="lg" @click="abort" />
            </div>

            <v-card-text class="crud-dialog-body">
                <template v-if="action == 'create_teacher' || action == 'edit_teacher'">
                    <v-form ref="form" v-model="is_valid" @submit.prevent="saveTeacher(data)" class="mb-2 crud-form">
                        <div class="empty-state crud-form-section">
                            <v-row dense>
                                <v-col cols="12">
                                    <v-text-field autofocus v-model="data.short" label="Kurzname" :rules="[required(), maxLength(10)]" @input="data.short = data.short?.toUpperCase()" />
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
                    <div v-if="action === 'edit_teacher'" class="mt-4">
                        <v-btn color="primary" variant="tonal" :loading="issuingActivation" :disabled="Boolean(activationCode)"
                            @click="issueActivationCode">Freigabecode ausstellen</v-btn>
                        <v-alert v-if="activationError" type="error" density="compact" class="mt-2">{{ activationError }}</v-alert>
                        <div v-if="activationCode" class="mt-2">
                            <p>Geben Sie den einmalig nutzbaren Freigabecode persönlich oder über einen unabhängig bestätigten Kontaktweg weiter. Er gilt 24 Stunden.</p>
                            <code class="user-select-all">{{ activationCode }}</code>
                        </div>
                    </div>
                </template>

                <template v-else-if="action == 'delete_teacher' && deletion">
                    <v-form @submit.prevent="deleteConfirmation = true" class="crud-form">
                        <div class="empty-state crud-delete-alert">
                            <div class="admin-card-eyebrow crud-delete-eyebrow">Achtung</div>
                            <div class="admin-card-title crud-delete-title">{{ deletion.ids.length }} aus der Lehrerliste entfernen</div>
                            <ul class="ps-4 mt-2">
                                <li v-for="teacher in deletion.items" :key="teacher.id">
                                    {{ teacher.last_name }} {{ teacher.first_name }} ({{ teacher.email }})
                                </li>
                            </ul>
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
    <ProfileSecurityConfirmation v-if="deletion" v-model="deleteConfirmation" purpose="admin-account-delete"
        :context="{ ids: deletion.ids, scope: 'teacher_list', preview: deletion.preview }"
        title="Löschen aus der Lehrerliste bestätigen" @confirmed="doDeleteTeachers" />
</template>

<script>
import axios from 'axios'
import { teachersListApi } from '@/domains/teachersList/api'
import { useValidationRulesSetup } from '@/helpers/rules'
import { mapWritableState } from 'pinia'
import { useAdminStore } from '@/stores/admin/AdminStore'
import SearchField from '@/pages/components/SearchField.vue'
import Pagination from '@/pages/components/Pagination.vue'
import { useTeachersListStore } from '@/stores/admin/TeachersListStore'
import CopyEmailButton from '@/pages/admin/superAdmin/components/CopyEmailButton.vue'
import ProfileSecurityConfirmation from '@/pages/admin/profile/components/ProfileSecurityConfirmation.vue'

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

    components: { SearchField, Pagination, CopyEmailButton, ProfileSecurityConfirmation },

    async beforeMount() {
        this.teachersListStore = useTeachersListStore()
        this.selected_teachers = []
        await this.teachersListStore.index()
    },

    data() {
        return {
            teachersListStore: null,
            is_valid: false,
            deletion: null,
            deleteConfirmation: false,
            activationCode: null,
            activationError: '',
            issuingActivation: false,
        }
    },

    computed: {
        ...mapWritableState(useAdminStore, ['action', 'main_action']),
        ...mapWritableState(useTeachersListStore, ['teachers', 'meta', 'selected_teachers', 'search_string', 'data', 'answer']),
        teacherDialogOpen: {
            get() {
                return ['create_teacher', 'edit_teacher', 'delete_teacher'].includes(this.action)
            },
            set(value) {
                if (!value) this.abort()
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
    },

    methods: {
        async refresh() {
            await this.teachersListStore.index()
        },

        abortReturn() {
            this.main_action = 'teachers'
        },

        isSelectedTeacher(id) {
            return this.selected_teachers.includes(id)
        },

        async saveTeacher(data) {
            this.is_valid = false
            await this.$refs.form.validate()
            if (!this.is_valid) { return }

            if (data.id) {
                if (!(await this.teachersListStore.update(data))) { return }
            } else {
                if (!(await this.teachersListStore.store(data))) { return }
            }

            this.selected_teachers = []
            await this.teachersListStore.index()
            this.data = {}
            this.action = ''
        },

        createTeacher() {
            this.data = { is_selectable: true }
            this.action = 'create_teacher'
        },

        editTeacher(teacher_id) {
            const teacher = this.teachers.find((s) => s.id === teacher_id)
            this.data = JSON.parse(JSON.stringify(teacher))
            this.activationCode = null
            this.activationError = ''
            this.action = 'edit_teacher'
        },

        async issueActivationCode() {
            if (this.issuingActivation || this.activationCode || !this.data?.id) return
            const teacher = this.data
            this.issuingActivation = true
            this.activationError = ''
            try {
                await window.ensureCsrfCookie?.()
                const response = await axios.post(teachersListApi.activationCode(teacher.id))
                if (this.action === 'edit_teacher' && this.data === teacher) this.activationCode = response.data.activation_code
            } catch (error) {
                if (this.action === 'edit_teacher' && this.data === teacher) {
                    this.activationError = error.response?.data?.message || 'Der Freigabecode konnte nicht ausgestellt werden.'
                }
            } finally {
                this.issuingActivation = false
            }
        },

        abort() {
            this.activationCode = null
            this.activationError = ''
            this.action = ''
            this.deletion = null
        },

        async deleteTeacher() {
            this.deletion = await this.teachersListStore.previewDeletion([...this.selected_teachers])
            if (this.deletion) this.action = 'delete_teacher'
        },

        async doDeleteTeachers() {
            const deletion = this.deletion
            this.abort()
            if (!deletion || !(await this.teachersListStore.deleteTeachers(deletion.ids, deletion.preview))) { return }
            this.selected_teachers = []
            await this.teachersListStore.index()
        },
    },
}
</script>

<style scoped src="../../../../../css/admin-index-page.css"></style>
<style scoped src="../../../../../css/admin-crud-panel.css"></style>
