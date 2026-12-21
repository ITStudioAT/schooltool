import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { consumeHopperLoginHint, consumeHopperTeachingCourse } from '@/helpers/hopperLogin'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useSchoolStore } from '@/stores/admin/SchoolStore'
import { useNotificationStore } from '@/stores/spa/NotificationStore'

const target = { email: 'ziel@example.test', school_id: 17, school_label: 'Zielschule' }
const reauthentication = { reauthentication_required: true, redirect: '/admin/login', login_hint: target }

beforeEach(() => {
    setActivePinia(createPinia())
    window.sessionStorage.clear()
    vi.spyOn(window.location, 'assign').mockImplementation(() => {})
})

afterEach(() => {
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
})

it('loads the public school options without sending an email address', async () => {
    const schools = [{ id: 17, long_name: 'Zielschule' }]
    const get = vi.fn().mockResolvedValue({ data: { data: schools } })
    vi.stubGlobal('axios', { get })

    expect(await useSchoolStore().loadHopperEnrollmentSchools()).toEqual(schools)
    expect(get).toHaveBeenCalledExactlyOnceWith('/api/admin/hopper_accounts/schools')
})

it.each([
    ['link', '/api/admin/hopper_accounts', { email: target.email, school_id: target.school_id }],
    ['switch', '/api/admin/hopper_accounts/switch', { target_user_id: 37 }],
] as const)('opens a normal login after pending %s without reporting success', async (action, endpoint, payload) => {
    const data = { ...reauthentication, login_hint: { ...target, password: 'never persist', code: '000000' } }
    const post = vi.fn().mockResolvedValue({ status: 202, data })
    vi.stubGlobal('axios', { post })
    const store = useSchoolStore()
    store.hopper_accounts = [{ id: 21 }]
    const result = action === 'link' ? await store.storeHopperAccount(payload) : await store.switchHopperAccount(37)

    expect(result).toBe(false)
    expect(post).toHaveBeenCalledExactlyOnceWith(endpoint, payload)
    expect(window.location.assign).toHaveBeenCalledExactlyOnceWith('/admin/login')
    expect(useNotificationStore().show).toBe(false)
    expect(useAdminStore().is_loading).toBe(0)
    expect(store.hopper_accounts).toEqual([{ id: 21 }])
    expect(window.sessionStorage.getItem('schooltool.hopper-login')).not.toMatch(/password|code|never persist/)
    expect(consumeHopperLoginHint()).toEqual(target)
    expect(consumeHopperLoginHint()).toBeNull()
})

it('retains the existing success flow for completed links and fast switches', async () => {
    const accounts = [{ id: 37 }]
    const post = vi.fn().mockResolvedValueOnce({ status: 200, data: { data: accounts } }).mockResolvedValueOnce({ status: 204 })
    vi.stubGlobal('axios', { post })
    const store = useSchoolStore()

    expect(await store.storeHopperAccount({ email: target.email, school_id: target.school_id })).toBe(true)
    expect(store.hopper_accounts).toEqual(accounts)
    expect(await store.switchHopperAccount(37)).toBe(true)
    expect(useNotificationStore().message).toBe('Konto gewechselt.')
    expect(window.location.assign).not.toHaveBeenCalled()
    expect(consumeHopperLoginHint()).toBeNull()
})

it('opens the selected course after a completed switch', async () => {
    const post = vi.fn().mockResolvedValue({ status: 204 })
    vi.stubGlobal('axios', { post })

    expect(await useSchoolStore().switchHopperAccount(37, { schoolId: 17, courseId: 18 })).toBe(true)
    expect(post).toHaveBeenCalledExactlyOnceWith('/api/admin/hopper_accounts/switch', { target_user_id: 37 })
    expect(window.location.assign).toHaveBeenCalledExactlyOnceWith('/admin/teaching?panel=table&course=18')
})

it.each([
    { id: 37, schoolId: 17, destination: '/admin/teaching?panel=table&course=18' },
    { id: 38, schoolId: 17, destination: null },
    { id: 37, schoolId: 19, destination: null },
])('resumes the course only for the authenticated target ($id, $schoolId)', async ({ id, schoolId, destination }) => {
    vi.stubGlobal('axios', { post: vi.fn().mockResolvedValue({ status: 202, data: reauthentication }) })

    expect(await useSchoolStore().switchHopperAccount(37, { schoolId: 17, courseId: 18 })).toBe(false)
    expect(window.location.assign).toHaveBeenCalledExactlyOnceWith('/admin/login')
    const config = { user: { id }, selected_school: { id: schoolId } }
    expect(consumeHopperTeachingCourse(config)).toBe(destination)
    expect(consumeHopperTeachingCourse(config)).toBeNull()
})

it('discards hints attached to a foreign redirect and opens the local login', async () => {
    vi.stubGlobal('axios', { post: vi.fn().mockResolvedValue({ status: 202, data: { ...reauthentication, redirect: '//external.example/admin/login' } }) })

    expect(await useSchoolStore().switchHopperAccount(37)).toBe(false)
    expect(window.location.assign).toHaveBeenCalledExactlyOnceWith('/admin/login')
    expect(consumeHopperLoginHint()).toBeNull()
})
