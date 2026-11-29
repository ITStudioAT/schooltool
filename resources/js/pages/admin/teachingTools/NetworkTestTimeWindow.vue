<template>
    <section v-if="window.duration_minutes != null">
        <h3 class="text-subtitle-2 font-weight-bold">{{ heading }}</h3>
        <dl class="d-flex flex-wrap ga-4 text-body-2">
            <div>
                <dt class="text-medium-emphasis">Start</dt>
                <dd>{{ window.starts_at ? formatViennaDateTime(window.starts_at) : 'Ausstehend' }}</dd>
            </div>
            <div>
                <dt class="text-medium-emphasis">Ende</dt>
                <dd>{{ window.ends_at ? formatViennaDateTime(window.ends_at) : window.starts_at ? 'Offen' : 'Ausstehend' }}</dd>
            </div>
            <div>
                <dt class="text-medium-emphasis">Dauer</dt>
                <dd>{{ window.duration_minutes }} {{ window.duration_minutes === 1 ? 'Minute' : 'Minuten' }}</dd>
            </div>
        </dl>
    </section>
</template>

<script setup>
import { formatViennaDateTime } from '@/helpers/date'

defineProps({
    window: { type: Object, required: true },
    heading: { type: String, required: true },
})
</script>
