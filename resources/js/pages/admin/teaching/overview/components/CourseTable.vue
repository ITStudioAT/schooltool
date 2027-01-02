<template>
    <div
        v-if="selected_course && !entryCreationStudent"
        class="w-100 course-table-panel"
        :class="{ 'course-table-panel--v4': v4Layout }">
        <div v-if="tableView === 'entries' && courseTableDataLoading" role="status" class="py-2">
            Tabellendaten werden geladen …
        </div>
        <div v-else-if="tableView === 'entries' && courseTableDataErrorId === selected_course.id" role="alert" class="py-2">
            Tabellendaten konnten nicht geladen werden.
            <v-btn variant="text" color="primary" min-height="44" @click="loadCourseTableData(selected_course.id, true)">Erneut versuchen</v-btn>
        </div>

        <v-card
            :class="['course-table-period', v4Layout ? 'mb-2' : 'mt-3 mb-3']"
            :color="v4Layout ? undefined : 'primary'"
            data-testid="course-table-semester-selection"
            :variant="v4Layout ? 'outlined' : 'tonal'">
            <v-card-text :class="v4Layout ? 'd-flex align-center flex-wrap ga-2 px-2 py-1' : 'd-flex align-center flex-wrap ga-3 px-3 py-2'">
                <span class="text-caption font-weight-medium">Zeitraum:</span>
                <v-btn-toggle v-model="selectedSemester" mandatory
                    class="course-table-semester-options" role="group" aria-label="Zeitraum"
                    density="compact" variant="outlined">
                    <v-btn :value="1" :aria-pressed="selectedSemester === 1" size="small">1. Semester</v-btn>
                    <v-btn :value="2" :aria-pressed="selectedSemester === 2" size="small">2. Semester</v-btn>
                    <v-btn :value="3" :aria-pressed="selectedSemester === 3" size="small">Beide Semester</v-btn>
                </v-btn-toggle>
                <v-btn
                    v-if="outlinedCourseDate"
                    class="course-table-date-jump text-none"
                    color="primary"
                    data-testid="course-table-jump-to-date"
                    prepend-icon="mdi-calendar-arrow-right"
                    size="small"
                    variant="outlined"
                    @click="jumpToOutlinedCourseDate">
                    {{ outlinedCourseDateKey === todayDateKey ? 'Zum heutigen Termin' : 'Zum nächsten Termin' }}
                </v-btn>
                <v-btn
                    v-if="!v4Layout"
                    class="ml-auto"
                    color="error"
                    data-testid="course-table-overview-pdf-button"
                    density="comfortable"
                    prepend-icon="mdi-file-pdf-box"
                    size="small"
                    title="Kursübersicht als PDF öffnen"
                    variant="flat"
                    @click="openCourseOverviewPdf">
                    PDF
                </v-btn>
                <WebUntisOpenLessons
                    v-if="webUntisLocal && String(selected_course.user_id) === String(config?.user?.id)"
                    :key="selected_course.id"
                    :course-id="Number(selected_course.id)"
                    @course-status="refreshWebUntisCourseStatus" />
                <span
                    class="ml-auto course-table-date-count"
                    data-testid="course-table-date-count">{{ sortedCourseDates.length }} Termine</span>
            </v-card-text>
        </v-card>

        <div
            v-if="entryTransfer"
            class="course-table-transfer-bar d-flex align-center flex-wrap ga-3 pa-3 mb-3"
            data-testid="course-table-transfer-bar"
            role="region"
            aria-label="Eintrag übertragen">
            <div class="flex-grow-1">
                <strong aria-live="polite">{{ entryTransfer.userIds.length }} ausgewählt</strong>
                <div class="text-body-2">{{ cellEntryTypeLabel(entryTransfer.entry) }} · {{ entryTransfer.earlyWarning
                    ? formatDateShort(entryTransfer.entry.date, { year: 'numeric' }) : compactCourseDateTitle(entryTransfer.courseDate) }}</div>
                <div v-if="entryTransfer.earlyWarning" class="text-caption">Weitere Schüler:innen am Anfang ihrer Zeilen auswählen.</div>
                <div v-else class="text-caption">Zellen anderer Schüler:innen in diesem Termin auswählen. Erneuter Klick hebt die Auswahl auf.</div>
                <div v-if="entryTransferError" role="alert" class="text-error">{{ entryTransferError }}</div>
            </div>
            <v-btn
                color="primary"
                variant="flat"
                :disabled="!entryTransfer.userIds.length || entryTransferSaving"
                :loading="entryTransferSaving"
                data-testid="course-table-transfer-confirm"
                @click="confirmEntryTransfer">Übertragen</v-btn>
            <v-btn
                variant="outlined"
                :disabled="entryTransferSaving"
                data-testid="course-table-transfer-cancel"
                @click="cancelEntryTransfer">Abbrechen</v-btn>
        </div>

        <v-card variant="outlined" class="course-table-card">
            <v-card-text class="pa-0">
                <div
                    ref="courseTableScroll"
                    class="course-table-scroll"
                    @focusin="revealFocusedCourseDate"
                    @pointerdown.capture="startCourseTableDrag"
                    @pointermove="moveCourseTableDrag"
                    @pointerup="finishCourseTableDrag"
                    @pointercancel="finishCourseTableDrag"
                    @pointerleave="finishCourseTableDrag"
                    @lostpointercapture.self="finishCourseTableDrag"
                    @click.capture="suppressCourseTableDragClick">
                    <table
                        class="course-table"
                        data-testid="course-table"
                        @pointerover="hoverCourseTableColumn"
                        @pointermove="moveCourseTableRowHover"
                        @pointerleave="clearCourseTableHover">
                        <thead>
                            <tr class="course-table-title-row">
                                <th class="course-table-student-col">
                                    <div v-if="v4Layout" class="course-table-student-toggles" role="group" aria-label="Anzeige in der Schülerspalte">
                                        <button type="button" class="course-table-student-toggle" aria-label="Leistungsbalken"
                                            title="Leistungsbalken ein- oder ausblenden" :aria-pressed="studentColumnDisplay.progress"
                                            @click="toggleStudentColumnDisplay('progress')">
                                            <v-icon icon="mdi-chart-bar" size="16" aria-hidden="true" />
                                        </button>
                                        <button type="button" class="course-table-student-toggle" aria-label="E-Mail-Adressen"
                                            title="E-Mail-Adressen ein- oder ausblenden" :aria-pressed="studentColumnDisplay.email"
                                            @click="toggleStudentColumnDisplay('email')">
                                            <v-icon icon="mdi-email-outline" size="16" aria-hidden="true" />
                                        </button>
                                        <button type="button" class="course-table-student-toggle" aria-label="Geburtsdatum und Alter"
                                            title="Geburtsdatum und Alter ein- oder ausblenden"
                                            :aria-pressed="studentColumnDisplay.birthDetails"
                                            @click="toggleStudentColumnDisplay('birthDetails')">
                                            <v-icon icon="mdi-cake-variant-outline" size="16" aria-hidden="true" />
                                        </button>
                                        <button type="button" class="course-table-student-toggle" aria-label="Letzte Anmeldung"
                                            title="Letzte Anmeldung ein- oder ausblenden"
                                            :aria-pressed="studentColumnDisplay.lastLogin"
                                            @click="toggleStudentColumnDisplay('lastLogin')">
                                            <v-icon icon="mdi-login-variant" size="16" aria-hidden="true" />
                                        </button>
                                    </div>
                                    <div class="course-table-header-label">
                                        {{ sortedSelectedStudents.length }} Schüler:innen
                                    </div>
                                </th>
                                <th
                                    v-for="courseDate in sortedCourseDates"
                                    :key="`date-head-${courseDate.id || courseDate.date}`"
                                    :data-course-date-key="courseDateScrollKey(courseDate)"
                                    :tabindex="courseDate === outlinedCourseDate ? -1 : undefined"
                                    :aria-current="outlinedCourseDateKey && normalizeDateKey(courseDate.date) === outlinedCourseDateKey ? 'date' : undefined"
                                    :aria-description="pastCourseDateWarnings.get(courseDate)?.description"
                                    class="course-table-date-col"
                                    :class="[
                                        {
                                            'course-table-date-col--free': isFreeCourseDate(courseDate),
                                            'course-table-date-col--completed': courseDateHeaderStatus.get(courseDate)?.completionLabel,
                                            'course-table-date-col--warning': pastCourseDateWarnings.has(courseDate),
                                        },
                                        courseDateColumnMarkingClass(courseDate),
                                    ]">
                                    <div class="course-table-date-header">
                                        <template v-if="outlinedCourseDateKey && normalizeDateKey(courseDate.date) === outlinedCourseDateKey">
                                            <span v-if="outlinedCourseDateKey === todayDateKey" class="course-table-date-current-label">Heute</span>
                                            <span v-else class="course-table-date-next-label d-sr-only">Nächster Unterrichtstag</span>
                                        </template>
                                        <div class="course-table-date-heading">
                                            <button type="button" class="course-table-date-trigger"
                                                :data-testid="`course-date-cancellation-${courseDate.id}`"
                                                :aria-label="v4Layout ? `Termindetails und Entfall bearbeiten für ${compactCourseDateTitle(courseDate)}` : 'Unterrichtsentfall bearbeiten'"
                                                @click.stop="openCancellationDialog(courseDate)">
                                                <span class="course-table-date-title">{{ courseDateHeaderLabel(courseDate) }}</span>
                                                <span v-if="!v4Layout && courseDateHoursLabel(courseDate)" class="course-table-date-hours">
                                                    <template v-for="(hour, index) in cancellationHours(courseDate)" :key="hour">
                                                        <template v-if="index">, </template><span
                                                            :class="{ 'course-table-hour--cancelled': isHourCancelled(courseDate, hour) }"
                                                            :title="isHourCancelled(courseDate, hour) ? 'Entfällt' : undefined">{{ hour }}.</span>
                                                    </template>
                                                    {{ cancellationHours(courseDate).length === 1 ? 'Stunde' : '' }}
                                                </span>
                                                <span v-if="!v4Layout && courseDateTimeLabel(courseDate)" class="course-table-date-time">
                                                    {{ courseDateTimeLabel(courseDate) }}
                                                </span>
                                                <v-tooltip
                                                    v-if="v4Layout"
                                                    activator="parent"
                                                    content-class="course-table-date-tooltip"
                                                    location="bottom"
                                                    :max-width="360"
                                                    :open-delay="250"
                                                    open-on-focus
                                                    :text="courseDateDetailsTooltip(courseDate)" />
                                            </button>
                                            <WebUntisStatusIcon
                                                v-if="tableView === 'attendance' && !courseDateHeaderStatus.get(courseDate)?.label && showWebUntisDateStatus(courseDate)"
                                                :status="courseDate.webuntis_attendance_status"
                                                :checked-at="courseDate.webuntis_checked_at"
                                                kind="Anwesenheit" />
                                            <span v-if="courseDateHeaderStatus.get(courseDate)?.completionLabel" class="course-table-date-completion">
                                                <v-icon
                                                    v-bind="studentAttendanceIcon(true)"
                                                    class="course-table-date-completed"
                                                    role="img"
                                                    aria-hidden="false"
                                                    :aria-label="courseDateHeaderStatus.get(courseDate).completionLabel"
                                                    :title="courseDateHeaderStatus.get(courseDate).completionLabel" />
                                            </span>
                                        </div>
                                        <span v-if="v4Layout && courseDateHeaderWarningNote(courseDate)"
                                            class="course-table-date-warning-note"
                                            :title="pastCourseDateWarnings.get(courseDate)?.description">
                                            {{ courseDateHeaderWarningNote(courseDate) }}
                                        </span>
                                        <div v-if="courseDateHeaderStatus.get(courseDate)?.label" class="course-table-date-attendance-line">
                                            <span class="course-table-date-attendance-summary"
                                                :title="courseDateHeaderStatus.get(courseDate).accessibleLabel">
                                                <span aria-hidden="true">{{ courseDateHeaderStatus.get(courseDate).label }}</span>
                                                <span v-if="courseDateHeaderStatus.get(courseDate).accessibleLabel" class="d-sr-only">
                                                    {{ courseDateHeaderStatus.get(courseDate).accessibleLabel }}
                                                </span>
                                            </span>
                                            <WebUntisStatusIcon
                                                v-if="tableView === 'attendance' && showWebUntisDateStatus(courseDate)"
                                                :status="courseDate.webuntis_attendance_status"
                                                :checked-at="courseDate.webuntis_checked_at"
                                                kind="Anwesenheit" />
                                        </div>
                                        <div
                                            v-if="!v4Layout && tableView === 'attendance' && isAttendanceToggleable(courseDate)"
                                            class="course-table-date-attendance-actions">
                                            <v-btn
                                                class="course-table-date-attendance-action"
                                                color="success"
                                                density="compact"
                                                icon="mdi-check"
                                                size="x-small"
                                                :title="`${compactCourseDateTitle(courseDate)}: alle anwesend setzen`"
                                                variant="tonal"
                                                @click.stop="openBulkAttendanceDialog(courseDate, true)" />
                                            <v-btn
                                                class="course-table-date-attendance-action"
                                                color="error"
                                                density="compact"
                                                icon="mdi-close"
                                                size="x-small"
                                                :title="`${compactCourseDateTitle(courseDate)}: alle abwesend setzen`"
                                                variant="tonal"
                                                @click.stop="openBulkAttendanceDialog(courseDate, false)" />
                                            <v-btn
                                                class="course-table-date-attendance-action"
                                                density="compact"
                                                icon="mdi-eraser"
                                                size="x-small"
                                                :title="`${compactCourseDateTitle(courseDate)}: Anwesenheiten der Spalte zurücksetzen`"
                                                variant="tonal"
                                                @click.stop="openBulkAttendanceDialog(courseDate, null)" />
                                        </div>
                                        <v-menu
                                            v-if="v4Layout"
                                            :model-value="openCourseDateMenuKey === courseDateScrollKey(courseDate)"
                                            location="bottom start"
                                            :close-on-content-click="false"
                                            content-class="course-table-date-actions-menu"
                                            @update:model-value="setCourseDateMenuOpen(courseDate, $event)">
                                            <template #activator="{ props: activatorProps }">
                                                <button
                                                    v-bind="activatorProps"
                                                    type="button"
                                                    class="course-table-date-actions-trigger"
                                                    :data-testid="`course-date-actions-${courseDate.id || courseDateScrollKey(courseDate)}`"
                                                    :aria-label="`Terminaktionen für ${compactCourseDateTitle(courseDate)}`">
                                                    <span>Terminaktionen</span>
                                                    <v-icon icon="mdi-chevron-down" size="14" aria-hidden="true" />
                                                </button>
                                            </template>
                                            <div class="course-table-date-menu-content py-1" role="group"
                                                :aria-label="`Terminaktionen für ${compactCourseDateTitle(courseDate)}`">
                                                <div v-if="cancellationHours(courseDate).length || isFreeCourseDate(courseDate)"
                                                    class="course-table-menu-details px-3 pt-1 pb-2 text-caption">
                                                    <div v-for="hour in cancellationHours(courseDate)" :key="`menu-hour-${courseDateScrollKey(courseDate)}-${hour}`">
                                                        {{ cancellationHourLabel(hour) }}<template v-if="isHourCancelled(courseDate, hour)"> (entfällt)</template>
                                                    </div>
                                                    <div v-if="isFreeCourseDate(courseDate)">{{ freeCourseDateReason(courseDate) }}</div>
                                                </div>
                                                <template v-if="attendanceVisible">
                                                    <button
                                                        v-for="option in courseDateViews"
                                                        :key="`menu-view-${option.view}`"
                                                        type="button"
                                                        class="course-table-date-menu-item course-table-menu-view-item"
                                                        :class="`course-table-menu-view-${option.view}`"
                                                        :data-view="option.view"
                                                        :disabled="viewSwitchDisabled"
                                                        :aria-label="`${option.label} für ${compactCourseDateTitle(courseDate)}`"
                                                        :aria-pressed="tableView === option.view"
                                                        @click="switchCourseDateFromMenu(option.view, courseDate)">
                                                        <v-icon :icon="option.icon" size="15" aria-hidden="true" />
                                                        <span>{{ option.label }}</span>
                                                        <span v-if="tableView === option.view" class="d-sr-only">(ausgewählt)</span>
                                                    </button>
                                                </template>
                                                <button
                                                    type="button"
                                                    class="course-table-date-menu-item course-table-menu-cancellation"
                                                    @click="runCourseDateMenuAction(() => openCancellationDialog(courseDate))">
                                                    <v-icon icon="mdi-calendar-edit-outline" size="15" aria-hidden="true" />
                                                    <span>Entfall bearbeiten</span>
                                                </button>
                                                <template v-if="tableView === 'attendance'">
                                                    <template v-if="isAttendanceToggleable(courseDate)">
                                                        <button type="button" class="course-table-date-menu-item course-table-menu-bulk-present"
                                                            @click="runCourseDateMenuAction(() => openBulkAttendanceDialog(courseDate, true))">
                                                            <v-icon icon="mdi-check" size="15" aria-hidden="true" />
                                                            <span>Alle anwesend setzen</span>
                                                        </button>
                                                        <button type="button" class="course-table-date-menu-item course-table-menu-bulk-absent"
                                                            @click="runCourseDateMenuAction(() => openBulkAttendanceDialog(courseDate, false))">
                                                            <v-icon icon="mdi-close" size="15" aria-hidden="true" />
                                                            <span>Alle abwesend setzen</span>
                                                        </button>
                                                        <button type="button" class="course-table-date-menu-item course-table-menu-bulk-reset"
                                                            @click="runCourseDateMenuAction(() => openBulkAttendanceDialog(courseDate, null))">
                                                            <v-icon icon="mdi-eraser" size="15" aria-hidden="true" />
                                                            <span>Anwesenheiten zurücksetzen</span>
                                                        </button>
                                                    </template>
                                                </template>
                                            </div>
                                        </v-menu>
                                    </div>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="tableView === 'entries' && worksVisible" class="course-table-work-row">
                                <th scope="row" class="course-table-work-label"
                                    :class="{ 'course-table-work-label--warning': pastCourseDateWarning }"
                                    :aria-description="pastCourseDateWarning || undefined"
                                    :title="pastCourseDateWarning || undefined">
                                    <div class="course-table-work-label-content">
                                        <span>Arbeiten</span>
                                    </div>
                                </th>
                                <td
                                    v-for="courseDate in sortedCourseDates"
                                    :key="`date-work-${courseDate.id || courseDate.date}`"
                                    class="course-table-work-cell"
                                    :class="[
                                        {
                                            'course-table-work-cell--free': isFreeCourseDate(courseDate),
                                            'course-table-work-cell--selected': isWorkDialogCellSelected(courseDate),
                                        },
                                        courseDateColumnMarkingClass(courseDate),
                                    ]"
                                    :role="v4Layout ? undefined : 'button'"
                                    :tabindex="v4Layout ? undefined : 0"
                                    :aria-label="v4Layout ? undefined : `${compactCourseDateTitle(courseDate)}: Arbeiten öffnen`"
                                    @blur="clearHoveredCourseWorkTimelines"
                                    @click="openWorkDateCell(courseDate, $event)"
                                    @focus="activateCourseWorkTimelinesForDate(courseDate)"
                                    @keydown.enter.self.prevent="openWorkDialog(courseDate)"
                                    @keydown.space.self.prevent="openWorkDialog(courseDate)"
                                    @mouseenter="activateCourseWorkTimelinesForDate(courseDate)"
                                    @mouseleave="clearHoveredCourseWorkTimelines">
                                    <CourseDateCellAction
                                        v-if="v4Layout"
                                        :label="`Arbeiten am ${compactCourseDateTitle(courseDate)} öffnen`"
                                        :empty="!courseWorksForDate(courseDate).length && !courseWorkTimelinesForDate(courseDate).length"
                                        hide-more
                                        @focus="activateCourseWorkTimelinesForDate(courseDate)"
                                        @blur="clearHoveredCourseWorkTimelines" />
                                    <div
                                        class="course-table-work-list"
                                        :class="{
                                            'course-table-work-list--has-work': courseWorksForDate(courseDate).length > 0,
                                        }">
                                        <div
                                            v-if="courseWorkTimelinesForDate(courseDate).length"
                                            class="course-table-work-timelines"
                                            aria-hidden="true">
                                            <div
                                                v-for="timeline in courseWorkTimelinesForDate(courseDate)"
                                                :key="timeline.key"
                                                class="course-table-work-timeline"
                                                :style="{ gridRow: timeline.destinationIndex + 1 }"
                                                :class="{
                                                    'course-table-work-timeline--start': timeline.isStart,
                                                    'course-table-work-timeline--middle': timeline.isMiddle,
                                                    'course-table-work-timeline--arrow': timeline.isArrow,
                                                    'course-table-work-timeline--visible': isCourseWorkTimelineVisible(timeline),
                                                }">
                                                <span class="course-table-work-timeline-line" />
                                                <span
                                                    v-if="timeline.isStart"
                                                    class="course-table-work-timeline-card"
                                                    :class="{
                                                        'course-table-work-timeline-card--group': timeline.work.is_group_work,
                                                    }" />
                                                <span v-if="timeline.isArrow" class="course-table-work-timeline-arrow" />
                                            </div>
                                        </div>
                                        <v-icon
                                            v-if="!v4Layout"
                                            class="course-table-work-empty-icon"
                                            color="primary"
                                            role="button"
                                            size="18"
                                            tabindex="0"
                                            :aria-label="`${compactCourseDateTitle(courseDate)}: neue Arbeit anlegen`"
                                            @click.stop="openNewWorkDialog(courseDate)"
                                            @keydown.enter.stop.prevent="openNewWorkDialog(courseDate)"
                                            @keydown.space.stop.prevent="openNewWorkDialog(courseDate)">
                                            mdi-plus-circle-outline
                                        </v-icon>
                                        <div
                                            v-for="work in workSummariesForDate(courseDate)"
                                            :key="work.key"
                                            class="course-table-work-summary"
                                            :class="{
                                                'course-table-work-summary--initial': workIsInitial(work.work),
                                                'course-table-work-summary--group': work.isGroupWork,
                                            }"
                                            :role="v4Layout ? undefined : 'button'"
                                            :tabindex="v4Layout ? undefined : 0"
                                            :aria-label="v4Layout ? undefined : `${work.work.title || work.label}: Arbeit öffnen`"
                                            @click="openWorkCard(courseDate, work.work, $event)"
                                            @keydown.enter.stop.prevent="openExistingWorkDialog(courseDate, work.work)"
                                            @keydown.space.stop.prevent="openExistingWorkDialog(courseDate, work.work)">
                                            <span v-if="v4Layout" class="course-table-work-title-width" aria-hidden="true">
                                                {{ work.work.title || work.label }}
                                            </span>
                                            <template v-if="workIsInitial(work.work)">
                                                <div class="course-table-work-summary-meta">
                                                    <v-icon :icon="work.modeIcon" color="#1e3a8a" size="15"
                                                        :title="work.modeLabel" :aria-label="work.modeLabel"
                                                        role="img" :aria-hidden="false" />
                                                    <span class="work-initial-type text-primary">{{ work.work.type || 'Arbeit' }}</span>
                                                    <WorkSimulationBadge :work="work.work" compact />
                                                    <span class="course-table-work-summary-count ml-auto work-initial-type" :class="work.countColor" :aria-label="`${work.participantCount} Schüler:innen`">
                                                        <v-icon icon="mdi-account-multiple" size="15" aria-hidden="true" />
                                                        {{ work.participantCount }}
                                                    </span>
                                                </div>
                                                <span class="course-table-work-summary-title text-primary">{{ work.work.title || work.label }}</span>
                                            </template>
                                            <template v-else>
                                            <div class="course-table-work-summary-meta">
                                                <WorkSimulationBadge :work="work.work" compact />
                                                <v-icon :icon="work.modeIcon"
                                                    :color="work.completed ? 'success' : work.work.status?.completion_override === false ? 'error' : scheduledWorkIconColor(courseDate.date)"
                                                    :title="work.onlineTest ? work.modeLabel : workCompletionLabel(work.work, work.completed)"
                                                    :aria-label="work.onlineTest ? work.modeLabel : undefined"
                                                    :role="work.onlineTest ? 'img' : undefined" :aria-hidden="work.onlineTest ? 'false' : undefined"
                                                    size="13" />
                                                <span>{{ work.work.type || 'Arbeit' }}</span>
                                                <span
                                                    class="course-table-work-summary-count"
                                                    :class="work.countColor" :title="work.countLabel" :aria-label="work.countLabel">
                                                    <v-icon size="12">mdi-account-multiple</v-icon>
                                                    <span>{{ work.countText }}</span>
                                                </span>
                                            </div>
                                            <span class="course-table-work-summary-title">
                                                {{ work.work.title || work.label }}
                                            </span>
                                            </template>
                                            <span v-if="work.assessed && !work.assessmentStatus" class="course-table-work-summary-assessed text-success" aria-label="Status: Bewertet">Bewertet</span>
                                            <span v-if="work.assessmentStatus" class="course-table-work-summary-next-action text-info"
                                                :aria-label="work.assessmentLabel">
                                                <span>{{ work.assessmentStatus }}</span>
                                            </span>
                                            <span v-else-if="work.nextAction" class="course-table-work-summary-next-action"
                                                :class="work.nextActionPositive ? 'text-success' : 'text-orange-darken-2'"
                                                :aria-label="`${work.nextActionIsStatus ? 'Status' : 'Nächste Aktion'}: ${work.nextAction}`">
                                                <v-icon v-if="!work.nextActionIsStatus" icon="mdi-arrow-right-circle-outline" size="13" aria-hidden="true" />
                                                <span>{{ work.nextAction }}</span>
                                            </span>
                                            <v-tooltip
                                                activator="parent"
                                                content-class="course-table-work-tooltip"
                                                location="top"
                                                :text="workSummaryTooltip(work, courseDate)"
                                                :max-width="360"
                                                :open-delay="250"
                                                open-on-focus />
                                        </div>
                                    </div>
                                    <v-tooltip
                                        v-if="!v4Layout && !courseWorksForDate(courseDate).length"
                                        activator="parent"
                                        content-class="course-table-work-tooltip"
                                        location="top"
                                        :max-width="420"
                                        :open-delay="250">
                                        <div class="font-weight-bold mb-2">
                                            {{ compactCourseDateTitle(courseDate) }}
                                        </div>
                                        <div class="text-body-2">
                                            Keine Arbeit eingetragen. Klicken, um eine Arbeit anzulegen.
                                        </div>
                                    </v-tooltip>
                                </td>
                            </tr>
                            <CourseGamesRow
                                v-if="tableView === 'entries' && config?.user?.teaching_show_games !== false"
                                :key="selected_course.id" :course="selected_course" :dates="sortedCourseDates" :v4-layout="v4Layout"
                                :date-cell-classes="courseDate => [
                                    courseDateColumnMarkingClass(courseDate),
                                    { 'course-games-cell--free': isFreeCourseDate(courseDate) },
                                ]"
                                @games-updated="applyUpdatedCourseDate($event, true)" />
                            <tr
                                v-if="tableView === 'entries' && curriculaEnabled"
                                class="course-table-curriculum-row">
                                <th scope="row" class="course-table-curriculum-label">
                                    <div class="course-table-curriculum-label-content">
                                        <v-icon color="deep-purple" size="18">mdi-book-education-outline</v-icon>
                                        <span>
                                            <span>Curriculum</span>
                                            <template v-if="hasAssignedCurriculum">
                                                <br>
                                                <span>{{ assignedCurriculumTitle }}</span>
                                            </template>
                                        </span>
                                    </div>
                                </th>
                                <td
                                    v-for="{ courseDate, contents, firstTitleWords } in curriculumCells"
                                    :key="`date-curriculum-${courseDate.id || courseDate.date}`"
                                    class="course-table-curriculum-cell"
                                    :class="[
                                        { 'course-table-curriculum-cell--free': isFreeCourseDate(courseDate) },
                                        courseDateColumnMarkingClass(courseDate),
                                    ]">
                                    <button
                                        type="button"
                                        class="course-table-curriculum-cell-button"
                                        aria-haspopup="dialog"
                                        :aria-label="`${compactCourseDateTitle(courseDate)}: Curriculum-Details öffnen`"
                                        @click="openCurriculumDialog(courseDate, $event.currentTarget)">
                                        <span v-if="contents.length" class="course-table-curriculum-content">
                                            <template v-for="(word, index) in firstTitleWords" :key="index">
                                                <span class="course-table-curriculum-content-word">
                                                    {{ word }}<span v-if="contents.length > 1 && index === firstTitleWords.length - 1"
                                                        class="course-table-curriculum-content-more" aria-hidden="true">…</span>
                                                </span>{{ index < firstTitleWords.length - 1 ? ' ' : '' }}
                                            </template>
                                        </span>
                                        <span v-else class="course-table-curriculum-empty" aria-label="Kein Curriculum-Inhalt">
                                            &mdash;
                                        </span>
                                        <v-tooltip
                                            v-if="contents.length"
                                            activator="parent"
                                            content-class="course-table-student-tooltip"
                                            location="top"
                                            :max-width="420"
                                            :open-delay="250">
                                            <div class="course-table-student-tooltip-name">
                                                {{ compactCourseDateTitle(courseDate) }}
                                            </div>
                                            <div class="course-table-curriculum-tooltip-title">Curriculum</div>
                                            <div
                                                v-for="content in contents"
                                                :key="`tooltip-${content}`"
                                                class="course-table-curriculum-tooltip-item">
                                                {{ content }}
                                            </div>
                                        </v-tooltip>
                                    </button>
                                </td>
                            </tr>
                            <tr v-if="tableView === 'entries'" class="course-table-content-row">
                                <th scope="row" class="course-table-content-label">
                                    <div class="course-table-content-label-content">
                                        <v-icon color="primary" size="18">mdi-text-box-outline</v-icon>
                                        <span>Stoff</span>
                                    </div>
                                </th>
                                <td
                                    v-for="courseDate in sortedCourseDates"
                                    :key="`date-content-${courseDate.id || courseDate.date}`"
                                    class="course-table-content-cell"
                                    :class="[
                                        {
                                            'course-table-content-cell--free': isFreeCourseDate(courseDate),
                                            'course-table-content-cell--selected': isContentDialogCellSelected(courseDate),
                                        },
                                        courseDateColumnMarkingClass(courseDate),
                                    ]"
                                    role="button"
                                    tabindex="0"
                                    :aria-label="`${compactCourseDateTitle(courseDate)}: Inhalt öffnen`"
                                    @click="openContentDialog(courseDate)"
                                    @keydown.enter.prevent="openContentDialog(courseDate)"
                                    @keydown.space.prevent="openContentDialog(courseDate)">
                                    <div class="course-table-content-cell-layout">
                                        <div
                                            v-if="courseDateContentPreview(courseDate)"
                                            class="course-table-content-cell-preview">
                                            {{ courseDateContentPreview(courseDate) }}
                                        </div>
                                        <v-icon v-else class="course-table-content-cell-icon" color="primary" size="18">
                                            mdi-text-box-plus-outline
                                        </v-icon>
                                    </div>
                                    <WebUntisStatusIcon
                                        v-if="showWebUntisDateStatus(courseDate)"
                                        class="course-table-content-status"
                                        :status="courseDate.webuntis_topic_status"
                                        :checked-at="courseDate.webuntis_checked_at"
                                        kind="Stoff" />
                                    <v-tooltip
                                        v-if="courseDateContentPreview(courseDate)"
                                        activator="parent"
                                        content-class="course-table-student-tooltip"
                                        location="right"
                                        :max-width="420"
                                        :open-delay="250">
                                        <div class="course-table-student-tooltip-name">
                                            {{ compactCourseDateTitle(courseDate) }}
                                        </div>
                                        <div class="course-table-student-tooltip-comment">
                                            <span>Inhalt</span>
                                            <div
                                                class="course-table-content-tooltip-html"
                                                v-html="courseDateFormattedContent(courseDate)" />
                                        </div>
                                    </v-tooltip>
                                </td>
                            </tr>
                            <tr
                                v-for="(student, studentIndex) in sortedSelectedStudents"
                                :key="`student-${student.id}`"
                                class="course-table-row">
                                <th scope="row" class="course-table-student-cell cursor-pointer" tabindex="0"
                                    aria-haspopup="dialog" aria-keyshortcuts="Enter Space"
                                    :data-course-student-id="student.id"
                                    @click="openStudentProfile(student, $event.currentTarget)"
                                    @keydown.enter.self.prevent="$event.currentTarget.click()"
                                    @keydown.space.self.prevent="$event.currentTarget.click()">
                                    <div class="course-table-main-text">
                                        <span class="course-table-name-badges d-inline-flex align-center ga-1 flex-nowrap">
                                            <span class="course-table-student-name text-left">{{ studentLastName(student) }}</span>
                                            <CourseStudentIndicators :student="student" :course-id="selected_course.id" stars-only
                                                @select="$refs.studentNotes.open(student, $event)" />
                                            <button
                                                v-if="entriesWithoutColumnByStudent.has(String(registeredStudentUserId(student)))"
                                                type="button"
                                                class="course-table-entries-without-column"
                                                :title="`Einträge ohne Unterrichtsspalte für ${studentName(student)} öffnen`"
                                                :aria-label="`Einträge ohne Unterrichtsspalte für ${studentName(student)} öffnen`"
                                                aria-haspopup="dialog"
                                                :disabled="Boolean(entryTransfer)"
                                                @click.stop="openEntryDialog(student, null, $event.currentTarget)">
                                                {{ entriesWithoutColumnByStudent.get(String(registeredStudentUserId(student))).label }}
                                            </button>
                                        </span>
                                        <span
                                            v-if="studentHasPendingNotificationConfirmation(student)"
                                            class="course-table-student-confirmation-warning"
                                            aria-label="E-Mail-Bestätigung ausständig"
                                            title="Mindestens eine E-Mail-Bestätigung ist noch ausständig.">
                                            !
                                        </span>
                                        <span
                                            v-if="attendanceVisible && studentPresencePercentage(student) !== null"
                                            class="course-table-presence-percentage"
                                            title="Anwesenheit im gewählten Zeitraum">
                                            <v-icon icon="mdi-account-check" size="13" aria-hidden="true" />
                                            {{ studentPresencePercentage(student) }} %
                                        </span>
                                    </div>
                                    <div class="course-table-student-subline">
                                        <v-icon
                                            v-if="studentSexIcon(student)"
                                            size="14"
                                            :color="studentSexColor(student)"
                                            :title="studentSexTitle(student)">
                                            {{ studentSexIcon(student) }}
                                        </v-icon>
                                        <span v-if="studentFirstName(student)">{{ studentFirstName(student) }}</span>
                                        <span v-if="studentClassValue(student)" class="course-table-student-class">
                                            {{ studentClassValue(student) }}
                                        </span>
                                        <CourseStudentIndicators :student="student" :course-id="selected_course.id"
                                            @select="$refs.studentNotes.open(student, $event)" />
                                    </div>
                                    <div
                                        v-if="tableView === 'entries' && entrySummaryByStudent.get(String(registeredStudentUserId(student)))?.length"
                                        class="course-table-entry-summary"
                                        data-testid="course-table-entry-summary">
                                        <span
                                            v-for="item in entrySummaryByStudent.get(String(registeredStudentUserId(student)))"
                                            :key="item.key"
                                            class="course-table-entry-summary-item"
                                            :class="`course-table-entry-summary-item--${item.category}`"
                                            :title="item.title">{{ item.label }}</span>
                                    </div>
                                    <div v-if="v4Layout && studentColumnDisplay.email && student.email && !student.email_is_placeholder"
                                        class="course-table-student-extra" :title="student.email">
                                        {{ student.email }}
                                    </div>
                                    <div v-if="studentTableBirthDetailsText(student)" class="course-table-student-extra">
                                        {{ studentTableBirthDetailsText(student) }}
                                    </div>
                                    <div v-if="studentTableLastLoginText(student)" class="course-table-student-extra">
                                        {{ studentTableLastLoginText(student) }}
                                    </div>
                                    <label v-if="entryTransfer?.earlyWarning && isEntryTransferTarget(student, null)"
                                        class="course-table-warning-target" @click.stop>
                                        <input type="checkbox" :checked="isEntryTransferCellSelected(student, null)"
                                            :disabled="entryTransferSaving"
                                            :aria-label="`Frühwarnung für ${studentName(student)} übernehmen`"
                                            @change="toggleEntryTransferTarget(student, null)" />
                                        Auswählen
                                    </label>
                                    <button v-else-if="studentWarnings(student).length"
                                        type="button" class="course-table-early-warning"
                                        :aria-label="`Frühwarnungen für ${studentName(student)} öffnen`" aria-haspopup="dialog"
                                        :disabled="Boolean(entryTransfer)"
                                        @click.stop="openStudentEarlyWarnings(student, $event.currentTarget)">
                                        <v-icon size="14" aria-hidden="true">mdi-alert</v-icon>
                                        Frühwarnungen ({{ studentWarnings(student).length }})
                                    </button>
                                    <v-tooltip
                                        activator="parent"
                                        content-class="course-table-student-tooltip"
                                        location="right"
                                        :max-width="420"
                                        :open-delay="250">
                                        <div class="course-table-student-tooltip-name">
                                            {{ studentName(student) }}
                                        </div>
                                        <div
                                            v-for="detail in studentTooltipDetails(student)"
                                            :key="detail.label"
                                            class="course-table-student-tooltip-detail">
                                            <span>{{ detail.label }}</span>
                                            <strong>{{ detail.value }}</strong>
                                        </div>
                                        <div v-if="studentWarnings(student).length" class="course-table-student-tooltip-comment">
                                            <span>Frühwarnungen</span>
                                            <ul class="course-table-student-tooltip-warnings" aria-label="Frühwarnungen">
                                                <li v-for="warning in studentWarnings(student)" :key="warning.entry.id">
                                                    <strong>{{ warning.label }}</strong> · {{ formatDateShort(warning.date, { year: 'numeric' }) || 'Ohne Datum' }}
                                                </li>
                                            </ul>
                                        </div>
                                        <div v-if="studentComment(student)" class="course-table-student-tooltip-comment">
                                            <span>Kommentar</span>
                                            <div>{{ studentComment(student) }}</div>
                                        </div>
                                        <div
                                            v-if="!studentTooltipDetails(student).length && !studentWarnings(student).length && !studentComment(student)"
                                            class="text-body-2">
                                            Keine weiteren Angaben.
                                        </div>
                                    </v-tooltip>
                                    <CourseStudentPerformance v-if="worksVisible && assignmentGradingReport && (!v4Layout || studentColumnDisplay.progress)" compact-assignments
                                        :student="student"
                                        :course="selected_course"
                                        :schoolyear="config.selected_schoolyear"
                                        :active-semester="activeSemester"
                                        :grading-report="assignmentGradingReport" />
                                </th>
                                <template
                                    v-for="courseDate in sortedCourseDates"
                                    :key="`student-${student.id}-date-${courseDate.id || courseDate.date}`">
                                    <td
                                        v-if="!isFreeCourseDate(courseDate)"
                                        class="course-table-entry-cell"
                                        :class="[
                                            {
                                                'course-table-entry-cell--interactive': true,
                                                'course-table-entry-cell--absent': tableView === 'entries' && studentAttendanceState(student, courseDate) === false,
                                                'course-table-entry-cell--selected': isEntryDialogCellSelected(student, courseDate),
                                                'course-table-entry-cell--transfer-selected': isEntryTransferCellSelected(student, courseDate),
                                                'course-table-entry-cell--transfer-unavailable': entryTransfer && !isEntryTransferTarget(student, courseDate),
                                            },
                                            courseDateColumnMarkingClass(courseDate),
                                        ]"
                                        role="button"
                                        tabindex="0"
                                        :aria-label="entryTransfer ? `${studentName(student)} - ${compactCourseDateTitle(courseDate)}` : tableView === 'attendance' ? attendanceMarkerTitle(student, courseDate) : undefined"
                                        :aria-pressed="entryTransfer ? isEntryTransferCellSelected(student, courseDate) : undefined"
                                        :aria-disabled="entryTransfer ? entryTransferSaving || !isEntryTransferTarget(student, courseDate) : tableView === 'attendance' && isAttendanceCellSaving(student, courseDate)"
                                        @click="activateStudentCell(student, courseDate)"
                                        @mouseenter="loadAssessmentQuestionsForCell(student, courseDate)"
                                        @focus="loadAssessmentQuestionsForCell(student, courseDate)"
                                        @keydown.enter.self.prevent="activateStudentCell(student, courseDate)"
                                        @keydown.space.self.prevent="activateStudentCell(student, courseDate)">
                                        <span v-if="isEntryTransferCellSelected(student, courseDate)" class="course-table-transfer-marker">✓ Ausgewählt</span>
                                        <v-icon
                                            v-if="attendanceVisible && tableView === 'entries' && studentAttendanceState(student, courseDate) !== null"
                                            class="course-table-entry-cell-attendance-marker"
                                            v-bind="studentAttendanceIcon(studentAttendanceState(student, courseDate))"
                                            :aria-label="studentAttendanceState(student, courseDate) ? 'Anwesend' : 'Abwesend'"
                                            :title="studentAttendanceState(student, courseDate) ? 'Anwesend' : 'Abwesend'" />
                                        <div class="course-table-entry-cell-content">
                                            <div
                                                v-if="tableView === 'entries' && entriesForCell(student, courseDate).length"
                                                class="course-table-entry-cell-badges"
                                                data-testid="course-table-entry-cell-badges">
                                                <div
                                                    v-if="supplementaryEntriesForCell(student, courseDate).length"
                                                    class="course-table-entry-cell-badge-row"
                                                    data-testid="course-table-entry-cell-supplementary-row">
                                                    <v-chip
                                                        v-for="entry in supplementaryEntriesForCell(student, courseDate)"
                                                        :key="entry.uid"
                                                        class="course-table-entry-cell-badge course-table-entry-cell-badge--supplementary"
                                                        size="x-small"
                                                        :color="cellEntryColor(entry)"
                                                        variant="tonal">
                                                        {{ compactCellEntryType(entry) }}
                                                    </v-chip>
                                                </div>
                                                <div
                                                    v-if="compactPerformanceEntriesForCell(student, courseDate).length"
                                                    class="course-table-entry-cell-badge-row"
                                                    data-testid="course-table-entry-cell-performance-row">
                                                    <div
                                                        v-for="entry in compactPerformanceEntriesForCell(student, courseDate)"
                                                        :key="entry.uid"
                                                        class="course-table-entry-cell-performance">
                                                        <v-chip
                                                            class="course-table-entry-cell-badge"
                                                            size="x-small"
                                                            :color="cellEntryColor(entry)"
                                                            variant="tonal">
                                                            {{ compactCellEntryType(entry) }}<template v-if="entryTypeHasProperties(entry)">:&nbsp;
                                                                <span
                                                                    :class="{
                                                                        'font-weight-bold': compactCellEntryGrade(entry),
                                                                        'course-table-entry-cell-grade--missing': !compactCellEntryGrade(entry),
                                                                    }">
                                                                    {{ compactCellEntryGrade(entry) || 'N/A' }}
                                                                </span>
                                                            </template>
                                                        </v-chip>
                                                        <WorkCellStatus
                                                            v-if="entry.source === 'course_work'"
                                                            :work="courseWorkForCellEntry(entry)"
                                                            :now="deadlineNow"
                                                            :students="selected_course?.students_info || []"
                                                            pending-only
                                                            :student-id="registeredStudentUserId(student)" />
                                                    </div>
                                                </div>
                                            </div>
                                            <span
                                                v-if="tableView === 'attendance' && isAttendanceToggleable(courseDate)"
                                                class="course-table-attendance-marker"
                                                :title="attendanceMarkerTitle(student, courseDate)"
                                                aria-hidden="true">
                                                <v-progress-circular v-if="isAttendanceCellSaving(student, courseDate)" indeterminate size="18" width="2" />
                                                <v-icon
                                                    v-else-if="studentAttendanceState(student, courseDate) !== null"
                                                    v-bind="studentAttendanceIcon(studentAttendanceState(student, courseDate))" />
                                            </span>
                                        </div>
                                        <v-tooltip
                                            v-if="tableView === 'entries' && entriesForCell(student, courseDate).length"
                                            activator="parent"
                                            content-class="course-table-entry-tooltip"
                                            location="top"
                                            :max-width="440"
                                            :open-delay="250">
                                            <div class="course-table-entry-tooltip-header">
                                                <strong>{{ studentName(student) }}</strong>
                                                <span>{{ compactCourseDateTitle(courseDate) }}</span>
                                            </div>
                                            <div
                                                v-for="detail in cellEntryHoverItems(student, courseDate)"
                                                :key="detail.uid"
                                                class="course-table-entry-tooltip-item">
                                                <div class="course-table-entry-tooltip-meta">
                                                    <span v-if="!detail.isWork" class="course-table-entry-tooltip-kind">{{ detail.kind }}</span>
                                                    <strong>{{ detail.title || detail.type }}</strong>
                                                    <span v-if="detail.grade" class="course-table-entry-tooltip-grade">{{ detail.isWork ? 'Bewertung' : 'Note' }}: {{ detail.grade }}</span>
                                                </div>
                                                <div v-if="detail.status" class="course-table-entry-tooltip-text">
                                                    {{ detail.status }}
                                                </div>
                                                <div v-if="detail.comment" class="course-table-entry-tooltip-text">
                                                    {{ detail.comment }}
                                                </div>
                                            </div>
                                        </v-tooltip>
                                    </td>
                                    <td
                                        v-else-if="studentIndex === 0"
                                        class="course-table-entry-cell course-table-entry-cell--free course-table-entry-cell--free-reason"
                                        :class="{ 'course-table-column--hovered': hoveredCourseDateColumnKey === courseDateScrollKey(courseDate) }"
                                        :rowspan="sortedSelectedStudents.length">
                                        <span class="course-table-free-reason">{{ freeCourseDateReason(courseDate) }}</span>
                                    </td>
                                </template>
                            </tr>
                            <tr v-if="!sortedSelectedStudents.length" class="course-table-empty-row">
                                <td :colspan="tableColumnCount">Keine Schüler:innen ausgewählt.</td>
                            </tr>
                            <tr v-else-if="!sortedCourseDates.length" class="course-table-empty-row">
                                <td :colspan="tableColumnCount">Keine Termine vorhanden.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </v-card-text>
        </v-card>

        <v-dialog v-if="curriculaEnabled" v-model="curriculumDialog.open" persistent scrollable max-width="720"
            @after-leave="restoreCurriculumDialogFocus">
            <v-card class="course-table-curriculum-dialog-card" data-testid="course-table-curriculum-dialog">
                <v-card-title class="course-table-curriculum-dialog-title">
                    <v-icon color="deep-purple" size="22">mdi-book-education-outline</v-icon>
                    <div>
                        <div class="course-table-curriculum-date" data-testid="curriculum-dialog-date">
                            {{ curriculumDialogCourseDateTitle }}
                        </div>
                        <div class="text-subtitle-2 text-medium-emphasis">{{ curriculumDialogTitle }}</div>
                    </div>
                </v-card-title>
                <v-divider />
                <v-card-text ref="curriculumDialogContent" class="course-table-curriculum-dialog-content pa-0">
                    <div v-if="curriculumFileError && !curriculumFilePreview" role="alert" class="text-error text-body-2 pa-3">
                        {{ curriculumFileError }}
                    </div>
                    <div v-if="curriculumDialog.loading" class="course-table-curriculum-dialog-loading">
                        <v-progress-circular color="deep-purple" indeterminate />
                        <span>Curriculum wird geladen …</span>
                    </div>
                    <v-list
                        v-else-if="curriculumDialogTopics.length"
                        class="course-table-curriculum-dialog-list"
                        density="compact">
                        <section v-for="topic in curriculumDialogTopics" :key="topic.key"
                            class="course-table-curriculum-chapter" :aria-label="topic.title">
                            <v-list-subheader :title="topic.title" color="deep-purple" />
                            <v-list-item
                                v-for="unit in topic.units"
                                :key="unit.key"
                                class="course-table-curriculum-dialog-unit"
                                :class="{
                                    'course-table-curriculum-dialog-unit--planned': curriculumUnitPlannedDates(topic, unit).length > 0,
                                    'course-table-curriculum-dialog-unit--linked': isCurriculumUnitLinkedToDialogDate(topic, unit),
                                }"
                                :title="unit.title">
                                <template #title>
                                    <div class="course-table-curriculum-unit-heading">
                                        <v-icon v-if="unit.isExam" color="error" size="17" role="img" aria-label="Prüfung">mdi-file-document-edit-outline</v-icon>
                                        <span class="course-table-curriculum-unit-title" :class="{ 'text-error': unit.isExam }">{{ unit.title }}</span>
                                    </div>
                                </template>
                                <div v-if="curriculumUnitPlannedDates(topic, unit).length"
                                    class="course-table-curriculum-planning" data-testid="curriculum-unit-planning">
                                    <span class="course-table-curriculum-planning-status">
                                        <v-icon color="success" size="15" aria-hidden="true">mdi-check-circle-outline</v-icon>
                                        {{ isCurriculumUnitLinkedToDialogDate(topic, unit) ? 'An diesem Termin verknüpft' : 'Bereits im Kurs zugeordnet' }}
                                    </span>
                                    <span v-for="plannedDate in curriculumUnitPlannedDates(topic, unit)" :key="plannedDate.id"
                                        class="course-table-curriculum-planned-date"
                                        :class="{ 'course-table-curriculum-planned-date--current': Number(plannedDate.id) === Number(curriculumDialog.courseDate?.id) }">
                                        {{ compactCourseDateTitle(plannedDate) }}
                                        <template v-if="courseDateHoursLabel(plannedDate)"> · {{ courseDateHoursLabel(plannedDate) }}</template>
                                        <template v-if="Number(plannedDate.id) === Number(curriculumDialog.courseDate?.id)"> · dieser Termin</template>
                                    </span>
                                </div>
                                <div v-else class="course-table-curriculum-planning text-medium-emphasis">Noch nicht geplant</div>
                                <div v-if="unit.files.length" class="course-table-curriculum-files" data-testid="course-table-curriculum-files">
                                    <div v-for="file in unit.files" :key="file.id" class="course-table-curriculum-file">
                                        <v-icon size="17" color="primary">{{ curriculumFileIcon(file) }}</v-icon>
                                        <button
                                            v-if="file.preview_url || file.download_url"
                                            type="button"
                                            class="course-table-curriculum-file-name"
                                            :disabled="Boolean(curriculumFilePending)"
                                            :title="file.preview_url ? `${file.name} – Vorschau` : `${file.name} – Herunterladen`"
                                            @click.stop="openCurriculumFile(file, Boolean(file.preview_url))">{{ file.name }}</button>
                                        <span v-else class="course-table-curriculum-file-name">{{ file.name }}</span>
                                        <div v-if="isCurriculumUnitLinkedToDialogDate(topic, unit)" class="course-table-curriculum-file-actions">
                                            <v-btn
                                                v-if="file.download_url"
                                                icon="mdi-download-outline"
                                                :title="`${file.name} herunterladen`"
                                                size="x-small"
                                                variant="text"
                                                :disabled="Boolean(curriculumFilePending)"
                                                :loading="curriculumFilePending === file.id"
                                                @click.stop="openCurriculumFile(file)" />
                                            <button
                                                type="button"
                                                role="switch"
                                                :aria-checked="curriculumFileIsStudentVisible(file)"
                                                :data-testid="`curriculum-file-visibility-${file.id}`"
                                                :aria-label="`${file.name}: Für Schüler:innen sichtbar`"
                                                :title="curriculumFileIsStudentVisible(file) ? 'Für Schüler:innen verbergen' : 'Für Schüler:innen an diesem Termin freigeben'"
                                                class="course-table-curriculum-file-visibility"
                                                :class="{ 'course-table-curriculum-file-visibility--active': curriculumFileIsStudentVisible(file) }"
                                                :disabled="Boolean(curriculumUnitActionKey)"
                                                @click.stop="setCurriculumFileVisibility(file, !curriculumFileIsStudentVisible(file))">
                                                <v-icon size="15">{{ curriculumFileIsStudentVisible(file) ? 'mdi-eye-outline' : 'mdi-eye-off-outline' }}</v-icon>
                                                <span>{{ curriculumFileIsStudentVisible(file) ? 'Sichtbar' : 'Verborgen' }}</span>
                                            </button>
                                        </div>
                                    </div>
                                </div>
                                <template #append>
                                    <v-btn
                                        v-if="isCurriculumUnitLinkedToDialogDate(topic, unit)"
                                        color="error"
                                        density="compact"
                                        prepend-icon="mdi-link-variant-off"
                                        size="x-small"
                                        variant="tonal"
                                        class="course-table-curriculum-unit-action"
                                        :disabled="Boolean(curriculumUnitActionKey)"
                                        :loading="isCurriculumUnitActionPending(topic, unit)"
                                        @click.stop="unlinkCurriculumUnit(topic, unit)">
                                        Lösen
                                    </v-btn>
                                    <v-tooltip v-else location="top" text="Verknüpfen" :open-delay="250" open-on-focus>
                                        <template #activator="{ props }">
                                            <v-btn
                                                v-bind="props"
                                                aria-label="Verknüpfen"
                                                color="success"
                                                icon="mdi-link-variant"
                                                size="small"
                                                variant="tonal"
                                                class="ms-2"
                                                :disabled="Boolean(curriculumUnitActionKey)"
                                                :loading="isCurriculumUnitActionPending(topic, unit)"
                                                @click.stop="linkCurriculumUnit(topic, unit)" />
                                        </template>
                                    </v-tooltip>
                                </template>
                            </v-list-item>
                            <div v-if="!topic.units.length" class="course-table-curriculum-dialog-empty-topic">
                                Keine Einheiten
                            </div>
                        </section>
                    </v-list>
                    <div v-else class="course-table-curriculum-dialog-empty">
                        Dieses Curriculum enthält keine Themen.
                    </div>
                    <v-list v-if="!curriculumDialog.loading && unmatchedCurriculumTitles.length"
                        class="course-table-curriculum-dialog-list" density="compact"
                        data-testid="course-table-old-curriculum-links">
                        <section class="course-table-curriculum-chapter" aria-label="Weitere verknüpfte Inhalte">
                            <v-list-subheader title="Weitere verknüpfte Inhalte" />
                            <v-list-item v-for="title in unmatchedCurriculumTitles" :key="title" :title="title"
                                class="course-table-curriculum-dialog-unit course-table-curriculum-dialog-unit--planned course-table-curriculum-dialog-unit--linked">
                                <template #append>
                                    <v-btn color="error" density="compact" prepend-icon="mdi-link-variant-off"
                                        size="x-small" variant="tonal" class="course-table-curriculum-unit-action"
                                        :disabled="Boolean(curriculumUnitActionKey)"
                                        :loading="isCurriculumUnitActionPending({}, { title })"
                                        @click.stop="unlinkCurriculumUnit({}, { title })">Lösen</v-btn>
                                </template>
                            </v-list-item>
                        </section>
                    </v-list>
                </v-card-text>
                <v-divider />
                <v-card-actions class="course-table-curriculum-dialog-actions">
                    <v-spacer />
                    <v-btn
                        color="primary"
                        variant="flat"
                        prepend-icon="mdi-close"
                        :disabled="Boolean(curriculumUnitActionKey)"
                        @click="closeCurriculumDialog">
                        Schließen
                    </v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>

        <v-dialog :model-value="Boolean(curriculumFilePreview)" :aria-label="curriculumFilePreview?.file.name"
            max-width="1000" scrollable @update:model-value="closeCurriculumFilePreview">
            <v-card v-if="curriculumFilePreview">
                <v-card-title class="text-subtitle-1 text-wrap">{{ curriculumFilePreview.file.name }}</v-card-title>
                <div v-if="curriculumFileError" role="alert" class="text-error text-body-2 pa-3">
                    {{ curriculumFileError }}
                </div>
                <v-card-text class="pa-0">
                    <CurriculumPdfPreview
                        v-if="curriculumFilePreview.isPdf"
                        :document-id="curriculumFilePreview.file.id"
                        :src="curriculumFilePreview.url"
                        class="course-table-file-preview" />
                    <iframe v-else :src="curriculumFilePreview.url" :title="curriculumFilePreview.file.name"
                        sandbox="" referrerpolicy="no-referrer" class="course-table-file-preview" />
                </v-card-text>
                <v-card-actions class="flex-wrap justify-end">
                    <v-btn
                        v-if="curriculumFilePreview.file.download_url"
                        color="primary"
                        min-height="44"
                        prepend-icon="mdi-download-outline"
                        variant="tonal"
                        :disabled="Boolean(curriculumFilePending)"
                        :loading="curriculumFilePending === curriculumFilePreview.file.id"
                        @click="openCurriculumFile(curriculumFilePreview.file)">
                        Herunterladen
                    </v-btn>
                    <v-btn variant="text" min-height="44" @click="closeCurriculumFilePreview">Schließen</v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>

        <v-dialog v-model="contentDialog.open" persistent max-width="720">
            <v-card data-testid="course-table-content-dialog">
                <v-card-title class="text-subtitle-1 font-weight-bold d-flex align-center ga-2">
                    <v-icon size="20">mdi-text-box-outline</v-icon>
                    Inhalt bearbeiten
                </v-card-title>
                <v-divider />
                <v-card-text class="d-flex flex-column ga-3">
                    <div class="d-flex align-center flex-wrap ga-2">
                        <div class="text-body-2">
                            <strong>Termin:</strong> {{ compactCourseDateTitle(contentDialog.courseDate) }}
                        </div>
                        <div class="d-flex ga-2 ml-auto">
                            <v-btn
                                color="primary"
                                data-testid="course-table-content-dialog-previous-date"
                                prepend-icon="mdi-chevron-left"
                                size="small"
                                variant="tonal"
                                :disabled="contentSaving || !hasPreviousContentDialogDate"
                                @click="navigateContentDialogDate(-1)">
                                Vorheriger
                            </v-btn>
                            <v-btn
                                color="primary"
                                data-testid="course-table-content-dialog-next-date"
                                append-icon="mdi-chevron-right"
                                size="small"
                                variant="tonal"
                                :disabled="contentSaving || !hasNextContentDialogDate"
                                @click="navigateContentDialogDate(1)">
                                Nächster
                            </v-btn>
                        </div>
                    </div>
                    <v-card
                        color="deep-purple"
                        data-testid="course-table-content-dialog-curriculum"
                        variant="tonal">
                        <v-card-text class="d-flex flex-column ga-2 pa-3">
                            <div class="d-flex align-center justify-space-between ga-3">
                                <strong class="text-body-2">Curriculum-Inhalt</strong>
                                <v-btn
                                    color="deep-purple"
                                    data-testid="course-table-content-dialog-curriculum-apply"
                                    prepend-icon="mdi-content-copy"
                                    size="default"
                                    variant="flat"
                                    :disabled="contentSaving || !contentDialogCurriculumContent.length"
                                    @click="applyCurriculumContentToContentDialog">
                                    In Stoff übernehmen
                                </v-btn>
                            </div>
                            <ul
                                v-if="contentDialogCurriculumContent.length"
                                class="course-table-content-dialog-curriculum-list text-body-2">
                                <li
                                    v-for="content in contentDialogCurriculumContent"
                                    :key="content">
                                    {{ content }}
                                </li>
                            </ul>
                            <div v-else class="text-body-2 text-medium-emphasis">
                                Für diesen Termin ist kein Curriculum-Inhalt verknüpft.
                            </div>
                        </v-card-text>
                    </v-card>
                    <ItsRichTextEditor v-model="contentDialog.content" :disabled="contentSaving" />
                    <WebUntisOnlineStatus
                        v-if="showWebUntisContentAction && !webUntisLocal"
                        :key="contentDialog.courseDate.id"
                        :course-date-id="Number(contentDialog.courseDate.id)"
                        :started="contentDialog.webUntisTransfer"
                        @busy="contentDialog.webUntisBusy = $event"
                        @queued="queueWebUntisContentTransfer"
                        @saved="finishWebUntisContentTransfer" />
                    <v-alert v-if="contentDialog.webUntisError" type="warning" variant="tonal" role="alert">
                        {{ contentDialog.webUntisError }}
                    </v-alert>
                    <p v-else-if="contentSavingToWebUntis" class="text-body-2 text-medium-emphasis" role="status">
                        WebUntis wird aktualisiert. Falls sich ein Anmeldefenster öffnet, bitte dort anmelden.
                    </p>
                    <p v-else-if="webUntisContentHint" class="text-body-2 text-medium-emphasis">
                        {{ webUntisContentHint }}
                    </p>
                </v-card-text>
                <v-card-actions class="flex-wrap ga-2">
                    <v-spacer />
                    <v-btn
                        color="warning"
                        variant="flat"
                        prepend-icon="mdi-close"
                        :disabled="contentSaving"
                        @click="closeContentDialog">
                        Abbrechen
                    </v-btn>
                    <v-btn
                        color="success"
                        variant="flat"
                        prepend-icon="mdi-content-save"
                        :disabled="contentSaving"
                        :loading="contentSaving && !contentSavingToWebUntis"
                        @click="saveContentDialog()">
                        Speichern
                    </v-btn>
                    <v-btn
                        v-if="showWebUntisContentAction"
                        color="primary"
                        variant="flat"
                        min-height="44"
                        :disabled="contentSaving || contentDialog.webUntisBusy || Boolean(webUntisContentHint)"
                        :loading="contentSavingToWebUntis || contentDialog.webUntisBusy"
                        @click="saveContentDialog(true, true)">
                        Speichern + Webuntis
                    </v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>

        <WorkEvaluationImport ref="evaluationImport" @imported="evaluationImported" />
        <WorkDropboxLink ref="moduleLink" :course-id="selected_course?.id" @linked="dateHandshakeLinked" @portal-target-saved="applySavedCourseWork({ data: $event })" />
        <v-dialog v-model="workDialog.open" v-if="worksVisible" persistent max-width="720"
            :scrollable="v4Layout && !workDialogFormOpen" @after-leave="restoreWorkDialogFocus">
            <v-card :class="{ 'course-table-work-card--saved': workDialogFormOpen && workDialogForm.id }">
                <v-card-title class="course-table-work-header text-subtitle-1 font-weight-bold text-wrap"
                    :class="{ 'course-table-work-header--v4': v4Layout }">
                    <div class="course-table-work-title">
                        <div v-if="!workDialogFormOpen || !workDialogForm.id || workDialogTab !== 'work'" class="d-flex align-center ga-2">
                            <v-icon size="20">mdi-calendar-outline</v-icon>
                            Arbeiten
                        </div>
                        <WorkTitleEditor v-if="workDialogFormOpen && workDialogForm.id" v-show="workDialogTab === 'work'"
                            class="course-table-work-title-editor" :work-id="workDialogForm.id" :title="savedWorkDialogWork?.title ?? workDialogForm.title"
                            :can-edit="canEditWorkTitle(config, selected_course, savedWorkDialogWork)"
                            :disabled="assessmentLocked || workSaving || workDialogTypeEditing || workDialogModeEditing"
                            @saved="dateWorkTitleSaved" />
                    </div>
                    <div class="course-table-work-context">
                        <v-date-input
                            v-if="workDialogFormOpen && workDialogDateEditing"
                            v-model="workDialogForm.date_for_all_groups"
                            class="course-table-date-work-date-input"
                            data-testid="course-table-date-work-date-input"
                            density="compact"
                            hide-details
                            label="Datum"
                            variant="outlined" :disabled="assessmentLocked"
                            @update:model-value="applyWorkDialogDate">
                            <template #day="{ item, props }">
                                <v-btn
                                    v-bind="props"
                                    :color="workDialogCourseDateKeys.includes(item.isoDate) ? 'primary' : props.color"
                                    :variant="workDialogCourseDateKeys.includes(item.isoDate) && !item.isSelected ? 'tonal' : props.variant">
                                    {{ item.localized }}
                                </v-btn>
                            </template>
                        </v-date-input>
                        <v-chip
                            v-else
                            data-testid="course-table-date-edit-work-date"
                            class="course-table-work-date"
                            :color="workDialogForm.id ? undefined : 'primary'"
                            size="x-small"
                            :variant="workDialogForm.id ? 'text' : 'tonal'"
                            :class="{ 'cursor-pointer': workDialogFormOpen && !workSaving && !assessmentLocked }"
                            :role="workDialogFormOpen ? 'button' : undefined"
                            :aria-disabled="assessmentLocked" :tabindex="workDialogFormOpen && !workSaving && !assessmentLocked ? 0 : undefined"
                            @click="beginWorkDialogDateEditing"
                            @keydown.enter.prevent="beginWorkDialogDateEditing"
                            @keydown.space.prevent="beginWorkDialogDateEditing">
                            {{ workDialogDateTitle }}
                        </v-chip>
                        <template v-if="workDialogDurationLabel && !workDialogDateEditing">
                            <span v-if="workDialogForm.id" class="course-table-work-duration" data-testid="course-table-date-work-duration">
                                <span aria-hidden="true">· </span>{{ workDialogDurationLabel }}
                            </span>
                            <v-chip v-else
                                color="secondary"
                                data-testid="course-table-date-work-duration"
                                prepend-icon="mdi-timer-sand"
                                size="x-small"
                                variant="outlined">
                                {{ workDialogDurationLabel }}
                            </v-chip>
                        </template>
                        <WorkFinalDeadline v-if="workDialogFormOpen" :key="workDialogForm.id || 'new'"
                            class="course-table-final-deadline" :date="workDialogForm.finish_until_date" :time="workDialogForm.finish_until_time"
                            :color="workDeadlineColor(workDialogForm, deadlineNow)" :disabled="assessmentLocked || workSaving || workDeleting"
                            :pending="finalDeadlinePending" :conflict="workDialogDeadlineConflict"
                            @change="applyWorkDialogFinalDeadline" />
                    </div>
                    <div v-if="workDialogFormOpen && savedWorkDialogWork" class="course-table-work-actions">
                        <WorkCompletionToggle :work="savedWorkDialogWork" :date="workDialog.courseDate?.date || ''" :now="deadlineNow"
                            :disabled="assessmentLocked || workSaving || workDeleting || workExerciseBusy" quiet />
                        <v-btn data-testid="work-dialog-delete" class="course-table-work-delete" prepend-icon="mdi-delete-outline" variant="text" size="small" :min-height="44"
                            :disabled="assessmentLocked || workSaving || workDeleting || workExerciseBusy || Boolean(completionSavingId)"
                            @click.stop="openDeleteWorkDialog(savedWorkDialogWork)">Arbeit löschen</v-btn>
                    </div>
                </v-card-title>
                <v-divider v-if="!workDialogFormOpen || !workDialogForm.id" />
                <v-card-text class="course-table-work-body d-flex flex-column ga-4">
                    <section v-if="!workDialogFormOpen">
                        <div class="d-flex align-center ga-2 mb-2">
                            <div class="text-caption font-weight-bold text-medium-emphasis">Arbeiten an diesem Termin</div>
                            <v-chip size="x-small" color="primary" variant="tonal">{{ dateWorkAssignments.length }}</v-chip>
                        </div>
                        <div v-if="dateWorkAssignments.length" class="course-table-date-work-list">
                            <div
                                v-for="assignment in dateWorkAssignments"
                                :key="assignment.key"
                                class="course-table-date-work-item cursor-pointer"
                                :role="v4Layout ? undefined : 'button'"
                                :tabindex="v4Layout ? undefined : 0"
                                @click="!v4Layout && startEditingDateWork(assignment.work)"
                                @keydown.enter.self.prevent="startEditingDateWork(assignment.work)"
                                @keydown.space.self.prevent="startEditingDateWork(assignment.work)">
                                <div class="course-table-date-work-main">
                                    <div class="d-flex align-center flex-wrap ga-2">
                                        <v-chip
                                            size="x-small"
                                            :color="assignment.isGroupWork ? 'success' : 'primary'"
                                            variant="tonal">
                                            {{ assignment.work.type || 'Arbeit' }}
                                        </v-chip>
                                        <button v-if="v4Layout" type="button" class="course-table-date-work-link"
                                            @click="startEditingDateWork(assignment.work)">
                                            {{ assignment.work.title || assignment.label }}
                                        </button>
                                        <strong v-else class="text-body-2">{{ assignment.work.title || assignment.label }}</strong>
                                        <WorkSimulationBadge :work="assignment.work" />
                                        <span v-if="assessmentActivity(assignment.work)" class="text-caption text-info">{{ assessmentLabel(assignment.work) }}</span>
                                        <WorkCompletionToggle :work="assignment.work" :date="workDialog.courseDate?.date || ''" :now="deadlineNow" icon-only
                                            :disabled="Boolean(assessmentActivity(assignment.work)) || workSaving || workDeleting || workExerciseBusy" />
                                        <span v-if="formatImportDate(assignment.work.status?.folder_imported_at)" class="text-caption text-medium-emphasis">
                                            Zuletzt importiert: {{ formatImportDate(assignment.work.status.folder_imported_at) }}
                                        </span>
                                        <v-chip
                                            :data-testid="`course-table-date-work-mode-${assignment.work.id}`"
                                            size="x-small"
                                            :color="assignment.isGroupWork ? 'deep-purple' : 'primary'"
                                            :prepend-icon="assignment.isGroupWork ? 'mdi-account-group' : 'mdi-account-outline'"
                                            variant="tonal">
                                            {{ assignment.isGroupWork ? 'Gruppenarbeit' : 'Einzelarbeit' }}
                                        </v-chip>
                                        <v-chip
                                            v-if="assignment.isGroupWork && assignment.scope !== 'Gruppenarbeit'"
                                            size="x-small"
                                            color="secondary"
                                            variant="outlined">
                                            {{ assignment.scope }}
                                        </v-chip>
                                        <v-chip
                                            v-if="assignment.work.date_for_all_groups"
                                            :data-testid="`course-table-date-work-start-${assignment.work.id}`"
                                            prepend-icon="mdi-calendar-start"
                                            size="x-small"
                                            color="primary"
                                            variant="tonal">
                                            Start
                                            {{ compactCourseDateTitle({ date: assignment.work.date_for_all_groups }) }}
                                        </v-chip>
                                        <v-chip
                                            v-if="assignment.work.finish_until_date"
                                            size="x-small"
                                            color="warning"
                                            variant="tonal">
                                            Abgabefrist {{ compactCourseDateTitle({ date: assignment.work.finish_until_date }) }}<template v-if="assignment.work.finish_until_time"> · {{ assignment.work.finish_until_time }}</template>
                                        </v-chip>
                                        <v-chip
                                            v-if="courseWorkDurationLabel(assignment.work)"
                                            color="secondary"
                                            :data-testid="`course-table-date-work-duration-${assignment.work.id}`"
                                            prepend-icon="mdi-timer-sand"
                                            size="x-small"
                                            variant="outlined">
                                            {{ courseWorkDurationLabel(assignment.work) }}
                                        </v-chip>
                                    </div>
                                    <div v-if="assignment.work.description" class="text-caption mt-1">
                                        {{ assignment.work.description }}
                                    </div>
                                    <div class="d-flex flex-wrap align-center ga-2 mt-2"><WorkDispatchStatus :work="assignment.work" aggregate /></div>
                                    <div class="d-flex align-center ga-1 mt-2 text-caption" data-testid="work-detail-progress">
                                        <v-icon size="14">mdi-check</v-icon>
                                        <template v-if="workUsesDropboxAssessment(assignment.work)">{{ assignment.completion.completed }} erledigt · {{ assignment.completion.open }} offen</template>
                                        <template v-else>{{ manualWorkStatusLabel(assignment.work) }} · {{ assignment.completion.completed }} beurteilt</template>
                                    </div>
                                    <div class="work-import-actions d-flex flex-wrap align-start ga-2 mt-2">
                                        <WorkImportActions :work="assignment.work" :disabled="Boolean(assessmentActivity(assignment.work))" @open="openImport" @link="openLink" />
                                        <WorkEvaluationPdf :work="assignment.work" />
                                        <WorkExerciseExport v-if="!assignment.work.network_test" :work="assignment.work" :course="selected_course" :date="workDialog.courseDate?.date || ''" :active="false" hide-activator />
                                    </div>
                                </div>
                                <div class="d-flex ga-1">
                                    <v-btn
                                        :data-testid="`course-table-date-delete-work-${assignment.id}`"
                                        color="error"
                                        density="compact"
                                        icon="mdi-delete"
                                        size="x-small"
                                        title="Arbeit löschen"
                                        variant="text"
                                        :disabled="Boolean(assessmentActivity(assignment.work))" @click.stop="openDeleteWorkDialog(assignment.work)" />
                                </div>
                            </div>
                        </div>
                        <v-alert v-else type="info" variant="tonal" density="compact">
                            Für diesen Termin ist noch keine Arbeit vorhanden.
                        </v-alert>
                    </section>

                    <section v-if="workDialogFormOpen">
                        <WorkCreationModule v-if="!workDialogForm.id && selected_course?.id" v-model="dateCreationReady"
                            v-model:work-type="workDialogForm.type" v-model:title="workDialogForm.title" :work-types="availableWorkTypes"
                            v-model:automation-enabled="workDialogForm.automation_enabled" :course-id="selected_course.id"
                            v-model:submission-method="workDialogForm.submission_method"
                            :disabled="workSaving || Boolean(dateHandshakePendingCreation)" :can-save="canSaveDateWork"
                            :saving="workSaving" @save="saveDateWork">
                            <template #creation-settings>
                                <v-text-field v-if="dateWorkRequiresMaximumPlus" v-model="workDialogForm.maximum_plus"
                                    label="Maximale Plusanzahl" type="text" inputmode="numeric" variant="outlined"
                                    hint="So viele Plus sind bei dieser Arbeit insgesamt möglich." persistent-hint
                                    :error-messages="dateWorkMaximumPlusError" :disabled="assessmentLocked || workSaving" />
                            </template>
                        </WorkCreationModule>
                        <v-alert v-if="dateHandshakeNotice && !dateHandshakeAwaitingLink" type="warning" variant="tonal" class="mb-3">{{ dateHandshakeNotice }}</v-alert>
                        <v-btn v-if="dateHandshakeNotice && !workDialogForm.id" variant="text" @click="recoverDateHandshakeCreation">Frühere Anlage prüfen</v-btn>
                        <v-btn v-if="!workDialogForm.id" variant="text" min-height="44" :disabled="workSaving"
                            @click="cancelDateWorkEdit">Abbrechen</v-btn>
                        <div v-show="workDialogForm.id || dateCreationReady" class="course-table-date-work-form">
                            <v-tabs
                                v-model="workDialogTab"
                                color="primary"
                                density="compact"
                                class="mb-3"
                                @update:model-value="startDateWorkGrading"
                                :disabled="workDialogTypeEditing || workDialogModeEditing">
                                <v-tab value="work">Arbeit</v-tab>
                                <v-tab v-if="!workDialogForm.is_group_work" value="students">Schüler:innen</v-tab>
                                <v-tab v-if="workDialogForm.is_group_work" value="groups">Gruppen</v-tab>
                            </v-tabs>
                            <div class="course-table-work-tab-panels">
                                <div v-show="workDialogTab === 'work'">
                                    <div class="course-table-work-meta-row mb-3"
                                        :class="{ 'course-table-work-meta-row--summary': workDialogForm.id }">
                                        <div v-if="workDialogForm.id">
                                            <div class="text-caption text-medium-emphasis mb-1">Typ</div>
                                            <v-dialog v-model="workDialogTypeEditing"
                                                max-width="480" :persistent="workMetadataSaving" aria-labelledby="work-type-dialog-title">
                                                <template #activator="{ props }">
                                                    <v-btn v-bind="props" data-testid="course-table-date-edit-work-type"
                                                        class="course-table-work-metadata-action" variant="text" append-icon="mdi-pencil-outline"
                                                        min-height="44" title="Typ ändern" :aria-label="'Typ ändern, aktuell ' + selectedDateWorkTypeTitle"
                                                        :disabled="!canEditDateWorkMetadata || workDialogModeEditing" @click="beginDateWorkTypeEditing">
                                                        {{ selectedDateWorkTypeTitle }}
                                                    </v-btn>
                                                </template>
                                                <v-card class="course-table-work-metadata-dialog">
                                                    <v-card-title id="work-type-dialog-title">Typ ändern</v-card-title>
                                                    <v-card-text>
                                                        <v-radio-group v-model="workDialogTypeDraft" aria-label="Arbeitstyp" hide-details
                                                            :disabled="workMetadataSaving">
                                                            <v-radio v-if="!availableWorkTypes.some(item => item.value === workMetadataInitialValue)"
                                                                :label="selectedDateWorkTypeTitle + ' (aktuell)'" :value="workMetadataInitialValue" disabled />
                                                            <v-radio v-for="item in availableWorkTypes" :key="item.value" :label="item.title" :value="item.value" />
                                                        </v-radio-group>
                                                        <v-text-field v-if="dateWorkTypeRequiresMaximumPlus" v-model="workDialogTypeMaximumPlusDraft"
                                                            class="mt-3" label="Maximale Plusanzahl" inputmode="numeric"
                                                            :disabled="workMetadataSaving" :error-messages="dateWorkTypeMaximumPlusError" />
                                                        <v-alert v-if="workMetadataError" class="mt-3" type="error" variant="tonal" role="alert">{{ workMetadataError }}</v-alert>
                                                    </v-card-text>
                                                    <v-card-actions class="flex-wrap justify-end">
                                                        <v-btn variant="text" min-height="44" :disabled="workMetadataSaving" @click="cancelDateWorkTypeEditing">Abbrechen</v-btn>
                                                        <v-btn color="primary" variant="flat" min-height="44" :loading="workMetadataSaving"
                                                            :disabled="!canConfirmDateWorkType" @click="confirmDateWorkTypeEditing">Speichern</v-btn>
                                                    </v-card-actions>
                                                </v-card>
                                            </v-dialog>
                                            <v-alert v-if="!availableWorkTypes.length" type="warning" variant="tonal" density="compact" class="mt-2">
                                                Für diesen Kurs sind keine Arbeitstypen konfiguriert.
                                            </v-alert>
                                        </div>
                                        <div>
                                            <div class="text-caption text-medium-emphasis mb-1">Arbeitsform</div>
                                            <v-dialog v-if="workDialogForm.id" v-model="workDialogModeEditing"
                                                max-width="480" :persistent="workMetadataSaving" aria-labelledby="work-mode-dialog-title">
                                                <template #activator="{ props }">
                                                    <v-btn v-bind="props" data-testid="course-table-date-edit-work-mode"
                                                        class="course-table-work-metadata-action" variant="text" append-icon="mdi-pencil-outline"
                                                        min-height="44" title="Arbeitsform ändern" :aria-label="'Arbeitsform ändern, aktuell ' + selectedDateWorkModeTitle"
                                                        :disabled="!canEditDateWorkMetadata || workDialogTypeEditing" @click="beginDateWorkModeEditing">
                                                        {{ selectedDateWorkModeTitle }}
                                                    </v-btn>
                                                </template>
                                                <v-card class="course-table-work-metadata-dialog">
                                                    <v-card-title id="work-mode-dialog-title">Arbeitsform ändern</v-card-title>
                                                    <v-card-text>
                                                        <v-radio-group v-model="workDialogModeDraft" aria-label="Arbeitsform" hide-details
                                                            :disabled="workMetadataSaving">
                                                            <v-radio :value="false" label="Einzelarbeit" />
                                                            <v-radio :value="true" label="Gruppenarbeit" />
                                                        </v-radio-group>
                                                        <p v-if="workModeHasUnsavedGroups" class="text-body-2 mt-2">
                                                            Bitte speichere oder verwirf zuerst deine Änderungen an Gruppen oder Beurteilungen.
                                                        </p>
                                                        <p v-else-if="workDialogModeDraft && !workMetadataInitialValue" class="text-body-2 mt-2">
                                                            Nach dem Speichern kannst du die Gruppen im Reiter „Gruppen“ zuordnen.
                                                        </p>
                                                        <v-alert v-if="workMetadataError" class="mt-3" type="error" variant="tonal" role="alert">{{ workMetadataError }}</v-alert>
                                                    </v-card-text>
                                                    <v-card-actions class="flex-wrap justify-end">
                                                        <v-btn variant="text" min-height="44" :disabled="workMetadataSaving" @click="cancelDateWorkModeEditing">Abbrechen</v-btn>
                                                        <v-btn color="primary" variant="flat" min-height="44" :loading="workMetadataSaving"
                                                            :disabled="!canConfirmDateWorkMode" @click="confirmDateWorkModeEditing">Speichern</v-btn>
                                                    </v-card-actions>
                                                </v-card>
                                            </v-dialog>
                                            <v-btn-toggle v-else
                                                v-model="workDialogForm.is_group_work"
                                                data-testid="course-table-date-create-work-mode"
                                                color="primary"
                                                density="compact"
                                                mandatory
                                                variant="outlined"
                                                :disabled="workSaving">
                                                <v-btn :value="false">Einzelarbeit</v-btn>
                                                <v-btn :value="true">Gruppenarbeit</v-btn>
                                            </v-btn-toggle>
                                        </div>
                                    </div>
                                    <p v-if="workMetadataNotice" class="text-body-2 text-success mb-2" role="status">{{ workMetadataNotice }}</p>
                                    <div v-if="workDialogForm.id && !savedWorkDialogWork?.network_test" class="course-table-work-assessment-mode">
                                        <div class="text-caption text-medium-emphasis mb-2" id="date-work-assessment-mode-label">Beurteilung</div>
                                        <v-btn-toggle v-model="workDialogForm.automation_enabled" mandatory color="primary" variant="outlined"
                                            :disabled="workSaving || workExerciseBusy || assessmentLocked" aria-labelledby="date-work-assessment-mode-label" class="work-assessment-mode">
                                            <v-btn :value="false" prepend-icon="mdi-account-check-outline">Manuelle Beurteilung</v-btn>
                                            <v-btn :value="true" prepend-icon="mdi-brain">Automatische Beurteilung</v-btn>
                                        </v-btn-toggle>
                                        <div v-if="!workDialogForm.automation_enabled" class="text-caption text-medium-emphasis mt-2 mb-3">
                                            Beurteilungen direkt in Schooltool eintragen. Für eine Dropbox-Ordnerverknüpfung „Automatische Beurteilung“ wählen und speichern.
                                        </div>
                                        <div v-else-if="savedWorkDialogWork && !workAutomationEnabled(savedWorkDialogWork)"
                                            class="text-caption text-medium-emphasis mt-2 mb-3">
                                            Bitte speichern. Danach ist die Dropbox-Ordnerverknüpfung verfügbar.
                                        </div>
                                    </div>
                                    <WorkWorkflowOverview v-if="workDialogShowsWorkflow"
                                        class="mb-4" :work="savedWorkDialogWork" :course="selected_course"
                                        :date="workDialog.courseDate?.date || ''" :now="deadlineNow" :active="workDialog.open && workDialogTab === 'work'"
                                        :disabled="workSaving || workDeleting || workDialogTypeEditing || workDialogModeEditing
                                            || Boolean(savedWorkDialogWork.network_test && assessmentLocked)"
                                        :link-error="work_folder_errors[workDropboxKey(config?.user?.id, savedWorkDialogWork)]"
                                        :assessment="workDialogAssessment" :exercise-ready="workDialogExerciseReady" :check-progress="workHasProgress(savedWorkDialogWork)"
                                        compact-assessment
                                        :assessment-count="`${savedWorkDialogCompletion.completed} von ${savedWorkDialogCompletion.completed + savedWorkDialogCompletion.open} beurteilt`"
                                        :last-collection="workDialogLastCollection" :last-check="workDialogLastCheck"
                                        @link="openLink" @import="openImport" @saved="applySavedCourseWork({ data: $event })"
                                        @test-updated="courseWorkStore.updateNetworkTestSummary"
                                        @exercise-status="workDialogExerciseStatus = $event" @progress-checked="rememberWorkDialogCheck"
                                        @deadline-saved="applyExerciseDeadline" @check-busy="workSaving = $event" @busy="workExerciseBusy = $event">
                                    <template #secondary-actions>
                                        <WorkContextCopy :work="savedWorkDialogWork" :course="selected_course" :date="workDialog.courseDate?.date || ''" />
                                    </template>
                                    </WorkWorkflowOverview>
                                    <div v-else-if="savedWorkDialogWork && !dateWorkCreating && !dateHandshakeAwaitingLink
                                            && !workAutomationEnabled(workDialogForm)" class="d-flex flex-column align-start ga-2 mb-4">
                                        <div class="d-flex flex-wrap align-center ga-2">
                                            <v-btn variant="tonal" size="small" min-height="44" prepend-icon="mdi-pencil-outline"
                                                :disabled="assessmentLocked || workSaving || workDeleting || workDialogTypeEditing || workDialogModeEditing"
                                                @click="openDateWorkGrading">Beurteilungen erfassen</v-btn>
                                            <WorkSubmissionMethod standalone :work="savedWorkDialogWork" :date="workDialog.courseDate?.date || ''"
                                                :students="selected_course?.students_info"
                                                :disabled="workSaving || workDeleting || workExerciseBusy || workDialogTypeEditing || workDialogModeEditing"
                                                @saved="applySavedCourseWork({ data: $event })" />
                                            <WorkGradeVisibility mode="visibility" :work="savedWorkDialogWork"
                                                :disabled="assessmentLocked || workSaving || workDeleting || workDialogTypeEditing || workDialogModeEditing"
                                                @saved="applySavedCourseWork({ data: $event })" />
                                            <WorkContextCopy :work="savedWorkDialogWork" :course="selected_course" :date="workDialog.courseDate?.date || ''" />
                                            <WorkEvaluationPdf :work="savedWorkDialogWork" />
                                        </div>
                                        <details>
                                            <summary>Kursmitteilung</summary>
                                            <WorkGradeVisibility mode="notice" class="mt-2" :work="savedWorkDialogWork"
                                                :disabled="assessmentLocked || workSaving || workDeleting || workDialogTypeEditing || workDialogModeEditing"
                                                @saved="applySavedCourseWork({ data: $event })" />
                                        </details>
                                    </div>
                                    <WorkCreationProgress v-if="dateWorkCreating && !dateHandshakeAwaitingLink"
                                        class="mb-3" />
                                    <WorkCreationProgress v-else-if="dateHandshakeAwaitingLink && !dateHandshakeInlineStarted"
                                        class="mb-3" :step="1" status="waiting" with-dropbox />
                                    <v-btn v-if="dateHandshakeAwaitingLink && workDialogForm.id && !dateHandshakeInlineStarted"
                                        :disabled="workSaving" variant="tonal" @click="resumeDateHandshakeLink()">Lernmodul prüfen</v-btn>
                                    <WorkDropboxLink v-if="dateHandshakeAwaitingLink && workDialogForm.id" ref="creationLink" inline :course-id="selected_course?.id"
                                        @linked="dateHandshakeLinked" @link-saved="dateHandshakeLinkSaved" @defer="deferDateHandshakeLink" @closed="dateHandshakeInlineStarted = false" />
                                    <v-text-field v-if="workDialogForm.id && dateWorkRequiresMaximumPlus" v-model="workDialogForm.maximum_plus"
                                        label="Maximale Plusanzahl" type="text" inputmode="numeric" variant="outlined"
                                        hint="So viele Plus sind bei dieser Arbeit insgesamt möglich." persistent-hint
                                        :error-messages="dateWorkMaximumPlusError" :disabled="assessmentLocked || workSaving" />
                                    <v-textarea
                                        v-model="workDialogForm.description"
                                        label="Beschreibung"
                                        rows="3"
                                        maxlength="1024"
                                        :disabled="assessmentLocked || workSaving" />
                                </div>
                                <div
                                    v-if="!workDialogForm.is_group_work"
                                    data-testid="course-table-work-students-panel"
                                    v-show="workDialogTab === 'students'">
                                    <div
                                        v-if="individualWorkGradeRows.length"
                                        class="d-flex flex-column ga-2">
                                        <v-card
                                            v-for="row in individualWorkGradeRows"
                                            :key="`individual-work-grade-${row.studentId}`"
                                            class="pa-2"
                                            variant="outlined">
                                            <div class="course-table-work-group-grade-grid">
                                                <div>
                                                    <div class="course-table-work-grade-person text-body-2 font-weight-medium">{{ row.studentName }}</div>
                                                    <WorkEvaluationPdf :work="savedWorkDialogWork" :student-id="row.studentId" class="mt-2" />
                                                </div>
                                                <v-text-field
                                                    :model-value="row.comment"
                                                    density="compact"
                                                    hide-details
                                                    label="Kommentar"
                                                    :maxlength="2048"
                                                    variant="outlined"
                                                    :disabled="workSaving"
                                                    @update:model-value="setIndividualWorkStudentComment(row.studentId, $event)" />
                                                <div
                                                    v-if="availableWorkGradeInputMode === 'fixed'"
                                                    class="course-table-work-grade-choice-field">
                                                    <div class="text-caption text-medium-emphasis mb-1">Leistung</div>
                                                    <div class="d-flex flex-wrap ga-1">
                                                        <v-chip
                                                            v-for="item in availableWorkGradeItems"
                                                            :key="`individual-work-grade-${row.studentId}-${item.value}`"
                                                            size="small"
                                                            :class="{ 'course-table-sign-scale-option': courseWorkHasFixedSignScale(workDialogForm.type) }"
                                                            :title="item.title"
                                                            :variant="row.grade === item.value ? 'flat' : 'tonal'"
                                                            :color="row.grade === item.value ? 'success' : 'default'"
                                                            :disabled="workSaving"
                                                            @click="setIndividualWorkStudentGrade(
                                                                row.studentId,
                                                                toggledCourseWorkGrade(row.grade, item.value),
                                                            )">
                                                            {{ item.value }}
                                                        </v-chip>
                                                        <v-chip
                                                            v-if="courseWorkHasFixedSignScale(workDialogForm.type) && hasUnlistedGradeValue(row.grade, availableWorkGradeItems, specialGradeItemsForType(workDialogForm.type))"
                                                            size="small"
                                                            class="course-table-sign-scale-option"
                                                            variant="outlined"
                                                            color="secondary"
                                                            :title="String(row.grade)"
                                                            :data-testid="`course-table-individual-work-unlisted-grade-${row.studentId}`">
                                                            Aktuell: {{ row.grade }}
                                                        </v-chip>
                                                    </div>
                                                </div>
                                                <v-text-field
                                                    v-else-if="['free', 'plus', 'plus_minus', 'points'].includes(availableWorkGradeInputMode)"
                                                    :model-value="row.grade"
                                                    density="compact"
                                                    hide-details="auto"
                                                    :hint="gradeInputHint(availableWorkGradeInputMode, workDialogForm.type)"
                                                    :inputmode="availableWorkGradeInputMode === 'points' ? 'decimal' : undefined"
                                                    persistent-hint
                                                    :rules="[value => gradeInputValidation(value, availableWorkGradeInputMode, workDialogForm.type)]"
                                                    label="Leistung"
                                                    :maxlength="50"
                                                    variant="outlined"
                                                    :disabled="workSaving"
                                                    @update:model-value="setIndividualWorkStudentGrade(row.studentId, $event)" />
                                                <div v-else class="text-caption text-medium-emphasis">
                                                    Keine Bewertung vorgesehen.
                                                </div>
                                                <div v-if="specialGradeItemsForType(workDialogForm.type).length" class="d-flex flex-wrap ga-1 mt-2">
                                                    <v-chip
                                                        v-for="item in specialGradeItemsForType(workDialogForm.type)"
                                                        class="course-table-special-grade-chip"
                                                        :key="item.value"
                                                        size="small"
                                                        :variant="row.grade === item.value ? 'flat' : 'outlined'"
                                                        :color="row.grade === item.value ? 'primary' : undefined"
                                                        @click="setIndividualWorkStudentGrade(row.studentId, toggledCourseWorkGrade(row.grade, item.value))">
                                                        {{ item.title }}
                                                    </v-chip>
                                                </div>
                                            </div>
                                        </v-card>
                                    </div>
                                    <v-alert v-else type="info" variant="tonal" density="compact">
                                        Für diesen Kurs sind keine Schüler:innen vorhanden.
                                    </v-alert>
                                </div>
                                <div
                                    v-if="workDialogForm.is_group_work"
                                    data-testid="course-table-work-groups-panel"
                                    v-show="workDialogTab === 'groups'">
                                    <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                                        <div
                                            v-if="hasSavedRandomGroupConfiguration"
                                            class="d-flex align-center flex-wrap ga-1">
                                            <span class="text-body-2 font-weight-bold">Zufällige Gruppen</span>
                                            <v-chip color="primary" variant="tonal">
                                                {{ workDialogForm.group_size }} Mitglieder pro Gruppe
                                            </v-chip>
                                        </div>
                                        <v-btn
                                            v-else
                                            data-testid="course-table-date-random-groups"
                                            prepend-icon="mdi-shuffle-variant"
                                            variant="tonal"
                                            :disabled="workSaving || maxRandomGroupSize < 2"
                                            @click="openRandomGroupsDialog">
                                            Zufällige Gruppen
                                        </v-btn>
                                        <WorkGroupOverviewPdf :work="savedWorkDialogWork" :disabled="workSaving" />
                                        <v-btn
                                            v-if="hasUnassignedWorkGroupStudents"
                                            color="primary"
                                            prepend-icon="mdi-plus"
                                            variant="tonal"
                                            :disabled="workSaving"
                                            @click="addWorkDialogGroup">
                                            Neue Gruppe
                                        </v-btn>
                                        <span v-else class="text-body-2 font-weight-medium text-success">Alles Ok</span>
                                    </div>
                                    <v-card
                                        v-if="unassignedWorkGroupStudents.length"
                                        class="pa-3 mb-3"
                                        variant="outlined">
                                        <div class="d-flex align-center flex-wrap ga-2 mb-2">
                                            <strong class="text-body-2">Nicht zugeordnet</strong>
                                            <v-chip color="warning" size="x-small" variant="tonal">
                                                {{ unassignedWorkGroupStudents.length }} offen
                                            </v-chip>
                                        </div>
                                        <div v-if="workDialogGroups.length && !workSaving" class="text-body-2 mb-2">
                                            Ziehe einen Namen auf die gewünschte Gruppe.
                                        </div>
                                        <div class="d-flex flex-wrap ga-1">
                                            <v-chip
                                                v-for="student in unassignedWorkGroupStudents"
                                                :key="`unassigned-work-group-student-${student.value}`"
                                                class="course-table-work-group-student-chip"
                                                color="warning"
                                                size="small"
                                                variant="tonal"
                                                :disabled="workSaving"
                                                :draggable="!workSaving"
                                                @dragstart="startUnassignedWorkGroupStudentDrag($event, student.value)"
                                                @dragend="finishWorkGroupStudentDrag">
                                                {{ student.title }}
                                            </v-chip>
                                        </div>
                                    </v-card>
                                    <div v-if="workDialogGroups.length" class="d-flex flex-column ga-3">
                                        <v-card
                                            v-for="(group, groupIndex) in workDialogGroups"
                                            :key="`work-dialog-group-${groupIndex}`"
                                            :data-testid="`course-table-work-group-card-${groupIndex}`"
                                            variant="outlined"
                                            class="pa-3 course-table-work-group-card cursor-pointer"
                                            :class="{
                                                'course-table-work-group-card--drop-target':
                                                    workDialogStudentDrag.targetGroupIndex === groupIndex,
                                            }"
                                            role="button"
                                            tabindex="0"
                                            @click="openWorkDialogGroupDetails(groupIndex)"
                                            @keydown.enter.self.prevent="openWorkDialogGroupDetails(groupIndex)"
                                            @keydown.space.self.prevent="openWorkDialogGroupDetails(groupIndex)"
                                            @dragenter.prevent="setWorkGroupStudentDropTarget(groupIndex)"
                                            @dragover.prevent
                                            @drop.prevent="dropWorkGroupStudent(groupIndex)">
                                            <div class="d-flex align-center flex-wrap ga-2 mb-2">
                                                <strong class="text-body-2">{{ group.name || `Gruppe ${groupIndex + 1}` }}</strong>
                                                <v-chip size="x-small" variant="tonal">
                                                    {{ workGroupMemberCountTitle(group) }}
                                                </v-chip>
                                                <v-spacer />
                                                <v-date-input
                                                    v-if="workDialogGroupDateEditingIndex === groupIndex"
                                                    v-model="group.date"
                                                    v-model:menu="workDialogGroupDateMenuOpen"
                                                    class="course-table-work-group-date-input"
                                                    :data-testid="`course-table-date-work-group-date-input-${groupIndex}`"
                                                    density="compact"
                                                    hide-details
                                                    label="Gruppendatum"
                                                    variant="outlined"
                                                    :disabled="workSaving"
                                                    @click.stop
                                                    @update:menu="handleWorkDialogGroupDateMenu"
                                                    @update:model-value="applyWorkDialogGroupDate(groupIndex, $event)">
                                                    <template #day="{ item, props }">
                                                        <v-btn
                                                            v-bind="props"
                                                            :color="workDialogCourseDateKeys.includes(item.isoDate) ? 'primary' : props.color"
                                                            :variant="workDialogCourseDateKeys.includes(item.isoDate) && !item.isSelected ? 'tonal' : props.variant">
                                                            {{ item.localized }}
                                                        </v-btn>
                                                    </template>
                                                </v-date-input>
                                                <v-chip
                                                    v-else
                                                    :data-testid="`course-table-date-edit-work-group-date-${groupIndex}`"
                                                    color="primary"
                                                    prepend-icon="mdi-calendar-edit"
                                                    size="x-small"
                                                    variant="tonal"
                                                    :class="{ 'cursor-pointer': !workSaving }"
                                                    :disabled="workSaving"
                                                    @click.stop="beginWorkDialogGroupDateEditing(groupIndex)"
                                                    @keydown.enter.prevent="beginWorkDialogGroupDateEditing(groupIndex)"
                                                    @keydown.space.prevent="beginWorkDialogGroupDateEditing(groupIndex)">
                                                    {{ group.date ? formatDateShort(group.date) : 'Ohne Datum' }}
                                                </v-chip>
                                                <v-btn
                                                    v-if="group._is_new"
                                                    color="error"
                                                    density="compact"
                                                    icon="mdi-delete"
                                                    size="x-small"
                                                    title="Neue Gruppe entfernen"
                                                    variant="text"
                                                    :disabled="workSaving"
                                                    @click.stop="removeWorkDialogGroup(groupIndex)" />
                                                <v-icon size="18">mdi-chevron-right</v-icon>
                                            </div>
                                            <v-autocomplete
                                                v-if="group._is_new"
                                                v-model="group.student_ids"
                                                :items="workGroupStudentItems(groupIndex)"
                                                chips
                                                closable-chips
                                                density="compact"
                                                label="Schüler:innen"
                                                multiple
                                                variant="outlined"
                                                hint="Mindestens eine Person auswählen."
                                                no-data-text="Keine weiteren Schüler:innen verfügbar."
                                                persistent-hint
                                                :disabled="workSaving"
                                                @click.stop>
                                                <template #chip="{ item: internalItem }">
                                                    <v-chip
                                                        class="course-table-work-group-student-chip"
                                                        closable
                                                        :disabled="workSaving"
                                                        :draggable="!workSaving"
                                                        @click.stop
                                                        @dragstart.stop="startWorkGroupStudentDrag($event, groupIndex, internalItem.value)"
                                                        @dragend="finishWorkGroupStudentDrag"
                                                        @click:close="removeWorkGroupStudent(groupIndex, internalItem.value)">
                                                        {{ internalItem.title }}
                                                        <span
                                                            v-if="workGroupOverviewStudentGrade(group, internalItem.value)"
                                                            class="ml-1 font-weight-bold"
                                                            :aria-label="`Leistung: ${workGroupOverviewStudentGrade(group, internalItem.value)}`">
                                                            · {{ workGroupOverviewStudentGrade(group, internalItem.value) }}
                                                        </span>
                                                    </v-chip>
                                                </template>
                                            </v-autocomplete>
                                            <div v-else-if="workGroupStudentNames(group).length" class="d-flex flex-wrap ga-1">
                                                <v-chip
                                                    v-for="(studentNameValue, studentIndex) in workGroupStudentNames(group)"
                                                    :key="`${studentIndex}-${studentNameValue}`"
                                                    class="course-table-work-group-student-chip"
                                                    size="small"
                                                    color="primary"
                                                    closable
                                                    :disabled="workSaving"
                                                    :draggable="!workSaving"
                                                    variant="tonal"
                                                    @click.stop
                                                    @dragstart="startWorkGroupStudentDrag($event, groupIndex, group.student_ids[studentIndex])"
                                                    @dragend="finishWorkGroupStudentDrag"
                                                    @click:close="removeWorkGroupStudent(groupIndex, group.student_ids[studentIndex])">
                                                    {{ studentNameValue }}
                                                    <span
                                                        v-if="workGroupOverviewStudentGrade(group, group.student_ids[studentIndex])"
                                                        class="ml-1 font-weight-bold"
                                                        :aria-label="`Leistung: ${workGroupOverviewStudentGrade(group, group.student_ids[studentIndex])}`">
                                                        · {{ workGroupOverviewStudentGrade(group, group.student_ids[studentIndex]) }}
                                                    </span>
                                                </v-chip>
                                            </div>
                                            <div v-else class="text-caption text-medium-emphasis">Keine Schüler:innen zugeordnet.</div>
                                        </v-card>
                                    </div>
                                    <v-alert v-else type="info" variant="tonal" density="compact">
                                        Für diese Gruppenarbeit sind noch keine Gruppen definiert.
                                    </v-alert>
                                </div>
                            </div>
                            <div v-if="workDialogForm.id" class="d-flex flex-wrap justify-end ga-2 mt-4">
                                <v-btn
                                    variant="text"
                                    :disabled="workSaving || workDeleting || workExerciseBusy || workDialogTypeEditing || workDialogModeEditing"
                                    @click="cancelDateWorkEdit">
                                    Abbrechen
                                </v-btn>
                                <v-btn
                                    color="success"
                                    variant="flat"
                                    :loading="workSaving"
                                    :disabled="workDeleting || !canSaveDateWork"
                                    @click="saveDateWork">
                                    Speichern
                                </v-btn>
                            </div>
                        </div>
                    </section>
                </v-card-text>
                <v-card-actions v-if="!workDialogFormOpen">
                    <v-spacer />
                    <v-btn
                        color="primary"
                        :variant="v4Layout ? 'text' : 'flat'"
                        :disabled="workSaving || workDeleting || workExerciseBusy"
                        @click="closeWorkDialog">
                        Schließen
                    </v-btn>
                    <v-btn v-if="v4Layout" color="primary" variant="tonal" @click="startCreatingDateWork">
                        Arbeit hinzufügen
                    </v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>

        <v-dialog v-model="workDialogGroupDetails.open" persistent max-width="720">
            <v-card v-if="workDialogGroupDetailsGroup">
                <v-card-title class="d-flex align-center ga-2 text-subtitle-1 font-weight-bold">
                    <v-icon size="20">mdi-account-group</v-icon>
                    {{ workDialogGroupDetailsGroup.name || `Gruppe ${workDialogGroupDetails.groupIndex + 1}` }}
                </v-card-title>
                <v-divider />
                <v-card-text class="d-flex flex-column ga-4">
                    <v-autocomplete
                        data-testid="work-group-add-student"
                        :model-value="null"
                        :items="unassignedWorkGroupStudents"
                        label="Schüler:in zur Gruppe hinzufügen"
                        no-data-text="Keine nicht zugeordneten Schüler:innen verfügbar."
                        hint="Änderungen anschließend bei der Arbeit speichern."
                        persistent-hint
                        variant="outlined"
                        :disabled="workSaving"
                        @update:model-value="assignUnassignedWorkGroupStudent(workDialogGroupDetails.groupIndex, $event)" />
                    <v-textarea
                        v-model="workDialogGroupDetailsGroup.comment"
                        label="Beschreibung"
                        rows="3"
                        :counter="2048"
                        :maxlength="2048"
                        variant="outlined"
                        :disabled="workSaving" />
                    <div>
                        <div class="text-subtitle-2 font-weight-bold mb-2">Benotung</div>
                        <div
                            v-if="workGroupGradeRows(workDialogGroupDetailsGroup).length"
                            class="d-flex flex-column ga-2">
                            <v-card
                                v-for="row in workGroupGradeRows(workDialogGroupDetailsGroup)"
                                :key="`work-group-grade-${workDialogGroupDetails.groupIndex}-${row.studentId}`"
                                class="pa-2"
                                variant="outlined">
                                <div class="course-table-work-group-grade-grid">
                                    <div>
                                        <div class="course-table-work-grade-person text-body-2 font-weight-medium">{{ row.studentName }}</div>
                                        <WorkEvaluationPdf :work="savedWorkDialogWork" :student-id="row.studentId" class="mt-2" />
                                    </div>
                                    <v-text-field
                                        :model-value="row.comment"
                                        density="compact"
                                        hide-details
                                        label="Kommentar"
                                        :maxlength="2048"
                                        variant="outlined"
                                        :disabled="workSaving"
                                        @update:model-value="setWorkGroupStudentComment(workDialogGroupDetails.groupIndex, row.studentId, $event)" />
                                    <div
                                        v-if="availableWorkGradeInputMode === 'fixed'"
                                        class="course-table-work-grade-choice-field">
                                        <div class="text-caption text-medium-emphasis mb-1">Leistung</div>
                                        <div class="d-flex flex-wrap ga-1">
                                            <v-chip
                                                v-for="item in availableWorkGradeItems"
                                                :key="`group-work-grade-${workDialogGroupDetails.groupIndex}-${row.studentId}-${item.value}`"
                                                size="small"
                                                :class="{ 'course-table-sign-scale-option': courseWorkHasFixedSignScale(workDialogForm.type) }"
                                                :title="item.title"
                                                :variant="row.grade === item.value ? 'flat' : 'tonal'"
                                                :color="row.grade === item.value ? 'success' : 'default'"
                                                :disabled="workSaving"
                                                @click="setWorkGroupStudentGrade(
                                                    workDialogGroupDetails.groupIndex,
                                                    row.studentId,
                                                    toggledCourseWorkGrade(row.grade, item.value),
                                                )">
                                                {{ item.value }}
                                            </v-chip>
                                            <v-chip
                                                v-if="courseWorkHasFixedSignScale(workDialogForm.type) && hasUnlistedGradeValue(row.grade, availableWorkGradeItems, specialGradeItemsForType(workDialogForm.type))"
                                                size="small"
                                                class="course-table-sign-scale-option"
                                                variant="outlined"
                                                color="secondary"
                                                :title="String(row.grade)"
                                                :data-testid="`course-table-group-work-unlisted-grade-${row.studentId}`">
                                                Aktuell: {{ row.grade }}
                                            </v-chip>
                                        </div>
                                    </div>
                                    <v-text-field
                                        v-else-if="['free', 'plus', 'plus_minus', 'points'].includes(availableWorkGradeInputMode)"
                                        :model-value="row.grade"
                                        density="compact"
                                        hide-details="auto"
                                        :hint="gradeInputHint(availableWorkGradeInputMode, workDialogForm.type)"
                                        :inputmode="availableWorkGradeInputMode === 'points' ? 'decimal' : undefined"
                                        persistent-hint
                                        :rules="[value => gradeInputValidation(value, availableWorkGradeInputMode, workDialogForm.type)]"
                                        label="Leistung"
                                        :maxlength="50"
                                        variant="outlined"
                                        :disabled="workSaving"
                                        @update:model-value="setWorkGroupStudentGrade(workDialogGroupDetails.groupIndex, row.studentId, $event)" />
                                    <div v-else class="text-caption text-medium-emphasis">
                                        Keine Bewertung vorgesehen.
                                    </div>
                                    <div v-if="specialGradeItemsForType(workDialogForm.type).length" class="d-flex flex-wrap ga-1 mt-2">
                                        <v-chip
                                            v-for="item in specialGradeItemsForType(workDialogForm.type)"
                                            class="course-table-special-grade-chip"
                                            :key="item.value"
                                            size="small"
                                            :variant="row.grade === item.value ? 'flat' : 'outlined'"
                                            :color="row.grade === item.value ? 'primary' : undefined"
                                            @click="setWorkGroupStudentGrade(workDialogGroupDetails.groupIndex, row.studentId, toggledCourseWorkGrade(row.grade, item.value))">
                                            {{ item.title }}
                                        </v-chip>
                                    </div>
                                </div>
                            </v-card>
                        </div>
                        <div v-else class="text-body-2 text-medium-emphasis">
                            Dieser Gruppe sind keine Schüler:innen zugeordnet.
                        </div>
                    </div>
                </v-card-text>
                <v-divider />
                <v-card-actions>
                    <v-spacer />
                    <v-btn color="primary" variant="flat" :disabled="workSaving" @click="closeWorkDialogGroupDetails">
                        Schließen
                    </v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>

        <v-dialog v-model="randomGroupsDialog.open" persistent max-width="420">
            <v-card>
                <v-card-title class="text-subtitle-1 font-weight-bold">Zufällige Gruppen</v-card-title>
                <v-card-text>
                    <v-text-field
                        v-model.number="randomGroupsDialog.groupSize"
                        autofocus
                        data-testid="course-table-random-group-size"
                        type="number"
                        min="2"
                        :max="maxRandomGroupSize"
                        step="1"
                        label="Mitglieder pro Gruppe"
                        :hint="`Mindestens 2, höchstens ${maxRandomGroupSize} Mitglieder.`"
                        persistent-hint
                        @keydown.enter.prevent="confirmRandomGroupSize" />
                    <div v-if="randomGroupSizePreview" class="text-body-2 mt-3">
                        <span class="font-weight-bold">Gruppengrößen:</span>
                        {{ randomGroupSizePreview }}
                    </div>
                </v-card-text>
                <v-card-actions>
                    <v-spacer />
                    <v-btn variant="text" @click="closeRandomGroupsDialog">Abbrechen</v-btn>
                    <v-btn
                        color="primary"
                        variant="flat"
                        :disabled="!canConfirmRandomGroupSize"
                        @click="confirmRandomGroupSize">
                        Erstellen
                    </v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>

        <v-dialog v-model="deleteWorkDialog.open" persistent max-width="460">
            <v-card data-testid="work-delete-confirmation">
                <v-card-title class="text-subtitle-1 font-weight-bold">Arbeit löschen</v-card-title>
                <v-card-text>
                    Die Arbeit <strong>{{ deleteWorkLabel }}</strong> und ihre verknüpften Einträge wirklich löschen?
                    <div class="mt-2 text-caption">Sind alle Zuordnungen sicher, werden Prüfungsordner in Dropbox und Online-MC-Tests mit ihren Ergebnissen ebenfalls gelöscht. Sind Zuordnungen unklar oder gemeinsam genutzt oder kann Dropbox vor Beginn nicht geprüft werden, wird die Arbeit gelöscht und die Prüfungsordner und MC-Tests bleiben erhalten.</div>
                    <WorkCheckProgress v-if="workDeleteProgress" :state="workDeleteProgress" deletion />
                </v-card-text>
                <v-card-actions class="flex-wrap justify-end ga-2">
                    <v-btn data-testid="work-delete-cancel" :disabled="workDeleting" variant="text" min-height="44" @click="closeDeleteWorkDialog">Abbrechen</v-btn>
                    <v-btn data-testid="work-delete-confirm" color="error" :loading="workDeleting" :disabled="workDeleting || Boolean(assessmentActivity(deleteWorkDialog.work))" variant="flat" min-height="44" @click="confirmDeleteDateWork">
                        Endgültig löschen
                    </v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>

        <v-dialog v-model="bulkAttendanceDialog.open" persistent max-width="460">
            <v-card>
                <v-card-title class="text-subtitle-1 font-weight-bold">
                    {{ bulkAttendanceDialog.present === null ? 'Anwesenheitsspalte zurücksetzen' : 'Anwesenheit setzen' }}
                </v-card-title>
                <v-card-text>
                    Alle Schüler:innen für
                    <strong>{{ bulkAttendanceCourseDateTitle }}</strong>
                    als
                    <strong>{{ bulkAttendanceDialog.present === null ? 'ungeprüft' : bulkAttendanceDialog.present ? 'anwesend' : 'abwesend' }}</strong>
                    markieren?
                    <div v-if="bulkAttendanceDialog.present === null" class="mt-2">
                        Nur die Anwesenheitseinträge und der Anwesenheitsprüfstatus dieses Termins werden zurückgesetzt.
                    </div>
                </v-card-text>
                <v-card-actions>
                    <v-spacer />
                    <v-btn
                        :disabled="bulkAttendanceSaving"
                        variant="text"
                        @click="closeBulkAttendanceDialog">
                        Abbrechen
                    </v-btn>
                    <v-btn
                        :color="bulkAttendanceDialog.present === null ? 'primary' : bulkAttendanceDialog.present ? 'success' : 'error'"
                        :loading="bulkAttendanceSaving"
                        variant="flat"
                        @click="confirmBulkAttendance">
                        {{ bulkAttendanceDialog.present === null ? 'Zurücksetzen' : 'Bestätigen' }}
                    </v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>

    </div>

    <template v-if="selected_course">
        <v-dialog v-model="entryDialog.open" persistent max-width="860"
            @after-leave="restoreEntryDialogFocus">
            <v-card>
                <v-card-title class="text-subtitle-1 font-weight-bold d-flex align-center ga-2">
                    <v-icon size="20">mdi-format-list-bulleted</v-icon>
                    <template v-if="entryDialog.undatedCreation">Neuer Eintrag</template>
                    <template v-else>
                        {{ entryDialog.earlyWarnings ? 'Frühwarnungen' : entryDialog.standaloneEntry ? 'Eintrag' : entryDialog.withoutColumn ? 'Einträge ohne Unterrichtsspalte' : 'Einträge' }}
                        <v-chip v-if="!entryCreationStudent" size="x-small" color="primary" variant="tonal">{{ cellEntries.length }}</v-chip>
                    </template>
                </v-card-title>
                <v-divider />
                <v-card-text class="d-flex flex-column ga-3">
                    <div class="d-flex flex-wrap align-center ga-3 text-body-2" data-testid="course-table-entry-dialog-meta">
                        <div><strong>Schüler:in:</strong> {{ studentName(entryDialog.student) }}</div>
                        <div v-if="!entryCreationStudent && !entryDialog.withoutColumn"><strong>Termin:</strong> {{ compactCourseDateTitle(entryDialog.courseDate) }}</div>
                        <div v-else-if="entryDialog.standaloneEntry?.entry.date"><strong>Datum:</strong> {{ formatDateShort(entryDialog.standaloneEntry.entry.date, { year: 'numeric' }) }}</div>
                        <div
                            v-if="!entryCreationStudent && attendanceVisible && isAttendanceToggleable(entryDialog.courseDate)"
                            class="d-flex flex-wrap align-center ga-1"
                            role="group"
                            aria-label="Anwesenheit auswählen">
                            <strong class="mr-1">Anwesenheit:</strong>
                            <v-chip
                                v-if="studentAttendanceState(entryDialog.student, entryDialog.courseDate) !== null"
                                class="font-weight-bold mr-2"
                                :color="isStudentPresentForCourseDate(entryDialog.student, entryDialog.courseDate) ? 'success' : 'error'"
                                data-testid="course-table-entry-attendance-status"
                                :prepend-icon="isStudentPresentForCourseDate(entryDialog.student, entryDialog.courseDate) ? 'mdi-check-circle' : 'mdi-close-circle'"
                                role="status"
                                size="small"
                                variant="flat">
                                Aktuell {{ isStudentPresentForCourseDate(entryDialog.student, entryDialog.courseDate)
                                    ? 'anwesend'
                                    : 'abwesend' }}
                            </v-chip>
                            <span class="text-caption text-medium-emphasis mr-1">Ändern:</span>
                            <v-btn
                                color="success"
                                density="compact"
                                prepend-icon="mdi-check"
                                size="small"
                                :variant="studentAttendanceState(entryDialog.student, entryDialog.courseDate) === true ? 'flat' : 'outlined'"
                                :aria-pressed="studentAttendanceState(entryDialog.student, entryDialog.courseDate) === true"
                                :disabled="isAttendanceCellSaving(entryDialog.student, entryDialog.courseDate)"
                                @click="setEntryDialogAttendance(true)">
                                Anwesend
                            </v-btn>
                            <v-btn
                                color="error"
                                density="compact"
                                prepend-icon="mdi-close"
                                size="small"
                                :variant="studentAttendanceState(entryDialog.student, entryDialog.courseDate) === false ? 'flat' : 'outlined'"
                                :aria-pressed="studentAttendanceState(entryDialog.student, entryDialog.courseDate) === false"
                                :disabled="isAttendanceCellSaving(entryDialog.student, entryDialog.courseDate)"
                                @click="setEntryDialogAttendance(false)">
                                Abwesend
                            </v-btn>
                            <v-btn
                                density="compact"
                                size="small"
                                :variant="studentAttendanceState(entryDialog.student, entryDialog.courseDate) === null ? 'flat' : 'outlined'"
                                :aria-pressed="studentAttendanceState(entryDialog.student, entryDialog.courseDate) === null"
                                :disabled="isAttendanceCellSaving(entryDialog.student, entryDialog.courseDate)"
                                @click="setEntryDialogAttendance(null)">
                                Ungeprüft
                            </v-btn>
                        </div>
                    </div>

                    <section v-if="entryDialog.standaloneEntry?.source === 'evaluation'" data-testid="course-table-category-evaluation">
                        <strong>{{ entryDialog.standaloneEntry.entry.category_name }}</strong>
                        <div>{{ Number(entryDialog.standaloneEntry.entry.semester) === 3 ? 'Gesamtjahr' : `Semester ${entryDialog.standaloneEntry.entry.semester}` }}</div>
                        <div>Bewertung: {{ entryDialog.standaloneEntry.entry.value }}</div>
                    </section>
                    <section v-else-if="!entryDialog.undatedCreation && (!entryCreationStudent || entryDialog.standaloneEntry)">
                        <div v-if="!entryDialog.withoutColumn" class="text-caption font-weight-bold text-medium-emphasis mb-2">Vorhandene Einträge</div>
                        <div v-if="cellEntries.length" class="course-table-cell-entry-list" data-testid="course-table-cell-entry-list">
                            <div
                                v-for="entry in visibleCellEntries"
                                :key="entry.uid"
                                class="course-table-cell-entry course-table-cell-entry--selectable"
                                :class="{
                                    'course-table-cell-entry--selected': selectedCellEntryUid === entry.uid,
                                }"
                                :data-testid="`course-table-cell-entry-card-${entry.uid}`"
                                :aria-expanded="entryDialog.withoutColumn ? undefined : isCellEntryExpanded(entry)"
                                :role="entryDialog.withoutColumn || isCellEntryExpanded(entry) ? undefined : 'button'"
                                :tabindex="entryDialog.withoutColumn || isCellEntryExpanded(entry) ? undefined : 0"
                                @click="toggleCellEntry(entry)"
                                @keydown.enter.self.prevent="toggleCellEntry(entry)"
                                @keydown.space.self.prevent="toggleCellEntry(entry)">
                                <div
                                    class="course-table-cell-entry-summary d-flex align-center flex-wrap ga-2">
                                    <v-chip size="x-small" :color="cellEntryColor(entry)" variant="tonal">
                                        {{ cellEntryKindLabel(entry) }}
                                    </v-chip>
                                    <strong class="text-body-2">{{ cellEntryTypeLabel(entry) }}</strong>
                                    <v-chip v-if="entryShowsEduflow(entry)" size="x-small" variant="outlined">
                                        edu.FLOW
                                    </v-chip>
                                    <span v-if="entryDialog.withoutColumn" class="text-caption text-medium-emphasis">
                                        {{ formatDateShort(entry.date, { year: 'numeric' }) || 'Ohne Datum' }}
                                    </span>
                                    <v-chip
                                        v-if="entryExpectsProperty(entry)"
                                        class="course-table-cell-entry-main-grade"
                                        size="large"
                                        color="success"
                                        variant="tonal">
                                        {{ entry.effective_grade || entry.grade || 'offen' }}
                                    </v-chip>
                                    <v-chip v-if="entry.source === 'course_work'" size="x-small" color="info" variant="outlined">
                                        Aus Arbeit
                                    </v-chip>
                                    <v-chip
                                        v-if="entry.source === 'course_work' && courseWorkForCellEntry(entry)"
                                        size="x-small"
                                        :color="courseWorkForCellEntry(entry).is_group_work ? 'deep-purple' : 'primary'"
                                        :prepend-icon="courseWorkForCellEntry(entry).is_group_work ? 'mdi-account-group' : 'mdi-account-outline'"
                                        variant="tonal">
                                        {{ courseWorkEntryModeTitle(entry) }}
                                    </v-chip>
                                    <span class="ml-auto" @click.stop @keydown.stop>
                                        <v-btn
                                            v-if="entryDialog.withoutColumn && canModifyCellEntry(entry) && !isCellEntryExpanded(entry)"
                                            aria-label="Eintrag bearbeiten"
                                            title="Eintrag bearbeiten"
                                            color="primary"
                                            density="compact"
                                            icon="mdi-pencil"
                                            size="small"
                                            variant="text"
                                            :disabled="entrySaving || entryDeleting"
                                            @click.stop="selectCellEntry(entry)" />
                                        <v-btn
                                            v-if="!entryCreationStudent && canTransferCellEntry(entry)"
                                            color="primary"
                                            size="small"
                                            variant="text"
                                            prepend-icon="mdi-content-copy"
                                            :disabled="entrySaving || entryDeleting || entryNotificationSending || entryTransferSaving || Boolean(courseWorkEntrySavingUid)"
                                            :data-testid="`course-table-transfer-entry-${entry.uid}`"
                                            title="Gespeicherten Eintrag auf weitere Schüler:innen übertragen"
                                            @click.stop="startEntryTransfer(entry)">Auf weitere übertragen</v-btn>
                                        <v-btn
                                            v-if="!entryCreationStudent"
                                            :aria-label="canModifyCellEntry(entry) ? 'Eintrag löschen' : 'Eintrag kann hier nicht gelöscht werden'"
                                            color="error"
                                            :data-testid="`course-table-cell-delete-entry-${entry.uid}`"
                                            density="compact"
                                            icon="mdi-delete"
                                            size="small"
                                            :title="canModifyCellEntry(entry)
                                                ? 'Eintrag löschen'
                                                : 'Einträge aus Arbeiten können nur über die Arbeit gelöscht werden.'"
                                            variant="text"
                                            :disabled="!canModifyCellEntry(entry) || entryDeleting"
                                            @click.stop="openDeleteEntryDialog(entry)" />
                                    </span>
                                </div>
                                <div
                                    v-if="entry.source === 'course_work' && courseWorkEntryPeriod(entry)"
                                    class="d-flex flex-wrap ga-3 mt-2 text-caption text-medium-emphasis"
                                    :data-testid="`course-table-cell-entry-work-period-${entry.uid}`">
                                    <div v-if="courseWorkEntryPeriod(entry).isSameDate">
                                        <strong>Beginn/Abgabefrist:</strong> {{ courseWorkEntryPeriod(entry).finishDateTitle }}
                                    </div>
                                    <div v-else>
                                        <strong>Beginn:</strong> {{ courseWorkEntryPeriod(entry).startDateTitle }}
                                    </div>
                                    <div
                                        v-if="!courseWorkEntryPeriod(entry).isSameDate && courseWorkEntryPeriod(entry).finishDateTitle">
                                        <strong>Abgabefrist:</strong> {{ courseWorkEntryPeriod(entry).finishDateTitle }}
                                    </div>
                                    <div
                                        v-if="!courseWorkEntryPeriod(entry).isSameDate && courseWorkEntryPeriod(entry).durationLabel">
                                        <strong>Dauer:</strong> {{ courseWorkEntryPeriod(entry).durationLabel }}
                                    </div>
                                </div>
                                <div
                                    v-if="!courseWorkEntryHasImportedPdfFeedback(entry) && cellEntryListComment(entry)"
                                    class="course-table-cell-entry-list-comment d-flex align-start ga-1 mt-2 text-caption text-medium-emphasis">
                                    <v-icon icon="mdi-comment-text-outline" size="14" class="mt-1" />
                                    <span>{{ cellEntryListComment(entry) }}</span>
                                </div>
                                <WorkEvaluationPdf
                                    v-if="entry.source === 'course_work'"
                                    :work="courseWorkForCellEntry(entry)"
                                    :student-id="registeredEntryStudentId || ''"
                                    class="mt-2" />
                                <div v-if="entry.source === 'course_work'" class="mt-2">
                                    <WorkDispatchStatus :work="courseWorkForCellEntry(entry)" :student-id="registeredEntryStudentId || ''" show-result-time />
                                </div>
                                <div
                                    v-if="isCellEntryExpanded(entry) && entry.source === 'course_work' && courseWorkForCellEntry(entry)"
                                    class="course-table-cell-work-entry mt-3"
                                    :data-testid="`course-table-cell-work-entry-${entry.uid}`"
                                    @click.stop>
                                    <div class="course-table-cell-work-info-grid">
                                        <div>
                                            <div class="text-caption text-medium-emphasis">Titel</div>
                                            <div class="text-body-2 font-weight-bold">
                                                {{ courseWorkForCellEntry(entry).title || 'Ohne Titel' }}
                                            </div>
                                        </div>
                                        <div>
                                            <div class="text-caption text-medium-emphasis">Datum</div>
                                            <div class="text-body-2">{{ courseWorkEntryDateTitle(entry) }}</div>
                                        </div>
                                        <div>
                                            <div class="text-caption text-medium-emphasis">Modus</div>
                                            <div class="text-body-2">{{ courseWorkEntryModeTitle(entry) }}</div>
                                        </div>
                                        <div v-if="courseWorkForCellEntry(entry).is_group_work">
                                            <div class="text-caption text-medium-emphasis">Zuordnung</div>
                                            <div class="text-body-2">{{ courseWorkEntryAssignmentTitle(entry) }}</div>
                                            <div
                                                v-if="courseWorkEntryOtherGroupMembers(entry).length"
                                                class="mt-2">
                                                <div class="text-caption text-medium-emphasis">Weitere Gruppenmitglieder</div>
                                                <div class="d-flex flex-wrap ga-1 mt-1">
                                                    <v-tooltip
                                                        v-for="member in courseWorkEntryOtherGroupMembers(entry)"
                                                        :key="member.id"
                                                        content-class="course-table-group-member-tooltip"
                                                        location="top"
                                                        :max-width="360"
                                                        :open-delay="200">
                                                        <template #activator="{ props }">
                                                            <v-chip
                                                                v-bind="props"
                                                                class="course-table-group-member-chip"
                                                                size="x-small"
                                                                variant="tonal">
                                                                {{ member.name }}
                                                            </v-chip>
                                                        </template>
                                                        <div class="course-table-group-member-tooltip-name">
                                                            {{ member.name }}
                                                        </div>
                                                        <div class="course-table-group-member-tooltip-grade">
                                                            <span>Note</span>
                                                            <strong>{{ member.grade || 'Keine Note' }}</strong>
                                                        </div>
                                                        <div class="course-table-group-member-tooltip-comment">
                                                            <span>Kommentar</span>
                                                            <div>{{ member.comment || 'Kein Kommentar' }}</div>
                                                        </div>
                                                    </v-tooltip>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <div v-if="courseWorkForCellEntry(entry).description" class="mt-3">
                                        <div class="text-caption text-medium-emphasis">Beschreibung der Arbeit</div>
                                        <div class="text-body-2 course-table-cell-work-description">
                                            {{ courseWorkForCellEntry(entry).description }}
                                        </div>
                                    </div>
                                    <v-divider class="my-3" />
                                    <div class="course-table-cell-work-heading d-flex align-center flex-wrap ga-2 mb-2">
                                        <div class="text-subtitle-2 font-weight-bold">Bewertung für diese:n Schüler:in</div>
                                        <WorkImportActions v-if="!entryCreationStudent" :work="courseWorkForCellEntry(entry)" :disabled="Boolean(courseWorkEntrySavingUid || assessmentActivity(courseWorkForCellEntry(entry)))" @open="openImport" @link="openLink" />
                                    </div>
                                    <div class="course-table-cell-work-entry-fields">
                                        <v-textarea
                                            :model-value="courseWorkEntryDraft(entry).comment"
                                            auto-grow
                                            :data-testid="`course-table-cell-work-comment-${entry.uid}`"
                                            density="compact"
                                            hide-details
                                            label="Kommentar"
                                            :maxlength="1024"
                                            max-rows="4"
                                            rows="2"
                                            variant="outlined"
                                            :disabled="Boolean(courseWorkEntrySavingUid)"
                                            @update:model-value="updateCourseWorkEntryDraft(entry, 'comment', $event)" />
                                        <div
                                            v-if="courseWorkEntryGradeInputMode(entry) === 'fixed'"
                                            :data-testid="`course-table-cell-work-grade-${entry.uid}`"
                                            class="course-table-work-grade-choice-field">
                                            <div class="text-caption text-medium-emphasis mb-1">Bewertung</div>
                                            <div class="d-flex flex-wrap ga-1">
                                                <v-chip
                                                    v-for="item in courseWorkEntryGradeItems(entry)"
                                                    :key="`cell-work-grade-${entry.uid}-${item.value}`"
                                                    size="small"
                                                    :class="{ 'course-table-sign-scale-option': courseWorkHasFixedSignScale(courseWorkForCellEntry(entry)?.type) }"
                                                    :title="item.title"
                                                    :variant="courseWorkEntryDraft(entry).grade === item.value ? 'flat' : 'tonal'"
                                                    :color="courseWorkEntryDraft(entry).grade === item.value ? 'success' : 'default'"
                                                    :disabled="Boolean(courseWorkEntrySavingUid)"
                                                    @click="updateCourseWorkEntryDraft(
                                                        entry,
                                                        'grade',
                                                        toggledCourseWorkGrade(courseWorkEntryDraft(entry).grade, item.value),
                                                    )">
                                                    {{ item.value }}
                                                </v-chip>
                                                <v-chip
                                                    v-if="courseWorkHasFixedSignScale(courseWorkForCellEntry(entry)?.type) && hasUnlistedGradeValue(courseWorkEntryDraft(entry).grade, courseWorkEntryGradeItems(entry), specialGradeItemsForType(courseWorkForCellEntry(entry)?.type))"
                                                    size="small"
                                                    class="course-table-sign-scale-option"
                                                    variant="outlined"
                                                    color="secondary"
                                                    :title="String(courseWorkEntryDraft(entry).grade)"
                                                    :data-testid="`course-table-cell-work-unlisted-grade-${entry.uid}`">
                                                    Aktuell: {{ courseWorkEntryDraft(entry).grade }}
                                                </v-chip>
                                            </div>
                                        </div>
                                        <v-text-field
                                            v-else-if="['free', 'plus', 'plus_minus', 'points'].includes(courseWorkEntryGradeInputMode(entry))"
                                            :model-value="courseWorkEntryDraft(entry).grade"
                                            clearable
                                            :data-testid="`course-table-cell-work-grade-${entry.uid}`"
                                            density="compact"
                                            hide-details="auto"
                                            :hint="gradeInputHint(courseWorkEntryGradeInputMode(entry), courseWorkForCellEntry(entry)?.type)"
                                            :inputmode="courseWorkEntryGradeInputMode(entry) === 'points' ? 'decimal' : undefined"
                                            persistent-hint
                                            :rules="[value => gradeInputValidation(value, courseWorkEntryGradeInputMode(entry), courseWorkForCellEntry(entry)?.type)]"
                                            label="Bewertung"
                                            :maxlength="50"
                                            variant="outlined"
                                            :disabled="Boolean(courseWorkEntrySavingUid)"
                                            @update:model-value="updateCourseWorkEntryDraft(entry, 'grade', $event)" />
                                        <div v-else class="text-caption text-medium-emphasis align-self-center">
                                            Für diesen Eintragstyp ist keine Bewertung vorgesehen.
                                        </div>
                                        <div v-if="specialGradeItemsForType(courseWorkForCellEntry(entry)?.type).length" class="d-flex flex-wrap ga-1 mt-2">
                                            <v-chip
                                                v-for="item in specialGradeItemsForType(courseWorkForCellEntry(entry)?.type)"
                                                class="course-table-special-grade-chip"
                                                :key="item.value"
                                                size="small"
                                                :variant="courseWorkEntryDraft(entry).grade === item.value ? 'flat' : 'outlined'"
                                                :color="courseWorkEntryDraft(entry).grade === item.value ? 'primary' : undefined"
                                                @click="updateCourseWorkEntryDraft(entry, 'grade', toggledCourseWorkGrade(courseWorkEntryDraft(entry).grade, item.value))">
                                                {{ item.title }}
                                            </v-chip>
                                        </div>
                                    </div>
                                    <div class="d-flex align-center flex-wrap ga-2 mt-3">
                                        <WorkEvaluationPdf
                                            :work="courseWorkForCellEntry(entry)"
                                            :student-id="registeredEntryStudentId || ''" />
                                        <v-btn
                                            v-if="!entryCreationStudent"
                                            :data-testid="`course-table-cell-work-open-${entry.uid}`"
                                            prepend-icon="mdi-arrow-right-circle-outline"
                                            variant="tonal"
                                            :disabled="Boolean(courseWorkEntrySavingUid)"
                                            @click="openCourseWorkFromCellEntry(entry)">
                                            Zur Arbeit
                                        </v-btn>
                                        <v-spacer />
                                        <v-btn
                                            variant="text"
                                            :disabled="Boolean(courseWorkEntrySavingUid)"
                                            @click="entryCreationStudent ? closeEntryDialog() : toggleCellEntry(entry)">
                                            {{ entryCreationStudent ? 'Schließen' : 'Abbrechen' }}
                                        </v-btn>
                                        <v-btn
                                            color="success"
                                            :data-testid="`course-table-cell-work-save-${entry.uid}`"
                                            prepend-icon="mdi-content-save"
                                            variant="flat"
                                            :loading="courseWorkEntrySavingUid === entry.uid"
                                            :disabled="Boolean(courseWorkEntrySavingUid || assessmentActivity(courseWorkForCellEntry(entry))) || !courseWorkEntryHasChanges(entry)"
                                            @click="saveCourseWorkCellEntry(entry)">
                                            Bewertung speichern
                                        </v-btn>
                                    </div>
                                </div>
                                <div
                                    v-if="entryFormOpen && entryForm.uid === entry.uid"
                                    class="course-table-cell-entry-form mt-3"
                                    :data-testid="`course-table-cell-entry-edit-form-${entry.uid}`"
                                    @click.stop>
                                    <div class="text-subtitle-2 font-weight-bold mb-3">Eintrag bearbeiten</div>
                                    <div class="text-caption text-medium-emphasis mb-1">Typ</div>
                                    <div class="mb-3" data-testid="course-table-cell-entry-edit-type">
                                        <v-chip size="small" :color="cellEntryColor(entry)" variant="tonal">
                                            {{ cellEntryTypeLabel(entry) }}
                                        </v-chip>
                                    </div>

                                    <v-text-field
                                        v-if="entryDialog.withoutColumn"
                                        v-model="entryForm.date"
                                        label="Datum"
                                        type="date"
                                        :disabled="entrySaving" />

                                    <template v-if="selectedEntryTypeCategory === 'Benotung'">
                                        <div class="text-caption text-medium-emphasis mb-1">Note</div>
                                        <div v-if="availableEntryGrades.length" class="d-flex flex-wrap ga-1 mb-3" data-testid="course-table-edit-entry-grades">
                                            <v-btn
                                                v-for="item in availableEntryGrades"
                                                :key="item.value"
                                                size="small"
                                                :class="{ 'course-table-sign-scale-option': entryHasFixedSignScale }"
                                                :title="entryHasFixedSignScale ? item.title : undefined"
                                                :variant="entryForm.grade === item.value ? 'flat' : 'tonal'"
                                                :color="entryForm.grade === item.value ? 'success' : 'default'"
                                                @click="entryForm.grade = entryForm.grade === item.value ? '' : item.value">
                                                {{ item.title }}
                                            </v-btn>
                                            <v-chip
                                                v-if="entryForm.id && entryHasFixedSignScale && hasUnlistedGradeValue(entryForm.grade, availableEntryGrades, specialGradeItemsForType(entryForm.type))"
                                                size="small"
                                                class="course-table-sign-scale-option"
                                                variant="outlined"
                                                color="secondary"
                                                :title="String(entryForm.grade)"
                                                data-testid="course-table-entry-unlisted-grade">
                                                Aktuell: {{ entryForm.grade }}
                                            </v-chip>
                                        </div>
                                        <v-text-field
                                            v-else-if="['free', 'plus', 'plus_minus', 'points'].includes(availableEntryGradeInputMode)"
                                            v-model="entryForm.grade"
                                            label="Wert"
                                            :maxlength="50"
                                            :hint="gradeInputHint(availableEntryGradeInputMode, entryForm.type)"
                                            :inputmode="availableEntryGradeInputMode === 'points' ? 'decimal' : undefined"
                                            persistent-hint
                                            :rules="[value => gradeInputValidation(value, availableEntryGradeInputMode, entryForm.type)]" />
                                        <div v-else class="text-caption text-medium-emphasis mb-3">Keine Bewertung vorgesehen.</div>
                                <div v-if="specialGradeItemsForType(entryForm.type).length" class="d-flex flex-wrap ga-1 mt-2">
                                    <v-chip
                                        v-for="item in specialGradeItemsForType(entryForm.type)"
                                        class="course-table-special-grade-chip"
                                        :key="item.value"
                                        size="small"
                                        :variant="entryForm.grade === item.value ? 'flat' : 'outlined'"
                                        :color="entryForm.grade === item.value ? 'primary' : undefined"
                                        @click="entryForm.grade = toggledCourseWorkGrade(entryForm.grade, item.value)">
                                        {{ item.title }}
                                    </v-chip>
                                </div>
                                        <div v-if="specialGradeItemsForType(entryForm.type).length" class="d-flex flex-wrap ga-1 mt-2">
                                            <v-chip
                                                v-for="item in specialGradeItemsForType(entryForm.type)"
                                                class="course-table-special-grade-chip"
                                                :key="item.value"
                                                size="small"
                                                :variant="entryForm.grade === item.value ? 'flat' : 'outlined'"
                                                :color="entryForm.grade === item.value ? 'primary' : undefined"
                                                @click="entryForm.grade = toggledCourseWorkGrade(entryForm.grade, item.value)">
                                                {{ item.title }}
                                            </v-chip>
                                        </div>
                                    </template>

                                    <v-textarea
                                        v-model="entryForm.description"
                                        label="Beschreibung"
                                        rows="2"
                                        :counter="1024"
                                        :maxlength="1024" />

                                    <div v-if="sokratesEntryKind" class="mb-3">
                                        <p v-if="warningEntryCreatedAt" class="mb-2 text-body-2 text-medium-emphasis">
                                            Angelegt am {{ formatNotificationDateTime(warningEntryCreatedAt, 'Europe/Vienna') }} Uhr
                                        </p>
                                        <v-btn v-if="warningPdfReadyEntryId === entry.id"
                                            :href="sokratesPdfUrl(entry.id)" height="44" variant="tonal" prepend-icon="mdi-file-pdf-box">
                                            Original-PDF herunterladen
                                        </v-btn>
                                        <v-file-input v-else v-model="entryForm.sokratesPdf"
                                            label="Original-PDF hochladen (optional)"
                                            accept=".pdf,application/pdf" :disabled="entrySaving || warningPdfLoading" />
                                    </div>

                                    <v-alert v-if="!entryNotificationAllowed(entry)" type="info" variant="tonal" density="compact"
                                        class="mb-4" role="status" data-testid="course-table-waiting-for-warning-pdf">
                                        Warten auf PDF-Datei
                                        <v-btn size="small" variant="text" :loading="warningPdfLoading"
                                            @click="loadSokratesPdfStatus(entry)">PDF-Status prüfen</v-btn>
                                    </v-alert>
                                    <section
                                        v-else-if="entryCanUseEduflow(entry) || entryHasNotificationWorkflow(entry)"
                                        class="course-table-entry-notifications mb-4"
                                        :data-testid="`course-table-entry-notifications-${entry.id}`">
                                        <v-divider class="mb-3" />
                                        <div class="d-flex align-center ga-2 mb-2">
                                            <v-icon icon="mdi-email-check-outline" color="primary" size="20" />
                                            <div class="text-subtitle-2 font-weight-bold">Verständigungen</div>
                                            <v-spacer />
                                            <v-btn
                                                v-if="entryHasNotificationWorkflow(entry)"
                                                icon="mdi-refresh"
                                                size="x-small"
                                                variant="text"
                                                title="Status aktualisieren"
                                                :loading="entryNotificationLoading"
                                                :disabled="entryNotificationSending"
                                                @click="loadEntryNotificationRecipients(entry)" />
                                        </div>
                                        <v-checkbox
                                            v-if="entryCanUseEduflow(entry)"
                                            :model-value="entryForm.eduflowInfo ?? true"
                                            label="edu.FLOW"
                                            color="primary"
                                            density="compact"
                                            hide-details
                                            :disabled="entrySaving"
                                            @update:model-value="entryForm.eduflowInfo = $event" />
                                        <template v-if="sokratesEntryKind && entryCanUseEduflow(entry) && entryForm.eduflowInfo !== false">
                                            <EduflowWarningDispatch v-if="warningEduflowRecipients"
                                                class="mt-2"
                                                :recipients="warningEduflowRecipients"
                                                :warning="sokratesEntryKind"
                                                :student="studentName(entryDialog.student)"
                                                :student-account-id="registeredEntryStudentId"
                                                :student-class="studentClassValue(entryDialog.student)"
                                                :course="selected_course"
                                                :date="warningPdfReadyDate"
                                                :pdf-url="sokratesPdfUrl(entry.id)"
                                                :disabled="entrySaving || warningPdfLoading" />
                                            <v-btn v-else variant="text" height="44" :loading="warningPdfLoading"
                                                @click="loadSokratesPdfStatus(entry)">edu.FLOW-Empfänger laden</v-btn>
                                        </template>
                                        <template v-if="entryHasNotificationWorkflow(entry)">
                                            <div class="text-caption text-medium-emphasis mb-2">
                                                Alle verfügbaren Personen sind standardmäßig ausgewählt.
                                            </div>

                                            <v-progress-linear v-if="entryNotificationLoading" indeterminate color="primary" class="mb-3" />
                                            <v-alert
                                                v-else-if="!entryNotificationRecipients.length"
                                                type="warning"
                                                variant="tonal"
                                                density="compact">
                                                Es wurden keine Empfänger:innen gefunden.
                                            </v-alert>
                                            <div v-else class="d-flex flex-column ga-1">
                                                <div
                                                    v-for="recipient in entryNotificationRecipients"
                                                    :key="recipient.key"
                                                    class="d-flex align-start ga-2">
                                                    <v-checkbox
                                                        v-model="selectedEntryNotificationRecipientKeys"
                                                        class="flex-grow-1"
                                                        :value="recipient.key"
                                                        multiple
                                                        color="primary"
                                                        density="compact"
                                                        hide-details
                                                        :disabled="!recipient.available || Boolean(recipient.informed_at) || entryNotificationSending">
                                                        <template #label>
                                                            <div class="course-table-entry-notification-label py-1">
                                                                <div class="d-flex align-center flex-wrap ga-2">
                                                                    <strong>{{ recipient.group_label }}</strong>
                                                                    <span>{{ recipient.recipient_label }}</span>
                                                                    <span v-if="recipient.email" class="text-medium-emphasis">{{ recipient.email }}</span>
                                                                </div>
                                                                <div class="d-flex align-center flex-wrap ga-1 mt-1">
                                                                    <v-chip
                                                                        v-if="recipient.informed_at"
                                                                        size="x-small"
                                                                        color="info"
                                                                        variant="tonal">
                                                                        Informiert: {{ formatNotificationDateTime(recipient.informed_at) }}
                                                                    </v-chip>
                                                                    <v-chip v-else size="x-small" variant="tonal">
                                                                        Noch nicht informiert
                                                                    </v-chip>
                                                                    <v-chip
                                                                        v-if="recipient.opened_at"
                                                                        size="x-small"
                                                                        color="success"
                                                                        variant="tonal">
                                                                        E-Mail-Bild abgerufen: {{ formatNotificationDateTime(recipient.opened_at) }}
                                                                    </v-chip>
                                                                    <v-chip
                                                                        v-if="recipient.confirmed_at"
                                                                        size="x-small"
                                                                    color="success"
                                                                    variant="tonal">
                                                                    {{ notificationConfirmationLabel(recipient) }}:
                                                                    {{ formatNotificationDateTime(recipient.confirmed_at) }}
                                                                    </v-chip>
                                                                    <v-chip
                                                                        v-else-if="recipient.informed_at"
                                                                        size="x-small"
                                                                        color="warning"
                                                                        variant="tonal">
                                                                        Noch nicht bestätigt
                                                                    </v-chip>
                                                                </div>
                                                            </div>
                                                    </template>
                                                </v-checkbox>
                                                <v-btn
                                                    v-if="recipient.notification_id && recipient.informed_at && !recipient.confirmed_at"
                                                    class="mt-2"
                                                    color="success"
                                                    prepend-icon="mdi-check"
                                                    size="x-small"
                                                    variant="tonal"
                                                    :loading="entryNotificationConfirmingId === recipient.notification_id"
                                                    :disabled="entryNotificationSending || (
                                                        entryNotificationConfirmingId !== null
                                                        && entryNotificationConfirmingId !== recipient.notification_id
                                                    )"
                                                    @click="confirmEntryNotificationManually(entry, recipient)">
                                                    Manuell bestätigen
                                                </v-btn>
                                            </div>
                                        </div>

                                        <div class="d-flex justify-end mt-2">
                                            <v-btn
                                                color="primary"
                                                prepend-icon="mdi-email-send-outline"
                                                variant="tonal"
                                                :loading="entryNotificationSending"
                                                :disabled="entryNotificationLoading || !selectedEntryNotificationRecipientKeys.length"
                                                @click="sendEntryNotificationEmails(entry)">
                                                Per E-Mail informieren
                                            </v-btn>
                                        </div>
                                        </template>
                                    </section>

                                    <div class="d-flex align-center ga-2">
                                        <v-spacer />
                                        <v-btn variant="text" :disabled="entrySaving" @click="entryDialog.standaloneEntry ? closeEntryDialog() : toggleCellEntry(entry)">
                                            {{ entryDialog.standaloneEntry ? 'Schließen' : 'Abbrechen' }}
                                        </v-btn>
                                        <v-btn
                                            color="success"
                                            variant="flat"
                                            :loading="entrySaving"
                                            :disabled="!canSaveCellEntry || entryNotificationLoading"
                                            @click="saveCellEntry">
                                            Speichern
                                        </v-btn>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <v-alert v-else type="info" variant="tonal" density="compact">
                            {{ entryDialog.withoutColumn ? 'Keine Einträge ohne Unterrichtsspalte.' : 'In dieser Zelle sind noch keine Einträge vorhanden.' }}
                        </v-alert>
                    </section>

                    <v-divider v-if="!entryCreationStudent && !entryDialog.withoutColumn && !entryForm.id" />

                    <section v-if="(!entryDialog.withoutColumn || entryDialog.undatedCreation
                        || (entryDialog.earlyWarnings && canAddStudentWarning(entryDialog.student)))
                        && !entryForm.id && !entryDialog.standaloneEntry">
                        <div v-if="!entryCreationStudent && !entryDialog.earlyWarnings && !entryDialog.undatedCreation"
                            class="text-caption font-weight-bold text-medium-emphasis mb-2">Mögliche Aktionen</div>
                        <v-btn
                            v-if="!entryFormOpen && !selectedCellEntryUid"
                            data-testid="course-table-cell-add-entry"
                            color="primary"
                            prepend-icon="mdi-plus"
                            variant="tonal"
                            :disabled="!canCreateCellEntry"
                            @click="startNewCellEntry">
                            {{ entryDialog.earlyWarnings ? 'Neue Frühwarnung hinzufügen' : 'Neuen Eintrag hinzufügen' }}
                        </v-btn>

                        <v-alert v-if="!registeredEntryStudentId" type="warning" variant="tonal" density="compact" class="mt-2">
                            Für importierte Schüler:innen ohne Benutzerkonto können keine Einträge angelegt werden.
                        </v-alert>
                        <v-alert v-else-if="!availableEntryTypes.length" type="warning" variant="tonal" density="compact" class="mt-2">
                            Für dieses Fach sind keine Eintragstypen konfiguriert.
                        </v-alert>

                        <div v-if="entryFormOpen" class="course-table-cell-entry-form" data-testid="course-table-cell-entry-form">
                            <div v-if="!entryDialog.undatedCreation" class="text-subtitle-2 font-weight-bold mb-3">
                                {{ entryDialog.earlyWarnings ? 'Frühwarnung anlegen' : 'Neuen Eintrag anlegen' }}
                            </div>
                            <v-text-field
                                v-if="entryCreationStudent || entryDialog.earlyWarnings"
                                v-model="entryCreationDate"
                                :label="sokratesEntryKind || entryDialog.earlyWarnings ? 'Stichtag' : 'Datum'"
                                type="date"
                                required
                                :disabled="entrySaving" />
                            <div class="text-caption text-medium-emphasis mb-1">Typ</div>
                            <div class="course-table-entry-type-rows mb-3">
                                <div
                                    v-for="group in visibleEntryTypeGroups"
                                    :key="group.category"
                                    class="course-table-entry-type-row"
                                    :data-category="group.category">
                                    <div class="course-table-entry-type-category">{{ group.category }}</div>
                                    <div class="d-flex flex-wrap ga-1">
                                        <v-btn
                                            v-for="item in group.items"
                                            :key="item.value"
                                            size="small"
                                            :variant="entryForm.type === item.value ? 'flat' : 'tonal'"
                                            :color="entryTypeCategoryColor(group.category)"
                                            @click="selectCellEntryType(item.value)">
                                            {{ item.title }}
                                        </v-btn>
                                    </div>
                                </div>
                            </div>

                            <SokratesWarningCopy
                                v-if="isSokratesEarlyWarningCreation"
                                :warning="sokratesEntryKind"
                                :entry-type="entryForm.type"
                                :student="entryDialog.student"
                                :student-account-id="registeredEntryStudentId"
                                :student-class="studentClassValue(entryDialog.student)"
                                :course="selected_course"
                                :date="normalizeDateKey(entryDialog.courseDate?.date ?? entryCreationDate) || ''"
                                :disabled="entrySaving" />

                            <template v-if="selectedEntryTypeCategory === 'Benotung'">
                                <div class="text-caption text-medium-emphasis mb-1">Note</div>
                                <div v-if="availableEntryGrades.length" class="d-flex flex-wrap ga-1 mb-3" data-testid="course-table-new-entry-grades">
                                    <v-btn
                                        v-for="item in availableEntryGrades"
                                        :key="item.value"
                                        size="small"
                                        :class="{ 'course-table-sign-scale-option': entryHasFixedSignScale }"
                                        :title="entryHasFixedSignScale ? item.title : undefined"
                                        :variant="entryForm.grade === item.value ? 'flat' : 'tonal'"
                                        :color="entryForm.grade === item.value ? 'success' : 'default'"
                                        @click="entryForm.grade = entryForm.grade === item.value ? '' : item.value">
                                        {{ item.title }}
                                    </v-btn>
                                </div>
                                <v-text-field
                                    v-else-if="['free', 'plus', 'plus_minus', 'points'].includes(availableEntryGradeInputMode)"
                                    v-model="entryForm.grade"
                                    label="Wert"
                                    :maxlength="50"
                                    :hint="gradeInputHint(availableEntryGradeInputMode, entryForm.type)"
                                    :inputmode="availableEntryGradeInputMode === 'points' ? 'decimal' : undefined"
                                    persistent-hint
                                    :rules="[value => gradeInputValidation(value, availableEntryGradeInputMode, entryForm.type)]" />
                                <div v-else class="text-caption text-medium-emphasis mb-3">Keine Bewertung vorgesehen.</div>
                                <div v-if="entryHasFixedSignScale && entrySpecialGradeItems.length" class="d-flex flex-wrap ga-1 mt-2 mb-3" data-testid="course-table-new-entry-special-grades">
                                    <v-chip
                                        v-for="item in entrySpecialGradeItems"
                                        :key="`new-entry-special-${item.value}`"
                                        class="course-table-special-grade-chip"
                                        size="small"
                                        :variant="entryForm.grade === item.value ? 'flat' : 'outlined'"
                                        :color="entryForm.grade === item.value ? 'primary' : undefined"
                                        @click="entryForm.grade = toggledCourseWorkGrade(entryForm.grade, item.value)">
                                        {{ item.title }}
                                    </v-chip>
                                </div>
                            </template>

                            <v-textarea
                                v-model="entryForm.description"
                                label="Beschreibung"
                                rows="2"
                                :counter="1024"
                                :maxlength="1024" />

                            <v-file-input
                                v-if="isSokratesEarlyWarningCreation"
                                v-model="entryForm.sokratesPdf"
                                label="Original-PDF (optional)"
                                accept=".pdf,application/pdf"
                                :disabled="entrySaving" />

                            <div class="d-flex justify-end ga-2">
                                <v-btn variant="text" :disabled="entrySaving"
                                    @click="abortCellEntryCreation">Abbrechen</v-btn>
                                <v-btn
                                    color="success"
                                    variant="flat"
                                    :loading="entrySaving"
                                    :disabled="!canSaveCellEntry"
                                    @click="saveCellEntry">
                                    Speichern
                                </v-btn>
                            </div>
                        </div>
                    </section>
                </v-card-text>
                <v-card-actions v-if="!entryFormOpen && !selectedCellEntryUid">
                    <v-spacer />
                    <v-btn
                        variant="flat"
                        color="primary"
                        :disabled="entrySaving || Boolean(courseWorkEntrySavingUid)"
                        @click="closeEntryDialog">
                        Schließen
                    </v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>
    </template>

    <template v-if="selected_course && !entryCreationStudent">
        <v-dialog v-model="deleteEntryDialog.open" persistent max-width="460">
            <v-card>
                <v-card-title class="text-subtitle-1 font-weight-bold">Eintrag löschen</v-card-title>
                <v-card-text>
                    Den Eintrag <strong>{{ deleteEntryLabel }}</strong>
                    <template v-if="entryDialog.withoutColumn && deleteEntryDialog.entry?.date">
                        vom {{ formatDateShort(deleteEntryDialog.entry.date, { year: 'numeric' }) }}
                    </template>
                    wirklich löschen?
                </v-card-text>
                <v-card-actions>
                    <v-spacer />
                    <v-btn :disabled="entryDeleting" variant="text" @click="closeDeleteEntryDialog">Abbrechen</v-btn>
                    <v-btn
                        color="error"
                        :loading="entryDeleting"
                        variant="flat"
                        @click="confirmDeleteCellEntry">
                        Löschen
                    </v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>
        <v-dialog v-model="cancellationDialog.open" persistent max-width="440" data-testid="course-date-cancellation-dialog">
            <v-card>
                <v-card-title>Unterricht entfällt</v-card-title>
                <div class="px-4 text-body-2 text-medium-emphasis">{{ compactCourseDateTitle(cancellationDialog.courseDate) }}</div>
                <v-card-text>
                    <div v-if="v4Layout" class="course-table-cancellation-details text-body-2 mb-3"
                        data-testid="course-date-cancellation-details">
                        <div v-for="line in cancellationHourTimeLines(cancellationDialog.courseDate)" :key="line">{{ line }}</div>
                        <div v-if="!cancellationHours(cancellationDialog.courseDate).length">Keine Stunden hinterlegt</div>
                        <div v-if="isFreeCourseDate(cancellationDialog.courseDate)" class="text-caption">
                            {{ freeCourseDateReason(cancellationDialog.courseDate) }}
                        </div>
                    </div>
                    <v-checkbox v-for="hour in cancellationHours(cancellationDialog.courseDate)" :key="hour"
                        v-model="cancellationDialog.hours" :value="hour"
                        :label="cancellationHourLabel(hour)"
                        :disabled="cancellationSaving || cancellationDialog.courseDate?.status?.includes('free')"
                        hide-details :data-testid="`cancelled-hour-${hour}`" />
                    <div v-if="cancellationError" role="alert" class="text-error mt-2">{{ cancellationError }}</div>
                </v-card-text>
                <v-card-actions>
                    <v-spacer />
                    <v-btn :disabled="cancellationSaving" @click="cancellationDialog.open = false">Abbrechen</v-btn>
                    <v-btn color="primary" :loading="cancellationSaving" :disabled="cancellationSaving"
                        data-testid="course-date-cancellation-save" @click="saveCancellation">Speichern</v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>
        <CourseStudentNotes ref="studentNotes" :course="selected_course"
            :table-identity-details="{ birthDetails: v4Layout, lastLogin: v4Layout }"
            :allow-undated-entry="v4Layout && tableView === 'entries' && !entryTransfer"
            profile-mode
            :active-semester="activeSemester"
            :semester-two-start-date="semesterTwoStartDate"
            :profile-performance="studentProfilePerformance"
            :student-presence-percentage="studentPresencePercentage"
            :can-open-performance-entries="tableView === 'entries' && !entryTransfer"
            @create-undated-entry="openUndatedEntryCreation"
            @load-performance="ensureStudentProfilePerformance"
            @open-performance-entry="openStudentProfilePerformanceEntry" />
        <WorkQueueProgress v-for="work in backgroundAssessmentWorks" :key="work.id" :work="work"
            :user-id="config?.user?.id" monitor-only />
    </template>
</template>

<script>
import { comparePersonNames } from '@/helpers/personNames'
import { defineAsyncComponent, useTemplateRef, watchPostEffect } from 'vue'
import { assessmentDeductionComment, assessmentWrongQuestions } from '@/helpers/assessmentDeductions'
import { loadCourseGradingReport } from '@/helpers/courseGradingReport'
import { downloadEvaluation, update as updateCourseWork } from '@/actions/App/Http/Controllers/Admin/Teaching/CourseWorkController'
import CourseStudentNotes from './CourseStudentNotes.vue'
import CourseGamesRow from './CourseGamesRow.vue'
import CourseDateCellAction from './CourseDateCellAction.vue'
import CourseStudentIndicators from './CourseStudentIndicators.vue'
import { earlyWarningKind, earlyWarningsByStudent } from './earlyWarningStorage'
import CourseStudentPerformance from './CourseStudentPerformance.vue'
import axios from 'axios'
import { mapWritableState } from 'pinia'
import { courseOverviewPdf } from '@/actions/App/Http/Controllers/Admin/Teaching/TeachingCourseController'
import { studentLoginDates } from '@/actions/App/Http/Controllers/Admin/Teaching/TeachingCourseController'
import { sokratesPdf, sokratesPdfStatus } from '@/routes/teaching/course-student-entries'
import { setCurriculumFileVisibility as curriculumFileVisibility } from '@/actions/App/Http/Controllers/Admin/Teaching/CourseDateController'
import { applicationDate, parseLocalDate, formatViennaDateTime, scheduledWorkIconColor, viennaDateTime, workDeadlineExpired, workDeadlineColor } from '@/helpers/date'
import { currentAssessmentRecord } from '@/helpers/workAssessmentTimes'
import { isInTeachingSemester, teachingCourseMatchesSchoolyear, teachingPerformanceDateScope } from '@/helpers/teachingSemester'
import { requiresWorkMaximumPlus, workMaximumPlusError } from '@/helpers/teachingWorkMaximum'
import { hasFixedSignScale, hasUnlistedGradeValue, teachingSignScaleItems } from '@/helpers/teachingSignScale'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useCourseBehaviourEntryStore } from '@/stores/admin/teaching/CourseBehaviourEntryStore'
import { useCourseDateStore } from '@/stores/admin/teaching/CourseDateStore'
import { useSchoolHourStore } from '@/stores/admin/teaching/SchoolHourStore'
import { webuntisStoff } from '@/routes/admin/teaching'
import { watchQueuedWebUntisTransfer } from '@/helpers/webUntisTransfer'
import WebUntisOnlineStatus from './WebUntisOnlineStatus.vue'
import WebUntisOpenLessons from '../../webuntis/WebUntisOpenLessons.vue'
import WebUntisStatusIcon from '../../webuntis/WebUntisStatusIcon.vue'
import { activeCourseDateHours, courseDateHours, cancelledCourseDateHours, isCourseDateHourCancelled } from '@/helpers/courseDateHours'
import { useCourseStore } from '@/stores/admin/teaching/CourseStore'
import { useCourseStudentEntryStore } from '@/stores/admin/teaching/CourseStudentEntryStore'
import { index as categoryEvaluationsIndex } from '@/actions/App/Http/Controllers/Admin/Teaching/CourseStudentCategoryEvaluationController'
import { useCourseWorkStore } from '@/stores/admin/teaching/CourseWorkStore'
import { useCurriculumStore } from '@/stores/admin/teaching/CurriculumStore'
import { useTeachingStore } from '@/stores/admin/teaching/TeachingStore'
import { useNotificationStore } from '@/stores/spa/NotificationStore'
import WorkEvaluationImport from './WorkEvaluationImport.vue'
import WorkImportActions from './WorkImportActions.vue'
import WorkExerciseExport from './WorkExerciseExport.vue'
import WorkCheckProgress from './WorkCheckProgress.vue'
import WorkDropboxLink from './WorkDropboxLink.vue'
import WorkTitleEditor from './WorkTitleEditor.vue'
import { canEditWorkTitle } from '@/helpers/workTitlePermission'
import WorkCreationModule from './WorkCreationModule.vue'
import { clearWorkCreation, pendingWorkCreation, workCreationRequest } from '@/helpers/workCreationReceipt'
import { assessmentActivityLabel, forgetAssessmentRun, workAssessmentActivity } from '@/helpers/workAssessmentRun'
import WorkQueueProgress from './WorkQueueProgress.vue'
import WorkWorkflowOverview from './WorkWorkflowOverview.vue'
import WorkSubmissionMethod from './WorkSubmissionMethod.vue'
import WorkGradeVisibility from './WorkGradeVisibility.vue'
import WorkCompletionToggle from './WorkCompletionToggle.vue'
import WorkCreationProgress from './WorkCreationProgress.vue'
import WorkSimulationBadge from './WorkSimulationBadge.vue'
import { manualWorkStatusLabel, workCompletedLabel, workForProgressDate, workHasProgress, workLastCollectionRunAt, workManualCompletionFields, workWorkflowProgress } from '@/helpers/workProgress'
import WorkContextCopy from './WorkContextCopy.vue'
import SokratesWarningCopy from './SokratesWarningCopy.vue'
import EduflowWarningDispatch from './EduflowWarningDispatch.vue'
import WorkEvaluationPdf from './WorkEvaluationPdf.vue'
import WorkGroupOverviewPdf from './WorkGroupOverviewPdf.vue'
import WorkDispatchLog from './WorkDispatchLog.vue'
import WorkDispatchStatus from './WorkDispatchStatus.vue'
import WorkCellStatus from './WorkCellStatus.vue'
import WorkFinalDeadline from './WorkFinalDeadline.vue'
import { attendanceChecked, attendancePercentage, attendanceState } from '@/helpers/courseAttendance'
import { workAutomationEnabled, workUsesDropboxAssessment } from '@/helpers/workAutomation'
import { workCellPendingStatuses } from '@/helpers/workCellStatus'
import { networkTestStatusLabel } from '@/pages/admin/teachingTools/networkTestDisplay'
import { loadWorkFolderOverview, workDropboxKey, workDropboxStates, workExerciseCheck } from '@/helpers/workDropbox'
import { isInitialWork, showWorkAssessedStatus, teachingWorksVisible, visibleTeachingEntries, workConnectionLabel, workNeedsPreparation, workPreparationLabel } from '@/helpers/workOverview'

const tableMarkingColors = new Set(['blue', 'green', 'orange', 'purple', 'red'])
const courseDateViews = [
    { view: 'entries', label: 'Tabelle', icon: 'mdi-table-large' },
    { view: 'attendance', label: 'Anwesenheiten', icon: 'mdi-account-check' },
]
const ItsRichTextEditor = defineAsyncComponent(() => import('@/components/ItsRichTextEditor.vue'))
const defaultStudentColumnDisplay = { progress: true, email: false, birthDetails: false, lastLogin: false }
const CurriculumPdfPreview = defineAsyncComponent(() => import('@/pages/admin/teaching/curricula/CurriculumPdfPreview.vue'))
const courseContentAllowedTags = new Set([
    'b', 'blockquote', 'br', 'code', 'del', 'div', 'em', 'h1', 'h2', 'h3', 'hr', 'i', 'li', 'ol', 'p', 'pre',
    's', 'strike', 'strong', 'sub', 'sup', 'u', 'ul',
])
const courseContentBlockedTags = new Set([
    'button', 'embed', 'form', 'iframe', 'input', 'link', 'math', 'meta', 'object', 'script', 'select', 'style',
    'svg', 'textarea',
])

function courseTableEntry(entry, source) {
    return {
        ...entry,
        kind: source === 'assessment' ? 'assessment' : entry.kind || 'behaviour',
        uid: `${source}-${entry.id}`,
    }
}

export default {
    setup(props) {
        const scroll = useTemplateRef('courseTableScroll')
        watchPostEffect((onCleanup) => {
            const container = scroll.value
            if (!props.v4Layout || !container || typeof ResizeObserver === 'undefined') return

            const table = container.querySelector('.course-table')
            const header = table.querySelector('.course-table-title-row')
            const columns = header.children
            const labels = columns[0]
            let lastSnappedOffset = container.scrollLeft
            let snapTimer
            let snapHighlight
            const highlightSnap = () => {
                if (container.classList.contains('course-table-scroll--dragging')) return
                const offset = container.scrollLeft
                if (Math.abs(offset - lastSnappedOffset) < 1) return

                const edge = labels.getBoundingClientRect().right
                const snapped = Array.from(columns).slice(1)
                    .some(column => Math.abs(column.getBoundingClientRect().left - edge) < 1)
                if (!snapped) return

                lastSnappedOffset = offset
                snapHighlight?.cancel()
                const restingShadow = getComputedStyle(labels).boxShadow
                snapHighlight = labels.animate([
                    { boxShadow: `inset -3px 0 #205576, ${restingShadow}` },
                    { boxShadow: restingShadow },
                ], {
                    duration: 360,
                    easing: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'steps(1, end)' : 'ease-out',
                })
            }
            const queueSnapHighlight = () => {
                // Treat a burst of touchpad events as one scroll, even if the browser reports several stops.
                clearTimeout(snapTimer)
                snapTimer = setTimeout(highlightSnap, 100)
            }
            container.addEventListener('scroll', queueSnapHighlight, { passive: true })
            container.addEventListener('pointerup', queueSnapHighlight)
            const updateScrollBounds = () => {
                const fixedWidth = labels.getBoundingClientRect().width
                const available = container.clientWidth - fixedWidth
                const { right, width } = table.getBoundingClientRect()
                let endGap = 0
                // Allow the last group of whole dates to align with the fixed column.
                if (width > container.clientWidth) {
                    for (let index = columns.length - 1; index > 0; index--) {
                        const remaining = right - columns[index].getBoundingClientRect().left
                        if (remaining > available) break
                        endGap = available - remaining
                    }
                }
                container.style.scrollPaddingLeft = `${fixedWidth}px`
                table.style.marginRight = `${endGap}px`
            }
            // Individual dates can change width without changing the table's total width.
            const sizes = new ResizeObserver(updateScrollBounds)
            const observeColumns = () => {
                sizes.disconnect()
                sizes.observe(container)
                for (const column of columns) sizes.observe(column)
            }
            const dates = new MutationObserver(observeColumns)
            dates.observe(header, { childList: true })
            observeColumns()
            updateScrollBounds()
            onCleanup(() => {
                container.removeEventListener('scroll', queueSnapHighlight)
                container.removeEventListener('pointerup', queueSnapHighlight)
                clearTimeout(snapTimer)
                snapHighlight?.cancel()
                dates.disconnect()
                sizes.disconnect()
                container.style.removeProperty('scroll-padding-left')
                table.style.removeProperty('margin-right')
            })
        })
    },

    components: { ItsRichTextEditor, WebUntisOnlineStatus, WebUntisOpenLessons, WebUntisStatusIcon, CourseStudentNotes, CourseGamesRow, CourseDateCellAction, CourseStudentIndicators, CourseStudentPerformance, CurriculumPdfPreview, WorkEvaluationImport, WorkImportActions, WorkExerciseExport, WorkCheckProgress, WorkDropboxLink, WorkTitleEditor, WorkCreationModule, WorkWorkflowOverview, WorkSubmissionMethod, WorkGradeVisibility, WorkCompletionToggle, WorkQueueProgress, WorkCreationProgress, WorkSimulationBadge, WorkContextCopy, WorkEvaluationPdf, WorkGroupOverviewPdf, WorkDispatchLog, WorkDispatchStatus, WorkCellStatus, WorkFinalDeadline, SokratesWarningCopy, EduflowWarningDispatch },

    emits: ['update:activeSemester', 'change-view', 'manage-curriculum', 'entry-created', 'entry-creation-closed'],

    props: {
        v4Layout: Boolean,
        viewSwitchDisabled: Boolean,
        entryCreationStudent: {
            type: Object,
            default: null,
        },
        initialStudentEntry: { type: Object, default: null },
        activeSemester: {
            type: Number,
            default: 3,
            validator: (value) => [1, 2, 3].includes(value),
        },
        semesterTwoStartDate: {
            type: String,
            default: null,
        },
        view: {
            type: String,
            default: 'entries',
            validator: (value) => ['attendance', 'entries'].includes(value),
        },
    },

    data() {
        return {
            assignmentGradingReport: null,
            studentColumnDisplay: { ...defaultStudentColumnDisplay },
            studentTableIdentityResult: null,
            studentTableIdentityRequestId: 0,
            profileEvaluations: [],
            profileEvaluationsCourseId: null,
            profileGradingReport: null,
            profileGradingReportKey: null,
            profileGradingReportInputs: null,
            profilePerformanceLoading: false,
            profilePerformanceLoadFailed: false,
            profilePerformanceJob: null,
            profilePerformanceRequestId: 0,
            entryCreationDate: '',
            courseTableDrag: null,
            courseTableDragClickPending: false,
            hoveredCourseDateColumnKey: null,
            courseDateViewAnchorKey: null,
            openCourseDateMenuKey: null,
            deadlineNow: Date.now(),
            deadlineClockInterval: null,
            assessmentQuestionDetails: {},
            assessmentQuestionRequests: {},
            work_folder_errors: {},
            bulkAttendanceDialog: {
                courseDate: null,
                open: false,
                present: true,
            },
            bulkAttendanceSaving: false,
            cancellationDialog: { open: false, courseDate: null, hours: [] },
            cancellationSaving: false,
            cancellationError: '',
            behaviourEntryStore: null,
            courseDateStore: null,
            courseStore: null,
            curriculumDialog: {
                courseDate: null,
                curriculum: null,
                loading: false,
                open: false,
            },
            curriculumDialogRequestId: 0,
            curriculumDialogTrigger: null,
            curriculumFileError: '',
            curriculumFilePending: null,
            curriculumFilePreview: null,
            curriculumStore: null,
            curriculumUnitActionKey: null,
            courseEntriesRequestPromise: null,
            courseTableDataCourseId: null,
            courseTableDataErrorId: null,
            courseTableDataRequestCourseId: null,
            courseTableDataRequestPromise: null,
            courseWorkStore: null,
            courseWorkEntryDrafts: {},
            courseWorkEntrySavingUid: null,
            courseWorksRequestPromise: null,
            contentDialog: {
                content: '',
                courseDate: null,
                open: false,
            },
            contentSaving: false,
            contentSavingToWebUntis: false,
            deleteEntryDialog: {
                entry: null,
                open: false,
            },
            deleteWorkDialog: {
                open: false,
                work: null,
            },
            entryDialog: {
                courseDate: null,
                open: false,
                student: null,
            },
            entryDialogFocus: null,
            entryProfileReturn: null,
            entryForm: {
                description: '',
                doneDate: null,
                eduflowInfo: null,
                grade: '',
                id: null,
                kind: 'assessment',
                dueDate: null,
                sokratesPdf: null,
                type: '',
                uid: null,
            },
            entryFormOpen: false,
            entryDeleting: false,
            entrySaving: false,
            entryTransfer: null,
            entryTransferSaving: false,
            entryTransferError: '',
            entryTransferDisposed: false,
            entryStore: null,
            entryNotificationConfirmingId: null,
            entryNotificationLoading: false,
            entryNotificationRequestId: 0,
            entryNotificationRecipients: [],
            entryNotificationSending: false,
            warningPdfReadyEntryId: null,
            warningPdfReadyDate: null,
            warningEntryCreatedAt: null,
            warningEduflowRecipients: null,
            warningPdfLoading: false,
            warningPdfTimer: null,
            warningPdfRequestId: 0,
            selectedCellEntryUid: null,
            selectedEntryNotificationRecipientKeys: [],
            randomGroupsDialog: {
                groupSize: 2,
                open: false,
            },
            savingAttendanceCells: {},
            attendanceCycleCells: {},
            tableView: 'entries',
            hoveredCourseWorkTimelineKeys: [],
            workDeleting: false,
            workDeleteProgress: null,
            workDialog: {
                courseDate: null,
                open: false,
            },
            workDialogExerciseStatus: null,
            dateCreationReady: false,
            dateWorkCreating: false,
            dateHandshakePendingCreation: null,
            dateHandshakeAwaitingLink: false,
            dateHandshakeInlineStarted: false,
            dateHandshakeNotice: '',
            workDialogProgressCheck: null,
            workDialogDateEditing: false,
            workDialogExpectedFinalDeadline: null,
            workDialogDeadlineConflict: null,
            workDialogForm: {
                maximum_plus: null,
                date_for_all_groups: '',
                description: '',
                finish_until_date: '',
                finish_until_time: '',
                groups: [],
                group_size: null,
                id: null,
                is_group_work: false,
                is_random_groups: false,
                status: [],
                teaching_course_id: null,
                title: '',
                type: '',
            },
            workDialogFormOpen: false,
            workDialogDirect: false,
            workDialogTrigger: null,
            workDialogGradingSnapshot: null,
            workDialogGroupDetails: {
                groupIndex: null,
                open: false,
            },
            workDialogGroupDateEditingIndex: null,
            workDialogGroupDateMenuOpen: false,
            workDialogModeDraft: false,
            workDialogModeEditing: false,
            workDialogStudentDrag: {
                sourceGroupIndex: null,
                studentId: null,
                targetGroupIndex: null,
            },
            workDialogTab: 'work',
            workDialogTypeDraft: '',
            workDialogTypeEditing: false,
            workDialogTypeMaximumPlusDraft: '',
            workMetadataInitialValue: null,
            workMetadataSaving: false,
            workMetadataError: '',
            workMetadataNotice: '',
            workSaving: false,
            workExerciseBusy: false,
        }
    },

    beforeMount() {
        this.hoveredCourseTableStudentRow = null
        this.courseTableFreeBandCells = []
        this.courseTableFreeBandRowSlices = null
        this.courseTableFreeBandSuppressRow = null
        this.restoreTableView(this.view)
        this.behaviourEntryStore = useCourseBehaviourEntryStore()
        this.courseStore = useCourseStore()
        this.curriculumStore = useCurriculumStore()
        this.entryStore = useCourseStudentEntryStore()
        this.courseWorkStore = useCourseWorkStore()
        this.notificationStore = useNotificationStore()
    },

    async mounted() {
        if (this.entryCreationStudent) {
            this.openEntryDialog(this.entryCreationStudent, null)
            if (this.initialStudentEntry) {
                this.openStandaloneCellEntry(this.initialStudentEntry)
                return
            }
            this.entryCreationDate = applicationDate()
            this.startNewCellEntry()
            return
        }

        this.deadlineClockInterval = setInterval(this.refreshDeadlineClock, 15000)
        document.addEventListener('visibilitychange', this.refreshDeadlineClock)
        this.courseDateStore = useCourseDateStore()
        await this.loadCurrentCourseView()
        this.scrollToInitialCourseDate()
    },

    beforeUnmount() {
        clearInterval(this.deadlineClockInterval)
        this.resetWarningPdfStatus()
        document.removeEventListener('visibilitychange', this.refreshDeadlineClock)
        this.entryTransferDisposed = true
        this.profilePerformanceRequestId++
        this.studentTableIdentityRequestId++
        this.studentTableIdentityResult = null
        this.profilePerformanceJob = null
        this.closeCurriculumFilePreview()
    },

    watch: {
        studentColumnDisplayStorageKey: {
            immediate: true,
            handler(key) {
                this.restoreStudentColumnDisplay(key)
            },
        },
        studentTableIdentityRequestKey: {
            immediate: true,
            handler() {
                this.studentTableIdentityRequestId++
                this.studentTableIdentityResult = null
                if (!this.v4Layout || !this.selected_course?.id) return
                const birthDetails = Boolean(this.studentColumnDisplay.birthDetails)
                const lastLogin = Boolean(this.studentColumnDisplay.lastLogin)
                if (!birthDetails && !lastLogin) return

                void this.loadStudentTableIdentityDetails({
                    requestId: this.studentTableIdentityRequestId,
                    key: this.studentTableIdentityRequestKey,
                    courseId: this.selected_course.id,
                    userId: this.config?.user?.id ?? null,
                    birthDetails,
                    lastLogin,
                })
            },
        },
        assignmentGradingInputs: {
            immediate: true,
            async handler(inputs, _previous, onCleanup) {
                this.assignmentGradingReport = null
                if (!inputs) return

                const controller = new AbortController()
                onCleanup(() => controller.abort())
                try {
                    const report = await loadCourseGradingReport(inputs.courseId, inputs.schoolyearId, controller.signal)
                    if (!controller.signal.aborted) this.assignmentGradingReport = report
                } catch {
                    // The table stays usable when the optional report cannot be loaded.
                }
            },
        },
        attendanceVisible(visible) {
            if (!visible) {
                this.courseDateViewAnchorKey = null
                this.tableView = 'entries'
            }
        },
        workSaving(busy) {
            if (!busy) return
            this.workDialogDateEditing = false
            this.workDialogGroupDateEditingIndex = null
            this.workDialogGroupDateMenuOpen = false
        },
        workDialogTab(tab) {
            if (tab === 'work') this.workDialogGradingSnapshot = null
        },
        workFolderRequests: {
            immediate: true,
            handler(requests) {
                for (const { key, work, date } of requests) {
                    if (!key) continue
                    loadWorkFolderOverview(key, work, date).then(() => {
                        delete this.work_folder_errors[key]
                    }).catch(() => {
                        this.work_folder_errors[key] = true
                    })
                }
            },
        },
        async view(view) {
            this.entryTransfer = null
            this.restoreTableView(view)
            await this.loadCurrentCourseView()
        },
        courseDateScrollSignature() {
            this.scrollToInitialCourseDate()
        },
        activeSemester() {
            this.courseDateViewAnchorKey = null
            this.entryTransfer = null
            if (this.entryDialog?.withoutColumn) this.closeEntryDialog()
        },
        'selected_course.id'() {
            this.courseDateViewAnchorKey = null
            this.entryTransfer = null
            this.openCourseDateMenuKey = null
            if (this.entryDialog?.withoutColumn) this.closeEntryDialog()
        },
        selected_course(course) {
            if (this.entryCreationStudent) return

            this.attendanceCycleCells = {}
            this.closeCurriculumDialog()
            if (course?.id) void this.loadCurrentCourseView(course.id)
        },
        'workDialogForm.is_group_work'(isGroupWork, wasGroupWork) {
            if (
                isGroupWork
                && !wasGroupWork
                && this.isGeneratedEmptyIndividualWorkGroups(this.workDialogForm.groups)
            ) {
                this.workDialogForm.groups = []
            }

            if (
                (isGroupWork && this.workDialogTab === 'students')
                || (!isGroupWork && this.workDialogTab === 'groups')
            ) {
                this.workDialogTab = 'work'
            }
        },
    },

    computed: {
        courseDateViews: () => courseDateViews,
        studentColumnDisplayStorageKey() {
            const userId = this.config?.user?.id
            return userId ? `teaching:student-column-display:${userId}` : null
        },
        studentTableIdentityRequestKey() {
            const courseId = this.selected_course?.id ?? ''
            const userId = this.config?.user?.id ?? ''
            const birthDetails = this.studentColumnDisplay.birthDetails ? 1 : 0
            const lastLogin = this.studentColumnDisplay.lastLogin ? 1 : 0

            return `${courseId}:${userId}:${this.v4Layout ? 1 : 0}:${birthDetails}:${lastLogin}`
        },
        studentTableIdentityByMembership() {
            const result = this.studentTableIdentityResult
            if (!this.v4Layout || !result) return {}

            const courseId = String(this.selected_course?.id ?? '')
            const userId = String(this.config?.user?.id ?? '')
            if (result.courseId !== courseId || result.userId !== userId
                || result.birthDetails !== Boolean(this.studentColumnDisplay.birthDetails)
                || result.lastLogin !== Boolean(this.studentColumnDisplay.lastLogin)) {
                return {}
            }

            return result.rows
        },
        courseTableDataLoading() {
            return Boolean(this.courseTableDataRequestPromise && this.selected_course?.id
                && String(this.courseTableDataRequestCourseId) === String(this.selected_course.id))
        },
        workDialogShowsWorkflow() {
            return Boolean(this.savedWorkDialogWork) && !this.dateWorkCreating && !this.dateHandshakeAwaitingLink
                && (Boolean(this.savedWorkDialogWork.network_test)
                    || (workAutomationEnabled(this.workDialogForm) && workUsesDropboxAssessment(this.savedWorkDialogWork)))
        },
        backgroundAssessmentWorks() {
            if (!this.worksVisible) return []
            const workflowActive = this.workDialog.open && this.workDialogFormOpen && this.workDialogTab === 'work' && this.workDialogShowsWorkflow
            const foregroundWorkId = workflowActive && !this.savedWorkDialogWork.network_test ? this.savedWorkDialogWork.id : null
            return (this.courseWorks ?? []).filter(work => work.id !== foregroundWorkId && this.assessmentActivity(work))
        },
        assessmentLocked() {
            return Boolean(this.assessmentActivity(this.savedWorkDialogWork))
        },
        attendanceVisible() {
            return this.config?.user?.teaching_show_attendance !== false
        },
        worksVisible() {
            return teachingWorksVisible(this.config)
        },
        studentProfilePerformance() {
            const course = this.selected_course
            const evaluationsLoaded = String(this.profileEvaluationsCourseId || '') !== ''
                && String(this.profileEvaluationsCourseId) === String(course?.id || '')
            return {
                entries: this.entryStore?.courseEntries || [],
                behaviourEntries: this.behaviourEntryStore?.courseEntries || [],
                works: this.courseWorks || [],
                evaluations: evaluationsLoaded ? this.profileEvaluations : [],
                gradingReport: this.assignmentGradingReport || (this.hasCurrentProfileGradingReport() ? this.profileGradingReport : null),
                loading: this.profilePerformanceLoading || this.courseTableDataLoading,
                loadFailed: this.profilePerformanceLoadFailed
                    || (this.courseTableDataErrorId != null && String(this.courseTableDataErrorId) === String(course?.id)),
            }
        },
        curriculaEnabled() {
            return this.config?.user?.teaching_curricula_enabled !== false && this.selected_course?.curricula_enabled !== false
        },
        workFolderRequests() {
            if (!this.worksVisible || this.entryCreationStudent || this.tableView !== 'entries') return []
            return (this.courseWorks || []).filter(workUsesDropboxAssessment).flatMap(work => {
                const key = workDropboxKey(this.config?.user?.id, work)
                if (!workNeedsPreparation(work, this.workFolderState(work))) return [{ work, key, date: null }]
                const dates = [...new Set([work.date_for_all_groups, ...(work.groups || []).map(group => group.date)].filter(Boolean))]
                return (dates.length ? dates : ['']).map(date => ({ work, key, date }))
            })
        },
        ...mapWritableState(useAdminStore, ['action', 'config']),
        ...mapWritableState(useCourseDateStore, ['selected_courseDate']),
        ...mapWritableState(useCourseStore, ['selected_course', 'students_sort_mode', 'uses_entry_areas_for_grading_schema']),
        ...mapWritableState(useCourseWorkStore, ['courseWorks', 'completionSavingId']),
        assignmentGradingInputs() {
            const course = this.selected_course
            const schoolyear = this.config?.selected_schoolyear
            if (!this.worksVisible || this.entryCreationStudent || this.view !== 'entries' || this.tableView !== 'entries'
                || !teachingCourseMatchesSchoolyear(course, schoolyear)
                || String(this.courseTableDataCourseId) !== String(course.id)
                || !this.uses_entry_areas_for_grading_schema || !course.teaching_entry_area?.id
                || useTeachingStore().settings?.teaching_calculations_enabled === false) return null

            // Saved entry and work updates invalidate the displayed report.
            return {
                courseId: course.id,
                schoolyearId: schoolyear.id,
                entries: this.entryStore?.courseEntries,
                behaviourEntries: this.behaviourEntryStore?.courseEntries,
                works: this.courseWorks,
            }
        },
        selectedSemester: {
            get() {
                return this.activeSemester
            },
            set(value) {
                this.$emit('update:activeSemester', Number(value))
            },
        },
        courseDateScrollSignature() {
            const courseId = this.selected_course?.id || ''
            const courseDates = this.sortedCourseDates
                .map((courseDate) => `${courseDate?.id || ''}:${this.normalizeDateKey(courseDate?.date) || ''}`)

            return [courseId, ...courseDates].join('|')
        },
        sortedCourseDates() {
            const dates = Array.isArray(this.selected_course?.course_dates) ? [...this.selected_course.course_dates] : []
            const sortedDates = dates.sort((first, second) => {
                const firstDate = String(first?.date || '')
                const secondDate = String(second?.date || '')
                const dateComparison = firstDate.localeCompare(secondDate)
                if (dateComparison !== 0) return dateComparison

                return Number(first?.id || 0) - Number(second?.id || 0)
            })
            const semester = !this.v4Layout && Number(this.selected_course?.semester_count) === 1 ? 3 : this.activeSemester
            return sortedDates.filter((courseDate) => isInTeachingSemester(courseDate?.date, semester, this.semesterTwoStartDate))
        },
        todayDateKey() {
            return applicationDate(new Date(this.deadlineNow))
        },
        outlinedCourseDate() {
            return this.targetOutlinedCourseDate(new Date(this.deadlineNow))
        },
        outlinedCourseDateKey() {
            return this.normalizeDateKey(this.outlinedCourseDate?.date)
        },
        hasAssignedCurriculum() {
            return this.assignedCurriculumId !== null
        },
        assignedCurriculumId() {
            if (this.curriculaEnabled === false) return null
            const curriculumId = Number(
                this.selected_course?.teaching_curriculum_id
                || this.selected_course?.teaching_curriculum?.id,
            )

            return Number.isFinite(curriculumId) && curriculumId > 0 ? curriculumId : null
        },
        assignedCurriculumTitle() {
            return this.selected_course?.teaching_curriculum?.title || 'Curriculum'
        },
        curriculumCells() {
            return this.sortedCourseDates.map((courseDate) => {
                const contents = this.curriculumContentForCourseDate(courseDate)
                const firstTitleWords = contents[0]?.replace(/\s+(?=,)/gu, '').split(/\s+/u) ?? []

                return { courseDate, contents, firstTitleWords }
            })
        },
        curriculumDialogTitle() {
            return this.curriculumDialog.curriculum?.title
                || this.selected_course?.teaching_curriculum?.title
                || 'Curriculum'
        },
        curriculumDialogCourseDateTitle() {
            const value = this.curriculumDialog.courseDate?.date
            if (!value) return ''
            const date = parseLocalDate(value)
            if (Number.isNaN(date.getTime())) return ''

            return date.toLocaleDateString('de-AT', { weekday: 'long', day: 'numeric', month: 'numeric', year: 'numeric' })
        },
        contentDialogCurriculumContent() {
            return this.curriculumContentForCourseDate(this.contentDialog.courseDate)
        },
        showWebUntisContentAction() {
            return Boolean(this.contentDialog.courseDate?.id)
                && (this.webUntisLocal || window.location.protocol === 'https:')
        },
        webUntisLocal() {
            return ['localhost', '127.0.0.1', '[::1]'].includes(window.location.hostname)
        },
        webUntisContentHint() {
            if (!this.showWebUntisContentAction) return ''

            const courseDate = this.contentDialog.courseDate
            if (this.isFreeCourseDate(courseDate) || !activeCourseDateHours(courseDate).length) {
                return 'WebUntis ist für reguläre Unterrichtsstunden verfügbar.'
            }

            return ''
        },
        contentDialogCourseDateIndex() {
            if (!this.contentDialog.courseDate) return -1

            const selectedCourseDateKey = this.courseDateScrollKey(this.contentDialog.courseDate)

            return this.sortedCourseDates.findIndex(
                (courseDate) => this.courseDateScrollKey(courseDate) === selectedCourseDateKey
            )
        },
        hasPreviousContentDialogDate() {
            return this.contentDialogCourseDateIndex > 0
        },
        hasNextContentDialogDate() {
            const currentIndex = this.contentDialogCourseDateIndex

            return currentIndex >= 0 && currentIndex < this.sortedCourseDates.length - 1
        },
        courseWorkTimelineDestinationIndexes() {
            const destinationIndexes = new Map()

            this.sortedCourseDates.forEach((courseDate) => {
                this.courseWorksForDate(courseDate).forEach((assignment, destinationIndex) => {
                    destinationIndexes.set(String(assignment.id), destinationIndex)
                })
            })

            return destinationIndexes
        },
        unmatchedCurriculumTitles() {
            const currentTitles = new Set(this.curriculumDialogTopics.flatMap((topic) =>
                topic.units.map((unit) => this.curriculumUnitTitle(topic, unit)),
            ))
            const materials = this.curriculumDialog.courseDate?.adopted_materials

            return [...new Set((Array.isArray(materials) ? materials : [])
                .map((material) => String(material?.title || '').trim())
                .filter((title) => title && !currentTitles.has(title)))]
        },
        curriculumPlannedDatesByTitle() {
            const plannedDates = new Map()
            const dates = Array.isArray(this.selected_course?.course_dates) ? [...this.selected_course.course_dates] : []
            dates.sort((first, second) => String(first.date || '').localeCompare(String(second.date || ''))
                || Number(first.id) - Number(second.id))

            dates.forEach((courseDate) => {
                const materials = Array.isArray(courseDate.adopted_materials) ? courseDate.adopted_materials : []
                const titles = new Set(materials.map((material) => String(material?.title || '').trim()).filter(Boolean))
                titles.forEach((title) => {
                    if (!plannedDates.has(title)) plannedDates.set(title, [])
                    plannedDates.get(title).push(courseDate)
                })
            })

            return plannedDates
        },
        curriculumDialogTopics() {
            const topics = Array.isArray(this.curriculumDialog.curriculum?.topics)
                ? this.curriculumDialog.curriculum.topics
                : []

            return topics.map((topic, topicIndex) => {
                const topicMaterials = Array.isArray(topic?.materials) ? topic.materials : []

                return {
                    key: topic?.id || `topic-${topicIndex}`,
                    title: String(topic?.title || '').trim() || `Thema ${topicIndex + 1}`,
                    units: (Array.isArray(topic?.units) ? topic.units : []).map((unit, unitIndex) => ({
                        files: Array.isArray(this.curriculumDialog.curriculum?.unit_files?.[topic?.id]?.[unit?.id])
                            ? this.curriculumDialog.curriculum.unit_files[topic.id][unit.id]
                            : [],
                        isExam: Boolean(unit?.is_exam),
                        key: unit?.id || `unit-${topicIndex}-${unitIndex}`,
                        materials: [...topicMaterials, ...(Array.isArray(unit?.materials) ? unit.materials : [])]
                            .filter((material, materialIndex, materials) => (
                                material?.id
                                && materials.findIndex((candidate) => Number(candidate?.id) === Number(material.id)) === materialIndex
                            )),
                        title: String(unit?.title || '').trim() || `Einheit ${unitIndex + 1}`,
                    })),
                }
            })
        },
        sortedSelectedStudents() {
            const students = Array.isArray(this.selected_course?.students_info) ? [...this.selected_course.students_info] : []

            return students
                .filter((student) => !this.isStudentCanceled(student))
                .sort((first, second) => this.compareStudentsBySelectedSort(first, second))
        },
        courseDateHeaderStatus() {
            const summaries = new Map()
            const students = this.sortedSelectedStudents
            const showAttendance = this.attendanceVisible && students.length > 0
            const today = this.todayDateKey
            for (const courseDate of this.sortedCourseDates) {
                if (this.isFreeCourseDate(courseDate)) {
                    const cancelled = courseDate.status.includes('entfaellt')
                    const reason = String(courseDate.free_reason || '').trim()
                    const legacyLabel = cancelled ? '-' : ''
                    summaries.set(courseDate, {
                        completionLabel: cancelled ? 'Unterricht entfällt' : 'Unterrichtsfrei',
                        label: this.v4Layout ? 'Entfallen' : legacyLabel,
                        accessibleLabel: this.v4Layout ? ['Entfallen', reason].filter(Boolean).join(' – ') : undefined,
                    })
                    continue
                }
                if (!showAttendance || !this.isAttendanceToggleable(courseDate)) continue

                const attendance = this.getAttendanceMap(courseDate)
                const checked = this.isAttendanceChecked(courseDate)
                // The date-level check confirms missing entries. A complete set of saved states also qualifies.
                const states = students.map(student => student.id ? attendanceState(attendance, student.id, checked) : null)
                const hasOpenAttendance = states.includes(null)
                const date = this.normalizeDateKey(courseDate.date)
                if (hasOpenAttendance && date > today) continue

                const present = states.filter(state => state === true).length
                const documented = date && date < today && !hasOpenAttendance && this.courseDateContentPreview(courseDate)
                summaries.set(courseDate, {
                    hasOpenAttendance,
                    label: hasOpenAttendance ? 'Anw. offen' : `${present}/${students.length}`,
                    accessibleLabel: hasOpenAttendance ? 'Anwesenheit offen' : `${present} von ${students.length} anwesend`,
                    completionLabel: documented ? 'Unterricht dokumentiert, Anwesenheit geprüft' : '',
                })
            }

            return summaries
        },
        pastCourseDateWarnings() {
            const warnings = new Map()
            if (this.view !== 'entries' || this.tableView !== 'entries') return warnings

            for (const courseDate of this.sortedCourseDates) {
                if (!this.isPastRegularCourseDate(courseDate)) continue

                const missingContent = !this.courseDateContentPreview(courseDate)
                const openAttendance = this.courseDateHeaderStatus.get(courseDate)?.hasOpenAttendance === true
                if (missingContent || openAttendance) {
                    warnings.set(courseDate, { missingContent, openAttendance, description: this.courseDateWarningDescription(missingContent, openAttendance) })
                }
            }
            return warnings
        },
        pastCourseDateWarning() {
            const warnings = [...this.pastCourseDateWarnings.values()]
            const description = this.courseDateWarningDescription(
                warnings.some((warning) => warning.missingContent),
                warnings.some((warning) => warning.openAttendance),
            )

            return description ? `Vergangene Unterrichtstermine: ${description}` : ''
        },
        tableColumnCount() {
            return this.sortedCourseDates.length + 1
        },
        earlyWarnings() {
            const course = this.selected_course
            if (String(this.courseTableDataCourseId) !== String(course?.id)) return new Map()
            return earlyWarningsByStudent(this.entryStore?.courseEntries || [], course, 3, null, this.config?.selected_schoolyear)
        },
        entriesWithoutColumnByStudent() {
            const groups = new Map()
            const course = this.selected_course
            if (this.tableView !== 'entries' || this.entryCreationStudent || !course?.id
                || String(this.courseTableDataCourseId) !== String(course.id)) return groups

            const lessonDates = new Set(this.sortedCourseDates
                .filter((courseDate) => !this.isFreeCourseDate(courseDate))
                .map((courseDate) => this.normalizeDateKey(courseDate.date)))
            const semester = !this.v4Layout && Number(course.semester_count) === 1 ? 3 : this.activeSemester
            const schoolyear = this.config?.selected_schoolyear
            const courseSchoolyear = teachingCourseMatchesSchoolyear(course, schoolyear) ? schoolyear : null

            for (const [source, entries] of [
                ['assessment', this.entryStore?.courseEntries || []],
                ['behaviour', this.behaviourEntryStore?.courseEntries || []],
            ]) {
                for (const entry of entries) {
                    if (!this.canModifyCellEntry(entry) || !entry.user_id
                        || (source === 'assessment' && earlyWarningKind(entry, course))
                        || (entry.teaching_course_id != null && String(entry.teaching_course_id) !== String(course.id))) continue

                    const date = this.normalizeDateKey(entry.date)
                    if ((date && lessonDates.has(date)) || !isInTeachingSemester(date, semester, this.semesterTwoStartDate)
                        || teachingPerformanceDateScope(date, 3, null, courseSchoolyear) === 'excluded') continue

                    const userId = String(entry.user_id)
                    const group = groups.get(userId) || { entries: [] }
                    group.entries.push(courseTableEntry(entry, source))
                    groups.set(userId, group)
                }
            }
            for (const group of groups.values()) {
                group.entries.sort((first, second) => this.normalizeDateKey(second.date).localeCompare(this.normalizeDateKey(first.date)))
                const count = group.entries.length
                group.label = count > 1 ? `Einträge ${count}` : 'Einträge'
            }

            return groups
        },
        entrySummaryByStudent() {
            const summaries = new Map()
            const course = this.selected_course
            if (this.tableView !== 'entries' || this.entryCreationStudent || !course?.id
                || String(this.courseTableDataCourseId) !== String(course.id)) return summaries

            const semester = !this.v4Layout && Number(course.semester_count) === 1 ? 3 : this.activeSemester
            const schoolyear = this.config?.selected_schoolyear
            const courseSchoolyear = teachingCourseMatchesSchoolyear(course, schoolyear) ? schoolyear : null
            const behaviourByStudent = new Map()
            const otherByStudent = new Map()

            const addBehaviour = (userId, type, entry) => {
                let types = behaviourByStudent.get(userId)
                if (!types) {
                    types = new Map()
                    behaviourByStudent.set(userId, types)
                }
                const group = types.get(type) || { count: 0, title: this.cellEntryTypeLabel(entry) }
                group.count += 1
                types.set(type, group)
            }

            for (const [source, entries] of [
                ['assessment', this.entryStore?.courseEntries || []],
                ['behaviour', this.behaviourEntryStore?.courseEntries || []],
            ]) {
                for (const rawEntry of entries) {
                    if (!this.canModifyCellEntry(rawEntry) || !rawEntry.user_id
                        || (source === 'assessment' && earlyWarningKind(rawEntry, course))
                        || (rawEntry.teaching_course_id != null && String(rawEntry.teaching_course_id) !== String(course.id))) continue

                    const date = this.normalizeDateKey(rawEntry.date)
                    if (!isInTeachingSemester(date, semester, this.semesterTwoStartDate)
                        || teachingPerformanceDateScope(date, 3, null, courseSchoolyear) === 'excluded') continue

                    const entry = courseTableEntry(rawEntry, source)
                    const type = String(entry.type || '').trim()
                    if (!type) continue
                    const userId = String(entry.user_id)

                    if (source === 'behaviour') {
                        if (entry.kind === 'behaviour') addBehaviour(userId, type, entry)
                        continue
                    }

                    const category = this.entryDefinitionCategory(entry)
                    if (category === 'Verhalten') {
                        addBehaviour(userId, type, entry)
                    } else if (category === 'Weitere') {
                        const items = otherByStudent.get(userId) || []
                        items.push({
                            category: 'other',
                            key: `other-${entry.uid}`,
                            label: type,
                            title: this.cellEntryTypeLabel(entry),
                        })
                        otherByStudent.set(userId, items)
                    }
                }
            }

            for (const userId of new Set([...behaviourByStudent.keys(), ...otherByStudent.keys()])) {
                const behaviourTypes = [...(behaviourByStudent.get(userId) || new Map()).entries()]
                    .sort(([firstType], [secondType]) => firstType.localeCompare(secondType, 'de', { sensitivity: 'base' }))
                const behaviourItems = behaviourTypes.map(([type, { count, title }]) => ({
                    category: 'behaviour',
                    key: `behaviour-${type}`,
                    label: count > 1 ? `${type} ×${count}` : type,
                    title: count > 1 ? `${title} (${count} Einträge)` : title,
                }))
                summaries.set(userId, [...behaviourItems, ...(otherByStudent.get(userId) || [])])
            }

            return summaries
        },
        bulkAttendanceCourseDateTitle() {
            return this.bulkAttendanceDialog.courseDate
                ? this.compactCourseDateTitle(this.bulkAttendanceDialog.courseDate)
                : ''
        },
        cellEntries() {
            if (this.entryDialog?.earlyWarnings) {
                const userId = String(this.registeredStudentUserId(this.entryDialog.student))
                return (this.earlyWarnings.get(userId) || []).map(({ entry }) => courseTableEntry(entry, 'assessment'))
            }
            if (this.entryDialog.standaloneEntry) {
                const { source, entry } = this.entryDialog.standaloneEntry
                if (source === 'evaluation') return []

                const store = source === 'assessment' ? this.entryStore : this.behaviourEntryStore
                const current = store?.courseEntries?.find((item) => String(item.id) === String(entry.id)
                    && this.matchesEntryDialogStudent(item))
                return [courseTableEntry(current || entry, source)]
            }
            if (this.entryDialog.withoutColumn) {
                const userId = this.registeredStudentUserId(this.entryDialog.student)

                return this.entriesWithoutColumnByStudent.get(String(userId))?.entries || []
            }

            return this.entriesForCell(this.entryDialog.student, this.entryDialog.courseDate)
        },
        visibleCellEntries() {
            if (!this.selectedCellEntryUid) return this.cellEntries

            const selectedEntry = this.cellEntries.find((entry) => entry.uid === this.selectedCellEntryUid)

            return selectedEntry ? [selectedEntry] : this.cellEntries
        },
        selectedTeachingSchema() {
            return this.selected_course?.teacher_teaching_schema || null
        },
        availableEntryTypes() {
            return this.availableEntryTypeGroups.flatMap((group) => group.items)
        },
        availableEntryTypeGroups() {
            if (this.entryForm.kind !== 'assessment') {
                const definitions = this.entryForm.kind === 'notification'
                    ? this.selected_course?.teacher_teaching_notifications
                    : this.selected_course?.teacher_teaching_behaviour
                const category = this.entryForm.kind === 'notification' ? 'Verständigung' : 'Verhalten'
                const items = (Array.isArray(definitions) ? definitions : [])
                    .filter((definition) => definition?.short_name)
                    .map((definition) => ({
                        title: definition.name ? `${definition.short_name} - ${definition.name}` : definition.short_name,
                        value: definition.short_name,
                    }))

                return items.length ? [{ category, items }] : []
            }

            const assignedEntryArea = this.selected_course?.teaching_entry_area || null
            if (!this.uses_entry_areas_for_grading_schema || !assignedEntryArea?.id) {
                return this.availableWorkTypes.length
                    ? [{ category: 'Benotung', items: this.availableWorkTypes }]
                    : []
            }

            const definitions = Array.isArray(assignedEntryArea.entry_definitions)
                ? assignedEntryArea.entry_definitions
                : []

            return ['Benotung', 'Verhalten', 'Weitere']
                .map((category) => ({
                    category,
                    items: definitions
                        .filter((definition) => {
                            if (definition?.category !== category || !definition.short_name) return false
                            if (!this.entryDialog?.earlyWarnings && !this.entryDialog?.undatedCreation) return true
                            const warning = Boolean(earlyWarningKind({ type: definition.short_name }, this.selected_course))
                            return this.entryDialog.earlyWarnings ? warning : !warning
                        })
                        .map((definition) => ({
                            title: definition.name
                                ? `${definition.short_name} - ${definition.name}`
                                : definition.short_name,
                            value: definition.short_name,
                        })),
                }))
                .filter((group) => group.items.length)
        },
        sokratesEntryKind() {
            return this.entryDefinition(this.entryForm)?.sokrates_early_warning || null
        },
        isSokratesEarlyWarningCreation() {
            return Boolean(!this.entryForm.id && this.sokratesEntryKind)
        },
        selectedEntryTypeCategory() {
            const selectedGroup = this.availableEntryTypeGroups
                .find((group) => group.items.some((item) => item.value === this.entryForm.type))

            return selectedGroup?.category || null
        },
        visibleEntryTypeGroups() {
            if (!this.entryForm.type || !this.selectedEntryTypeCategory) {
                return this.availableEntryTypeGroups
            }

            return this.availableEntryTypeGroups
                .filter((group) => group.category === this.selectedEntryTypeCategory)
        },
        availableEntryGrades() {
            if (this.selectedEntryTypeCategory !== 'Benotung') return []

            return this.courseWorkGradeConfigurationForType(this.entryForm.type).items
        },
        availableEntryGradeInputMode() {
            if (this.selectedEntryTypeCategory !== 'Benotung') return 'none'
            return this.courseWorkGradeInputModeForType(this.entryForm.type)
        },
        entryHasFixedSignScale() {
            if (this.selectedEntryTypeCategory !== 'Benotung') return false
            return this.courseWorkHasFixedSignScale(this.entryForm.type)
        },
        entrySpecialGradeItems() {
            return this.specialGradeItemsForType(this.entryForm.type)
        },
        availableWorkTypes() {
            const assignedEntryArea = this.selected_course?.teaching_entry_area || null
            const entryDefinitions = Array.isArray(assignedEntryArea?.entry_definitions)
                ? assignedEntryArea.entry_definitions.filter((entry) => entry?.category === 'Benotung')
                : []
            const works = this.uses_entry_areas_for_grading_schema && assignedEntryArea?.id
                ? entryDefinitions
                : Array.isArray(this.selectedTeachingSchema?.works) ? this.selectedTeachingSchema.works : []

            return works
                .filter((work) => work?.short_name)
                .map((work) => ({
                    title: work.name ? `${work.short_name} - ${work.name}` : work.short_name,
                    value: work.short_name,
                }))
        },
        availableWorkGradeItems() {
            return this.courseWorkGradeConfigurationForType(this.workDialogForm.type).items
        },
        availableWorkGradeInputMode() {
            return this.courseWorkGradeConfigurationForType(this.workDialogForm.type).mode
        },
        dateWorkAssignments() {
            return this.courseWorksForDate(this.workDialog.courseDate)
        },
        savedWorkDialogWork() {
            return this.courseWorks.find((work) => (
                String(work.id) === String(this.workDialogForm.id)
                && String(work.teaching_course_id) === String(this.selected_course?.id)
            )) || null
        },
        savedWorkDialogCompletion() {
            return this.savedWorkDialogWork ? this.workCompletionCounts(this.savedWorkDialogWork) : { completed: 0, open: 0 }
        },
        workDialogAssessment() {
            const work = this.savedWorkDialogWork
            if (!work) return null

            const userId = useAdminStore().config?.user?.id
            const date = this.workDialog.courseDate?.date || ''
            const state = this.workDialogExerciseStatus
            const current = state && state.userId === userId && String(state.workId) === String(work.id)
                && String(state.courseId) === String(work.teaching_course_id) && state.date === date ? state : null
            const checked = workExerciseCheck(workDropboxKey(userId, work), work, date)
            if (current && (current.status === 'checking' || !checked
                || (Date.parse(current.checkedAt) || 0) >= (Date.parse(checked.checkedAt) || 0))) return current
            if (!checked) return null

            const exercise = checked.data?.exercise
            return { userId, workId: work.id, courseId: work.teaching_course_id, date, status: checked.status,
                folder: checked.folder, preparation: exercise?.preparation, assignmentStatus: exercise?.assignment_status,
                emailPreparation: exercise?.email_preparation, emailDispatch: exercise?.email_dispatch,
                deletionPending: exercise?.deletion_pending, checkedAt: checked.checkedAt }
        },
        workDialogLastCollection() {
            const time = workLastCollectionRunAt(workForProgressDate(this.savedWorkDialogWork, this.workDialog.courseDate?.date))
            return time ? formatViennaDateTime(time) : ''
        },
        workDialogLastCheck() {
            const work = this.savedWorkDialogWork
            if (!work) return ''

            const key = workDropboxKey(useAdminStore().config?.user?.id, work)
            const date = this.workDialog.courseDate?.date || ''
            const exerciseState = this.workDialogExerciseStatus
            const currentExercise = exerciseState && exerciseState.userId === useAdminStore().config?.user?.id
                && String(exerciseState.workId) === String(work.id)
                && String(exerciseState.courseId) === String(work.teaching_course_id) && exerciseState.date === date
                ? exerciseState : null
            const cached = workExerciseCheck(key, work, date)
            const progress = key && this.workDialogProgressCheck?.checkKey === key ? this.workDialogProgressCheck : null
            const candidates = [
                currentExercise && { checkedAt: currentExercise.checkedAt, completed: currentExercise.status !== 'unknown' },
                !currentExercise?.fromStoredProof && cached && { checkedAt: cached.checkedAt, completed: cached.status !== 'unknown' },
                progress,
            ].filter(candidate => candidate && Number.isFinite(Date.parse(candidate.checkedAt)))
            candidates.sort((first, second) => Date.parse(second.checkedAt) - Date.parse(first.checkedAt))
            if (!candidates.length) return ''

            const latest = candidates[0]
            return `${formatViennaDateTime(latest.checkedAt)}${latest.completed ? '' : ' (Prüfung nicht abgeschlossen)'}`
        },
        workDialogExerciseReady() {
            const work = this.savedWorkDialogWork
            if (!work) return false
            const status = { ...work.status }
            Object.values(workManualCompletionFields).forEach(field => { delete status[field] })

            const assessment = this.workDialogAssessment
            if (assessment && (assessment.initialCheckPending || ['checking', 'missing', 'unknown'].includes(assessment.status))) return false
            const ready = assessment?.status === 'found' && (assessment.assignmentStatus === 'ready' || assessment.preparation?.status === 'ready')
            return Boolean(ready
                || (workHasProgress({ ...work, status }) && !workNeedsPreparation(work, this.workFolderState(work))))
        },
        workDialogGroups() {
            return Array.isArray(this.workDialogForm.groups) ? this.workDialogForm.groups : []
        },
        individualWorkGradeRows() {
            return this.sortedSelectedStudents.flatMap((student) => {
                const studentId = this.registeredStudentUserId(student) || student?.id
                if (!studentId) return []

                const group = this.workDialogGroups.find((workGroup) => (
                    Array.isArray(workGroup?.student_ids)
                    && workGroup.student_ids.some((groupStudentId) => String(groupStudentId) === String(studentId))
                ))

                return [{
                    comment: group ? this.workGroupStudentComment(group, studentId) : '',
                    grade: group ? this.workGroupStudentGrade(group, studentId) : '',
                    studentId,
                    studentName: this.studentName(student),
                }]
            })
        },
        workDialogGroupDetailsGroup() {
            const groupIndex = this.workDialogGroupDetails.groupIndex

            return Number.isInteger(groupIndex) ? this.workDialogGroups[groupIndex] || null : null
        },
        workDialogCourseDateKeys() {
            return this.sortedCourseDates
                .filter((courseDate) => courseDate?.date)
                .map((courseDate) => this.normalizeDateKey(courseDate?.date))
                .filter(Boolean)
        },
        workDialogDateTitle() {
            const date = this.workDialogFormOpen
                ? this.normalizeDateKey(this.workDialogForm.date_for_all_groups)
                : this.normalizeDateKey(this.workDialog.courseDate?.date)

            return date ? this.compactCourseDateTitle({ date }) : 'Ohne Datum'
        },
        finalDeadlinePending() {
            const expected = this.workDialogExpectedFinalDeadline
            return Boolean(expected) && (expected.date !== (this.normalizeDateKey(this.workDialogForm.finish_until_date) || null)
                || expected.time !== (this.workDialogForm.finish_until_time || null))
        },
        workDialogDurationDays() {
            if (!this.workDialogFormOpen) return null

            return this.calendarDaysBetween(
                this.workDialogForm.date_for_all_groups,
                this.workDialogForm.finish_until_date,
            )
        },
        workDialogDurationLabel() {
            if (!Number.isInteger(this.workDialogDurationDays)) return ''

            return this.workDialogDurationDays === 1
                ? '1 Tag'
                : `${this.workDialogDurationDays} Tage`
        },
        dateWorkRequiresMaximumPlus() {
            return requiresWorkMaximumPlus(this.selected_course, this.workDialogForm.type)
        },
        dateWorkMaximumPlusError() {
            return requiresWorkMaximumPlus(this.selected_course, this.workDialogForm.type) ? workMaximumPlusError(this.workDialogForm.maximum_plus) : ''
        },
        canSaveDateWork() {
            if (this.assessmentLocked) return false
            const hasAvailableType = this.availableWorkTypes.some((item) => item.value === this.workDialogForm.type)
            const hasIncompleteNewGroup = this.workDialogForm.is_group_work
                && this.workDialogGroups.some((group) => group?._is_new && !group.student_ids?.length)

            return Boolean(
                hasAvailableType
                && !this.dateWorkMaximumPlusError
                && !hasIncompleteNewGroup
                && !this.workSaving
                && !this.completionSavingId
                && !this.workExerciseBusy
                && !this.dateHandshakeAwaitingLink
                && (Boolean(this.workDialogForm.id) || this.dateCreationReady)
                && !this.workDialogTypeEditing
                && !this.workDialogModeEditing
            )
        },
        canEditDateWorkMetadata() {
            return !this.assessmentLocked && !this.workSaving && !this.workDeleting && !this.workExerciseBusy
                && !this.completionSavingId && !this.dateHandshakeAwaitingLink
                && canEditWorkTitle(this.config, this.selected_course, this.savedWorkDialogWork)
        },
        workModeHasUnsavedGroups() {
            const saved = this.savedWorkDialogWork
            if (!saved) return false
            const groups = this.cloneDateWorkGroups(saved.groups)
            const initialGroups = saved.is_group_work && this.isGeneratedEmptyIndividualWorkGroups(groups) ? [] : groups

            return JSON.stringify(this.cloneDateWorkGroups(this.workDialogForm.groups)) !== JSON.stringify(initialGroups)
                || this.workDialogForm.group_size !== (saved.group_size ?? null)
                || Boolean(this.workDialogForm.is_random_groups) !== Boolean(saved.is_random_groups)
        },
        canConfirmDateWorkMode() {
            return this.canEditDateWorkMetadata && !this.workMetadataSaving && !this.workModeHasUnsavedGroups
                && this.workDialogModeDraft !== this.workMetadataInitialValue
        },
        dateWorkTypeRequiresMaximumPlus() {
            return requiresWorkMaximumPlus(this.selected_course, this.workDialogTypeDraft)
        },
        dateWorkTypeMaximumPlusError() {
            return this.dateWorkTypeRequiresMaximumPlus ? workMaximumPlusError(this.workDialogTypeMaximumPlusDraft) : ''
        },
        canConfirmDateWorkType() {
            return this.canEditDateWorkMetadata && !this.workMetadataSaving && !this.dateWorkTypeMaximumPlusError
                && this.workDialogTypeDraft !== this.workMetadataInitialValue
                && this.availableWorkTypes.some((item) => item.value === this.workDialogTypeDraft)
        },
        canConfirmRandomGroupSize() {
            const groupSize = Number(this.randomGroupsDialog.groupSize)

            return Number.isInteger(groupSize) && groupSize >= 2 && groupSize <= this.maxRandomGroupSize
        },
        maxRandomGroupSize() {
            return this.sortedSelectedStudents.length
        },
        hasSavedRandomGroupConfiguration() {
            const groupSize = Number(this.workDialogForm.group_size)

            return Boolean(
                this.workDialogForm.id
                && this.workDialogForm.is_random_groups
                && Number.isInteger(groupSize)
                && groupSize >= 2
            )
        },
        unassignedWorkGroupStudents() {
            const assignedStudentIds = new Set(
                this.workDialogGroups.flatMap((group) => (
                    Array.isArray(group?.student_ids) ? group.student_ids.map((studentId) => String(studentId)) : []
                ))
            )
            const listedStudentIds = new Set()

            return this.sortedSelectedStudents.flatMap((student) => {
                const studentId = this.registeredStudentUserId(student) || student?.id
                if (
                    !studentId
                    || assignedStudentIds.has(String(studentId))
                    || listedStudentIds.has(String(studentId))
                ) {
                    return []
                }

                listedStudentIds.add(String(studentId))

                return [{
                    title: this.studentName(student),
                    value: studentId,
                }]
            })
        },
        hasUnassignedWorkGroupStudents() {
            return this.unassignedWorkGroupStudents.length > 0
        },
        randomGroupSizePreview() {
            if (!this.canConfirmRandomGroupSize) return ''

            return this.randomGroupSizes(
                this.maxRandomGroupSize,
                Number(this.randomGroupsDialog.groupSize)
            ).join(' | ')
        },
        selectedDateWorkTypeTitle() {
            const selectedType = this.availableWorkTypes.find((item) => item.value === this.workDialogForm.type)

            return selectedType?.title || this.workDialogForm.type || 'Kein Typ'
        },
        selectedDateWorkModeTitle() {
            return this.workDialogForm.is_group_work ? 'Gruppenarbeit' : 'Einzelarbeit'
        },
        deleteWorkLabel() {
            const work = this.deleteWorkDialog.work
            if (!work) return 'Arbeit'

            return work.title || work.type || 'Arbeit'
        },
        registeredEntryStudentId() {
            return this.registeredStudentUserId(this.entryDialog.student)
        },
        canCreateCellEntry() {
            return Boolean(this.registeredEntryStudentId && this.availableEntryTypes.length)
        },
        isEditingReminderWithoutColumn() {
            return this.entryDialog.withoutColumn && this.entryForm.kind === 'notification' && !this.entryForm.type
        },
        canSaveCellEntry() {
            if ((this.entryCreationStudent || this.entryDialog?.earlyWarnings) && !this.entryForm.id && !this.normalizeDateKey(this.entryCreationDate)) return false
            if (this.isEditingReminderWithoutColumn) {
                return Boolean(this.registeredEntryStudentId && this.entryForm.dueDate
                    && this.entryForm.description.trim() && !this.entrySaving)
            }

            const hasAvailableType = this.availableEntryTypes.some((item) => item.value === this.entryForm.type)
            if ((['plus', 'plus_minus', 'points'].includes(this.availableEntryGradeInputMode) || ['NA', 'VL', 'F'].includes(String(this.entryForm.grade ?? '').trim()))
                && this.gradeInputValidation(this.entryForm.grade, this.availableEntryGradeInputMode, this.entryForm.type) !== true) return false

            return Boolean(this.registeredEntryStudentId && hasAvailableType && !this.entrySaving)
        },
        deleteEntryLabel() {
            return this.deleteEntryDialog.entry ? this.cellEntryTypeLabel(this.deleteEntryDialog.entry) : 'Eintrag'
        },
    },

    methods: {
        hasUnlistedGradeValue,
        courseWorkHasFixedSignScale(type) {
            if (!this.uses_entry_areas_for_grading_schema) return false
            const definitions = this.selected_course?.teaching_entry_area?.entry_definitions
            const definition = Array.isArray(definitions)
                ? definitions.find((item) => item?.category === 'Benotung' && item?.short_name === type)
                : null

            return hasFixedSignScale(definition)
        },
        assessmentActivity(work) {
            return workAssessmentActivity(this.config?.user?.id, work)
        },
        assessmentLabel(work) {
            return assessmentActivityLabel(this.assessmentActivity(work))
        },
        workDropboxKey,
        rememberWorkDialogCheck(check) {
            const key = workDropboxKey(this.config?.user?.id, this.savedWorkDialogWork)
            if (key && check?.checkKey === key) this.workDialogProgressCheck = check
        },
        canEditWorkTitle,
        workHasProgress,
        workAutomationEnabled,
        workUsesDropboxAssessment,
        manualWorkStatusLabel,
        workDeadlineColor,
        workFolderState(work) {
            return workDropboxStates.get(workDropboxKey(useAdminStore().config?.user?.id, work))
        },
        workNextAction(work, next, checked, key) {
            if (next) return next.compactLabel || next.label
            const state = this.workFolderState(work)
            if (!workNeedsPreparation(work, state)) return ''
            if (checked?.status === 'unknown') return state?.module_link?.folder?.id
                ? (checked.checkedAt ? 'LF nicht bestätigt' : 'LF-Status prüfen') : 'Prüfung fehlgeschlagen'
            if (!state) return this.work_folder_errors[key] || checked?.status === 'unknown' ? 'Prüfung fehlgeschlagen' : 'Wird geprüft …'
            if (!state.module_link?.folder?.id) return state.folder?.id ? 'Ordner verbunden' : 'Verknüpfen'
            if (!checked) return 'Wird geprüft …'
            return workPreparationLabel(checked)
        },
        workSummariesForDate(courseDate) {
            return this.courseWorksForDate(courseDate).map(assignment => {
                const work = assignment.work
                const key = workDropboxKey(useAdminStore().config?.user?.id, work)
                const checked = workExerciseCheck(key, work, courseDate.date || work.date_for_all_groups || '')
                const progress = workWorkflowProgress(work, courseDate.date, this.deadlineNow,
                    checked?.data?.exercise?.email_dispatch, this.selected_course?.students_info || [], checked?.data?.exercise)
                const automatic = workUsesDropboxAssessment(work)
                const onlineTest = Boolean(work.network_test)
                const modeIcon = onlineTest ? 'mdi-monitor' : automatic ? 'mdi-brain' : 'mdi-account-check-outline'
                const modeLabel = onlineTest ? 'Online-Test aus Unterricht Tools'
                    : automatic ? 'Automatische Beurteilung' : 'Manuelle Beurteilung'
                let nextAction = automatic ? this.workNextAction(work, progress.next, checked, key) : manualWorkStatusLabel(work)
                if (onlineTest && !progress.completed) nextAction = networkTestStatusLabel(work.network_test, this.deadlineNow)
                const portalStatus = this.workStudentDistributionStatus(work, progress)
                const completed = automatic ? nextAction === workCompletedLabel : progress.completed
                const assessment = automatic && !completed ? this.assessmentActivity(work) : null
                const { completed: graded, open } = assignment.completion
                const participantCount = graded + open
                const allGraded = graded > 0 && open === 0
                return { ...assignment, completed, assessed: automatic && showWorkAssessedStatus(progress), nextAction, participantCount,
                    onlineTest, modeIcon, modeLabel,
                    assessmentLabel: assessmentActivityLabel(assessment),
                    assessmentStatus: {
                        starting: 'LF startet',
                        unconfirmed: 'LF prüfen',
                        queued: 'LF wartet',
                        running: 'LF läuft',
                    }[assessment?.state],
                    portalStatusLabel: portalStatus && (portalStatus === 'Abgabe geschlossen' ? portalStatus : `Schülerbereich: ${portalStatus}`),
                    countText: completed || allGraded ? participantCount : `${graded}/${participantCount}`,
                    countColor: completed ? '' : allGraded ? 'text-success' : 'text-error',
                    countLabel: completed ? `${participantCount} Schüler:innen` : `${graded} von ${participantCount} Leistungen erledigt; ${open} offen.`,
                    nextActionIsStatus: !automatic || completed || nextAction === 'Offen',
                    nextActionPositive: completed || ['Versandbereit', 'Ordner verbunden'].includes(nextAction) }
            })
        },
        workSummaryTooltip(summary, courseDate) {
            const { work, completed } = summary
            const details = [
                `${work.type || 'Arbeit'} · ${work.title || 'Ohne Titel'}`,
                `${this.compactCourseDateTitle(courseDate)} · ${summary.scope}`,
                summary.countLabel,
                summary.modeLabel,
                this.workCompletionLabel(work, completed),
                summary.assessed ? 'Bewertet' : '',
                summary.assessmentLabel,
                summary.nextAction && !summary.nextActionIsStatus ? `Nächste Aktion: ${summary.nextAction}` : '',
            ]
            if (work.finish_until_date) {
                const deadline = [this.formatDateShort(work.finish_until_date), work.finish_until_time].filter(Boolean).join(' ')
                details.push(`Abgabefrist: ${deadline}${summary.deadlineExpired ? ' (abgelaufen)' : ''}`)
            }
            if (!completed) {
                details.push(summary.portalStatusLabel)
                if (summary.submissionCheckComplete) {
                    const checkedAt = this.formatImportDate(work.submission_check_status.checked_at)
                    details.push(checkedAt ? `Abgabeprüfung abgeschlossen · ${checkedAt}` : 'Abgabeprüfung abgeschlossen')
                }
                const importLabel = this.workImportLabel(work)
                if (importLabel) {
                    const importedAt = this.formatImportDate(work.status?.folder_imported_at)
                    details.push(importedAt ? `Zuletzt importiert: ${importedAt}` : importLabel)
                }
                const checkedAt = this.workLastCheck(work, courseDate.date)
                if (checkedAt) details.push(`Stand: ${checkedAt}`)
            }
            details.push(work.description)
            return details.filter(Boolean).join('\n')
        },
        workLastCheck(work, date = '') {
            const checked = workExerciseCheck(workDropboxKey(useAdminStore().config?.user?.id, work), work, date)
            return checked?.checkedAt ? new Intl.DateTimeFormat('de-AT', { timeZone: 'Europe/Vienna',
                day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }).format(new Date(checked.checkedAt)) : ''
        },
        workIsInitial(work) {
            const key = workDropboxKey(useAdminStore().config?.user?.id, work)
            return isInitialWork(work, workDropboxStates.get(key)) || (workAutomationEnabled(work) && workHasProgress(work))
        },
        workStudentDistributionStatus(work, progress) {
            if (progress.portalSubmissionClosed) return 'Abgabe geschlossen'
            if (progress.reopenedCount) return 'Upload wieder geöffnet'
            const release = work?.status?.student_distribution
            if (release?.published_at) return release.withdrawn_at ? 'pausiert' : 'freigegeben'
            return release?.prepared_at ? 'vorbereitet' : ''
        },
        workConnectionLabel(work) {
            const key = workDropboxKey(useAdminStore().config?.user?.id, work)
            return workConnectionLabel(workDropboxStates.get(key), !key || this.work_folder_errors[key])
        },
        scheduledWorkIconColor,
        cancellationHours: courseDateHours,
        isHourCancelled: isCourseDateHourCancelled,
        openCancellationDialog(courseDate) {
            this.cancellationError = ''
            this.cancellationDialog = {
                open: true, courseDate, hours: [...cancelledCourseDateHours(courseDate)],
            }
        },
        cancellationHourLabel(hour) {
            const schoolHour = useSchoolHourStore().school_hours.find((entry) => Number(entry.hour) === hour)
            const from = (schoolHour?.from || '').slice(0, 5)
            const until = (schoolHour?.until || '').slice(0, 5)
            return `${hour}. Stunde${from && until ? ` · ${from}–${until}` : ''}`
        },
        courseDateHeaderWarningNote(courseDate) {
            const warning = this.pastCourseDateWarnings.get(courseDate)
            if (!this.v4Layout || !warning) return ''

            const notes = []
            if (warning.missingContent) notes.push('Stoff fehlt')
            const summaryLabel = this.courseDateHeaderStatus.get(courseDate)?.label
            if (warning.openAttendance && summaryLabel !== 'Anw. offen') notes.push('Anw. offen')

            return notes.join(' · ')
        },
        courseDateDetailsTooltip(courseDate) {
            const summary = [
                this.courseDateHoursLabel(courseDate),
                this.courseDateTimeLabel(courseDate),
            ].filter(Boolean).join(' · ')
            const hourDetails = this.cancellationHourTimeLines(courseDate).join(', ')
            const cancelled = cancelledCourseDateHours(courseDate)
            return [
                summary,
                hourDetails,
                cancelled.length ? `Entfallene Stunden: ${cancelled.join(', ')}` : '',
                this.isFreeCourseDate(courseDate) ? this.freeCourseDateReason(courseDate) : '',
            ].filter(Boolean).join(' – ') || 'Keine Stunden hinterlegt'
        },
        cancellationHourTimeLines(courseDate) {
            return this.cancellationHours(courseDate).map((hour) => this.cancellationHourLabel(hour))
        },
        setCourseDateMenuOpen(courseDate, open) {
            const dateKey = this.courseDateScrollKey(courseDate)
            if (open) {
                this.openCourseDateMenuKey = dateKey
            } else if (this.openCourseDateMenuKey === dateKey) {
                this.openCourseDateMenuKey = null
            }
        },
        async runCourseDateMenuAction(action) {
            this.openCourseDateMenuKey = null
            await this.$nextTick()
            await action()
        },
        async switchCourseDateFromMenu(view, courseDate) {
            if (this.viewSwitchDisabled) return
            if (view === this.tableView) {
                this.openCourseDateMenuKey = null
                return
            }
            this.openCourseDateMenuKey = null
            await this.switchCourseDateView(view, courseDate)
        },
        async saveCancellation() {
            if (this.cancellationSaving || !this.cancellationDialog.courseDate?.id) return
            this.cancellationSaving = true
            this.cancellationError = ''
            try {
                const saved = await this.courseDateStore.updateStatus(this.cancellationDialog.courseDate.id, {
                    cancelled_hours: [...this.cancellationDialog.hours],
                })
                if (!saved?.id) {
                    this.cancellationError = 'Der Unterrichtsentfall konnte nicht gespeichert werden.'
                    return
                }
                this.applyUpdatedCourseDate(saved)
                this.cancellationDialog.open = false
            } finally {
                this.cancellationSaving = false
            }
        },
        formatImportDate: formatViennaDateTime,
        workImportLabel(work) {
            if (!workAutomationEnabled(work)) return ''
            const importedAt = formatViennaDateTime(work?.status?.folder_imported_at)
            if (importedAt) {
                const parts = new Intl.DateTimeFormat('de-AT', {
                    timeZone: 'Europe/Vienna', day: 'numeric', month: 'numeric',
                    hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
                }).formatToParts(new Date(work.status.folder_imported_at))
                const values = Object.fromEntries(parts.map(part => [part.type, part.value]))

                return `${values.day}.${values.month}. ${values.hour}:${values.minute} Uhr`
            }

            return Object.keys(work?.status?.folder_import_sources || {}).length ? 'Datum unbekannt' : ''
        },
        openCourseOverviewPdf() {
            if (!this.selected_course?.id) return

            window.open(courseOverviewPdf.url(this.selected_course.id), '_blank', 'noopener')
        },
        async openCurriculumDialog(courseDate, trigger = null) {
            this.curriculumFileError = ''
            const curriculumId = this.assignedCurriculumId
            if (!curriculumId && !courseDate?.adopted_materials?.length) {
                this.$emit('manage-curriculum')
                return
            }
            if (curriculumId && !this.curriculumStore?.show) return

            const requestId = ++this.curriculumDialogRequestId
            this.curriculumDialogTrigger = trigger
            this.curriculumDialog = {
                courseDate: courseDate || null,
                curriculum: null,
                loading: true,
                open: true,
            }

            try {
                const curriculum = curriculumId ? await this.curriculumStore.show(curriculumId) : null
                if (requestId !== this.curriculumDialogRequestId) return

                this.curriculumDialog.curriculum = curriculum || null
            } finally {
                if (requestId === this.curriculumDialogRequestId) {
                    this.curriculumDialog.loading = false
                    await this.scrollCurriculumDialogToLinkedUnit(requestId)
                }
            }
        },
        async scrollCurriculumDialogToLinkedUnit(requestId) {
            await this.$nextTick()
            if (requestId !== this.curriculumDialogRequestId || !this.curriculumDialog.open) return

            const content = this.$refs.curriculumDialogContent?.$el
            if (!content) return

            // Layout offsets stay correct while the opening transition scales the dialog.
            let offset = 0
            const linkedUnit = content.querySelector('.course-table-curriculum-dialog-unit--linked')
            for (let element = linkedUnit; element && element !== content; element = element.offsetParent) {
                offset += element.offsetTop
            }
            content.scrollTop = offset
        },
        closeCurriculumDialog() {
            if (this.curriculumUnitActionKey) return

            this.curriculumDialogRequestId++
            this.curriculumDialog = {
                courseDate: null,
                curriculum: null,
                loading: false,
                open: false,
            }
        },
        restoreCurriculumDialogFocus() {
            this.curriculumDialogTrigger?.focus({ preventScroll: true })
            this.curriculumDialogTrigger = null
        },
        curriculumUnitTitle(topic, unit) {
            return [topic?.title, unit?.title]
                .map((title) => String(title || '').trim())
                .filter(Boolean)
                .join(': ')
        },
        curriculumFileIcon(file) {
            const mimeType = String(file?.mime_type || '').toLowerCase()
            if (mimeType === 'application/pdf') return 'mdi-file-pdf-box'
            if (mimeType.startsWith('image/')) return 'mdi-file-image-outline'

            return 'mdi-file-document-outline'
        },
        async openCurriculumFile(file, preview = false) {
            if (this.curriculumFilePending) return

            if (file.explanation_key && file.preview_url) {
                const assignment = (this.curriculumDialog.courseDate?.adopted_materials || [])
                    .flatMap(material => material.attachments || [])
                    .find(attachment => Number(attachment.source_teaching_curriculum_document_id) === Number(file.id))
                window.open(assignment?.preview_url || file.preview_url, '_blank', 'noopener')
                return
            }

            this.curriculumFileError = ''
            this.curriculumFilePending = file.id

            try {
                const fileUrl = new URL(preview ? file.preview_url : file.download_url, window.location.origin)
                if (fileUrl.origin !== window.location.origin) throw new Error('Invalid file origin')

                const response = await axios.get(fileUrl.href, {
                    responseType: 'blob',
                    withCredentials: true,
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                })
                const blob = response.data

                if (preview) {
                    this.closeCurriculumFilePreview()
                    const contentType = String(response.headers?.['content-type'] || blob.type).split(';')[0].trim()
                    this.curriculumFilePreview = {
                        file,
                        isPdf: contentType === 'application/pdf',
                        url: URL.createObjectURL(new Blob([blob], { type: contentType })),
                    }
                    return
                }

                const objectUrl = URL.createObjectURL(blob)
                const link = document.createElement('a')
                link.href = objectUrl
                link.download = file.name || 'Datei'
                document.body.appendChild(link)
                link.click()
                link.remove()
                window.setTimeout(() => URL.revokeObjectURL(objectUrl), 1000)
            } catch (error) {
                const status = error?.response?.status
                this.curriculumFileError = status === 401
                    ? 'Die Sitzung ist abgelaufen. Bitte erneut anmelden.'
                    : status === 403
                        ? 'Keine Berechtigung für diese Datei.'
                        : preview
                            ? 'Die Vorschau konnte nicht geöffnet werden. Bitte versuche den Download.'
                            : 'Die Datei konnte nicht heruntergeladen werden.'
            } finally {
                this.curriculumFilePending = null
            }
        },
        closeCurriculumFilePreview() {
            if (this.curriculumFilePreview) {
                URL.revokeObjectURL(this.curriculumFilePreview.url)
                this.curriculumFileError = ''
            }
            this.curriculumFilePreview = null
        },
        curriculumDialogUnitActionKey(topic, unit) {
            return `${topic?.key || topic?.title || 'topic'}:${unit?.key || unit?.title || 'unit'}`
        },
        curriculumFileIsStudentVisible(file) {
            return (this.curriculumDialog.courseDate?.adopted_materials || []).some((material) =>
                (material.attachments || []).some((attachment) =>
                    Number(attachment.source_teaching_curriculum_document_id) === Number(file.id)
                    && attachment.student_visible === true,
                ),
            )
        },
        async setCurriculumFileVisibility(file, visible) {
            const courseDate = this.curriculumDialog.courseDate
            if (this.curriculumUnitActionKey || !courseDate?.id || !file?.id) return

            this.curriculumUnitActionKey = `visibility:${file.id}`
            this.curriculumFileError = ''
            try {
                const response = await axios.put(curriculumFileVisibility.url({ course_date: courseDate.id, file: file.id }), {
                    student_visible: visible === true,
                })
                this.applyCurriculumDialogCourseDate(response.data?.data)
            } catch (error) {
                this.curriculumFileError = error?.response?.data?.message || 'Die Freigabe konnte nicht gespeichert werden.'
            } finally {
                this.curriculumUnitActionKey = null
            }
        },
        isCurriculumUnitActionPending(topic, unit) {
            return this.curriculumUnitActionKey === this.curriculumDialogUnitActionKey(topic, unit)
        },
        curriculumUnitPlannedDates(topic, unit) {
            return this.curriculumPlannedDatesByTitle.get(this.curriculumUnitTitle(topic, unit)) || []
        },
        curriculumUnitAdoptedMaterials(topic, unit) {
            const adoptedMaterials = Array.isArray(this.curriculumDialog.courseDate?.adopted_materials)
                ? this.curriculumDialog.courseDate.adopted_materials
                : []
            const curriculumUnitTitle = this.curriculumUnitTitle(topic, unit)

            return adoptedMaterials.filter(
                (material) => String(material?.title || '').trim() === curriculumUnitTitle,
            )
        },
        applyCurriculumDialogCourseDate(updatedCourseDate) {
            if (!updatedCourseDate?.id) return

            this.applyUpdatedCourseDate(updatedCourseDate)
            this.curriculumDialog.courseDate = (Array.isArray(this.selected_course?.course_dates)
                ? this.selected_course.course_dates
                : [])
                .find((courseDate) => Number(courseDate?.id) === Number(updatedCourseDate.id))
                || updatedCourseDate
        },
        async linkCurriculumUnit(topic, unit) {
            const courseDate = this.curriculumDialog.courseDate
            const curriculumUnitTitle = this.curriculumUnitTitle(topic, unit)
            if (
                this.curriculumUnitActionKey
                || !courseDate?.id
                || !curriculumUnitTitle
                || this.isCurriculumUnitLinkedToDialogDate(topic, unit)
            ) {
                return
            }

            this.curriculumUnitActionKey = this.curriculumDialogUnitActionKey(topic, unit)
            try {
                const materialCardIds = [...new Set(
                    (Array.isArray(unit?.materials) ? unit.materials : [])
                        .map((material) => Number(material?.id))
                        .filter((materialId) => Number.isFinite(materialId) && materialId > 0),
                )]
                const endpoint = `/api/admin/teaching/course_dates/${courseDate.id}/adopt-curriculum-content`
                let response = await axios.post(endpoint, {
                    content: curriculumUnitTitle,
                    material_card_ids: materialCardIds,
                })

                if (materialCardIds.length && !response.data?.adopted_materials?.length) {
                    response = await axios.post(endpoint, {
                        content: curriculumUnitTitle,
                        material_card_ids: [],
                    })
                }

                this.applyCurriculumDialogCourseDate(response.data?.data)
            } catch {
                // handled by the global axios interceptor
            } finally {
                this.curriculumUnitActionKey = null
            }
        },
        async unlinkCurriculumUnit(topic, unit) {
            const courseDate = this.curriculumDialog.courseDate
            const adoptedMaterials = this.curriculumUnitAdoptedMaterials(topic, unit)
            if (this.curriculumUnitActionKey || !courseDate?.id || !adoptedMaterials.length) return

            this.curriculumUnitActionKey = this.curriculumDialogUnitActionKey(topic, unit)
            try {
                for (const adoptedMaterial of adoptedMaterials) {
                    if (adoptedMaterial?.id) {
                        await axios.delete(`/api/admin/teaching/course_date_materials/${adoptedMaterial.id}`)
                    }
                }

                const courseId = this.selected_course?.id
                if (courseId && this.courseDateStore?.index) {
                    await this.courseDateStore.index(courseId)
                }

                const refreshedCourseDate = (Array.isArray(this.courseDateStore?.courseDates)
                    ? this.courseDateStore.courseDates
                    : [])
                    .find((candidate) => Number(candidate?.id) === Number(courseDate.id))
                const updatedCourseDate = refreshedCourseDate || {
                    ...courseDate,
                    adopted_materials: (Array.isArray(courseDate.adopted_materials) ? courseDate.adopted_materials : [])
                        .filter((material) => !adoptedMaterials.some(
                            (removedMaterial) => Number(removedMaterial?.id) === Number(material?.id),
                        )),
                }

                this.applyCurriculumDialogCourseDate(updatedCourseDate)
            } catch {
                // handled by the global axios interceptor
            } finally {
                this.curriculumUnitActionKey = null
            }
        },
        curriculumContentForCourseDate(courseDate) {
            if (this.curriculaEnabled === false) return []
            const adoptedMaterials = Array.isArray(courseDate?.adopted_materials)
                ? courseDate.adopted_materials
                : []

            return [...new Set(
                adoptedMaterials
                    .map((material) => {
                        const curriculumContent = String(material?.title || '').trim()
                        const topicSeparatorPosition = curriculumContent.indexOf(': ')

                        return topicSeparatorPosition === -1
                            ? curriculumContent
                            : curriculumContent.slice(topicSeparatorPosition + 2).trim()
                    })
                    .filter(Boolean),
            )]
        },
        isCurriculumUnitLinkedToDialogDate(topic, unit) {
            return this.curriculumUnitAdoptedMaterials(topic, unit).length > 0
        },
        courseDateHeaderLabel(courseDate) {
            const date = parseLocalDate(courseDate?.date ?? '')
            if (!Number.isFinite(date.getTime())) return 'Ohne Datum'

            const weekday = this.getWeekdayShort(date).replace(/\.$/, '')

            return `${weekday}, ${date.getDate()}.${date.getMonth() + 1}.`
        },
        compactCourseDateTitle(courseDate) {
            return [this.courseDateWeekday(courseDate), this.courseDateDateLabel(courseDate)].filter(Boolean).join(', ') || 'Ohne Datum'
        },
        courseDateWeekday(courseDate) {
            return this.getWeekdayShort(courseDate?.date)
        },
        courseDateDateLabel(courseDate) {
            return this.formatDateShort(courseDate?.date) || 'Ohne Datum'
        },
        courseDateHoursLabel(courseDate) {
            const hours = Array.isArray(courseDate?.hours) ? courseDate.hours : []
            const sortedHours = [...new Set(hours.map((hour) => Number(hour)).filter((hour) => Number.isFinite(hour)))]
                .sort((first, second) => first - second)

            if (!sortedHours.length) return ''

            return `${sortedHours.map((hour) => `${hour}.`).join(', ')} Std`
        },
        courseDateTimeLabel(courseDate) {
            const hours = courseDateHours(courseDate)
            if (!hours.length) return ''

            const schoolHours = useSchoolHourStore().school_hours
            const firstHour = schoolHours.find((entry) => Number(entry.hour) === hours[0])
            const lastHour = schoolHours.find((entry) => Number(entry.hour) === hours[hours.length - 1])
            const from = (firstHour?.from || '').slice(0, 5)
            const until = (lastHour?.until || '').slice(0, 5)

            return from && until ? `${from}–${until}` : ''
        },
        isFreeCourseDate(courseDate) {
            const statuses = Array.isArray(courseDate?.status) ? courseDate.status : []

            return statuses.some((status) => ['free', 'entfaellt'].includes(status))
        },
        isPastRegularCourseDate(courseDate) {
            if (!this.isAttendanceToggleable(courseDate) || String(courseDate.free_reason || '').trim()) return false

            const date = this.normalizeDateKey(courseDate.date)
            if (!date || date > this.todayDateKey) return false

            const lastHour = activeCourseDateHours(courseDate).at(-1)
            if (lastHour === undefined) return false
            if (date < this.todayDateKey) return true

            const schoolHour = useSchoolHourStore().school_hours.find((entry) => Number(entry.hour) === lastHour)
            const endTime = (schoolHour?.until || '').slice(0, 5)
            return /^\d{2}:\d{2}$/.test(endTime) && viennaDateTime(this.deadlineNow).slice(11) >= endTime
        },
        courseDateWarningDescription(missingContent, openAttendance) {
            if (missingContent && openAttendance) return 'Stoff fehlt und Anwesenheit ist offen'
            if (missingContent) return 'Stoff fehlt'
            if (openAttendance) return 'Anwesenheit ist offen'
            return ''
        },
        freeCourseDateReason(courseDate) {
            const reason = String(courseDate?.free_reason || '').trim()
            if (reason) return reason

            return courseDate?.status?.includes('entfaellt') ? 'Entfällt' : 'Frei'
        },
        restoreTableView(view) {
            this.tableView = view === 'attendance' && this.attendanceVisible !== false ? 'attendance' : 'entries'
        },
        openEntryDialog(student, courseDate, trigger = null, earlyWarnings = false) {
            if (this.tableView !== 'entries' && !earlyWarnings) return

            this.cancelNewCellEntry()
            this.selectedCellEntryUid = null
            this.entryDialog = {
                courseDate,
                open: true,
                student,
                ...(earlyWarnings ? { withoutColumn: true, earlyWarnings: true }
                    : trigger ? { withoutColumn: true } : {}),
            }
            if (trigger) this.entryDialogFocus = { trigger, fallback: trigger.closest('.course-table-student-cell') }
            this.resetCourseWorkEntryDrafts()
            this.loadAssessmentQuestionsForCell?.(student, courseDate)
        },
        openStudentProfile(student, trigger = null) {
            if (!student || !this.selected_course?.id) return
            this.$refs.studentNotes?.open(student, 'overview', trigger)
        },
        studentProfileFocusTrigger(studentId) {
            const cells = Array.from(this.$el?.querySelectorAll?.('th.course-table-student-cell[data-course-student-id]') || [])
            const cell = cells.find((element) => String(element.getAttribute('data-course-student-id')) === String(studentId))
            return cell?.isConnected ? cell : null
        },
        hasCurrentProfileGradingReport() {
            const courseId = this.selected_course?.id
            const schoolyearId = this.config?.selected_schoolyear?.id
            const inputs = this.profileGradingReportInputs
            return this.worksVisible && this.uses_entry_areas_for_grading_schema
                && Boolean(this.selected_course?.teaching_entry_area?.id)
                && useTeachingStore().settings?.teaching_calculations_enabled !== false && Boolean(courseId && schoolyearId)
                && Boolean(inputs) && this.profileGradingReportKey === `${courseId}:${schoolyearId}`
                && inputs.entries === this.entryStore?.courseEntries
                && inputs.behaviourEntries === this.behaviourEntryStore?.courseEntries
                && inputs.works === this.courseWorks
        },
        ensureStudentProfilePerformance() {
            const courseId = this.selected_course?.id
            if (!courseId) return Promise.resolve(false)
            if (this.profilePerformanceJob && String(this.profilePerformanceJob.courseId) === String(courseId)) {
                return this.profilePerformanceJob.promise
            }

            const requestId = ++this.profilePerformanceRequestId
            const job = { courseId: String(courseId), requestId, promise: null }
            this.profilePerformanceJob = job
            this.profilePerformanceLoading = true
            this.profilePerformanceLoadFailed = false
            const isCurrentRequest = () => requestId === this.profilePerformanceRequestId
                && String(this.selected_course?.id || '') === String(courseId)

            job.promise = (async () => {
                let failed = false
                try {
                    const tableLoaded = await this.loadCourseTableData(courseId)
                    if (tableLoaded === false) failed = true
                    if (!isCurrentRequest()) return false

                    if (String(this.profileEvaluationsCourseId || '') !== String(courseId)) {
                        try {
                            const response = await axios.get(categoryEvaluationsIndex.url({ query: { course_id: courseId } }))
                            if (!isCurrentRequest()) return false
                            const rows = Array.isArray(response?.data?.data) ? response.data.data : null
                            if (rows?.every((row) => row && String(row.teaching_course_id) === String(courseId))) {
                                this.profileEvaluations = rows
                                this.profileEvaluationsCourseId = courseId
                            } else failed = true
                        } catch {
                            if (!isCurrentRequest()) return false
                            failed = true
                        }
                    }

                    const schoolyearId = this.config?.selected_schoolyear?.id
                    const reportNeeded = this.worksVisible && this.uses_entry_areas_for_grading_schema
                        && this.selected_course?.teaching_entry_area?.id
                        && useTeachingStore().settings?.teaching_calculations_enabled !== false && Boolean(schoolyearId)
                    if (reportNeeded && !this.assignmentGradingReport && !this.hasCurrentProfileGradingReport()) {
                        const inputs = {
                            entries: this.entryStore?.courseEntries,
                            behaviourEntries: this.behaviourEntryStore?.courseEntries,
                            works: this.courseWorks,
                        }
                        try {
                            const report = await loadCourseGradingReport(courseId, schoolyearId)
                            if (!isCurrentRequest()) return false
                            const inputsUnchanged = inputs.entries === this.entryStore?.courseEntries
                                && inputs.behaviourEntries === this.behaviourEntryStore?.courseEntries
                                && inputs.works === this.courseWorks
                            if (report && inputsUnchanged) {
                                this.profileGradingReport = report
                                this.profileGradingReportKey = `${courseId}:${schoolyearId}`
                                this.profileGradingReportInputs = inputs
                            } else if (!report) failed = true
                        } catch {
                            if (isCurrentRequest()) failed = true
                        }
                    }

                    if (isCurrentRequest()) this.profilePerformanceLoadFailed = failed
                    return !failed
                } finally {
                    if (this.profilePerformanceJob?.requestId === requestId) this.profilePerformanceJob = null
                    if (isCurrentRequest()) this.profilePerformanceLoading = false
                }
            })()
            return job.promise
        },
        findStudentProfilePerformanceEntry(student, { source, id } = {}) {
            if (this.tableView !== 'entries' || this.entryTransfer || this.entrySaving || !this.selected_course?.id) return null
            if (!['assessment', 'behaviour', 'evaluation'].includes(source) || !id) return null

            const rosterStudent = (this.selected_course.students_info || []).find((item) => String(item.id) === String(student?.id))
            const userId = this.registeredStudentUserId(rosterStudent)
            if (!rosterStudent || !userId || String(student?.user_id) !== String(userId) || this.isStudentCanceled(rosterStudent)) return null

            const courseId = this.selected_course.id
            const lists = {
                assessment: this.entryStore?.courseEntries,
                behaviour: this.behaviourEntryStore?.courseEntries,
                evaluation: this.studentProfilePerformance.evaluations,
            }
            const entry = (lists[source] || []).find((item) => String(item.id) === String(id)
                && String(item.user_id) === String(userId) && String(item.teaching_course_id) === String(courseId))
            return entry ? { student: rosterStudent, entry, source } : null
        },
        openStudentProfilePerformanceEntry(student, entryRef = {}) {
            if (!this.findStudentProfilePerformanceEntry(student, entryRef)) return
            this.$nextTick(() => {
                const currentMatch = this.findStudentProfilePerformanceEntry(student, entryRef)
                if (!currentMatch) return

                const focusTrigger = this.studentProfileFocusTrigger(currentMatch.student.id)
                this.$refs.studentNotes?.closeForEntryDialog()
                this.openEntryDialog(currentMatch.student, null, focusTrigger)
                this.openStandaloneCellEntry({ entry: currentMatch.entry, source: currentMatch.source })
            })
        },
        openUndatedEntryCreation(student, trigger, profileSection = 'overview') {
            if (!this.v4Layout || this.tableView !== 'entries' || this.entryTransfer
                || !this.registeredStudentUserId(student) || this.isStudentCanceled(student)) return

            this.openEntryDialog(student, null, trigger)
            this.entryDialog.undatedCreation = true
            this.entryDialog.profileSection = profileSection
            this.startNewCellEntry()
        },
        matchesEntryDialogStudent(entry) {
            return Boolean(entry?.id && this.selected_course?.id && this.registeredEntryStudentId
                && String(entry.teaching_course_id) === String(this.selected_course.id)
                && String(entry.user_id) === String(this.registeredEntryStudentId))
        },
        openStandaloneCellEntry({ entry, source }) {
            if (!['assessment', 'behaviour', 'evaluation'].includes(source) || !this.matchesEntryDialogStudent(entry)) {
                this.closeEntryDialog()
                return
            }

            const warning = source === 'assessment' && earlyWarningKind(entry, this.selected_course)
            const dateKey = warning ? null : this.studentCellEntryDateKey(entry)
            const courseDate = dateKey ? this.selected_course.course_dates?.find((date) =>
                !this.isFreeCourseDate(date) && this.normalizeDateKey(date.date) === dateKey) : null
            this.entryDialog = { ...this.entryDialog, courseDate: courseDate || null, withoutColumn: !courseDate,
                standaloneEntry: { entry, source } }

            if (source !== 'evaluation') {
                this.resetCourseWorkEntryDrafts()
                this.selectCellEntry(courseTableEntry(entry, source))
                if (courseDate && entry.source === 'course_work') this.loadAssessmentQuestionsForCell(this.entryDialog.student, courseDate)
            }
        },
        warningStudentUserId(student) {
            return this.registeredStudentUserId(student) || student?.resolved_user_id || null
        },
        studentWarnings(student) {
            return this.earlyWarnings.get(String(this.warningStudentUserId(student))) || []
        },
        canAddStudentWarning(student) {
            return Boolean(this.warningStudentUserId(student) && !this.isStudentCanceled(student)
                && this.uses_entry_areas_for_grading_schema
                && this.selected_course?.teaching_entry_area?.entry_definitions?.some((definition) => definition.sokrates_early_warning))
        },
        openStudentEarlyWarnings(student, trigger) {
            if (!this.studentWarnings(student).length || this.entryTransfer) return

            this.openEntryDialog({ ...student, user_id: this.warningStudentUserId(student) }, null, trigger, true)
            this.entryCreationDate = applicationDate()
        },
        abortCellEntryCreation() {
            if (this.entrySaving || this.courseWorkEntrySavingUid) return

            if (this.entryDialog.undatedCreation) {
                this.entryProfileReturn = {
                    courseId: this.selected_course?.id,
                    viewerId: this.config?.user?.id,
                    studentId: this.entryDialog.student?.id,
                    section: this.entryDialog.profileSection,
                    trigger: this.entryDialogFocus?.trigger,
                }
                this.closeEntryDialog()
            } else if (this.entryCreationStudent) {
                this.closeEntryDialog()
            } else {
                this.cancelNewCellEntry()
            }
        },
        closeEntryDialog() {
            if (this.entrySaving || this.courseWorkEntrySavingUid) return

            this.cancelNewCellEntry()
            this.courseWorkEntryDrafts = {}
            this.selectedCellEntryUid = null
            this.entryDialog = {
                courseDate: null,
                open: false,
                student: null,
            }
        },
        restoreEntryDialogFocus() {
            if (this.entryCreationStudent) this.$emit('entry-creation-closed')
            const profile = this.entryProfileReturn
            this.entryProfileReturn = null
            if (profile?.courseId && profile.courseId === this.selected_course?.id && profile.viewerId === this.config?.user?.id) {
                const student = this.selected_course.students_info?.find((item) => item.id === profile.studentId)
                if (student && this.$refs.studentNotes) {
                    this.entryDialogFocus = null
                    this.$refs.studentNotes.open(student, profile.section, profile.trigger)
                    return
                }
            }
            if (!this.entryDialogFocus) return

            const { trigger, fallback } = this.entryDialogFocus
            const target = trigger.isConnected ? trigger : fallback
            target?.focus()
            this.entryDialogFocus = null
        },
        openLink(work, options = {}) {
            const savedWork = this.courseWorks.find(item => String(item.id) === String(work?.id))
            if (!savedWork || workAssessmentActivity(this.config?.user?.id, savedWork) || String(savedWork.teaching_course_id) !== String(this.selected_course?.id)) return
            if (options.portalDate) this.$refs.moduleLink.openLink(savedWork, null, false, false, options.portalDate)
            else this.$refs.moduleLink.openLink(savedWork)
        },
        openImport(work, quick = false, results = null) {
            if (!work.network_test && !workAutomationEnabled(work)) return
            const savedWork = this.courseWorks.find(item => String(item.id) === String(work?.id))
            if (!savedWork || workAssessmentActivity(this.config?.user?.id, savedWork) || String(savedWork.teaching_course_id) !== String(this.selected_course?.id)) return
            if (results) this.$refs.evaluationImport.openImport(savedWork, false, results)
            else if (quick) this.$refs.evaluationImport.openImport(savedWork, true)
            else this.$refs.evaluationImport.openImport(savedWork)
        },
        async evaluationImported(work) {
            if (String(work.teaching_course_id) !== String(this.selected_course?.id)) return
            this.applySavedCourseWork({ data: work })
            await this.courseStore.loadCourseDetails(work.teaching_course_id, { force: true })
            if (String(work.teaching_course_id) !== String(this.selected_course?.id)) return
            await this.loadCourseTableData(work.teaching_course_id, true)
            this.resetCourseWorkEntryDrafts()
            if (String(this.workDialogForm.id) === String(work.id)) {
                this.startEditingDateWork(work)
            }
        },
        openCourseWorkFromCellEntry(entry) {
            if (this.courseWorkEntrySavingUid) return

            const work = this.courseWorkForCellEntry(entry)
            const courseDate = this.entryDialog.courseDate
            if (!work?.id || !courseDate) return

            this.closeEntryDialog()
            this.openWorkDialog(courseDate)
            this.startEditingDateWork(work)
        },
        async loadCourseEntries(courseId = this.selected_course?.id) {
            if (!courseId || !this.entryStore || !this.behaviourEntryStore) return
            if (this.courseEntriesRequestPromise) return this.courseEntriesRequestPromise

            const requestPromise = Promise.all([
                this.entryStore.indexByCourse(courseId),
                this.behaviourEntryStore.indexByCourse(courseId),
            ])
            this.courseEntriesRequestPromise = requestPromise

            try {
                return await requestPromise
            } finally {
                this.courseEntriesRequestPromise = null
            }
        },
        async loadCurrentCourseView(courseId = this.selected_course?.id) {
            const loaded = await this.loadCourseTableData(courseId)
            if (!loaded && this.tableView === 'attendance' && String(this.selected_course?.id) === String(courseId)) {
                await this.loadCourseWorks(courseId)
            }
        },
        showWebUntisDateStatus(courseDate) {
            const date = this.normalizeDateKey(courseDate.date)
            return Boolean(date && date <= this.todayDateKey)
                && !this.isFreeCourseDate(courseDate) && activeCourseDateHours(courseDate).length > 0
        },
        async refreshWebUntisCourseStatus(courseId) {
            if (Number(this.selected_course?.id) !== courseId) return

            const refreshed = await this.courseStore.loadCourseDetails(courseId, { force: true })
            if (!refreshed && Number(this.selected_course?.id) === courseId) {
                this.notificationStore.notify({ type: 'warning', message: 'Der WebUntis-Status ist gespeichert. Bitte die Kursansicht neu laden.' })
            }
        },
        async loadCourseTableData(courseId = this.selected_course?.id, forceReload = false) {
            if (!courseId || !this.entryStore?.indexTableData || !this.behaviourEntryStore || !this.courseWorkStore) return
            if (!forceReload && String(this.courseTableDataCourseId || '') === String(courseId)) return true
            if (
                this.courseTableDataRequestPromise
                && String(this.courseTableDataRequestCourseId || '') === String(courseId)
            ) {
                if (!forceReload) return this.courseTableDataRequestPromise

                await this.courseTableDataRequestPromise
                if (String(this.selected_course?.id || '') !== String(courseId)) return false
            }

            const requestPromise = this.entryStore.indexTableData(courseId)
            this.courseTableDataErrorId = null
            this.courseTableDataRequestCourseId = courseId
            this.courseTableDataRequestPromise = requestPromise

            try {
                const response = await requestPromise
                if (String(this.selected_course?.id || '') !== String(courseId)) return false
                if (!response) {
                    this.courseTableDataErrorId = this.selected_course.id
                    return false
                }

                this.entryStore.courseEntries = Array.isArray(response.data) ? response.data : []
                this.behaviourEntryStore.courseEntries = Array.isArray(response.behaviour_entries)
                    ? response.behaviour_entries
                    : []
                this.courseWorkStore.courseWorks = Array.isArray(response.course_works) ? response.course_works : []
                this.courseTableDataCourseId = courseId

                return true
            } finally {
                if (this.courseTableDataRequestPromise === requestPromise) {
                    this.courseTableDataRequestCourseId = null
                    this.courseTableDataRequestPromise = null
                }
            }
        },
        async loadCourseWorks(courseId = this.selected_course?.id) {
            if (!courseId || !this.courseWorkStore?.index) return
            if (this.courseWorksRequestPromise) return this.courseWorksRequestPromise

            const requestPromise = this.courseWorkStore.index(courseId)
            this.courseWorksRequestPromise = requestPromise

            try {
                return await requestPromise
            } finally {
                this.courseWorksRequestPromise = null
            }
        },
        applyExerciseDeadline(response) {
            if (!this.applySavedCourseWork(response)) return
            const savedWork = response.data
            if (String(this.workDialogForm.id) !== String(savedWork.id)) return
            if (this.finalDeadlinePending) return
            this.workDialogForm.finish_until_date = savedWork.finish_until_date || null
            this.workDialogForm.finish_until_time = savedWork.finish_until_time || null
            this.workDialogExpectedFinalDeadline = { date: savedWork.finish_until_date || null, time: savedWork.finish_until_time || null }
        },
        applySavedCourseWork(response) {
            const savedWork = response?.data
            if (!savedWork?.id) return false

            const courseWorks = Array.isArray(this.courseWorks) ? [...this.courseWorks] : []
            const savedWorkIndex = courseWorks.findIndex((work) => String(work?.id) === String(savedWork.id))
            if (savedWorkIndex >= 0) {
                courseWorks.splice(savedWorkIndex, 1, savedWork)
            } else {
                courseWorks.push(savedWork)
            }

            this.deadlineNow = Date.now()
            this.courseWorks = courseWorks.sort((first, second) => {
                const dateComparison = String(second?.date_for_all_groups || '')
                    .localeCompare(String(first?.date_for_all_groups || ''))
                if (dateComparison !== 0) return dateComparison

                return Number(second?.id || 0) - Number(first?.id || 0)
            })

            return true
        },
        dateWorkTitleSaved(work) {
            if (!work?.id || String(work.id) !== String(this.workDialogForm.id)) return
            this.workDialogForm.title = work.title
            this.applySavedCourseWork({ data: work })
        },
        courseWorksForDate(courseDate) {
            const date = this.normalizeDateKey(courseDate?.date)
            if (!date) return []

            return (this.courseWorks || [])
                .map((work) => this.courseWorkAssignmentForDate(work, date))
                .filter(Boolean)
        },
        courseWorkTimeline(work) {
            const startDate = this.normalizeDateKey(work?.date_for_all_groups)
            const finishDate = this.normalizeDateKey(work?.finish_until_date)
            if (!work?.id || !startDate || !finishDate || finishDate <= startDate) return null

            const visibleDateKeys = (this.sortedCourseDates || [])
                .map((courseDate) => this.normalizeDateKey(courseDate?.date))
                .filter(Boolean)

            if (!visibleDateKeys.includes(startDate) || !visibleDateKeys.includes(finishDate)) return null
            const finishDateIndex = visibleDateKeys.indexOf(finishDate)

            return {
                arrowDate: visibleDateKeys[finishDateIndex - 1],
                finishDate,
                key: `work-timeline-${work.id}`,
                startDate,
                work,
            }
        },
        courseWorkTimelinesForDate(courseDate) {
            return []
        },
        activateCourseWorkTimelinesForDate(courseDate) {
            const date = this.normalizeDateKey(courseDate?.date)
            if (!date) {
                this.clearHoveredCourseWorkTimelines()
                return
            }

            this.hoveredCourseWorkTimelineKeys = (this.courseWorks || [])
                .map((work) => this.courseWorkTimeline(work))
                .filter((timeline) => (
                    timeline
                    && (timeline.startDate === date || timeline.finishDate === date)
                ))
                .map((timeline) => timeline.key)
        },
        clearHoveredCourseWorkTimelines() {
            this.hoveredCourseWorkTimelineKeys = []
        },
        isCourseWorkTimelineVisible(timeline) {
            return this.hoveredCourseWorkTimelineKeys.includes(timeline?.key)
        },
        courseWorkCompletionAssignment(work) {
            const groups = Array.isArray(work?.groups) ? work.groups : []
            const isGroupWork = Boolean(work?.is_group_work)

            return this.courseWorkAssignmentPayload(
                work,
                isGroupWork ? 'Gruppenarbeit' : 'Einzelarbeit',
                isGroupWork,
                this.courseWorkAffectedStudentCount(groups, !isGroupWork && groups.length === 0)
            )
        },
        courseWorkAssignmentForDate(work, date) {
            if (!work?.id || !date) return null

            if (work.is_group_work) {
                return this.groupWorkAssignmentForDate(work, date)
            }

            const groups = Array.isArray(work.groups) ? work.groups : []
            const fallbackDate = this.normalizeDateKey(work.date_for_all_groups)
            const matchingGroups = groups.filter((group) => (
                (this.normalizeDateKey(group?.date) || fallbackDate) === date
            ))
            const groupDates = groups
                .map((group) => this.normalizeDateKey(group?.date))
                .filter(Boolean)

            if (fallbackDate !== date && !groupDates.includes(date)) {
                return null
            }

            return this.courseWorkAssignmentPayload(
                work,
                'Einzelarbeit',
                false,
                this.courseWorkAffectedStudentCount(matchingGroups, groups.length === 0)
            )
        },
        groupWorkAssignmentForDate(work, date) {
            const groups = Array.isArray(work.groups) ? work.groups : []
            const matchingGroupIndexes = []
            const matchingGroups = []
            const fallbackDate = this.normalizeDateKey(work.date_for_all_groups)
            const hasExplicitGroupDates = groups.some((group) => this.normalizeDateKey(group?.date))

            groups.forEach((group, index) => {
                const groupDate = this.normalizeDateKey(group?.date) || fallbackDate
                if (groupDate === date) {
                    matchingGroupIndexes.push(index + 1)
                    matchingGroups.push(group)
                }
            })

            if (!matchingGroupIndexes.length && (hasExplicitGroupDates || fallbackDate !== date)) {
                return null
            }

            const totalGroups = groups.length
            const suffix = matchingGroupIndexes.length && matchingGroupIndexes.length < totalGroups
                ? `Gr. ${matchingGroupIndexes.join(', ')}`
                : 'Gruppenarbeit'

            return this.courseWorkAssignmentPayload(
                work,
                suffix,
                true,
                this.courseWorkAffectedStudentCount(matchingGroups)
            )
        },
        courseWorkAffectedStudentCount(groups, fallbackToCourse = false) {
            const assignedStudentIds = new Set(
                (Array.isArray(groups) ? groups : []).flatMap((group) => (
                    Array.isArray(group?.student_ids)
                        ? group.student_ids.filter(Boolean).map((studentId) => String(studentId))
                        : []
                ))
            )
            if (assignedStudentIds.size || !fallbackToCourse) return assignedStudentIds.size

            return Array.isArray(this.sortedSelectedStudents) ? this.sortedSelectedStudents.length : 0
        },
        courseWorkAssignmentPayload(work, suffix, isGroupWork = false, affectedStudentCount = 0) {
            const type = String(work.type || 'Arbeit').trim()
            const title = String(work.title || '').trim()
            const baseLabel = title ? `${type}: ${title}` : type
            const label = suffix ? `${baseLabel} (${suffix})` : baseLabel

            return {
                affectedStudentCount,
                completion: this.workCompletionCounts(work),
                deadlineExpired: workAutomationEnabled(work) && workDeadlineExpired(work, this.deadlineNow),
                evaluationsComplete: this.workEvaluationsComplete(work),
                submissionCheckComplete: this.workSubmissionCheckComplete(work),
                id: work.id,
                isGroupWork,
                key: `${work.id}-${suffix || 'work'}`,
                label,
                scope: suffix || (isGroupWork ? 'Gruppenarbeit' : 'Einzelarbeit'),
                title: label,
                work,
            }
        },
        refreshDeadlineClock() {
            this.deadlineNow = Date.now()
            this.courseWorkStore?.refreshResultMailEvidence(this.selected_course?.id, this.deadlineNow)
        },
        workCompletionLabel(work, completed) {
            if (!workAutomationEnabled(work)) return manualWorkStatusLabel(work)
            if (typeof work?.status?.completion_override === 'boolean') {
                return work.status.completion_override ? 'Manuell als abgeschlossen markiert.' : 'Manuell als offen markiert.'
            }
            return completed ? 'Arbeit abgeschlossen.' : 'Arbeit noch nicht vollständig abgeschlossen.'
        },
        workEvaluationsComplete(work) {
            if (!workAutomationEnabled(work)) return false
            const counts = this.workCompletionCounts(work)
            if (!counts.completed || counts.open) return false
            const groups = Array.isArray(work?.groups) ? work.groups : []
            const assignedIds = new Set(groups.flatMap(group => (group.student_ids || []).map(String)))
            const expectedIds = (this.sortedSelectedStudents || []).map(student => this.registeredStudentUserId(student))
                .filter(id => id && (!work.is_group_work || assignedIds.has(String(id))))
            return expectedIds.every(id => {
                const assessment = currentAssessmentRecord(work, id)
                return !assessment || assessment.evaluation_state === 'complete'
            })
        },
        workSubmissionCheckComplete(work) {
            if (!workAutomationEnabled(work)) return false
            const check = work.submission_check_status
            if (check?.complete !== true || !workDeadlineExpired(work, this.deadlineNow)
                || check.deadline_date !== work.finish_until_date || check.deadline_time !== work.finish_until_time) return false
            const assignedIds = new Set((work.groups || []).flatMap(group => (group.student_ids || []).map(String)))
            const expectedIds = [...new Set((this.sortedSelectedStudents || []).map(student => this.registeredStudentUserId(student))
                .filter(id => id && (!work.is_group_work || assignedIds.has(String(id)))).map(String))].sort()
            return expectedIds.length > 0 && JSON.stringify(expectedIds) === JSON.stringify((check.student_ids || []).map(String).sort())
        },
        workCompletionCounts(work) {
            const groups = Array.isArray(work?.groups) ? work.groups : []
            const activeIds = (this.sortedSelectedStudents || [])
                .map(student => this.registeredStudentUserId(student))
                .filter(Boolean).map(String)
            const assignedIds = new Set(groups.flatMap(group => (group.student_ids || []).map(String)))
            const expectedIds = [...new Set(activeIds)].filter(id => !work.is_group_work || assignedIds.has(id))
            const hasGrade = value => value !== null && value !== undefined
                && String(value).trim() !== '' && !['NA', 'VL', 'F'].includes(String(value).trim())
            const completed = expectedIds.filter(studentId => groups.some(group => {
                if (!(group.student_ids || []).some(id => String(id) === studentId)) return false
                const points = Array.isArray(group.points)
                    ? group.points.find(item => String(item.student_id) === studentId)?.points
                    : group.points?.[studentId]?.points ?? group.points?.[studentId]
                if (hasGrade(points)) return true
                const grades = Array.isArray(group.grades)
                    ? group.grades.find(item => String(item.student_id) === studentId)?.grade
                    : group.grades?.[studentId]?.grade ?? group.grades?.[studentId]
                return hasGrade(grades) || (!group.use_individual_grades && hasGrade(group.grade))
            })).length

            return { completed, open: expectedIds.length - completed }
        },
        courseDateColumnMarkingColor(courseDate) {
            if (this.worksVisible === false || !this.uses_entry_areas_for_grading_schema) return null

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

            const markedAssignment = this.courseWorksForDate(courseDate)
                .find((assignment) => markedDefinitionsByType.has(String(assignment?.work?.type || '')))

            return markedAssignment
                ? markedDefinitionsByType.get(String(markedAssignment.work.type))
                : null
        },
        courseDateColumnMarkingClass(courseDate) {
            const color = this.courseDateColumnMarkingColor(courseDate)

            const outlined = this.outlinedCourseDateKey && this.normalizeDateKey(courseDate?.date) === this.outlinedCourseDateKey
            const hovered = this.hoveredCourseDateColumnKey
                && this.hoveredCourseDateColumnKey === this.courseDateScrollKey(courseDate)

            return [
                color ? `course-table-column--marked-${color}` : null,
                outlined ? 'course-table-column--current' : null,
                hovered ? 'course-table-column--hovered' : null,
            ].filter(Boolean).join(' ') || null
        },
        courseDateContentPreview(courseDate) {
            const content = String(courseDate?.content || '').trim()
            if (!content) return ''

            const contentWithSpacing = content
                .replace(/<br\s*\/?>/gi, ' ')
                .replace(/<\/(?:div|h[1-6]|li|p)>/gi, ' ')

            if (typeof DOMParser === 'undefined') {
                return contentWithSpacing
                    .replace(/<[^>]*>/g, ' ')
                    .replace(/\s+/g, ' ')
                    .trim()
            }

            const document = new DOMParser().parseFromString(contentWithSpacing, 'text/html')

            return String(document.body.textContent || '')
                .replace(/\s+/g, ' ')
                .trim()
        },
        courseDateFormattedContent(courseDate) {
            const content = String(courseDate?.content || '').trim()
            if (!content) return ''

            if (typeof DOMParser === 'undefined') {
                const characterEntities = {
                    '&': '&amp;',
                    '<': '&lt;',
                    '>': '&gt;',
                    '"': '&quot;',
                    "'": '&#039;',
                }

                return content.replace(/[&<>"']/g, (character) => characterEntities[character])
            }

            const document = new DOMParser().parseFromString(content, 'text/html')
            const elements = Array.from(document.body.querySelectorAll('*'))

            elements.forEach((element) => {
                const tagName = element.tagName.toLowerCase()

                if (courseContentBlockedTags.has(tagName)) {
                    element.remove()
                    return
                }

                if (!courseContentAllowedTags.has(tagName)) {
                    element.replaceWith(...element.childNodes)
                    return
                }

                Array.from(element.attributes).forEach((attribute) => element.removeAttribute(attribute.name))
            })

            return document.body.innerHTML
        },
        openContentDialog(courseDate) {
            this.contentDialog = {
                content: courseDate?.content || '',
                courseDate,
                open: true,
            }
        },
        applyCurriculumContentToContentDialog() {
            if (this.contentSaving || !this.contentDialogCurriculumContent.length) return

            const curriculumContent = this.contentDialogCurriculumContent
                .map((content) => `<p>${this.escapeCourseContentText(content)}</p>`)
                .join('')
            const currentContent = String(this.contentDialog.content || '').trim()

            this.contentDialog.content = currentContent
                ? `${currentContent}${curriculumContent}`
                : curriculumContent
        },
        escapeCourseContentText(content) {
            const characterEntities = {
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#039;',
            }

            return String(content || '').replace(/[&<>"']/g, (character) => characterEntities[character])
        },
        closeContentDialog() {
            if (this.contentSaving) return

            this.contentDialog = {
                content: '',
                courseDate: null,
                open: false,
            }
        },
        queueWebUntisContentTransfer(operation) {
            const { courseDate, content, webUntisSaved, webUntisTransfer } = this.contentDialog
            if (this.contentSaving || webUntisTransfer?.id !== operation || (content ?? '') !== webUntisSaved?.draft) return

            this.closeContentDialog()
            this.notificationStore.notify({ type: 'info', message: 'In Schooltool gespeichert. WebUntis-Übertragung eingereiht.' })
            void watchQueuedWebUntisTransfer(courseDate.id, operation, this.notificationStore.notify)
        },
        finishWebUntisContentTransfer(operation) {
            if (this.contentDialog.webUntisTransfer?.id !== operation) return

            const savedDraft = this.contentDialog.webUntisSaved?.draft
            this.contentDialog.webUntisTransfer = null
            this.contentDialog.webUntisBusy = false
            this.notificationStore.notify({ type: 'success', message: 'Stoff in Schooltool und WebUntis gespeichert.' })
            if ((this.contentDialog.content ?? '') === savedDraft) this.closeContentDialog()
        },
        async navigateContentDialogDate(offset) {
            if (this.contentSaving || ![-1, 1].includes(Number(offset))) return

            const targetCourseDate = this.sortedCourseDates[this.contentDialogCourseDateIndex + Number(offset)]
            if (!targetCourseDate) return

            const currentContent = String(this.contentDialog.content ?? '')
            const savedContent = this.contentDialog.webUntisSaved?.draft
                ?? String(this.contentDialog.courseDate?.content ?? '')

            if (currentContent !== savedContent) {
                const wasSaved = await this.saveContentDialog(false)
                if (!wasSaved) return
            }

            this.openContentDialog(targetCourseDate)
        },
        async saveContentDialog(closeAfterSave = true, saveToWebUntis = false) {
            const courseDate = this.contentDialog.courseDate
            const course = this.selected_course
            if (this.contentSaving || !courseDate?.id || !this.courseDateStore || !this.courseStore) return false
            if (saveToWebUntis && (!course?.id || !this.showWebUntisContentAction || this.webUntisContentHint)) return false

            const draft = this.contentDialog.content ?? ''
            this.contentSaving = true
            this.contentSavingToWebUntis = saveToWebUntis
            this.contentDialog.webUntisError = ''
            let wasSaved = false

            try {
                const previousSave = saveToWebUntis && this.contentDialog.webUntisSaved?.draft === draft
                    ? this.contentDialog.webUntisSaved.courseDate
                    : null
                const saved = previousSave ?? await this.courseDateStore.update({
                    id: courseDate.id, date: courseDate.date, content: draft,
                })
                if (!saved) return false

                if (saveToWebUntis) {
                    if (String(saved.id) !== String(courseDate.id) || saved.date !== courseDate.date
                        || !Object.hasOwn(saved, 'content') || this.selected_course?.id !== course.id
                        || this.selected_course?.school_id !== course.school_id) {
                        this.contentDialog.webUntisError = 'Der gespeicherte Termin konnte nicht bestätigt werden. Bitte den Stoff in Schooltool prüfen.'
                        return false
                    }
                    if (!previousSave) {
                        this.applyUpdatedCourseDate(saved, true)
                        this.contentDialog.webUntisSaved = { draft, courseDate: saved }
                    }

                    if (this.isFreeCourseDate(saved) || !activeCourseDateHours(saved).length) {
                        this.contentDialog.webUntisError = 'In Schooltool gespeichert. Der Termin ist in Schooltool entfallen.'
                        return false
                    }

                    try {
                        const { data: result } = await axios.post(webuntisStoff.url(saved.id), {
                            savedContent: saved.content,
                        })
                        if (result?.id && result?.state) {
                            this.contentDialog.webUntisTransfer = result
                            this.contentDialog.webUntisBusy = result.state === 'checking'
                                ? !result.loginReady
                                : ['queued', 'running'].includes(result.state)
                            return true
                        }
                        if (result?.ok !== true) {
                            this.contentDialog.webUntisError = `In Schooltool gespeichert. ${result?.message || 'WebUntis konnte nicht bestätigt werden.'}`
                            return false
                        }
                    } catch (error) {
                        this.contentDialog.webUntisError = `In Schooltool gespeichert. ${error.response?.data?.message || 'WebUntis konnte nicht bestätigt werden.'}`
                        return false
                    }
                    this.notificationStore.notify({ type: 'success', message: 'Stoff in Schooltool und WebUntis gespeichert.' })
                } else {
                    await this.courseStore.index()
                }

                wasSaved = true
            } finally {
                this.contentSaving = false
                this.contentSavingToWebUntis = false
            }

            if (wasSaved && closeAfterSave) this.closeContentDialog()

            return wasSaved
        },
        isContentDialogCellSelected(courseDate) {
            if (!this.contentDialog.open) return false

            return this.courseDateScrollKey(this.contentDialog.courseDate) === this.courseDateScrollKey(courseDate)
        },
        openWorkDateCell(courseDate, event) {
            const trigger = this.v4Layout ? event.currentTarget.querySelector('.course-date-cell-action') : null
            this.openWorkDialog(courseDate, trigger)
        },
        openWorkCard(courseDate, work, event) {
            if (this.v4Layout) return
            event.stopPropagation()
            this.openExistingWorkDialog(courseDate, work)
        },
        openWorkDialog(courseDate, trigger = null) {
            this.workDialogDirect = false
            this.workDialogTrigger = this.v4Layout ? trigger : null
            const shouldStartCreating = !this.v4Layout && this.courseWorksForDate(courseDate).length === 0

            this.cancelDateWorkForm()
            this.workDialog = {
                courseDate,
                open: true,
            }
            if (shouldStartCreating) {
                this.startCreatingDateWork()
            }
        },
        openNewWorkDialog(courseDate) {
            this.cancelDateWorkForm()
            this.workDialog = {
                courseDate,
                open: true,
            }
            this.startCreatingDateWork()
            this.workDialogDirect = true
        },
        openExistingWorkDialog(courseDate, work) {
            if (!work?.id) return

            this.openWorkDialog(courseDate)
            this.startEditingDateWork(work)
            this.workDialogDirect = true
        },
        closeWorkDialog() {
            if (this.workSaving || this.workDeleting || this.workExerciseBusy) return

            this.cancelDateWorkForm()
            this.workDialogDirect = false
            this.closeDeleteWorkDialog()
            this.workDialog = {
                courseDate: null,
                open: false,
            }
        },
        restoreWorkDialogFocus() {
            if (this.workDialog.open) return
            this.workDialogTrigger?.focus({ preventScroll: true })
            this.workDialogTrigger = null
        },
        isWorkDialogCellSelected(courseDate) {
            if (!this.workDialog.open) return false

            return this.courseDateScrollKey(this.workDialog.courseDate) === this.courseDateScrollKey(courseDate)
        },
        emptyDateWorkForm() {
            const workDate = this.normalizeDateKey(this.workDialog.courseDate?.date)

            return {
                maximum_plus: null,
                date_for_all_groups: workDate,
                description: '',
                finish_until_date: workDate,
                finish_until_time: '',
                groups: [],
                group_size: null,
                id: null,
                is_group_work: false,
                automation_enabled: true,
                submission_method: null,
                is_random_groups: false,
                status: [],
                teaching_course_id: this.selected_course?.id || null,
                title: '',
                type: '',
            }
        },
        startCreatingDateWork() {
            this.resetDateHandshake?.()
            this.workDialogGradingSnapshot = null
            this.workDialogForm = this.emptyDateWorkForm()
            this.workDialogForm.automation_enabled = null
            this.workDialogExpectedFinalDeadline = null
            this.workDialogDeadlineConflict = null
            this.workDialogDateEditing = false
            this.workDialogModeDraft = false
            this.workDialogModeEditing = false
            this.workDialogTab = 'work'
            this.workDialogTypeDraft = ''
            this.workDialogTypeEditing = false
            this.workDialogFormOpen = true
        },
        startEditingDateWork(work) {
            if (!work?.id) return
            this.workDialogGradingSnapshot = null
            this.workMetadataNotice = ''
            this.workDialogExpectedFinalDeadline = { date: this.normalizeDateKey(work.finish_until_date) || null, time: work.finish_until_time || null }
            this.workDialogDeadlineConflict = null

            const groups = this.cloneDateWorkGroups(work.groups)

            this.workDialogForm = {
                ...this.emptyDateWorkForm(),
                ...work,
                automation_enabled: workAutomationEnabled(work),
                date_for_all_groups: this.normalizeDateKey(work.date_for_all_groups),
                description: String(work.description || ''),
                finish_until_date: this.normalizeDateKey(work.finish_until_date),
                finish_until_time: work.finish_until_time || '',
                groups: work.is_group_work && this.isGeneratedEmptyIndividualWorkGroups(groups) ? [] : groups,
                is_group_work: !!work.is_group_work,
                status: Array.isArray(work.status) ? work.status : [],
                title: String(work.title || ''),
                type: String(work.type || ''),
            }
            this.workDialogDateEditing = false
            this.workDialogModeDraft = false
            this.workDialogModeEditing = false
            this.workDialogTab = 'work'
            this.workDialogTypeDraft = ''
            this.workDialogTypeEditing = false
            this.workDialogFormOpen = true
        },
        openDateWorkGrading() {
            const tab = this.workDialogForm.is_group_work ? 'groups' : 'students'
            this.startDateWorkGrading(tab)
            this.workDialogTab = tab
        },
        startDateWorkGrading(tab) {
            if (!this.workDialogForm.id || this.workDialogGradingSnapshot || !['students', 'groups'].includes(tab)) return
            const { groups, group_size, is_random_groups, is_group_work } = this.workDialogForm
            this.workDialogGradingSnapshot = {
                groups: this.cloneDateWorkGroups(groups),
                group_size,
                is_random_groups,
            }
        },
        returnToDateWorkAfterGrading() {
            this.workDialogTab = 'work'
        },
        cloneDateWorkGroups(groups) {
            const cloneStudentValues = (values) => {
                if (Array.isArray(values)) {
                    return values.map((value) => (
                        value && typeof value === 'object' ? { ...value } : value
                    ))
                }
                if (values && typeof values === 'object') {
                    return Object.fromEntries(Object.entries(values).map(([studentId, value]) => [
                        studentId,
                        value && typeof value === 'object' ? { ...value } : value,
                    ]))
                }

                return []
            }

            return (Array.isArray(groups) ? groups : []).map((group) => ({
                ...group,
                comments: cloneStudentValues(group?.comments),
                grades: cloneStudentValues(group?.grades),
                points: cloneStudentValues(group?.points),
                student_ids: Array.isArray(group?.student_ids) ? [...group.student_ids] : [],
            }))
        },
        beginDateWorkTypeEditing() {
            this.workMetadataInitialValue = this.savedWorkDialogWork?.type || null
            this.workDialogTypeDraft = this.workMetadataInitialValue
            this.workDialogTypeMaximumPlusDraft = this.workDialogForm.maximum_plus ?? ''
            this.workMetadataError = ''
            this.workMetadataNotice = ''
        },
        cancelDateWorkTypeEditing() {
            this.workDialogTypeDraft = ''
            this.workDialogTypeEditing = false
        },
        async confirmDateWorkTypeEditing() {
            if (!this.canConfirmDateWorkType) return

            const payload = { type: this.workDialogTypeDraft, expected_type: this.workMetadataInitialValue }
            if (this.dateWorkTypeRequiresMaximumPlus) payload.maximum_plus = Number(this.workDialogTypeMaximumPlusDraft)
            if (await this.saveDateWorkMetadata(payload, 'type', 'Typ gespeichert.')) this.cancelDateWorkTypeEditing()
        },
        beginDateWorkModeEditing() {
            this.workMetadataInitialValue = Boolean(this.savedWorkDialogWork?.is_group_work)
            this.workDialogModeDraft = this.workMetadataInitialValue
            this.workMetadataError = ''
            this.workMetadataNotice = ''
        },
        cancelDateWorkModeEditing() {
            this.workDialogModeDraft = false
            this.workDialogModeEditing = false
        },
        async confirmDateWorkModeEditing() {
            if (!this.canConfirmDateWorkMode) return

            const payload = { is_group_work: this.workDialogModeDraft, expected_is_group_work: this.workMetadataInitialValue }
            if (await this.saveDateWorkMetadata(payload, 'is_group_work', 'Arbeitsform gespeichert.')) this.cancelDateWorkModeEditing()
        },
        async saveDateWorkMetadata(payload, field, successMessage) {
            const workId = this.workDialogForm.id
            const courseId = this.selected_course?.id
            this.workMetadataSaving = true
            this.workMetadataError = ''
            try {
                const { data } = await axios.put(updateCourseWork.url(workId), payload)
                const saved = data?.data
                if (String(saved?.id) !== String(workId) || saved[field] !== payload[field]) {
                    throw new Error('Die Änderung konnte nicht bestätigt werden.')
                }
                if (String(this.selected_course?.id) !== String(courseId)) return true

                this.applySavedCourseWork({ data: saved })
                if (String(this.workDialogForm.id) === String(workId)) {
                    if (field === 'type') {
                        this.workDialogForm.type = saved.type
                        this.workDialogForm.maximum_plus = saved.maximum_plus ?? null
                    } else {
                        this.workDialogForm.is_group_work = saved.is_group_work
                        this.workDialogForm.group_size = saved.group_size ?? null
                        this.workDialogForm.is_random_groups = Boolean(saved.is_random_groups)
                        this.workDialogForm.groups = this.cloneDateWorkGroups(saved.groups)
                    }
                    this.workMetadataNotice = successMessage
                }
                void this.loadCourseTableData(courseId, true)
                return true
            } catch (error) {
                this.workMetadataError = Object.values(error.response?.data?.errors || {}).flat()[0]
                    || error.response?.data?.message || 'Die Änderung konnte nicht bestätigt werden. Bitte erneut versuchen.'
                return false
            } finally {
                this.workMetadataSaving = false
            }
        },
        beginWorkDialogDateEditing() {
            if (this.assessmentLocked) return
            if (!this.workDialogFormOpen || this.workSaving) return

            this.workDialogDateEditing = true
        },
        applyWorkDialogDate(value) {
            if (this.assessmentLocked) return
            const date = this.normalizeDateKey(value)
            if (!date) return

            const courseDate = this.sortedCourseDates.find((item) => this.normalizeDateKey(item?.date) === date) || { date }
            this.workDialogForm.date_for_all_groups = date
            if (Array.isArray(this.workDialogForm.groups)) {
                this.workDialogForm.groups.forEach((group) => {
                    group.date = date
                })
            }
            this.workDialogGradingSnapshot?.groups.forEach((group) => {
                group.date = date
            })
            this.workDialog = {
                ...this.workDialog,
                courseDate,
            }
            this.workDialogDateEditing = false
        },
        applyWorkDialogFinalDeadline({ date, time }) {
            if (this.assessmentLocked) return
            if (this.workSaving) return
            this.workDialogForm.finish_until_date = this.normalizeDateKey(date) || null
            this.workDialogForm.finish_until_time = time
        },
        beginWorkDialogGroupDateEditing(groupIndex) {
            if (this.workSaving || !this.workDialogGroups[groupIndex]) return

            this.workDialogGroupDateEditingIndex = groupIndex
            this.workDialogGroupDateMenuOpen = true
        },
        handleWorkDialogGroupDateMenu(isOpen) {
            this.workDialogGroupDateMenuOpen = isOpen
            if (!isOpen) {
                this.workDialogGroupDateEditingIndex = null
            }
        },
        applyWorkDialogGroupDate(groupIndex, value) {
            const date = this.normalizeDateKey(value)
            const group = this.workDialogGroups[groupIndex]
            if (!date || !group) return

            group.date = date
            this.workDialogGroupDateMenuOpen = false
            this.workDialogGroupDateEditingIndex = null
        },
        openRandomGroupsDialog() {
            const savedGroupSize = Number(this.workDialogForm.group_size)
            const isSavedGroupSizeValid = Number.isInteger(savedGroupSize)
                && savedGroupSize >= 2
                && savedGroupSize <= this.maxRandomGroupSize

            this.randomGroupsDialog = {
                groupSize: isSavedGroupSizeValid ? savedGroupSize : 2,
                open: true,
            }
        },
        closeRandomGroupsDialog() {
            this.randomGroupsDialog.open = false
        },
        confirmRandomGroupSize() {
            if (!this.canConfirmRandomGroupSize) return

            const groupSize = Number(this.randomGroupsDialog.groupSize)

            this.workDialogForm.group_size = groupSize
            this.workDialogForm.is_random_groups = true
            this.generateRandomWorkDialogGroups(groupSize)
            this.closeRandomGroupsDialog()
        },
        generateRandomWorkDialogGroups(groupSize) {
            const studentIds = this.sortedSelectedStudents
                .map((student) => this.registeredStudentUserId(student) || student?.id)
                .filter(Boolean)
            const shuffledStudentIds = [...new Set(studentIds)]

            for (let currentIndex = shuffledStudentIds.length - 1; currentIndex > 0; currentIndex -= 1) {
                const randomIndex = Math.floor(Math.random() * (currentIndex + 1))
                ;[shuffledStudentIds[currentIndex], shuffledStudentIds[randomIndex]] = [
                    shuffledStudentIds[randomIndex],
                    shuffledStudentIds[currentIndex],
                ]
            }

            let startIndex = 0
            const studentGroups = this.randomGroupSizes(shuffledStudentIds.length, groupSize).map((size) => {
                const studentGroup = shuffledStudentIds.slice(startIndex, startIndex + size)
                startIndex += size

                return studentGroup
            })

            this.workDialogForm.groups = studentGroups.map((groupStudentIds) => ({
                _is_new: true,
                student_ids: groupStudentIds,
                date: this.workDialogForm.date_for_all_groups || '',
                comment: '',
                grade: '',
                grades: [],
                comments: [],
                points: [],
                use_individual_grades: false,
            }))
        },
        randomGroupSizes(studentCount, groupSize) {
            const groupSizes = []

            for (let remainingStudents = studentCount; remainingStudents > 0; remainingStudents -= groupSize) {
                groupSizes.push(Math.min(groupSize, remainingStudents))
            }

            if (groupSizes.length > 1 && groupSizes.at(-1) === 1) {
                groupSizes[0] += 1
                groupSizes.pop()
            }

            return groupSizes
        },
        cancelDateWorkEdit() {
            if (!this.workDialogGradingSnapshot) {
                this.cancelDateWorkForm(true)
                return
            }

            Object.assign(this.workDialogForm, this.workDialogGradingSnapshot)
            this.closeRandomGroupsDialog()
            this.closeWorkDialogGroupDetails()
            this.handleWorkDialogGroupDateMenu(false)
            this.returnToDateWorkAfterGrading()
        },
        cancelDateWorkForm(closeDirect = false) {
            if (this.workExerciseBusy) return
            this.resetDateHandshake?.()
            this.closeRandomGroupsDialog()
            this.workDialogGradingSnapshot = null
            this.workMetadataNotice = ''
            this.workDialogForm = this.emptyDateWorkForm()
            this.workDialogDateEditing = false
            this.workDialogGroupDetails = {
                groupIndex: null,
                open: false,
            }
            this.workDialogGroupDateEditingIndex = null
            this.workDialogGroupDateMenuOpen = false
            this.workDialogModeDraft = false
            this.workDialogModeEditing = false
            this.workDialogTab = 'work'
            this.workDialogTypeDraft = ''
            this.workDialogTypeEditing = false
            this.workDialogFormOpen = false
            if (closeDirect && this.workDialogDirect) {
                this.workDialogDirect = false
                this.workDialog = { courseDate: null, open: false }
            }
        },
        async saveDateWork() {
            if (this.workSaving || !this.canSaveDateWork) return
            const requiresMaximum = requiresWorkMaximumPlus(this.selected_course, this.workDialogForm.type)
            if (requiresMaximum && workMaximumPlusError(this.workDialogForm.maximum_plus)) return
            const mode = this.courseWorkGradeInputModeForType(this.workDialogForm.type)
            if (this.workDialogForm.groups.some((group) => {
                const grades = group.use_individual_grades ? (group.grades || []).map((item) => item.grade) : [group.grade]
                return grades.some((grade) => (
                    (['plus', 'plus_minus', 'points'].includes(mode) || ['NA', 'VL', 'F'].includes(String(grade ?? '').trim()))
                    && this.gradeInputValidation(grade, mode, this.workDialogForm.type) !== true
                ))
            })) return

            const returnToWork = Boolean(this.workDialogGradingSnapshot)
            this.workSaving = true
            this.dateWorkCreating = !this.workDialogForm.id
            try {
                const gradeInputMode = this.courseWorkGradeInputModeForType(this.workDialogForm.type)
                const payload = {
                    ...this.workDialogForm,
                    date_for_all_groups: this.normalizeDateKey(this.workDialogForm.date_for_all_groups)
                        || this.normalizeDateKey(this.workDialog.courseDate?.date)
                        || null,
                    description: String(this.workDialogForm.description || '').trim() || null,
                    finish_until_date: this.normalizeDateKey(this.workDialogForm.finish_until_date) || null,
                    finish_until_time: this.workDialogForm.finish_until_time || null,
                    groups: this.courseWorkGroupsForGradeInputMode(this.workDialogForm.groups, gradeInputMode),
                    teaching_course_id: this.selected_course?.id || this.workDialogForm.teaching_course_id,
                    title: String(this.workDialogForm.title || '').trim() || null,
                    type: this.workDialogForm.type || null,
                }
                if (this.workDialogForm.id) delete payload.title
                const hasDeadlineDraft = this.finalDeadlinePending
                if (payload.id && this.workDialogExpectedFinalDeadline) {
                    if (hasDeadlineDraft || this.savedWorkDialogWork?.status?.final_deadline_sync_pending) {
                        payload.expected_final_deadline = this.workDialogExpectedFinalDeadline
                    } else {
                        delete payload.finish_until_date
                        delete payload.finish_until_time
                    }
                }
                if (requiresMaximum) payload.maximum_plus = Number(this.workDialogForm.maximum_plus)
                else delete payload.maximum_plus
                let response
                const creationUserId = useAdminStore().config?.user?.id
                if (!payload.id) {
                    try {
                        this.dateHandshakePendingCreation ||= JSON.parse(JSON.stringify({ ...payload, creation_request_id: workCreationRequest(creationUserId, payload.teaching_course_id) }))
                        response = (await axios.post('/api/admin/teaching/course_works', this.dateHandshakePendingCreation)).data
                        if (!response?.data?.id) throw new Error('Die Arbeitskennung fehlt. Bitte denselben Anlageversuch erneut prüfen.')
                        clearWorkCreation(creationUserId, payload.teaching_course_id)
                        this.dateHandshakePendingCreation = null
                    } catch (exception) {
                        if (exception.response?.status === 422) {
                            clearWorkCreation(creationUserId, payload.teaching_course_id)
                            this.dateHandshakePendingCreation = null
                        }
                        this.dateHandshakeNotice = exception.response?.status === 409
                            ? 'Ein früherer Anlageversuch mit anderen Angaben besteht bereits. Bitte die Arbeitenübersicht prüfen.'
                            : [401, 403, 404, 422].includes(exception.response?.status) ? exception.response.data?.message || 'Bitte die Angaben prüfen.'
                                : 'Die Anlage konnte nicht bestätigt werden. Erneut speichern prüft die ursprünglichen Angaben desselben Anlageversuchs.'
                        return
                    }
                } else {
                    const onDeadlineConflict = deadline => {
                        if (String(this.workDialogForm.id) !== String(payload.id)) return
                        this.workDialogExpectedFinalDeadline = deadline
                        this.workDialogDeadlineConflict = deadline
                        if (!hasDeadlineDraft) {
                            this.workDialogForm.finish_until_date = deadline.date
                            this.workDialogForm.finish_until_time = deadline.time
                        }
                    }
                    response = payload.expected_final_deadline
                        ? await this.courseWorkStore.update(payload, onDeadlineConflict)
                        : await this.courseWorkStore.update(payload)
                }

                if (!response) return
                if (returnToWork && String(response.data?.id) !== String(payload.id)) return

                this.applySavedCourseWork(response)
                if (!payload.id) {
                    this.startEditingDateWork(response.data)
                    this.dateHandshakeNotice = ''
                    await this.loadCourseTableData(this.selected_course?.id, true)
                    return
                }
                await this.loadCourseTableData(this.selected_course?.id, true)
                if (returnToWork) {
                    const savedWork = this.savedWorkDialogWork
                    if (!savedWork) this.applySavedCourseWork(response)
                    this.startEditingDateWork(savedWork || response.data)
                    this.returnToDateWorkAfterGrading()
                } else this.cancelDateWorkForm(true)
            } finally {
                this.dateWorkCreating = false
                this.workSaving = false
            }
        },
        resetDateHandshake() {
            this.dateCreationReady = false
            this.dateHandshakePendingCreation = null
            this.dateHandshakeAwaitingLink = false
            this.dateHandshakeInlineStarted = false
            this.dateHandshakeNotice = ''
        },
        async resumeDateHandshakeLink(savedWork = null) {
            const work = savedWork || this.savedWorkDialogWork || this.workDialogForm
            if (!work?.id) return
            await this.$nextTick()
            this.dateHandshakeInlineStarted = true
            await this.$refs.creationLink.openLink(work, null, true)
        },
        async recoverDateHandshakeCreation() {
            const userId = useAdminStore().config?.user?.id
            const courseId = this.selected_course?.id
            const requestId = pendingWorkCreation(userId, courseId)
            if (!requestId || !await this.courseWorkStore.index(courseId)) return
            const work = this.courseWorks.find(item => item.status?.creation_receipt?.id === requestId
                && String(item.status.creation_receipt.user_id) === String(userId))
            if (!work) {
                this.dateHandshakeNotice = 'Die Anlage ist noch nicht bestätigt. Bitte denselben Anlageversuch erneut speichern.'
                return
            }
            clearWorkCreation(userId, courseId)
            this.dateHandshakePendingCreation = null
            this.startEditingDateWork(work)
            this.dateHandshakeAwaitingLink = work.status.creation_receipt.awaits_module_link === true
            this.dateHandshakeNotice = this.dateHandshakeAwaitingLink
                ? 'Die Arbeit wurde gefunden. Bitte die Lernmodul-Verknüpfung abschließen.' : ''
        },
        dateHandshakeLinkSaved(work) {
            if (String(work?.id) === String(this.workDialogForm.id)) this.dateHandshakeNotice = 'Das Lernmodul ist verknüpft. Der Prüfungsordner ist noch nicht bestätigt.'
        },
        dateHandshakeLinked(work) {
            if (String(work?.id) !== String(this.workDialogForm.id)) return
            this.dateHandshakeAwaitingLink = false
            this.dateHandshakeInlineStarted = false
            this.dateHandshakeNotice = ''
        },
        deferDateHandshakeLink(linked = false) {
            this.dateHandshakeAwaitingLink = false
            this.dateHandshakeInlineStarted = false
            this.dateHandshakeNotice = linked ? 'Das Lernmodul ist verknüpft. Der Prüfungsordner ist noch nicht bestätigt.'
                : 'Die Arbeit ist gespeichert. Die Lernmodul-Verknüpfung ist noch nicht bestätigt.'
        },
        openDeleteWorkDialog(work) {
            if (!work?.id || this.assessmentActivity(work) || this.workSaving || this.workDeleting || this.workExerciseBusy || this.completionSavingId) return

            this.workDeleteProgress = null
            this.deleteWorkDialog = {
                open: true,
                work,
            }
        },
        closeDeleteWorkDialog() {
            if (this.workDeleting) return

            this.deleteWorkDialog = {
                open: false,
                work: null,
            }
        },
        async confirmDeleteDateWork() {
            const work = this.deleteWorkDialog.work
            if (!work?.id || workAssessmentActivity(this.config?.user?.id, work) || this.workDeleting || this.workSaving) return

            this.workDeleting = true
            this.workDeleteProgress = { state: 'running', active: null, completed: [], skipped: [], steps: ['delete_check', 'delete_folders', 'delete_mc_files', 'delete_records'] }
            try {
                const deleted = await this.courseWorkStore.destroy(work.id, progress => { this.workDeleteProgress = progress })
                if (!deleted) {
                    if (this.workDeleteProgress?.state === 'running') this.workDeleteProgress = { ...this.workDeleteProgress, state: 'failed' }
                    return
                }

                forgetAssessmentRun(workDropboxKey(this.config?.user?.id, work))
                if (String(this.workDialogForm.id) === String(work.id)) {
                    this.cancelDateWorkForm(true)
                }
                await this.loadCourseTableData(this.selected_course?.id, true)
                this.deleteWorkDialog = {
                    open: false,
                    work: null,
                }
            } finally {
                this.workDeleting = false
            }
        },
        registeredStudentUserId(student) {
            if (!student) return null
            if (Object.prototype.hasOwnProperty.call(student, 'user_id')) {
                return student.user_id || null
            }

            return student.id || null
        },
        isGeneratedEmptyIndividualWorkGroups(groups) {
            if (!Array.isArray(groups) || groups.length < 2) return false

            const assignedStudentIds = new Set()
            const hasValue = (value) => value !== null && value !== undefined && String(value).trim() !== ''
            const collectionHasValue = (collection, property) => {
                const items = Array.isArray(collection)
                    ? collection
                    : collection && typeof collection === 'object' ? Object.values(collection) : []

                return items.some((item) => hasValue(
                    item && typeof item === 'object' ? item[property] : item
                ))
            }
            const collectionMatchesStudent = (collection, studentId) => {
                if (!Array.isArray(collection)) return true

                return collection.every((item) => !item?.student_id || String(item.student_id) === studentId)
            }

            return groups.every((group) => {
                const studentIds = Array.isArray(group?.student_ids) ? group.student_ids : []
                if (studentIds.length !== 1) return false

                const studentId = String(studentIds[0] || '')
                if (!studentId || assignedStudentIds.has(studentId)) return false
                if (hasValue(group?.name) || hasValue(group?.grade) || hasValue(group?.comment)) return false
                if (collectionHasValue(group?.grades, 'grade')) return false
                if (collectionHasValue(group?.comments, 'comment')) return false
                if (collectionHasValue(group?.points, 'points')) return false
                if (!collectionMatchesStudent(group?.grades, studentId)) return false
                if (!collectionMatchesStudent(group?.comments, studentId)) return false
                if (!collectionMatchesStudent(group?.points, studentId)) return false

                assignedStudentIds.add(studentId)

                return true
            })
        },
        workGroupStudentName(studentId) {
            const student = this.sortedSelectedStudents.find((courseStudent) => [
                courseStudent?.id,
                courseStudent?.import116_id,
                this.registeredStudentUserId(courseStudent),
            ].some((candidateId) => String(candidateId || '') === String(studentId)))

            return student ? this.studentName(student) : `Schüler:in #${studentId}`
        },
        workGroupStudentNames(group) {
            const studentIds = Array.isArray(group?.student_ids) ? group.student_ids : []

            return studentIds.map((studentId) => this.workGroupStudentName(studentId))
        },
        workGroupStudentGrade(group, studentId) {
            const grades = Array.isArray(group?.grades)
                ? group.grades
                : group?.grades && typeof group.grades === 'object'
                    ? Object.entries(group.grades).map(([savedStudentId, savedGrade]) => ({
                        student_id: savedStudentId,
                        grade: savedGrade && typeof savedGrade === 'object' ? savedGrade.grade : savedGrade,
                    }))
                    : []
            const individualGrade = grades.find(
                (grade) => String(grade?.student_id) === String(studentId)
            )

            return String(individualGrade?.grade ?? group?.grade ?? '')
        },
        workGroupOverviewStudentGrade(group, studentId) {
            if (!Array.isArray(group?.student_ids)
                || !group.student_ids.some((memberId) => String(memberId) === String(studentId))) return ''

            return this.workGroupStudentGrade(
                group.use_individual_grades ? { ...group, grade: null } : group,
                studentId,
            ).trim()
        },
        workGroupStudentComment(group, studentId) {
            const comments = Array.isArray(group?.comments)
                ? group.comments
                : group?.comments && typeof group.comments === 'object'
                    ? Object.entries(group.comments).map(([savedStudentId, savedComment]) => ({
                        student_id: savedStudentId,
                        comment: savedComment && typeof savedComment === 'object' ? savedComment.comment : savedComment,
                    }))
                    : []
            const individualComment = comments.find(
                (comment) => String(comment?.student_id) === String(studentId)
            )

            return String(individualComment?.comment ?? '')
        },
        workGroupGradeRows(group) {
            const studentIds = Array.isArray(group?.student_ids) ? group.student_ids : []

            return studentIds.map((studentId) => ({
                comment: this.workGroupStudentComment(group, studentId),
                grade: this.workGroupStudentGrade(group, studentId),
                studentId,
                studentName: this.workGroupStudentName(studentId),
            }))
        },
        ensureIndividualWorkStudentGroup(studentId) {
            if (!Array.isArray(this.workDialogForm.groups)) {
                this.workDialogForm.groups = []
            }

            const existingGroupIndex = this.workDialogForm.groups.findIndex((group) => (
                Array.isArray(group?.student_ids)
                && group.student_ids.some((groupStudentId) => String(groupStudentId) === String(studentId))
            ))
            if (existingGroupIndex >= 0) return existingGroupIndex

            this.workDialogForm.groups.push({
                student_ids: [studentId],
                date: this.workDialogForm.date_for_all_groups || '',
                comment: null,
                grade: null,
                grades: [{ student_id: studentId, grade: '' }],
                comments: [{ student_id: studentId, comment: '' }],
                points: [],
            })

            return this.workDialogForm.groups.length - 1
        },
        setIndividualWorkStudentGrade(studentId, value) {
            const groupIndex = this.ensureIndividualWorkStudentGroup(studentId)

            this.setWorkGroupStudentGrade(groupIndex, studentId, value)
        },
        setIndividualWorkStudentComment(studentId, value) {
            const groupIndex = this.ensureIndividualWorkStudentGroup(studentId)

            this.setWorkGroupStudentComment(groupIndex, studentId, value)
        },
        setWorkGroupStudentGrade(groupIndex, studentId, value) {
            const group = this.workDialogGroups[groupIndex]
            if (!group) return

            const grades = (Array.isArray(group.student_ids) ? group.student_ids : []).map((groupStudentId) => ({
                student_id: groupStudentId,
                grade: this.workGroupStudentGrade(group, groupStudentId),
            }))
            const studentGrade = grades.find(
                (grade) => String(grade.student_id) === String(studentId)
            )
            if (!studentGrade) return

            studentGrade.grade = String(value ?? '')
            group.grade = ''
            group.grades = grades
            group.use_individual_grades = true
        },
        setWorkGroupStudentComment(groupIndex, studentId, value) {
            const group = this.workDialogGroups[groupIndex]
            if (!group) return

            const studentIds = Array.isArray(group.student_ids) ? group.student_ids : []
            const comments = studentIds.map((groupStudentId) => ({
                student_id: groupStudentId,
                comment: this.workGroupStudentComment(group, groupStudentId),
            }))
            const studentComment = comments.find(
                (comment) => String(comment.student_id) === String(studentId)
            )
            if (!studentComment) return

            studentComment.comment = String(value ?? '')
            const grades = studentIds.map((groupStudentId) => ({
                student_id: groupStudentId,
                grade: this.workGroupStudentGrade(group, groupStudentId),
            }))
            group.grade = ''
            group.grades = grades
            group.comments = comments
            group.use_individual_grades = true
        },
        openWorkDialogGroupDetails(groupIndex) {
            if (this.workSaving || !this.workDialogGroups[groupIndex]) return

            this.workDialogGroupDetails = {
                groupIndex,
                open: true,
            }
        },
        closeWorkDialogGroupDetails() {
            if (this.workSaving) return

            this.workDialogGroupDetails = {
                groupIndex: null,
                open: false,
            }
        },
        workGroupMemberCountTitle(group) {
            const memberCount = Array.isArray(group?.student_ids) ? group.student_ids.length : 0

            return `${memberCount} ${memberCount === 1 ? 'Mitglied' : 'Mitglieder'}`
        },
        workGroupStudentItems(groupIndex) {
            const currentGroupIds = new Set(
                (this.workDialogGroups[groupIndex]?.student_ids || []).map((studentId) => String(studentId))
            )
            const assignedToOtherGroups = new Set()

            this.workDialogGroups.forEach((group, index) => {
                if (index === groupIndex) return

                ;(group?.student_ids || []).forEach((studentId) => assignedToOtherGroups.add(String(studentId)))
            })

            return this.sortedSelectedStudents
                .map((student) => ({
                    title: this.studentName(student),
                    value: this.registeredStudentUserId(student) || student?.id,
                }))
                .filter((item) => item.value && (
                    currentGroupIds.has(String(item.value)) || !assignedToOtherGroups.has(String(item.value))
                ))
        },
        startWorkGroupStudentDrag(event, sourceGroupIndex, studentId) {
            const sourceGroup = this.workDialogGroups[sourceGroupIndex]
            const hasStudent = Array.isArray(sourceGroup?.student_ids)
                && sourceGroup.student_ids.some((groupStudentId) => String(groupStudentId) === String(studentId))

            if (this.workSaving || !hasStudent) {
                event?.preventDefault?.()

                return
            }

            this.workDialogStudentDrag = {
                sourceGroupIndex,
                studentId,
                targetGroupIndex: null,
            }
            if (event?.dataTransfer) {
                event.dataTransfer.effectAllowed = 'move'
                event.dataTransfer.setData('text/plain', String(studentId))
            }
        },
        startUnassignedWorkGroupStudentDrag(event, studentId) {
            const hasStudent = this.unassignedWorkGroupStudents.some(
                (student) => String(student.value) === String(studentId)
            )
            if (this.workSaving || !hasStudent) {
                event?.preventDefault?.()

                return
            }

            this.workDialogStudentDrag = {
                sourceGroupIndex: -1,
                studentId,
                targetGroupIndex: null,
            }
            if (event?.dataTransfer) {
                event.dataTransfer.effectAllowed = 'move'
                event.dataTransfer.setData('text/plain', String(studentId))
            }
        },
        setWorkGroupStudentDropTarget(targetGroupIndex) {
            const sourceGroupIndex = this.workDialogStudentDrag.sourceGroupIndex
            if (!Number.isInteger(sourceGroupIndex) || sourceGroupIndex === targetGroupIndex) return

            if (this.workDialogStudentDrag.targetGroupIndex === targetGroupIndex) return

            this.workDialogStudentDrag = {
                ...this.workDialogStudentDrag,
                targetGroupIndex,
            }
        },
        dropWorkGroupStudent(targetGroupIndex) {
            const { sourceGroupIndex, studentId } = this.workDialogStudentDrag
            if (sourceGroupIndex === -1 && studentId !== null) {
                this.assignUnassignedWorkGroupStudent(targetGroupIndex, studentId)
            } else if (Number.isInteger(sourceGroupIndex) && studentId !== null) {
                this.moveWorkGroupStudentToGroup(sourceGroupIndex, targetGroupIndex, studentId)
            }

            this.finishWorkGroupStudentDrag()
        },
        moveWorkGroupStudentToGroup(sourceGroupIndex, targetGroupIndex, studentId) {
            if (sourceGroupIndex === targetGroupIndex) return false

            const sourceGroup = this.workDialogGroups[sourceGroupIndex]
            const targetGroup = this.workDialogGroups[targetGroupIndex]
            if (!sourceGroup || !targetGroup || !Array.isArray(sourceGroup.student_ids)) return false

            const sourceStudentIndex = sourceGroup.student_ids.findIndex(
                (groupStudentId) => String(groupStudentId) === String(studentId)
            )
            if (sourceStudentIndex < 0) return false

            if (!Array.isArray(targetGroup.student_ids)) {
                targetGroup.student_ids = []
            }
            if (targetGroup.student_ids.some((groupStudentId) => String(groupStudentId) === String(studentId))) {
                return false
            }

            const [movedStudentId] = sourceGroup.student_ids.splice(sourceStudentIndex, 1)
            targetGroup.student_ids.push(movedStudentId)

            const studentValueProperties = ['grades', 'comments', 'points']
            studentValueProperties.forEach((property) => {
                const sourceItems = Array.isArray(sourceGroup[property])
                    ? sourceGroup[property]
                    : sourceGroup[property] && typeof sourceGroup[property] === 'object'
                        ? Object.values(sourceGroup[property])
                        : []
                const targetItems = Array.isArray(targetGroup[property])
                    ? targetGroup[property]
                    : targetGroup[property] && typeof targetGroup[property] === 'object'
                        ? Object.values(targetGroup[property])
                        : []
                const movedItems = sourceItems.filter(
                    (item) => String(item?.student_id) === String(studentId)
                )

                sourceGroup[property] = sourceItems.filter(
                    (item) => String(item?.student_id) !== String(studentId)
                )
                targetGroup[property] = [
                    ...targetItems.filter((item) => String(item?.student_id) !== String(studentId)),
                    ...movedItems,
                ]
            })

            return true
        },
        assignUnassignedWorkGroupStudent(targetGroupIndex, studentId) {
            const targetGroup = this.workDialogGroups[targetGroupIndex]
            const student = this.unassignedWorkGroupStudents.find(
                (unassignedStudent) => String(unassignedStudent.value) === String(studentId)
            )
            if (!targetGroup || !student) return false

            if (!Array.isArray(targetGroup.student_ids)) {
                targetGroup.student_ids = []
            }
            if (targetGroup.student_ids.some((groupStudentId) => String(groupStudentId) === String(student.value))) {
                return false
            }

            targetGroup.student_ids.push(student.value)

            return true
        },
        finishWorkGroupStudentDrag() {
            this.workDialogStudentDrag = {
                sourceGroupIndex: null,
                studentId: null,
                targetGroupIndex: null,
            }
        },
        removeWorkGroupStudent(groupIndex, studentId) {
            if (this.workSaving) return false

            const group = this.workDialogGroups[groupIndex]
            if (!group || !Array.isArray(group.student_ids)) return false

            const studentIndex = group.student_ids.findIndex(
                (groupStudentId) => String(groupStudentId) === String(studentId)
            )
            if (studentIndex < 0) return false

            group.student_ids.splice(studentIndex, 1)
            const studentValueProperties = ['grades', 'comments', 'points']
            studentValueProperties.forEach((property) => {
                const values = Array.isArray(group[property])
                    ? group[property]
                    : group[property] && typeof group[property] === 'object'
                        ? Object.values(group[property])
                        : []

                group[property] = values.filter(
                    (item) => String(item?.student_id) !== String(studentId)
                )
            })

            return true
        },
        addWorkDialogGroup() {
            if (!Array.isArray(this.workDialogForm.groups)) {
                this.workDialogForm.groups = []
            }

            this.workDialogForm.groups.push({
                _is_new: true,
                student_ids: [],
                date: this.workDialogForm.date_for_all_groups || '',
                comment: '',
                grade: '',
                grades: [],
                comments: [],
                points: [],
                use_individual_grades: false,
            })
        },
        removeWorkDialogGroup(groupIndex) {
            if (!this.workDialogForm.groups?.[groupIndex]?._is_new) return

            this.workDialogForm.groups.splice(groupIndex, 1)
            if (this.workDialogGroupDetails.groupIndex === groupIndex) {
                this.closeWorkDialogGroupDetails()
            } else if (this.workDialogGroupDetails.groupIndex > groupIndex) {
                this.workDialogGroupDetails.groupIndex -= 1
            }
        },
        entriesForCell(student, courseDate) {
            const userId = this.registeredStudentUserId(student)
            const dateKey = this.normalizeDateKey(courseDate?.date)
            if (!userId || !dateKey) return []

            const assessmentEntries = visibleTeachingEntries(this.entryStore?.courseEntries, this.worksVisible)
                .filter((entry) => (
                    String(entry?.user_id) === String(userId)
                    && (entry.teaching_course_id == null || String(entry.teaching_course_id) === String(this.selected_course?.id))
                    && !earlyWarningKind(entry, this.selected_course)
                    && this.studentCellEntryDateKey(entry) === dateKey
                ))
                .map((entry) => courseTableEntry(entry, 'assessment'))
            const behaviourEntries = (this.behaviourEntryStore?.courseEntries || [])
                .filter((entry) => String(entry?.user_id) === String(userId) && this.normalizeDateKey(entry?.date) === dateKey)
                .map((entry) => courseTableEntry(entry, 'behaviour'))

            return [...assessmentEntries, ...behaviourEntries].sort((first, second) => {
                const kindComparison = String(first.kind || '').localeCompare(String(second.kind || ''))
                if (kindComparison !== 0) return kindComparison

                return String(first.type || '').localeCompare(String(second.type || ''), 'de', { sensitivity: 'base' })
            })
        },
        studentHasPendingNotificationConfirmation(student) {
            const userId = this.registeredStudentUserId(student)
            if (!userId) return false

            return visibleTeachingEntries(this.entryStore?.courseEntries, this.worksVisible).some((entry) => (
                String(entry?.user_id) === String(userId)
                && entry?.has_pending_notification_confirmation === true
            ))
        },
        studentCellEntryDateKey(entry) {
            const entryDateKey = this.normalizeDateKey(entry?.date)
            if (entry?.source !== 'course_work') return entryDateKey

            const work = this.courseWorkForCellEntry(entry)
            const group = work ? this.courseWorkGroupForCellEntry(entry, entry?.user_id) : null
            return this.normalizeDateKey(group?.date)
                || this.normalizeDateKey(work?.date_for_all_groups)
                || entryDateKey
        },
        supplementaryEntriesForCell(student, courseDate) {
            return this.entriesForCell(student, courseDate)
                .filter((entry) => entry.kind !== 'assessment' || this.entryDefinitionCategory(entry) !== 'Benotung')
        },
        performanceEntriesForCell(student, courseDate) {
            return this.entriesForCell(student, courseDate)
                .filter((entry) => entry.kind === 'assessment' && this.entryDefinitionCategory(entry) === 'Benotung')
        },
        cellEntryHoverItems(student, courseDate) {
            const studentId = this.registeredStudentUserId(student)

            return this.entriesForCell(student, courseDate).map((entry) => {
                const isWork = entry?.source === 'course_work'
                const work = isWork ? this.courseWorkForCellEntry(entry) : null

                return {
                    isWork,
                    comment: isWork ? '' : String(entry?.description || '').trim(),
                    grade: work
                        ? this.courseWorkStudentGrade(entry, studentId)
                        : String(entry?.effective_grade || entry?.grade || '').trim(),
                    kind: this.cellEntryKindLabel(entry),
                    status: workCellPendingStatuses(work, studentId, this.deadlineNow)[0]?.label,
                    title: String(work?.title || '').trim(),
                    type: this.cellEntryTypeLabel(entry),
                    uid: entry.uid,
                }
            })
        },
        compactPerformanceEntriesForCell(student, courseDate) {
            const entriesByType = new Map()
            const studentId = this.registeredStudentUserId(student)

            this.performanceEntriesForCell(student, courseDate).forEach((entry) => {
                const type = String(entry?.type || '').trim()
                const normalizedType = type ? type.toLocaleLowerCase('de-AT') : entry.uid
                const typeKey = entry?.source === 'course_work' && entry.teaching_course_work_id
                    ? `${normalizedType}-work-${entry.teaching_course_work_id}`
                    : normalizedType
                const grade = String(entry?.effective_grade || entry?.grade || '').trim()
                const comment = entry?.source === 'course_work'
                    ? this.courseWorkStudentComment(entry, studentId)
                    : String(entry?.description || '').trim()

                if (!entriesByType.has(typeKey)) {
                    entriesByType.set(typeKey, {
                        entry: {
                            ...entry,
                            description: null,
                            effective_grade: '',
                            grade: '',
                            uid: `assessment-group-${typeKey}`,
                        },
                        comments: [],
                        grades: [],
                    })
                }

                if (comment && !entriesByType.get(typeKey).comments.includes(comment)) {
                    entriesByType.get(typeKey).comments.push(comment)
                }
                if (grade) {
                    entriesByType.get(typeKey).grades.push(grade)
                }
            })

            return [...entriesByType.values()].map(({ entry, comments, grades }) => ({
                ...entry,
                description: comments.join(' · '),
                effective_grade: this.sortedCompactEntryGrades(grades).join(', '),
            }))
        },
        sortedCompactEntryGrades(grades) {
            const gradePriority = new Map([
                ['++', 0],
                ['+', 1],
                ['+/-', 2],
                ['±', 2],
                ['-', 3],
                ['--', 4],
            ])

            return [...new Set(grades)].sort((first, second) => {
                const firstPriority = gradePriority.get(first)
                const secondPriority = gradePriority.get(second)

                if (firstPriority !== undefined || secondPriority !== undefined) {
                    return (firstPriority ?? Number.MAX_SAFE_INTEGER) - (secondPriority ?? Number.MAX_SAFE_INTEGER)
                }

                return first.localeCompare(second, 'de', { numeric: true, sensitivity: 'base' })
            })
        },
        cellEntryKindLabel(entry) {
            if (entry?.kind === 'assessment') {
                const category = this.entryDefinitionCategory?.(entry) || 'Benotung'

                return category === 'Benotung' ? 'Bewertung' : category
            }
            if (entry?.kind === 'notification') return 'Verständigung'

            return 'Verhalten'
        },
        cellEntryColor(entry) {
            if (entry?.has_pending_notification_confirmation === true) return 'error'

            if (entry?.kind === 'assessment') {
                const category = this.entryDefinitionCategory?.(entry) || 'Benotung'
                if (category === 'Verhalten') return 'warning'
                if (category === 'Weitere') return 'info'

                return null
            }
            if (entry?.kind === 'notification') return 'secondary'

            return 'warning'
        },
        entryDefinitionCategory(entry) {
            if (entry?.kind !== 'assessment') return null

            const definitions = this.selected_course?.teaching_entry_area?.entry_definitions
            if (!this.uses_entry_areas_for_grading_schema || !Array.isArray(definitions)) return 'Benotung'

            const definition = definitions.find((item) => item?.short_name === entry?.type)

            return definition?.category || 'Benotung'
        },
        entryDefinition(entry) {
            if (entry?.kind !== 'assessment') return null

            const definitions = this.selected_course?.teaching_entry_area?.entry_definitions
            if (!Array.isArray(definitions)) return null

            return definitions.find((definition) => definition?.short_name === entry?.type) || null
        },
        entryShowsEduflow(entry) {
            return Boolean(entry.id) && entry.kind === 'assessment' && entry.source !== 'course_work'
                && this.entryNotificationAllowed(entry)
                && (entry.eduflow_info ?? this.entryDefinition(entry)?.eduflow_info) === true
        },
        entryCanUseEduflow(entry) {
            return this.canModifyCellEntry(entry) && this.entryDefinition(entry)?.eduflow_info === true
        },
        sokratesPdfUrl(entryId) {
            return sokratesPdf.url(entryId)
        },
        entryNotificationAllowed(entry) {
            return !this.entryDefinition(entry)?.sokrates_early_warning || (
                this.warningPdfReadyEntryId === entry.id
                && (!this.entryForm.date || this.normalizeDateKey(this.entryForm.date) === this.warningPdfReadyDate)
            )
        },
        resetWarningPdfStatus() {
            clearTimeout(this.warningPdfTimer)
            this.warningPdfRequestId += 1
            this.warningPdfReadyEntryId = null
            this.warningPdfReadyDate = null
            this.warningEntryCreatedAt = null
            this.warningEduflowRecipients = null
            this.warningPdfLoading = false
        },
        async loadSokratesPdfStatus(entry) {
            clearTimeout(this.warningPdfTimer)
            const requestId = ++this.warningPdfRequestId
            this.warningPdfLoading = true
            let status = null
            try {
                const { data } = await axios.get(sokratesPdfStatus.url(entry.id))
                status = data
            } catch {
                // A failed check must keep the action unavailable.
            }
            if (requestId !== this.warningPdfRequestId || this.entryForm.id !== entry.id) return

            this.warningPdfLoading = false
            this.warningEntryCreatedAt = status?.created_at || this.warningEntryCreatedAt
            this.warningEduflowRecipients = Array.isArray(status?.eduflow_recipients) ? status.eduflow_recipients : null
            if (status?.ready === true) {
                this.warningPdfReadyEntryId = entry.id
                this.warningPdfReadyDate = this.normalizeDateKey(entry.date)
                this.entryForm.sokratesPdf = null
            } else if (this.entryDialog.open) {
                this.warningPdfReadyEntryId = null
                this.warningPdfReadyDate = null
                this.warningPdfTimer = setTimeout(() => this.loadSokratesPdfStatus(entry), 10000)
            }
        },
        entryHasNotificationWorkflow(entry) {
            const definition = this.entryDefinition(entry)

            return this.canModifyCellEntry(entry) && !definition?.sokrates_early_warning
                && Boolean(definition?.has_notifications && definition.notification_recipients?.length)
        },
        resetEntryNotificationState() {
            this.resetWarningPdfStatus?.()
            this.entryNotificationRequestId += 1
            this.entryNotificationConfirmingId = null
            this.entryNotificationLoading = false
            this.entryNotificationRecipients = []
            this.entryNotificationSending = false
            this.selectedEntryNotificationRecipientKeys = []
        },
        async loadEntryNotificationRecipients(entry) {
            if (!this.entryHasNotificationWorkflow(entry) || !entry?.id || !this.entryNotificationAllowed(entry)) return

            const requestId = ++this.entryNotificationRequestId
            this.entryNotificationLoading = true
            try {
                const recipients = await this.entryStore.notificationRecipients(entry.id)
                if (
                    !recipients
                    || requestId !== this.entryNotificationRequestId
                    || this.entryForm.id !== entry.id
                ) return

                this.entryNotificationRecipients = recipients
                this.selectedEntryNotificationRecipientKeys = recipients
                    .filter((recipient) => recipient.available || recipient.informed_at)
                    .map((recipient) => recipient.key)
            } finally {
                if (requestId === this.entryNotificationRequestId) {
                    this.entryNotificationLoading = false
                }
            }
        },
        async sendEntryNotificationEmails(entry) {
            if (this.entryForm.id !== entry?.id || !this.entryHasNotificationWorkflow(entry) || !this.entryNotificationAllowed(entry)
                || this.entryNotificationLoading || this.entryNotificationSending
                || !this.selectedEntryNotificationRecipientKeys.length) return

            this.entryNotificationSending = true
            try {
                const recipients = await this.entryStore.sendNotifications(
                    entry.id,
                    this.selectedEntryNotificationRecipientKeys,
                )
                if (!recipients || this.entryForm.id !== entry.id) return

                this.entryNotificationRecipients = recipients
                this.selectedEntryNotificationRecipientKeys = recipients
                    .filter((recipient) => recipient.available)
                    .map((recipient) => recipient.key)
            } finally {
                this.entryNotificationSending = false
            }
        },
        async confirmEntryNotificationManually(entry, recipient) {
            if (!entry?.id || !recipient?.notification_id || recipient.confirmed_at || !this.entryNotificationAllowed(entry)) return

            this.entryNotificationConfirmingId = recipient.notification_id
            try {
                const recipients = await this.entryStore.confirmNotification(entry.id, recipient.notification_id)
                if (!recipients || this.entryForm.id !== entry.id) return

                this.entryNotificationRecipients = recipients
                this.selectedEntryNotificationRecipientKeys = recipients
                    .filter((item) => item.available || item.informed_at)
                    .map((item) => item.key)
            } finally {
                this.entryNotificationConfirmingId = null
            }
        },
        notificationConfirmationLabel(recipient) {
            if (recipient?.confirmation_method === 'manual') {
                return recipient.confirmed_by
                    ? `Manuell bestätigt von ${recipient.confirmed_by}`
                    : 'Manuell bestätigt'
            }

            if (recipient?.confirmation_method === 'email') {
                return 'Über einen älteren E-Mail-Link bestätigt'
            }

            if (recipient?.confirmation_method === 'account') {
                return recipient.confirmed_by
                    ? `Nach Anmeldung bestätigt von ${recipient.confirmed_by}`
                    : 'Nach Anmeldung bestätigt'
            }

            return 'Bestätigt (Art nicht erfasst)'
        },
        formatNotificationDateTime(value, timeZone) {
            if (!value) return '–'

            const date = new Date(value)
            if (Number.isNaN(date.getTime())) return String(value)

            return new Intl.DateTimeFormat('de-AT', {
                dateStyle: 'short',
                timeStyle: 'short',
                timeZone,
            }).format(date)
        },
        cellEntryTypeLabel(entry) {
            const type = String(entry?.type || '').trim()
            if (!type) return entry?.kind === 'notification' ? 'Erinnerung' : 'Eintrag'

            if (entry?.kind === 'assessment') {
                const entryDefinitions = this.selected_course?.teaching_entry_area?.entry_definitions
                const entryDefinition = (Array.isArray(entryDefinitions) ? entryDefinitions : [])
                    .find((item) => item?.short_name === type)
                if (entryDefinition) {
                    return entryDefinition.name ? `${type} - ${entryDefinition.name}` : type
                }

                const works = Array.isArray(this.selectedTeachingSchema?.works) ? this.selectedTeachingSchema.works : []
                const work = works.find((item) => item?.short_name === type)
                return work?.name ? `${type} - ${work.name}` : type
            }

            const definitions = entry?.kind === 'notification'
                ? this.selected_course?.teacher_teaching_notifications
                : this.selected_course?.teacher_teaching_behaviour
            const definition = (Array.isArray(definitions) ? definitions : []).find((item) => item?.short_name === type)

            return definition?.name ? `${type} - ${definition.name}` : type
        },
        courseWorkEntryHasImportedPdfFeedback(entry) {
            if (entry?.source !== 'course_work') return false
            const work = this.courseWorkForCellEntry(entry)
            const studentId = this.registeredEntryStudentId
            const comment = String(this.courseWorkEntryStudentComment(entry) || '').trim()
            const pdf = (work?.status?.evaluation_pdfs || []).find(item => item.origin === 'evaluation_import'
                && item.sha256 && item.student_id !== null && String(item.student_id) === String(studentId))

            return Boolean(pdf && comment && (work?.status?.assessment_json_imports || []).some(item => (
                String(item.student_id) === String(studentId) && String(item.record?.comment || '').trim() === comment
            )))
        },
        cellEntryListComment(entry) {
            if (entry?.source === 'course_work') {
                const comment = String(this.courseWorkEntryStudentComment(entry) || '').trim()
                const work = this.courseWorkForCellEntry?.(entry)
                return this.compactWorkAssessmentComment(work, this.registeredEntryStudentId, comment, this.courseWorkEntryStudentGrade?.(entry) ?? entry.grade)
            }

            return String(entry?.description || '').trim()
        },
        compactWorkAssessmentComment(work, studentId, comment, grade) {
            const receipt = (work?.status?.assessment_json_imports || []).find(item => (
                String(item.student_id) === String(studentId) && item.record?.comment?.trim() === comment.trim()
            ))
            const pdf = (work?.status?.evaluation_pdfs || []).filter(item => item.origin === 'evaluation_import'
                && item.student_id !== null && String(item.student_id) === String(studentId)).at(-1)
            const key = `${work?.id}:${studentId}:${pdf?.sha256}`

            return assessmentDeductionComment(comment, receipt?.record, grade, this.assessmentQuestionDetails?.[key])
        },
        loadAssessmentQuestionsForCell(student, courseDate) {
            if (this.tableView !== 'entries') return
            const studentId = this.registeredStudentUserId(student)
            for (const entry of this.entriesForCell(student, courseDate)) {
                if (entry.source !== 'course_work') continue
                const work = this.courseWorkForCellEntry(entry)
                if (/multiple.choice/i.test(this.courseWorkStudentComment(entry, studentId))) {
                    this.loadAssessmentQuestionDetails(work, studentId)
                }
            }
        },
        async loadAssessmentQuestionDetails(work, studentId) {
            const pdf = (work?.status?.evaluation_pdfs || []).filter(item => item.origin === 'evaluation_import'
                && item.student_id !== null && String(item.student_id) === String(studentId)).at(-1)
            if (!work?.id || !pdf?.sha256) return
            const key = `${work.id}:${studentId}:${pdf.sha256}`
            if (this.assessmentQuestionRequests[key]) return
            this.assessmentQuestionRequests[key] = true
            try {
                const response = await axios.get(downloadEvaluation.url({ course_work: work.id, sha256: pdf.sha256 }), { responseType: 'arraybuffer' })
                const bytes = new Uint8Array(response.data)
                if (bytes.length > 6 * 1024 * 1024) return
                const digest = [...new Uint8Array(await crypto.subtle.digest('SHA-256', bytes))].map(byte => byte.toString(16).padStart(2, '0')).join('')
                if (digest !== pdf.sha256) return
                const pdfjs = await import('pdfjs-dist')
                pdfjs.GlobalWorkerOptions.workerSrc = (await import('pdfjs-dist/build/pdf.worker.min.mjs?url')).default
                const document = await pdfjs.getDocument({ data: bytes, disableFontFace: true, isEvalSupported: false }).promise
                try {
                    let text = ''
                    for (let pageNumber = 1; pageNumber <= document.numPages; pageNumber++) {
                        const page = await document.getPage(pageNumber)
                        const content = await page.getTextContent()
                        text += content.items.map(item => item.str || '').join(' ') + '\n'
                    }
                    this.assessmentQuestionDetails[key] = assessmentWrongQuestions(text)
                } finally {
                    await document.destroy()
                }
            } catch {
                this.assessmentQuestionDetails[key] = null
            }
        },
        compactCellEntryLabel(entry) {
            const type = String(entry?.type || '').trim() || 'Eintrag'
            if (entry?.kind !== 'assessment') return type
            if (this.entryTypeHasProperties && !this.entryTypeHasProperties(entry)) return type

            const grade = String(entry?.effective_grade || entry?.grade || '').trim()

            return `${type}: ${grade || 'NA'}`
        },
        entryTypeHasProperties(entry) {
            if (entry?.kind !== 'assessment') return false

            const assignedEntryArea = this.selected_course?.teaching_entry_area || null
            const definitions = assignedEntryArea?.entry_definitions
            const usesEntryDefinitions = Boolean(
                this.uses_entry_areas_for_grading_schema
                && assignedEntryArea?.id
                && Array.isArray(definitions)
            )
            if (!usesEntryDefinitions) return true

            const definition = definitions.find((item) => item?.short_name === entry?.type)

            return definition ? Boolean(definition.has_properties) : true
        },
        entryExpectsProperty(entry) {
            return entry?.kind === 'assessment'
                && this.entryDefinitionCategory(entry) === 'Benotung'
                && this.entryTypeHasProperties(entry)
        },
        compactCellEntryType(entry) {
            return String(entry?.type || '').trim() || 'Eintrag'
        },
        compactCellEntryGrade(entry) {
            return String(entry?.effective_grade || entry?.grade || '').trim()
        },
        courseWorkForCellEntry(entry) {
            const workId = entry?.teaching_course_work_id
            if (!workId) return null

            return (this.courseWorks || []).find((work) => String(work?.id) === String(workId)) || null
        },
        courseWorkGroupIndexForStudent(work, studentId = this.registeredEntryStudentId) {
            if (!work || !studentId) return -1

            return (Array.isArray(work.groups) ? work.groups : []).findIndex((group) => (
                Array.isArray(group?.student_ids)
                && group.student_ids.some((groupStudentId) => String(groupStudentId) === String(studentId))
            ))
        },
        courseWorkGroupForCellEntry(entry, studentId = this.registeredEntryStudentId) {
            const work = this.courseWorkForCellEntry(entry)
            const groupIndex = this.courseWorkGroupIndexForStudent(work, studentId)

            return groupIndex >= 0 ? work.groups[groupIndex] : null
        },
        courseWorkEntryDateTitle(entry) {
            const work = this.courseWorkForCellEntry(entry)
            const group = this.courseWorkGroupForCellEntry(entry)
            const date = group?.date || work?.date_for_all_groups

            return date ? this.compactCourseDateTitle({ date }) : 'Ohne Datum'
        },
        courseWorkEntryPeriod(entry) {
            const work = this.courseWorkForCellEntry(entry)
            if (!work) return null

            const group = this.courseWorkGroupForCellEntry(entry)
            const startDate = group?.date || work.date_for_all_groups || entry?.date
            const finishDate = work.finish_until_date || ''
            const isSameDate = Boolean(
                startDate
                && finishDate
                && this.normalizeDateKey(startDate) === this.normalizeDateKey(finishDate)
            )

            return {
                durationLabel: finishDate && !isSameDate
                    ? this.courseWorkDurationLabel({
                        date_for_all_groups: startDate,
                        finish_until_date: finishDate,
                    })
                    : '',
                finishDateTitle: finishDate
                    ? `${this.compactCourseDateTitle({ date: finishDate })}${work.finish_until_time ? ` · ${work.finish_until_time}` : ''}`
                    : '',
                isSameDate,
                startDateTitle: startDate ? this.compactCourseDateTitle({ date: startDate }) : 'Ohne Datum',
            }
        },
        courseWorkEntryModeTitle(entry) {
            const work = this.courseWorkForCellEntry(entry)
            if (!work) return 'Unbekannt'

            return work.is_group_work ? 'Gruppenarbeit' : 'Einzelarbeit'
        },
        courseWorkEntryAssignmentTitle(entry) {
            const work = this.courseWorkForCellEntry(entry)
            if (!work?.is_group_work) return ''

            const groupIndex = this.courseWorkGroupIndexForStudent(work)
            const group = groupIndex >= 0 ? work.groups[groupIndex] : null
            if (!group) return 'Keine Gruppe gefunden'

            const memberCount = Array.isArray(group.student_ids) ? group.student_ids.length : 0
            const groupName = String(group.name || '').trim() || `Gruppe ${groupIndex + 1}`

            return `${groupName} · ${memberCount} ${memberCount === 1 ? 'Mitglied' : 'Mitglieder'}`
        },
        courseWorkEntryOtherGroupMembers(entry) {
            const work = this.courseWorkForCellEntry(entry)
            if (!work?.is_group_work) return []

            const group = this.courseWorkGroupForCellEntry(entry)
            const currentStudentId = String(this.registeredEntryStudentId || '')
            const studentIds = Array.isArray(group?.student_ids) ? group.student_ids : []

            return studentIds
                .filter((studentId) => String(studentId) !== currentStudentId)
                .map((studentId) => ({
                    comment: this.courseWorkStudentComment(entry, studentId),
                    grade: this.courseWorkStudentGrade(entry, studentId),
                    id: String(studentId),
                    name: this.workGroupStudentName(studentId),
                }))
        },
        courseWorkEntryGradeItems(entry) {
            const work = this.courseWorkForCellEntry(entry)

            return this.courseWorkGradeConfigurationForType(work?.type).items
        },
        courseWorkEntryGradeInputMode(entry) {
            const work = this.courseWorkForCellEntry(entry)

            return this.courseWorkGradeInputModeForType(work?.type)
        },
        courseWorkGradeInputModeForType(type) {
            return this.courseWorkGradeConfigurationForType(type).mode
        },
        courseWorkGradeConfigurationForType(type) {
            const assignedEntryArea = this.selected_course?.teaching_entry_area || null
            const entryDefinitions = Array.isArray(assignedEntryArea?.entry_definitions)
                ? assignedEntryArea.entry_definitions.filter((definition) => definition?.category === 'Benotung')
                : []
            const usesEntryDefinitions = Boolean(this.uses_entry_areas_for_grading_schema && assignedEntryArea?.id)
            const workDefinitions = usesEntryDefinitions
                ? entryDefinitions
                : Array.isArray(this.selectedTeachingSchema?.works) ? this.selectedTeachingSchema.works : []
            const workDefinition = workDefinitions.find((definition) => definition?.short_name === type)

            if (usesEntryDefinitions) {
                if (!workDefinition?.has_properties) {
                    return { items: [], mode: 'none' }
                }

                if (hasFixedSignScale(workDefinition)) {
                    return { items: teachingSignScaleItems(workDefinition.sign_scale), mode: 'fixed' }
                }

                if (workDefinition.properties_mode !== 'fixed') {
                    const mode = ['plus', 'plus_minus', 'points'].includes(workDefinition.properties_mode)
                        ? workDefinition.properties_mode : 'free'
                    return { items: [], mode }
                }

                const items = (Array.isArray(workDefinition.fixed_properties) ? workDefinition.fixed_properties : [])
                    .map((property) => String(property || '').trim())
                    .filter((property) => property && !['NA', 'VL', 'F'].includes(property))
                    .map((property) => ({
                        title: property,
                        value: property,
                    }))

                return { items, mode: 'fixed' }
            }

            const grades = Array.isArray(workDefinition?.grades) ? workDefinition.grades : []
            const items = grades
                .filter((grade) => grade?.grade)
                .map((grade) => ({
                    title: grade.name ? `${grade.grade} (${grade.name})` : grade.grade,
                    value: grade.grade,
                }))

            return {
                items,
                mode: items.length ? 'fixed' : 'free',
            }
        },
        courseWorkGroupsForGradeInputMode(groups, gradeInputMode) {
            const workGroups = Array.isArray(groups) ? groups : []
            if (gradeInputMode === 'points') {
                return workGroups.map((group) => ({
                    ...group,
                    grade: this.normalizedPointsGrade(group.grade),
                    grades: (group.grades || []).map((item) => ({ ...item, grade: this.normalizedPointsGrade(item.grade) })),
                }))
            }
            if (gradeInputMode !== 'none') return workGroups

            return workGroups.map((group) => ({
                ...group,
                grade: null,
                grades: [],
            }))
        },
        normalizedPointsGrade(value) {
            if (value === null || value === undefined) return value
            return String(value).trim().replace(',', '.')
        },
        maximumPointsForType(type) {
            const definition = this.selected_course?.teaching_entry_area?.entry_definitions
                ?.find((entry) => entry.category === 'Benotung' && entry.short_name === type)
            return Number(definition?.maximum_points)
        },
        gradeInputHint(mode, type) {
            if (mode === 'points') return `Punkte von 0 bis ${this.maximumPointsForType(type)}; Dezimalstellen sind möglich.`
            if (mode === 'plus') return 'Nur Pluszeichen, z. B. +, ++, +++ (max. 50).'
            if (mode === 'plus_minus') return 'Pluszeichen, Minuszeichen, 0 (neutral) oder ~ (+0,5), z. B. +++, --, 0, ~ (max. 50).'
            return ''
        },
        specialGradeItemsForType(type) {
            if (!this.uses_entry_areas_for_grading_schema) return []
            const definition = this.selected_course?.teaching_entry_area?.entry_definitions
                ?.find((entry) => entry.category === 'Benotung' && entry.short_name === type)
            if (!definition?.has_properties) return []
            const enabled = definition.enabled_special_properties ?? ['NA', 'VL', 'F']
            return [
                { title: 'NA · Nicht angetreten', value: 'NA' },
                { title: 'VL · Vorgetäuschte Leistung', value: 'VL' },
                { title: 'F · Gefehlt', value: 'F' },
            ].filter((item) => enabled.includes(item.value))
        },
        gradeInputValidation(value, mode, type) {
            const grade = String(value ?? '').trim()
            if (this.uses_entry_areas_for_grading_schema && ['NA', 'VL', 'F'].includes(grade)) {
                return this.specialGradeItemsForType(type).some((item) => item.value === grade)
                    || 'Diese Zusatzeigenschaft ist für diesen Eintrag nicht aktiviert.'
            }
            if (!['plus', 'plus_minus', 'points'].includes(mode)) return true
            if (!grade) return true
            if (mode === 'points') {
                const normalized = this.normalizedPointsGrade(grade)
                const maximum = this.maximumPointsForType(type)
                return (/^\d+(?:\.\d+)?$/.test(normalized) && normalized.length <= 50
                    && Number.isFinite(maximum) && maximum > 0 && Number(normalized) <= maximum)
                    || this.gradeInputHint(mode, type)
            }
            const pattern = mode === 'plus' ? /^\+{1,50}$/ : /^(?:\+{1,50}|-{1,50}|0|~)$/
            return pattern.test(grade) || this.gradeInputHint(mode)
        },
        toggledCourseWorkGrade(currentGrade, selectedGrade) {
            const selectedValue = String(selectedGrade ?? '')

            return String(currentGrade ?? '') === selectedValue ? '' : selectedValue
        },
        courseWorkEntryStudentComment(entry) {
            return this.courseWorkStudentComment(entry, this.registeredEntryStudentId)
        },
        courseWorkStudentComment(entry, studentId) {
            const group = this.courseWorkGroupForCellEntry(entry, studentId)
            if (!group) return ''

            return this.workGroupStudentComment(group, studentId)
                || String(group.comment || '')
        },
        courseWorkEntryStudentGrade(entry) {
            return this.courseWorkStudentGrade(entry, this.registeredEntryStudentId)
        },
        courseWorkStudentGrade(entry, studentId) {
            const group = this.courseWorkGroupForCellEntry(entry, studentId)

            return group ? this.workGroupStudentGrade(group, studentId) : ''
        },
        resetCourseWorkEntryDrafts() {
            this.courseWorkEntryDrafts = this.cellEntries
                .filter((entry) => entry.source === 'course_work' && this.courseWorkForCellEntry(entry))
                .reduce((drafts, entry) => {
                    const comment = this.courseWorkEntryStudentComment(entry)
                    const grade = this.courseWorkEntryStudentGrade(entry)

                    drafts[entry.uid] = {
                        comment,
                        grade,
                        originalComment: comment,
                        originalGrade: grade,
                    }

                    return drafts
                }, {})
        },
        courseWorkEntryDraft(entry) {
            return this.courseWorkEntryDrafts[entry?.uid] || {
                comment: '',
                grade: '',
                originalComment: '',
                originalGrade: '',
            }
        },
        updateCourseWorkEntryDraft(entry, field, value) {
            if (!['comment', 'grade'].includes(field) || !entry?.uid) return

            const currentDraft = this.courseWorkEntryDraft(entry)
            this.courseWorkEntryDrafts = {
                ...this.courseWorkEntryDrafts,
                [entry.uid]: {
                    ...currentDraft,
                    [field]: String(value ?? ''),
                },
            }
        },
        courseWorkEntryHasChanges(entry) {
            const draft = this.courseWorkEntryDraft(entry)

            return draft.comment !== draft.originalComment || draft.grade !== draft.originalGrade
        },
        courseWorkWithStudentEvaluation(work, studentId, draft) {
            if (!work?.id || !studentId) return null

            const updatedWork = {
                ...work,
                groups: this.cloneDateWorkGroups(work?.groups),
            }
            let groupIndex = this.courseWorkGroupIndexForStudent(updatedWork, studentId)
            if (groupIndex < 0 && !updatedWork.is_group_work) {
                updatedWork.groups.push({
                    student_ids: [studentId],
                    date: updatedWork.date_for_all_groups || '',
                    comment: null,
                    grade: null,
                    grades: [],
                    comments: [],
                    points: [],
                })
                groupIndex = updatedWork.groups.length - 1
            }
            if (groupIndex < 0) return null

            const group = updatedWork.groups[groupIndex]
            const studentIds = Array.isArray(group.student_ids) ? group.student_ids : []
            const grades = studentIds.map((groupStudentId) => ({
                student_id: groupStudentId,
                grade: String(groupStudentId) === String(studentId)
                    ? String(draft.grade || '')
                    : this.workGroupStudentGrade(group, groupStudentId),
            }))
            const comments = studentIds.map((groupStudentId) => ({
                student_id: groupStudentId,
                comment: String(groupStudentId) === String(studentId)
                    ? String(draft.comment || '')
                    : this.workGroupStudentComment(group, groupStudentId) || String(group.comment || ''),
            }))

            group.grade = null
            group.grades = grades
            group.comments = comments
            group.use_individual_grades = true

            return updatedWork
        },
        async saveCourseWorkCellEntry(entry) {
            if (!entry?.uid || this.courseWorkEntrySavingUid) return

            const work = this.courseWorkForCellEntry(entry)
            if (workAssessmentActivity(this.config?.user?.id, work)) return
            const draft = this.courseWorkEntryDraft(entry)
            const gradeInputMode = this.courseWorkEntryGradeInputMode(entry)
            if ((['plus', 'plus_minus', 'points'].includes(gradeInputMode) || ['NA', 'VL', 'F'].includes(String(draft.grade ?? '').trim()))
                && this.gradeInputValidation(draft.grade, gradeInputMode, work?.type) !== true) return
            const updatedWork = this.courseWorkWithStudentEvaluation(work, this.registeredEntryStudentId, {
                ...draft,
                grade: gradeInputMode === 'none' ? '' : gradeInputMode === 'points' ? this.normalizedPointsGrade(draft.grade) : draft.grade,
            })
            if (!updatedWork) return

            this.courseWorkEntrySavingUid = entry.uid
            try {
                const response = await this.courseWorkStore.update(updatedWork)
                if (!response) return

                this.applySavedCourseWork(response)
                await this.loadCourseTableData(this.selected_course?.id, true)
                this.resetCourseWorkEntryDrafts()
                this.selectedCellEntryUid = null
                if (this.entryCreationStudent) this.$emit('entry-created')
            } finally {
                this.courseWorkEntrySavingUid = null
            }
        },
        startNewCellEntry() {
            if (!this.canCreateCellEntry) return

            this.selectedCellEntryUid = null
            this.entryForm = {
                description: '',
                doneDate: null,
                eduflowInfo: null,
                grade: '',
                id: null,
                kind: 'assessment',
                dueDate: null,
                sokratesPdf: null,
                type: '',
                uid: null,
            }
            this.entryFormOpen = true
        },
        startEditingCellEntry(entry) {
            if (!this.canModifyCellEntry(entry)) return

            this.resetEntryNotificationState?.()
            this.selectedCellEntryUid = entry.uid
            this.entryForm = {
                description: String(entry.description || ''),
                doneDate: entry.done_date || null,
                eduflowInfo: entry.eduflow_info ?? null,
                grade: entry.kind === 'assessment' ? String(entry.grade || '') : '',
                id: entry.id,
                kind: entry.kind || 'behaviour',
                dueDate: entry.due_date || null,
                sokratesPdf: null,
                type: String(entry.type || ''),
                uid: entry.uid,
                ...(this.entryDialog?.withoutColumn ? {
                    date: this.normalizeDateKey(entry.date),
                    dueTime: String(entry.due_time || '').slice(0, 5) || null,
                } : {}),
            }
            this.entryFormOpen = true

            if (this.entryDefinition?.(entry)?.sokrates_early_warning) {
                this.loadSokratesPdfStatus?.(entry)
            } else if (this.entryHasNotificationWorkflow?.(entry)) {
                this.loadEntryNotificationRecipients?.(entry)
            }
        },
        cancelNewCellEntry() {
            this.entryFormOpen = false
            this.resetEntryNotificationState?.()
            this.entryForm = {
                description: '',
                doneDate: null,
                eduflowInfo: null,
                grade: '',
                id: null,
                kind: 'assessment',
                dueDate: null,
                sokratesPdf: null,
                type: '',
                uid: null,
            }
        },
        canModifyCellEntry(entry) {
            return Boolean(entry?.id && entry?.source !== 'course_work')
        },
        canTransferCellEntry(entry) {
            return this.canModifyCellEntry(entry) && Boolean(entry.kind === 'assessment' && earlyWarningKind(entry, this.selected_course)
                ? this.normalizeDateKey(entry.date)
                : entry.type && this.entryDialog.courseDate?.id && !this.isFreeCourseDate(this.entryDialog.courseDate))
        },
        startEntryTransfer(entry) {
            if (!this.canTransferCellEntry(entry) || this.entrySaving || this.entryDeleting || this.entryNotificationSending || this.entryTransferSaving || this.courseWorkEntrySavingUid) return

            const courseDate = this.entryDialog.courseDate
            this.entryTransfer = {
                courseId: this.selected_course.id,
                courseDate,
                earlyWarning: entry.kind === 'assessment' && Boolean(earlyWarningKind(entry, this.selected_course)),
                entry: { ...entry },
                userIds: [],
            }
            this.entryTransferError = ''
            this.closeEntryDialog()
        },
        isEntryTransferTarget(student, courseDate) {
            const transfer = this.entryTransfer
            const userId = transfer?.earlyWarning ? this.warningStudentUserId(student) : this.registeredStudentUserId(student)
            if (!transfer || !userId || String(transfer.courseId) !== String(this.selected_course?.id)
                || String(userId) === String(transfer.entry.user_id) || this.isStudentCanceled(student)) return false

            return transfer.earlyWarning ? !courseDate
                : String(courseDate?.id) === String(transfer.courseDate?.id) && !this.isFreeCourseDate(courseDate)
        },
        isEntryTransferCellSelected(student, courseDate) {
            return this.isEntryTransferTarget(student, courseDate)
                && this.entryTransfer.userIds.includes(String(this.entryTransfer.earlyWarning
                    ? this.warningStudentUserId(student) : this.registeredStudentUserId(student)))
        },
        toggleEntryTransferTarget(student, courseDate) {
            if (this.entryTransferSaving || !this.isEntryTransferTarget(student, courseDate)) return

            const userId = String(this.entryTransfer.earlyWarning ? this.warningStudentUserId(student) : this.registeredStudentUserId(student))
            const selected = this.entryTransfer.userIds
            this.entryTransfer.userIds = selected.includes(userId)
                ? selected.filter((id) => id !== userId)
                : [...selected, userId]
            this.entryTransferError = ''
        },
        cancelEntryTransfer() {
            if (this.entryTransferSaving) return

            this.entryTransfer = null
            this.entryTransferError = ''
        },
        async confirmEntryTransfer() {
            const transfer = this.entryTransfer
            if (!transfer?.userIds.length || this.entryTransferSaving) return

            this.entryTransferSaving = true
            this.entryTransferError = ''
            try {
                const response = await this.entryStore.transfer(transfer.entry.id, {
                    ...(transfer.earlyWarning ? {} : { course_date_id: transfer.courseDate.id }),
                    user_ids: [...transfer.userIds],
                }, transfer.entry.kind)
                if (this.entryTransferDisposed || String(this.selected_course?.id) !== String(transfer.courseId)) return
                if (!response) {
                    if (this.entryTransfer === transfer) {
                        this.entryTransferError = 'Übertragen fehlgeschlagen. Die Auswahl bleibt erhalten.'
                    }
                    return
                }

                const store = transfer.entry.kind === 'assessment' ? this.entryStore : this.behaviourEntryStore
                store.courseEntries = [...response.data, ...(store.courseEntries || [])]
                if (this.entryTransfer === transfer) this.entryTransfer = null
            } finally {
                this.entryTransferSaving = false
            }
        },
        isCellEntryExpanded(entry) {
            return this.selectedCellEntryUid === entry?.uid
        },
        selectCellEntry(entry) {
            if (!entry?.uid) return

            this.cancelNewCellEntry()
            this.selectedCellEntryUid = entry.uid

            if (this.canModifyCellEntry(entry)) {
                this.startEditingCellEntry(entry)
            }
        },
        toggleCellEntry(entry) {
            if (!entry?.uid) return

            if (this.selectedCellEntryUid === entry.uid) {
                if (this.entryForm.uid === entry.uid) {
                    this.cancelNewCellEntry()
                }

                this.selectedCellEntryUid = null

                return
            }

            this.selectCellEntry(entry)
        },
        selectCellEntryType(type) {
            if (this.entryForm.id) return

            this.entryForm.type = this.entryForm.type === type ? '' : type
            this.entryForm.grade = ''
            this.entryForm.eduflowInfo = null
            this.entryForm.sokratesPdf = null
        },
        entryTypeCategoryColor(category) {
            return {
                Benotung: 'primary',
                Verhalten: 'warning',
                Weitere: 'error',
                Verständigung: 'info',
            }[category] || 'default'
        },
        async saveCellEntry() {
            if (!this.canSaveCellEntry || this.entryNotificationLoading) return

            this.entrySaving = true
            let closeUndatedCreation = false
            try {
                const isCreatingEntry = !this.entryForm.id
                const dateInput = this.entryDialog.withoutColumn ? this.entryForm.date : this.entryDialog.courseDate?.date
                const requiresDateInput = isCreatingEntry && (this.entryCreationStudent || this.entryDialog.earlyWarnings)
                const date = this.entryDialog.undatedCreation
                    ? null
                    : this.normalizeDateKey(requiresDateInput ? this.entryCreationDate : dateInput) || null
                const description = String(this.entryForm.description || '').trim() || null
                const sokratesPdf = this.entryForm.sokratesPdf ? { sokrates_pdf: this.entryForm.sokratesPdf } : {}
                let response

                if (isCreatingEntry) {
                    response = await this.entryStore.store({
                        teaching_course_id: this.selected_course.id,
                        user_id: this.registeredEntryStudentId,
                        type: this.entryForm.type,
                        grade: this.selectedEntryTypeCategory === 'Benotung'
                            ? this.availableEntryGradeInputMode === 'points'
                                ? this.normalizedPointsGrade(this.entryForm.grade) || null
                                : this.entryForm.grade || null
                            : null,
                        date,
                        description,
                        ...sokratesPdf,
                    })
                } else if (this.entryForm.kind === 'assessment') {
                    const eduflowInfo = this.entryCanUseEduflow(this.entryForm) && this.entryNotificationAllowed(this.entryForm)
                        ? { eduflow_info: this.entryForm.eduflowInfo ?? true }
                        : {}
                    response = await this.entryStore.update({
                        id: this.entryForm.id,
                        type: this.entryForm.type,
                        grade: this.selectedEntryTypeCategory === 'Benotung'
                            ? this.availableEntryGradeInputMode === 'points'
                                ? this.normalizedPointsGrade(this.entryForm.grade) || null
                                : this.entryForm.grade || null
                            : null,
                        date,
                        description,
                        ...eduflowInfo,
                        ...sokratesPdf,
                    })
                } else {
                    response = await this.behaviourEntryStore.update({
                        id: this.entryForm.id,
                        kind: this.entryForm.kind,
                        type: this.entryForm.type,
                        date,
                        description,
                        is_due: Boolean(this.entryForm.dueDate),
                        due_date: this.isEditingReminderWithoutColumn ? this.normalizeDateKey(this.entryForm.dueDate) : this.entryForm.dueDate,
                        ...(this.isEditingReminderWithoutColumn ? { due_time: this.entryForm.dueTime } : {}),
                        is_done: Boolean(this.entryForm.doneDate),
                        done_date: this.entryForm.doneDate,
                    })
                }

                if (!response || (isCreatingEntry && !response.data?.id)) return

                if (isCreatingEntry && this.entryDialog.undatedCreation) {
                    closeUndatedCreation = true
                    return
                }

                if (isCreatingEntry && response.data.type && this.matchesEntryDialogStudent(response.data)) {
                    const entry = courseTableEntry(response.data, 'assessment')
                    const warningFromLesson = this.entryDialog.courseDate && earlyWarningKind(entry, this.selected_course)
                    if (warningFromLesson || this.entryCanUseEduflow(entry) || this.entryHasNotificationWorkflow(entry)) {
                        if (warningFromLesson || this.entryCreationStudent) {
                            this.openStandaloneCellEntry({ entry, source: 'assessment' })
                            if (this.entryCreationStudent) this.$emit('entry-created')
                        } else {
                            this.selectCellEntry(entry)
                        }
                        return
                    }
                }

                this.cancelNewCellEntry()
                this.selectedCellEntryUid = null
                if (this.entryCreationStudent || this.entryDialog.standaloneEntry) {
                    this.entryDialog.open = false
                }
                if (this.entryCreationStudent) {
                    this.$emit('entry-created')
                }
            } finally {
                this.entrySaving = false
                if (closeUndatedCreation) this.closeEntryDialog()
            }
        },
        openDeleteEntryDialog(entry) {
            if (!this.canModifyCellEntry(entry)) return

            this.deleteEntryDialog = {
                entry,
                open: true,
            }
        },
        closeDeleteEntryDialog() {
            if (this.entryDeleting) return

            this.deleteEntryDialog = {
                entry: null,
                open: false,
            }
        },
        async confirmDeleteCellEntry() {
            const entry = this.deleteEntryDialog.entry
            if (!this.canModifyCellEntry(entry) || this.entryDeleting) return

            this.entryDeleting = true
            try {
                const store = entry.kind === 'assessment' ? this.entryStore : this.behaviourEntryStore
                const deleted = await store.destroy(entry.id)
                if (deleted) {
                    if (this.selectedCellEntryUid === entry.uid) {
                        this.selectedCellEntryUid = null
                    }
                    if (this.entryForm.uid === entry.uid) {
                        this.cancelNewCellEntry()
                    }
                    this.deleteEntryDialog = {
                        entry: null,
                        open: false,
                    }
                    if (this.entryDialog?.standaloneEntry) this.closeEntryDialog()
                }
            } finally {
                this.entryDeleting = false
            }
        },
        isEntryDialogCellSelected(student, courseDate) {
            if (!this.entryDialog.open) return false

            return String(this.entryDialog.student?.id) === String(student?.id)
                && String(this.entryDialog.courseDate?.id) === String(courseDate?.id)
        },
        openBulkAttendanceDialog(courseDate, present) {
            if (!this.isAttendanceToggleable(courseDate)) return

            this.bulkAttendanceDialog = {
                courseDate,
                open: true,
                present,
            }
        },
        closeBulkAttendanceDialog() {
            if (this.bulkAttendanceSaving) return

            this.bulkAttendanceDialog = {
                courseDate: null,
                open: false,
                present: true,
            }
        },
        bulkAttendanceMap(present) {
            if (present === null) return {}

            return this.sortedSelectedStudents.reduce((attendance, student) => {
                if (student?.id) {
                    attendance[String(student.id)] = present
                }

                return attendance
            }, {})
        },
        async confirmBulkAttendance() {
            const courseDate = this.bulkAttendanceDialog.courseDate
            if (!courseDate?.id || this.bulkAttendanceSaving) return

            this.bulkAttendanceSaving = true

            const previousDate = { ...courseDate, attendance: { ...(courseDate.attendance || {}) } }
            const nextAttendance = this.bulkAttendanceMap(this.bulkAttendanceDialog.present)
            const attendanceChecked = this.bulkAttendanceDialog.present === null ? false : this.isAttendanceChecked(courseDate)
            const optimisticDate = { ...courseDate, attendance: nextAttendance, attendance_checked: attendanceChecked }
            this.applyUpdatedCourseDate(optimisticDate)

            try {
                const response = await this.courseDateStore?.updateStatus(courseDate.id, {
                    attendance: nextAttendance,
                    attendance_checked: attendanceChecked,
                })
                if (response) {
                    this.applyUpdatedCourseDate({
                        ...response,
                        attendance: this.getAttendanceMap(response),
                    })
                    this.bulkAttendanceDialog = {
                        courseDate: null,
                        open: false,
                        present: true,
                    }
                } else {
                    this.applyUpdatedCourseDate(previousDate)
                }
            } finally {
                this.bulkAttendanceSaving = false
            }
        },
        isAttendanceToggleable(courseDate) {
            if (!courseDate?.id) return false

            return !this.isFreeCourseDate(courseDate)
        },
        attendanceCellKey(student, courseDate) {
            return `${courseDate?.id || 'date'}:${student?.id || 'student'}`
        },
        isAttendanceCellSaving(student, courseDate) {
            return Boolean(this.savingAttendanceCells[this.attendanceCellKey(student, courseDate)])
        },
        attendanceMarkerTitle(student, courseDate) {
            const state = this.studentAttendanceState(student, courseDate)
            const current = state === null ? 'ungeprüft' : state ? 'anwesend' : 'abwesend'
            const next = state === null ? 'abwesend' : state ? 'ungeprüft' : 'anwesend'

            return `${this.studentName(student)} - ${this.compactCourseDateTitle(courseDate)}: ${current}. Klicken: ${next}`
        },
        studentAttendanceIcon(present) {
            return {
                icon: present ? 'mdi-check' : 'mdi-close',
                color: present ? 'success' : 'error',
                size: this.tableView === 'attendance' ? 18 : 14,
            }
        },
        activateStudentCell(student, courseDate) {
            if (this.entryTransfer) {
                return this.toggleEntryTransferTarget(student, courseDate)
            }
            if (this.tableView === 'attendance') {
                return this.toggleStudentAttendance(student, courseDate)
            }

            return this.openEntryDialog(student, courseDate)
        },
        isStudentPresentForCourseDate(student, courseDate) {
            if (!student?.id || !courseDate) return false
            const attendance = this.getAttendanceMap(courseDate)

            return this.isAttendancePresentValue(attendance[String(student.id)])
        },
        studentAttendanceState(student, courseDate) {
            if (!student?.id || !courseDate) return null
            const attendance = this.getAttendanceMap(courseDate)
            return attendanceState(attendance, student.id, this.isAttendanceChecked(courseDate))
        },
        studentPresencePercentage(student) {
            const attendanceStates = this.sortedCourseDates
                .filter((courseDate) => this.isAttendanceToggleable(courseDate))
                .map((courseDate) => this.studentAttendanceState(student, courseDate))
            return attendancePercentage(attendanceStates)
        },
        getAttendanceMap(courseDate) {
            if (!courseDate) return {}
            if (courseDate.attendance && typeof courseDate.attendance === 'object') {
                const attendance = {}
                Object.entries(courseDate.attendance).forEach(([studentId, value]) => {
                    const key = String(studentId || '').startsWith('s_')
                        ? String(studentId).substring(2)
                        : String(studentId || '').trim()
                    if (!key) return
                    attendance[key] = value
                })

                return this.sanitizeAttendanceMap(attendance)
            }

            const attendance = {}
            const status = Array.isArray(courseDate?.status) ? courseDate.status : []
            status.forEach((item) => {
                if (typeof item !== 'string' || !item.startsWith('att:')) return
                const parts = item.split(':')
                const studentId = String(parts[1] || '').trim().replace(/^s_/, '')
                const present = String(parts[2] || '').trim()
                if (!studentId) return
                attendance[studentId] = present
            })

            return this.sanitizeAttendanceMap(attendance)
        },
        sanitizeAttendanceMap(attendanceLike) {
            const input = attendanceLike && typeof attendanceLike === 'object' ? attendanceLike : {}
            const sanitized = {}

            Object.entries(input).forEach(([studentId, value]) => {
                const key = String(studentId || '').trim()
                if (!key) return
                sanitized[key] = value === null ? null : this.isAttendancePresentValue(value)
            })

            return sanitized
        },
        isAttendancePresentValue(value) {
            if ([true, 1, '1', 'true'].includes(value)) return true
            if (value === false) return false
            if (value === 0) return false
            if (value === '0') return false
            if (value === 'false') return false

            return null
        },
        isAttendanceChecked(courseDate) {
            return attendanceChecked(courseDate)
        },
        applyUpdatedCourseDate(updatedDate, preserveAttendanceCycle = false) {
            if (!updatedDate?.id || !this.selected_course?.id) return

            const dates = Array.isArray(this.selected_course.course_dates) ? [...this.selected_course.course_dates] : []
            const index = dates.findIndex((date) => String(date?.id) === String(updatedDate.id))
            if (index >= 0) {
                dates.splice(index, 1, { ...dates[index], ...updatedDate })
            } else {
                dates.push(updatedDate)
            }
            this.selected_course.course_dates = dates
            const cycleCells = { ...this.attendanceCycleCells }
            for (const [key, cycle] of Object.entries(cycleCells)) {
                if (String(cycle.courseDate.id) !== String(updatedDate.id)) continue
                if (preserveAttendanceCycle) {
                    cycleCells[key] = { ...cycle, courseDate: dates.find((date) => String(date.id) === String(updatedDate.id)) }
                } else {
                    delete cycleCells[key]
                }
            }
            this.attendanceCycleCells = cycleCells

            const summaryCourse = this.courseStore?.courses?.find((course) => String(course.id) === String(this.selected_course.id))
            if (summaryCourse && summaryCourse !== this.selected_course) {
                summaryCourse.course_dates = (summaryCourse.course_dates || []).map((date) =>
                    String(date.id) === String(updatedDate.id) ? { ...date, ...updatedDate } : date
                )
            }
            if (Array.isArray(this.courseDateStore?.courseDates)) {
                this.courseDateStore.courseDates = this.courseDateStore.courseDates.map((date) =>
                    String(date.id) === String(updatedDate.id) ? { ...date, ...updatedDate } : date
                )
            }

            if (String(this.selected_courseDate?.id) === String(updatedDate.id)) {
                this.selected_courseDate = { ...this.selected_courseDate, ...updatedDate }
            }

            if (String(this.entryDialog?.courseDate?.id) === String(updatedDate.id)) {
                this.entryDialog = {
                    ...this.entryDialog,
                    courseDate: { ...this.entryDialog.courseDate, ...updatedDate },
                }
            }
        },
        async setEntryDialogAttendance(present) {
            const { student, courseDate } = this.entryDialog
            if (!student || !courseDate) return

            await this.toggleStudentAttendance(student, courseDate, present)
        },
        async toggleStudentAttendance(student, courseDate, requestedState = undefined) {
            if (!student?.id || !this.isAttendanceToggleable(courseDate) || this.isAttendanceCellSaving(student, courseDate)) return

            const cellKey = this.attendanceCellKey(student, courseDate)
            this.savingAttendanceCells = { ...this.savingAttendanceCells, [cellKey]: true }

            const previousDate = { ...courseDate, attendance: { ...(courseDate.attendance || {}) } }
            const attendance = this.getAttendanceMap(courseDate)
            const studentId = String(student.id)
            const currentState = Object.prototype.hasOwnProperty.call(attendance, studentId)
                ? attendance[studentId]
                : this.isAttendanceChecked(courseDate) ? true : null
            const cycle = this.attendanceCycleCells?.[cellKey]
            const clearCell = cycle?.courseDate === courseDate && cycle.state === currentState
            const nextState = requestedState === undefined
                ? currentState === null ? false : clearCell ? null : !currentState
                : requestedState
            attendance[studentId] = nextState

            const nextAttendance = this.sanitizeAttendanceMap(attendance)
            const optimisticDate = { ...courseDate, attendance: nextAttendance }
            this.applyUpdatedCourseDate(optimisticDate, true)

            try {
                const response = await this.courseDateStore?.updateStatus(courseDate.id, {
                    toggle_student_id: student.id,
                    attendance_state: nextState,
                })
                if (response) {
                    this.applyUpdatedCourseDate({
                        ...response,
                        attendance: this.getAttendanceMap(response),
                    }, true)
                    const cycleCells = { ...this.attendanceCycleCells }
                    if (requestedState === undefined && currentState !== null && nextState !== null) {
                        cycleCells[cellKey] = { state: nextState, courseDate: this.selected_course.course_dates.find((date) => String(date.id) === String(courseDate.id)) }
                    } else {
                        delete cycleCells[cellKey]
                    }
                    this.attendanceCycleCells = cycleCells
                } else {
                    this.applyUpdatedCourseDate(previousDate, true)
                }
            } catch (error) {
                this.applyUpdatedCourseDate(previousDate, true)
                throw error
            } finally {
                const remainingCells = { ...this.savingAttendanceCells }
                delete remainingCells[cellKey]
                this.savingAttendanceCells = remainingCells
            }
        },
        targetOutlinedCourseDate(referenceDate = new Date()) {
            const todayKey = applicationDate(referenceDate)
            const dates = this.sortedCourseDates.filter((courseDate) => {
                const dateKey = this.normalizeDateKey(courseDate?.date)

                return dateKey && dateKey >= todayKey && !this.isFreeCourseDate(courseDate)
            })

            return dates.reduce((nextDate, courseDate) => (
                !nextDate || this.normalizeDateKey(courseDate.date) < this.normalizeDateKey(nextDate.date)
                    ? courseDate
                    : nextDate
            ), null)
        },
        targetInitialScrollCourseDate(referenceDate = new Date()) {
            const todayKey = this.dateKey(referenceDate)
            const datedCourseDates = this.sortedCourseDates.filter((courseDate) => this.normalizeDateKey(courseDate?.date))
            if (!datedCourseDates.length) return null

            const todayCourseDate = datedCourseDates.find((courseDate) => this.normalizeDateKey(courseDate.date) === todayKey)
            if (todayCourseDate) return todayCourseDate

            return datedCourseDates.find((courseDate) => this.normalizeDateKey(courseDate.date) > todayKey)
                || datedCourseDates[datedCourseDates.length - 1]
        },
        updateCourseTableRowHover(event) {
            if (event.pointerType && event.pointerType !== 'mouse' || this.courseTableDrag?.active) {
                this.clearCourseTableRowHover()
                return
            }

            const table = event.currentTarget
            const target = event.target instanceof Element ? event.target : null
            const cell = target?.closest('td, th') || null
            if (!cell || cell.closest('table') !== table || cell.parentElement?.parentElement?.parentElement !== table) {
                this.clearCourseTableRowHover()
                return
            }

            if (cell.classList.contains('course-table-entry-cell--free-reason')) {
                this.positionCourseTableRowHoverFromFreeCell(cell, event.clientY)
                return
            }

            const row = cell.parentElement
            this.setCourseTableRowHover(row.classList.contains('course-table-row') ? row : null)
        },
        moveCourseTableRowHover(event) {
            const target = event.target instanceof Element ? event.target : null
            const freeCell = target?.closest('.course-table-entry-cell--free-reason') || null
            if (!freeCell || freeCell.closest('table') !== event.currentTarget) return
            if (event.pointerType && event.pointerType !== 'mouse' || this.courseTableDrag?.active) {
                this.clearCourseTableRowHover()
                return
            }

            this.positionCourseTableRowHoverFromFreeCell(freeCell, event.clientY)
        },
        positionCourseTableRowHoverFromFreeCell(freeCell, clientY) {
            const table = freeCell.closest('table')
            if (!this.courseTableFreeBandRowSlices) {
                const cellTop = freeCell.getBoundingClientRect().top
                const rows = Array.from(table.querySelectorAll('tr.course-table-row'))
                    .filter((row) => row.parentElement?.parentElement === table)
                this.courseTableFreeBandRowSlices = rows.map((row) => {
                    const rect = row.getBoundingClientRect()
                    return { row, top: rect.top - cellTop, height: rect.height }
                })
            }

            const y = clientY - freeCell.getBoundingClientRect().top
            const match = this.courseTableFreeBandRowSlices.find((slice) => y >= slice.top && y < slice.top + slice.height)
            this.setCourseTableRowHover(match ? match.row : null)
        },
        setCourseTableRowHover(row) {
            if (row === this.hoveredCourseTableStudentRow) return

            if (this.hoveredCourseTableStudentRow) {
                this.hoveredCourseTableStudentRow.classList.remove('course-table-row--hover')
            }
            this.hoveredCourseTableStudentRow = row || null
            this.clearCourseTableFreeBand()

            if (!row) return
            row.classList.add('course-table-row--hover')

            const table = row.parentElement?.parentElement
            const freeCells = table
                ? Array.from(table.querySelectorAll('.course-table-entry-cell--free-reason')).filter((cell) => cell.closest('table') === table)
                : []
            if (!freeCells.length) return

            const rowRect = row.getBoundingClientRect()
            const top = rowRect.top - freeCells[0].getBoundingClientRect().top
            const height = rowRect.height
            for (const cell of freeCells) {
                cell.style.setProperty('--course-table-free-band-top', `${top}px`)
                cell.style.setProperty('--course-table-free-band-height', `${height}px`)
                cell.style.setProperty('--course-table-free-band-display', 'block')
            }
            this.courseTableFreeBandCells = freeCells
            const freeRow = freeCells[0].parentElement
            if (freeRow) {
                freeRow.classList.add('course-table-row--suppress-hover')
                this.courseTableFreeBandSuppressRow = freeRow
            }
        },
        clearCourseTableFreeBand() {
            for (const cell of this.courseTableFreeBandCells) {
                cell.style.removeProperty('--course-table-free-band-top')
                cell.style.removeProperty('--course-table-free-band-height')
                cell.style.removeProperty('--course-table-free-band-display')
            }
            this.courseTableFreeBandCells = []
            this.courseTableFreeBandRowSlices = null
            if (this.courseTableFreeBandSuppressRow) {
                this.courseTableFreeBandSuppressRow.classList.remove('course-table-row--suppress-hover')
                this.courseTableFreeBandSuppressRow = null
            }
        },
        clearCourseTableRowHover() {
            this.setCourseTableRowHover(null)
        },
        clearCourseTableHover() {
            this.clearHoveredCourseTableColumn()
            this.clearCourseTableRowHover()
        },
        hoverCourseTableColumn(event) {
            this.updateCourseTableRowHover(event)
            if (event.pointerType && event.pointerType !== 'mouse') {
                this.clearHoveredCourseTableColumn()
                return
            }
            if (this.courseTableDrag?.active) return

            const table = event.currentTarget
            const cell = event.target instanceof Element ? event.target.closest('td, th') : null
            const row = cell?.parentElement
            const dateCellSelector = '.course-table-date-col, .course-table-work-cell, .course-games-cell, '
                + '.course-table-curriculum-cell, .course-table-content-cell, .course-table-entry-cell'
            if (
                !cell
                || cell.closest('table') !== table
                || row?.tagName !== 'TR'
                || row.parentElement?.parentElement !== table
                || cell.cellIndex < 1
                || cell.colSpan !== 1
                || !cell.matches(dateCellSelector)
            ) {
                this.clearHoveredCourseTableColumn()
                return
            }

            const courseDates = this.sortedCourseDates
            let courseDate = null
            if (row.cells.length - 1 === courseDates.length) {
                courseDate = courseDates[cell.cellIndex - 1] || null
            } else if (row.classList.contains('course-table-row') && cell.classList.contains('course-table-entry-cell--interactive')) {
                const nonFreeCourseDates = courseDates.filter((item) => !this.isFreeCourseDate(item))
                courseDate = nonFreeCourseDates[cell.cellIndex - 1] || null
            }

            const key = courseDate ? this.courseDateScrollKey(courseDate) : null
            if (key !== this.hoveredCourseDateColumnKey) this.hoveredCourseDateColumnKey = key
        },
        clearHoveredCourseTableColumn() {
            if (this.hoveredCourseDateColumnKey !== null) this.hoveredCourseDateColumnKey = null
        },
        startCourseTableDrag(event) {
            if (event.pointerType !== 'mouse') return

            this.courseTableDragClickPending = false
            const { currentTarget, target } = event
            if (event.button !== 0 || event.buttons !== 1 || currentTarget.scrollWidth <= currentTarget.clientWidth) return
            if (!target.closest('td, th')) return
            const control = target.closest(
                'button, a, input, select, textarea, label, img, [contenteditable]:not([contenteditable="false"]), '
                + '[draggable="true"], [role="button"]:not(td, th), [role="link"], [role="switch"]',
            )
            if (control && !control.matches(
                '.course-table-curriculum-cell-button, .course-date-cell-action',
            )) return

            this.courseTableDrag = {
                pointerId: event.pointerId,
                lastX: event.clientX,
                startY: event.clientY,
                scrollLeft: currentTarget.scrollLeft,
                active: false,
            }
        },
        moveCourseTableDrag(event) {
            const drag = this.courseTableDrag
            if (drag?.pointerId !== event.pointerId) return
            if (event.buttons !== 1) {
                this.finishCourseTableDrag(event)
                return
            }

            const scrollContainer = event.currentTarget
            const distanceX = event.clientX - drag.lastX
            const startingDrag = !drag.active
            if (startingDrag) {
                const horizontal = Math.abs(distanceX)
                const vertical = Math.abs(event.clientY - drag.startY)
                if (vertical >= 6 && vertical >= horizontal) {
                    this.finishCourseTableDrag(event)
                    return
                }
                if (horizontal < 2 || horizontal <= vertical) return

                scrollContainer.setPointerCapture(event.pointerId)
                drag.active = true
                this.clearHoveredCourseTableColumn()
                this.clearCourseTableRowHover()
                this.courseTableDragClickPending = true
            }

            event.preventDefault()
            if (startingDrag) scrollContainer.classList.add('course-table-scroll--dragging')
            const maximumScrollLeft = scrollContainer.scrollWidth - scrollContainer.clientWidth
            drag.scrollLeft = Math.min(Math.max(0, maximumScrollLeft), Math.max(0, drag.scrollLeft - distanceX))
            scrollContainer.scrollLeft = drag.scrollLeft
            drag.lastX = event.clientX
        },
        finishCourseTableDrag(event) {
            if (this.courseTableDrag?.pointerId === event.pointerId) {
                if (this.courseTableDrag.active) event.currentTarget.classList.remove('course-table-scroll--dragging')
                this.courseTableDrag = null
            }
        },
        suppressCourseTableDragClick(event) {
            if (!this.courseTableDragClickPending || event.detail === 0) return
            if (event.pointerType && event.pointerType !== 'mouse') return

            this.courseTableDragClickPending = false
            event.preventDefault()
            event.stopPropagation()
        },
        revealFocusedCourseDate(event) {
            if (!this.v4Layout || !event.target.matches(':focus-visible')) return

            const column = event.target.closest('.course-table-date-col, .course-table-work-cell, .course-games-cell')
            if (!column) return

            const container = event.currentTarget
            const fixedEdge = container.querySelector('.course-table-student-col').getBoundingClientRect().right
            const { left, right } = column.getBoundingClientRect()
            if (left < fixedEdge - 1 || right > container.getBoundingClientRect().right + 1) {
                column.scrollIntoView({ block: 'nearest', inline: 'center' })
            }
        },
        async switchCourseDateView(view, courseDate) {
            if (this.viewSwitchDisabled || view === this.tableView) return

            const dateKey = this.courseDateScrollKey(courseDate)
            this.courseDateViewAnchorKey = dateKey
            this.$emit('change-view', view)
            await this.$nextTick()

            if (this.tableView !== view || this.courseDateViewAnchorKey !== dateKey) return

            const column = this.scrollToCourseDateColumn(dateKey)
            const focusSelector = this.v4Layout
                ? '.course-table-date-actions-trigger'
                : '.course-table-date-view-switch [aria-pressed="true"]'
            column?.querySelector(focusSelector)?.focus({ preventScroll: true })
        },
        scrollToInitialCourseDate() {
            this.$nextTick(() => {
                if (this.courseDateViewAnchorKey && this.scrollToCourseDateColumn(this.courseDateViewAnchorKey)) return

                const target = this.targetInitialScrollCourseDate()
                if (target) this.scrollToCourseDateColumn(this.courseDateScrollKey(target))
            })
        },
        jumpToOutlinedCourseDate() {
            if (!this.outlinedCourseDate) return

            const column = this.scrollToCourseDateColumn(this.courseDateScrollKey(this.outlinedCourseDate))
            column?.focus({ preventScroll: true })
        },
        scrollToCourseDateColumn(dateKey) {
            const scrollContainer = this.$refs.courseTableScroll
            if (!scrollContainer) return null

            const column = Array.from(scrollContainer.querySelectorAll('[data-course-date-key]'))
                .find((element) => element.dataset.courseDateKey === dateKey)
            if (!column) return null

            const studentColumnWidth = scrollContainer.querySelector('.course-table-student-col')?.offsetWidth || 0
            scrollContainer.scrollLeft = Math.max(
                column.offsetLeft - ((scrollContainer.clientWidth + studentColumnWidth) / 2) + (column.offsetWidth / 2),
                0,
            )

            return column
        },
        courseDateScrollKey(courseDate) {
            return `course-date-${courseDate?.id || this.normalizeDateKey(courseDate?.date) || 'unknown'}`
        },
        studentName(student) {
            return [student?.last_name, student?.first_name]
                .map((value) => String(value || '').trim())
                .filter(Boolean)
                .join(', ') || 'Schüler:in ohne Namen'
        },
        studentLastName(student) {
            return String(student?.last_name || '').trim() || 'Schüler:in'
        },
        studentFirstName(student) {
            return String(student?.first_name || '').trim()
        },
        studentClassValue(student) {
            return (student?.schoolclass || student?.class || '').toString()
        },
        restoreStudentColumnDisplay(key) {
            const display = { ...defaultStudentColumnDisplay }
            if (key) {
                try {
                    const saved = JSON.parse(localStorage.getItem(key) || 'null')
                    for (const option of Object.keys(display)) {
                        if (typeof saved?.[option] === 'boolean') display[option] = saved[option]
                    }
                } catch {
                    // Private browsing or invalid storage must not block the table.
                }
            }
            this.studentColumnDisplay = display
        },
        toggleStudentColumnDisplay(option) {
            this.studentColumnDisplay[option] = !this.studentColumnDisplay[option]
            const key = this.studentColumnDisplayStorageKey
            if (!key) return

            try {
                localStorage.setItem(key, JSON.stringify(this.studentColumnDisplay))
            } catch {
                // The selection still applies to the current table.
            }
        },
        async loadStudentTableIdentityDetails(request) {
            const { requestId, key, courseId, userId, birthDetails, lastLogin } = request
            try {
                const response = await axios.get(studentLoginDates.url(courseId, {
                    query: { table_birth_details: birthDetails ? 1 : 0, table_last_login: lastLogin ? 1 : 0 },
                }))
                if (requestId !== this.studentTableIdentityRequestId || key !== this.studentTableIdentityRequestKey
                    || !this.v4Layout) return

                const data = response?.data?.data
                if (String(data?.course_id) !== String(courseId) || !Array.isArray(data?.students)) return

                const rows = {}
                for (const row of data.students) {
                    if (!row || row.course_student_id === null || row.course_student_id === undefined) continue
                    rows[String(row.course_student_id)] = row
                }
                this.studentTableIdentityResult = {
                    courseId: String(courseId),
                    userId: userId === null || userId === undefined ? '' : String(userId),
                    birthDetails,
                    lastLogin,
                    rows,
                }
            } catch {
                // Failed or unauthorized requests leave sensitive details hidden without placeholders.
            }
        },
        studentTableBirthDetailsText(student) {
            if (!this.v4Layout || !this.studentColumnDisplay.birthDetails) return ''
            const membershipId = student?.course_student_id
            if (membershipId === null || membershipId === undefined) return ''
            const row = this.studentTableIdentityByMembership[String(membershipId)]
            if (!row?.birth_date) return ''

            const birthDate = this.formatDateShort(row.birth_date, { year: 'numeric' })
            if (!birthDate) return ''

            return row.age !== null && row.age !== undefined ? `${birthDate} · ${row.age} Jahre` : birthDate
        },
        studentTableLastLoginText(student) {
            if (!this.v4Layout || !this.studentColumnDisplay.lastLogin) return ''
            const membershipId = student?.course_student_id
            if (membershipId === null || membershipId === undefined) return ''
            const loginAt = this.studentTableIdentityByMembership[String(membershipId)]?.login_at

            return typeof loginAt === 'string' && loginAt.trim() ? `Letzte Anmeldung: ${loginAt}` : ''
        },
        studentComment(student) {
            const comment = String(student?.comment || '').trim()
            if (!comment) return ''

            const spacedComment = comment
                .replace(/<br\s*\/?>/gi, ' ')
                .replace(/<\/(?:p|div|li|h[1-6])>/gi, ' ')
            if (typeof DOMParser !== 'undefined') {
                const document = new DOMParser().parseFromString(spacedComment, 'text/html')

                return (document.body?.textContent || '').replace(/\s+/g, ' ').trim()
            }

            return spacedComment.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim()
        },
        studentTooltipDetails(student) {
            const details = [
                ['Klasse', this.studentClassValue(student)],
                ['Geschlecht', this.studentSexTitle(student)],
                ['E-Mail', student?.email_is_placeholder ? '' : String(student?.email || '').trim()],
                ['Telefon', String(student?.phone || '').trim()],
                ['1. Semester', String(student?.sem_1_grade || '').trim()],
                ['2. Semester', String(student?.sem_2_grade || '').trim()],
                ['Jahresnote', String(student?.sem_grade || '').trim()],
                ['Verhalten 1. Semester', String(student?.behaviour_1_grade || '').trim()],
                ['Verhalten 2. Semester', String(student?.behaviour_2_grade || '').trim()],
                ['Verhalten gesamt', String(student?.behaviour_grade || '').trim()],
            ]

            return details
                .filter(([, value]) => value)
                .map(([label, value]) => ({ label, value }))
        },
        normalizedStudentSex(student) {
            return String(student?.sex || '').trim().toLowerCase()
        },
        studentSexIcon(student) {
            const sex = this.normalizedStudentSex(student)
            if (sex === 'm') return 'mdi-gender-male'
            if (sex === 'w' || sex === 'f') return 'mdi-gender-female'
            if (sex === 'd') return 'mdi-gender-non-binary'

            return ''
        },
        studentSexColor(student) {
            const sex = this.normalizedStudentSex(student)
            if (sex === 'm') return 'blue'
            if (sex === 'w' || sex === 'f') return 'pink'
            if (sex === 'd') return 'amber-darken-2'

            return undefined
        },
        studentSexTitle(student) {
            const sex = this.normalizedStudentSex(student)
            if (sex === 'm') return 'männlich'
            if (sex === 'w' || sex === 'f') return 'weiblich'
            if (sex === 'd') return 'divers'

            return ''
        },
        isStudentCanceled(student) {
            return !!student?.canceled_at || !!student?.deleted_at
        },
        compareStudentsBySelectedSort(first, second) {
            return comparePersonNames(first, second)
        },
        getWeekdayShort(date) {
            if (!date) return ''
            const parsedDate = parseLocalDate(date)
            if (isNaN(parsedDate.getTime())) return ''

            return parsedDate.toLocaleDateString('de-DE', { weekday: 'short' })
        },
        formatDateShort(date, options = {}) {
            if (!date) return ''
            const parsedDate = parseLocalDate(date)
            if (isNaN(parsedDate.getTime())) return ''

            return parsedDate.toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit', ...options })
        },
        normalizeDateKey(date) {
            if (date === null || date === undefined || date === '') return ''

            const parsedDate = parseLocalDate(date)
            if (isNaN(parsedDate.getTime())) return ''

            return this.dateKey(parsedDate)
        },
        calendarDaysBetween(startDate, finishDate) {
            const startDateKey = this.normalizeDateKey(startDate)
            const finishDateKey = this.normalizeDateKey(finishDate)
            if (!startDateKey || !finishDateKey) return null

            const utcTimestamp = (dateKey) => {
                const [year, month, day] = dateKey.split('-').map(Number)

                return Date.UTC(year, month - 1, day)
            }
            const millisecondsPerDay = 24 * 60 * 60 * 1000

            return Math.round(
                (utcTimestamp(finishDateKey) - utcTimestamp(startDateKey)) / millisecondsPerDay,
            )
        },
        courseWorkDurationLabel(work) {
            const durationDays = this.calendarDaysBetween(
                work?.date_for_all_groups,
                work?.finish_until_date,
            )
            if (!Number.isInteger(durationDays)) return ''

            return durationDays === 1 ? '1 Tag' : `${durationDays} Tage`
        },
        dateKey(date) {
            const parsedDate = parseLocalDate(date)
            if (isNaN(parsedDate.getTime())) return ''

            const year = parsedDate.getFullYear()
            const month = String(parsedDate.getMonth() + 1).padStart(2, '0')
            const day = String(parsedDate.getDate()).padStart(2, '0')

            return `${year}-${month}-${day}`
        },
    },
}
</script>

<style scoped>
.work-status-checking :deep(.v-btn--disabled),
.work-status-checking :deep(.v-icon) {
    opacity: 1;
}

.work-status-checking :deep(.v-icon) {
    color: #526781 !important;
}

.course-table-cell-work-heading :deep(.work-import-action) {
    display: contents;
}

.course-table-cell-work-heading :deep(.work-quick-import-hint) {
    flex-basis: 100%;
    margin-top: 0;
    max-width: none;
}

.course-table-work-summary-status :deep(.v-icon) {
    flex: 1 1 0;
}

.course-table-date-trigger {
    width: 100%;
    color: inherit;
    display: block;
    font: inherit;
    text-align: inherit;
    cursor: pointer;
}

.course-table-hour--cancelled {
    background: var(--course-table-free-cell-background);
    color: #1b5e20;
    text-decoration: line-through;
}

.course-table-card {
    border: 1px solid rgba(37, 99, 235, 0.16);
    overflow: hidden;
}

.course-table-panel--v4 .course-table-period {
    border: 1px solid var(--v4-line, #d5dfe6);
    border-radius: 6px;
    background: var(--v4-canvas, #f8fafc);
    color: var(--v4-ink, #233147);
}

.course-table-panel--v4 .course-table-card {
    border-color: var(--v4-line, #bac7d6);
}

.course-table-date-count {
    font-size: 0.84rem;
    color: #3f4d63;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
}

.course-table-period .course-table-semester-options {
    flex-wrap: wrap;
    gap: 4px;
    height: auto;
    overflow: visible;
}

.course-table-period .course-table-semester-options :deep(.v-btn) {
    background: var(--v4-card, #fff);
    border: 1px solid #bac7d6;
    border-radius: 6px;
    color: var(--v4-ink, #172033);
    min-height: 36px;
    text-transform: none;
}

.course-table-period .course-table-semester-options :deep([aria-pressed='true']) {
    background: var(--v4-teaching-ink, #205576);
    border-color: var(--v4-teaching-ink, #205576);
    color: #fff;
    font-weight: 700;
}

.course-table-period .course-table-date-jump {
    min-height: 36px;
}

.course-table-period .course-table-semester-options :deep(.v-btn:focus-visible),
.course-table-period .course-table-date-jump:focus-visible {
    outline: 2px solid #1d4ed8;
    outline-offset: 1px;
}

.course-table-scroll {
    max-width: 100%;
    overflow: auto;
}

.course-table-panel--v4 .course-table-scroll {
    display: flex;
}

.course-table-panel--v4 .course-table-scroll:not(.course-table-scroll--dragging) {
    scroll-snap-type: x mandatory;
}

.course-table-panel--v4 .course-table-date-col {
    scroll-snap-align: none start;
}

.course-table-panel--v4 .course-table-title-row .course-table-date-col {
    --course-table-date-actions-height: 28px;

    min-width: 112px;
    padding: 6px;
    padding-block-end: calc(var(--course-table-date-actions-height) + 10px);
    width: 112px;
}

.course-table-panel--v4 .course-table-date-actions-trigger {
    align-items: center;
    background: transparent;
    border: 0;
    border-radius: 4px;
    display: inline-flex;
    gap: 2px;
    inset-block-end: 6px;
    inset-inline: 0;
    justify-content: center;
    margin-inline: auto;
    min-height: var(--course-table-date-actions-height);
    padding: 2px 4px;
    position: absolute;
    width: max-content;
    color: #f1f6f7;
    font: inherit;
    font-size: 0.7rem;
    font-weight: 600;
    line-height: 1.2;
    white-space: nowrap;
    cursor: pointer;
}

.course-table-date-menu-content {
    max-width: 300px;
    background: #fff;
}

.course-table-menu-details {
    color: #334155;
    line-height: 1.35;
}

.course-table-date-menu-item {
    align-items: center;
    background: transparent;
    border: 0;
    color: #172033;
    display: flex;
    font: inherit;
    font-size: 0.8rem;
    gap: 8px;
    min-height: 32px;
    padding: 5px 12px;
    text-align: left;
    width: 100%;
    cursor: pointer;
}

.course-table-date-menu-item:hover:not(:disabled) {
    background: #e5edf5;
}

.course-table-date-menu-item:focus-visible {
    outline: 2px solid #155c88;
    outline-offset: -2px;
}

.course-table-date-menu-item:disabled {
    cursor: default;
    opacity: 0.5;
}

.course-table-panel--v4 .course-table thead tr.course-table-title-row > th.course-table-date-col {
    background: #173d4b !important;
    color: #f1f6f7;
}

.course-table-panel--v4 .course-table thead tr.course-table-title-row > th.course-table-date-col:where(:not(.course-table-date-col--free, .course-table-date-col--warning)) {
    background: linear-gradient(
        to top,
        var(--course-table-work-column-background, var(--course-table-date-header-surface, #173d4b)) 4px,
        var(--course-table-date-header-surface, #173d4b) 4px
    ) !important;
}

.course-table-panel--v4 .course-table thead tr.course-table-title-row > th.course-table-date-col--free:where(:not(.course-table-date-col--warning)) {
    background: #206b45 !important;
}

.course-table-panel--v4 .course-table thead tr.course-table-title-row > th.course-table-date-col :is(
    .course-table-date-title,
    .course-table-date-trigger,
    .course-table-date-attendance-summary,
    .course-table-date-hours,
    .course-table-date-time
) {
    color: #f1f6f7;
}

.course-table-panel--v4 .course-table thead tr.course-table-title-row > th.course-table-date-col .course-table-date-completion :deep(.v-icon) {
    color: #f1f6f7 !important;
}

.course-table-panel--v4 .course-table thead tr.course-table-title-row > th.course-table-date-col .course-table-date-trigger:hover {
    background: rgba(241, 246, 247, 0.12);
}

.course-table-panel--v4 .course-table thead tr.course-table-title-row > th.course-table-date-col .course-table-date-actions-trigger,
.course-table-panel--v4 .course-table thead tr.course-table-title-row > th.course-table-date-col .course-table-date-actions-trigger:hover:not(:disabled) {
    color: #f1f6f7;
}

.course-table-panel--v4 .course-table thead tr.course-table-title-row > th.course-table-date-col .course-table-date-actions-trigger:hover:not(:disabled) {
    background: rgba(241, 246, 247, 0.14);
}

.course-table-panel--v4 .course-table thead tr.course-table-title-row > th.course-table-date-col .course-table-date-current-label {
    background: #f1f6f7;
    color: #173d4b;
}

.course-table-date-warning-note {
    border: 1px solid rgba(241, 246, 247, 0.85);
    border-radius: 4px;
    color: #f1f6f7;
    font-size: 0.68rem;
    font-weight: 700;
    line-height: 1.25;
    margin-top: 3px;
    padding: 1px 4px;
    white-space: nowrap;
}

.course-table-panel--v4 .course-table thead tr.course-table-title-row > th.course-table-date-col:focus-visible,
.course-table-panel--v4 .course-table thead tr.course-table-title-row > th.course-table-date-col .course-table-date-trigger:focus-visible,
.course-table-panel--v4 .course-table thead tr.course-table-title-row > th.course-table-date-col .course-table-date-actions-trigger:focus-visible {
    outline: 2px solid #f1f6f7 !important;
    outline-offset: 1px;
}

.course-table-panel--v4 .course-table thead tr.course-table-title-row > th.course-table-column--current:has(.course-table-date-next-label) {
    background: linear-gradient(to top, var(--course-table-work-column-background, #275a96) 4px, #275a96 4px) !important;
    box-shadow: inset 0 3px 0 #92c5fc;
}

.course-table-panel--v4 .course-table :deep(tr > th:first-child) {
    background: #173d4b !important;
    color: #f1f6f7;
}

.course-table-panel--v4 .course-table :deep(tr > th:first-child) :is(
    .course-table-header-label,
    .course-table-curriculum-label-content,
    .course-table-content-label-content,
    .course-table-student-name,
    .course-table-student-subline,
    .course-table-student-class,
    .course-table-presence-percentage
) {
    color: #f1f6f7;
}

.course-table-panel--v4 .course-table :deep(tr > th:first-child .course-game-link) {
    color: #f1f6f7;
}

.course-table-panel--v4 .course-table :deep(tr > th:first-child :is(.course-table-curriculum-label-content, .course-table-content-label-content) .v-icon) {
    color: #f1f6f7 !important;
}

.course-table-panel--v4 .course-table :deep(tr > th:first-child :is(
    .course-game-link, .course-table-curriculum-label-content
)) {
    background: transparent;
}

.course-table-panel--v4 .course-table :deep(tr > th:first-child button:focus-visible) {
    outline: 2px solid #f1f6f7 !important;
    outline-offset: 2px;
}

.course-table-date-col:focus-visible {
    outline: 2px solid #1d4ed8;
    outline-offset: -4px;
}

.course-table-panel--v4 .course-table :deep(tr > th:first-child) {
    border-inline-end: 2px solid #788797;
    box-shadow: 4px 0 6px -4px rgba(23, 32, 51, 0.34);
}

.course-table-panel--v4 .course-table :is(th, td) {
    border-bottom-color: #b9c3ce;
    border-right-color: #aab6c2;
}

.course-table-panel--v4 .course-table-title-row > th {
    border-bottom: 2px solid #8392a3;
}

.course-table-panel--v4 .course-table-title-row > th:where(:not(.course-table-column--current, .course-table-date-col--free)) {
    background: #e4e9f0;
}

.course-table-panel--v4 .course-table-title-row > .course-table-student-col {
    background: #dce4ec;
}

.course-table-panel--v4 .course-table-row .course-table-student-cell {
    background: #f0f3f6;
}

.course-table-panel--v4 .course-table-row:nth-child(even) .course-table-student-cell {
    background: #e9eef3;
}

.course-table-student-cell:focus-visible {
    outline: 2px solid #1d4ed8;
    outline-offset: -2px;
}

.course-table-scroll--dragging,
.course-table-scroll--dragging :deep(*) {
    cursor: grabbing !important;
    user-select: none;
}

.course-table {
    --course-table-free-cell-fill: #b4e2bb;
    --course-table-free-cell-background: var(--course-table-free-cell-fill);
    --course-table-hover-fill: #e9f2fb;
    --course-table-preview-width-limit: 11rem;
    --course-table-work-preview-width-limit: 12rem;

    border-collapse: separate;
    border-spacing: 0;
    min-width: 760px;
    table-layout: auto;
    width: max-content;
}

.course-table-panel--v4 .course-table {
    --course-table-row-header-hover: #245166;
    flex: none;
    min-width: max(100%, 760px);
}

.course-table th,
.course-table td {
    border-bottom: 1px solid #bac7d6;
    border-right: 1px solid #c6d1de;
    padding: 8px 7px;
    vertical-align: middle;
}

.course-table thead th {
    background: #e0ebf9;
    color: #1e3a8a;
    font-size: 0.74rem;
    font-weight: 800;
    position: sticky;
    text-align: left;
    top: 0;
    z-index: 3;
}

.course-table-student-col,
.course-table-student-cell {
    left: 0;
    min-width: 132px;
    position: sticky;
    width: 1%;
    white-space: nowrap;
}

.course-table-student-col {
    z-index: 4 !important;
}

.course-table-student-toggles {
    display: flex;
    flex-wrap: wrap;
    gap: 4px;
    margin-bottom: 4px;
}

.course-table-student-toggle {
    display: inline-grid;
    place-items: center;
    width: 32px;
    height: 32px;
    border: 1px solid #7e9aaa;
    border-radius: 5px;
    background: #244f60;
    color: #e1edf4;
}

.course-table-student-toggle[aria-pressed='false']:hover:not(:disabled) {
    background: #2f6378;
    border-color: #b8d6e4;
    color: #ffffff;
}

.course-table-student-toggle[aria-pressed='true'] {
    background: #c9e8ff;
    border-color: #c9e8ff;
    color: #12394b;
}

.course-table-student-toggle[aria-pressed='true']:hover:not(:disabled) {
    background: #e0f3ff;
    border-color: #ffffff;
    color: #0c2d3c;
}

.course-table-student-toggle:focus-visible {
    outline: 2px solid #c9e8ff;
    outline-offset: 2px;
}

.course-table-student-toggle:disabled {
    opacity: 0.48;
}

.course-table-student-extra {
    inline-size: max-content;
    max-inline-size: 70vw;
    margin-top: 3px;
    overflow-wrap: anywhere;
    white-space: normal;
    font-size: 0.72rem;
    font-weight: 400;
}

.course-table-student-cell {
    background: linear-gradient(180deg, #ffffff 0%, #fbfefc 100%);
    text-align: left;
    z-index: 2;
}

.course-table-panel--v4 .course-table .course-table-student-cell {
    padding-block: 4px;
}

.course-table-panel--v4 .course-table-student-subline :deep(.student-indicators) {
    flex-wrap: wrap;
    gap: 2px !important;
}

.course-table-panel--v4 .course-table-student-cell :deep(.assignment-progress--compact) {
    align-items: center;
    display: grid;
    gap: 4px;
    grid-template-columns: minmax(0, 1fr) auto;
    margin-top: 2px;
}

.course-table-panel--v4 .course-table-student-cell :deep(.assignment-progress-label) {
    grid-area: 1 / 2;
    margin-bottom: 0;
}

.course-table-panel--v4 .course-table-student-cell :deep(.assignment-progress-track) {
    grid-area: 1 / 1;
}

.course-table-title-row .course-table-date-col {
    min-width: 88px;
    vertical-align: top;
    width: 88px;
}

.course-table-title-row .course-table-date-col--with-view-switch {
    --course-table-date-view-switch-height: 24px;

    padding-block-start: calc(var(--course-table-date-view-switch-height) + 4px);
}

.course-table-date-attendance-line {
    display: inline-flex;
    align-items: center;
    gap: 4px;
}

.course-table-date-attendance-summary {
    color: #475569;
    font-size: 0.72rem;
    line-height: 1.2;
    text-align: center;
    white-space: nowrap;
}

.course-table-date-heading {
    position: relative;
    width: 100%;
}

.course-table-date-completion {
    align-items: center;
    display: flex;
    height: 1lh;
    inset-block-start: 0;
    inset-inline-end: 0;
    position: absolute;
}

.course-table-date-col--completed .course-table-date-title {
    padding-inline-end: 21px;
}

.course-table-header-label {
    font-size: 0.78rem;
    font-weight: 850;
}

.course-table-date-header {
    align-items: center;
    display: flex;
    flex-direction: column;
    text-align: center;
}

.course-table-date-view-switch {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    position: absolute;
    inset-block-start: 0;
    inset-inline: 0;
    color: #334155;
}

.course-table-date-view-switch button,
.course-table-panel--v4 .course-table-date-trigger {
    appearance: none;
    background: transparent;
    border: 0;
    border-radius: 4px;
    padding: 0;
    color: inherit;
}

.course-table-date-view-switch button {
    display: grid;
    height: var(--course-table-date-view-switch-height);
    place-items: center;
    position: relative;
    cursor: pointer;
}

.course-table-date-view-switch button:hover:not(:disabled),
.course-table-panel--v4 .course-table-date-trigger:hover {
    background: rgba(15, 50, 90, 0.08);
}

.course-table-date-view-switch button[aria-pressed='true'] {
    color: #205576;
}

.course-table-date-view-switch button[aria-pressed='true']::after {
    position: absolute;
    inset-block-end: 2px;
    inline-size: 12px;
    border-block-end: 2px solid currentColor;
    content: '';
}

.course-table-date-view-switch button:focus-visible,
.course-table-panel--v4 .course-table-date-trigger:focus-visible {
    outline: 2px solid currentColor;
    outline-offset: -2px;
}

.course-table-date-view-switch button:disabled {
    cursor: default;
    opacity: 0.6;
}

.course-table-date-current-label {
    background: #1d4ed8;
    border-radius: 6px;
    color: #ffffff;
    font-size: 0.66rem;
    font-weight: 800;
    line-height: 1.2;
    margin-bottom: 4px;
    padding: 3px 6px;
    white-space: nowrap;
}

.course-table-date-attendance-actions {
    align-items: center;
    display: flex;
    gap: 4px;
    justify-content: center;
    margin-top: 4px;
}

.course-table-date-attendance-action {
    height: 22px;
    min-width: 22px;
    width: 22px;
}

.course-table-date-title,
.course-table-date-completion {
    font-size: 0.82rem;
    line-height: 1.2;
}

.course-table-date-title {
    color: #172033;
    display: block;
    font-weight: 850;
    white-space: nowrap;
}

.course-table-date-hours,
.course-table-date-time,
.course-table-sub-text {
    color: #475569;
    font-size: 0.74rem;
    line-height: 1.25;
}

.course-table-date-hours,
.course-table-date-time {
    display: block;
}

.course-table-date-time {
    font-weight: 400;
}

.course-table-panel--v4 .course-table-date-title {
    font-size: 0.875rem;
    font-weight: 700;
    line-height: 1.4;
}

.course-table-panel--v4 :is(.course-table-date-hours, .course-table-date-time) {
    color: #334155;
    font-size: 0.75rem;
    font-weight: 400;
    font-variant-numeric: tabular-nums;
    line-height: 1.35;
}

.course-table-panel--v4 .course-table-date-time {
    white-space: nowrap;
}

.course-table-work-label,
.course-table-work-cell {
    --course-table-work-card-height: 54px;

    background: linear-gradient(180deg, #eff6ff 0%, #e8f1ff 100%);
    border-bottom: 2px solid rgba(37, 99, 235, 0.38) !important;
    border-top: 2px solid rgba(37, 99, 235, 0.38);
    height: 58px;
}

.course-table-panel--v4 .course-table .course-table-work-row > :is(th, td) {
    --course-table-work-card-height: 42px;
    height: 38px;
    padding-block: 4px;
}

.course-table-work-label {
    color: #1d4ed8;
    font-size: 0.78rem;
    font-weight: 850;
    left: 0;
    position: sticky;
    /* Keep the sticky label above work cards as their date columns scroll behind it. */
    z-index: 3;
}

.course-table-work-label-content {
    align-items: center;
    display: flex;
    gap: 6px;
}

.course-table-work-label--warning,
.course-table thead th.course-table-date-col--warning {
    background: var(--teaching-overview-accent) !important;
}

.course-table-date-col--warning :is(.course-table-date-hours, .course-table-date-time, .course-table-date-attendance-summary) {
    color: #172033;
}

.course-table-panel--v4 .course-table thead th.course-table-date-col--warning {
    background: #c2410c !important;
    color: #fff;
}

.course-table-panel--v4 .course-table-date-col--warning :is(
    .course-table-date-title, .course-table-date-hours, .course-table-date-time, .course-table-date-attendance-summary,
    .course-table-date-view-switch, .course-table-date-view-switch button
) {
    color: inherit;
}

.course-table-panel--v4 .course-table-date-col--warning .course-table-hour--cancelled {
    background: transparent;
    color: inherit;
}

.course-table-work-label--warning {
    color: #fff;
    font-size: var(--teaching-course-button-font-size);
    font-weight: var(--teaching-overview-accent-font-weight);
    letter-spacing: normal;
    line-height: normal;
}

.course-table-work-cell--free {
    background: var(--course-table-free-cell-background);
}

.course-table-work-cell {
    cursor: pointer;
    outline: none;
    position: relative;
    transition: background-color 0.15s ease, box-shadow 0.15s ease;
}

.course-table-date-work-link {
    background: transparent;
    border: 0;
    padding: 0;
    color: #205576;
    font: inherit;
    font-weight: 700;
    text-align: left;
    text-decoration: underline;
    overflow-wrap: anywhere;
    cursor: pointer;
}

.course-table-date-work-link:focus-visible {
    outline: 2px solid currentColor;
    outline-offset: 2px;
}

.course-table-work-cell[role="button"]:hover,
.course-table-work-cell:focus-visible {
    background: #dbeafe;
    box-shadow: inset 0 0 0 2px #1d4ed8;
}

.course-table-work-cell--selected {
    background: #bfdbfe;
    box-shadow: inset 0 0 0 3px #1d4ed8;
}

.course-table-content-label,
.course-table-content-cell {
    background: #f8fafc;
    height: 60px;
}

.course-table-curriculum-label,
.course-table-curriculum-cell {
    background: #faf5ff;
    border-bottom: 1px solid rgba(126, 34, 206, 0.22) !important;
    height: 52px;
}

.course-table-curriculum-label {
    color: #6b21a8;
    font-size: 0.78rem;
    font-weight: 850;
    left: 0;
    position: sticky;
    z-index: 2;
}

.course-table-curriculum-label-content {
    align-items: center;
    display: flex;
    gap: 6px;
}

.course-table-curriculum-cell {
    color: #581c87;
    cursor: pointer;
    position: relative;
    text-align: left;
    transition: background-color 0.15s ease, box-shadow 0.15s ease;
}

.course-table-curriculum-cell:hover,
.course-table-curriculum-cell:has(.course-table-curriculum-cell-button:focus-visible) {
    background: #ede9fe;
    box-shadow: inset 0 0 0 2px #8b5cf6;
}

.course-table-curriculum-cell--free {
    background: var(--course-table-free-cell-background);
}

.course-table-curriculum-cell-button {
    background: transparent;
    border: 0;
    border-radius: 0;
    box-shadow: none;
    color: inherit;
    display: block;
    min-width: 100%;
    padding: 0;
    text-align: inherit;
    width: min-content;
}

.course-table-curriculum-cell-button:focus-visible {
    outline: none;
}

.course-table-curriculum-cell-button::after {
    content: '';
    inset: 0;
    position: absolute;
}

.course-table-curriculum-content {
    display: block;
    font-size: 0.68rem;
    font-weight: 650;
    line-height: 13px;
}

.course-table-curriculum-content-word {
    display: inline-block;
    white-space: nowrap;
}

.course-table-curriculum-content-more {
    margin-inline-start: 2px;
}

.course-table-curriculum-empty {
    color: #a78bfa;
    display: block;
    text-align: center;
}

.course-table-panel--v4 .course-table-curriculum-empty {
    color: #6842ab;
}

.course-table-curriculum-tooltip-title {
    color: #ddd6fe;
    font-size: 0.72rem;
    font-weight: 800;
    margin-bottom: 4px;
    text-transform: uppercase;
}

.course-table-curriculum-tooltip-item {
    line-height: 1.35;
    padding: 3px 0;
}

.course-table-curriculum-tooltip-item + .course-table-curriculum-tooltip-item {
    border-top: 1px solid rgba(255, 255, 255, 0.2);
    margin-top: 3px;
    padding-top: 6px;
}

.course-table-curriculum-dialog-card {
    max-height: min(82vh, 760px);
}

.course-table-curriculum-dialog-title {
    align-items: center;
    display: flex;
    gap: 10px;
    white-space: normal;
}

.course-table-curriculum-dialog-title > div {
    min-width: 0;
}

.course-table-curriculum-dialog-content {
    overflow-y: auto;
    position: relative;
}

.course-table-curriculum-date {
    font-size: clamp(1.2rem, 3.5vw, 1.55rem);
    font-weight: 750;
    line-height: 1.3;
    overflow-wrap: anywhere;
}

.course-table-curriculum-dialog-list {
    padding: 16px;
}

.course-table-curriculum-chapter {
    background: rgb(var(--v-theme-surface));
    border: 1px solid rgba(var(--v-theme-on-surface), 0.12);
    border-radius: 12px;
    overflow: hidden;
}

.course-table-curriculum-chapter > .v-list-subheader {
    background: rgba(var(--v-theme-on-surface), 0.035);
    border-bottom: 1px solid rgba(var(--v-theme-on-surface), 0.08);
    font-weight: 650;
}

.course-table-curriculum-chapter + .course-table-curriculum-chapter {
    margin-top: 16px;
}

.course-table-curriculum-unit-heading {
    display: flex;
    align-items: center;
    gap: 6px;
}

.course-table-curriculum-unit-title {
    min-width: 0;
    overflow-wrap: anywhere;
    font-weight: 650;
}

.course-table-curriculum-planning {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 4px 8px;
    margin-top: 5px;
    font-size: 0.75rem;
    line-height: 1.4;
    font-weight: 400;
}

.course-table-curriculum-planning-status {
    align-items: center;
    display: inline-flex;
    gap: 4px;
    font-weight: 650;
}

.course-table-curriculum-planned-date {
    padding: 2px 7px;
    border-radius: 5px;
    background: rgba(var(--v-theme-on-surface), 0.055);
    color: rgb(var(--v-theme-on-surface));
    overflow-wrap: anywhere;
}

.course-table-curriculum-planned-date--current {
    background: rgba(var(--v-theme-success), 0.12);
    font-weight: 650;
}

.course-table-curriculum-dialog-unit + .course-table-curriculum-dialog-unit {
    border-top: 1px solid rgba(var(--v-theme-on-surface), 0.12);
}

.course-table-curriculum-unit-action {
    margin-inline-start: 16px;
    text-transform: none;
    letter-spacing: normal;
}

.course-table-file-preview {
    display: block;
    width: 100%;
    height: 68vh;
    border: 0;
}

.course-table-curriculum-dialog-loading,
.course-table-curriculum-dialog-empty {
    align-items: center;
    color: #64748b;
    display: flex;
    gap: 12px;
    justify-content: center;
    min-height: 180px;
    padding: 24px;
    text-align: center;
}

.course-table-curriculum-dialog-empty-topic {
    color: #64748b;
    font-size: 0.8rem;
    font-style: italic;
    padding: 0 24px 14px 56px;
}

:deep(.course-table-curriculum-dialog-list .v-list-subheader) {
    min-height: 36px;
    padding-inline: 16px;
}

.course-table-curriculum-dialog-title .text-subtitle-2,
:deep(.course-table-curriculum-dialog-list .v-list-subheader__text),
:deep(.course-table-curriculum-dialog-unit .v-list-item-title) {
    hyphens: none;
    min-width: 0;
    overflow-wrap: normal;
    overflow-x: auto;
    text-overflow: clip;
    white-space: normal;
}

:deep(.course-table-curriculum-dialog-unit) {
    --curriculum-text-accent-weight: 52%;
    --curriculum-primary-ink: color-mix(
        in srgb, rgb(var(--v-theme-primary)) var(--curriculum-text-accent-weight), rgb(var(--v-theme-on-surface))
    );
    --curriculum-success-ink: color-mix(
        in srgb, rgb(var(--v-theme-success)) var(--curriculum-text-accent-weight), rgb(var(--v-theme-on-surface))
    );
    --curriculum-error-ink: color-mix(
        in srgb, rgb(var(--v-theme-error)) var(--curriculum-text-accent-weight), rgb(var(--v-theme-on-surface))
    );
    background: rgb(var(--v-theme-surface));
    padding-block: 12px;
}

:deep(.course-table-curriculum-dialog-unit.v-theme--dark) {
    --curriculum-text-accent-weight: 20%;
}

:deep(.course-table-curriculum-dialog-unit .text-error) {
    color: var(--curriculum-error-ink) !important;
}

:deep(.course-table-curriculum-dialog-unit .text-success) {
    color: var(--curriculum-success-ink) !important;
}

.course-table-curriculum-file > .text-primary {
    color: var(--curriculum-primary-ink) !important;
}

:deep(.course-table-curriculum-dialog-unit .v-btn--variant-tonal) {
    background: rgb(var(--v-theme-surface));
}

:deep(.course-table-curriculum-dialog-unit .v-list-item__append) {
    align-self: start;
}

:deep(.course-table-curriculum-dialog-unit .v-list-item__prepend > .v-icon) {
    margin-inline-end: 10px;
}

:deep(.course-table-curriculum-dialog-unit .v-list-item-title) {
    font-size: 0.9rem;
    line-height: 1.35;
}

:deep(.course-table-curriculum-dialog-unit .course-table-curriculum-unit-action) {
    min-height: 44px;
}

:deep(.course-table-curriculum-dialog-unit--planned) {
    background: rgba(var(--v-theme-primary), 0.28);
    box-shadow: inset 2px 0 0 rgb(var(--v-theme-primary));
}

:deep(.course-table-curriculum-dialog-unit--linked) {
    background: rgba(var(--v-theme-success), 0.34);
    box-shadow: inset 2px 0 0 rgb(var(--v-theme-success));
}

.course-table-curriculum-dialog-actions .v-btn {
    min-height: 44px;
}

@media (max-width: 600px) {
    .course-table-curriculum-dialog-card {
        max-height: 88vh;
    }

    .course-table-curriculum-dialog-actions {
        padding: 12px 16px;
    }

    .course-table-curriculum-dialog-actions .v-spacer {
        display: none;
    }

    .course-table-curriculum-dialog-actions .v-btn {
        width: 100%;
    }

    :deep(.course-table-curriculum-dialog-unit--linked) {
        grid-template-areas: 'content' 'append';
        grid-template-columns: minmax(0, 1fr);
        row-gap: 8px;
    }

    :deep(.course-table-curriculum-dialog-unit--linked .v-list-item__append) {
        justify-self: start;
    }

    .course-table-curriculum-unit-action {
        margin-inline-start: 0;
    }
}

.course-table-content-label {
    color: #334155;
    font-size: 0.78rem;
    font-weight: 850;
    left: 0;
    position: sticky;
    z-index: 2;
}

.course-table-content-label-content {
    align-items: center;
    display: flex;
    gap: 6px;
}

.course-table-content-cell {
    cursor: pointer;
    outline: none;
    text-align: center;
    transition: background-color 0.15s ease, box-shadow 0.15s ease;
}

.course-table-content-cell:hover,
.course-table-content-cell:focus-visible {
    background: #e0e7ff;
    box-shadow: inset 0 0 0 2px #6366f1;
}

.course-table-content-cell--free {
    background: var(--course-table-free-cell-background);
}

.course-table-content-cell--selected {
    background: #c7d2fe;
    box-shadow: inset 0 0 0 3px #4f46e5;
}

.course-table-content-cell-layout {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
}

.course-table-content-cell-layout > .course-table-content-cell-icon {
    justify-self: center;
}

.course-table-content-cell:has(> .course-table-content-status) {
    position: relative;
}

.course-table-content-cell:has(> .course-table-content-status) > .course-table-content-cell-layout {
    padding-inline-end: 25px;
}

.course-table-panel--v4 .course-table-content-cell:has(> .course-table-content-status) .course-table-content-cell-preview {
    inline-size: 100%;
    min-inline-size: 0;
    max-inline-size: 100%;
    overflow-wrap: anywhere;
}

.course-table-content-cell > .course-table-content-status {
    position: absolute;
    inset-block-start: 8px;
    inset-inline-end: 7px;
}

.course-table-content-cell-icon {
    opacity: 0.8;
    transition: opacity 0.15s ease, scale 0.15s ease;
}

.course-table-content-cell-preview {
    -webkit-box-orient: vertical;
    -webkit-line-clamp: 4;
    display: -webkit-box;
    font-size: 0.68rem;
    line-height: 13px;
    max-height: 52px;
    overflow: hidden;
    padding: 0 5px;
    text-align: left;
    word-break: break-word;
}

.course-table-panel--v4 .course-table-content-cell-preview {
    /* Contribute the longest word to the column, then use the space the column actually has. */
    inline-size: min-content;
    min-inline-size: 100%;
    max-inline-size: var(--course-table-preview-width-limit);
    box-sizing: border-box;
    word-break: normal;
    overflow-wrap: break-word;
}

.course-table-content-cell:hover .course-table-content-cell-icon,
.course-table-content-cell:focus-visible .course-table-content-cell-icon {
    opacity: 1;
    scale: 1.12;
}

:deep(.course-table-content-tooltip-html) {
    white-space: normal;
}

:deep(.course-table-content-tooltip-html p) {
    margin: 0.25rem 0;
}

:deep(.course-table-content-tooltip-html h1),
:deep(.course-table-content-tooltip-html h2),
:deep(.course-table-content-tooltip-html h3) {
    font-weight: 800;
    line-height: 1.2;
    margin: 0.45rem 0 0.25rem;
}

:deep(.course-table-content-tooltip-html h1) {
    font-size: 1.25rem;
}

:deep(.course-table-content-tooltip-html h2) {
    font-size: 1.1rem;
}

:deep(.course-table-content-tooltip-html h3) {
    font-size: 1rem;
}

:deep(.course-table-content-tooltip-html ul),
:deep(.course-table-content-tooltip-html ol) {
    margin: 0.45rem 0;
    padding-left: 1.25rem;
}

:deep(.course-table-content-tooltip-html ul) {
    list-style-type: disc;
}

:deep(.course-table-content-tooltip-html ol) {
    list-style-type: decimal;
}

:deep(.course-table-content-tooltip-html blockquote) {
    background: rgba(255, 255, 255, 0.1);
    border-left: 3px solid rgba(255, 255, 255, 0.7);
    margin: 0.5rem 0;
    padding: 0.35rem 0.6rem;
}

:deep(.course-table-content-tooltip-html pre),
:deep(.course-table-content-tooltip-html code) {
    background: rgba(0, 0, 0, 0.24);
    border-radius: 4px;
    font-family: monospace;
}

:deep(.course-table-content-tooltip-html pre) {
    overflow-x: auto;
    padding: 0.5rem;
    white-space: pre-wrap;
}

:deep(.course-table-content-tooltip-html code) {
    padding: 0.08rem 0.2rem;
}

:deep(.course-table-content-tooltip-html pre code) {
    background: transparent;
    padding: 0;
}

:deep(.course-table-content-tooltip-html hr) {
    border-color: rgba(255, 255, 255, 0.35);
    margin: 0.55rem 0;
}

:deep(.course-table-work-tooltip) {
    line-height: 1.35;
    padding: 12px 14px;
    white-space: pre-line;
}

.course-table-group-member-chip {
    cursor: help;
}

:deep(.course-table-group-member-tooltip) {
    line-height: 1.35;
    padding: 12px 14px;
}

.course-table-group-member-tooltip-name {
    font-size: 0.9rem;
    font-weight: 800;
    margin-bottom: 8px;
}

.course-table-group-member-tooltip-grade {
    display: flex;
    gap: 12px;
    justify-content: space-between;
}

.course-table-group-member-tooltip-grade > span,
.course-table-group-member-tooltip-comment > span {
    color: #d1d5db;
}

.course-table-group-member-tooltip-comment {
    border-top: 1px solid rgba(255, 255, 255, 0.24);
    margin-top: 8px;
    padding-top: 8px;
}

.course-table-group-member-tooltip-comment > div {
    margin-top: 3px;
    white-space: pre-wrap;
}

.course-table-work-list {
    align-items: center;
    display: flex;
    flex-direction: column;
    gap: 3px;
    justify-content: center;
    margin-inline: auto;
    max-width: 118px;
    min-height: 40px;
    width: 100%;
}

.course-table-panel--v4 .course-table-work-list {
    max-width: var(--course-table-work-preview-width-limit);
    min-height: 28px;
}

.course-table-work-timelines {
    display: grid;
    grid-auto-rows: var(--course-table-work-card-height);
    left: 0;
    pointer-events: none;
    position: absolute;
    right: 0;
    row-gap: 3px;
    top: 30px;
    z-index: 1;
}

.course-table-work-timeline {
    height: var(--course-table-work-card-height);
    position: relative;
    width: 100%;
}

.course-table-work-timeline-line {
    background: linear-gradient(90deg, #2563eb, #60a5fa);
    box-shadow: 0 0 4px rgba(37, 99, 235, 0.48);
    height: 2px;
    left: -1px;
    opacity: 0;
    position: absolute;
    top: calc(var(--course-table-work-card-height) / 2 - 1px);
    transition: opacity 0.15s ease;
}

.course-table-work-timeline--start .course-table-work-timeline-line {
    left: calc(50% + 6px);
    right: -1px;
}

.course-table-work-timeline--middle .course-table-work-timeline-line {
    left: -1px;
    right: -1px;
}

.course-table-work-timeline--arrow .course-table-work-timeline-line {
    right: 8px;
}

.course-table-work-timeline-card {
    background: rgba(37, 99, 235, 0.2);
    border: 1px solid rgba(37, 99, 235, 0.72);
    border-radius: 5px;
    box-shadow: 0 1px 4px rgba(37, 99, 235, 0.38);
    height: var(--course-table-work-card-height);
    left: 50%;
    position: absolute;
    top: 0;
    translate: -50% 0;
    width: 12px;
}

.course-table-work-timeline-card--group {
    background: rgba(22, 163, 74, 0.2);
    border-color: rgba(22, 163, 74, 0.72);
    box-shadow: 0 1px 4px rgba(22, 163, 74, 0.38);
}

.course-table-work-timeline-arrow {
    border-bottom: 6px solid transparent;
    border-left: 9px solid #2563eb;
    border-top: 6px solid transparent;
    filter: drop-shadow(0 0 3px rgba(37, 99, 235, 0.65));
    opacity: 0;
    position: absolute;
    right: -1px;
    top: calc(var(--course-table-work-card-height) / 2 - 6px);
    transition: opacity 0.15s ease;
}

.course-table-work-timeline--visible .course-table-work-timeline-line,
.course-table-work-timeline--visible .course-table-work-timeline-arrow {
    opacity: 1;
}

.course-table-work-empty-icon {
    left: 50%;
    opacity: 0.45;
    position: absolute;
    top: 5px;
    transition: opacity 0.15s ease, scale 0.15s ease;
    translate: -50% 0;
    /* Date actions scroll underneath the sticky row label. */
    z-index: 1;
}

.course-table-work-list--has-work {
    padding-top: 30px;
}

.course-table-panel--v4 .course-table-work-list--has-work {
    padding-top: 2px;
}

.course-table-panel--v4 .course-table-work-timelines {
    top: 6px;
}

.course-table-work-cell:hover .course-table-work-empty-icon,
.course-table-work-cell:focus-visible .course-table-work-empty-icon {
    opacity: 1;
    scale: 1.12;
}

.course-table-work-summary {
    display: flex;
    flex-direction: column;
    box-sizing: border-box;
    color: #1e3a8a;
    height: auto;
    min-height: var(--course-table-work-card-height);
    max-width: 112px;
    min-width: 112px;
    overflow: hidden;
    padding: 4px 6px;
    position: relative;
    text-align: left;
    z-index: 2;
}

.course-table-work-summary--group {
    color: #166534;
}

.course-table-panel--v4 .course-table-work-summary {
    max-width: var(--course-table-work-preview-width-limit);
    padding-block: 2px;
    width: min-content;
}

.course-table-work-title-width {
    width: min-content;
    max-width: calc(var(--course-table-work-preview-width-limit) - 14px);
    height: 0;
    overflow: hidden;
    visibility: hidden;
    white-space: normal;
    font-size: 0.7rem;
}

.course-table-work-summary--initial {
    color: rgb(var(--v-theme-on-surface));
}

.work-initial-type {
    font-size: 0.7rem;
    font-weight: 600;
}

.work-assessment-mode {
    height: auto;
    flex-wrap: wrap;
}

.work-assessment-mode :deep(.v-btn) {
    min-height: 44px;
    height: auto;
    text-transform: none;
    letter-spacing: normal;
}

.course-table-work-summary-meta {
    align-items: center;
    display: flex;
    font-size: 0.62rem;
    font-weight: 800;
    gap: 3px;
    line-height: 1;
    margin-bottom: 3px;
    text-transform: uppercase;
}

.course-table-work-summary-assessed,
.course-table-work-summary-next-action {
    align-items: center;
    display: flex;
    font-size: 11px;
    font-weight: 700;
    gap: 3px;
    line-height: 1.25;
    margin-top: auto;
    padding-top: 2px;
}

.course-table-work-summary-count {
    align-items: center;
    display: inline-flex;
    gap: 2px;
    margin-left: auto;
}

.course-table-panel--v4 .course-table-work-summary .text-success {
    color: #115e48 !important;
}

.course-table-panel--v4 .course-table-work-summary .text-error {
    color: #9f2424 !important;
}

.course-table-panel--v4 .course-table-work-summary .text-info {
    color: #155e75 !important;
}

.course-table-panel--v4 .course-table-work-summary .text-orange-darken-2 {
    color: #78380c !important;
}

.course-table-work-summary-title,
.course-table-work-summary-next-action > span {
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.course-table-work-summary-title {
    font-size: 0.7rem;
    font-weight: 400;
    line-height: 1.25;
}

.course-table-panel--v4 :is(.course-table-work-summary-title, .course-table-work-summary-next-action) {
    contain: inline-size;
}

.course-table-cell-entry-main-grade {
    font-size: 1.35rem;
    font-weight: 800;
    justify-content: center;
    min-width: 64px;
}

.work-import-actions :deep(.exercise-action) {
    display: contents;
}

.work-import-actions :deep(.v-btn) {
    height: auto;
    max-width: 100%;
    min-height: 32px;
    min-width: 0;
    padding-block: 6px;
}

.work-import-actions :deep(.v-btn__content) {
    line-height: 1.2;
    overflow-wrap: anywhere;
    text-align: left;
    white-space: normal;
}

.work-dialog-secondary-actions :deep(.v-btn) {
    min-height: 44px;
}

.course-table-date-work-list {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.course-table-date-work-date-input {
    flex: 0 1 220px;
    min-width: 180px;
}

.course-table-work-header {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
}

.course-table-work-context {
    display: contents;
}

.course-table-final-deadline {
    flex-basis: 100%;
    margin-top: 12px;
}

.course-table-work-card--saved > .course-table-work-header {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    grid-template-areas: "title actions" "context context";
    gap: 0 12px;
    padding-block: 10px 4px;
}

.course-table-work-title {
    grid-area: title;
    min-width: 0;
}

.course-table-work-title-editor {
    font-size: 1.5rem;
    font-weight: 700;
    line-height: 1.2;
    letter-spacing: normal;
    overflow-wrap: anywhere;
}

.course-table-work-title-editor :deep(.d-flex.align-center) {
    align-items: flex-start !important;
}

.course-table-work-title-editor :deep(.v-btn--icon) {
    flex-shrink: 0;
    margin-block-start: 2px;
}

.course-table-work-title-editor :deep(.v-input + .d-flex) {
    flex-wrap: wrap;
}

.course-table-work-title-editor :deep(.v-btn:not(.v-btn--icon)) {
    min-height: 44px;
}

.course-table-work-card--saved .course-table-work-context {
    grid-area: context;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0 6px;
    min-width: 0;
    color: rgba(var(--v-theme-on-surface), .72);
    font-size: .8125rem;
    font-weight: 400;
    line-height: 1.35;
    letter-spacing: normal;
}

.course-table-work-card--saved .course-table-work-date {
    height: 28px;
    padding-inline: 0;
    font-size: inherit;
}

.course-table-work-card--saved .course-table-work-date.cursor-pointer {
    text-decoration: underline dotted;
    text-underline-offset: .2em;
}

.course-table-work-duration {
    white-space: nowrap;
}

.course-table-work-card--saved .course-table-final-deadline {
    flex-basis: auto;
    margin-block-start: 0;
    margin-inline-start: 6px;
    min-width: 0;
    overflow-wrap: anywhere;
}

.course-table-work-card--saved .course-table-final-deadline :deep(.work-final-deadline__label) {
    display: inline;
    margin-inline-end: 6px;
    line-height: inherit;
}

.course-table-work-card--saved .course-table-final-deadline :deep(strong) {
    display: inline-block;
    max-width: 100%;
    font-weight: 600;
}

.course-table-work-card--saved .course-table-final-deadline :deep(.v-btn--icon) {
    flex: none;
    width: 30px;
    height: 30px;
}

.course-table-work-actions {
    grid-area: actions;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: flex-end;
    gap: 0 4px;
}

.course-table-work-actions :deep(.v-btn) {
    padding-inline: 6px;
    letter-spacing: normal;
    text-transform: none;
}

.course-table-work-card--saved > .course-table-work-header--v4 {
    display: flex;
    align-items: flex-start;
    gap: 4px 12px;
}

.course-table-work-header--v4 .course-table-work-title {
    flex: 0 0 100%;
}

.course-table-work-header--v4 .course-table-work-title-editor {
    font-size: 1.375rem;
    line-height: 1.3;
    hyphens: manual;
}

.course-table-work-header--v4 .course-table-work-title-editor :deep(.v-btn--icon) {
    width: 32px;
    height: 32px;
    margin-block-start: 0;
    font-size: 0.875rem;
}

.course-table-work-card--saved .course-table-work-header--v4 .course-table-work-context {
    align-self: center;
    flex: 1 1 240px;
}

.course-table-work-header--v4 .course-table-work-actions {
    flex: 0 1 auto;
    min-width: 0;
    max-width: 100%;
    margin-inline-start: auto;
}

.course-table-work-header--v4 .course-table-work-actions :deep(.v-btn) {
    font-size: 0.875rem;
    font-weight: 500;
    line-height: 1.25;
}

.course-table-work-header--v4 .course-table-work-actions :deep(.v-btn__prepend .v-icon) {
    font-size: 1rem;
}

.course-table-work-delete {
    color: rgb(var(--v-theme-error));
}

.course-table-work-delete:is(:hover, :focus-visible) {
    color: rgb(var(--v-theme-error-darken-1));
}

.course-table-work-card--saved > .course-table-work-body.v-card-text {
    padding-top: 0;
    padding-inline: 16px;
}

.course-table-work-card--saved .course-table-date-work-form {
    padding: 0;
    border: 0;
    border-radius: 0;
    background: transparent;
}

.course-table-work-card--saved .course-table-date-work-form > .v-tabs {
    border-bottom: 1px solid rgba(var(--v-border-color), .12);
    margin-bottom: 8px !important;
}

.course-table-work-card--saved .course-table-date-work-form :deep(.v-tab) {
    letter-spacing: normal;
    text-transform: none;
}

.course-table-work-meta-row.course-table-work-meta-row--summary {
    display: flex;
    flex-wrap: wrap;
    gap: 2px 18px;
    margin-bottom: 8px !important;
}

.course-table-work-meta-row--summary > div {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 2px 8px;
    min-width: 0;
}

.course-table-work-meta-row--summary > div > .text-caption {
    margin-bottom: 0 !important;
}

.course-table-work-meta-row--summary > div > .v-alert {
    flex-basis: 100%;
}

.course-table-work-metadata-action {
    min-width: 0;
    max-width: 100%;
    height: auto;
    padding-inline: 0 4px;
    letter-spacing: normal;
    text-align: start;
    text-transform: none;
}

.course-table-work-metadata-action :deep(.v-btn__content),
.course-table-work-metadata-dialog :deep(.v-label) {
    min-width: 0;
    white-space: normal;
    overflow-wrap: anywhere;
    line-height: 1.25;
}

.course-table-work-metadata-action :deep(.v-btn__append) {
    margin-inline: 6px 0;
    opacity: .7;
}

.course-table-work-metadata-dialog :deep(.v-card-actions .v-btn) {
    letter-spacing: normal;
    text-transform: none;
}

.course-table-work-card--saved .course-table-work-assessment-mode > .text-caption:first-child {
    margin-bottom: 2px !important;
}

.course-table-work-card--saved .course-table-work-assessment-mode > .text-caption:last-child {
    margin-block: 4px 10px !important;
    line-height: 1.4;
}

.course-table-work-assessment-mode > .work-assessment-mode:last-child {
    margin-block-end: 8px;
}

.course-table-work-card--saved .work-assessment-mode {
    --v-activated-opacity: .07;
    max-width: 100%;
    flex-wrap: nowrap;
}

.course-table-work-card--saved .work-assessment-mode :deep(.v-btn) {
    flex: 1 1 auto;
    min-width: 0;
    padding-inline: 10px;
    line-height: 1.25;
    white-space: normal;
}

.course-table-work-card--saved .work-assessment-mode :deep(.v-btn__content) {
    min-width: 0;
    white-space: normal;
    overflow-wrap: anywhere;
}

.course-table-work-card--saved .work-assessment-mode :deep(.v-btn__prepend) {
    display: none;
}

.course-table-work-card--saved :deep(.work-assessment-facts) {
    padding: 9px 0 0;
    margin-block-end: 12px;
    background: transparent;
    border: 0;
    border-block-start: 1px solid rgba(var(--v-border-color), .15);
    border-radius: 0;
    font-size: .875rem;
    line-height: 1.35;
}

.course-table-work-card--saved :deep(.work-assessment-facts dl) {
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 7rem), 1fr));
    gap: 6px 10px;
    margin-block-start: 4px;
}

.course-table-work-card--saved :deep(.work-assessment-facts .work-assessment-ways) {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    padding: 0;
    margin-block-end: 6px;
    border: 0;
}

.course-table-work-card--saved :deep(.work-assessment-facts dt),
.course-table-work-card--saved :deep(.work-assessment-facts .text-caption) {
    font-size: .75rem;
    line-height: 1.35;
}

.course-table-work-card--saved :deep(.work-assessment-facts .v-btn) {
    max-width: 100%;
    padding-inline: 6px;
    white-space: normal;
}

.course-table-work-card--saved :deep(.work-assessment-facts .v-btn__content) {
    white-space: normal;
}

@media (min-width: 601px) {
    .course-table-work-card--saved :deep(.work-assessment-facts .work-assessment-ways) {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }

    .course-table-work-card--saved :deep(.work-assessment-ways > :first-child) {
        grid-column: span 2;
    }
}

@media (max-width: 600px) {
    .course-table-work-card--saved > .course-table-work-header,
    .course-table-work-card--saved > .course-table-work-body.v-card-text {
        padding-inline: 12px;
    }

    .course-table-work-card--saved > .course-table-work-header {
        grid-template-columns: minmax(0, 1fr);
        grid-template-areas: "title" "context" "actions";
    }

    .course-table-work-card--saved .course-table-final-deadline {
        flex-basis: 100%;
        margin-inline-start: 0;
    }

    .course-table-work-actions {
        justify-content: flex-start;
    }

    .course-table-work-header--v4 .course-table-work-actions {
        margin-inline-start: 0;
    }
}

@media (max-width: 380px) {
    .course-table-work-actions :deep(.v-btn) {
        padding-inline: 3px;
    }

    .course-table-work-actions :deep(.v-btn__prepend) {
        margin-inline-end: 4px;
    }

    .course-table-work-card--saved :deep(.work-assessment-facts dl) {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .course-table-work-card--saved :deep(.work-assessment-facts .work-assessment-ways) {
        grid-template-columns: minmax(0, 1fr);
    }
}

.course-table-date-work-item {
    align-items: flex-start;
    background: #f8fafc;
    border: 1px solid rgba(148, 163, 184, 0.28);
    border-radius: 8px;
    display: flex;
    gap: 12px;
    justify-content: space-between;
    padding: 10px 12px;
}

.course-table-date-work-main {
    min-width: 0;
}

.course-table-date-work-form {
    background: #f8fafc;
    border: 1px solid rgba(37, 99, 235, 0.2);
    border-radius: 10px;
    padding: 12px;
}

.course-table-work-meta-row {
    align-items: start;
    display: grid;
    gap: 16px;
    grid-template-columns: repeat(2, minmax(0, 1fr));
}

.course-table-work-group-card {
    transition: background-color 0.15s ease, border-color 0.15s ease, box-shadow 0.15s ease;
}

.course-table-work-group-card--drop-target {
    background: rgba(37, 99, 235, 0.08);
    border-color: #2563eb !important;
    box-shadow: 0 0 0 2px rgba(37, 99, 235, 0.18);
}

.course-table-work-group-date-input {
    flex: 0 1 210px;
    min-width: 180px;
}

.course-table-work-group-student-chip {
    cursor: grab;
}
.course-table-special-grade-chip {
    height: auto;
    min-height: 24px;
    max-width: 100%;
    padding-block: 3px;
    white-space: normal;
}
.course-table-special-grade-chip :deep(.v-chip__content) {
    min-width: 0;
    white-space: normal;
    overflow: visible;
    overflow-wrap: anywhere;
    text-overflow: clip;
    line-height: 1.3;
}

.course-table-work-group-student-chip:active {
    cursor: grabbing;
}

.course-table-work-group-grade-grid {
    align-items: start;
    display: grid;
    gap: 12px;
    grid-template-columns: minmax(0, 1fr) minmax(240px, 2fr) minmax(100px, 130px);
}

.course-table-work-grade-person {
    align-items: center;
    display: flex;
    min-height: 40px;
}

@media (max-width: 600px) {
    .course-table-work-meta-row {
        grid-template-columns: minmax(0, 1fr);
    }

    .course-table-work-group-grade-grid {
        grid-template-columns: minmax(0, 1fr);
    }
}

.course-table-row {
    background: #ffffff;
    transition: background 0.15s ease, box-shadow 0.15s ease;
}

.course-table-row:nth-child(even) td,
.course-table-row:nth-child(even) .course-table-student-cell {
    background: #f2f6fc;
}

@media (hover: hover) {
    .course-table .course-table-row:hover:not(.course-table-row--suppress-hover) > .course-table-student-cell,
    .course-table .course-table-row--hover > .course-table-student-cell {
        background: var(--course-table-row-header-hover, #e3edf7) !important;
    }

    .course-table-row:hover:not(.course-table-row--suppress-hover) > td:not(.course-table-entry-cell--free),
    .course-table .course-table-row--hover > td:not(.course-table-entry-cell--free) {
        background: var(--course-table-hover-fill);
    }

    :where(.course-table-row:hover:not(.course-table-row--suppress-hover), .course-table-row--hover) > :is(td, .course-table-student-cell) {
        box-shadow: inset 0 1px #b8cde2, inset 0 -1px #b8cde2;
    }

    .course-table-entry-cell--free-reason::after {
        background: rgba(233, 242, 251, 0.55);
        box-shadow: inset 0 1px #b8cde2, inset 0 -1px #b8cde2;
        content: '';
        display: var(--course-table-free-band-display, none);
        height: var(--course-table-free-band-height, 0px);
        left: 0;
        pointer-events: none;
        position: absolute;
        right: 0;
        top: var(--course-table-free-band-top, 0px);
        z-index: 1;
    }

    .course-table .course-table-column--hovered.course-table-entry-cell--free-reason::after {
        box-shadow: inset 1px 0 #b8cde2, inset -1px 0 #b8cde2, inset 0 1px #b8cde2, inset 0 -1px #b8cde2;
    }
}

@media (hover: hover) {
    .course-table :deep(.course-table-column--hovered) {
        --course-table-free-cell-background: color-mix(in srgb, var(--course-table-free-cell-fill) 75%, var(--course-table-hover-fill));
        --course-table-date-header-surface: var(--course-table-row-header-hover, #245166);
    }

    .course-table :deep(td.course-table-column--hovered:where(:not(
        .course-table-entry-cell--free,
        .course-table-work-cell--free,
        .course-games-cell--free,
        .course-table-curriculum-cell--free,
        .course-table-content-cell--free
    ))) {
        background: var(--course-table-hover-fill);
    }

    .course-table :where(.course-table-column--hovered):where(:not(
        .course-table-work-cell--selected,
        .course-table-entry-cell--selected,
        .course-table-content-cell--selected
    )) {
        box-shadow: inset 1px 0 #b8cde2, inset -1px 0 #b8cde2;
    }

    .course-table :where(.course-table-row:hover:not(.course-table-row--suppress-hover), .course-table-row--hover) > :where(.course-table-column--hovered):where(:not(
        .course-table-work-cell--selected,
        .course-table-entry-cell--selected,
        .course-table-content-cell--selected
    )) {
        box-shadow: inset 1px 0 #b8cde2, inset -1px 0 #b8cde2, inset 0 1px #b8cde2, inset 0 -1px #b8cde2;
    }

    .course-table :deep(.course-games-cell.course-table-column--hovered) {
        box-shadow: inset 1px 0 #b8cde2, inset -1px 0 #b8cde2;
    }
}

.course-table-main-text {
    align-items: center;
    color: #172033;
    display: flex;
    font-weight: 500;
    justify-content: space-between;
    line-height: 1.12;
    min-width: 0;
    width: 100%;
}

.course-table-name-badges {
    flex: 0 0 auto;
    white-space: nowrap;
}

.course-table-student-name {
    min-width: 0;
    overflow-wrap: anywhere;
}

.course-table-early-warning {
    align-items: center;
    background: #fff3e0;
    border-radius: 4px;
    color: #713509;
    display: flex;
    font-size: 0.75rem;
    font-weight: 700;
    gap: 4px;
    line-height: 1.25;
    margin-block: 3px;
    padding: 2px 5px;
    width: fit-content;
}

.course-table-warning-target {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: .75rem;
    cursor: pointer;
}

.course-table-student-tooltip-warnings {
    margin-top: 4px;
    padding-inline-start: 1.15rem;
    white-space: normal;
}

.course-table-student-tooltip-warnings li + li {
    margin-top: 4px;
}

.course-table-early-warning:focus-visible {
    outline: 2px solid currentColor;
    outline-offset: 2px;
}

.course-table-entries-without-column {
    background: #e2e8f0;
    border-radius: 999px;
    color: #23354d;
    font-size: 0.66rem;
    font-weight: 750;
    line-height: 1.25;
    min-height: 20px;
    padding: 2px 6px;
}

.course-table-entries-without-column:focus-visible {
    outline: 2px solid #2563eb;
    outline-offset: 2px;
}

.course-table-entries-without-column:disabled {
    cursor: not-allowed;
    opacity: 0.55;
}

.course-table-entry-summary {
    display: flex;
    flex-wrap: wrap;
    gap: 2px 4px;
    margin-block-start: 2px;
    max-width: 100%;
}

.course-table-entry-summary-item {
    border-radius: 4px;
    font-size: 0.68rem;
    font-weight: 650;
    line-height: 1.25;
    overflow-wrap: anywhere;
    padding: 1px 4px;
}

.course-table-entry-summary-item--behaviour {
    background: #fff3e0;
    color: #713509;
}

.course-table-entry-summary-item--other {
    background: #e0f2fe;
    color: #075985;
}

.course-table-student-confirmation-warning {
    align-items: center;
    background: #dc2626;
    border-radius: 999px;
    color: #ffffff;
    display: inline-flex;
    flex: 0 0 auto;
    font-size: 0.68rem;
    font-weight: 800;
    height: 16px;
    justify-content: center;
    line-height: 1;
    min-width: 16px;
}

.course-table-presence-percentage {
    align-items: center;
    color: #166534;
    display: inline-flex;
    flex-shrink: 0;
    font-size: 0.7rem;
    font-weight: 400;
    gap: 3px;
    margin-left: 12px;
    text-align: right;
    white-space: nowrap;
}

.course-table-student-subline {
    align-items: center;
    color: #475569;
    display: flex;
    flex-wrap: wrap;
    font-size: 0.76rem;
    font-weight: 500;
    gap: 5px;
    line-height: 1.08;
    min-width: 0;
}

.course-table-student-class {
    color: #334155;
    font-weight: 650;
}

.course-table-student-comment {
    align-items: flex-start;
    color: #475569;
    display: flex;
    font-size: 0.7rem;
    font-weight: 450;
    gap: 4px;
    line-height: 1.2;
    margin-top: 5px;
    min-width: 0;
}

.course-table-student-comment-text {
    display: -webkit-box;
    -webkit-box-orient: vertical;
    -webkit-line-clamp: 2;
    overflow: hidden;
    overflow-wrap: anywhere;
}

:deep(.course-table-student-tooltip) {
    line-height: 1.35;
    padding: 12px 14px;
}

.course-table-student-tooltip-name {
    font-size: 0.95rem;
    font-weight: 800;
    margin-bottom: 8px;
}

.course-table-student-tooltip-detail {
    display: grid;
    gap: 12px;
    grid-template-columns: minmax(110px, auto) minmax(0, 1fr);
    padding: 2px 0;
}

.course-table-student-tooltip-detail > span,
.course-table-student-tooltip-comment > span {
    color: #d1d5db;
}

.course-table-student-tooltip-comment {
    border-top: 1px solid rgba(255, 255, 255, 0.24);
    margin-top: 8px;
    padding-top: 8px;
}

.course-table-student-tooltip-comment > div {
    margin-top: 3px;
    white-space: normal;
}

.course-table-entry-cell {
    position: relative;
    background: #ffffff;
    text-align: center;
}

.course-table-entry-cell--interactive {
    cursor: pointer;
    outline: none;
    transition: background-color 0.15s ease, box-shadow 0.15s ease;
}

.course-table-entry-cell--absent {
    position: relative;
}

.course-table-entry-cell-attendance-marker {
    pointer-events: none;
    position: absolute;
    right: 3px;
    top: 3px;
    z-index: 1;
}

.course-table-entry-cell :is(.course-table-entry-cell-attendance-marker, .course-table-attendance-marker .v-icon).text-success {
    color: #166534 !important;
}

.course-table-entry-cell :is(.course-table-entry-cell-attendance-marker, .course-table-attendance-marker .v-icon).text-error {
    color: #b91c1c !important;
}

.course-table-entry-cell--interactive:hover,
.course-table-entry-cell--interactive:focus-visible {
    background: #dbeafe !important;
    box-shadow: inset 0 0 0 2px #1d4ed8;
}

.course-table-entry-cell--selected {
    background: #bfdbfe !important;
    box-shadow: inset 0 0 0 3px #1d4ed8;
}

.course-table-transfer-bar {
    background: rgb(var(--v-theme-surface));
    border: 2px solid rgb(var(--v-theme-primary));
    border-radius: 8px;
    position: sticky;
    top: 0;
    z-index: 3;
}

.course-table-entry-cell--transfer-selected {
    background: #dbeafe !important;
    box-shadow: inset 0 0 0 3px #1d4ed8 !important;
}

.course-table-transfer-marker {
    color: #1e3a8a;
    display: block;
    font-size: 11px;
    font-weight: 700;
}

.course-table-entry-cell--transfer-unavailable {
    cursor: not-allowed;
    opacity: 0.5;
}

.course-table-entry-type-rows {
    display: flex;
    flex-direction: column;
    gap: 10px;
}

.course-table-entry-type-row {
    align-items: start;
    background: rgba(var(--v-theme-surface-variant), 0.22);
    border: 1px solid rgba(var(--v-theme-on-surface), 0.12);
    border-left-width: 4px;
    border-radius: 10px;
    display: grid;
    gap: 12px;
    grid-template-columns: 94px minmax(0, 1fr);
    padding: 10px 12px;
}

.course-table-entry-type-category {
    border-radius: 999px;
    font-size: 0.75rem;
    font-weight: 800;
    padding: 5px 8px;
    text-align: center;
}

.course-table-entry-type-row[data-category='Benotung'] {
    background: rgba(var(--v-theme-primary), 0.055);
    border-color: rgba(var(--v-theme-primary), 0.28);
}

.course-table-entry-type-row[data-category='Benotung'] .course-table-entry-type-category {
    background: rgba(var(--v-theme-primary), 0.14);
    color: rgb(var(--v-theme-primary));
}

.course-table-entry-type-row[data-category='Verhalten'] {
    background: rgba(var(--v-theme-warning), 0.07);
    border-color: rgba(var(--v-theme-warning), 0.35);
}

.course-table-entry-type-row[data-category='Verhalten'] .course-table-entry-type-category {
    background: rgba(var(--v-theme-warning), 0.18);
    color: rgb(var(--v-theme-warning));
}

.course-table-entry-type-row[data-category='Weitere'] {
    background: rgba(var(--v-theme-error), 0.065);
    border-color: rgba(var(--v-theme-error), 0.3);
    color: rgb(var(--v-theme-error));
}

.course-table-entry-type-row[data-category='Weitere'] .course-table-entry-type-category {
    background: rgba(var(--v-theme-error), 0.16);
    color: rgb(var(--v-theme-error));
}

@media (max-width: 600px) {
    .course-table-entry-type-row {
        grid-template-columns: 1fr;
    }

    .course-table-entry-type-category {
        justify-self: start;
    }
}

.course-table :deep(.course-table-column--current) {
    border-left: 2px solid #1d4ed8 !important;
    border-right: 2px solid #1d4ed8 !important;
}

.course-table-title-row .course-table-column--current {
    background: #dbeafe;
    border-top: 2px solid #1d4ed8 !important;
    box-shadow: inset 0 3px 0 #1d4ed8;
}

.course-table tbody tr:last-child .course-table-column--current {
    border-bottom: 2px solid #1d4ed8 !important;
}

.course-table:has(.course-table-date-next-label) .course-table-row td.course-table-column--current,
.course-table:has(.course-table-date-next-label) :deep(.course-games-cell.course-table-column--current) {
    background: #e2effd;
}

.course-table :deep(.course-table-column--marked-blue) {
    --course-table-work-column-background: #caddf7;
}

.course-table :deep(.course-table-column--marked-green) {
    --course-table-work-column-background: #ccefd2;
}

.course-table :deep(.course-table-column--marked-orange) {
    --course-table-work-column-background: #f8dfbf;
}

.course-table :deep(.course-table-column--marked-purple) {
    --course-table-work-column-background: #e1d3f6;
}

.course-table :deep(.course-table-column--marked-red) {
    --course-table-work-column-background: #f5d0d5;
}

.course-table :deep(:is(
    .course-table-column--marked-blue,
    .course-table-column--marked-green,
    .course-table-column--marked-orange,
    .course-table-column--marked-purple,
    .course-table-column--marked-red
):where(:not(
    .course-table-date-col--free,
    .course-table-date-col--warning,
    .course-games-cell--free,
    .course-table-work-cell--free,
    .course-table-curriculum-cell--free,
    .course-table-content-cell--free
))) {
    background: var(--course-table-work-column-background) !important;
}

.course-table-entry-cell-content {
    align-items: center;
    display: flex;
    flex-direction: column;
    gap: 6px;
    justify-content: center;
}

.course-table-entry-cell-badges {
    align-items: center;
    display: flex;
    flex-direction: column;
    gap: 3px;
    justify-content: center;
    max-width: 100%;
    padding-top: 10px;
}

.course-table-entry-cell-badge-row {
    align-items: center;
    display: flex;
    flex-direction: column;
    gap: 6px;
    justify-content: center;
    max-width: 100%;
}

.course-table-entry-cell-badge {
    font-size: 0.66rem;
    font-weight: 400;
    max-width: 82px;
}

.course-table-entry-cell-badge--supplementary {
    font-weight: 750;
}

.course-table-entry-cell-badge.text-warning {
    color: #85420a !important;
}

.course-table-entry-cell-badge.text-info {
    color: #155e75 !important;
}

.course-table-entry-cell-badge.text-error {
    color: #a61b1b !important;
}

.course-table-entry-cell-badge.text-secondary {
    color: #374151 !important;
}

.course-table-entry-cell-grade--missing {
    color: #b91c1c;
    font-weight: 400;
}

.course-table-entry-cell-performance {
    align-items: center;
    display: flex;
    flex-direction: column;
    gap: 3px;
    max-width: 92px;
}

:deep(.course-table-entry-tooltip) {
    line-height: 1.35;
    padding: 12px 14px;
}

.course-table-entry-tooltip-header {
    align-items: center;
    display: flex;
    gap: 16px;
    justify-content: space-between;
    margin-bottom: 8px;
}

.course-table-entry-tooltip-header > span,
.course-table-entry-tooltip-kind {
    color: #d1d5db;
}

.course-table-entry-tooltip-item {
    padding: 5px 0;
}

.course-table-entry-tooltip-item + .course-table-entry-tooltip-item {
    border-top: 1px solid rgba(255, 255, 255, 0.24);
    margin-top: 6px;
    padding-top: 10px;
}

.course-table-entry-tooltip-meta {
    align-items: center;
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}

.course-table-entry-tooltip-grade {
    border: 1px solid rgba(255, 255, 255, 0.48);
    border-radius: 999px;
    padding: 1px 7px;
}

.course-table-entry-tooltip-text {
    margin-top: 4px;
    white-space: pre-wrap;
}

.course-table-cell-entry-list {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.course-table-cell-entry {
    background: #f8fafc;
    border: 1px solid rgba(148, 163, 184, 0.28);
    border-radius: 8px;
    padding: 10px 12px;
    transition: border-color 0.18s ease, box-shadow 0.18s ease;
}

.course-table-cell-entry--selectable,
.course-table-cell-entry--selected .course-table-cell-entry-summary {
    cursor: pointer;
}

.course-table-cell-entry--selectable:hover,
.course-table-cell-entry--selected {
    border-color: rgba(var(--v-theme-primary), 0.55);
    box-shadow: 0 3px 12px rgba(var(--v-theme-primary), 0.1);
}

.course-table-cell-entry:focus-visible {
    border-radius: 6px;
    outline: 2px solid rgb(var(--v-theme-primary));
    outline-offset: 3px;
}

.course-table-cell-entry-list-comment {
    overflow-wrap: anywhere;
    white-space: pre-wrap;
}

.course-table-cell-work-entry {
    background: #ffffff;
    border: 1px solid rgba(var(--v-theme-primary), 0.2);
    border-radius: 8px;
    padding: 12px;
}

.course-table-cell-work-info-grid {
    display: grid;
    gap: 12px;
    grid-template-columns: repeat(2, minmax(0, 1fr));
}

.course-table-cell-work-description {
    white-space: pre-wrap;
}

.course-table-cell-work-entry-fields {
    align-items: start;
    display: grid;
    gap: 12px;
    grid-template-columns: minmax(0, 1fr) minmax(140px, 200px);
}

@media (max-width: 600px) {
    .course-table-cell-work-info-grid,
    .course-table-cell-work-entry-fields {
        grid-template-columns: minmax(0, 1fr);
    }
}

.course-table-cell-entry-form {
    background: #f8fafc;
    border: 1px solid rgba(37, 99, 235, 0.2);
    border-radius: 10px;
    padding: 12px;
}

.course-table-curriculum-files {
    border-top: 1px solid rgba(var(--v-theme-on-surface), 0.08);
    margin-top: 8px;
    padding-top: 5px;
}

.course-table-curriculum-file {
    align-items: center;
    display: grid;
    gap: 6px;
    grid-template-columns: 18px minmax(0, 1fr) auto;
    min-height: 26px;
}

.course-table-curriculum-file-actions {
    display: flex;
    align-items: center;
    gap: 4px;
}

.course-table-curriculum-file-visibility {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 5px;
    min-height: 28px;
    padding: 3px 9px;
    border: 1px solid rgba(var(--v-theme-on-surface), 0.16);
    border-radius: 999px;
    background: rgba(var(--v-theme-surface), 0.75);
    color: rgba(var(--v-theme-on-surface), 0.65);
    font-size: 0.7rem;
    font-weight: 600;
    white-space: nowrap;
    cursor: pointer;
    transition: background 150ms ease, border-color 150ms ease;
}

.course-table-curriculum-file-visibility--active {
    border-color: rgba(var(--v-theme-success), 0.3);
    background: color-mix(in srgb, rgb(var(--v-theme-success)) 12%, rgb(var(--v-theme-surface)));
    color: var(--curriculum-success-ink);
}

.course-table-curriculum-file-visibility:hover:not(:disabled) {
    border-color: currentColor;
    background: color-mix(in srgb, rgb(var(--v-theme-primary)) 8%, rgb(var(--v-theme-surface)));
}

.course-table-curriculum-file-visibility:focus-visible {
    outline: 2px solid var(--curriculum-primary-ink);
    outline-offset: 2px;
}

.course-table-curriculum-file-visibility:disabled {
    opacity: 0.55;
    cursor: progress;
}

@media (max-width: 480px) {
    .course-table-curriculum-file-actions {
        grid-column: 2 / -1;
    }
}

.course-table-curriculum-file-name {
    color: rgba(var(--v-theme-on-surface), 0.8);
    font-size: 0.78rem;
    overflow-wrap: anywhere;
    white-space: normal;
    text-align: left;
}

button.course-table-curriculum-file-name {
    color: var(--curriculum-primary-ink);
    text-decoration: underline;
    text-underline-offset: 2px;
}

button.course-table-curriculum-file-name:disabled {
    opacity: 0.6;
}

.course-table-attendance-marker {
    align-items: center;
    display: inline-flex;
    justify-content: center;
    height: 24px;
    min-width: 24px;
    width: 24px;
}

.course-table thead th.course-table-date-col--free,
.course-table :deep(.course-games-cell--free),
.course-table-row td.course-table-entry-cell--free,
.course-table-row:nth-child(even) td.course-table-entry-cell--free {
    background: var(--course-table-free-cell-background);
}

.course-table-entry-cell--free-reason {
    overflow: hidden;
    /* Keep the label and hover band below the sticky student cells. */
    isolation: isolate;
    position: relative;
    text-align: center;
    vertical-align: top;
    width: 88px;
}

.course-table-free-reason {
    color: #35653d;
    display: inline-block;
    font-size: 1.24rem;
    font-weight: 750;
    letter-spacing: 0.08em;
    left: 50%;
    line-height: 1.2;
    max-height: calc(100% - 16px);
    overflow: hidden;
    position: absolute;
    text-orientation: mixed;
    top: 8px;
    translate: -50% 0;
    white-space: normal;
    writing-mode: vertical-rl;
    z-index: 2;
}

.course-table-empty-row td {
    color: #475569;
    font-size: 0.86rem;
    padding: 14px 12px;
}

@media (max-width: 700px) {
    .course-table {
        min-width: 680px;
    }

    .course-table-student-col,
    .course-table-student-cell {
        min-width: 120px;
        width: 1%;
    }

    .course-table-title-row .course-table-date-col {
        min-width: 82px;
        width: 82px;
    }

    .course-table-entry-cell--free-reason {
        width: 82px;
    }

    .course-table th,
    .course-table td {
        padding-inline: 6px;
    }
}

.course-table-sign-scale-option {
    height: auto;
    min-height: 28px;
    max-width: min(100%, 16rem);
    padding-block: 3px;
    white-space: normal;
}

.course-table-sign-scale-option :deep(.v-chip__content),
.course-table-sign-scale-option :deep(.v-btn__content) {
    white-space: normal;
    overflow-wrap: anywhere;
    word-break: break-word;
}

</style>
