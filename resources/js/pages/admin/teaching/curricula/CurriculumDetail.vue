<template>
    <div class="curriculum-detail" :class="{ 'curriculum-detail--v4': v4Layout }">
        <v-dialog v-model="curriculumContentCopyDialogOpen" max-width="640" persistent>
            <v-card
                rounded="xl"
                class="curriculum-detail__editor-dialog-card curriculum-detail__copy-content-dialog-card"
                @keydown.enter.stop.prevent="submitCurriculumContentCopyDialog"
                @keydown.esc.stop.prevent="closeCurriculumContentCopyDialog">
                <v-card-title class="text-subtitle-1 d-flex align-center ga-2 pt-4 px-4">
                    <v-icon color="primary" size="20">mdi-content-copy</v-icon>
                    Inhalte aus Curriculum übernehmen
                </v-card-title>
                <v-card-text class="px-4 pt-2 pb-2">
                    <div class="curriculum-detail__copy-content-dialog">
                        <p class="curriculum-detail__copy-content-hint">
                            Wähle das Curriculum, dessen Themen und Einheiten übernommen werden sollen.
                        </p>
                        <v-select
                            v-model="selectedCurriculumContentSourceId"
                            :items="curriculumContentSourceOptions"
                            label="Curriculum"
                            variant="outlined"
                            density="comfortable"
                            :loading="isLoadingCurriculumContentSources"
                            :disabled="isLoadingCurriculumContentSources || isCopyingCurriculumContent"
                            no-data-text="Keine Curricula mit Inhalten verfügbar"
                            hide-details="auto" />
                        <div
                            v-if="selectedCurriculumContentSource"
                            class="curriculum-detail__copy-content-topic-selection mt-4">
                            <div class="curriculum-detail__copy-content-topic-selection-header">
                                <div>
                                    <div class="curriculum-detail__copy-content-topic-selection-title">
                                        Themen auswählen
                                    </div>
                                    <div class="curriculum-detail__copy-content-topic-selection-count">
                                        {{ selectedCurriculumContentTopicIds.length }}
                                        von {{ curriculumContentSourceTopics.length }} ausgewählt
                                    </div>
                                </div>
                                <v-checkbox
                                    :model-value="allCurriculumContentTopicsSelected"
                                    :indeterminate="someCurriculumContentTopicsSelected"
                                    label="Alle auswählen"
                                    color="primary"
                                    density="compact"
                                    :disabled="isCopyingCurriculumContent"
                                    hide-details
                                    class="curriculum-detail__copy-content-select-all"
                                    @update:model-value="toggleAllCurriculumContentTopics" />
                            </div>
                            <div class="curriculum-detail__copy-content-topic-list">
                                <v-checkbox
                                    v-for="topic in curriculumContentSourceTopics"
                                    :key="topic.id"
                                    v-model="selectedCurriculumContentTopicIds"
                                    :value="topic.id"
                                    multiple
                                    color="primary"
                                    density="compact"
                                    :disabled="isCopyingCurriculumContent"
                                    hide-details
                                    class="curriculum-detail__copy-content-topic-checkbox">
                                    <template #label>
                                        <span class="curriculum-detail__copy-content-topic-label">
                                            <span class="curriculum-detail__copy-content-topic-title">
                                                {{ topic.title }}
                                            </span>
                                            <span class="curriculum-detail__copy-content-topic-unit-count">
                                                {{ topic.unitCount }}
                                                {{ topic.unitCount === 1 ? 'Einheit' : 'Einheiten' }}
                                            </span>
                                        </span>
                                    </template>
                                </v-checkbox>
                            </div>
                        </div>
                        <div
                            v-if="curriculumContentCopyError"
                            class="curriculum-detail__topic-form-error mt-3">
                            {{ curriculumContentCopyError }}
                        </div>
                    </div>
                </v-card-text>
                <v-card-actions class="px-4 pb-4">
                    <v-spacer />
                    <v-btn
                        variant="text"
                        color="secondary"
                        class="text-none curriculum-detail__editor-dialog-cancel-btn"
                        :disabled="isCopyingCurriculumContent"
                        @click="closeCurriculumContentCopyDialog">
                        Abbrechen
                    </v-btn>
                    <v-btn
                        variant="flat"
                        color="primary"
                        class="text-none curriculum-detail__editor-dialog-save-btn"
                        :loading="isCopyingCurriculumContent"
                        :disabled="
                            !selectedCurriculumContentSourceId
                            || !selectedCurriculumContentTopicIds.length
                            || isLoadingCurriculumContentSources
                        "
                        @click="copyCurriculumContent">
                        Übernehmen
                    </v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>

        <div
            ref="curriculumBody"
            class="curriculum-detail__body"
            :class="{ 'curriculum-detail__body--resizing': isCurriculumCardResizing }"
            :style="curriculumBodyStyle">
            <div class="curriculum-detail__header">
                <div class="curriculum-detail__header-actions">
                    <v-btn
                        :variant="v4Layout ? 'text' : 'flat'"
                        color="primary"
                        size="default"
                        rounded="lg"
                        prepend-icon="mdi-arrow-left"
                        class="text-none curriculum-detail__back-btn"
                        :disabled="isPageActionLocked"
                        @click="leaveCurriculum">
                        Zurück zur Übersicht
                    </v-btn>
                    <div class="curriculum-detail__file-actions">
                        <v-btn
                            ref="attachmentsButton"
                            size="small"
                            variant="tonal"
                            color="primary"
                            prepend-icon="mdi-paperclip"
                            class="text-none curriculum-detail__attachments-button"
                            aria-haspopup="dialog"
                            :disabled="isPageActionLocked"
                            @click="documentsDialogOpen = true">
                            Anhänge ({{ documents.length }})
                        </v-btn>
                        <v-tooltip
                            :disabled="!canPreviewSavedNotes"
                            location="bottom"
                            :max-width="420"
                            :open-delay="180"
                            :close-delay="150"
                            interactive
                            open-on-focus>
                            <template #activator="{ props: notesActivatorProps }">
                                <v-btn
                                    v-bind="canPreviewSavedNotes ? notesActivatorProps : {}"
                                    ref="notesButton"
                                    size="small"
                                    variant="tonal"
                                    color="primary"
                                    prepend-icon="mdi-note-text-outline"
                                    class="text-none curriculum-detail__notes-button"
                                    aria-haspopup="dialog"
                                    :disabled="isPageActionLocked"
                                    @click="notesDialogOpen = true">
                                    Notizen
                                </v-btn>
                            </template>
                            <div class="curriculum-detail__notes-preview">{{ savedNotesPreview }}</div>
                        </v-tooltip>
                        <v-btn
                            v-if="isCurriculumEmpty"
                            size="small"
                            variant="flat"
                            color="primary"
                            rounded="xl"
                            prepend-icon="mdi-content-copy"
                            class="text-none curriculum-detail__copy-content-btn"
                            :loading="isLoadingCurriculumContentSources"
                            :disabled="isPageActionLocked || isLoadingCurriculumContentSources"
                            @click="openCurriculumContentCopyDialog">
                            Inhalte aus Curriculum übernehmen
                        </v-btn>
                        <v-btn
                            v-else
                            ref="printButton"
                            size="small"
                            :variant="v4Layout ? 'tonal' : 'flat'"
                            :color="v4Layout ? 'primary' : 'error'"
                            rounded="xl"
                            prepend-icon="mdi-printer-outline"
                            class="text-none curriculum-detail__print-btn"
                            aria-haspopup="dialog"
                            :disabled="isPageActionLocked || Boolean(printingCurriculumFormat) || isExportingCurriculum"
                            @click="printDialogOpen = true">
                            Drucken
                        </v-btn>
                        <v-btn
                            size="small"
                            variant="tonal"
                            color="primary"
                            rounded="xl"
                            prepend-icon="mdi-download-outline"
                            class="text-none"
                            :loading="isExportingCurriculum"
                            :disabled="isExportingCurriculum || Boolean(printingCurriculumFormat) || isCopyingCurriculumContent"
                            @click="exportDialogOpen = true">
                            Curriculum exportieren
                        </v-btn>
                    </div>
                </div>
                <div class="curriculum-detail__title-row">
                    <div>
                        <div v-if="!v4Layout" class="curriculum-detail__eyebrow">Curriculum</div>
                        <div class="curriculum-detail__title-heading">
                            <h2 class="curriculum-detail__title">{{ curriculum.title }}</h2>
                            <v-btn
                                size="x-small"
                                rounded="xl"
                                variant="tonal"
                                :color="curriculumIsFinished ? 'success' : 'warning'"
                                :prepend-icon="curriculumIsFinished ? 'mdi-check-circle-outline' : 'mdi-progress-clock'"
                                class="text-none curriculum-detail__status-marker"
                                :loading="curriculumStatusSaving"
                                :disabled="isPageActionLocked"
                                :title="curriculumIsFinished ? 'Als in Arbeit markieren' : 'Als fertig markieren'"
                                @click="toggleCurriculumStatus">
                                {{ curriculumStatusLabel }}
                            </v-btn>
                        </div>
                        <p v-if="curriculum.description" class="curriculum-detail__desc">{{ curriculum.description }}</p>
                    </div>
                    <div class="curriculum-detail__summary" aria-label="Curriculum-Umfang">
                        <v-icon size="18" icon="mdi-format-list-numbered" />
                        {{ curriculumTopics.length }} Themen · {{ curriculumUnitCount }} Einheiten
                    </div>
                </div>
            </div>

            <v-sheet rounded="xl" class="curriculum-detail__side-card curriculum-detail__side-card--content">
                <div class="curriculum-detail__side-card-inner" :class="{ 'admin-tile-panel admin-tile-panel--blue': v4Layout }">
                    <div class="curriculum-detail__side-card-header admin-tile-panel__heading">
                        <v-icon size="20" aria-hidden="true">mdi-text-box-outline</v-icon>
                        <h3 class="curriculum-detail__panel-title">{{ selectedTopic ? 'Einheiten' : 'Themen' }}</h3>
                    </div>
                    <div class="curriculum-detail__side-card-body">
                        <div class="curriculum-detail__content-toolbar">
                            <div class="curriculum-detail__content-actions">
                                <v-btn
                                    v-if="selectedTopic"
                                    variant="flat"
                                    color="primary"
                                    size="small"
                                    rounded="lg"
                                    prepend-icon="mdi-plus"
                                    class="text-none curriculum-detail__content-add-btn"
                                    :disabled="topicSaving || isPageActionLocked"
                                    @click="openUnitForm(selectedTopic.id)">
                                    Einheit
                                </v-btn>
                                <v-btn
                                    v-else
                                    variant="flat"
                                    color="primary"
                                    size="small"
                                    rounded="lg"
                                    prepend-icon="mdi-plus"
                                    class="text-none curriculum-detail__content-add-btn"
                                    :disabled="isPageActionLocked"
                                    @click="openTopicForm()">
                                    Thema
                                </v-btn>
                            </div>
                        </div>

                        <div class="curriculum-detail__preview"
                            :class="selectedTopic ? 'curriculum-detail__preview--units' : 'curriculum-detail__preview--topics'">
                            <section v-if="selectedTopic" class="curriculum-detail__unit-section">
                                <div class="curriculum-detail__unit-section-header">
                                    <v-btn
                                        variant="text"
                                        color="primary"
                                        size="small"
                                        prepend-icon="mdi-arrow-left"
                                        class="text-none curriculum-detail__back-to-topics"
                                        :disabled="topicSaving || isPageActionLocked"
                                        @click="backToTopics">
                                        Zurück zu den Themen
                                    </v-btn>
                                    <h4 ref="openedTopicTitle" tabindex="-1" class="curriculum-detail__unit-section-title">
                                        {{ selectedTopicIndex + 1 }}. {{ selectedTopic.title }}
                                    </h4>
                                </div>
                                <div v-if="selectedTopic.units.length" class="curriculum-detail__unit-list">
                                    <div
                                        v-for="(unit, unitIndex) in selectedTopic.units"
                                        :key="unit.id"
                                        class="curriculum-detail__unit-item"
                                        :class="{
                                            'curriculum-detail__unit-item--selected': isUnitSelected(selectedTopic.id, unit.id),
                                            'curriculum-detail__unit-item--exam': unit.is_exam,
                                            'curriculum-detail__unit-item--dragging': unitDrag?.unitId === unit.id,
                                            'curriculum-detail__unit-item--drop-target': unitDrag?.targetUnitId === unit.id,
                                        }"
                                        role="button"
                                        tabindex="0"
                                        :aria-pressed="isUnitSelected(selectedTopic.id, unit.id)"
                                        :aria-keyshortcuts="v4Layout && selectedTopic.units.length > 1 ? 'ArrowUp ArrowDown' : undefined"
                                        @click="toggleSelectedUnit(selectedTopic.id, unit.id)"
                                        @keydown.enter.self.prevent="toggleSelectedUnit(selectedTopic.id, unit.id)"
                                        @keydown.space.self.prevent="toggleSelectedUnit(selectedTopic.id, unit.id)"
                                        @keydown.up.self="reorderWithKeyboard($event, -1, selectedTopic.id, unit.id)"
                                        @keydown.down.self="reorderWithKeyboard($event, 1, selectedTopic.id, unit.id)"
                                        @dragover="highlightUnitDropTarget($event, unit.id)"
                                        @dragleave="clearUnitDropTarget($event, unit.id)"
                                        @drop="dropUnit($event, unit.id)">
                                        <div class="curriculum-detail__topic-row">
                                            <div class="curriculum-detail__topic-main">
                                                <div class="curriculum-detail__unit-heading">
                                                    <span
                                                        v-if="selectedTopic.units.length > 1"
                                                        class="curriculum-detail__unit-drag-handle"
                                                        :draggable="canReorderUnits"
                                                        :title="v4Layout ? 'Einheit ziehen oder mit den Pfeiltasten verschieben' : 'Einheit zum Umordnen ziehen'"
                                                        aria-hidden="true"
                                                        @click.stop
                                                        @dragstart.stop="startUnitDrag($event, unit.id)"
                                                        @dragend.stop="unitDrag = null">
                                                        <v-icon v-if="!v4Layout" icon="mdi-drag" size="20" />
                                                    </span>
                                                    <div class="curriculum-detail__unit-title">
                                                        {{ selectedTopicIndex + 1 }}.{{ unitIndex + 1 }} {{ unit.title }}
                                                    </div>
                                                </div>
                                                <div
                                                    v-if="unit.is_exam || unitFileCount(selectedTopic.id, unit.id) || (v4Layout && unit.materials.length)"
                                                    class="curriculum-detail__unit-meta">
                                                    <span
                                                        v-if="unitFileCount(selectedTopic.id, unit.id) > 0"
                                                        class="curriculum-detail__unit-file-count"
                                                        :aria-label="unitFileCountLabel(selectedTopic.id, unit.id)">
                                                        <v-icon size="13">mdi-paperclip</v-icon>
                                                        <span class="curriculum-detail__unit-file-count-value">{{ unitFileCount(selectedTopic.id, unit.id) }}</span>
                                                        {{ unitFileCount(selectedTopic.id, unit.id) === 1 ? 'Anhang' : 'Anhänge' }}
                                                    </span>
                                                    <span
                                                        v-if="v4Layout && unit.materials.length"
                                                        class="curriculum-detail__unit-file-count">
                                                        <v-icon size="13" icon="mdi-book-outline" />
                                                        {{ unit.materials.length }} {{ unit.materials.length === 1 ? 'Material' : 'Materialien' }}
                                                    </span>
                                                    <v-chip
                                                        v-if="unit.is_exam"
                                                        size="x-small"
                                                        color="error"
                                                        variant="flat"
                                                        tile
                                                        prepend-icon="mdi-clipboard-text-outline"
                                                        class="curriculum-detail__unit-exam-chip">
                                                        Leistungsfeststellung
                                                    </v-chip>
                                                </div>
                                                <ul v-if="!v4Layout && openedTopicFiles[unit.id]?.length" class="curriculum-detail__unit-file-list" aria-label="Anhänge der Einheit">
                                                    <li v-for="file in openedTopicFiles[unit.id]" :key="file.id" class="curriculum-detail__unit-file-summary">
                                                        <v-icon :icon="unitFileIcon(file)" size="16" aria-hidden="true" />
                                                        <span class="curriculum-detail__unit-file-summary-copy">
                                                            <span class="curriculum-detail__unit-file-summary-name">{{ file.name }}</span>
                                                            <small class="curriculum-detail__unit-file-summary-meta">{{ unitFileMeta(file) }}</small>
                                                        </span>
                                                    </li>
                                                </ul>
                                                <div v-if="unit.materials.length && (!v4Layout || isUnitSelected(selectedTopic.id, unit.id))"
                                                    class="curriculum-detail__attached-materials curriculum-detail__attached-materials--unit">
                                                    <div
                                                        v-for="material in unit.materials"
                                                        :key="`unit-${unit.id}-material-${material.id}`"
                                                        class="curriculum-detail__attached-material">
                                                        <div class="curriculum-detail__attached-material-copy">
                                                            <div class="curriculum-detail__attached-material-title">{{ material.title }}</div>
                                                            <div class="curriculum-detail__attached-material-subtitle">
                                                                {{ attachedMaterialSubtitle(material) }}
                                                            </div>
                                                        </div>
                                                        <div class="curriculum-detail__attached-material-actions">
                                                            <v-btn
                                                                v-if="materialFileAttachmentCount(material) > 0"
                                                                variant="tonal"
                                                                color="primary"
                                                                size="x-small"
                                                                class="text-none curriculum-detail__attached-material-preview-btn"
                                                                :disabled="topicSaving || isPageActionLocked"
                                                                @click.stop="openAttachedMaterialDialog(material)">
                                                                <v-icon size="14" start>mdi-paperclip</v-icon>
                                                                {{ materialAttachmentCountLabel(material) }}
                                                            </v-btn>
                                                            <v-btn
                                                                icon="mdi-close"
                                                                variant="text"
                                                                color="error"
                                                                size="x-small"
                                                                :disabled="topicSaving || isPageActionLocked"
                                                                title="Material entfernen"
                                                                @click.stop="removeUnitMaterial(selectedTopic.id, unit.id, material.id)" />
                                                        </div>
                                                    </div>
                                                </div>
                                                <p v-else-if="!v4Layout && !unitFileCount(selectedTopic.id, unit.id)" class="curriculum-detail__unit-no-attachments">
                                                    Keine Anhänge oder Materialien
                                                </p>
                                            </div>
                                            <div v-if="!v4Layout" class="curriculum-detail__topic-actions" @click.stop>
                                                <v-btn
                                                    icon="mdi-arrow-up"
                                                    variant="text"
                                                    color="secondary"
                                                    size="x-small"
                                                    :disabled="topicSaving || isPageActionLocked || unitIndex === 0"
                                                    title="Nach oben verschieben"
                                                    @click="moveUnit(selectedTopic.id, unit.id, -1)" />
                                                <v-btn
                                                    icon="mdi-arrow-down"
                                                    variant="text"
                                                    color="secondary"
                                                    size="x-small"
                                                    :disabled="topicSaving || isPageActionLocked || unitIndex === selectedTopic.units.length - 1"
                                                    title="Nach unten verschieben"
                                                    @click="moveUnit(selectedTopic.id, unit.id, 1)" />
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div v-else class="curriculum-detail__unit-empty">Noch keine Einheiten angelegt.</div>
                            </section>

                            <div v-else-if="curriculumTopics.length" ref="topicList" class="curriculum-detail__topic-list">
                                <div
                                    v-for="(topic, topicIndex) in curriculumTopics"
                                    :key="topic.id"
                                    class="curriculum-detail__topic-item"
                                    :class="{
                                        'curriculum-detail__topic-item--dragging': topicDrag?.topicId === topic.id,
                                        'curriculum-detail__topic-item--drop-target': topicDrag?.targetTopicId === topic.id,
                                    }"
                                    @dragover="highlightTopicDropTarget($event, topic.id)"
                                    @dragleave="clearTopicDropTarget($event, topic.id)"
                                    @drop="dropTopic($event, topic.id)">
                                    <span
                                        v-if="v4Layout && curriculumTopics.length > 1"
                                        class="curriculum-detail__topic-drag-handle"
                                        :draggable="canReorderTopics"
                                        title="Thema ziehen oder mit den Pfeiltasten verschieben"
                                        aria-hidden="true"
                                        @dragstart.stop="startTopicDrag($event, topic.id)"
                                        @dragend.stop="topicDrag = null" />
                                    <button
                                        type="button"
                                        class="curriculum-detail__topic-open"
                                        :data-topic-id="topic.id"
                                        :aria-keyshortcuts="v4Layout && curriculumTopics.length > 1 ? 'ArrowUp ArrowDown' : undefined"
                                        :disabled="topicSaving || isPageActionLocked"
                                        @click="openTopic(topic.id)"
                                        @keydown.up="reorderWithKeyboard($event, -1, topic.id)"
                                        @keydown.down="reorderWithKeyboard($event, 1, topic.id)">
                                        <span class="curriculum-detail__topic-title-row">
                                            <span class="curriculum-detail__topic-title">{{ topicIndex + 1 }}. {{ topic.title }}</span>
                                            <span class="curriculum-detail__topic-unit-count">
                                                {{ topic.units.length }} {{ topic.units.length === 1 ? 'Einheit' : 'Einheiten' }}
                                            </span>
                                        </span>
                                        <v-icon size="18" icon="mdi-chevron-right" aria-hidden="true" />
                                    </button>
                                    <div class="curriculum-detail__topic-actions">
                                        <v-btn
                                            v-if="!v4Layout"
                                            icon="mdi-arrow-up"
                                            variant="text"
                                            color="secondary"
                                            size="x-small"
                                            :disabled="topicSaving || isPageActionLocked || topicIndex === 0"
                                            title="Nach oben verschieben"
                                            @click="moveTopic(topic.id, -1)" />
                                        <v-btn
                                            v-if="!v4Layout"
                                            icon="mdi-arrow-down"
                                            variant="text"
                                            color="secondary"
                                            size="x-small"
                                            :disabled="topicSaving || isPageActionLocked || topicIndex === curriculumTopics.length - 1"
                                            title="Nach unten verschieben"
                                            @click="moveTopic(topic.id, 1)" />
                                        <v-menu location="bottom end">
                                            <template #activator="{ props: topicMenuActivatorProps }">
                                                <v-btn
                                                    v-bind="topicMenuActivatorProps"
                                                    icon="mdi-dots-vertical"
                                                    variant="text"
                                                    color="primary"
                                                    size="x-small"
                                                    density="compact"
                                                    :disabled="topicSaving || isPageActionLocked"
                                                    title="Themenaktionen"
                                                    @click.stop />
                                            </template>
                                            <v-list
                                                density="compact"
                                                min-width="210"
                                                class="curriculum-detail__topic-action-menu">
                                                <v-list-item
                                                    prepend-icon="mdi-pencil-outline"
                                                    title="Bearbeiten"
                                                    :disabled="topicSaving || isPageActionLocked"
                                                    @click="openTopicForm(topic)" />
                                                <v-list-item
                                                    v-if="!v4Layout"
                                                    prepend-icon="mdi-plus"
                                                    title="Einheit hinzufügen"
                                                    :disabled="topicSaving || isPageActionLocked"
                                                    @click="openUnitForm(topic.id)" />
                                                <v-divider />
                                                <v-list-item
                                                    prepend-icon="mdi-delete-outline"
                                                    title="Löschen"
                                                    base-color="error"
                                                    :disabled="topicSaving || isPageActionLocked"
                                                    @click="promptDeleteTopic(topic)" />
                                            </v-list>
                                        </v-menu>
                                    </div>
                                </div>
                            </div>

                            <div v-else class="curriculum-detail__topic-empty">Noch keine Themen definiert.</div>
                        </div>

                        <div v-if="!v4Layout && !selectedTopic" class="curriculum-detail__content-footer">
                            <v-btn
                                variant="flat"
                                color="primary"
                                size="small"
                                rounded="lg"
                                prepend-icon="mdi-plus"
                                class="text-none curriculum-detail__content-add-btn"
                                :disabled="isPageActionLocked"
                                @click="openTopicForm()">
                                Thema
                            </v-btn>
                        </div>
                    </div>
                </div>
            </v-sheet>

            <v-dialog v-model="contentDeleteDialogOpen" max-width="420" persistent>
                <v-card rounded="xl">
                    <v-card-title class="text-subtitle-1 d-flex align-center ga-2 pt-4 px-4">
                        <v-icon color="error" size="20">mdi-delete-outline</v-icon>
                        {{ contentToDelete?.type === 'unit' ? 'Einheit löschen' : 'Thema löschen' }}
                    </v-card-title>
                    <v-card-text class="px-4 pb-2">
                        <div class="text-body-2" style="color: #475569">
                            Soll {{ contentToDelete?.type === 'unit' ? 'die Einheit' : 'das Thema' }}
                            <strong>{{ contentToDelete?.title }}</strong>
                            wirklich gelöscht werden?
                        </div>
                    </v-card-text>
                    <v-card-actions class="px-4 pb-4">
                        <v-spacer />
                        <v-btn
                            variant="text"
                            color="secondary"
                            :disabled="topicSaving"
                            @click="closeTopicDeleteDialog">
                            Abbrechen
                        </v-btn>
                        <v-btn
                            color="error"
                            variant="flat"
                            :loading="topicSaving"
                            @click="confirmTopicDelete">
                            Löschen
                        </v-btn>
                    </v-card-actions>
                </v-card>
            </v-dialog>

            <v-dialog
                :model-value="Boolean(selectedUnitFileToRename)"
                persistent
                max-width="440"
                class="curriculum-detail__unit-file-rename-dialog">
                <v-card rounded="xl" @keydown.esc.prevent="closeSelectedUnitFileRenameDialog">
                    <v-form @submit.prevent="confirmSelectedUnitFileRename">
                        <v-card-title class="text-subtitle-1 d-flex align-center ga-2 pt-4 px-4">
                            <v-icon color="primary" size="20">mdi-pencil-outline</v-icon>
                            Materialdatei umbenennen
                        </v-card-title>
                        <v-card-text class="px-4 pb-2">
                            <v-text-field
                                v-model="selectedUnitFileRenameName"
                                label="Dateiname"
                                variant="outlined"
                                density="comfortable"
                                :suffix="selectedUnitFileRenameExtension"
                                :maxlength="Math.max(1, 255 - selectedUnitFileRenameExtension.length)"
                                counter
                                autofocus
                                :disabled="selectedUnitFileRenaming"
                                :error-messages="selectedUnitFileRenameError ? [selectedUnitFileRenameError] : []" />
                        </v-card-text>
                        <v-card-actions class="px-4 pb-4">
                            <v-spacer />
                            <v-btn
                                variant="text"
                                color="secondary"
                                :disabled="selectedUnitFileRenaming"
                                @click="closeSelectedUnitFileRenameDialog">
                                Abbrechen
                            </v-btn>
                            <v-btn
                                type="submit"
                                color="primary"
                                variant="flat"
                                :loading="selectedUnitFileRenaming"
                                :disabled="!selectedUnitFileRenameName.trim() || selectedUnitFileRenaming">
                                Umbenennen
                            </v-btn>
                        </v-card-actions>
                    </v-form>
                </v-card>
            </v-dialog>

            <v-dialog
                :model-value="Boolean(selectedUnitFileToDelete)"
                persistent
                max-width="420"
                class="curriculum-detail__unit-file-delete-dialog">
                <v-card rounded="xl">
                    <v-card-title class="text-subtitle-1 d-flex align-center ga-2 pt-4 px-4">
                        <v-icon color="error" size="20">mdi-delete-outline</v-icon>
                        Materialdatei entfernen
                    </v-card-title>
                    <v-card-text class="px-4 pb-2">
                        <div class="text-body-2" style="color: #475569">
                            Soll <strong>{{ selectedUnitFileToDelete?.name }}</strong> wirklich dauerhaft entfernt werden?
                        </div>
                        <v-alert
                            v-if="selectedUnitFileDeleteError"
                            type="error"
                            variant="tonal"
                            density="compact"
                            class="mt-3">
                            {{ selectedUnitFileDeleteError }}
                        </v-alert>
                    </v-card-text>
                    <v-card-actions class="px-4 pb-4">
                        <v-spacer />
                        <v-btn
                            variant="text"
                            color="secondary"
                            :disabled="selectedUnitFileDeleting"
                            @click="closeSelectedUnitFileDeleteDialog">
                            Abbrechen
                        </v-btn>
                        <v-btn
                            color="error"
                            variant="flat"
                            :loading="selectedUnitFileDeleting"
                            @click="confirmSelectedUnitFileDelete">
                            Entfernen
                        </v-btn>
                    </v-card-actions>
                </v-card>
            </v-dialog>

            <v-dialog
                v-model="showTopicForm"
                max-width="520"
                persistent
                @after-enter="focusTopicTitleField">
                <v-card
                    rounded="xl"
                    class="curriculum-detail__editor-dialog-card"
                    @keydown.esc.stop.prevent="cancelTopicForm">
                    <v-card-title class="text-subtitle-1 d-flex align-center ga-2 pt-4 px-4">
                        <v-icon color="primary" size="20">mdi-text-box-edit-outline</v-icon>
                        {{ topicForm.id ? 'Thema bearbeiten' : 'Thema anlegen' }}
                    </v-card-title>
                    <v-card-text class="px-4 pt-2 pb-2">
                        <v-form
                            class="curriculum-detail__topic-form curriculum-detail__editor-dialog-form"
                            @submit.prevent="saveTopic">
                            <v-text-field
                                ref="topicTitleField"
                                v-model="topicForm.title"
                                label="Thema"
                                variant="outlined"
                                density="comfortable"
                                hide-details="auto"
                                autofocus
                                class="mb-3 curriculum-detail__topic-title-field"
                                @keydown.esc.stop.prevent="cancelTopicForm" />
                            <div v-if="topicFormError" class="curriculum-detail__topic-form-error mb-3">
                                {{ topicFormError }}
                            </div>
                            <div class="curriculum-detail__topic-form-actions">
                                <v-btn
                                    variant="flat"
                                    color="primary"
                                    size="small"
                                    rounded="lg"
                                    class="text-none curriculum-detail__topic-save-btn curriculum-detail__editor-dialog-save-btn"
                                    :loading="topicSaving"
                                    type="submit">
                                    {{ topicForm.id ? 'Thema speichern' : 'Thema anlegen' }}
                                </v-btn>
                                <v-btn
                                    variant="text"
                                    color="secondary"
                                    size="small"
                                    class="text-none curriculum-detail__editor-dialog-cancel-btn"
                                    :disabled="topicSaving"
                                    @click="cancelTopicForm">
                                    Abbrechen
                                </v-btn>
                            </div>
                        </v-form>
                    </v-card-text>
                </v-card>
            </v-dialog>

            <v-dialog v-model="showUnitForm" max-width="520" persistent>
                <v-card
                    rounded="xl"
                    class="curriculum-detail__editor-dialog-card curriculum-detail__unit-dialog-card"
                    @keydown.esc.stop.prevent="cancelUnitForm">
                    <v-card-title class="text-subtitle-1 d-flex align-center ga-2 pt-4 px-4">
                        <v-icon color="primary" size="20">mdi-text-box-edit-outline</v-icon>
                        {{ unitForm.id ? 'Einheit bearbeiten' : 'Einheit anlegen' }}
                    </v-card-title>
                    <v-card-text class="px-4 pt-2 pb-2">
                        <v-form
                            class="curriculum-detail__topic-form curriculum-detail__unit-form curriculum-detail__unit-dialog-form curriculum-detail__editor-dialog-form"
                            @submit.prevent="saveUnit">
                            <v-text-field
                                v-model="unitForm.title"
                                label="Einheit"
                                variant="outlined"
                                density="comfortable"
                                hide-details="auto"
                                class="mb-3" />
                            <v-checkbox
                                v-model="unitForm.is_exam"
                                label="Leistungsfeststellung"
                                color="warning"
                                density="comfortable"
                                hide-details
                                class="curriculum-detail__unit-exam-checkbox mb-3" />
                            <div v-if="unitFormError" class="curriculum-detail__topic-form-error mb-3">
                                {{ unitFormError }}
                            </div>
                            <div class="curriculum-detail__unit-dialog-actions">
                                <div class="curriculum-detail__topic-form-actions">
                                    <v-btn
                                        variant="flat"
                                        color="primary"
                                        size="small"
                                        rounded="lg"
                                        class="text-none curriculum-detail__topic-save-btn curriculum-detail__editor-dialog-save-btn"
                                        :loading="topicSaving"
                                        type="submit">
                                        {{ unitForm.id ? 'Einheit speichern' : 'Einheit anlegen' }}
                                    </v-btn>
                                    <v-btn
                                        variant="text"
                                        color="secondary"
                                        size="small"
                                        class="text-none curriculum-detail__editor-dialog-cancel-btn"
                                        :disabled="topicSaving"
                                        @click="cancelUnitForm">
                                        Abbrechen
                                    </v-btn>
                                </div>
                            </div>
                        </v-form>
                    </v-card-text>
                </v-card>
            </v-dialog>

            <CurriculumUnitFilesDialog
                v-model="unitFilesDialogOpen"
                :explanation-mode="unitFilesExplanationMode"
                :curriculum-id="curriculum.id"
                :topic-id="selectedTopic?.id"
                :unit-id="selectedUnit?.id"
                :unit-title="selectedUnit?.title || ''"
                @changed="onUnitFilesChanged" />

            <v-dialog v-model="contentMaterialDialogOpen" max-width="980" persistent>
                <v-card rounded="xl" class="curriculum-detail__editor-dialog-card">
                    <v-card-title class="text-subtitle-1 d-flex align-center ga-2 pt-4 px-4">
                        <v-icon color="primary" size="20">mdi-book-plus-outline</v-icon>
                        Materialien zu {{ contentMaterialDialogLabel }} hinzufügen
                    </v-card-title>
                    <v-card-text class="px-4 pt-2 pb-2">
                        <div class="curriculum-detail__material-dialog">
                            <div class="curriculum-detail__material-dialog-toolbar">
                                <div>
                                    <div class="curriculum-detail__material-dialog-title">{{ contentMaterialDialogTitle }}</div>
                                    <div class="curriculum-detail__material-dialog-subtitle">
                                        Mehrere Materialien können nacheinander hinzugefügt werden.
                                    </div>
                                </div>
                                <div class="curriculum-detail__material-mode-toggle">
                                    <v-btn
                                        :variant="contentMaterialDialogMode === 'search' ? 'flat' : 'tonal'"
                                        color="primary"
                                        size="small"
                                        rounded="lg"
                                        class="text-none"
                                        @click="setContentMaterialDialogMode('search')">
                                        Suche
                                    </v-btn>
                                    <v-btn
                                        :variant="contentMaterialDialogMode === 'workspace' ? 'flat' : 'tonal'"
                                        color="primary"
                                        size="small"
                                        rounded="lg"
                                        class="text-none"
                                        @click="setContentMaterialDialogMode('workspace')">
                                        Arbeitsbereich
                                    </v-btn>
                                    <v-btn
                                        :variant="contentMaterialDialogMode === 'shared' ? 'flat' : 'tonal'"
                                        color="primary"
                                        size="small"
                                        rounded="lg"
                                        class="text-none"
                                        @click="setContentMaterialDialogMode('shared')">
                                        Für mich geteilt
                                    </v-btn>
                                </div>
                            </div>

                            <div v-if="contentMaterialDialogMode === 'search'">
                                <v-text-field
                                    v-model="contentMaterialSearch"
                                    label="Material suchen"
                                    variant="outlined"
                                    density="compact"
                                    hide-details
                                    clearable
                                    prepend-inner-icon="mdi-magnify"
                                    class="mb-3"
                                    @update:modelValue="searchContentMaterials" />
                                <div class="curriculum-detail__material-selection-layout">
                                    <div class="curriculum-detail__material-browser-results">
                                        <div class="curriculum-detail__material-browser-heading">Trefferliste</div>
                                        <div v-if="contentMaterialsLoading" class="text-center py-4">
                                            <v-progress-circular indeterminate color="primary" size="24" />
                                        </div>
                                        <v-list
                                            v-else-if="contentMaterialResults.length"
                                            bg-color="transparent"
                                            density="compact"
                                            class="py-0 curriculum-detail__material-results">
                                            <v-list-item
                                                v-for="card in contentMaterialResults"
                                                :key="`search-material-${card.id}`"
                                                class="curriculum-detail__material-result-item mb-1 px-3"
                                                :class="{ 'curriculum-detail__material-result-item--active': contentMaterialPreviewCard?.id === card.id }"
                                                rounded="lg"
                                                @click="selectContentMaterialPreview(card)">
                                                <template #prepend>
                                                    <v-icon size="18" color="#a5b4fc" class="mr-2">mdi-package-variant-closed</v-icon>
                                                </template>
                                                <v-list-item-title class="text-body-2">{{ card.title }}</v-list-item-title>
                                                <v-list-item-subtitle class="text-caption">{{ attachedMaterialSubtitle(card) }}</v-list-item-subtitle>
                                                <template #append>
                                                    <v-chip
                                                        v-if="isContentMaterialAttached(card)"
                                                        size="x-small"
                                                        color="success"
                                                        variant="tonal">
                                                        Hinzugefügt
                                                    </v-chip>
                                                    <v-btn
                                                        v-else
                                                        variant="text"
                                                        color="primary"
                                                        size="x-small"
                                                        class="text-none"
                                                        :disabled="topicSaving"
                                                        @click.stop="attachContentMaterial(card)">
                                                        Hinzufügen
                                                    </v-btn>
                                                </template>
                                            </v-list-item>
                                        </v-list>
                                        <div v-else class="text-center py-4 text-caption curriculum-detail__material-dialog-empty">
                                            Keine Materialien gefunden.
                                        </div>
                                    </div>

                                    <div class="curriculum-detail__material-preview-panel">
                                        <div class="curriculum-detail__material-browser-heading">Anhänge</div>
                                        <div v-if="contentMaterialPreviewCard" class="curriculum-detail__material-preview-copy">
                                            <div class="curriculum-detail__material-preview-title">{{ contentMaterialPreviewCard.title }}</div>
                                            <div class="curriculum-detail__material-preview-subtitle">
                                                {{ attachedMaterialSubtitle(contentMaterialPreviewCard) }}
                                            </div>
                                        </div>
                                        <div v-if="contentMaterialPreviewAttachments.length" class="curriculum-detail__material-preview-list">
                                            <div
                                                v-for="attachment in contentMaterialPreviewAttachments"
                                                :key="`preview-attachment-${attachment.id}`"
                                                class="curriculum-detail__material-preview-list-item"
                                                @click="openContentMaterialPreview(attachment)">
                                                <div class="curriculum-detail__material-preview-list-copy">
                                                    <div class="curriculum-detail__material-preview-list-title">{{ attachment.name }}</div>
                                                    <div class="curriculum-detail__material-preview-list-subtitle">
                                                        {{ attachment.mime_type || 'Datei' }}
                                                    </div>
                                                </div>
                                                <div class="curriculum-detail__material-preview-list-actions">
                                                    <v-btn
                                                        variant="text"
                                                        color="primary"
                                                        size="x-small"
                                                        class="text-none"
                                                        @click.stop="openContentMaterialPreview(attachment)">
                                                        Vorschau
                                                    </v-btn>
                                                    <v-btn
                                                        v-if="attachment.download_url"
                                                        variant="text"
                                                        color="primary"
                                                        size="x-small"
                                                        class="text-none"
                                                        @click.stop="downloadContentMaterialAttachment(attachment)">
                                                        Herunterladen
                                                    </v-btn>
                                                </div>
                                            </div>
                                        </div>
                                        <div v-else class="curriculum-detail__material-preview-empty">
                                            <v-icon size="36" color="#94a3b8" class="mb-2">mdi-paperclip</v-icon>
                                            <div class="text-caption">Material auswählen, um die verbundenen Dateien zu sehen.</div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div v-else class="curriculum-detail__material-browser">
                                <div class="curriculum-detail__material-browser-panel">
                                    <div class="curriculum-detail__material-browser-heading">
                                        {{ contentMaterialDialogMode === 'shared' ? 'Für mich geteilte Materialien filtern' : 'Arbeitsbereich filtern' }}
                                    </div>
                                    <div class="curriculum-detail__material-dialog-subtitle mb-3">
                                        {{ contentMaterialDialogMode === 'shared'
                                            ? 'Zuerst eine Quelle wählen, danach Fach, Thema und Einheit eingrenzen.'
                                            : 'Zuerst ein Fach wählen, danach bei Bedarf Thema und Einheit eingrenzen.' }}
                                    </div>

                                    <div class="curriculum-detail__material-filter-grid">
                                        <v-autocomplete
                                            v-if="contentMaterialDialogMode === 'shared'"
                                            :model-value="selectedContentMaterialSource"
                                            :items="sharedMaterialClassificationTree"
                                            item-title="label"
                                            item-value="user_id"
                                            label="Quelle"
                                            variant="outlined"
                                            density="comfortable"
                                            hide-details
                                            return-object
                                            clearable
                                            :disabled="contentMaterialClassificationLoading"
                                            @update:modelValue="selectContentMaterialSource" />

                                        <v-autocomplete
                                            :model-value="selectedContentMaterialSubject"
                                            :items="activeClassificationTree"
                                            item-title="name"
                                            item-value="id"
                                            label="Fach"
                                            variant="outlined"
                                            density="comfortable"
                                            hide-details
                                            return-object
                                            clearable
                                            :disabled="contentMaterialDialogMode === 'shared' ? !selectedContentMaterialSource : contentMaterialClassificationLoading"
                                            @update:modelValue="selectContentMaterialSubject" />

                                        <v-autocomplete
                                            :model-value="selectedContentMaterialTopic"
                                            :items="contentMaterialTopicSelectOptions"
                                            item-title="name"
                                            item-value="id"
                                            label="Thema"
                                            variant="outlined"
                                            density="comfortable"
                                            hide-details
                                            return-object
                                            clearable
                                            :disabled="!selectedContentMaterialSubject"
                                            @update:modelValue="selectContentMaterialTopic" />

                                        <v-autocomplete
                                            :model-value="selectedContentMaterialUnit"
                                            :items="contentMaterialUnitSelectOptions"
                                            item-title="name"
                                            item-value="id"
                                            label="Einheit"
                                            variant="outlined"
                                            density="comfortable"
                                            hide-details
                                            return-object
                                            clearable
                                            :disabled="!selectedContentMaterialTopic"
                                            @update:modelValue="selectContentMaterialUnit" />
                                    </div>

                                    <div class="curriculum-detail__material-browser-summary">
                                        <div class="curriculum-detail__material-browser-summary-card">
                                            <div class="curriculum-detail__material-browser-summary-label">Auswahl</div>
                                            <div class="curriculum-detail__material-browser-summary-value">
                                                {{ contentMaterialWorkspaceSelectionLabel }}
                                            </div>
                                        </div>
                                        <div class="curriculum-detail__material-browser-summary-card">
                                            <div class="curriculum-detail__material-browser-summary-label">Treffer</div>
                                            <div class="curriculum-detail__material-browser-summary-value">
                                                {{ contentMaterialWorkspaceResultSummary }}
                                            </div>
                                        </div>
                                        <v-btn
                                            variant="text"
                                            color="secondary"
                                            size="small"
                                            class="text-none curriculum-detail__material-browser-reset"
                                            :disabled="!selectedContentMaterialSource && !selectedContentMaterialSubject && !selectedContentMaterialTopic && !selectedContentMaterialUnit"
                                            @click="resetContentMaterialWorkspaceSelection">
                                            Auswahl zurücksetzen
                                        </v-btn>
                                    </div>
                                </div>

                                <div class="curriculum-detail__material-selection-layout">
                                    <div class="curriculum-detail__material-browser-results">
                                        <div class="curriculum-detail__material-browser-heading">Trefferliste</div>
                                        <div v-if="contentMaterialWorkspaceLoading" class="text-center py-4">
                                            <v-progress-circular indeterminate color="primary" size="24" />
                                        </div>
                                        <div v-else-if="contentMaterialWorkspaceError" class="text-caption py-4 curriculum-detail__material-dialog-error">
                                            {{ contentMaterialWorkspaceError }}
                                        </div>
                                        <div
                                            v-else-if="!selectedContentMaterialSubject"
                                            class="text-center py-4 text-caption curriculum-detail__material-dialog-empty">
                                            {{ contentMaterialDialogMode === 'shared' && !selectedContentMaterialSource
                                                ? 'Bitte zuerst eine Quelle wählen.'
                                                : 'Bitte zuerst ein Fach auswählen.' }}
                                        </div>
                                        <v-list
                                            v-else-if="contentMaterialWorkspaceResults.length"
                                            bg-color="transparent"
                                            density="compact"
                                            class="py-0 curriculum-detail__material-results">
                                            <v-list-item
                                                v-for="card in contentMaterialWorkspaceResults"
                                                :key="`workspace-material-${card.id}`"
                                                class="curriculum-detail__material-result-item mb-1 px-3"
                                                :class="{ 'curriculum-detail__material-result-item--active': contentMaterialPreviewCard?.id === card.id }"
                                                rounded="lg"
                                                @click="selectContentMaterialPreview(card)">
                                                <template #prepend>
                                                    <v-icon size="18" color="#a5b4fc" class="mr-2">mdi-package-variant-closed</v-icon>
                                                </template>
                                                <v-list-item-title class="text-body-2">{{ card.title }}</v-list-item-title>
                                                <v-list-item-subtitle class="text-caption">{{ attachedMaterialSubtitle(card) }}</v-list-item-subtitle>
                                                <template #append>
                                                    <v-chip
                                                        v-if="isContentMaterialAttached(card)"
                                                        size="x-small"
                                                        color="success"
                                                        variant="tonal">
                                                        Hinzugefügt
                                                    </v-chip>
                                                    <v-btn
                                                        v-else
                                                        variant="text"
                                                        color="primary"
                                                        size="x-small"
                                                        class="text-none"
                                                        :disabled="topicSaving"
                                                        @click.stop="attachContentMaterial(card)">
                                                        Hinzufügen
                                                    </v-btn>
                                                </template>
                                            </v-list-item>
                                        </v-list>
                                        <div v-else class="text-center py-4 text-caption curriculum-detail__material-dialog-empty">
                                            Keine Materialien in dieser Auswahl gefunden.
                                        </div>
                                    </div>

                                    <div class="curriculum-detail__material-preview-panel">
                                        <div class="curriculum-detail__material-browser-heading">Anhänge</div>
                                        <div v-if="contentMaterialPreviewCard" class="curriculum-detail__material-preview-copy">
                                            <div class="curriculum-detail__material-preview-title">{{ contentMaterialPreviewCard.title }}</div>
                                            <div class="curriculum-detail__material-preview-subtitle">
                                                {{ attachedMaterialSubtitle(contentMaterialPreviewCard) }}
                                            </div>
                                        </div>
                                        <div v-if="contentMaterialPreviewAttachments.length" class="curriculum-detail__material-preview-list">
                                            <div
                                                v-for="attachment in contentMaterialPreviewAttachments"
                                                :key="`workspace-preview-attachment-${attachment.id}`"
                                                class="curriculum-detail__material-preview-list-item"
                                                @click="openContentMaterialPreview(attachment)">
                                                <div class="curriculum-detail__material-preview-list-copy">
                                                    <div class="curriculum-detail__material-preview-list-title">{{ attachment.name }}</div>
                                                    <div class="curriculum-detail__material-preview-list-subtitle">
                                                        {{ attachment.mime_type || 'Datei' }}
                                                    </div>
                                                </div>
                                                <div class="curriculum-detail__material-preview-list-actions">
                                                    <v-btn
                                                        variant="text"
                                                        color="primary"
                                                        size="x-small"
                                                        class="text-none"
                                                        @click.stop="openContentMaterialPreview(attachment)">
                                                        Vorschau
                                                    </v-btn>
                                                    <v-btn
                                                        v-if="attachment.download_url"
                                                        variant="text"
                                                        color="primary"
                                                        size="x-small"
                                                        class="text-none"
                                                        @click.stop="downloadContentMaterialAttachment(attachment)">
                                                        Herunterladen
                                                    </v-btn>
                                                </div>
                                            </div>
                                        </div>
                                        <div v-else class="curriculum-detail__material-preview-empty">
                                            <v-icon size="36" color="#94a3b8" class="mb-2">mdi-paperclip</v-icon>
                                            <div class="text-caption">Material auswählen, um die verbundenen Dateien zu sehen.</div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </v-card-text>
                    <v-card-actions class="px-4 pb-4">
                        <v-spacer />
                        <v-btn
                            variant="text"
                            color="secondary"
                            :disabled="topicSaving"
                            @click="closeContentMaterialDialog">
                            Schließen
                        </v-btn>
                    </v-card-actions>
                </v-card>
            </v-dialog>

            <v-dialog
                v-model="contentMaterialPreviewDialogOpen"
                :fullscreen="contentMaterialPreviewFullscreen"
                :max-width="contentMaterialPreviewFullscreen ? undefined : 1180"
                persistent>
                <v-card
                    :class="contentMaterialPreviewFullscreen
                        ? 'curriculum-detail__fullscreen-preview'
                        : 'curriculum-detail__modal-preview'">
                    <v-card-title class="curriculum-detail__fullscreen-preview-header">
                        <div>
                            <div class="curriculum-detail__fullscreen-preview-title">
                                {{ contentMaterialPreviewAttachment?.name || 'Dateivorschau' }}
                            </div>
                            <div class="curriculum-detail__fullscreen-preview-subtitle">
                                {{ contentMaterialPreviewCard?.title || 'Material' }}
                            </div>
                        </div>
                        <div class="curriculum-detail__fullscreen-preview-actions">
                            <v-btn
                                v-if="contentMaterialPreviewDownloadUrl"
                                prepend-icon="mdi-download"
                                variant="flat"
                                color="primary"
                                rounded="lg"
                                class="text-none"
                                @click="downloadContentMaterialAttachment(contentMaterialPreviewAttachment)">
                                Herunterladen
                            </v-btn>
                            <v-btn
                                prepend-icon="mdi-close"
                                variant="flat"
                                color="error"
                                rounded="lg"
                                class="text-none curriculum-detail__fullscreen-preview-close-btn"
                                @click="closeContentMaterialPreview">
                                Schließen
                            </v-btn>
                        </div>
                    </v-card-title>
                    <v-card-text class="curriculum-detail__fullscreen-preview-body">
                        <iframe
                            v-if="contentMaterialPreviewAttachment && contentMaterialPreviewUsesIframe"
                            :src="contentMaterialPreviewUrl"
                            :class="contentMaterialPreviewFullscreen
                                ? 'curriculum-detail__fullscreen-preview-iframe'
                                : 'curriculum-detail__modal-preview-iframe'" />
                        <img
                            v-else-if="contentMaterialPreviewAttachment && contentMaterialPreviewIsImage"
                            :src="contentMaterialPreviewUrl"
                            :class="contentMaterialPreviewFullscreen
                                ? 'curriculum-detail__fullscreen-preview-image'
                                : 'curriculum-detail__modal-preview-image'" />
                        <div v-else class="curriculum-detail__fullscreen-preview-empty">
                            <v-icon size="42" color="#64748b" class="mb-3">mdi-file-document-outline</v-icon>
                            <div class="text-body-2 mb-3">Für diesen Dateityp ist keine direkte Vorschau verfügbar.</div>
                            <v-btn
                                v-if="contentMaterialPreviewDownloadUrl"
                                variant="flat"
                                color="primary"
                                class="text-none"
                                @click="downloadContentMaterialAttachment(contentMaterialPreviewAttachment)">
                                Herunterladen
                            </v-btn>
                        </div>
                    </v-card-text>
                </v-card>
            </v-dialog>

            <v-dialog v-model="attachedMaterialDialogOpen" max-width="720" persistent>
                <v-card rounded="xl">
                    <v-card-title class="text-subtitle-1 d-flex align-center ga-2 pt-4 px-4">
                        <v-icon color="primary" size="22">mdi-paperclip</v-icon>
                        Anhänge des Materials
                    </v-card-title>
                    <v-card-text class="px-4 pb-2">
                        <div class="curriculum-detail__material-preview-copy">
                            <div class="curriculum-detail__material-preview-title">
                                {{ contentMaterialPreviewCard?.title || 'Material' }}
                            </div>
                            <div class="curriculum-detail__material-preview-subtitle">
                                {{ attachedMaterialSubtitle(contentMaterialPreviewCard) }}
                            </div>
                        </div>
                        <div
                            v-if="!attachedMaterialDialogLoading && contentMaterialPreviewAttachments.length"
                            class="text-caption mb-3"
                            style="color: #475569">
                            Für jeden Anhang stehen Vorschau und Download zur Verfügung.
                        </div>
                        <div v-if="attachedMaterialDialogLoading" class="text-center py-6">
                            <v-progress-circular indeterminate color="primary" size="24" />
                        </div>
                        <div v-else-if="attachedMaterialDialogError" class="text-caption py-4" style="color: #b91c1c">
                            {{ attachedMaterialDialogError }}
                        </div>
                        <v-list
                            v-else-if="contentMaterialPreviewAttachments.length"
                            bg-color="transparent"
                            density="compact"
                            class="py-0"
                            style="max-height: 360px; overflow-y: auto">
                            <v-list-item
                                v-for="attachment in contentMaterialPreviewAttachments"
                                :key="`attached-material-attachment-${attachment.id}`"
                                class="curriculum-attachments__material-item curriculum-attachments__attachment-item mb-1 px-3"
                                rounded="lg"
                                @click="openContentMaterialPreview(attachment, { fullscreen: false })">
                                <template #prepend>
                                    <v-icon size="18" color="#a5b4fc" class="mr-2">
                                        {{ contentMaterialPreviewAttachmentIcon(attachment) }}
                                    </v-icon>
                                </template>
                                <v-list-item-title class="text-body-2">{{ attachment.name }}</v-list-item-title>
                                <v-list-item-subtitle class="text-caption">
                                    {{ attachment.mime_type || 'Datei' }}<span v-if="attachment.size_bytes"> · {{ formatBytes(attachment.size_bytes) }}</span>
                                </v-list-item-subtitle>
                                <template #append>
                                    <div class="curriculum-detail__material-preview-list-actions">
                                        <v-btn
                                            variant="text"
                                            color="primary"
                                            size="x-small"
                                            class="text-none"
                                            @click.stop="openContentMaterialPreview(attachment, { fullscreen: false })">
                                            Vorschau
                                        </v-btn>
                                        <v-btn
                                            v-if="attachment.download_url"
                                            variant="text"
                                            color="primary"
                                            size="x-small"
                                            class="text-none"
                                            @click.stop="downloadContentMaterialAttachment(attachment)">
                                            Herunterladen
                                        </v-btn>
                                    </div>
                                </template>
                            </v-list-item>
                        </v-list>
                        <div v-else class="text-center py-6 text-caption" style="color: #64748b">
                            Dieses Material hat keine Anhänge.
                        </div>
                    </v-card-text>
                    <v-card-actions class="px-4 pb-4">
                        <v-btn variant="tonal" @click="closeAttachedMaterialDialog">Schließen</v-btn>
                    </v-card-actions>
                </v-card>
            </v-dialog>

            <div
                v-if="selectedUnit"
                class="curriculum-detail__card-splitter"
                role="separator"
                aria-label="Breite von Einheiten und Einheitendetails ändern"
                aria-orientation="vertical"
                aria-valuemin="20"
                aria-valuemax="80"
                :aria-valuenow="Math.round(curriculumContentWidthPercent)"
                tabindex="0"
                title="Ziehen oder Pfeiltasten verwenden · Doppelklick zum Zurücksetzen"
                @pointerdown="startCurriculumCardResize"
                @pointermove="resizeCurriculumCards"
                @pointerup="stopCurriculumCardResize"
                @pointercancel="stopCurriculumCardResize"
                @keydown.left.prevent="adjustCurriculumCardWidth(-2)"
                @keydown.right.prevent="adjustCurriculumCardWidth(2)"
                @dblclick="resetCurriculumCardWidth">
                <span class="curriculum-detail__card-splitter-line" aria-hidden="true" />
                <span class="curriculum-detail__card-splitter-handle" aria-hidden="true">
                    <v-icon icon="mdi-chevron-left" size="16" />
                    <v-icon icon="mdi-chevron-right" size="16" />
                </span>
            </div>

            <v-sheet
                v-if="selectedUnit"
                rounded="xl"
                class="curriculum-detail__side-card curriculum-detail__side-card--documents curriculum-detail__side-card--unit-actions">
                <div class="curriculum-detail__side-card-inner" :class="{ 'admin-tile-panel admin-tile-panel--green': v4Layout }">
                    <div class="curriculum-detail__side-card-header admin-tile-panel__heading">
                        <v-icon size="20" aria-hidden="true">mdi-format-list-bulleted</v-icon>
                        <h3 class="curriculum-detail__panel-title">Einheit</h3>
                    </div>
                    <div class="curriculum-detail__side-card-body">
                        <div class="curriculum-detail__selected-unit-title mb-3">
                            {{ selectedUnit.title }}
                        </div>

                        <div class="curriculum-detail__unit-files-heading">
                            <span>Lernmaterialien</span>
                            <v-chip
                                v-if="selectedUnitFiles.length"
                                size="x-small"
                                color="primary"
                                variant="tonal">
                                {{ selectedUnitFiles.length }}
                            </v-chip>
                        </div>

                        <div v-if="selectedUnitFilesLoading" class="text-center py-4">
                            <v-progress-circular indeterminate color="primary" size="22" />
                        </div>

                        <v-alert
                            v-else-if="selectedUnitFilesError"
                            type="error"
                            variant="tonal"
                            density="compact"
                            class="curriculum-detail__unit-files-error mb-3">
                            {{ selectedUnitFilesError }}
                            <template #append>
                                <v-btn
                                    icon="mdi-refresh"
                                    variant="text"
                                    size="x-small"
                                    title="Erneut laden"
                                    @click="loadSelectedUnitFiles" />
                            </template>
                        </v-alert>

                        <v-list
                            v-else-if="selectedUnitFiles.length"
                            bg-color="transparent"
                            density="compact"
                            aria-label="Materialdateien der ausgewählten Einheit"
                            class="curriculum-detail__unit-files-list pa-0 mb-3">
                            <v-list-item
                                v-for="file in selectedUnitFiles"
                                :key="file.id"
                                rounded="lg"
                                class="curriculum-detail__unit-file px-3">
                                <template #prepend>
                                    <v-icon size="18" color="primary" class="mr-2">
                                        {{ unitFileIcon(file) }}
                                    </v-icon>
                                </template>
                                <v-list-item-title class="curriculum-detail__unit-file-name">
                                    {{ file.name }}
                                </v-list-item-title>
                                <v-list-item-subtitle class="text-caption">
                                    {{ unitFileMeta(file) }}
                                </v-list-item-subtitle>
                                <template #append>
                                    <v-btn
                                        icon="mdi-eye-outline"
                                        variant="text"
                                        size="x-small"
                                        color="primary"
                                        title="Vorschau"
                                        aria-label="Vorschau"
                                        class="curriculum-detail__unit-file-preview"
                                        :href="unitFilePreviewUrl(file)"
                                        target="_blank" />
                                    <v-btn
                                        v-if="file.download_url"
                                        icon="mdi-download-outline"
                                        variant="text"
                                        size="x-small"
                                        color="primary"
                                        title="Herunterladen"
                                        :href="file.download_url"
                                        target="_blank" />
                                    <v-btn
                                        icon="mdi-pencil-outline"
                                        variant="text"
                                        size="x-small"
                                        color="primary"
                                        title="Materialdatei umbenennen"
                                        aria-label="Materialdatei umbenennen"
                                        class="curriculum-detail__unit-file-rename"
                                        :disabled="selectedUnitFileRenaming || selectedUnitFileDeleting || isPageActionLocked"
                                        @click="promptRenameSelectedUnitFile(file)" />
                                    <v-btn
                                        icon="mdi-delete-outline"
                                        variant="text"
                                        size="x-small"
                                        color="error"
                                        title="Materialdatei entfernen"
                                        aria-label="Materialdatei entfernen"
                                        class="curriculum-detail__unit-file-remove"
                                        :disabled="selectedUnitFileRenaming || selectedUnitFileDeleting || isPageActionLocked"
                                        @click="promptDeleteSelectedUnitFile(file)" />
                                </template>
                            </v-list-item>
                        </v-list>

                        <div v-else class="curriculum-detail__unit-files-empty mb-3">
                            Noch keine Lernmaterialien zugeordnet.
                        </div>

                        <v-divider class="mb-3" />
                        <div class="curriculum-detail__unit-actions-heading mb-2">Aktionen</div>
                        <v-list
                            bg-color="transparent"
                            density="compact"
                            aria-label="Aktionen für ausgewählte Einheit"
                            class="curriculum-detail__unit-action-list pa-0">
                            <v-list-item
                                prepend-icon="mdi-pencil-outline"
                                title="Ändern"
                                rounded="lg"
                                class="curriculum-detail__unit-action-edit"
                                :disabled="topicSaving || isPageActionLocked"
                                @click="editSelectedUnit" />
                            <v-list-item
                                prepend-icon="mdi-book-plus-outline"
                                title="Material hinzufügen"
                                rounded="lg"
                                class="curriculum-detail__unit-action-material"
                                :disabled="topicSaving || isPageActionLocked"
                                @click="openSelectedUnitMaterialDialog" />
                            <v-list-item
                                prepend-icon="mdi-presentation-play"
                                title="Erklärung hinzufügen"
                                class="curriculum-detail__unit-action-explanation"
                                rounded="lg"
                                :disabled="topicSaving || isPageActionLocked"
                                @click="openSelectedUnitMaterialDialog(true)" />
                            <v-list-item
                                prepend-icon="mdi-delete-outline"
                                title="Einheit löschen"
                                rounded="lg"
                                base-color="error"
                                class="curriculum-detail__unit-action-delete"
                                :disabled="topicSaving || isPageActionLocked"
                                @click="promptDeleteSelectedUnit" />
                        </v-list>
                    </div>
                </div>
            </v-sheet>

            <v-dialog
                v-model="notesDialogOpen"
                aria-labelledby="curriculum-notes-heading"
                content-class="curriculum-detail__notes-dialog"
                :persistent="notesSaving"
                scrollable
                @after-leave="$refs.notesButton?.$el.focus()">
                <v-card rounded="xl" :class="{ 'curriculum-detail-modal--v4': v4Layout }">
                    <v-card-title id="curriculum-notes-heading">Notizen</v-card-title>
                    <v-card-text class="curriculum-detail__notes-body">
                        <v-form class="curriculum-detail__notes-form" @submit.prevent="saveNotes">
                            <v-textarea
                                v-model="notes"
                                label="Notizen zum Curriculum"
                                variant="outlined"
                                density="comfortable"
                                rows="3"
                                no-resize
                                maxlength="10000"
                                :disabled="notesSaving"
                                :error-messages="notesError ? [notesError] : []"
                                class="curriculum-detail__notes" />
                            <v-btn
                                type="submit"
                                variant="tonal"
                                color="primary"
                                size="small"
                                class="text-none align-self-start"
                                :loading="notesSaving"
                                :disabled="!notesDirty || topicSaving || isPageActionLocked">
                                Notiz speichern
                            </v-btn>
                        </v-form>
                    </v-card-text>
                    <v-card-actions>
                        <v-spacer />
                        <v-btn variant="text" :disabled="notesSaving" @click="notesDialogOpen = false">Schließen</v-btn>
                    </v-card-actions>
                </v-card>
            </v-dialog>

            <v-dialog
                v-model="documentsDialogOpen"
                aria-labelledby="curriculum-documents-heading"
                max-width="640"
                eager
                scrollable
                @after-leave="$refs.attachmentsButton?.$el.focus()">
                <v-card rounded="xl" :class="{ 'curriculum-detail-modal--v4': v4Layout }">
                    <v-card-title id="curriculum-documents-heading">Anhänge</v-card-title>
                    <v-card-text>
                        <div v-if="docsLoading && !documents.length" class="text-center py-4">
                            <v-progress-circular indeterminate color="primary" size="24" aria-label="Anhänge werden geladen" />
                        </div>
                        <v-alert v-else-if="documentsLoadError" type="error" variant="tonal" density="compact" class="mb-3">
                            {{ documentsLoadError }}
                            <template #append>
                                <v-btn icon="mdi-refresh" variant="text" size="x-small" aria-label="Anhänge erneut laden" @click="loadDocuments" />
                            </template>
                        </v-alert>
                        <ul v-else-if="documents.length" class="curriculum-attachments__list mb-3">
                            <li v-for="doc in documents" :key="doc.id" class="curriculum-attachments__item">
                                <v-icon
                                    size="16"
                                    :color="doc.source_type === 'material' ? '#818cf8' : '#94a3b8'"
                                    class="mr-2 flex-shrink-0">
                                    {{ doc.source_type === 'material' ? 'mdi-package-variant-closed' : 'mdi-file-document-outline' }}
                                </v-icon>
                                <div class="curriculum-attachments__item-copy">
                                    <span class="curriculum-attachments__item-name">{{ doc.name }}</span>
                                    <span class="curriculum-attachments__item-subtitle">
                                        <template v-if="doc.source_type === 'material'">
                                            Material · {{ doc.selected_attachment_name || 'Kein Anhang ausgewählt' }}
                                        </template>
                                        <template v-else-if="doc.source_type === 'upload'">
                                            Hochgeladen<span v-if="doc.size_bytes"> · {{ formatBytes(doc.size_bytes) }}</span>
                                        </template>
                                    </span>
                                </div>
                                <v-btn
                                    v-if="doc.preview_url"
                                    icon="mdi-eye-outline"
                                    variant="text"
                                    size="x-small"
                                    color="primary"
                                    class="ml-1 flex-shrink-0"
                                    :disabled="isPageActionLocked"
                                    :href="doc.preview_url"
                                    target="_blank"
                                    rel="noopener"
                                    :aria-label="`Vorschau für ${doc.name} öffnen`"
                                    title="Vorschau" />
                                <v-btn
                                    v-if="doc.download_url"
                                    icon="mdi-download-outline"
                                    variant="text"
                                    size="x-small"
                                    color="primary"
                                    class="ml-1 flex-shrink-0"
                                    :disabled="isPageActionLocked"
                                    :href="doc.download_url"
                                    :aria-label="`${doc.name} herunterladen`"
                                    title="Herunterladen" />
                                <v-btn
                                    v-if="doc.source_type === 'material'"
                                    icon="mdi-paperclip"
                                    variant="text"
                                    size="x-small"
                                    color="primary"
                                    class="ml-1 flex-shrink-0"
                                    :disabled="isPageActionLocked"
                                    title="Anhang auswählen"
                                    :aria-label="`Anhang für ${doc.name} auswählen`"
                                    @click="openMaterialAttachmentDialog(doc)" />
                                <v-btn
                                    icon="mdi-close"
                                    variant="text"
                                    size="x-small"
                                    color="error"
                                    class="ml-auto flex-shrink-0"
                                    :disabled="isPageActionLocked"
                                    title="Entfernen"
                                    :aria-label="`${doc.name} entfernen`"
                                    @click="removeDocument(doc)" />
                            </li>
                        </ul>
                        <div v-else-if="!docsLoading" class="text-center py-3">
                            <v-icon size="32" color="#475569" class="mb-1">mdi-file-plus-outline</v-icon>
                            <div class="curriculum-attachments__empty text-caption">Noch keine Dateien angehängt.</div>
                        </div>

                        <v-divider class="my-2" style="border-color: rgba(148,163,184,0.12)" />

                        <div class="curriculum-attachments__actions">
                            <v-btn
                                v-if="!showUploadOptions"
                                variant="tonal"
                                color="primary"
                                size="small"
                                rounded="lg"
                                block
                                prepend-icon="mdi-plus"
                                class="text-none"
                                :disabled="isPageActionLocked"
                                @click="openDocumentUpload">
                                Dateien hinzufügen
                            </v-btn>

                            <div v-if="showUploadOptions" class="curriculum-attachments__upload-options">
                                <FileUpload
                                    :key="curriculum.id"
                                    :path="uploadCurriculumDocumentUrl"
                                    :file-label="true"
                                    :allow-multiple="true"
                                    @fileUploadFinished="loadDocuments"
                                    @error="documentUploadError = $event || 'Datei konnte nicht hochgeladen werden.'" />
                                <v-alert v-if="documentUploadError" type="error" variant="tonal" density="compact" class="mb-2">
                                    {{ documentUploadError }}
                                </v-alert>

                                <v-btn
                                    variant="text"
                                    size="x-small"
                                    color="secondary"
                                    class="text-none mt-1"
                                    block
                                    :disabled="isPageActionLocked"
                                    @click="showUploadOptions = false">
                                    Dateiauswahl schließen
                                </v-btn>
                            </div>
                        </div>
                    </v-card-text>
                    <v-card-actions>
                        <v-spacer />
                        <v-btn variant="text" @click="documentsDialogOpen = false">Schließen</v-btn>
                    </v-card-actions>
                </v-card>
            </v-dialog>

            <v-dialog v-model="materialDialogOpen" max-width="560" persistent>
                <v-card rounded="xl">
                    <v-card-title class="text-subtitle-1 d-flex align-center ga-2 pt-4 px-4">
                        <v-icon color="primary" size="22">mdi-package-variant-closed</v-icon>
                        Material auswählen
                    </v-card-title>
                    <v-card-text class="px-4">
                        <v-text-field
                            v-model="materialSearch"
                            label="Material suchen..."
                            variant="outlined"
                            density="compact"
                            hide-details
                            clearable
                            prepend-inner-icon="mdi-magnify"
                            class="mb-3"
                            @update:modelValue="searchMaterials" />
                        <div v-if="materialsLoading" class="text-center py-4">
                            <v-progress-circular indeterminate color="primary" size="24" />
                        </div>
                        <v-list v-else-if="materialResults.length" bg-color="transparent" density="compact" class="py-0" style="max-height: 320px; overflow-y: auto">
                            <v-list-item
                                v-for="card in materialResults"
                                :key="card.id"
                                class="curriculum-attachments__material-item mb-1 px-3"
                                rounded="lg"
                                @click="attachMaterial(card)">
                                <template #prepend>
                                    <v-icon size="18" color="#a5b4fc" class="mr-2">mdi-package-variant-closed</v-icon>
                                </template>
                                <v-list-item-title class="text-body-2">{{ card.title }}</v-list-item-title>
                                <v-list-item-subtitle class="text-caption">{{ materialPickerSubtitle(card) }}</v-list-item-subtitle>
                                <template #append>
                                    <v-chip
                                        v-if="materialFileAttachmentCount(card) > 0"
                                        size="x-small"
                                        color="primary"
                                        variant="tonal">
                                        {{ materialAttachmentCountLabel(card) }}
                                    </v-chip>
                                </template>
                            </v-list-item>
                        </v-list>
                        <div v-else class="text-center py-4 text-caption" style="color: #64748b">
                            Keine Materialien gefunden.
                        </div>
                    </v-card-text>
                    <v-card-actions class="px-4 pb-4">
                        <v-btn variant="tonal" :disabled="isPageActionLocked" @click="materialDialogOpen = false">Schließen</v-btn>
                    </v-card-actions>
                </v-card>
            </v-dialog>

            <v-dialog v-model="materialAttachmentDialogOpen" max-width="640" persistent>
                <v-card rounded="xl">
                    <v-card-title class="text-subtitle-1 d-flex align-center ga-2 pt-4 px-4">
                        <v-icon color="primary" size="22">mdi-paperclip</v-icon>
                        Anhang auswählen
                    </v-card-title>
                    <v-card-text class="px-4 pb-2">
                        <div class="text-body-2 mb-3" style="color: #475569">
                            {{ materialAttachmentDocument?.name || 'Material' }}
                        </div>
                        <div
                            v-if="materialAttachmentOptions.length > 1"
                            class="text-caption mb-3"
                            style="color: #475569">
                            Dieses Material hat mehrere Anhänge. Bitte den Anhang auswählen, der angezeigt werden soll.
                        </div>
                        <div v-if="materialAttachmentLoading" class="text-center py-6">
                            <v-progress-circular indeterminate color="primary" size="24" />
                        </div>
                        <div v-else-if="materialAttachmentError" class="text-caption py-4" style="color: #b91c1c">
                            {{ materialAttachmentError }}
                        </div>
                        <v-list
                            v-else-if="materialAttachmentOptions.length"
                            bg-color="transparent"
                            density="compact"
                            class="py-0"
                            style="max-height: 360px; overflow-y: auto">
                            <v-list-item
                                v-for="attachment in materialAttachmentOptions"
                                :key="attachment.id"
                                class="curriculum-attachments__material-item curriculum-attachments__attachment-item mb-1 px-3"
                                rounded="lg"
                                :active="selectedMaterialAttachmentId === attachment.id"
                                :disabled="savingMaterialAttachment"
                                @click="selectMaterialAttachment(attachment)">
                                <template #prepend>
                                    <v-icon size="18" color="#a5b4fc" class="mr-2">
                                        {{ attachment.mime_type?.startsWith('image/') ? 'mdi-file-image-outline' : 'mdi-file-document-outline' }}
                                    </v-icon>
                                </template>
                                <v-list-item-title class="text-body-2">{{ attachment.name }}</v-list-item-title>
                                <v-list-item-subtitle class="text-caption">
                                    {{ attachment.mime_type || 'Datei' }}<span v-if="attachment.size_bytes"> · {{ formatBytes(attachment.size_bytes) }}</span>
                                </v-list-item-subtitle>
                                <template #append>
                                    <v-icon v-if="selectedMaterialAttachmentId === attachment.id" size="18" color="primary">
                                        mdi-check-circle
                                    </v-icon>
                                </template>
                            </v-list-item>
                        </v-list>
                        <div v-else class="text-center py-6 text-caption" style="color: #64748b">
                            Dieses Material hat keine auswählbaren Anhänge.
                        </div>
                    </v-card-text>
                    <v-card-actions class="px-4 pb-4">
                        <v-btn variant="tonal" :disabled="savingMaterialAttachment" @click="closeMaterialAttachmentDialog">Schließen</v-btn>
                    </v-card-actions>
                </v-card>
            </v-dialog>

            <v-dialog
                v-model="printDialogOpen"
                aria-labelledby="curriculum-print-heading"
                max-width="480"
                :persistent="Boolean(printingCurriculumFormat)"
                @after-leave="$refs.printButton?.$el.focus()">
                <v-card rounded="xl" :class="{ 'curriculum-detail-modal--v4': v4Layout }">
                    <v-card-title id="curriculum-print-heading">Curriculum drucken</v-card-title>
                    <v-card-text>In welchem Format möchtest du das Curriculum herunterladen?</v-card-text>
                    <v-card-actions class="flex-wrap ga-2 px-4 pb-4">
                        <v-btn variant="text" :disabled="Boolean(printingCurriculumFormat)" @click="printDialogOpen = false">Abbrechen</v-btn>
                        <v-spacer />
                        <v-btn
                            variant="tonal"
                            prepend-icon="mdi-file-word-outline"
                            :loading="printingCurriculumFormat === 'docx'"
                            :disabled="Boolean(printingCurriculumFormat)"
                            @click="downloadCurriculumPrint('docx')">
                            Word
                        </v-btn>
                        <v-btn
                            color="primary"
                            variant="flat"
                            prepend-icon="mdi-file-pdf-box"
                            :loading="printingCurriculumFormat === 'pdf'"
                            :disabled="Boolean(printingCurriculumFormat)"
                            @click="downloadCurriculumPrint('pdf')">
                            PDF
                        </v-btn>
                    </v-card-actions>
                </v-card>
            </v-dialog>

            <v-dialog v-model="exportDialogOpen" max-width="560" :persistent="isExportingCurriculum">
                <v-card rounded="xl">
                    <v-card-title>Curriculum exportieren</v-card-title>
                    <v-card-text>
                        Sollen die zugeordneten Materialien mit exportiert werden?
                        <div class="text-body-2 mt-2">Mit Materialien werden auch Dateien und Links mitgenommen.</div>
                    </v-card-text>
                    <v-card-actions class="flex-wrap ga-2 px-4 pb-4">
                        <v-btn variant="text" :disabled="isExportingCurriculum" @click="exportDialogOpen = false">Abbrechen</v-btn>
                        <v-spacer />
                        <v-btn variant="tonal" :disabled="isExportingCurriculum" @click="exportCurriculum(false)">Ohne Materialien</v-btn>
                        <v-btn color="primary" variant="flat" :loading="isExportingCurriculum" :disabled="isExportingCurriculum" @click="exportCurriculum(true)">Mit Materialien</v-btn>
                    </v-card-actions>
                </v-card>
            </v-dialog>

            <v-dialog v-model="documentDeleteDialogOpen" max-width="420" persistent>
                <v-card rounded="xl">
                    <v-card-title class="text-subtitle-1 d-flex align-center ga-2 pt-4 px-4">
                        <v-icon color="error" size="20">mdi-delete-outline</v-icon>
                        Anhang entfernen
                    </v-card-title>
                    <v-card-text class="px-4 pb-2">
                        <div class="text-body-2" style="color: #475569">
                            Soll
                            <strong>{{ documentToDelete?.selected_attachment_name || documentToDelete?.name }}</strong>
                            wirklich aus dem Curriculum entfernt werden?
                        </div>
                    </v-card-text>
                    <v-card-actions class="px-4 pb-4">
                        <v-spacer />
                        <v-btn
                            variant="text"
                            color="secondary"
                            :disabled="documentDeleteLoading"
                            @click="closeDocumentDeleteDialog">
                            Abbrechen
                        </v-btn>
                        <v-btn
                            color="error"
                            variant="flat"
                            :loading="documentDeleteLoading"
                            @click="confirmDocumentDelete">
                            Entfernen
                        </v-btn>
                    </v-card-actions>
                </v-card>
            </v-dialog>
        </div>
    </div>
</template>

<script>
import { defineAsyncComponent } from 'vue'
import { mapState } from 'pinia'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useNotificationStore } from '@/stores/spa/NotificationStore'
import FileUpload from '@/pages/components/FileUpload.vue'
import { update as updateCurriculum } from '@/actions/App/Http/Controllers/Admin/Teaching/CurriculumController'
import { upload as uploadCurriculumDocument } from '@/actions/App/Http/Controllers/Admin/Teaching/CurriculumDocumentController'
import {
    json as curriculumExport,
    pdf as curriculumPdf,
    word as curriculumWord,
} from '@/actions/App/Http/Controllers/Admin/Teaching/CurriculumExportController'

const CurriculumUnitFilesDialog = defineAsyncComponent(() => import('@/pages/admin/teaching/curricula/CurriculumUnitFilesDialog.vue'))

const DAY_NAMES_SHORT = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So']
const CURRICULUM_CARD_WIDTH_STORAGE_PREFIX = 'schooltool.admin.teaching.curriculum-card-width.user'
const MONTH_NAMES = [
    'Jänner', 'Februar', 'März', 'April', 'Mai', 'Juni',
    'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember',
]
export default {
    name: 'CurriculumDetail',
    components: { CurriculumUnitFilesDialog, FileUpload },
    props: {
        curriculum: { type: Object, required: true },
        v4Layout: Boolean,
    },
    emits: ['back', 'updated'],

    mounted() {
        this.restoreCurriculumCardWidth()
        this.loadDocuments()
    },

    beforeUnmount() {
        if (this._materialSearchTimer) {
            clearTimeout(this._materialSearchTimer)
        }

        if (this._contentMaterialSearchTimer) {
            clearTimeout(this._contentMaterialSearchTimer)
        }
    },

    data() {
        const adminStore = useAdminStore()
        const sy = adminStore.config?.selected_schoolyear
        let initYear
        if (sy?.from) {
            const y = parseInt(sy.from.substring(0, 4), 10)
            initYear = Number.isFinite(y) ? y : null
        }
        if (!initYear) {
            const now = new Date()
            initYear = now.getMonth() >= 8 ? now.getFullYear() : now.getFullYear() - 1
        }
        return {
            selectedHalf: 'first',
            selectedYear: initYear,
            weekDisplayMode: 'days',
            isExportingCurriculum: false,
            exportDialogOpen: false,
            printDialogOpen: false,
            printingCurriculumFormat: null,
            curriculumStatusSaving: false,
            curriculumContentCopyDialogOpen: false,
            curriculumContentSources: [],
            selectedCurriculumContentSourceId: null,
            selectedCurriculumContentTopicIds: [],
            curriculumContentCopyError: null,
            isLoadingCurriculumContentSources: false,
            isCopyingCurriculumContent: false,
            collapseFullMonths: true,
            manualMonthCollapseStates: {},
            selectedTopicId: null,
            topicDrag: null,
            unitDrag: null,
            selectedUnitTopicId: null,
            selectedUnitId: null,
            unitFilesDialogOpen: false,
            unitFilesExplanationMode: false,
            unitFileCounts: {},
            selectedUnitFiles: [],
            selectedUnitFilesLoading: false,
            selectedUnitFilesError: '',
            selectedUnitFileToRename: null,
            selectedUnitFileRenameName: '',
            selectedUnitFileRenameExtension: '',
            selectedUnitFileRenaming: false,
            selectedUnitFileRenameError: '',
            selectedUnitFileToDelete: null,
            selectedUnitFileDeleting: false,
            selectedUnitFileDeleteError: '',
            documentsDialogOpen: false,
            documents: [],
            docsLoading: false,
            documentsLoadError: '',
            documentsRequestId: 0,
            documentUploadError: '',
            notesDialogOpen: false,
            notesDraft: null,
            notesSaving: false,
            notesError: '',
            contentMaterialDialogOpen: false,
            contentMaterialDialogMode: 'search',
            contentMaterialTarget: null,
            contentMaterialSearch: '',
            contentMaterialResults: [],
            contentMaterialsLoading: false,
            _contentMaterialSearchTimer: null,
            contentMaterialClassificationTree: [],
            sharedMaterialClassificationTree: [],
            contentMaterialClassificationLoading: false,
            selectedContentMaterialSource: null,
            selectedContentMaterialSubject: null,
            selectedContentMaterialTopic: null,
            selectedContentMaterialUnit: null,
            contentMaterialWorkspaceResults: [],
            contentMaterialWorkspaceLoading: false,
            contentMaterialWorkspaceError: null,
            contentMaterialPreviewCard: null,
            contentMaterialPreviewAttachmentId: null,
            contentMaterialPreviewDialogOpen: false,
            contentMaterialPreviewFullscreen: true,
            attachedMaterialDialogOpen: false,
            attachedMaterialDialogLoading: false,
            attachedMaterialDialogError: null,
            materialDialogOpen: false,
            materialAttachmentDialogOpen: false,
            materialAttachmentDocument: null,
            materialAttachmentOptions: [],
            materialAttachmentLoading: false,
            materialAttachmentError: null,
            savingMaterialAttachment: false,
            selectedMaterialAttachmentId: null,
            materialSearch: '',
            materialResults: [],
            materialsLoading: false,
            _materialSearchTimer: null,
            showUploadOptions: false,
            topicSaving: false,
            topicFormError: null,
            showTopicForm: false,
            unitFormError: null,
            showUnitFormForTopicId: null,
            activeTopicAssignmentId: null,
            activeTopicAssignmentUnitId: null,
            activeTopicAssignmentType: null,
            contentDeleteDialogOpen: false,
            contentToDelete: null,
            overloadedMonthShiftDialogOpen: false,
            overloadedMonthShiftMonthKey: null,
            overloadedMonthShiftSaving: false,
            documentDeleteDialogOpen: false,
            documentDeleteLoading: false,
            documentToDelete: null,
            curriculumContentWidthPercent: 64,
            curriculumCardResizePointerId: null,
            isCurriculumCardResizing: false,
            topicForm: {
                id: null,
                title: '',
            },
            unitForm: {
                topicId: null,
                id: null,
                title: '',
            },
        }
    },

    watch: {
        'curriculum.unit_file_counts': {
            immediate: true,
            deep: true,
            handler(counts) {
                this.unitFileCounts = this.normalizeUnitFileCounts(counts)
            },
        },
        'curriculum.id'() {
            this.selectedTopicId = null
            this.topicDrag = null
            this.unitDrag = null
            this.setSelectedUnit(null, null)
            this.manualMonthCollapseStates = {}
            this.documentsDialogOpen = false
            this.documents = []
            this.showUploadOptions = false
            this.notesDialogOpen = false
            this.notesDraft = null
            this.notesSaving = false
            this.notesError = ''
            this.curriculumContentCopyDialogOpen = false
            this.curriculumContentSources = []
            this.selectedCurriculumContentSourceId = null
            this.selectedCurriculumContentTopicIds = []
            this.curriculumContentCopyError = null
            this.loadDocuments()
        },
        'config.user.id'() {
            this.restoreCurriculumCardWidth()
        },
        selectedCurriculumContentSourceId() {
            this.selectedCurriculumContentTopicIds = []
            this.curriculumContentCopyError = null
        },
    },

    computed: {
        ...mapState(useAdminStore, ['config']),

        uploadCurriculumDocumentUrl() {
            return uploadCurriculumDocument.url(this.curriculum.id)
        },

        notes: {
            get() {
                return this.notesDraft ?? this.curriculum.notes ?? ''
            },
            set(value) {
                this.notesDraft = value ?? ''
                this.notesError = ''
            },
        },

        notesDirty() {
            return this.notes.trim() !== (this.curriculum.notes ?? '')
        },

        savedNotesPreview() {
            return (this.curriculum.notes ?? '').trim()
        },

        canPreviewSavedNotes() {
            return this.v4Layout && this.savedNotesPreview !== '' && !this.notesDialogOpen && !this.isPageActionLocked
        },

        curriculumBodyStyle() {
            if (!this.selectedUnit) {
                return { gridTemplateColumns: 'minmax(0, 1fr)' }
            }

            const contentWidth = Math.min(80, Math.max(20, Number(this.curriculumContentWidthPercent) || 64))

            return {
                gridTemplateColumns: this.v4Layout
                    ? `minmax(0, ${contentWidth}fr) 36px minmax(0, ${100 - contentWidth}fr)`
                    : `${contentWidth}fr 36px ${100 - contentWidth}fr`,
            }
        },

        curriculumCardWidthStorageKey() {
            const userId = Number(this.config?.user?.id)

            return Number.isInteger(userId) && userId > 0
                ? `${CURRICULUM_CARD_WIDTH_STORAGE_PREFIX}.${userId}`
                : null
        },


        hasMaterialsAccess() {
            const roles = Array.isArray(this.config?.roles) ? this.config.roles : []
            return ['super_admin', 'admin', 'materials_admin', 'materials_moderator'].some((r) => roles.includes(r))
        },


        curriculumTopics() {
            return (Array.isArray(this.curriculum.topics) ? this.curriculum.topics : [])
                .map((topic, index) => this.normalizeTopic(topic, index))
        },

        curriculumUnitCount() {
            return this.curriculumTopics.reduce((total, topic) => total + topic.units.length, 0)
        },

        isCurriculumEmpty() {
            return this.curriculumTopics.length === 0
        },

        curriculumIsFinished() {
            return Boolean(this.curriculum.is_finished)
        },

        curriculumStatusLabel() {
            return this.curriculumIsFinished ? 'Fertig' : 'In Arbeit'
        },

        curriculumContentSourceOptions() {
            return this.curriculumContentSources.map((curriculum) => {
                const topics = Array.isArray(curriculum?.topics) ? curriculum.topics : []
                const unitCount = topics.reduce(
                    (total, topic) => total + (Array.isArray(topic?.units) ? topic.units.length : 0),
                    0,
                )
                const topicLabel = topics.length === 1 ? 'Thema' : 'Themen'
                const unitLabel = unitCount === 1 ? 'Einheit' : 'Einheiten'

                return {
                    title: `${curriculum.title} (${topics.length} ${topicLabel} · ${unitCount} ${unitLabel})`,
                    value: Number(curriculum.id),
                }
            })
        },

        selectedCurriculumContentSource() {
            return this.curriculumContentSources.find(
                (curriculum) => Number(curriculum?.id) === Number(this.selectedCurriculumContentSourceId),
            ) || null
        },

        curriculumContentSourceTopics() {
            const topics = Array.isArray(this.selectedCurriculumContentSource?.topics)
                ? this.selectedCurriculumContentSource.topics
                : []

            return topics.map((topic, index) => ({
                id: String(topic?.id ?? index),
                title: String(topic?.title ?? '').trim() || `Thema ${index + 1}`,
                unitCount: Array.isArray(topic?.units) ? topic.units.length : 0,
            }))
        },

        allCurriculumContentTopicsSelected() {
            return this.curriculumContentSourceTopics.length > 0
                && this.selectedCurriculumContentTopicIds.length === this.curriculumContentSourceTopics.length
        },

        someCurriculumContentTopicsSelected() {
            return this.selectedCurriculumContentTopicIds.length > 0 && !this.allCurriculumContentTopicsSelected
        },

        curriculumScopeLabel() {
            return (this.curriculum.semester_count ?? 2) === 1 ? 'Ganzes Semester' : 'Ganzes Jahr'
        },

        assignableMonths() {
            return this.visibleMonths.map((month) => ({
                assignmentKey: month.assignmentKey,
                name: `${month.name} ${month.year}`,
            }))
        },

        monthWeekCountOptions() {
            return [1, 2, 3, 4, 0]
        },

        isEditingTopic() {
            return this.showTopicForm && this.topicForm.id !== null
        },

        isEditingTopicDates() {
            return this.activeTopicAssignmentId !== null && this.activeTopicAssignmentUnitId === null
        },

        isEditingUnit() {
            return this.showUnitFormForTopicId !== null && this.unitForm.id !== null
        },

        isEditingUnitDates() {
            return this.activeTopicAssignmentUnitId !== null
        },

        showUnitForm: {
            get() {
                return this.showUnitFormForTopicId !== null
            },
            set(value) {
                if (!value && this.showUnitFormForTopicId !== null) {
                    this.cancelUnitForm()
                }
            },
        },

        isPageActionLocked() {
            return this.isEditingTopic
                || this.isEditingUnit
                || this.activeTopicAssignmentId !== null
                || this.isCopyingCurriculumContent
                || this.curriculumStatusSaving
                || this.notesSaving
        },

        showWeekdays() {
            return this.weekDisplayMode === 'days'
        },

        isCompactWeekView() {
            return !this.showWeekdays
        },

        activeTopicAssignmentTopic() {
            if (!this.activeTopicAssignmentId) return null

            return this.curriculumTopics.find((topic) => topic.id === this.activeTopicAssignmentId) ?? null
        },

        activeTopicAssignmentUnit() {
            if (!this.activeTopicAssignmentTopic || !this.activeTopicAssignmentUnitId) return null

            return this.activeTopicAssignmentTopic.units.find((unit) => unit.id === this.activeTopicAssignmentUnitId) ?? null
        },

        activeAssignmentItem() {
            return this.activeTopicAssignmentUnit ?? this.activeTopicAssignmentTopic
        },

        selectedTopicIndex() {
            return this.curriculumTopics.findIndex((topic) => topic.id === this.selectedTopicId)
        },

        selectedTopic() {
            return this.curriculumTopics[this.selectedTopicIndex] ?? null
        },

        canReorderTopics() {
            return this.v4Layout && !this.selectedTopic && !this.topicSaving
                && !this.isPageActionLocked && this.curriculumTopics.length > 1
        },

        canReorderUnits() {
            return !this.topicSaving && !this.isPageActionLocked && (this.selectedTopic?.units.length ?? 0) > 1
        },

        openedTopicFiles() {
            return this.curriculum.unit_files?.[this.selectedTopic?.id] ?? {}
        },

        selectedUnit() {
            if (!this.selectedTopic || this.selectedUnitTopicId !== this.selectedTopic.id || !this.selectedUnitId) {
                return null
            }

            return this.selectedTopic.units.find((unit) => unit.id === this.selectedUnitId) ?? null
        },

        selectedUnitFilesEndpoint() {
            if (!this.selectedTopic || !this.selectedUnit) return null

            return `/api/admin/teaching/curricula/${this.curriculum.id}/topics/`
                + `${encodeURIComponent(this.selectedTopic.id)}/units/${encodeURIComponent(this.selectedUnit.id)}/files`
        },

        selectedAssignmentItems() {
            if (this.selectedUnit) {
                return [this.selectedUnit]
            }

            if (this.selectedTopic) {
                return [this.selectedTopic, ...this.selectedTopic.units]
            }

            return []
        },

        highlightedAssignmentItems() {
            return this.activeAssignmentItem ? [this.activeAssignmentItem] : this.selectedAssignmentItems
        },

        highlightedTopic() {
            return this.activeTopicAssignmentTopic ?? this.selectedTopic
        },

        highlightedTopicAccentColor() {
            if (!this.highlightedTopic) {
                return null
            }

            const topicIndex = this.curriculumTopics.findIndex((topic) => topic.id === this.highlightedTopic.id)

            if (topicIndex === -1) {
                return null
            }

            return `hsl(${this.topicHue(topicIndex)}, 70%, 48%)`
        },

        calendarHighlightStyle() {
            return this.highlightedTopicAccentColor
                ? { '--calendar-highlight-accent': this.highlightedTopicAccentColor }
                : {}
        },

        activeAssignmentItemLabel() {
            return this.activeTopicAssignmentUnit ? 'Einheit' : 'Thema'
        },

        contentMaterialDialogTarget() {
            if (
                this.contentMaterialTarget?.type !== 'unit'
                || !this.contentMaterialTarget.topicId
                || !this.contentMaterialTarget.unitId
            ) {
                return null
            }

            return this.findUnit(this.contentMaterialTarget.topicId, this.contentMaterialTarget.unitId)
        },

        contentMaterialDialogLabel() {
            return 'der Einheit'
        },

        contentMaterialDialogTitle() {
            return this.contentMaterialDialogTarget?.title || 'Inhalt'
        },

        contentMaterialTopicOptions() {
            return Array.isArray(this.selectedContentMaterialSubject?.topics)
                ? this.selectedContentMaterialSubject.topics
                : []
        },

        activeClassificationTree() {
            if (this.contentMaterialDialogMode === 'shared') {
                return this.selectedContentMaterialSource?.subjects || []
            }
            return this.contentMaterialClassificationTree
        },

        contentMaterialTopicSelectOptions() {
            if (!this.selectedContentMaterialSubject) {
                return []
            }

            return [
                { id: null, name: 'Alle Themen' },
                ...this.contentMaterialTopicOptions,
            ]
        },

        contentMaterialUnitOptions() {
            return Array.isArray(this.selectedContentMaterialTopic?.units)
                ? this.selectedContentMaterialTopic.units
                : []
        },

        contentMaterialUnitSelectOptions() {
            if (!this.selectedContentMaterialTopic) {
                return []
            }

            return [
                { id: null, name: 'Alle Einheiten' },
                ...this.contentMaterialUnitOptions,
            ]
        },

        contentMaterialWorkspaceSelectionLabel() {
            const parts = []

            if (this.contentMaterialDialogMode === 'shared' && this.selectedContentMaterialSource?.user_name) {
                parts.push(this.selectedContentMaterialSource.user_name)
            }

            if (this.selectedContentMaterialSubject?.name) {
                parts.push(this.selectedContentMaterialSubject.name)
            }

            if (this.selectedContentMaterialTopic?.name) {
                parts.push(this.selectedContentMaterialTopic.name)
            }

            if (this.selectedContentMaterialUnit?.name) {
                parts.push(this.selectedContentMaterialUnit.name)
            }

            if (parts.length) {
                return parts.join(' · ')
            }

            if (this.contentMaterialClassificationLoading) {
                return 'Wird geladen...'
            }

            if (this.contentMaterialDialogMode === 'shared') {
                return 'Bitte zuerst eine Quelle wählen.'
            }

            return 'Bitte zuerst ein Fach auswählen.'
        },

        contentMaterialWorkspaceResultSummary() {
            if (!this.selectedContentMaterialSubject) {
                return 'Noch keine Auswahl'
            }

            if (this.contentMaterialWorkspaceLoading) {
                return 'Wird geladen...'
            }

            return `${this.contentMaterialWorkspaceResults.length} Material${this.contentMaterialWorkspaceResults.length === 1 ? '' : 'ien'}`
        },

        contentMaterialPreviewAttachments() {
            return Array.isArray(this.contentMaterialPreviewCard?.attachments)
                ? this.contentMaterialPreviewCard.attachments
                : []
        },

        contentMaterialPreviewAttachment() {
            if (!this.contentMaterialPreviewAttachments.length || !this.contentMaterialPreviewAttachmentId) {
                return null
            }

            return this.contentMaterialPreviewAttachments.find((attachment) => attachment.id === this.contentMaterialPreviewAttachmentId)
                || null
        },

        contentMaterialPreviewUrl() {
            return this.contentMaterialPreviewAttachment?.preview_url || this.contentMaterialPreviewAttachment?.download_url || null
        },

        contentMaterialPreviewDownloadUrl() {
            return this.contentMaterialPreviewAttachment?.download_url || null
        },

        contentMaterialPreviewIsImage() {
            const mime = String(this.contentMaterialPreviewAttachment?.mime_type || '').toLowerCase()
            return mime.startsWith('image/')
        },

        contentMaterialPreviewUsesIframe() {
            return Boolean(this.contentMaterialPreviewUrl) && !this.contentMaterialPreviewIsImage
        },

        allMonths() {
            const months = []
            const startYear = this.selectedYear
            // September (8) to July (6) next year
            const monthSequence = [
                { m: 8, y: startYear },     // Sep
                { m: 9, y: startYear },      // Okt
                { m: 10, y: startYear },     // Nov
                { m: 11, y: startYear },     // Dez
                { m: 0, y: startYear + 1 },  // Jan
                { m: 1, y: startYear + 1 },  // Feb
                { m: 2, y: startYear + 1 },  // Mar
                { m: 3, y: startYear + 1 },  // Apr
                { m: 4, y: startYear + 1 },  // Mai
                { m: 5, y: startYear + 1 },  // Jun
                { m: 6, y: startYear + 1 },  // Jul
            ]

            const today = new Date()
            today.setHours(0, 0, 0, 0)

            for (const entry of monthSequence) {
                const weeks = this.buildWeeks(entry.y, entry.m, today)
                months.push({
                    key: `${entry.y}-${entry.m}`,
                    assignmentKey: this.formatMonthKey(entry.y, entry.m),
                    name: MONTH_NAMES[entry.m],
                    year: entry.y,
                    month: entry.m,
                    weeks,
                })
            }
            return months
        },

        visibleMonths() {
            const semCount = this.curriculum.semester_count ?? 2
            if (semCount === 2) return this.allMonths

            // 1 semester: first half = Sep-Feb (indices 0-5), second half = Feb-Jul (indices 5-10)
            if (this.selectedHalf === 'first') {
                return this.allMonths.slice(0, 6)
            }
            return this.allMonths.slice(5, 11)
        },

    },

    methods: {
        leaveCurriculum() {
            this.$emit('back')
        },
        async openCurriculumContentCopyDialog() {
            if (!this.isCurriculumEmpty || this.isPageActionLocked) return

            this.curriculumContentCopyDialogOpen = true
            this.selectedCurriculumContentSourceId = null
            this.selectedCurriculumContentTopicIds = []
            this.curriculumContentCopyError = null
            await this.loadCurriculumContentSources()
        },
        closeCurriculumContentCopyDialog() {
            if (this.isCopyingCurriculumContent) return

            this.curriculumContentCopyDialogOpen = false
            this.selectedCurriculumContentSourceId = null
            this.selectedCurriculumContentTopicIds = []
            this.curriculumContentCopyError = null
        },
        submitCurriculumContentCopyDialog() {
            if (
                !this.selectedCurriculumContentSourceId
                || !this.selectedCurriculumContentTopicIds.length
                || this.isLoadingCurriculumContentSources
                || this.isCopyingCurriculumContent
            ) return

            this.copyCurriculumContent()
        },
        toggleAllCurriculumContentTopics(shouldSelect) {
            this.selectedCurriculumContentTopicIds = shouldSelect
                ? this.curriculumContentSourceTopics.map((topic) => topic.id)
                : []
        },
        async loadCurriculumContentSources() {
            this.isLoadingCurriculumContentSources = true
            this.curriculumContentCopyError = null

            try {
                const response = await axios.get('/api/admin/teaching/curricula', {
                    params: {
                        page: 1,
                        per_page: 100,
                    },
                })
                this.curriculumContentSources = (Array.isArray(response.data?.data) ? response.data.data : [])
                    .filter((curriculum) => (
                        Number(curriculum?.id) !== Number(this.curriculum.id)
                        && Array.isArray(curriculum?.topics)
                        && curriculum.topics.length > 0
                    ))

                if (!this.curriculumContentSources.length) {
                    this.curriculumContentCopyError = 'Es ist kein anderes Curriculum mit Inhalten verfügbar.'
                }
            } catch (error) {
                this.curriculumContentSources = []
                this.curriculumContentCopyError = error.response?.data?.message
                    || 'Curricula konnten nicht geladen werden.'
            } finally {
                this.isLoadingCurriculumContentSources = false
            }
        },
        async copyCurriculumContent() {
            if (this.isCopyingCurriculumContent) return

            if (!this.isCurriculumEmpty) {
                this.curriculumContentCopyError = 'Inhalte können nur in ein leeres Curriculum übernommen werden.'
                return
            }

            if (!this.selectedCurriculumContentSourceId) {
                this.curriculumContentCopyError = 'Bitte ein Curriculum auswählen.'
                return
            }

            if (!this.selectedCurriculumContentTopicIds.length) {
                this.curriculumContentCopyError = 'Bitte mindestens ein Thema auswählen.'
                return
            }

            this.isCopyingCurriculumContent = true
            this.curriculumContentCopyError = null

            try {
                const response = await axios.post(
                    `/api/admin/teaching/curricula/${this.curriculum.id}/copy-content`,
                    {
                        source_curriculum_id: this.selectedCurriculumContentSourceId,
                        selected_topic_ids: this.selectedCurriculumContentTopicIds,
                    },
                )
                const updatedCurriculum = response.data?.data

                if (!updatedCurriculum) {
                    this.curriculumContentCopyError = 'Curriculuminhalte konnten nicht übernommen werden.'
                    return
                }

                this.curriculumContentCopyDialogOpen = false
                this.selectedCurriculumContentSourceId = null
                this.selectedCurriculumContentTopicIds = []
                this.$emit('updated', updatedCurriculum)
                useNotificationStore().notify({
                    message: 'Curriculuminhalte wurden übernommen.',
                    type: 'success',
                    timeout: 2200,
                })
            } catch (error) {
                const validationErrors = error.response?.data?.errors || {}
                const firstValidationMessage = Object.values(validationErrors)
                    .flat()
                    .find((message) => typeof message === 'string')

                this.curriculumContentCopyError = firstValidationMessage
                    || error.response?.data?.message
                    || 'Curriculuminhalte konnten nicht übernommen werden.'
            } finally {
                this.isCopyingCurriculumContent = false
            }
        },
        restoreCurriculumCardWidth() {
            this.curriculumContentWidthPercent = 64

            if (!this.curriculumCardWidthStorageKey) return

            try {
                const savedWidth = Number(window.localStorage.getItem(this.curriculumCardWidthStorageKey))

                if (Number.isFinite(savedWidth) && savedWidth >= 20 && savedWidth <= 80) {
                    this.curriculumContentWidthPercent = savedWidth
                }
            } catch {
                // Keep the default width when browser storage is unavailable.
            }
        },
        persistCurriculumCardWidth() {
            if (!this.curriculumCardWidthStorageKey) return

            try {
                window.localStorage.setItem(
                    this.curriculumCardWidthStorageKey,
                    String(Math.round(this.curriculumContentWidthPercent * 100) / 100),
                )
            } catch {
                // The current layout remains usable when browser storage is unavailable.
            }
        },
        curriculumCardResizeBounds(containerWidth) {
            const availableWidth = Math.max(Number(containerWidth) - 52, 1)
            const minimumContentWidth = Math.min(320, availableWidth / 2)
            const minimumDocumentWidth = Math.min(280, availableWidth / 2)

            return {
                availableWidth,
                maximumPercent: Math.max(50, 100 - ((minimumDocumentWidth / availableWidth) * 100)),
                minimumPercent: Math.min(50, (minimumContentWidth / availableWidth) * 100),
            }
        },
        startCurriculumCardResize(event) {
            if (event.pointerType === 'mouse' && event.button !== 0) return

            this.curriculumCardResizePointerId = event.pointerId
            this.isCurriculumCardResizing = true
            event.currentTarget?.setPointerCapture?.(event.pointerId)
            this.resizeCurriculumCards(event)
        },
        resizeCurriculumCards(event) {
            if (!this.isCurriculumCardResizing || event.pointerId !== this.curriculumCardResizePointerId) return

            const curriculumBody = this.$refs.curriculumBody
            if (!curriculumBody) return

            const bounds = curriculumBody.getBoundingClientRect()
            const resizeBounds = this.curriculumCardResizeBounds(bounds.width)
            const contentWidth = event.clientX - bounds.left - 26
            const requestedPercent = (contentWidth / resizeBounds.availableWidth) * 100

            this.curriculumContentWidthPercent = Math.min(
                resizeBounds.maximumPercent,
                Math.max(resizeBounds.minimumPercent, requestedPercent),
            )
        },
        stopCurriculumCardResize(event) {
            if (event.pointerId !== this.curriculumCardResizePointerId) return

            event.currentTarget?.releasePointerCapture?.(event.pointerId)
            this.curriculumCardResizePointerId = null
            this.isCurriculumCardResizing = false
            this.persistCurriculumCardWidth()
        },
        adjustCurriculumCardWidth(change) {
            const curriculumBody = this.$refs.curriculumBody
            const resizeBounds = this.curriculumCardResizeBounds(curriculumBody?.getBoundingClientRect?.().width || 1200)

            this.curriculumContentWidthPercent = Math.min(
                resizeBounds.maximumPercent,
                Math.max(resizeBounds.minimumPercent, this.curriculumContentWidthPercent + change),
            )
            this.persistCurriculumCardWidth()
        },
        resetCurriculumCardWidth() {
            this.curriculumContentWidthPercent = 64
            this.persistCurriculumCardWidth()
        },
        newTopicForm(topic = null) {
            return {
                id: topic?.id || null,
                title: topic?.title || '',
            }
        },

        newUnitForm(topicId = null, unit = null) {
            return {
                topicId,
                id: unit?.id || null,
                title: unit?.title || '',
                is_exam: Boolean(unit?.is_exam),
            }
        },

        normalizeAssignmentEntry(entry = null, index = 0, prefix = 'entry') {
            const normalizedEntry = entry && typeof entry === 'object' ? entry : {}
            const assignmentType = ['none', 'all_weeks', 'month', 'weeks'].includes(normalizedEntry.assignment_type)
                ? normalizedEntry.assignment_type
                : 'none'
            const monthKeys = [...new Set(
                (
                    Array.isArray(normalizedEntry.month_keys)
                        ? normalizedEntry.month_keys
                        : [normalizedEntry.month_key]
                )
                    .filter(Boolean)
                    .map((monthKey) => this.normalizeMonthAssignmentKey(monthKey))
                    .filter(Boolean)
            )].sort()
            const weekKeys = [...new Set(
                (Array.isArray(normalizedEntry.week_keys) ? normalizedEntry.week_keys : [])
                    .filter(Boolean)
                    .map((weekKey) => this.normalizeWeekAssignmentKey(weekKey))
                    .filter(Boolean)
            )].sort()
            const monthWeekCounts = this.normalizeMonthWeekCounts(normalizedEntry.month_week_counts, monthKeys)

            return {
                id: normalizedEntry.id || `${prefix}-${index}`,
                title: typeof normalizedEntry.title === 'string' ? normalizedEntry.title.trim() : '',
                assignment_type: assignmentType,
                month_key: assignmentType === 'month' ? (monthKeys[0] ?? null) : null,
                month_keys: assignmentType === 'month' ? monthKeys : [],
                month_week_counts: assignmentType === 'month' ? monthWeekCounts : {},
                week_keys: assignmentType === 'weeks' ? weekKeys : [],
            }
        },

        normalizeMonthWeekCounts(monthWeekCounts = {}, monthKeys = []) {
            const selectedMonthKeys = (Array.isArray(monthKeys) ? monthKeys : [])
                .map((monthKey) => this.normalizeMonthAssignmentKey(monthKey))
                .filter(Boolean)

            return selectedMonthKeys.reduce((normalizedMonthWeekCounts, monthKey) => {
                const normalizedWeeks = Number.parseInt(monthWeekCounts?.[monthKey] ?? 1, 10)

                return {
                    ...normalizedMonthWeekCounts,
                    [monthKey]: Number.isFinite(normalizedWeeks) && normalizedWeeks >= 0 && normalizedWeeks <= 4
                        ? normalizedWeeks
                        : 1,
                }
            }, {})
        },

        normalizeAttachedMaterial(material = null) {
            const normalizedMaterial = material && typeof material === 'object' ? material : {}
            const id = Number(normalizedMaterial.id ?? 0)
            const title = typeof normalizedMaterial.title === 'string' ? normalizedMaterial.title.trim() : ''
            const subject = typeof normalizedMaterial.subject === 'string' ? normalizedMaterial.subject.trim() : ''
            const topic = typeof normalizedMaterial.topic === 'string'
                ? normalizedMaterial.topic.trim()
                : (typeof normalizedMaterial.area === 'string' ? normalizedMaterial.area.trim() : '')
            const unit = typeof normalizedMaterial.unit === 'string' ? normalizedMaterial.unit.trim() : ''
            const type = typeof normalizedMaterial.type === 'string' ? normalizedMaterial.type.trim() : ''
            const status = typeof normalizedMaterial.status === 'string' ? normalizedMaterial.status.trim() : ''
            const attachmentsCount = Number(normalizedMaterial.attachments_count ?? 0)
            const sourceSchoolId = Number(normalizedMaterial.source_school_id ?? normalizedMaterial.school_id ?? 0)
            const sourceUserId = Number(normalizedMaterial.source_user_id ?? normalizedMaterial.user_id ?? 0)
            const sourceSchoolLabel = typeof normalizedMaterial.source_school_label === 'string'
                ? normalizedMaterial.source_school_label.trim()
                : ''
            const sourceUserLabel = typeof normalizedMaterial.source_user_label === 'string'
                ? normalizedMaterial.source_user_label.trim()
                : ''

            return {
                id: Number.isFinite(id) && id > 0 ? id : null,
                title,
                subject,
                topic,
                unit,
                type,
                status,
                attachments_count: Number.isFinite(attachmentsCount) && attachmentsCount > 0 ? attachmentsCount : 0,
                source_school_id: Number.isFinite(sourceSchoolId) && sourceSchoolId > 0 ? sourceSchoolId : null,
                source_school_label: sourceSchoolLabel,
                source_user_id: Number.isFinite(sourceUserId) && sourceUserId > 0 ? sourceUserId : null,
                source_user_label: sourceUserLabel,
                is_hopper_material: Boolean(normalizedMaterial.is_hopper_material),
                is_shared_material: Boolean(normalizedMaterial.is_shared_material),
                shared_rule_id: Number.isFinite(Number(normalizedMaterial.shared_rule_id ?? 0)) && Number(normalizedMaterial.shared_rule_id ?? 0) > 0
                    ? Number(normalizedMaterial.shared_rule_id)
                    : null,
                attachments: (Array.isArray(normalizedMaterial.attachments) ? normalizedMaterial.attachments : [])
                    .map((attachment) => this.normalizeMaterialPreviewAttachment(attachment))
                    .filter((attachment) => attachment.id),
            }
        },

        normalizeMaterialPreviewAttachment(attachment = null) {
            const normalizedAttachment = attachment && typeof attachment === 'object' ? attachment : {}
            const id = Number(normalizedAttachment.id ?? 0)
            const mimeType = typeof normalizedAttachment.mime_type === 'string' ? normalizedAttachment.mime_type.trim() : ''
            const sizeBytes = Number(normalizedAttachment.size_bytes ?? 0)

            return {
                id: Number.isFinite(id) && id > 0 ? id : null,
                name: typeof normalizedAttachment.name === 'string' ? normalizedAttachment.name.trim() : 'Anhang',
                mime_type: mimeType,
                size_bytes: Number.isFinite(sizeBytes) && sizeBytes > 0 ? sizeBytes : null,
                preview_url: Number.isFinite(id) && id > 0
                    ? `/api/admin/teaching/curricula/${this.curriculum.id}/materials/attachments/${id}/preview`
                    : '',
                download_url: Number.isFinite(id) && id > 0
                    ? `/api/admin/teaching/curricula/${this.curriculum.id}/materials/attachments/${id}/download`
                    : '',
            }
        },

        normalizeAttachedMaterials(materials = []) {
            const seen = new Set()

            return (Array.isArray(materials) ? materials : [])
                .map((material) => this.normalizeAttachedMaterial(material))
                .filter((material) => {
                    if (!material.id || material.title === '' || seen.has(material.id)) {
                        return false
                    }

                    seen.add(material.id)

                    return true
                })
                .map(({ attachments, ...material }) => material)
        },

        normalizeTopic(topic = null, index = 0) {
            const normalizedTopic = topic && typeof topic === 'object' ? topic : {}
            return {
                id: normalizedTopic.id || `topic-${index}`,
                title: typeof normalizedTopic.title === 'string' ? normalizedTopic.title.trim() : '',
                units: (Array.isArray(normalizedTopic.units) ? normalizedTopic.units : [])
                    .map((unit, unitIndex) => this.normalizeUnit(unit, unitIndex)),
            }
        },

        buildTopicPayload(topic = null, overrides = {}) {
            return this.normalizeTopic({
                ...(topic && typeof topic === 'object' ? topic : {}),
                ...overrides,
            })
        },

        normalizeUnit(unit = null, index = 0) {
            const normalizedUnit = unit && typeof unit === 'object' ? unit : {}

            return {
                id: normalizedUnit.id || `unit-${index}`,
                title: typeof normalizedUnit.title === 'string' ? normalizedUnit.title.trim() : '',
                is_exam: Boolean(normalizedUnit.is_exam),
                materials: this.normalizeAttachedMaterials(normalizedUnit.materials),
            }
        },

        buildUnitPayload(unit = null, overrides = {}) {
            return this.normalizeUnit({
                ...(unit && typeof unit === 'object' ? unit : {}),
                ...overrides,
            })
        },

        assignmentState(item = null) {
            const normalizedItem = item && typeof item === 'object' ? item : {}
            const assignmentType = ['none', 'all_weeks', 'month', 'weeks'].includes(normalizedItem.assignment_type)
                ? normalizedItem.assignment_type
                : 'none'

            return {
                assignment_type: assignmentType,
                month_keys: assignmentType === 'month' ? [...normalizedItem.month_keys] : [],
                month_week_counts: assignmentType === 'month'
                    ? this.normalizeMonthWeekCounts(normalizedItem.month_week_counts, normalizedItem.month_keys)
                    : {},
                week_keys: assignmentType === 'weeks' ? [...normalizedItem.week_keys] : [],
            }
        },

        clearAssignment(item = null) {
            return {
                ...(item && typeof item === 'object' ? item : {}),
                assignment_type: 'none',
                month_key: null,
                month_keys: [],
                month_week_counts: {},
                week_keys: [],
            }
        },

        applyMonthAssignment(item = null, monthKeys = []) {
            const nextMonthKeys = [...new Set((Array.isArray(monthKeys) ? monthKeys : []).filter(Boolean).map((monthKey) => String(monthKey).trim()))].sort()

            return {
                ...(item && typeof item === 'object' ? item : {}),
                assignment_type: 'month',
                month_key: nextMonthKeys[0] ?? null,
                month_keys: nextMonthKeys,
                month_week_counts: this.normalizeMonthWeekCounts(item?.month_week_counts, nextMonthKeys),
                week_keys: [],
            }
        },

        applyWeekAssignment(item = null, weekKeys = []) {
            const nextWeekKeys = [...new Set(
                (Array.isArray(weekKeys) ? weekKeys : [])
                    .filter(Boolean)
                    .map((weekKey) => this.normalizeWeekAssignmentKey(weekKey))
                    .filter(Boolean),
            )].sort()

            return {
                ...(item && typeof item === 'object' ? item : {}),
                assignment_type: 'weeks',
                month_key: null,
                month_keys: [],
                month_week_counts: {},
                week_keys: nextWeekKeys,
            }
        },

        monthWeekCount(item = null, monthKey = null) {
            const normalizedMonthKey = this.normalizeMonthAssignmentKey(monthKey)
            const normalizedItem = item && typeof item === 'object' ? item : {}
            const monthWeekCounts = this.normalizeMonthWeekCounts(
                normalizedItem.month_week_counts,
                Array.isArray(normalizedItem.month_keys) ? normalizedItem.month_keys : [],
            )

            return normalizedMonthKey ? (monthWeekCounts[normalizedMonthKey] ?? null) : null
        },

        weekCountLabel(weeks = null) {
            const normalizedWeeks = Number.parseInt(weeks, 10)

            if (normalizedWeeks === 0) {
                return 'Ganzer Monat'
            }

            if (!Number.isFinite(normalizedWeeks) || normalizedWeeks < 1) {
                return ''
            }

            return normalizedWeeks === 1 ? '1 Woche' : `${normalizedWeeks} Wochen`
        },

        monthTeachingWeekCount(month = null) {
            return this.monthTeachingWeeks(month).length
        },

        monthTeachingWeekCountLabel(month = null) {
            const weekCount = this.monthTeachingWeekCount(month)
            const assignedWeekCount = this.monthAssignedTeachingWeekCount(month)

            return weekCount === 1 ? `${assignedWeekCount}/1 Woche` : `${assignedWeekCount}/${weekCount} Wochen`
        },

        monthTeachingWeekCountIsOverassigned(month = null) {
            return this.monthAssignedTeachingWeekCount(month) > this.monthTeachingWeekCount(month)
        },

        monthTeachingWeeks(month = null) {
            if (!Array.isArray(month?.weeks)) {
                return []
            }

            return month.weeks.filter((week) => (
                week?.weekKey
                && !this.isFreeTeachingWeek(week)
                && this.weekBelongsToMonth(week, month)
            ))
        },

        monthAssignedTeachingWeekCount(month = null) {
            const monthKey = this.normalizeMonthAssignmentKey(month?.assignmentKey)
            const teachingWeekKeys = this.monthTeachingWeeks(month)
                .map((week) => String(week?.weekKey || '').trim())
                .filter(Boolean)
            const teachingWeekKeySet = new Set(teachingWeekKeys)
            const topics = Array.isArray(this.curriculumTopics) ? this.curriculumTopics : []
            const assignedWeekKeys = new Set()
            let assignedWeekCount = 0

            if (!monthKey || teachingWeekKeys.length === 0) {
                return 0
            }

            const addAssignmentUsage = (entry = null, parentTopic = null) => {
                if (!entry?.title) {
                    return
                }

                if (entry.assignment_type === 'weeks') {
                    const weekKeys = parentTopic
                        ? this.effectiveUnitWeekKeys(parentTopic, entry)
                        : (Array.isArray(entry.week_keys) ? entry.week_keys : [])
                            .map((weekKey) => this.normalizeWeekAssignmentKey(weekKey))
                            .filter(Boolean)

                    weekKeys.forEach((weekKey) => {
                        if (teachingWeekKeySet.has(weekKey)) {
                            assignedWeekKeys.add(weekKey)
                        }
                    })

                    return
                }

                assignedWeekCount += this.assignmentWeekUsageForMonth(entry, monthKey, teachingWeekKeys.length)
            }

            topics.forEach((topic) => {
                const units = Array.isArray(topic.units) ? topic.units : []

                if (!this.topicHasUnitAssignmentUsageForMonth(topic, monthKey, teachingWeekKeySet, teachingWeekKeys.length)) {
                    addAssignmentUsage(topic)
                }

                units.forEach((unit) => {
                    addAssignmentUsage(unit, topic)
                })
            })

            return assignedWeekCount + assignedWeekKeys.size
        },

        assignmentWeekUsageForMonth(entry = null, monthKey = null, totalWeekCount = 0) {
            const assignmentType = String(entry?.assignment_type || 'none')

            if (assignmentType === 'all_weeks') {
                return 0
            }

            const monthKeys = Array.isArray(entry?.month_keys) ? entry.month_keys : []

            if (assignmentType !== 'month' || !monthKeys.includes(monthKey)) {
                return 0
            }

            const monthWeekCount = this.monthWeekCount(entry, monthKey)

            if (monthWeekCount === 0) {
                return totalWeekCount
            }

            const assignedWeekCount = Number.parseInt(monthWeekCount, 10)

            return Number.isFinite(assignedWeekCount) && assignedWeekCount > 0
                ? Math.min(assignedWeekCount, totalWeekCount)
                : 1
        },

        topicHasUnitAssignmentUsageForMonth(topic = null, monthKey = null, teachingWeekKeySet = new Set(), totalWeekCount = 0) {
            return (Array.isArray(topic?.units) ? topic.units : []).some((unit) => (
                this.assignmentHasUsageForMonth(unit, monthKey, teachingWeekKeySet, totalWeekCount, topic)
            ))
        },

        assignmentHasUsageForMonth(
            entry = null,
            monthKey = null,
            teachingWeekKeySet = new Set(),
            totalWeekCount = 0,
            parentTopic = null,
        ) {
            if (!entry?.title) {
                return false
            }

            if (entry.assignment_type === 'weeks') {
                const weekKeys = parentTopic
                    ? this.effectiveUnitWeekKeys(parentTopic, entry)
                    : (Array.isArray(entry.week_keys) ? entry.week_keys : [])
                        .map((weekKey) => this.normalizeWeekAssignmentKey(weekKey))
                        .filter(Boolean)

                return weekKeys.some((weekKey) => teachingWeekKeySet.has(weekKey))
            }

            return this.assignmentWeekUsageForMonth(entry, monthKey, totalWeekCount) > 0
        },

        openOverloadedMonthShiftDialog(month = null) {
            if (!this.monthTeachingWeekCountIsOverassigned(month) || this.isPageActionLocked || this.topicSaving) {
                return
            }

            this.overloadedMonthShiftMonthKey = this.normalizeMonthAssignmentKey(month?.assignmentKey)
            this.overloadedMonthShiftDialogOpen = Boolean(this.overloadedMonthShiftMonthKey)
        },

        closeOverloadedMonthShiftDialog(force = false) {
            if (this.overloadedMonthShiftSaving && !force) {
                return
            }

            this.overloadedMonthShiftDialogOpen = false
            this.overloadedMonthShiftMonthKey = null
        },

        async confirmOverloadedMonthShift() {
            if (this.overloadedMonthShiftSaving || !this.overloadedMonthShiftMonthKey) {
                return
            }

            const month = this.visibleMonths.find((entry) => entry.assignmentKey === this.overloadedMonthShiftMonthKey)
            const topics = this.shiftOverloadedMonthAssignments(month)

            if (!topics) {
                this.closeOverloadedMonthShiftDialog()
                return
            }

            this.overloadedMonthShiftSaving = true
            this.topicSaving = true

            try {
                const updatedCurriculum = await this.persistCurriculum({
                    topics,
                }, 'Termine konnten nicht nach unten geschoben werden.')

                if (updatedCurriculum) {
                    this.closeOverloadedMonthShiftDialog(true)
                }
            } finally {
                this.topicSaving = false
                this.overloadedMonthShiftSaving = false
            }
        },

        shiftOverloadedMonthAssignments(month = null) {
            const monthKey = this.normalizeMonthAssignmentKey(month?.assignmentKey)

            if (!monthKey || !this.monthTeachingWeekCountIsOverassigned(month)) {
                return null
            }

            const shiftMonths = this.visibleMonthsFrom(monthKey)
            const shiftMonthKeys = shiftMonths.map((entry) => entry.assignmentKey)
            const shiftMonthKeySet = new Set(shiftMonthKeys)
            const topics = this.curriculumTopics.map((topic) => this.buildTopicPayload(topic))
            const chunks = this.monthAssignmentShiftChunks(topics, shiftMonths)

            if (chunks.length === 0) {
                return null
            }

            chunks.forEach((chunk) => {
                this.updateMonthAssignmentAtPath(topics, chunk, (item) => (
                    this.removeMonthAssignment(item, chunk.monthKey)
                ))
            })

            let monthIndex = 0
            let remainingMonthCapacity = this.monthTeachingWeekCount(shiftMonths[monthIndex])

            for (const chunk of chunks) {
                let remainingWeeks = chunk.weekCount

                while (remainingWeeks > 0) {
                    while (remainingMonthCapacity <= 0 && monthIndex < shiftMonths.length - 1) {
                        monthIndex++
                        remainingMonthCapacity = this.monthTeachingWeekCount(shiftMonths[monthIndex])
                    }

                    if (remainingMonthCapacity <= 0 || monthIndex >= shiftMonths.length) {
                        return null
                    }

                    const assignedWeeks = Math.min(remainingWeeks, remainingMonthCapacity)
                    const targetMonthKey = shiftMonths[monthIndex].assignmentKey

                    this.updateMonthAssignmentAtPath(topics, chunk, (item) => (
                        this.addMonthAssignment(item, targetMonthKey, assignedWeeks)
                    ))

                    remainingWeeks -= assignedWeeks
                    remainingMonthCapacity -= assignedWeeks
                }
            }

            return shiftMonthKeySet.size ? topics.map((topic) => this.buildTopicPayload(topic)) : null
        },

        visibleMonthsFrom(monthKey = null) {
            const normalizedMonthKey = this.normalizeMonthAssignmentKey(monthKey)
            const startIndex = this.visibleMonths.findIndex((month) => month.assignmentKey === normalizedMonthKey)

            return startIndex >= 0 ? this.visibleMonths.slice(startIndex) : []
        },

        monthAssignmentShiftChunks(topics = [], months = []) {
            return months.flatMap((month) => {
                const monthKey = this.normalizeMonthAssignmentKey(month?.assignmentKey)
                const teachingWeekKeys = this.monthTeachingWeeks(month)
                    .map((week) => String(week?.weekKey || '').trim())
                    .filter(Boolean)
                const teachingWeekKeySet = new Set(teachingWeekKeys)
                const totalWeekCount = teachingWeekKeys.length

                if (!monthKey || totalWeekCount === 0) {
                    return []
                }

                return topics.flatMap((topic, topicIndex) => {
                    const chunks = []
                    const units = Array.isArray(topic.units) ? topic.units : []

                    if (
                        topic.title
                        && !this.topicHasUnitAssignmentUsageForMonth(topic, monthKey, teachingWeekKeySet, totalWeekCount)
                    ) {
                        const weekCount = this.assignmentWeekUsageForMonth(topic, monthKey, totalWeekCount)

                        if (weekCount > 0) {
                            chunks.push({
                                topicIndex,
                                unitIndex: null,
                                monthKey,
                                weekCount,
                            })
                        }
                    }

                    units.forEach((unit, unitIndex) => {
                        const weekCount = this.assignmentWeekUsageForMonth(unit, monthKey, totalWeekCount)

                        if (unit.title && weekCount > 0) {
                            chunks.push({
                                topicIndex,
                                unitIndex,
                                monthKey,
                                weekCount,
                            })
                        }
                    })

                    return chunks
                })
            })
        },

        updateMonthAssignmentAtPath(topics = [], chunk = null, updater = null) {
            if (!chunk || typeof updater !== 'function' || !topics[chunk.topicIndex]) {
                return
            }

            if (chunk.unitIndex === null) {
                topics[chunk.topicIndex] = updater(topics[chunk.topicIndex])
                return
            }

            const topic = topics[chunk.topicIndex]
            const units = Array.isArray(topic.units) ? [...topic.units] : []

            if (!units[chunk.unitIndex]) {
                return
            }

            units[chunk.unitIndex] = updater(units[chunk.unitIndex])
            topics[chunk.topicIndex] = {
                ...topic,
                units,
            }
        },

        removeMonthAssignment(item = null, monthKey = null) {
            const normalizedMonthKey = this.normalizeMonthAssignmentKey(monthKey)

            if (item?.assignment_type !== 'month' || !normalizedMonthKey) {
                return item
            }

            const nextMonthKeys = (Array.isArray(item.month_keys) ? item.month_keys : [])
                .filter((entry) => entry !== normalizedMonthKey)
            const nextMonthWeekCounts = { ...(item.month_week_counts || {}) }
            delete nextMonthWeekCounts[normalizedMonthKey]

            if (nextMonthKeys.length === 0) {
                return this.clearAssignment(item)
            }

            return {
                ...item,
                month_key: nextMonthKeys[0] ?? null,
                month_keys: nextMonthKeys,
                month_week_counts: this.normalizeMonthWeekCounts(nextMonthWeekCounts, nextMonthKeys),
            }
        },

        addMonthAssignment(item = null, monthKey = null, weekCount = 1) {
            const normalizedMonthKey = this.normalizeMonthAssignmentKey(monthKey)
            const normalizedWeekCount = Number.parseInt(weekCount, 10)

            if (!normalizedMonthKey || !Number.isFinite(normalizedWeekCount) || normalizedWeekCount <= 0) {
                return item
            }

            const existingMonthKeys = item?.assignment_type === 'month' && Array.isArray(item.month_keys)
                ? item.month_keys
                : []
            const monthKeys = [...new Set([...existingMonthKeys, normalizedMonthKey])].sort()
            const monthWeekCounts = this.normalizeMonthWeekCounts(item?.month_week_counts, monthKeys)
            const existingWeekCount = Object.prototype.hasOwnProperty.call(item?.month_week_counts || {}, normalizedMonthKey)
                ? Number.parseInt(monthWeekCounts[normalizedMonthKey] ?? 0, 10)
                : 0
            monthWeekCounts[normalizedMonthKey] = Math.min(4, Math.max(1, existingWeekCount + normalizedWeekCount))

            return {
                ...(item && typeof item === 'object' ? item : {}),
                assignment_type: 'month',
                month_key: monthKeys[0] ?? null,
                month_keys: monthKeys,
                month_week_counts: this.normalizeMonthWeekCounts(monthWeekCounts, monthKeys),
                week_keys: [],
            }
        },

        weekHasAssignmentsForMonth(week = null, month = null) {
            const weekKey = String(week?.weekKey || '').trim()
            const monthKey = String(month?.assignmentKey || '').trim()

            if (!weekKey || !monthKey) {
                return false
            }

            return this.curriculumTopics.some((topic) => {
                if (!topic.title) {
                    return false
                }

                if (
                    topic.assignment_type === 'all_weeks'
                    || (topic.assignment_type === 'month' && topic.month_keys.includes(monthKey))
                    || (topic.assignment_type === 'weeks' && topic.week_keys.includes(weekKey))
                ) {
                    return true
                }

                return topic.units.some((unit) => (
                    Boolean(unit.title)
                    && (
                        unit.assignment_type === 'all_weeks'
                        || (unit.assignment_type === 'month' && unit.month_keys.includes(monthKey))
                        || this.effectiveUnitWeekKeys(topic, unit).includes(weekKey)
                    )
                ))
            })
        },

        isFreeTeachingWeek(week = null) {
            return this.weekdayKeysForWeek(week).some((weekDayKey) => this.isFreeWeek(weekDayKey))
        },

        weekdayKeysForWeek(week = null) {
            const weekStart = new Date(`${String(week?.weekKey || '').trim()}T00:00:00`)

            if (Number.isNaN(weekStart.getTime())) {
                return []
            }

            return Array.from({ length: 5 }, (_, dayOffset) => {
                const date = new Date(weekStart)
                date.setDate(date.getDate() + dayOffset)

                return this.formatDateKey(date)
            })
        },

        weekBelongsToMonth(week = null, month = null) {
            const monthIndex = Number.parseInt(month?.month, 10)
            const year = Number.parseInt(month?.year, 10)
            const weekStart = new Date(`${String(week?.weekKey || '').trim()}T00:00:00`)

            if (!Number.isInteger(monthIndex) || !Number.isInteger(year) || Number.isNaN(weekStart.getTime())) {
                return false
            }

            let matchingWeekdays = 0

            for (let dayOffset = 0; dayOffset < 5; dayOffset++) {
                const date = new Date(weekStart)
                date.setDate(date.getDate() + dayOffset)

                if (date.getMonth() === monthIndex && date.getFullYear() === year) {
                    matchingWeekdays++
                }
            }

            return matchingWeekdays >= 3
        },

        hasWeekCount(weeks = null) {
            const normalizedWeeks = Number.parseInt(weeks, 10)

            return Number.isFinite(normalizedWeeks) && normalizedWeeks >= 0 && normalizedWeeks <= 4
        },

        weekCountOptionLabel(weeks = null) {
            const normalizedWeeks = Number.parseInt(weeks, 10)

            return normalizedWeeks === 0 ? 'Ganzer Monat' : String(normalizedWeeks)
        },

        applyMonthWeekCount(item = null, monthKey = null, weeks = null) {
            const normalizedMonthKey = this.normalizeMonthAssignmentKey(monthKey)
            const normalizedItem = item && typeof item === 'object' ? item : {}
            const monthKeys = Array.isArray(normalizedItem.month_keys) ? normalizedItem.month_keys : []
            const monthWeekCounts = this.normalizeMonthWeekCounts(normalizedItem.month_week_counts, monthKeys)
            const normalizedWeeks = Number.parseInt(weeks, 10)

            if (!normalizedMonthKey || !monthKeys.includes(normalizedMonthKey)) {
                return {
                    ...normalizedItem,
                    month_week_counts: monthWeekCounts,
                }
            }

            monthWeekCounts[normalizedMonthKey] = Number.isFinite(normalizedWeeks) && normalizedWeeks >= 0 && normalizedWeeks <= 4
                ? normalizedWeeks
                : 1

            return {
                ...normalizedItem,
                month_week_counts: this.normalizeMonthWeekCounts(monthWeekCounts, monthKeys),
            }
        },

        buildTopicUnitDistribution() {
            return {
                units: [],
                assignedCount: 0,
            }
        },

        monthKeyFromWeekKey(weekKey) {
            return String(weekKey).slice(0, 7)
        },

        visibleWeekKeys() {
            return this.visibleMonths.flatMap((month) => (
                Array.isArray(month.weeks)
                    ? month.weeks.map((week) => week.weekKey).filter(Boolean)
                    : []
            ))
        },

        shiftWeekKeyByWeeks(weekKey, delta) {
            const visibleWeekKeys = this.visibleWeekKeys()
            const currentIndex = visibleWeekKeys.indexOf(weekKey)

            if (currentIndex === -1) {
                return null
            }

            const shiftedIndex = currentIndex + delta
            if (shiftedIndex < 0 || shiftedIndex >= visibleWeekKeys.length) {
                return null
            }

            return visibleWeekKeys[shiftedIndex] ?? null
        },

        assignmentStatesOverlap(first, second) {
            if (!first || !second || first.assignment_type === 'none' || second.assignment_type === 'none') {
                return false
            }

            if (first.assignment_type === 'all_weeks' || second.assignment_type === 'all_weeks') {
                return true
            }

            if (first.assignment_type === 'month' && second.assignment_type === 'month') {
                return first.month_keys.some((monthKey) => second.month_keys.includes(monthKey))
            }

            return false
        },

        assignmentSequenceEntries() {
            return this.curriculumTopics.flatMap((topic) => {
                const entries = [{
                    topicId: topic.id,
                    unitId: null,
                }]

                topic.units.forEach((unit) => {
                    entries.push({
                        topicId: topic.id,
                        unitId: unit.id,
                    })
                })

                return entries
            })
        },

        removeAssignmentOverlap(target, blocking) {
            const targetState = this.assignmentState(target)
            const blockingState = this.assignmentState(blocking)

            if (targetState.assignment_type === 'none' || blockingState.assignment_type === 'none') {
                return target
            }

            if (targetState.assignment_type === 'all_weeks' || blockingState.assignment_type === 'all_weeks') {
                return this.clearAssignment(target)
            }

            if (targetState.assignment_type === 'month' && blockingState.assignment_type === 'month') {
                const remainingMonthKeys = targetState.month_keys.filter((monthKey) => !blockingState.month_keys.includes(monthKey))

                return remainingMonthKeys.length
                    ? this.applyMonthAssignment(target, remainingMonthKeys)
                    : this.clearAssignment(target)
            }

            return target
        },

        reconcileTopicUnitAssignments(topic, winner = null) {
            const normalizedTopic = this.buildTopicPayload(topic)
            const units = normalizedTopic.units.map((unit) => this.buildUnitPayload(unit))

            if (winner === 'topic') {
                return {
                    ...normalizedTopic,
                    units: units.map((unit) => this.removeAssignmentOverlap(unit, normalizedTopic)),
                }
            }

            if (winner === 'units') {
                let nextTopic = normalizedTopic

                units.forEach((unit) => {
                    nextTopic = this.removeAssignmentOverlap(nextTopic, unit)
                })

                return {
                    ...nextTopic,
                    units,
                }
            }

            return {
                ...normalizedTopic,
                units,
            }
        },

        findTopic(topicId) {
            return this.curriculumTopics.find((topic) => topic.id === topicId) ?? null
        },

        findUnit(topicId, unitId) {
            const topic = this.findTopic(topicId)
            if (!topic) return null

            return topic.units.find((unit) => unit.id === unitId) ?? null
        },

        attachedMaterialSubtitle(material) {
            const parts = [
                this.materialSourceLabel(material),
                typeof material?.subject === 'string' ? material.subject.trim() : '',
                typeof material?.topic === 'string' ? material.topic.trim() : '',
                typeof material?.unit === 'string' ? material.unit.trim() : '',
                typeof material?.type === 'string' ? material.type.trim() : '',
            ].filter(Boolean)

            if (parts.length) {
                return parts.join(' · ')
            }

            return typeof material?.status === 'string' && material.status.trim() !== ''
                ? material.status.trim()
                : 'Material'
        },

        materialSourceLabel(material) {
            if (!material?.is_hopper_material && !material?.is_shared_material) {
                return ''
            }

            const schoolLabel = typeof material.source_school_label === 'string' ? material.source_school_label.trim() : ''
            const userLabel = typeof material.source_user_label === 'string' ? material.source_user_label.trim() : ''

            if (schoolLabel !== '' && userLabel !== '') {
                return `${schoolLabel} · ${userLabel}`
            }

            return schoolLabel || userLabel || (material?.is_shared_material ? 'Geteiltes Material' : 'Hopper-Material')
        },

        setContentMaterialDialogMode(mode) {
            this.contentMaterialDialogMode = mode

            if (mode === 'search') {
                this.searchContentMaterials(this.contentMaterialSearch)
                return
            }

            this.resetContentMaterialWorkspaceSelection()
            this.ensureContentMaterialClassificationTree()
        },

        async openContentMaterialDialog(target) {
            if (this.topicSaving || target?.type !== 'unit' || !target.topicId || !target.unitId) return

            this.contentMaterialTarget = {
                type: 'unit',
                topicId: target.topicId,
                unitId: target.unitId,
            }
            this.contentMaterialDialogOpen = true
            this.contentMaterialDialogMode = 'search'
            this.contentMaterialSearch = ''
            this.contentMaterialResults = []
            this.contentMaterialPreviewCard = null
            this.contentMaterialPreviewAttachmentId = null
            this.contentMaterialPreviewDialogOpen = false
            this.contentMaterialPreviewFullscreen = true

            await this.doSearchContentMaterials('')
        },

        closeContentMaterialDialog() {
            if (this.topicSaving) return

            this.contentMaterialDialogOpen = false
            this.contentMaterialDialogMode = 'search'
            this.contentMaterialTarget = null
            this.contentMaterialSearch = ''
            this.contentMaterialResults = []
            this.selectedContentMaterialSource = null
            this.selectedContentMaterialSubject = null
            this.selectedContentMaterialTopic = null
            this.selectedContentMaterialUnit = null
            this.contentMaterialWorkspaceResults = []
            this.contentMaterialWorkspaceError = null
            this.contentMaterialPreviewCard = null
            this.contentMaterialPreviewAttachmentId = null
            this.contentMaterialPreviewDialogOpen = false
            this.contentMaterialPreviewFullscreen = true
        },

        searchContentMaterials(value) {
            if (this._contentMaterialSearchTimer) {
                clearTimeout(this._contentMaterialSearchTimer)
            }

            this._contentMaterialSearchTimer = setTimeout(() => {
                this.doSearchContentMaterials(value || '')
            }, 300)
        },

        async doSearchContentMaterials(search) {
            this.contentMaterialsLoading = true

            try {
                const res = await axios.get(`/api/admin/teaching/curricula/${this.curriculum.id}/materials/cards`, {
                    params: {
                        search,
                        per_page: 20,
                        shared_only: this.contentMaterialDialogMode === 'shared' ? 1 : undefined,
                    },
                })
                this.contentMaterialResults = Array.isArray(res.data?.data)
                    ? res.data.data.map((card) => this.normalizeAttachedMaterial(card)).filter((card) => card.id)
                    : []
                this.syncContentMaterialPreviewSelection(this.contentMaterialResults)
            } catch {
                this.contentMaterialResults = []
                this.syncContentMaterialPreviewSelection([])
            } finally {
                this.contentMaterialsLoading = false
            }
        },

        async ensureContentMaterialClassificationTree() {
            if (this.contentMaterialClassificationLoading) return

            if (this.contentMaterialClassificationTree.length || this.sharedMaterialClassificationTree.length) {
                return
            }

            this.contentMaterialClassificationLoading = true

            try {
                const res = await axios.get(`/api/admin/teaching/curricula/${this.curriculum.id}/materials/config`)
                this.contentMaterialClassificationTree = Array.isArray(res.data?.classification_tree)
                    ? res.data.classification_tree
                    : []
                this.sharedMaterialClassificationTree = Array.isArray(res.data?.shared_classification_tree)
                    ? res.data.shared_classification_tree
                    : []
            } catch {
                this.contentMaterialClassificationTree = []
                this.sharedMaterialClassificationTree = []
                this.contentMaterialWorkspaceError = 'Die Filteroptionen konnten nicht geladen werden.'
            } finally {
                this.contentMaterialClassificationLoading = false
            }
        },

        selectContentMaterialSource(source) {
            this.selectedContentMaterialSource = source || null
            this.selectedContentMaterialSubject = null
            this.selectedContentMaterialTopic = null
            this.selectedContentMaterialUnit = null
            this.contentMaterialWorkspaceResults = []
            this.contentMaterialWorkspaceError = null
            this.contentMaterialPreviewCard = null
            this.contentMaterialPreviewAttachmentId = null
        },

        async selectContentMaterialSubject(subject) {
            if (!subject?.name) {
                this.resetContentMaterialWorkspaceSelection()
                return
            }

            this.selectedContentMaterialSubject = subject
            this.selectedContentMaterialTopic = null
            this.selectedContentMaterialUnit = null

            await this.loadContentMaterialWorkspaceResults({
                subject: subject?.name || '',
            })
        },

        async selectContentMaterialTopic(topic) {
            if (!this.selectedContentMaterialSubject) {
                return
            }

            this.selectedContentMaterialTopic = topic
            this.selectedContentMaterialUnit = null

            await this.loadContentMaterialWorkspaceResults({
                subject: this.selectedContentMaterialSubject?.name || '',
                topic: topic?.name || '',
            })
        },

        async selectContentMaterialUnit(unit) {
            if (!this.selectedContentMaterialTopic) {
                return
            }

            this.selectedContentMaterialUnit = unit

            await this.loadContentMaterialWorkspaceResults({
                subject: this.selectedContentMaterialSubject?.name || '',
                topic: this.selectedContentMaterialTopic?.name || '',
                unit: unit?.name || '',
            })
        },

        resetContentMaterialWorkspaceSelection() {
            this.selectedContentMaterialSource = null
            this.selectedContentMaterialSubject = null
            this.selectedContentMaterialTopic = null
            this.selectedContentMaterialUnit = null
            this.contentMaterialWorkspaceResults = []
            this.contentMaterialWorkspaceError = null
            this.contentMaterialPreviewCard = null
            this.contentMaterialPreviewAttachmentId = null
            this.contentMaterialPreviewDialogOpen = false
            this.contentMaterialPreviewFullscreen = true
        },

        syncContentMaterialPreviewSelection(cards = []) {
            const list = Array.isArray(cards) ? cards : []
            if (!list.length) {
                this.contentMaterialPreviewCard = null
                this.contentMaterialPreviewAttachmentId = null
                return
            }

            const nextCard = list.find((card) => card.id === this.contentMaterialPreviewCard?.id) || list[0]
            this.selectContentMaterialPreview(nextCard)
        },

        selectContentMaterialPreview(card) {
            const normalizedCard = this.normalizeAttachedMaterial(card)
            if (!normalizedCard?.id) {
                this.contentMaterialPreviewCard = null
                this.contentMaterialPreviewAttachmentId = null
                return
            }

            this.contentMaterialPreviewCard = normalizedCard
            this.contentMaterialPreviewAttachmentId = null
            this.contentMaterialPreviewDialogOpen = false
            this.contentMaterialPreviewFullscreen = true
        },

        openContentMaterialPreview(attachment, options = {}) {
            const attachmentId = Number(attachment?.id || 0)
            this.contentMaterialPreviewFullscreen = options.fullscreen !== false
            this.contentMaterialPreviewAttachmentId = Number.isFinite(attachmentId) && attachmentId > 0 ? attachmentId : null
            this.contentMaterialPreviewDialogOpen = this.contentMaterialPreviewAttachmentId !== null
        },

        closeContentMaterialPreview() {
            this.contentMaterialPreviewDialogOpen = false
            this.contentMaterialPreviewFullscreen = true
        },

        async fetchCurriculumMaterialCard(materialId) {
            const res = await axios.get(`/api/admin/teaching/curricula/${this.curriculum.id}/materials/cards/${materialId}`)

            return this.normalizeAttachedMaterial(res.data?.data)
        },

        async openAttachedMaterialDialog(material) {
            if (this.isPageActionLocked || this.topicSaving) return

            const normalizedMaterial = this.normalizeAttachedMaterial(material)
            if (!normalizedMaterial?.id) return

            this.attachedMaterialDialogOpen = true
            this.attachedMaterialDialogLoading = true
            this.attachedMaterialDialogError = null
            this.selectContentMaterialPreview(normalizedMaterial)

            try {
                const card = await this.fetchCurriculumMaterialCard(normalizedMaterial.id)
                if (!card?.id) {
                    throw new Error('missing material card')
                }

                this.selectContentMaterialPreview(card)
            } catch {
                this.attachedMaterialDialogError = 'Die Anhänge des Materials konnten nicht geladen werden.'
            } finally {
                this.attachedMaterialDialogLoading = false
            }
        },

        closeAttachedMaterialDialog() {
            this.attachedMaterialDialogOpen = false
            this.attachedMaterialDialogLoading = false
            this.attachedMaterialDialogError = null
            this.contentMaterialPreviewCard = null
            this.contentMaterialPreviewAttachmentId = null
            this.contentMaterialPreviewDialogOpen = false
            this.contentMaterialPreviewFullscreen = true
        },

        async loadContentMaterialWorkspaceResults(filters = {}) {
            const subject = typeof filters.subject === 'string' ? filters.subject.trim() : ''

            if (subject === '') {
                this.contentMaterialWorkspaceResults = []
                this.contentMaterialWorkspaceError = null

                return
            }

            this.contentMaterialWorkspaceLoading = true
            this.contentMaterialWorkspaceError = null

            try {
                const params = {
                    subject,
                    topic: typeof filters.topic === 'string' ? filters.topic.trim() : '',
                    unit: typeof filters.unit === 'string' ? filters.unit.trim() : '',
                    per_page: 20,
                    shared_only: this.contentMaterialDialogMode === 'shared' ? 1 : undefined,
                    source_user_id: this.contentMaterialDialogMode === 'shared'
                        ? this.selectedContentMaterialSource?.user_id
                        : undefined,
                }
                const res = await axios.get(`/api/admin/teaching/curricula/${this.curriculum.id}/materials/cards`, {
                    params,
                })

                this.contentMaterialWorkspaceResults = Array.isArray(res.data?.data)
                    ? res.data.data.map((card) => this.normalizeAttachedMaterial(card)).filter((card) => card.id)
                    : []
                this.syncContentMaterialPreviewSelection(this.contentMaterialWorkspaceResults)
            } catch {
                this.contentMaterialWorkspaceResults = []
                this.contentMaterialWorkspaceError = 'Die Materialien für diese Auswahl konnten nicht geladen werden.'
                this.syncContentMaterialPreviewSelection([])
            } finally {
                this.contentMaterialWorkspaceLoading = false
            }
        },

        currentContentMaterialIds() {
            return (Array.isArray(this.contentMaterialDialogTarget?.materials) ? this.contentMaterialDialogTarget.materials : [])
                .map((material) => Number(material?.id || 0))
                .filter((id) => Number.isFinite(id) && id > 0)
        },

        isContentMaterialAttached(material) {
            const materialId = Number(material?.id || 0)

            return materialId > 0 && this.currentContentMaterialIds().includes(materialId)
        },

        async attachContentMaterial(material) {
            if (
                this.contentMaterialTarget?.type !== 'unit'
                || !this.contentMaterialTarget.topicId
                || !this.contentMaterialTarget.unitId
                || this.topicSaving
            ) return

            const normalizedMaterial = this.normalizeAttachedMaterial(material)
            if (!normalizedMaterial.id || normalizedMaterial.title === '') return
            if (this.isContentMaterialAttached(normalizedMaterial)) return

            const targetTopic = this.findTopic(this.contentMaterialTarget.topicId)
            if (!targetTopic) return

            const nextTopics = this.curriculumTopics.map((topic) => {
                if (topic.id !== targetTopic.id) {
                    return this.buildTopicPayload(topic)
                }

                return this.buildTopicPayload(topic, {
                    units: topic.units.map((unit) => (
                        unit.id === this.contentMaterialTarget.unitId
                            ? this.buildUnitPayload(unit, {
                                materials: [...unit.materials, normalizedMaterial],
                            })
                            : this.buildUnitPayload(unit)
                    )),
                })
            })

            this.topicSaving = true

            try {
                await this.persistCurriculum({
                    topics: nextTopics,
                }, 'Material konnte nicht hinzugefügt werden.')
            } finally {
                this.topicSaving = false
            }
        },

        async removeUnitMaterial(topicId, unitId, materialId) {
            if (this.topicSaving || this.isPageActionLocked) return

            const nextTopics = this.curriculumTopics.map((topic) => {
                if (topic.id !== topicId) {
                    return this.buildTopicPayload(topic)
                }

                return this.buildTopicPayload(topic, {
                    units: topic.units.map((unit) => (
                        unit.id === unitId
                            ? this.buildUnitPayload(unit, {
                                materials: unit.materials.filter((material) => material.id !== materialId),
                            })
                            : this.buildUnitPayload(unit)
                    )),
                })
            })

            this.topicSaving = true

            try {
                await this.persistCurriculum({
                    topics: nextTopics,
                }, 'Material konnte nicht entfernt werden.')
            } finally {
                this.topicSaving = false
            }
        },

        isTopicAssignmentEditorOpen(topicId) {
            return this.activeTopicAssignmentId === topicId && this.activeTopicAssignmentUnitId === null
        },

        isUnitAssignmentEditorOpen(topicId, unitId) {
            return this.activeTopicAssignmentId === topicId && this.activeTopicAssignmentUnitId === unitId
        },

        toggleTopicAssignmentEditor(topic) {
            if (this.isTopicAssignmentEditorOpen(topic.id)) {
                this.closeTopicAssignmentEditor()
                return
            }

            this.openTopicAssignmentEditor(topic, this.defaultAssignmentEditorType(topic.assignment_type))
        },

        canDistributeTopicUnits(topic) {
            return this.buildTopicUnitDistribution(topic).assignedCount > 0
        },

        async distributeTopicUnits(topic) {
            if (this.isPageActionLocked || this.topicSaving) {
                return
            }

            const distribution = this.buildTopicUnitDistribution(topic)

            if (!distribution.assignedCount) {
                return
            }

            const nextTopics = this.curriculumTopics.map((entry) => {
                if (entry.id !== topic.id) {
                    return this.buildTopicPayload(entry)
                }

                return this.reconcileTopicUnitAssignments(this.buildTopicPayload(entry, {
                    units: distribution.units,
                }), 'units')
            })

            this.topicSaving = true

            try {
                await this.persistCurriculum({
                    topics: nextTopics,
                }, 'Einheiten konnten nicht verteilt werden.')
            } finally {
                this.topicSaving = false
            }
        },

        toggleUnitAssignmentEditor(topic, unit) {
            if (this.isUnitAssignmentEditorOpen(topic.id, unit.id)) {
                this.closeTopicAssignmentEditor()
                return
            }

            this.openUnitAssignmentEditor(topic, unit, this.defaultAssignmentEditorType(unit.assignment_type))
        },

        defaultAssignmentEditorType(assignmentType) {
            if (assignmentType === 'all_weeks') {
                return 'all_weeks'
            }

            if (assignmentType === 'none') {
                return 'none'
            }

            return assignmentType === 'month' ? 'month' : 'none'
        },

        openTopicAssignmentEditor(topic, assignmentType = null) {
            if (
                !topic
                || this.topicSaving
                || this.isEditingTopic
                || this.isEditingUnit
                || (this.activeTopicAssignmentId !== null && !this.isTopicAssignmentEditorOpen(topic.id))
            ) {
                return
            }

            this.activeTopicAssignmentId = topic.id
            this.activeTopicAssignmentUnitId = null
            this.activeTopicAssignmentType = assignmentType ?? topic.assignment_type
        },

        openUnitAssignmentEditor(topic, unit, assignmentType = null) {
            if (
                !topic
                || !unit
                || this.topicSaving
                || this.isEditingTopic
                || this.isEditingUnit
                || (this.activeTopicAssignmentId !== null && !this.isUnitAssignmentEditorOpen(topic.id, unit.id))
            ) {
                return
            }

            this.activeTopicAssignmentId = topic.id
            this.activeTopicAssignmentUnitId = unit.id
            this.activeTopicAssignmentType = assignmentType ?? unit.assignment_type
        },

        promptDeleteTopic(topic) {
            if (this.isPageActionLocked || this.topicSaving) return

            this.contentToDelete = {
                type: 'topic',
                title: topic.title,
                topicId: topic.id,
                unitId: null,
            }
            this.contentDeleteDialogOpen = true
        },

        closeTopicDeleteDialog() {
            if (this.topicSaving) return

            this.contentDeleteDialogOpen = false
            this.contentToDelete = null
        },

        async confirmTopicDelete() {
            if (!this.contentToDelete) return

            const deleted = this.contentToDelete.type === 'topic'
                ? await this.deleteTopic(this.contentToDelete.topicId)
                : await this.deleteUnit(this.contentToDelete.topicId, this.contentToDelete.unitId)

            if (deleted) {
                this.closeTopicDeleteDialog()
            }
        },

        closeTopicAssignmentEditor() {
            if (this.topicSaving) return

            this.activeTopicAssignmentId = null
            this.activeTopicAssignmentUnitId = null
            this.activeTopicAssignmentType = null
        },

        monthChipLabel(monthKey) {
            const [year, month] = String(monthKey).split('-')
            const monthIndex = Number.parseInt(month, 10) - 1
            const monthName = MONTH_NAMES[monthIndex] ?? monthKey

            return `${monthName} ${year}`
        },

        monthByAssignmentKey(monthKey = null) {
            const normalizedMonthKey = this.normalizeMonthAssignmentKey(monthKey)

            return this.visibleMonths.find((month) => month.assignmentKey === normalizedMonthKey) ?? null
        },

        isMonthKeyOverassigned(monthKey = null) {
            const month = this.monthByAssignmentKey(monthKey)

            return month ? this.monthTeachingWeekCountIsOverassigned(month) : false
        },

        monthAssignmentChipColor(monthKey = null, item = null, parentTopic = null) {
            return this.isMonthAssignmentChipOverassigned(monthKey, item, parentTopic) ? 'error' : 'primary'
        },

        monthAssignmentChipVariant(monthKey = null, item = null, parentTopic = null) {
            return this.isMonthAssignmentChipOverassigned(monthKey, item, parentTopic) ? 'flat' : 'tonal'
        },

        monthAssignmentChipIcon(monthKey = null, item = null, parentTopic = null) {
            return this.isMonthAssignmentChipOverassigned(monthKey, item, parentTopic) ? 'mdi-alert-circle-outline' : null
        },

        isMonthAssignmentChipOverassigned(monthKey = null, item = null, parentTopic = null) {
            const normalizedMonthKey = this.normalizeMonthAssignmentKey(monthKey)

            if (!item) {
                return this.isMonthKeyOverassigned(normalizedMonthKey)
            }

            return this.monthAssignmentOverflowChunks(normalizedMonthKey)
                .some((chunk) => (
                    chunk.isOverassigned
                    && this.monthAssignmentChunkMatchesItem(chunk, item, parentTopic)
                ))
        },

        monthAssignmentOverflowChunks(monthKey = null) {
            const month = this.monthByAssignmentKey(monthKey)

            if (!month) {
                return []
            }

            const topics = this.curriculumTopics
            const capacity = this.monthTeachingWeekCount(month)
            let assignedWeeks = 0

            return this.monthAssignmentShiftChunks(topics, [month]).map((chunk) => {
                assignedWeeks += chunk.weekCount

                return {
                    ...chunk,
                    isOverassigned: assignedWeeks > capacity,
                }
            })
        },

        monthAssignmentChunkMatchesItem(chunk = null, item = null, parentTopic = null) {
            const topics = this.curriculumTopics
            const topic = topics[chunk?.topicIndex]

            if (!chunk || !item || !topic) {
                return false
            }

            if (chunk.unitIndex === null) {
                return this.assignmentItemsMatch(topic, item)
            }

            const unit = Array.isArray(topic.units) ? topic.units[chunk.unitIndex] : null

            if (parentTopic && !this.assignmentItemsMatch(topic, parentTopic)) {
                return false
            }

            return this.assignmentItemsMatch(unit, item)
        },

        assignmentItemsMatch(first = null, second = null) {
            if (!first || !second) {
                return false
            }

            if (first === second) {
                return true
            }

            return Boolean(first.id && second.id && first.id === second.id)
        },

        isInheritedMonthChipOverassigned(topic = null, monthKey = null) {
            return (Array.isArray(topic?.units) ? topic.units : [])
                .some((unit) => this.isMonthAssignmentChipOverassigned(monthKey, unit, topic))
        },

        topicAssignmentSummary(topic) {
            if (topic.assignment_type === 'none') {
                return 'Keine Zuordnung'
            }

            if (topic.assignment_type === 'month') {
                if (topic.month_keys.length === 1) {
                    return this.monthChipLabel(topic.month_keys[0])
                }

                return `${topic.month_keys.length} Monate`
            }

            return this.curriculumScopeLabel
        },

        assignmentSummaryVariant() {
            return 'tonal'
        },


        topicInheritedAssignmentChips(topic) {
            if (!topic || topic.assignment_type !== 'none' || !Array.isArray(topic.units)) {
                return []
            }

            const monthKeys = new Set()
            let hasAllWeeksAssignment = false

            topic.units.forEach((unit) => {
                const assignment = this.assignmentState(unit)

                if (assignment.assignment_type === 'all_weeks') {
                    hasAllWeeksAssignment = true
                    return
                }

                if (assignment.assignment_type === 'month') {
                    assignment.month_keys.forEach((monthKey) => monthKeys.add(monthKey))
                }
            })

            const chips = []

            if (hasAllWeeksAssignment) {
                chips.push({
                    key: 'all-weeks',
                    label: this.curriculumScopeLabel,
                })
            }

            ;[...monthKeys].sort().forEach((monthKey) => {
                chips.push({
                    key: `month-${monthKey}`,
                    label: this.monthChipLabel(monthKey),
                    color: this.isInheritedMonthChipOverassigned(topic, monthKey) ? 'error' : 'primary',
                    variant: this.isInheritedMonthChipOverassigned(topic, monthKey) ? 'flat' : 'tonal',
                    icon: this.isInheritedMonthChipOverassigned(topic, monthKey) ? 'mdi-alert-circle-outline' : null,
                })
            })

            return chips
        },

        unitInheritedWeekKeys(topic, unit) {
            if (!topic || !unit || unit.assignment_type !== 'none' || topic.assignment_type !== 'weeks') {
                return []
            }

            return [...topic.week_keys]
        },

        effectiveUnitWeekKeys(topic, unit) {
            if (!topic || !unit) {
                return []
            }

            if (unit.assignment_type === 'weeks') {
                return [...unit.week_keys]
            }

            return this.unitInheritedWeekKeys(topic, unit)
        },

        shouldShowAssignmentSummaryChip(item) {
            if (!item) {
                return false
            }

            if (item.assignment_type === 'month' || item.assignment_type === 'weeks') {
                return false
            }

            if (item.assignment_type === 'none' && this.topicInheritedAssignmentChips(item).length) {
                return false
            }

            return true
        },

        topicsForMonth(month) {
            const monthKey = month?.assignmentKey
            if (!monthKey) {
                return []
            }

            return this.curriculumTopics.flatMap((topic) => {
                const entries = []

                if (!topic.title) {
                    return entries
                }

                if (topic.assignment_type === 'all_weeks') {
                    entries.push({
                        id: topic.id,
                        topicId: topic.id,
                        topicTitle: topic.title,
                        title: topic.title,
                        isExam: false,
                        weeksCount: null,
                    })
                } else if (topic.assignment_type === 'month' && topic.month_keys.includes(monthKey)) {
                    entries.push({
                        id: topic.id,
                        topicId: topic.id,
                        topicTitle: topic.title,
                        title: topic.title,
                        isExam: false,
                        weeksCount: this.monthWeekCount(topic, monthKey),
                    })
                } else if (
                    topic.assignment_type === 'weeks'
                    && topic.week_keys.some((weekKey) => this.monthKeyFromWeekKey(weekKey) === monthKey)
                ) {
                    entries.push({
                        id: topic.id,
                        topicId: topic.id,
                        topicTitle: topic.title,
                        title: topic.title,
                        isExam: false,
                        weeksCount: null,
                    })
                }

                topic.units.forEach((unit) => {
                    if (!unit.title) {
                        return
                    }

                    if (unit.assignment_type === 'all_weeks') {
                        entries.push({
                            id: `${topic.id}-${unit.id}`,
                            topicId: topic.id,
                            topicTitle: topic.title,
                            unitTitle: unit.title,
                            title: this.overviewUnitTitle(topic, unit),
                            isExam: Boolean(unit.is_exam),
                            weeksCount: null,
                        })
                        return
                    }

                    if (unit.assignment_type === 'month' && unit.month_keys.includes(monthKey)) {
                        entries.push({
                            id: `${topic.id}-${unit.id}`,
                            topicId: topic.id,
                            topicTitle: topic.title,
                            unitTitle: unit.title,
                            title: this.overviewUnitTitle(topic, unit),
                            isExam: Boolean(unit.is_exam),
                            weeksCount: this.monthWeekCount(unit, monthKey),
                        })
                        return
                    }

                    if (
                        this.effectiveUnitWeekKeys(topic, unit)
                            .some((weekKey) => this.monthKeyFromWeekKey(weekKey) === monthKey)
                    ) {
                        entries.push({
                            id: `${topic.id}-${unit.id}`,
                            topicId: topic.id,
                            topicTitle: topic.title,
                            unitTitle: unit.title,
                            title: this.overviewUnitTitle(topic, unit),
                            isExam: Boolean(unit.is_exam),
                            weeksCount: null,
                        })
                    }
                })

                return entries
            })
        },

        monthHasExamEntries(month) {
            return this.monthOverviewEntries(month).some((entry) => entry.isExam)
        },

        topicsForWeek(weekKey) {
            if (!weekKey) {
                return []
            }

            const weekMonthKey = this.monthKeyFromWeekKey(weekKey)

            return this.curriculumTopics.flatMap((topic) => {
                const entries = []

                if (!topic.title) {
                    return entries
                }

                const hasTopicWeekEntry = topic.assignment_type === 'weeks' && topic.week_keys.includes(weekKey)
                const topicMatchesWeek = topic.assignment_type === 'all_weeks'
                    || (topic.assignment_type === 'month' && topic.month_keys.includes(weekMonthKey))

                if (topicMatchesWeek) {
                    entries.push({
                        id: topic.id,
                        topicId: topic.id,
                        topicTitle: topic.title,
                        title: topic.title,
                        isExam: false,
                    })
                }

                const unitEntries = []

                topic.units.forEach((unit) => {
                    if (!unit.title) {
                        return
                    }

                    const unitMatchesWeek = unit.assignment_type === 'all_weeks'
                        || (unit.assignment_type === 'month' && unit.month_keys.includes(weekMonthKey))
                        || this.effectiveUnitWeekKeys(topic, unit).includes(weekKey)

                    if (unitMatchesWeek) {
                        unitEntries.push({
                            id: `${topic.id}-${unit.id}`,
                            topicId: topic.id,
                            unitId: unit.id,
                            topicTitle: topic.title,
                            unitTitle: unit.title,
                            title: this.overviewUnitTitle(topic, unit),
                            isExam: Boolean(unit.is_exam),
                            showTopicPrefix: !hasTopicWeekEntry,
                        })
                    }
                })

                if (hasTopicWeekEntry) {
                    if (unitEntries.length === 0) {
                        entries.push({
                            id: topic.id,
                            topicId: topic.id,
                            topicTitle: topic.title,
                            title: topic.title,
                            isExam: false,
                        })

                        return entries
                    }

                    const mergedUnitTitle = unitEntries.map((entry) => entry.unitTitle).join(', ')

                    entries.push({
                        id: topic.id,
                        topicId: topic.id,
                        topicTitle: topic.title,
                        unitTitle: mergedUnitTitle,
                        showTopicPrefix: true,
                        title: `${topic.title}: ${mergedUnitTitle}`,
                        isExam: unitEntries.some((entry) => entry.isExam),
                    })

                    return entries
                }

                entries.push(...unitEntries)

                return entries
            })
        },

        weekEntriesForMonth(month) {
            if (!Array.isArray(month?.weeks)) {
                return []
            }

            const entryMap = new Map()

            month.weeks.forEach((week) => {
                this.topicsForWeek(week.weekKey).forEach((entry) => {
                    if (!entryMap.has(entry.id)) {
                        entryMap.set(entry.id, entry)
                    }
                })
            })

            return [...entryMap.values()]
        },

        isMonthFullyAssigned(month) {
            if (!Array.isArray(month?.weeks) || month.weeks.length === 0) {
                return false
            }

            return month.weeks.every((week) => this.topicsForWeek(week.weekKey).length > 0)
        },

        monthCollapseState(monthKey) {
            if (!monthKey || !Object.prototype.hasOwnProperty.call(this.manualMonthCollapseStates, monthKey)) {
                return null
            }

            return Boolean(this.manualMonthCollapseStates[monthKey])
        },

        isMonthFullyAssignedForCurriculum(month, curriculum = this.curriculum) {
            if (!Array.isArray(month?.weeks) || month.weeks.length === 0) {
                return false
            }

            const topics = (Array.isArray(curriculum?.topics) ? curriculum.topics : [])
                .map((topic, index) => this.normalizeTopic(topic, index))

            return month.weeks.every((week) => {
                const weekMonthKey = this.monthKeyFromWeekKey(week.weekKey)

                return topics.some((topic) => {
                    if (
                        Boolean(topic.title)
                        && (
                            topic.assignment_type === 'all_weeks'
                            || (topic.assignment_type === 'month' && topic.month_keys.includes(weekMonthKey))
                            || (topic.assignment_type === 'weeks' && topic.week_keys.includes(week.weekKey))
                        )
                    ) {
                        return true
                    }

                    return topic.units.some((unit) => (
                        Boolean(unit.title)
                        && (
                            unit.assignment_type === 'all_weeks'
                            || (unit.assignment_type === 'month' && unit.month_keys.includes(weekMonthKey))
                            || this.effectiveUnitWeekKeys(topic, unit).includes(week.weekKey)
                        )
                    ))
                })
            })
        },

        closeAssignmentEditorForCompletedMonth(weekKey, curriculum = this.curriculum) {
            if (!this.collapseFullMonths || !weekKey) {
                return
            }

            const month = this.visibleMonths.find((entry) => entry.assignmentKey === this.monthKeyFromWeekKey(weekKey))

            if (!month || !this.isMonthFullyAssignedForCurriculum(month, curriculum)) {
                return
            }

            this.closeTopicAssignmentEditor()
        },

        shouldAutoCollapseMonth(month) {
            if (!this.collapseFullMonths || !this.isMonthFullyAssigned(month)) {
                return false
            }

            return !this.isMonthAssignedToHighlightedItem(month)
        },

        shouldCollapseMonth(month) {
            const monthKey = month?.assignmentKey
            const manualState = this.monthCollapseState(monthKey)

            if (manualState !== null) {
                return manualState
            }

            return this.shouldAutoCollapseMonth(month)
        },

        toggleMonthCollapse(month) {
            const monthKey = month?.assignmentKey

            if (!monthKey) {
                return
            }

            const currentState = this.shouldCollapseMonth(month)
            const nextState = !currentState
            const defaultState = this.shouldAutoCollapseMonth(month)
            const nextCollapseStates = { ...this.manualMonthCollapseStates }

            if (nextState === defaultState) {
                delete nextCollapseStates[monthKey]
            } else {
                nextCollapseStates[monthKey] = nextState
            }

            this.manualMonthCollapseStates = nextCollapseStates
        },

        monthOverviewEntries(month) {
            return this.topicsForMonth(month)
        },

        monthOverviewGroups(month) {
            const groups = new Map()

            this.monthOverviewEntries(month).forEach((entry) => {
                const groupId = entry.topicId ?? entry.id
                const topicTitle = entry.topicTitle ?? entry.title
                const currentGroup = groups.get(groupId) ?? {
                    id: groupId,
                    topicTitle,
                    weeksCount: null,
                    units: [],
                }

                if (entry.unitTitle) {
                    if (!currentGroup.units.some((unit) => unit.id === entry.id)) {
                        currentGroup.units.push({
                            id: entry.id,
                            title: entry.unitTitle,
                            isExam: entry.isExam,
                            weeksCount: entry.weeksCount,
                        })
                    }
                } else {
                    currentGroup.weeksCount = entry.weeksCount
                }

                groups.set(groupId, currentGroup)
            })

            return [...groups.values()]
        },

        weekHasExamEntries(weekKey) {
            return this.topicsForWeek(weekKey).some((entry) => entry.isExam)
        },

        overviewUnitTitle(topic, unit) {
            const topicTitle = topic?.title?.trim()
            const unitTitle = unit?.title?.trim()

            if (!unitTitle) {
                return ''
            }

            if (!topicTitle) {
                return unitTitle
            }

            return `${topicTitle}: ${unitTitle}`
        },

        isMonthAssignedToHighlightedItem(month) {
            const monthKey = month?.assignmentKey
            const assignmentItems = this.highlightedAssignmentItems

            if (this.shouldSuppressActiveAssignmentCalendarHighlight()) {
                return false
            }

            if (!monthKey || assignmentItems.length === 0) {
                return false
            }

            return assignmentItems.some((assignmentItem) => {
                if (assignmentItem.assignment_type === 'all_weeks') {
                    return true
                }

                if (assignmentItem.assignment_type === 'month') {
                    return assignmentItem.month_keys.includes(monthKey)
                }

                return false
            })
        },

        isWeekAssignedToHighlightedItem(weekKey) {
            const assignmentItems = this.highlightedAssignmentItems

            if (this.shouldSuppressActiveAssignmentCalendarHighlight()) {
                return false
            }

            if (assignmentItems.length === 0) {
                return false
            }

            return assignmentItems.some((assignmentItem) => {
                if (assignmentItem.assignment_type === 'all_weeks') {
                    return true
                }

                if (assignmentItem.assignment_type === 'month') {
                    return assignmentItem.month_keys.includes(this.monthKeyFromWeekKey(weekKey))
                }

                return false
            })
        },

        shouldSuppressActiveAssignmentCalendarHighlight() {
            return this.activeTopicAssignmentId !== null
                && this.activeTopicAssignmentType === 'all_weeks'
        },

        buildWeeks(year, month, today) {
            const weeks = []
            const firstDay = new Date(year, month, 1)
            const lastDay = new Date(year, month + 1, 0)

            // Find Monday of the week containing the 1st
            let cursor = new Date(firstDay)
            const dow = cursor.getDay()
            const mondayOffset = dow === 0 ? -6 : 1 - dow
            cursor.setDate(cursor.getDate() + mondayOffset)

            while (cursor <= lastDay || cursor.getDay() !== 1) {
                const days = []
                let weekHasMonthDay = false
                const weekStart = new Date(cursor)

                for (let d = 0; d < 7; d++) {
                    const date = new Date(cursor)
                    const inMonth = date.getMonth() === month && date.getFullYear() === year
                    if (inMonth) weekHasMonthDay = true

                    if (d < 5) {
                        days.push({
                            date: date.toISOString().slice(0, 10),
                            dayNum: date.getDate(),
                            dayName: DAY_NAMES_SHORT[d],
                            isToday: date.getTime() === today.getTime(),
                            outsideMonth: !inMonth,
                        })
                    }
                    cursor.setDate(cursor.getDate() + 1)
                }

                if (!weekHasMonthDay) break

                const friday = new Date(weekStart)
                friday.setDate(friday.getDate() + 4)

                const kw = this.getISOWeek(weekStart)
                const isCurrent = today >= weekStart && today <= friday
                const weekKey = this.formatDateKey(weekStart)

                weeks.push({
                    kw,
                    days,
                    isCurrent,
                    weekKey,
                    rangeLabel: `${weekStart.getDate()}.${weekStart.getMonth() + 1}. – ${friday.getDate()}.${friday.getMonth() + 1}.`,
                })
            }

            return weeks
        },

        formatDateKey(date) {
            const year = date.getFullYear()
            const month = String(date.getMonth() + 1).padStart(2, '0')
            const day = String(date.getDate()).padStart(2, '0')

            return `${year}-${month}-${day}`
        },

        formatMonthKey(year, monthIndex) {
            return `${year}-${String(monthIndex + 1).padStart(2, '0')}`
        },

        monthKeyForSelectedYear(monthNumber) {
            const normalizedMonth = Number.parseInt(String(monthNumber), 10)

            if (!Number.isInteger(normalizedMonth) || normalizedMonth < 1 || normalizedMonth > 12) {
                return null
            }

            const year = normalizedMonth >= 9 ? this.selectedYear : this.selectedYear + 1

            return `${year}-${String(normalizedMonth).padStart(2, '0')}`
        },

        normalizeMonthAssignmentKey(monthKey) {
            const rawMonthKey = String(monthKey).trim()
            const match = rawMonthKey.match(/^(?:\d{4}-)?(\d{2})$/)

            if (!match) {
                return rawMonthKey
            }

            return this.monthKeyForSelectedYear(match[1]) ?? rawMonthKey
        },

        weekKeyForSelectedYear(isoWeek) {
            const normalizedWeek = Number.parseInt(String(isoWeek), 10)

            if (!Number.isInteger(normalizedWeek) || normalizedWeek < 1 || normalizedWeek > 53) {
                return null
            }

            for (const month of this.allMonths) {
                const matchingWeek = month.weeks.find((week) => week.kw === normalizedWeek)

                if (matchingWeek?.weekKey) {
                    return matchingWeek.weekKey
                }
            }

            return null
        },

        normalizeWeekAssignmentKey(weekKey) {
            const rawWeekKey = String(weekKey).trim()
            const weekStart = new Date(`${rawWeekKey}T00:00:00`)

            if (Number.isNaN(weekStart.getTime())) {
                return rawWeekKey
            }

            return this.weekKeyForSelectedYear(this.getISOWeek(weekStart)) ?? rawWeekKey
        },

        getISOWeek(date) {
            const d = new Date(Date.UTC(date.getFullYear(), date.getMonth(), date.getDate()))
            d.setUTCDate(d.getUTCDate() + 4 - (d.getUTCDay() || 7))
            const yearStart = new Date(Date.UTC(d.getUTCFullYear(), 0, 1))
            return Math.ceil((((d - yearStart) / 86400000) + 1) / 7)
        },

        monthHue(idx) {
            const base = 220
            return (base + idx * 28) % 360
        },

        topicHue(idx) {
            const base = 200
            return (base + idx * 32) % 360
        },

        calendarScrollElement() {
            const calendarScrollRef = this.$refs.calendarScroll

            if (calendarScrollRef instanceof HTMLElement) {
                return calendarScrollRef
            }

            if (calendarScrollRef?.$el instanceof HTMLElement) {
                return calendarScrollRef.$el
            }

            return null
        },

        firstHighlightedCalendarElement() {
            const calendarScrollElement = this.calendarScrollElement()

            if (!calendarScrollElement) {
                return null
            }

            for (const month of this.visibleMonths) {
                if (!this.isMonthAssignedToHighlightedItem(month)) {
                    continue
                }

                if (!this.shouldCollapseMonth(month)) {
                    const firstAssignedWeek = month.weeks.find((week) => this.isWeekAssignedToHighlightedItem(week.weekKey))

                    if (firstAssignedWeek) {
                        const weekElement = calendarScrollElement.querySelector(`[data-week-key="${firstAssignedWeek.weekKey}"]`)

                        if (weekElement instanceof HTMLElement) {
                            return weekElement
                        }
                    }
                }

                const monthElement = calendarScrollElement.querySelector(`[data-month-key="${month.assignmentKey}"]`)

                if (monthElement instanceof HTMLElement) {
                    return monthElement
                }
            }

            return null
        },

        scrollHighlightedCalendarIntoView() {
            const calendarScrollElement = this.calendarScrollElement()
            const targetElement = this.firstHighlightedCalendarElement()

            if (!calendarScrollElement || !targetElement) {
                return
            }

            const containerRect = calendarScrollElement.getBoundingClientRect()
            const targetRect = targetElement.getBoundingClientRect()
            const topOffset = Math.min(Math.round(containerRect.height * 0.22), 180)
            const top = Math.max(
                0,
                calendarScrollElement.scrollTop + (targetRect.top - containerRect.top) - topOffset,
            )

            if (typeof calendarScrollElement.scrollTo === 'function') {
                calendarScrollElement.scrollTo({
                    top,
                    behavior: 'smooth',
                })
                return
            }

            calendarScrollElement.scrollTop = top
        },

        openTopic(topicId) {
            this.topicDrag = null
            this.unitDrag = null
            this.selectedTopicId = topicId
            this.setSelectedUnit(null, null)
            this.$nextTick(() => this.$refs.openedTopicTitle?.focus())
        },

        backToTopics() {
            const topicId = this.selectedTopicId
            this.unitDrag = null
            this.selectedTopicId = null
            this.setSelectedUnit(null, null)

            this.$nextTick(() => {
                const topicButtons = this.$refs.topicList?.querySelectorAll('[data-topic-id]') ?? []
                Array.from(topicButtons).find((button) => button.dataset.topicId === topicId)?.focus()
            })
        },

        isUnitSelected(topicId, unitId) {
            return this.selectedUnitTopicId === topicId && this.selectedUnitId === unitId
        },

        toggleSelectedUnit(topicId, unitId) {
            this.selectedTopicId = topicId

            if (this.isUnitSelected(topicId, unitId)) {
                this.setSelectedUnit(null, null)
                return
            }

            this.setSelectedUnit(topicId, unitId)
            this.loadSelectedUnitFiles()
        },

        setSelectedUnit(topicId, unitId) {
            this.selectedUnitTopicId = topicId
            this.selectedUnitId = unitId
            this.selectedUnitFiles = []
            this.selectedUnitFilesLoading = false
            this.selectedUnitFilesError = ''
            this.selectedUnitFileToRename = null
            this.selectedUnitFileRenameName = ''
            this.selectedUnitFileRenameExtension = ''
            this.selectedUnitFileRenaming = false
            this.selectedUnitFileRenameError = ''
            this.selectedUnitFileToDelete = null
            this.selectedUnitFileDeleting = false
            this.selectedUnitFileDeleteError = ''
        },

        buildCurriculumPayload(overrides = {}) {
            return {
                title: this.curriculum.title,
                description: this.curriculum.description,
                is_finished: this.curriculumIsFinished,
                topics: this.curriculumTopics,
                ...overrides,
            }
        },

        async toggleCurriculumStatus() {
            if (this.isPageActionLocked) return

            const isFinished = !this.curriculumIsFinished
            this.curriculumStatusSaving = true

            try {
                const updatedCurriculum = await this.persistCurriculum({
                    is_finished: isFinished,
                }, 'Curriculumstatus konnte nicht gespeichert werden.')

                if (!updatedCurriculum) return

                useNotificationStore().notify({
                    message: isFinished
                        ? 'Curriculum wurde als fertig markiert.'
                        : 'Curriculum wurde als in Arbeit markiert.',
                    type: 'success',
                    timeout: 2200,
                })
            } finally {
                this.curriculumStatusSaving = false
            }
        },

        async persistCurriculum(overrides, fallbackMessage) {
            try {
                const response = await axios.put(
                    `/api/admin/teaching/curricula/${this.curriculum.id}`,
                    this.buildCurriculumPayload(overrides),
                )

                const updatedCurriculum = response.data?.data || { ...this.curriculum, ...overrides }
                this.$emit('updated', updatedCurriculum)

                return updatedCurriculum
            } catch (error) {
                useNotificationStore().notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || fallbackMessage,
                    type: 'error',
                    timeout: 3000,
                })

                return null
            }
        },

        async persistTopicAssignment(topicId, overrides, fallbackMessage) {
            const nextTopics = this.curriculumTopics.map((topic) => (
                topic.id === topicId
                    ? this.reconcileTopicUnitAssignments(this.buildTopicPayload(topic, overrides), 'topic')
                    : this.buildTopicPayload(topic)
            ))

            this.topicSaving = true

            try {
                return await this.persistCurriculum({
                    topics: nextTopics,
                }, fallbackMessage)
            } finally {
                this.topicSaving = false
            }
        },

        async persistUnitAssignment(topicId, unitId, overrides, fallbackMessage) {
            const nextTopics = this.curriculumTopics.map((topic) => {
                if (topic.id !== topicId) {
                    return this.buildTopicPayload(topic)
                }

                return this.reconcileTopicUnitAssignments(this.buildTopicPayload(topic, {
                    units: topic.units.map((unit) => (
                        unit.id === unitId
                            ? this.buildUnitPayload(unit, overrides)
                            : this.buildUnitPayload(unit)
                    )),
                }), 'units')
            })

            this.topicSaving = true

            try {
                return await this.persistCurriculum({
                    topics: nextTopics,
                }, fallbackMessage)
            } finally {
                this.topicSaving = false
            }
        },

        openTopicForm(topic = null) {
            this.topicFormError = null
            this.showTopicForm = true
            this.topicForm = this.newTopicForm(topic)
            this.focusTopicTitleField()
        },

        focusTopicTitleField() {
            this.$nextTick(() => {
                const topicTitleField = this.$refs.topicTitleField
                const fieldElement = topicTitleField?.$el ?? topicTitleField

                fieldElement?.querySelector?.('input')?.focus()
            })
        },

        cancelTopicForm() {
            if (this.topicSaving) return

            this.topicFormError = null
            this.showTopicForm = false
            this.topicForm = this.newTopicForm()
        },

        openUnitForm(topicId, unit = null) {
            this.unitFormError = null
            this.showUnitFormForTopicId = topicId
            this.unitForm = this.newUnitForm(topicId, unit)
        },

        editSelectedUnit() {
            if (this.topicSaving || this.isPageActionLocked) return
            if (!this.selectedTopic || !this.selectedUnit) return

            this.openUnitForm(this.selectedTopic.id, this.selectedUnit)
        },

        openSelectedUnitMaterialDialog(explanationMode = false) {
            if (this.topicSaving || this.isPageActionLocked) return
            if (!this.selectedTopic || !this.selectedUnit) return

            this.unitFilesExplanationMode = explanationMode === true
            this.unitFilesDialogOpen = true
        },

        async loadSelectedUnitFiles() {
            const endpoint = this.selectedUnitFilesEndpoint
            if (!endpoint) {
                this.selectedUnitFiles = []
                this.selectedUnitFilesError = ''
                return
            }

            this.selectedUnitFilesLoading = true
            this.selectedUnitFilesError = ''

            try {
                const response = await axios.get(endpoint)

                if (this.selectedUnitFilesEndpoint === endpoint) {
                    this.onUnitFilesChanged(response?.data?.data)
                }
            } catch {
                if (this.selectedUnitFilesEndpoint === endpoint) {
                    this.selectedUnitFiles = []
                    this.selectedUnitFilesError = 'Die Materialdateien konnten nicht geladen werden.'
                }
            } finally {
                if (this.selectedUnitFilesEndpoint === endpoint) {
                    this.selectedUnitFilesLoading = false
                }
            }
        },

        onUnitFilesChanged(files) {
            const topicId = this.selectedUnitTopicId
            const unitId = this.selectedUnitId
            if (!topicId || !unitId) return

            this.selectedUnitFiles = Array.isArray(files) ? files : []
            this.selectedUnitFilesError = ''
            this.setSelectedUnitFileCount(this.selectedUnitFiles.length)

            const curriculumFiles = this.curriculum.unit_files ?? {}
            this.$emit('updated', {
                id: this.curriculum.id,
                unit_file_counts: this.unitFileCounts,
                unit_files: {
                    ...curriculumFiles,
                    [topicId]: { ...curriculumFiles[topicId], [unitId]: this.selectedUnitFiles },
                },
            })
        },

        normalizeUnitFileCounts(counts) {
            if (!counts || typeof counts !== 'object' || Array.isArray(counts)) return {}

            return Object.entries(counts).reduce((normalizedTopics, [topicId, unitCounts]) => {
                if (!unitCounts || typeof unitCounts !== 'object' || Array.isArray(unitCounts)) return normalizedTopics

                const normalizedUnits = Object.entries(unitCounts).reduce((units, [unitId, count]) => {
                    const normalizedCount = Math.max(0, Math.trunc(Number(count) || 0))
                    if (normalizedCount > 0) units[String(unitId)] = normalizedCount

                    return units
                }, {})

                if (Object.keys(normalizedUnits).length > 0) normalizedTopics[String(topicId)] = normalizedUnits

                return normalizedTopics
            }, {})
        },

        unitFileCount(topicId, unitId) {
            return this.unitFileCounts?.[String(topicId)]?.[String(unitId)] || 0
        },

        unitFileCountLabel(topicId, unitId) {
            const count = this.unitFileCount(topicId, unitId)

            return count === 1 ? '1 angehängte Datei' : `${count} angehängte Dateien`
        },

        setSelectedUnitFileCount(count) {
            if (!this.selectedUnitTopicId || !this.selectedUnitId) return

            const topicId = String(this.selectedUnitTopicId)
            const unitId = String(this.selectedUnitId)
            const normalizedCount = Math.max(0, Math.trunc(Number(count) || 0))
            const topicCounts = { ...(this.unitFileCounts[topicId] || {}) }

            if (normalizedCount > 0) topicCounts[unitId] = normalizedCount
            else delete topicCounts[unitId]

            const nextCounts = { ...this.unitFileCounts }
            if (Object.keys(topicCounts).length > 0) nextCounts[topicId] = topicCounts
            else delete nextCounts[topicId]

            this.unitFileCounts = nextCounts
        },

        unitFilePreviewUrl(file) {
            return file?.preview_url || null
        },

        promptRenameSelectedUnitFile(file) {
            if (this.selectedUnitFileRenaming || this.selectedUnitFileDeleting || this.isPageActionLocked || !file?.id) return

            const { basename, extension } = this.splitUnitFileName(file.name)

            this.selectedUnitFileRenameError = ''
            this.selectedUnitFileRenameName = basename
            this.selectedUnitFileRenameExtension = extension
            this.selectedUnitFileToRename = file
        },

        splitUnitFileName(fileName) {
            const name = String(fileName || '')
            const lastDotPosition = name.lastIndexOf('.')

            if (lastDotPosition <= 0 || lastDotPosition === name.length - 1) {
                return { basename: name, extension: '' }
            }

            return {
                basename: name.slice(0, lastDotPosition),
                extension: name.slice(lastDotPosition),
            }
        },

        closeSelectedUnitFileRenameDialog() {
            if (this.selectedUnitFileRenaming) return

            this.selectedUnitFileToRename = null
            this.selectedUnitFileRenameName = ''
            this.selectedUnitFileRenameExtension = ''
            this.selectedUnitFileRenameError = ''
        },

        async confirmSelectedUnitFileRename() {
            const endpoint = this.selectedUnitFilesEndpoint
            const file = this.selectedUnitFileToRename
            const name = this.selectedUnitFileRenameName.trim()
            if (!endpoint || !file?.id || !name || this.selectedUnitFileRenaming || this.isPageActionLocked) return

            this.selectedUnitFileRenaming = true
            this.selectedUnitFileRenameError = ''

            try {
                const response = await axios.patch(`${endpoint}/${file.id}`, { basename: name })
                if (this.selectedUnitFilesEndpoint !== endpoint) return

                const renamedFile = response?.data?.data

                if (renamedFile?.id) {
                    this.onUnitFilesChanged(this.selectedUnitFiles.map((selectedFile) => (
                        selectedFile.id === renamedFile.id ? renamedFile : selectedFile
                    )))
                }

                this.selectedUnitFileToRename = null
                this.selectedUnitFileRenameName = ''
                this.selectedUnitFileRenameExtension = ''
            } catch (error) {
                const validationErrors = error?.response?.data?.errors || {}
                this.selectedUnitFileRenameError = validationErrors.basename?.[0]
                    || error?.response?.data?.message
                    || 'Die Materialdatei konnte nicht umbenannt werden.'
            } finally {
                this.selectedUnitFileRenaming = false
            }
        },

        promptDeleteSelectedUnitFile(file) {
            if (this.selectedUnitFileRenaming || this.selectedUnitFileDeleting || this.isPageActionLocked || !file?.id) return

            this.selectedUnitFileDeleteError = ''
            this.selectedUnitFileToDelete = file
        },

        closeSelectedUnitFileDeleteDialog() {
            if (this.selectedUnitFileDeleting) return

            this.selectedUnitFileToDelete = null
            this.selectedUnitFileDeleteError = ''
        },

        async confirmSelectedUnitFileDelete() {
            const endpoint = this.selectedUnitFilesEndpoint
            const file = this.selectedUnitFileToDelete
            if (!endpoint || !file?.id || this.selectedUnitFileDeleting || this.isPageActionLocked) return

            this.selectedUnitFileDeleting = true
            this.selectedUnitFileDeleteError = ''

            try {
                await axios.delete(`${endpoint}/${file.id}`)
                if (this.selectedUnitFilesEndpoint !== endpoint) return

                this.onUnitFilesChanged(this.selectedUnitFiles.filter((selectedFile) => selectedFile.id !== file.id))
                this.selectedUnitFileToDelete = null
            } catch (error) {
                this.selectedUnitFileDeleteError = error?.response?.data?.message
                    || 'Die Materialdatei konnte nicht entfernt werden.'
            } finally {
                this.selectedUnitFileDeleting = false
            }
        },

        unitFileIcon(file) {
            if (file.explanation_key) return 'mdi-presentation-play'
            const mimeType = String(file?.mime_type || '').toLowerCase()

            if (mimeType === 'application/pdf') return 'mdi-file-pdf-box'
            if (mimeType.startsWith('image/')) return 'mdi-file-image-outline'

            return 'mdi-file-document-outline'
        },

        unitFileMeta(file) {
            if (file.explanation_key) return 'Interaktive Erklärung'
            const size = this.formatBytes(file?.size_bytes)

            return size || 'Datei'
        },

        promptDeleteSelectedUnit() {
            if (this.topicSaving || this.isPageActionLocked) return
            if (!this.selectedTopic || !this.selectedUnit) return

            this.contentToDelete = {
                type: 'unit',
                title: this.selectedUnit.title,
                topicId: this.selectedTopic.id,
                unitId: this.selectedUnit.id,
            }
            this.contentDeleteDialogOpen = true
        },

        cancelUnitForm() {
            if (this.topicSaving) return

            this.unitFormError = null
            this.showUnitFormForTopicId = null
            this.unitForm = this.newUnitForm()
        },

        async activateTopicAssignmentMode(topic, assignmentType) {
            if (this.isEditingTopic || this.isEditingUnit) return
            if (this.topicSaving) return

            this.activeTopicAssignmentId = topic.id
            this.activeTopicAssignmentUnitId = null
            this.activeTopicAssignmentType = assignmentType

            if (!['none', 'all_weeks'].includes(assignmentType)) {
                return
            }

            await this.persistTopicAssignment(topic.id, {
                assignment_type: assignmentType,
                month_keys: [],
                week_keys: [],
            }, 'Datumszuordnung konnte nicht gespeichert werden.')
        },

        async activateUnitAssignmentMode(topic, unit, assignmentType) {
            if (this.isEditingTopic || this.isEditingUnit) return
            if (this.topicSaving) return

            this.activeTopicAssignmentId = topic.id
            this.activeTopicAssignmentUnitId = unit.id
            this.activeTopicAssignmentType = assignmentType

            if (!['none', 'all_weeks'].includes(assignmentType)) {
                return
            }

            await this.persistUnitAssignment(topic.id, unit.id, {
                assignment_type: assignmentType,
                month_keys: [],
                week_keys: [],
            }, 'Datumszuordnung der Einheit konnte nicht gespeichert werden.')
        },

        async toggleTopicMonthAssignment(topic, monthKey) {
            if (this.isEditingTopic || this.isEditingUnit) return
            if (this.topicSaving) return

            this.activeTopicAssignmentId = topic.id
            this.activeTopicAssignmentUnitId = null
            this.activeTopicAssignmentType = 'month'

            const monthKeys = topic.assignment_type === 'month'
                ? [...topic.month_keys]
                : []

            const nextMonthKeys = monthKeys.includes(monthKey)
                ? (monthKeys.length === 1 ? monthKeys : monthKeys.filter((value) => value !== monthKey))
                : [...monthKeys, monthKey].sort()

            await this.persistTopicAssignment(topic.id, {
                assignment_type: 'month',
                month_keys: nextMonthKeys,
                week_keys: [],
            }, 'Monatszuordnung konnte nicht gespeichert werden.')
        },

        async updateTopicMonthWeekCount(topic, monthKey, weeks) {
            if (this.isEditingTopic || this.isEditingUnit) return
            if (this.topicSaving) return
            if (topic.assignment_type !== 'month') return

            const updatedTopic = this.applyMonthWeekCount(topic, monthKey, weeks)

            await this.persistTopicAssignment(topic.id, {
                assignment_type: 'month',
                month_keys: updatedTopic.month_keys,
                month_week_counts: updatedTopic.month_week_counts,
                week_keys: [],
            }, 'Wochenanzahl konnte nicht gespeichert werden.')
        },

        async toggleUnitMonthAssignment(topic, unit, monthKey) {
            if (this.isEditingTopic || this.isEditingUnit) return
            if (this.topicSaving) return

            this.activeTopicAssignmentId = topic.id
            this.activeTopicAssignmentUnitId = unit.id
            this.activeTopicAssignmentType = 'month'

            const monthKeys = unit.assignment_type === 'month'
                ? [...unit.month_keys]
                : []

            const nextMonthKeys = monthKeys.includes(monthKey)
                ? (monthKeys.length === 1 ? monthKeys : monthKeys.filter((value) => value !== monthKey))
                : [...monthKeys, monthKey].sort()

            await this.persistUnitAssignment(topic.id, unit.id, {
                assignment_type: 'month',
                month_keys: nextMonthKeys,
                week_keys: [],
            }, 'Monatszuordnung der Einheit konnte nicht gespeichert werden.')
        },

        async updateUnitMonthWeekCount(topic, unit, monthKey, weeks) {
            if (this.isEditingTopic || this.isEditingUnit) return
            if (this.topicSaving) return
            if (unit.assignment_type !== 'month') return

            const updatedUnit = this.applyMonthWeekCount(unit, monthKey, weeks)

            await this.persistUnitAssignment(topic.id, unit.id, {
                assignment_type: 'month',
                month_keys: updatedUnit.month_keys,
                month_week_counts: updatedUnit.month_week_counts,
                week_keys: [],
            }, 'Wochenanzahl der Einheit konnte nicht gespeichert werden.')
        },

        async saveTopic() {
            if (this.topicSaving) return

            this.topicFormError = null

            const title = this.topicForm.title.trim()
            if (!title) {
                this.topicFormError = 'Bitte einen Thementitel eingeben.'
                return
            }

            const topicId = this.topicForm.id || `topic-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`
            const existingTopic = this.findTopic(topicId)
            const normalizedTopic = this.buildTopicPayload(existingTopic, {
                id: topicId,
                title,
                assignment_type: existingTopic?.assignment_type ?? 'none',
            })

            const nextTopics = this.curriculumTopics.some((topic) => topic.id === topicId)
                ? this.curriculumTopics.map((topic) => (
                    topic.id === topicId ? normalizedTopic : this.buildTopicPayload(topic)
                ))
                : [...this.curriculumTopics.map((topic) => this.buildTopicPayload(topic)), normalizedTopic]

            this.topicSaving = true

            try {
                const updatedCurriculum = await this.persistCurriculum({
                    topics: nextTopics,
                }, 'Thema konnte nicht gespeichert werden.')

                if (updatedCurriculum) {
                    this.showTopicForm = false
                    this.topicForm = this.newTopicForm()
                }
            } finally {
                this.topicSaving = false
            }
        },

        async saveUnit() {
            this.unitFormError = null

            const title = this.unitForm.title.trim()
            if (!title) {
                this.unitFormError = 'Bitte einen Einheitentitel eingeben.'
                return
            }

            const topic = this.findTopic(this.unitForm.topicId)
            if (!topic) {
                this.unitFormError = 'Das zugehörige Thema wurde nicht gefunden.'
                return
            }

            const unitId = this.unitForm.id || `unit-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`
            const existingUnit = this.findUnit(topic.id, unitId)
            const normalizedUnit = this.buildUnitPayload(existingUnit, {
                id: unitId,
                title,
                is_exam: this.unitForm.is_exam,
                assignment_type: existingUnit?.assignment_type ?? 'none',
            })

            const nextTopics = this.curriculumTopics.map((entry) => {
                if (entry.id !== topic.id) {
                    return this.buildTopicPayload(entry)
                }

                const nextUnits = entry.units.some((unit) => unit.id === unitId)
                    ? entry.units.map((unit) => (
                        unit.id === unitId ? normalizedUnit : this.buildUnitPayload(unit)
                    ))
                    : [...entry.units.map((unit) => this.buildUnitPayload(unit)), normalizedUnit]

                return this.buildTopicPayload(entry, {
                    units: nextUnits,
                })
            })

            this.topicSaving = true

            try {
                const updatedCurriculum = await this.persistCurriculum({
                    topics: nextTopics,
                }, 'Einheit konnte nicht gespeichert werden.')

                if (updatedCurriculum) {
                    this.showUnitFormForTopicId = null
                    this.unitForm = this.newUnitForm()
                }
            } finally {
                this.topicSaving = false
            }
        },

        moveArrayItem(items, fromIndex, direction) {
            const targetIndex = fromIndex + direction
            if (fromIndex === targetIndex || fromIndex < 0 || targetIndex < 0 || fromIndex >= items.length || targetIndex >= items.length) {
                return items
            }

            const nextItems = [...items]
            const [movedItem] = nextItems.splice(fromIndex, 1)
            nextItems.splice(targetIndex, 0, movedItem)

            return nextItems
        },

        async moveTopic(topicId, direction) {
            if (this.topicSaving || this.isPageActionLocked) return

            const topicIndex = this.curriculumTopics.findIndex((topic) => topic.id === topicId)
            const nextTopics = this.moveArrayItem(this.curriculumTopics, topicIndex, direction)
            if (nextTopics === this.curriculumTopics) return

            this.topicSaving = true

            try {
                await this.persistCurriculum({
                    topics: nextTopics.map((topic) => this.buildTopicPayload(topic)),
                }, 'Reihenfolge der Themen konnte nicht gespeichert werden.')
            } finally {
                this.topicSaving = false
            }
        },

        async reorderWithKeyboard(event, direction, topicId, unitId = null) {
            if (!this.v4Layout) return

            event.preventDefault()
            const control = event.currentTarget
            if (unitId === null) await this.moveTopic(topicId, direction)
            else await this.moveUnit(topicId, unitId, direction)
            control.focus()
        },

        startTopicDrag(event, topicId) {
            if (!this.canReorderTopics || !event.dataTransfer) {
                event.preventDefault()
                return
            }

            event.dataTransfer.effectAllowed = 'move'
            event.dataTransfer.setData('text/plain', topicId)
            const card = event.currentTarget.closest('.curriculum-detail__topic-item')
            if (card) event.dataTransfer.setDragImage?.(card, 16, 16)

            this.topicDrag = { topicId, targetTopicId: null }
        },

        highlightTopicDropTarget(event, topicId) {
            if (!this.canReorderTopics || !this.topicDrag) return

            event.preventDefault()
            this.topicDrag.targetTopicId = this.topicDrag.topicId === topicId ? null : topicId
            if (event.dataTransfer) event.dataTransfer.dropEffect = this.topicDrag.targetTopicId ? 'move' : 'none'
        },

        clearTopicDropTarget(event, topicId) {
            if (this.topicDrag?.targetTopicId === topicId && !event.currentTarget.contains(event.relatedTarget)) {
                this.topicDrag.targetTopicId = null
            }
        },

        async dropTopic(event, targetTopicId) {
            const drag = this.topicDrag
            this.topicDrag = null
            if (!this.canReorderTopics || !drag) return

            event.preventDefault()
            const sourceIndex = this.curriculumTopics.findIndex((topic) => topic.id === drag.topicId)
            const targetIndex = this.curriculumTopics.findIndex((topic) => topic.id === targetTopicId)
            if (sourceIndex < 0 || targetIndex < 0 || sourceIndex === targetIndex) return

            await this.moveTopic(drag.topicId, targetIndex - sourceIndex)
        },

        startUnitDrag(event, unitId) {
            if (!this.canReorderUnits || !event.dataTransfer) {
                event.preventDefault()
                return
            }

            event.dataTransfer.effectAllowed = 'move'
            event.dataTransfer.setData('text/plain', unitId)
            const card = event.currentTarget.closest('.curriculum-detail__unit-item')
            if (card) event.dataTransfer.setDragImage?.(card, 16, 16)

            this.unitDrag = { topicId: this.selectedTopicId, unitId, targetUnitId: null }
        },

        highlightUnitDropTarget(event, unitId) {
            if (!this.canReorderUnits || this.unitDrag?.topicId !== this.selectedTopicId) return

            event.preventDefault()
            this.unitDrag.targetUnitId = this.unitDrag.unitId === unitId ? null : unitId
            if (event.dataTransfer) event.dataTransfer.dropEffect = this.unitDrag.targetUnitId ? 'move' : 'none'
        },

        clearUnitDropTarget(event, unitId) {
            if (this.unitDrag?.targetUnitId === unitId && !event.currentTarget.contains(event.relatedTarget)) {
                this.unitDrag.targetUnitId = null
            }
        },

        async dropUnit(event, targetUnitId) {
            const drag = this.unitDrag
            this.unitDrag = null
            if (!this.canReorderUnits || drag?.topicId !== this.selectedTopicId) return

            event.preventDefault()
            const units = this.selectedTopic.units
            const sourceIndex = units.findIndex((unit) => unit.id === drag.unitId)
            const targetIndex = units.findIndex((unit) => unit.id === targetUnitId)
            if (sourceIndex < 0 || targetIndex < 0 || sourceIndex === targetIndex) return

            await this.moveUnit(drag.topicId, drag.unitId, targetIndex - sourceIndex)
        },

        async moveUnit(topicId, unitId, direction) {
            if (this.topicSaving || this.isPageActionLocked) return

            const topic = this.findTopic(topicId)
            if (!topic) return

            const unitIndex = topic.units.findIndex((unit) => unit.id === unitId)
            if (unitIndex === -1) return

            const reorderedUnits = this.moveArrayItem(topic.units, unitIndex, direction)
            if (reorderedUnits === topic.units) {
                return
            }

            const nextTopics = this.curriculumTopics.map((entry) => (
                entry.id === topicId
                    ? this.buildTopicPayload(entry, { units: reorderedUnits })
                    : this.buildTopicPayload(entry)
            ))

            this.topicSaving = true

            try {
                await this.persistCurriculum({
                    topics: nextTopics,
                }, 'Reihenfolge der Einheiten konnte nicht gespeichert werden.')
            } finally {
                this.topicSaving = false
            }
        },

        async deleteTopic(topicId) {
            const nextTopics = this.curriculumTopics.filter((topic) => topic.id !== topicId)

            this.topicSaving = true

            try {
                const updatedCurriculum = await this.persistCurriculum({
                    topics: nextTopics,
                }, 'Thema konnte nicht entfernt werden.')

                if (updatedCurriculum && this.topicForm.id === topicId) {
                    this.showTopicForm = false
                    this.topicForm = this.newTopicForm()
                }

                if (updatedCurriculum && this.activeTopicAssignmentId === topicId) {
                    this.activeTopicAssignmentId = null
                    this.activeTopicAssignmentUnitId = null
                    this.activeTopicAssignmentType = null
                }

                return updatedCurriculum !== null
            } finally {
                this.topicSaving = false
            }
        },

        async deleteUnit(topicId, unitId) {
            const nextTopics = this.curriculumTopics.map((topic) => {
                if (topic.id !== topicId) {
                    return this.buildTopicPayload(topic)
                }

                return this.buildTopicPayload(topic, {
                    units: topic.units
                        .filter((unit) => unit.id !== unitId)
                        .map((unit) => this.buildUnitPayload(unit)),
                })
            })

            this.topicSaving = true

            try {
                const updatedCurriculum = await this.persistCurriculum({
                    topics: nextTopics,
                }, 'Einheit konnte nicht entfernt werden.')

                if (updatedCurriculum && this.unitForm.id === unitId) {
                    this.showUnitFormForTopicId = null
                    this.unitForm = this.newUnitForm()
                }

                if (updatedCurriculum && this.activeTopicAssignmentUnitId === unitId) {
                    this.activeTopicAssignmentId = null
                    this.activeTopicAssignmentUnitId = null
                    this.activeTopicAssignmentType = null
                }

                if (updatedCurriculum && this.isUnitSelected(topicId, unitId)) {
                    this.setSelectedUnit(null, null)
                }

                return updatedCurriculum !== null
            } finally {
                this.topicSaving = false
            }
        },

        async loadDocuments() {
            const requestId = ++this.documentsRequestId
            this.docsLoading = true
            this.documentsLoadError = ''
            try {
                const res = await axios.get(`/api/admin/teaching/curricula/${this.curriculum.id}/documents`)
                if (requestId === this.documentsRequestId) this.documents = res.data?.data || []
            } catch {
                if (requestId === this.documentsRequestId) this.documentsLoadError = 'Anhänge konnten nicht geladen werden.'
            } finally {
                if (requestId === this.documentsRequestId) this.docsLoading = false
            }
        },

        openDocumentUpload() {
            this.documentUploadError = ''
            this.showUploadOptions = true
        },

        async saveNotes() {
            if (!this.notesDirty || this.topicSaving || this.isPageActionLocked) return

            const curriculumId = this.curriculum.id
            const notes = this.notes.trim() || null
            this.notesSaving = true
            this.notesError = ''

            try {
                const { data } = await axios.patch(updateCurriculum.patch(curriculumId).url, { notes })
                if (this.curriculum.id !== curriculumId) return

                this.$emit('updated', { ...this.curriculum, notes: data.data.notes })
                this.notesDraft = null
                useNotificationStore().notify({ type: 'success', message: 'Notiz gespeichert.' })
            } catch (error) {
                if (this.curriculum.id === curriculumId) {
                    this.notesError = error.response?.data?.errors?.notes?.[0] || 'Die Notiz konnte nicht gespeichert werden.'
                }
            } finally {
                if (this.curriculum.id === curriculumId) this.notesSaving = false
            }
        },


        removeDocument(doc) {
            if (this.isPageActionLocked || !doc) return
            this.documentToDelete = doc
            this.documentDeleteDialogOpen = true
        },

        closeDocumentDeleteDialog() {
            if (this.documentDeleteLoading) return
            this.documentDeleteDialogOpen = false
            this.documentToDelete = null
        },

        async confirmDocumentDelete() {
            if (this.isPageActionLocked) return
            if (!this.documentToDelete?.id) {
                this.closeDocumentDeleteDialog()
                return
            }

            this.documentDeleteLoading = true
            let wasDeleted = false

            try {
                await axios.delete(`/api/admin/teaching/curricula/${this.curriculum.id}/documents/${this.documentToDelete.id}`)
                this.documents = this.documents.filter((d) => d.id !== this.documentToDelete.id)
                wasDeleted = true
            } catch {
                // silent
            } finally {
                this.documentDeleteLoading = false
                if (wasDeleted) {
                    this.closeDocumentDeleteDialog()
                }
            }
        },

        searchMaterials(value) {
            if (this._materialSearchTimer) clearTimeout(this._materialSearchTimer)
            this._materialSearchTimer = setTimeout(() => {
                this.doSearchMaterials(value || '')
            }, 300)
        },

        async doSearchMaterials(search) {
            this.materialsLoading = true
            try {
                const res = await axios.get(`/api/admin/teaching/curricula/${this.curriculum.id}/materials/cards`, {
                    params: { search, per_page: 20 },
                })
                this.materialResults = Array.isArray(res.data?.data)
                    ? res.data.data.map((card) => this.normalizeAttachedMaterial(card)).filter((card) => card.id)
                    : []
            } catch {
                this.materialResults = []
            } finally {
                this.materialsLoading = false
            }
        },

        async attachMaterial(card) {
            if (this.isPageActionLocked) return
            try {
                const res = await axios.post(`/api/admin/teaching/curricula/${this.curriculum.id}/documents/attach-material`, {
                    material_card_id: card.id,
                })
                const attachedDocument = res.data?.data || null
                const attachmentCount = this.materialFileAttachmentCount(card)
                this.materialDialogOpen = false
                this.showUploadOptions = false
                await this.loadDocuments()
                if (attachedDocument?.id) {
                    const nextDocument = this.documents.find((document) => document.id === attachedDocument.id) || attachedDocument
                    if (attachmentCount === 1) {
                        await this.openMaterialAttachmentDialog(nextDocument)
                        if (this.materialAttachmentOptions.length === 1) {
                            await this.selectMaterialAttachment(this.materialAttachmentOptions[0])
                        }
                        return
                    }

                    await this.openMaterialAttachmentDialog(nextDocument)
                }
            } catch {
                // silent
            }
        },

        async openMaterialAttachmentDialog(doc) {
            if (this.isPageActionLocked || !doc || doc.source_type !== 'material') return

            this.materialAttachmentDialogOpen = true
            this.materialAttachmentDocument = doc
            this.materialAttachmentOptions = []
            this.materialAttachmentError = null
            this.selectedMaterialAttachmentId = doc.material_card_attachment_id || null
            this.materialAttachmentLoading = true

            try {
                const res = await axios.get(`/api/admin/teaching/curricula/${this.curriculum.id}/documents/${doc.id}/material-attachments`)
                this.materialAttachmentOptions = res.data?.data || []
                this.selectedMaterialAttachmentId = res.data?.meta?.selected_attachment_id ?? doc.material_card_attachment_id ?? null
            } catch {
                this.materialAttachmentOptions = []
                this.materialAttachmentError = 'Die Anhänge des Materials konnten nicht geladen werden.'
            } finally {
                this.materialAttachmentLoading = false
            }
        },

        closeMaterialAttachmentDialog() {
            this.materialAttachmentDialogOpen = false
            this.materialAttachmentDocument = null
            this.materialAttachmentOptions = []
            this.materialAttachmentError = null
            this.selectedMaterialAttachmentId = null
        },

        async selectMaterialAttachment(attachment) {
            if (
                this.isPageActionLocked
                || this.savingMaterialAttachment
                || !this.materialAttachmentDocument
                || !attachment?.id
            ) {
                return
            }

            this.savingMaterialAttachment = true

            try {
                const res = await axios.patch(
                    `/api/admin/teaching/curricula/${this.curriculum.id}/documents/${this.materialAttachmentDocument.id}/material-attachment`,
                    {
                        material_card_attachment_id: attachment.id,
                    },
                )

                const updatedDocument = res.data?.data || null
                if (!updatedDocument) {
                    return
                }

                this.documents = this.documents.map((document) => (
                    document.id === updatedDocument.id ? updatedDocument : document
                ))
                this.savingMaterialAttachment = false
                this.closeMaterialAttachmentDialog()
            } catch {
                this.materialAttachmentError = 'Der ausgewählte Anhang konnte nicht gespeichert werden.'
            } finally {
                this.savingMaterialAttachment = false
            }
        },

        formatBytes(bytes) {
            const size = Number(bytes)
            if (!Number.isFinite(size) || size <= 0) {
                return ''
            }

            if (size < 1024) {
                return `${size} B`
            }

            const units = ['KB', 'MB', 'GB']
            let value = size / 1024
            let unitIndex = 0

            while (value >= 1024 && unitIndex < units.length - 1) {
                value /= 1024
                unitIndex += 1
            }

            return `${value.toFixed(value >= 10 ? 0 : 1)} ${units[unitIndex]}`
        },

        contentMaterialPreviewAttachmentIcon(attachment) {
            const mimeType = String(attachment?.mime_type || '').toLowerCase()

            return mimeType.startsWith('image/')
                ? 'mdi-file-image-outline'
                : 'mdi-file-document-outline'
        },

        normalizeDownloadFileName(value) {
            const normalized = String(value || '')
                .trim()
                .replace(/[\\/:*?"<>|]/g, '_')

            return normalized.slice(0, 255) || 'Datei'
        },

        filenameFromContentDisposition(headerValue) {
            const header = String(headerValue || '').trim()
            if (!header) return ''

            const utf8Match = header.match(/filename\*\s*=\s*UTF-8''([^;]+)/i)
            if (utf8Match?.[1]) {
                try {
                    return decodeURIComponent(utf8Match[1]).trim()
                } catch {
                    return String(utf8Match[1]).trim()
                }
            }

            const plainMatch = header.match(/filename\s*=\s*\"?([^\";]+)\"?/i)
            return String(plainMatch?.[1] || '').trim()
        },

        async exportCurriculum(includeMaterials = false) {
            if (this.isExportingCurriculum) {
                return
            }

            this.isExportingCurriculum = true

            try {
                const response = await axios.get(curriculumExport.url(this.curriculum.id, includeMaterials ? {
                    query: { include_materials: 1 },
                } : undefined), {
                    responseType: 'blob',
                })

                this.downloadCurriculumResponse(
                    response,
                    `Curriculum_${this.curriculum.title}.${includeMaterials ? 'zip' : 'json'}`,
                    includeMaterials ? 'application/zip' : 'application/json',
                )
                this.exportDialogOpen = false
            } catch (error) {
                let message = error?.response?.data?.message
                if (error?.response?.data instanceof Blob) {
                    try {
                        const payload = JSON.parse(await error.response.data.text())
                        message = payload.message
                    } catch {
                        // A failed download may return an HTML error page.
                    }
                }
                useNotificationStore().notify({
                    status: error?.response?.status,
                    message: message || 'Curriculum konnte nicht exportiert werden.',
                    type: 'error',
                    timeout: 3000,
                })
            } finally {
                this.isExportingCurriculum = false
            }
        },

        async downloadCurriculumPrint(format) {
            if (this.printingCurriculumFormat) return

            const isWord = format === 'docx'
            const printRoute = isWord ? curriculumWord : curriculumPdf
            this.printingCurriculumFormat = format

            try {
                const response = await axios.get(printRoute.url(this.curriculum.id), {
                    responseType: 'blob',
                })

                this.downloadCurriculumResponse(
                    response,
                    `Curriculum_${this.curriculum.title}.${format}`,
                    isWord ? 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' : 'application/pdf',
                )
                this.printDialogOpen = false
            } catch (error) {
                useNotificationStore().notify({
                    status: error?.response?.status,
                    message: error?.response?.data?.message || (isWord ? 'Word-Dokument konnte nicht erstellt werden.' : 'PDF konnte nicht erstellt werden.'),
                    type: 'error',
                    timeout: 3000,
                })
            } finally {
                this.printingCurriculumFormat = null
            }
        },

        downloadCurriculumResponse(response, fallbackFileName, mimeType) {
            const disposition = response?.headers?.['content-disposition']
            const serverFileName = this.filenameFromContentDisposition(disposition)
            const fileName = this.normalizeDownloadFileName(serverFileName || fallbackFileName)
            const blob = response?.data instanceof Blob ? response.data : new Blob([response?.data], { type: mimeType })
            const objectUrl = URL.createObjectURL(blob)
            const link = document.createElement('a')
            link.href = objectUrl
            link.download = fileName
            document.body.appendChild(link)
            link.click()
            link.remove()
            URL.revokeObjectURL(objectUrl)
        },

        async downloadContentMaterialAttachment(attachment) {
            const downloadUrl = String(attachment?.download_url || '').trim()
            if (downloadUrl === '') {
                useNotificationStore().notify({
                    message: 'Datei ist derzeit nicht verfügbar.',
                    type: 'warning',
                    timeout: 3000,
                })
                return
            }

            try {
                const response = await axios.get(downloadUrl, {
                    responseType: 'blob',
                })

                const disposition = response?.headers?.['content-disposition']
                const serverFileName = this.filenameFromContentDisposition(disposition)
                const fallbackName = String(attachment?.name || '').trim()
                const fileName = this.normalizeDownloadFileName(serverFileName || fallbackName)
                const blob = response?.data instanceof Blob ? response.data : new Blob([response?.data])
                const objectUrl = URL.createObjectURL(blob)
                const link = document.createElement('a')
                link.href = objectUrl
                link.download = fileName
                document.body.appendChild(link)
                link.click()
                link.remove()
                URL.revokeObjectURL(objectUrl)
            } catch (error) {
                useNotificationStore().notify({
                    status: error?.response?.status,
                    message: error?.response?.data?.message || 'Datei konnte nicht heruntergeladen werden.',
                    type: 'error',
                    timeout: 3000,
                })
            }
        },

        materialFileAttachmentCount(card) {
            const count = Number(card?.attachments_count ?? 0)
            return Number.isFinite(count) && count > 0 ? count : 0
        },

        materialAttachmentCountLabel(card) {
            const count = this.materialFileAttachmentCount(card)
            if (count === 1) {
                return '1 Anhang'
            }

            return `${count} Anhänge`
        },

        materialPickerSubtitle(card) {
            const parts = []
            const subject = typeof card?.subject === 'string' ? card.subject.trim() : ''
            const attachmentCount = this.materialFileAttachmentCount(card)

            if (subject !== '') {
                parts.push(subject)
            }

            const sourceLabel = this.materialSourceLabel(card)
            if (sourceLabel !== '') {
                parts.push(sourceLabel)
            }

            if (attachmentCount > 0) {
                parts.push(this.materialAttachmentCountLabel(card))
            } else {
                parts.push('Keine Anhänge')
            }

            return parts.join(' · ')
        },
    },
}
</script>

<style scoped>
.curriculum-detail {
    width: 100%;
}

.curriculum-detail__header {
    grid-column: 1 / -1;
    margin-bottom: 8px;
    padding: 16px 18px;
    border: 1px solid rgba(37, 99, 235, 0.22);
    border-radius: 18px;
    background:
        radial-gradient(circle at top right, rgba(99, 102, 241, 0.14), transparent 46%),
        rgba(219, 234, 254, 0.62);
    box-shadow: 0 10px 24px rgba(15, 23, 42, 0.08);
}

.curriculum-detail__header-actions {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 10px;
    margin-bottom: 18px;
}

.curriculum-detail__file-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
}

.curriculum-detail__back-btn {
    min-height: 44px;
    padding-inline: 18px;
    font-weight: 800;
    letter-spacing: 0.01em;
    box-shadow: 0 8px 18px rgba(37, 99, 235, 0.3);
}

.curriculum-detail__back-btn:hover:not(.v-btn--disabled) {
    transform: translateY(-1px);
    box-shadow: 0 10px 22px rgba(37, 99, 235, 0.38);
}

.curriculum-detail__back-btn:focus-visible {
    outline: 3px solid rgba(37, 99, 235, 0.32);
    outline-offset: 2px;
}

.curriculum-detail__print-btn {
    min-height: 40px;
    font-weight: 700;
    letter-spacing: 0.01em;
}

.curriculum-detail__copy-content-btn {
    min-height: 40px;
    font-weight: 700;
    letter-spacing: 0.01em;
}

.curriculum-detail__title-row {
    display: flex;
    align-items: flex-end;
    justify-content: space-between;
    gap: 16px;
}

.curriculum-detail__eyebrow {
    margin-bottom: 4px;
    color: #2563eb;
    font-size: 0.7rem;
    font-weight: 800;
    letter-spacing: 0.12em;
    text-transform: uppercase;
}

.curriculum-detail__title {
    font-size: clamp(1.45rem, 3vw, 2rem);
    font-weight: 800;
    color: #0f172a;
    line-height: 1.15;
    margin: 0;
}

.curriculum-detail__title-heading {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
}

.curriculum-detail__status-marker {
    flex-shrink: 0;
    font-weight: 800;
    letter-spacing: 0.01em;
}

.curriculum-detail__desc {
    font-size: 0.88rem;
    color: #475569;
    margin: 4px 0 0;
}

.curriculum-detail__summary {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    flex-shrink: 0;
    padding: 8px 12px;
    border: 1px solid rgba(37, 99, 235, 0.14);
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.78);
    color: #1e3a8a;
    font-size: 0.78rem;
    font-weight: 700;
}

.curriculum-detail__picker-sheet {
    border: 1px solid rgba(99, 102, 241, 0.2);
    background: rgba(15, 23, 42, 0.7);
}

.semester-toggle__btn {
    color: #c7d2fe !important;
    border-color: rgba(148, 163, 184, 0.35) !important;
}

.semester-toggle .v-btn--active.semester-toggle__btn {
    color: #fff !important;
}

/* ---------- Body layout ---------- */
.curriculum-detail__body {
    display: grid;
    grid-template-columns: 64fr 36px 36fr;
    align-items: start;
    gap: 8px;
}

.curriculum-detail__body--compact-calendar {
    grid-template-columns: 64fr 36px 36fr;
}

.curriculum-detail__body--resizing {
    cursor: col-resize;
    user-select: none;
}

.curriculum-detail__card-splitter {
    position: sticky;
    top: 12px;
    display: flex;
    align-items: center;
    align-self: stretch;
    justify-content: center;
    min-height: 200px;
    outline: none;
    cursor: col-resize;
    touch-action: none;
}

.curriculum-detail__card-splitter-line {
    position: absolute;
    inset-block: 10px;
    width: 2px;
    border-radius: 999px;
    background: linear-gradient(180deg, transparent, rgba(99, 102, 241, 0.55) 12%, rgba(37, 99, 235, 0.72) 88%, transparent);
    transition: width 160ms ease, box-shadow 160ms ease;
}

.curriculum-detail__card-splitter-handle {
    position: relative;
    z-index: 1;
    display: flex;
    align-items: center;
    justify-content: center;
    width: 34px;
    height: 34px;
    border: 1px solid rgba(99, 102, 241, 0.38);
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.96);
    box-shadow: 0 6px 18px rgba(30, 64, 175, 0.2);
    color: #3730a3;
    transition: border-color 160ms ease, box-shadow 160ms ease, transform 160ms ease;
}

.curriculum-detail__card-splitter:hover .curriculum-detail__card-splitter-line,
.curriculum-detail__card-splitter:focus-visible .curriculum-detail__card-splitter-line,
.curriculum-detail__body--resizing .curriculum-detail__card-splitter-line {
    width: 4px;
    box-shadow: 0 0 0 4px rgba(99, 102, 241, 0.1);
}

.curriculum-detail__card-splitter:hover .curriculum-detail__card-splitter-handle,
.curriculum-detail__card-splitter:focus-visible .curriculum-detail__card-splitter-handle,
.curriculum-detail__body--resizing .curriculum-detail__card-splitter-handle {
    border-color: rgba(79, 70, 229, 0.72);
    box-shadow: 0 8px 22px rgba(30, 64, 175, 0.3), 0 0 0 4px rgba(99, 102, 241, 0.12);
    transform: scale(1.06);
}

/* ---------- Calendar ---------- */
.curriculum-detail__calendar-scroll {
    position: sticky;
    top: 72px;
    align-self: flex-start;
    max-height: calc(100vh - 84px);
    overflow-y: auto;
    overflow-x: hidden;
    overscroll-behavior: contain;
    background: rgba(15, 23, 42, 0.32);
    border: 1px solid rgba(148, 163, 184, 0.12);
}

.curriculum-detail__calendar {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 16px;
    flex-shrink: 0;
    width: clamp(430px, 29vw, 500px);
}

.curriculum-detail__calendar--compact {
    width: clamp(250px, 18vw, 300px);
}

.curriculum-detail__calendar--compact .curriculum-detail__month {
    width: min(100%, 300px);
}

.curriculum-detail__month {
    --accent: hsl(var(--month-hue), 70%, 42%);
    --accent-dim: hsl(var(--month-hue), 50%, 88%);
    --accent-glow: hsl(var(--month-hue), 70%, 50%);
    --month-tint: hsla(var(--month-hue), 80%, 55%, 0.12);
    border-radius: 20px;
    border: 1px solid hsla(var(--month-hue), 55%, 45%, 0.3);
    background: rgba(255, 255, 255, 0.84);
    box-shadow: 0 2px 6px rgba(15, 23, 42, 0.05);
    overflow: hidden;
    width: 100%;
    box-sizing: border-box;
}

.curriculum-detail__month-header {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 12px;
    width: 100%;
    padding: 14px 20px 8px;
    background:
        linear-gradient(135deg, var(--month-tint), transparent 70%),
        rgba(255, 255, 255, 0.6);
    border: none;
    border-bottom: 1px solid hsla(var(--month-hue), 55%, 45%, 0.28);
    cursor: pointer;
    text-align: left;
}

.curriculum-detail__month-name {
    font-size: 1.15rem;
    font-weight: 700;
    color: var(--accent);
    letter-spacing: 0.02em;
}

.curriculum-detail__month-week-meta {
    flex: 0 0 auto;
    margin-left: auto;
    max-width: min(58%, 240px);
    text-align: right;
}

.curriculum-detail__month-week-count {
    display: inline-flex;
    align-items: center;
    gap: 0.24rem;
    padding: 0.16rem 0.48rem;
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.72);
    color: #475569;
    font-size: 0.74rem;
    font-weight: 700;
    line-height: 1.2;
    white-space: nowrap;
}

.curriculum-detail__month-week-count--overassigned {
    background: rgba(254, 226, 226, 0.92);
    color: #b91c1c;
}

.curriculum-detail__month-week-warning {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 1rem;
    height: 1rem;
    border-radius: 999px;
    background: #dc2626;
    color: #fff;
    font-size: 0.68rem;
    font-weight: 900;
    line-height: 1;
}

.curriculum-detail__month--with-topics {
    box-shadow: 0 0 0 1px rgba(165, 180, 252, 0.08), 0 14px 30px rgba(15, 23, 42, 0.24);
}

.curriculum-detail__month--with-exams {
    box-shadow: 0 0 0 1px rgba(220, 38, 38, 0.22), 0 14px 30px rgba(127, 29, 29, 0.22);
}

.curriculum-detail__month--topic-selected {
    border-color: rgba(79, 70, 229, 0.62);
    box-shadow: 0 0 0 2px rgba(99, 102, 241, 0.28), 0 16px 34px rgba(79, 70, 229, 0.2);
}

.curriculum-detail__month--collapsed .curriculum-detail__month-topics {
    padding-bottom: 14px;
    border-bottom: none;
}

.curriculum-detail__month--collapsed .curriculum-detail__month-topic-units,
.curriculum-detail__month--collapsed .curriculum-detail__month-topic-unit {
    font-weight: 400;
}

.curriculum-detail__month-topics {
    display: flex;
    flex-direction: column;
    gap: 8px;
    padding: 12px 18px 4px;
    border-bottom: 1px solid hsl(var(--month-hue), 50%, 30%, 0.18);
}

.curriculum-detail__month-topics-label {
    font-size: 0.68rem;
    font-weight: 700;
    letter-spacing: 0.08em;
    text-transform: uppercase;
    color: #000;
}

.curriculum-detail__month-topics-text {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 4px;
    color: #000;
    font-size: 0.78rem;
    font-weight: 500;
    line-height: 1.3;
}

.curriculum-detail__month-topic-line {
    display: block;
}

.curriculum-detail__month-topic-name {
    font-weight: 700;
}

.curriculum-detail__month-topic-units {
    font-weight: 500;
}

.curriculum-detail__month-topic-units .curriculum-detail__overview-entry:not(:last-child) {
    margin-right: 0.3rem;
}

.curriculum-detail__month-topic-unit {
    font-weight: 500;
}

.curriculum-detail__month-topic-weeks {
    font-weight: 600;
    opacity: 0.82;
}


.curriculum-detail__overview-entry {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    min-width: 0;
    max-width: 100%;
    color: inherit;
    white-space: normal;
    overflow-wrap: anywhere;
}

.curriculum-detail__overview-entry--exam {
    color: #4f46e5;
    text-shadow: none;
}

.curriculum-detail__overview-entry-icon {
    color: currentColor;
    flex-shrink: 0;
}

/* ---------- Weeks ---------- */
.curriculum-detail__weeks {
    padding: 10px 12px 14px;
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 4px;
    width: 100%;
}

.curriculum-detail__week {
    display: inline-flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
    padding: 6px 10px;
    border-radius: 12px;
    background:
        radial-gradient(circle at top right, rgba(99, 102, 241, 0.1), transparent 60%),
        linear-gradient(180deg, rgba(238, 242, 255, 0.95), rgba(224, 231, 255, 0.85)) !important;
    border: 1px solid rgba(99, 102, 241, 0.18) !important;
    box-shadow: 0 2px 6px rgba(15, 23, 42, 0.05);
    transition: background 0.2s, border-color 0.2s;
    position: relative;
    width: 100%;
    box-sizing: border-box;
}

.curriculum-detail__week--compact {
    gap: 8px;
    padding: 6px 8px;
}

.curriculum-detail__week:hover {
    border-color: rgba(99, 102, 241, 0.3) !important;
}

.curriculum-detail__week .curriculum-detail__week-kw,
.curriculum-detail__week .curriculum-detail__day-name {
    color: #475569;
}

.curriculum-detail__week .curriculum-detail__week-num,
.curriculum-detail__week .curriculum-detail__day-num {
    color: #1e293b;
}

.curriculum-detail__week .curriculum-detail__week-range {
    color: #475569 !important;
}

.curriculum-detail__week .curriculum-detail__week-topics {
    color: #1e293b !important;
    text-shadow: none !important;
}

.curriculum-detail__week .curriculum-detail__day {
    background: rgba(255, 255, 255, 0.7);
    border: 1px solid rgba(99, 102, 241, 0.12);
}

.curriculum-detail__week--topic-selectable {
    cursor: pointer;
    border-color: rgba(129, 140, 248, 0.28);
}

.curriculum-detail__week--topic-selectable:hover {
    background: rgba(49, 46, 129, 0.18);
    border-color: rgba(129, 140, 248, 0.42);
}

.curriculum-detail__week--topic-selected {
    background: rgba(79, 70, 229, 0.28) !important;
    border-color: rgba(99, 102, 241, 0.72) !important;
    box-shadow: 0 0 0 1px rgba(129, 140, 248, 0.24), 0 0 22px rgba(79, 70, 229, 0.24);
}

.curriculum-detail__week--current {
    background: rgba(99, 102, 241, 0.12) !important;
    border-color: rgba(99, 102, 241, 0.35) !important;
    box-shadow: 0 0 16px rgba(99, 102, 241, 0.15);
}

.curriculum-detail__week--free {
    background: rgba(34, 197, 94, 0.12) !important;
    border-color: rgba(34, 197, 94, 0.35) !important;
    box-shadow: 0 0 16px rgba(34, 197, 94, 0.12);
}

.curriculum-detail__week--with-topics {
    border-color: rgba(96, 165, 250, 0.48);
    background: linear-gradient(135deg, rgba(37, 99, 235, 0.2), rgba(30, 41, 59, 0.9) 42%, rgba(15, 23, 42, 0.82));
    box-shadow: 0 0 0 1px rgba(147, 197, 253, 0.14), 0 0 18px rgba(59, 130, 246, 0.16);
}

.curriculum-detail__week--with-topics:hover {
    border-color: rgba(96, 165, 250, 0.48);
    box-shadow: 0 0 0 1px rgba(147, 197, 253, 0.14), 0 0 18px rgba(59, 130, 246, 0.16);
}

.curriculum-detail__week-status {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}

.curriculum-detail__week-status-icon {
    color: #16a34a !important;
}

/* ---------- Week number ---------- */
.curriculum-detail__week-number {
    display: flex;
    flex-direction: column;
    align-items: center;
    min-width: 32px;
    flex-shrink: 0;
}

.curriculum-detail__week-kw {
    font-size: 0.6rem;
    font-weight: 700;
    text-transform: uppercase;
    color: #64748b;
    letter-spacing: 0.08em;
}

.curriculum-detail__week-num {
    font-size: 1rem;
    font-weight: 800;
    color: var(--accent);
    line-height: 1;
}

/* ---------- Days grid ---------- */
.curriculum-detail__week-days {
    display: flex;
    gap: 2px;
    flex: 1;
}

.curriculum-detail__day {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    width: 36px;
    height: 38px;
    border-radius: 10px;
    background: rgba(30, 41, 59, 0.5);
    border: 1px solid rgba(148, 163, 184, 0.06);
    transition: all 0.15s;
}

.curriculum-detail__day--outside {
    opacity: 0.2;
}

.curriculum-detail__day--today {
    background: linear-gradient(135deg, #4f46e5, #7c3aed) !important;
    border-color: #818cf8 !important;
    opacity: 1 !important;
    box-shadow: 0 0 14px rgba(99, 102, 241, 0.5);
}

.curriculum-detail__day-name {
    font-size: 0.54rem;
    font-weight: 700;
    color: #64748b;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    line-height: 1;
}

.curriculum-detail__day--today .curriculum-detail__day-name {
    color: #c7d2fe;
}

.curriculum-detail__day-num {
    font-size: 0.82rem;
    font-weight: 700;
    color: #cbd5e1;
    line-height: 1.2;
}

.curriculum-detail__day--today .curriculum-detail__day-num {
    color: #fff;
}

/* ---------- Week range label ---------- */
.curriculum-detail__week-range {
    font-size: 0.7rem;
    color: #475569;
    font-weight: 500;
    white-space: nowrap;
    min-width: 64px;
    text-align: right;
}

.curriculum-detail__week--compact .curriculum-detail__week-range {
    min-width: auto;
}

.curriculum-detail__week--free .curriculum-detail__week-range {
    color: #86efac;
}

.curriculum-detail__week--with-topics .curriculum-detail__week-range {
    color: #bfdbfe;
}

.curriculum-detail__week-range-label {
    display: inline-flex;
    align-items: center;
    min-height: 24px;
    padding: 0;
    border-radius: 999px;
    transition: background 0.18s ease, color 0.18s ease, box-shadow 0.18s ease, padding 0.18s ease, transform 0.18s ease;
}

.curriculum-detail__week-range-label--selected {
    padding: 0.2rem 0.62rem;
    background: rgba(79, 70, 229, 0.3);
    color: #1e1b4b !important;
    font-weight: 800;
    letter-spacing: 0.02em;
    box-shadow: 0 8px 16px rgba(79, 70, 229, 0.22);
}

.curriculum-detail__week-actions {
    display: flex;
    align-items: center;
    gap: 6px;
    flex-shrink: 0;
    margin-left: auto;
}

.curriculum-detail__week-topics {
    order: 4;
    flex-basis: 100%;
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    column-gap: 10px;
    row-gap: 4px;
    margin-top: -2px;
    color: #dbeafe;
    font-size: 0.74rem;
    font-weight: 600;
    line-height: 1.2;
    text-align: left;
}

.curriculum-detail__week--with-topics .curriculum-detail__week-topics {
    color: #eff6ff;
    text-shadow: 0 1px 10px rgba(37, 99, 235, 0.22);
}

.curriculum-detail__week-topic-label {
    display: inline-block;
    padding: 0.24rem 0.38rem;
    border-radius: 0.36rem;
    background: rgba(250, 204, 21, 0.82);
    color: #1f2937;
    line-height: 1;
    vertical-align: middle;
    text-shadow: none;
}

.curriculum-detail__week-topic-label-topic {
    font-weight: 700;
}

.curriculum-detail__week-topic-label-unit {
    margin-left: 0.22rem;
    font-weight: 400;
}

.curriculum-detail__week-topic-label-unit--no-prefix {
    margin-left: 0;
}

.curriculum-detail__week--with-exams {
    border-color: rgba(220, 38, 38, 0.45) !important;
    box-shadow: inset 0 0 0 1px rgba(220, 38, 38, 0.1), 0 8px 18px rgba(127, 29, 29, 0.14);
}

.curriculum-detail__week--with-exams .curriculum-detail__week-topics {
    color: #4f46e5 !important;
    text-shadow: none !important;
}

.curriculum-detail__week--topic-selected,
.curriculum-detail__week--topic-selected:hover {
    border-color: rgba(129, 140, 248, 0.52) !important;
}

.curriculum-detail__week-chip {
    font-weight: 700;
    letter-spacing: 0.02em;
}

/* ---------- Side cards ---------- */
.curriculum-detail__side-card {
    position: static;
}

.curriculum-detail__side-card-inner {
    border-radius: 20px;
    border: 1px solid rgba(148, 163, 184, 0.18);
    background: linear-gradient(135deg, rgba(30, 41, 59, 0.85) 0%, rgba(15, 23, 42, 0.85) 100%);
    backdrop-filter: blur(12px);
    min-height: 200px;
}

.curriculum-detail__side-card-header {
    display: flex;
    align-items: center;
    padding: 14px 20px 10px;
    border-bottom: 1px solid rgba(148, 163, 184, 0.12);
    font-size: 1.15rem;
    font-weight: 700;
    color: #e2e8f0;
}

.curriculum-detail__side-card-body {
    padding: 14px 20px;
}

.curriculum-detail__side-card--content .curriculum-detail__side-card-inner {
    border: 1px solid rgba(15, 23, 42, 0.12);
    background:
        radial-gradient(circle at top right, rgba(37, 99, 235, 0.18), transparent 52%),
        linear-gradient(150deg, rgba(255, 255, 255, 0.95), rgba(241, 245, 249, 0.93));
    box-shadow:
        0 10px 24px rgba(15, 23, 42, 0.11),
        inset 0 1px 0 rgba(255, 255, 255, 0.7);
    color: #0f172a;
}

.curriculum-detail__side-card--content .curriculum-detail__side-card-header {
    padding: 10px 14px 8px;
    color: #0f172a;
    font-size: 1.05rem;
    border-bottom-color: rgba(30, 41, 59, 0.1);
    background: linear-gradient(135deg, rgba(255, 255, 255, 0.5), rgba(219, 234, 254, 0.36));
}

.curriculum-detail__side-card--content {
    width: 100%;
    min-width: 0;
    max-width: 100%;
}

.curriculum-detail__side-card--documents {
    position: sticky;
    top: 12px;
    width: 100%;
    min-width: 0;
    max-width: 100%;
}

.curriculum-detail__side-card--documents .curriculum-detail__side-card-inner {
    border: 1px solid rgba(15, 23, 42, 0.12);
    background:
        radial-gradient(circle at top right, rgba(37, 99, 235, 0.18), transparent 52%),
        linear-gradient(150deg, rgba(255, 255, 255, 0.95), rgba(241, 245, 249, 0.93));
    box-shadow:
        0 10px 24px rgba(15, 23, 42, 0.11),
        inset 0 1px 0 rgba(255, 255, 255, 0.7);
    color: #0f172a;
}

.curriculum-detail__side-card--documents .curriculum-detail__side-card-header {
    color: #0f172a;
    border-bottom-color: rgba(30, 41, 59, 0.1);
    background: linear-gradient(135deg, rgba(255, 255, 255, 0.5), rgba(219, 234, 254, 0.36));
}

.curriculum-detail__side-card--documents .curriculum-detail__side-card-body {
    color: #1e293b;
}

.curriculum-detail__selected-unit-title {
    color: #0f172a;
    font-size: 0.82rem;
    font-weight: 700;
    line-height: 1.25;
}

.curriculum-detail__side-card--unit-actions .curriculum-detail__side-card-body {
    max-height: calc(100vh - 190px);
    overflow-y: auto;
}

.curriculum-detail__unit-files-heading,
.curriculum-detail__unit-actions-heading {
    display: flex;
    align-items: center;
    gap: 8px;
    color: #334155;
    font-size: 0.78rem;
    font-weight: 700;
    letter-spacing: 0.04em;
    text-transform: uppercase;
}

.curriculum-detail__unit-files-list {
    display: flex;
    flex-direction: column;
    gap: 6px;
}

.curriculum-detail__unit-file {
    border: 1px solid rgba(37, 99, 235, 0.16);
    background: rgba(239, 246, 255, 0.72);
}

.curriculum-detail__unit-file-name {
    font-size: 0.78rem;
    line-height: 1.2;
    white-space: normal;
    overflow-wrap: anywhere;
}

.curriculum-detail__unit-files-empty {
    padding: 10px 12px;
    border: 1px dashed rgba(100, 116, 139, 0.28);
    border-radius: 10px;
    color: #64748b;
    font-size: 0.78rem;
    text-align: center;
}

.curriculum-detail__unit-files-error {
    font-size: 0.78rem;
}

.curriculum-detail__unit-action-list {
    display: flex;
    flex-direction: column;
    gap: 6px;
}

.curriculum-detail__unit-action-list :deep(.v-list-item) {
    border: 1px solid rgba(99, 102, 241, 0.16);
    background: rgba(238, 242, 255, 0.76);
}

.curriculum-detail__unit-action-list :deep(.v-list-item:hover) {
    border-color: rgba(79, 70, 229, 0.32);
    background: rgba(224, 231, 255, 0.92);
}

.curriculum-detail__side-card--content .curriculum-detail__side-card-body {
    padding: 10px 14px;
    color: #1e293b;
}

.curriculum-detail__content-toolbar {
    display: flex;
    justify-content: flex-end;
    gap: 12px;
}

.curriculum-detail__content-actions {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    flex-wrap: wrap;
    gap: 8px;
}

.curriculum-detail__preview {
    margin-top: 8px;
    padding: 7px 8px;
    border: 1px solid rgba(37, 99, 235, 0.22);
    border-radius: 10px;
    background: rgba(219, 234, 254, 0.45);
}

.curriculum-detail__content-footer {
    display: flex;
    justify-content: flex-end;
    margin-top: 8px;
}

.curriculum-detail__topic-form {
    border-radius: 14px;
    border: 1px solid rgba(15, 23, 42, 0.12);
    background: linear-gradient(180deg, rgba(255, 255, 255, 0.96), rgba(241, 245, 249, 0.96));
    padding: 14px;
    box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.6);
}

.curriculum-detail__topic-form-actions {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}

.curriculum-detail__unit-dialog-actions {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 12px;
    flex-wrap: wrap;
}

.curriculum-detail__topic-form-error {
    font-size: 0.8rem;
    color: #fecaca;
}

.curriculum-detail__material-dialog {
    display: flex;
    flex-direction: column;
    gap: 16px;
}

.curriculum-detail__material-dialog-toolbar {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
}

.curriculum-detail__material-dialog-title {
    font-size: 0.95rem;
    font-weight: 700;
    color: #0f172a;
}

.curriculum-detail__material-dialog-subtitle {
    font-size: 0.8rem;
    color: #64748b;
    line-height: 1.45;
}

.curriculum-detail__material-dialog-empty {
    color: #64748b;
}

.curriculum-detail__material-dialog-error {
    color: #b91c1c;
}

.curriculum-detail__material-mode-toggle {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}

.curriculum-detail__material-results {
    max-height: 380px;
    overflow-y: auto;
}

.curriculum-detail__material-selection-layout {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(300px, 0.85fr);
    gap: 14px;
}

.curriculum-detail__material-result-item {
    border: 1px solid rgba(99, 102, 241, 0.14);
    background:
        radial-gradient(circle at top right, rgba(99, 102, 241, 0.08), transparent 60%),
        linear-gradient(180deg, rgba(255, 255, 255, 0.96), rgba(238, 242, 255, 0.92));
    cursor: pointer;
}

.curriculum-detail__material-result-item--active {
    border-color: rgba(79, 70, 229, 0.38);
    box-shadow: 0 0 0 1px rgba(129, 140, 248, 0.18);
}

.curriculum-detail__material-browser {
    display: flex;
    flex-direction: column;
    gap: 14px;
}

.curriculum-detail__material-browser-panel,
.curriculum-detail__material-browser-results {
    padding: 12px;
    border-radius: 14px;
    border: 1px solid rgba(148, 163, 184, 0.18);
    background: linear-gradient(180deg, rgba(255, 255, 255, 0.96), rgba(241, 245, 249, 0.94));
}

.curriculum-detail__material-filter-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 12px;
}

.curriculum-detail__material-browser-summary {
    display: flex;
    align-items: stretch;
    gap: 12px;
    flex-wrap: wrap;
    margin-top: 12px;
}

.curriculum-detail__material-browser-summary-card {
    min-width: 180px;
    padding: 10px 12px;
    border-radius: 12px;
    border: 1px solid rgba(148, 163, 184, 0.16);
    background: rgba(255, 255, 255, 0.76);
}

.curriculum-detail__material-browser-summary-label {
    font-size: 0.72rem;
    font-weight: 700;
    letter-spacing: 0.05em;
    text-transform: uppercase;
    color: #64748b;
    margin-bottom: 4px;
}

.curriculum-detail__material-browser-summary-value {
    font-size: 0.88rem;
    font-weight: 600;
    color: #1e293b;
    line-height: 1.4;
}

.curriculum-detail__material-browser-reset {
    margin-left: auto;
    align-self: center;
}

.curriculum-detail__material-preview-panel {
    padding: 12px;
    border-radius: 14px;
    border: 1px solid rgba(148, 163, 184, 0.18);
    background: linear-gradient(180deg, rgba(255, 255, 255, 0.96), rgba(241, 245, 249, 0.94));
    display: flex;
    flex-direction: column;
    min-height: 420px;
}

.curriculum-detail__material-preview-copy {
    margin-bottom: 10px;
}

.curriculum-detail__material-preview-title {
    font-size: 0.92rem;
    font-weight: 700;
    color: #0f172a;
}

.curriculum-detail__material-preview-subtitle {
    margin-top: 4px;
    font-size: 0.78rem;
    color: #64748b;
    line-height: 1.45;
}

.curriculum-detail__material-preview-list {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.curriculum-detail__material-preview-list-item {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding: 10px 12px;
    border-radius: 12px;
    border: 1px solid rgba(148, 163, 184, 0.18);
    background: rgba(255, 255, 255, 0.82);
    cursor: pointer;
}

.curriculum-detail__material-preview-list-item:hover {
    border-color: rgba(99, 102, 241, 0.28);
    background: rgba(238, 242, 255, 0.92);
}

.curriculum-detail__material-preview-list-copy {
    min-width: 0;
    flex: 1;
}

.curriculum-detail__material-preview-list-title {
    font-size: 0.84rem;
    font-weight: 600;
    color: #1e293b;
}

.curriculum-detail__material-preview-list-subtitle {
    margin-top: 2px;
    font-size: 0.74rem;
    color: #64748b;
}

.curriculum-detail__material-preview-list-actions {
    display: flex;
    align-items: center;
    gap: 4px;
    flex-shrink: 0;
}

.curriculum-detail__material-preview-empty {
    flex: 1;
    min-height: 220px;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    text-align: center;
    color: #64748b;
    border-radius: 12px;
    border: 1px dashed rgba(148, 163, 184, 0.26);
    background: rgba(248, 250, 252, 0.86);
    padding: 16px;
}

.curriculum-detail__fullscreen-preview {
    height: 100vh;
    display: flex;
    flex-direction: column;
    background: rgba(248, 250, 252, 0.98) !important;
}

.curriculum-detail__modal-preview {
    display: flex;
    flex-direction: column;
    min-height: min(78vh, 820px);
    background: rgba(248, 250, 252, 0.98) !important;
}

.curriculum-detail__fullscreen-preview-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    padding: 16px 20px;
    border-bottom: 1px solid rgba(148, 163, 184, 0.18);
}

.curriculum-detail__fullscreen-preview-actions {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 10px;
    flex-wrap: wrap;
}

.curriculum-detail__fullscreen-preview-title {
    font-size: 1rem;
    font-weight: 700;
    color: #0f172a;
}

.curriculum-detail__fullscreen-preview-subtitle {
    margin-top: 4px;
    font-size: 0.82rem;
    color: #64748b;
}

.curriculum-detail__fullscreen-preview-close-btn {
    font-weight: 700;
    letter-spacing: 0.01em;
    min-width: 130px;
    box-shadow: 0 10px 24px rgba(185, 28, 28, 0.18);
}

.curriculum-detail__fullscreen-preview-body {
    flex: 1;
    padding: 0 !important;
    background: rgba(226, 232, 240, 0.55);
}

.curriculum-detail__fullscreen-preview-iframe,
.curriculum-detail__fullscreen-preview-image {
    width: 100%;
    height: calc(100vh - 82px);
    border: none;
    display: block;
    background: #fff;
}

.curriculum-detail__fullscreen-preview-image {
    object-fit: contain;
}

.curriculum-detail__modal-preview-iframe,
.curriculum-detail__modal-preview-image {
    width: 100%;
    height: min(68vh, 720px);
    border: none;
    display: block;
    background: #fff;
}

.curriculum-detail__modal-preview-image {
    object-fit: contain;
}

.curriculum-detail__fullscreen-preview-empty {
    height: calc(100vh - 82px);
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    text-align: center;
    color: #475569;
    padding: 24px;
}

.curriculum-detail__material-browser-heading {
    font-size: 0.78rem;
    font-weight: 700;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    color: #64748b;
    margin-bottom: 10px;
}

.curriculum-detail__editor-dialog-card {
    background: linear-gradient(180deg, #f8fafc 0%, #f1f5f9 100%) !important;
    color: #0f172a;
    border: 1px solid rgba(148, 163, 184, 0.22);
    box-shadow: 0 20px 40px rgba(15, 23, 42, 0.14);
}

.curriculum-detail__editor-dialog-form {
    border-color: rgba(148, 163, 184, 0.18);
    background: linear-gradient(180deg, rgba(255, 255, 255, 0.96), rgba(241, 245, 249, 0.96));
    box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.6);
}

.curriculum-detail__editor-dialog-card :deep(.v-card-title) {
    color: #0f172a;
}

.curriculum-detail__editor-dialog-card :deep(.v-field) {
    background: rgba(255, 255, 255, 0.96);
    border-radius: 12px;
}

.curriculum-detail__editor-dialog-card :deep(.v-field__overlay) {
    background: transparent;
}

.curriculum-detail__editor-dialog-card :deep(.v-field__outline) {
    --v-field-border-opacity: 1;
    color: rgba(148, 163, 184, 0.4);
}

.curriculum-detail__editor-dialog-card :deep(.v-label),
.curriculum-detail__editor-dialog-card :deep(.v-field-label) {
    color: #64748b !important;
    opacity: 1;
}

.curriculum-detail__editor-dialog-card :deep(input),
.curriculum-detail__editor-dialog-card :deep(textarea),
.curriculum-detail__editor-dialog-card :deep(.v-field__input) {
    color: #0f172a !important;
}

.curriculum-detail__topic-title-field :deep(input) {
    cursor: default;
}

.curriculum-detail__editor-dialog-save-btn {
    background: #334155 !important;
    color: #f8fafc !important;
    box-shadow: 0 8px 18px rgba(51, 65, 85, 0.18);
}

.curriculum-detail__editor-dialog-cancel-btn {
    color: #64748b !important;
}

.curriculum-detail__copy-content-dialog {
    padding: 12px;
    border: 1px solid rgba(148, 163, 184, 0.18);
    border-radius: 14px;
    background: rgba(255, 255, 255, 0.82);
}

.curriculum-detail__copy-content-hint {
    margin: 0 0 14px;
    color: #475569;
    font-size: 0.875rem;
    line-height: 1.45;
}

.curriculum-detail__copy-content-topic-selection {
    overflow: hidden;
    border: 1px solid rgba(148, 163, 184, 0.24);
    border-radius: 12px;
    background: rgba(248, 250, 252, 0.9);
}

.curriculum-detail__copy-content-topic-selection-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    padding: 10px 12px;
    border-bottom: 1px solid rgba(148, 163, 184, 0.2);
}

.curriculum-detail__copy-content-topic-selection-title {
    color: #1e293b;
    font-size: 0.875rem;
    font-weight: 700;
}

.curriculum-detail__copy-content-topic-selection-count,
.curriculum-detail__copy-content-topic-unit-count {
    color: #64748b;
    font-size: 0.75rem;
}

.curriculum-detail__copy-content-select-all {
    flex: 0 0 auto;
}

.curriculum-detail__copy-content-topic-list {
    display: flex;
    max-height: 280px;
    flex-direction: column;
    overflow-y: auto;
    padding: 4px 8px;
}

.curriculum-detail__copy-content-topic-checkbox {
    min-width: 0;
}

.curriculum-detail__copy-content-topic-label {
    display: flex;
    min-width: 0;
    flex: 1;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
}

.curriculum-detail__copy-content-topic-title {
    min-width: 0;
    overflow: hidden;
    color: #334155;
    font-size: 0.875rem;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.curriculum-detail__copy-content-topic-unit-count {
    flex: 0 0 auto;
}

.curriculum-detail__topic-list {
    display: flex;
    flex-direction: column;
    gap: 12px;
}

.curriculum-detail__topic-item {
    display: flex;
    align-items: center;
    gap: 4px;
    min-width: 0;
    padding: 0 6px;
    border: 1px solid rgba(15, 23, 42, 0.08);
    border-radius: 8px;
    background: rgba(255, 255, 255, 0.75);
}

.curriculum-detail__topic-open {
    display: flex;
    flex: 1 1 auto;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    min-width: 0;
    min-height: 44px;
    padding: 6px;
    cursor: pointer;
    text-align: start;
    border-radius: 6px;
}

.curriculum-detail__topic-open:hover:not(:disabled) {
    background: rgba(219, 234, 254, 0.48);
}

.curriculum-detail__topic-open:disabled {
    cursor: default;
}

.curriculum-detail__topic-open:focus-visible {
    outline: 2px solid rgb(var(--v-theme-primary));
    outline-offset: -2px;
}

.curriculum-detail__topic-row {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 12px;
}

.curriculum-detail__topic-main {
    min-width: 0;
    flex: 1;
}

.curriculum-detail__topic-title-row {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
    min-width: 0;
}

.curriculum-detail__topic-title {
    font-size: 0.875rem;
    font-weight: 500;
    color: #0f172a;
    line-height: 1.35;
    overflow-wrap: anywhere;
}

.curriculum-detail__topic-unit-count {
    padding: 1px 6px;
    border-radius: 999px;
    background: rgba(226, 232, 240, 0.82);
    font-size: 0.72rem;
    font-weight: 700;
    color: #475569;
    white-space: nowrap;
}

.curriculum-detail__topic-summary-chip {
    font-weight: 600;
}

.curriculum-detail__topic-meta-chip--interactive {
    cursor: pointer;
}

.curriculum-detail__topic-meta-chips {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-top: 8px;
}

.curriculum-detail__topic-meta-text {
    margin-top: 8px;
    font-size: 0.8rem;
    color: #475569;
}

.curriculum-detail__attached-materials {
    display: flex;
    flex-direction: column;
    gap: 8px;
    margin-top: 10px;
}

.curriculum-detail__attached-materials--unit {
    margin-top: 8px;
}

.curriculum-detail__attached-material {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding: 8px 10px;
    border-radius: 10px;
    border: 1px solid rgba(99, 102, 241, 0.16);
    background:
        radial-gradient(circle at top right, rgba(99, 102, 241, 0.08), transparent 60%),
        linear-gradient(180deg, rgba(238, 242, 255, 0.94), rgba(224, 231, 255, 0.82));
}

.curriculum-detail__attached-material-copy {
    min-width: 0;
    flex: 1;
}

.curriculum-detail__attached-material-actions {
    display: flex;
    align-items: center;
    gap: 4px;
    flex-shrink: 0;
}

.curriculum-detail__attached-material-preview-btn {
    white-space: nowrap;
}

.curriculum-detail__attached-material-title {
    font-size: 0.82rem;
    font-weight: 700;
    color: #312e81;
}

.curriculum-detail__attached-material-subtitle {
    font-size: 0.72rem;
    color: #475569;
    margin-top: 2px;
}

.curriculum-detail__topic-actions {
    display: flex;
    align-items: center;
    gap: 2px;
    flex-shrink: 0;
    padding: 0;
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.7);
}

.curriculum-detail__topic-actions :deep(.v-btn) {
    width: 28px;
    min-width: 28px;
    height: 28px;
}

.curriculum-detail__unit-section-title {
    margin: 6px 0;
    font-weight: 700;
    overflow-wrap: anywhere;
}

.curriculum-detail__unit-form {
    margin-left: 14px;
}

.curriculum-detail__unit-list {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(min(100%, 15rem), 1fr));
    gap: 10px;
    margin-top: 8px;
}

.curriculum-detail__unit-item {
    display: flex;
    min-width: 0;
    min-height: 84px;
    border: 1px solid var(--v4-line, #cbd5e1);
    border-radius: 10px;
    background: var(--v4-card, #fff);
    cursor: pointer;
    transition: background 0.15s, border-color 0.15s, box-shadow 0.15s;
}

.curriculum-detail__unit-item:focus-visible {
    outline: 2px solid rgb(var(--v-theme-primary));
    outline-offset: 2px;
}

.curriculum-detail__topic-item--dragging,
.curriculum-detail__unit-item--dragging {
    opacity: 0.55;
}

.curriculum-detail__topic-item--drop-target,
.curriculum-detail__unit-item--drop-target {
    outline: 2px dashed rgb(var(--v-theme-primary));
    outline-offset: 2px;
}

.curriculum-detail__unit-heading {
    display: flex;
    align-items: flex-start;
    gap: 6px;
    min-width: 0;
}

.curriculum-detail__topic-drag-handle,
.curriculum-detail__unit-drag-handle {
    flex-shrink: 0;
    color: var(--v4-muted, #475569);
    border-radius: 4px;
}

.curriculum-detail__topic-drag-handle[draggable='true'],
.curriculum-detail__unit-drag-handle[draggable='true'] {
    cursor: grab;
}

.curriculum-detail__topic-drag-handle[draggable='true']:hover,
.curriculum-detail__unit-drag-handle[draggable='true']:hover {
    background: rgba(var(--v-theme-on-surface), 0.08);
}

.curriculum-detail__unit-item > .curriculum-detail__topic-row {
    flex: 1 1 auto;
    flex-direction: column;
    min-width: 0;
    gap: 6px;
    padding: 10px 12px 6px;
    transition: background 0.15s, box-shadow 0.15s;
    border-radius: inherit;
}

.curriculum-detail__unit-item .curriculum-detail__topic-main {
    width: 100%;
}

.curriculum-detail__unit-item .curriculum-detail__topic-actions {
    align-self: flex-end;
}

.curriculum-detail__unit-item--selected {
    background: rgba(219, 234, 254, 0.72);
    border-color: rgba(var(--v-theme-primary), 0.5);
    box-shadow: 0 0 0 1px rgba(37, 99, 235, 0.16);
}

.curriculum-detail__unit-item--exam {
    background: transparent;
    box-shadow: none;
}

.curriculum-detail__unit-item--exam > .curriculum-detail__topic-row {
    align-items: center;
    background: linear-gradient(90deg, rgba(254, 226, 226, 0.82), rgba(255, 255, 255, 0.42));
    box-shadow:
        inset 2px 0 0 rgba(220, 38, 38, 0.72),
        inset 0 0 0 1px rgba(220, 38, 38, 0.08);
}

.curriculum-detail__unit-item--exam:hover > .curriculum-detail__topic-row {
    background: linear-gradient(90deg, rgba(254, 202, 202, 0.68), rgba(255, 255, 255, 0.58));
}

.curriculum-detail__unit-item--exam.curriculum-detail__unit-item--selected {
    background: transparent;
    box-shadow: none;
}

.curriculum-detail__unit-item--exam.curriculum-detail__unit-item--selected > .curriculum-detail__topic-row {
    background: linear-gradient(90deg, rgba(254, 202, 202, 0.62), rgba(219, 234, 254, 0.74));
    box-shadow:
        inset 2px 0 0 rgba(220, 38, 38, 0.82),
        0 0 0 1px rgba(37, 99, 235, 0.16);
}

.curriculum-detail__unit-title {
    font-size: 0.875rem;
    font-weight: 600;
    color: #0f172a;
    line-height: 1.35;
    overflow-wrap: anywhere;
}

.curriculum-detail__unit-meta {
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: wrap;
    margin-top: 6px;
}

.curriculum-detail__unit-file-list {
    display: grid;
    gap: 4px;
    margin: 8px 0 0;
    padding: 0;
    list-style: none;
}

.curriculum-detail__unit-file-summary {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr);
    align-items: start;
    gap: 6px;
    padding: 4px 6px;
    border-radius: 6px;
    background: rgba(var(--v-theme-on-surface), 0.045);
    color: var(--v4-ink, #0f172a);
}

.curriculum-detail__unit-file-summary-copy {
    display: grid;
    min-width: 0;
    line-height: 1.3;
    overflow-wrap: anywhere;
}

.curriculum-detail__unit-file-summary-name {
    font-size: 0.78rem;
    font-weight: 500;
}

.curriculum-detail__unit-file-summary-meta,
.curriculum-detail__unit-no-attachments {
    color: var(--v4-muted, #475569);
    font-size: 0.72rem;
}

.curriculum-detail__unit-no-attachments {
    margin-top: 6px;
}

.curriculum-detail__unit-file-count {
    display: inline-flex;
    align-items: center;
    gap: 2px;
    min-height: 18px;
    padding: 1px 5px;
    border-radius: 999px;
    background: rgba(37, 99, 235, 0.1);
    color: #1d4ed8;
    font-size: 0.68rem;
    font-weight: 700;
    line-height: 1;
}

.curriculum-detail__unit-exam-chip {
    height: 20px;
    border: 0 !important;
    border-radius: 0 !important;
    background: #dc2626 !important;
    color: #ffffff !important;
    font-size: 0.66rem;
    font-weight: 700;
    letter-spacing: 0.015em;
    box-shadow: none !important;
}

.curriculum-detail__unit-exam-chip :deep(.v-icon) {
    font-size: 13px;
}

.curriculum-detail__unit-exam-checkbox :deep(.v-selection-control) {
    min-height: 34px;
}

.curriculum-detail__unit-exam-checkbox :deep(.v-label) {
    color: #334155;
    font-weight: 600;
}

.curriculum-detail__unit-empty {
    margin-left: 14px;
    font-size: 0.8rem;
    color: #94a3b8;
}

.curriculum-detail__topic-assignment-panel {
    margin-top: 12px;
    padding: 12px 14px;
    border-radius: 14px;
    border: 1px solid rgba(129, 140, 248, 0.34);
    background:
        linear-gradient(180deg, rgba(49, 46, 129, 0.18), rgba(15, 23, 42, 0.48)),
        rgba(15, 23, 42, 0.72);
    box-shadow:
        inset 0 0 0 1px rgba(165, 180, 252, 0.06),
        0 10px 24px rgba(15, 23, 42, 0.28);
}

.curriculum-detail__topic-assignment-options {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
    padding-bottom: 10px;
    border-bottom: 1px solid rgba(129, 140, 248, 0.16);
}

.curriculum-detail__topic-assignment-options :deep(.v-btn) {
    color: #cbd5e1 !important;
}

.curriculum-detail__topic-assignment-options :deep(.v-btn--variant-tonal) {
    background: rgba(148, 163, 184, 0.14) !important;
    border: 1px solid rgba(148, 163, 184, 0.16) !important;
}

.curriculum-detail__topic-assignment-options :deep(.v-btn--variant-flat) {
    color: #eff6ff !important;
    background: linear-gradient(135deg, rgba(79, 70, 229, 0.92), rgba(99, 102, 241, 0.82)) !important;
    border: 1px solid rgba(199, 210, 254, 0.42) !important;
    box-shadow:
        inset 0 1px 0 rgba(255, 255, 255, 0.18),
        0 0 0 1px rgba(99, 102, 241, 0.26),
        0 8px 18px rgba(79, 70, 229, 0.28);
}

.curriculum-detail__topic-assignment-options :deep(.v-btn--variant-text) {
    color: #e2e8f0 !important;
}

.curriculum-detail__topic-assignment-months,
.curriculum-detail__topic-assignment-weeks {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-top: 12px;
}

.curriculum-detail__topic-assignment-weeks {
    flex-direction: column;
    align-items: flex-start;
}

.curriculum-detail__assignment-month-row {
    display: flex;
    align-items: center;
    gap: 8px;
    max-width: 100%;
    flex-wrap: wrap;
}

.curriculum-detail__assignment-month-row--selected {
    flex: 1 0 100%;
}

.curriculum-detail__assignment-month-week-options {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}

.curriculum-detail__assignment-month-week-chip {
    cursor: pointer;
}

.curriculum-detail__assignment-week-list {
    display: flex;
    flex-direction: column;
    gap: 8px;
    width: 100%;
}

.curriculum-detail__assignment-week-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    width: 100%;
    flex-wrap: wrap;
}

.curriculum-detail__assignment-week-controls {
    display: flex;
    align-items: center;
    gap: 4px;
    flex-shrink: 0;
}

.curriculum-detail__assignment-week-controls :deep(.v-btn) {
    color: #cbd5e1 !important;
}

.curriculum-detail__topic-assignment-hint {
    font-size: 0.8rem;
    color: #dbeafe;
    font-weight: 600;
    letter-spacing: 0.01em;
    padding: 6px 10px;
    border-radius: 10px;
    background: rgba(59, 130, 246, 0.12);
    border: 1px solid rgba(96, 165, 250, 0.18);
}

.curriculum-detail__assignment-chip {
    cursor: pointer;
}

.curriculum-detail__topic-empty {
    font-size: 0.84rem;
    color: #475569;
}

.curriculum-detail__content-add-btn,
.curriculum-detail__topic-save-btn {
    color: #eff6ff !important;
    font-weight: 700;
    box-shadow: 0 10px 24px rgba(79, 70, 229, 0.26);
}

.curriculum-detail__side-card--content :deep(.v-field) {
    background: rgba(248, 250, 252, 0.97);
    border-radius: 12px;
}

.curriculum-detail__side-card--content :deep(.v-field__overlay) {
    background: transparent;
}

.curriculum-detail__side-card--content :deep(.v-field__outline) {
    --v-field-border-opacity: 1;
    color: rgba(148, 163, 184, 0.38);
}

.curriculum-detail__side-card--content :deep(.v-label),
.curriculum-detail__side-card--content :deep(.v-field-label) {
    color: #475569 !important;
    opacity: 1;
}

.curriculum-detail__side-card--content :deep(input),
.curriculum-detail__side-card--content :deep(textarea),
.curriculum-detail__side-card--content :deep(.v-field__input),
.curriculum-detail__side-card--content :deep(.v-select__selection-text),
.curriculum-detail__side-card--content :deep(.v-autocomplete__selection) {
    color: #0f172a !important;
}

.curriculum-detail__side-card--content :deep(.v-field__append-inner .v-icon),
.curriculum-detail__side-card--content :deep(.v-field__clearable .v-icon),
.curriculum-detail__side-card--content :deep(.v-select__menu-icon) {
    color: #475569 !important;
}

.curriculum-detail__side-card--content :deep(.v-chip.v-chip--size-small),
.curriculum-detail__side-card--content :deep(.v-chip.v-chip--size-x-small) {
    color: #e2e8f0;
}

/* ---------- Responsive ---------- */
.curriculum-attachments__list {
    padding: 0;
    list-style: none;
    display: flex;
    flex-direction: column;
    gap: 4px;
}

.curriculum-attachments__item {
    display: flex;
    align-items: center;
    padding: 6px 8px;
    border-radius: 8px;
    background:
        radial-gradient(circle at top right, rgba(99, 102, 241, 0.1), transparent 60%),
        linear-gradient(180deg, rgba(238, 242, 255, 0.95), rgba(224, 231, 255, 0.85));
    border: 1px solid rgba(99, 102, 241, 0.18);
}

.curriculum-attachments__item-copy {
    min-width: 0;
    flex: 1;
    display: flex;
    flex-direction: column;
    gap: 2px;
}

.curriculum-attachments__item-name {
    font-size: 0.82rem;
    color: #0f172a;
    font-weight: 500;
    overflow-wrap: anywhere;
}

.curriculum-attachments__item-subtitle {
    font-size: 0.72rem;
    color: #475569;
    overflow-wrap: anywhere;
}

.curriculum-detail__panel-title { font: inherit; }
.curriculum-detail__side-card-header { gap: 8px; }
.curriculum-attachments__empty { color: #64748b; }


.curriculum-attachments__material-item {
    background: rgba(15, 23, 42, 0.5);
    border: 1px solid rgba(99, 102, 241, 0.15);
    cursor: pointer;
}

.curriculum-attachments__material-item:hover {
    background: rgba(99, 102, 241, 0.12);
}

.curriculum-attachments__attachment-item.v-list-item--active {
    background: rgba(99, 102, 241, 0.18);
    border-color: rgba(129, 140, 248, 0.34);
}

@media (max-width: 900px) {
    .curriculum-detail__title-row {
        flex-direction: column;
    }

    .curriculum-detail__meta {
        justify-content: flex-start;
    }

    .curriculum-detail__body {
        grid-template-columns: 1fr !important;
        gap: 16px;
        width: auto;
    }

    .curriculum-detail__card-splitter {
        display: none;
    }

    .curriculum-detail__calendar,
    .curriculum-detail__calendar--compact {
        width: 100%;
    }

    .curriculum-detail__side-card--documents {
        min-width: 0;
    }

    .curriculum-detail__side-card {
        position: static;
    }

    .curriculum-detail__side-card--content {
        width: 100%;
    }
}

@media (max-width: 700px) {
    .curriculum-detail__fullscreen-preview-header {
        align-items: stretch;
        flex-direction: column;
    }

    .curriculum-detail__fullscreen-preview-header > div:first-child {
        min-width: 0;
    }

    .curriculum-detail__fullscreen-preview-title,
    .curriculum-detail__fullscreen-preview-subtitle {
        overflow-wrap: anywhere;
        white-space: normal;
    }

    .curriculum-detail__fullscreen-preview-actions {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        width: 100%;
    }

    .curriculum-detail__fullscreen-preview-actions :deep(.v-btn) {
        margin-inline: 0 !important;
        min-height: 44px;
        min-width: 0;
        width: 100%;
    }

    .curriculum-detail__fullscreen-preview-close-btn {
        min-width: 0;
    }

    .curriculum-detail__fullscreen-preview-body {
        min-height: 0;
    }

    .curriculum-detail__fullscreen-preview-iframe,
    .curriculum-detail__fullscreen-preview-image,
    .curriculum-detail__fullscreen-preview-empty {
        height: 100%;
    }

    .curriculum-detail__material-preview-list-item {
        align-items: stretch;
        flex-direction: column;
    }

    .curriculum-detail__material-preview-list-actions {
        justify-content: flex-end;
        width: 100%;
    }

    .curriculum-detail__material-preview-list-actions :deep(.v-btn) {
        min-height: 44px;
        min-width: 44px;
    }

    .curriculum-detail__header {
        padding: 14px;
    }

    .curriculum-detail__header-actions,
    .curriculum-detail__title-row {
        align-items: stretch;
    }

    .curriculum-detail__header-actions {
        flex-direction: column;
    }

    .curriculum-detail__header-actions :deep(.v-btn) {
        min-height: 44px;
        width: 100%;
    }

    .curriculum-detail__summary {
        align-self: flex-start;
    }

    .curriculum-detail__day {
        width: 30px;
        height: 34px;
    }

    .curriculum-detail__week-range {
        display: none;
    }

    .curriculum-detail__month-header {
        padding: 10px 14px 6px;
    }

    .curriculum-detail__week-actions {
        margin-left: auto;
    }

    .curriculum-detail__content-toolbar,
    .curriculum-detail__topic-assignment-options,
    .curriculum-detail__material-dialog-toolbar {
        flex-direction: column;
    }

    .curriculum-detail__content-actions {
        width: 100%;
    }

    .curriculum-detail__content-add-btn {
        flex: 1 1 auto;
    }

    .curriculum-detail__material-filter-grid {
        grid-template-columns: 1fr;
    }

    .curriculum-detail__material-selection-layout {
        grid-template-columns: 1fr;
    }

    .curriculum-detail__material-browser-reset {
        margin-left: 0;
        align-self: flex-start;
    }
}
.curriculum-detail--v4 {
    color: var(--v4-ink);
}

.curriculum-detail--v4 .curriculum-detail__header {
    grid-column: 1 / -1;
    margin: 0;
    padding: 12px 16px;
    border: 1px solid var(--v4-line);
    border-radius: 12px;
    background: var(--v4-card);
    box-shadow: none;
}

.curriculum-detail--v4 .curriculum-detail__header-actions {
    justify-content: space-between;
    margin-bottom: 8px;
}

.curriculum-detail--v4 .curriculum-detail__back-btn {
    padding-inline: 0 8px;
    color: var(--v4-teaching-ink) !important;
    font-weight: 600;
}

.curriculum-detail--v4 .curriculum-detail__back-btn,
.curriculum-detail--v4 .curriculum-detail__back-btn:hover:not(.v-btn--disabled) {
    box-shadow: none;
    transform: none;
}

.curriculum-detail--v4 .curriculum-detail__file-actions :deep(.v-btn) {
    min-height: 34px;
    border-radius: 8px !important;
    letter-spacing: normal;
}

:global(.curriculum-detail__notes-dialog) {
    flex: none;
    inline-size: min(640px, calc(100% - 48px));
    min-inline-size: min(340px, calc(100% - 48px));
    block-size: 360px;
    min-block-size: min(290px, calc(100% - 48px));
    overflow: hidden;
    resize: both;
}

.curriculum-detail__notes-body,
.curriculum-detail__notes-form {
    display: flex;
    flex: 1 1 auto;
    flex-direction: column;
    min-inline-size: 0;
    min-block-size: 0;
}

.curriculum-detail__notes-form {
    gap: 8px;
}

.curriculum-detail__notes,
.curriculum-detail__notes :deep(.v-input__control),
.curriculum-detail__notes :deep(.v-field),
.curriculum-detail__notes :deep(.v-field__field),
.curriculum-detail__notes :deep(textarea) {
    min-block-size: 0;
}

.curriculum-detail__notes-preview {
    max-height: 40vh;
    overflow: auto;
    overflow-wrap: anywhere;
    white-space: pre-wrap;
}

.curriculum-detail--v4 .curriculum-detail__title {
    color: var(--v4-ink);
    font-weight: 700;
    letter-spacing: -.025em;
    overflow-wrap: anywhere;
}

.curriculum-detail--v4 .curriculum-detail__title-row { align-items: baseline; }
.curriculum-detail--v4 .curriculum-detail__summary {
    padding: 0;
    border: 0;
    border-radius: 0;
    background: transparent;
    color: var(--v4-muted);
    font-weight: 500;
}

.curriculum-detail--v4 .curriculum-detail__side-card {
    background: transparent;
}

.curriculum-detail--v4 .curriculum-detail__side-card .curriculum-detail__side-card-inner {
    min-height: 0;
    border-color: var(--v4-line);
    background: var(--v4-card);
    color: var(--v4-ink);
    box-shadow: 0 4px 12px #20362809;
    backdrop-filter: none;
}

.curriculum-detail--v4 .curriculum-detail__side-card .curriculum-detail__side-card-header {
    padding: 14px 16px;
    border-bottom: 0;
    background: var(--tile-tint);
    color: var(--tile-ink);
    font-size: 1.15rem;
}

.curriculum-detail--v4 .curriculum-detail__side-card .curriculum-detail__side-card-body {
    padding: 12px 16px;
    color: var(--v4-ink);
}

.curriculum-detail--v4 .curriculum-detail__side-card--content .curriculum-detail__side-card-inner {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
}
.curriculum-detail--v4 .curriculum-detail__side-card--content .curriculum-detail__side-card-body { display: contents; }
.curriculum-detail--v4 .curriculum-detail__side-card--content .curriculum-detail__side-card-header {
    padding: 10px 16px;
    border-radius: 13px 0 0;
}
.curriculum-detail--v4 .curriculum-detail__content-toolbar {
    align-items: center;
    justify-content: flex-end;
    padding: 7px 12px;
    border-radius: 0 13px 0 0;
    background: var(--v4-teaching-tint);
}
.curriculum-detail--v4 .curriculum-detail__preview {
    grid-column: 1 / -1;
    margin: 0;
    padding: 12px 16px;
    border: 0;
    background: transparent;
}
.curriculum-detail--v4 .curriculum-detail__preview--topics { container: curriculum-topics / inline-size; }
.curriculum-detail--v4 .curriculum-detail__topic-list { max-inline-size: 80rem; }
.curriculum-detail--v4 .curriculum-detail__topic-item {
    border-color: var(--v4-line);
    border-radius: 10px;
    background: var(--v4-canvas);
}
.curriculum-detail--v4 .curriculum-detail__topic-open {
    border: 0;
    background: transparent;
}
.curriculum-detail--v4 :is(.curriculum-detail__topic-drag-handle, .curriculum-detail__unit-drag-handle) {
    display: grid;
    place-items: center;
    width: 34px;
    height: 38px;
    border-radius: 7px;
    background:
        linear-gradient(150deg, rgba(255, 255, 255, 0.6), transparent 58%),
        linear-gradient(120deg, #e8f4ef, #e5eef7 48%, #f0e9f4);
    box-shadow:
        inset 0 1px 0 #ffffffa6,
        inset 0 0 0 1px #526c941a;
}
.curriculum-detail--v4 :is(.curriculum-detail__topic-drag-handle, .curriculum-detail__unit-drag-handle)::before {
    width: 24px;
    height: 24px;
    background: url('data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAABgAAAAYCAYAAADgdz34AAAAP0lEQVR42mNwjE5noCVmoKcFeUD8H4rzsCgmSx5ZwX80jG4AWfJ0tYDmQTT0U9FoPhjNB6P5YDQfjOaDkZsPAAYMweterZbYAAAAAElFTkSuQmCC') center / 100% no-repeat;
    image-rendering: pixelated;
    content: "";
    pointer-events: none;
}
.curriculum-detail--v4 :is(.curriculum-detail__topic-drag-handle, .curriculum-detail__unit-drag-handle)[draggable='true']:hover {
    box-shadow:
        inset 0 1px 0 #ffffffd9,
        inset 0 0 0 1px #526c9440;
}
.curriculum-detail--v4 .curriculum-detail__unit-section-header {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 4px 12px;
    margin-bottom: 8px;
}
.curriculum-detail--v4 .curriculum-detail__unit-list {
    grid-template-columns: repeat(auto-fill, minmax(min(100%, 18rem), 1fr));
    max-inline-size: 64rem;
    align-items: start;
    margin-top: 0;
}
.curriculum-detail--v4 .curriculum-detail__unit-item { min-height: 92px; }
.curriculum-detail--v4 .curriculum-detail__unit-heading { align-items: center; gap: 8px; }
.curriculum-detail--v4 .curriculum-detail__unit-item > .curriculum-detail__topic-row { padding: 12px; }
.curriculum-detail--v4 .curriculum-detail__unit-item--exam > .curriculum-detail__topic-row {
    background: rgba(254, 226, 226, 0.3);
    box-shadow: inset 2px 0 #dc2626;
}
.curriculum-detail--v4 .curriculum-detail__unit-item--exam.curriculum-detail__unit-item--selected > .curriculum-detail__topic-row {
    background: var(--v4-teaching-tint);
}
.curriculum-detail--v4 .curriculum-detail__unit-exam-chip {
    border-radius: 999px !important;
    background: #fee2e2 !important;
    color: #991b1b !important;
}
.curriculum-detail--v4 .curriculum-detail__topic-open:hover:not(:disabled),
.curriculum-detail--v4 .curriculum-detail__unit-item--selected:not(.curriculum-detail__unit-item--exam) {
    background: var(--v4-teaching-tint);
}
.curriculum-detail--v4 .curriculum-detail__topic-title,
.curriculum-detail--v4 .curriculum-detail__unit-item:not(.curriculum-detail__unit-item--exam) .curriculum-detail__unit-title,
.curriculum-detail--v4 :is(.curriculum-detail__selected-unit-title, .curriculum-detail__unit-file-name, .curriculum-attachments__item-name) {
    color: var(--v4-ink);
}
.curriculum-detail--v4 .curriculum-detail__topic-unit-count { background: var(--v4-card); color: var(--v4-muted); }
.curriculum-detail--v4 .curriculum-detail__unit-item:not(.curriculum-detail__unit-item--exam):hover { background: var(--v4-hover); }
.curriculum-detail--v4 .curriculum-detail__card-splitter-line { background: var(--v4-line); }
.curriculum-detail--v4 .curriculum-detail__card-splitter-handle {
    border-color: var(--v4-line);
    background: var(--v4-card);
    color: var(--v4-teaching-ink);
    box-shadow: none;
}

.curriculum-detail--v4 .curriculum-detail__desc { color: var(--v4-muted); }

@container curriculum-topics (min-width: 56rem) {
    .curriculum-detail--v4 .curriculum-detail__topic-list {
        max-inline-size: calc((min(100%, 80rem) - 12px) / 2);
    }
}

@media (min-width: 901px) {
    .curriculum-detail--v4 .curriculum-detail__body { grid-template-rows: auto 1fr; }
    .curriculum-detail--v4 .curriculum-detail__side-card--content { grid-column: 1; grid-row: 2; }
    .curriculum-detail--v4 .curriculum-detail__card-splitter { grid-column: 2; grid-row: 2; }
    .curriculum-detail--v4 .curriculum-detail__side-card--documents { grid-column: 3; grid-row: 2; }
}

@media (max-width: 520px) {
    .curriculum-detail--v4 .curriculum-detail__title-row { gap: 6px; }
    .curriculum-detail--v4 .curriculum-detail__side-card .curriculum-detail__side-card-body { padding-inline: 12px; }
    .curriculum-detail--v4 .curriculum-detail__topic-row { gap: 4px; }
    .curriculum-detail--v4 .curriculum-detail__content-toolbar { padding-inline: 6px; }
    .curriculum-detail--v4 .curriculum-detail__content-actions { gap: 3px; }
    .curriculum-detail--v4 .curriculum-detail__file-actions :deep(.v-btn) { width: auto; }
}

.curriculum-detail-modal--v4 :deep(.v-card-title) {
    padding: 14px 20px;
    background: rgba(var(--v-theme-primary), 0.08);
    font-weight: 700;
}

.curriculum-detail-modal--v4 :deep(.v-card-actions) {
    border-top: 1px solid rgba(var(--v-theme-on-surface), 0.12);
}
</style>
