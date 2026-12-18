<template>
    <v-dialog
        v-model="open"
        width="calc(100% - 24px)"
        max-width="740"
        scrollable
        :persistent="saving"
        aria-labelledby="sepp-availability-title"
        @after-leave="emit('closed')">
        <v-card rounded="xl">
            <v-card-title id="sepp-availability-title">Freie Zeiten</v-card-title>
            <v-card-text class="sepp-availability-content">
                <p id="sepp-availability-legend" class="sepp-availability-legend">
                    <span><b class="sepp-availability-mark sepp-availability-mark--open" aria-hidden="true">✓</b> Buchbar</span>
                    <span><b class="sepp-availability-mark" aria-hidden="true">×</b> Gesperrt</span>
                    <span><b aria-hidden="true">–</b> Keine Stunde</span>
                    <span>Tageskopf schaltet den ganzen Tag. Abweichende Zeiten stehen im Feld.</span>
                </p>
                <table class="sepp-availability-table" aria-label="Wochenraster" aria-describedby="sepp-availability-legend">
                    <colgroup><col class="sepp-availability-time-column"><col span="6"></colgroup>
                    <thead>
                        <tr>
                            <th scope="col">Stunde</th>
                            <th v-for="day in dayControls" :key="day.number" scope="col">
                                <button
                                    type="button"
                                    class="sepp-availability-day"
                                    :disabled="saving"
                                    :aria-label="`${day.name}: ${day.action}`"
                                    :aria-pressed="day.pressed"
                                    :title="`${day.name}: ${day.action}`"
                                    @click="toggleDay(day.number)">
                                    <span class="sepp-day-full">{{ day.name }}</span>
                                    <span class="sepp-day-short" aria-hidden="true">{{ day.name.slice(0, 2) }}</span>
                                    <span aria-hidden="true">{{ day.mark }}</span>
                                </button>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in weekRows" :key="row.hour">
                            <th scope="row">
                                <span class="sepp-availability-period">{{ row.hour }}.</span>
                                <small class="sepp-availability-time">{{ row.sharedTime ?? 'Je nach Tag' }}</small>
                            </th>
                            <td v-for="(cell, index) in row.cells" :key="weekdays[index].number">
                                <button
                                    v-if="cell !== null"
                                    type="button"
                                    class="sepp-availability-slot"
                                    :class="{ 'sepp-availability-slot--open': slotOpen(weekdays[index].number, row.hour) }"
                                    :aria-label="`${weekdays[index].name}, ${row.hour}. Stunde, ${cell.label}`"
                                    :aria-pressed="slotOpen(weekdays[index].number, row.hour)"
                                    :disabled="saving"
                                    @click="toggleSlot(weekdays[index].number, row.hour)">
                                    <strong aria-hidden="true">{{ slotOpen(weekdays[index].number, row.hour) ? '✓' : '×' }}</strong>
                                    <span
                                        v-for="(range, rangeIndex) in row.sharedTime !== cell.label ? cell.ranges : []"
                                        :key="rangeIndex"
                                        class="sepp-availability-range"
                                        aria-hidden="true"><span>{{ range.from }}</span>–<wbr><span>{{ range.until }}</span></span>
                                </button>
                                <span v-else class="sepp-availability-empty">
                                    <span aria-hidden="true">–</span>
                                    <span class="sepp-visually-hidden">Keine Stunde</span>
                                </span>
                            </td>
                        </tr>
                        <tr v-if="weekRows.length === 0">
                            <td colspan="7">Keine Stunden im Zeitraster.</td>
                        </tr>
                    </tbody>
                </table>
                <v-alert v-if="error" type="error" variant="tonal" class="mt-4">{{ error }}</v-alert>
            </v-card-text>
            <v-card-actions>
                <v-spacer />
                <v-btn variant="text" min-height="44" :disabled="saving" @click="open = false">Abbrechen</v-btn>
                <v-btn color="teal-darken-2" variant="flat" min-height="44" :loading="saving" @click="save">Speichern</v-btn>
            </v-card-actions>
        </v-card>
    </v-dialog>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import {
    availabilityHours,
    availabilitySlotIsOpen,
    availabilityTimeLabel,
    availabilityTimeRanges,
    availabilityWeekdays as weekdays,
} from './weeklyAvailability'

const open = defineModel({ type: Boolean, required: true })
const props = defineProps({
    availability: { type: Object, required: true },
    saving: { type: Boolean, default: false },
    error: { type: String, default: '' },
})
const emit = defineEmits(['save', 'closed'])

const closedDays = ref(new Set())
const closedSlots = ref(new Set())

watch(open, (isOpen) => {
    if (!isOpen) return

    closedDays.value = new Set(props.availability.settings.closed_days)
    closedSlots.value = new Set(props.availability.settings.closed_slots)
}, { immediate: true })

function hours(day) {
    return availabilityHours(props.availability.grid, day)
}

const weekRows = computed(() => {
    const allHours = [...new Set(weekdays.flatMap(day => hours(day.number)))].sort((first, second) => first - second)

    return allHours.map(hour => {
        const cells = weekdays.map(({ number }) => {
            const source = props.availability.grid[number]?.[hour]
            if (source === undefined) return null

            const ranges = availabilityTimeRanges(source)
            return { ranges, label: availabilityTimeLabel(ranges) }
        })
        const availableCells = cells.filter(cell => cell !== null)
        const frequencies = new Map()
        for (const { label } of availableCells) {
            frequencies.set(label, (frequencies.get(label) ?? 0) + 1)
        }
        const sharedTime = [...frequencies].find(([, count]) => count > availableCells.length / 2)?.[0] ?? null

        return { hour, cells, sharedTime }
    })
})

function slotOpen(day, hour) {
    return availabilitySlotIsOpen(day, hour, closedDays.value, closedSlots.value)
}

function dayBlocked(day) {
    const dayHours = hours(day)

    return closedDays.value.has(day) || (dayHours.length > 0 && dayHours.every((hour) => !slotOpen(day, hour)))
}

const dayControls = computed(() => weekdays.map(day => {
    const blocked = dayBlocked(day.number)
    const fullyOpen = hours(day.number).every(hour => slotOpen(day.number, hour))

    return {
        ...day,
        action: blocked ? 'ganzen Tag freigeben' : 'ganzen Tag sperren',
        pressed: blocked ? false : fullyOpen ? true : 'mixed',
        mark: blocked ? '×' : fullyOpen ? '✓' : '◐',
    }
}))

function toggleDay(day) {
    const blocked = dayBlocked(day)
    closedDays.value.delete(day)
    closedSlots.value = new Set([...closedSlots.value].filter((slot) => !slot.startsWith(`${day}-`)))
    if (!blocked) closedDays.value.add(day)
}

function toggleSlot(day, hour) {
    if (closedDays.value.delete(day)) {
        hours(day).forEach((otherHour) => closedSlots.value.add(`${day}-${otherHour}`))
    }

    const slot = `${day}-${hour}`
    if (!closedSlots.value.delete(slot)) closedSlots.value.add(slot)
}

function save() {
    emit('save', { closed_days: [...closedDays.value], closed_slots: [...closedSlots.value] })
}
</script>

<style scoped>
.sepp-availability-content {
    padding-block: 0 4px !important;
}

.sepp-availability-legend {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 4px 14px;
    padding: 3px 0 9px;
    color: #38454e;
    font-size: 0.75rem;
}

.sepp-availability-mark {
    display: inline-grid;
    width: 1.15rem;
    place-items: center;
    border-radius: 3px;
    background: #edf0f2;
    color: #38454e;
}

.sepp-availability-mark--open {
    background: #e2f2e9;
    color: #205738;
}

.sepp-availability-table {
    width: 100%;
    table-layout: fixed;
    border-spacing: 0;
    font-size: 0.8125rem;
    line-height: 1.2;
}

.sepp-availability-time-column {
    width: 116px;
}

.sepp-availability-table th,
.sepp-availability-table td {
    padding: 2px;
}

.sepp-availability-table th:first-child {
    text-align: left;
    padding-inline: 5px;
}

.sepp-availability-table thead {
    position: sticky;
    top: 0;
    z-index: 1;
    background: rgb(var(--v-theme-surface));
    box-shadow: 0 1px #d5dedf;
}

.sepp-availability-table tbody th,
.sepp-availability-table tbody td {
    border-bottom: 1px solid #e8eded;
}

.sepp-availability-day,
.sepp-availability-slot {
    display: flex;
    width: 100%;
    min-height: 27px;
    align-items: center;
    justify-content: center;
    border-radius: 4px;
    text-align: center;
}

.sepp-availability-day {
    min-height: 36px;
    gap: 4px;
    border: 1px solid #d5dedf;
    background: #f5f8f8;
    color: #253544;
    font-weight: 600;
}

.sepp-day-short {
    display: none;
}

.sepp-availability-slot {
    flex-direction: column;
    padding: 2px;
    background: #edf0f2;
    color: #38454e;
}

.sepp-availability-slot--open {
    background: #e2f2e9;
    color: #205738;
}

.sepp-availability-slot strong {
    font-size: 0.9375rem;
}

.sepp-availability-period {
    display: inline-block;
    min-width: 1.65rem;
    font-variant-numeric: tabular-nums;
}

.sepp-availability-time,
.sepp-availability-range {
    font-size: 0.75rem;
    font-variant-numeric: tabular-nums;
    font-weight: 400;
}

.sepp-availability-range {
    max-width: 100%;
}

.sepp-availability-empty {
    display: block;
    color: #5b686e;
    text-align: center;
}

.sepp-availability-day:hover:not(:disabled),
.sepp-availability-slot:hover:not(:disabled) {
    box-shadow: inset 0 0 0 1px currentColor;
}

.sepp-availability-day:focus-visible,
.sepp-availability-slot:focus-visible {
    outline: 2px solid #00606a;
    outline-offset: 0;
}

.sepp-availability-day:disabled,
.sepp-availability-slot:disabled {
    opacity: 0.65;
}

.sepp-visually-hidden {
    position: absolute;
    clip-path: inset(50%);
}

@media (max-width: 720px) {
    .sepp-availability-content {
        padding-inline: 10px !important;
    }

    .sepp-availability-time-column {
        width: 76px;
    }

    .sepp-availability-time {
        display: block;
        font-size: 0.71875rem;
        letter-spacing: -0.015em;
    }

    .sepp-day-full {
        display: none;
    }

    .sepp-day-short {
        display: inline;
    }

    .sepp-availability-day {
        flex-direction: column;
        gap: 0;
        min-height: 39px;
    }

    .sepp-availability-slot {
        min-height: 34px;
    }

    .sepp-availability-range {
        line-height: 1.15;
    }

    .sepp-availability-range span {
        white-space: nowrap;
    }
}
</style>
