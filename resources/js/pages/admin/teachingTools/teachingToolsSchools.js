import { computed, inject } from 'vue'

export const teachingToolsSchoolsKey = Symbol('teachingToolsSchools')

export function useTeachingToolsSchools() {
    return inject(teachingToolsSchoolsKey, {
        scope: computed(() => ({ query: null, selectedSchools: [], targetSchools: [], showNames: false })),
        schoolName: () => '',
        lockSchoolFilter: () => {},
    })
}
