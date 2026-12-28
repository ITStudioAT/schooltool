<template>
    <ItsGridBox
        variant="overview"
        color="primary"
        title="Stundenplan"
        icon="mdi-calendar-clock"
        class="w-100 teaching-timetable"
        :class="{ 'teaching-timetable--v4': v4Timetable }"
        :hide-header="v4Timetable"
        :role="v4Timetable ? 'region' : undefined"
        :aria-label="v4Timetable ? 'Stundenplan' : undefined"
        :disabled="action != ''">
        <template #header-actions>
            <div class="d-flex flex-wrap align-center ga-2">
            <v-btn size="small" variant="tonal" color="primary" prepend-icon="mdi-calendar-plus" @click="$refs.personalAppointments.open()">Termin hinzufügen</v-btn>
            <v-btn-toggle v-if="tableViewAllowed" v-model="timetable_view_mode" mandatory color="primary" density="compact" class="timetable-view-toggle">
                <v-btn value="list" size="small" title="Listenansicht"><v-icon size="18">mdi-format-list-bulleted</v-icon></v-btn>
                <v-btn value="table" size="small" title="Tabellenansicht"><v-icon size="18">mdi-table</v-icon></v-btn>
            </v-btn-toggle>
            </div>
        </template>
        <PersonalAppointments ref="personalAppointments" :schoolyear="config?.selected_schoolyear" :school-hours="school_hours || []"
            :context-key="`${config?.user?.id}:${config?.selected_school?.id}:${config?.selected_schoolyear?.id}`"
            @loaded="appointmentDefinitions = $event" @load-error="appointmentLoadError = $event" />
        <v-card tile flat color="transparent" class="w-100">
            <v-card-text class="text-body-1 d-flex flex-column ga-2">
                <div :class="v4Timetable ? 'timetable-v4-controls' : 'timetable-legacy-controls'">
                    <v-btn-toggle v-model="rangeSelection" mandatory color="primary" class="timetable-range-toggle" :class="{ 'w-100': !v4Timetable }">
                        <v-btn :value="RANGE_TODAY">Heute</v-btn>
                        <v-btn :value="RANGE_WEEK">Diese Woche</v-btn>
                        <v-btn :value="RANGE_NEXT_WEEK">Nächster Unterricht</v-btn>
                        <template v-if="!v4Timetable">
                            <v-btn :value="RANGE_MONTH">Dieser Monat</v-btn>
                            <v-btn :value="RANGE_CURRENT_SEMESTER">{{ currentSemesterButtonLabel }}</v-btn>
                        </template>
                    </v-btn-toggle>
                    <div class="timetable-date-navigation d-flex align-center ga-2">
                        <v-btn
                            icon="mdi-chevron-left"
                            size="small"
                            variant="tonal"
                            :aria-label="v4Timetable ? 'Vorheriger Zeitraum' : undefined"
                            :disabled="!canNavigatePrevious"
                            @click="navigatePrevious" />
                        <div class="flex-grow-1 text-center text-caption">
                            <span v-if="dateRangeLabel">{{ dateRangeLabel }}</span>
                        </div>
                        <v-btn
                            icon="mdi-chevron-right"
                            size="small"
                            variant="tonal"
                            :aria-label="v4Timetable ? 'Nächster Zeitraum' : undefined"
                            :disabled="!canNavigateNext"
                            @click="navigateNext" />
                    </div>
                    <v-btn
                        v-if="v4Timetable"
                        class="teaching-v4-action"
                        variant="tonal"
                        color="primary"
                        prepend-icon="mdi-calendar-plus"
                        @click="$refs.personalAppointments.open()">Termin hinzufügen</v-btn>
                    <div v-if="linkedSchools.length" class="timetable-linked-school-options" role="group" aria-label="Verknüpfte Schulen">
                        <label v-for="school in linkedSchools" :key="school.id" class="timetable-linked-school-toggle">
                            <input :checked="school.show" type="checkbox" @change="toggleLinkedSchool(school, $event.target.checked)">
                            {{ school.label }} einblenden
                        </label>
                    </div>
                </div>

                <div v-if="appointmentLoadError" class="text-caption text-warning" role="status">{{ appointmentLoadError }}</div>
                <div v-if="linkedSchoolListError" role="status" class="text-body-2 text-medium-emphasis">{{ linkedSchoolListError }}</div>
                <div v-for="school in linkedSchoolsWithMessages" :key="school.id" role="status" class="text-body-2 text-medium-emphasis">
                    {{ school.label }} · {{ school.message }}
                </div>
                <!-- List View -->
                <v-card v-if="activeViewMode === 'list'" variant="outlined" class="mt-2">
                    <v-card-title class="text-subtitle-2 d-flex align-center ga-2">
                        <v-icon size="18">mdi-format-list-bulleted</v-icon>
                        Unterricht
                        <v-chip size="x-small" color="primary" variant="tonal">{{ filteredItems.length }}</v-chip>
                    </v-card-title>
                    <v-divider />
                    <v-card-text class="pa-0">
                        <v-list density="compact">
                            <v-list-item v-for="appointment in personalAppointmentOccurrences" :key="`appointment-${appointment.id}-${appointment.occurrenceDate}-${appointment.occurrenceHour || 'all'}`" class="pa-2">
                                <PersonalAppointmentCard :appointment="appointment" :school="activeSchoolLabel" show-date @edit="$refs.personalAppointments.open($event)" />
                            </v-list-item>
                            <v-list-item v-for="item in filteredItems" :key="item.key" class="cursor-pointer pa-0" @click="openCourse(item)">
                                <div :class="['timetable-lesson-card d-flex flex-column ga-2 w-100 pa-3', ...getStatusClass(item), { 'timetable-item--upcoming': isUpcomingLesson(item) }]" :style="getDateBackgroundStyle(item)">
                                    <div class="timetable-card-header">
                                        <div class="timetable-card-heading d-flex flex-wrap align-center ga-2">
                                            <span v-if="hasFreeStatus(item)" class="timetable-cancelled-label">Entfallen</span>
                                            <v-chip v-if="isToday(item)" size="x-small" color="warning" variant="flat">Heute</v-chip>
                                            <v-chip v-if="!isToday(item)" size="x-small" variant="tonal" color="primary">{{ formatWeekdayDate(item.date) }}</v-chip>
                                        </div>
                                        <div v-if="!hasFreeStatus(item)" class="timetable-status-icons">
                                        <v-icon class="timetable-attendance-status" size="16"
                                            :icon="isAttendanceChecked(item) ? 'mdi-check' : 'mdi-alert-circle-outline'"
                                            :color="isAttendanceChecked(item) ? 'success' : 'warning'" role="img" :aria-hidden="false"
                                            :aria-label="isAttendanceChecked(item) ? 'Anwesenheit geprüft' : 'Anwesenheit noch nicht geprüft'"
                                            :title="isAttendanceChecked(item) ? 'Anwesenheit geprüft' : 'Anwesenheit noch nicht geprüft'" />
                                        <v-icon class="timetable-content-status" size="16" icon="mdi-text-box-outline"
                                            :color="item.contentEntered ? 'success' : 'warning'" role="img" :aria-hidden="false"
                                            :aria-label="item.contentEntered ? 'Unterrichtsstoff eingetragen' : 'Unterrichtsstoff noch nicht eingetragen'"
                                            :title="item.contentEntered ? 'Unterrichtsstoff eingetragen' : 'Unterrichtsstoff noch nicht eingetragen'" />
                                        <v-icon v-if="config?.user?.teaching_curricula_enabled !== false && item.curriculumAssigned" class="timetable-curriculum-status" size="16"
                                            icon="mdi-book-education-outline" color="deep-purple" role="img" :aria-hidden="false"
                                            aria-label="Curriculum-Eintrag zugeordnet" title="Curriculum-Eintrag zugeordnet" />
                                        <v-icon v-if="item.workScheduled" class="timetable-work-status" size="16"
                                            icon="mdi-brain" :color="scheduledWorkIconColor(item.date)" role="img" :aria-hidden="false"
                                            aria-label="Arbeit vorgesehen" title="Arbeit vorgesehen" />
                                        </div>
                                    </div>
                                    <div class="d-flex flex-wrap align-center ga-2 w-100">
                                        <v-chip v-for="hour in item.hours" :key="hour" size="x-small" variant="outlined"
                                            :color="hasFreeStatus(item, hour) ? 'success' : 'primary'"
                                            :class="{ 'timetable-item--free': hasFreeStatus(item, hour) }">{{ hour }}. Std</v-chip>
                                        <v-chip size="x-small" variant="outlined" color="primary">{{ item.timeRangeLabel }}</v-chip>
                                        <v-chip size="x-small" variant="outlined">{{ item.classLabel }}</v-chip>
                                        <v-chip size="x-small" variant="tonal" color="primary" class="chip-truncate">{{ item.courseTitle }}</v-chip>
                                        <v-chip
                                            v-if="hasFreeStatus(item) && item.freeReason"
                                            size="x-small"
                                            variant="outlined"
                                            color="success"
                                        >
                                            {{ item.freeReason }}
                                        </v-chip>
                                    </div>
                                    <div v-if="item.content" class="text-caption timetable-content" v-html="contentHtml(item.content)"></div>
                                    <div v-if="!hasFreeStatus(item) && item.attendanceCounts" class="timetable-attendance-counts"
                                        :aria-label="`${item.attendanceCounts.present} anwesend / ${item.attendanceCounts.absent} abwesend`">
                                        <span class="text-success">{{ item.attendanceCounts.present }}</span>
                                        <span>/</span>
                                        <span class="text-error">{{ item.attendanceCounts.absent }}</span>
                                    </div>
                                </div>
                            </v-list-item>
                            <v-list-item v-if="!filteredItems.length && !personalAppointmentOccurrences.length">
                                <v-list-item-title class="text-caption text-medium-emphasis">Keine Termine im gewaehlten Zeitraum.</v-list-item-title>
                            </v-list-item>
                        </v-list>
                    </v-card-text>
                </v-card>

                <!-- Table View -->
                <v-card v-else variant="outlined" class="mt-2 timetable-table-card">
                    <v-card-title v-if="!v4Timetable" class="text-subtitle-2 d-flex align-center ga-2">
                        <v-icon size="18">mdi-table</v-icon>
                        Stundenplan
                        <v-chip size="x-small" color="primary" variant="tonal">{{ filteredItems.length }}</v-chip>
                    </v-card-title>
                    <v-divider v-if="!v4Timetable" />
                    <v-card-text :class="v4Timetable ? 'pa-0' : 'pa-1'">
                        <div class="timetable-table-wrapper">
                            <div class="timetable-grid-width" :style="{ minWidth: `${combinedTimetable?.minWidth ?? 44 + tableWeekDays.length * 130}px` }">
                            <table v-scale-appointments class="timetable-grid-table" :aria-label="v4Timetable ? 'Stundenplan' : undefined">
                                <colgroup>
                                    <col :style="combinedColumnWidth(0) || { width: '44px' }">
                                    <col v-for="(day, index) in tableWeekDays" :key="normalizeDateToString(day)" :style="combinedColumnWidth(index + 1)">
                                </colgroup>
                                <thead>
                                    <tr>
                                        <th class="timetable-hour-header-cell"></th>
                                        <th
                                            v-for="day in tableWeekDays"
                                            :key="normalizeDateToString(day)"
                                            :class="['timetable-day-header-cell', { 'day-today': isDayToday(day), 'day-highlighted': isHighlightedTeachingDay(day), 'day-free': isFreeCalendarDay(day), 'day-holiday': isRecordedHoliday(day) }]"
                                            :title="isSchoolHoliday(day) ? `Ferien/Feiertag: ${formatDayDate(day)}` : isFreeCalendarDay(day) ? `Freier Tag: ${formatDayDate(day)}` : undefined"
                                            :aria-label="isHighlightedTeachingDay(day) ? `${isDayToday(day) ? 'Heutiger Unterrichtstag' : 'Nächster Unterrichtstag'}: ${formatDayDate(day)}` : undefined">
                                            <div>{{ formatDayOfWeek(day) }}</div>
                                            <div class="timetable-day-date">{{ formatDayDate(day) }}</div>
                                            <div v-if="holidayReason(day)" class="timetable-day-reason text-caption font-weight-regular text-wrap text-break">{{ holidayReason(day) }}</div>
                                        </th>
                                    </tr>
                                </thead>
                                <tbody v-if="combinedTimetable">
                                    <tr>
                                        <td :colspan="tableWeekDays.length + 1">
                                            <TimetableTimeGrid :grid="combinedTimetable">
                                                <template #entry="{ entry }">
                                                    <PersonalAppointmentCard v-if="entry.appointment" :appointment="entry.appointment"
                                                        :school="entry.appointment.linkedSchool || activeSchoolLabel" :read-only="Boolean(entry.appointment.linkedSchool)"
                                                        :class="{ 'timetable-linked-school': entry.appointment.linkedSchool }"
                                                        @edit="$refs.personalAppointments.open($event)" />
                                                    <button v-else-if="entry.linkedSchool" type="button" class="timetable-grid-item timetable-linked-lesson timetable-linked-school"
                                                        :class="{ 'timetable-item--free': entry.cancelled, 'timetable-item--exam': entry.exam }"
                                                        :aria-label="`${entry.title} öffnen · ${entry.schoolTitle}`"
                                                        :title="`Zu ${entry.schoolTitle} wechseln und Kurs öffnen`"
                                                        :disabled="switchingLinkedCourse || action !== '' || !entry.userId"
                                                        @click="openLinkedCourse(entry)">
                                                        <span class="timetable-card-labels">
                                                            <span class="timetable-school-label" :title="entry.schoolTitle">{{ entry.school }}</span>
                                                            <span v-if="entry.cancelled" class="timetable-cancelled-label">Entfallen</span>
                                                        </span>
                                                        <span class="timetable-card-header">
                                                            <span class="timetable-card-heading">
                                                                <span class="timetable-grid-course">{{ entry.title }}</span>
                                                            </span>
                                                        </span>
                                                        <span class="timetable-grid-class">{{ entry.time ? `${entry.time.from}–${entry.time.until}` : `${entry.hours[0]}. Std.` }}</span>
                                                        <span v-if="entry.exam && !entry.cancelled">Prüfung</span>
                                                    </button>
                                                    <TimetableLessonCard v-else :item="entry.item" :cancelled="hasFreeStatus(entry.item, entry.hours[0])"
                                                        :curriculum-enabled="config?.user?.teaching_curricula_enabled !== false"
                                                        :time-label="entry.time ? `${entry.time.from}–${entry.time.until}` : `${entry.hours[0]}. Std.`"
                                                        :lesson-content="range === RANGE_TODAY && entry.item.content ? contentHtml(entry.item.content) : undefined"
                                                        :school="activeSchoolLabel"
                                                        :work-icon-color="entry.item.workScheduled ? scheduledWorkIconColor(entry.item.date) : undefined"
                                                        :class="[...getStatusClass(entry.item, entry.hours[0]), { 'timetable-item--upcoming': entry.hours.some((hour) => isUpcomingLesson(entry.item, hour)) }]"
                                                        @open="openCourse" />
                                                </template>
                                            </TimetableTimeGrid>
                                        </td>
                                    </tr>
                                </tbody>
                                <tbody v-else>
                                    <tr v-if="outsideAppointmentPlacements.length">
                                        <td class="timetable-hour-cell"><span class="text-caption">Vor Unterricht</span></td>
                                        <td v-for="day in tableWeekDays" :key="normalizeDateToString(day)" class="timetable-grid-cell timetable-gap-cell" :class="{ 'day-free': isFreeTeachingDay(day), 'day-holiday': isRecordedHoliday(day) }">
                                            <div class="personal-appointment-cell">
                                                <PersonalAppointmentCard v-for="placement in outsideAppointmentsOnDay(day)" :key="`${placement.appointment.id}-${placement.segments[0].starts_at}`"
                                                    class="timetable-duration-card" :data-duration="personalAppointmentDuration(placement.segments)" :data-gap-minutes="placement.gapMinutes"
                                                    :school="activeSchoolLabel"
                                                    :appointment="{ ...placement.appointment, time_segments: placement.segments }" @edit="$refs.personalAppointments.open(placement.appointment)" />
                                            </div>
                                        </td>
                                    </tr>
                                    <template v-for="hour in tableHours" :key="hour">
                                    <tr :data-hour="hour" :data-duration="personalAppointmentDuration([{ starts_at: schoolHoursByHour[hour]?.from, ends_at: schoolHoursByHour[hour]?.until }])">
                                        <td class="timetable-hour-cell">
                                            <div class="timetable-hour-num">{{ hour }}.</div>
                                            <div v-if="schoolHoursByHour[hour]" class="timetable-hour-time">
                                                {{ formatTimeValue(schoolHoursByHour[hour]?.from) }}<br>{{ formatTimeValue(schoolHoursByHour[hour]?.until) }}
                                            </div>
                                        </td>
                                        <template v-for="day in tableWeekDays" :key="normalizeDateToString(day)">
                                        <td v-if="!isTableCellContinuation(day, hour)" :rowspan="tableRowSpan(day, hour)"
                                            :data-date="normalizeDateToString(day)" :data-hour="hour"
                                            class="timetable-grid-cell" :class="{ 'day-free': isFreeTeachingDay(day), 'day-holiday': isRecordedHoliday(day) }">
                                            <div class="timetable-cell-content">
                                            <div v-if="getTableCellItems(day, hour).length" class="timetable-cell-courses">
                                            <TimetableLessonCard
                                                v-for="item in getTableCellItems(day, hour)"
                                                :key="item.key"
                                                :item="item"
                                                :cancelled="hasFreeStatus(item, hour)"
                                                :curriculum-enabled="config?.user?.teaching_curricula_enabled !== false"
                                                :time-label="tableLessonTimeLabel(day, hour)"
                                                :work-icon-color="item.workScheduled ? scheduledWorkIconColor(item.date) : undefined"
                                                :lesson-content="range === RANGE_TODAY && item.content ? contentHtml(item.content) : undefined"
                                                :class="[...getStatusClass(item, hour), { 'timetable-grid-item--block': tableCellSpan(day, hour) > 1, 'timetable-item--upcoming': tableBlockHours(day, hour).some((blockHour) => isUpcomingLesson(item, blockHour)) }]"
                                                :style="tableCellSpan(day, hour) > 1 ? { '--timetable-lesson-span': tableCellSpan(day, hour) } : undefined"
                                                @open="openCourse" />
                                            </div>
                                            <div v-for="column in tablePersonalAppointmentColumns(day, hour)" :key="column.appointment.id"
                                                class="timetable-cell-appointments" :style="{ gridTemplateRows: tableBlockSlots(day, hour).map((slot) => slot.gap ? 'minmax(28px, auto)' : 'minmax(min-content, 1fr)').join(' ') }">
                                                <PersonalAppointmentCard v-for="block in column.blocks" :key="block.start"
                                                    :school="activeSchoolLabel"
                                                    :class="{ 'timetable-duration-card': tableBlockSlots(day, hour)[block.start - 1]?.gap }"
                                                    :data-duration="tableBlockSlots(day, hour)[block.start - 1]?.gap ? personalAppointmentDuration(block.time_segments) : undefined"
                                                    :data-gap-minutes="block.gapMinutes"
                                                    :appointment="{ ...(block.appointment || column.appointment), time_segments: block.time_segments }"
                                                    :style="{ gridRow: `${block.start} / span ${block.span}` }"
                                                    @edit="$refs.personalAppointments.open({ ...(block.appointment || column.appointment), occurrenceHour: block.time_segments.length === 1 ? block.time_segments[0].hour : null })" />
                                            </div>
                                            </div>
                                        </td>
                                        </template>
                                    </tr>
                                    <tr v-if="hasAppointmentGapAfter(hour)" class="timetable-gap-row" :data-gap-after="hour">
                                        <td class="timetable-hour-cell"><span class="text-caption">{{ school_hours.some((entry) => Number(entry.hour) > Number(hour)) ? 'Pause' : '' }}</span></td>
                                        <template v-for="day in tableWeekDays" :key="normalizeDateToString(day)">
                                            <td v-if="!tableCellsConnect(day, hour, Number(hour) + 1)" class="timetable-grid-cell timetable-gap-cell" :class="{ 'day-free': isFreeTeachingDay(day), 'day-holiday': isRecordedHoliday(day) }" :data-date="normalizeDateToString(day)">
                                                <div class="personal-appointment-cell">
                                                    <PersonalAppointmentCard v-for="placement in gapAppointmentsOnDay(day, hour)" :key="`${placement.appointment.id}-${placement.segments[0].starts_at}`"
                                                        class="timetable-duration-card" :data-duration="personalAppointmentDuration(placement.segments)" :data-gap-minutes="placement.gapMinutes"
                                                        :school="activeSchoolLabel"
                                                        :appointment="{ ...placement.appointment, time_segments: placement.segments }" @edit="$refs.personalAppointments.open(placement.appointment)" />
                                                </div>
                                            </td>
                                        </template>
                                    </tr>
                                    </template>
                                    <tr v-if="!tableHours.length">
                                        <td :colspan="tableWeekDays.length + 1" class="text-caption text-medium-emphasis pa-3">Keine Termine im gewählten Zeitraum.</td>
                                    </tr>
                                </tbody>
                            </table>
                            </div>
                        </div>
                    </v-card-text>
                </v-card>
            </v-card-text>
        </v-card>
    </ItsGridBox>
</template>

<script>
import axios from 'axios'
import { applicationDate, parseLocalDate, scheduledWorkIconColor } from '@/helpers/date'
import { teachingWorksVisible } from '@/helpers/workOverview'
import { cancelledCourseDateHours, activeCourseDateHours, courseDateHours, isCourseDateHourCancelled } from '@/helpers/courseDateHours'
import { index as personalTimetableIndex } from '@/actions/App/Http/Controllers/Admin/Teaching/PersonalTimetableController'
import { index as hopperAccountsIndex } from '@/actions/App/Http/Controllers/Admin/UserHopperAccountController'
import { mapState, mapWritableState } from 'pinia'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useSchoolStore } from '@/stores/admin/SchoolStore'
import { useCourseStore } from '@/stores/admin/teaching/CourseStore'
import { useCourseWorkStore } from '@/stores/admin/teaching/CourseWorkStore'
import { useCourseDateStore } from '@/stores/admin/teaching/CourseDateStore'
import { useSchoolHourStore } from '@/stores/admin/teaching/SchoolHourStore'
import { useHolidayStore } from '@/stores/admin/teaching/HolidayStore'
import ItsGridBox from '@/pages/components/ItsGridBox.vue'
import PersonalAppointments from './PersonalAppointments.vue'
import PersonalAppointmentCard from './PersonalAppointmentCard.vue'
import TimetableLessonCard from './TimetableLessonCard.vue'
import TimetableTimeGrid from './TimetableTimeGrid.vue'
import { cancelledAppointmentDates, nextPersonalAppointmentDate, personalAppointmentDuration, personalAppointmentHeight, personalAppointmentGridPlacement, personalAppointmentOccurrences, personalAppointmentSegments, personalAppointmentTimeline } from '@/helpers/teachingPersonalAppointments'
import { timetableInterval, timetableLessonBlocks, timetableTimeGrid } from '@/helpers/timetableTimeGrid'

const EVENING_SCHOOL_NAME = 'Abendgymnasium Salzburg'
const RANGE_TODAY = 'today'
const RANGE_WEEK = 'week'
const RANGE_NEXT_WEEK = 'next_week'
const RANGE_MONTH = 'month'
const RANGE_CURRENT_SEMESTER = 'current_semester'

const timetableDurationObservers = new WeakMap()

const scaleAppointments = {
    mounted(table) {
        if (typeof ResizeObserver === 'undefined') return
        const update = () => {
            const measurements = [...table.querySelectorAll('tr[data-hour][data-duration]')].map((row) => ({
                minutes: Number(row.dataset.duration), height: row.getBoundingClientRect().height - 2,
            }))
            for (const card of table.querySelectorAll('.timetable-duration-card')) {
                const height = personalAppointmentHeight(Number(card.dataset.duration), measurements)
                const value = height === null ? '' : `${height}px`
                if (card.style.minHeight !== value) card.style.minHeight = value
                const gap = personalAppointmentHeight(Number(card.dataset.gapMinutes), measurements)
                const margin = `${gap || 0}px`
                if (card.style.marginTop !== margin) card.style.marginTop = margin
            }
        }
        const observer = new ResizeObserver(update)
        observer.observe(table)
        timetableDurationObservers.set(table, { observer, update })
        update()
    },
    updated(table) {
        timetableDurationObservers.get(table)?.update()
    },
    unmounted(table) {
        timetableDurationObservers.get(table)?.observer.disconnect()
        timetableDurationObservers.delete(table)
    },
}

export default {
    directives: { scaleAppointments },
    components: { ItsGridBox, PersonalAppointments, PersonalAppointmentCard, TimetableLessonCard, TimetableTimeGrid },
    props: { v4Timetable: Boolean },

    beforeMount() {
        const courseStore = useCourseStore()
        if (this.config?.user?.id && this.config?.selected_school?.id && this.config?.selected_schoolyear?.id) {
            useHolidayStore().indexMine()
        }
        const savedState = courseStore.getTimetableReturn(this.$route?.path, this.v4Timetable)
            || courseStore.getTimetableView(this.$route?.path, this.$route?.query, this.v4Timetable)
        const returnState = savedState && (!this.v4Timetable || this.isAllowedRange(savedState.range)) ? savedState : null
        this.pendingTimetableRestore = returnState
        if (returnState) {
            this.range = returnState.range
            this.offset = returnState.offset
            if (!this.v4Timetable) this.timetable_view_mode = returnState.viewMode
        } else {
            this.range = this.defaultRange()
        }
        this.schoolHourStore = useSchoolHourStore()
        if (!Array.isArray(this.school_hours) || this.school_hours.length === 0) {
            this.schoolHoursRequest = this.schoolHourStore.index()
        }
    },

    async mounted() {
        this.nowTimer = setInterval(() => {
            this.nowTs = Date.now()
        }, 1000)
        const courseStore = useCourseStore()
        const returnState = this.pendingTimetableRestore
        const initialRange = this.range
        courseStore.timetable_return_state = null
        window.addEventListener('scroll', this.persistTimetableView, { capture: true, passive: true })
        window.addEventListener('pagehide', this.persistTimetableView)
        const loadResults = await Promise.all([courseStore.courses_request_promise, this.schoolHoursRequest])
        await this.$nextTick()
        if (this.timetableDisposed || this.selected_course || loadResults.includes(false)) return
        const canRestore = returnState && courseStore.isTimetableStateCurrent(returnState, this.$route?.path)
        if ((!returnState && this.range === initialRange && this.offset === 0) || (returnState && !canRestore)) {
            this.range = this.defaultRange()
            this.offset = 0
        }
        if (canRestore) {
            const table = this.$el.querySelector('.timetable-table-wrapper')
            if (table) {
                table.scrollLeft = returnState.tableLeft
                table.scrollTop = returnState.tableTop
            }
            window.scrollTo({ left: returnState.left, top: returnState.top, behavior: 'instant' })
        }
        this.pendingTimetableRestore = null
        this.timetableReady = true
        this.persistTimetableView()
    },

    beforeUnmount() {
        clearInterval(this.nowTimer)
        this.clearLinkedSchools()
        this.timetableDisposed = true
        window.removeEventListener('scroll', this.persistTimetableView, true)
        window.removeEventListener('pagehide', this.persistTimetableView)
    },

    data() {
        return {
            RANGE_TODAY,
            RANGE_WEEK,
            RANGE_NEXT_WEEK,
            RANGE_MONTH,
            RANGE_CURRENT_SEMESTER,
            range: RANGE_NEXT_WEEK,
            offset: 0,
            schoolHourStore: null,
            schoolHoursRequest: null,
            pendingTimetableRestore: null,
            timetableReady: false,
            timetableDisposed: false,
            nowTs: Date.now(),
            nowTimer: null,
            appointmentDefinitions: [],
            appointmentLoadError: '',
            linkedSchoolsRequest: null,
            linkedSchoolListError: '',
            linkedSchools: [],
            switchingLinkedCourse: false,
        }
    },

    computed: {
        activeSchoolLabel() {
            const school = this.config?.selected_school
            if (school?.short_name === 'BFB' || school?.long_name === EVENING_SCHOOL_NAME) return 'Abendgymnasium'
            return school?.short_name || school?.long_name
        },
        linkedSchoolPreferenceScope() {
            const schoolId = this.config?.selected_school?.id
            const userId = this.config?.user?.id
            return userId && schoolId ? `${userId}:${schoolId}` : ''
        },
        linkedSchoolContext() {
            if (!this.v4Timetable || !this.linkedSchoolPreferenceScope) return ''
            return `${this.linkedSchoolPreferenceScope}:${this.config?.selected_schoolyear?.id ?? ''}`
        },
        linkedSchoolsWithMessages() {
            return this.linkedSchools.filter((school) => school.show && school.message)
        },
        linkedSchoolSchedules() {
            return this.linkedSchools.flatMap((school) => school.show ? school.schedules : [])
        },
        linkedLessonsByDay() {
            const days = new Map()

            for (const schedule of this.linkedSchoolSchedules) {
                const periods = new Map(schedule.hours.map((period) => [Number(period.hour), period]))
                const holidayDates = new Set(schedule.holiday_dates || [])
                for (const course of schedule.courses) {
                    const groups = new Map()
                    for (const date of course.course_dates) {
                        const status = (date.status || []).filter((value) => typeof value === 'string' && !value.startsWith('cancelled_hour:')).sort()
                        const cancelledHours = new Set(cancelledCourseDateHours(date))
                        for (const hour of courseDateHours(date)) {
                            const cancelled = holidayDates.has(date.date) || cancelledHours.has(hour)
                            const key = JSON.stringify([date.date, status, cancelled])
                            if (!groups.has(key)) {
                                groups.set(key, { date: date.date, status, cancelled, hours: [] })
                            }
                            groups.get(key).hours.push(hour)
                        }
                    }
                    for (const [groupKey, group] of groups) {
                        const lessons = days.get(group.date) ?? []
                        const blocks = timetableLessonBlocks(group.hours, (hour) => periods.get(hour), () => groupKey)
                        for (const block of blocks) {
                            lessons.push({
                                key: `linked-${schedule.school_id}-${course.id}-${groupKey}-${block.hours[0]}`,
                                title: course.title,
                                courseId: Number(course.id),
                                schoolId: Number(schedule.school_id),
                                userId: Number(schedule.user_id),
                                school: schedule.schoolLabel,
                                schoolTitle: schedule.schoolTitle,
                                linkedSchool: true,
                                time: block.time,
                                hours: block.hours,
                                cancelled: group.cancelled,
                                exam: this.hasExamStatus(group),
                            })
                        }
                        days.set(group.date, lessons)
                    }
                }
            }
            return days
        },
        combinedTimetable() {
            if (!this.v4Timetable || (!this.linkedAppointmentOccurrences.length
                && !this.tableWeekDays.some((day) => this.linkedLessonsByDay.has(this.normalizeDateToString(day))))) return null

            const days = this.tableWeekDays.map((day) => {
                const date = this.normalizeDateToString(day)
                return {
                    date,
                    label: `${this.formatDayOfWeek(day)} ${this.formatDayDate(day)}`,
                    free: this.isFreeCalendarDay(day),
                    holiday: this.isRecordedHoliday(day),
                    entries: [...(this.linkedLessonsByDay.get(date) || [])],
                }
            })
            const entriesByDay = new Map(days.map((day) => [day.date, day.entries]))
            for (const item of this.filteredItems) {
                const entries = entriesByDay.get(item.date)
                if (!entries) continue
                const blocks = timetableLessonBlocks(item.hours, (hour) => this.schoolHoursByHour[hour], (hour) => this.getStatusClass(item, hour).join(' '))
                for (const block of blocks) {
                    entries.push({ key: `${item.key}-${block.hours[0]}`, item, hours: block.hours, time: block.time })
                }
            }
            for (const appointment of [...this.personalAppointmentOccurrences, ...this.linkedAppointmentOccurrences]) {
                const entries = entriesByDay.get(appointment.occurrenceDate)
                if (entries) entries.push(...this.timetableAppointmentEntries(appointment))
            }
            const primaryPeriods = this.tableHours.flatMap((hour) => {
                const period = this.schoolHoursByHour[hour]
                const time = timetableInterval(period?.from, period?.until)
                return time ? [{ hour, time }] : []
            })
            return timetableTimeGrid(days, primaryPeriods)
        },
        linkedLessonDates() {
            return [...this.linkedLessonsByDay.keys()].sort().map((date) => ({
                date,
                dateObj: parseLocalDate(date),
                hasTeaching: this.linkedLessonsByDay.get(date).some((lesson) => !lesson.cancelled),
            }))
        },
        personalAppointmentOccurrences() {
            const [from, until] = this.currentRangeBounds()
            if (!from || !until) return []
            return personalAppointmentOccurrences(this.appointmentDefinitions, this.normalizeDateToString(from), this.normalizeDateToString(until))
                .map((appointment) => ({ ...appointment, cancelled: this.cancelledActiveAppointmentDates.has(appointment.occurrenceDate) }))
        },
        cancelledActiveAppointmentDates() {
            return cancelledAppointmentDates(this.recordedHolidayDates, this.timetableItems
                .filter((item) => item.hours.length)
                .map((item) => ({ date: item.date, cancelled: this.hasFreeStatus(item) })))
        },
        linkedAppointmentDefinitions() {
            return this.linkedSchoolSchedules.flatMap((schedule) => {
                const lessons = schedule.courses.flatMap((course) => course.course_dates)
                    .filter((date) => courseDateHours(date).length)
                    .map((date) => ({ date: date.date, cancelled: !activeCourseDateHours(date).length }))
                const cancelledDates = cancelledAppointmentDates(schedule.holiday_dates || [], lessons)
                return (schedule.appointments || []).map((appointment) => ({ ...appointment, linkedSchool: schedule.schoolLabel, cancelledDates }))
            })
        },
        linkedAppointmentOccurrences() {
            const [from, until] = this.currentRangeBounds()
            if (!from || !until) return []
            return personalAppointmentOccurrences(this.linkedAppointmentDefinitions, this.normalizeDateToString(from), this.normalizeDateToString(until))
                .map((appointment) => ({ ...appointment, cancelled: appointment.cancelledDates.has(appointment.occurrenceDate) }))
        },
        appointmentBoundaryItems() {
            return [...this.appointmentDefinitions, ...this.linkedAppointmentDefinitions].flatMap((appointment) => [
                { dateObj: parseLocalDate(appointment.date) },
                { dateObj: parseLocalDate(appointment.repeat_until || appointment.date) },
            ])
        },
        rangeSelection: {
            get() {
                return this.range === RANGE_NEXT_WEEK && this.offset !== 0 ? null : this.range
            },
            set(value) {
                if (!value || (this.v4Timetable && !this.isAllowedRange(value))) return
                this.range = value
                this.resetOffset()
            },
        },
        ...mapWritableState(useAdminStore, ['action', 'action_2', 'config']),
        ...mapWritableState(useCourseStore, [
            'courses',
            'selected_course',
            'selected_course_id',
            'selected_course_student',
            'show_students',
            'show_infos',
            'show_works',
            'show_print',
            'show_lists',
            'show_dates',
            'show_table',
            'show_curriculum',
            'show_attendance',
            'show_performances',
            'show_performances_plus',
            'timetable_view_mode',
        ]),
        ...mapWritableState(useCourseDateStore, ['selected_courseDate']),
        ...mapState(useCourseWorkStore, { loadedWorkCourseId: 'loadedCourseId', loadedCourseWorks: 'courseWorks' }),
        ...mapState(useHolidayStore, ['my_holidays']),
        ...mapWritableState(useSchoolHourStore, ['school_hours']),
        schoolHoursByHour() {
            const entries = Array.isArray(this.school_hours) ? this.school_hours : []

            return entries.reduce((carry, item) => {
                const hour = Number(item?.hour)
                if (!Number.isFinite(hour)) {
                    return carry
                }

                carry[hour] = item
                return carry
            }, {})
        },
        myCourses() {
            const userId = this.config?.user?.id
            const list = Array.isArray(this.courses) ? this.courses : []
            if (!userId) return []
            return list.filter((course) => course?.user_id === userId)
        },
        timetableItems() {
            return (this.myCourses || [])
                .flatMap((course) => {
                    const classLabel = Array.isArray(course?.classes) ? course.classes.join(', ') : ''
                    const courseTitle = (course?.title || '').toString().trim()
                    const dates = Array.isArray(course?.course_dates) ? course.course_dates : []
                    const scheduledWorkDates = this.scheduledWorkDatesForCourse(course)

                    return dates.map((courseDate) => {
                        const date = (courseDate?.date || '').toString().slice(0, 10)
                        const dateObj = parseLocalDate(date)
                        const hoursRaw = Array.isArray(courseDate?.hours) ? courseDate.hours : []
                        const hours = [...hoursRaw]
                            .map((h) => Number(h))
                            .filter((h) => Number.isFinite(h))
                            .sort((a, b) => a - b)
                        const hoursLabel = hours.length ? hours.map((h) => `${h}. Std`).join(', ') : '-'
                        const timeRangeLabel = this.formatHoursTimeRange(hours)

                        const status = Array.isArray(courseDate?.status) ? courseDate.status : []

                        return {
                            key: `${course?.id || 'x'}-${courseDate?.id || date}-${hoursLabel}`,
                            courseId: course?.id || null,
                            courseDateId: courseDate?.id || null,
                            date,
                            dateObj,
                            hours,
                            cancelled_hours: cancelledCourseDateHours(courseDate),
                            hoursLabel,
                            timeRangeLabel,
                            classLabel: classLabel || '-',
                            courseTitle: courseTitle || '-',
                            content: (courseDate?.content || '').toString().trim(),
                            contentEntered: this.hasLessonContent(courseDate?.content),
                            curriculumAssigned: course.curricula_enabled !== false && (typeof courseDate?.has_curriculum_assignment === 'boolean'
                                ? courseDate.has_curriculum_assignment
                                : Array.isArray(courseDate?.adopted_materials) && courseDate.adopted_materials.length > 0),
                            workScheduled: scheduledWorkDates.includes(date),
                            freeReason: (courseDate?.free_reason || '').toString().trim(),
                            status,
                            attendanceChecked: this.attendanceIsComplete(course, courseDate),
                            attendanceCounts: this.attendanceCounts(course, courseDate),
                        }
                    })
                })
                .filter((item) => !isNaN(item.dateObj.getTime()))
                .sort((a, b) => {
                    const dateCmp = a.date.localeCompare(b.date)
                    if (dateCmp !== 0) return dateCmp
                    const hourA = a.hours[0] ?? 999
                    const hourB = b.hours[0] ?? 999
                    if (hourA !== hourB) return hourA - hourB
                    return a.courseTitle.localeCompare(b.courseTitle, 'de', { sensitivity: 'base' })
                })
        },
        viennaNow() {
            const now = new Date(this.nowTs)
            return {
                date: applicationDate(now),
                time: now.toLocaleTimeString('en-GB', { timeZone: 'Europe/Vienna', hourCycle: 'h23' }),
            }
        },
        highlightedTeachingDate() {
            const today = parseLocalDate(this.viennaNow.date)
            const active = this.timetableItems.find((item) => !this.hasFreeStatus(item) && item.dateObj >= today)?.date
            const linked = this.linkedLessonDates?.find((item) => item.hasTeaching && item.dateObj >= today)?.date
            return linked && (!active || linked < active) ? linked : active || null
        },
        schoolHolidayDates() {
            return new Set((this.my_holidays || []).filter((holiday) => holiday.scope === 'school')
                .map((holiday) => String(holiday.date || '').slice(0, 10)))
        },
        recordedHolidayDates() {
            return new Set((this.my_holidays || []).filter((holiday) => ['school', 'teacher'].includes(holiday.scope))
                .map((holiday) => String(holiday.date || '').slice(0, 10)))
        },
        holidayReasonsByDate() {
            const reasons = {}
            for (const scope of ['school', 'teacher']) {
                for (const holiday of this.my_holidays || []) {
                    const reason = String(holiday.reason || '').trim()
                    if (holiday.scope === scope && reason) {
                        reasons[String(holiday.date || '').slice(0, 10)] = reason
                    }
                }
            }
            return reasons
        },
        occupiedTeachingDates() {
            return new Set([
                ...this.timetableItems.filter((item) => !this.hasFreeStatus(item)).map((item) => item.date),
                ...this.personalAppointmentOccurrences.filter((appointment) => !appointment.cancelled && appointment.kind !== 'special_assignment')
                    .map((appointment) => appointment.occurrenceDate),
            ])
        },
        filteredItems() {
            const [from, until] = this.currentRangeBounds()
            if (!from || !until) return this.timetableItems
            return this.timetableItems.filter((item) => item.dateObj >= from && item.dateObj <= until)
        },
        dateBackgroundByDate() {
            const accentColor = '#e3f2fd'
            const mapping = {}
            let dateIndex = 0

            for (const item of this.filteredItems) {
                const date = (item?.date || '').toString().slice(0, 10)
                if (!date || mapping[date]) continue
                if (dateIndex % 2 === 0) {
                    mapping[date] = '#ffffff'
                } else {
                    mapping[date] = accentColor
                }
                dateIndex++
            }

            return mapping
        },
        semesterMeta() {
            const schoolyear = this.config?.selected_schoolyear || {}
            const normalizeConfiguredDate = (value) => {
                if (!value) return null
                const parsed = this.normalizeDay(parseLocalDate(value))
                if (isNaN(parsed.getTime())) return null
                return parsed
            }

            const today = parseLocalDate(applicationDate())
            const schoolFrom = normalizeConfiguredDate(schoolyear?.from)
            const schoolUntil = normalizeConfiguredDate(schoolyear?.until)
            const sem2Start = normalizeConfiguredDate(
                schoolyear?.sem_2_start || this.config?.user?.teaching_count_for_semester_2_date
            )
            const baseSemester = sem2Start && today >= sem2Start ? 2 : 1

            return { today, schoolFrom, schoolUntil, sem2Start, baseSemester }
        },
        selectedSemesterNumber() {
            const base = this.semesterMeta.baseSemester
            const sem2Exists = !!this.semesterMeta.sem2Start
            if (!sem2Exists) return 1

            const delta = this.range === RANGE_CURRENT_SEMESTER ? this.offset : 0
            const target = base + delta
            return Math.min(2, Math.max(1, target))
        },
        currentSemesterButtonLabel() {
            return `${this.selectedSemesterNumber}. Semester`
        },
        dateRangeLabel() {
            const [from, until] = this.currentRangeBounds()
            if (!from || !until) return ''
            const formatDate = (d) => d.toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric' })
            if (from.getTime() === until.getTime()) {
                return formatDate(from)
            }
            return `${formatDate(from)} - ${formatDate(until)}`
        },
        canNavigatePrevious() {
            if (this.range === RANGE_CURRENT_SEMESTER) {
                if (!this.semesterMeta.sem2Start) return false
                return this.selectedSemesterNumber > 1
            }
            const items = [...this.timetableItems, ...(this.appointmentBoundaryItems || []), ...(this.linkedLessonDates || [])].sort((left, right) => left.dateObj - right.dateObj)
            if (!items.length) return false
            const [from] = this.currentRangeBounds()
            if (!from) return false
            const earliestDate = items[0]?.dateObj
            if (!earliestDate) return false
            return earliestDate < from
        },
        canNavigateNext() {
            if (this.range === RANGE_CURRENT_SEMESTER) {
                if (!this.semesterMeta.sem2Start) return false
                return this.selectedSemesterNumber < 2
            }
            const items = [...this.timetableItems, ...(this.appointmentBoundaryItems || []), ...(this.linkedLessonDates || [])].sort((left, right) => left.dateObj - right.dateObj)
            if (!items.length) return false
            const [, until] = this.currentRangeBounds()
            if (!until) return false
            const latestDate = items[items.length - 1]?.dateObj
            if (!latestDate) return false
            return latestDate > until
        },
        tableViewAllowed() {
            return this.range === RANGE_TODAY || this.range === RANGE_WEEK || this.range === RANGE_NEXT_WEEK
        },
        activeViewMode() {
            if (this.v4Timetable) return 'table'
            return this.tableViewAllowed ? this.timetable_view_mode : 'list'
        },
        tableWeekDays() {
            const [from, until] = this.currentRangeBounds()
            if (!from || !until) return []
            const days = []
            const cur = new Date(from)
            while (cur <= until) {
                const dayOfWeek = cur.getDay()
                const date = this.normalizeDateToString(cur)
                if ((dayOfWeek >= 1 && dayOfWeek <= 5) || this.linkedLessonsByDay?.has(date)
                    || this.linkedAppointmentOccurrences?.some((appointment) => appointment.occurrenceDate === date)
                    || (this.personalAppointmentOccurrences || []).some((appointment) => appointment.occurrenceDate === date)) {
                    days.push(new Date(cur))
                }
                cur.setDate(cur.getDate() + 1)
            }
            return days
        },
        tableHours() {
            const schoolHourList = Array.isArray(this.school_hours) ? this.school_hours : []
            const appointmentHours = (this.appointmentGridPlacements || []).flatMap((placement) => placement.blocks.flatMap((block) => block.hours))
            const gapHours = (this.appointmentGridPlacements || []).flatMap((placement) => placement.gaps.map((gap) => gap.afterHour))
            const itemHours = [...this.filteredItems.flatMap((i) => i.hours), ...appointmentHours, ...gapHours]
            if (!itemHours.length && !schoolHourList.length) return []
            if (!itemHours.length) {
                return schoolHourList.map((sh) => Number(sh.hour)).sort((a, b) => a - b)
            }
            const firstTeachingHour = Math.min(...itemHours)
            const isWeekRange = this.range === RANGE_WEEK || this.range === RANGE_NEXT_WEEK
            const minHour = isWeekRange && firstTeachingHour >= 1 && firstTeachingHour <= 6 ? 1 : firstTeachingHour
            const maxHour = Math.max(...itemHours)
            if (schoolHourList.length > 0) {
                return [...new Set([...schoolHourList
                    .map((sh) => Number(sh.hour))
                    .filter((h) => h >= minHour && h <= maxHour), ...appointmentHours])]
                    .sort((a, b) => a - b)
            }
            const hours = []
            for (let h = minHour; h <= maxHour; h++) {
                hours.push(h)
            }
            return hours
        },
        appointmentGridPlacements() {
            return this.personalAppointmentOccurrences.map((appointment) => personalAppointmentGridPlacement(appointment, this.school_hours || []))
        },
        outsideAppointmentPlacements() {
            return this.appointmentGridPlacements.filter((placement) => placement.outside.length)
        },
        tableCellItems() {
            const map = {}
            this.filteredItems.forEach((item) => {
                item.hours.forEach((h) => {
                    const key = `${item.date}-${h}`
                    if (!map[key]) map[key] = []
                    map[key].push(item)
                })
            })
            return map
        },
    },

    watch: {
        linkedSchoolContext: {
            handler(context) {
                this.clearLinkedSchools()
                if (context) this.loadLinkedSchools()
            },
            immediate: true,
            flush: 'sync',
        },
        v4Timetable(enabled) {
            if (!enabled || this.isAllowedRange(this.range)) return
            this.range = this.defaultRange()
            this.offset = 0
        },
        range: { handler: 'persistTimetableView', flush: 'post' },
        offset: { handler: 'persistTimetableView', flush: 'post' },
        timetable_view_mode: { handler: 'persistTimetableView', flush: 'post' },
        '$route.query': { handler: 'persistTimetableView', deep: true, flush: 'post' },
    },

    methods: {
        linkedSchoolPreferenceKey(schoolId) {
            return `teaching:linked-timetable:${this.linkedSchoolPreferenceScope}:${schoolId}`
        },
        linkedSchoolPreference(schoolId, label) {
            let stored = null
            try {
                stored = localStorage.getItem(this.linkedSchoolPreferenceKey(schoolId))
            } catch {
                // Browser storage can be disabled.
            }
            return stored === null
                ? label === EVENING_SCHOOL_NAME && this.config?.user?.teaching_show_evening_school === true
                : stored === 'true'
        },
        toggleLinkedSchool(school, show) {
            school.show = show
            try {
                localStorage.setItem(this.linkedSchoolPreferenceKey(school.id), String(show))
            } catch {
                // The selection still applies until the timetable is closed.
            }
            if (show) {
                this.loadLinkedSchoolSchedule(school)
            } else {
                school.request?.abort()
                school.request = null
                school.schedules = []
                school.message = ''
            }
        },
        clearLinkedSchools() {
            this.linkedSchoolsRequest?.abort()
            this.linkedSchoolsRequest = null
            for (const school of this.linkedSchools) school.request?.abort()
            this.linkedSchools = []
            this.linkedSchoolListError = ''
        },
        async loadLinkedSchools() {
            const request = new AbortController()
            this.linkedSchoolsRequest = request
            try {
                const { data: accounts } = await axios.get(hopperAccountsIndex.url(), { signal: request.signal })
                if (request.signal.aborted) return
                const activeSchoolId = Number(this.config.selected_school.id)
                const schools = new Map()
                for (const account of accounts.data) {
                    const id = Number(account.school_id)
                    if (!id || id === activeSchoolId || schools.has(id)) continue
                    const label = account.school_label
                    schools.set(id, { id, label, show: this.linkedSchoolPreference(id, label), schedules: [], message: '', request: null })
                }
                this.linkedSchools = [...schools.values()]
                for (const school of this.linkedSchools) {
                    if (school.show) this.loadLinkedSchoolSchedule(school)
                }
            } catch {
                if (!request.signal.aborted) this.linkedSchoolListError = 'Die verknüpften Hopp-Schulen konnten nicht geladen werden.'
            } finally {
                if (this.linkedSchoolsRequest === request) this.linkedSchoolsRequest = null
            }
        },
        async loadLinkedSchoolSchedule(school) {
            const request = new AbortController()
            school.request = request
            school.message = 'Stundenplan wird geladen …'
            try {
                const { data: timetable } = await axios.get(personalTimetableIndex.url(), {
                    signal: request.signal,
                    params: { range: 'schoolyear_overview', school_scope: 'selected', school_ids: [school.id] },
                })
                if (request.signal.aborted) return
                school.schedules = timetable.data.filter((schedule) => Number(schedule.school_id) === school.id)
                    .map((schedule) => ({ ...schedule, schoolLabel: schedule.school_name || school.label, schoolTitle: school.label }))
                school.message = school.schedules.length ? '' : 'Stundenplan derzeit nicht verfügbar.'
            } catch (error) {
                if (request.signal.aborted) return
                if (error.response?.status === 401 || error.response?.data?.code === 'linked_timetable_confirmation_required') {
                    school.message = 'Die aktuelle Anmeldung konnte nicht bestätigt werden. Bitte melde dich erneut bei Schooltool an.'
                } else if (error.response?.status === 422) {
                    school.message = error.response.data?.errors?.school_ids?.[0] || 'Stundenplan konnte nicht geladen werden.'
                } else {
                    school.message = 'Stundenplan konnte nicht geladen werden.'
                }
            } finally {
                if (school.request === request) school.request = null
            }
        },
        isAllowedRange(range) {
            return [RANGE_TODAY, RANGE_WEEK, RANGE_NEXT_WEEK].includes(range)
        },
        scheduledWorkIconColor(date) {
            return scheduledWorkIconColor(date, new Date(this.nowTs))
        },
        personalAppointmentDuration,
        timetableAppointmentEntries(appointment) {
            const segments = personalAppointmentSegments(appointment)
            const byHour = new Map(segments.filter((segment) => segment.hour).map((segment) => [Number(segment.hour), segment]))
            const selectedBlocks = timetableLessonBlocks([...byHour.keys()], (hour) => {
                const segment = byHour.get(hour)
                return { from: segment.starts_at, until: segment.ends_at }
            }, () => '')
            const blocks = [
                ...selectedBlocks.map((block) => ({
                    time: block.time,
                    segments: block.hours.map((hour) => byHour.get(hour)),
                })),
                ...segments.filter((segment) => !segment.hour).map((segment) => ({
                    time: timetableInterval(segment.starts_at, segment.ends_at),
                    segments: [segment],
                })),
            ]
            return blocks.map((block, index) => ({
                key: `appointment-${appointment.id}-${appointment.occurrenceHour ?? 'all'}-${index}`,
                time: block.time,
                appointment: {
                    ...appointment,
                    time_segments: block.segments,
                    occurrenceHour: block.segments.length === 1 ? block.segments[0].hour ?? null : null,
                },
            }))
        },
        personalAppointmentsOnDay(day) {
            return this.personalAppointmentOccurrences.filter((appointment) => appointment.occurrenceDate === this.normalizeDateToString(day))
        },
        outsideAppointmentsOnDay(day) {
            const startsAt = this.outsideAppointmentPlacements.flatMap((placement) => placement.outside.map((segment) => segment.starts_at)).sort()[0]
            const placements = this.outsideAppointmentPlacements.filter((placement) => placement.appointment.occurrenceDate === this.normalizeDateToString(day))
                .map((placement) => ({ appointment: placement.appointment, segments: placement.outside }))
            return personalAppointmentTimeline(placements, startsAt)
        },
        tablePersonalAppointmentBlocks(day, hour) {
            const date = this.normalizeDateToString(day)
            return (this.appointmentGridPlacements || []).filter((placement) => placement.appointment.occurrenceDate === date)
                .flatMap((placement) => placement.blocks.map((block, index) => ({ ...block, appointment: placement.appointment, key: `${placement.appointment.id}-${index}` })))
                .filter((block) => block.hours.includes(Number(hour)))
        },
        tablePersonalAppointmentColumns(day, hour) {
            const hours = this.tableBlockHours(day, hour)
            const slots = this.tableBlockSlots(day, hour)
            const columns = new Map()
            for (const cellHour of hours) {
                for (const block of this.tablePersonalAppointmentBlocks(day, cellHour)) {
                    const clipped = block.hours.filter((value) => hours.includes(value))
                    if (cellHour !== clipped[0]) continue
                    if (!columns.has(block.appointment.id)) columns.set(block.appointment.id, { appointment: block.appointment, blocks: [] })
                    const start = slots.findIndex((slot) => !slot.gap && slot.hour === clipped[0])
                    const end = slots.findIndex((slot) => !slot.gap && slot.hour === clipped.at(-1))
                    columns.get(block.appointment.id).blocks.push({ appointment: block.appointment, start: start + 1, span: end - start + 1,
                        time_segments: block.time_segments.filter((segment) => !segment.hour || clipped.includes(Number(segment.hour))) })
                }
            }
            for (const [index, slot] of slots.entries()) {
                if (!slot.gap) continue
                for (const placement of this.gapAppointmentsOnDay(day, slot.hour)) {
                    if (!columns.has(placement.appointment.id)) columns.set(placement.appointment.id, { appointment: placement.appointment, blocks: [] })
                    columns.get(placement.appointment.id).blocks.push({ start: index + 1, span: 1, time_segments: placement.segments, gapMinutes: placement.gapMinutes })
                }
            }
            return [...columns.values()]
        },
        hasAppointmentGapAfter(hour) {
            return this.appointmentGridPlacements.some((placement) => placement.gaps.some((gap) => gap.afterHour === Number(hour)))
        },
        gapAppointmentsOnDay(day, hour) {
            const placements = this.appointmentGridPlacements.filter((placement) => placement.appointment.occurrenceDate === this.normalizeDateToString(day))
                .map((placement) => ({ appointment: placement.appointment, segments: placement.gaps.filter((gap) => gap.afterHour === Number(hour)).map((gap) => gap.segment) }))
                .filter((placement) => placement.segments.length)
            return personalAppointmentTimeline(placements, this.schoolHoursByHour[hour]?.until?.slice(0, 5))
        },
        tableBlockSlots(day, hour) {
            const hours = this.tableBlockHours(day, hour)
            return hours.flatMap((value, index) => [
                { hour: value, gap: false },
                ...(index < hours.length - 1 && this.hasAppointmentGapAfter(value) ? [{ hour: value, gap: true }] : []),
            ])
        },
        tableRowSpan(day, hour) {
            return this.tableBlockSlots(day, hour).length
        },
        defaultRange() {
            const today = parseLocalDate(applicationDate())
            const weekEnd = this.endOfWeek(today)
            return this.timetableItems.some((item) =>
                !this.hasFreeStatus(item) && item.dateObj >= today && item.dateObj <= weekEnd
            ) ? RANGE_WEEK : RANGE_NEXT_WEEK
        },
        persistTimetableView() {
            if (!this.timetableReady || this.timetableDisposed || this.selected_course) return
            const table = this.$el.querySelector('.timetable-table-wrapper')
            useCourseStore().rememberTimetableView({
                path: this.$route?.path,
                query: { ...this.$route?.query },
                range: this.range,
                offset: this.offset,
                viewMode: this.v4Timetable ? 'table' : this.timetable_view_mode,
                left: window.scrollX,
                top: window.scrollY,
                tableLeft: table?.scrollLeft || 0,
                tableTop: table?.scrollTop || 0,
            }, this.v4Timetable)
        },
        normalizeDay(date) {
            const d = new Date(date)
            d.setHours(0, 0, 0, 0)
            return d
        },
        startOfWeek(date) {
            const d = this.normalizeDay(date)
            const day = d.getDay()
            const diff = day === 0 ? -6 : 1 - day
            d.setDate(d.getDate() + diff)
            return d
        },
        endOfWeek(date) {
            const start = this.startOfWeek(date)
            const end = new Date(start)
            end.setDate(start.getDate() + 6)
            return end
        },
        currentRangeBounds() {
            const today = parseLocalDate(applicationDate())
            let referenceDate = new Date(today)

            if (this.range === RANGE_TODAY) {
                // Shift by days
                referenceDate.setDate(today.getDate() + this.offset)
                return [referenceDate, referenceDate]
            }
            if (this.range === RANGE_WEEK) {
                // Shift by weeks (7 days)
                referenceDate.setDate(today.getDate() + (this.offset * 7))
                return [this.startOfWeek(referenceDate), this.endOfWeek(referenceDate)]
            }
            if (this.range === RANGE_NEXT_WEEK) {
                const nextCourseWeekStart = this.nextCourseWeekStart(today)
                referenceDate = new Date(nextCourseWeekStart)
                referenceDate.setDate(nextCourseWeekStart.getDate() + (this.offset * 7))
                return [this.startOfWeek(referenceDate), this.endOfWeek(referenceDate)]
            }
            if (this.range === RANGE_MONTH) {
                // Shift by months
                referenceDate.setMonth(today.getMonth() + this.offset)
                const start = new Date(referenceDate.getFullYear(), referenceDate.getMonth(), 1)
                const end = new Date(referenceDate.getFullYear(), referenceDate.getMonth() + 1, 0)
                end.setHours(0, 0, 0, 0)
                return [start, end]
            }
            if (this.range === RANGE_CURRENT_SEMESTER) {
                return this.currentSemesterBounds(this.selectedSemesterNumber)
            }
            return [null, null]
        },
        nextCourseWeekStart(today) {
            const currentWeekEnd = this.endOfWeek(today)
            const nextActiveCourseDate = this.timetableItems
                .filter((item) => !this.hasFreeStatus(item))
                .map((item) => item?.dateObj)
                .find((date) => date instanceof Date && !isNaN(date.getTime()) && date > currentWeekEnd)
            const nextLinkedCourseDate = this.linkedLessonDates?.find((item) => item.hasTeaching && item.dateObj > currentWeekEnd)?.dateObj
            const nextCourseDate = nextLinkedCourseDate && (!nextActiveCourseDate || nextLinkedCourseDate < nextActiveCourseDate)
                ? nextLinkedCourseDate : nextActiveCourseDate

            const activeAppointments = (this.appointmentDefinitions || []).map((appointment) => ({ ...appointment, cancelledDates: this.cancelledActiveAppointmentDates }))
            const appointments = [...activeAppointments, ...(this.linkedAppointmentDefinitions || [])]
            const appointmentDate = appointments.length ? nextPersonalAppointmentDate(appointments, this.normalizeDateToString(today)) : null
            if (appointmentDate && (!nextCourseDate || parseLocalDate(appointmentDate) < nextCourseDate)) {
                return this.startOfWeek(parseLocalDate(appointmentDate))
            }

            if (nextCourseDate) {
                return this.startOfWeek(nextCourseDate)
            }

            const nextCalendarWeek = new Date(today)
            nextCalendarWeek.setDate(today.getDate() + 7)

            return this.startOfWeek(nextCalendarWeek)
        },
        currentSemesterBounds(semesterNumber) {
            const { schoolFrom, schoolUntil, sem2Start } = this.semesterMeta
            if (sem2Start) {
                if (semesterNumber === 1) {
                    const start = schoolFrom || new Date(sem2Start.getFullYear(), 0, 1)
                    const end = new Date(sem2Start)
                    end.setDate(end.getDate() - 1)
                    return [start, end]
                }
                const start = new Date(sem2Start)
                const end = schoolUntil || new Date(sem2Start.getFullYear(), 11, 31)
                return [start, end]
            }

            if (schoolFrom && schoolUntil) return [schoolFrom, schoolUntil]
            return [null, null]
        },
        formatDate(date) {
            const d = parseLocalDate(date)
            if (isNaN(d.getTime())) return ''
            return d.toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric' })
        },
        formatWeekdayDate(date) {
            const d = parseLocalDate(date)
            if (isNaN(d.getTime())) return ''
            return d.toLocaleDateString('de-DE', { weekday: 'short', day: '2-digit', month: '2-digit', year: 'numeric' })
        },
        formatHoursTimeRange(hours) {
            const sortedHours = Array.isArray(hours)
                ? [...hours]
                    .map((hour) => Number(hour))
                    .filter((hour) => Number.isFinite(hour))
                    .sort((a, b) => a - b)
                : []
            if (!sortedHours.length) return '-'

            const firstHourConfig = this.schoolHoursByHour[sortedHours[0]]
            const lastHourConfig = this.schoolHoursByHour[sortedHours[sortedHours.length - 1]]
            const from = this.formatTimeValue(firstHourConfig?.from)
            const until = this.formatTimeValue(lastHourConfig?.until)
            if (!from || !until) return '-'

            return `${from} - ${until}`
        },
        formatTimeValue(value) {
            const raw = (value || '').toString().trim()
            if (!raw) return ''
            return raw.slice(0, 5)
        },
        contentHtml(text) {
            if (!text) return ''
            if (text.includes('<p>') || text.includes('<br')) return text
            return text
                .split('\n')
                .map((line) => `<p>${line || '<br>'}</p>`)
                .join('')
        },
        async openLinkedCourse(lesson) {
            if (!this.v4Timetable || this.switchingLinkedCourse || this.action !== '' || !lesson.userId) return
            this.switchingLinkedCourse = true
            try {
                await useSchoolStore().switchHopperAccount(lesson.userId, { courseId: lesson.courseId, schoolId: lesson.schoolId })
            } finally {
                this.switchingLinkedCourse = false
            }
        },
        openCourse(item) {
            const courseId = item?.courseId
            if (!courseId) return
            const course = (this.courses || []).find((c) => c?.id === courseId)
            if (!course) return

            const courseStore = useCourseStore()
            const table = this.$el?.querySelector('.timetable-table-wrapper')
            courseStore.rememberTimetableReturn({
                path: this.$route.path,
                query: { ...this.$route.query },
                range: this.range,
                offset: this.offset,
                viewMode: this.v4Timetable ? 'table' : this.timetable_view_mode,
                left: window.scrollX,
                top: window.scrollY,
                tableLeft: table?.scrollLeft || 0,
                tableTop: table?.scrollTop || 0,
            }, this.v4Timetable)
            courseStore.ensureCourseStudentCollections(course)

            this.selected_course = course
            this.selected_course_id = course.id
            this.selected_course_student = null
            this.action_2 = ''
            this.selected_courseDate = null
            this.show_students = false
            this.show_infos = false
            this.show_works = false
            this.show_print = false
            this.show_lists = false
            this.show_dates = false
            this.show_table = true
            this.show_curriculum = false
            this.show_attendance = false
            this.show_performances = false
            this.show_performances_plus = false

            const query = {
                ...this.$route.query,
                course: String(course.id),
                panel: 'table',
            }
            delete query.date
            delete query.work
            delete query.view
            this.$router.replace({ query }).catch(() => {})
        },
        normalizeDateToString(date) {
            const y = date.getFullYear()
            const m = String(date.getMonth() + 1).padStart(2, '0')
            const d = String(date.getDate()).padStart(2, '0')
            return `${y}-${m}-${d}`
        },
        isDayToday(day) {
            return this.normalizeDateToString(day) === this.viennaNow.date
        },
        isHighlightedTeachingDay(day) {
            return this.normalizeDateToString(day) === this.highlightedTeachingDate
        },
        isFreeTeachingDay(day) {
            return this.isRecordedHoliday(day) || !this.occupiedTeachingDates.has(this.normalizeDateToString(day))
        },
        isFreeCalendarDay(day) {
            const date = this.normalizeDateToString(day)
            const hasLinkedTeaching = this.linkedLessonsByDay.get(date)?.some((lesson) => !lesson.cancelled)
            const hasLinkedDuty = this.linkedAppointmentOccurrences.some((appointment) => appointment.occurrenceDate === date
                && !appointment.cancelled && appointment.kind !== 'special_assignment')
            return !hasLinkedTeaching && !hasLinkedDuty && this.isFreeTeachingDay(day)
        },
        isRecordedHoliday(day) {
            return this.recordedHolidayDates.has(this.normalizeDateToString(day))
        },
        holidayReason(day) {
            return this.holidayReasonsByDate[this.normalizeDateToString(day)] || ''
        },
        isSchoolHoliday(day) {
            return this.schoolHolidayDates.has(this.normalizeDateToString(day))
        },
        formatDayOfWeek(day) {
            return day.toLocaleDateString('de-DE', { weekday: 'short' })
        },
        formatDayDate(day) {
            return day.toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit' })
        },
        getTableCellItems(day, hour) {
            const key = `${this.normalizeDateToString(day)}-${hour}`
            return this.tableCellItems[key] || []
        },
        tableCellsConnect(day, hour, adjacentHour) {
            const current = this.getTableCellItems(day, hour)
            const adjacent = this.getTableCellItems(day, adjacentHour)
            if (!current.length && !adjacent.length) {
                const currentBlocks = this.tablePersonalAppointmentBlocks(day, hour).map((block) => block.key).sort()
                const adjacentBlocks = this.tablePersonalAppointmentBlocks(day, adjacentHour).map((block) => block.key).sort()
                return currentBlocks.length > 0 && currentBlocks.join('|') === adjacentBlocks.join('|')
            }
            if (current.length !== 1 || adjacent.length !== 1) return false
            const item = current[0]
            const next = adjacent[0]
            return item.courseId != null && String(next.courseId) === String(item.courseId)
                && item.key === next.key
                && this.getStatusClass(item, hour).join(' ') === this.getStatusClass(next, adjacentHour).join(' ')
        },
        isTableCellContinuation(day, hour) {
            return this.tableHours.includes(Number(hour) - 1) && this.tableCellsConnect(day, hour, Number(hour) - 1)
        },
        tableCellSpan(day, hour) {
            let span = 1
            while (this.tableHours.includes(Number(hour) + span) && this.tableCellsConnect(day, Number(hour) + span - 1, Number(hour) + span)) {
                span++
            }
            return span
        },
        tableBlockHours(day, hour) {
            return Array.from({ length: this.tableCellSpan(day, hour) }, (_, index) => Number(hour) + index)
        },
        tableLessonTimeLabel(day, hour) {
            const hours = this.tableBlockHours(day, hour)
            if (hours.length < 2) return undefined
            const time = this.formatHoursTimeRange(hours)
            return `${hour}.–${hours.at(-1)}. Std${time === '-' ? '' : ` · ${time}`}`
        },
        combinedColumnWidth(index) {
            if (!this.combinedTimetable) return undefined
            return { width: `${this.combinedTimetable.columnRatios[index] * 100}%` }
        },
        navigatePrevious() {
            if (this.range === RANGE_CURRENT_SEMESTER && !this.canNavigatePrevious) return
            this.offset--
        },
        navigateNext() {
            if (this.range === RANGE_CURRENT_SEMESTER && !this.canNavigateNext) return
            this.offset++
        },
        resetOffset() {
            this.offset = 0
        },
        getStatusClass(item, hour) {
            const classes = []
            if (this.hasExamStatus(item)) {
                classes.push('timetable-item--exam')
            }
            if (this.hasFreeStatus(item, hour)) {
                classes.push('timetable-item--free')
            }
            return classes
        },
        getDateBackgroundStyle(item) {
            if (this.hasExamStatus(item) || this.hasFreeStatus(item)) return {}
            const date = (item?.date || '').toString().slice(0, 10)
            if (!date) return {}
            const backgroundColor = this.dateBackgroundByDate[date]
            if (!backgroundColor) return {}
            return { backgroundColor }
        },
        hasExamStatus(item) {
            const status = Array.isArray(item?.status) ? item.status : []
            const statusStr = status.join(' ').toLowerCase()
            return statusStr.includes('pruefung') || statusStr.includes('prüfung')
        },
        hasFreeStatus(item, hour) {
            if (this.recordedHolidayDates?.has(item?.date)) return true
            if (hour !== undefined && isCourseDateHourCancelled(item, hour)) return true
            if (item?.hours?.length && activeCourseDateHours(item).length === 0) return true
            const status = Array.isArray(item?.status) ? item.status : []
            const statusStr = status.join(' ').toLowerCase()
            return statusStr.includes('frei')
                || statusStr.includes('free')
                || statusStr.includes('entfaellt')
                || statusStr.includes('entfällt')
                || statusStr.includes('entfallen')
        },
        isToday(item) {
            return item.date === this.viennaNow.date
        },
        isUpcomingLesson(item, hour) {
            if (this.hasFreeStatus(item) || item.date !== this.highlightedTeachingDate) return false
            const hours = hour === undefined ? item.hours : [hour]
            return hours.some((lessonHour) => {
                if (isCourseDateHourCancelled(item, lessonHour)) return false
                const schoolHour = this.schoolHoursByHour[lessonHour]
                const from = this.lessonTime(schoolHour?.from)
                const until = this.lessonTime(schoolHour?.until)
                if (!from || !until || from >= until) return false
                return item.date > this.viennaNow.date
                    || (item.date === this.viennaNow.date && this.viennaNow.time < until)
            })
        },
        lessonTime(value) {
            const time = (value || '').toString().trim()
            if (!/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/.test(time)) return null
            return time.length === 5 ? `${time}:00` : time
        },
        isAttendanceChecked(item) {
            return item?.attendanceChecked === true
        },
        hasLessonContent(content) {
            const text = String(content || '').trim()
            if (!text) return false
            const document = new DOMParser().parseFromString(text, 'text/html')
            return Boolean((document.body.textContent || '').replace(/[\u200B-\u200D\uFEFF]/g, '').trim())
        },
        scheduledWorkDatesForCourse(course) {
            if (!teachingWorksVisible(this.config)) return []

            if (Number(course?.id) !== this.loadedWorkCourseId) return course?.scheduled_work_dates || []

            const dateKey = (value) => {
                if (!value) return null
                const date = parseLocalDate(value)
                return isNaN(date.getTime()) ? null : applicationDate(date)
            }
            const dates = new Set()
            for (const work of this.loadedCourseWorks || []) {
                if (work.teaching_course_id && Number(work.teaching_course_id) !== Number(course.id)) continue
                const fallbackDate = dateKey(work.date_for_all_groups)
                const groups = Array.isArray(work.groups) ? work.groups : []
                const hasExplicitGroupDates = groups.some((group) => dateKey(group?.date))
                for (const group of groups) {
                    const date = dateKey(group?.date) || fallbackDate
                    if (date) dates.add(date)
                }
                if (fallbackDate && (!work.is_group_work || !hasExplicitGroupDates)) dates.add(fallbackDate)
            }
            return [...dates]
        },
        attendanceIsComplete(course, courseDate) {
            if (!courseDate?.attendance || typeof courseDate.attendance !== 'object') {
                return courseDate?.attendance_complete === true
            }
            return this.attendanceCounts(course, courseDate) !== null
        },
        attendanceCounts(course, courseDate) {
            if (!courseDate?.attendance || typeof courseDate.attendance !== 'object') {
                const counts = courseDate?.attendance_counts
                return courseDate?.attendance_complete === true
                    && Number.isInteger(counts?.present) && counts.present >= 0
                    && Number.isInteger(counts?.absent) && counts.absent >= 0
                    && counts.present + counts.absent > 0 ? counts : null
            }
            const students = Array.isArray(course?.students_info) ? course.students_info : course?.students || []
            const studentIds = [...new Set(students
                .filter((student) => !student?.canceled_at && !student?.deleted_at)
                .map((student) => String(student?.id ?? student)))]
            if (!studentIds.length) return null

            let present = 0
            for (const studentId of studentIds) {
                const attendance = courseDate.attendance
                const key = Object.prototype.hasOwnProperty.call(attendance, `s_${studentId}`) ? `s_${studentId}` : studentId
                if (!Object.prototype.hasOwnProperty.call(attendance, key)
                    || ![true, false, 1, 0, '1', '0', 'true', 'false'].includes(attendance[key])) return null
                if ([true, 1, '1', 'true'].includes(attendance[key])) present += 1
            }
            return { present, absent: studentIds.length - present }
        },
    },
}
</script>

<style scoped>
:deep(.timetable-card-header) {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 6px;
    min-width: 0;
}

:deep(.timetable-card-heading) {
    flex: 1;
    min-width: 0;
}

:deep(.timetable-status-icons) {
    display: flex;
    flex: none;
    align-items: center;
    gap: 4px;
}

:deep(.timetable-attendance-counts) {
    display: flex;
    justify-content: flex-end;
    gap: 3px;
    margin-top: auto;
    padding-top: 4px;
    font-size: 0.65rem;
    font-weight: 400;
    line-height: 1.2;
}

.timetable-range-toggle {
    flex-wrap: wrap;
    row-gap: 4px;
    height: auto !important;
}

.timetable-range-toggle :deep(.v-btn) {
    height: 52px !important;
}
.timetable-legacy-controls { display: contents; }
.timetable-v4-controls {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) auto;
    align-items: center;
    gap: 8px 14px;
}
.timetable-v4-controls > .timetable-range-toggle { justify-self: start; max-width: 100%; }
.timetable-v4-controls > .timetable-date-navigation { justify-self: center; min-width: 0; }
.timetable-v4-controls > .teaching-v4-action { justify-self: end; }
.timetable-linked-school-options {
    grid-column: 1 / -1;
    display: flex;
    flex-wrap: wrap;
    gap: 0 16px;
}
.timetable-linked-school-toggle {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    min-height: 32px;
    cursor: pointer;
    font-size: 0.875rem;
}
.timetable-linked-school-toggle input {
    width: 16px;
    height: 16px;
    accent-color: rgb(var(--v-theme-primary));
}
.timetable-v4-controls :deep(.timetable-range-toggle .v-btn) {
    min-height: 40px;
    height: 40px !important;
}
@media (max-width: 900px) {
    .timetable-v4-controls { grid-template-columns: minmax(0, 1fr) auto; }
    .timetable-v4-controls > .timetable-date-navigation { grid-column: 1 / -1; grid-row: 2; }
}
@media (max-width: 560px) {
    .timetable-v4-controls { grid-template-columns: minmax(0, 1fr); }
    .timetable-v4-controls > .timetable-date-navigation { grid-row: 3; }
}

.chip-truncate {
    max-width: 100%;
}

.chip-truncate :deep(.v-chip__content) {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.timetable-content :deep(p) {
    margin: 0;
    min-height: 1.2em;
}

.timetable-item--exam {
    background-color: #ffebee !important;
    border-left: 4px solid #ff5722;
}

.timetable-item--free {
    background-color: #eff6f0 !important;
    color: #4d6956;
    border-left: 4px solid #8eb89a;
}

:deep(.timetable-cancelled-label) {
    display: inline-block;
    width: fit-content;
    padding: 1px 5px;
    margin-bottom: 3px;
    border-radius: 4px;
    background-color: #2e7d46;
    color: #fff;
    font-size: 0.65rem;
    font-weight: 700;
    line-height: 1.4;
    letter-spacing: 0.04em;
}

.timetable-item--exam.timetable-item--free {
    background-color: #eff6f0 !important;
    border-left-color: #8eb89a;
}

.timetable-item--upcoming {
    border-left: 4px solid #ff9800 !important;
}

.timetable-view-toggle {
    height: 32px;
}

.timetable-table-wrapper {
    overflow-x: auto;
}

.personal-appointment-cell {
    display: flex;
    flex-direction: column;
    gap: 4px;
    padding: 4px;
}

.timetable-cell-content {
    display: flex;
    flex-wrap: wrap;
    gap: 2px;
    align-items: stretch;
    height: 100%;
    min-height: calc(var(--timetable-lesson-height) - 2px);
}
.timetable-cell-courses, .timetable-cell-appointments {
    flex: 1 1 84px;
    min-width: min(100%, 84px);
}
.timetable-cell-courses { display: flex; flex-direction: column; gap: 2px; }
.timetable-cell-courses > .timetable-grid-item {
    flex: 1 0 calc(var(--timetable-lesson-height) * var(--timetable-lesson-span, 1));
    min-height: max-content;
    margin-bottom: 0;
}
.timetable-cell-appointments { display: grid; gap: 0; }
.timetable-cell-appointments :deep(.personal-appointment-card) { padding: 4px 5px; gap: 0; }
.timetable-grid-table :deep(.personal-appointment-card) { appearance: none; border: 0; }
.timetable-grid-table :deep(.personal-appointment-card:focus-visible) { outline-offset: -2px; }
.timetable-grid-table :deep(.personal-appointment-card--break) {
    flex-wrap: wrap;
    gap: 0 4px;
}
.timetable-grid-table :deep(.personal-appointment-break-title),
.timetable-grid-table :deep(.personal-appointment-break-time) {
    max-width: 100%;
    white-space: normal;
}
.timetable-gap-cell { height: auto !important; }
.timetable-gap-cell .personal-appointment-cell { padding: 0; gap: 2px; }
.personal-appointment-cell :deep(.timetable-duration-card) { flex: none; }

.timetable-table-card {
    width: 100%;
    max-width: 100%;
}

.teaching-timetable--v4 :deep(.its-grid-box__content),
.teaching-timetable--v4 .timetable-table-card {
    padding-inline: 0;
}

.teaching-timetable--v4 :deep(.its-grid-box__content > .v-card > .v-card-text) {
    padding: 0;
}

.teaching-timetable--v4 .timetable-table-card {
    border: 0;
    border-radius: 0;
    background: transparent;
}

.teaching-timetable--v4 .timetable-cell-content {
    height: auto;
}

.timetable-grid-table {
    --timetable-lesson-height: 64px;

    width: 100%;
    table-layout: fixed;
    border-collapse: collapse;
    font-size: 0.8rem;
}

.timetable-grid-width {
    width: 100%;
}

.timetable-grid-table th,
.timetable-grid-table td {
    border: 1px solid rgba(0, 0, 0, 0.1);
    padding: 0;
    vertical-align: top;
}

.timetable-grid-item.timetable-linked-lesson {
    background: rgba(var(--v-theme-primary), 0.13);
    cursor: pointer;
    font-size: 0.72rem;
    opacity: 1;
    text-align: start;
}

.timetable-linked-lesson:focus-visible {
    outline: 2px solid rgb(var(--v-theme-primary));
    outline-offset: -2px;
}

.timetable-linked-lesson:disabled {
    cursor: default;
}

.timetable-grid-table :deep(.timetable-linked-school) {
    border-start-start-radius: 0;
    border-end-start-radius: 0;
    box-shadow: inset 2px 0 rgb(var(--v-theme-primary));
}

:deep(.timetable-school-label) {
    align-self: flex-start;
    max-width: 100%;
    margin-bottom: 2px;
    border-radius: 4px;
    padding: 1px 5px;
    background: color-mix(in srgb, currentColor 8%, transparent);
    color: inherit;
    font-size: 0.66rem;
    font-weight: 400;
    line-height: 1.35;
    overflow-wrap: anywhere;
}

:deep(.timetable-card-labels) {
    display: flex;
    align-items: center;
    gap: 4px;
    min-width: 0;
    margin-bottom: 2px;
}

:deep(.timetable-card-labels .timetable-school-label) {
    align-self: auto;
    min-width: 0;
    margin-bottom: 0;
}

:deep(.timetable-card-labels .timetable-cancelled-label) {
    flex-shrink: 0;
    margin: 0 0 0 auto;
    white-space: nowrap;
}

.timetable-hour-header-cell {
    width: 44px;
    min-width: 44px;
    background-color: #f5f5f5;
}

.timetable-day-header-cell {
    text-align: center;
    min-width: 130px;
    background-color: #f5f5f5;
    font-weight: 600;
    padding: 6px 4px;
}

.timetable-day-header-cell.day-today {
    background-color: #fff3e0;
    color: #e65100;
}

.timetable-grid-table .day-free,
.timetable-grid-table :deep(.timetable-time-day.day-free),
.timetable-grid-table :deep(.timetable-untimed-day.day-free) {
    background-color: #e8f5e9;
}

.timetable-grid-table th:is(.day-free, .day-holiday) {
    color: #1b5e20;
}

.timetable-grid-table .day-holiday,
.timetable-grid-table :deep(.timetable-time-day.day-holiday),
.timetable-grid-table :deep(.timetable-untimed-day.day-holiday) {
    background-color: #c8e6c9;
}

.timetable-day-header-cell.day-highlighted {
    box-shadow: inset 0 -2px #4b5563;
}

.timetable-day-date {
    font-size: 0.75rem;
    font-weight: 400;
    opacity: 0.7;
}

.timetable-hour-cell {
    text-align: center;
    background-color: #f5f5f5;
    padding: 6px 4px;
    white-space: nowrap;
    min-width: 44px;
}

.timetable-hour-num {
    font-weight: 600;
    font-size: 0.8rem;
}

.timetable-hour-time {
    font-size: 0.7rem;
    opacity: 0.65;
}

.timetable-grid-table td.timetable-grid-cell {
    position: relative;
    min-width: 130px;
    height: var(--timetable-lesson-height);
    padding: 0.5px 1px;
}

.timetable-grid-item {
    display: flex;
    flex-direction: column;
    padding: 4px 5px;
    border-radius: 3px;
    background-color: var(--teaching-timetable-lesson);
    border-left: 0 !important;
    margin-bottom: 2px;
    cursor: pointer;
    transition: opacity 0.15s;
}

.timetable-grid-item:hover {
    opacity: 0.8;
}

.timetable-grid-item.timetable-item--upcoming {
    background-color: var(--teaching-timetable-upcoming);
}

.timetable-grid-item--block {
    margin-bottom: 0;
}

:deep(.timetable-grid-course) {
    font-weight: 600;
    font-size: 0.75rem;
    white-space: normal;
    overflow-wrap: anywhere;
    flex-shrink: 1;
}

:deep(.timetable-grid-class) {
    font-size: 0.7rem;
    opacity: 0.7;
    overflow-wrap: anywhere;
}

.timetable-grid-item > .d-flex {
    flex-wrap: wrap;
}

:deep(.timetable-grid-content) {
    font-size: 0.7rem;
    margin-top: 2px;
    opacity: 0.85;
    white-space: normal;
}

:deep(.timetable-grid-content p) {
    margin: 0;
    min-height: 1em;
}

.timetable-grid-item.timetable-item--exam {
    background-color: var(--teaching-timetable-exam);
    border-left-color: #ff5722;
}

.timetable-grid-item.timetable-item--free {
    background-color: #eff6f0;
    border-left-color: #8eb89a;
}

.timetable-grid-item.timetable-item--exam.timetable-item--free {
    background-color: #eff6f0;
    border-left-color: #8eb89a;
}

.timetable-grid-item.timetable-item--upcoming {
    border-left-color: #ff9800;
}

</style>
