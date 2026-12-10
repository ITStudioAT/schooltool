<template>
    <v-col cols="12" md="10" lg="8" xl="7">
        <section class="crud-shell admin-card ai-glass-panel">
            <div class="admin-card-head crud-head mb-4">
                <div>
                    <div class="admin-card-eyebrow">SEPP</div>
                    <h2 class="admin-card-title crud-title">Lehrerliste</h2>
                </div>

                <div class="admin-kpi-grid crud-kpis">
                    <div class="kpi-card ai-glass-panel">
                        <div class="kpi-label">Gesamt</div>
                        <div class="kpi-value">{{ totalTeachersCount }}</div>
                    </div>
                </div>
            </div>

            <div class="crud-content-grid teachers-read-only-grid">
                <section class="admin-card ai-glass-panel crud-main-card pa-3">
                    <div class="empty-state crud-search-panel mb-3">
                        <SearchField :store="teachersListStore" selected_field="selected_teachers" />
                    </div>

                    <div class="teacher-bulk-actions mb-3">
                        <v-btn
                            color="primary"
                            variant="flat"
                            prepend-icon="mdi-plus"
                            size="small"
                            density="comfortable"
                            rounded="lg"
                            @click="openCreateDialog">
                            Hinzufügen
                        </v-btn>
                        <v-btn
                            color="primary"
                            variant="tonal"
                            prepend-icon="mdi-import"
                            size="small"
                            density="comfortable"
                            rounded="lg"
                            @click="openImportDialog">
                            Importieren
                        </v-btn>
                        <v-btn
                            color="success"
                            variant="tonal"
                            prepend-icon="mdi-lock-open-outline"
                            :loading="isBulkActionPending(true)"
                            :disabled="isBulkActionRunning && !isBulkActionPending(true)"
                            size="small"
                            density="comfortable"
                            rounded="lg"
                            @click="setAllTeachersActive(true)">
                            Alle aktiv
                        </v-btn>
                        <v-btn
                            color="error"
                            variant="outlined"
                            prepend-icon="mdi-lock-outline"
                            :loading="isBulkActionPending(false)"
                            :disabled="isBulkActionRunning && !isBulkActionPending(false)"
                            size="small"
                            density="comfortable"
                            rounded="lg"
                            @click="setAllTeachersActive(false)">
                            Alle inaktiv
                        </v-btn>
                    </div>

                    <div v-if="teachers.length === 0" class="empty-state pa-2">Keine Lehrer gefunden.</div>
                    <div v-else class="empty-state pa-2">
                        <v-list density="compact" variant="flat" class="crud-list">
                            <v-list-item
                                v-for="teacher in teachers"
                                :key="teacher.id"
                                class="crud-list-item">
                                <template #title>
                                    <div class="person-row crud-item-row teacher-row">
                                        <div class="person-body" style="min-width: 0">
                                            <div class="person-name d-flex align-center ga-1">
                                                <span>
                                                    {{ teacher.last_name }} {{ teacher.first_name }}<span v-if="teacher.short"> ({{ teacher.short }})</span>
                                                </span>
                                                <v-btn
                                                    icon="mdi-pencil-outline"
                                                    color="primary"
                                                    variant="text"
                                                    density="compact"
                                                    size="x-small"
                                                    class="teacher-name-edit"
                                                    :loading="isTeacherActionPending(teacher, 'edit')"
                                                    :aria-label="`Lehrkraft bearbeiten: ${teacher.last_name} ${teacher.first_name}`"
                                                    :title="`Lehrkraft bearbeiten: ${teacher.last_name} ${teacher.first_name}`"
                                                    @click.stop="openEditDialog(teacher)" />
                                                <v-btn
                                                    icon="mdi-delete-outline"
                                                    color="error"
                                                    variant="text"
                                                    density="compact"
                                                    size="x-small"
                                                    class="teacher-name-edit"
                                                    :loading="isTeacherActionPending(teacher, 'remove')"
                                                    :disabled="!teacher.can_remove"
                                                    :aria-label="`Lehrkraft aus der Liste entfernen: ${teacher.last_name} ${teacher.first_name}`"
                                                    :title="teacher.can_remove ? `Lehrkraft aus der Liste entfernen: ${teacher.last_name} ${teacher.first_name}` : 'Sie können sich nicht selbst entfernen.'"
                                                    @click.stop="openRemoveDialog(teacher)" />
                                            </div>
                                            <div class="person-email-row">
                                                <span class="person-email">{{ teacher.email || '-' }}</span>
                                                <v-btn
                                                    v-if="teacher.email"
                                                    :icon="copiedEmailId === teacher.id ? 'mdi-check' : 'mdi-content-copy'"
                                                    :color="copiedEmailId === teacher.id ? 'success' : undefined"
                                                    variant="text"
                                                    density="compact"
                                                    size="x-small"
                                                    class="person-email-copy"
                                                    :aria-label="copiedEmailId === teacher.id ? `E-Mail-Adresse kopiert: ${teacher.email}` : `E-Mail-Adresse kopieren: ${teacher.email}`"
                                                    :title="copiedEmailId === teacher.id ? 'Kopiert!' : `E-Mail-Adresse kopieren: ${teacher.email}`"
                                                    @click.stop="copyEmail(teacher)" />
                                                <v-chip
                                                    v-if="copiedEmailId === teacher.id"
                                                    size="x-small"
                                                    color="success"
                                                    variant="tonal"
                                                    class="person-email-copied-chip">
                                                    Kopiert
                                                </v-chip>
                                            </div>
                                        </div>

                                        <div class="teacher-row-actions" @click.stop>
                                            <div class="teacher-action-line">
                                                <v-btn
                                                    :color="teacher.is_active ? 'success' : 'error'"
                                                    :variant="teacher.is_active ? 'tonal' : 'outlined'"
                                                    :prepend-icon="teacher.is_active ? 'mdi-lock-open-outline' : 'mdi-lock-outline'"
                                                    :loading="isTeacherActionPending(teacher, 'status')"
                                                    :readonly="teacher.user_id === null"
                                                    :disabled="teacher.user_id !== null && !teacher.can_toggle_active"
                                                    size="small"
                                                    density="comfortable"
                                                    rounded="lg"
                                                    @click.stop="toggleTeacherActive(teacher)">
                                                    {{ teacher.is_active ? 'Aktiv' : 'Inaktiv' }}
                                                </v-btn>
                                                <ImpersonateAccountButton
                                                    :account="{ id: teacher.user_id, is_active: teacher.is_active }"
                                                    :disabled="isTeacherActionPending(teacher, 'status')" />
                                            </div>

                                            <template v-if="teacher.is_active">
                                                <div class="teacher-action-line">
                                                    <v-btn
                                                        :color="isSelectedTimetableRole(teacher, 'studentstimetables_admin') ? 'primary' : undefined"
                                                        :variant="isSelectedTimetableRole(teacher, 'studentstimetables_admin') ? 'flat' : 'outlined'"
                                                        prepend-icon="mdi-shield-crown-outline"
                                                        :loading="isTeacherActionPending(teacher, 'studentstimetables_admin')"
                                                        :disabled="!teacher.can_manage_timetable_role"
                                                        size="small"
                                                        density="comfortable"
                                                        rounded="lg"
                                                        @click.stop="assignTimetableRole(teacher, 'studentstimetables_admin')">
                                                        TT-Admin
                                                    </v-btn>
                                                    <v-btn
                                                        :color="isSelectedTimetableRole(teacher, 'studentstimetables_moderator') ? 'primary' : undefined"
                                                        :variant="isSelectedTimetableRole(teacher, 'studentstimetables_moderator') ? 'flat' : 'outlined'"
                                                        prepend-icon="mdi-shield-account-outline"
                                                        :loading="isTeacherActionPending(teacher, 'studentstimetables_moderator')"
                                                        :disabled="!teacher.can_manage_timetable_role"
                                                        size="small"
                                                        density="comfortable"
                                                        rounded="lg"
                                                        @click.stop="assignTimetableRole(teacher, 'studentstimetables_moderator')">
                                                        TT-Moderator
                                                    </v-btn>
                                                </div>
                                            </template>
                                        </div>
                                    </div>
                                </template>
                            </v-list-item>
                        </v-list>
                    </div>

                    <div class="empty-state crud-pagination mt-3 pa-3">
                        <Pagination
                            :meta="meta"
                            :store="teachersListStore"
                            selected_field="selected_teachers" />
                    </div>
                </section>
            </div>
        </section>

        <v-dialog v-model="importDialog" max-width="720" persistent>
            <v-card rounded="xl">
                <v-card-title class="d-flex align-center ga-2 pa-5 pb-2">
                    <v-icon icon="mdi-database-import-outline" color="primary" />
                    Lehrer:innen importieren
                </v-card-title>

                <v-card-text class="pa-5 pt-3">
                    <div class="empty-state crud-form-section mb-4">
                        <div class="kpi-sub">
                            Es muss sich um eine Excel- oder CSV-Datei (*.xlsx, *.xls, *.csv) handeln.
                            Benötigte Spalten:
                            <strong>Nachname/Familienname, Vorname, Email/EMail</strong>. Optional:
                            <strong>Kurz/Kürzel</strong>
                        </div>
                    </div>

                    <FileUpload
                        v-if="!importUploadFinished"
                        :path="teachersListUploadPath"
                        file-label
                        @uploadStart="importStarted"
                        @fileUploadFinished="fileUploadFinished"
                        @error="importUploadFailed" />

                    <v-alert
                        v-if="importRunning"
                        type="info"
                        variant="tonal"
                        rounded="lg"
                        title="Import läuft"
                        class="mt-4">
                        Die Lehrerliste wird importiert. Bitte warten Sie, bis die Verarbeitung abgeschlossen ist.
                        <v-progress-linear color="primary" indeterminate rounded height="6" class="mt-3" />
                    </v-alert>

                    <v-alert
                        v-else-if="importFinished"
                        :type="importStatus === 200 ? 'success' : 'error'"
                        variant="tonal"
                        rounded="lg"
                        :title="importStatus === 200 ? 'Import abgeschlossen' : 'Import fehlgeschlagen'"
                        class="mt-4">
                        {{ importMessage }}
                    </v-alert>
                </v-card-text>

                <v-card-actions class="justify-end px-5 pb-5">
                    <v-btn
                        v-if="!importFinished"
                        variant="text"
                        :disabled="importRunning"
                        @click="closeImportDialog">
                        Abbrechen
                    </v-btn>
                    <v-btn
                        v-else
                        color="primary"
                        variant="flat"
                        prepend-icon="mdi-check"
                        @click="finishImport">
                        Fertig
                    </v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>

        <v-dialog v-model="editDialog" max-width="640" persistent>
            <v-card rounded="xl">
                <v-card-title class="d-flex align-center ga-2 pa-5 pb-2">
                    <v-icon :icon="editingTeacher ? 'mdi-account-edit-outline' : 'mdi-account-plus-outline'" color="primary" />
                    {{ editingTeacher ? 'Lehrkraft bearbeiten' : 'Lehrkraft hinzufügen' }}
                    <ImpersonateAccountButton v-if="editingTeacher" class="ms-auto"
                        :account="{ id: editingTeacher.user_id, is_active: editingTeacher.is_active }"
                        :disabled="isSavePending" />
                </v-card-title>

                <v-card-text class="pa-5 pt-3">
                    <v-form @submit.prevent="saveTeacher">
                        <v-row>
                            <v-col cols="12" sm="4">
                                <v-text-field
                                    :model-value="editForm.short"
                                    label="Kürzel"
                                    maxlength="10"
                                    :error-messages="action_errors.short"
                                    variant="outlined"
                                    density="comfortable"
                                    @update:model-value="updateTeacherShort" />
                            </v-col>
                            <v-col cols="12" sm="8">
                                <v-text-field
                                    v-model="editForm.last_name"
                                    label="Nachname"
                                    :error-messages="action_errors.last_name"
                                    variant="outlined"
                                    density="comfortable"
                                    required />
                            </v-col>
                            <v-col cols="12" sm="6">
                                <v-text-field
                                    v-model="editForm.first_name"
                                    label="Vorname"
                                    :error-messages="action_errors.first_name"
                                    variant="outlined"
                                    density="comfortable" />
                            </v-col>
                            <v-col cols="12" sm="6">
                                <v-text-field
                                    v-model="editForm.email"
                                    label="E-Mail"
                                    type="email"
                                    :readonly="editingTeacher?.can_change_login_email === false"
                                    :persistent-hint="editingTeacher?.can_change_login_email === false"
                                    :hint="editingTeacher?.can_change_login_email === false ? 'Diese Login-Adresse ist hier geschützt.' : undefined"
                                    :error-messages="action_errors.email"
                                    variant="outlined"
                                    density="comfortable"
                                    required />
                            </v-col>
                        </v-row>

                        <div class="d-flex flex-wrap justify-end ga-2 mt-2">
                            <v-btn
                                variant="text"
                                :disabled="isSavePending"
                                @click="closeEditDialog">
                                Abbrechen
                            </v-btn>
                            <v-btn
                                color="primary"
                                variant="flat"
                                prepend-icon="mdi-content-save-outline"
                                type="submit"
                                :loading="isSavePending"
                                :disabled="!canSaveTeacher">
                                Speichern
                            </v-btn>
                        </div>
                    </v-form>
                </v-card-text>
            </v-card>
        </v-dialog>

        <v-dialog v-model="removeDialog" max-width="560" persistent>
            <v-card rounded="xl">
                <v-card-title class="d-flex align-center ga-2 pa-5 pb-2">
                    <v-icon icon="mdi-account-remove-outline" color="error" />
                    Aus Lehrerliste entfernen
                </v-card-title>

                <v-card-text class="pa-5 pt-3">
                    <p v-if="removingTeacher" class="mb-4">
                        Soll <strong>{{ removingTeacher.last_name }} {{ removingTeacher.first_name }}</strong>
                        wirklich aus der Lehrerliste entfernt werden?
                    </p>

                    <v-alert type="warning" variant="tonal" rounded="lg">
                        <template v-if="removingTeacher?.user_id !== null">
                            Das Benutzerkonto bleibt erhalten. Die Lehrer- und TT-Rollen werden entfernt.
                        </template>
                        <template v-else>
                            Der importierte Eintrag wird gelöscht.
                        </template>
                        Ein späterer Lehrerliste-Import kann die Lehrkraft erneut hinzufügen.
                    </v-alert>

                    <v-alert
                        v-if="action_message"
                        type="error"
                        variant="tonal"
                        rounded="lg"
                        class="mt-4">
                        {{ action_message }}
                    </v-alert>
                </v-card-text>

                <v-card-actions class="justify-end px-5 pb-5">
                    <v-btn
                        variant="text"
                        :disabled="isRemovePending"
                        @click="closeRemoveDialog">
                        Abbrechen
                    </v-btn>
                    <v-btn
                        color="error"
                        variant="flat"
                        prepend-icon="mdi-delete-outline"
                        :loading="isRemovePending"
                        @click="removeTeacher">
                        Entfernen
                    </v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>
        <ProfileSecurityConfirmation v-model="securityConfirmation" purpose="timetable-account-change"
            :target-id="pendingSecurity?.targetId" :context="pendingSecurity?.context"
            :title="pendingSecurity?.title || 'Änderung am Stundenplankonto bestätigen'" @confirmed="applySecurityChange" />
    </v-col>
</template>

<script>
import { mapWritableState } from 'pinia'
import { teachersListApi } from '@/domains/teachersList/api'
import FileUpload from '@/pages/components/FileUpload.vue'
import ImpersonateAccountButton from '@/pages/admin/components/ImpersonateAccountButton.vue'
import ProfileSecurityConfirmation from '@/pages/admin/profile/components/ProfileSecurityConfirmation.vue'
import Pagination from '@/pages/components/Pagination.vue'
import SearchField from '@/pages/components/SearchField.vue'
import { useStudentsTimetablesTeachersListStore } from '@/stores/admin/studentsTimetables/TeachersListStore'

export default {
    components: { FileUpload, Pagination, SearchField, ImpersonateAccountButton, ProfileSecurityConfirmation },

    async beforeMount() {
        this.teachersListStore = useStudentsTimetablesTeachersListStore()
        await this.teachersListStore.index()
    },

    data() {
        return {
            teachersListStore: null,
            importDialog: false,
            importUploadFinished: false,
            importRunning: false,
            importFinished: false,
            importStatus: null,
            importMessage: '',
            importStatusPollTimer: null,
            importStatusPollInFlight: false,
            editDialog: false,
            editingTeacher: null,
            securityConfirmation: false,
            pendingSecurity: null,
            removeDialog: false,
            removingTeacher: null,
            removalPreview: null,
            copiedEmailId: null,
            copyEmailResetTimeout: null,
            editForm: {
                short: '',
                last_name: '',
                first_name: '',
                email: '',
            },
        }
    },

    beforeUnmount() {
        window.removeEventListener('teachers-list-import-finished', this.handleImportFinished)
        this.stopImportStatusPolling()

        if (this.copyEmailResetTimeout) {
            clearTimeout(this.copyEmailResetTimeout)
        }
    },

    mounted() {
        window.addEventListener('teachers-list-import-finished', this.handleImportFinished)
    },

    computed: {
        ...mapWritableState(useStudentsTimetablesTeachersListStore, ['teachers', 'meta', 'pending_action', 'action_errors', 'action_message']),
        totalTeachersCount() {
            const total = Number(this.meta?.total)

            return Number.isFinite(total) && total >= 0 ? total : this.teachers.length
        },
        isBulkActionRunning() {
            return this.pending_action?.startsWith('bulk:') ?? false
        },
        isSavePending() {
            const actionKey = this.editingTeacher === null ? 'create' : `edit:${this.editingTeacher.id}`

            return this.pending_action === actionKey
        },
        canSaveTeacher() {
            return this.editForm.last_name.trim() !== '' && this.editForm.email.trim() !== ''
        },
        isRemovePending() {
            return this.removingTeacher !== null && this.pending_action === `remove:${this.removingTeacher.id}`
        },
        teachersListUploadPath() {
            return teachersListApi.upload()
        },
    },

    methods: {
        openImportDialog() {
            this.resetImportState()
            this.importDialog = true
        },

        closeImportDialog() {
            if (this.importRunning) { return }

            this.resetImportState()
            this.importDialog = false
        },

        importStarted() {
            this.stopImportStatusPolling()
            this.importRunning = true
            this.importFinished = false
            this.importStatus = null
            this.importMessage = ''
        },

        fileUploadFinished() {
            this.importUploadFinished = true
            this.startImportStatusPolling()
        },

        importUploadFailed() {
            this.stopImportStatusPolling()
            this.importRunning = false
            this.importFinished = false
        },

        async handleImportFinished(event) {
            await this.applyImportCompletion(event.detail || {})
        },

        startImportStatusPolling() {
            this.stopImportStatusPolling()

            if (!this.importRunning) { return }

            this.pollImportStatus()
            this.importStatusPollTimer = window.setInterval(() => this.pollImportStatus(), 1000)
        },

        stopImportStatusPolling() {
            if (this.importStatusPollTimer !== null) {
                window.clearInterval(this.importStatusPollTimer)
            }

            this.importStatusPollTimer = null
            this.importStatusPollInFlight = false
        },

        async pollImportStatus() {
            if (!this.importRunning || this.importStatusPollInFlight) { return }

            this.importStatusPollInFlight = true

            try {
                const response = await axios.get(teachersListApi.importStatus())

                if (response.data?.state === 'finished') {
                    await this.applyImportCompletion(response.data)
                }
            } catch {
                return
            } finally {
                this.importStatusPollInFlight = false
            }
        },

        async applyImportCompletion(payload) {
            if (!this.importRunning) { return }

            this.stopImportStatusPolling()
            this.importUploadFinished = true
            this.importRunning = false
            this.importFinished = true
            this.importStatus = Number(payload.status)
            this.importMessage = payload.message || 'Die Verarbeitung der Lehrerliste wurde abgeschlossen.'

            if (this.importStatus === 200) {
                await this.teachersListStore.index()
            }
        },

        finishImport() {
            this.resetImportState()
            this.importDialog = false
        },

        resetImportState() {
            this.stopImportStatusPolling()
            this.importUploadFinished = false
            this.importRunning = false
            this.importFinished = false
            this.importStatus = null
            this.importMessage = ''
        },

        hasRole(teacher, role) {
            return Array.isArray(teacher.roles) && teacher.roles.includes(role)
        },

        isSelectedTimetableRole(teacher, role) {
            return this.hasRole(teacher, role)
        },

        isTeacherActionPending(teacher, action) {
            let actionKey = `tt-role:${teacher.id}:${action}`

            if (action === 'status') {
                actionKey = `status:${teacher.id}`
            }

            if (action === 'edit') {
                actionKey = `edit:${teacher.id}`
            }

            if (action === 'remove') {
                actionKey = `remove:${teacher.id}`
            }

            return this.pending_action === actionKey
        },

        isBulkActionPending(isActive) {
            return this.pending_action === `bulk:${isActive ? 'active' : 'inactive'}`
        },

        async setAllTeachersActive(isActive) {
            if (this.isBulkActionRunning) return

            const state = await this.teachersListStore.previewAllActive(isActive)
            if (!state) return

            const title = `${isActive ? 'Aktivieren' : 'Deaktivieren'} bestätigen: ${state.registered_users} Benutzerkonten, ${state.imported_teachers} Importeinträge`
            this.confirmSecurityChange(null, { action: 'status', active: isActive, preview: state.preview },
                () => this.teachersListStore.setAllActive(isActive, state.preview), title)
        },

        async copyEmail(teacher) {
            const emailAddress = (teacher?.email || '').toString().trim()
            if (!emailAddress) { return false }

            const copied = await this.copyTextToClipboard(emailAddress)
            if (!copied) { return false }

            this.copiedEmailId = teacher.id

            if (this.copyEmailResetTimeout) {
                clearTimeout(this.copyEmailResetTimeout)
            }

            this.copyEmailResetTimeout = setTimeout(() => {
                this.copiedEmailId = null
                this.copyEmailResetTimeout = null
            }, 1500)

            return true
        },

        async copyTextToClipboard(text) {
            if (typeof navigator !== 'undefined' && navigator.clipboard?.writeText) {
                await navigator.clipboard.writeText(text)

                return true
            }

            if (typeof document === 'undefined') { return false }

            const textArea = document.createElement('textarea')
            textArea.value = text
            textArea.setAttribute('readonly', '')
            textArea.style.position = 'fixed'
            textArea.style.opacity = '0'
            document.body.appendChild(textArea)
            textArea.select()
            const copied = document.execCommand('copy')
            document.body.removeChild(textArea)

            return copied
        },

        async toggleTeacherActive(teacher) {
            if (teacher.user_id !== null) {
                const apply = () => this.teachersListStore.toggleActive(teacher.user_id, teacher.id)
                if (!this.hasRole(teacher, 'teacher')) {
                    this.confirmSecurityChange(teacher.user_id, { action: 'activate-existing' }, apply)
                } else {
                    await apply()
                }
                return
            }

            this.confirmActivation(teacher)
        },

        async assignTimetableRole(teacher, role) {
            const nextRole = this.isSelectedTimetableRole(teacher, role) ? null : role
            if (teacher.user_id === null) {
                this.confirmActivation(teacher, (activated) => this.assignTimetableRole(activated, role))
                return
            }

            const userId = teacher.user_id
            this.confirmSecurityChange(userId, { action: 'role', role: nextRole },
                () => this.teachersListStore.setRole(userId, nextRole, teacher.id, role))
        },

        confirmActivation(teacher, onActivated) {
            this.confirmSecurityChange(teacher.teacher_id,
                { action: 'activate', email: teacher.email.trim().toLowerCase() }, async () => {
                    const activated = await this.teachersListStore.activateTeacher(teacher.teacher_id, teacher.id)
                    if (activated?.user_id) await onActivated?.(activated)
                })
        },

        confirmSecurityChange(targetId, context, apply, title = null) {
            this.pendingSecurity = { targetId, context, apply, title }
            this.securityConfirmation = true
        },

        async applySecurityChange() {
            const pending = this.pendingSecurity
            this.pendingSecurity = null
            await pending?.apply()
        },

        openCreateDialog() {
            this.editingTeacher = null
            this.editForm = {
                short: '',
                last_name: '',
                first_name: '',
                email: '',
            }
            this.action_errors = {}
            this.editDialog = true
        },

        openEditDialog(teacher) {
            this.editingTeacher = teacher
            this.editForm = {
                short: (teacher.short ?? '').toString().toUpperCase(),
                last_name: teacher.last_name ?? '',
                first_name: teacher.first_name ?? '',
                email: teacher.email ?? '',
            }
            this.action_errors = {}
            this.editDialog = true
        },

        updateTeacherShort(value) {
            this.editForm.short = (value ?? '').toString().toUpperCase()
        },

        closeEditDialog() {
            this.editDialog = false
            this.editingTeacher = null
            this.action_errors = {}
        },

        async openRemoveDialog(teacher) {
            if (!teacher.can_remove) { return }

            this.action_message = ''
            this.removalPreview = null
            if (teacher.user_id === null) {
                const removal = await this.teachersListStore.previewRemoval(teacher)
                if (!removal) return
                this.removalPreview = removal.preview
                this.removingTeacher = { ...teacher, ...removal.items[0], id: teacher.id }
            } else {
                this.removingTeacher = teacher
            }
            this.removeDialog = true
        },

        closeRemoveDialog() {
            if (this.isRemovePending) { return }

            this.removeDialog = false
            this.removingTeacher = null
            this.removalPreview = null
            this.action_message = ''
        },

        async removeTeacher() {
            const teacher = this.removingTeacher
            if (!teacher) { return }
            if (teacher.user_id === null) {
                const preview = this.removalPreview
                if (!preview) return
                this.confirmSecurityChange(teacher.teacher_id, { action: 'remove-imported', preview },
                    () => this.persistRemoval(teacher, preview))
                return
            }
            if (teacher.user_id) {
                this.confirmSecurityChange(teacher.user_id, { action: 'remove' }, () => this.persistRemoval(teacher))
            }
        },

        async persistRemoval(teacher, preview) {
            const removed = await this.teachersListStore.removeTeacher(teacher, preview)

            if (removed) {
                this.closeRemoveDialog()
            }
        },

        async saveTeacher() {
            if (!this.canSaveTeacher) { return }

            const teacher = this.editingTeacher
            const currentEmail = teacher?.email?.trim().toLowerCase()
            const values = {
                short: this.editForm.short.trim().toUpperCase(),
                last_name: this.editForm.last_name,
                first_name: this.editForm.first_name,
                email: teacher?.can_change_login_email === false ? currentEmail : this.editForm.email.trim().toLowerCase(),
            }
            if (teacher?.user_id && (currentEmail !== values.email || !this.hasRole(teacher, 'teacher'))) {
                this.confirmSecurityChange(teacher.user_id, { action: 'email', email: values.email },
                    () => this.persistTeacher(teacher, values))
                return
            }
            await this.persistTeacher(teacher, values)
        },

        async persistTeacher(teacher, values) {
            const savedTeacher = teacher
                ? await this.teachersListStore.updateTeacher(teacher, values)
                : await this.teachersListStore.createTeacher(values)

            if (savedTeacher) {
                this.closeEditDialog()
            }
        },
    },
}
</script>

<style scoped src="@/../css/admin-index-page.css"></style>
<style scoped src="@/../css/admin-crud-panel.css"></style>
<style scoped>
.teachers-read-only-grid {
    grid-template-columns: minmax(0, 1fr);
}

.teacher-row {
    align-items: flex-start;
    gap: 12px;
    justify-content: space-between;
}

.teacher-bulk-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    justify-content: flex-end;
}

.teacher-row-actions {
    display: flex;
    flex: 0 0 auto;
    flex-direction: column;
    gap: 8px;
    align-items: flex-end;
}

.teacher-action-line {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    justify-content: flex-end;
}

.teacher-name-edit,
.person-email-copy {
    flex: 0 0 auto;
    opacity: 0.72;
}

.teacher-name-edit:hover,
.person-email-copy:hover {
    opacity: 1;
}

.person-email-row {
    align-items: center;
    display: flex;
    flex-wrap: wrap;
    gap: 4px;
    min-width: 0;
}

.person-email {
    min-width: 0;
    overflow-wrap: anywhere;
}

.person-email-copied-chip {
    flex: 0 0 auto;
}

@media (max-width: 720px) {
    .teacher-row {
        flex-direction: column;
    }

    .teacher-row-actions {
        align-items: flex-start;
        width: 100%;
    }

    .teacher-action-line {
        justify-content: flex-start;
    }
}
</style>
