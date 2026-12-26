<template>
    <section class="grading-overall" aria-labelledby="grading-overall-title">
        <div class="grading-overall-header">
            <div class="grading-overall-copy">
                <h4 id="grading-overall-title">Gesamtnote</h4>
                <p v-if="message">{{ message }}</p>
            </div>
            <v-btn v-if="actionLabel" variant="tonal" color="primary" min-height="36" :disabled="disabled"
                @click="$emit('edit-weights')">
                {{ actionLabel }}
            </v-btn>
        </div>
        <ul v-if="contributors.length" class="grading-overall-contributors">
            <li v-for="contributor in contributors" :key="contributor.key">
                <v-btn
                    class="grading-overall-contributor"
                    type="button"
                    variant="flat"
                    size="large"
                    min-height="44"
                    aria-haspopup="dialog"
                    :disabled="disabled || contributor.disabled"
                    @click="$emit('open-contributor', contributor.key)">
                    <span>{{ contributor.name }}</span>
                    <span v-if="contributor.weightLabel" class="grading-overall-weight">{{ contributor.weightLabel }}</span>
                </v-btn>
                <p v-if="contributor.entryNames?.length" class="grading-overall-contributor-entries">
                    {{ contributor.entryNames.join(' · ') }}
                </p>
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
    emits: ['edit-weights', 'open-contributor'],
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
    gap: 8px;
    margin: 12px 0 0;
    padding: 0;
    list-style: none;
    font-size: 1rem;
}

.grading-overall-contributors > li {
    min-width: 0;
}

.grading-overall-contributor-entries {
    margin: 4px 0 0;
    color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
    font-size: 0.8125rem;
    line-height: 1.4;
}

.grading-overall-contributors .grading-overall-contributor {
    width: auto;
    min-width: 7rem;
    max-width: 100%;
    height: auto;
    min-height: 44px;
    padding: 8px 20px;
    border: 1px solid rgba(var(--v-border-color), 0.24);
    border-radius: 0;
    background: rgb(var(--v-theme-surface));
    box-shadow: none;
    font-size: 1rem;
    line-height: 1.4;
    letter-spacing: normal;
    text-align: left;
    text-indent: 0;
    text-transform: none;
    white-space: normal;
    overflow-wrap: anywhere;
}

.grading-overall-contributors .grading-overall-contributor:hover,
.grading-overall-contributors .grading-overall-contributor:focus {
    box-shadow: none;
}

.grading-overall-contributors .grading-overall-contributor :deep(.v-btn__content) {
    flex-wrap: wrap;
    justify-content: flex-start;
    align-items: baseline;
    max-width: 100%;
    text-align: left;
    white-space: normal;
    overflow-wrap: anywhere;
    row-gap: 2px;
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
