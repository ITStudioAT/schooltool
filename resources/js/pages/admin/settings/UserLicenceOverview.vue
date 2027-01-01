<template>
    <v-sheet tag="section" rounded="xl" border class="user-licence-card" aria-labelledby="user-licence-heading">
        <header class="user-licence-header">
            <span class="user-licence-symbol" aria-hidden="true">
                <v-icon icon="mdi-account-key-outline" size="24" />
            </span>
            <h2 id="user-licence-heading">User-Lizenzen</h2>
            <v-btn
                class="user-licence-action text-none"
                color="primary"
                :variant="showAssignment ? 'text' : 'flat'"
                :prepend-icon="showAssignment ? 'mdi-arrow-left' : 'mdi-plus'"
                :aria-expanded="showAssignment"
                min-height="44"
                @click="toggleAssignment">
                {{ showAssignment ? 'Zurück zur Übersicht' : 'User-Lizenz zuordnen' }}
            </v-btn>
        </header>

        <UserLicenceManagement v-if="showAssignment" embedded />
        <p v-else-if="loading" class="user-licence-message" role="status">Benutzer werden geladen …</p>
        <div v-else-if="failedPage !== null" class="user-licence-message">
            <p role="alert">Benutzer konnten nicht geladen werden.</p>
            <v-btn class="text-none mt-2" variant="outlined" min-height="44" @click="loadPage(failedPage)">
                Erneut versuchen
            </v-btn>
        </div>
        <p v-else-if="!users.length" class="user-licence-message" role="status">
            {{ meta?.total ? 'Auf dieser Seite sind keine Benutzer mehr.' : 'Keine Benutzer mit zugeordneter User-Lizenz.' }}
        </p>
        <table v-else class="user-licence-table" aria-label="Benutzer mit zugeordneter User-Lizenz">
            <thead>
                <tr>
                    <th scope="col">Benutzer</th>
                    <th scope="col">Schule</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="user in users" :key="user.id">
                    <th scope="row">{{ user.name || `Konto #${user.id}` }}</th>
                    <td>{{ user.school_name || '–' }}</td>
                </tr>
            </tbody>
        </table>

        <footer v-if="!showAssignment && meta?.total" class="user-licence-footer">
            <p v-if="!loading && failedPage === null && users.length" role="status">
                {{ meta.from }}–{{ meta.to }} von {{ meta.total }} Benutzern
            </p>
            <v-pagination
                v-if="meta.last_page > 1"
                :model-value="meta.current_page"
                :length="meta.last_page"
                :total-visible="3"
                :disabled="loading"
                density="comfortable"
                aria-label="Seiten der Benutzerliste"
                @update:model-value="loadPage" />
        </footer>
    </v-sheet>
</template>

<script setup>
import axios from 'axios'
import { defineAsyncComponent, onMounted, ref } from 'vue'
import { assignedUsers } from '@/actions/App/Http/Controllers/Admin/UserLicenceController'

const UserLicenceManagement = defineAsyncComponent(() => import('./UserLicenceManagement.vue'))
const showAssignment = ref(false)
const users = ref([])
const meta = ref(null)
const loading = ref(false)
const failedPage = ref(null)
let latestRequest = 0

function toggleAssignment() {
    showAssignment.value = !showAssignment.value
    if (!showAssignment.value) loadPage(1)
}

async function loadPage(page) {
    const request = ++latestRequest
    loading.value = true
    failedPage.value = null

    try {
        const { data } = await axios.get(assignedUsers.url({ query: { page } }))
        if (request !== latestRequest) return

        users.value = data.data
        meta.value = data.meta
    } catch {
        if (request === latestRequest) failedPage.value = page
    } finally {
        if (request === latestRequest) loading.value = false
    }
}

onMounted(() => loadPage(1))
</script>

<style scoped>
.user-licence-card {
    --licence-inset: clamp(16px, 2.4vw, 26px);
    --licence-line: var(--v4-line, var(--admin-page-border));
    overflow: hidden;
    border-color: var(--licence-line);
    background: var(--v4-card, var(--admin-page-surface));
    color: var(--v4-ink, var(--admin-page-text));
}

.user-licence-header {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 12px;
    padding: var(--licence-inset);
}

.user-licence-action {
    margin-inline-start: auto;
}

.user-licence-header h2 {
    margin: 0;
    font-size: 1.375rem;
    font-weight: 720;
    line-height: 1.2;
}

.user-licence-symbol {
    display: grid;
    flex: 0 0 46px;
    aspect-ratio: 1;
    place-items: center;
    border-radius: 12px;
    background: var(--v4-school-tint, #e6f3eb);
    color: var(--v4-school-ink, #1d5c44);
}

.user-licence-message,
.user-licence-footer {
    border-top: 1px solid var(--licence-line);
    padding: 12px var(--licence-inset);
}

.user-licence-table {
    width: 100%;
    border-collapse: collapse;
    table-layout: fixed;
    text-align: start;
    overflow-wrap: anywhere;
}

.user-licence-table th,
.user-licence-table td {
    border-top: 1px solid var(--licence-line);
    padding: 10px var(--licence-inset);
    text-align: start;
}

.user-licence-table thead {
    background: var(--v4-canvas, var(--admin-page-background));
}

.user-licence-footer {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    font-variant-numeric: tabular-nums;
}
</style>
