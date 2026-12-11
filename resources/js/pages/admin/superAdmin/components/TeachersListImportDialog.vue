<template>
    <v-dialog :model-value="modelValue" max-width="720" persistent @update:model-value="updateDialog">
        <v-card rounded="xl">
            <v-card-title class="d-flex align-center ga-2 pa-5 pb-2">
                <v-icon icon="mdi-database-import-outline" color="primary" />
                Lehrer:innen importieren
            </v-card-title>

            <v-card-text class="pa-5 pt-3">
                <div class="empty-state crud-form-section mb-4">
                    <div class="kpi-sub">
                        Es muss sich um eine Excel- oder CSV-Datei (*.xlsx, *.xls, *.csv) handeln. Benötigte Spalten:
                        <strong>Nachname/Familienname, Vorname, Email/EMail</strong>. Optional:
                        <strong>Kurz/Kürzel/Kurzzeichen</strong>
                    </div>
                </div>

                <FileUpload
                    v-if="!is_upload_finished"
                    :path="teachersListUploadPath"
                    fileLabel
                    class="mt-2"
                    @uploadStart="importStarted"
                    @fileUploadFinished="fileUploadFinished"
                    @error="importUploadFailed" />

                <v-alert
                    v-if="is_import_running"
                    type="info"
                    variant="tonal"
                    rounded="lg"
                    :title="applyingImport ? 'Import läuft' : 'Datei wird geprüft'"
                    class="mt-4">
                    {{ applyingImport ? 'Die Lehrerliste wird übernommen.' : 'Die Vorschau für die Lehrerliste wird erstellt.' }}
                    <v-progress-linear color="primary" indeterminate rounded height="6" class="mt-3" />
                </v-alert>

                <v-alert v-else-if="pendingImport" type="info" variant="tonal" title="Importvorschau" class="mt-4">
                    {{ pendingImport.rows }} Einträge aus der Datei werden übernommen.
                    <p class="mt-2">Bestehende Konten, die aktiviert werden: {{ pendingImport.activations.length }}</p>
                    <ul v-if="pendingImport.activations.length" class="ps-4">
                        <li v-for="account in pendingImport.activations" :key="account.id">{{ account.last_name }} {{ account.first_name }} ({{ account.email }})</li>
                    </ul>
                    <p v-if="pendingImport.source_activations.length" class="mt-2">Vormerkungen, die aktiviert werden: {{ pendingImport.source_activations.length }}</p>
                    <ul v-if="pendingImport.source_activations.length" class="ps-4">
                        <li v-for="entry in pendingImport.source_activations" :key="entry.id">{{ entry.last_name }} {{ entry.first_name }} ({{ entry.email }})</li>
                    </ul>
                </v-alert>

                <v-alert
                    v-else-if="is_import_finished"
                    :type="import_status === 200 ? 'success' : 'error'"
                    variant="tonal"
                    rounded="lg"
                    :title="import_status === 200 ? 'Import abgeschlossen' : 'Import fehlgeschlagen'"
                    class="mt-4">
                    {{ import_message }}
                </v-alert>
            </v-card-text>

            <v-card-actions class="pa-5 pt-0">
                <v-spacer />
                <v-btn
                    v-if="!is_import_finished"
                    color="warning"
                    variant="text"
                    rounded="lg"
                    :disabled="is_import_running"
                    @click="closeDialog">
                    Abbruch
                </v-btn>
                <v-btn v-if="pendingImport" color="primary" variant="flat" @click="confirmingImport = true">
                    Import bestätigen
                </v-btn>
                <v-btn
                    v-if="is_import_finished"
                    color="success"
                    variant="flat"
                    rounded="lg"
                    prepend-icon="mdi-check"
                    @click="finishImport">
                    Fertig
                </v-btn>
            </v-card-actions>
        </v-card>
    </v-dialog>
    <ProfileSecurityConfirmation v-if="pendingImport" v-model="confirmingImport" purpose="teacher-roster-import"
        :context="{ preview: pendingImport.preview }" title="Lehrerimport bestätigen" @confirmed="applyConfirmedImport" />
</template>

<script>
import { teachersListApi } from '@/domains/teachersList/api'
import FileUpload from '@/pages/components/FileUpload.vue'
import { useTeacherStore } from '@/stores/admin/TeacherStore'
import { useTeachersListStore } from '@/stores/admin/TeachersListStore'
import ProfileSecurityConfirmation from '@/pages/admin/profile/components/ProfileSecurityConfirmation.vue'

export default {
    components: { FileUpload, ProfileSecurityConfirmation },

    props: {
        modelValue: {
            type: Boolean,
            default: false,
        },
    },

    emits: ['imported', 'update:modelValue'],

    mounted() {
        this.teacherStore = useTeacherStore()
        this.teachersListStore = useTeachersListStore()
        window.addEventListener('teachers-list-import-finished', this.handleImportFinished)
    },

    beforeUnmount() {
        window.removeEventListener('teachers-list-import-finished', this.handleImportFinished)
        this.stopImportStatusPolling()
    },

    data() {
        return {
            teacherStore: null,
            teachersListStore: null,
            is_upload_finished: false,
            is_import_running: false,
            is_import_finished: false,
            import_status: null,
            import_message: '',
            import_status_poll_timer: null,
            import_status_poll_in_flight: false,
            pendingImport: null,
            confirmingImport: false,
            applyingImport: false,
        }
    },

    computed: {
        teachersListUploadPath() {
            return teachersListApi.upload()
        },
    },

    methods: {
        updateDialog(value) {
            if (!value) {
                this.closeDialog()
            }
        },

        closeDialog() {
            if (this.is_import_running) { return }

            this.resetImportState()
            this.$emit('update:modelValue', false)
        },

        importStarted() {
            this.stopImportStatusPolling()
            this.is_import_running = true
            this.is_import_finished = false
            this.import_status = null
            this.import_message = ''
        },

        fileUploadFinished() {
            this.is_upload_finished = true
            this.startImportStatusPolling()
        },

        importUploadFailed() {
            this.stopImportStatusPolling()
            this.is_import_running = false
            this.is_import_finished = false
        },

        async handleImportFinished(event) {
            await this.applyImportCompletion(event.detail || {})
        },

        startImportStatusPolling() {
            this.stopImportStatusPolling()

            if (!this.is_import_running || this.import_status !== null) { return }

            this.pollImportStatus()
            this.import_status_poll_timer = window.setInterval(() => this.pollImportStatus(), 1000)
        },

        stopImportStatusPolling() {
            if (this.import_status_poll_timer !== null) {
                window.clearInterval(this.import_status_poll_timer)
            }

            this.import_status_poll_timer = null
            this.import_status_poll_in_flight = false
        },

        async pollImportStatus() {
            if (!this.is_import_running || this.import_status !== null || this.import_status_poll_in_flight) { return }

            this.import_status_poll_in_flight = true

            try {
                const response = await axios.get(teachersListApi.importStatus())

                if (response.data?.state === 'finished') {
                    await this.applyImportCompletion(response.data)
                } else if (response.data?.state === 'preview' && !this.applyingImport) {
                    this.stopImportStatusPolling()
                    this.pendingImport = response.data.data
                    this.is_import_running = false
                }
            } catch {
                return
            } finally {
                this.import_status_poll_in_flight = false
            }
        },

        async applyConfirmedImport() {
            const preview = this.pendingImport?.preview
            if (!preview) return
            this.pendingImport = null
            this.applyingImport = true
            this.is_import_running = true
            try {
                await axios.post(teachersListApi.confirmImport(), { preview })
                this.startImportStatusPolling()
            } catch (error) {
                await this.applyImportCompletion({ status: error.response?.status || 500, message: error.response?.data?.message })
            }
        },

        async applyImportCompletion(payload) {
            if (!this.is_import_running || this.import_status !== null) { return }

            this.stopImportStatusPolling()
            this.is_upload_finished = true
            this.import_status = Number(payload.status)
            this.import_message = payload.message || 'Die Verarbeitung der Lehrerliste wurde abgeschlossen.'

            try {
                if (this.import_status === 200) {
                    this.teacherStore.selected_teachers = []
                    this.teachersListStore.selected_teachers = []
                    const results = await Promise.allSettled([
                        this.teacherStore.index(),
                        this.teachersListStore.index(),
                    ])

                    if (results.some((result) => result.status === 'rejected' || result.value === false)) {
                        this.import_message += ' Die Listen konnten nicht vollständig aktualisiert werden. Bitte laden Sie die Seite neu.'
                    }

                    this.$emit('imported')
                }
            } finally {
                this.is_import_running = false
                this.is_import_finished = true
            }
        },

        finishImport() {
            this.closeDialog()
        },

        resetImportState() {
            this.stopImportStatusPolling()
            this.is_upload_finished = false
            this.is_import_running = false
            this.is_import_finished = false
            this.import_status = null
            this.import_message = ''
            this.pendingImport = null
            this.confirmingImport = false
            this.applyingImport = false
        },
    },
}
</script>

<style scoped src="../../../../../css/admin-index-page.css"></style>
<style scoped src="../../../../../css/admin-crud-panel.css"></style>
