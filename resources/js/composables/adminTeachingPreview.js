export const teachingPreviewView = 'lehr-seite'
export const teachingPreviewTarget = `/admin?view=${teachingPreviewView}`

const teachingSectionTitles = {
    'teaching-search': 'Suche',
    'teaching-curricula': 'Curricula',
    'teaching-datensicherung': 'Datensicherung',
    'teaching-settings': 'Einstellungen',
    'teaching-administration': 'Admin',
}

export function resolveAdminTileSurface(route, showTeachingPreview) {
    const path = route.path.replace(/\/+$/, '')
    if (path === '/admin') {
        if (showTeachingPreview && route.query.view === teachingPreviewView) return teachingPreviewView
        return ['overview', 'home'].includes(route.query.view) ? 'overview' : 'home'
    }

    if (route.meta?.teachingWorkspace && !route.query.course) {
        if (path === '/admin/teaching' && (!route.query.panel || route.query.panel === 'table')) return 'teaching-table'
        const section = `teaching-${route.params?.section}`
        if (Object.hasOwn(teachingSectionTitles, section)) return section
    }

    return null
}

export function adminTileSurfaceTitle(surface) {
    if (surface === 'home') return 'Home'
    if (surface === teachingPreviewView) return 'Lehr-Seite'
    if (surface === 'teaching-table') return 'Unterricht'
    if (surface === 'overview') return 'Übersicht'
    return teachingSectionTitles[surface] || ''
}
