<template>
    <ItsGridBox variant="overview" color="primary" title="Synchronisation" icon="mdi-sync">
        <p class="mb-3">Cloudways → lokal · alle Schuljahre</p>
        <p class="mb-3">
            Die Vorschau prüft Anmeldesysteme, Termine, Buchungen und Anmeldetool-Benutzer der ausgewählten Schule
            über alle Schuljahre hinweg. Erst nach deiner Bestätigung wird der geprüfte Stand lokal übernommen.
        </p>
        <v-alert type="warning" variant="tonal" class="mb-3">
            Die Übernahme ersetzt die lokalen Anmeldetool-Daten dieser Schule vollständig durch den Online-Stand.
            Dabei werden nur lokal vorhandene Anmeldesysteme, Termine und Buchungen gelöscht, die online nicht mehr
            enthalten sind. Benötigte Benutzerkonten werden zugeordnet oder lokal ergänzt. Bestehende Konten und
            Passwörter bleiben erhalten. Nur die Anmeldetool-Benutzerrolle wird abgeglichen. Passwörter werden nicht
            aus Cloudways übernommen. Andere Schulen und Module sowie die Online-Quelle bleiben unverändert.
        </v-alert>

        <v-btn
            color="primary"
            variant="tonal"
            :loading="isPreviewing"
            :disabled="isPreviewing || isApplying"
            @click="loadPreview">
            Vorschau laden
        </v-btn>
        <p v-if="isPreviewing" role="status" class="mt-3 mb-0">Vorschau wird geladen …</p>
        <p v-if="isApplying" role="status" class="mt-3 mb-0">Übernahme wird durchgeführt …</p>

        <v-alert v-if="errorMessage" type="error" variant="tonal" class="mt-3" role="alert">
            {{ errorMessage }}
        </v-alert>
        <v-alert v-if="successMessage" type="success" variant="tonal" class="mt-3">
            {{ successMessage }}
        </v-alert>

        <template v-if="previewData">
            <p class="mt-4 mb-2">
                <strong>Schule:</strong> {{ previewData.school }}
            </p>
            <v-table density="compact">
                <thead>
                    <tr>
                        <th>Datenart</th>
                        <th>Lokal davor</th>
                        <th>Online</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in countRows" :key="row.key">
                        <td>{{ row.label }}</td>
                        <td>{{ previewData.local[row.key] }}</td>
                        <td>{{ previewData.online[row.key] }}</td>
                    </tr>
                </tbody>
            </v-table>
            <v-checkbox
                v-model="confirmed"
                class="mt-3"
                :disabled="isApplying || isPreviewing"
                label="Ich bestätige das vollständige Ersetzen der lokalen Anmeldetool-Daten dieser Schule durch den geprüften Online-Stand." />
            <v-btn
                color="primary"
                :loading="isApplying"
                :disabled="!confirmed || isApplying || isPreviewing"
                @click="applyPreview">
                Geprüften Stand übernehmen
            </v-btn>
        </template>
    </ItsGridBox>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { preview, apply } from '@/actions/App/Http/Controllers/Admin/RegisterSynchronisationController'
import { useAdminStore } from '@/stores/admin/AdminStore'
import ItsGridBox from '@/pages/components/ItsGridBox.vue'

const emit = defineEmits(['applied'])

const adminStore = useAdminStore()
const previewData = ref(null)
const confirmed = ref(false)
const isPreviewing = ref(false)
const isApplying = ref(false)
const errorMessage = ref('')
const successMessage = ref('')

let previewGeneration = 0

const selectedSchoolId = computed(() => adminStore.config?.selected_school?.id ?? null)

const countRows = [
    { key: 'registers', label: 'Anmeldesysteme' },
    { key: 'dates', label: 'Termine' },
    { key: 'bookings', label: 'Buchungen' },
    { key: 'users', label: 'Anmeldetool-Benutzer' },
]

watch(selectedSchoolId, () => {
    previewGeneration += 1
    previewData.value = null
    confirmed.value = false
    isPreviewing.value = false
    errorMessage.value = ''
    successMessage.value = ''
})

function showFailure(error, fallback) {
    const status = error?.response?.status
    const data = error?.response?.data

    if ((status === 422 || status === 403) && data && typeof data === 'object' && typeof data.message === 'string' && data.message.trim() !== '') {
        errorMessage.value = data.message
        return
    }

    if (status === 403) {
        errorMessage.value = 'Der Zugriff auf die Synchronisation ist nicht erlaubt.'
        return
    }

    errorMessage.value = fallback
}

function isValidPreview(data) {
    return Boolean(
        data
        && typeof data.token === 'string'
        && data.token !== ''
        && data.local
        && data.online,
    )
}

async function loadPreview() {
    if (isPreviewing.value || isApplying.value) return

    const generation = ++previewGeneration
    const schoolId = selectedSchoolId.value

    isPreviewing.value = true
    previewData.value = null
    confirmed.value = false
    errorMessage.value = ''
    successMessage.value = ''

    try {
        const response = await axios.post(preview.url())
        if (generation !== previewGeneration || schoolId !== selectedSchoolId.value) return

        const data = response?.data?.data
        if (!isValidPreview(data)) {
            showFailure(null, 'Die Vorschau konnte nicht gelesen werden. Bitte erneut prüfen.')
            return
        }
        previewData.value = data
    } catch (error) {
        if (generation !== previewGeneration || schoolId !== selectedSchoolId.value) return

        showFailure(error, 'Die Vorschau konnte nicht geladen werden. Bitte später erneut prüfen.')
    } finally {
        if (generation === previewGeneration) {
            isPreviewing.value = false
        }
    }
}

async function applyPreview() {
    if (!confirmed.value || !previewData.value || isApplying.value || isPreviewing.value) return

    const currentPreview = previewData.value
    const schoolId = selectedSchoolId.value

    isApplying.value = true
    errorMessage.value = ''
    successMessage.value = ''

    try {
        const response = await axios.post(apply.url(), {
            token: currentPreview.token,
            confirmed: true,
        })
        if (previewData.value?.token === currentPreview.token) {
            previewData.value = null
            confirmed.value = false
        }
        if (schoolId === selectedSchoolId.value) {
            const message = response?.data?.message
            successMessage.value = typeof message === 'string' && message.trim() !== ''
                ? message
                : 'Die Synchronisation wurde erfolgreich abgeschlossen.'
            emit('applied')
        }
    } catch (error) {
        if (previewData.value?.token === currentPreview.token) {
            previewData.value = null
            confirmed.value = false
        }
        if (schoolId === selectedSchoolId.value) {
            showFailure(error, 'Die Übernahme ist fehlgeschlagen. Die Vorschau wurde verworfen; bitte erneut prüfen.')
        }
    } finally {
        isApplying.value = false
    }
}
</script>
