import { onActivated, onBeforeUnmount, onDeactivated, onMounted } from 'vue'

export function useGameActivity(onChange) {
    let active = false
    let visible

    function sync() {
        const next = active && !document.hidden
        if (next === visible) return
        visible = next
        onChange(next)
    }

    function activate() {
        active = true
        document.addEventListener('visibilitychange', sync)
        sync()
    }

    function deactivate() {
        active = false
        document.removeEventListener('visibilitychange', sync)
        sync()
    }

    onMounted(activate)
    onActivated(activate)
    onDeactivated(deactivate)
    onBeforeUnmount(deactivate)
}
