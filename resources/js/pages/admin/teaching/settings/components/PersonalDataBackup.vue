<template>
    <ItsGridBox variant="overview" color="primary" title="Persönliche Sicherungen" icon="mdi-database-check-outline" class="w-100">
        <p class="text-body-2 mb-3">
            Sichern Sie Ihren persönlichen Unterrichtsstand für alle Schuljahre dieser Schule: Kurse,
            Schülerzuordnungen, Beurteilungen, Einträge, Anwesenheit, Lehrpläne mit eigenen Dateien,
            Einstellungen und eigene freie Tage.
        </p>
        <p class="text-caption mb-3">
            Größenlimits: insgesamt 25 MiB eigene Dateien, 50 MiB Sicherungsinhalt; E-Mail-Anhang bis 10 MiB.
            Größere E-Mail-Anhänge bleiben zum Download verfügbar. Beim Überschreiten des Sicherungslimits wird keine unvollständige Sicherung erstellt.
        </p>
        <p class="text-body-2 mb-3">
            Sie können die verschlüsselte Sicherung herunterladen oder an Ihre bestätigte E-Mail-Adresse senden.
            Der Import erfordert dasselbe Konto und den passenden Sicherungsschlüssel.
        </p>
        <p v-if="limits" class="text-caption mb-3">
            Pro Konto können bis zu {{ limits.count }} Sicherungen und zusammen {{ quotaLimitMiB }} MiB gespeichert werden.
            Vorhandene Sicherungen bleiben beim Erreichen des Limits verfügbar.
        </p>
        <v-alert type="info" variant="tonal" class="mb-3">
            Gemeinsame Schülerkonten, zentrale Schülerstammdaten und verknüpfte Materialkarten bleiben unverändert.
            Benötigte fachliche Schülerstammdaten werden mitgesichert. Wurden zentrale Konten gelöscht,
            muss die Administration die gespeicherten Schüler vor dem Einspielen wieder zuordnen.
        </v-alert>
        <v-alert v-if="error" type="error" variant="tonal" class="mb-3" role="alert">{{ error }}</v-alert>
        <v-alert v-if="message" type="success" variant="tonal" class="mb-3" role="status">{{ message }}</v-alert>

        <div class="d-flex flex-wrap ga-2 mb-4">
            <v-btn color="primary" prepend-icon="mdi-database-plus-outline" :loading="action === 'create'" :disabled="busy" @click="createBackup">
                Sicherung erstellen
            </v-btn>
            <v-btn variant="text" :disabled="busy" @click="loadBackups">Aktualisieren</v-btn>
        </div>

        <v-file-input v-model="file" accept=".schooltool" label="Sicherungsdatei auswählen" :disabled="busy" hide-details="auto" />
        <v-btn class="mt-2 mb-4" variant="tonal" :disabled="busy || !selectedFile" :loading="action === 'import'" @click="importBackup">
            Sicherungsdatei hochladen
        </v-btn>

        <p v-if="!loading && !backups.length" class="text-body-2">Noch keine Sicherungen vorhanden.</p>
        <p v-if="loading" role="status">Sicherungen werden geladen …</p>
        <article v-for="backup in backups" :key="backup.id" class="mb-4 pa-3 border rounded">
            <div class="text-subtitle-2">Sicherung vom {{ formatDate(backup.created_at) }}</div>
            <div class="text-caption mb-2">Alle Schuljahre · {{ backup.summary?.courses ?? 0 }} Kurse</div>
            <p v-if="backup.mail_message" class="text-body-2 mb-2">{{ backup.mail_message }}</p>
            <div class="d-flex flex-wrap ga-2">
                <v-btn variant="text" :disabled="busy" prepend-icon="mdi-download" @click="confirmDownload(backup)">
                    Herunterladen
                </v-btn>
                <v-btn v-if="backup.mail_status !== 'sent'" variant="text" :disabled="busy" @click="confirmDownload(backup, true)">
                    Per E-Mail senden
                </v-btn>
                <v-btn variant="tonal" color="warning" :disabled="busy" @click="openRestore(backup)">
                    Wiederherstellen
                </v-btn>
                <v-btn variant="text" :disabled="busy" :loading="action === `recovery:${backup.id}`" @click="requestRecovery(backup)">
                    Schülerzuordnung anfragen
                </v-btn>
                <v-btn variant="text" color="error" :disabled="busy || Boolean(backup.recovery_requested_at)" @click="confirmDelete(backup)">
                    Löschen
                </v-btn>
            </div>
            <p v-if="backup.recovery_requested_at" class="text-caption mt-2">
                Die Administration kann die benötigten Schülerzuordnungen für diese Sicherung prüfen.
            </p>
        </article>

        <PersonalBackupRecovery v-if="canReviewRecovery" />

        <v-dialog v-model="restoreDialog" persistent max-width="620">
            <v-card>
                <v-card-title class="text-wrap">Persönlichen Unterrichtsstand wiederherstellen?</v-card-title>
                <v-card-text>
                    <p class="mb-3">Sicherung vom {{ formatDate(selectedBackup?.created_at) }}</p>
                    <p class="mb-3">
                        Ihre persönlichen Unterrichtsdaten in allen Schuljahren dieser Schule werden auf diesen Stand zurückgesetzt.
                        Spätere Änderungen werden überschrieben und später hinzugefügte persönliche Unterrichtsdaten entfernt.
                        Inzwischen gelöschte persönliche Datensätze werden wiederhergestellt.
                    </p>
                    <p>Erstellen Sie bei Bedarf vorher eine Sicherung des aktuellen Standes. Anschließend wird die Seite neu geladen.</p>
                    <p v-if="reviewLoading" class="mt-3">Schülerzuordnungen werden geladen …</p>
                    <div v-if="restoreReview?.mappings.length" class="mt-3">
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
                    <v-btn :disabled="action === 'restore'" @click="cancelRestore">Abbrechen</v-btn>
                    <v-btn color="error" variant="flat" :loading="action === 'restore'" :disabled="busy || !restoreReview" @click="authorizeRestore">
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
    </ItsGridBox>
</template>

<script>
import axios from 'axios'
import { destroy, index, store, importMethod, restore, restoreReview, download, sendToMailbox } from '@/actions/App/Http/Controllers/Admin/Teaching/PersonalTeachingBackupController'
import { requestRecovery as requestStudentRecovery } from '@/actions/App/Http/Controllers/Admin/Teaching/PersonalTeachingBackupRecoveryController'
import ItsGridBox from '@/pages/components/ItsGridBox.vue'
import PersonalBackupRecovery from './PersonalBackupRecovery.vue'
import ProfileSecurityConfirmation from '@/pages/admin/profile/components/ProfileSecurityConfirmation.vue'

export default {
    components: { ItsGridBox, PersonalBackupRecovery, ProfileSecurityConfirmation },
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
            selectedBackup: null,
            restoreDialog: false,
            restoreBackupId: null,
            restoreReview: null,
            reviewLoading: false,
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
                this.message = 'Sicherungsdatei importiert. Mit „Wiederherstellen“ können Sie diesen Stand einspielen.'
            } catch (error) {
                this.error = this.errorMessage(error)
            } finally {
                this.action = null
            }
        },
        async requestRecovery(backup) {
            if (this.busy) return
            this.action = `recovery:${backup.id}`
            this.error = ''
            this.message = ''
            try {
                await axios.post(requestStudentRecovery.url(backup.id))
                backup.recovery_requested_at = new Date().toISOString()
                this.message = 'Die Sicherung steht der Administration zur Prüfung fehlender Schülerzuordnungen bereit.'
            } catch (error) {
                this.error = this.errorMessage(error)
            } finally {
                this.action = null
            }
        },
        async openRestore(backup) {
            if (this.busy) return
            this.selectedBackup = backup
            this.error = ''
            this.restoreReview = null
            this.restoreDialog = true
            this.reviewLoading = true
            try {
                const { data } = await axios.get(restoreReview.url(backup.id))
                if (this.selectedBackup?.id === backup.id && this.restoreDialog) this.restoreReview = data.data
            } catch (error) {
                if (this.selectedBackup?.id === backup.id) this.error = this.errorMessage(error)
            } finally {
                if (this.selectedBackup?.id === backup.id) this.reviewLoading = false
            }
        },
        cancelRestore() {
            if (this.action === 'restore') return
            this.restoreDialog = false
            this.selectedBackup = null
            this.restoreBackupId = null
            this.restoreReview = null
            this.reviewLoading = false
            this.restoreConfirmationContext = null
            this.error = ''
        },
        authorizeRestore() {
            if (this.busy || !this.restoreDialog || !this.selectedBackup || !this.restoreReview?.mapping_digest) return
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
