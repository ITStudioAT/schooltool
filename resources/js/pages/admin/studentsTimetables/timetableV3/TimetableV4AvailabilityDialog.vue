<template>
    <v-dialog v-model="open" max-width="960" scrollable aria-labelledby="sepp-availability-title">
        <v-card rounded="xl">
            <v-card-title id="sepp-availability-title">Freie Zeiten</v-card-title>
            <v-card-text>
                <p class="mb-4">Unterricht darf in buchbaren Zeiten stattfinden. Änderungen gelten für diesen Planungsstand.</p>
                <div class="sepp-availability-grid">
                    <section v-for="day in weekdays" :key="day.number" class="sepp-availability-day" :aria-label="day.name">
                        <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
                            <h3>{{ day.name }}</h3>
                            <v-btn
                                variant="outlined"
                                min-height="44"
                                class="text-none"
                                :disabled="saving"
                                :aria-label="`${day.name}: ${dayBlocked(day.number) ? 'ganzen Tag freigeben' : 'ganzen Tag sperren'}`"
                                @click="toggleDay(day.number)">
                                {{ dayBlocked(day.number) ? 'Tag freigeben' : 'Tag sperren' }}
                            </v-btn>
                        </div>
                        <p v-if="hours(day.number).length === 0" class="my-2 text-body-2">Keine Stunden im Zeitraster.</p>
                        <button
                            v-for="hour in hours(day.number)"
                            :key="hour"
                            type="button"
                            class="sepp-availability-slot"
                            :class="{ 'sepp-availability-slot--open': slotOpen(day.number, hour) }"
                            :aria-label="`${day.name}, ${hour}. Stunde, ${timeLabel(day.number, hour)}`"
                            :aria-pressed="slotOpen(day.number, hour)"
                            :disabled="saving"
                            @click="toggleSlot(day.number, hour)">
                            <span>{{ hour }}. Stunde <small>{{ timeLabel(day.number, hour) }}</small></span>
                            <strong>{{ slotOpen(day.number, hour) ? 'Buchbar' : 'Gesperrt' }}</strong>
                        </button>
                    </section>
                </div>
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
import { ref, watch } from 'vue'

const open = defineModel({ type: Boolean, required: true })
const props = defineProps({
    availability: { type: Object, required: true },
    saving: { type: Boolean, default: false },
    error: { type: String, default: '' },
})
const emit = defineEmits(['save'])

const weekdays = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag']
    .map((name, index) => ({ name, number: index + 1 }))
const closedDays = ref(new Set())
const closedSlots = ref(new Set())

watch(open, (isOpen) => {
    if (!isOpen) return

    closedDays.value = new Set(props.availability.settings.closed_days)
    closedSlots.value = new Set(props.availability.settings.closed_slots)
}, { immediate: true })

function hours(day) {
    return Object.keys(props.availability.grid[day] ?? {}).map(Number)
}

function timeLabel(day, hour) {
    return props.availability.grid[day][hour]
        .map(({ from, until }) => `${from.slice(0, 5)}–${until.slice(0, 5)}`)
        .join(', ')
}

function slotOpen(day, hour) {
    return !closedDays.value.has(day) && !closedSlots.value.has(`${day}-${hour}`)
}

function dayBlocked(day) {
    const dayHours = hours(day)

    return closedDays.value.has(day) || (dayHours.length > 0 && dayHours.every((hour) => !slotOpen(day, hour)))
}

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
.sepp-availability-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 240px), 1fr));
    gap: 12px;
    align-items: start;
}

.sepp-availability-day {
    border: 1px solid #d5dedf;
    border-radius: 12px;
    padding: 12px;
}

.sepp-availability-slot {
    display: flex;
    width: 100%;
    min-height: 44px;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    padding: 6px 9px;
    margin-top: 6px;
    border-radius: 6px;
    background: #edf0f2;
    color: #38454e;
    text-align: left;
}

.sepp-availability-slot--open {
    background: #def2e5;
    color: #205738;
}

.sepp-availability-slot small {
    display: block;
}

.sepp-availability-slot:focus-visible {
    outline: 3px solid #205738;
    outline-offset: 2px;
}
</style>
