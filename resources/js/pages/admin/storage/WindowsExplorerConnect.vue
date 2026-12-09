<template>
    <v-btn class="text-none" variant="tonal" prepend-icon="mdi-folder-account-outline" min-height="44"
        href="schooltool-explorer:open" @click="showSetup = true">Mit Windows-Explorer verbinden</v-btn>

    <v-dialog v-model="showSetup" max-width="540" aria-labelledby="windows-explorer-title">
        <v-card>
            <v-card-title id="windows-explorer-title" class="text-wrap">Schooltool im Windows-Explorer</v-card-title>
            <v-card-text>
                <p>Melde dich bei der Einrichtung mit deinem Schooltool-Konto an. Danach erscheint „Schooltool“
                    in der Seitenleiste des Windows-Explorers. Verbunden wird nur „Meine Daten“.</p>
                <p class="mt-3">Falls sich kein Explorer-Fenster öffnet, prüfe die Einrichtung des Windows-Clients.
                    Bei einer Sperre durch Geräterichtlinien kann deine Schul-IT einen signierten und für das
                    Gerät freigegebenen Client bereitstellen.</p>
            </v-card-text>
            <v-card-actions class="flex-wrap">
                <v-btn class="text-none" min-height="44" :href="setup.url()" target="_blank" rel="noopener">
                    Einrichtung und Zugriffe
                </v-btn>
                <v-spacer />
                <v-btn class="text-none" min-height="44" @click="showSetup = false">Schließen</v-btn>
            </v-card-actions>
        </v-card>
    </v-dialog>
</template>

<script setup>
import { ref } from 'vue'
import { setup } from '@/actions/App/Http/Controllers/WindowsExplorerController'

const showSetup = ref(false)
</script>
