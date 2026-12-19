<template>
    <TeachingBackupPanel title="Persönliche Sicherungen" description="Sichert Ihren Unterricht an dieser Schule über alle Schuljahre hinweg.">
        <template #actions>
            <v-btn color="primary" variant="flat" min-height="44" prepend-icon="mdi-database-plus-outline" :loading="action === 'create'" :disabled="busy" @click="createBackup">
                Sicherung erstellen
            </v-btn>
            <v-btn variant="text" min-height="44" prepend-icon="mdi-upload-outline" :disabled="busy" :aria-expanded="importOpen" @click="importOpen = !importOpen">
                Sicherungsdatei importieren
            </v-btn>
        </template>
        <template #scope>
            <p class="mt-2">
                Enthalten sind eigene Kurse mit Schülerzuordnungen, Terminen und Anwesenheit, Arbeiten,
                Beurteilungen, Einträgen und Kursdateien sowie eigene Lehrpläne, Einstellungen und freie Tage.
                Schülerkonten, Schülerimporte und Materialkarten bleiben verknüpft.
                Gespeicherte Schülermerkmale helfen der Administration, fehlende Zuordnungen zu klären.
            </p>
            <p class="mt-2">
                Für den Import der verschlüsselten Datei brauchen Sie dasselbe Konto an derselben Schule und den passenden Sicherungsschlüssel.
            </p>
            <p class="mt-2">
                Pro Sicherung sind bis zu 25 MiB Dateien und 50 MiB Sicherungsinhalt möglich.
                Überschreitet der Inhalt die Grenze, wird die Erstellung abgebrochen.
                Der E-Mail-Anhang ist auf 10 MiB begrenzt. Größere Sicherungen können Sie herunterladen.
            </p>
            <p v-if="limits" class="mt-2">
                Pro Konto können Sie bis zu {{ limits.count }} Sicherungen und zusammen {{ quotaLimitMiB }} MiB speichern.
            </p>
        </template>
        <v-alert v-if="error && !restoreDialog" type="error" variant="tonal" role="alert">{{ error }}</v-alert>
        <v-alert v-if="message" type="success" variant="tonal" role="status">{{ message }}</v-alert>

        <div v-if="importOpen">
            <p class="text-body-2 mb-2">Die Datei wird zur Liste hinzugefügt. Das Einspielen starten Sie anschließend über „Wiederherstellung prüfen“.</p>
            <v-file-input v-model="file" accept=".schooltool" label="Sicherungsdatei auswählen" :disabled="busy" hide-details="auto" />
            <v-btn class="mt-2" variant="tonal" :disabled="busy || !selectedFile" :loading="action === 'import'" @click="importBackup">
                Sicherungsdatei hochladen
            </v-btn>
        </div>

        <div class="d-flex align-center justify-space-between">
            <h3 class="text-subtitle-2">Gespeicherte Sicherungen</h3>
            <v-btn variant="text" min-height="44" :disabled="busy" @click="loadBackups">Aktualisieren</v-btn>
        </div>
        <p v-if="loading" class="text-body-2" role="status">Sicherungen werden geladen …</p>
        <p v-else-if="!backups.length" class="text-body-2">Noch keine Sicherungen vorhanden.</p>
        <div class="teaching-backup-list">
            <article v-for="backup in backups" :key="backup.id" class="teaching-backup-list-item">
                <div>
                    <h4 class="text-subtitle-2">Sicherung vom {{ formatDate(backup.created_at) }}</h4>
                    <p class="text-caption">
                        Alle Schuljahre · {{ backup.summary?.courses ?? 0 }} Kurse<span v-if="backup.summary?.files != null"> · {{ backup.summary.files }} Dateien</span>
                    </p>
                    <p v-if="backup.mail_message" class="text-body-2 mt-1" :class="{ 'text-warning': backup.mail_status === 'failed' }">{{ backup.mail_message }}</p>
                    <p v-if="backup.recovery_requested_at" class="text-body-2 mt-1 text-warning">Hilfe bei der Schülerzuordnung wurde angefordert.</p>
                </div>
                <div>
                    <div class="teaching-backup-list-actions">
                        <v-btn variant="tonal" color="primary" min-height="44" :disabled="busy" @click="openRestore(backup)">
                            Wiederherstellung prüfen
                        </v-btn>
                        <v-btn variant="text" min-height="44" :disabled="busy" prepend-icon="mdi-download-outline" @click="confirmDownload(backup)">
                            Herunterladen
                        </v-btn>
                    </div>
                    <details class="mt-1 text-body-2">
                        <summary>Weitere Aktionen</summary>
                        <div class="teaching-backup-list-actions">
                            <v-btn v-if="backup.mail_status !== 'sent'" variant="text" min-height="44" :disabled="busy" @click="confirmDownload(backup, true)">Per E-Mail senden</v-btn>
                            <v-btn variant="text" color="error" min-height="44" :disabled="busy || Boolean(backup.recovery_requested_at)" @click="confirmDelete(backup)">Löschen</v-btn>
                        </div>
                    </details>
                </div>
            </article>
        </div>

        <details v-if="canReviewRecovery" class="mt-4 text-body-2" @toggle="showRecoveryAdministration = $event.target.open">
            <summary>Schülerzuordnungen für die Administration</summary>
            <PersonalBackupRecovery v-if="showRecoveryAdministration" />
        </details>

        <v-dialog v-model="restoreDialog" persistent max-width="620">
            <v-card>
                <v-card-title class="text-wrap">Persönliche Wiederherstellung prüfen</v-card-title>
                <v-card-text>
                    <p class="mb-3">Sicherung vom {{ formatDate(selectedBackup?.created_at) }}</p>
                    <p class="mb-3">
                        Ihre persönlichen Unterrichtsdaten in allen Schuljahren dieser Schule werden auf diesen Stand zurückgesetzt.
                        Spätere Änderungen werden überschrieben und später hinzugefügte persönliche Unterrichtsdaten entfernt.
                        Inzwischen gelöschte persönliche Datensätze werden wiederhergestellt.
                    </p>
                    <p>Erstellen Sie bei Bedarf vorher eine Sicherung des aktuellen Standes. Anschließend wird die Seite neu geladen.</p>
                    <p v-if="reviewLoading" class="mt-3" role="status">Schülerzuordnungen werden geprüft …</p>
                    <v-alert v-else-if="needsRecovery" type="warning" variant="tonal" class="mt-3">
                        <p v-if="restoreReview.mapping_error">{{ restoreReview.mapping_error }}</p>
                        <p v-if="unresolvedStudents">
                            Fehlende Zuordnungen: {{ restoreReview.unresolved.users }} Konten und {{ restoreReview.unresolved.imports }} Schülerimporte.
                        </p>
                        <p>Die Schuladministration muss die zugehörigen Konten oder Importe derselben Personen zuordnen. Danach können Sie die Wiederherstellung fortsetzen.</p>
                        <p v-if="selectedBackup?.recovery_requested_at" class="mt-2">Ihre Anfrage liegt in Schooltool vor.</p>
                        <v-btn v-else class="mt-2" color="primary" variant="tonal" :disabled="busy" :loading="action === 'recovery'" @click="requestRecovery">
                            Hilfe der Administration anfordern
                        </v-btn>
                    </v-alert>
                    <v-alert v-else-if="restoreReview?.reference_error" type="error" variant="tonal" class="mt-3">
                        {{ restoreReview.reference_error }}
                    </v-alert>
                    <div v-if="restoreReview?.mappings.length && !restoreReview.mapping_error" class="mt-3">
                        <p class="font-weight-bold">Schülerzuordnungen für diese Wiederherstellung</p>
                        <ul class="ps-5">
                            <li v-for="entry in restoreReview.mappings" :key="`${entry.kind}-${entry.source_id}`">
                                {{ entry.kind === 'imports' ? 'Schülerimport' : 'Schülerkonto' }}
                                {{ entry.source_name }} (ID {{ entry.source_id }}) → {{ entry.target_name }} (ID {{ entry.target_id }})
                            </li>
                        </ul>
                    </div>
                    <v-alert v-if="error" type="error" variant="tonal" class="mt-3" role="alert">{{ error }}</v-alert>
                </v-card-text>
                <v-card-actions class="flex-wrap justify-end">
                    <v-btn :disabled="busy || reviewLoading" @click="cancelRestore">Abbrechen</v-btn>
                    <v-btn v-if="needsRecovery || restoreReview?.reference_error || (error && !restoreReview)" :disabled="busy || reviewLoading" @click="openRestore(selectedBackup)">
                        Erneut prüfen
                    </v-btn>
                    <v-btn v-else color="error" variant="flat" :loading="action === 'restore'" :disabled="!canRestore" @click="authorizeRestore">
                        Jetzt ersetzen und wiederherstellen
                    </v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>
        <ProfileSecurityConfirmation
            v-model="exportConfirmationOpen"
            purpose="personal-teaching-backup-export"
            :target-id="exportBackupId"
            :context="mailExport ? { delivery: 'email' } : null"
            :title="mailExport ? 'E-Mail-Versand der persönlichen Sicherung bestätigen' : 'Download der persönlichen Sicherung bestätigen'"
            @confirmed="exportConfirmedBackup" />
        <ProfileSecurityConfirmation
            v-model="restoreConfirmationOpen"
            purpose="personal-teaching-backup-restore"
            :target-id="restoreBackupId"
            :context="restoreConfirmationContext"
            title="Wiederherstellung der persönlichen Sicherung bestätigen"
            @confirmed="restoreBackup" />
        <ProfileSecurityConfirmation
            v-model="deleteConfirmationOpen"
            purpose="personal-teaching-backup-delete"
            :target-id="deleteBackup?.id"
            :title="`Sicherung vom ${formatDate(deleteBackup?.created_at)} löschen`"
            @confirmed="deleteConfirmedBackup" />
    </TeachingBackupPanel>
</template>

<script>
import axios from 'axios'
import { destroy, index, store, importMethod, restore, restoreReview, download, sendToMailbox } from '@/actions/App/Http/Controllers/Admin/Teaching/PersonalTeachingBackupController'
import { requestRecovery as requestStudentRecovery } from '@/actions/App/Http/Controllers/Admin/Teaching/PersonalTeachingBackupRecoveryController'
import TeachingBackupPanel from '@/pages/admin/teaching/backup/TeachingBackupPanel.vue'
import PersonalBackupRecovery from './PersonalBackupRecovery.vue'
import ProfileSecurityConfirmation from '@/pages/admin/profile/components/ProfileSecurityConfirmation.vue'

export default {
    components: { TeachingBackupPanel, PersonalBackupRecovery, ProfileSecurityConfirmation },
    props: {
        locked: { type: Boolean, default: false },
        canReviewRecovery: { type: Boolean, default: false },
    },
    data() {
        return {
            backups: [],
            limits: null,
            loading: false,
            action: null,
            file: null,
            importOpen: false,
            selectedBackup: null,
            restoreDialog: false,
            restoreBackupId: null,
            restoreReview: null,
            reviewLoading: false,
            showRecoveryAdministration: false,
            restoreConfirmationContext: null,
            restoreConfirmationOpen: false,
            exportBackupId: null,
            exportConfirmationOpen: false,
            mailExport: false,
            deleteBackup: null,
            deleteConfirmationOpen: false,
            error: '',
            message: '',
        }
    },
    computed: {
        busy() {
            return this.loading || this.action !== null || this.locked
        },
        selectedFile() {
            return Array.isArray(this.file) ? this.file[0] : this.file
        },
        quotaLimitMiB() {
            return (Number(this.limits?.bytes ?? 0) / (1024 * 1024)).toLocaleString('de-AT', { maximumFractionDigits: 2 })
        },
        unresolvedStudents() {
            const counts = this.restoreReview?.unresolved
            return (counts?.users ?? 0) + (counts?.imports ?? 0)
        },
        needsRecovery() {
            return this.unresolvedStudents > 0 || Boolean(this.restoreReview?.mapping_error)
        },
        canRestore() {
            return !this.busy && !this.reviewLoading && !this.needsRecovery && !this.restoreReview?.reference_error
                && Boolean(this.restoreReview?.mapping_digest)
        },
    },
    mounted() {
        this.loadBackups()
    },
    methods: {
        async loadBackups() {
            if (this.busy) return
            this.loading = true
            this.error = ''
            try {
                const response = await axios.get(index.url())
                this.backups = response.data.data
                this.limits = response.data.limits ?? null
            } catch (error) {
                this.error = this.errorMessage(error)
            } finally {
                this.loading = false
            }
        },
        async createBackup() {
            if (this.busy) return
            this.action = 'create'
            this.error = ''
            this.message = ''
            try {
                const response = await axios.post(store.url())
                this.backups.unshift(response.data.data)
                this.message = 'Ihre Sicherung wurde erstellt.'
            } catch (error) {
                this.error = this.errorMessage(error)
            } finally {
                this.action = null
            }
        },
        async importBackup() {
            if (this.busy || !this.selectedFile) return
            this.action = 'import'
            this.error = ''
            this.message = ''
            const form = new FormData()
            form.append('backup', this.selectedFile)
            try {
                const response = await axios.post(importMethod.url(), form)
                this.backups.unshift(response.data.data)
                this.file = null
                this.importOpen = false
                this.message = 'Sicherungsdatei importiert. Öffnen Sie „Wiederherstellung prüfen“, um diesen Stand einzuspielen.'
            } catch (error) {
                this.error = this.errorMessage(error)
            } finally {
                this.action = null
            }
        },
        async requestRecovery() {
            const backup = this.selectedBackup
            if (this.busy || !this.needsRecovery || !backup || backup.recovery_requested_at) return
            this.action = 'recovery'
            this.error = ''
            this.message = ''
            try {
                const { data } = await axios.post(requestStudentRecovery.url(backup.id))
                backup.recovery_requested_at = data.data.recovery_requested_at
            } catch (error) {
                this.error = this.errorMessage(error)
            } finally {
                this.action = null
            }
        },
        async openRestore(backup) {
            if (this.busy || this.reviewLoading) return
            this.selectedBackup = backup
            this.error = ''
            this.restoreReview = null
            this.restoreDialog = true
            this.reviewLoading = true
            try {
                const { data } = await axios.get(restoreReview.url(backup.id))
                if (this.selectedBackup?.id === backup.id && this.restoreDialog) {
                    this.restoreReview = data.data
                    backup.recovery_requested_at = data.data.recovery_requested_at
                }
            } catch (error) {
                if (this.selectedBackup?.id === backup.id) this.error = this.errorMessage(error)
            } finally {
                if (this.selectedBackup?.id === backup.id) this.reviewLoading = false
            }
        },
        cancelRestore() {
            if (this.busy || this.reviewLoading) return
            this.restoreDialog = false
            this.selectedBackup = null
            this.restoreBackupId = null
            this.restoreReview = null
            this.reviewLoading = false
            this.restoreConfirmationContext = null
            this.error = ''
        },
        authorizeRestore() {
            if (!this.canRestore || !this.restoreDialog || !this.selectedBackup) return
            this.restoreBackupId = this.selectedBackup.id
            this.restoreConfirmationContext = { mapping_digest: this.restoreReview.mapping_digest }
            this.restoreConfirmationOpen = true
        },
        async restoreBackup() {
            if (this.busy || !this.restoreDialog || !this.restoreBackupId) return
            const backupId = this.restoreBackupId
            this.restoreBackupId = null
            this.restoreConfirmationContext = null
            this.action = 'restore'
            this.error = ''
            try {
                await axios.post(restore.url(backupId), { confirm_restore: true })
                this.$router.go(0)
            } catch (error) {
                this.error = this.errorMessage(error)
                this.action = null
            }
        },
        confirmDownload(backup, mail = false) {
            this.exportBackupId = backup.id
            this.mailExport = mail
            this.exportConfirmationOpen = true
        },
        async exportConfirmedBackup() {
            const backupId = this.exportBackupId
            this.exportBackupId = null
            if (!backupId) return
            if (!this.mailExport) {
                window.location.assign(download.url(backupId))
                return
            }

            this.action = 'send'
            this.error = ''
            this.message = ''
            try {
                const { data } = await axios.post(sendToMailbox.url(backupId))
                this.backups = this.backups.map((backup) => backup.id === backupId ? data.data : backup)
            } catch (error) {
                this.error = this.errorMessage(error)
            } finally {
                this.action = null
            }
        },
        confirmDelete(backup) {
            if (this.busy || backup.recovery_requested_at) return
            this.deleteBackup = backup
            this.deleteConfirmationOpen = true
        },
        async deleteConfirmedBackup() {
            const backup = this.deleteBackup
            this.deleteBackup = null
            if (this.busy || !backup) return
            this.action = 'delete'
            this.error = ''
            this.message = ''
            try {
                await axios.delete(destroy.url(backup.id))
                this.backups = this.backups.filter((entry) => entry.id !== backup.id)
                this.message = 'Die ausgewählte Sicherung wurde gelöscht.'
            } catch (error) {
                this.error = this.errorMessage(error)
            } finally {
                this.action = null
            }
        },
        formatDate(value) {
            return value ? new Date(value).toLocaleString('de-AT') : ''
        },
        errorMessage(error) {
            const validationErrors = error.response?.data?.errors
            return Object.values(validationErrors || {}).flat()[0]
                || error.response?.data?.message
                || 'Die Aktion konnte nicht abgeschlossen werden. Bitte versuchen Sie es erneut.'
        },
    },
}
</script>
