export const SEPP_WEEKS_PATH = '/admin/students-timetables/weeks'
export const SEPP_WEEKS_ROLES = ['super_admin', 'studentstimetables_admin']

export function canAccessSeppWeeks(config) {
    return config?.admin_tile_navigation_enabled === true
        && Array.isArray(config.roles)
        && SEPP_WEEKS_ROLES.some(role => config.roles.includes(role))
}
