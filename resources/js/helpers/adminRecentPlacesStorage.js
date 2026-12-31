import { teachingPreviewView } from '@/composables/adminTeachingPreview'

const storageKey = 'schooltool.admin.recent-places'
const homeViews = ['overview', 'home', teachingPreviewView]

export function adminRecentStorageTarget(route) {
    const path = route.path.replace(/\/+$/, '')
    const view = route.query.view
    if (path === '/admin' && homeViews.includes(view)) return `/admin?view=${view}`

    return adminRecentPanelTitle(route) ? `${path}?panel=${route.query.panel}` : path
}

export function adminRecentPanelTitle(route) {
    const { panel } = route.query
    const panels = route.meta.recentPanels

    return typeof panel === 'string' && panels && Object.hasOwn(panels, panel) ? panels[panel] : ''
}

export function loadAdminRecentTargets(scope) {
    if (!scope) return []

    try {
        const stored = JSON.parse(window.sessionStorage.getItem(storageKey))

        if (stored?.scope !== scope || !Array.isArray(stored.targets)) return []

        return stored.targets.filter(isAdminTarget).slice(0, 4)
    } catch {
        return []
    }
}

export function saveAdminRecentTargets(scope, targets) {
    if (!scope) return

    try {
        window.sessionStorage.setItem(storageKey, JSON.stringify({ scope, targets }))
    } catch {
        // The in-memory history still works when browser storage is unavailable.
    }
}

export function clearAdminRecentTargets() {
    try {
        window.sessionStorage.removeItem(storageKey)
    } catch {
        // No stored history is accessible.
    }
}

function isAdminTarget(target) {
    return typeof target === 'string' && (
        /^\/admin(?:\/[^?#\\]*)?(?:\?panel=[a-z-]+)?$/.test(target)
        || homeViews.some(view => target === `/admin?view=${view}`)
    )
}
