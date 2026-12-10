<template>
    <v-dialog :model-value="Boolean(details?.password)" persistent max-width="520">
        <v-card rounded="xl">
            <v-card-title>Neues Schuladmin-Konto</v-card-title>
            <v-card-text>
                <p class="mb-3">{{ details?.email }} muss die eigene E-Mail-Adresse bestätigen und bei der Anmeldung eine Authenticator-App einrichten.</p>
                <v-text-field :model-value="details?.password" label="Startkennwort" readonly hide-details autocomplete="off" />
                <p class="mt-3">Geben Sie das einmal angezeigte Kennwort über einen sicheren, separaten Kanal weiter. Das Konto kann es anschließend im Profil ändern.</p>
            </v-card-text>
            <v-card-actions>
                <v-spacer />
                <v-btn variant="flat" color="primary" @click="$emit('close')">Schließen</v-btn>
            </v-card-actions>
        </v-card>
    </v-dialog>
</template>

<script setup>
defineProps({ details: { type: Object, default: null } })
defineEmits(['close'])
</script>
