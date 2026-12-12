<template>
    <v-col cols="12" class="teaching-admin-import-col">
        <ItsGridBox
            variant="overview"
            color="primary"
            title="Fehlende Schüler-E-Mail-Adressen ergänzen"
            icon="mdi-email-plus-outline"
            class="w-100">
            <div class="pa-4">
                <v-alert type="info" variant="tonal" class="mb-4">
                    Signierte ZIP-Datei der Schulverwaltung mit Schülerkennzahlen und E-Mail-Adressen auswählen.
                </v-alert>

                <v-file-input
                    v-model="file"
                    label="Signierte E-Mail-Liste auswählen"
                    accept=".zip,application/zip"
                    show-size
                    :disabled="importing"
                    @update:model-value="clearFeedback" />

                <v-btn color="primary" class="mt-3" :loading="importing" :disabled="!selectedFile || importing" @click="importEmails()">
                    Zuordnungen prüfen
                </v-btn>
                <div v-if="preview" class="mt-4">
                    <p>{{ preview.students.length }} neue Zuordnungen. {{ preview.unmatched }} ohne eindeutige Schülerkennzahl,
                        {{ preview.skipped_existing }} mit vorhandener Adresse und {{ preview.skipped_conflict }} mit Kontokonflikt.</p>
                    <v-list v-if="preview.students.length" class="overflow-y-auto" max-height="360">
                        <v-list-item v-for="student in preview.students" :key="student.student_code"
                            :title="student.class + ' · ' + student.name" :subtitle="student.email" />
                    </v-list>
                    <v-btn v-if="preview.students.length" color="primary" class="mt-3" :disabled="importing" @click="confirming = true">
                        Geprüfte Zuordnungen übernehmen
                    </v-btn>
                    <ProfileSecurityConfirmation v-model="confirming" purpose="student-email-import" :target-id="preview.schoolyear_id"
                        :context="{ preview: preview.preview }" title="Schüler-E-Mail-Adressen bestätigen" @confirmed="importEmails(preview.preview)" />
                </div>

                <v-alert v-if="error" type="error" variant="tonal" class="mt-4">{{ error }}</v-alert>

                <v-alert v-if="result" type="success" variant="tonal" class="mt-4" data-testid="student-email-import-result">
                    <div>{{ result.total }} eindeutige Einträge, {{ result.matched }} zugeordnet, {{ result.updated }} ergänzt.</div>
                    <div>{{ result.skipped_existing }} mit vorhandener E-Mail übersprungen, {{ result.skipped_conflict }} wegen Kontokonflikt übersprungen, {{ result.unmatched }} nicht zugeordnet.</div>
                    <div v-if="result.ambiguous">Davon {{ result.ambiguous }} mehrdeutig.</div>
                    <div v-if="result.unmatched_examples?.length" class="mt-2">
                        Nicht zugeordnet (erste {{ result.unmatched_examples.length }}):
                        <ul class="ml-5">
                            <li v-for="(entry, index) in result.unmatched_examples" :key="index">
                                {{ entry.class }} – {{ entry.name }}
                            </li>
                        </ul>
                    </div>
                </v-alert>
            </div>
        </ItsGridBox>
    </v-col>
</template>

<script setup>
import { computed, ref } from 'vue'
import ItsGridBox from '@/pages/components/ItsGridBox.vue'
import ProfileSecurityConfirmation from '@/pages/admin/profile/components/ProfileSecurityConfirmation.vue'
import importStudentEmails from '@/actions/App/Http/Controllers/Admin/Teaching/StudentEmailZipImportController'

const file = ref(null)
const importing = ref(false)
const result = ref(null)
const preview = ref(null)
const confirming = ref(false)
const error = ref('')
const selectedFile = computed(() => Array.isArray(file.value) ? file.value[0] : file.value)

function clearFeedback() {
    result.value = null
    preview.value = null
    error.value = ''
}

async function importEmails(previewDigest) {
    if (!selectedFile.value || importing.value) {
        return
    }

    clearFeedback()
    importing.value = true
    const formData = new FormData()
    formData.append('file', selectedFile.value)
    if (previewDigest) formData.append('preview', previewDigest)

    try {
        const response = await axios.post(importStudentEmails.url(), formData)
        if (previewDigest) result.value = response.data
        else preview.value = response.data
    } catch (exception) {
        error.value = exception?.response?.data?.errors?.file?.[0]
            || exception?.response?.data?.message
            || 'Die E-Mail-Adressen konnten nicht importiert werden.'
    } finally {
        importing.value = false
    }
}
</script>
