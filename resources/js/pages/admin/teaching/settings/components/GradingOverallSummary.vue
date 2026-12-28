<template>
    <section class="grading-overall" aria-labelledby="grading-overall-title">
        <div class="grading-overall-header">
            <div class="grading-overall-copy">
                <h4 id="grading-overall-title">Gesamtnote</h4>
                <p v-if="message">{{ message }}</p>
            </div>
            <div v-if="actionLabel" class="grading-overall-actions">
                <v-btn v-if="actionLabel" variant="tonal" color="primary" min-height="36" :disabled="disabled"
                    @click="$emit('edit-weights')">
                    {{ actionLabel }}
                </v-btn>
            </div>
        </div>
        <ul v-if="contributors.length" class="grading-overall-contributors" role="list">
            <li v-for="contributor in orderedContributors" :key="contributor.key">
                <div
                    class="grading-overall-contributor-row"
                    :class="{
                        'grading-overall-weighted-row': contributor.roleWeightLabel && !contributor.isCourseExam,
                        'grading-overall-group-row': contributor.isPartialNoteGroup,
                        'grading-overall-exam-row': contributor.isCourseExam,
                    }">
                    <v-btn
                        class="grading-overall-contributor"
                        type="button"
                        variant="flat"
                        prepend-icon="mdi-pencil"
                        min-height="44"
                        aria-haspopup="dialog"
                        :disabled="disabled || contributor.disabled || partialNoteWeightEditingActive || partialNoteWeightSaving"
                        @click="$emit('open-contributor', contributor.key)">
                        <span v-if="contributor.roleLabel" class="grading-overall-contributor-copy">
                            <span class="grading-overall-contributor-name">{{ contributor.name }}</span>
                            <span class="grading-overall-contributor-role">{{ contributor.roleLabel }}</span>
                            <span v-if="contributor.entryNames?.length" class="grading-overall-contributor-entries">
                                {{ contributor.entryNames.join(' · ') }}
                            </span>
                        </span>
                        <template v-else>
                            <span class="grading-overall-contributor-name">{{ contributor.name }}</span>
                            <span v-if="contributor.weightLabel" class="grading-overall-weight">{{ contributor.weightLabel }}</span>
                        </template>
                    </v-btn>
                    <template v-if="contributor.roleWeightLabel && !contributor.isCourseExam">
                        <span class="grading-overall-weight-connector" aria-hidden="true"></span>
                        <div
                            v-if="isPartialNoteWeightEditing(contributor)"
                            class="grading-overall-weight-editor"
                            @keydown.esc.stop.prevent="cancelPartialNoteWeightEdit(contributor.key)">
                            <input
                                ref="partialNoteWeightInput"
                                class="grading-overall-weight-input"
                                type="text"
                                size="6"
                                inputmode="decimal"
                                autocomplete="off"
                                :value="partialNoteWeightDraft"
                                :aria-label="`Gewicht ${contributor.name}`"
                                :aria-invalid="partialNoteWeightEditorMessage ? 'true' : 'false'"
                                :aria-describedby="partialNoteWeightEditorMessage ? `partial-note-weight-error-${contributor.key}` : undefined"
                                :disabled="partialNoteWeightSaving"
                                @input="$emit('update:partial-note-weight-draft', $event.target.value)"
                                @keydown.enter.prevent.stop="savePartialNoteWeight(contributor)" />
                            <v-btn
                                class="grading-overall-weight-save"
                                type="button"
                                icon="mdi-check"
                                variant="flat"
                                color="primary"
                                width="44"
                                height="44"
                                min-height="44"
                                min-width="44"
                                aria-label="Gewicht speichern"
                                title="Speichern"
                                :disabled="partialNoteWeightSaving || Boolean(partialNoteWeightValidationError)"
                                @click="savePartialNoteWeight(contributor)" />
                            <v-btn
                                class="grading-overall-weight-cancel"
                                type="button"
                                icon="mdi-close"
                                variant="text"
                                color="primary"
                                width="44"
                                height="44"
                                min-height="44"
                                min-width="44"
                                aria-label="Abbrechen"
                                title="Abbrechen"
                                :disabled="partialNoteWeightSaving"
                                @click="cancelPartialNoteWeightEdit(contributor.key)" />
                        </div>
                        <v-btn
                            v-else
                            class="grading-overall-weight-button"
                            type="button"
                            variant="tonal"
                            color="var(--grading-overall-weight-color)"
                            min-height="44"
                            min-width="44"
                            :data-weight-key="contributor.key"
                            :aria-label="`${contributor.roleWeightLabel} für ${contributor.name} bearbeiten`"
                            :title="`${contributor.roleWeightLabel} für ${contributor.name} bearbeiten`"
                            :disabled="disabled || contributor.disabled || partialNoteWeightEditingActive || partialNoteWeightSaving"
                            @click="startPartialNoteWeightEdit(contributor)">
                            {{ contributor.roleWeightLabel }}
                        </v-btn>
                    </template>
                </div>
                <p v-if="isPartialNoteWeightEditing(contributor) && partialNoteWeightEditorMessage"
                    :id="`partial-note-weight-error-${contributor.key}`"
                    class="grading-overall-weight-error"
                    role="alert">{{ partialNoteWeightEditorMessage }}</p>
                <p v-if="contributor.targetHint" class="grading-overall-contributor-hint">
                    {{ contributor.targetHint }}
                </p>
                <ul
                    v-if="contributor.children?.length"
                    class="grading-overall-subcontributors"
                    :class="{ 'grading-overall-group-members': contributor.isPartialNoteGroup }"
                    role="list">
                    <li v-for="child in contributor.children" :key="child.key" class="grading-overall-subitem">
                        <v-icon
                            icon="mdi-arrow-up-left"
                            class="grading-overall-subitem-arrow"
                            size="16"
                            aria-hidden="true" />
                        <div class="grading-overall-subitem-content">
                            <div class="grading-overall-contributor-row" :class="{ 'grading-overall-weighted-row': child.roleWeightLabel }">
                                <v-btn
                                    class="grading-overall-contributor"
                                    type="button"
                                    variant="flat"
                                    prepend-icon="mdi-pencil"
                                    min-height="44"
                                    aria-haspopup="dialog"
                                    :disabled="disabled || child.disabled || partialNoteWeightEditingActive || partialNoteWeightSaving"
                                    @click="$emit('open-contributor', child.key)">
                                    <span class="grading-overall-contributor-copy">
                                        <span class="grading-overall-contributor-name">{{ child.name }}</span>
                                        <span v-if="child.roleLabel || child.adjustmentLabel" class="grading-overall-contributor-role">{{ child.roleLabel }}<span v-if="child.adjustmentLabel" class="grading-overall-contributor-adjustment"> · {{ child.adjustmentLabel }}</span></span>
                                        <span v-if="child.entryNames?.length" class="grading-overall-contributor-entries">
                                            {{ child.entryNames.join(' · ') }}
                                        </span>
                                    </span>
                                </v-btn>
                                <template v-if="child.roleWeightLabel">
                                    <span class="grading-overall-weight-connector" aria-hidden="true"></span>
                                    <div
                                        v-if="isPartialNoteWeightEditing(child)"
                                        class="grading-overall-weight-editor"
                                        @keydown.esc.stop.prevent="cancelPartialNoteWeightEdit(child.key)">
                                        <input
                                            ref="partialNoteWeightInput"
                                            class="grading-overall-weight-input"
                                            type="text"
                                            size="6"
                                            inputmode="decimal"
                                            autocomplete="off"
                                            :value="partialNoteWeightDraft"
                                            :aria-label="`Gewicht ${child.name}`"
                                            :aria-invalid="partialNoteWeightEditorMessage ? 'true' : 'false'"
                                            :aria-describedby="partialNoteWeightEditorMessage ? `partial-note-weight-error-${child.key}` : undefined"
                                            :disabled="partialNoteWeightSaving"
                                            @input="$emit('update:partial-note-weight-draft', $event.target.value)"
                                            @keydown.enter.prevent.stop="savePartialNoteWeight(child)" />
                                        <v-btn
                                            class="grading-overall-weight-save"
                                            type="button"
                                            icon="mdi-check"
                                            variant="flat"
                                            color="primary"
                                            width="44"
                                            height="44"
                                            min-height="44"
                                            min-width="44"
                                            aria-label="Gewicht speichern"
                                            title="Speichern"
                                            :disabled="partialNoteWeightSaving || Boolean(partialNoteWeightValidationError)"
                                            @click="savePartialNoteWeight(child)" />
                                        <v-btn
                                            class="grading-overall-weight-cancel"
                                            type="button"
                                            icon="mdi-close"
                                            variant="text"
                                            color="primary"
                                            width="44"
                                            height="44"
                                            min-height="44"
                                            min-width="44"
                                            aria-label="Abbrechen"
                                            title="Abbrechen"
                                            :disabled="partialNoteWeightSaving"
                                            @click="cancelPartialNoteWeightEdit(child.key)" />
                                    </div>
                                    <v-btn
                                        v-else
                                        class="grading-overall-weight-button"
                                        type="button"
                                        variant="tonal"
                                        color="var(--grading-overall-weight-color)"
                                        min-height="44"
                                        min-width="44"
                                        :data-weight-key="child.key"
                                        :aria-label="`${child.roleWeightLabel} für ${child.name} bearbeiten`"
                                        :title="`${child.roleWeightLabel} für ${child.name} bearbeiten`"
                                        :disabled="disabled || child.disabled || partialNoteWeightEditingActive || partialNoteWeightSaving"
                                        @click="startPartialNoteWeightEdit(child)">
                                        {{ child.roleWeightLabel }}
                                    </v-btn>
                                </template>
                            </div>
                            <p v-if="isPartialNoteWeightEditing(child) && partialNoteWeightEditorMessage"
                                :id="`partial-note-weight-error-${child.key}`"
                                class="grading-overall-weight-error"
                                role="alert">{{ partialNoteWeightEditorMessage }}</p>
                            <ul v-if="child.children?.length" class="grading-overall-subcontributors" role="list">
                                <li v-for="subchild in child.children" :key="subchild.key" class="grading-overall-subitem">
                                    <v-icon
                                        icon="mdi-arrow-up-left"
                                        class="grading-overall-subitem-arrow"
                                        size="16"
                                        aria-hidden="true" />
                                    <div class="grading-overall-subitem-content">
                                        <v-btn
                                            class="grading-overall-contributor"
                                            type="button"
                                            variant="flat"
                                            prepend-icon="mdi-pencil"
                                            min-height="44"
                                            aria-haspopup="dialog"
                                            :disabled="disabled || subchild.disabled || partialNoteWeightEditingActive || partialNoteWeightSaving"
                                            @click="$emit('open-contributor', subchild.key)">
                                            <span class="grading-overall-contributor-copy">
                                                <span class="grading-overall-contributor-name">{{ subchild.name }}</span>
                                                <span v-if="subchild.roleLabel || subchild.adjustmentLabel" class="grading-overall-contributor-role">{{ subchild.roleLabel }}<span v-if="subchild.adjustmentLabel" class="grading-overall-contributor-adjustment"> · {{ subchild.adjustmentLabel }}</span></span>
                                                <span v-if="subchild.entryNames?.length" class="grading-overall-contributor-entries">
                                                    {{ subchild.entryNames.join(' · ') }}
                                                </span>
                                            </span>
                                        </v-btn>
                                    </div>
                                </li>
                            </ul>
                        </div>
                    </li>
                </ul>
            </li>
        </ul>
        <div v-if="groupActionLabel" class="grading-overall-group-actions">
            <v-btn
                type="button"
                variant="tonal"
                color="primary"
                min-height="36"
                class="grading-overall-group-action"
                :disabled="disabled || partialNoteWeightEditingActive || partialNoteWeightSaving"
                @click="$emit('group-partial-notes')">
                {{ groupActionLabel }}
            </v-btn>
        </div>
    </section>
</template>

<script>
const partialNoteWeightValidationMessage = 'Gib ein Gewicht über 0 bis 1000 mit höchstens vier Nachkommastellen ein.'

function partialNoteWeightInputError(value) {
    const rawValue = String(value ?? '').trim()
    if (!/^\d+(?:[.,]\d{1,4})?$/.test(rawValue)) return partialNoteWeightValidationMessage
    const weight = Number(rawValue.replace(',', '.'))
    return Number.isFinite(weight) && weight > 0 && weight <= 1000 ? '' : partialNoteWeightValidationMessage
}

export default {
    name: 'GradingOverallSummary',
    props: {
        message: { type: String, required: true },
        contributors: { type: Array, default: () => [] },
        actionLabel: { type: String, default: '' },
        groupActionLabel: { type: String, default: '' },
        disabled: { type: Boolean, default: false },
        editingPartialNoteWeightKey: { type: String, default: null },
        partialNoteWeightDraft: { type: String, default: '' },
        partialNoteWeightError: { type: String, default: '' },
        partialNoteWeightSaving: { type: Boolean, default: false },
    },
    emits: [
        'edit-weights',
        'group-partial-notes',
        'open-contributor',
        'start-partial-note-weight',
        'update:partial-note-weight-draft',
        'save-partial-note-weight',
        'cancel-partial-note-weight',
    ],
    computed: {
        orderedContributors() {
            return [
                ...this.contributors.filter((contributor) => contributor.roleWeightLabel),
                ...this.contributors.filter((contributor) => !contributor.roleWeightLabel),
            ]
        },
        partialNoteWeightEditingActive() {
            return this.editingPartialNoteWeightKey !== null
        },
        partialNoteWeightValidationError() {
            if (!this.partialNoteWeightEditingActive) return ''
            return partialNoteWeightInputError(this.partialNoteWeightDraft)
        },
        partialNoteWeightEditorMessage() {
            return this.partialNoteWeightValidationError || this.partialNoteWeightError
        },
    },
    watch: {
        editingPartialNoteWeightKey(key, previousKey) {
            if (key && key !== previousKey) this.focusPartialNoteWeightInput()
        },
    },
    methods: {
        isPartialNoteWeightEditing(contributor) {
            return this.editingPartialNoteWeightKey !== null && contributor.key === this.editingPartialNoteWeightKey
        },
        startPartialNoteWeightEdit(contributor) {
            if (this.disabled || contributor.disabled || this.partialNoteWeightEditingActive || this.partialNoteWeightSaving) return
            this.$emit('start-partial-note-weight', contributor.key)
        },
        savePartialNoteWeight(contributor) {
            if (this.partialNoteWeightSaving || partialNoteWeightInputError(this.partialNoteWeightDraft)) return
            this.$emit('save-partial-note-weight', contributor.key)
        },
        cancelPartialNoteWeightEdit(contributorKey) {
            if (this.partialNoteWeightSaving) return
            this.$emit('cancel-partial-note-weight')
            this.$nextTick(() => {
                this.focusPartialNoteWeightButton(contributorKey)
            })
        },
        focusPartialNoteWeightInput() {
            this.$nextTick(() => {
                const ref = this.$refs.partialNoteWeightInput
                const input = (Array.isArray(ref) ? ref[0] : ref) || this.$el?.querySelector?.('.grading-overall-weight-input')
                if (!input || typeof input.focus !== 'function') return
                input.focus()
                input.select?.()
            })
        },
        focusPartialNoteWeightButton(contributorKey) {
            if (!contributorKey || !this.$el?.querySelectorAll) return
            const buttons = Array.from(this.$el.querySelectorAll('.grading-overall-weight-button'))
            const target = buttons.find((button) => button.dataset.weightKey === contributorKey)
            target?.focus?.()
        },
    },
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

.grading-overall-actions {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: flex-end;
    gap: 8px;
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
    align-self: stretch;
    margin-top: 3px;
    padding: 6px 8px;
    border-block-start: 1px solid rgba(var(--v-border-color), 0.18);
    border-radius: 0 0 4px 4px;
    background: rgba(var(--v-theme-primary), 0.07);
    color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
    font-size: 0.8125rem;
    font-weight: 400;
    line-height: 1.4;
}

.grading-overall-contributor-copy:has(.grading-overall-contributor-entries) {
    width: 100%;
}

.grading-overall-contributor:has(.grading-overall-contributor-entries) :deep(.v-btn__prepend) {
    align-self: start;
}

.grading-overall-contributors .grading-overall-contributor {
    width: auto;
    min-width: 7rem;
    max-width: 100%;
    height: auto;
    min-height: 44px;
    padding: 8px 12px;
    border: 1px solid rgba(var(--v-border-color), 0.2);
    border-radius: 10px;
    font-size: 0.9rem;
    font-weight: 500;
    line-height: 1.4;
    letter-spacing: normal;
    text-align: left;
    text-indent: 0;
    text-transform: none;
    white-space: normal;
    overflow-wrap: anywhere;
}

.grading-overall-contributors .grading-overall-contributor:enabled {
    border-color: rgba(var(--v-theme-primary), 0.38);
    background: rgba(var(--v-theme-primary), 0.08);
}

.grading-overall-contributors .grading-overall-contributor:enabled :deep(.v-btn__prepend) {
    color: rgb(var(--v-theme-primary));
}

.grading-overall-contributors .grading-overall-contributor:focus-visible {
    outline: 2px solid rgb(var(--v-theme-primary));
    outline-offset: 2px;
}

.grading-overall-contributors .grading-overall-contributor :deep(.v-btn__content) {
    flex-wrap: wrap;
    justify-content: flex-start;
    align-items: baseline;
    max-width: 100%;
    text-align: left;
    white-space: normal;
    overflow-wrap: anywhere;
    gap: 2px 8px;
}

.grading-overall-contributor:enabled .grading-overall-weight {
    color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
}

.grading-overall-contributor-row {
    min-width: 0;
}

.grading-overall-weighted-row {
    --grading-overall-weight-color: rgb(var(--v-theme-primary));
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    column-gap: 0;
    row-gap: 6px;
}

.grading-overall-group-members > .grading-overall-subitem > .grading-overall-subitem-content > .grading-overall-weighted-row {
    --grading-overall-weight-color: color-mix(in srgb, rgb(var(--v-theme-success)) 65%, rgb(var(--v-theme-on-surface)));
    padding-inline-end: clamp(12px, 3vw, 24px);
}

.grading-overall-contributors .grading-overall-weighted-row > .grading-overall-contributor {
    flex: 1 1 8rem;
    width: auto;
    min-width: 0;
    max-width: 100%;
    border-radius: 6px;
}

.grading-overall-contributors .grading-overall-weighted-row > .grading-overall-contributor:enabled {
    background: rgb(var(--v-theme-surface));
}

.grading-overall-contributors .grading-overall-weighted-row > .grading-overall-contributor :deep(.v-btn__content) {
    flex-wrap: wrap;
    align-items: center;
    justify-content: flex-start;
    width: 100%;
    min-width: 0;
}

.grading-overall-weight-connector {
    flex: 0 1 24px;
    min-width: 12px;
    height: 1px;
    margin-inline: 6px;
    background: color-mix(in srgb, var(--grading-overall-weight-color) 45%, transparent);
    pointer-events: none;
}

.grading-overall-contributors .grading-overall-weight-button {
    flex: 0 0 auto;
    width: 7.5rem;
    max-width: 100%;
    height: auto;
    min-height: 44px;
    min-width: 44px;
    margin-inline-start: auto;
    padding: 8px;
    border: 1px solid color-mix(in srgb, var(--grading-overall-weight-color) 30%, transparent);
    border-radius: 6px;
    font-size: 0.8125rem;
    font-variant-numeric: tabular-nums;
    font-weight: 600;
    line-height: 1.3;
    white-space: normal;
}

.grading-overall-contributors .grading-overall-weight-button :deep(.v-btn__content) {
    flex-wrap: nowrap;
    white-space: normal;
}

.grading-overall-contributors .grading-overall-weight-button:focus-visible,
.grading-overall-contributors .grading-overall-weight-save:focus-visible,
.grading-overall-contributors .grading-overall-weight-cancel:focus-visible {
    outline: 2px solid var(--grading-overall-weight-color);
    outline-offset: 2px;
}

.grading-overall-contributors .grading-overall-weight-save,
.grading-overall-contributors .grading-overall-weight-cancel {
    flex: 0 0 auto;
    border-radius: 6px;
}

.grading-overall-weight-editor {
    display: flex;
    flex: 0 1 auto;
    flex-wrap: wrap;
    align-items: center;
    justify-content: flex-end;
    gap: 4px;
    min-width: 0;
    max-width: 100%;
    margin-inline-start: auto;
}

.grading-overall-weight-input {
    box-sizing: border-box;
    flex: 0 1 76px;
    width: 76px;
    min-width: 0;
    max-width: 100%;
    min-height: 44px;
    padding: 6px 8px;
    border: 1px solid color-mix(in srgb, var(--grading-overall-weight-color) 45%, transparent);
    border-radius: 6px;
    background: rgb(var(--v-theme-surface));
    color: rgb(var(--v-theme-on-surface));
    font-size: 0.9rem;
    font-variant-numeric: tabular-nums;
    line-height: 1.3;
}

.grading-overall-weight-input:focus-visible {
    outline: 2px solid var(--grading-overall-weight-color);
    outline-offset: 1px;
}

.grading-overall-weight-input[aria-invalid='true'] {
    border-color: rgb(var(--v-theme-error));
}

.grading-overall-weight-error {
    margin: 4px 0 0;
    font-size: 0.8125rem;
    line-height: 1.35;
    color: rgb(var(--v-theme-error));
    overflow-wrap: anywhere;
}

.grading-overall-contributor-copy {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 3px;
    min-width: 0;
    max-width: 100%;
    text-align: left;
    white-space: normal;
}

.grading-overall-contributor-copy .grading-overall-contributor-name {
    font-weight: 600;
}

.grading-overall-contributor-name,
.grading-overall-contributor-role {
    white-space: normal;
    overflow-wrap: anywhere;
}

.grading-overall-contributor-role {
    display: block;
    font-size: 0.75rem;
    font-weight: 400;
    line-height: 1.3;
    color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
}

.grading-overall-contributor-hint {
    margin: 4px 0 0;
    font-size: 0.8125rem;
    line-height: 1.35;
    color: rgba(var(--v-theme-error), 0.85);
    overflow-wrap: anywhere;
}

.grading-overall-subcontributors {
    display: grid;
    gap: 8px;
    margin: 8px 0 0;
    padding: 0 0 0 14px;
    list-style: none;
}

.grading-overall-subitem {
    display: flex;
    align-items: flex-start;
    gap: 4px;
    min-width: 0;
    list-style: none;
}

.grading-overall-subcontributors > .grading-overall-subitem::marker {
    content: none;
}

.grading-overall-subitem-arrow {
    flex: 0 0 auto;
    margin-top: 11px;
    color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
}

.grading-overall-subitem-content {
    flex: 1 1 auto;
    min-width: 0;
}

.grading-overall-group-actions {
    display: flex;
    flex-wrap: wrap;
    justify-content: flex-start;
    gap: 8px;
    margin-top: 12px;
}

.grading-overall-group-actions :deep(.v-btn) {
    height: auto;
    max-width: 100%;
    white-space: normal;
}

.grading-overall-group-row:not(.grading-overall-weighted-row) {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
}

.grading-overall-contributors .grading-overall-group-row:not(.grading-overall-weighted-row) > .grading-overall-contributor {
    flex: 1 1 8rem;
    width: auto;
    min-width: 0;
    border-radius: 6px;
    background: rgb(var(--v-theme-surface));
}

.grading-overall-subcontributors.grading-overall-group-members {
    margin-left: 4px;
    padding-left: 10px;
    border-left: 1px solid rgba(var(--v-theme-primary), 0.25);
}

@media (max-width: 600px) {
    .grading-overall {
        padding-inline: 12px;
    }
}
</style>
