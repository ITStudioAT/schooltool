import roomPlans from './networkRoomPlanCatalog.json'

export const networkTestsPath = '/admin/teaching-tools/tests/networks'
export const networkTasksPath = `${networkTestsPath}/tasks`
export const networkBuildPath = '/admin/teaching-tools/tests/networks/build-network'
export const networkQuestionsPath = `${networkTestsPath}/questions`
export const networkDeviceQuestionsPath = '/admin/teaching-tools/tests/networks/device-questions'
export const networkAdditionalQuestionsPath = '/admin/teaching-tools/tests/networks/additional-questions'
export const networkRoomPlanNumbers = roomPlans.map(plan => plan.id)

export function networkRoomPlanPath(planNumber) {
    return `${networkBuildPath}/room-plan/${planNumber}`
}
