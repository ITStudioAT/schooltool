const LOGIN_PATH = '/admin/login'
const STORAGE_KEY = 'schooltool.hopper-login'
const HINT_LIFETIME = 2 * 60 * 1000
const COURSE_STORAGE_KEY = 'schooltool.hopper-teaching-course'
const COURSE_LIFETIME = 10 * 60 * 1000

export function hopperTeachingCourseUrl(courseId) {
    return Number.isSafeInteger(courseId) && courseId > 0 ? `/admin/teaching?panel=table&course=${courseId}` : null
}

export function rememberHopperTeachingCourse(userId, { courseId, schoolId }) {
    try {
        window.sessionStorage.setItem(COURSE_STORAGE_KEY, JSON.stringify({
            userId, schoolId, courseId, expiresAt: Date.now() + COURSE_LIFETIME,
        }))
    } catch {
        // The account switch can still continue through login.
    }
}

export function consumeHopperTeachingCourse(config) {
    try {
        const storage = window.sessionStorage
        const value = storage.getItem(COURSE_STORAGE_KEY)
        if (!value) return null
        storage.removeItem(COURSE_STORAGE_KEY)
        const target = JSON.parse(value)
        if (target?.userId === Number(config?.user?.id) && target.schoolId === Number(config?.selected_school?.id)
            && Number.isSafeInteger(target.expiresAt) && target.expiresAt > Date.now()) {
            return hopperTeachingCourseUrl(target.courseId)
        }
    } catch {
        // A missing or unreadable course target leaves the normal admin landing page available.
    }
    return null
}

function normalizedLoginHint(hint) {
    const email = typeof hint?.email === 'string' ? hint.email.trim() : ''
    const schoolId = hint?.school_id
    if (email.length > 255 || !/^[^\s@]+@[^\s@]+$/.test(email) || !Number.isSafeInteger(schoolId) || schoolId < 1) return null

    const label = typeof hint.school_label === 'string' ? hint.school_label.trim().slice(0, 255) : ''
    return { email, school_id: schoolId, school_label: label || `Schule ${schoolId}` }
}

export function redirectToHopperLogin(response) {
    try {
        const storage = window.sessionStorage
        storage.removeItem(STORAGE_KEY)
        if (response?.reauthentication_required === true && typeof response.redirect === 'string') {
            const destination = new URL(response.redirect, window.location.origin)
            const hint = normalizedLoginHint(response.login_hint)
            if (destination.href === window.location.origin + LOGIN_PATH && hint) {
                storage.setItem(STORAGE_KEY, JSON.stringify({ ...hint, expires_at: Date.now() + HINT_LIFETIME }))
            }
        }
    } catch {
        // Login still works if browser storage is unavailable or the optional hint is invalid.
    }
    window.location.assign(LOGIN_PATH)
}

export function consumeHopperLoginHint() {
    try {
        const storage = window.sessionStorage
        const value = storage.getItem(STORAGE_KEY)
        storage.removeItem(STORAGE_KEY)
        const hint = JSON.parse(value ?? 'null')
        const now = Date.now()
        if (Number.isSafeInteger(hint?.expires_at) && hint.expires_at > now && hint.expires_at <= now + HINT_LIFETIME) {
            return normalizedLoginHint(hint)
        }
    } catch {
        // The regular login form needs no stored hint.
    }

    return null
}
