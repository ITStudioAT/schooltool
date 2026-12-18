export const teachingPreviewView = 'lehr-seite'
export const teachingPreviewTarget = `/admin?view=${teachingPreviewView}`

const teachingSectionTitles = {
    'teaching-search': 'Suche',
    'teaching-curricula': 'Curricula',
    'teaching-reports': 'Auswertungen',
    'teaching-settings': 'Einstellungen',
    'teaching-administration': 'Admin',
    'teaching-tools-multiple-choice': 'Multiple Choice',
}

export function resolveAdminTileSurface(route, showTeachingPreview) {
    const path = route.path.replace(/\/+$/, '')
    if (path === '/admin') {
        if (showTeachingPreview && route.query.view === teachingPreviewView) return teachingPreviewView
        return ['overview', 'home'].includes(route.query.view) ? 'overview' : 'home'
    }

    if (path === '/admin/profile') return 'profile'
    if (path === '/admin/helpers') return 'helpers'
    if (path === '/admin/teaching-tools/multiple-choice') return 'teaching-tools-multiple-choice'
    if (path === '/admin/students-timetables' || path.startsWith('/admin/students-timetables/')) return 'sepp'

    if (route.meta?.teachingWorkspace) {
        if (path === '/admin/teaching') {
            if (route.query.course) return 'teaching-course'
            if (!route.query.panel || route.query.panel === 'table') return 'teaching-table'
        }
        const section = `teaching-${route.params?.section}`
        if (!route.query.course && Object.hasOwn(teachingSectionTitles, section)) return section
    }

    return null
}

export function adminTileSurfaceTitle(surface) {
    if (surface === 'home') return 'Home'
    if (surface === teachingPreviewView) return 'Lehr-Seite'
    if (surface === 'teaching-table' || surface === 'teaching-course') return 'Unterricht'
    if (surface === 'overview') return 'Übersicht'
    if (surface === 'profile') return 'Profil'
    if (surface === 'helpers') return 'Helpers'
    if (surface === 'sepp') return 'SEPP'
    return teachingSectionTitles[surface] || ''
}
