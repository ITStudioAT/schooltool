<template>
    <div v-if="grid.rowCount" class="timetable-time-grid" :style="{ gridTemplateColumns: grid.gridColumns, gridTemplateRows: grid.rows }">
        <div v-for="tick in grid.ticks" :key="`${tick.row}:${tick.hour ?? ''}`" class="timetable-time-tick"
            :style="{ gridRow: tick.endRow ? `${tick.row} / ${tick.endRow}` : tick.row }">
            <template v-if="tick.from">
                <div v-if="tick.hour != null" class="timetable-time-period-number">{{ tick.hour }}.</div>
                <div>{{ tick.from }}<br>{{ tick.until }}</div>
            </template>
            <template v-else>{{ tick.label }}</template>
        </div>
        <div v-for="(day, index) in grid.days" :key="day.date" class="timetable-time-day" role="group" :aria-label="day.label"
            :class="{ 'day-free': day.free, 'day-holiday': day.holiday }"
            :style="{ gridColumn: index + 2, gridRow: `1 / ${grid.rowCount + 1}` }">
            <div v-for="tick in grid.ticks" :key="`${tick.row}:${tick.hour ?? ''}`" class="timetable-time-line" :style="{ gridRow: tick.row }" aria-hidden="true"></div>
            <div v-for="entry in day.timed" :key="entry.key" class="timetable-time-entry"
                :data-start="entry.time.from" :data-end="entry.time.until"
                :style="{ gridRow: entry.row, width: `${100 / entry.laneCount}%`, marginInlineStart: `${100 * entry.lane / entry.laneCount}%` }">
                <slot name="entry" :entry="entry" />
            </div>
        </div>
    </div>
    <div v-if="grid.days.some((day) => day.untimed.length)" class="timetable-untimed-grid" :style="{ gridTemplateColumns: grid.gridColumns }">
        <span class="timetable-untimed-label">Ohne Uhrzeit</span>
        <div v-for="day in grid.days" :key="day.date" class="timetable-untimed-day" role="group" :aria-label="day.label"
            :class="{ 'day-free': day.free, 'day-holiday': day.holiday }">
            <slot v-for="entry in day.untimed" :key="entry.key" name="entry" :entry="entry" />
        </div>
    </div>
</template>

<script setup>
defineProps({ grid: { type: Object, required: true } })
</script>

<style scoped>
.timetable-time-grid,
.timetable-untimed-grid {
    display: grid;
}

.timetable-time-tick {
    z-index: 1;
    grid-column: 1;
    align-self: start;
    border-top: 1px solid rgba(var(--v-theme-on-surface), 0.18);
    padding: 2px 3px;
    color: rgba(var(--v-theme-on-surface), 0.78);
    font-size: 0.69rem;
    text-align: center;
    font-variant-numeric: tabular-nums;
}

.timetable-time-period-number {
    font-weight: 600;
    font-size: 0.8rem;
    color: rgb(var(--v-theme-on-surface));
}

.timetable-time-day {
    display: grid;
    grid-template-rows: subgrid;
    grid-template-columns: minmax(0, 1fr);
    box-shadow: inset 1px 0 rgba(var(--v-theme-on-surface), 0.12);
}

.timetable-time-line {
    grid-column: 1;
    align-self: start;
    border-top: 1px solid rgba(var(--v-theme-on-surface), 0.12);
    pointer-events: none;
}

.timetable-time-entry {
    display: flex;
    z-index: 1;
    grid-column: 1;
    box-sizing: border-box;
    min-width: 0;
    padding: 1px 2px;
}

.timetable-time-entry > :slotted(*) {
    flex: 1;
    min-width: 0;
    margin-bottom: 0;
}

.timetable-untimed-grid { border-top: 1px solid rgba(var(--v-theme-on-surface), 0.18); }
.timetable-untimed-label { padding: 4px; font-size: 0.69rem; text-align: center; }
.timetable-untimed-day { min-width: 0; padding: 2px; }
</style>
