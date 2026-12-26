<template>
    <v-container fluid class="materials-v2-page pa-0">
        <div class="materials-v2-orb materials-v2-orb--one" />
        <div class="materials-v2-orb materials-v2-orb--two" />

        <MaterialsV2Header
            :search="search"
            :loading="loading"
            :school-name="schoolName"
            :school-logo-src="schoolLogoSrc"
            @update:search="search = $event"
            @clear="clearSearch">
            <template #actions>
                <v-btn
                    class="materials-v2-cluster-navigation text-none"
                    prepend-icon="mdi-folder-multiple-outline"
                    :variant="isClusterView && !isAdminView ? 'tonal' : 'outlined'"
                    color="primary"
                    :aria-current="isClusterView && !isAdminView ? 'page' : undefined"
                    :disabled="administrationLocked"
                    height="44"
                    @click="selectCategory(clustersViewValue)">
                    Cluster
                    <span class="materials-v2-cluster-count ms-2" aria-hidden="true">{{ clusterDetails.length }}</span>
                </v-btn>
            </template>
        </MaterialsV2Header>

        <div class="materials-v2-content">
            <nav class="materials-v2-system-navigation" aria-label="Bereiche">
                <v-slide-group
                    class="materials-v2-system-tabs"
                    show-arrows
                    role="group"
                    aria-label="Bereichsauswahl">
                    <template v-for="category in systemCategoryDetails" :key="category.name">
                        <v-btn
                            class="materials-v2-system-tab"
                            :style="{ '--materials-v2-area-color': category.color }"
                            :aria-label="category.name === allCategoriesValue ? allAreasLabel : undefined"
                            :aria-pressed="isAreaSelected(category.name)"
                            :disabled="administrationLocked"
                            variant="text"
                            rounded="0"
                            height="56"
                            @click="toggleArea(category.name, $event)"
                            @dblclick="selectOnlyArea(category.name)">
                            <span class="materials-v2-area-icon" aria-hidden="true">
                                <v-icon :icon="category.icon" size="18" />
                            </span>
                            <template v-if="category.name === allCategoriesValue">
                                <span class="materials-v2-all-areas-full">{{ category.label }}</span>
                                <span class="materials-v2-all-areas-short">Alle</span>
                            </template>
                            <span v-else>{{ category.label }}</span>
                            <span class="materials-v2-system-tab-count">{{ category.items_count }}</span>
                        </v-btn>
                        <v-btn
                            v-if="category.name === allCategoriesValue"
                            class="materials-v2-clear-areas"
                            aria-label="Keine Bereiche"
                            :aria-pressed="isAreaSelectionEmpty && !isAdminView"
                            :disabled="administrationLocked"
                            variant="text"
                            rounded="0"
                            height="56"
                            @click="selectCategory([])">
                            Keine
                        </v-btn>
                        <v-btn
                            v-if="isDefaultCategory(category.name)"
                            class="materials-v2-system-tab-create-button"
                            :style="{ '--materials-v2-area-color': category.color }"
                            icon="mdi-plus"
                            size="x-small"
                            variant="text"
                            :disabled="administrationLocked"
                            :title="createActionLabel(category.name, 'Material erstellen')"
                            :aria-label="createActionLabel(category.name, 'Material erstellen')"
                            @click.stop="openSystemCategoryCreateDialog(category.name)" />
                    </template>
                </v-slide-group>
                <v-btn
                    v-if="canManageAdministration"
                    class="materials-v2-admin-button"
                    :class="{ 'materials-v2-admin-button--active': isAdminView }"
                    :aria-pressed="isAdminView"
                    variant="text"
                    height="56"
                    rounded="0"
                    prepend-icon="mdi-shield-account-outline"
                    @click="openAdministration()">
                    Admin
                </v-btn>
            </nav>

            <section v-if="isAdminView" class="materials-v2-administration">
                <nav class="materials-v2-admin-panels" aria-label="Materialien Administration">
                    <v-btn-toggle
                        :model-value="selectedAdministrationPanel"
                        mandatory
                        color="primary"
                        class="materials-v2-admin-panel-switcher"
                        :disabled="administrationLocked"
                        @update:model-value="openAdministration">
                        <v-btn
                            v-for="panel in administrationPanels"
                            :key="panel.id"
                            :value="panel.id"
                            :prepend-icon="panel.icon"
                            :aria-pressed="selectedAdministrationPanel === panel.id"
                            class="materials-v2-admin-panel-button">
                            {{ panel.label }}
                        </v-btn>
                    </v-btn-toggle>
                </nav>
                <div v-if="selectedAdministrationPanel === 'material_settings'" class="materials-v2-admin-settings">
                    <MaterialsSettingsView @menu-lock-change="administrationLocked = $event" />
                </div>
                <Groups v-else-if="selectedAdministrationPanel === 'material_groups'" :embedded="true" embedded-filter="materials" />
                <MaterialCloudCopy v-else-if="canCopyFromCloudways" @copied="reloadAfterCloudCopy"
                    @busy-change="administrationLocked = $event" />
            </section>

            <div
                v-else
                ref="materialsWorkspace"
                class="materials-v2-workspace"
                :class="{ 'materials-v2-workspace--resizing': isCategoryPanelResizing }"
                :style="{ '--materials-category-width': `${visibleCategoryPanelWidth}px` }">
                <aside id="materials-v2-categories" class="materials-v2-category-panel">
                    <v-select
                        v-model="selectedSchoolId"
                        :items="schoolOptions"
                        item-title="name"
                        item-value="id"
                        label="Quellschule"
                        variant="outlined"
                        density="compact"
                        prepend-inner-icon="mdi-school-outline"
                        hide-details
                        class="materials-v2-school-filter mb-4" />
                    <div v-if="!isClusterView" class="materials-v2-category-panel-heading">
                        <span>Kategorien</span>
                        <v-btn
                            class="materials-v2-category-create-button"
                            color="primary"
                            icon="mdi-plus"
                            size="small"
                            variant="text"
                            title="Kategorie hinzufügen"
                            aria-label="Kategorie hinzufügen"
                            @click="openCategoryDialog()" />
                    </div>

                    <v-list
                        v-if="isClusterView"
                        bg-color="transparent"
                        density="compact"
                        class="materials-v2-category-list py-0"
                        aria-label="Materialien nach Cluster filtern">
                        <v-list-item
                            v-for="cluster in clusterDetails"
                            :key="cluster.id"
                            class="materials-v2-category-item mb-1 px-2"
                            min-height="42"
                            rounded="lg"
                            :active="selectedClusterId === cluster.id"
                            color="primary"
                            @click="selectCluster(cluster.id)">
                            <template #prepend>
                                <v-icon size="18" class="mr-2">mdi-folder-outline</v-icon>
                            </template>
                            <v-list-item-title class="text-body-2">
                                {{ cluster.name }}
                                <div class="text-caption text-medium-emphasis">
                                    {{ sourceSchoolName(cluster.school_id) }}
                                </div>
                            </v-list-item-title>
                            <template #append>
                                <span
                                    class="materials-v2-category-item-count"
                                    :title="`${cluster.items_count} Items`">
                                    {{ cluster.items_count }}
                                </span>
                            </template>
                        </v-list-item>
                        <p v-if="!clusterDetails.length" class="materials-v2-cluster-list-empty">
                            Noch keine Cluster vorhanden.
                        </p>
                    </v-list>

                    <v-list
                        v-else
                        bg-color="transparent"
                        density="compact"
                        class="materials-v2-category-list py-0"
                        aria-label="Materialien nach eigener Kategorie filtern">
                        <v-list-item
                            v-for="category in customCategoryDetails"
                            :key="category.name"
                            class="materials-v2-category-item mb-1 px-2"
                            min-height="42"
                            rounded="lg"
                            :active="selectedCategory === customCategoryKey(category.name)"
                            color="primary"
                            @click="selectCategory(customCategoryKey(category.name))">
                            <template #prepend>
                                <v-icon size="18" class="mr-2">mdi-shape-outline</v-icon>
                            </template>
                            <v-list-item-title class="text-body-2">
                                {{ category.name }}
                            </v-list-item-title>
                            <template #append>
                                <div class="materials-v2-category-item-actions">
                                    <span
                                        class="materials-v2-category-item-count"
                                        :title="`${category.items_count} Items`">
                                        {{ category.items_count }}
                                    </span>
                                    <v-btn
                                        v-if="ownCategory(category.name)"
                                        class="materials-v2-category-edit-button"
                                        icon="mdi-pencil-outline"
                                        size="x-small"
                                        variant="text"
                                        title="Kategorie bearbeiten"
                                        @click.stop="openCategoryDialog(category.name)" />
                                    <v-btn
                                        v-if="ownCategory(category.name)?.items_count === 0"
                                        class="materials-v2-category-delete-button"
                                        icon="mdi-delete-outline"
                                        size="x-small"
                                        variant="text"
                                        color="error"
                                        title="Kategorie löschen"
                                        @click.stop="openCategoryDeleteDialog(category.name)" />
                                </div>
                            </template>
                        </v-list-item>
                    </v-list>
                </aside>

                <div
                    class="materials-v2-category-splitter"
                    role="separator"
                    tabindex="0"
                    aria-label="Breite der Kategorien"
                    aria-orientation="vertical"
                    aria-controls="materials-v2-categories"
                    :aria-valuemin="Math.round(categoryPanelBounds.minimum)"
                    :aria-valuemax="Math.round(categoryPanelBounds.maximum)"
                    :aria-valuenow="Math.round(visibleCategoryPanelWidth)"
                    :aria-valuetext="`${Math.round(visibleCategoryPanelWidth)} Pixel`"
                    title="Ziehen oder Pfeiltasten verwenden; Doppelklick setzt die Breite zurück"
                    @pointerdown="startCategoryPanelResize"
                    @pointermove="resizeCategoryPanel"
                    @pointerup="finishCategoryPanelResize"
                    @pointercancel="finishCategoryPanelResize"
                    @lostpointercapture="finishCategoryPanelResize"
                    @keydown.left.prevent="adjustCategoryPanelWidth(-10)"
                    @keydown.right.prevent="adjustCategoryPanelWidth(10)"
                    @keydown.home.prevent="setCategoryPanelWidth(categoryPanelBounds.minimum)"
                    @keydown.end.prevent="setCategoryPanelWidth(categoryPanelBounds.maximum)"
                    @dblclick="setCategoryPanelWidth(250)">
                    <span aria-hidden="true" />
                </div>

                <main class="materials-v2-main">
                    <div class="materials-v2-toolbar">
                        <div v-if="!isReminderCategorySelected" class="materials-v2-result-heading">
                            <span>{{ selectedCategoryLabel }}</span>
                            <span v-if="!loading">
                                · {{ meta.total }} {{ meta.total === 1 ? 'Material' : 'Materialien' }}
                            </span>
                        </div>

                        <div class="materials-v2-toolbar-actions">
                            <label v-if="isReminderCalendarView" class="materials-v2-timetable-toggle">
                                <input
                                    :checked="showTimetable"
                                    :disabled="!materialsStore.timetablePreferenceReady || savingTimetablePreference"
                                    type="checkbox"
                                    @change="saveTimetablePreference">
                                Stundenplan anzeigen
                            </label>
                            <v-btn
                                v-if="!isAreaSelectionEmpty && !isReminderCategorySelected && !isClusterView"
                                class="materials-v2-material-create-button"
                                color="primary"
                                size="small"
                                variant="tonal"
                                :prepend-icon="createActionIcon(selectedCategory)"
                                @click="openCreateDialog">
                                {{ createActionLabel(selectedCategory, 'Material erstellen') }}
                            </v-btn>

                            <v-btn-toggle
                                v-if="isReminderCategorySelected"
                                v-model="reminderViewSelection"
                                class="materials-v2-display-toggle materials-v2-reminder-display-toggle"
                                color="primary"
                                variant="outlined"
                                density="compact"
                                rounded="lg"
                                divided
                                mandatory
                                aria-label="Darstellung der Termine">
                                <v-btn value="week" size="small">Woche</v-btn>
                                <v-btn value="month" size="small">Monat</v-btn>
                                <v-btn value="standard" size="small">Aktuell</v-btn>
                                <v-btn value="completed" size="small">Erledigt</v-btn>
                            </v-btn-toggle>

                            <v-chip
                                v-if="hasProcessingItems"
                                color="info"
                                variant="tonal"
                                prepend-icon="mdi-progress-clock">
                                Inhalte werden analysiert
                            </v-chip>
                        </div>
                    </div>

            <v-alert
                v-if="loadError"
                class="mb-5"
                type="error"
                variant="tonal"
                rounded="xl"
                closable
                @click:close="loadError = ''">
                {{ loadError }}
            </v-alert>

            <p v-if="showTimetable && isReminderCalendarView && timetableSchoolsAwaitingConfirmation.length"
                class="materials-v2-timetable-notice" role="status">
                Melden Sie sich mit dem aktuellen Konto erneut an, um den Stundenplan für
                {{ timetableSchoolsAwaitingConfirmation.join(', ') }} zu sehen.
            </p>
            <div :class="{ 'materials-v2-reminders-split': showReminderTodos }">
            <MaterialsV2Calendar
                v-if="isReminderCalendarView"
                :loading="loading"
                :period-label="calendarPeriodLabel"
                :previous-period-label="previousCalendarPeriodLabel"
                :next-period-label="nextCalendarPeriodLabel"
                :week-number="calendarWeekNumber(calendarVisibleRange.start)"
                :weekdays="calendarWeekdays"
                :display-mode="calendarDisplayMode"
                :days="calendarDays"
                @move="moveCalendar"
                @today="showToday"
                @add="openReminderDialog"
                @edit="openEditDialog" />

            <section v-else :aria-label="isReminderListView ? 'Termine' : undefined">
            <div
                v-if="loading && !items.length"
                class="materials-v2-card-grid"
                aria-hidden="true">
                <v-skeleton-loader v-for="index in 6" :key="index" type="heading" />
            </div>

            <div
                v-else-if="items.length"
                class="materials-v2-card-grid"
                :class="isReminderListView ? 'materials-v2-card-grid--appointment-list' : 'materials-v2-card-grid--packed'">
                <section
                    v-for="{ area, columns } in materialGroups"
                    :key="isReminderListView ? `${area.key}-list` : area.key"
                    v-pack-area="isReminderListView ? null : area.key"
                    class="materials-v2-area-column"
                    :class="{ 'materials-v2-area-column--split-reminders': columns.length === 2 }"
                    :aria-label="isReminderListView ? undefined : area.label">
                    <div
                        v-for="column in columns"
                        :key="column.label || area.key"
                        class="materials-v2-area-cards"
                        :role="column.label ? 'group' : undefined"
                        :aria-label="column.label">
                    <v-card
                        v-for="item in column.items"
                        :key="item.id"
                        class="materials-v2-card"
                        :class="[
                            `materials-v2-card--${item.todo_priority ? 'todo' : area.key}`,
                            { 'materials-v2-card--appointment': isAppointment(item) },
                        ]"
                        :style="{ '--materials-v2-area-color': item.todo_priority || isAppointment(item) ? reminderArea.color : area.color }"
                        :rounded="item.todo_priority ? '0' : 'lg'"
                        elevation="0"
                        :role="canUseOverviewAction(item) ? undefined : 'button'"
                        :tabindex="canUseOverviewAction(item) ? undefined : 0"
                        :aria-label="canUseOverviewAction(item) ? undefined : `Details zu ${item.title} öffnen`"
                        :aria-describedby="canUseOverviewAction(item) ? undefined : cardDetailsDescription(item)"
                        @click="openMaterialCard(item, $event)"
                        @keydown.enter.self="openMaterialCard(item, $event)"
                        @keydown.space.self.prevent="openMaterialCard(item, $event)">
                        <div
                            v-if="isAppointment(item)"
                            class="materials-v2-appointment"
                            :class="{ 'materials-v2-appointment--compact': !item.description?.trim() }">
                            <time
                                :id="`materials-v2-appointment-date-${item.id}`"
                                :datetime="item.reminder_date"
                                :title="formatReminderDate(item.reminder_date)"
                                class="materials-v2-appointment-date">
                                <span class="d-sr-only">{{ formatReminderDate(item.reminder_date) }}</span>
                                <span aria-hidden="true">{{ reminderDateLabel(item.reminder_date, { month: 'long', year: 'numeric' }) }}</span>
                                <strong aria-hidden="true">{{ reminderDateLabel(item.reminder_date, { day: '2-digit' }) }}</strong>
                                <span aria-hidden="true">{{ reminderDateLabel(item.reminder_date, { weekday: 'long' }) }}</span>
                            </time>
                            <div class="materials-v2-appointment-main">
                                <div class="materials-v2-appointment-heading">
                                    <p
                                        :id="`materials-v2-appointment-time-${item.id}`"
                                        class="materials-v2-appointment-detail materials-v2-appointment-time">
                                        <v-icon icon="mdi-clock-outline" size="16" aria-hidden="true" />
                                        {{ item.reminder_time ? `${calendarEventTime(item)} Uhr` : 'Ganztägig' }}
                                    </p>
                                    <v-menu v-if="canUseOverviewAction(item)" location="bottom end">
                                        <template #activator="{ props }">
                                            <v-btn
                                                v-bind="props"
                                                icon="mdi-dots-horizontal"
                                                variant="text"
                                                density="compact"
                                                :aria-label="`Aktionen für ${item.title}`"
                                                @click.stop />
                                        </template>
                                        <v-list density="compact">
                                            <v-list-item prepend-icon="mdi-pencil-outline" title="Termin bearbeiten"
                                                @click.stop="openEditDialog(item)" />
                                            <v-list-item prepend-icon="mdi-trash-can-outline" title="Termin löschen"
                                                @click.stop="openDeleteDialog(item)" />
                                        </v-list>
                                    </v-menu>
                                </div>
                                <h2 class="materials-v2-card-title">
                                    <button
                                        v-if="canUseOverviewAction(item)"
                                        type="button"
                                        class="materials-v2-card-title-button"
                                        :aria-label="`Details zu ${item.title} öffnen`"
                                        :aria-describedby="cardDetailsDescription(item)"
                                        @click.stop="openEditDialog(item)">
                                        {{ item.title }}
                                    </button>
                                    <template v-else>{{ item.title }}</template>
                                </h2>
                                <p
                                    v-if="item.description?.trim()"
                                    :id="`materials-v2-card-description-${item.id}`"
                                    class="materials-v2-appointment-description">{{ item.description }}</p>
                                <a
                                    v-if="isHttpUrl(item.link_url)"
                                    class="materials-v2-link-target"
                                    :href="normalizedHttpUrl(item.link_url)"
                                    target="_blank"
                                    rel="noopener noreferrer">
                                    <v-icon icon="mdi-open-in-new" size="16" aria-hidden="true" />
                                    Link öffnen
                                </a>
                            </div>
                            <div class="materials-v2-appointment-footer">
                                <span
                                    v-if="itemCustomCategory(item)"
                                    :id="`materials-v2-card-category-${item.id}`"
                                    class="materials-v2-appointment-detail">
                                    <v-icon icon="mdi-tag-outline" size="16" aria-hidden="true" />
                                    {{ itemCustomCategory(item) }}
                                </span>
                                <span v-if="item.cluster" class="materials-v2-appointment-detail">
                                    <v-icon icon="mdi-folder-outline" size="16" aria-hidden="true" />
                                    {{ item.cluster.name }}
                                </span>
                                <span
                                    v-if="item.attachments?.length"
                                    :id="`materials-v2-card-files-${item.id}`"
                                    class="materials-v2-appointment-detail">
                                    <v-icon icon="mdi-paperclip" size="16" aria-hidden="true" />
                                    {{ item.attachments.length }} {{ item.attachments.length === 1 ? 'Datei' : 'Dateien' }}
                                </span>
                                <span v-if="search.trim() && item.search_score">{{ Math.round(item.search_score) }} Punkte</span>
                                <v-chip v-if="item.appointment_completed_at" color="success" size="x-small" variant="tonal">
                                    Erledigt
                                </v-chip>
                                <v-chip
                                    v-else-if="reminderBadge(item.reminder_date, schoolToday)"
                                    class="materials-v2-appointment-status"
                                    :color="reminderBadge(item.reminder_date, schoolToday).color"
                                    size="x-small"
                                    variant="tonal">
                                    {{ reminderBadge(item.reminder_date, schoolToday).label }}
                                </v-chip>
                                <v-btn
                                    v-if="canUseOverviewAction(item)"
                                    class="materials-v2-appointment-completion"
                                    :prepend-icon="item.appointment_completed_at ? 'mdi-undo' : 'mdi-check-circle-outline'"
                                    :disabled="updatingAppointmentIds.has(item.id)"
                                    :aria-label="item.appointment_completed_at
                                        ? `${item.title} wieder öffnen`
                                        : `${item.title} als erledigt markieren`"
                                    size="small"
                                    variant="tonal"
                                    @click.stop="setAppointmentCompleted(item, !item.appointment_completed_at)">
                                    {{ item.appointment_completed_at ? 'Wieder öffnen' : 'Als erledigt markieren' }}
                                </v-btn>
                            </div>
                        </div>
                        <div v-else :id="`materials-v2-source-school-${item.id}`" class="materials-v2-source-school">
                            <v-icon icon="mdi-school-outline" size="16" aria-hidden="true" />
                            <span>{{ sourceSchoolName(item.school_id) }}</span>
                        </div>
                        <v-card-text v-if="!isAppointment(item)" class="materials-v2-card-content pa-2">
                            <div class="materials-v2-card-heading">
                                <span class="materials-v2-area-icon" aria-hidden="true">
                                    <v-icon :icon="item.todo_priority ? todoAppearance.icon : area.icon" size="20" />
                                </span>
                                <span :id="`materials-v2-area-${item.id}`" class="materials-v2-card-area">
                                    {{ item.todo_priority ? 'To-do' : area.label }}
                                </span>
                                <span
                                    v-if="itemCustomCategory(item)"
                                    :id="`materials-v2-card-category-${item.id}`"
                                    class="materials-v2-card-chip materials-v2-card-category">
                                    {{ itemCustomCategory(item) }}
                                </span>
                                <h2 class="materials-v2-card-title">
                                    <button
                                        v-if="canUseOverviewAction(item)"
                                        type="button"
                                        class="materials-v2-card-title-button"
                                        :aria-label="`Details zu ${item.title} öffnen`"
                                        :aria-describedby="cardDetailsDescription(item)"
                                        @click.stop="openEditDialog(item)">
                                        {{ item.title }}
                                    </button>
                                    <template v-else>{{ item.title }}</template>
                                </h2>
                            </div>
                            <div
                                :id="item.todo_priority ? `materials-v2-card-todo-${item.id}` : undefined"
                                class="materials-v2-card-metadata d-flex align-center flex-wrap ga-1">
                                <span v-if="item.todo_priority" class="materials-v2-todo-meta">
                                    {{ item.todo_completed_at ? 'Erledigt' : 'Offen' }}
                                </span>
                                <span
                                    v-if="item.todo_priority && item.todo_priority !== 'normal'"
                                    class="materials-v2-card-chip materials-v2-todo-card-priority"
                                    :aria-label="`Priorität ${todoPriorityLabel(item.todo_priority)}`">
                                    <v-icon icon="mdi-flag-outline" size="13" aria-hidden="true" />
                                    {{ todoPriorityLabel(item.todo_priority) }}
                                </span>
                                <v-btn
                                    v-if="item.todo_priority && canUseOverviewAction(item)"
                                    class="materials-v2-card-complete"
                                    :icon="item.todo_completed_at ? 'mdi-checkbox-marked-outline' : 'mdi-checkbox-blank-outline'"
                                    variant="text"
                                    size="x-small"
                                    :title="item.todo_completed_at ? 'Wieder öffnen' : 'Als erledigt markieren'"
                                    :aria-label="todoCompletionAction(item)"
                                    :disabled="updatingTodoIds.has(item.id)"
                                    @click.stop="updateTodo(item, { completed: !item.todo_completed_at })" />
                                <v-chip
                                    v-if="search.trim() && item.search_score"
                                    class="materials-v2-card-chip"
                                    size="x-small"
                                    variant="outlined">
                                    {{ Math.round(item.search_score) }} Punkte
                                </v-chip>
                                <v-chip
                                    v-if="item.processing_status !== 'ready'
                                        && supportsDocumentProcessing(itemSystemCategory(item))"
                                    class="materials-v2-card-chip"
                                    size="x-small"
                                    :style="{
                                        '--materials-v2-chip-accent':
                                            `rgb(var(--v-theme-${statusMeta(item.processing_status).color}, 97, 116, 130))`,
                                    }"
                                    variant="outlined"
                                    :prepend-icon="statusMeta(item.processing_status).icon">
                                    {{ statusMeta(item.processing_status).label }}
                                </v-chip>
                                <v-chip
                                    v-if="item.cluster"
                                    class="materials-v2-card-chip"
                                    size="x-small"
                                    variant="outlined"
                                    prepend-icon="mdi-folder-outline">
                                    {{ item.cluster.name }}
                                </v-chip>
                            </div>

                            <div
                                v-if="isNoteCategory(itemSystemCategory(item))"
                                class="materials-v2-note-sheet">
                                <p :id="`materials-v2-card-description-${item.id}`" class="materials-v2-note-preview">
                                    {{ item.description || 'Leere Notiz' }}
                                </p>
                            </div>
                            <p
                                v-else-if="item.description"
                                :id="`materials-v2-card-description-${item.id}`"
                                class="materials-v2-description"
                                :class="{ 'materials-v2-note-preview': usesNoteField(item) }">
                                {{ item.description }}
                            </p>

                            <a
                                v-if="isHttpUrl(item.link_url)"
                                class="materials-v2-link-target"
                                :href="normalizedHttpUrl(item.link_url)"
                                target="_blank"
                                rel="noopener noreferrer">
                                <v-icon
                                    :icon="isVideoCategory(itemSystemCategory(item)) ? 'mdi-play-circle-outline' : 'mdi-open-in-new'"
                                    size="16"
                                    aria-hidden="true" />
                                {{ isVideoCategory(itemSystemCategory(item)) ? 'Video öffnen' : 'Link öffnen' }}
                            </a>

                            <v-alert
                                v-if="supportsDocumentProcessing(itemSystemCategory(item)) && item.processing_error"
                                class="mb-4"
                                density="compact"
                                type="warning"
                                color="#663809"
                                variant="tonal">
                                {{ item.processing_error }}
                            </v-alert>

                            <p
                                v-if="item.attachments?.length"
                                :id="`materials-v2-card-files-${item.id}`"
                                class="materials-v2-file-summary">
                                <v-icon icon="mdi-folder-outline" size="14" aria-hidden="true" />
                                <span>
                                    {{ item.attachments.length }}
                                    <span class="d-sr-only">{{ item.attachments.length === 1 ? 'Datei' : 'Dateien' }}</span>
                                </span>
                            </p>
                        </v-card-text>
                        <v-overlay
                            v-if="!isAppointment(item)"
                            :model-value="cardPreviewId === item.id"
                            :disabled="materialDialog.open"
                            activator="parent"
                            open-on-hover
                            open-on-focus
                            :open-on-click="false"
                            :close-on-back="false"
                            :open-delay="220"
                            :close-delay="170"
                            :scrim="false"
                            location-strategy="connected"
                            location="bottom center"
                            scroll-strategy="reposition"
                            :offset="3"
                            :width="464"
                            :max-width="464"
                            :max-height="400"
                            transition="materials-v2-card-unfold"
                            class="materials-v2-card-preview-overlay"
                            :content-class="item.todo_priority
                                ? 'materials-v2-card-preview materials-v2-card-preview--todo'
                                : 'materials-v2-card-preview'"
                            :content-props="{ id: `materials-v2-card-preview-${item.id}`, role: 'tooltip' }"
                            :style="{ '--materials-v2-area-color': item.todo_priority ? todoAppearance.color : area.color }"
                            @update:model-value="updateCardPreview(item.id, $event)">
                            <div class="materials-v2-card-preview-heading">
                                <span class="materials-v2-area-icon" aria-hidden="true">
                                    <v-icon :icon="item.todo_priority ? todoAppearance.icon : area.icon" size="18" />
                                </span>
                                <span>{{ item.todo_priority ? 'To-do' : area.label }}</span>
                                <span class="materials-v2-card-preview-school">{{ sourceSchoolName(item.school_id) }}</span>
                            </div>
                            <h2 class="materials-v2-card-preview-title">{{ item.title }}</h2>
                            <p v-if="item.description" class="materials-v2-card-preview-description">{{ item.description }}</p>
                            <dl
                                v-if="itemCustomCategory(item) || item.cluster || item.duration_seconds || item.attachments?.length"
                                class="materials-v2-card-preview-details">
                                <div v-if="itemCustomCategory(item)">
                                    <dt>Kategorie</dt>
                                    <dd>{{ itemCustomCategory(item) }}</dd>
                                </div>
                                <div v-if="item.cluster">
                                    <dt>Materialgruppe</dt>
                                    <dd>{{ item.cluster.name }}</dd>
                                </div>
                                <div v-if="item.duration_seconds">
                                    <dt>Dauer</dt>
                                    <dd>{{ formatVideoDuration(item.duration_seconds) }}</dd>
                                </div>
                                <div v-if="item.attachments?.length">
                                    <dt>Dateien</dt>
                                    <dd>{{ item.attachments.length }}</dd>
                                </div>
                            </dl>
                        </v-overlay>
                    </v-card>
                    </div>
                </section>
            </div>

            <p v-else-if="isReminderListView" class="materials-v2-reminder-empty">
                {{ appointmentListScope === 'completed' ? 'Keine erledigten Termine gefunden.' : 'Keine Termine gefunden.' }}
            </p>

            <v-card v-else-if="!isAreaSelectionEmpty" class="materials-v2-empty" rounded="xl" elevation="0">
                <v-icon size="54" color="primary">
                    {{
                        isClusterView
                            ? 'mdi-folder-open-outline'
                            : hasActiveFilters
                              ? 'mdi-file-search-outline'
                              : 'mdi-folder-plus-outline'
                    }}
                </v-icon>
                <h2>
                    {{
                        isClusterView
                            ? (selectedCluster ? 'Dieser Cluster enthält noch keine Items' : 'Noch keine Cluster vorhanden')
                            : hasActiveFilters
                              ? (search.trim() ? 'Noch kein passender Treffer' : 'Keine Materialien in dieser Auswahl')
                              : 'Deine neue Materialsammlung ist leer'
                    }}
                </h2>
                <p v-if="isClusterView || search.trim() || !hasActiveFilters">
                    {{
                        isClusterView
                            ? (
                                selectedCluster
                                    ? 'Weise einem Termin, Screenshot, Link oder einer Notiz diesen Cluster zu.'
                                    : 'Cluster entstehen, sobald du sie einem Termin, Screenshot, Link oder einer Notiz zuweist.'
                            )
                            : hasActiveFilters
                              ? 'Versuche andere Begriffe oder nur einen Wortteil.'
                              : 'Erstelle dein erstes Material – mit oder ohne Kategorie.'
                    }}
                </p>
                <v-btn
                    v-if="!isClusterView && (!hasActiveFilters || isDefaultCategory(selectedCategory))"
                    color="primary"
                    rounded="xl"
                    :prepend-icon="createActionIcon(selectedCategory)"
                    @click="openCreateDialog">
                    {{ createActionLabel(selectedCategory, 'Erstes Material erstellen') }}
                </v-btn>
            </v-card>

            <div v-if="meta.last_page > 1" class="d-flex justify-center mt-7">
                <v-pagination
                    v-model="page"
                    :length="meta.last_page"
                    :total-visible="7"
                    rounded="circle"
                    @update:model-value="loadItems" />
            </div>
            </section>
            <section v-if="showReminderTodos" class="materials-v2-todos" aria-label="To-dos">
                <v-skeleton-loader v-if="loading && !todos.length" type="heading" aria-hidden="true" />
                <div v-else-if="!todos.length" class="materials-v2-todo-empty" role="status">
                    <span class="d-sr-only">Keine To-dos gefunden</span>
                </div>
                <ul v-else class="materials-v2-todo-list">
                    <li
                        v-for="todo in todos"
                        :key="todo.id"
                        class="materials-v2-todo"
                        :data-priority="todo.todo_priority"
                        :class="{ 'materials-v2-todo--completed': todo.todo_completed_at }">
                        <label class="materials-v2-todo-checkbox">
                            <input
                                type="checkbox"
                                :checked="Boolean(todo.todo_completed_at)"
                                :disabled="todo.can_edit === false || updatingTodoIds.has(todo.id)"
                                :aria-label="todoCompletionAction(todo)"
                                @change="changeTodoCompletion(todo, $event)" />
                        </label>
                        <div class="materials-v2-todo-copy">
                            <button type="button" class="materials-v2-todo-title" @click="openEditDialog(todo)">
                                <span>{{ todo.title }}</span>
                                <v-icon icon="mdi-chevron-right" size="18" aria-hidden="true" />
                            </button>
                            <div class="materials-v2-todo-actions">
                                <MaterialsV2TodoPriority
                                    v-if="todo.can_edit !== false"
                                    :model-value="todo.todo_priority"
                                    :options="todoPriorities"
                                    :label="`Priorität für ${todo.title}`"
                                    :disabled="updatingTodoIds.has(todo.id)"
                                    @update:model-value="updateTodo(todo, { todo_priority: $event })" />
                                <span v-else class="materials-v2-todo-meta">
                                    Priorität {{ todoPriorityLabel(todo.todo_priority) }}
                                </span>
                                <span v-if="todo.todo_completed_at || todo.can_edit === false"
                                    class="materials-v2-todo-meta materials-v2-todo-status">
                                    <v-icon v-if="todo.todo_completed_at" icon="mdi-check" size="14" aria-hidden="true" />
                                    {{ todo.todo_completed_at ? 'Erledigt' : 'Offen' }}
                                    <span v-if="todo.can_edit === false"> · {{ sourceSchoolName(todo.school_id) }}</span>
                                </span>
                            </div>
                        </div>
                    </li>
                </ul>
                <div v-if="todoMeta.last_page > 1" class="d-flex justify-center mt-7">
                    <v-pagination
                        v-model="todoPage"
                        aria-label="To-do-Seiten"
                        :length="todoMeta.last_page"
                        :total-visible="5"
                        rounded="circle"
                        @update:model-value="loadItems" />
                </div>
            </section>
            </div>
                </main>
            </div>
        </div>

        <v-dialog
            v-model="materialDialog.open"
            :scrollable="materialDialog.mode !== 'view'"
            aria-labelledby="materials-v2-material-dialog-title"
            persistent
            :max-width="isPlainLinkForm ? 940 : 744">
            <v-card
                rounded="xl"
                class="materials-v2-material-dialog"
                :class="{ 'materials-v2-material-dialog--stored': materialDialog.item }"
                :style="materialDialog.item
                    ? { '--materials-v2-area-color': materialDialog.item.todo_priority
                        ? todoAppearance.color
                        : areaForItem(materialDialog.item).color }
                    : undefined"
                @paste="handleSpecializedPaste">
                <v-card-title class="materials-v2-material-header">
                    <span class="materials-v2-material-header-icon" aria-hidden="true">
                        <v-icon :icon="materialDialogIcon" size="24" />
                    </span>
                    <div class="materials-v2-material-header-copy">
                        <h2 id="materials-v2-material-dialog-title">{{ materialDialogTitle }}</h2>
                        <dl
                            v-if="materialDialog.mode === 'create'"
                            class="materials-v2-target-school materials-v2-material-target">
                            <dt>Zielschule</dt>
                            <dd>{{ schoolName }}</dd>
                        </dl>
                    </div>
                    <v-btn
                        v-if="materialDialog.mode !== 'create'"
                        class="materials-v2-material-dialog-close"
                        icon="mdi-close"
                        size="small"
                        variant="text"
                        title="Schließen"
                        :aria-label="materialDialog.mode === 'view' ? 'Materialdetails schließen' : 'Material bearbeiten schließen'"
                        :disabled="materialDialog.saving"
                        @click="closeMaterialDialog" />
                </v-card-title>
                <v-card-text v-if="materialDialog.mode === 'view'" class="materials-v2-material-view pa-6 pt-3">
                    <p class="text-body-2 text-medium-emphasis mb-3">
                        <template v-if="!isAppointment(materialDialog.item)">
                            {{ sourceSchoolName(materialDialog.item.school_id) }} ·
                        </template>
                        Zum Bearbeiten in das Quellkonto wechseln.
                    </p>
                    <div class="d-flex flex-wrap align-center ga-2 mb-3">
                        <v-chip v-if="itemSystemCategory(materialDialog.item)" size="small">{{ itemSystemCategory(materialDialog.item) }}</v-chip>
                        <v-chip v-if="itemCustomCategory(materialDialog.item)" size="small" variant="outlined">
                            {{ itemCustomCategory(materialDialog.item) }}
                        </v-chip>
                        <v-chip v-if="materialDialog.item.cluster" size="small">{{ materialDialog.item.cluster.name }}</v-chip>
                        <v-chip v-if="materialDialog.item.todo_priority" size="small">
                            To-do · {{ materialDialog.item.todo_completed_at ? 'Erledigt' : 'Offen' }}
                        </v-chip>
                        <v-chip v-if="materialDialog.item.todo_priority" size="small" variant="outlined">
                            Priorität {{ todoPriorityLabel(materialDialog.item.todo_priority) }}
                        </v-chip>
                        <span v-if="isVideoCategory(itemSystemCategory(materialDialog.item)) && materialDialog.item.duration_seconds">
                            Dauer {{ formatVideoDuration(materialDialog.item.duration_seconds) }}
                        </span>
                        <span v-if="materialDialog.item.reminder_date">
                            {{ formatReminderDate(materialDialog.item.reminder_date) }}
                            {{ calendarEventTime(materialDialog.item) }}
                        </span>
                    </div>
                    <p v-if="materialDialog.item.description" class="materials-v2-description mb-3">
                        {{ materialDialog.item.description }}
                    </p>
                    <a
                        v-if="isHttpUrl(materialDialog.item.link_url)"
                        class="materials-v2-link-preview mb-3"
                        :href="normalizedHttpUrl(materialDialog.item.link_url)"
                        target="_blank"
                        rel="noopener noreferrer">
                        {{ linkDisplay(materialDialog.item.link_url) }}
                        <v-icon size="16">mdi-open-in-new</v-icon>
                    </a>
                    <ul v-if="materialDialog.item.attachments?.length" class="list-unstyled">
                        <li
                            v-for="attachment in materialDialog.item.attachments"
                            :key="attachment.id"
                            class="materials-v2-attachment-row">
                            <button
                                type="button"
                                class="materials-v2-attachment-name"
                                @click="previewAttachment(attachment)">
                                {{ attachment.original_name }}
                            </button>
                            <span class="materials-v2-file-size">{{ formatFileSize(attachment.size_bytes) }}</span>
                            <v-btn
                                :href="attachment.download_url"
                                icon="mdi-download"
                                size="small"
                                variant="text"
                                :aria-label="`${attachment.original_name} herunterladen`" />
                        </li>
                    </ul>
                    <div class="d-flex flex-wrap ga-2">
                        <v-chip v-for="keyword in materialDialog.item.user_keywords" :key="keyword" size="small">
                            {{ keyword }}
                        </v-chip>
                    </div>
                </v-card-text>
                <v-card-text
                    v-else
                    class="materials-v2-material-body"
                    :class="{ 'materials-v2-material-body--link': isPlainLinkForm }">
                    <div class="materials-v2-material-main">
                        <h3 v-if="isPlainLinkForm" class="materials-v2-material-panel-title">Inhalt</h3>
                        <v-text-field
                            v-model="materialForm.title"
                            label="Titel"
                            density="comfortable"
                            variant="outlined"
                            hide-details="auto"
                            maxlength="255"
                            counter
                            :persistent-counter="isReminderForm && (materialDialog.mode === 'create' || isTodoForm)"
                            autofocus
                            :error-messages="materialErrorMessages('title')"
                            :disabled="materialDialog.saving"
                            @update:model-value="hasEditedMaterialTitle = Boolean($event?.trim())"
                            @blur="validateMaterialField('title')" />
                        <fieldset
                            v-if="isReminderForm && materialDialog.mode === 'create'"
                            class="materials-v2-reminder-kind"
                            :disabled="materialDialog.saving">
                            <legend>Art des Eintrags</legend>
                            <div class="materials-v2-reminder-options">
                                <label
                                    class="materials-v2-reminder-option"
                                    :style="{ '--reminder-option-accent': reminderArea.color }">
                                    <input
                                        v-model="materialForm.reminderKind"
                                        type="radio"
                                        name="reminder-kind"
                                        value="appointment"
                                        aria-labelledby="materials-v2-appointment-label"
                                        aria-describedby="materials-v2-appointment-description" />
                                    <span class="materials-v2-reminder-option-surface">
                                        <span class="materials-v2-reminder-option-icon">
                                            <v-icon :icon="reminderArea.icon" size="21" aria-hidden="true" />
                                        </span>
                                        <span>
                                            <strong id="materials-v2-appointment-label">Termin</strong>
                                            <small id="materials-v2-appointment-description">Mit Datum</small>
                                        </span>
                                        <v-icon class="materials-v2-reminder-option-check" icon="mdi-check" size="18" aria-hidden="true" />
                                    </span>
                                </label>
                                <label class="materials-v2-reminder-option">
                                    <input
                                        v-model="materialForm.reminderKind"
                                        type="radio"
                                        name="reminder-kind"
                                        value="todo"
                                        aria-labelledby="materials-v2-todo-label"
                                        aria-describedby="materials-v2-todo-description" />
                                    <span class="materials-v2-reminder-option-surface">
                                        <span class="materials-v2-reminder-option-icon">
                                            <v-icon :icon="todoAppearance.icon" size="21" aria-hidden="true" />
                                        </span>
                                        <span>
                                            <strong id="materials-v2-todo-label">To-do</strong>
                                            <small id="materials-v2-todo-description">Ohne Datum</small>
                                        </span>
                                        <v-icon class="materials-v2-reminder-option-check" icon="mdi-check" size="18" aria-hidden="true" />
                                    </span>
                                </label>
                            </div>
                        </fieldset>
                        <div v-if="isTodoForm && materialDialog.mode === 'edit'" class="materials-v2-todo-edit-options">
                            <div>
                                <div class="materials-v2-todo-edit-label">Priorität</div>
                                <MaterialsV2TodoPriority
                                    :model-value="materialForm.todoPriority ?? materialDialog.item.todo_priority"
                                    :options="todoPriorities"
                                    label="Priorität"
                                    :disabled="materialDialog.saving"
                                    @update:model-value="materialForm.todoPriority = $event" />
                                <p v-if="formErrors.todo_priority.length" class="text-error text-caption" role="alert">
                                    {{ formErrors.todo_priority.join(' ') }}
                                </p>
                            </div>
                            <label class="materials-v2-todo-edit-completion">
                                <input
                                    type="checkbox"
                                    :checked="materialForm.todoCompleted ?? Boolean(materialDialog.item.todo_completed_at)"
                                    :disabled="materialDialog.saving"
                                    @change="materialForm.todoCompleted = $event.target.checked" />
                                Erledigt
                            </label>
                            <p v-if="formErrors.completed.length" class="text-error text-caption" role="alert">
                                {{ formErrors.completed.join(' ') }}
                            </p>
                        </div>
                        <div v-if="isReminderForm && !isTodoForm" class="materials-v2-reminder-fields">
                            <v-text-field
                                v-model="materialForm.reminderDate"
                                type="date"
                                label="Datum"
                                density="comfortable"
                                variant="outlined"
                                hide-details="auto"
                                prepend-inner-icon="mdi-calendar-blank-outline"
                                :error-messages="materialErrorMessages('reminder_date')"
                                :disabled="materialDialog.saving"
                                @blur="validateMaterialField('reminder_date')" />
                            <v-text-field
                                v-model="materialForm.reminderTime"
                                type="time"
                                label="Beginn (optional)"
                                density="comfortable"
                                variant="outlined"
                                hide-details="auto"
                                clearable
                                prepend-inner-icon="mdi-clock-outline"
                                :error-messages="materialErrorMessages('reminder_time')"
                                :disabled="materialDialog.saving"
                                @blur="validateMaterialField('reminder_time')" />
                            <v-text-field
                                v-model="materialForm.reminderEndTime"
                                type="time"
                                label="Ende (optional)"
                                density="comfortable"
                                variant="outlined"
                                hide-details="auto"
                                clearable
                                prepend-inner-icon="mdi-clock-outline"
                                :error-messages="materialErrorMessages('reminder_end_time')"
                                :disabled="materialDialog.saving"
                                @blur="validateMaterialField('reminder_end_time')" />
                        </div>
                        <section
                            v-if="isScreenshotForm && materialDialog.mode === 'create'"
                            class="materials-v2-screenshot-input">
                            <div
                                class="materials-v2-screenshot-paste-zone"
                                tabindex="0"
                                role="button"
                                aria-label="Screenshot aus der Zwischenablage einfügen"
                                @click="focusScreenshotPasteZone">
                                <img
                                    v-if="screenshotPreviewUrl"
                                    class="materials-v2-screenshot-preview"
                                    :src="screenshotPreviewUrl"
                                    alt="Vorschau des ausgewählten Screenshots" />
                                <template v-else>
                                    <v-icon size="42" color="primary">mdi-content-paste</v-icon>
                                    <strong>Screenshot mit Strg+V einfügen</strong>
                                    <span>Klicke hier und füge das Bild aus der Zwischenablage ein.</span>
                                </template>
                            </div>
                            <v-file-input
                                :model-value="materialForm.attachments"
                                class="mt-3"
                                label="Oder Bild auswählen"
                                density="comfortable"
                                variant="outlined"
                                hide-details="auto"
                                accept="image/png,image/jpeg,image/gif,image/webp"
                                chips
                                show-size
                                prepend-icon=""
                                prepend-inner-icon="mdi-image-plus-outline"
                                :error-messages="materialErrorMessages('attachments')"
                                :disabled="materialDialog.saving"
                                @update:model-value="setScreenshotFiles" />
                        </section>
                        <section v-if="isLinkForm" class="materials-v2-link-input">
                            <div
                                v-if="materialDialog.mode === 'create'"
                                class="materials-v2-link-paste-zone"
                                tabindex="0"
                                role="button"
                                aria-label="Link aus der Zwischenablage einfügen"
                                @click="focusLinkPasteZone">
                                <v-icon size="36" color="primary">
                                    {{ materialForm.linkUrl ? 'mdi-link-check' : 'mdi-content-paste' }}
                                </v-icon>
                                <strong v-if="materialForm.linkUrl">{{ linkDisplay(materialForm.linkUrl) }}</strong>
                                <strong v-else>Link mit Strg+V einfügen</strong>
                                <span>
                                    {{
                                        materialForm.linkUrl
                                            ? 'Der Link wurde aus der Zwischenablage übernommen.'
                                            : 'Klicke hier und füge eine Webadresse aus der Zwischenablage ein.'
                                    }}
                                </span>
                            </div>
                            <div
                                class="materials-v2-link-fields"
                                :class="{ 'materials-v2-link-fields--video': isVideoForm }">
                                <v-text-field
                                    v-model="materialForm.linkUrl"
                                    type="url"
                                    label="Webadresse"
                                    placeholder="https://example.com"
                                    density="comfortable"
                                    variant="outlined"
                                    hide-details="auto"
                                    clearable
                                    prepend-inner-icon="mdi-link-variant"
                                    :error-messages="materialErrorMessages('link_url')"
                                    :loading="linkPreview.state === 'checking'"
                                    :disabled="materialDialog.saving"
                                    @blur="validateMaterialField('link_url'); inspectLinkUrl({ force: true })" />
                                <v-text-field
                                    v-if="isVideoForm"
                                    v-model="materialForm.duration"
                                    label="Dauer"
                                    placeholder="4:05"
                                    hint="Optional · M:ss oder H:mm:ss, z. B. 4:05"
                                    persistent-hint
                                    density="comfortable"
                                    variant="outlined"
                                    hide-details="auto"
                                    prepend-inner-icon="mdi-timer-outline"
                                    maxlength="12"
                                    :error-messages="invalidVideoDuration
                                        ? ['Bitte eine Dauer im Format M:ss oder H:mm:ss eingeben.']
                                        : formErrors.duration_seconds"
                                    :disabled="materialDialog.saving" />
                                <a
                                    v-if="isHttpUrl(materialForm.linkUrl)"
                                    class="materials-v2-link-test"
                                    :href="normalizedHttpUrl(materialForm.linkUrl)"
                                    target="_blank"
                                    rel="noopener noreferrer">
                                    Link in neuem Tab testen
                                    <v-icon size="16" aria-hidden="true">mdi-open-in-new</v-icon>
                                </a>
                            </div>
                            <v-alert
                                v-if="linkPreview.state !== 'idle'"
                                class="materials-v2-link-status"
                                :type="linkPreviewAlertType"
                                :title="linkPreviewAlertTitle"
                                :text="linkPreview.message"
                                density="compact"
                                variant="tonal" />
                        </section>
                        <v-file-input
                            v-if="isFileForm && materialDialog.mode === 'create'"
                            v-model="materialForm.attachments"
                            class="materials-v2-file-input"
                            label="Dateien auswählen"
                            density="comfortable"
                            variant="outlined"
                            hide-details="auto"
                            multiple
                            chips
                            :show-size="1024"
                            counter
                            prepend-icon=""
                            prepend-inner-icon="mdi-file-multiple-outline"
                            :accept="fileInputAccept"
                            :hint="`Bis zu 10 Dateien · maximal ${maxUploadSizeLabel} je Datei`"
                            persistent-hint
                            :error-messages="materialErrorMessages('attachments')"
                            :disabled="materialDialog.saving" />
                        <v-file-input
                            v-if="materialDialog.mode === 'create' && !isDefaultForm"
                            v-model="materialForm.attachments"
                            label="Dateien (optional)"
                            density="comfortable"
                            variant="outlined"
                            hide-details="auto"
                            multiple
                            chips
                            show-size
                            counter
                            prepend-icon=""
                            prepend-inner-icon="mdi-paperclip"
                            :error-messages="formErrors.attachments"
                            :disabled="materialDialog.saving" />
                        <section
                            v-if="materialDialog.mode === 'edit' && (
                                materialDialog.item?.attachments?.length || (!isReminderForm && !isLinkForm && !isNoteForm)
                            )"
                            class="materials-v2-edit-attachments">
                            <div class="materials-v2-edit-attachments-heading">
                                <div class="materials-v2-attachment-heading">
                                    <v-icon size="18">mdi-paperclip</v-icon>
                                    Dateien
                                    <span>({{ materialDialog.item?.attachments?.length || 0 }})</span>
                                </div>
                                <v-btn
                                    v-if="!isScreenshotForm && !isLinkForm && !isReminderForm && !isNoteForm"
                                    icon="mdi-paperclip-plus"
                                    size="x-small"
                                    variant="plain"
                                    title="Dateien hinzufügen"
                                    aria-label="Dateien hinzufügen"
                                    @click="openAttachmentDialog(materialDialog.item)" />
                            </div>

                            <v-btn
                                v-if="supportsDocumentProcessing(itemSystemCategory(materialDialog.item))
                                    && ['failed', 'partial'].includes(materialDialog.item.processing_status)"
                                prepend-icon="mdi-file-refresh-outline"
                                size="small"
                                class="materials-v2-material-action"
                                variant="text"
                                @click="retryProcessing(materialDialog.item)">
                                Verarbeitung erneut starten
                            </v-btn>
                            <div
                                v-if="materialDialog.item?.attachments?.length"
                                class="materials-v2-edit-attachment-list">
                                <div
                                    v-for="attachment in materialDialog.item.attachments"
                                    :key="`edit-attachment-${attachment.id}`"
                                    class="materials-v2-attachment-row">
                                    <v-icon size="20" color="primary">{{ attachmentIcon(attachment) }}</v-icon>
                                    <button
                                        type="button"
                                        class="materials-v2-attachment-name materials-v2-edit-attachment-name"
                                        @click="previewAttachment(attachment)">
                                        {{ attachment.original_name }}
                                    </button>
                                    <span class="materials-v2-file-size">{{ formatFileSize(attachment.size_bytes) }}</span>
                                    <v-btn
                                        icon="mdi-eye-outline"
                                        size="x-small"
                                        variant="text"
                                        title="Vorschau"
                                        :aria-label="`${attachment.original_name} in der Vorschau öffnen`"
                                        @click="previewAttachment(attachment)" />
                                    <v-btn
                                        :href="attachment.download_url"
                                        target="_blank"
                                        icon="mdi-download"
                                        size="x-small"
                                        variant="text"
                                        title="Herunterladen" />
                                    <v-btn
                                        icon="mdi-close"
                                        size="x-small"
                                        variant="text"
                                        color="error"
                                        title="Datei entfernen"
                                        @click="removeAttachment(materialDialog.item, attachment)" />
                                </div>
                            </div>
                            <p v-else class="materials-v2-edit-attachments-empty">Keine Dateien vorhanden.</p>
                        </section>
                        <v-textarea
                            v-model="materialForm.description"
                            :class="{ 'materials-v2-note-body': isNoteForm }"
                            :label="
                                isNoteForm
                                    ? 'Notiz'
                                    : isReminderForm || isLinkForm
                                      ? 'Notiz (optional)'
                                      : 'Beschreibung (optional)'
                            "
                            density="comfortable"
                            variant="outlined"
                            hide-details="auto"
                            rows="3"
                            auto-grow
                            maxlength="10000"
                            :error-messages="materialErrorMessages('description')"
                            :disabled="materialDialog.saving"
                            @blur="validateMaterialField('description')" />
                    </div>
                    <div class="materials-v2-material-meta">
                        <section class="materials-v2-material-assignment" aria-labelledby="materials-v2-material-assignment-title">
                            <h3 id="materials-v2-material-assignment-title">Zuordnung</h3>
                            <div
                                class="materials-v2-material-assignment-fields"
                                :class="{ 'materials-v2-material-assignment-fields--reminder': isReminderForm }">
                                <v-select
                                    v-model="materialForm.category"
                                    class="materials-v2-system-chooser"
                                    label="Bereich"
                                    :items="systemCategoryOptions"
                                    item-title="name"
                                    item-value="value"
                                    density="comfortable"
                                    variant="outlined"
                                    hide-details="auto"
                                    :error-messages="materialErrorMessages('system_category')"
                                    :disabled="materialDialog.saving || (materialDialog.mode === 'edit' && isTodoForm)" />
                                <v-combobox
                                    v-model="materialForm.personalCategory"
                                    class="materials-v2-category-chooser"
                                    label="Kategorien"
                                    density="comfortable"
                                    variant="outlined"
                                    hide-details="auto"
                                    maxlength="255"
                                    clearable
                                    :items="categoryOptions"
                                    :return-object="false"
                                    :error-messages="materialErrorMessages('custom_category')"
                                    :disabled="materialDialog.saving"
                                    hint="Bestehende Kategorie wählen oder eine neue eingeben"
                                    :persistent-hint="!isReminderForm"
                                    @blur="validateMaterialField('custom_category')" />
                                <v-text-field
                                    v-if="!isReminderForm && (materialDialog.mode === 'edit' || isDocumentForm)"
                                    v-model="materialForm.keywords"
                                    class="materials-v2-keywords-field"
                                    label="Eigene Stichworte (optional)"
                                    hint="Mit Komma trennen, z. B. Bruchrechnen, Übung, 2. Klasse"
                                    persistent-hint
                                    density="comfortable"
                                    variant="outlined"
                                    hide-details="auto"
                                    prepend-inner-icon="mdi-tag-multiple-outline"
                                    :error-messages="materialErrorMessages('user_keywords')"
                                    :disabled="materialDialog.saving"
                                    @blur="validateMaterialField('user_keywords')" />
                        <section
                            v-if="isClusterableForm"
                            class="materials-v2-material-assignment materials-v2-material-cluster"
                            :aria-labelledby="isReminderForm ? undefined : 'materials-v2-material-cluster-title'">
                            <h3 v-if="!isReminderForm" id="materials-v2-material-cluster-title">Cluster-Zuordnung</h3>
                            <v-combobox
                                v-model="materialForm.clusterName"
                                class="materials-v2-cluster-chooser"
                                label="Cluster (optional)"
                                density="comfortable"
                                variant="outlined"
                                hide-details="auto"
                                maxlength="255"
                                clearable
                                always-filter
                                :items="clusterOptions"
                                :return-object="false"
                                :custom-filter="clusterSearchFilter"
                                :error-messages="materialErrorMessages('cluster_name')"
                                :disabled="materialDialog.saving"
                                prepend-inner-icon="mdi-folder-search-outline"
                                no-data-text="Kein ähnlicher Cluster gefunden"
                                :hide-no-data="false"
                                hint="Tippen, um Cluster auch über Wortteile oder kleine Tippfehler zu finden"
                                :persistent-hint="!isReminderForm"
                                @blur="validateMaterialField('cluster_name')" />
                        </section>
                            </div>
                        </section>
                        <section
                            v-if="materialDialog.mode === 'edit' && (!isDefaultForm || isFileForm)"
                            class="materials-v2-automatic-tag-review">
                            <div class="materials-v2-automatic-tag-heading">
                                <div class="materials-v2-automatic-tag-summary">
                                    <span class="materials-v2-automatic-tag-label">Automatisch erkannte Tags:</span>
                                    <span class="materials-v2-automatic-tag-names">{{ automaticTagNames || 'Keine' }}</span>
                                </div>
                                <v-btn
                                    v-if="!isAutomaticTagEditing"
                                    class="materials-v2-automatic-tag-edit"
                                    icon="mdi-pencil-outline"
                                    size="x-small"
                                    variant="plain"
                                    title="Automatische Tags bearbeiten"
                                    aria-label="Automatische Tags bearbeiten"
                                    @click="isAutomaticTagEditing = true" />
                                <v-btn
                                    v-else
                                    class="materials-v2-automatic-tag-edit"
                                    icon="mdi-check"
                                    size="x-small"
                                    variant="plain"
                                    title="Bearbeitung beenden"
                                    aria-label="Bearbeitung beenden"
                                    @click="isAutomaticTagEditing = false" />
                            </div>

                            <div v-if="isAutomaticTagEditing" class="materials-v2-automatic-tag-editor">
                                <div class="materials-v2-automatic-tag-editor-heading">
                                    <span>Tag-Verwaltung</span>
                                    <v-btn
                                        icon="mdi-refresh"
                                        size="x-small"
                                        variant="plain"
                                        title="Automatische Tags neu berechnen"
                                        aria-label="Automatische Tags neu berechnen"
                                        :loading="tagAction.type === 'recalculate'"
                                        @click="recalculateAutomaticTags(materialDialog.item)" />
                                </div>

                                <div
                                    v-if="materialDialog.item?.automatic_tag_suggestions?.length"
                                    class="materials-v2-automatic-tag-list">
                                    <div
                                        v-for="suggestion in materialDialog.item.automatic_tag_suggestions"
                                        :key="`review-${suggestion.attachment_id}-${suggestion.name}`"
                                        class="materials-v2-automatic-tag-row">
                                        <v-chip color="primary" variant="tonal" size="x-small">
                                            {{ suggestion.rank }}. {{ suggestion.name }}
                                        </v-chip>
                                        <span class="materials-v2-automatic-tag-meta">
                                            {{ suggestion.score }} Punkte · {{ suggestion.language.toUpperCase() }}
                                        </span>
                                        <v-btn
                                            icon="mdi-tag-plus-outline"
                                            size="x-small"
                                            variant="plain"
                                            color="secondary"
                                            title="Als eigenes Suchwort übernehmen"
                                            :loading="isTagAction('convert', suggestion.name)"
                                            @click="convertAutomaticTag(materialDialog.item, suggestion)" />
                                        <v-btn
                                            icon="mdi-close"
                                            size="x-small"
                                            variant="plain"
                                            color="error"
                                            title="Automatischen Tag entfernen"
                                            :loading="isTagAction('remove', suggestion.name)"
                                            @click="removeAutomaticTag(materialDialog.item, suggestion)" />
                                    </div>
                                </div>
                                <p v-else class="materials-v2-automatic-tag-empty">
                                    Für dieses Material wurden keine ausreichend relevanten automatischen Tags gefunden.
                                </p>

                                <div
                                    v-if="materialDialog.item?.attachments?.length"
                                    class="materials-v2-tag-status-list">
                                    <div
                                        v-for="attachment in materialDialog.item.attachments"
                                        :key="`tag-status-${attachment.id}`"
                                        class="materials-v2-tag-status-row">
                                        <span class="materials-v2-tag-status-name">{{ attachment.original_name }}</span>
                                        <v-chip
                                            size="x-small"
                                            :color="keywordStatusMeta(attachment.keyword_extraction_status).color"
                                            variant="tonal">
                                            {{ keywordStatusMeta(attachment.keyword_extraction_status).label }}
                                        </v-chip>
                                        <span
                                            v-if="attachment.keywords_extracted_at"
                                            class="text-caption text-medium-emphasis">
                                            {{ formatDateTime(attachment.keywords_extracted_at) }}
                                        </span>
                                        <div
                                            v-if="attachment.keyword_extraction_error"
                                            class="text-caption text-error flex-1-1-100">
                                            {{ attachment.keyword_extraction_error }}
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </section>
                    </div>
                </v-card-text>
                <v-card-actions v-if="materialDialog.mode !== 'view'" class="materials-v2-material-footer">
                    <v-btn
                        v-if="materialDialog.mode === 'edit' && materialDialog.item?.can_edit !== false"
                        class="materials-v2-material-action materials-v2-material-delete"
                        color="error"
                        variant="text"
                        prepend-icon="mdi-delete-outline"
                        :disabled="materialDialog.saving"
                        @click="openDeleteDialog(materialDialog.item)">
                        Löschen
                    </v-btn>
                    <div class="materials-v2-material-footer-primary">
                        <v-btn
                            class="materials-v2-material-action"
                            variant="text"
                            :disabled="materialDialog.saving"
                            @click="closeMaterialDialog">
                            Abbrechen
                        </v-btn>
                        <v-btn
                            class="materials-v2-material-action"
                            color="primary"
                            variant="flat"
                            rounded="lg"
                            :loading="materialDialog.saving"
                            :disabled="
                                !materialForm.title.trim()
                                || (isReminderForm && !isTodoForm && !materialForm.reminderDate)
                                || (isScreenshotForm && materialDialog.mode === 'create' && !screenshotFile)
                                || (isFileForm && materialDialog.mode === 'create' && !materialFiles.length)
                                || (isLinkForm && !materialForm.linkUrl.trim() && !canKeepLegacyVideoWithoutLink)
                                || (isLinkForm && linkPreview.state === 'checking')
                                || (isVideoForm && invalidVideoDuration)
                                || (isNoteForm && !materialForm.description.trim())
                            "
                            @click="saveMaterial()">
                            {{ materialDialog.mode === 'create' ? (isDefaultForm ? 'Hinzufügen' : 'Erstellen') : 'Speichern' }}
                        </v-btn>
                    </div>
                </v-card-actions>
            </v-card>
        </v-dialog>

        <v-dialog
            v-model="categoryDialog.open"
            class="materials-v2-category-dialog"
            persistent
            max-width="520">
            <v-card rounded="xl">
                <v-card-title class="materials-v2-dialog-title">
                    <v-icon color="primary" class="mr-2">mdi-shape-plus-outline</v-icon>
                    {{ categoryDialog.mode === 'create' ? 'Kategorie erstellen' : 'Kategorie bearbeiten' }}
                </v-card-title>
                <v-card-text class="px-6 pb-2">
                    <dl v-if="categoryDialog.mode === 'create'" class="materials-v2-target-school">
                        <dt>Zielschule</dt>
                        <dd>{{ schoolName }}</dd>
                    </dl>
                    <v-text-field
                        v-model="categoryDialog.name"
                        label="Name"
                        variant="outlined"
                        maxlength="255"
                        counter
                        autofocus
                        :error-messages="categoryDialog.error"
                        :disabled="categoryDialog.saving"
                        @update:model-value="categoryDialog.warning = ''"
                        @keydown.enter.prevent="saveCategory" />
                    <v-alert
                        v-if="categoryDialog.warning"
                        class="materials-v2-category-warning mt-3"
                        type="warning"
                        variant="tonal"
                        density="compact">
                        {{ categoryDialog.warning }}
                    </v-alert>
                </v-card-text>
                <v-card-actions class="px-6 pb-5">
                    <v-spacer />
                    <v-btn
                        variant="text"
                        :disabled="categoryDialog.saving"
                        @click="closeCategoryDialog">
                        Abbrechen
                    </v-btn>
                    <v-btn
                        color="primary"
                        rounded="lg"
                        :loading="categoryDialog.saving"
                        :disabled="!categoryDialog.name.trim()"
                        @click="saveCategory">
                        {{ categoryDialog.mode === 'create' ? 'Erstellen' : 'Speichern' }}
                    </v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>

        <v-dialog v-model="categoryDeleteDialog.open" persistent max-width="500">
            <v-card rounded="xl">
                <v-card-title>Kategorie löschen?</v-card-title>
                <v-card-text>
                    Die leere Kategorie <strong>{{ categoryDeleteDialog.name }}</strong> wird dauerhaft gelöscht.
                </v-card-text>
                <v-card-actions class="px-6 pb-5">
                    <v-spacer />
                    <v-btn
                        variant="text"
                        :disabled="categoryDeleteDialog.saving"
                        @click="closeCategoryDeleteDialog">
                        Abbrechen
                    </v-btn>
                    <v-btn
                        color="error"
                        :loading="categoryDeleteDialog.saving"
                        @click="deleteCategory">
                        Löschen
                    </v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>

        <v-dialog v-model="categorySuggestionDialog.open" persistent max-width="560">
            <v-card rounded="xl">
                <v-card-title class="materials-v2-dialog-title">
                    <v-icon color="warning" class="mr-2">mdi-spellcheck</v-icon>
                    Ähnliche Kategorie gefunden
                </v-card-title>
                <v-card-text class="px-6 pb-2">
                    Du hast <strong>„{{ categorySuggestionDialog.entered }}“</strong> eingegeben.
                    Es gibt bereits die ähnliche Kategorie
                    <strong>„{{ categorySuggestionDialog.existing }}“</strong>.
                    Welche möchtest du verwenden?
                </v-card-text>
                <v-card-actions class="px-6 pb-5 flex-wrap ga-2">
                    <v-btn variant="text" @click="categorySuggestionDialog.open = false">Abbrechen</v-btn>
                    <v-spacer />
                    <v-btn variant="tonal" color="secondary" @click="keepNewCategory">
                        Neue Kategorie anlegen
                    </v-btn>
                    <v-btn color="primary" @click="useSuggestedCategory">
                        Bestehende übernehmen
                    </v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>

        <v-dialog v-model="clusterSuggestionDialog.open" persistent max-width="560">
            <v-card rounded="xl">
                <v-card-title class="materials-v2-dialog-title">
                    <v-icon color="warning" class="mr-2">mdi-folder-search-outline</v-icon>
                    Ähnlicher Cluster gefunden
                </v-card-title>
                <v-card-text class="px-6 pb-2">
                    Du hast <strong>„{{ clusterSuggestionDialog.entered }}“</strong> eingegeben.
                    Es gibt bereits den ähnlichen Cluster
                    <strong>„{{ clusterSuggestionDialog.existing }}“</strong>.
                    Welchen möchtest du verwenden?
                </v-card-text>
                <v-card-actions class="px-6 pb-5 flex-wrap ga-2">
                    <v-btn variant="text" @click="clusterSuggestionDialog.open = false">Abbrechen</v-btn>
                    <v-spacer />
                    <v-btn variant="tonal" color="secondary" @click="keepNewCluster">
                        Neuen Cluster anlegen
                    </v-btn>
                    <v-btn color="primary" @click="useSuggestedCluster">
                        Bestehenden übernehmen
                    </v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>

        <v-dialog v-model="previewDialog.open" max-width="1200" scrollable>
            <v-card rounded="xl" class="materials-v2-preview-card">
                <v-card-title class="materials-v2-dialog-title materials-v2-preview-title">
                    <v-icon color="primary" class="mr-2">{{ attachmentIcon(previewDialog.attachment || {}) }}</v-icon>
                    <span class="materials-v2-preview-name">
                        {{ previewDialog.attachment?.original_name || 'Datei' }}
                    </span>
                    <v-spacer />
                    <v-btn
                        v-if="previewDialog.attachment?.preview_url"
                        :href="previewDialog.attachment.preview_url"
                        target="_blank"
                        icon="mdi-open-in-new"
                        size="small"
                        variant="text"
                        title="In neuem Tab öffnen" />
                    <v-btn
                        v-if="previewDialog.attachment?.download_url"
                        :href="previewDialog.attachment.download_url"
                        target="_blank"
                        icon="mdi-download"
                        size="small"
                        variant="text"
                        title="Herunterladen" />
                    <v-btn
                        icon="mdi-close"
                        size="small"
                        variant="text"
                        title="Vorschau schließen"
                        @click="closePreviewDialog" />
                </v-card-title>
                <v-card-text class="materials-v2-preview-body">
                    <CurriculumPdfPreview
                        v-if="previewDialog.open && isPdfPreview && previewDialog.attachment?.preview_url"
                        :key="previewDialog.attachment.id"
                        class="materials-v2-preview-frame"
                        :document-id="previewDialog.attachment.id"
                        :src="previewDialog.attachment.preview_url" />
                    <iframe
                        v-else-if="previewDialog.open && previewDialog.attachment?.preview_url"
                        class="materials-v2-preview-frame"
                        :src="previewDialog.attachment.preview_url"
                        :title="`Vorschau: ${previewDialog.attachment.original_name}`"
                        sandbox="allow-downloads allow-same-origin" />
                </v-card-text>
            </v-card>
        </v-dialog>

        <v-dialog v-model="attachmentDialog.open" persistent max-width="600">
            <v-card rounded="xl">
                <v-card-title class="materials-v2-dialog-title">
                    <v-icon color="primary" class="mr-2">mdi-paperclip-plus</v-icon>
                    Dateien hinzufügen
                </v-card-title>
                <v-card-text class="pa-6 pt-3">
                    <div class="text-body-2 text-medium-emphasis mb-4">{{ attachmentDialog.item?.title }}</div>
                    <v-file-input
                        v-model="attachmentDialog.files"
                        label="Dateien auswählen"
                        variant="outlined"
                        multiple
                        chips
                        show-size
                        counter
                        prepend-icon=""
                        prepend-inner-icon="mdi-paperclip"
                        :error-messages="attachmentDialog.error"
                        :disabled="attachmentDialog.saving" />
                </v-card-text>
                <v-card-actions class="px-6 pb-5">
                    <v-spacer />
                    <v-btn variant="text" :disabled="attachmentDialog.saving" @click="closeAttachmentDialog">Abbrechen</v-btn>
                    <v-btn
                        color="primary"
                        :loading="attachmentDialog.saving"
                        :disabled="!(attachmentDialog.files || []).length"
                        @click="saveAttachments">
                        Hochladen
                    </v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>

        <v-dialog v-model="deleteDialog.open" class="materials-v2-delete-confirmation" persistent max-width="500">
            <v-card rounded="xl">
                <v-card-title>Material löschen?</v-card-title>
                <v-card-text>
                    <strong>{{ deleteDialog.item?.title }}</strong>
                    wird aus der Materialverwaltung entfernt.
                </v-card-text>
                <v-card-actions class="px-6 pb-5">
                    <v-spacer />
                    <v-btn variant="text" :disabled="deleteDialog.saving" @click="deleteDialog.open = false">Abbrechen</v-btn>
                    <v-btn color="error" :loading="deleteDialog.saving" @click="deleteMaterial">Löschen</v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>
    </v-container>
</template>

<script setup>
import { computed, defineAsyncComponent, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { storeToRefs } from 'pinia'
import { useRoute, useRouter } from 'vue-router'
import axios from 'axios'
import { index as personalTimetableIndex } from '@/actions/App/Http/Controllers/Admin/Teaching/PersonalTimetableController'
import { materialsV2Api } from '@/domains/materialsV2/api'
import {
    buildCalendarDays,
    calendarEventTime,
    calendarLessonsByDay,
    calendarPeriodLabel as buildCalendarPeriodLabel,
    calendarVisibleRange as buildCalendarVisibleRange,
    calendarWeekNumber,
    formatCalendarDate,
    isCalendarDate,
    moveCalendarDate,
    parseCalendarDate,
} from '@/domains/materialsV2/calendar'
import {
    allCategoriesValue,
    attachmentIcon,
    categoryIcon,
    createActionIcon,
    createActionLabel,
    formatDateTime,
    formatFileSize,
    formatReminderDate,
    formatVideoDuration,
    fuzzyTextMatch,
    fileCategoryName,
    isDefaultCategory,
    isFileCategory,
    isNoteCategory,
    isReminderCategory,
    isScreenshotCategory,
    isVideoCategory,
    keywordStatusMeta,
    linkCategoryName,
    noteCategoryName,
    parseVideoDuration,
    reminderBadge,
    reminderCategoryName,
    reminderDate,
    screenshotCategoryName,
    statusMeta,
    supportsDocumentProcessing,
    usesLinkUrl,
    videoCategoryName,
} from '@/domains/materialsV2/presentation'
import { useMaterialV2Precognition } from '@/domains/materialsV2/useMaterialV2Precognition'
import { useMaterialsV2Polling } from '@/domains/materialsV2/useMaterialsV2Polling'
import { resolveSelectedSchoolLogoSrc } from '@/helpers/adminSchoolLogo'
import { applicationDate } from '@/helpers/date'
import MaterialsV2Calendar from '@/pages/admin/materialsV2/components/MaterialsV2Calendar.vue'
import MaterialsV2Header from '@/pages/admin/materialsV2/components/MaterialsV2Header.vue'
import MaterialsV2TodoPriority from '@/pages/admin/materialsV2/components/MaterialsV2TodoPriority.vue'
import CurriculumPdfPreview from '@/pages/admin/teaching/curricula/CurriculumPdfPreview.vue'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useMaterialsV2Store } from '@/stores/admin/materialsV2/MaterialsV2Store'
import { useNotificationStore } from '@/stores/spa/NotificationStore'

const adminStore = useAdminStore()
const materialsStore = useMaterialsV2Store()
const notification = useNotificationStore()
const route = useRoute()
const router = useRouter()
const administrationLocked = ref(false)
const MaterialsSettingsView = defineAsyncComponent(() => import('./components/MaterialsSettingsView.vue'))
const Groups = defineAsyncComponent(() => import('@/pages/admin/groups/Groups.vue'))
const MaterialCloudCopy = defineAsyncComponent(() => import('./components/MaterialCloudCopy.vue'))
const canCopyFromCloudways = computed(() => adminStore.config?.capabilities?.materials_v2_cloud_copy === true)
const administrationPanels = computed(() => [
    { id: 'material_settings', label: 'Einstellungen', icon: 'mdi-cog-outline' },
    { id: 'material_groups', label: 'Materialgruppen', icon: 'mdi-folder-multiple-outline' },
    ...(canCopyFromCloudways.value ? [{ id: 'cloud_copy', label: 'Von Cloudways übernehmen', icon: 'mdi-cloud-download-outline' }] : []),
])
const canManageAdministration = computed(() => ['super_admin', 'admin', 'materials_admin', 'materials_moderator']
    .some((role) => adminStore.config?.roles?.includes(role)))
const isAdminView = computed(() => canManageAdministration.value && route.query.section === 'admin')
const selectedAdministrationPanel = computed(() => administrationPanels.value.some((panel) => panel.id === route.query.panel)
    ? route.query.panel : 'material_settings')
const materialsWorkspace = ref(null)
const categoryPanelWidth = ref(250)
const workspaceWidth = ref(0)
const isCategoryPanelResizing = ref(false)
let categoryPanelResize = null
let workspaceResizeObserver = null
const categoryPanelStorageKey = computed(() => {
    const userId = Number(adminStore.config?.user?.id)

    return Number.isInteger(userId) && userId > 0 ? `materials-v2-category-width.${userId}` : null
})
const categoryPanelBounds = computed(() => {
    const availableWidth = Math.max(0, workspaceWidth.value - 12)
    const minimum = workspaceWidth.value > 0 ? Math.min(220, availableWidth / 2) : 220
    const minimumContentWidth = Math.min(520, availableWidth - minimum)

    return {
        minimum,
        maximum: workspaceWidth.value > 0 ? Math.min(480, availableWidth - minimumContentWidth) : 480,
    }
})
const visibleCategoryPanelWidth = computed(() => clampCategoryPanelWidth(categoryPanelWidth.value))

watch(categoryPanelStorageKey, (storageKey) => {
    stopCategoryPanelResize(false)
    categoryPanelWidth.value = 250

    if (!storageKey) {
        return
    }

    try {
        const savedWidth = Number(window.localStorage.getItem(storageKey))
        if (Number.isFinite(savedWidth) && savedWidth >= 220 && savedWidth <= 480) {
            categoryPanelWidth.value = savedWidth
        }
    } catch {
        // Keep the default width when browser storage is unavailable.
    }
}, { immediate: true, flush: 'sync' })

watch(materialsWorkspace, (workspace) => {
    workspaceResizeObserver?.disconnect()
    stopCategoryPanelResize()
    measureMaterialsWorkspace()

    if (workspace && typeof ResizeObserver !== 'undefined') {
        workspaceResizeObserver = new ResizeObserver(measureMaterialsWorkspace)
        workspaceResizeObserver.observe(workspace)
    }
}, { flush: 'post' })

function measureMaterialsWorkspace() {
    workspaceWidth.value = materialsWorkspace.value?.getBoundingClientRect().width || 0
}

function clampCategoryPanelWidth(width) {
    return Math.min(categoryPanelBounds.value.maximum, Math.max(categoryPanelBounds.value.minimum, width))
}

function persistCategoryPanelWidth() {
    if (!categoryPanelStorageKey.value) {
        return
    }

    try {
        const savedWidth = Math.min(480, Math.max(220, Math.round(categoryPanelWidth.value)))
        window.localStorage.setItem(categoryPanelStorageKey.value, String(savedWidth))
    } catch {
        // Resizing remains available when browser storage is unavailable.
    }
}

function setCategoryPanelWidth(width) {
    categoryPanelWidth.value = clampCategoryPanelWidth(width)
    persistCategoryPanelWidth()
}

function adjustCategoryPanelWidth(change) {
    measureMaterialsWorkspace()
    setCategoryPanelWidth(visibleCategoryPanelWidth.value + change)
}

function startCategoryPanelResize(event) {
    if (event.button !== 0 || categoryPanelResize) {
        return
    }

    measureMaterialsWorkspace()
    categoryPanelResize = {
        pointerId: event.pointerId,
        element: event.currentTarget,
        startX: event.clientX,
        startWidth: visibleCategoryPanelWidth.value,
    }
    isCategoryPanelResizing.value = true
    event.currentTarget.setPointerCapture?.(event.pointerId)
    event.preventDefault()
}

function resizeCategoryPanel(event) {
    if (!categoryPanelResize || event.pointerId !== categoryPanelResize.pointerId) {
        return
    }

    categoryPanelWidth.value = clampCategoryPanelWidth(
        categoryPanelResize.startWidth + event.clientX - categoryPanelResize.startX,
    )
}

function finishCategoryPanelResize(event) {
    if (event.pointerId === categoryPanelResize?.pointerId) {
        stopCategoryPanelResize()
    }
}

function stopCategoryPanelResize(persist = true) {
    const resize = categoryPanelResize
    categoryPanelResize = null
    isCategoryPanelResizing.value = false

    if (!resize) {
        return
    }

    if (resize.element.hasPointerCapture?.(resize.pointerId)) {
        resize.element.releasePointerCapture(resize.pointerId)
    }
    if (persist) {
        persistCategoryPanelWidth()
    }
}

const {
    items,
    itemsCount,
    categoryDetails,
    customCategoryDetails,
    ownCategoryDetails,
    clusterDetails,
    ownClusterDetails,
    sourceSchools,
    maxUploadSizeKb,
    loading,
    loadError,
    meta,
    todos,
    todoMeta,
} = storeToRefs(materialsStore)

const screenshotMimeTypes = ['image/gif', 'image/jpeg', 'image/png', 'image/webp']
const fileInputAccept = '.csv,.doc,.docx,.gif,.htm,.html,.jpeg,.jpg,.md,.odp,.ods,.odt,.pdf,.png,.ppt,.pptx,.rtf,.txt,.webp,.xls,.xlsx'
const reminderDisplayModeOptions = ['standard', 'calendar']
const calendarDisplayModeOptions = ['month', 'week']
const calendarWeekdays = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So']
const todoPriorities = [
    { title: 'Normal', value: 'normal' },
    { title: 'Hoch', value: 'high' },
    { title: 'Sehr hoch', value: 'very_high' },
]
const todoPriorityOrder = new Map(todoPriorities.map(({ value }, index) => [value, index]))
const clustersViewValue = '__clusters__'
const customCategoryPrefix = 'custom:'
const materialAreas = [
    { name: reminderCategoryName, label: 'Kalender', key: 'reminder', color: '#ff9048' },
    { name: screenshotCategoryName, key: 'screenshot', color: '#ba8bff' },
    { name: linkCategoryName, key: 'link', color: '#27e1b5' },
    { name: videoCategoryName, key: 'video', color: '#ff78b6' },
    { name: fileCategoryName, key: 'file', color: '#57b7ff' },
    { name: noteCategoryName, key: 'note', color: '#ffd731' },
].map((area) => ({ ...area, label: area.label ?? area.name, icon: categoryIcon(area.name) }))
const materialAreaNames = materialAreas.map((area) => area.name)
const reminderArea = materialAreas.find((area) => area.name === reminderCategoryName)
const todoAppearance = { icon: 'mdi-checkbox-marked-outline', color: reminderArea.color }
const search = ref('')
const cardPreviewId = ref(null)
const selectedSchoolId = ref(0)
const selectedCategory = ref(categoryFromRoute(route.query.category, route.query.section, route.query.areas))
const selectedClusterId = ref(clusterIdFromQuery(route.query.cluster))
const reminderDisplayMode = ref(reminderDisplayModeFromQuery(route.query.view))
const appointmentListScope = ref(appointmentListScopeFromQuery(route.query.appointments))
const savingTimetablePreference = ref(false)
const timetableLessons = ref(new Map())
const timetableSchoolsAwaitingConfirmation = ref([])
const calendarDisplayMode = ref(calendarDisplayModeFromQuery(route.query.calendar))
const showTimetable = computed(() =>
    calendarDisplayMode.value === 'month' ? materialsStore.showMonthTimetable : materialsStore.showTimetable,
)
const calendarFocusDate = ref(calendarDateFromQuery(route.query.date))
const schoolToday = ref(parseCalendarDate(applicationDate()))
const page = ref(1)
const todoPage = ref(1)
const updatingTodoIds = reactive(new Set())
const updatingAppointmentIds = reactive(new Set())
const isAutomaticTagEditing = ref(false)
const hasEditedMaterialTitle = ref(false)
const screenshotPreviewUrl = ref('')
const materialDialog = reactive({
    open: false,
    mode: 'create',
    item: null,
    saving: false,
})
const materialForm = reactive({
    title: '',
    category: '',
    personalCategory: '',
    clusterName: '',
    description: '',
    reminderKind: 'appointment',
    todoPriority: null,
    todoCompleted: null,
    reminderDate: '',
    reminderTime: '',
    reminderEndTime: '',
    linkUrl: '',
    duration: '',
    keywords: '',
    attachments: [],
})
const formErrors = reactive({
    title: [],
    system_category: [],
    custom_category: [],
    cluster_name: [],
    description: [],
    reminder_date: [],
    reminder_time: [],
    reminder_end_time: [],
    todo_priority: [],
    completed: [],
    link_url: [],
    duration_seconds: [],
    user_keywords: [],
    attachments: [],
})
const materialPrecognition = useMaterialV2Precognition({
    dialog: materialDialog,
    source: materialForm,
})
const linkPreview = reactive({
    state: 'idle',
    message: '',
    checkedUrl: '',
    suggestedTitle: '',
})
const attachmentDialog = reactive({
    open: false,
    item: null,
    files: [],
    error: [],
    saving: false,
})
const previewDialog = reactive({
    open: false,
    attachment: null,
})
const isPdfPreview = computed(() => {
    const attachment = previewDialog.attachment

    return String(attachment?.mime_type || '').toLowerCase() === 'application/pdf'
        || /\.pdf$/i.test(String(attachment?.original_name || ''))
})
const categorySuggestionDialog = reactive({
    open: false,
    entered: '',
    existing: '',
})
const clusterSuggestionDialog = reactive({
    open: false,
    entered: '',
    existing: '',
    forceNewCategory: false,
})
const categoryDialog = reactive({
    open: false,
    mode: 'create',
    originalName: '',
    name: '',
    error: [],
    warning: '',
    saving: false,
})
const categoryDeleteDialog = reactive({
    open: false,
    name: '',
    saving: false,
})
const deleteDialog = reactive({
    open: false,
    item: null,
    saving: false,
})
const tagAction = reactive({
    type: '',
    itemId: null,
    tagName: '',
})

let searchTimer = null
let linkPreviewTimer = null
let linkPreviewRequestId = 0
let isResettingFiltersAfterCreate = false
let pendingFilterNavigation = null
let calendarDateAfterAppointmentEdit = null
let isInitialLoad = true
const { configurePolling } = useMaterialsV2Polling(() => {
    if (!loading.value) {
        loadItems()
    }
}, 4000)

const hasProcessingItems = computed(() =>
    items.value.some((item) => ['pending', 'processing'].includes(item.processing_status)),
)
const unassignedMaterialArea = {
    key: 'unassigned',
    label: 'Ohne Bereich',
    color: '#b9c9de',
    icon: categoryIcon(null),
}
const materialAreaByName = new Map(materialAreas.map((area) => [area.name.toLocaleLowerCase('de-AT'), area]))
const packedAreaHeights = reactive({})
const materialGroups = computed(() => {
    const groups = new Map([...materialAreas, unassignedMaterialArea].map((area) => [area.key, { area, items: [] }]))

    for (const item of items.value) {
        const area = areaForItem(item)
        groups.get(area.key).items.push(item)
    }

    const visibleGroups = [...groups.values()]
        .filter((group) => group.items.length > 0)
        .map((group) => ({ ...group, columns: materialColumns(group) }))
    const allMeasured = visibleGroups.every(({ area }) => packedAreaHeights[area.key] !== undefined)

    // Starting with taller groups leaves shorter groups available to fill the shorter columns.
    return visibleGroups.sort((first, second) => allMeasured
        ? packedAreaHeights[second.area.key] - packedAreaHeights[first.area.key]
        : second.items.length - first.items.length)
})

function materialColumns({ area, items: areaItems }) {
    if (area.key !== reminderArea.key) {
        return [{ items: areaItems }]
    }

    const appointments = areaItems.filter((item) => !item.todo_priority)
    const tasks = areaItems.filter((item) => item.todo_priority).sort(compareOverviewTodos)
    if (!appointments.length || !tasks.length) {
        return [{ items: appointments.length ? appointments : tasks }]
    }

    return [{ label: 'Termine', items: appointments }, { label: 'To-dos', items: tasks }]
}

function compareOverviewTodos(first, second) {
    const completedOrder = Number(Boolean(first.todo_completed_at)) - Number(Boolean(second.todo_completed_at))
    if (completedOrder !== 0) {
        return completedOrder
    }

    if (first.todo_completed_at) {
        return Date.parse(second.todo_completed_at) - Date.parse(first.todo_completed_at)
    }

    return (todoPriorityOrder.get(second.todo_priority) ?? 0) - (todoPriorityOrder.get(first.todo_priority) ?? 0)
}
const packedAreaObservers = new WeakMap()
const vPackArea = {
    mounted(element, { value: areaKey }) {
        if (!areaKey) {
            return
        }

        const updateSpan = () => {
            const height = Math.ceil(element.getBoundingClientRect().height)
            if (height <= 0) {
                return
            }

            element.style.gridRowEnd = `span ${height}`
            packedAreaHeights[areaKey] = height
        }

        updateSpan()
        if (typeof ResizeObserver !== 'undefined') {
            const observer = new ResizeObserver(updateSpan)
            observer.observe(element)
            packedAreaObservers.set(element, observer)
        }
    },
    beforeUnmount(element, { value: areaKey }) {
        if (!areaKey) {
            return
        }

        packedAreaObservers.get(element)?.disconnect()
        packedAreaObservers.delete(element)
        delete packedAreaHeights[areaKey]
    },
}
const categoryOptions = computed(() => ownCategoryDetails.value.map((category) => category.name))
const systemCategoryOptions = [
    { name: unassignedMaterialArea.label, value: '' },
    ...materialAreas.map(({ name }) => ({ name, value: name })),
]
const clusterOptions = computed(() => ownClusterDetails.value.map((cluster) => cluster.name))
const schoolOptions = computed(() => [{ id: 0, name: 'Alle Schulen' }, ...sourceSchools.value])
const allAreasLabel = 'Alle Bereiche'
const systemCategoryDetails = computed(() => [
    {
        name: allCategoriesValue,
        label: allAreasLabel,
        icon: 'mdi-view-grid-outline',
        color: '#9ab7f2',
        items_count: itemsCount.value
            ?? [...categoryDetails.value, ...customCategoryDetails.value].reduce((total, category) => total + Number(category.items_count || 0), 0),
    },
    ...materialAreas.map((area) => ({ ...area, items_count: categoryItemCount(area.name) })),
])
const isClusterView = computed(() => selectedCategory.value === clustersViewValue)
const isAreaSelectionEmpty = computed(() => Array.isArray(selectedCategory.value) && !selectedCategory.value.length)
const selectedAreaNames = computed(() => {
    if (isAdminView.value) {
        return []
    }

    const category = selectedCategory.value
    if (Array.isArray(category)) {
        return category
    }

    return category === allCategoriesValue ? materialAreaNames : materialAreaNames.filter((name) => name === category)
})
const selectedCluster = computed(() =>
    clusterDetails.value.find((cluster) => cluster.id === selectedClusterId.value) || null,
)
const selectedCategoryLabel = computed(() => {
    if (isClusterView.value) {
        return selectedCluster.value ? `Cluster · ${selectedCluster.value.name}` : 'Cluster'
    }
    if (Array.isArray(selectedCategory.value)) {
        return selectedCategory.value.join(' / ') || 'Keine Bereiche ausgewählt'
    }

    return selectedCategory.value === allCategoriesValue ? allAreasLabel : customCategoryName(selectedCategory.value)
})
const isCustomCategorySelected = computed(
    () =>
        selectedCategory.value !== allCategoriesValue
        && !Array.isArray(selectedCategory.value)
        && !isDefaultCategory(selectedCategory.value)
        && !isClusterView.value,
)
const isReminderCategorySelected = computed(() => isReminderCategory(selectedCategory.value))
const isReminderCalendarView = computed(
    () => isReminderCategorySelected.value && reminderDisplayMode.value === 'calendar',
)
const isReminderListView = computed(() => isReminderCategorySelected.value && !isReminderCalendarView.value)
const showReminderTodos = computed(() => isReminderCategorySelected.value && (
    isReminderCalendarView.value ? calendarDisplayMode.value === 'week' : appointmentListScope.value === 'current'
))
const appointmentReminderKind = computed(() => {
    if (!isReminderCategorySelected.value) {
        return ''
    }

    if (appointmentListScope.value === 'all') {
        return 'all_appointments'
    }

    if (appointmentListScope.value === 'completed') {
        return 'completed_appointment'
    }

    return isReminderListView.value ? 'appointment' : ''
})
const reminderViewSelection = computed({
    get() {
        if (reminderDisplayMode.value === 'calendar') {
            return calendarDisplayMode.value
        }

        return appointmentListScope.value === 'completed' ? 'completed' : 'standard'
    },
    set(selection) {
        if (selection === 'standard' || selection === 'completed') {
            appointmentListScope.value = selection === 'completed' ? 'completed' : 'current'
            reminderDisplayMode.value = 'standard'

            return
        }

        if (!calendarDisplayModeOptions.includes(selection)) {
            return
        }

        appointmentListScope.value = 'current'
        calendarFocusDate.value = calendarDateAfterAppointmentEdit ?? applicationDate()
        calendarDateAfterAppointmentEdit = null
        calendarDisplayMode.value = selection
        reminderDisplayMode.value = 'calendar'
    },
})
const calendarVisibleRange = computed(() => {
    const focusDate = parseCalendarDate(calendarFocusDate.value)

    return buildCalendarVisibleRange(focusDate, calendarDisplayMode.value)
})
const calendarDays = computed(() => {
    const focusDate = parseCalendarDate(calendarFocusDate.value)

    return buildCalendarDays({
        focusDate,
        range: calendarVisibleRange.value,
        today: schoolToday.value,
        items: items.value,
    }).map((day) => ({
        ...day,
        lessons: showTimetable.value ? timetableLessons.value.get(day.key) : undefined,
    }))
})

watch(
    [
        showTimetable,
        isReminderCalendarView,
        () => adminStore.config?.user?.id,
        () => adminStore.config?.selected_school?.id,
        () => adminStore.config?.selected_schoolyear?.id,
        () => formatCalendarDate(calendarVisibleRange.value.start),
        () => formatCalendarDate(calendarVisibleRange.value.end),
    ],
    async ([show, calendar, userId, , , from, until], _, onCleanup) => {
        timetableLessons.value = new Map()
        timetableSchoolsAwaitingConfirmation.value = []
        if (!show || !calendar || !userId) return

        const request = new AbortController()
        onCleanup(() => request.abort())
        try {
            const response = await axios.get(personalTimetableIndex.url(), {
                signal: request.signal,
                params: { school_scope: 'all', from, until },
            })
            if (!request.signal.aborted) {
                timetableLessons.value = calendarLessonsByDay(response.data.data, from, until)
                timetableSchoolsAwaitingConfirmation.value = response.data.meta?.schools_awaiting_confirmation ?? []
            }
        } catch (error) {
            if (!request.signal.aborted) {
                notify(apiErrorMessage(error, 'Der Stundenplan konnte nicht geladen werden.'), 'error')
            }
        }
    },
)
const calendarPeriodLabel = computed(() => {
    const focusDate = parseCalendarDate(calendarFocusDate.value)

    return buildCalendarPeriodLabel(focusDate, calendarDisplayMode.value, calendarVisibleRange.value)
})
const previousCalendarPeriodLabel = computed(
    () => (calendarDisplayMode.value === 'month' ? 'Vorheriger Monat' : 'Vorherige Woche'),
)
const nextCalendarPeriodLabel = computed(
    () => (calendarDisplayMode.value === 'month' ? 'Nächster Monat' : 'Nächste Woche'),
)
const schoolName = computed(() =>
    adminStore.config?.selected_school?.long_name
    || adminStore.config?.selected_school?.short_name
    || 'Schule',
)
const schoolLogoSrc = computed(() =>
    resolveSelectedSchoolLogoSrc(adminStore.config?.selected_school?.logo),
)
const isReminderForm = computed(() => isReminderCategory(materialForm.category))
const isTodoForm = computed(() => isReminderForm.value && materialForm.reminderKind === 'todo')
const isScreenshotForm = computed(() => isScreenshotCategory(materialForm.category))
const isLinkForm = computed(() => usesLinkUrl(materialForm.category))
const isVideoForm = computed(() => isVideoCategory(materialForm.category))
const isPlainLinkForm = computed(() => materialDialog.mode !== 'view' && isLinkForm.value && !isVideoForm.value)
const videoDurationSeconds = computed(() => parseVideoDuration(materialForm.duration))
const invalidVideoDuration = computed(() => materialForm.duration.trim() !== '' && videoDurationSeconds.value === null)
const canKeepLegacyVideoWithoutLink = computed(() =>
    materialDialog.mode === 'edit'
    && isVideoForm.value
    && isVideoCategory(itemSystemCategory(materialDialog.item))
    && !materialDialog.item?.link_url,
)
const isFileForm = computed(() => isFileCategory(materialForm.category))
const isNoteForm = computed(() => isNoteCategory(materialForm.category))
const isDefaultForm = computed(
    () =>
        isReminderForm.value
        || isScreenshotForm.value
        || isLinkForm.value
        || isFileForm.value
        || isNoteForm.value,
)
const isDocumentForm = computed(() =>
    !isDefaultForm.value || isFileForm.value || (canKeepLegacyVideoWithoutLink.value && !materialForm.linkUrl),
)
const isClusterableForm = computed(
    () =>
        isReminderForm.value
        || isScreenshotForm.value
        || isLinkForm.value
        || isFileForm.value
        || isNoteForm.value,
)
const screenshotFile = computed(() => normalizedFiles(materialForm.attachments)[0] || null)
const materialFiles = computed(() => normalizedFiles(materialForm.attachments))
const maxUploadSizeLabel = computed(() => formatFileSize(maxUploadSizeKb.value * 1024))
const linkPreviewAlertType = computed(() => ({
    checking: 'info',
    success: 'success',
    warning: 'warning',
}[linkPreview.state] || 'info'))
const linkPreviewAlertTitle = computed(() => ({
    checking: 'Zieladresse wird geprüft',
    success: 'Zieladresse bestätigt',
    warning: 'Hinweis zur Linkprüfung',
}[linkPreview.state] || ''))
const materialDialogIcon = computed(() => {
    if (materialDialog.mode === 'view') {
        return materialDialog.item.todo_priority ? todoAppearance.icon : categoryIcon(itemSystemCategory(materialDialog.item))
    }

    if (isTodoForm.value) {
        return todoAppearance.icon
    }

    if (isReminderForm.value) {
        return materialDialog.mode === 'create' ? 'mdi-calendar-plus' : 'mdi-calendar-edit'
    }

    if (isScreenshotForm.value) {
        return materialDialog.mode === 'create' ? 'mdi-image-plus-outline' : 'mdi-image-edit-outline'
    }

    if (isLinkForm.value) {
        if (isVideoForm.value) {
            return materialDialog.mode === 'create' ? 'mdi-video-plus-outline' : 'mdi-video-outline'
        }

        return materialDialog.mode === 'create' ? 'mdi-link-plus' : 'mdi-link-variant'
    }

    if (isFileForm.value) {
        return materialDialog.mode === 'create' ? 'mdi-file-plus-outline' : 'mdi-file-edit-outline'
    }

    if (isNoteForm.value) {
        return 'mdi-note-text-outline'
    }

    return materialDialog.mode === 'create' ? 'mdi-file-plus-outline' : 'mdi-file-edit-outline'
})
const materialDialogTitle = computed(() => {
    if (materialDialog.mode === 'view') {
        return materialDialog.item.title
    }

    if (isTodoForm.value) {
        return materialDialog.mode === 'create' ? 'To-do hinzufügen' : 'To-do bearbeiten'
    }

    if (isReminderForm.value) {
        return materialDialog.mode === 'create' ? 'Termin hinzufügen' : 'Termin bearbeiten'
    }

    if (isScreenshotForm.value) {
        return materialDialog.mode === 'create' ? 'Screenshot hinzufügen' : 'Screenshot bearbeiten'
    }

    if (isLinkForm.value) {
        if (isVideoForm.value) {
            return materialDialog.mode === 'create' ? 'Video hinzufügen' : 'Video bearbeiten'
        }

        return materialDialog.mode === 'create' ? 'Link hinzufügen' : 'Link bearbeiten'
    }

    if (isFileForm.value) {
        return materialDialog.mode === 'create' ? 'Dateien hinzufügen' : 'Dateien bearbeiten'
    }

    if (isNoteForm.value) {
        return materialDialog.mode === 'create' ? 'Notiz hinzufügen' : 'Notiz bearbeiten'
    }

    return materialDialog.mode === 'create' ? 'Material erstellen' : 'Material bearbeiten'
})
const hasActiveFilters = computed(
    () =>
        search.value.trim() !== ''
        || (
            selectedCategory.value !== allCategoriesValue
            && !isClusterView.value
        ),
)
const automaticTagNames = computed(() =>
    (materialDialog.item?.automatic_tag_suggestions || []).map(({ name }) => name).join(', '),
)

function clusterSearchFilter(value, query) {
    return fuzzyTextMatch(value, query)
}

function sourceSchoolName(schoolId) {
    return sourceSchools.value.find((school) => school.id === schoolId)?.name
        || (schoolId ? `Schule #${schoolId}` : schoolName.value)
}

function ownCategory(name) {
    return ownCategoryDetails.value.find((category) =>
        category.name.toLocaleLowerCase('de-AT') === name.toLocaleLowerCase('de-AT'),
    )
}

function itemSystemCategory(item) {
    return item && Object.hasOwn(item, 'system_category')
        ? item.system_category
        : (isDefaultCategory(item?.category) ? item.category : null)
}

function areaForItem(item) {
    const areaName = String(itemSystemCategory(item) || '').trim().toLocaleLowerCase('de-AT')

    return materialAreaByName.get(areaName) ?? unassignedMaterialArea
}

function todoPriorityLabel(value) {
    return todoPriorities.find((priority) => priority.value === value)?.title ?? ''
}

function todoCompletionAction(todo) {
    return todo.todo_completed_at ? `${todo.title} wieder öffnen` : `${todo.title} als erledigt markieren`
}

function canUseOverviewAction(item) {
    return item.can_edit === true && Boolean(item.todo_priority || item.reminder_date)
}

function isAppointment(item) {
    return Boolean(item.reminder_date && !item.todo_priority)
}

function cardDetailsDescription(item) {
    if (cardPreviewId.value === item.id) {
        return `materials-v2-card-preview-${item.id}`
    }

    const appointment = isAppointment(item)
    return [
        !appointment ? `materials-v2-area-${item.id}` : '',
        appointment ? `materials-v2-appointment-date-${item.id}` : '',
        appointment ? `materials-v2-appointment-time-${item.id}` : '',
        !appointment ? `materials-v2-source-school-${item.id}` : '',
        itemCustomCategory(item) ? `materials-v2-card-category-${item.id}` : '',
        item.todo_priority ? `materials-v2-card-todo-${item.id}` : '',
        (appointment ? item.description?.trim() : item.description) ? `materials-v2-card-description-${item.id}` : '',
        item.attachments?.length ? `materials-v2-card-files-${item.id}` : '',
    ].filter(Boolean).join(' ')
}

function usesNoteField(item) {
    const category = itemSystemCategory(item)

    return isNoteCategory(category) || isReminderCategory(category) || usesLinkUrl(category)
}

function itemCustomCategory(item) {
    return Object.hasOwn(item, 'custom_category')
        ? item.custom_category
        : (isDefaultCategory(item.category) ? null : item.category)
}

function customCategoryKey(name) {
    return isDefaultCategory(name) || [allCategoriesValue, clustersViewValue].includes(name) || name.startsWith(customCategoryPrefix)
        ? customCategoryPrefix + name
        : name
}

function customCategoryName(key) {
    return key.startsWith(customCategoryPrefix) ? key.slice(customCategoryPrefix.length) : key
}

watch([items, isAdminView, isReminderCalendarView], ([visibleItems, adminView, calendarView]) => {
    if (adminView || calendarView || !visibleItems.some((item) => item.id === cardPreviewId.value)) {
        cardPreviewId.value = null
    }
})

watch(search, () => {
    window.clearTimeout(searchTimer)

    if (isResettingFiltersAfterCreate) {
        return
    }

    searchTimer = window.setTimeout(() => {
        page.value = 1
        todoPage.value = 1
        loadItems()
    }, 350)
})

watch(selectedSchoolId, async (schoolId) => {
    if (isResettingFiltersAfterCreate) {
        return
    }

    page.value = 1
    todoPage.value = 1
    if (!isClusterView.value) {
        await Promise.all([loadConfig(), loadItems()])

        return
    }

    materialsStore.clearItems()
    const previousClusterId = selectedClusterId.value
    if (await loadConfig() && selectedSchoolId.value === schoolId && selectedClusterId.value === previousClusterId) {
        await loadItems()
    }
})

watch([() => materialDialog.open, isReminderForm, isTodoForm], ([open, reminder, todo]) => {
    if (open && reminder && !todo && materialDialog.mode === 'create' && !materialForm.reminderDate) {
        materialForm.reminderDate = applicationDate()
    }
})

watch(
    [() => materialForm.linkUrl, isLinkForm],
    () => {
        if (!materialDialog.open || !isLinkForm.value || hasUnchangedLink()) {
            resetLinkPreview()

            return
        }

        scheduleLinkInspection()
    },
)

watch(selectedCategory, (category) => {
    if (!isResettingFiltersAfterCreate) {
        void loadConfig()
    }

    if (category === clustersViewValue) {
        const selectedClusterChanged = ensureSelectedCluster()
        syncRouteQuery(category)

        if (isResettingFiltersAfterCreate || selectedClusterChanged) {
            return
        }

        page.value = 1
        loadItems()

        return
    }

    syncRouteQuery(category)

    if (isResettingFiltersAfterCreate) {
        return
    }

    page.value = 1
    todoPage.value = 1
    loadItems()
})

watch(
    [() => route.query.category, () => route.query.section, () => route.query.areas],
    ([category, section, areas]) => {
        if (section === 'admin') {
            return
        }

        const routeCategory = categoryFromRoute(category, section, areas)

        if (JSON.stringify(routeCategory) !== JSON.stringify(selectedCategory.value)) {
            selectedCategory.value = routeCategory
        }
    },
)

watch(
    () => route.query.cluster,
    (cluster) => {
        const routeClusterId = clusterIdFromQuery(cluster)

        if (routeClusterId !== selectedClusterId.value) {
            selectedClusterId.value = routeClusterId
        }
    },
)

watch(selectedClusterId, () => {
    if (!isClusterView.value || isResettingFiltersAfterCreate || isInitialLoad) {
        return
    }

    page.value = 1
    syncRouteQuery(clustersViewValue)
    loadItems()
})

watch([reminderDisplayMode, appointmentListScope], () => {
    if (!isReminderCategorySelected.value) {
        return
    }

    page.value = 1
    todoPage.value = 1
    syncRouteQuery(selectedCategory.value)
    if (!isResettingFiltersAfterCreate) {
        loadItems()
    }
})

watch([calendarDisplayMode, calendarFocusDate], () => {
    if (!isReminderCalendarView.value) {
        return
    }

    page.value = 1
    syncRouteQuery(selectedCategory.value)
    loadItems()
})

watch(
    [() => route.query.view, () => route.query.category, () => route.query.appointments],
    ([view, , appointments]) => {
        const routeReminderDisplayMode = reminderDisplayModeFromQuery(view)
        if (routeReminderDisplayMode !== reminderDisplayMode.value) {
            reminderDisplayMode.value = routeReminderDisplayMode
        }
        appointmentListScope.value = appointmentListScopeFromQuery(appointments)
    },
)

watch(
    () => route.query.calendar,
    (calendar) => {
        const routeCalendarDisplayMode = calendarDisplayModeFromQuery(calendar)
        if (routeCalendarDisplayMode !== calendarDisplayMode.value) {
            calendarDisplayMode.value = routeCalendarDisplayMode
        }
    },
)

watch(
    () => route.query.date,
    (date) => {
        const routeCalendarDate = calendarDateFromQuery(date)
        if (routeCalendarDate !== calendarFocusDate.value) {
            calendarFocusDate.value = routeCalendarDate
        }
    },
)

watch(hasProcessingItems, (isProcessing) => {
    configurePolling(isProcessing)
})

onMounted(async () => {
    window.addEventListener('resize', measureMaterialsWorkspace)
    await loadConfig()
    ensureSelectedCluster()
    await loadItems()
    isInitialLoad = false
})

onBeforeUnmount(() => {
    stopCategoryPanelResize()
    workspaceResizeObserver?.disconnect()
    window.removeEventListener('resize', measureMaterialsWorkspace)
    window.clearTimeout(searchTimer)
    window.clearTimeout(linkPreviewTimer)
    linkPreviewRequestId += 1
    revokeScreenshotPreview()
    materialsStore.resetPage()
})

async function loadItems() {
    if (isAreaSelectionEmpty.value || (isClusterView.value && !selectedClusterId.value)) {
        materialsStore.clearItems()

        return
    }

    schoolToday.value = parseCalendarDate(applicationDate())
    const range = isReminderCalendarView.value
        ? {
            start: formatCalendarDate(calendarVisibleRange.value.start),
            end: formatCalendarDate(calendarVisibleRange.value.end),
        }
        : null

    await materialsStore.loadItems({
        search: search.value,
        systemCategory: isDefaultCategory(selectedCategory.value) ? selectedCategory.value : undefined,
        systemCategories: Array.isArray(selectedCategory.value) ? selectedCategory.value : undefined,
        customCategory: isCustomCategorySelected.value
            ? customCategoryName(selectedCategory.value)
            : undefined,
        clusterId: isClusterView.value ? selectedClusterId.value : undefined,
        sourceSchoolId: selectedSchoolId.value,
        page: page.value,
        splitReminders: showReminderTodos.value,
        reminderKind: appointmentReminderKind.value,
        todoPage: todoPage.value,
        calendarRange: range,
        reminderCategory: reminderCategoryName,
    })

    if (materialDialog.open && materialDialog.mode === 'edit' && materialDialog.item) {
        const refreshedItem = [...items.value, ...todos.value].find((item) => item.id === materialDialog.item.id)
        if (refreshedItem) {
            materialDialog.item = refreshedItem
        }
    }
}

async function saveTimetablePreference(event) {
    const userId = adminStore.config?.user?.id
    const view = calendarDisplayMode.value
    const selected = event.target.checked
    event.target.checked = showTimetable.value
    savingTimetablePreference.value = true
    try {
        const { data } = await axios.put(materialsV2Api.updateTimetablePreference(), { view, show_timetable: selected })
        if (userId === adminStore.config?.user?.id) {
            materialsStore.setTimetablePreference(view, data.show_timetable === true)
        }
    } catch (error) {
        notify(apiErrorMessage(error, 'Die Stundenplaneinstellung konnte nicht gespeichert werden.'), 'error')
    } finally {
        savingTimetablePreference.value = false
    }
}

async function setAppointmentCompleted(item, completed) {
    if (!canUseOverviewAction(item) || updatingAppointmentIds.has(item.id)) {
        return
    }

    updatingAppointmentIds.add(item.id)
    try {
        await axios.patch(materialsV2Api.updateAppointmentCompletion(item), { completed })
        await Promise.all([loadItems(), loadConfig()])
        if (page.value > meta.value.last_page) {
            page.value = meta.value.last_page
            await loadItems()
        }
        notify(completed ? 'Termin als erledigt markiert.' : 'Termin wieder geöffnet.', 'success')
    } catch (error) {
        notify(apiErrorMessage(error, 'Der Terminstatus konnte nicht gespeichert werden.'), 'error')
    } finally {
        updatingAppointmentIds.delete(item.id)
    }
}

async function updateTodo(todo, changes) {
    if (todo.can_edit === false || updatingTodoIds.has(todo.id)) {
        return
    }

    updatingTodoIds.add(todo.id)
    try {
        const response = await axios.patch(materialsV2Api.updateTodo(todo), changes)
        applyUpdatedMaterial(response.data?.data)
        await loadItems()
    } catch (error) {
        notify(apiErrorMessage(error, 'Das To-do konnte nicht aktualisiert werden.'), 'error')
    } finally {
        updatingTodoIds.delete(todo.id)
    }
}

function changeTodoCompletion(todo, event) {
    const completed = event.target.checked
    event.target.checked = Boolean(todo.todo_completed_at)
    void updateTodo(todo, { completed })
}

async function loadConfig() {
    const loaded = await materialsStore.loadConfig(selectedSchoolId.value)
    if (loaded) {
        ensureSelectedCluster()
    }

    return loaded
}

function clearSearch() {
    search.value = ''
    page.value = 1
    loadItems()
}

function selectCategory(category) {
    if (administrationLocked.value) {
        return
    }

    if (isReminderCategory(category) && (!isReminderCategorySelected.value || isAdminView.value)) {
        reminderViewSelection.value = 'week'
    }

    selectedCategory.value = category
    if (route.query.section === 'admin') {
        syncRouteQuery(category, true)
    }
}

function openAdministration(panel = 'material_settings') {
    if (administrationLocked.value || !canManageAdministration.value || !administrationPanels.value.some((item) => item.id === panel)) {
        return
    }

    router.replace({ query: { ...route.query, section: 'admin', panel } }).catch(() => {})
}

function isAreaSelected(category) {
    return category === allCategoriesValue
        ? !isAdminView.value && selectedCategory.value === allCategoriesValue
        : selectedAreaNames.value.includes(category)
}

function toggleArea(category, event) {
    if (event.detail > 1) {
        return
    }
    if (category === allCategoriesValue) {
        selectCategory(allCategoriesValue)

        return
    }

    const selected = selectedAreaNames.value
    selectCategory(normalizeAreaSelection(
        selected.includes(category) ? selected.filter((name) => name !== category) : [...selected, category],
    ))
}

function selectOnlyArea(category) {
    if (isDefaultCategory(category)) {
        selectCategory(category)
    }
}

function reloadAfterCloudCopy() {
    void Promise.all([loadConfig(), loadItems()])
}

watch([() => route.query.section, () => route.query.panel, canManageAdministration, canCopyFromCloudways], ([section]) => {
    if (section !== 'admin') {
        return
    }

    if (!canManageAdministration.value) {
        const query = { ...route.query }
        delete query.section
        delete query.panel
        router.replace({ query }).catch(() => {})
    } else if (route.query.panel !== selectedAdministrationPanel.value) {
        openAdministration(selectedAdministrationPanel.value)
    }
}, { immediate: true })

function selectCluster(clusterId) {
    selectedClusterId.value = clusterId
}

function ensureSelectedCluster() {
    if (!isClusterView.value) {
        return false
    }

    const hasSelectedCluster = clusterDetails.value.some(
        (cluster) => cluster.id === selectedClusterId.value,
    )
    const nextClusterId = hasSelectedCluster ? selectedClusterId.value : clusterDetails.value[0]?.id || null

    if (nextClusterId === selectedClusterId.value) {
        return false
    }

    selectedClusterId.value = nextClusterId

    return true
}

function normalizeAreaSelection(areas) {
    const selectedAreas = materialAreaNames.filter((name) => areas.includes(name))

    return selectedAreas.length === 1 ? selectedAreas[0] : selectedAreas
}

function categoryFromRoute(category, section, areas) {
    if (queryString(section) === 'clusters') {
        return clustersViewValue
    }
    const explicitCategory = queryString(category)
    if (explicitCategory) {
        return explicitCategory
    }
    const areaSelection = queryString(areas)
    if (areaSelection === 'all') {
        return allCategoriesValue
    }

    return areaSelection ? normalizeAreaSelection(areaSelection.split(',')) : reminderCategoryName
}

function clusterIdFromQuery(cluster) {
    const clusterId = Number.parseInt(queryString(cluster), 10)

    return Number.isInteger(clusterId) && clusterId > 0 ? clusterId : null
}

function syncRouteQuery(category, leaveAdministration = false) {
    if (route.query.section === 'admin' && !leaveAdministration) {
        return
    }

    const query = { ...route.query }
    delete query.panel
    delete query.areas

    if (category === clustersViewValue) {
        delete query.category
        query.section = 'clusters'

        if (selectedClusterId.value) {
            query.cluster = String(selectedClusterId.value)
        } else {
            delete query.cluster
        }
    } else if (category === allCategoriesValue || Array.isArray(category)) {
        delete query.category
        delete query.section
        delete query.cluster
        query.areas = Array.isArray(category) ? (category.join(',') || 'none') : 'all'
    } else {
        query.category = category
        delete query.section
        delete query.cluster
    }

    delete query.calendar
    delete query.date
    delete query.appointments

    if (isReminderCategory(category)) {
        query.view = reminderDisplayMode.value
        if (appointmentListScope.value !== 'current') {
            query.appointments = appointmentListScope.value
        }

        if (reminderDisplayMode.value === 'calendar') {
            query.calendar = calendarDisplayMode.value
            query.date = calendarFocusDate.value
        }
    } else {
        delete query.view
    }

    const queryKey = JSON.stringify(query)
    if (pendingFilterNavigation?.queryKey === queryKey
        || (!pendingFilterNavigation && queryKey === JSON.stringify(route.query))) {
        return
    }

    // A replacement for the current URL also cancels a pending, intermediate toggle.
    const navigation = { queryKey }
    pendingFilterNavigation = navigation
    router.replace({ query }).catch(() => {}).finally(() => {
        if (pendingFilterNavigation === navigation) {
            pendingFilterNavigation = null
        }
    })
}

function queryString(value) {
    const queryValue = Array.isArray(value) ? value[0] : value

    return String(queryValue || '').trim()
}

function reminderDisplayModeFromQuery(view) {
    const mode = queryString(view)

    return reminderDisplayModeOptions.includes(mode) ? mode : 'calendar'
}

function appointmentListScopeFromQuery(value) {
    const scope = queryString(value)

    return ['all', 'completed'].includes(scope) ? scope : 'current'
}

function calendarDisplayModeFromQuery(calendar) {
    const mode = queryString(calendar)

    return calendarDisplayModeOptions.includes(mode) ? mode : 'week'
}

function calendarDateFromQuery(date) {
    const normalizedDate = queryString(date)

    return isCalendarDate(normalizedDate) ? normalizedDate : applicationDate()
}

function moveCalendar(direction) {
    calendarFocusDate.value = moveCalendarDate(calendarFocusDate.value, calendarDisplayMode.value, direction)
}

function showToday() {
    calendarFocusDate.value = applicationDate()
}

function categoryItemCount(categoryName) {
    return categoryDetails.value.find((category) => category.name === categoryName)?.items_count || 0
}

function openCategoryDialog(category = '') {
    categoryDialog.mode = category ? 'edit' : 'create'
    categoryDialog.originalName = category
    categoryDialog.name = category
    categoryDialog.error = []
    categoryDialog.warning = ''
    categoryDialog.open = true
}

function closeCategoryDialog() {
    if (!categoryDialog.saving) {
        categoryDialog.open = false
    }
}

function openCategoryDeleteDialog(categoryName) {
    categoryDeleteDialog.name = categoryName
    categoryDeleteDialog.open = true
}

function closeCategoryDeleteDialog() {
    if (categoryDeleteDialog.saving) {
        return
    }

    categoryDeleteDialog.open = false
    categoryDeleteDialog.name = ''
}

async function deleteCategory() {
    if (!categoryDeleteDialog.name || categoryDeleteDialog.saving) {
        return
    }

    categoryDeleteDialog.saving = true

    try {
        const categoryName = categoryDeleteDialog.name
        await axios.delete(materialsV2Api.destroyCategory(), {
            data: {
                name: categoryName,
            },
        })

        if (selectedCategory.value === customCategoryKey(categoryName)) {
            selectedCategory.value = allCategoriesValue
        }

        await loadConfig()
        categoryDeleteDialog.open = false
        categoryDeleteDialog.name = ''
        notify('Kategorie gelöscht.')
    } catch (error) {
        notify(apiErrorMessage(error, 'Die Kategorie konnte nicht gelöscht werden.'), 'error')
    } finally {
        categoryDeleteDialog.saving = false
    }
}

async function saveCategory() {
    const categoryName = categoryDialog.name.trim()
    if (!categoryName || categoryDialog.saving) {
        return
    }

    categoryDialog.error = []
    categoryDialog.warning = ''
    categoryDialog.saving = true

    try {
        const isEditing = categoryDialog.mode === 'edit'
        const response = isEditing
            ? await axios.put(materialsV2Api.updateCategory(), {
                original_name: categoryDialog.originalName,
                name: categoryName,
            })
            : await axios.post(materialsV2Api.storeCategory(), {
                name: categoryName,
            })
        const savedCategoryName = response.data?.data?.name || categoryName

        if (isEditing && selectedCategory.value === customCategoryKey(categoryDialog.originalName)) {
            selectedCategory.value = customCategoryKey(savedCategoryName)
        }

        await Promise.all([loadConfig(), isEditing ? loadItems() : Promise.resolve()])
        categoryDialog.open = false
        notify(isEditing ? 'Kategorie aktualisiert.' : 'Kategorie gespeichert.')
    } catch (error) {
        const conflict = error.response?.data?.category_conflict
        if (error.response?.status === 409 && conflict?.existing) {
            categoryDialog.warning = `Die Kategorie „${conflict.existing}“ existiert bereits. Bitte wähle einen anderen Namen.`

            return
        }

        categoryDialog.error = error.response?.data?.errors?.name || []
        if (error.response?.status !== 422) {
            notify(apiErrorMessage(error, 'Die Kategorie konnte nicht gespeichert werden.'), 'error')
        }
    } finally {
        categoryDialog.saving = false
    }
}

function openCreateDialog() {
    resetForm()
    isAutomaticTagEditing.value = false
    materialDialog.mode = 'create'
    materialDialog.item = null
    materialForm.category = isDefaultCategory(selectedCategory.value) ? selectedCategory.value : ''
    materialForm.personalCategory = isCustomCategorySelected.value ? customCategoryName(selectedCategory.value) : ''
    if (isScreenshotCategory(materialForm.category)) {
        materialForm.title = 'Screenshot'
    }
    if (usesLinkUrl(materialForm.category)) {
        materialForm.title = isVideoForm.value ? 'Video' : 'Link'
    }
    if (isFileCategory(materialForm.category)) {
        materialForm.title = 'Dateien'
    }
    if (isNoteCategory(materialForm.category)) {
        materialForm.title = 'Notiz'
    }
    materialDialog.open = true
}

function openReminderDialog(date = '') {
    resetForm()
    isAutomaticTagEditing.value = false
    materialDialog.mode = 'create'
    materialDialog.item = null
    materialForm.category = reminderCategoryName
    materialForm.reminderDate = date
    materialDialog.open = true
}

function openSystemCategoryCreateDialog(category) {
    if (isReminderCategory(category)) {
        openReminderDialog()

        return
    }

    if (isScreenshotCategory(category)) {
        openScreenshotDialog()

        return
    }

    if (usesLinkUrl(category)) {
        openLinkDialog(category)

        return
    }

    if (isFileCategory(category)) {
        openFileDialog()

        return
    }

    if (isNoteCategory(category)) {
        openNoteDialog()
    }
}

function openScreenshotDialog() {
    resetForm()
    isAutomaticTagEditing.value = false
    materialDialog.mode = 'create'
    materialDialog.item = null
    materialForm.title = 'Screenshot'
    materialForm.category = screenshotCategoryName
    materialDialog.open = true
}

function openLinkDialog(category = linkCategoryName) {
    resetForm()
    isAutomaticTagEditing.value = false
    materialDialog.mode = 'create'
    materialDialog.item = null
    materialForm.title = isVideoCategory(category) ? 'Video' : 'Link'
    materialForm.category = category
    materialDialog.open = true
}

function openFileDialog() {
    resetForm()
    isAutomaticTagEditing.value = false
    materialDialog.mode = 'create'
    materialDialog.item = null
    materialForm.title = 'Dateien'
    materialForm.category = fileCategoryName
    materialDialog.open = true
}

function openNoteDialog() {
    resetForm()
    isAutomaticTagEditing.value = false
    materialDialog.mode = 'create'
    materialDialog.item = null
    materialForm.title = 'Notiz'
    materialForm.category = noteCategoryName
    materialDialog.open = true
}

function handleSpecializedPaste(event) {
    if (isScreenshotForm.value) {
        handleScreenshotPaste(event)

        return
    }

    if (isLinkForm.value) {
        handleLinkPaste(event)
    }
}

function handleScreenshotPaste(event) {
    if (!materialDialog.open || materialDialog.mode !== 'create' || !isScreenshotForm.value) {
        return
    }

    const imageItem = Array.from(event.clipboardData?.items || [])
        .find((item) => item.kind === 'file' && String(item.type).startsWith('image/'))
    const imageFile = imageItem?.getAsFile?.()

    if (!imageFile) {
        return
    }

    event.preventDefault()
    setScreenshotFiles(imageFile)
}

function handleLinkPaste(event) {
    if (!materialDialog.open || materialDialog.mode !== 'create' || !isLinkForm.value) {
        return
    }

    const pastedText = String(event.clipboardData?.getData?.('text/plain') || '').trim()
    if (!pastedText) {
        return
    }

    event.preventDefault()
    return setLinkUrl(pastedText)
}

async function setLinkUrl(value) {
    const url = normalizedHttpUrl(value)
    formErrors.link_url = []

    if (!url) {
        materialForm.linkUrl = String(value || '').trim()
        formErrors.link_url = ['Bitte füge eine gültige Webadresse ein.']
        resetLinkPreview()

        return
    }

    materialForm.linkUrl = url
    await nextTick()
    await inspectLinkUrl({ force: true })
}

function scheduleLinkInspection() {
    window.clearTimeout(linkPreviewTimer)

    const url = normalizedHttpUrl(materialForm.linkUrl)
    if (
        url
        && linkPreview.checkedUrl === url
        && ['success', 'warning'].includes(linkPreview.state)
    ) {
        return
    }

    linkPreviewRequestId += 1
    linkPreview.state = 'idle'
    linkPreview.message = ''
    linkPreview.checkedUrl = ''

    if (!materialForm.linkUrl.trim()) {
        return
    }

    linkPreviewTimer = window.setTimeout(() => {
        inspectLinkUrl()
    }, 650)
}

async function inspectLinkUrl({ force = false } = {}) {
    window.clearTimeout(linkPreviewTimer)

    if (!materialDialog.open || !isLinkForm.value) {
        return false
    }

    if (hasUnchangedLink()) {
        resetLinkPreview()

        return true
    }

    const requestedUrl = normalizedHttpUrl(materialForm.linkUrl)
    if (!requestedUrl) {
        linkPreviewRequestId += 1
        linkPreview.state = materialForm.linkUrl.trim() ? 'warning' : 'idle'
        linkPreview.message = materialForm.linkUrl.trim()
            ? 'Bitte gib eine vollständige HTTP- oder HTTPS-Adresse ein.'
            : ''
        linkPreview.checkedUrl = ''

        return false
    }

    if (
        !force
        && linkPreview.checkedUrl === requestedUrl
        && ['success', 'warning'].includes(linkPreview.state)
    ) {
        return linkPreview.state === 'success'
    }

    applySuggestedLinkTitle(linkDisplay(requestedUrl))

    const requestId = ++linkPreviewRequestId
    linkPreview.state = 'checking'
    linkPreview.message = 'Die Webseite wird sicher auf Erreichbarkeit und Seitentitel geprüft.'
    linkPreview.checkedUrl = ''

    try {
        const response = await axios.post(materialsV2Api.linkPreview(), {
            url: requestedUrl,
        })

        if (requestId !== linkPreviewRequestId) {
            return false
        }

        const result = response.data?.data || {}
        const resolvedUrl = normalizedHttpUrl(result.url) || requestedUrl

        linkPreview.state = result.status === 'success' ? 'success' : 'warning'
        linkPreview.message = String(result.message || 'Die Zieladresse konnte nicht bestätigt werden.')
        linkPreview.checkedUrl = resolvedUrl

        if (normalizedHttpUrl(materialForm.linkUrl) === requestedUrl && resolvedUrl !== requestedUrl) {
            materialForm.linkUrl = resolvedUrl
        }

        if (result.title) {
            applySuggestedLinkTitle(String(result.title))
        }

        return linkPreview.state === 'success'
    } catch (error) {
        if (requestId !== linkPreviewRequestId) {
            return false
        }

        linkPreview.state = 'warning'
        linkPreview.message = validationMessages(error, 'url')[0]
            || apiErrorMessage(error, 'Die Zieladresse konnte nicht bestätigt werden.')
        linkPreview.checkedUrl = requestedUrl

        return false
    }
}

function applySuggestedLinkTitle(title) {
    const suggestedTitle = String(title || '').trim()
    if (!suggestedTitle) {
        return
    }

    const currentTitle = materialForm.title.trim()
    const isDefaultTitle = materialDialog.mode === 'create' && ['Link', 'Video'].includes(currentTitle)
    if (currentTitle && (hasEditedMaterialTitle.value || (!isDefaultTitle && currentTitle !== linkPreview.suggestedTitle))) {
        return
    }

    materialForm.title = suggestedTitle
    linkPreview.suggestedTitle = suggestedTitle
}

function resetLinkPreview() {
    window.clearTimeout(linkPreviewTimer)
    linkPreviewRequestId += 1
    linkPreview.state = 'idle'
    linkPreview.message = ''
    linkPreview.checkedUrl = ''
    linkPreview.suggestedTitle = ''
}

function normalizedHttpUrl(value) {
    const trimmedValue = String(value || '').trim()
    if (!trimmedValue) {
        return ''
    }

    const candidate = /^[a-z][a-z\d+.-]*:/iu.test(trimmedValue)
        ? trimmedValue
        : `https://${trimmedValue}`

    try {
        const url = new URL(candidate)

        return ['http:', 'https:'].includes(url.protocol) ? url.toString() : ''
    } catch {
        return ''
    }
}

function isHttpUrl(value) {
    return normalizedHttpUrl(value) !== ''
}

function linkDisplay(value) {
    const url = normalizedHttpUrl(value)
    if (!url) {
        return String(value || '')
    }

    const parsedUrl = new URL(url)
    const hostname = parsedUrl.hostname.replace(/^www\./iu, '')
    const path = parsedUrl.pathname === '/' ? '' : parsedUrl.pathname.replace(/\/$/u, '')

    return `${hostname}${path}`
}

function reminderDateLabel(value, options) {
    const date = reminderDate(value)

    return date ? new Intl.DateTimeFormat('de-AT', options).format(date) : ''
}

function setScreenshotFiles(files) {
    const file = normalizedFiles(files)[0] || null
    revokeScreenshotPreview()
    formErrors.attachments = []

    if (!file) {
        materialForm.attachments = []

        return
    }

    if (!screenshotMimeTypes.includes(file.type)) {
        materialForm.attachments = []
        formErrors.attachments = ['Bitte füge ein Bild im Format PNG, JPG, GIF oder WebP ein.']

        return
    }

    materialForm.attachments = [file]
    if (typeof URL !== 'undefined' && typeof URL.createObjectURL === 'function') {
        screenshotPreviewUrl.value = URL.createObjectURL(file)
    }
}

function focusScreenshotPasteZone(event) {
    event.currentTarget?.focus?.()
}

function focusLinkPasteZone(event) {
    event.currentTarget?.focus?.()
}

function revokeScreenshotPreview() {
    if (
        screenshotPreviewUrl.value
        && typeof URL !== 'undefined'
        && typeof URL.revokeObjectURL === 'function'
    ) {
        URL.revokeObjectURL(screenshotPreviewUrl.value)
    }

    screenshotPreviewUrl.value = ''
}

async function openEditDialog(item) {
    resetForm()
    isAutomaticTagEditing.value = false
    materialDialog.item = item
    materialDialog.mode = item.can_edit === false ? 'view' : 'edit'
    if (materialDialog.mode === 'view') {
        try {
            const response = await axios.get(materialsV2Api.item(item))
            if (materialDialog.mode === 'view' && materialDialog.item?.id === item.id) {
                materialDialog.item = response.data.data
                materialDialog.open = true
            }
        } catch (error) {
            notify(apiErrorMessage(error, 'Das Material konnte nicht geöffnet werden.'), 'error')
        }

        return
    }

    materialForm.title = item.title || ''
    materialForm.category = itemSystemCategory(item) || ''
    materialForm.personalCategory = itemCustomCategory(item) || ''
    materialForm.clusterName = item.cluster?.name || ''
    materialForm.description = item.description || ''
    materialForm.reminderKind = item.todo_priority ? 'todo' : 'appointment'
    materialForm.reminderDate = item.reminder_date || ''
    materialForm.reminderTime = item.reminder_time || ''
    materialForm.reminderEndTime = item.reminder_end_time || ''
    materialForm.linkUrl = item.link_url || ''
    materialForm.duration = formatVideoDuration(item.duration_seconds)
    materialForm.keywords = (item.user_keywords || []).join(', ')
    materialDialog.open = true
}

function hasUnchangedLink() {
    return materialDialog.mode === 'edit' && materialForm.linkUrl === materialDialog.item?.link_url
}

function openMaterialCard(item, event) {
    const interactiveTarget = event.target?.closest?.(
        'a, button, input, select, textarea, [contenteditable="true"], [role="link"], [role="button"], .v-list-item',
    )

    if (interactiveTarget && interactiveTarget !== event.currentTarget) {
        return
    }

    openEditDialog(item)
}

function updateCardPreview(itemId, open) {
    if (open || cardPreviewId.value === itemId) {
        cardPreviewId.value = open ? itemId : null
    }
}

function closeMaterialDialog() {
    if (!materialDialog.saving) {
        isAutomaticTagEditing.value = false
        materialDialog.open = false
        resetLinkPreview()
        revokeScreenshotPreview()
    }
}

async function saveMaterial({ forceNewCategory = false, forceNewCluster = false } = {}) {
    if (isVideoForm.value && invalidVideoDuration.value) {
        return
    }

    clearFormErrors()
    materialDialog.saving = true
    const isCreating = materialDialog.mode === 'create'
    const isSavingReminder = isReminderForm.value
    const isSavingTodo = isTodoForm.value
    const isSavingScreenshot = isScreenshotForm.value
    const isSavingLink = isLinkForm.value
    const isSavingVideo = isVideoForm.value
    const isSavingFile = isFileForm.value
    const isSavingNote = isNoteForm.value

    try {
        const initialLinkUrl = normalizedHttpUrl(materialForm.linkUrl)
        if (isSavingLink && initialLinkUrl && !hasUnchangedLink() && linkPreview.checkedUrl !== initialLinkUrl) {
            await inspectLinkUrl({ force: true })
        }

        const linkUrl = normalizedHttpUrl(materialForm.linkUrl) || materialForm.linkUrl.trim()

        if (isCreating) {
            const payload = new FormData()
            payload.append('title', materialForm.title.trim())

            if (materialForm.category) {
                payload.append('system_category', materialForm.category)
            }
            if (normalizedCategory()) {
                payload.append('custom_category', normalizedCategory())
            }

            if (forceNewCategory) {
                payload.append('force_new_category', '1')
            }

            if (normalizedClusterName()) {
                payload.append('cluster_name', normalizedClusterName())
            }

            if (forceNewCluster) {
                payload.append('force_new_cluster', '1')
            }

            if (materialForm.description.trim()) {
                payload.append('description', materialForm.description.trim())
            }

            if (isSavingTodo) {
                payload.append('reminder_kind', 'todo')
            } else if (isSavingReminder) {
                payload.append('reminder_date', materialForm.reminderDate)
                if (materialForm.reminderTime) {
                    payload.append('reminder_time', materialForm.reminderTime)
                }
                if (materialForm.reminderEndTime) {
                    payload.append('reminder_end_time', materialForm.reminderEndTime)
                }
            } else if (isSavingLink) {
                payload.append('link_url', linkUrl)
                if (isSavingVideo && videoDurationSeconds.value !== null) {
                    payload.append('duration_seconds', String(videoDurationSeconds.value))
                }
            } else {
                if (!isSavingScreenshot) {
                    normalizedKeywords().forEach((keyword) => payload.append('user_keywords[]', keyword))
                }
                normalizedFiles(materialForm.attachments).forEach((file) => payload.append('attachments[]', file))
            }

            await axios.post(materialsV2Api.storeItem(), payload)
        } else {
            const editedItem = materialDialog.item
            const response = await axios.put(materialsV2Api.updateItem(editedItem), {
                title: materialForm.title.trim(),
                system_category: materialForm.category || null,
                custom_category: normalizedCategory() || null,
                force_new_category: forceNewCategory,
                cluster_name: normalizedClusterName() || null,
                force_new_cluster: forceNewCluster,
                ...(materialForm.description !== (editedItem.description || '')
                    ? { description: materialForm.description.trim() || null }
                    : {}),
                reminder_date: isSavingReminder && !isSavingTodo ? materialForm.reminderDate : null,
                reminder_time: isSavingReminder && !isSavingTodo ? materialForm.reminderTime || null : null,
                reminder_end_time: isSavingReminder && !isSavingTodo ? materialForm.reminderEndTime || null : null,
                ...(isSavingTodo && materialForm.todoPriority !== null
                    ? { todo_priority: materialForm.todoPriority }
                    : {}),
                ...(isSavingTodo && materialForm.todoCompleted !== null
                    ? { completed: materialForm.todoCompleted }
                    : {}),
                ...(isSavingLink && !hasUnchangedLink() ? { link_url: linkUrl } : {}),
                ...(isSavingVideo && videoDurationSeconds.value !== (editedItem.duration_seconds ?? null)
                    ? { duration_seconds: videoDurationSeconds.value }
                    : {}),
                ...(!isSavingReminder && materialForm.keywords !== (editedItem.user_keywords || []).join(', ')
                    ? { user_keywords: normalizedKeywords() }
                    : {}),
            })
            const saved = response?.data?.data
            const savedAppointmentDate = saved?.reminder_date ?? materialForm.reminderDate
            if (isSavingReminder && !isSavingTodo && isReminderListView.value && isCalendarDate(savedAppointmentDate)) {
                calendarDateAfterAppointmentEdit = savedAppointmentDate
            }
            const previousCustomCategory = itemCustomCategory(editedItem)
            const isPersonalFilter = isCustomCategorySelected.value
            const previousCategory = isPersonalFilter && previousCustomCategory
                ? customCategoryKey(previousCustomCategory)
                : itemSystemCategory(editedItem)
            const newCustomCategory = saved?.custom_category ?? normalizedCategory()
            const newCategory = isPersonalFilter
                ? (newCustomCategory && customCategoryKey(newCustomCategory))
                : (saved?.system_category ?? materialForm.category)
            if (selectedCategory.value === previousCategory && newCategory !== previousCategory) {
                isResettingFiltersAfterCreate = true
                selectedCategory.value = newCategory || allCategoriesValue
                await nextTick()
                isResettingFiltersAfterCreate = false
            }
            applyUpdatedMaterial(saved)
        }

        materialDialog.open = false
        revokeScreenshotPreview()

        if (isCreating) {
            await resetFiltersAfterCreate(
                isSavingReminder
                    ? reminderCategoryName
                    : isSavingScreenshot
                      ? screenshotCategoryName
                      : isSavingLink
                        ? (isSavingVideo ? videoCategoryName : linkCategoryName)
                        : isSavingFile
                          ? fileCategoryName
                        : isSavingNote
                          ? noteCategoryName
                          : null,
                isSavingTodo,
            )
        } else {
            page.value = 1
            todoPage.value = 1
        }

        await Promise.all([loadItems(), loadConfig()])
        notify(
            isSavingTodo
                ? 'To-do gespeichert.'
                : isSavingReminder
                ? 'Termin gespeichert.'
                : isSavingScreenshot
                  ? 'Screenshot gespeichert.'
                  : isSavingLink
                    ? (isSavingVideo ? 'Video gespeichert.' : 'Link gespeichert.')
                    : isSavingFile
                      ? 'Dateien gespeichert.'
                    : isSavingNote
                      ? 'Notiz gespeichert.'
                    : 'Material gespeichert.',
        )
    } catch (error) {
        if (showCategorySuggestion(error)) {
            return
        }

        if (showClusterSuggestion(error, { forceNewCategory })) {
            return
        }

        applyValidationErrors(error)
        if (error.response?.status !== 422) {
            notify(apiErrorMessage(error, 'Das Material konnte nicht gespeichert werden.'), 'error')
        }
    } finally {
        materialDialog.saving = false
    }
}

async function resetFiltersAfterCreate(category = null, isTodo = false) {
    window.clearTimeout(searchTimer)
    isResettingFiltersAfterCreate = true
    search.value = ''
    if (selectedSchoolId.value && selectedSchoolId.value !== sourceSchools.value[0]?.id) {
        selectedSchoolId.value = 0
    }
    const current = selectedCategory.value
    if (isTodo) {
        reminderDisplayMode.value = 'standard'
    }
    if (isReminderCategory(category)) {
        appointmentListScope.value = 'current'
    }
    selectedCategory.value = !isTodo && Array.isArray(current) && current.length > 1 && category
        ? normalizeAreaSelection([...current, category])
        : (category || allCategoriesValue)
    page.value = 1
    todoPage.value = 1

    await nextTick()

    isResettingFiltersAfterCreate = false
}

function showCategorySuggestion(error) {
    const suggestion = error.response?.data?.category_suggestion
    if (error.response?.status !== 409 || !suggestion?.entered || !suggestion?.existing) {
        return false
    }

    categorySuggestionDialog.entered = String(suggestion.entered)
    categorySuggestionDialog.existing = String(suggestion.existing)
    categorySuggestionDialog.open = true

    return true
}

async function useSuggestedCategory() {
    materialForm.personalCategory = categorySuggestionDialog.existing
    categorySuggestionDialog.open = false
    await saveMaterial()
}

async function keepNewCategory() {
    materialForm.personalCategory = categorySuggestionDialog.entered
    categorySuggestionDialog.open = false
    await saveMaterial({ forceNewCategory: true })
}

function showClusterSuggestion(error, { forceNewCategory = false } = {}) {
    const suggestion = error.response?.data?.cluster_suggestion
    if (error.response?.status !== 409 || !suggestion?.entered || !suggestion?.existing) {
        return false
    }

    clusterSuggestionDialog.entered = String(suggestion.entered)
    clusterSuggestionDialog.existing = String(suggestion.existing)
    clusterSuggestionDialog.forceNewCategory = forceNewCategory
    clusterSuggestionDialog.open = true

    return true
}

async function useSuggestedCluster() {
    materialForm.clusterName = clusterSuggestionDialog.existing
    clusterSuggestionDialog.open = false
    await saveMaterial({
        forceNewCategory: clusterSuggestionDialog.forceNewCategory,
    })
}

async function keepNewCluster() {
    materialForm.clusterName = clusterSuggestionDialog.entered
    clusterSuggestionDialog.open = false
    await saveMaterial({
        forceNewCategory: clusterSuggestionDialog.forceNewCategory,
        forceNewCluster: true,
    })
}

function openAttachmentDialog(item) {
    attachmentDialog.item = item
    attachmentDialog.files = []
    attachmentDialog.error = []
    attachmentDialog.open = true
}

function closeAttachmentDialog() {
    if (!attachmentDialog.saving) {
        attachmentDialog.open = false
    }
}

async function saveAttachments() {
    attachmentDialog.saving = true
    attachmentDialog.error = []

    try {
        const payload = new FormData()
        const attachments = attachmentDialog.files || []
        attachments.forEach((file) => payload.append('attachments[]', file))
        const response = await axios.post(materialsV2Api.storeAttachments(attachmentDialog.item), payload)
        applyUpdatedMaterial(response.data?.data)

        attachmentDialog.open = false
        await loadItems()
        notify('Dateien hinzugefügt.')
    } catch (error) {
        attachmentDialog.error = validationMessages(error, 'attachments')
        if (!attachmentDialog.error.length) {
            notify(apiErrorMessage(error, 'Die Dateien konnten nicht gespeichert werden.'), 'error')
        }
    } finally {
        attachmentDialog.saving = false
    }
}

async function removeAttachment(item, attachment) {
    try {
        await axios.delete(materialsV2Api.destroyAttachment(attachment))
        item.attachments = item.attachments.filter((entry) => entry.id !== attachment.id)
        await loadItems()
        notify('Datei entfernt.')
    } catch (error) {
        notify(apiErrorMessage(error, 'Die Datei konnte nicht entfernt werden.'), 'error')
    }
}

function openDeleteDialog(item) {
    deleteDialog.item = item
    deleteDialog.open = true
}

async function deleteMaterial() {
    deleteDialog.saving = true

    try {
        const item = deleteDialog.item
        await axios.delete(materialsV2Api.destroyItem(item))
        deleteDialog.open = false
        if (materialDialog.open && materialDialog.item?.id === item.id) {
            closeMaterialDialog()
        }
        await Promise.all([loadItems(), loadConfig()])
        if (page.value > meta.value.last_page) {
            page.value = meta.value.last_page
            await loadItems()
        }
        notify('Material gelöscht.')
    } catch (error) {
        notify(apiErrorMessage(error, 'Das Material konnte nicht gelöscht werden.'), 'error')
    } finally {
        deleteDialog.saving = false
    }
}

async function retryProcessing(item) {
    try {
        await axios.post(materialsV2Api.retryProcessing(item))
        item.processing_status = 'pending'
        item.processing_error = null
        await loadItems()
        notify('Verarbeitung neu gestartet.', 'info')
    } catch (error) {
        notify(apiErrorMessage(error, 'Die Verarbeitung konnte nicht neu gestartet werden.'), 'error')
    }
}

async function recalculateAutomaticTags(item) {
    tagAction.type = 'recalculate'
    tagAction.itemId = item.id
    tagAction.tagName = ''

    try {
        await axios.post(materialsV2Api.recalculateAutomaticTags(item))
        item.processing_status = 'pending'
        await loadItems()
        notify('Automatische Tag-Erkennung gestartet.', 'info')
    } catch (error) {
        notify(apiErrorMessage(error, 'Die automatischen Tags konnten nicht neu berechnet werden.'), 'error')
    } finally {
        resetTagAction()
    }
}

async function removeAutomaticTag(item, suggestion) {
    tagAction.type = 'remove'
    tagAction.itemId = item.id
    tagAction.tagName = suggestion.name

    try {
        const response = await axios.delete(materialsV2Api.destroyAutomaticTag(item), {
            data: {
                tag_name: suggestion.name,
            },
        })
        applyUpdatedMaterial(response.data?.data)
        notify('Automatischer Tag entfernt.')
    } catch (error) {
        notify(apiErrorMessage(error, 'Der automatische Tag konnte nicht entfernt werden.'), 'error')
    } finally {
        resetTagAction()
    }
}

async function convertAutomaticTag(item, suggestion) {
    tagAction.type = 'convert'
    tagAction.itemId = item.id
    tagAction.tagName = suggestion.name

    try {
        const response = await axios.post(materialsV2Api.convertAutomaticTag(item), {
            tag_name: suggestion.name,
        })
        applyUpdatedMaterial(response.data?.data)
        materialForm.keywords = (materialDialog.item?.user_keywords || []).join(', ')
        notify('Tag als eigenes Suchwort übernommen.')
    } catch (error) {
        notify(apiErrorMessage(error, 'Der Tag konnte nicht übernommen werden.'), 'error')
    } finally {
        resetTagAction()
    }
}

function applyUpdatedMaterial(updatedItem) {
    if (!updatedItem) {
        return
    }

    const index = items.value.findIndex((item) => item.id === updatedItem.id)
    if (index !== -1) {
        items.value[index] = updatedItem
    }

    const todoIndex = todos.value.findIndex((item) => item.id === updatedItem.id)
    if (todoIndex !== -1) {
        todos.value[todoIndex] = updatedItem
    }

    if (materialDialog.item?.id === updatedItem.id) {
        materialDialog.item = updatedItem
    }
}

function isTagAction(type, tagName) {
    return tagAction.type === type && tagAction.tagName === tagName
}

function resetTagAction() {
    tagAction.type = ''
    tagAction.itemId = null
    tagAction.tagName = ''
}

function previewAttachment(attachment) {
    previewDialog.attachment = attachment
    previewDialog.open = true
}

function closePreviewDialog() {
    previewDialog.open = false
}

function resetForm() {
    revokeScreenshotPreview()
    resetLinkPreview()
    hasEditedMaterialTitle.value = false
    materialForm.title = ''
    materialForm.category = ''
    materialForm.personalCategory = ''
    materialForm.clusterName = ''
    materialForm.description = ''
    materialForm.reminderKind = 'appointment'
    materialForm.todoPriority = null
    materialForm.todoCompleted = null
    materialForm.reminderDate = ''
    materialForm.reminderTime = ''
    materialForm.reminderEndTime = ''
    materialForm.linkUrl = ''
    materialForm.duration = ''
    materialForm.keywords = ''
    materialForm.attachments = []
    clearFormErrors()
    materialPrecognition.reset()
}

function clearFormErrors() {
    Object.keys(formErrors).forEach((key) => {
        formErrors[key] = []
    })
}

function validateMaterialField(field) {
    materialPrecognition.validate(field)
}

function materialErrorMessages(field) {
    return materialPrecognition.errorMessages(field, formErrors[field])
}

function applyValidationErrors(error) {
    formErrors.title = validationMessages(error, 'title')
    formErrors.system_category = validationMessages(error, 'system_category')
    formErrors.custom_category = validationMessages(error, 'custom_category')
    formErrors.cluster_name = validationMessages(error, 'cluster_name')
    formErrors.description = validationMessages(error, 'description')
    formErrors.reminder_date = validationMessages(error, 'reminder_date')
    formErrors.reminder_time = validationMessages(error, 'reminder_time')
    formErrors.reminder_end_time = validationMessages(error, 'reminder_end_time')
    formErrors.todo_priority = validationMessages(error, 'todo_priority')
    formErrors.completed = validationMessages(error, 'completed')
    formErrors.link_url = validationMessages(error, 'link_url')
    formErrors.duration_seconds = validationMessages(error, 'duration_seconds')
    formErrors.user_keywords = validationMessages(error, 'user_keywords')
    formErrors.attachments = [
        ...validationMessages(error, 'attachments'),
        ...validationMessages(error, 'attachments.0'),
    ]
}

function normalizedCategory() {
    return String(materialForm.personalCategory || '').trim()
}

function normalizedClusterName() {
    return String(materialForm.clusterName || '').trim()
}

function normalizedFiles(files) {
    if (!files) {
        return []
    }

    return Array.isArray(files) ? files : [files]
}

function validationMessages(error, key) {
    return error.response?.data?.errors?.[key] || []
}

function normalizedKeywords() {
    return materialForm.keywords
        .split(/[,;\n]+/u)
        .map((keyword) => keyword.trim())
        .filter(Boolean)
        .filter((keyword, index, keywords) => keywords.findIndex((candidate) => candidate.toLowerCase() === keyword.toLowerCase()) === index)
        .slice(0, 20)
}

function apiErrorMessage(error, fallback) {
    return error.response?.data?.message || fallback
}

function notify(message, type = 'success') {
    notification.notify({
        message,
        type,
        timeout: 3200,
    })
}
</script>

<style scoped>
.materials-v2-page {
    --materials-v2-ink: #172d3b;
    --materials-v2-muted: #617482;
    --materials-v2-accent: #ff7a32;
    --materials-v2-mint: #2fbf91;
    min-height: 100%;
    position: relative;
    overflow: hidden;
    background:
        radial-gradient(circle at 15% 10%, rgba(47, 191, 145, 0.12), transparent 32rem),
        linear-gradient(145deg, #f8fbfa 0%, #f4f7f9 52%, #fff8f2 100%);
    color: var(--materials-v2-ink);
}

.materials-v2-content {
    position: relative;
    z-index: 1;
    width: min(1500px, 100%);
    margin: 0;
}

.materials-v2-orb {
    position: absolute;
    border-radius: 999px;
    filter: blur(5px);
    pointer-events: none;
}

.materials-v2-orb--one {
    width: 320px;
    height: 320px;
    top: -160px;
    right: -70px;
    background: rgba(255, 122, 50, 0.13);
}

.materials-v2-orb--two {
    width: 250px;
    height: 250px;
    bottom: -120px;
    left: -90px;
    background: rgba(47, 191, 145, 0.13);
}

.materials-v2-system-navigation {
    display: flex;
    align-items: center;
    border-bottom: 1px solid rgba(23, 45, 59, 0.08);
    background: rgba(248, 250, 253, 0.94);
}

.materials-v2-system-tabs {
    flex: 1;
    min-width: 0;
    padding: 0 22px;
}

.materials-v2-admin-button {
    flex-shrink: 0;
    margin-left: auto;
    margin-right: 22px;
    color: var(--materials-v2-muted);
    text-transform: none;
    letter-spacing: 0;
    font-size: 0.78rem;
    font-weight: 650;
    border-bottom: 2px solid transparent;
}

.materials-v2-admin-button--active {
    color: var(--materials-v2-accent);
    border-bottom-color: var(--materials-v2-accent);
}

.materials-v2-administration {
    padding: 22px;
}

.materials-v2-admin-panels {
    width: 100%;
    display: flex;
    flex-direction: column;
    justify-content: flex-start;
    gap: 8px;
    border-radius: 16px;
    border: 1px solid rgba(148, 163, 184, 0.16);
    background: rgba(30, 41, 59, 0.8);
    padding: 10px;
    margin-bottom: 16px;
}

.materials-v2-admin-panel-switcher {
    width: 100%;
    flex-wrap: wrap;
    row-gap: 6px;
    height: auto !important;
}

.materials-v2-admin-panel-button {
    text-transform: none;
    letter-spacing: 0;
    font-weight: 650;
    height: auto !important;
    min-height: 56px !important;
}

.materials-v2-admin-settings {
    width: 520px;
    max-width: 100%;
}

.materials-v2-system-tab,
.materials-v2-clear-areas {
    min-width: auto;
    padding: 0 1.05rem;
    color: var(--materials-v2-muted);
    font-size: 0.78rem;
    font-weight: 650;
    letter-spacing: 0;
    text-transform: none;
}

.materials-v2-clear-areas {
    border-inline-end: 1px solid rgba(23, 45, 59, 0.1);
}

.materials-v2-all-areas-short {
    display: none;
}

.materials-v2-system-tab :deep(.v-btn__content) {
    gap: 0.35rem;
}

.materials-v2-system-tab,
.materials-v2-system-tab-create-button,
.materials-v2-card {
    --materials-v2-area-ink: color-mix(in srgb, #112035 84%, var(--materials-v2-area-color, #b9c9de));
}

.materials-v2-system-tab[aria-pressed='true'] {
    color: var(--materials-v2-area-ink);
    background-color: color-mix(in srgb, var(--materials-v2-area-color) 32%, transparent);
    font-weight: 800;
}

.materials-v2-clear-areas[aria-pressed='true'] {
    background: rgba(var(--v-theme-primary), 0.09);
    color: rgb(var(--v-theme-primary));
}

.materials-v2-area-icon {
    display: inline-grid;
    width: 1.65rem;
    aspect-ratio: 1;
    flex-shrink: 0;
    place-items: center;
    border-radius: 0.4rem;
    background-color: var(--materials-v2-area-color);
    color: var(--materials-v2-area-ink);
}

.materials-v2-system-tab-count {
    color: inherit;
    font-size: 0.7rem;
    opacity: 0.72;
}

.materials-v2-system-tab-create-button {
    align-self: center;
    margin-inline: -0.45rem 0.15rem;
    color: var(--materials-v2-area-ink);
}

.materials-v2-workspace {
    display: grid;
    min-height: calc(100vh - 184px);
    grid-template-columns: var(--materials-category-width, 250px) 12px minmax(0, 1fr);
}

.materials-v2-category-panel {
    min-width: 0;
    padding: 1.25rem 0.85rem;
    background: rgba(247, 249, 252, 0.78);
}

.materials-v2-workspace--resizing {
    cursor: col-resize;
    user-select: none;
}

.materials-v2-category-splitter {
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: col-resize;
    touch-action: none;
    background: rgba(247, 249, 252, 0.78);
    border-inline: 1px solid rgba(23, 45, 59, 0.08);
}

.materials-v2-category-splitter span {
    width: 3px;
    height: 36px;
    border-radius: 3px;
    background: rgba(23, 45, 59, 0.25);
}

.materials-v2-category-splitter:hover,
.materials-v2-category-splitter:focus-visible,
.materials-v2-workspace--resizing .materials-v2-category-splitter {
    outline: 2px solid rgb(var(--v-theme-primary));
    outline-offset: -2px;
}

.materials-v2-category-panel-heading {
    display: flex;
    min-height: 32px;
    padding: 0 0.35rem 0.65rem;
    align-items: center;
    justify-content: space-between;
    gap: 0.5rem;
    color: var(--materials-v2-muted);
    font-size: 0.68rem;
    font-weight: 800;
    letter-spacing: 0.08em;
    text-transform: uppercase;
}

.materials-v2-category-list {
    max-height: calc(100vh - 265px);
    overflow-y: auto;
}

.materials-v2-category-item {
    border: 1px solid transparent;
    background: transparent;
    cursor: pointer;
}

.materials-v2-category-item.v-list-item--active {
    border-color: rgba(var(--v-theme-primary), 0.14);
    background: rgba(var(--v-theme-primary), 0.06);
}

.materials-v2-category-item-actions {
    display: inline-flex;
    align-items: center;
    gap: 0.2rem;
}

.materials-v2-category-item-count,
.materials-v2-cluster-count {
    color: var(--materials-v2-muted);
    font-size: 0.72rem;
    font-variant-numeric: tabular-nums;
}

.materials-v2-cluster-list-empty {
    margin: 0.75rem 0.35rem;
    color: var(--materials-v2-muted);
    font-size: 0.78rem;
    line-height: 1.45;
}

.materials-v2-main {
    min-width: 0;
    padding: 0.85rem 1.8rem 2rem;
}

.materials-v2-toolbar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    min-height: 48px;
    gap: 1rem;
}

.materials-v2-result-heading {
    font-size: 0.9rem;
    font-weight: 800;
}

.materials-v2-toolbar-actions {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    flex-wrap: wrap;
    gap: 0.75rem;
    margin-inline-start: auto;
}

.materials-v2-timetable-toggle {
    display: inline-flex;
    align-items: center;
    gap: 0.4rem;
    color: var(--materials-v2-ink);
    font-size: 0.85rem;
    cursor: pointer;
}

.materials-v2-timetable-toggle input {
    accent-color: rgb(var(--v-theme-primary));
}

.materials-v2-timetable-notice {
    margin-block: 0.25rem 0.6rem;
    color: var(--materials-v2-muted);
    font-size: 0.85rem;
}

.materials-v2-display-toggle {
    border-color: rgba(23, 45, 59, 0.14);
    background: rgba(255, 255, 255, 0.88);
}

.materials-v2-display-toggle :deep(.v-btn) {
    min-width: 78px;
    text-transform: none;
}

.materials-v2-card-grid {
    --materials-v2-column-width: 12.5rem;
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(min(100%, var(--materials-v2-column-width)), 1fr));
    align-items: start;
    column-gap: 0.5rem;
}

.materials-v2-card-grid--packed {
    container: materials-card-grid / inline-size;
    grid-auto-flow: row dense;
    grid-auto-rows: 1px;
}

.materials-v2-reminders-split {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 20rem), 1fr));
    align-items: start;
    gap: 1.5rem;
}

.materials-v2-reminders-split > section,
.materials-v2-todo-copy {
    min-width: 0;
}

.materials-v2-card-grid--appointment-list {
    grid-template-columns: minmax(0, 1fr);
}

.materials-v2-reminder-empty {
    padding-block: 0.7rem;
}

.materials-v2-todos {
    display: flex;
    align-self: stretch;
    flex-direction: column;
}

.materials-v2-todo-empty {
    min-height: 7rem;
    flex: 1;
    border-radius: 0.8rem;
    background: linear-gradient(180deg, rgba(var(--v-theme-primary), 0.11), rgba(var(--v-theme-primary), 0.015));
}

.materials-v2-todo-list {
    display: grid;
    gap: 0.65rem;
    padding: 0;
    list-style: none;
}

.materials-v2-todo {
    --todo-accent: #35658d;
    --todo-wash: #e8f2fb;
    display: grid;
    grid-template-columns: 44px minmax(0, 1fr);
    align-items: start;
    column-gap: 0.4rem;
    padding: 0.55rem 0.8rem 0.75rem 0.35rem;
    border: 1px solid color-mix(in srgb, var(--todo-accent) 24%, #fff);
    border-inline-start: 4px solid var(--todo-accent);
    border-radius: 0;
    background: linear-gradient(110deg, var(--todo-wash), #fff 76%);
    color: #172d3b;
}

.materials-v2-todo[data-priority='high'] {
    --todo-accent: #9a570c;
    --todo-wash: #fff1d9;
}

.materials-v2-todo[data-priority='very_high'] {
    --todo-accent: #ad3c43;
    --todo-wash: #fdebed;
}

.materials-v2-todo.materials-v2-todo--completed {
    --todo-accent: #39745b;
    --todo-wash: #ebf5ee;
}

.materials-v2-todo-checkbox {
    display: grid;
    width: 44px;
    min-height: 44px;
    place-items: center;
}

.materials-v2-todo-checkbox input {
    margin: 0;
    width: 1.35rem;
    height: 1.35rem;
    accent-color: var(--todo-accent);
    cursor: pointer;
}

.materials-v2-todo-checkbox input:disabled {
    cursor: default;
}

.materials-v2-todo-title {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.5rem;
    width: 100%;
    min-height: 44px;
    padding: 0.3rem 0.25rem 0.3rem 0;
    border: 0;
    border-radius: 0.35rem;
    background: transparent;
    color: inherit;
    text-align: start;
    font: inherit;
    font-size: 1rem;
    font-weight: 700;
    line-height: 1.35;
    overflow-wrap: anywhere;
    cursor: pointer;
}

.materials-v2-todo-title .v-icon {
    flex-shrink: 0;
    color: var(--todo-accent);
}

.materials-v2-todo-title:hover > span {
    text-decoration: underline;
}

.materials-v2-todo-title:focus-visible,
.materials-v2-todo-checkbox input:focus-visible {
    outline: 2px solid var(--todo-accent);
    outline-offset: 2px;
}

.materials-v2-todo--completed .materials-v2-todo-title > span {
    color: #415f50;
    text-decoration: line-through;
}

.materials-v2-todo-actions {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.15rem 0.65rem;
}

.materials-v2-todo-meta {
    font-size: 0.75rem;
    overflow-wrap: anywhere;
}

.materials-v2-todo-status {
    display: inline-flex;
    align-items: center;
    gap: 0.25rem;
    color: var(--todo-accent);
    font-weight: 650;
}

.materials-v2-area-column {
    display: grid;
    min-width: 0;
    padding-bottom: 0.4rem;
    gap: 0.4rem;
}

.materials-v2-area-cards {
    display: grid;
    min-width: 0;
    align-content: start;
    gap: 0.4rem;
}

.materials-v2-area-column--split-reminders {
    align-items: start;
    gap: 0.75rem;
}

@container materials-card-grid (min-width: 25.5rem) {
    .materials-v2-area-column--split-reminders {
        grid-column: span 2;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        column-gap: 0.5rem;
    }
}

.materials-v2-card {
    position: relative;
    overflow: hidden;
    border: 1px solid rgba(23, 45, 59, 0.08);
    border-top: 4px solid var(--materials-v2-area-color, #b8c2c9);
    background: color-mix(in srgb, var(--materials-v2-area-color, #fff) 48%, #fff);
    color: var(--materials-v2-area-ink);
    box-shadow: 0 12px 40px rgba(23, 45, 59, 0.07);
    cursor: pointer;
    transition: transform 180ms ease, border-color 180ms ease, box-shadow 180ms ease;
}

.materials-v2-card:focus-visible {
    outline: 3px solid var(--materials-v2-area-ink);
    outline-offset: 3px;
}

.materials-v2-card:hover {
    transform: translateY(-3px);
    border-color: color-mix(in srgb, var(--materials-v2-area-color) 35%, transparent);
    border-top-color: var(--materials-v2-area-color);
    box-shadow: 0 18px 50px rgba(23, 45, 59, 0.12);
}

.materials-v2-card--todo,
.materials-v2-card--todo:hover {
    --materials-v2-area-ink: #172d3b;
    border: 1px solid rgba(var(--v-theme-on-surface), 0.13);
    border-inline-start: 4px solid var(--materials-v2-area-color);
    background: rgb(var(--v-theme-surface));
}

.materials-v2-card--todo .materials-v2-source-school {
    border-bottom-color: rgba(var(--v-theme-on-surface), 0.13);
    background: transparent;
    color: var(--materials-v2-muted);
}

.materials-v2-card--todo .materials-v2-area-icon,
.materials-v2-card-preview-overlay :deep(.materials-v2-card-preview--todo .materials-v2-area-icon) {
    background: #f0f2f4;
    color: #172d3b;
}

.materials-v2-card--todo .materials-v2-card-chip {
    border-color: rgba(var(--v-theme-on-surface), 0.18);
    background: #f0f2f4;
    color: #172d3b;
}

.materials-v2-card--todo .materials-v2-card-title {
    white-space: normal;
    overflow-wrap: anywhere;
}

.materials-v2-todo-card-priority {
    display: inline-flex;
    align-items: center;
    gap: 0.25rem;
    padding: 0.1rem 0.35rem;
    border: 1px solid;
    border-radius: 0.4rem;
    font-size: 0.73rem;
    line-height: 1.2;
}

.materials-v2-card-complete {
    min-width: 34px;
    min-height: 34px;
    margin-inline-start: auto;
}

.materials-v2-card-preview-overlay :deep(.materials-v2-card-preview) {
    padding: 1.15rem 1.3rem 1.3rem;
    overflow: auto;
    border: 1px solid color-mix(in srgb, var(--materials-v2-area-color) 45%, #e1e6eb);
    border-top: 4px solid var(--materials-v2-area-color);
    border-radius: 0.9rem;
    background: color-mix(in srgb, var(--materials-v2-area-color) 9%, #fff);
    color: #172d3b;
    box-shadow: 0 16px 42px rgba(23, 45, 59, 0.22);
    overflow-wrap: anywhere;
}

.materials-v2-card-preview-overlay :deep(.materials-v2-card-preview--todo) {
    border: 1px solid rgba(var(--v-theme-on-surface), 0.13);
    border-inline-start: 4px solid var(--materials-v2-area-color);
    background: rgb(var(--v-theme-surface));
}

.materials-v2-card-preview-heading {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 0.3rem 0.55rem;
    font-size: 0.8rem;
    font-weight: 650;
}

.materials-v2-card-preview-school {
    margin-inline-start: auto;
    color: #506371;
    font-weight: 500;
}

.materials-v2-card-preview-title {
    margin-top: 0.65rem;
    font-size: clamp(1.2rem, 3.5vw, 1.6rem);
    font-weight: 700;
    line-height: 1.24;
}

.materials-v2-card-preview-description {
    margin-top: 0.4rem;
    color: #3c5262;
    font-size: 0.95rem;
    line-height: 1.55;
    white-space: pre-wrap;
}

.materials-v2-card-preview-details {
    display: flex;
    flex-wrap: wrap;
    gap: 0.5rem 1.15rem;
    margin-top: 0.9rem;
    padding-top: 0.65rem;
    border-top: 1px solid rgba(23, 45, 59, 0.15);
    font-size: 0.82rem;
}

.materials-v2-card-preview-details dt {
    color: #506371;
    font-size: 0.73rem;
}

.materials-v2-card-preview-details dd {
    font-weight: 600;
}

.materials-v2-card-preview-overlay :deep(.materials-v2-card-unfold-enter-active) {
    transition: opacity 170ms ease-out, transform 170ms cubic-bezier(0.2, 0.7, 0.3, 1);
}

.materials-v2-card-preview-overlay :deep(.materials-v2-card-unfold-leave-active) {
    pointer-events: none;
    transition: opacity 100ms ease-in, transform 100ms ease-in;
}

.materials-v2-card-preview-overlay :deep(.materials-v2-card-unfold-enter-from),
.materials-v2-card-preview-overlay :deep(.materials-v2-card-unfold-leave-to) {
    transform: scale(0.76, 0.64);
    opacity: 0;
}

@media (prefers-reduced-motion: reduce) {
    .materials-v2-card,
    .materials-v2-card-preview-overlay :deep(.materials-v2-card-unfold-enter-active),
    .materials-v2-card-preview-overlay :deep(.materials-v2-card-unfold-leave-active) {
        transition: none;
    }

    .materials-v2-card:hover {
        transform: none;
    }
}

.materials-v2-source-school {
    position: relative;
    display: flex;
    align-items: center;
    gap: 0.3rem;
    padding: 0.15rem 0.5rem;
    border-bottom: 1px solid #ead79b;
    background-color: #fff2c6;
    color: #4f3b11;
    font-size: 0.68rem;
    font-weight: 550;
    line-height: 1.35;
}

.materials-v2-source-school span {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.materials-v2-card-content {
    position: relative;
}

.materials-v2-card-heading {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) fit-content(42%);
    align-items: center;
    gap: 0.1rem 0.35rem;
}

.materials-v2-card-heading .materials-v2-area-icon {
    grid-row: 1 / 3;
    width: 1.75rem;
    border-radius: 0.5rem;
}

.materials-v2-card-area {
    display: block;
    grid-column: 2;
    grid-row: 1;
    overflow: hidden;
    color: var(--materials-v2-area-ink);
    font-size: 0.69rem;
    font-weight: 550;
    line-height: 1.2;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.materials-v2-card-category {
    grid-column: 3;
    grid-row: 1;
    min-width: 0;
    padding: 0.1rem 0.3rem;
    overflow: hidden;
    border: 1px solid;
    border-radius: 1rem;
    font-size: 0.64rem;
    line-height: 1.1;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.materials-v2-card-metadata:not(:empty) {
    margin-top: 0.35rem;
}

.materials-v2-card-chip {
    --materials-v2-chip-accent: var(--materials-v2-area-color);
    border-color: color-mix(in srgb, currentColor 50%, transparent);
    background-color: color-mix(in srgb, var(--materials-v2-chip-accent) 17%, #fff);
    color: color-mix(in srgb, var(--materials-v2-chip-accent) 24%, #112035);
    font-size: 0.65rem;
    font-weight: 550;
}

.materials-v2-link-target {
    display: inline-flex;
    min-height: 24px;
    margin-top: 0.25rem;
    padding: 0.1rem 0.4rem;
    align-items: center;
    gap: 0.25rem;
    border: 1px solid color-mix(in srgb, var(--materials-v2-area-ink) 35%, transparent);
    border-radius: 0.4rem;
    background: rgba(255, 255, 255, 0.74);
    color: var(--materials-v2-area-ink);
    font-size: 0.68rem;
    font-weight: 550;
    line-height: 1.2;
    text-decoration: none;
}

.materials-v2-link-target:hover {
    background: #fff;
    text-decoration: underline;
}

.materials-v2-card--appointment {
    --materials-v2-area-ink: #482612;
    border: 1px solid color-mix(in srgb, var(--materials-v2-area-color) 45%, #fff);
    border-radius: 1rem;
    background: color-mix(in srgb, var(--materials-v2-area-color) 22%, #fff);
    box-shadow: none;
}

.materials-v2-card--appointment:hover {
    transform: none;
    border-color: var(--materials-v2-area-color);
    box-shadow: none;
}

.materials-v2-appointment {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr);
    align-items: start;
    gap: 0.65rem 0.7rem;
    padding: 0.85rem;
}

.materials-v2-appointment--compact {
    row-gap: 0.45rem;
    padding-block: 0.6rem;
}

.materials-v2-appointment-date {
    display: grid;
    min-width: 4.65rem;
    justify-items: center;
    gap: 0.1rem;
    padding: 0.55rem 0.3rem;
    border-radius: 0.8rem;
    background: var(--materials-v2-area-color);
    color: var(--materials-v2-area-ink);
    font-size: 0.63rem;
    line-height: 1.25;
    text-transform: uppercase;
}

.materials-v2-appointment-date strong {
    font-size: 1.45rem;
    line-height: 1.1;
}

.materials-v2-appointment-main {
    display: grid;
    gap: 0.3rem;
}

.materials-v2-appointment-heading {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.25rem;
}

.materials-v2-appointment-time {
    margin: 0;
    color: #664533;
}

.materials-v2-appointment-heading :deep(.v-btn) {
    flex-shrink: 0;
    margin: -0.2rem -0.25rem 0 0;
}

.materials-v2-appointment .materials-v2-card-title {
    grid-area: auto;
    font-size: 1.02rem;
    font-weight: 700;
    white-space: normal;
    overflow-wrap: anywhere;
}

.materials-v2-appointment-description {
    margin: 0;
    color: #664533;
    font-size: 0.8rem;
    line-height: 1.45;
    white-space: pre-line;
    overflow-wrap: anywhere;
}

.materials-v2-appointment-detail {
    display: flex;
    align-items: center;
    gap: 0.35rem;
    font-size: 0.8rem;
    overflow-wrap: anywhere;
}

.materials-v2-appointment-detail :deep(.v-icon) {
    flex-shrink: 0;
}

.materials-v2-appointment-main .materials-v2-link-target {
    justify-self: start;
}

.materials-v2-appointment-footer {
    display: flex;
    grid-column: 1 / -1;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.35rem 0.65rem;
    padding-top: 0.55rem;
    border-top: 1px solid color-mix(in srgb, var(--materials-v2-area-color) 55%, #fff);
    color: #664533;
    font-size: 0.75rem;
}

.materials-v2-appointment-footer:empty {
    display: none;
}

.materials-v2-appointment-status {
    margin-inline-start: auto;
}

.materials-v2-appointment-completion {
    margin-inline-start: auto;
    border-radius: 0.45rem;
    color: #693b24;
    font-weight: 600;
    letter-spacing: 0;
    text-transform: none;
}

.materials-v2-card-title {
    grid-column: 2 / -1;
    grid-row: 2;
    overflow: hidden;
    margin: 0;
    font-size: 0.88rem;
    font-weight: 550;
    line-height: 1.3;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.materials-v2-card-title-button {
    display: block;
    width: 100%;
    overflow: hidden;
    font: inherit;
    text-align: start;
    text-overflow: ellipsis;
    white-space: inherit;
}

.materials-v2-card-title-button:focus-visible {
    border-radius: 0.2rem;
    outline: 2px solid rgb(var(--v-theme-primary));
    outline-offset: -2px;
}

.materials-v2-card--note .materials-v2-card-title,
.materials-v2-card--note .materials-v2-note-preview {
    font-family: 'Courier Prime', 'Courier New', Courier, monospace;
    letter-spacing: 0;
}

.materials-v2-card--note .materials-v2-note-preview {
    overflow-wrap: anywhere;
}

.materials-v2-description {
    margin: 1rem 0;
    color: var(--materials-v2-area-ink, var(--materials-v2-muted));
    font-size: 0.92rem;
    line-height: 1.55;
    white-space: pre-line;
    overflow-wrap: anywhere;
}

.materials-v2-card .materials-v2-description,
.materials-v2-note-preview {
    display: -webkit-box;
    overflow: hidden;
    -webkit-box-orient: vertical;
    -webkit-line-clamp: 2;
}

.materials-v2-card .materials-v2-description {
    margin: 0.3rem 0 0;
    font-size: 0.78rem;
    line-height: 1.45;
}

.materials-v2-card .materials-v2-note-preview {
    font-size: 0.73rem;
}

.materials-v2-card .materials-v2-description:not(.materials-v2-note-preview) {
    -webkit-line-clamp: 1;
}

.materials-v2-note-sheet {
    position: relative;
    margin-top: 0.35rem;
    padding: 0.4rem 0.6rem 0.4rem 1.25rem;
    overflow: hidden;
    border: 1px solid rgba(206, 155, 30, 0.19);
    border-radius: 12px;
    background:
        linear-gradient(90deg, transparent 0 13px, rgba(221, 92, 92, 0.2) 13px 14px, transparent 14px),
        repeating-linear-gradient(
            180deg,
            rgba(255, 255, 255, 0.76) 0,
            rgba(255, 255, 255, 0.76) 25px,
            rgba(73, 126, 166, 0.12) 25px,
            rgba(73, 126, 166, 0.12) 26px
        );
}

.materials-v2-note-sheet::after {
    position: absolute;
    top: 0;
    right: 1rem;
    width: 24px;
    height: 7px;
    border-radius: 0 0 4px 4px;
    background: rgba(206, 155, 30, 0.48);
    content: '';
}

.materials-v2-note-sheet .materials-v2-note-preview {
    margin: 0;
    color: var(--materials-v2-ink);
    line-height: 1.6;
    white-space: pre-line;
    overflow-wrap: anywhere;
}

.materials-v2-automatic-tag-review {
    padding: 0.55rem 0.7rem;
    border-radius: 10px;
    background: rgba(23, 45, 59, 0.035);
}

.materials-v2-automatic-tag-heading {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.5rem;
    min-height: 24px;
    color: var(--materials-v2-muted);
    font-size: 0.72rem;
    font-weight: 700;
}

.materials-v2-automatic-tag-summary {
    display: flex;
    flex-wrap: wrap;
    gap: 0.3rem;
    min-width: 0;
}

.materials-v2-automatic-tag-label {
    white-space: nowrap;
}

.materials-v2-automatic-tag-names {
    font-weight: 400;
}

.materials-v2-automatic-tag-editor {
    margin-top: 0.35rem;
    padding-top: 0.35rem;
    border-top: 1px solid rgba(23, 45, 59, 0.06);
}

.materials-v2-automatic-tag-editor-heading {
    display: flex;
    align-items: center;
    justify-content: space-between;
    color: var(--materials-v2-muted);
    font-size: 0.65rem;
    font-weight: 650;
}

.materials-v2-automatic-tag-list {
    display: flex;
    flex-wrap: wrap;
    gap: 0.35rem;
    margin-top: 0.3rem;
}

.materials-v2-automatic-tag-row {
    display: inline-flex;
    align-items: center;
    gap: 0.15rem;
    min-height: 28px;
    padding: 0.1rem 0.15rem 0.1rem 0.25rem;
    border: 1px solid rgba(23, 45, 59, 0.07);
    border-radius: 999px;
    background: rgba(var(--v-theme-surface), 0.65);
}

.materials-v2-automatic-tag-meta {
    color: var(--materials-v2-muted);
    font-size: 0.65rem;
    white-space: nowrap;
}

.materials-v2-automatic-tag-empty {
    margin: 0.2rem 0 0;
    color: var(--materials-v2-muted);
    font-size: 0.7rem;
}

.materials-v2-tag-status-list {
    margin-top: 0.4rem;
    padding-top: 0.25rem;
    border-top: 1px solid rgba(23, 45, 59, 0.06);
}

.materials-v2-tag-status-row {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 0.3rem;
    min-height: 24px;
    color: var(--materials-v2-muted);
    font-size: 0.7rem;
}

.materials-v2-tag-status-name {
    overflow: hidden;
    max-width: 240px;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.materials-v2-screenshot-paste-zone {
    display: flex;
    min-height: 180px;
    padding: 1rem;
    align-items: center;
    justify-content: center;
    flex-direction: column;
    gap: 0.45rem;
    overflow: hidden;
    border: 2px dashed rgba(var(--v-theme-primary), 0.45);
    border-radius: 16px;
    background: rgba(var(--v-theme-primary), 0.045);
    color: rgb(var(--v-theme-on-surface));
    cursor: pointer;
    text-align: center;
}

.materials-v2-screenshot-paste-zone:focus-visible {
    border-color: rgb(var(--v-theme-primary));
    box-shadow: 0 0 0 4px rgba(var(--v-theme-primary), 0.14);
    outline: none;
}

.materials-v2-screenshot-paste-zone span {
    color: var(--materials-v2-muted);
    font-size: 0.8rem;
}

.materials-v2-screenshot-preview {
    display: block;
    max-width: 100%;
    max-height: 320px;
    border-radius: 10px;
    object-fit: contain;
}

.materials-v2-link-input {
    display: grid;
    gap: 0.75rem;
    padding: 0.8rem;
    border: 1px solid rgba(var(--v-theme-on-surface), 0.12);
    border-radius: 0.8rem;
    background: rgba(var(--v-theme-primary), 0.035);
}

.materials-v2-link-paste-zone {
    display: flex;
    min-height: 92px;
    padding: 1rem;
    align-items: center;
    justify-content: center;
    flex-direction: column;
    gap: 0.45rem;
    overflow: hidden;
    border: 2px dashed rgba(0, 137, 123, 0.42);
    border-radius: 16px;
    background: rgba(0, 137, 123, 0.045);
    color: rgb(var(--v-theme-on-surface));
    cursor: pointer;
    text-align: center;
}

.materials-v2-link-paste-zone:focus-visible {
    border-color: rgb(var(--v-theme-primary));
    box-shadow: 0 0 0 4px rgba(var(--v-theme-primary), 0.14);
    outline: none;
}

.materials-v2-link-paste-zone strong {
    overflow: hidden;
    max-width: 100%;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.materials-v2-link-paste-zone span {
    color: var(--materials-v2-muted);
    font-size: 0.8rem;
}

.materials-v2-link-preview {
    display: inline-flex;
    margin-top: 0.25rem;
    align-items: center;
    gap: 0.25rem;
    color: rgb(var(--v-theme-primary));
    font-size: 0.8rem;
    font-weight: 700;
    text-decoration: none;
}

.materials-v2-link-preview:hover {
    text-decoration: underline;
}

.materials-v2-link-fields {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: start;
    gap: 0.6rem;
}

.materials-v2-link-fields--video {
    grid-template-columns: minmax(0, 1fr) minmax(8.5rem, 0.48fr) auto;
}

.materials-v2-link-test {
    display: inline-flex;
    min-height: 44px;
    padding: 0.35rem 0.7rem;
    align-items: center;
    justify-content: center;
    gap: 0.4rem;
    border: 1px solid rgba(var(--v-theme-primary), 0.25);
    border-radius: 0.6rem;
    color: rgb(var(--v-theme-primary));
    font-size: 0.8rem;
    font-weight: 650;
    line-height: 1.3;
    text-decoration: none;
}

.materials-v2-link-test:hover {
    background: rgba(var(--v-theme-primary), 0.07);
    text-decoration: underline;
}

.materials-v2-link-test:focus-visible {
    outline: 2px solid currentColor;
    outline-offset: 2px;
}

.materials-v2-edit-attachments {
    margin-top: 0.75rem;
    padding-top: 0.75rem;
    border-top: 1px solid rgba(23, 45, 59, 0.08);
}

.materials-v2-edit-attachments-heading {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.5rem;
}

.materials-v2-edit-attachment-list {
    display: flex;
    flex-direction: column;
    gap: 0.35rem;
    margin-top: 0.4rem;
}

.materials-v2-edit-attachments-empty {
    margin: 0.25rem 0 0;
    color: var(--materials-v2-muted);
    font-size: 0.72rem;
}

.materials-v2-file-summary {
    display: flex;
    align-items: center;
    gap: 0.25rem;
    margin: 0.25rem 0 0;
    color: var(--materials-v2-area-ink);
    font-size: 0.7rem;
    line-height: 1.2;
}

.materials-v2-attachment-heading {
    color: var(--materials-v2-area-ink);
}

.materials-v2-attachment-heading {
    display: flex;
    align-items: center;
    gap: 0.35rem;
    color: var(--materials-v2-area-ink, var(--materials-v2-muted));
    font-size: 0.78rem;
    font-weight: 700;
}

.materials-v2-attachment-row {
    display: flex;
    align-items: center;
    gap: 0.5rem;
    min-width: 0;
    padding: 0.5rem 0.6rem;
    border: 1px solid rgba(23, 45, 59, 0.055);
    border-radius: 12px;
    background: rgba(246, 248, 248, 0.9);
}

.materials-v2-attachment-name {
    min-width: 0;
    flex: 1;
    overflow: hidden;
    color: var(--materials-v2-ink);
    font-size: 0.82rem;
    font-weight: 650;
    text-align: left;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.materials-v2-attachment-name:hover {
    color: var(--materials-v2-accent);
    text-decoration: underline;
}

.materials-v2-file-size {
    color: var(--materials-v2-area-ink, var(--materials-v2-muted));
    font-size: 0.7rem;
    white-space: nowrap;
}

.materials-v2-empty {
    display: flex;
    min-height: 330px;
    align-items: center;
    justify-content: center;
    flex-direction: column;
    padding: 3rem;
    border: 1px dashed rgba(23, 45, 59, 0.2);
    background: rgba(255, 255, 255, 0.7);
    text-align: center;
}

.materials-v2-empty h2 {
    margin: 1rem 0 0.4rem;
    font-size: 1.35rem;
}

.materials-v2-empty p {
    max-width: 520px;
    margin: 0 0 1.25rem;
    color: var(--materials-v2-muted);
}

.materials-v2-dialog-title {
    display: flex;
    align-items: center;
    padding: 1.4rem 1.5rem 1rem;
    font-weight: 760;
}

.materials-v2-material-dialog {
    --materials-v2-dialog-inset: clamp(0.9rem, 4vw, 1.65rem);
    --materials-v2-dialog-line: rgba(var(--v-theme-on-surface), 0.11);
}

.materials-v2-material-dialog--stored .materials-v2-material-header,
.materials-v2-material-dialog--stored .materials-v2-material-body,
.materials-v2-material-dialog--stored .materials-v2-material-view {
    background: color-mix(in srgb, var(--materials-v2-area-color) 13%, rgb(var(--v-theme-surface)));
}

.materials-v2-material-dialog--stored .materials-v2-material-header {
    box-shadow: inset 0 4px var(--materials-v2-area-color);
}

.materials-v2-material-header {
    display: flex;
    align-items: center;
    gap: 0.8rem;
    padding: 1rem var(--materials-v2-dialog-inset);
    border-bottom: 1px solid var(--materials-v2-dialog-line);
    white-space: normal;
}

.materials-v2-material-header-icon {
    display: grid;
    width: 2.65rem;
    height: 2.65rem;
    flex-shrink: 0;
    place-items: center;
    border-radius: 0.75rem;
    background: rgba(var(--v-theme-primary), 0.10);
    color: rgb(var(--v-theme-primary));
}

.materials-v2-material-header-copy {
    flex: 1;
    min-width: 0;
}

.materials-v2-material-header h2 {
    font-size: 1.24rem;
    font-weight: 740;
    line-height: 1.25;
    overflow-wrap: anywhere;
}

.materials-v2-material-header .materials-v2-material-target {
    display: flex;
    flex-wrap: wrap;
    gap: 0 0.35rem;
    margin: 0.2rem 0 0;
    padding: 0;
    background: transparent;
    font-size: 0.77rem;
    line-height: 1.4;
}

.materials-v2-material-target dt,
.materials-v2-material-target dd {
    font-size: inherit;
}

.materials-v2-material-target dt {
    opacity: 0.72;
}

.materials-v2-material-dialog > .materials-v2-material-body {
    display: grid;
    align-content: start;
    gap: 0.9rem;
    min-height: 0;
    overflow-y: auto;
    padding: 1rem var(--materials-v2-dialog-inset);
}

.materials-v2-material-main,
.materials-v2-material-meta {
    display: contents;
}

.materials-v2-material-dialog:not(.materials-v2-material-dialog--stored) > .materials-v2-material-body--link {
    background: rgba(var(--v-theme-primary), 0.045);
}

.materials-v2-material-body--link .materials-v2-material-main,
.materials-v2-material-body--link .materials-v2-material-meta {
    display: grid;
    align-content: start;
    gap: 0.85rem;
    min-width: 0;
}

.materials-v2-material-body--link .materials-v2-material-main,
.materials-v2-material-body--link .materials-v2-material-assignment {
    padding: 1rem;
    border: 1px solid var(--materials-v2-dialog-line);
    border-radius: 0.8rem;
    background: rgb(var(--v-theme-surface));
}

.materials-v2-material-panel-title {
    font-size: 0.9rem;
    font-weight: 700;
}

.materials-v2-material-body--link .materials-v2-material-assignment-fields {
    grid-template-columns: minmax(0, 1fr);
}

@media (min-width: 760px) {
    .materials-v2-material-dialog > .materials-v2-material-body--link {
        grid-template-columns: minmax(0, 1.15fr) minmax(0, 1fr);
        align-items: start;
    }

    .materials-v2-material-body--link .materials-v2-link-fields {
        grid-template-columns: minmax(0, 1fr);
    }

    .materials-v2-material-body--link .materials-v2-link-test {
        justify-self: start;
    }
}

.materials-v2-reminder-fields,
.materials-v2-material-assignment-fields {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    align-items: start;
    gap: 0.75rem;
}

.materials-v2-reminder-fields {
    grid-template-columns: repeat(3, minmax(0, 1fr));
}

.materials-v2-reminder-kind {
    min-width: 0;
    border: 0;
}

.materials-v2-reminder-kind legend {
    margin-bottom: 0.4rem;
    font-weight: 650;
}

.materials-v2-reminder-options {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 9.5rem), 1fr));
    gap: 0.55rem;
}

.materials-v2-reminder-option {
    --reminder-option-accent: rgb(var(--v-theme-primary));
    position: relative;
    cursor: pointer;
}

.materials-v2-reminder-option input {
    position: absolute;
    z-index: 1;
    inset: 0;
    width: 100%;
    height: 100%;
    margin: 0;
    appearance: none;
    opacity: 0;
    cursor: inherit;
}

.materials-v2-reminder-option-surface {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    min-height: 3.5rem;
    align-items: center;
    gap: 0.6rem;
    padding: 0.4rem 0.65rem;
    border: 1px solid rgba(var(--v-theme-on-surface), 0.28);
    border-radius: 0.5rem;
    background: rgb(var(--v-theme-surface));
    line-height: 1.25;
}

.materials-v2-reminder-option-surface small {
    display: block;
    margin-top: 0.15rem;
    font-size: 0.75rem;
}

.materials-v2-reminder-option-icon {
    display: grid;
    width: 2rem;
    height: 2rem;
    place-items: center;
    border-radius: 0.35rem;
    background: color-mix(in srgb, var(--reminder-option-accent) 24%, rgb(var(--v-theme-surface)));
}

.materials-v2-reminder-option-check {
    visibility: hidden;
}

.materials-v2-reminder-option:hover input:enabled + .materials-v2-reminder-option-surface,
.materials-v2-reminder-option input:checked + .materials-v2-reminder-option-surface {
    border-color: color-mix(in srgb, var(--reminder-option-accent) 66%, rgb(var(--v-theme-on-surface)));
    background: color-mix(in srgb, var(--reminder-option-accent) 9%, rgb(var(--v-theme-surface)));
}

.materials-v2-reminder-option input:checked + .materials-v2-reminder-option-surface .materials-v2-reminder-option-check {
    visibility: visible;
}

.materials-v2-reminder-option input:focus-visible + .materials-v2-reminder-option-surface {
    outline: 2px solid rgb(var(--v-theme-primary));
    outline-offset: 2px;
}

.materials-v2-reminder-kind:disabled .materials-v2-reminder-option {
    opacity: 0.6;
    cursor: default;
}

.materials-v2-todo-edit-options {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-end;
    gap: 0.5rem 1rem;
}

.materials-v2-todo-edit-label {
    margin-bottom: 0.3rem;
    font-weight: 650;
}

.materials-v2-todo-edit-completion {
    display: inline-flex;
    min-height: 44px;
    align-items: center;
    gap: 0.45rem;
    cursor: pointer;
}

.materials-v2-todo-edit-completion input {
    width: 1.15rem;
    height: 1.15rem;
    accent-color: rgb(var(--v-theme-primary));
}

.materials-v2-material-assignment {
    padding-top: 0.8rem;
    border-top: 1px solid var(--materials-v2-dialog-line);
}

.materials-v2-material-assignment h3 {
    margin: 0 0 0.65rem;
    font-size: 0.9rem;
    font-weight: 700;
}

.materials-v2-material-assignment-fields .materials-v2-keywords-field {
    grid-column: 1 / -1;
}

.materials-v2-material-cluster {
    grid-column: 1 / -1;
}

.materials-v2-material-assignment-fields--reminder {
    grid-template-columns: repeat(3, minmax(0, 1fr));
}

.materials-v2-material-assignment-fields--reminder .materials-v2-material-cluster {
    grid-column: auto;
    padding-top: 0;
    border-top: 0;
}

.materials-v2-material-footer {
    flex-wrap: wrap;
    justify-content: space-between;
    gap: 0.35rem 0.65rem;
    padding: 0.75rem var(--materials-v2-dialog-inset);
    border-top: 1px solid var(--materials-v2-dialog-line);
    background: rgb(var(--v-theme-surface));
}

.materials-v2-material-footer-primary {
    display: flex;
    flex-wrap: wrap;
    justify-content: flex-end;
    gap: 0.35rem;
    margin-inline-start: auto;
}

.materials-v2-material-action {
    min-height: 44px;
    text-transform: none;
    letter-spacing: normal;
    font-weight: 650;
}

@media (max-width: 600px) {
    .materials-v2-link-fields,
    .materials-v2-link-fields--video,
    .materials-v2-reminder-fields,
    .materials-v2-material-assignment-fields {
        grid-template-columns: minmax(0, 1fr);
    }

    .materials-v2-link-test {
        justify-self: start;
    }
}

.materials-v2-target-school {
    margin: 0 0 1rem;
    padding: 0.6rem 0.8rem;
    border-radius: 10px;
    background: rgba(var(--v-theme-on-surface), 0.06);
    color: rgb(var(--v-theme-on-surface));
    overflow-wrap: anywhere;
}

.materials-v2-target-school dt {
    font-size: 0.75rem;
    font-weight: 700;
}

.materials-v2-target-school dd {
    margin: 0;
    font-size: 0.9rem;
    font-weight: 600;
}

.materials-v2-preview-card {
    height: min(88vh, 900px);
}

.materials-v2-preview-title {
    flex: 0 0 auto;
    gap: 0.25rem;
}

.materials-v2-preview-name {
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.materials-v2-preview-body {
    display: flex;
    min-height: 0;
    padding: 0 !important;
    background: #eef2f4;
}

.materials-v2-preview-frame {
    width: 100%;
    height: 100%;
    min-height: 65vh;
    border: 0;
    background: #fff;
}

.min-width-0 {
    min-width: 0;
}

@media (max-width: 700px) {
    .materials-v2-system-tabs {
        padding: 0 6px;
    }

    .materials-v2-system-tabs :deep(.v-slide-group__prev),
    .materials-v2-system-tabs :deep(.v-slide-group__next) {
        min-width: 40px;
        flex-basis: 40px;
    }

    .materials-v2-system-tab,
    .materials-v2-clear-areas {
        padding: 0 0.75rem;
    }

    .materials-v2-all-areas-full {
        display: none;
    }

    .materials-v2-all-areas-short {
        display: inline;
    }

    .materials-v2-workspace {
        grid-template-columns: minmax(0, 1fr);
        grid-template-rows: auto 1fr;
    }

    .materials-v2-category-splitter {
        display: none;
    }

    .materials-v2-category-panel {
        padding: 0.8rem;
        border-right: 0;
        border-bottom: 1px solid rgba(23, 45, 59, 0.08);
    }

    .materials-v2-category-list {
        max-height: 190px;
    }

    .materials-v2-main {
        padding: 0.75rem 0.85rem 1.5rem;
    }

    .materials-v2-toolbar {
        align-items: flex-start;
        flex-direction: column;
        padding: 1rem 0;
    }

    .materials-v2-toolbar-actions {
        width: 100%;
        align-items: stretch;
        justify-content: flex-start;
        flex-direction: column;
    }

    .materials-v2-display-toggle {
        width: 100%;
    }

    .materials-v2-display-toggle :deep(.v-btn) {
        min-width: 0;
        flex: 1 1 0;
    }

    .materials-v2-file-size {
        display: none;
    }
}
</style>
