import { readonly, ref } from 'vue'

const storageKey = 'schooltool:spiele:ton'

function readPreference() {
    try {
        return window.localStorage.getItem(storageKey) !== 'off'
    } catch {
        return true
    }
}

const enabled = ref(readPreference())

export const gameSoundEnabled = readonly(enabled)

export function toggleGameSound() {
    enabled.value = !enabled.value
    try {
        window.localStorage.setItem(storageKey, enabled.value ? 'on' : 'off')
    } catch {
        // The current page can still honor the preference.
    }
}
