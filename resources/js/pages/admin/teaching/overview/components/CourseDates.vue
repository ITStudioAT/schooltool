<template>
    <v-card v-if="selected_course" class="w-100"
        :class="{ 'course-dates-v4': v4Layout }"
        color="transparent" flat rounded="0" :disabled="isGridDisabled">
        <v-card
            v-if="semesterCount === 2 && !v4Layout"
            class="mt-3 mb-3"
            color="primary"
            data-testid="course-dates-semester-selection"
            variant="tonal">
            <v-card-text class="d-flex align-center flex-wrap ga-3 px-3 py-2">
                <span class="text-caption text-medium-emphasis font-weight-medium">Zeitraum:</span>
                <v-btn-toggle v-model="activeSemester" mandatory density="compact" color="primary" variant="tonal">
                    <v-btn :value="1" size="small">1. Sem</v-btn>
                    <v-btn :value="2" size="small">2. Sem</v-btn>
                    <v-btn :value="3" size="small">Sem 1+2</v-btn>
                </v-btn-toggle>
            </v-card-text>
        </v-card>
        <v-card v-if="compactStudentView" tile flat color="transparent" class="w-100" :disabled="action != '' || isSavingContent">
            <v-card-text class="text-body-1 d-flex flex-column ga-2">
                <div class="d-flex flex-wrap align-center ga-2 mt-2 w-100">
                    <div v-if="compactStudentView" class="ml-auto d-flex">
                        <v-btn-toggle
                            v-model="dateRangeSelection"
                            multiple
                            mandatory
                            density="compact"
                            color="primary">
                            <v-btn value="before" size="small">Vorher</v-btn>
                            <v-btn value="today" size="small">Heute</v-btn>
                            <v-btn value="after" size="small">Später</v-btn>
                        </v-btn-toggle>
                    </div>
                </div>
            </v-card-text>
        </v-card>

        <header v-if="v4Layout && action !== 'new_course_dates'" class="date-workspace-bar">
            <h2>Unterrichtstermine</h2>
            <div class="date-workspace-controls">
                <v-btn-toggle
                    v-if="semesterCount === 2"
                    :model-value="activeSemester"
                    data-testid="course-dates-workspace-semester"
                    aria-label="Semester"
                    class="date-workspace-semesters"
                    mandatory
                    density="compact"
                    color="primary"
                    variant="text"
                    :disabled="isEditingContent || isBusyDateUi"
                    @update:model-value="selectWorkspaceSemester">
                    <v-btn :value="1" size="small" class="text-none">1. Semester</v-btn>
                    <v-btn :value="2" size="small" class="text-none">2. Semester</v-btn>
                    <v-btn :value="3" size="small" class="text-none">Beide</v-btn>
                </v-btn-toggle>
                <div class="date-workspace-commands">
                    <v-btn
                        prepend-icon="mdi-plus"
                        color="primary"
                        variant="flat"
                        class="text-none"
                        :disabled="action !== '' || isBusyDateUi"
                        @click="newDates">
                        Termin hinzufügen
                    </v-btn>
                    <v-menu v-if="totalCourseDatesCount" location="bottom end">
                        <template #activator="{ props }">
                            <v-btn
                                v-bind="props"
                                icon="mdi-dots-horizontal"
                                variant="outlined"
                                density="comfortable"
                                aria-label="Weitere Terminaktionen"
                                :disabled="action !== '' || isBusyDateUi" />
                        </template>
                        <v-list density="compact">
                            <v-list-item
                                prepend-icon="mdi-calendar-remove-outline"
                                title="Alle Termine löschen"
                                base-color="error"
                                @click="deleteAllDatesDialogOpen = true" />
                        </v-list>
                    </v-menu>
                </div>
            </div>
        </header>

        <!-- Termine und Curriculum (Anzeige) -->
        <div
            v-if="selected_course && action != 'new_course_dates'"
            class="course-dates-panels"
            :style="!curriculaEnabled ? { gridTemplateColumns: 'minmax(0, 1fr)' } : undefined"
            :class="[
                v4Layout || semesterCount === 2 ? 'mt-0' : 'mt-4',
                {
                    'course-dates-panels--connector-visible': !v4Layout && selected_courseDate && selectedCurriculumItem && !isSelectedCurriculumItemLinked,
                },
            ]">
        <v-card variant="outlined" class="course-dates-panel">
            <v-card-title v-if="!v4Layout" class="text-subtitle-1 d-flex align-center ga-2 flex-wrap">
                <v-icon size="18">mdi-calendar-check</v-icon>
                Termine
                <v-chip v-if="displayedCourseDates?.length" size="x-small" color="primary" variant="tonal">
                    {{ displayedCourseDatesCount }}
                </v-chip>
                <v-chip
                    v-if="selectedCourseCurriculumTitle"
                    size="small"
                    color="primary"
                    variant="tonal"
                    class="course-date-curriculum-chip"
                    prepend-icon="mdi-book-open-variant"
                    title="Zugewiesenes Curriculum">
                    {{ selectedCourseCurriculumTitle }}
                </v-chip>
                <v-spacer />
                <v-btn
                    v-if="totalCourseDatesCount"
                    icon="mdi-calendar-remove"
                    size="small"
                    color="error"
                    variant="tonal"
                    title="Alle Termine löschen"
                    :disabled="isBusyDateUi || action !== ''"
                    @click="deleteAllDatesDialogOpen = true" />
                <v-btn
                    icon="mdi-plus"
                    size="small"
                    variant="tonal"
                    title="Termin hinzufügen"
                    :disabled="isEditingContent || isSavingContent || action === 'new_course_dates'"
                    @click="newDates" />
            </v-card-title>
            <v-divider v-if="!v4Layout" />
            <v-card-text class="pa-0">
                <template v-if="!v4Layout">
                <v-list density="compact" class="course-dates-grid">
                    <template v-for="(courseDate, cdIdx) in dateDetailRows" :key="courseDate.id">
                    <v-list-item
                        :ref="highlightedDateId === courseDate.id ? 'highlightedDateItem' : undefined"
                        :disabled="(isEditingContent && editing_content_id !== courseDate.id) || isSavingContent"
                        :class="v4Layout ? 'date-workspace-detail' : courseDateRowClass(courseDate)"
                        :data-marking="v4Layout ? courseDateRowMarkingColor(courseDate) : undefined"
                        :style="v4Layout ? undefined : courseDateHighlightStyle(courseDate, cdIdx)">
                        <div class="d-flex flex-column ga-2 w-100 h-100" :class="{ 'cursor-pointer': !v4Layout }" @click="!v4Layout && selectCourseDate(courseDate)">
                            <div class="course-date-header d-flex align-start ga-2 w-100">
                                <div class="course-date-left d-flex flex-column">
                                    <div class="course-date-summary ga-2" :class="{ 'd-flex align-center flex-wrap': !v4Layout }">
                                        <div class="course-date-when">
                                            <h3 v-if="v4Layout" class="date-workspace-date-title" data-testid="course-dates-focused-date">
                                                {{ formatWorkspaceDate(courseDate.date) }}
                                            </h3>
                                            <div v-else class="course-date-title">
                                                {{ getWeekday(courseDate.date) }}, {{ formatDate(courseDate.date) }}
                                            </div>
                                            <div v-if="courseDate.hours?.length" class="course-date-hours">
                                                <v-chip v-for="h in courseDate.hours" :key="h" size="x-small" variant="tonal">{{ h }}. Std</v-chip>
                                            </div>
                                            <span v-if="v4Layout && workspaceDateOutsideSemester" class="date-workspace-outside">
                                                Außerhalb des gewählten Semesters
                                            </span>
                                        </div>
                                        <div class="course-date-details">
                                            <div class="course-date-badges">
                                                <v-chip
                                                    v-if="highlightedDateId === courseDate.id"
                                                    size="x-small"
                                                    :color="isDateToday(courseDate) ? 'success' : 'primary'"
                                                    variant="flat"
                                                    class="course-date-icon font-weight-bold px-2">
                                                    {{ isDateToday(courseDate) ? 'Heute' : 'Nächster' }}
                                                </v-chip>
                                                <v-chip
                                                    v-if="hasStatus(courseDate, 'free') && (v4Layout || courseDate.free_reason)"
                                                    size="x-small"
                                                    color="success"
                                                    variant="outlined"
                                                    class="course-date-free-reason">
                                                    {{ courseDate.free_reason || 'Freier Tag' }}
                                                </v-chip>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="course-date-actions d-flex align-center ga-1 flex-shrink-0" @click.stop>
                                    <v-chip
                                        v-if="hasStatus(courseDate, 'free') && !v4Layout"
                                        size="x-small"
                                        color="success"
                                        variant="flat"
                                        title="Systemverwaltet (Ferien/Freier Tag)">
                                        E
                                    </v-chip>
                                    <v-btn
                                        v-else-if="!hasStatus(courseDate, 'free')"
                                        :size="v4Layout ? 'small' : 'x-small'"
                                        :prepend-icon="v4Layout ? 'mdi-calendar-remove-outline' : undefined"
                                        class="text-none"
                                        :color="hasStatus(courseDate, 'entfaellt') ? 'success' : 'default'"
                                        :variant="hasStatus(courseDate, 'entfaellt') ? 'flat' : 'outlined'"
                                        :disabled="isBusyDateUi || (v4Layout && isEditingContent)"
                                        :loading="isDateMutationPending('toggle-status', courseDate.id)"
                                        title="Entfällt (kursspezifisch)"
                                        aria-label="Entfällt (kursspezifisch)"
                                        :aria-pressed="hasStatus(courseDate, 'entfaellt')"
                                        @click="toggleStatus(courseDate, 'entfaellt')">
                                        {{ v4Layout ? 'Entfällt' : 'E' }}
                                    </v-btn>
                                    <v-btn
                                        :size="v4Layout ? 'small' : 'x-small'"
                                        :prepend-icon="v4Layout ? 'mdi-clipboard-check-outline' : undefined"
                                        class="text-none"
                                        :color="hasStatus(courseDate, 'pruefung') ? 'warning' : 'default'"
                                        :variant="hasStatus(courseDate, 'pruefung') ? 'flat' : 'outlined'"
                                        :disabled="isBusyDateUi || (v4Layout && isEditingContent)"
                                        :loading="isDateMutationPending('toggle-status', courseDate.id)"
                                        title="Prüfung markieren"
                                        aria-label="Prüfung markieren"
                                        :aria-pressed="hasStatus(courseDate, 'pruefung')"
                                        @click="toggleStatus(courseDate, 'pruefung')">
                                        {{ v4Layout ? 'Prüfung' : 'P' }}
                                    </v-btn>
                                    <v-btn
                                        v-if="!v4Layout"
                                        icon="mdi-pencil"
                                        size="x-small"
                                        color="primary"
                                        variant="tonal"
                                        title="Stoff bearbeiten"
                                        aria-label="Stoff bearbeiten"
                                        :disabled="isEditingContent || isSavingContent"
                                        @click="startEditContent(courseDate)" />
                                    <v-btn
                                        v-if="delete_date_id !== courseDate.id"
                                        icon="mdi-delete"
                                        :size="v4Layout ? 'small' : 'x-small'"
                                        color="warning"
                                        variant="tonal"
                                        title="Termin löschen"
                                        aria-label="Termin löschen"
                                        :disabled="isEditingContent || isBusyDateUi"
                                        @click="delete_date_id = courseDate.id" />
                                    <v-btn
                                        v-if="delete_date_id === courseDate.id"
                                        icon="mdi-delete-off"
                                        size="x-small"
                                        color="success"
                                        variant="tonal"
                                        title="Löschen abbrechen"
                                        aria-label="Löschen abbrechen"
                                        :disabled="isEditingContent || isSavingContent"
                                        @click="delete_date_id = null" />
                                    <v-btn
                                        v-if="delete_date_id === courseDate.id"
                                        icon="mdi-delete"
                                        size="x-small"
                                        color="error"
                                        variant="tonal"
                                        title="Termin endgültig löschen"
                                        aria-label="Termin endgültig löschen"
                                        :disabled="isBusyDateUi"
                                        :loading="isDateMutationPending('delete-date', courseDate.id)"
                                        @click="deleteDate(courseDate)" />
                                    </div>
                                </div>
                            <div v-if="v4Layout || courseDateHasContent(courseDate)" class="course-date-detail">
                                <div class="course-date-detail__heading">
                                    <span class="course-date-detail__label">
                                        <v-icon icon="mdi-text-box-outline" size="16" />
                                        {{ v4Layout ? 'Unterrichtsstoff' : 'Stoff' }}
                                    </span>
                                    <v-btn
                                        v-if="v4Layout && !isEditingContent"
                                        prepend-icon="mdi-pencil-outline"
                                        variant="text"
                                        color="primary"
                                        size="small"
                                        class="text-none"
                                        :disabled="isBusyDateUi"
                                        @click.stop="startEditContent(courseDate)">
                                        {{ courseDateHasContent(courseDate) ? 'Bearbeiten' : 'Stoff eintragen' }}
                                    </v-btn>
                                </div>
                                <span
                                    v-if="!v4Layout || editing_content_id !== courseDate.id"
                                    class="course-date-inline-content text-body-2 text-medium-emphasis">
                                    {{ courseDateHasContent(courseDate) ? courseDateInlineContent(courseDate) : 'Noch kein Stoff eingetragen.' }}
                                </span>
                            </div>
                            <div v-if="editing_content_id === courseDate.id" :class="v4Layout ? 'date-workspace-editor' : 'pl-6 pr-2 pb-2'" @click.stop>
                                <div class="d-flex flex-column ga-2">
                                    <ItsRichTextEditor
                                        v-model="content_drafts[courseDate.id]"
                                        :disabled="isSavingContent"
                                        :ref="`contentField-${courseDate.id}`" />
                                    <div class="d-flex align-center ga-2">
                                        <v-btn
                                            :size="v4Layout ? 'small' : 'x-small'"
                                            :color="v4Layout ? 'primary' : 'warning'"
                                            :variant="v4Layout ? 'text' : 'flat'"
                                            :icon="v4Layout ? undefined : 'mdi-close'"
                                            aria-label="Abbrechen"
                                            class="text-none"
                                            :disabled="isSavingContent"
                                            @click="cancelEditContent(courseDate)">{{ v4Layout ? 'Abbrechen' : '' }}</v-btn>
                                        <v-btn
                                            :size="v4Layout ? 'small' : 'x-small'"
                                            color="success"
                                            variant="flat"
                                            @click="saveContent(courseDate)"
                                            :icon="v4Layout ? undefined : 'mdi-content-save'"
                                            aria-label="Speichern"
                                            class="text-none"
                                            :disabled="isSavingContent"
                                            :loading="saving_content_id === courseDate.id">{{ v4Layout ? 'Speichern' : '' }}</v-btn>
                                    </div>
                                </div>
                            </div>
                            <div v-if="courseWorksForDate(courseDate).length" class="course-date-detail">
                                <span class="course-date-detail__label">
                                    <v-icon icon="mdi-clipboard-text-outline" size="16" />
                                    Arbeiten
                                </span>
                                <div class="d-flex flex-wrap ga-1">
                                    <v-chip
                                        v-for="work in courseWorksForDate(courseDate)"
                                        :key="work.key"
                                        tag="button"
                                        type="button"
                                        size="small"
                                        variant="tonal"
                                        :color="work.isGroupWork ? 'success' : 'primary'"
                                        class="course-date-work-chip cursor-pointer"
                                        :title="work.title"
                                        :disabled="v4Layout && (isEditingContent || isBusyDateUi)"
                                        @click.stop="openCourseWork(work)">
                                        <v-icon start size="16" icon="mdi-brain" :color="scheduledWorkIconColor(courseDate.date)" />
                                        {{ work.label }}
                                    </v-chip>
                                </div>
                            </div>
                            <div v-if="courseGamesForDate(courseDate).length" class="course-date-detail">
                                <span class="course-date-detail__label">
                                    <v-icon icon="mdi-gamepad-variant-outline" size="16" />
                                    Spiele
                                </span>
                                <div class="d-flex flex-wrap ga-1">
                                    <v-chip
                                        v-for="gameTitle in courseGamesForDate(courseDate)"
                                        :key="gameTitle"
                                        size="small"
                                        color="secondary"
                                        variant="tonal">
                                        {{ gameTitle }}
                                    </v-chip>
                                </div>
                            </div>
                            <div v-if="courseDateAdoptedMaterials(courseDate).length" class="course-date-detail">
                                <span class="course-date-detail__label">
                                    <v-icon icon="mdi-book-open-variant" size="16" />
                                    Curriculum
                                </span>
                                <div class="course-date-curriculum-stack">
                                    <div
                                        v-for="group in courseDateAdoptedMaterialGroups(courseDate)"
                                        :key="`${courseDate.id}-adopted-group-${group.key}`"
                                        class="course-date-curriculum-stack__adopted-group">
                                        <div class="course-date-curriculum-stack__adopted-title d-flex align-center">
                                            <v-icon size="14" color="success" class="mr-1">mdi-link-variant</v-icon>
                                            <span class="flex-grow-1">{{ group.title }}</span>
                                            <template v-if="group.duplicateSingleMaterial">
                                                <template v-if="group.materials[0].attachments && group.materials[0].attachments.length">
                                                    <v-icon size="14" class="mr-1 cursor-pointer course-date-material-icon" @click.stop="openAdoptedMaterialOverview(group.materials[0])" title="Materialien anzeigen">mdi-paperclip</v-icon>
                                                    <v-icon
                                                        size="12"
                                                        class="mr-1 cursor-pointer"
                                                        :color="adoptedAttachmentVisibilityColor(group.materials[0])"
                                                        :title="adoptedAttachmentVisibilityTitle(group.materials[0])"
                                                        @click.stop="openAdoptedMaterialOverview(group.materials[0])">
                                                        {{ adoptedAttachmentVisibilityIcon(group.materials[0]) }}
                                                    </v-icon>
                                                </template>
                                                <v-chip v-if="group.materials[0].type" size="x-small" variant="tonal" color="primary" class="ml-1">{{ group.materials[0].type }}</v-chip>
                                                <v-btn
                                                    icon="mdi-link-off"
                                                    size="22"
                                                    variant="elevated"
                                                    color="error"
                                                    elevation="2"
                                                    class="course-date-adopt-btn ml-1"
                                                    title="Curriculum-Verknüpfung lösen"
                                                    :disabled="isEditingContent || isSavingContent || adoptSaving || deletingAdoptedId === group.materials[0].id"
                                                    :loading="deletingAdoptedId === group.materials[0].id"
                                                    @click.stop="deleteAdoptedMaterialGroup(group.materials[0])" />
                                            </template>
                                        </div>
                                        <div
                                            v-for="material in group.materials"
                                            v-show="!group.duplicateSingleMaterial"
                                            :key="`${courseDate.id}-adopted-material-${material.id}`"
                                            class="course-date-curriculum-stack__adopted-material">
                                            <div class="d-flex align-center">
                                                <template v-if="material.attachments && material.attachments.length">
                                                    <v-icon size="14" class="mr-1 cursor-pointer course-date-material-icon" @click.stop="openAdoptedMaterialOverview(material)" title="Materialien anzeigen">mdi-paperclip</v-icon>
                                                    <v-icon
                                                        size="12"
                                                        class="mr-1 cursor-pointer"
                                                        :color="adoptedAttachmentVisibilityColor(material)"
                                                        :title="adoptedAttachmentVisibilityTitle(material)"
                                                        @click.stop="openAdoptedMaterialOverview(material)">
                                                        {{ adoptedAttachmentVisibilityIcon(material) }}
                                                    </v-icon>
                                                </template>
                                                <span class="flex-grow-1">{{ material.title }}</span>
                                                <v-chip v-if="material.type" size="x-small" variant="tonal" color="primary" class="ml-1">{{ material.type }}</v-chip>
                                                <v-btn
                                                    icon="mdi-link-off"
                                                    size="22"
                                                    variant="elevated"
                                                    color="error"
                                                    elevation="2"
                                                    class="course-date-adopt-btn ml-1"
                                                    title="Curriculum-Verknüpfung lösen"
                                                    :disabled="isEditingContent || isSavingContent || adoptSaving || deletingAdoptedId === material.id"
                                                    :loading="deletingAdoptedId === material.id"
                                                    @click.stop="deleteAdoptedMaterialGroup(material)" />
                                            </div>
                                            <div v-if="material.attachments && material.attachments.length" class="course-date-curriculum-stack__adopted-attachments">
                                                <div
                                                    v-for="attachment in material.attachments"
                                                    :key="`${courseDate.id}-adopted-material-${material.id}-attachment-${attachment.id}`"
                                                    class="course-date-curriculum-stack__adopted-attachment d-flex align-center"
                                                    @click.stop="openAdoptedMaterialOverview(material)">
                                                    <v-icon size="13" class="mr-1">{{ attachmentIcon(attachment) }}</v-icon>
                                                    <span class="flex-grow-1">{{ attachment.name }}</span>
                                                    <span v-if="!v4Layout" class="text-medium-emphasis ml-1">{{ attachment.mime_type || 'Datei' }}</span>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </v-list-item>
                    </template>
                    <v-list-item v-if="!dateDetailRows.length">
                        <v-list-item-title class="text-caption text-medium-emphasis">
                            Keine Termine vorhanden.
                        </v-list-item-title>
                    </v-list-item>
                </v-list>
                </template>

                <div v-else class="assignment-overview" data-testid="course-dates-assignment-overview">
                    <section class="assignment-curriculum-context" aria-label="Kurs-Curriculum" data-testid="assignment-curriculum-context">
                        <div v-if="!curriculaEnabled" class="text-body-2 text-medium-emphasis">
                            Curricula sind für diesen Kurs deaktiviert.
                        </div>
                        <template v-else-if="selectedCourseCurriculumId">
                            <div class="assignment-curriculum-context-info">
                                <v-icon icon="mdi-book-open-variant" size="20" color="primary" aria-hidden="true" />
                                <span class="text-body-2 text-medium-emphasis">Kurs-Curriculum</span>
                                <strong class="assignment-curriculum-title">{{ selectedCourseCurriculumTitle }}</strong>
                                <v-chip v-if="selectedCourseCurriculumUnitCount" size="x-small" color="primary" variant="tonal">
                                    {{ selectedCourseCurriculumUnitCount }} {{ selectedCourseCurriculumUnitCount === 1 ? 'Einheit' : 'Einheiten' }}
                                </v-chip>
                            </div>
                            <div class="d-flex align-center flex-wrap ga-1">
                                <v-btn
                                    variant="text"
                                    size="small"
                                    color="primary"
                                    class="text-none assignment-secondary-btn"
                                    :disabled="curriculumAssignmentLoading || curriculumAssignmentSaving || isBusyDateUi || isEditingContent"
                                    @click="openCurriculumAssignmentDialog">
                                    Wechseln
                                </v-btn>
                                <v-btn
                                    data-testid="remove-course-curriculum"
                                    variant="text"
                                    size="small"
                                    color="error"
                                    class="text-none assignment-secondary-btn"
                                    :disabled="curriculumRemovalSaving || isEditingContent || isBusyDateUi"
                                    @click="openCurriculumRemovalDialog">
                                    Entfernen
                                </v-btn>
                            </div>
                        </template>
                        <template v-else>
                            <span class="text-body-2 text-medium-emphasis">Diesem Kurs ist kein Curriculum zugewiesen.</span>
                            <v-btn
                                color="primary"
                                variant="tonal"
                                prepend-icon="mdi-plus"
                                class="text-none assignment-secondary-btn"
                                :disabled="curriculumAssignmentLoading || curriculumAssignmentSaving || isBusyDateUi || isEditingContent"
                                @click="openCurriculumAssignmentDialog">
                                Curriculum hinzufügen
                            </v-btn>
                        </template>
                    </section>

                    <div class="assignment-filter-bar">
                        <div ref="assignmentFilters" class="assignment-filters d-flex flex-wrap ga-2" role="group" aria-label="Zuordnung filtern" data-testid="course-dates-assignment-filter">
                            <v-btn
                                :variant="assignmentFilter === 'all' ? 'flat' : 'outlined'"
                                :color="assignmentFilter === 'all' ? 'primary' : 'default'"
                                size="small"
                                class="text-none assignment-filter-btn"
                                :aria-pressed="assignmentFilter === 'all' ? 'true' : 'false'"
                                data-testid="assignment-filter-all"
                                @click="assignmentFilter = 'all'">
                                Alle <span class="assignment-filter-count">{{ assignmentFilterCounts.all }}</span>
                            </v-btn>
                            <v-btn
                                :variant="assignmentFilter === 'unassigned' ? 'flat' : 'outlined'"
                                :color="assignmentFilter === 'unassigned' ? 'primary' : 'default'"
                                size="small"
                                class="text-none assignment-filter-btn"
                                :aria-pressed="assignmentFilter === 'unassigned' ? 'true' : 'false'"
                                data-testid="assignment-filter-unassigned"
                                @click="assignmentFilter = 'unassigned'">
                                Ohne Zuordnung <span class="assignment-filter-count">{{ assignmentFilterCounts.unassigned }}</span>
                            </v-btn>
                            <v-btn
                                :variant="assignmentFilter === 'assigned' ? 'flat' : 'outlined'"
                                :color="assignmentFilter === 'assigned' ? 'primary' : 'default'"
                                size="small"
                                class="text-none assignment-filter-btn"
                                :aria-pressed="assignmentFilter === 'assigned' ? 'true' : 'false'"
                                data-testid="assignment-filter-assigned"
                                @click="assignmentFilter = 'assigned'">
                                Mit Zuordnung <span class="assignment-filter-count">{{ assignmentFilterCounts.assigned }}</span>
                            </v-btn>
                        </div>
                        <p class="assignment-filter-note text-caption text-medium-emphasis">
                            Freie und entfallene Termine zählen nicht zu den offenen Zuordnungen.
                        </p>
                    </div>

                    <p v-if="workspacePlanningStatus && !unitPickerOpen" class="assignment-overview-status text-body-2" role="status" aria-live="polite">
                        {{ workspacePlanningStatus }}
                    </p>

                    <div class="assignment-table-wrap">
                        <table class="assignment-table" data-testid="course-dates-assignment-table">
                            <thead>
                                <tr>
                                    <th scope="col" class="assignment-col-date">Termin</th>
                                    <th scope="col" class="assignment-col-units">Curriculum-Zuordnung</th>
                                    <th scope="col" class="assignment-col-actions">Aktion</th>
                                </tr>
                            </thead>
                            <tbody v-for="row in filteredAssignmentOverviewRows" :key="`overview-body-${row.courseDate.id}`">
                                <tr
                                    class="assignment-row"
                                    :class="{ 'assignment-row--highlighted': row.isHighlighted, 'assignment-row--open': assignmentDetailDateId === row.courseDate.id }"
                                    :aria-current="row.isHighlighted ? 'true' : undefined"
                                    :data-date-id="row.courseDate.id"
                                    :data-testid="`assignment-row-${row.courseDate.id}`">
                                    <td class="assignment-cell assignment-cell--date">
                                        <div class="assignment-date-title">{{ getWeekday(row.courseDate.date) }}, {{ formatDate(row.courseDate.date) }}</div>
                                        <div v-if="row.courseDate.hours?.length" class="assignment-date-hours text-caption text-medium-emphasis">
                                            {{ row.courseDate.hours.join(', ') }}. Std
                                        </div>
                                        <div class="assignment-date-badges d-flex flex-wrap ga-1 mt-1">
                                            <v-chip
                                                v-if="highlightedDateId === row.courseDate.id"
                                                size="x-small"
                                                :color="isDateToday(row.courseDate) ? 'success' : 'primary'"
                                                variant="tonal"
                                                class="font-weight-bold">
                                                {{ isDateToday(row.courseDate) ? 'Heute' : 'Nächster' }}
                                            </v-chip>
                                            <v-chip
                                                v-if="row.statusKind === 'free'"
                                                size="x-small"
                                                color="success"
                                                variant="tonal"
                                                class="course-date-free-reason">
                                                {{ row.courseDate.free_reason || 'Freier Tag' }}
                                            </v-chip>
                                            <v-chip
                                                v-if="row.statusKind === 'cancelled'"
                                                size="x-small"
                                                color="warning"
                                                variant="tonal">
                                                Entfällt
                                            </v-chip>
                                            <v-chip
                                                v-if="hasStatus(row.courseDate, 'pruefung')"
                                                size="x-small"
                                                color="warning"
                                                variant="outlined">
                                                Prüfung
                                            </v-chip>
                                            <v-chip v-if="row.isOutsideSemester" size="x-small" color="primary" variant="outlined">
                                                Außerhalb des Zeitraums
                                            </v-chip>
                                        </div>
                                    </td>
                                    <td class="assignment-cell assignment-cell--units">
                                        <ul v-if="row.linkedUnits.length" class="assignment-unit-list">
                                            <li v-for="item in row.linkedUnits" :key="item.key" class="assignment-unit-item">
                                                <v-icon icon="mdi-link-variant" size="15" color="success" class="assignment-unit-icon" aria-hidden="true" />
                                                <span class="assignment-unit-name">{{ item.title }}</span>
                                                <span class="assignment-unit-topic text-caption text-medium-emphasis">{{ item.topicTitle }}</span>
                                            </li>
                                        </ul>
                                        <div v-else class="assignment-unassigned-text" :class="`assignment-unassigned-text--${row.statusKind}`">
                                            <template v-if="row.statusKind === 'free'">
                                                Freier Tag<template v-if="row.courseDate.free_reason"> · {{ row.courseDate.free_reason }}</template>
                                            </template>
                                            <template v-else-if="row.statusKind === 'cancelled'">
                                                Entfällt · kein regulärer Unterricht
                                            </template>
                                            <template v-else>Noch nicht zugeordnet</template>
                                        </div>
                                    </td>
                                    <td class="assignment-cell assignment-cell--actions">
                                        <div class="assignment-row-actions d-flex flex-wrap align-center ga-2">
                                            <v-btn
                                                color="primary"
                                                variant="flat"
                                                size="small"
                                                class="text-none assignment-primary-btn"
                                                min-height="44"
                                                :data-testid="`assign-units-${row.courseDate.id}`"
                                                :disabled="isAssignmentPrimaryDisabled(row.courseDate)"
                                                @click.stop="openUnitPicker(row.courseDate, $event)">
                                                {{ row.primaryActionLabel }}
                                            </v-btn>
                                            <v-btn
                                                variant="outlined"
                                                size="small"
                                                class="text-none assignment-detail-btn"
                                                min-height="44"
                                                :aria-expanded="assignmentDetailDateId === row.courseDate.id ? 'true' : 'false'"
                                                :aria-controls="`assignment-detail-${row.courseDate.id}`"
                                                :data-testid="`assignment-details-${row.courseDate.id}`"
                                                :disabled="isEditingContent && editing_content_id !== row.courseDate.id"
                                                @click.stop="toggleAssignmentDetails(row.courseDate)">
                                                Termindetails
                                            </v-btn>
                                        </div>
                                    </td>
                                </tr>
                                <tr
                                    v-if="assignmentDetailDateId === row.courseDate.id || editing_content_id === row.courseDate.id"
                                    :id="`assignment-detail-${row.courseDate.id}`"
                                    class="assignment-detail-row"
                                    :data-testid="`assignment-detail-${row.courseDate.id}`">
                                    <td colspan="3" class="assignment-detail-cell">
                                        <div class="assignment-detail-top">
                                            <h3 class="text-subtitle-1 font-weight-bold">Termindetails · {{ formatDate(row.courseDate.date) }}</h3>
                                            <v-btn
                                                size="small"
                                                variant="text"
                                                class="text-none assignment-secondary-btn"
                                                :disabled="editing_content_id === row.courseDate.id"
                                                @click.stop="closeAssignmentDetails(row.courseDate)">
                                                Schließen
                                            </v-btn>
                                        </div>

                                        <div class="assignment-detail-actions d-flex flex-wrap ga-2 mb-3">
                                            <v-btn
                                                v-if="row.statusKind !== 'free'"
                                                size="small"
                                                prepend-icon="mdi-calendar-remove-outline"
                                                class="text-none assignment-secondary-btn"
                                                :color="hasStatus(row.courseDate, 'entfaellt') ? 'success' : 'default'"
                                                :variant="hasStatus(row.courseDate, 'entfaellt') ? 'flat' : 'outlined'"
                                                :disabled="isBusyDateUi || isEditingContent"
                                                :loading="isDateMutationPending('toggle-status', row.courseDate.id)"
                                                aria-label="Entfällt (kursspezifisch)"
                                                :aria-pressed="hasStatus(row.courseDate, 'entfaellt')"
                                                @click="toggleStatus(row.courseDate, 'entfaellt')">
                                                Entfällt
                                            </v-btn>
                                            <v-btn
                                                size="small"
                                                prepend-icon="mdi-clipboard-check-outline"
                                                class="text-none assignment-secondary-btn"
                                                :color="hasStatus(row.courseDate, 'pruefung') ? 'warning' : 'default'"
                                                :variant="hasStatus(row.courseDate, 'pruefung') ? 'flat' : 'outlined'"
                                                :disabled="isBusyDateUi || isEditingContent"
                                                :loading="isDateMutationPending('toggle-status', row.courseDate.id)"
                                                aria-label="Prüfung markieren"
                                                :aria-pressed="hasStatus(row.courseDate, 'pruefung')"
                                                @click="toggleStatus(row.courseDate, 'pruefung')">
                                                Prüfung
                                            </v-btn>
                                            <v-btn
                                                v-if="delete_date_id !== row.courseDate.id"
                                                icon="mdi-delete"
                                                size="small"
                                                color="warning"
                                                variant="tonal"
                                                title="Termin löschen"
                                                aria-label="Termin löschen"
                                                :disabled="isEditingContent || isBusyDateUi"
                                                @click="delete_date_id = row.courseDate.id" />
                                            <template v-if="delete_date_id === row.courseDate.id">
                                                <v-btn
                                                    size="small"
                                                    variant="tonal"
                                                    color="success"
                                                    class="text-none assignment-secondary-btn"
                                                    :disabled="isEditingContent || isSavingContent"
                                                    @click="delete_date_id = null">
                                                    Löschen abbrechen
                                                </v-btn>
                                                <v-btn
                                                    size="small"
                                                    color="error"
                                                    variant="flat"
                                                    class="text-none assignment-secondary-btn"
                                                    :disabled="isBusyDateUi"
                                                    :loading="isDateMutationPending('delete-date', row.courseDate.id)"
                                                    @click="deleteDate(row.courseDate)">
                                                    Endgültig löschen
                                                </v-btn>
                                            </template>
                                        </div>

                                        <div class="assignment-detail-doku">
                                            <div class="assignment-detail-section-head">
                                                <h4 class="text-body-1 font-weight-bold">Unterrichtsdokumentation</h4>
                                                <v-btn
                                                    v-if="editing_content_id !== row.courseDate.id"
                                                    prepend-icon="mdi-pencil-outline"
                                                    variant="text"
                                                    color="primary"
                                                    size="small"
                                                    class="text-none assignment-secondary-btn"
                                                    :disabled="isBusyDateUi || isEditingContent"
                                                    @click.stop="startWorkspaceContentEdit(row.courseDate)">
                                                    {{ courseDateHasContent(row.courseDate) ? 'Bearbeiten' : 'Stoff eintragen' }}
                                                </v-btn>
                                            </div>
                                            <p v-if="editing_content_id !== row.courseDate.id" class="course-date-inline-content text-body-2 text-medium-emphasis">
                                                {{ courseDateHasContent(row.courseDate) ? courseDateInlineContent(row.courseDate) : 'Noch kein Stoff eingetragen.' }}
                                            </p>
                                            <div v-if="editing_content_id === row.courseDate.id" class="date-workspace-editor" @click.stop>
                                                <div class="d-flex flex-column ga-2">
                                                    <ItsRichTextEditor
                                                        v-model="content_drafts[row.courseDate.id]"
                                                        :disabled="isSavingContent"
                                                        :ref="`contentField-${row.courseDate.id}`" />
                                                    <div class="d-flex align-center ga-2">
                                                        <v-btn
                                                            size="small"
                                                            color="primary"
                                                            variant="text"
                                                            aria-label="Abbrechen"
                                                            class="text-none assignment-secondary-btn"
                                                            :disabled="isSavingContent"
                                                            @click="cancelEditContent(row.courseDate)">Abbrechen</v-btn>
                                                        <v-btn
                                                            size="small"
                                                            color="success"
                                                            variant="flat"
                                                            @click="saveContent(row.courseDate)"
                                                            aria-label="Speichern"
                                                            class="text-none assignment-secondary-btn"
                                                            :disabled="isSavingContent"
                                                            :loading="saving_content_id === row.courseDate.id">Speichern</v-btn>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                        <div v-if="courseDateAdoptedMaterials(row.courseDate).length" class="assignment-detail-materials">
                                            <h4 class="text-body-2 font-weight-bold mb-2">
                                                <v-icon icon="mdi-paperclip" size="16" class="mr-1" aria-hidden="true" />Materialien und Dateien
                                            </h4>
                                            <div class="course-date-curriculum-stack">
                                                <div
                                                    v-for="group in courseDateAdoptedMaterialGroups(row.courseDate)"
                                                    :key="`${row.courseDate.id}-detail-group-${group.key}`"
                                                    class="course-date-curriculum-stack__adopted-group">
                                                    <div class="course-date-curriculum-stack__adopted-title d-flex align-center flex-wrap ga-1">
                                                        <v-icon size="14" color="success" class="mr-1">mdi-link-variant</v-icon>
                                                        <span class="flex-grow-1">{{ group.title }}</span>
                                                        <template v-if="group.duplicateSingleMaterial">
                                                            <v-btn v-if="group.materials[0].attachments?.length" size="small" variant="text" prepend-icon="mdi-paperclip" class="text-none assignment-secondary-btn" :title="adoptedAttachmentVisibilityTitle(group.materials[0])" @click.stop="openAdoptedMaterialOverview(group.materials[0])">Dateien</v-btn>
                                                            <v-chip v-if="group.materials[0].type" size="x-small" variant="tonal" color="primary">{{ group.materials[0].type }}</v-chip>
                                                            <v-btn icon="mdi-link-off" size="small" variant="text" color="error" title="Verknüpfung mit diesem Termin lösen" :disabled="isCurriculumUnlinkDisabled || adoptSaving" :loading="deletingAdoptedId === group.materials[0].id" @click.stop="deleteAdoptedMaterialGroup(group.materials[0])" />
                                                        </template>
                                                    </div>
                                                    <div
                                                        v-for="material in group.materials"
                                                        v-show="!group.duplicateSingleMaterial"
                                                        :key="`${row.courseDate.id}-detail-material-${material.id}`"
                                                        class="course-date-curriculum-stack__adopted-material">
                                                        <div class="d-flex align-center flex-wrap ga-1">
                                                            <template v-if="material.attachments && material.attachments.length">
                                                                <v-btn size="small" variant="text" prepend-icon="mdi-paperclip" class="text-none assignment-secondary-btn" :title="adoptedAttachmentVisibilityTitle(material)" @click.stop="openAdoptedMaterialOverview(material)">Dateien</v-btn>
                                                                <v-icon size="14" aria-hidden="true" :color="adoptedAttachmentVisibilityColor(material)">{{ adoptedAttachmentVisibilityIcon(material) }}</v-icon>
                                                            </template>
                                                            <span class="flex-grow-1">{{ material.title }}</span>
                                                            <v-chip v-if="material.type" size="x-small" variant="tonal" color="primary">{{ material.type }}</v-chip>
                                                            <v-btn icon="mdi-link-off" size="small" variant="text" color="error" title="Verknüpfung mit diesem Termin lösen" :disabled="isCurriculumUnlinkDisabled || adoptSaving" :loading="deletingAdoptedId === material.id" @click.stop="deleteAdoptedMaterialGroup(material)" />
                                                        </div>
                                                        <div v-if="material.attachments && material.attachments.length" class="course-date-curriculum-stack__adopted-attachments">
                                                            <div
                                                                v-for="attachment in material.attachments"
                                                                :key="`${row.courseDate.id}-detail-attachment-${material.id}-${attachment.id}`"
                                                                class="course-date-curriculum-stack__adopted-attachment d-flex align-center"
                                                                @click.stop="openAdoptedMaterialOverview(material)">
                                                                <v-icon size="13" class="mr-1">{{ attachmentIcon(attachment) }}</v-icon>
                                                                <span class="flex-grow-1">{{ attachment.name }}</span>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                        <div v-if="courseWorksForDate(row.courseDate).length" class="assignment-detail-extras">
                                            <span class="text-caption font-weight-bold text-medium-emphasis">Arbeiten</span>
                                            <div class="d-flex flex-wrap ga-1">
                                                <v-chip
                                                    v-for="work in courseWorksForDate(row.courseDate)"
                                                    :key="work.key"
                                                    tag="button"
                                                    type="button"
                                                    size="small"
                                                    variant="tonal"
                                                    :color="work.isGroupWork ? 'success' : 'primary'"
                                                    class="course-date-work-chip cursor-pointer"
                                                    :title="work.title"
                                                    :disabled="isEditingContent || isBusyDateUi"
                                                    @click.stop="openCourseWork(work)">
                                                    <v-icon start size="16" icon="mdi-brain" :color="scheduledWorkIconColor(row.courseDate.date)" />
                                                    {{ work.label }}
                                                </v-chip>
                                            </div>
                                        </div>
                                        <div v-if="courseGamesForDate(row.courseDate).length" class="assignment-detail-extras">
                                            <span class="text-caption font-weight-bold text-medium-emphasis">Spiele</span>
                                            <div class="d-flex flex-wrap ga-1">
                                                <v-chip
                                                    v-for="gameTitle in courseGamesForDate(row.courseDate)"
                                                    :key="gameTitle"
                                                    size="small"
                                                    color="secondary"
                                                    variant="tonal">
                                                    {{ gameTitle }}
                                                </v-chip>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                            <tbody v-if="!filteredAssignmentOverviewRows.length">
                                <tr class="assignment-empty-row">
                                    <td colspan="3" class="assignment-empty-cell text-body-2 text-medium-emphasis">
                                        <div class="d-flex flex-wrap align-center justify-space-between ga-3">
                                            <span>{{ assignmentEmptyMessage }}</span>
                                            <v-btn
                                                v-if="assignmentFilter !== 'all' && dateDetailRows.length"
                                                size="small"
                                                variant="text"
                                                color="primary"
                                                class="text-none assignment-secondary-btn"
                                                @click="assignmentFilter = 'all'">
                                                Alle Termine anzeigen
                                            </v-btn>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <v-dialog
                        v-model="unitPickerOpen"
                        max-width="780"
                        scrollable
                        :persistent="isUnitPickerBusy"
                        aria-labelledby="unit-picker-title"
                        data-testid="course-dates-unit-picker-dialog"
                        @after-leave="restoreUnitPickerFocus">
                        <v-card v-if="unitPickerOpen" class="unit-picker-card" data-testid="course-dates-unit-picker">
                            <div class="unit-picker-header">
                                <div class="unit-picker-header-text">
                                    <h3 id="unit-picker-title" class="unit-picker-title">Einheit zuordnen</h3>
                                    <div v-if="pickerCourseDate" class="unit-picker-date font-weight-medium">
                                        {{ formatWorkspaceDate(pickerCourseDate.date) }}<span v-if="pickerCourseDate.hours?.length"> · {{ pickerCourseDate.hours.join(', ') }}. Std</span>
                                    </div>
                                    <div v-if="selectedCourseCurriculumTitle" class="text-caption text-medium-emphasis">
                                        {{ selectedCourseCurriculumTitle }}
                                    </div>
                                </div>
                                <v-btn
                                    icon="mdi-close"
                                    variant="text"
                                    size="44"
                                    aria-label="Picker schließen"
                                    :disabled="isUnitPickerBusy"
                                    @click="closeUnitPicker" />
                            </div>
                            <v-divider />
                            <div class="unit-picker-body">
                                <section class="unit-picker-current" aria-label="Aktuelle Zuordnungen">
                                    <h4 class="text-subtitle-2 font-weight-medium mb-2">Aktuell zugeordnet an diesem Termin</h4>
                                    <ul v-if="pickerLinkedUnits.length" class="unit-picker-linked-list">
                                        <li v-for="item in pickerLinkedUnits" :key="`picker-linked-${item.key}`" class="unit-picker-linked-item">
                                            <div class="unit-picker-unit-text">
                                                <strong>{{ item.title }}</strong>
                                                <span class="text-caption text-medium-emphasis">{{ item.topicTitle }}</span>
                                            </div>
                                            <v-btn
                                                size="small"
                                                variant="text"
                                                color="error"
                                                class="text-none unit-picker-action-btn"
                                                :loading="unlinkingCurriculumAssignmentKey === curriculumUnitAssignmentKey(item.unit, item.assignment)"
                                                :disabled="isCurriculumUnlinkDisabled"
                                                @click.stop="unlinkUnitFromPicker(item.topic, item.unit, item.assignment)">
                                                Lösen
                                            </v-btn>
                                        </li>
                                    </ul>
                                    <p v-else class="text-body-2 text-medium-emphasis mb-0">Noch keine Einheit zugeordnet.</p>
                                </section>

                                <v-alert
                                    v-if="workspacePlanningStatus"
                                    :type="unitPickerFeedbackType"
                                    variant="tonal"
                                    density="compact"
                                    class="unit-picker-feedback my-4"
                                    role="status">
                                    {{ workspacePlanningStatus }}
                                </v-alert>

                                <v-progress-linear v-if="curriculumContentLoading" color="primary" indeterminate class="my-3" />

                                <template v-if="selectedCourseCurriculumId && selectedCourseCurriculumUnitCount">
                                    <v-text-field
                                        v-model="curriculumUnitSearch"
                                        type="search"
                                        label="Thema oder Einheit suchen"
                                        prepend-inner-icon="mdi-magnify"
                                        variant="outlined"
                                        density="compact"
                                        clearable
                                        hide-details="auto"
                                        aria-label="Curriculum-Einheit suchen"
                                        class="unit-picker-search mb-2" />
                                    <ul v-if="workspaceVisibleCurriculumUnits.length" class="unit-picker-unit-list">
                                        <li v-for="unitRow in workspaceVisibleCurriculumUnits" :key="`picker-unit-${unitRow.key}`" class="unit-picker-unit-row">
                                            <div class="unit-picker-unit-text">
                                                <strong>{{ unitRow.title }}</strong>
                                                <span class="text-caption text-medium-emphasis">{{ unitRow.topicTitle }}</span>
                                            </div>
                                            <div class="unit-picker-unit-actions d-flex align-center ga-2">
                                                <template v-if="curriculumUnitAssignmentForDate(unitRow.unit, pickerCourseDate)">
                                                    <span class="unit-picker-linked-status text-body-2">
                                                        <v-icon icon="mdi-check-circle" size="16" color="success" class="mr-1" aria-hidden="true" />Verknüpft
                                                    </span>
                                                    <v-btn
                                                        size="small"
                                                        variant="text"
                                                        color="error"
                                                        class="text-none unit-picker-action-btn"
                                                        :loading="unlinkingCurriculumAssignmentKey === curriculumUnitAssignmentKey(unitRow.unit, curriculumUnitAssignmentForDate(unitRow.unit, pickerCourseDate))"
                                                        :disabled="isCurriculumUnlinkDisabled"
                                                        @click.stop="unlinkUnitFromPicker(unitRow.topic, unitRow.unit, curriculumUnitAssignmentForDate(unitRow.unit, pickerCourseDate))">
                                                        Lösen
                                                    </v-btn>
                                                </template>
                                                <v-btn
                                                    v-else
                                                    color="primary"
                                                    variant="tonal"
                                                    size="small"
                                                    class="text-none unit-picker-action-btn"
                                                    data-testid="picker-connect-unit"
                                                    :aria-label="`${unitRow.title} mit ${formatDate(pickerCourseDate?.date)} verknüpfen`"
                                                    :loading="isCurriculumUnitLinkPending(pickerCourseDate, unitRow.key)"
                                                    :disabled="isCurriculumUnitLinkDisabled(pickerCourseDate)"
                                                    @click.stop="linkCurriculumUnitToDate(pickerCourseDate, unitRow.key)">
                                                    Verknüpfen
                                                </v-btn>
                                            </div>
                                        </li>
                                    </ul>
                                    <div v-else class="d-flex align-center flex-wrap ga-3 py-3 text-body-2 text-medium-emphasis">
                                        <span>Keine passenden Einheiten für diese Suche.</span>
                                        <v-btn size="small" variant="text" class="text-none unit-picker-action-btn" @click="curriculumUnitSearch = ''">Suche zurücksetzen</v-btn>
                                    </div>
                                    <v-btn
                                        v-if="!curriculumUnitSearch?.trim() && (workspaceShowAllUnits || workspaceVisibleCurriculumUnits.length < workspaceFilteredCurriculumUnits.length)"
                                        variant="text"
                                        color="primary"
                                        size="small"
                                        class="text-none unit-picker-action-btn mt-1"
                                        :aria-expanded="workspaceShowAllUnits"
                                        @click="workspaceShowAllUnits = !workspaceShowAllUnits">
                                        {{ workspaceShowAllUnits ? 'Weniger Einheiten anzeigen' : `Alle ${workspaceFilteredCurriculumUnits.length} Einheiten anzeigen` }}
                                    </v-btn>
                                </template>
                                <div v-else-if="!selectedCourseCurriculumId" class="py-3 text-body-2 text-medium-emphasis">
                                    Diesem Kurs ist kein Curriculum zugewiesen. Bitte zuerst oben ein Curriculum hinzufügen.
                                </div>
                                <div v-else-if="!curriculumContentLoading" class="py-3 text-body-2 text-medium-emphasis">
                                    Dieses Curriculum enthält keine Inhalte.
                                </div>
                            </div>
                            <v-divider />
                            <div class="unit-picker-footer">
                                <span class="text-caption text-medium-emphasis">Die Zuordnung wird sofort gespeichert.</span>
                                <v-btn
                                    color="primary"
                                    variant="flat"
                                    class="text-none unit-picker-action-btn"
                                    min-height="44"
                                    data-testid="unit-picker-close"
                                    :disabled="isUnitPickerBusy"
                                    @click="closeUnitPicker">
                                    Zurück zur Übersicht
                                </v-btn>
                            </div>
                        </v-card>
                    </v-dialog>
                </div>
            </v-card-text>
        </v-card>

        <div
            v-if="!v4Layout && curriculaEnabled && selected_courseDate && selectedCurriculumItem && !isSelectedCurriculumItemLinked"
            class="course-date-curriculum-connector"
            @click="clearDateAndCurriculumSelection">
            <div
                class="course-date-curriculum-connector__core">
                <v-btn
                    data-testid="connect-date-curriculum-item"
                    icon="mdi-link-variant"
                    size="default"
                    color="success"
                    variant="elevated"
                    elevation="6"
                    class="course-date-curriculum-connector__button"
                    title="Ausgewählten Termin und Curriculum-Einheit verknüpfen"
                    aria-label="Ausgewählten Termin und Curriculum-Einheit verknüpfen"
                    :loading="connectingCurriculumItem"
                    :disabled="isBusyDateUi || connectingCurriculumItem"
                    @click.stop="linkSelectedDateAndCurriculumItem" />
                <span class="course-date-curriculum-connector__label">Verknüpfen</span>
            </div>
        </div>

        <v-card
            v-if="!v4Layout && curriculaEnabled"
            variant="outlined"
            class="course-curriculum-panel"
            data-testid="course-dates-curriculum-card">
            <v-card-title class="text-subtitle-1 d-flex align-center ga-2 flex-wrap">
                <v-icon size="18">mdi-book-open-variant</v-icon>
                Curriculum
                <v-spacer />
                <v-btn
                    v-if="selectedCourseCurriculumId && !v4Layout"
                    data-testid="remove-course-curriculum"
                    prepend-icon="mdi-link-variant-off"
                    color="error"
                    variant="tonal"
                    size="small"
                    class="text-none"
                    title="Curriculum-Zuweisung entfernen"
                    aria-label="Curriculum-Zuweisung entfernen"
                    :disabled="curriculumRemovalSaving"
                    @click="openCurriculumRemovalDialog">
                    Entfernen
                </v-btn>
                <v-menu v-if="selectedCourseCurriculumId && v4Layout" location="bottom end">
                    <template #activator="{ props }">
                        <v-btn
                            v-bind="props"
                            variant="text"
                            icon="mdi-dots-horizontal"
                            density="comfortable"
                            aria-label="Curriculum-Aktionen"
                            :disabled="curriculumRemovalSaving || isEditingContent || isBusyDateUi" />
                    </template>
                    <v-list density="compact">
                        <v-list-item
                            data-testid="remove-course-curriculum"
                            prepend-icon="mdi-link-variant-off"
                            title="Curriculum-Zuweisung entfernen"
                            base-color="error"
                            @click="openCurriculumRemovalDialog" />
                    </v-list>
                </v-menu>
            </v-card-title>
            <v-divider />
            <v-card-text
                v-if="!selectedCourseCurriculumId"
                class="d-flex flex-column align-center justify-center ga-3 text-center">
                <div class="text-body-2 text-medium-emphasis">
                    Diesem Kurs ist kein Curriculum zugewiesen.
                </div>
                <v-btn
                    color="primary"
                    variant="tonal"
                    prepend-icon="mdi-plus"
                    :disabled="v4Layout && (isEditingContent || isBusyDateUi)"
                    @click="openCurriculumAssignmentDialog">
                    Curriculum hinzufügen
                </v-btn>
            </v-card-text>
            <v-card-text v-else class="pa-0">
                <div class="px-4 pt-4 pb-2 text-body-2 font-weight-medium d-flex align-center ga-2 flex-wrap">
                    <span>{{ selectedCourseCurriculumTitle }}</span>
                    <v-chip
                        v-if="selectedCourseCurriculumUnitCount"
                        size="x-small"
                        color="primary"
                        variant="tonal">
                        {{ selectedCourseCurriculumUnitCount }}
                    </v-chip>
                </div>
                <div v-if="v4Layout && workspaceDate && selectedCurriculumItem" class="date-workspace-link">
                    <v-icon icon="mdi-link-variant" size="20" aria-hidden="true" />
                    <div class="date-workspace-link__context">
                        <strong>{{ selectedCurriculumItem.label }}</strong>
                        <span>{{ formatDate(workspaceDate.date) }}</span>
                    </div>
                    <span v-if="isSelectedCurriculumItemLinked" class="date-workspace-link__status">Verknüpft</span>
                    <v-btn
                        v-else
                        data-testid="connect-date-curriculum-item"
                        color="primary"
                        variant="flat"
                        size="small"
                        class="text-none"
                        :loading="connectingCurriculumItem"
                        :disabled="isEditingContent || isBusyDateUi || connectingCurriculumItem"
                        @click.stop="linkSelectedDateAndCurriculumItem">
                        Verknüpfen
                    </v-btn>
                </div>
                <v-progress-linear
                    v-if="curriculumContentLoading"
                    color="primary"
                    indeterminate />
                <v-list
                    v-else-if="selectedCourseCurriculumTopics.length"
                    class="bg-transparent py-0"
                    :class="{ 'date-workspace-units': v4Layout }"
                    density="compact">
                    <template v-for="(topic, topicIndex) in selectedCourseCurriculumTopics" :key="topic.key">
                        <v-list-item
                            :title="`${topicIndex + 1}. ${topic.title}`"
                            prepend-icon="mdi-bookmark-outline"
                            class="course-curriculum-item course-curriculum-item--topic" />
                        <v-list-item
                            v-for="(unit, unitIndex) in topic.units"
                            :key="unit.key"
                            class="course-curriculum-item pl-10"
                            :class="{
                                'course-curriculum-item--selected': selectedCurriculumItemKey === unit.selectionKey,
                                'course-curriculum-item--date-shine': isCurriculumUnitForSelectedCourseDate(unit),
                            }"
                            :prepend-icon="curriculumUnitPrependIcon(unit)"
                            :aria-pressed="selectedCurriculumItemKey === unit.selectionKey"
                            :disabled="v4Layout && (isEditingContent || isBusyDateUi)"
                            link
                            @click="selectCurriculumItem(unit.selectionKey)">
                            <v-list-item-title>
                                {{ topicIndex + 1 }}.{{ unitIndex + 1 }} {{ unit.title }}
                            </v-list-item-title>
                            <div
                                v-if="unit.assignedCourseDates.length"
                                class="course-curriculum-item__assignments course-date-curriculum-stack mt-1">
                                <div
                                    v-for="assignment in unit.assignedCourseDates"
                                    :key="assignment.courseDateId"
                                    class="course-curriculum-item__assignment d-flex align-center ga-1 text-caption text-medium-emphasis font-weight-bold"
                                    :class="{
                                        'course-curriculum-item__assignment--selected': isCurriculumAssignmentForSelectedCourseDate(assignment),
                                    }">
                                    <v-icon icon="mdi-link-variant" size="14" color="success" />
                                    <span>{{ formatCurriculumUnitAssignedDate(assignment.date) }}</span>
                                    <v-btn
                                        :data-testid="`unlink-curriculum-unit-date-${assignment.courseDateId}`"
                                        icon="mdi-link-off"
                                        size="22"
                                        variant="elevated"
                                        color="error"
                                        elevation="2"
                                        class="course-date-adopt-btn ml-auto flex-shrink-0"
                                        title="Curriculum-Verknüpfung zu diesem Termin lösen"
                                        aria-label="Curriculum-Verknüpfung zu diesem Termin lösen"
                                        :loading="unlinkingCurriculumAssignmentKey === curriculumUnitAssignmentKey(unit, assignment)"
                                        :disabled="Boolean(deletingAdoptedId) || Boolean(unlinkingCurriculumAssignmentKey) || (v4Layout && (isEditingContent || isBusyDateUi))"
                                        @click.stop="unlinkCurriculumUnitFromDate(topic, unit, assignment)" />
                                </div>
                            </div>
                        </v-list-item>
                    </template>
                </v-list>
                <div v-else class="px-4 pb-4 text-body-2 text-medium-emphasis">
                    Dieses Curriculum enthält keine Inhalte.
                </div>
            </v-card-text>
        </v-card>
        </div>

        <v-dialog v-if="curriculaEnabled" v-model="curriculumAssignmentDialogOpen" persistent max-width="520">
            <v-card>
                <v-card-title class="text-subtitle-1 d-flex align-center ga-2">
                    <v-icon size="20">mdi-book-open-variant</v-icon>
                    Curriculum hinzufügen
                </v-card-title>
                <v-divider />
                <v-card-text class="pt-5">
                    <v-select
                        v-model="curriculumAssignmentSelectionId"
                        :items="curriculumAssignmentOptions"
                        :loading="curriculumAssignmentLoading"
                        :disabled="curriculumAssignmentLoading || curriculumAssignmentSaving"
                        item-title="title"
                        item-value="value"
                        label="Curriculum auswählen"
                        no-data-text="Keine Curricula verfügbar"
                        variant="outlined"
                        hide-details="auto" />
                </v-card-text>
                <v-divider />
                <v-card-actions>
                    <v-spacer />
                    <v-btn
                        variant="text"
                        :disabled="curriculumAssignmentSaving"
                        @click="cancelCurriculumAssignment">
                        Abbruch
                    </v-btn>
                    <v-btn
                        color="primary"
                        variant="flat"
                        :loading="curriculumAssignmentSaving"
                        :disabled="!curriculumAssignmentSelectionId || curriculumAssignmentLoading || curriculumAssignmentSaving"
                        @click="saveCurriculumAssignment">
                        Speichern
                    </v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>

        <v-dialog v-if="curriculaEnabled" v-model="curriculumRemovalDialogOpen" persistent max-width="560">
            <v-card>
                <v-card-title class="text-subtitle-1 d-flex align-center ga-2">
                    <v-icon size="20" color="error">mdi-alert</v-icon>
                    Curriculum-Zuweisung entfernen
                </v-card-title>
                <v-divider />
                <v-card-text class="d-flex flex-column ga-4 pt-5">
                    <div>
                        Soll das Curriculum <strong>{{ selectedCourseCurriculumTitle }}</strong>
                        wirklich von diesem Kurs entfernt werden?
                    </div>
                    <v-alert
                        v-if="curriculumDateAssignmentCount > 0"
                        type="warning"
                        variant="tonal"
                        density="compact">
                        {{ curriculumDateAssignmentCount }} Curriculum-Zuweisung(en) an
                        {{ curriculumAssignedCourseDateCount }} Termin(en) werden ebenfalls entfernt.
                    </v-alert>
                </v-card-text>
                <v-divider />
                <v-card-actions>
                    <v-spacer />
                    <v-btn
                        variant="text"
                        :disabled="curriculumRemovalSaving"
                        @click="cancelCurriculumRemoval">
                        Abbruch
                    </v-btn>
                    <v-btn
                        color="error"
                        variant="flat"
                        :loading="curriculumRemovalSaving"
                        :disabled="curriculumRemovalSaving"
                        @click="confirmCurriculumRemoval">
                        Entfernen
                    </v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>

        <v-dialog v-model="deleteAllDatesDialogOpen" persistent max-width="480">
            <v-card>
                <v-card-title class="text-subtitle-1 d-flex align-center ga-2">
                    <v-icon size="20" color="error">mdi-alert</v-icon>
                    Alle Termine löschen
                </v-card-title>
                <v-divider />
                <v-card-text>
                    Sollen wirklich alle {{ totalCourseDatesCount }} Termine des Kurses gelöscht werden?
                    Inhalte, Anwesenheiten und übernommene Materialien gehen dabei verloren.
                </v-card-text>
                <v-divider />
                <v-card-actions>
                    <v-spacer />
                    <v-btn
                        color="warning"
                        variant="flat"
                        :disabled="isBusyDateUi"
                        @click="deleteAllDatesDialogOpen = false">
                        Abbruch
                    </v-btn>
                    <v-btn
                        color="error"
                        variant="flat"
                        :disabled="isBusyDateUi"
                        :loading="isDateMutationPending('delete-all-dates')"
                        @click="confirmDeleteAllDates">
                        Alle löschen
                    </v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>

        <!-- NEUE TERMINE ANLEGEN -->
        <v-card tile flat color="transparent" class="w-100" v-if="action == 'new_course_dates'">
            <v-form ref="form" v-model="is_valid" @submit.prevent="createDates(data)" class="mb-4">
                <v-card-text>
                    <div class="d-flex align-center ga-2">
                        <v-date-input v-model="data.from" label="(Start-)Datum" class="flex-grow-1" />
                        <v-chip v-if="data.from" color="primary" variant="tonal" size="small">{{ getWeekday(data.from) }}</v-chip>
                    </div>
                    <div class="d-flex flex-wrap ga-1 mt-1">
                        <v-chip size="x-small" variant="outlined" class="cursor-pointer" @click="setFromDate(new Date())">Heute: {{ formatDate(new Date()) }}</v-chip>
                        <v-chip
                            size="x-small"
                            variant="outlined"
                            class="cursor-pointer"
                            @click="setFromDate(config.selected_schoolyear.from)"
                            v-if="config?.selected_schoolyear?.from">
                            Schuljahr: {{ formatDate(config.selected_schoolyear.from) }}
                        </v-chip>
                        <v-chip
                            size="x-small"
                            variant="outlined"
                            class="cursor-pointer"
                            @click="setFromDate(config.selected_schoolyear.sem_2_start)"
                            v-if="config.selected_schoolyear.sem_2_start">
                            2. Sem: {{ formatDate(config.selected_schoolyear.sem_2_start) }}
                        </v-chip>
                    </div>
                    <div class="d-flex align-center ga-2 mt-2">
                        <v-date-input v-model="data.until" label="Ende-Datum (darf leer bleiben)" class="flex-grow-1" />
                        <v-chip v-if="data.until" color="primary" variant="tonal" size="small">{{ getWeekday(data.until) }}</v-chip>
                    </div>
                    <div class="d-flex flex-wrap ga-1 mt-1" v-if="config?.selected_schoolyear">
                        <v-chip size="x-small" variant="outlined" class="cursor-pointer" @click="setUntilDate(getSem1End())" v-if="config?.selected_schoolyear?.sem_2_start">
                            Ende 1. Sem: {{ formatDate(getSem1End()) }}
                        </v-chip>
                        <v-chip
                            size="x-small"
                            variant="outlined"
                            class="cursor-pointer"
                            @click="setUntilDate(config.selected_schoolyear.until)"
                            v-if="config.selected_schoolyear.until">
                            Schuljahresende: {{ formatDate(config.selected_schoolyear.until) }}
                        </v-chip>
                    </div>
                    <div v-if="data.from">
                        <div class="mt-4">
                            <div class="text-caption text-medium-emphasis mb-2">Wiederholung</div>
                            <v-chip-group v-model="data.interval" mandatory selected-class="bg-primary" column>
                                <v-chip :value="1" filter variant="outlined">1 Woche</v-chip>
                                <v-chip :value="2" filter variant="outlined">2 Wochen</v-chip>
                                <v-chip :value="3" filter variant="outlined">3 Wochen</v-chip>
                                <v-chip :value="4" filter variant="outlined">4 Wochen</v-chip>
                            </v-chip-group>
                        </div>

                        <div class="mt-4" v-if="generatedDates.length">
                            <div class="text-caption text-medium-emphasis mb-2">Termine ({{ generatedDates.length }})</div>
                            <div class="d-flex flex-wrap ga-1">
                                <v-chip v-for="(date, index) in generatedDates" :key="index" size="small" variant="tonal" color="primary">
                                    {{ formatDate(date) }} ({{ getWeekday(date) }})
                                </v-chip>
                            </div>
                        </div>

                        <div class="mt-4">
                            <div class="text-caption text-medium-emphasis mb-2">Stunden</div>
                            <v-chip-group v-model="data.hours" multiple selected-class="bg-primary" column>
                                <v-chip v-for="h in 20" :key="h" :value="h" filter variant="outlined" size="small">{{ h }}</v-chip>
                            </v-chip-group>
                        </div>
                    </div>

                    <div class="d-flex flex-row align-center justify-space-between mt-4">
                        <v-btn color="warning" flat tile :disabled="isBusyDateUi" @click="abortNewCourseDates">Abbruch</v-btn>
                        <v-btn color="success" flat tile type="submit" :loading="isDateMutationPending('create-dates')" :disabled="isBusyDateUi" v-if="data.hours.length >= 1">Erstellen</v-btn>
                    </div>
                </v-card-text>
            </v-form>
        </v-card>

        <!-- Material Overview Dialog -->
        <v-dialog v-model="materialOverlayOpen" max-width="640" persistent>
            <v-card rounded="xl">
                <v-card-title class="text-subtitle-1 d-flex align-center ga-2 pt-4 px-4">
                    <v-icon color="primary" size="22">mdi-paperclip</v-icon>
                    Materialien
                </v-card-title>
                <v-card-subtitle v-if="materialOverlayEntry" class="px-4 pb-1">
                    {{ materialOverlayEntry.label }}
                </v-card-subtitle>
                <v-card-text class="px-4 pb-2">
                    <div v-if="materialOverlayLoading" class="text-center py-6">
                        <v-progress-circular indeterminate color="primary" size="24" />
                    </div>
                    <template v-else-if="materialOverlayCards.length">
                        <div v-for="card in materialOverlayCards" :key="`mo-card-${card.id}`" class="material-overview-card mb-3">
                            <div class="material-overview-card__header d-flex align-center ga-2">
                                <v-icon size="18" color="primary">mdi-package-variant-closed</v-icon>
                                <div class="flex-grow-1">
                                    <div class="d-flex align-center ga-2 flex-wrap">
                                        <span class="text-body-2 font-weight-medium">{{ card.title }}</span>
                                        <v-chip v-if="card.type" size="x-small" variant="tonal" color="primary">{{ card.type }}</v-chip>
                                        <v-chip v-if="materialStatusDisplay(card.status)" size="x-small" variant="tonal" :color="materialStatusDisplay(card.status).color">{{ materialStatusDisplay(card.status).label }}</v-chip>
                                    </div>
                                    <div v-if="materialSubtitle(card)" class="text-caption text-medium-emphasis">{{ materialSubtitle(card) }}</div>
                                </div>
                            </div>
                            <v-list v-if="card.attachments && card.attachments.length" bg-color="transparent" density="compact" class="py-0 mt-2">
                                <v-list-item
                                    v-for="attachment in card.attachments"
                                    :key="`mo-att-${attachment.id}`"
                                    class="material-overview-attachment mb-1 px-3"
                                    rounded="lg">
                                    <template #prepend>
                                        <v-icon size="18" color="#a5b4fc" class="mr-2">
                                            {{ attachmentIcon(attachment) }}
                                        </v-icon>
                                    </template>
                                    <v-list-item-title class="text-body-2">{{ attachment.name }}</v-list-item-title>
                                    <v-list-item-subtitle class="text-caption">
                                        {{ attachment.mime_type || 'Datei' }}<span v-if="attachment.size_bytes"> · {{ formatFileSize(attachment.size_bytes) }}</span>
                                    </v-list-item-subtitle>
                                    <template #append>
                                        <div class="d-flex align-center ga-1">
                                            <v-btn
                                                v-if="materialOverlayIsAdopted"
                                                :icon="attachment.student_visible ? 'mdi-eye' : 'mdi-eye-off'"
                                                size="x-small"
                                                variant="text"
                                                :color="attachment.student_visible ? 'success' : 'grey'"
                                                :title="attachment.student_visible ? 'Für Schüler sichtbar' : 'Für Schüler nicht sichtbar'"
                                                :loading="togglingVisibilityId === attachment.id"
                                                :disabled="togglingVisibilityId === attachment.id"
                                                @click.stop="toggleAttachmentVisibility(attachment)" />
                                            <v-btn
                                                v-if="attachment.preview_url"
                                                variant="text"
                                                color="primary"
                                                size="x-small"
                                                class="text-none"
                                                :href="attachment.preview_url"
                                                target="_blank">
                                                Vorschau
                                            </v-btn>
                                            <v-btn
                                                v-if="attachment.download_url"
                                                variant="text"
                                                color="primary"
                                                size="x-small"
                                                class="text-none"
                                                :href="attachment.download_url"
                                                target="_blank">
                                                Download
                                            </v-btn>
                                        </div>
                                    </template>
                                </v-list-item>
                            </v-list>
                            <div v-else class="text-caption text-medium-emphasis py-2 pl-1">
                                Keine Anhänge vorhanden.
                            </div>
                        </div>
                    </template>
                    <div v-else class="text-center py-6 text-caption text-medium-emphasis">
                        Keine Materialien gefunden.
                    </div>
                </v-card-text>
                <v-card-actions class="px-4 pb-4">
                    <v-btn variant="tonal" @click="closeMaterialOverview">Schließen</v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>

    </v-card>
</template>

<script>
import { teachingSemesterCount } from '@/helpers/teachingSemester'
import { teachingWorksVisible } from '@/helpers/workOverview'
import { courseDateGameTitles } from '@/helpers/courseDateGames'
import { defineAsyncComponent } from 'vue'
import { useValidationRulesSetup } from '@/helpers/rules'
import { parseLocalDate, scheduledWorkIconColor } from '@/helpers/date'
import { mapWritableState } from 'pinia'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useCourseStore } from '@/stores/admin/teaching/CourseStore'
import { useCourseDateStore } from '@/stores/admin/teaching/CourseDateStore'
import { useCourseWorkStore } from '@/stores/admin/teaching/CourseWorkStore'
import { useCurriculumStore } from '@/stores/admin/teaching/CurriculumStore'
import { useTeachingStore } from '@/stores/admin/teaching/TeachingStore'
import { useNotificationStore } from '@/stores/spa/NotificationStore'
import axios from 'axios'

const tableMarkingColors = new Set(['blue', 'green', 'orange', 'purple', 'red'])

function notifyCourseDates(message, type = 'success', status = undefined) {
    try {
        useNotificationStore().notify({ status, message, type, timeout: 3500 })
    } catch {
        // Notification store is unavailable in isolated unit contexts.
    }
}

function courseDatePlanningStatusKind(courseDate) {
    const statuses = Array.isArray(courseDate?.status) ? courseDate.status : []
    if (statuses.includes('free')) return 'free'
    if (statuses.includes('entfaellt')) return 'cancelled'
    return 'regular'
}

function curriculumUnitsForDate(topics, courseDate) {
    if (!courseDate?.id || !Array.isArray(topics)) return []

    const linkedUnits = []
    for (const topic of topics) {
        for (const unit of topic?.units || []) {
            const assignments = Array.isArray(unit.assignedCourseDates) ? unit.assignedCourseDates : []
            const assignment = assignments.find((item) => Number(item.courseDateId) === Number(courseDate.id))
            if (!assignment) continue

            linkedUnits.push({
                key: unit.selectionKey,
                title: unit.title,
                topicTitle: topic.title,
                label: `${topic.title}: ${unit.title}`,
                topic,
                unit,
                assignment,
            })
        }
    }

    return linkedUnits
}
const ItsRichTextEditor = defineAsyncComponent(() => import('@/components/ItsRichTextEditor.vue'))

export default {
    setup() {
        return useValidationRulesSetup()
    },

    props: {
        v4Layout: Boolean,
        compactStudentView: {
            type: Boolean,
            default: false,
        },
    },

    components: { ItsRichTextEditor },

    async beforeMount() {
        this.adminStore = useAdminStore()
        this.courseStore = useCourseStore()
        this.courseDateStore = useCourseDateStore()
        this.courseWorkStore = useCourseWorkStore()
        this.curriculumStore = useCurriculumStore()
        this.teachingStore = useTeachingStore()
        if (!this.teachingStore.settings) {
            await this.teachingStore.loadSettings()
        }
        await this.loadCourseWorks()
        await this.loadSelectedCourseCurriculumDetail()
        this.activeSemester = Number(this.config?.user?.teaching_active_semester) || 1
    },

    mounted() {
        this.scrollToHighlightedDate()
    },

    unmounted() {
        this.courseDateStore.clearDates()
    },

    data() {
        return {
            adminStore: null,
            courseStore: null,
            courseDateStore: null,
            courseWorkStore: null,
            curriculumStore: null,
            teachingStore: null,
            activeSemester: null,
            is_valid: false,
            delete_date_id: null,
            deleteAllDatesDialogOpen: false,
            curriculumAssignmentDialogOpen: false,
            curriculumAssignmentLoading: false,
            curriculumAssignmentSaving: false,
            curriculumAssignmentSelectionId: null,
            curriculumRemovalDialogOpen: false,
            curriculumRemovalSaving: false,
            selectedCurriculumDetail: null,
            selectedCurriculumDetailLoadingId: null,
            selectedCurriculumItemKey: null,
            connectingCurriculumItem: false,
            curriculumUnitSearch: '',
            workspaceShowAllUnits: false,
            linkingCurriculumUnitKey: null,
            workspaceDokuOpen: false,
            workspacePlanningStatus: '',
            unitPickerFeedbackType: 'success',
            assignmentFilter: 'all',
            assignmentDetailDateId: null,
            unitPickerOpen: false,
            unitPickerCourseDateId: null,
            show_contents: true,
            collapsed_content_ids: [],
            expanded_content_ids: [],
            editing_content_id: null,
            saving_content_id: null,
            pending_date_mutation_action: null,
            pending_date_mutation_id: null,
            content_drafts: {},
            materialOverlayOpen: false,
            materialOverlayEntry: null,
            materialOverlayLoading: false,
            materialOverlayCards: [],
            materialOverlayIsAdopted: false,
            adoptDialogOpen: false,
            adoptDialogCourseDate: null,
            adoptDialogEntry: null,
            adoptDialogText: '',
            adoptDialogSelectedMaterialIds: [],
            adoptDialogMaterialCards: [],
            adoptDialogMaterialLoading: false,
            adoptDialogSelectedAttachmentIdsByMaterial: {},
            adoptSaving: false,
            deletingAdoptedId: null,
            unlinkingCurriculumAssignmentKey: null,
            togglingVisibilityId: null,
            dateRangeSelection: ['today'],
            data: {
                from: '',
                until: '',
                interval: 1,
                hours: [],
            },
        }
    },

    computed: {
        curriculaEnabled() {
            return this.config?.user?.teaching_curricula_enabled !== false && this.selected_course?.curricula_enabled !== false
        },
        ...mapWritableState(useAdminStore, ['action', 'config']),
        ...mapWritableState(useCourseStore, ['selected_course', 'show_dates', 'show_students', 'show_works']),
        ...mapWritableState(useCourseDateStore, ['courseDates', 'selected_courseDate']),
        ...mapWritableState(useCourseWorkStore, ['courseWorks', 'selected_courseWork']),
        selectedCourseSchema() {
            const courseSchema = this.selected_course?.teacher_teaching_schema
            if (courseSchema?.id) {
                return courseSchema
            }

            const schemaId = this.selected_course?.teaching_schema_id
            return schemaId ? this.teachingStore?.schemaById(schemaId) : null
        },
        selectedCourseCurriculumId() {
            if (this.curriculaEnabled === false) return null
            const rawCandidates = [
                this.selected_course?.teaching_curriculum_id,
                this.selected_course?.teaching_curriculum?.id,
                this.$route?.query?.curriculum,
            ]

            for (const candidate of rawCandidates) {
                const normalized = Number(candidate)
                if (Number.isFinite(normalized) && normalized > 0) {
                    return normalized
                }
            }

            return null
        },
        selectedCourseCurriculumForContent() {
            if (this.curriculaEnabled === false) return null
            if (
                this.selectedCurriculumDetail
                && Number(this.selectedCurriculumDetail.id) === Number(this.selectedCourseCurriculumId)
            ) {
                return this.selectedCurriculumDetail
            }

            return this.selected_course?.teaching_curriculum || null
        },
        curriculumContentLoading() {
            return Number(this.selectedCurriculumDetailLoadingId) === Number(this.selectedCourseCurriculumId)
        },
        selectedCourseCurriculumTitle() {
            if (this.curriculaEnabled === false) return ''
            const curriculum = this.selectedCourseCurriculumForContent || this.selected_course?.teaching_curriculum
            if (!curriculum?.id) return ''

            return curriculum.title || `Curriculum #${curriculum.id}`
        },
        selectedCourseCurriculumTopics() {
            if (this.curriculaEnabled === false) return []
            const topics = Array.isArray(this.selectedCourseCurriculumForContent?.topics)
                ? this.selectedCourseCurriculumForContent.topics
                : []
            const courseDates = Array.isArray(this.selected_course?.course_dates)
                ? this.selected_course.course_dates
                : []

            return topics
                .map((topic, topicIndex) => {
                    const topicTitle = topic?.title ? String(topic.title) : `Thema ${topicIndex + 1}`
                    const units = (Array.isArray(topic?.units) ? topic.units : [])
                        .filter((unit) => unit?.title)
                        .map((unit, unitIndex) => {
                            const unitTitle = String(unit.title)
                            const curriculumItemTitle = `${topicTitle}: ${unitTitle}`
                            const assignedCourseDates = courseDates
                                .filter((courseDate) => (
                                    courseDate?.id
                                    && courseDate?.date
                                    && Array.isArray(courseDate?.adopted_materials)
                                    && courseDate.adopted_materials.some((material) => material?.title === curriculumItemTitle)
                                ))
                                .map((courseDate) => ({
                                    courseDateId: courseDate.id,
                                    date: courseDate.date,
                                }))

                            return {
                                key: unit.id || `unit-${topicIndex}-${unitIndex}`,
                                selectionKey: `unit:${topic?.id || topicIndex}:${unit.id || unitIndex}`,
                                title: unitTitle,
                                isExam: Boolean(unit.is_exam),
                                assignedDates: assignedCourseDates.map((assignment) => assignment.date),
                                assignedCourseDates,
                            }
                        })

                    return {
                        key: topic?.id || `topic-${topicIndex}`,
                        selectionKey: `topic:${topic?.id || topicIndex}`,
                        title: topicTitle,
                        units,
                    }
                })
                .filter((topic) => topic.title || topic.units.length)
        },
        selectedCourseCurriculumUnitCount() {
            return this.selectedCourseCurriculumTopics.reduce(
                (count, topic) => count + (Array.isArray(topic?.units) ? topic.units.length : 0),
                0,
            )
        },
        selectedCurriculumItem() {
            if (!this.selectedCurriculumItemKey) {
                return null
            }

            const topics = Array.isArray(this.selectedCourseCurriculumForContent?.topics)
                ? this.selectedCourseCurriculumForContent.topics
                : []

            for (const [topicIndex, topic] of topics.entries()) {
                const topicTitle = topic?.title ? String(topic.title) : `Thema ${topicIndex + 1}`
                const topicMaterials = Array.isArray(topic?.materials) ? topic.materials : []
                const units = Array.isArray(topic?.units) ? topic.units : []

                for (const [unitIndex, unit] of units.entries()) {
                    const unitSelectionKey = `unit:${topic?.id || topicIndex}:${unit?.id || unitIndex}`
                    if (this.selectedCurriculumItemKey !== unitSelectionKey) {
                        continue
                    }

                    const materials = [
                        ...topicMaterials,
                        ...(Array.isArray(unit?.materials) ? unit.materials : []),
                    ].filter((material, materialIndex, allMaterials) => (
                        material?.id
                        && allMaterials.findIndex((candidate) => candidate?.id === material.id) === materialIndex
                    ))

                    return {
                        label: `${topicTitle}: ${String(unit?.title || '')}`,
                        materials,
                    }
                }
            }

            return null
        },
        isSelectedCurriculumItemLinked() {
            const courseDate = this.v4Layout ? this.workspaceDate : this.selected_courseDate
            if (!courseDate?.id || !this.selectedCurriculumItem) {
                return false
            }

            return this.isCurriculumEntryFullyAdopted(courseDate, this.selectedCurriculumItem)
        },
        curriculumAssignmentOptions() {
            const curricula = Array.isArray(this.curriculumStore?.curricula) ? this.curriculumStore.curricula : []

            return curricula
                .filter((curriculum) => curriculum?.id)
                .map((curriculum) => ({
                    title: curriculum.title || `Curriculum #${curriculum.id}`,
                    value: Number(curriculum.id),
                }))
        },
        curriculumAssignedCourseDateCount() {
            const courseDates = Array.isArray(this.selected_course?.course_dates)
                ? this.selected_course.course_dates
                : []

            return courseDates.filter((courseDate) => this.courseDateAdoptedMaterials(courseDate).length > 0).length
        },
        curriculumDateAssignmentCount() {
            const courseDates = Array.isArray(this.selected_course?.course_dates)
                ? this.selected_course.course_dates
                : []

            return courseDates.reduce(
                (count, courseDate) => count + this.courseDateAdoptedMaterialGroups(courseDate).length,
                0,
            )
        },
        semesterCount() {
            return teachingSemesterCount(this.selected_course, this.selectedCourseSchema)
        },
        sem2StartDate() {
            return this.config?.selected_schoolyear?.sem_2_start || this.config?.user?.teaching_count_for_semester_2_date || null
        },
        filteredCourseDates() {
            const dates = this.selected_course?.course_dates || []
            if (this.semesterCount === 1) return dates
            const semester = Number(this.activeSemester)
            if (!semester || semester === 3) return dates
            if (!this.sem2StartDate) return dates
            return dates.filter((d) => {
                if (!d.date) return true
                if (semester === 1) return d.date < this.sem2StartDate
                if (semester === 2) return d.date >= this.sem2StartDate
                return true
            })
        },
        displayedCourseDates() {
            const dates = this.filteredCourseDates || []
            return dates
        },
        displayedCourseDatesCount() {
            return this.displayedCourseDates.length
        },
        workspaceSelectedDate() {
            const selectedId = this.selected_courseDate?.id
            return this.selected_course?.course_dates?.find((courseDate) => courseDate.id === selectedId) || null
        },
        workspaceDateOutsideSemester() {
            const selectedDate = this.workspaceSelectedDate
            if (!selectedDate || this.displayedCourseDates.some((courseDate) => courseDate.id === selectedDate.id)) {
                return null
            }

            return selectedDate
        },
        workspaceDateOptions() {
            const sortedDates = [...this.displayedCourseDates]
                .sort((first, second) => String(first.date).localeCompare(String(second.date)))
            return this.workspaceDateOutsideSemester ? [this.workspaceDateOutsideSemester, ...sortedDates] : sortedDates
        },
        workspaceDate() {
            if (!this.v4Layout) return null

            return this.workspaceSelectedDate || this.highlightedCourseDate || this.workspaceDateOptions.at(-1) || null
        },
        dateDetailRows() {
            if (!this.v4Layout) return this.displayedCourseDates

            return [...this.workspaceDateOptions]
                .sort((first, second) => String(first.date || '').localeCompare(String(second.date || '')))
        },
        assignmentOverviewRows() {
            const routeDateId = Number(this.$route?.query?.date) || null
            const selectedId = this.selected_courseDate?.id || null
            const highlightedId = routeDateId || selectedId

            return (this.dateDetailRows || []).map((courseDate) => {
                const statusKind = courseDatePlanningStatusKind(courseDate)
                const linkedUnits = curriculumUnitsForDate(this.selectedCourseCurriculumTopics, courseDate)

                return {
                    courseDate,
                    linkedUnits,
                    statusKind,
                    hasAssignments: linkedUnits.length > 0,
                    isOpenUnassigned: statusKind === 'regular' && linkedUnits.length === 0,
                    primaryActionLabel: linkedUnits.length ? 'Einheit hinzufügen' : 'Zuordnen',
                    isOutsideSemester: courseDate.id === this.workspaceDateOutsideSemester?.id,
                    isHighlighted: Boolean(highlightedId) && courseDate.id === highlightedId,
                }
            })
        },
        assignmentFilterCounts() {
            const rows = this.assignmentOverviewRows || []
            return {
                all: rows.length,
                unassigned: rows.filter((row) => row.isOpenUnassigned).length,
                assigned: rows.filter((row) => row.hasAssignments).length,
            }
        },
        filteredAssignmentOverviewRows() {
            const rows = this.assignmentOverviewRows || []
            if (this.assignmentFilter === 'unassigned') return rows.filter((row) => row.isOpenUnassigned)
            if (this.assignmentFilter === 'assigned') return rows.filter((row) => row.hasAssignments)
            return rows
        },
        assignmentEmptyMessage() {
            if (!this.dateDetailRows?.length) {
                return this.totalCourseDatesCount ? 'Keine Termine im gewählten Zeitraum.' : 'Keine Termine vorhanden.'
            }
            if (this.assignmentFilter === 'unassigned') return 'Keine offenen Termine ohne Zuordnung.'
            if (this.assignmentFilter === 'assigned') return 'Keine Termine mit Zuordnung in diesem Zeitraum.'
            return 'Keine Termine für diesen Filter.'
        },
        pickerCourseDate() {
            if (!this.unitPickerCourseDateId) return null
            return (this.selected_course?.course_dates || [])
                .find((courseDate) => Number(courseDate?.id) === Number(this.unitPickerCourseDateId)) || null
        },
        pickerLinkedUnits() {
            return curriculumUnitsForDate(this.selectedCourseCurriculumTopics, this.pickerCourseDate)
        },
        isUnitPickerBusy() {
            return Boolean(
                this.linkingCurriculumUnitKey
                || this.adoptSaving
                || this.unlinkingCurriculumAssignmentKey
                || this.deletingAdoptedId
            )
        },
        workspaceFilteredCurriculumUnits() {
            const query = String(this.curriculumUnitSearch || '').trim().toLowerCase()
            const currentDate = this.workspaceDate
            const rows = []

            for (const topic of this.selectedCourseCurriculumTopics || []) {
                for (const unit of topic.units || []) {
                    const topicTitle = String(topic.title || '')
                    const unitTitle = String(unit.title || '')
                    if (
                        query
                        && !topicTitle.toLowerCase().includes(query)
                        && !unitTitle.toLowerCase().includes(query)
                    ) {
                        continue
                    }

                    const assignments = Array.isArray(unit.assignedCourseDates) ? unit.assignedCourseDates : []
                    const currentAssignment = currentDate?.id
                        ? assignments.find((assignment) => Number(assignment.courseDateId) === Number(currentDate.id)) || null
                        : null

                    rows.push({
                        key: unit.selectionKey,
                        title: unitTitle,
                        topicTitle,
                        isExam: Boolean(unit.isExam),
                        topic,
                        unit,
                        currentAssignment,
                        otherAssignments: currentAssignment
                            ? assignments.filter((assignment) => assignment.courseDateId !== currentAssignment.courseDateId)
                            : assignments,
                    })
                }
            }

            return rows
        },
        workspaceVisibleCurriculumUnits() {
            const rows = this.workspaceFilteredCurriculumUnits
            const linked = rows.filter((row) => row.currentAssignment)
            const remaining = rows.filter((row) => !row.currentAssignment)
            const ordered = [...linked, ...remaining]

            if (this.workspaceShowAllUnits || this.curriculumUnitSearch?.trim()) return ordered

            return ordered.slice(0, Math.max(6, linked.length))
        },
        isCurriculumUnlinkDisabled() {
            return Boolean(
                this.deletingAdoptedId
                || this.unlinkingCurriculumAssignmentKey
                || this.adoptSaving
                || this.linkingCurriculumUnitKey
                || this.isEditingContent
                || this.isBusyDateUi
            )
        },
        totalCourseDatesCount() {
            return this.selected_course?.course_dates?.length || 0
        },
        generatedDates() {
            if (!this.data.from) return []

            const fromDate = parseLocalDate(this.data.from)
            if (isNaN(fromDate.getTime())) return []

            const untilDate = this.data.until ? parseLocalDate(this.data.until) : fromDate

            if (isNaN(untilDate.getTime())) return [fromDate]

            const dates = []
            const intervalDays = (this.data.interval || 1) * 7
            let current = new Date(fromDate)

            while (current <= untilDate) {
                dates.push(new Date(current))
                current.setDate(current.getDate() + intervalDays)
            }

            return dates
        },
        highlightedCourseDate() {
            const dates = [...(this.displayedCourseDates || [])]
                .filter((date) => date?.date)
                .sort((first, second) => String(first.date).localeCompare(String(second.date)))
            if (!dates.length) return null

            const today = new Date()
            today.setHours(0, 0, 0, 0)
            const todayStr = this.toDateString(today)

            const todayDate = dates.find((date) => this.normalizeDateString(date.date) === todayStr)
            if (todayDate) return todayDate

            return dates.find((date) => {
                const dateObj = parseLocalDate(date.date)
                dateObj.setHours(0, 0, 0, 0)
                return dateObj >= today
            }) || null
        },
        highlightedDateId() {
            return this.highlightedCourseDate?.id || null
        },
        isEditingContent() {
            return this.action === 'edit_course_date_content'
        },
        isSavingContent() {
            return this.saving_content_id !== null
        },
        isSavingDateMutation() {
            return this.pending_date_mutation_action !== null
        },
        isBusyDateUi() {
            return this.isSavingContent || this.isSavingDateMutation
        },
        isGridDisabled() {
            return this.isBusyDateUi || (this.action != '' && this.action != 'new_course_dates' && this.action != 'edit_course_date_content')
        },
    },

    watch: {
        show_dates(visible) {
            if (visible) this.scrollToHighlightedDate()
        },
        workspaceDate(date, previousDate) {
            if (!this.v4Layout || date?.id === previousDate?.id) return

            this.delete_date_id = null
            this.workspaceDokuOpen = false
            this.curriculumUnitSearch = ''
            this.workspaceShowAllUnits = false
            this.workspacePlanningStatus = ''
            this.unitPickerFeedbackType = 'success'
            if (!this.unitPickerOpen) this.assignmentDetailDateId = null
        },
        selected_course: {
            immediate: true,
            async handler(course) {
                if (!course) return

                await this.loadCourseWorks()
                this.scrollToHighlightedDate()
                if (this.selected_courseDate) return
                if (this.$route.query.date) return
                const highlightedId = this.highlightedDateId
                if (!highlightedId) return
                const date = (course.course_dates || []).find((d) => d.id === highlightedId)
                if (date) this.selectCourseDate(date)
            },
        },
        selectedCourseCurriculumId: {
            async handler() {
                this.selectedCurriculumItemKey = null
                await this.loadSelectedCourseCurriculumDetail()
            },
        },
        activeSemester(val) {
            if (val !== this.config?.user?.teaching_active_semester) {
                this.teachingStore.saveActiveSemester(val)
            }
            this.scrollToHighlightedDate()
        },
        'config.user.teaching_active_semester'(val) {
            if (val) this.activeSemester = Number(val) || 1
        },
        dateRangeSelection(val) {
            if (Array.isArray(val) && val.length) return
            this.dateRangeSelection = ['today']
        },
        'data.from'(val) {
            if (val && val instanceof Date) {
                this.data.from = this.toDateString(val)
            }
        },
        'data.until'(val) {
            if (val && val instanceof Date) {
                this.data.until = this.toDateString(val)
            }
        },
    },

    methods: {
        scheduledWorkIconColor,
        scrollToHighlightedDate() {
            this.$nextTick(() => {
                if (this.v4Layout) return

                setTimeout(() => {
                    const ref = this.$refs.highlightedDateItem
                    const el = this.scrollElementFromRef(ref)
                    if (el) el.scrollIntoView({ behavior: 'smooth', block: 'center', inline: 'nearest' })
                }, 150)
            })
        },
        scrollElementFromRef(ref) {
            const target = Array.isArray(ref) ? ref[0] : ref
            if (!target) return null

            return target.$el || target
        },
        weekStartKey(date) {
            if (!date) {
                return null
            }

            const parsedDate = new Date(parseLocalDate(date))
            if (Number.isNaN(parsedDate.getTime())) {
                return null
            }

            const day = parsedDate.getDay()
            const offset = day === 0 ? -6 : 1 - day
            parsedDate.setDate(parsedDate.getDate() + offset)

            return this.toDateString(parsedDate)
        },
        schoolyearWeekKeys() {
            const from = this.config?.selected_schoolyear?.from
            const until = this.config?.selected_schoolyear?.until
            if (!from || !until) {
                return []
            }

            const start = new Date(parseLocalDate(from))
            const end = new Date(parseLocalDate(until))
            if (Number.isNaN(start.getTime()) || Number.isNaN(end.getTime())) {
                return []
            }

            const cursor = new Date(parseLocalDate(start))
            const day = cursor.getDay()
            const offset = day === 0 ? -6 : 1 - day
            cursor.setDate(cursor.getDate() + offset)

            const keys = []
            while (cursor <= end) {
                keys.push(this.toDateString(cursor))
                cursor.setDate(cursor.getDate() + 7)
            }

            return keys
        },
        weekKeysForMonth(monthKey) {
            const match = String(monthKey).match(/^(\d{4})-(\d{2})$/)
            if (!match) return []

            const year = Number(match[1])
            const monthIndex = Number(match[2]) - 1
            const firstDay = new Date(year, monthIndex, 1)
            const lastDay = new Date(year, monthIndex + 1, 0)
            const cursor = new Date(firstDay)

            const day = cursor.getDay()
            const offset = day === 0 ? -6 : 1 - day
            cursor.setDate(cursor.getDate() + offset)

            const keys = []
            while (cursor <= lastDay || cursor.getDay() !== 1) {
                const weekStart = new Date(cursor)
                let weekHasMonthDay = false

                for (let dayIndex = 0; dayIndex < 7; dayIndex++) {
                    const date = new Date(cursor)
                    if (date.getFullYear() === year && date.getMonth() === monthIndex) {
                        weekHasMonthDay = true
                    }
                    cursor.setDate(cursor.getDate() + 1)
                }

                if (!weekHasMonthDay) {
                    break
                }
                keys.push(this.toDateString(weekStart))
            }

            return keys
        },
        assignmentWeekKeys(assignment, allWeekKeys) {
            if (!assignment) return []

            if (assignment.assignment_type === 'all_weeks') {
                return [...allWeekKeys]
            }

            if (assignment.assignment_type === 'weeks') {
                return [...new Set(
                    (Array.isArray(assignment.week_keys) ? assignment.week_keys : [])
                        .filter(Boolean)
                        .map((weekKey) => String(weekKey).trim())
                )]
            }

            if (assignment.assignment_type === 'month') {
                const monthKeys = (Array.isArray(assignment.month_keys) ? assignment.month_keys : [assignment.month_key])
                    .filter(Boolean)
                    .map((monthKey) => String(monthKey).trim())

                return [...new Set(monthKeys.flatMap((monthKey) => this.weekKeysForMonth(monthKey)))]
            }

            return []
        },
        curriculumEntriesForCourseDate(courseDate) {
            const weekKey = this.weekStartKey(courseDate?.date)
            const curriculum = this.selectedCourseCurriculumForContent
            if (!weekKey || !curriculum) {
                return []
            }

            const allWeekKeys = this.schoolyearWeekKeys()
            const entries = []
            const seenLabels = new Set()

            ;(Array.isArray(curriculum.topics) ? curriculum.topics : []).forEach((topic) => {
                const topicWeekKeys = this.assignmentWeekKeys(topic, allWeekKeys)
                if (topic?.title && ['all_weeks', 'month', 'weeks'].includes(topic.assignment_type) && topicWeekKeys.includes(weekKey)) {
                    const label = String(topic.title)
                    if (!seenLabels.has(label)) {
                        seenLabels.add(label)
                        entries.push({ label, hasMaterials: Array.isArray(topic.materials) && topic.materials.length > 0, materials: Array.isArray(topic.materials) ? topic.materials : [] })
                    }
                }

                ;(Array.isArray(topic?.units) ? topic.units : []).forEach((unit) => {
                    const unitWeekKeys = unit?.assignment_type === 'none'
                        ? topicWeekKeys
                        : this.assignmentWeekKeys(unit, allWeekKeys)
                    if (!unitWeekKeys.includes(weekKey) || !unit?.title) {
                        return
                    }

                    const topicPrefix = topic?.title ? `${topic.title}: ` : ''
                    const label = `${topicPrefix}${unit.title}`
                    if (!seenLabels.has(label)) {
                        seenLabels.add(label)
                        const unitHasMaterials = Array.isArray(unit.materials) && unit.materials.length > 0
                        const topicHasMaterials = Array.isArray(topic.materials) && topic.materials.length > 0
                        const materials = [
                            ...(Array.isArray(topic.materials) ? topic.materials : []),
                            ...(Array.isArray(unit.materials) ? unit.materials : []),
                        ].filter((m, i, arr) => m?.id && arr.findIndex((x) => x.id === m.id) === i)
                        entries.push({ label, hasMaterials: unitHasMaterials || topicHasMaterials, materials })
                    }
                })
            })

            return entries
        },
        async runDateMutation(action, callback, courseDateId = null) {
            if (this.isBusyDateUi) {
                return false
            }

            this.pending_date_mutation_action = action
            this.pending_date_mutation_id = courseDateId
            await this.$nextTick()

            try {
                return await callback()
            } finally {
                this.pending_date_mutation_action = null
                this.pending_date_mutation_id = null
            }
        },
        isDateMutationPending(action, courseDateId = null) {
            if (this.pending_date_mutation_action !== action) {
                return false
            }

            if (courseDateId === null) {
                return true
            }

            return String(this.pending_date_mutation_id) === String(courseDateId)
        },
        getWeekday(date) {
            if (!date) return ''
            const d = parseLocalDate(date)
            if (isNaN(d.getTime())) return ''
            return d.toLocaleDateString('de-DE', { weekday: 'short' })
        },
        formatDate(date) {
            if (!date) return ''
            const d = parseLocalDate(date)
            if (isNaN(d.getTime())) return ''
            return d.toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric' })
        },
        formatWorkspaceDate(date) {
            if (!date) return 'Termin ohne Datum'

            const parsedDate = parseLocalDate(date)
            if (Number.isNaN(parsedDate.getTime())) return 'Termin ohne Datum'

            return parsedDate.toLocaleDateString('de-AT', {
                weekday: 'long',
                day: 'numeric',
                month: 'long',
                year: 'numeric',
            })
        },
        formatCurriculumUnitAssignedDates(dates) {
            if (!Array.isArray(dates)) return ''

            return dates
                .map((date) => [this.getWeekday(date), this.formatDate(date)].filter(Boolean).join(', '))
                .filter(Boolean)
                .join(' · ')
        },
        formatCurriculumUnitAssignedDate(date) {
            return [this.getWeekday(date), this.formatDate(date)].filter(Boolean).join(', ')
        },
        curriculumUnitAssignmentKey(unit, assignment) {
            return `${unit?.selectionKey || 'unit'}:${assignment?.courseDateId || 'date'}`
        },
        async unlinkCurriculumUnitFromDate(topic, unit, assignment) {
            if (
                this.deletingAdoptedId
                || this.unlinkingCurriculumAssignmentKey
                || this.adoptSaving
                || this.linkingCurriculumUnitKey
                || this.isBusyDateUi
                || !assignment?.courseDateId
            ) {
                return false
            }

            const courseDate = (Array.isArray(this.selected_course?.course_dates)
                ? this.selected_course.course_dates
                : [])
                .find((candidate) => Number(candidate?.id) === Number(assignment.courseDateId))
            const curriculumItemTitle = `${topic?.title || ''}: ${unit?.title || ''}`
            const adoptedMaterials = this.courseDateAdoptedMaterials(courseDate)
                .filter((material) => material?.title === curriculumItemTitle)

            if (!adoptedMaterials.length) return false

            const assignmentKey = this.curriculumUnitAssignmentKey(unit, assignment)
            this.unlinkingCurriculumAssignmentKey = assignmentKey
            try {
                return Boolean(await this.deleteAdoptedMaterialGroup({
                    id: assignmentKey,
                    items: adoptedMaterials,
                }))
            } finally {
                this.unlinkingCurriculumAssignmentKey = null
            }
        },
        curriculumUnitPrependIcon(unit) {
            return unit?.isExam ? 'mdi-clipboard-text-outline' : 'mdi-circle-small'
        },
        isCurriculumAssignmentForSelectedCourseDate(assignment) {
            const selectedDate = (this.v4Layout ? this.workspaceDate : this.selected_courseDate)?.date

            return Boolean(selectedDate)
                && String(assignment?.date) === String(selectedDate)
        },
        isCurriculumUnitForSelectedCourseDate(unit) {
            return Array.isArray(unit?.assignedCourseDates)
                && unit.assignedCourseDates.some((assignment) => (
                    this.isCurriculumAssignmentForSelectedCourseDate(assignment)
                ))
        },
        async loadCourseWorks() {
            const courseId = this.selected_course?.id
            if (!courseId || !this.courseWorkStore?.index) return

            await this.courseWorkStore.index(courseId)
        },
        async loadSelectedCourseCurriculumDetail() {
            const curriculumId = this.selectedCourseCurriculumId
            if (!curriculumId || !this.curriculumStore) {
                this.selectedCurriculumDetail = null
                return
            }

            if (Number(this.selectedCurriculumDetail?.id) === Number(curriculumId)) {
                return
            }

            if (Number(this.selectedCurriculumDetailLoadingId) === Number(curriculumId)) {
                return
            }

            this.selectedCurriculumDetailLoadingId = curriculumId
            try {
                this.selectedCurriculumDetail = await this.curriculumStore.show(curriculumId)
            } finally {
                this.selectedCurriculumDetailLoadingId = null
            }
        },
        contentHtml(text) {
            if (!text) return ''
            if (text.includes('<p>') || text.includes('<br')) return text
            return text
                .split('\n')
                .map((line) => `<p>${line || '<br>'}</p>`)
                .join('')
        },
        courseDateHasContent(courseDate) {
            return !!String(courseDate?.content || '').trim()
        },
        courseDateDisplayHtml(courseDate) {
            const content = String(courseDate?.content || '').trim()
            if (!content) return ''
            const allowedTags = ['p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'ul', 'ol', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'pre', 'code', 'a', 'span', 'div', 'sub', 'sup']
            const tagPattern = allowedTags.map(t => `${t}(\\s[^>]*)?`).join('|')
            const regex = new RegExp(`<(?!\\/?(${tagPattern})\\s*\\/?>)[^>]+>`, 'gi')
            return content.replace(regex, '')
        },
        courseDateInlineContent(courseDate) {
            const content = String(courseDate?.content || '').trim()
            if (!content) {
                return ''
            }

            return content
                .replace(/<br\s*\/?>/gi, ' ')
                .replace(/<\/p>/gi, ' ')
                .replace(/<[^>]+>/g, ' ')
                .replace(/&nbsp;/gi, ' ')
                .replace(/\s+/g, ' ')
                .trim()
        },
        toDateString(date) {
            const d = parseLocalDate(date)
            const year = d.getFullYear()
            const month = String(d.getMonth() + 1).padStart(2, '0')
            const day = String(d.getDate()).padStart(2, '0')
            return `${year}-${month}-${day}`
        },
        normalizeDateString(date) {
            if (!date) return ''

            if (date instanceof Date) {
                return this.toDateString(date)
            }

            const value = String(date)
            const datePart = value.includes('T') ? value.split('T')[0] : value.slice(0, 10)
            if (/^\d{4}-\d{2}-\d{2}$/.test(datePart)) {
                return datePart
            }

            const parsedDate = parseLocalDate(value)
            if (isNaN(parsedDate.getTime())) return ''

            return this.toDateString(parsedDate)
        },
        courseGamesForDate(courseDate) {
            if (this.config?.user?.teaching_show_games === false || !Array.isArray(courseDate?.games)) return []

            return courseDate.games.map((game) => courseDateGameTitles.get(game)).filter(Boolean)
        },
        courseWorksForDate(courseDate) {
            if (!teachingWorksVisible(this.config)) return []

            const date = this.normalizeDateString(courseDate?.date)
            if (!date) return []

            return (this.courseWorks || [])
                .map((work) => this.courseWorkAssignmentForDate(work, date))
                .filter(Boolean)
        },
        courseWorkAssignmentForDate(work, date) {
            if (!work?.id || !date) return null

            if (work.is_group_work) {
                return this.groupWorkAssignmentForDate(work, date)
            }

            const groupDates = (Array.isArray(work.groups) ? work.groups : [])
                .map((group) => this.normalizeDateString(group?.date))
                .filter(Boolean)

            if (this.normalizeDateString(work.date_for_all_groups) !== date && !groupDates.includes(date)) {
                return null
            }

            return this.courseWorkAssignmentPayload(work, 'Einzelarbeit')
        },
        groupWorkAssignmentForDate(work, date) {
            const groups = Array.isArray(work.groups) ? work.groups : []
            const matchingGroupIndexes = []
            const fallbackDate = this.normalizeDateString(work.date_for_all_groups)
            const hasExplicitGroupDates = groups.some((group) => this.normalizeDateString(group?.date))

            groups.forEach((group, index) => {
                const groupDate = this.normalizeDateString(group?.date) || fallbackDate
                if (groupDate === date) {
                    matchingGroupIndexes.push(index + 1)
                }
            })

            if (!matchingGroupIndexes.length && (hasExplicitGroupDates || fallbackDate !== date)) {
                return null
            }

            const totalGroups = groups.length
            const suffix = matchingGroupIndexes.length && matchingGroupIndexes.length < totalGroups
                ? `Gr. ${matchingGroupIndexes.join(', ')}`
                : 'alle Gruppen'

            return this.courseWorkAssignmentPayload(work, suffix, true)
        },
        courseWorkAssignmentPayload(work, suffix, isGroupWork = false) {
            const type = String(work.type || 'Arbeit').trim()
            const title = String(work.title || '').trim()
            const baseLabel = title ? `${type}: ${title}` : type
            const label = suffix ? `${baseLabel} (${suffix})` : baseLabel

            return {
                id: work.id,
                key: `${work.id}-${suffix || 'work'}`,
                label,
                title: label,
                isGroupWork,
                type,
            }
        },
        openCourseWork(workAssignment) {
            if (this.v4Layout && (this.isEditingContent || this.isBusyDateUi)) return

            const work = (this.courseWorks || []).find((courseWork) => String(courseWork.id) === String(workAssignment?.id))
            if (!work) return

            this.selected_courseWork = work
            this.show_works = true
            this.show_dates = false

            const query = {
                ...this.$route.query,
                panel: 'works',
                work: String(work.id),
                return_panel: 'dates',
            }
            if (this.v4Layout && this.workspaceDate?.id) query.date = String(this.workspaceDate.id)
            this.$router.replace({ query }).catch(() => {})
        },
        async openCurriculumAssignmentDialog() {
            this.curriculumAssignmentSelectionId = null
            this.curriculumAssignmentDialogOpen = true
            this.curriculumAssignmentLoading = true
            try {
                await this.curriculumStore.index({
                    page: 1,
                    perPage: 250,
                })
            } finally {
                this.curriculumAssignmentLoading = false
            }
        },
        cancelCurriculumAssignment() {
            this.curriculumAssignmentDialogOpen = false
            this.curriculumAssignmentSelectionId = null
        },
        async saveCurriculumAssignment() {
            const curriculumId = Number(this.curriculumAssignmentSelectionId)
            if (!this.selected_course?.id || !Number.isFinite(curriculumId) || curriculumId <= 0) {
                return
            }

            this.curriculumAssignmentSaving = true
            try {
                const updatedCourse = await this.courseStore.update({
                    ...this.selected_course,
                    teaching_curriculum_id: curriculumId,
                })
                if (!updatedCourse) {
                    return
                }

                await this.courseStore.refreshCourseById(this.selected_course.id)
                this.curriculumAssignmentDialogOpen = false
                this.curriculumAssignmentSelectionId = null
            } finally {
                this.curriculumAssignmentSaving = false
            }
        },
        openCurriculumRemovalDialog() {
            this.curriculumRemovalDialogOpen = true
        },
        cancelCurriculumRemoval() {
            if (this.curriculumRemovalSaving) return

            this.curriculumRemovalDialogOpen = false
        },
        async confirmCurriculumRemoval() {
            const courseId = Number(this.selected_course?.id)
            if (!Number.isFinite(courseId) || courseId <= 0) return

            this.curriculumRemovalSaving = true
            try {
                await axios.delete(`/api/admin/teaching/courses/${courseId}/curriculum`)
                await this.courseStore.refreshCourseById(courseId)
                this.selectedCurriculumDetail = null
                this.selectedCurriculumDetailLoadingId = null
                this.selectedCurriculumItemKey = null
                this.curriculumRemovalDialogOpen = false
            } finally {
                this.curriculumRemovalSaving = false
            }
        },
        setFromDate(dateStr) {
            if (!dateStr) return
            this.data.from = this.toDateString(dateStr)
        },
        setUntilDate(dateStr) {
            if (!dateStr) return
            this.data.until = this.toDateString(dateStr)
        },
        getSem1End() {
            if (!this.config?.selected_schoolyear?.sem_2_start) return null
            const sem2Start = parseLocalDate(this.config.selected_schoolyear.sem_2_start)
            sem2Start.setDate(sem2Start.getDate() - 8)
            return sem2Start
        },
        newDates() {
            this.action = 'new_course_dates'
        },
        abortNewCourseDates() {
            if (this.isBusyDateUi) return
            this.action = ''
        },
        async createDates(data) {
            if (!this.$refs.form.validate()) return

            await this.runDateMutation('create-dates', async () => {
                data.course_id = this.selected_course.id
                await this.courseDateStore.store(data)
                await this.courseStore.index()

                this.data = { from: '', until: '', interval: 1, hours: [] }
                this.action = ''
            })
        },
        async deleteDate(courseDate) {
            await this.runDateMutation('delete-date', async () => {
                await this.courseDateStore.destroy(courseDate.id)
                await this.courseStore.index()
                if (this.selected_courseDate?.id === courseDate.id) {
                    this.selected_courseDate = null
                }
                this.delete_date_id = null
            }, courseDate.id)
        },
        async confirmDeleteAllDates() {
            const courseId = this.selected_course?.id
            if (!courseId) return

            const deleted = await this.runDateMutation('delete-all-dates', async () => {
                const success = await this.courseDateStore.destroyAll(courseId)
                if (!success) return false

                this.selected_courseDate = null
                this.delete_date_id = null
                await this.courseStore.index()

                return true
            })

            if (deleted) {
                this.deleteAllDatesDialogOpen = false
            }
        },
        hasStatus(courseDate, status) {
            return Array.isArray(courseDate.status) && courseDate.status.includes(status)
        },
        isDateToday(courseDate) {
            if (!courseDate?.date) return false
            const today = new Date()
            today.setHours(0, 0, 0, 0)
            return courseDate.date === this.toDateString(today)
        },
        courseDateRowMarkingColor(courseDate) {
            const entryDefinitions = this.selected_course?.teaching_entry_area?.entry_definitions
            if (!Array.isArray(entryDefinitions)) return null

            const markedDefinitionsByType = new Map(
                entryDefinitions
                    .filter((definition) => (
                        definition?.category === 'Benotung'
                        && definition.has_table_marking
                        && tableMarkingColors.has(definition.table_marking_color)
                    ))
                    .map((definition) => [String(definition.short_name || ''), definition.table_marking_color])
            )

            const markedWork = this.courseWorksForDate(courseDate)
                .find((work) => markedDefinitionsByType.has(String(work?.type || '')))

            return markedWork ? markedDefinitionsByType.get(String(markedWork.type)) : null
        },
        courseDateRowClass(courseDate) {
            const classes = []
            if (this.hasStatus(courseDate, 'pruefung')) classes.push('course-date-row--exam')
            if (this.hasStatus(courseDate, 'free')) classes.push('course-date-row--free')
            if (this.hasStatus(courseDate, 'entfaellt')) classes.push('course-date-row--entfaellt')
            if (this.selected_courseDate?.id === courseDate.id) classes.push('course-date-row--selected')
            if (this.highlightedDateId === courseDate.id && this.isDateToday(courseDate)) {
                classes.push('course-date-row--today')
            }
            const markingColor = this.courseDateRowMarkingColor(courseDate)
            if (markingColor) classes.push(`course-date-row--marked-${markingColor}`)
            return classes
        },
        courseDateHighlightStyle(courseDate, index) {
            if (this.selected_courseDate?.id === courseDate.id) {
                return {}
            }
            if (this.highlightedDateId === courseDate.id && !this.isDateToday(courseDate)) {
                return index % 2 === 1 ? { backgroundColor: '#f5f5f5' } : {}
            }
            if (this.highlightedDateId === courseDate.id) {
                if (this.isDateToday(courseDate)) {
                    return { backgroundColor: '#bbdefb', borderColor: '#1565c0' }
                }
                return { backgroundColor: '#e3f2fd', borderColor: '#1976d2' }
            }
            if (index % 2 === 1) {
                return { backgroundColor: '#f5f5f5' }
            }
            return {}
        },
        selectCourseDate(courseDate) {
            if (this.isBusyDateUi || (this.v4Layout && (this.isEditingContent || this.linkingCurriculumUnitKey))) return
            if (!courseDate) return
            if (this.selected_courseDate?.id === courseDate.id) {
                if (this.v4Layout) return

                this.selected_courseDate = null
                const query = { ...this.$route.query }
                delete query.date
                this.$router.replace({ query }).catch(() => {})
                return
            }
            this.selected_courseDate = courseDate
            const query = { ...this.$route.query, date: String(courseDate.id) }
            this.$router.replace({ query }).catch(() => {})
        },
        selectWorkspaceSemester(semester) {
            if (this.isEditingContent || this.isBusyDateUi || this.linkingCurriculumUnitKey || semester === this.activeSemester) return

            if (this.unitPickerOpen) this.closeUnitPicker()
            this.assignmentDetailDateId = null
            this.activeSemester = semester
            if (this.workspaceDateOutsideSemester) this.clearDateAndCurriculumSelection()
        },
        selectCurriculumItem(selectionKey) {
            this.selectedCurriculumItemKey = this.selectedCurriculumItemKey === selectionKey
                ? null
                : selectionKey
        },
        clearDateAndCurriculumSelection() {
            this.selected_courseDate = null
            this.selectedCurriculumItemKey = null

            const query = { ...this.$route.query }
            delete query.date
            this.$router.replace({ query }).catch(() => {})
        },
        isAssignmentPrimaryDisabled(courseDate) {
            return !this.selectedCourseCurriculumId || this.isCurriculumUnitLinkDisabled(courseDate)
        },
        openUnitPicker(courseDate, event = null) {
            if (!courseDate?.id || this.isBusyDateUi || this.isEditingContent || this.linkingCurriculumUnitKey) return

            this._unitPickerTriggerEl = event?.currentTarget || null
            this.unitPickerCourseDateId = courseDate.id
            this.unitPickerOpen = true
            this.curriculumUnitSearch = ''
            this.workspaceShowAllUnits = false
            this.workspacePlanningStatus = ''
            this.unitPickerFeedbackType = 'success'
            this.assignmentDetailDateId = null
            this.selectCourseDate(courseDate)
        },
        closeUnitPicker() {
            if (this.isUnitPickerBusy) return

            this.unitPickerOpen = false
        },
        restoreUnitPickerFocus() {
            this.unitPickerCourseDateId = null
            this.curriculumUnitSearch = ''
            const trigger = this._unitPickerTriggerEl
            this._unitPickerTriggerEl = null
            if (trigger?.isConnected && !trigger.disabled) {
                trigger.focus()
            } else {
                this.$refs.assignmentFilters?.querySelector('[aria-pressed="true"]')?.focus()
            }
        },
        toggleAssignmentDetails(courseDate) {
            if (!courseDate?.id) return
            if (this.assignmentDetailDateId === courseDate.id) {
                this.closeAssignmentDetails(courseDate)
                return
            }
            if (this.isEditingContent && this.editing_content_id !== courseDate.id) return

            this.assignmentDetailDateId = courseDate.id
            this.selectCourseDate(courseDate)
        },
        closeAssignmentDetails(courseDate) {
            if (this.editing_content_id === courseDate?.id) return
            if (this.assignmentDetailDateId === courseDate?.id) this.assignmentDetailDateId = null
        },
        curriculumUnitAssignmentForDate(unit, courseDate) {
            if (!unit || !courseDate?.id || !Array.isArray(unit.assignedCourseDates)) return null
            return unit.assignedCourseDates.find((item) => Number(item.courseDateId) === Number(courseDate.id)) || null
        },
        async unlinkUnitFromPicker(topic, unit, assignment) {
            if (this.isCurriculumUnlinkDisabled || !assignment?.courseDateId) return false

            this.workspacePlanningStatus = ''
            const unlinked = await this.unlinkCurriculumUnitFromDate(topic, unit, assignment)
            this.unitPickerFeedbackType = unlinked ? 'success' : 'error'
            this.workspacePlanningStatus = unlinked
                ? `${unit?.title || 'Die Einheit'} wurde von diesem Termin gelöst.`
                : 'Die Verknüpfung konnte nicht gelöst werden.'
            return unlinked
        },
        isWorkspaceDokuOpen(courseDate) {
            if (!courseDate?.id) return false
            return Boolean(this.workspaceDokuOpen) || this.editing_content_id === courseDate.id
        },
        toggleWorkspaceDoku(courseDate) {
            if (!courseDate?.id || this.editing_content_id === courseDate.id) return
            this.workspaceDokuOpen = !this.workspaceDokuOpen
        },
        startWorkspaceContentEdit(courseDate) {
            if (!courseDate?.id || this.isBusyDateUi) return
            if (this.isEditingContent && this.editing_content_id !== courseDate.id) return

            this.workspaceDokuOpen = true
            this.startEditContent(courseDate)
        },
        curriculumAdoptEntryForUnit(unitSelectionKey) {
            if (!unitSelectionKey) return null

            const topics = Array.isArray(this.selectedCourseCurriculumForContent?.topics)
                ? this.selectedCourseCurriculumForContent.topics
                : []

            for (const [topicIndex, topic] of topics.entries()) {
                const topicTitle = topic?.title ? String(topic.title) : `Thema ${topicIndex + 1}`
                const titledUnits = (Array.isArray(topic?.units) ? topic.units : [])
                    .filter((unit) => unit?.title)
                const topicMaterials = Array.isArray(topic?.materials) ? topic.materials : []

                for (const [unitIndex, unit] of titledUnits.entries()) {
                    const selectionKey = `unit:${topic?.id || topicIndex}:${unit.id || unitIndex}`
                    if (selectionKey !== unitSelectionKey) continue

                    const unitMaterials = Array.isArray(unit?.materials) ? unit.materials : []
                    const materials = [...topicMaterials, ...unitMaterials].filter((material, materialIndex, all) => (
                        material?.id && all.findIndex((candidate) => candidate?.id === material.id) === materialIndex
                    ))

                    return {
                        label: `${topicTitle}: ${String(unit.title)}`,
                        materials,
                    }
                }
            }

            return null
        },
        isCurriculumUnitLinkPending(courseDate, unitSelectionKey) {
            return this.linkingCurriculumUnitKey === `${courseDate?.id}:${unitSelectionKey}`
        },
        isCurriculumUnitLinkDisabled(courseDate) {
            return Boolean(
                !this.curriculaEnabled
                || !courseDate?.id
                || this.linkingCurriculumUnitKey
                || this.connectingCurriculumItem
                || this.adoptSaving
                || this.deletingAdoptedId
                || this.unlinkingCurriculumAssignmentKey
                || this.isEditingContent
                || this.isBusyDateUi
            )
        },
        async linkCurriculumUnitToDate(courseDate, unitSelectionKey) {
            if (this.isCurriculumUnitLinkDisabled(courseDate) || !unitSelectionKey) return false

            const courseDates = Array.isArray(this.selected_course?.course_dates) ? this.selected_course.course_dates : []
            const targetDate = courseDates.find((candidate) => Number(candidate?.id) === Number(courseDate.id))
            if (!targetDate) return false

            const entry = this.curriculumAdoptEntryForUnit(unitSelectionKey)
            if (!entry?.label) return false

            const alreadyLinked = this.courseDateAdoptedMaterials(targetDate)
                .some((material) => material?.title === entry.label)
            if (alreadyLinked) return false

            this.linkingCurriculumUnitKey = `${targetDate.id}:${unitSelectionKey}`
            this.workspacePlanningStatus = ''
            this.unitPickerFeedbackType = 'success'
            try {
                await this.openAdoptDialog(targetDate, entry)
                const adopted = await this.confirmAdopt()
                if (adopted === false) {
                    this.unitPickerFeedbackType = 'error'
                    this.workspacePlanningStatus = `Verknüpfung von „${entry.label}“ konnte nicht gespeichert werden.`
                    return false
                }

                this.syncSelectedCourseDateFromCourse()
                this.workspacePlanningStatus = `${entry.label} wurde mit ${this.formatDate(targetDate.date)} verknüpft.`
                notifyCourseDates(this.workspacePlanningStatus, 'success')
                return true
            } catch (error) {
                if (this.adoptDialogOpen) this.closeAdoptDialog()
                this.unitPickerFeedbackType = 'error'
                this.workspacePlanningStatus = `Verknüpfung von „${entry.label}“ konnte nicht gespeichert werden.`
                notifyCourseDates(
                    error?.response?.data?.message || this.workspacePlanningStatus,
                    'error',
                    error?.response?.status,
                )
                return false
            } finally {
                this.linkingCurriculumUnitKey = null
            }
        },
        async linkSelectedDateAndCurriculumItem() {
            const courseDate = this.v4Layout ? this.workspaceDate : this.selected_courseDate
            if (
                this.connectingCurriculumItem
                || this.linkingCurriculumUnitKey
                || !courseDate?.id
                || !this.selectedCurriculumItem
                || this.isSelectedCurriculumItemLinked
                || (this.v4Layout && (this.isEditingContent || this.isBusyDateUi))
            ) {
                return
            }

            this.connectingCurriculumItem = true
            try {
                await this.openAdoptDialog(courseDate, this.selectedCurriculumItem)
                const adopted = await this.confirmAdopt()
                if (adopted !== false) {
                    this.syncSelectedCourseDateFromCourse()
                }
            } catch (error) {
                notifyCourseDates(
                    error?.response?.data?.message || 'Die Verknüpfung konnte nicht gespeichert werden.',
                    'error',
                    error?.response?.status,
                )
            } finally {
                this.connectingCurriculumItem = false
            }
        },
        syncSelectedCourseDateFromCourse() {
            const selectedCourseDateId = Number(this.selected_courseDate?.id)
            if (!Number.isFinite(selectedCourseDateId)) {
                return
            }

            const refreshedCourseDate = (Array.isArray(this.selected_course?.course_dates)
                ? this.selected_course.course_dates
                : [])
                .find((courseDate) => Number(courseDate?.id) === selectedCourseDateId)

            if (refreshedCourseDate) {
                this.selected_courseDate = refreshedCourseDate
            }
        },
        async toggleStatus(courseDate, status) {
            const userStatuses = ['pruefung', 'entfaellt']
            if (!userStatuses.includes(status)) return
            const currentStatus = Array.isArray(courseDate.status) ? [...courseDate.status] : []
            const newStatus = currentStatus.filter((item) => userStatuses.includes(item))
            const index = newStatus.indexOf(status)
            if (index === -1) {
                newStatus.push(status)
            } else {
                newStatus.splice(index, 1)
            }
            await this.runDateMutation('toggle-status', async () => {
                await this.courseDateStore.updateStatus(courseDate.id, newStatus)
                await this.courseStore.index()
            }, courseDate.id)
        },
        toggleContents() {
            this.show_contents = !this.show_contents
            if (!this.show_contents) {
                this.editing_content_id = null
            }
            if (this.show_contents) {
                this.expanded_content_ids = []
            } else {
                this.collapsed_content_ids = []
            }
        },
        toggleContentLine(courseDateId) {
            if (this.show_contents) {
                if (this.collapsed_content_ids.includes(courseDateId)) {
                    this.collapsed_content_ids = this.collapsed_content_ids.filter((id) => id !== courseDateId)
                } else {
                    this.collapsed_content_ids = [...this.collapsed_content_ids, courseDateId]
                }
                return
            }
            if (this.expanded_content_ids.includes(courseDateId)) {
                this.expanded_content_ids = this.expanded_content_ids.filter((id) => id !== courseDateId)
            } else {
                this.expanded_content_ids = [...this.expanded_content_ids, courseDateId]
            }
        },
        isContentVisible(courseDateId) {
            if (this.editing_content_id === courseDateId) return true
            if (this.show_contents) {
                return !this.collapsed_content_ids.includes(courseDateId)
            }
            return this.expanded_content_ids.includes(courseDateId)
        },
        startEditContent(courseDate) {
            if (this.isSavingContent) return
            if (this.action && this.action !== 'edit_course_date_content') return
            if (this.v4Layout) this.delete_date_id = null
            this.action = 'edit_course_date_content'
            this.editing_content_id = courseDate.id
            this.content_drafts = {
                ...this.content_drafts,
                [courseDate.id]: courseDate.content || '',
            }
            this.$nextTick(() => {
                this.focusContentField(courseDate.id)
            })
        },
        cancelEditContent(courseDate) {
            if (this.isSavingContent) return
            this.editing_content_id = null
            this.content_drafts = {
                ...this.content_drafts,
                [courseDate.id]: courseDate.content || '',
            }
            this.action = ''
        },
        async saveContent(courseDate) {
            if (this.isBusyDateUi) return
            this.saving_content_id = courseDate.id
            await this.$nextTick()

            const content = this.content_drafts[courseDate.id] ?? ''
            const payload = {
                id: courseDate.id,
                date: courseDate.date,
                content,
            }

            try {
                const result = await this.courseDateStore.update(payload)
                if (result) {
                    await this.courseStore.index()
                    this.editing_content_id = null
                    if (this.show_contents) {
                        this.collapsed_content_ids = this.collapsed_content_ids.filter((id) => id !== courseDate.id)
                    } else if (!this.expanded_content_ids.includes(courseDate.id)) {
                        this.expanded_content_ids = [...this.expanded_content_ids, courseDate.id]
                    }
                    this.action = ''
                }
            } finally {
                this.saving_content_id = null
            }
        },
        focusContentField(courseDateId) {
            const ref = this.$refs[`contentField-${courseDateId}`]
            const field = Array.isArray(ref) ? ref[0] : ref
            if (field?.focus) {
                field.focus()
                return
            }
            const el = field?.$el || field
            const prose = el?.querySelector?.('.ProseMirror')
            if (prose) {
                prose.focus()
                return
            }
            const textarea = el?.querySelector?.('textarea')
            if (textarea) textarea.focus()
        },
        async toggleAttachmentVisibility(attachment) {
            if (!attachment?.id || this.togglingVisibilityId) return
            this.togglingVisibilityId = attachment.id
            try {
                const { data } = await axios.post(`/api/admin/teaching/course_date_materials/attachments/${attachment.id}/toggle-visibility`)
                attachment.student_visible = data.student_visible
            } catch {
            } finally {
                this.togglingVisibilityId = null
            }
        },
        async deleteAdoptedMaterial(adopted) {
            if (!adopted?.id || this.deletingAdoptedId) return false
            this.deletingAdoptedId = adopted.id
            try {
                await axios.delete(`/api/admin/teaching/course_date_materials/${adopted.id}`)
                await this.courseStore.index()
                this.syncSelectedCourseDateFromCourse()
                return true
            } catch (error) {
                notifyCourseDates(
                    error?.response?.data?.message || 'Die Verknüpfung konnte nicht gelöst werden.',
                    'error',
                    error?.response?.status,
                )
                return false
            } finally {
                this.deletingAdoptedId = null
            }
        },
        async deleteAdoptedMaterialGroup(materialGroup) {
            const adoptedMaterials = Array.isArray(materialGroup?.items) ? materialGroup.items : [materialGroup].filter(Boolean)
            if (!adoptedMaterials.length || this.deletingAdoptedId) return false
            if (adoptedMaterials.length === 1) {
                return await this.deleteAdoptedMaterial(adoptedMaterials[0])
            }

            this.deletingAdoptedId = materialGroup.id
            try {
                for (const adopted of adoptedMaterials) {
                    if (adopted?.id) {
                        await axios.delete(`/api/admin/teaching/course_date_materials/${adopted.id}`)
                    }
                }
                await this.courseStore.index()
                this.syncSelectedCourseDateFromCourse()
                return true
            } catch (error) {
                notifyCourseDates(
                    error?.response?.data?.message || 'Die Verknüpfung konnte nicht gelöst werden.',
                    'error',
                    error?.response?.status,
                )
                return false
            } finally {
                this.deletingAdoptedId = null
            }
        },
        adoptedAttachmentVisibilityCounts(adopted) {
            const atts = adopted?.attachments || []
            const total = atts.length
            const visible = atts.filter((a) => a.student_visible).length
            return { total, visible }
        },
        adoptedAttachmentVisibilityIcon(adopted) {
            const { total, visible } = this.adoptedAttachmentVisibilityCounts(adopted)
            if (visible === 0) return 'mdi-eye-off'
            if (visible === total) return 'mdi-eye'
            return 'mdi-eye-outline'
        },
        adoptedAttachmentVisibilityColor(adopted) {
            const { total, visible } = this.adoptedAttachmentVisibilityCounts(adopted)
            if (visible === 0) return 'grey'
            if (visible === total) return 'success'
            return 'warning'
        },
        adoptedAttachmentVisibilityTitle(adopted) {
            const { total, visible } = this.adoptedAttachmentVisibilityCounts(adopted)
            if (visible === 0) return `Keine Anhänge freigegeben (${total})`
            if (visible === total) return `Alle ${total} Anhänge freigegeben`
            return `${visible} von ${total} Anhängen freigegeben`
        },
        courseDateAdoptedMaterials(courseDate) {
            if (this.curriculaEnabled === false) return []
            return Array.isArray(courseDate?.adopted_materials) ? courseDate.adopted_materials : []
        },
        adoptedMaterialDisplayTitle(adopted) {
            return adopted?.material_title
                || [adopted?.subject, adopted?.area, adopted?.unit].filter(Boolean).join(' - ')
                || adopted?.unit
                || adopted?.type
                || adopted?.title
                || 'Material'
        },
        courseDateAdoptedMaterialGroups(courseDate) {
            const groups = []
            const groupMap = new Map()

            this.courseDateAdoptedMaterials(courseDate).forEach((adopted, adoptedIndex) => {
                const curriculumTitle = adopted?.title || 'Übernommen'
                const curriculumKey = curriculumTitle || `curriculum-${adoptedIndex}`
                let group = groupMap.get(curriculumKey)
                if (!group) {
                    group = {
                        key: String(curriculumKey),
                        title: curriculumTitle,
                        materials: [],
                        materialMap: new Map(),
                    }
                    groupMap.set(curriculumKey, group)
                    groups.push(group)
                }

                const materialTitle = this.adoptedMaterialDisplayTitle(adopted)
                const materialKey = adopted?.source_material_card_id
                    ? `source-${adopted.source_material_card_id}`
                    : `adopted-${adopted?.id || adoptedIndex}`
                let material = group.materialMap.get(materialKey)
                if (!material) {
                    material = {
                        id: materialKey,
                        title: materialTitle,
                        curriculum_title: curriculumTitle,
                        type: adopted?.type,
                        items: [],
                        attachments: [],
                    }
                    group.materialMap.set(materialKey, material)
                    group.materials.push(material)
                }

                material.items.push(adopted)
                material.attachments.push(...(Array.isArray(adopted?.attachments) ? adopted.attachments : []))
            })

            return groups.map((group) => ({
                key: group.key,
                title: group.title,
                duplicateSingleMaterial: group.materials.length === 1 && group.materials[0].title === group.title,
                materials: group.materials,
            }))
        },
        isCurriculumEntryFullyAdopted(courseDate, entry) {
            const adopted = this.courseDateAdoptedMaterials(courseDate)
            if (!adopted.some((a) => a.title === entry.label)) return false
            const entryMaterials = (entry.materials || []).filter((m) => m?.id)
            if (!entryMaterials.length) return true
            return entryMaterials.every((material) => this.isMaterialFullyAdopted(courseDate, material))
        },
        adoptedSourceMaterialIds(courseDate) {
            return new Set(this.courseDateAdoptedMaterials(courseDate)
                .map((a) => Number(a.source_material_card_id))
                .filter((id) => Number.isFinite(id) && id > 0))
        },
        adoptedSourceAttachmentIds(courseDate, materialId = null) {
            const normalizedMaterialId = materialId === null || materialId === undefined ? null : Number(materialId)

            return new Set(this.courseDateAdoptedMaterials(courseDate)
                .filter((material) => normalizedMaterialId === null || Number(material?.source_material_card_id) === normalizedMaterialId)
                .flatMap((material) => Array.isArray(material?.attachments) ? material.attachments : [])
                .map((attachment) => Number(attachment?.source_material_card_attachment_id))
                .filter((id) => Number.isFinite(id) && id > 0))
        },
        adoptedAttachmentCountForSource(courseDate, materialId) {
            const normalizedMaterialId = Number(materialId)

            return this.courseDateAdoptedMaterials(courseDate)
                .filter((material) => Number(material?.source_material_card_id) === normalizedMaterialId)
                .reduce((count, material) => count + (Array.isArray(material?.attachments) ? material.attachments.length : 0), 0)
        },
        requiredAttachmentIdsForMaterial(material) {
            const card = this.adoptDialogMaterialCard?.(material?.id) || material
            if (Array.isArray(card?.attachments)) {
                return this.adoptableAttachmentIds(card).map((id) => Number(id))
            }

            const expectedAttachmentCount = Number(material?.attachments_count || 0)
            return expectedAttachmentCount > 0 ? null : []
        },
        missingAdoptableAttachmentIds(courseDate, material) {
            const requiredAttachmentIds = this.requiredAttachmentIdsForMaterial(material)
            if (!Array.isArray(requiredAttachmentIds)) return null

            const adoptedAttachmentIds = this.adoptedSourceAttachmentIds(courseDate, material?.id)
            return requiredAttachmentIds.filter((id) => !adoptedAttachmentIds.has(Number(id)))
        },
        isMaterialFullyAdopted(courseDate, material) {
            const materialId = Number(material?.id)
            if (!Number.isFinite(materialId) || materialId <= 0) return false
            if (!this.adoptedSourceMaterialIds(courseDate).has(materialId)) return false

            const missingAttachmentIds = this.missingAdoptableAttachmentIds(courseDate, material)
            if (Array.isArray(missingAttachmentIds)) return missingAttachmentIds.length === 0

            const expectedAttachmentCount = Number(material?.attachments_count || 0)
            if (!Number.isFinite(expectedAttachmentCount) || expectedAttachmentCount <= 0) return true

            const knownAdoptedAttachmentCount = this.adoptedSourceAttachmentIds(courseDate, materialId).size
            if (knownAdoptedAttachmentCount > 0) return knownAdoptedAttachmentCount >= expectedAttachmentCount

            return this.adoptedAttachmentCountForSource(courseDate, materialId) >= expectedAttachmentCount
        },
        openAdoptedMaterialOverview(adopted) {
            if (!adopted?.attachments?.length) return
            this.materialOverlayEntry = { label: adopted.curriculum_title || adopted.title }
            this.materialOverlayCards = [adopted]
            this.materialOverlayLoading = false
            this.materialOverlayIsAdopted = true
            this.materialOverlayOpen = true
        },
        async openAdoptDialog(courseDate, entry) {
            this.adoptDialogCourseDate = courseDate
            this.adoptDialogEntry = entry
            this.adoptDialogText = entry.label || ''
            this.adoptDialogMaterialCards = []
            this.adoptDialogSelectedAttachmentIdsByMaterial = {}
            this.adoptDialogSelectedMaterialIds = (entry.materials || [])
                .filter((material) => material?.id && !this.isMaterialFullyAdopted(courseDate, material))
                .map((material) => material.id)
            this.adoptDialogOpen = true
            await this.loadAdoptDialogMaterialCards()
        },
        closeAdoptDialog() {
            this.adoptDialogOpen = false
            this.adoptDialogCourseDate = null
            this.adoptDialogEntry = null
            this.adoptDialogText = ''
            this.adoptDialogSelectedMaterialIds = []
            this.adoptDialogMaterialCards = []
            this.adoptDialogMaterialLoading = false
            this.adoptDialogSelectedAttachmentIdsByMaterial = {}
        },
        async loadAdoptDialogMaterialCards() {
            const materials = Array.isArray(this.adoptDialogEntry?.materials) ? this.adoptDialogEntry.materials : []
            const curriculumId = this.selectedCourseCurriculumId
            if (!materials.length || !curriculumId) return

            this.adoptDialogMaterialLoading = true
            try {
                const cards = []
                for (const material of materials) {
                    try {
                        const res = await axios.get(`/api/admin/teaching/curricula/${curriculumId}/materials/cards/${material.id}`)
                        const card = res.data?.data
                        if (card) {
                            cards.push(card)
                        }
                    } catch {
                        cards.push({ ...material })
                    }
                }
                this.adoptDialogMaterialCards = cards
                materials.forEach((material) => {
                    const detailedMaterial = this.adoptDialogMaterialCard(material.id) || material
                    const missingAttachmentIds = this.missingAdoptableAttachmentIds(this.adoptDialogCourseDate, detailedMaterial)
                    this.adoptDialogSelectedAttachmentIdsByMaterial[material.id] = Array.isArray(missingAttachmentIds)
                        ? missingAttachmentIds
                        : this.adoptableAttachmentIds(detailedMaterial)
                })
                this.adoptDialogSelectedMaterialIds = materials
                    .filter((material) => material?.id && !this.isMaterialFullyAdopted(this.adoptDialogCourseDate, this.adoptDialogMaterialCard(material.id) || material))
                    .map((material) => material.id)
            } finally {
                this.adoptDialogMaterialLoading = false
            }
        },
        adoptDialogMaterialCard(materialId) {
            return this.adoptDialogMaterialCards.find((card) => Number(card?.id) === Number(materialId)) || null
        },
        adoptDialogMaterialAttachments(material) {
            const card = this.adoptDialogMaterialCard(material?.id)

            return (Array.isArray(card?.attachments) ? card.attachments : [])
                .filter((attachment) => attachment?.attachment_type === 'file')
        },
        adoptableAttachmentIds(material) {
            return (Array.isArray(material?.attachments) ? material.attachments : [])
                .filter((attachment) => attachment?.attachment_type === 'file' && attachment?.id)
                .map((attachment) => attachment.id)
        },
        isAdoptDialogMaterialSelected(materialId) {
            return this.adoptDialogSelectedMaterialIds.some((id) => Number(id) === Number(materialId))
        },
        isAdoptDialogMaterialFullyAdopted(material) {
            return this.isMaterialFullyAdopted(this.adoptDialogCourseDate, this.adoptDialogMaterialCard(material?.id) || material)
        },
        async confirmAdopt() {
            const courseDate = this.adoptDialogCourseDate
            const entry = this.adoptDialogEntry
            const text = this.adoptDialogText.trim()
            if (this.adoptSaving || !courseDate?.id || !text) return false

            this.adoptSaving = true
            try {
                const materialCardIds = this.adoptDialogSelectedMaterialIds
                    .filter((id) => id && Number(id) > 0)
                const materialAttachmentIds = materialCardIds.reduce((selectedAttachments, materialId) => {
                    if (Object.prototype.hasOwnProperty.call(this.adoptDialogSelectedAttachmentIdsByMaterial, materialId)) {
                        selectedAttachments[materialId] = (this.adoptDialogSelectedAttachmentIdsByMaterial[materialId] || [])
                            .filter((id) => id && Number(id) > 0)
                    }

                    return selectedAttachments
                }, {})

                await axios.post(`/api/admin/teaching/course_dates/${courseDate.id}/adopt-curriculum-content`, {
                    content: text,
                    material_card_ids: materialCardIds,
                    material_attachment_ids: materialAttachmentIds,
                })
                await this.courseStore.index()
                this.closeAdoptDialog()
                return true
            } catch (error) {
                notifyCourseDates(
                    error?.response?.data?.message || 'Die Verknüpfung konnte nicht gespeichert werden.',
                    'error',
                    error?.response?.status,
                )
                this.closeAdoptDialog()
                return false
            } finally {
                this.adoptSaving = false
            }
        },
        async openMaterialOverview(entry) {
            if (!entry?.materials?.length) return
            this.materialOverlayEntry = entry
            this.materialOverlayCards = []
            this.materialOverlayLoading = true
            this.materialOverlayOpen = true

            const curriculumId = this.selectedCourseCurriculumId
            if (!curriculumId) {
                this.materialOverlayCards = entry.materials.map((m) => ({ ...m, attachments: [] }))
                this.materialOverlayLoading = false
                return
            }

            const cards = []
            for (const material of entry.materials) {
                try {
                    const res = await axios.get(`/api/admin/teaching/curricula/${curriculumId}/materials/cards/${material.id}`)
                    const card = res.data?.data
                    if (card) {
                        cards.push(card)
                    }
                } catch {
                    cards.push({ ...material, attachments: [] })
                }
            }

            this.materialOverlayCards = cards
            this.materialOverlayLoading = false
        },
        closeMaterialOverview() {
            this.materialOverlayOpen = false
            this.materialOverlayEntry = null
            this.materialOverlayCards = []
            this.materialOverlayLoading = false
            this.materialOverlayIsAdopted = false
        },
        materialSubtitle(card) {
            return [card.subject, card.topic, card.unit, card.type]
                .map((v) => (typeof v === 'string' ? v.trim() : ''))
                .filter(Boolean)
                .join(' · ')
        },
        materialStatusDisplay(status) {
            const map = {
                inbox: { label: 'Neu/Idee', color: '#607d8b' },
                in_progress: { label: 'In Arbeit', color: '#f9a825' },
                done: { label: 'ok', color: '#2e7d32' },
                update_needed: { label: 'Änderung nötig', color: '#c62828' },
            }
            return map[status] || null
        },
        attachmentIcon(attachment) {
            const mimeType = String(attachment?.mime_type || '').toLowerCase()
            return mimeType.startsWith('image/') ? 'mdi-file-image-outline' : 'mdi-file-document-outline'
        },
        formatFileSize(bytes) {
            const size = Number(bytes)
            if (!Number.isFinite(size) || size <= 0) return ''
            if (size < 1024) return `${size} B`
            const units = ['KB', 'MB', 'GB']
            let value = size / 1024
            let unitIndex = 0
            while (value >= 1024 && unitIndex < units.length - 1) {
                value /= 1024
                unitIndex += 1
            }
            return `${value.toFixed(value >= 10 ? 0 : 1)} ${units[unitIndex]}`
        },
    },
}
</script>

<style scoped>
.course-dates-panels {
    align-items: start;
    display: grid;
    gap: 16px;
    grid-template-columns: repeat(2, minmax(0, 1fr));
}

.course-dates-panels--connector-visible {
    gap: 0;
    grid-template-columns: minmax(0, 1fr) 64px minmax(0, 1fr);
}

.course-dates-panel,
.course-curriculum-panel {
    min-width: 0;
}

.course-curriculum-panel {
    --course-curriculum-purple: #6F42C1;

    background: linear-gradient(180deg, rgba(111, 66, 193, 0.07) 0%, rgba(111, 66, 193, 0.025) 100%);
    border-color: rgba(111, 66, 193, 0.38);
}

.course-curriculum-panel :deep(.v-card-title) {
    color: var(--course-curriculum-purple);
}

.course-curriculum-panel :deep(.v-divider) {
    border-color: rgba(111, 66, 193, 0.22);
}

.course-date-curriculum-connector {
    align-items: center;
    align-self: stretch;
    cursor: pointer;
    display: flex;
    justify-content: center;
    position: relative;
    z-index: 4;
}

.course-date-curriculum-connector__core {
    align-items: center;
    backdrop-filter: blur(8px);
    background: linear-gradient(145deg, rgba(var(--v-theme-surface), 0.98), rgba(var(--v-theme-success), 0.12));
    border: 1px solid rgba(var(--v-theme-success), 0.42);
    border-radius: 999px;
    box-shadow: 0 8px 24px rgba(15, 23, 42, 0.2), 0 0 18px rgba(var(--v-theme-success), 0.14);
    display: flex;
    isolation: isolate;
    padding: 5px;
    pointer-events: auto;
    position: fixed;
    top: 50vh;
    transform: translateY(-50%);
    z-index: 1;
}

.course-date-curriculum-connector__core::before {
    background: linear-gradient(90deg, transparent, rgba(var(--v-theme-success), 0.72), transparent);
    box-shadow: 0 0 10px rgba(var(--v-theme-success), 0.36);
    content: '';
    height: 2px;
    left: 50%;
    position: absolute;
    top: 50%;
    transform: translate(-50%, -50%);
    width: 76px;
    z-index: -1;
}

.course-date-curriculum-connector__button {
    border: 2px solid rgb(var(--v-theme-surface));
    box-shadow: 0 0 0 3px rgba(var(--v-theme-success), 0.12), 0 6px 18px rgba(var(--v-theme-success), 0.38) !important;
    transition: box-shadow 0.2s ease, transform 0.2s ease;
    z-index: 1;
}

.course-date-curriculum-connector__button:hover {
    box-shadow: 0 0 0 4px rgba(var(--v-theme-success), 0.18), 0 8px 22px rgba(var(--v-theme-success), 0.52) !important;
    transform: translateY(-1px) scale(1.08);
}

.course-date-curriculum-connector__label {
    background: rgba(var(--v-theme-surface), 0.92);
    border: 1px solid rgba(var(--v-theme-success), 0.18);
    border-radius: 999px;
    box-shadow: 0 3px 10px rgba(15, 23, 42, 0.12);
    color: rgb(var(--v-theme-success));
    font-size: 0.58rem;
    font-weight: 800;
    left: 50%;
    letter-spacing: 0.04em;
    line-height: 1;
    padding: 4px 7px;
    position: absolute;
    text-transform: uppercase;
    top: calc(100% + 3px);
    transform: translateX(-50%);
    white-space: nowrap;
}

@media (max-width: 959px) {
    .course-dates-panels {
        gap: 16px;
        grid-template-columns: minmax(0, 1fr);
    }

    .course-dates-panels--connector-visible {
        grid-template-columns: minmax(0, 1fr);
    }

    .course-date-curriculum-connector {
        min-height: 72px;
        position: relative;
    }

    .course-date-curriculum-connector__core {
        position: relative;
        top: auto;
        transform: none;
    }
}

.course-dates-grid {
    padding: 8px;
    gap: 8px;
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    align-items: stretch;
}

.v-list-item {
    background: linear-gradient(180deg, #f8fafc 0%, #eef2f7 100%);
    border: 1px solid rgba(37, 99, 235, 0.12);
    border-radius: 12px;
    transition: box-shadow 0.15s ease, border-color 0.15s ease;
    display: flex;
    align-items: flex-start;
    min-width: 0;
    width: 100%;
}

.v-list-item :deep(.v-list-item__content) {
    width: 100%;
    height: 100%;
}

.v-list-item:hover {
    border-color: rgba(37, 99, 235, 0.28);
    box-shadow: 0 4px 12px rgba(15, 23, 42, 0.08);
}

.content-readonly :deep(textarea),
.content-readonly :deep(.v-field__input) {
    pointer-events: none;
    cursor: default;
}

.content-readonly,
.content-readonly :deep(p),
.content-readonly :deep(li),
.content-readonly :deep(span) {
    font-weight: 400;
}

.course-date-row {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
}

.course-date-title {
    font-size: 0.85rem;
    font-weight: 700;
    line-height: 1.3;
    color: #1e293b;
}

@media (min-width: 600px) {
    .course-date-title {
        font-size: 1rem;
    }
}

.course-date-icon {
    flex: 0 0 auto;
}

.course-date-header {
    min-width: 0;
}

.course-date-header + .course-date-detail {
    border-top: 1px solid rgba(var(--v-theme-on-surface), 0.12);
    padding-top: 8px;
}

.course-date-detail {
    display: grid;
    grid-template-columns: 7rem minmax(0, 1fr);
    align-items: start;
    gap: 4px 8px;
    overflow-wrap: anywhere;
}

.course-date-detail__label {
    display: flex;
    align-items: center;
    gap: 6px;
    min-height: 24px;
    color: rgba(var(--v-theme-on-surface), 0.76);
    font-size: 0.8rem;
    font-weight: 600;
}

.course-date-left {
    flex: 1 1 auto;
    max-width: 100%;
    min-width: 0;
}

.course-date-free-reason {
    min-width: 0;
}

.course-date-work-chip {
    flex: 0 1 auto;
    font-weight: 600;
    height: auto;
    max-width: 100%;
    min-height: 22px;
    min-width: 0;
}

.course-date-work-chip :deep(.v-chip__content) {
    line-height: 1.25;
    padding-bottom: 1px;
    padding-top: 1px;
    white-space: normal;
    overflow-wrap: anywhere;
}

.course-date-actions {
    margin-left: auto;
    align-self: flex-start;
    flex: 0 0 auto;
}

.course-date-when,
.course-date-hours,
.course-date-details,
.course-date-badges {
    display: contents;
}

.course-date-curriculum-chip {
    font-weight: 500;
    height: auto;
    max-width: min(100%, 360px);
    min-height: 26px;
    white-space: normal;
}

.course-date-curriculum-chip :deep(.v-chip__content) {
    line-height: 1.3;
    padding-bottom: 2px;
    padding-top: 2px;
    white-space: normal;
    overflow-wrap: anywhere;
}

.course-date-curriculum-divider {
    display: flex;
    align-items: center;
    gap: 6px;
    margin: 4px 0 2px;
}

.course-date-curriculum-divider::after {
    content: '';
    flex: 1;
    height: 1px;
    background: rgba(var(--v-theme-primary), 0.25);
}

.course-date-curriculum-divider__label {
    font-size: 0.6rem;
    font-weight: 600;
    letter-spacing: 0.08em;
    color: rgba(var(--v-theme-primary), 0.5);
    line-height: 1;
    flex-shrink: 0;
}

.course-date-curriculum-stack {
    display: flex;
    flex-direction: column;
    gap: 5px;
    max-width: 100%;
}

.course-date-curriculum-stack__content {
    color: rgba(var(--v-theme-on-surface), 0.85);
    font-size: 0.88rem;
    line-height: 1.4;
    overflow-wrap: anywhere;
}

.course-date-curriculum-stack__content :deep(p) {
    margin: 0 0 0.25em;
}

.course-date-curriculum-stack__content :deep(ul),
.course-date-curriculum-stack__content :deep(ol) {
    margin: 0 0 0.25em;
    padding-left: 1.5em;
}

.course-date-curriculum-stack__content :deep(h1),
.course-date-curriculum-stack__content :deep(h2),
.course-date-curriculum-stack__content :deep(h3),
.course-date-curriculum-stack__content :deep(h4) {
    font-size: 0.92rem;
    font-weight: 700;
    margin: 0 0 0.2em;
}

.course-date-curriculum-stack__content :deep(blockquote) {
    border-left: 3px solid rgba(var(--v-theme-primary), 0.3);
    padding-left: 8px;
    margin: 0.25em 0;
}

.course-date-curriculum-stack__adopted-group {
    border-left: 2px solid rgba(var(--v-theme-success), 0.4);
    color: rgba(var(--v-theme-on-surface), 0.85);
    font-size: 0.76rem;
    line-height: 1.25;
    padding-left: 8px;
}

.course-curriculum-item__assignment {
    border-left: 2px solid rgba(var(--v-theme-success), 0.4);
    padding-left: 8px;
}

.course-curriculum-item__assignment--selected {
    background: rgba(var(--v-theme-success), 0.16);
    border-left-color: rgb(var(--v-theme-success));
    border-radius: 6px;
    box-shadow: inset 0 0 0 1px rgba(var(--v-theme-success), 0.22);
    font-size: 0.84rem !important;
    padding: 3px 5px 3px 8px;
}

.course-curriculum-item__assignments {
    padding-bottom: 5px;
}

.course-date-curriculum-stack__adopted-title {
    font-weight: 600;
    overflow-wrap: anywhere;
}

.course-date-curriculum-stack__adopted-material {
    margin-top: 2px;
    padding-left: 18px;
}

.course-date-curriculum-stack__adopted-attachments {
    display: flex;
    flex-direction: column;
    gap: 1px;
    margin-top: 2px;
    padding-left: 18px;
}

.course-date-curriculum-stack__adopted-attachment {
    cursor: pointer;
    font-size: 0.72rem;
    line-height: 1.25;
    overflow-wrap: anywhere;
}

.course-date-curriculum-stack__entry {
    border-left: 2px solid rgba(var(--v-theme-primary), 0.35);
    color: rgb(var(--v-theme-primary));
    font-size: 0.76rem;
    line-height: 1.25;
    padding-left: 8px;
}

@media (max-width: 599px) {
    .course-date-header {
        flex-wrap: wrap;
    }

    .course-date-actions {
        flex-basis: 100%;
        margin-left: 0;
    }

    .course-date-detail {
        grid-template-columns: minmax(0, 1fr);
    }

    .course-date-curriculum-chip {
        flex: 1 1 100%;
        margin-top: 4px;
    }
}

.course-date-row--exam {
    background: linear-gradient(180deg, #fff3e0 0%, #ffe0b2 100%) !important;
    border-left: 4px solid #ff9800;
}

.course-date-row--free {
    background: linear-gradient(180deg, #e8f5e9 0%, #c8e6c9 100%) !important;
    border-left: 4px solid #4caf50;
}

.course-date-row--entfaellt {
    background: linear-gradient(180deg, #e8f5e9 0%, #c8e6c9 100%) !important;
    border-left: 4px solid #4caf50;
}

.course-date-row--today {
    background: linear-gradient(180deg, #bbdefb 0%, #90caf9 100%) !important;
    border: 2px solid #1565c0 !important;
    box-shadow: 0 0 12px rgba(21, 101, 192, 0.35);
}

.course-curriculum-item {
    cursor: pointer;
}

.course-curriculum-panel .course-curriculum-item {
    background: rgba(111, 66, 193, 0.035) !important;
    border-color: rgba(111, 66, 193, 0.12);
}

.course-curriculum-panel .course-curriculum-item:hover {
    background: rgba(111, 66, 193, 0.09) !important;
    border-color: rgba(111, 66, 193, 0.3);
    box-shadow: 0 4px 14px rgba(111, 66, 193, 0.12);
}

.course-curriculum-item--topic {
    cursor: default;
}

.course-curriculum-panel .course-curriculum-item--topic {
    background: rgba(111, 66, 193, 0.075) !important;
    color: var(--course-curriculum-purple);
    font-weight: 700;
}

.course-curriculum-item--selected {
    background: rgba(var(--v-theme-primary), 0.2) !important;
    border-left: 4px solid rgb(var(--v-theme-primary));
}

.course-curriculum-panel .course-curriculum-item--selected {
    background: var(--course-curriculum-purple) !important;
    border-color: var(--course-curriculum-purple);
    color: #fff;
    box-shadow: 0 7px 20px rgba(111, 66, 193, 0.34);
}

.course-curriculum-panel .course-curriculum-item--date-shine {
    animation: curriculum-date-headlight-pulse 1.8s ease-in-out infinite;
    background:
        radial-gradient(circle at 14% 50%, rgba(255, 255, 255, 0.98) 0 5%, rgba(234, 255, 145, 0.95) 13%, rgba(168, 255, 58, 0.62) 32%, rgba(111, 66, 193, 0.15) 72%) !important;
    border: 2px solid rgba(197, 255, 86, 0.96);
    box-shadow:
        inset 0 0 14px rgba(255, 255, 255, 0.92),
        0 0 0 2px rgba(197, 255, 86, 0.24),
        0 0 16px rgba(162, 255, 45, 0.78),
        0 0 34px rgba(162, 255, 45, 0.48);
    color: #17210b;
    filter: saturate(1.25);
    isolation: isolate;
    overflow: hidden;
    position: relative;
    z-index: 2;
}

.course-curriculum-panel .course-curriculum-item--date-shine::after {
    animation: curriculum-date-headlight-sweep 2.4s ease-in-out infinite;
    background: linear-gradient(105deg, transparent 34%, rgba(255, 255, 255, 0.88) 49%, transparent 64%);
    content: '';
    inset: -55% -35%;
    pointer-events: none;
    position: absolute;
    transform: translateX(-72%);
    z-index: 0;
}

.course-curriculum-panel .course-curriculum-item--date-shine :deep(.v-list-item__prepend),
.course-curriculum-panel .course-curriculum-item--date-shine :deep(.v-list-item__content) {
    position: relative;
    z-index: 1;
}

@keyframes curriculum-date-headlight-pulse {
    0%,
    100% {
        box-shadow:
            inset 0 0 12px rgba(255, 255, 255, 0.88),
            0 0 0 2px rgba(197, 255, 86, 0.2),
            0 0 13px rgba(162, 255, 45, 0.68),
            0 0 28px rgba(162, 255, 45, 0.38);
    }

    50% {
        box-shadow:
            inset 0 0 18px rgba(255, 255, 255, 1),
            0 0 0 3px rgba(217, 255, 139, 0.36),
            0 0 22px rgba(180, 255, 73, 0.96),
            0 0 46px rgba(162, 255, 45, 0.64);
    }
}

@keyframes curriculum-date-headlight-sweep {
    0%,
    20% {
        transform: translateX(-72%);
    }

    70%,
    100% {
        transform: translateX(72%);
    }
}

@media (prefers-reduced-motion: reduce) {
    .course-curriculum-panel .course-curriculum-item--date-shine,
    .course-curriculum-panel .course-curriculum-item--date-shine::after {
        animation: none;
    }

    .course-curriculum-panel .course-curriculum-item--date-shine::after {
        opacity: 0.28;
        transform: translateX(0);
    }
}

.course-date-row--marked-blue {
    background: #dbeafe !important;
}

.course-date-row--marked-green {
    background: #dcfce7 !important;
}

.course-date-row--marked-orange {
    background: #ffedd5 !important;
}

.course-date-row--marked-purple {
    background: #ede9fe !important;
}

.course-date-row--marked-red {
    background: #fee2e2 !important;
}

.course-date-row--selected {
    background: rgba(var(--v-theme-primary), 0.2) !important;
    border: 2px solid rgb(var(--v-theme-primary)) !important;
    box-shadow: 0 0 10px rgba(var(--v-theme-primary), 0.3);
}

.course-date-material-icon {
    opacity: 0.7;
    transition: opacity 0.15s, transform 0.15s;
}

.course-date-material-icon:hover {
    opacity: 1;
    transform: scale(1.2);
}

.material-overview-card {
    border: 1px solid rgba(var(--v-theme-primary), 0.15);
    border-radius: 12px;
    padding: 12px;
}

.course-date-adopt-btn {
    border: 2px solid rgb(var(--v-theme-surface));
    box-shadow: 0 0 0 1px rgba(var(--v-theme-error), 0.24), 0 0 7px rgba(var(--v-theme-error), 0.3), 0 2px 5px rgba(15, 23, 42, 0.2) !important;
    flex-shrink: 0;
    transition: box-shadow 0.18s ease, transform 0.18s ease;
}

.course-date-adopt-btn :deep(.v-icon) {
    font-size: 15px;
}

.course-date-adopt-btn:hover {
    box-shadow: 0 0 0 2px rgba(var(--v-theme-error), 0.28), 0 0 10px rgba(var(--v-theme-error), 0.42), 0 3px 8px rgba(15, 23, 42, 0.22) !important;
    transform: translateY(-1px) scale(1.06);
}

.material-overview-attachment {
    border: 1px solid rgba(var(--v-theme-on-surface), 0.08);
    border-radius: 8px;
}

.course-dates-v4 {
    --date-workspace-line: rgba(var(--v-theme-on-surface), 0.13);
    --date-workspace-muted: rgba(var(--v-theme-on-surface), 0.72);
    --date-workspace-tint: rgba(var(--v-theme-primary), 0.055);
    --date-workspace-selection: rgba(var(--v-theme-primary), 0.13);
    container: date-workspace / inline-size;
}

.date-workspace-bar,
.date-workspace-controls,
.date-workspace-commands {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 12px;
}

.date-workspace-bar {
    justify-content: space-between;
    padding-block: 4px 16px;
}

.date-workspace-bar h2 {
    font-size: clamp(1.35rem, 3cqi, 1.8rem);
    font-weight: 720;
    letter-spacing: -0.035em;
    line-height: 1.2;
}

.date-workspace-semesters {
    max-width: 100%;
    height: auto;
    border: 1px solid var(--date-workspace-line);
    border-radius: 8px;
}

.date-workspace-semesters :deep(.v-btn) {
    min-height: 34px;
    padding-inline: 10px;
    letter-spacing: normal;
}

.date-workspace-semesters :deep(.v-btn--active) {
    font-weight: 700;
    background: var(--date-workspace-selection);
}

.course-dates-v4 .course-dates-panels {
    grid-template-columns: minmax(0, 1fr);
    gap: 0;
}

.course-dates-v4 .course-dates-panel {
    min-width: 0;
    border: 1px solid var(--date-workspace-line);
    border-radius: 12px;
    background: rgb(var(--v-theme-surface));
    color: rgb(var(--v-theme-on-surface));
}

.assignment-overview {
    min-width: 0;
}

.assignment-overview :deep(.v-btn:focus-visible) {
    outline: 2px solid rgb(var(--v-theme-primary));
    outline-offset: 2px;
}

.assignment-curriculum-context {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 8px 16px;
    padding: 14px 18px;
    background: var(--date-workspace-tint);
    border-bottom: 1px solid var(--date-workspace-line);
}

.assignment-curriculum-context-info {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 6px 10px;
    min-width: 0;
    overflow-wrap: anywhere;
}

.assignment-curriculum-title {
    font-size: 1rem;
    overflow-wrap: anywhere;
}

.assignment-filter-bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 8px 16px;
    padding: 12px 18px;
    border-bottom: 1px solid var(--date-workspace-line);
}

.assignment-filter-note {
    margin: 0;
}

.assignment-filter-btn {
    min-height: 44px;
}

.assignment-filter-count {
    margin-left: 4px;
    font-weight: 700;
    font-variant-numeric: tabular-nums;
}

.assignment-overview-status {
    margin: 0;
    padding: 10px 18px;
    background: var(--date-workspace-tint);
    overflow-wrap: anywhere;
}

.assignment-table-wrap {
    min-width: 0;
    overflow-x: auto;
}

.assignment-table {
    width: 100%;
    border-collapse: collapse;
    table-layout: fixed;
}

.assignment-table thead th {
    padding: 12px 16px;
    text-align: left;
    font-size: 0.82rem;
    font-weight: 700;
    color: rgb(var(--v-theme-on-surface));
    border-bottom: 1px solid var(--date-workspace-line);
    background: rgb(var(--v-theme-surface));
}

.assignment-col-date {
    width: 22%;
}

.assignment-col-actions {
    width: 22%;
}

.assignment-cell {
    padding: 14px 16px;
    vertical-align: top;
    border-bottom: 1px solid rgba(var(--v-theme-on-surface), 0.1);
    overflow-wrap: anywhere;
}

.assignment-row--highlighted > .assignment-cell {
    background: rgba(var(--v-theme-primary), 0.075);
}

.assignment-row--open > .assignment-cell {
    border-bottom-color: transparent;
}

.assignment-date-title {
    font-size: 0.98rem;
    font-weight: 700;
    line-height: 1.35;
    overflow-wrap: anywhere;
}

.assignment-date-badges {
    max-width: 100%;
}

.assignment-unit-list {
    list-style: none;
    margin: 0;
    padding: 0;
    display: grid;
    gap: 8px;
}

.assignment-unit-item {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr);
    column-gap: 6px;
    row-gap: 1px;
    align-items: center;
    min-width: 0;
}

.assignment-unit-icon {
    grid-column: 1;
    grid-row: 1 / span 2;
    align-self: start;
    margin-top: 3px;
}

.assignment-unit-name {
    grid-column: 2;
    font-weight: 600;
    font-size: 0.92rem;
    line-height: 1.35;
    overflow-wrap: anywhere;
}

.assignment-unit-topic {
    grid-column: 2;
    overflow-wrap: anywhere;
}

.assignment-unassigned-text {
    font-size: 0.9rem;
    color: var(--date-workspace-muted);
}

.assignment-unassigned-text--regular {
    color: rgb(var(--v-theme-on-surface));
    font-weight: 500;
}

.assignment-row-actions :deep(.v-btn) {
    min-height: 44px;
    letter-spacing: normal;
}

.assignment-detail-cell {
    padding: 4px 16px 20px;
    background: rgba(var(--v-theme-primary), 0.025);
    border-bottom: 1px solid var(--date-workspace-line);
    border-top: 1px solid rgba(var(--v-theme-on-surface), 0.08);
    overflow-wrap: anywhere;
}

.assignment-detail-top,
.assignment-detail-section-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 8px 12px;
}

.assignment-detail-top {
    margin-bottom: 12px;
}

.assignment-detail-doku {
    padding-top: 12px;
    border-top: 1px solid var(--date-workspace-line);
}

.assignment-detail-materials {
    margin-top: 14px;
    padding-top: 12px;
    border-top: 1px solid var(--date-workspace-line);
}

.assignment-detail-materials .course-date-curriculum-stack__adopted-group {
    font-size: 0.84rem;
    line-height: 1.45;
}

.assignment-detail-extras {
    display: grid;
    gap: 5px;
    margin-top: 14px;
}

.assignment-empty-cell {
    padding: 24px 18px !important;
}

.assignment-secondary-btn {
    min-height: 44px;
}

.date-workspace-editor {
    padding: 4px 0 2px;
}

.unit-picker-header {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 12px;
    padding: 18px 20px 14px;
}

.unit-picker-header-text {
    min-width: 0;
    overflow-wrap: anywhere;
}

.unit-picker-title {
    margin: 0;
    font-size: 1.25rem;
    font-weight: 750;
    letter-spacing: -0.015em;
    line-height: 1.25;
}

.unit-picker-date {
    margin-top: 5px;
    font-size: 0.96rem;
}

.unit-picker-body {
    padding: 16px 20px;
}

.unit-picker-current {
    padding: 12px 14px;
    border: 1px solid var(--date-workspace-line);
    border-radius: 8px;
    background: var(--date-workspace-tint);
}

.unit-picker-linked-list,
.unit-picker-unit-list {
    list-style: none;
    margin: 0;
    padding: 0;
}

.unit-picker-linked-list {
    display: grid;
    gap: 6px;
}

.unit-picker-linked-item,
.unit-picker-unit-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 8px 14px;
    min-width: 0;
}

.unit-picker-linked-item {
    padding: 6px 10px;
    border-radius: 6px;
    background: rgb(var(--v-theme-surface));
    border: 1px solid var(--date-workspace-line);
}

.unit-picker-unit-row {
    padding: 10px 0;
    border-bottom: 1px solid rgba(var(--v-theme-on-surface), 0.08);
}

.unit-picker-unit-row:last-child {
    border-bottom: 0;
}

.unit-picker-unit-text {
    display: grid;
    gap: 1px;
    flex: 1 1 13rem;
    min-width: 0;
    overflow-wrap: anywhere;
}

.unit-picker-unit-text strong {
    line-height: 1.35;
}

.unit-picker-linked-status {
    display: inline-flex;
    align-items: center;
}

.unit-picker-action-btn {
    min-height: 44px;
    letter-spacing: normal;
}

.unit-picker-footer {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 10px 16px;
    padding: 12px 20px 16px;
}

.unit-picker-footer :deep(.v-btn),
.unit-picker-header :deep(.v-btn) {
    min-height: 44px;
}

@container date-workspace (max-width: 47rem) {
    .assignment-table-wrap {
        overflow-x: visible;
    }

    .assignment-table,
    .assignment-table tbody,
    .assignment-table tr,
    .assignment-table td {
        display: block;
        width: 100%;
    }

    .assignment-table thead {
        position: absolute;
        width: 1px;
        height: 1px;
        overflow: hidden;
        clip-path: inset(50%);
        white-space: nowrap;
    }

    .assignment-table tbody {
        padding: 14px;
        border-bottom: 1px solid var(--date-workspace-line);
    }

    .assignment-row > .assignment-cell {
        padding: 0;
        border-bottom: 0;
        background: transparent;
    }

    .assignment-row--highlighted {
        margin: -14px;
        padding: 14px;
        background: rgba(var(--v-theme-primary), 0.075);
    }

    .assignment-row > .assignment-cell + .assignment-cell {
        margin-top: 10px;
    }

    .assignment-detail-row > .assignment-detail-cell {
        margin-top: 14px;
        padding: 14px 12px 16px;
        border: 1px solid var(--date-workspace-line);
        border-radius: 8px;
        background: rgba(var(--v-theme-primary), 0.025);
    }

    .assignment-empty-row > .assignment-empty-cell {
        padding: 12px 0 16px !important;
        border-bottom: 0;
    }
}
</style>
