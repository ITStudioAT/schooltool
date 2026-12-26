<template>
    <div :class="depth === 0 ? 'grading-overview-blocks' : 'grading-overview-nested'">
        <template v-for="item in items" :key="item.key">
            <div v-if="item.type === 'group'" :class="depth === 0 ? 'grading-overview-card' : 'grading-overview-subgroup'">
                <header :class="depth === 0 ? 'grading-overview-group-header' : 'grading-overview-group-header grading-overview-group-header--nested'">
                    <div class="grading-overview-group-heading">
                        <h4 class="grading-overview-group-title">{{ item.name }}</h4>
                        <p class="grading-overview-kind">Gruppennote<slot name="group-lf-type" :group="item.group" /></p>
                        <slot name="group-calculation" :group="item.group" />
                    </div>
                    <div class="grading-overview-actions">
                        <slot name="group-actions" :group="item.group" />
                    </div>
                </header>
                <div v-if="item.childBlocks.length || item.directParts.length" :class="depth > 0 ? 'grading-overview-subgroup-body' : ''">
                    <GradingOverviewList
                        :blocks="item.childBlocks"
                        :parts="item.directParts"
                        :adjustment-states="adjustmentStates"
                        :depth="depth + 1">
                        <template #group-lf-type="slotProps">
                            <slot name="group-lf-type" v-bind="slotProps" />
                        </template>
                        <template #group-calculation="slotProps">
                            <slot name="group-calculation" v-bind="slotProps" />
                        </template>
                        <template #group-actions="slotProps">
                            <slot name="group-actions" v-bind="slotProps" />
                        </template>
                        <template #part-actions="slotProps">
                            <slot name="part-actions" v-bind="slotProps" />
                        </template>
                    </GradingOverviewList>
                </div>
                <p v-else class="grading-overview-note">Keine Leistungsarten zugeordnet.</p>
            </div>
            <div v-else class="grading-overview-part-row" :class="{ 'grading-overview-card': depth === 0, 'grading-overview-part-row--direct': isDirectPart(item.part) }">
                <div class="grading-overview-part-content">
                    <template v-if="isDirectPart(item.part)">
                        <h4 class="grading-overview-part-title">{{ directEntry(item.part).name }}</h4>
                        <p v-if="depth === 0" class="grading-overview-kind">Zählt direkt</p>
                        <p v-if="showsSignAdditionHint(item.part)" class="grading-overview-kind">+ und - werden addiert</p>
                    </template>
                    <template v-else>
                        <h4 class="grading-overview-part-title">{{ item.part.name }}</h4>
                        <p v-if="adjustmentText(item.part)" class="grading-overview-adjustment">{{ adjustmentText(item.part) }}</p>
                        <p v-else class="grading-overview-kind">Gruppennote</p>
                        <p v-if="showsSignAdditionHint(item.part)" class="grading-overview-kind">+ und - werden addiert</p>
                        <ul v-if="item.part.entries?.length" class="grading-overview-entries">
                            <li v-for="entry in item.part.entries" :key="entry.id">{{ entry.name }}</li>
                        </ul>
                        <p v-else class="grading-overview-note">Keine Leistungsarten zugeordnet.</p>
                    </template>
                </div>
                <div v-if="depth === 0 || !isDirectPart(item.part)" class="grading-overview-actions">
                    <slot name="part-actions" :part="item.part" />
                </div>
            </div>
        </template>
    </div>
</template>

<script>
export default {
    name: 'GradingOverviewList',
    props: {
        blocks: { type: Array, default: () => [] },
        parts: { type: Array, default: () => [] },
        adjustmentStates: { type: Object, default: () => ({}) },
        depth: { type: Number, default: 0 },
    },
    computed: {
        items() {
            const blockItems = this.blocks.flatMap((block) => {
                if (block.group) {
                    return [{
                        type: 'group',
                        key: `group-${block.id}`,
                        name: block.group.name,
                        group: block.group,
                        childBlocks: block.children || [],
                        directParts: block.parts || [],
                    }]
                }
                return (block.parts || []).map((part) => ({
                    type: 'part',
                    key: `part-${part.gradingPartId ?? part.id}`,
                    part,
                }))
            })
            const partItems = this.parts.map((part) => ({
                type: 'part',
                key: `part-${part.gradingPartId ?? part.id}`,
                part,
            }))
            return [...blockItems, ...partItems]
        },
    },
    methods: {
        directEntry(part) {
            if (part?.is_direct_grading !== true || !Array.isArray(part.entries) || part.entries.length !== 1) return null
            return part.entries[0]
        },
        isDirectPart(part) {
            return Boolean(this.directEntry(part))
        },
        isPlusMinusEntry(entry) {
            if (!entry) return false
            if (entry.properties_mode === 'plus_minus') return true
            if (entry.properties_mode !== 'fixed' || !Array.isArray(entry.fixed_properties) || !entry.fixed_properties.length) return false
            const values = entry.fixed_properties.map((value) => typeof value === 'string' ? value.trim() : '')
            const isSignValue = (value) => value === '0' || /^(?:[+\-−]+|~)$/u.test(value)
            return values.every(isSignValue) && values.some((value) => value.includes('+')) && values.some((value) => /[-−]/u.test(value))
        },
        showsSignAdditionHint(part) {
            if (this.depth !== 0 || !part || !Array.isArray(part.entries) || !part.entries.length) return false
            if (!part.entries.every((entry) => this.isPlusMinusEntry(entry))) return false
            return this.isDirectPart(part) || !this.adjustmentText(part)
        },
        adjustmentText(part) {
            if (!part || !['sign_adjust', 'sign_points'].includes(part.points_assessment_mode)) return ''
            const state = this.adjustmentStates?.[part.gradingPartId ?? part.id]
            const target = typeof state?.target === 'string' ? state.target.trim() : ''
            return target && !state?.message
                ? `Passt „${target}“ an.`
                : 'Anpassung: Einrichtung prüfen.'
        },
    },
}
</script>

<style scoped>
.grading-overview-blocks,
.grading-overview-nested {
    min-width: 0;
    max-width: 100%;
    overflow-wrap: anywhere;
}

.grading-overview-blocks {
    margin: 4px 0 0;
}

.grading-overview-card {
    min-width: 0;
    margin: 0 0 12px;
    border: 1px solid rgba(var(--v-border-color), 0.24);
    border-radius: 12px;
    background: rgb(var(--v-theme-surface));
}

.grading-overview-group-header {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 8px 18px;
    min-width: 0;
    padding: 12px 16px;
    border-radius: 11px 11px 0 0;
    background: rgba(var(--v-theme-on-surface), 0.05);
}

.grading-overview-group-header--nested {
    padding: 10px 16px 6px;
    border-radius: 0;
    background: transparent;
}

.grading-overview-group-title {
    margin: 0;
    font-size: 1rem;
    font-weight: 700;
    line-height: 1.3;
}

.grading-overview-group-header--nested .grading-overview-group-title {
    font-size: 0.9375rem;
}

.grading-overview-subgroup-body {
    margin-inline-start: 16px;
    padding-inline-start: 12px;
    border-inline-start: 1px solid rgba(var(--v-border-color), 0.3);
}

.grading-overview-nested > * + * {
    border-top: 1px solid rgba(var(--v-border-color), 0.16);
}

.grading-overview-part-row {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 8px 18px;
    min-width: 0;
    padding: 12px 16px;
}

.grading-overview-part-content {
    flex: 1 1 240px;
    min-width: 0;
}

.grading-overview-part-title {
    margin: 0;
    font-size: 0.9375rem;
    font-weight: 700;
    line-height: 1.35;
}

.grading-overview-actions {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 2px 4px;
    max-width: 100%;
}

.grading-overview-entries {
    margin: 4px 0 0;
    padding-inline-start: 20px;
    list-style: disc;
}

.grading-overview-entries > li + li {
    margin-top: 2px;
}

.grading-overview-group-heading {
    flex: 1 1 240px;
    min-width: 0;
}

.grading-overview-kind {
    margin: 2px 0 0;
    font-size: 0.8125rem;
    line-height: 1.4;
    color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
}

.grading-overview-adjustment,
.grading-overview-note {
    margin: 4px 0 0;
    font-size: 0.875rem;
    line-height: 1.45;
    color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
}

.grading-overview-card > .grading-overview-note,
.grading-overview-subgroup > .grading-overview-note {
    margin: 0;
    padding: 12px 16px;
}

@media (max-width: 600px) {
    .grading-overview-group-header,
    .grading-overview-group-header--nested,
    .grading-overview-part-row {
        padding-inline: 12px;
    }

    .grading-overview-subgroup-body {
        margin-inline-start: 10px;
        padding-inline-start: 8px;
    }

    .grading-overview-part-content {
        flex-basis: 100%;
    }

    .grading-overview-entries {
        padding-inline-start: 16px;
    }
}
</style>
