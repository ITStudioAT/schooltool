import roomPlans from './networkRoomPlanCatalog.json'

const editors = import.meta.glob('./Network*Plan.vue', { eager: true, import: 'default' })

export function networkRoomPlanEditor(id) {
    const plan = roomPlans.find(entry => entry.id === id)
    return plan ? editors[`./${plan.editor}.vue`] : undefined
}
