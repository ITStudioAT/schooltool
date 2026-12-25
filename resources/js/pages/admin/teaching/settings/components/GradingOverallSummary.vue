<template>
    <section class="grading-overall" aria-labelledby="grading-overall-title">
        <div class="grading-overall-header">
            <div class="grading-overall-copy">
                <h4 id="grading-overall-title">Gesamtnote</h4>
                <p>{{ message }}</p>
            </div>
            <v-btn v-if="actionLabel" variant="tonal" color="primary" min-height="36" :disabled="disabled"
                @click="$emit('edit-weights')">
                {{ actionLabel }}
            </v-btn>
        </div>
        <ul v-if="contributors.length" class="grading-overall-contributors">
            <li v-for="contributor in contributors" :key="contributor.key">
                <span>{{ contributor.name }}</span>
                <span v-if="contributor.weightLabel" class="grading-overall-weight">{{ contributor.weightLabel }}</span>
            </li>
        </ul>
    </section>
</template>

<script>
export default {
    name: 'GradingOverallSummary',
    props: {
        message: { type: String, required: true },
        contributors: { type: Array, default: () => [] },
        actionLabel: { type: String, default: '' },
        disabled: { type: Boolean, default: false },
    },
    emits: ['edit-weights'],
}
</script>

<style scoped>
.grading-overall {
    margin-bottom: 14px;
    padding: 14px 16px;
    border: 1px solid rgba(var(--v-border-color), 0.2);
    border-radius: 12px;
    background: rgba(var(--v-theme-primary), 0.06);
    overflow-wrap: anywhere;
}

.grading-overall-header {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    gap: 8px 16px;
    align-items: flex-start;
}

.grading-overall-copy {
    flex: 1 1 13rem;
    min-width: 0;
}

.grading-overall-copy h4 {
    margin: 0 0 4px;
    font-size: 1rem;
    line-height: 1.4;
}

.grading-overall-copy p {
    margin: 0;
    font-size: 0.875rem;
    color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
}

.grading-overall-header :deep(.v-btn) {
    height: auto;
    max-width: 100%;
    white-space: normal;
}

.grading-overall-contributors {
    display: grid;
    gap: 5px;
    margin: 10px 0 0;
    padding-inline-start: 1.15rem;
    font-size: 0.875rem;
}

.grading-overall-weight {
    margin-inline-start: 8px;
    color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
}

@media (max-width: 600px) {
    .grading-overall {
        padding-inline: 12px;
    }
}
</style>
