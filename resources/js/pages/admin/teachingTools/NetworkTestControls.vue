<template>
    <div class="d-flex flex-wrap ga-2">
        <v-btn v-if="test.status === 'waiting'" type="button" height="44" color="primary" variant="tonal"
            class="text-none" :disabled="controlsDisabled || Boolean(saving)" @click="confirmation = 'start'">Test starten</v-btn>
        <template v-if="active">
            <v-btn v-if="test.status === 'running'" type="button" height="44" variant="tonal" class="text-none"
                :disabled="controlsDisabled || Boolean(saving)" :loading="saving === 'pause'" @click="change('pause')">Test pausieren</v-btn>
            <v-btn v-else type="button" height="44" color="primary" variant="tonal" class="text-none"
                :disabled="controlsDisabled || Boolean(saving)" :loading="saving === 'resume'" @click="change('resume')">Test fortsetzen</v-btn>
            <v-btn type="button" height="44" color="error" variant="text" class="text-none"
                :disabled="controlsDisabled || Boolean(saving)" @click="confirmation = 'stop'">Test beenden</v-btn>
        </template>
        <v-dialog :model-value="Boolean(confirmation)" max-width="460" :persistent="Boolean(saving)"
            :aria-labelledby="titleId" @update:model-value="!$event && (confirmation = null)">
            <v-card v-if="confirmation">
                <v-card-title :id="titleId">{{ stopping ? 'Test endgültig beenden?' : 'Test starten?' }}</v-card-title>
                <v-card-text v-if="stopping">
                    „{{ test.title }}“ wird für alle geschlossen. Für offene Versuche wird der zuletzt gespeicherte Stand übernommen.
                </v-card-text>
                <v-card-text v-else>
                    Mit dem Start von „{{ test.title }}“ beginnt die Bearbeitungszeit von {{ test.duration_minutes }} Minuten für die Teilnehmenden.
                </v-card-text>
                <v-card-actions class="justify-end flex-wrap ga-2">
                    <v-btn type="button" height="44" class="text-none" :disabled="Boolean(saving)"
                        @click="confirmation = null">Abbrechen</v-btn>
                    <v-btn type="button" height="44" variant="flat" :color="stopping ? 'error' : 'primary'" class="text-none"
                    :disabled="controlsDisabled" :loading="Boolean(saving)" @click="change(confirmation)">{{ stopping ? 'Endgültig beenden' : 'Jetzt starten' }}</v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>
    </div>
</template>

<script setup>
import { computed, onUnmounted, ref, useId, watch } from 'vue'
import * as routes from '@/routes/admin/teaching-tools/network-tests'

const props = defineProps({ test: { type: Object, required: true }, disabled: Boolean })
const emit = defineEmits(['updated', 'error', 'busy'])
const titleId = useId()
const confirmation = ref(null)
const saving = ref(null)
const stopping = computed(() => confirmation.value === 'stop')
const active = computed(() => ['running', 'paused'].includes(props.test.status))
const controlsDisabled = computed(() => props.disabled || props.test.preparation_blocked === true)

watch(() => Boolean(confirmation.value || saving.value), busy => emit('busy', busy), { flush: 'sync' })
onUnmounted(() => { if (confirmation.value || saving.value) emit('busy', false) })

async function change(action) {
    if (saving.value || controlsDisabled.value) return
    saving.value = action
    emit('error', '')
    const id = props.test.id
    try {
        const url = routes[action].url(id)
        const { data } = action === 'pause' || action === 'resume'
            ? await window.axios.post(url, { clock_version: props.test.clock_version ?? 0 })
            : await window.axios.post(url)
        emit('updated', data)
    } catch (error) {
        emit('error', error.response?.data?.message || 'Die Teststeuerung konnte nicht bestätigt werden.')
        try {
            const { data } = await window.axios.get(routes.state.url(id))
            emit('updated', data)
        } catch {
            // The next automatic or manual refresh reads the current state.
        }
    } finally {
        confirmation.value = null
        saving.value = null
    }
}
</script>
