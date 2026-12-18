<template>
    <div class="sepp-week-preview" :class="{ 'sepp-week-preview--editable': !disabled }" @click="edit">
        <div class="sepp-week-preview__scroller">
            <ul class="sepp-week-preview__days" aria-label="Wochenübersicht der buchbaren Stunden"
                :style="{ '--lesson-count': periodCount }">
                <li v-for="day in week" :key="day.name" class="sepp-week-preview__day">
                    <span class="sepp-week-preview__name">{{ day.name }}</span>
                    <div v-if="periodCount" class="sepp-week-preview__slots">
                        <span
                            v-for="slot in day.slots"
                            :key="slot.hour"
                            class="sepp-week-preview__slot"
                            :class="`sepp-week-preview__slot--${slot.status}`"
                            role="img"
                            :aria-label="slot.label"
                            :title="slot.label">
                            <span aria-hidden="true">{{ statusMarks[slot.status] }}</span>
                        </span>
                    </div>
                </li>
            </ul>
        </div>
        <div class="sepp-week-preview__footer">
            <p v-if="periodCount" class="sepp-week-preview__legend">
                <span><b class="sepp-week-preview__slot--open" aria-hidden="true">✓</b> Buchbar</span>
                <span><b class="sepp-week-preview__slot--closed" aria-hidden="true">×</b> Gesperrt</span>
                <span v-if="hasGaps"><b class="sepp-week-preview__slot--empty" aria-hidden="true">–</b> Keine Stunde</span>
            </p>
            <p v-else class="sepp-week-preview__legend">Keine Stunden im Zeitraster.</p>
            <button
                ref="editTrigger"
                type="button"
                class="sepp-week-preview__edit"
                aria-haspopup="dialog"
                aria-label="Freie Zeiten bearbeiten"
                title="Freie Zeiten bearbeiten"
                :aria-disabled="disabled || undefined">
                <span aria-hidden="true">✎</span>
            </button>
        </div>
    </div>
</template>

<script setup>
import { computed, ref } from 'vue'
import {
    availabilityHours,
    availabilitySlotIsOpen,
    availabilityTimeLabel,
    availabilityTimeRanges,
    availabilityWeekdays,
} from './weeklyAvailability'

const props = defineProps({
    availability: { type: Object, required: true },
    disabled: { type: Boolean, default: false },
})
const emit = defineEmits(['edit'])
const editTrigger = ref(null)

function focusTrigger() {
    editTrigger.value?.focus({ preventScroll: true })
}

function edit() {
    if (!props.disabled) emit('edit')
}

defineExpose({ focusTrigger })

const statusNames = { open: 'Buchbar', closed: 'Gesperrt', empty: 'Keine Stunde' }
const statusMarks = { open: '✓', closed: '×', empty: '–' }

const periods = computed(() => {
    const hours = availabilityWeekdays.flatMap(day => availabilityHours(props.availability.grid, day.number))
    if (!hours.length) return []

    const first = Math.min(...hours)
    return Array.from({ length: Math.max(...hours) - first + 1 }, (_, index) => first + index)
})
const periodCount = computed(() => periods.value.length)

const week = computed(() => {
    const { grid, settings } = props.availability
    const closedDays = new Set(settings.closed_days)
    const closedSlots = new Set(settings.closed_slots)

    return availabilityWeekdays.map(({ name, number }) => ({
        name,
        slots: periods.value.map(hour => {
            const ranges = grid[number]?.[hour]
            const status = ranges === undefined ? 'empty'
                : availabilitySlotIsOpen(number, hour, closedDays, closedSlots) ? 'open' : 'closed'
            const time = ranges === undefined ? '' : availabilityTimeLabel(availabilityTimeRanges(ranges))
            const label = [name, `${hour}. Stunde`, time, statusNames[status]].filter(Boolean).join(', ')

            return { hour, label, status }
        }),
    }))
})

const hasGaps = computed(() => week.value.some(day => day.slots.some(slot => slot.status === 'empty')))
</script>

<style scoped>
.sepp-week-preview {
    align-self: stretch;
    min-width: 0;
    max-width: 100%;
    padding: 6px;
    border: 1px solid #b6dad7;
    border-radius: 7px;
    background: #f8fcfb;
}

.sepp-week-preview--editable {
    cursor: pointer;
}

.sepp-week-preview--editable:hover {
    border-color: #12786f;
    background: #edf8f6;
}

.sepp-week-preview:has(.sepp-week-preview__edit:focus-visible) {
    outline: 2px solid #00606a;
    outline-offset: 3px;
}

.sepp-week-preview__scroller {
    overflow-x: auto;
}

.sepp-week-preview__days {
    display: grid;
    gap: 3px;
    min-width: calc(69px + var(--lesson-count) * 12px);
    padding: 0;
    margin: 0;
    list-style: none;
}

.sepp-week-preview__day {
    display: grid;
    grid-template-columns: 67px minmax(0, 1fr);
    gap: 4px;
    align-items: center;
}

.sepp-week-preview__name {
    color: #233d40;
    font-size: 0.75rem;
    font-weight: 600;
    line-height: 1.15;
}

.sepp-week-preview__slots {
    display: grid;
    grid-template-columns: repeat(var(--lesson-count), minmax(10px, 16px));
    gap: 2px;
}

.sepp-week-preview__slot,
.sepp-week-preview__legend b {
    display: inline-grid;
    min-height: 13px;
    place-items: center;
    border-radius: 2px;
    font-size: 0.625rem;
    line-height: 1;
}

.sepp-week-preview__slot--open {
    background: #d3eee0;
    color: #185339;
}

.sepp-week-preview__slot--closed {
    background: #f6d8d8;
    color: #8d2935;
}

.sepp-week-preview__slot--empty {
    background: #e9eded;
    color: #485960;
}

.sepp-week-preview__footer {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 4px;
    margin-top: 3px;
}

.sepp-week-preview__legend {
    display: flex;
    flex-wrap: wrap;
    gap: 4px 9px;
    margin: 0;
    color: #43585d;
    font-size: 0.6875rem;
    line-height: 1.2;
}

.sepp-week-preview__legend b {
    min-width: 13px;
}

.sepp-week-preview__edit {
    display: inline-grid;
    min-width: 24px;
    min-height: 24px;
    place-items: center;
    border-radius: 4px;
    background: #e4f2ef;
    color: #145854;
    font-size: 1rem;
    line-height: 1;
    cursor: inherit;
}

.sepp-week-preview__edit:focus-visible {
    outline: 2px solid #00606a;
    outline-offset: 1px;
}

.sepp-week-preview__edit[aria-disabled='true'] {
    opacity: 0.6;
    cursor: default;
}
</style>
