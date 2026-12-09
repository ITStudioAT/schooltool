<template>
    <v-btn
        v-if="work?.id && work.is_group_work"
        :href="disabled ? undefined : groupsPdf.url(work.id)"
        :disabled="disabled"
        prepend-icon="mdi-file-pdf-box"
        variant="tonal"
        min-height="44"
        title="Gespeicherte Arbeitsdaten und Gruppen herunterladen">
        Gruppenübersicht als PDF
    </v-btn>
</template>

<script setup>
import { groupsPdf } from '@/actions/App/Http/Controllers/Admin/Teaching/CourseWorkController'

defineProps({
    work: Object,
    disabled: Boolean,
})
</script>
