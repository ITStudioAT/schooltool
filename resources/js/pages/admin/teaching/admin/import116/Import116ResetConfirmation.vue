<template>
    <v-dialog :model-value="Boolean(plan) && !confirming" max-width="560" persistent>
        <v-card rounded="xl">
            <v-card-title>Importe zurücksetzen</v-card-title>
            <v-card-text>
                <ul v-if="plan" class="ps-4">
                    <li v-for="run in plan.runs" :key="run.id">
                        Import #{{ run.id }}<template v-if="run.source_name"> · {{ run.source_name }}</template>
                    </li>
                </ul>
            </v-card-text>
            <v-card-actions>
                <v-spacer />
                <v-btn variant="text" @click="$emit('update:plan', null)">Abbrechen</v-btn>
                <v-btn color="error" variant="flat" @click="confirming = true">Zurücksetzen</v-btn>
            </v-card-actions>
        </v-card>
    </v-dialog>
    <ProfileSecurityConfirmation v-if="plan" v-model="confirming" purpose="import116-reset"
        :context="{ preview: plan.preview }" title="Zurücksetzen bestätigen" @confirmed="$emit('confirmed', plan)" />
</template>

<script setup>
import { ref } from 'vue'
import ProfileSecurityConfirmation from '@/pages/admin/profile/components/ProfileSecurityConfirmation.vue'

defineProps({ plan: { type: Object, default: null } })
defineEmits(['update:plan', 'confirmed'])

const confirming = ref(false)
</script>
