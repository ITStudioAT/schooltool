export const teachingPreviewView = 'lehr-seite'
export const teachingPreviewTarget = `/admin?view=${teachingPreviewView}`

const teachingSectionTitles = {
    'teaching-search': 'Suche',
    'teaching-webuntis': 'WebUntis',
    'teaching-curricula': 'Curricula',
    'teaching-reports': 'Auswertungen',
    'teaching-settings': 'Einstellungen',
    'teaching-administration': 'Admin',
    'teaching-tools-home': 'Unterricht Tools',
    'teaching-tools-multiple-choice': 'Multiple Choice',
    'teaching-tools-tests': 'Tests',
    'teaching-tools-games': 'Spiele',
    'teaching-tools-explanations': 'Erklärungen',
}

const moduleSurfaceTitles = {
    tutoring: 'Nachhilfe-Tool',
    aba: 'ABA',
    games: 'Spiele',
    'register-system': 'Anmeldetool',
    restaurant: 'Restaurant',
    'restaurant-menu-plan': 'Restaurant · Menüplan',
}

export function resolveAdminTileSurface(route, showTeachingPreview) {
    const path = route.path.replace(/\/+$/, '')
    if (path === '/admin') {
        if (showTeachingPreview && route.query.view === teachingPreviewView) return teachingPreviewView
        return ['overview', 'home'].includes(route.query.view) ? 'overview' : 'home'
    }

    if (path === '/admin/profile') return 'profile'
    if (path === '/admin/helpers') return 'helpers'
    if (path === '/admin/teaching-tools') return 'teaching-tools-home'
    if (path.startsWith('/admin/teaching-tools/')) {
        const section = `teaching-tools-${path.split('/')[3]}`
        if (Object.hasOwn(teachingSectionTitles, section)) return section
    }
    if (path === '/admin/nachhilfe') return 'tutoring'
    if (path === '/admin/register_system' || path === '/admin/register_system/details') return 'register-system'
    if (path === '/admin/restaurant' || path.startsWith('/admin/restaurant/')) return 'restaurant'
    if (path === '/admin/menu-plans') return 'restaurant-menu-plan'
    if (path === '/admin/aba' || path.startsWith('/admin/aba/details/')) return 'aba'
    if (path === '/admin/spiele' || path.startsWith('/admin/spiele/')) return 'games'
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
    return teachingSectionTitles[surface] || moduleSurfaceTitles[surface] || ''
}
