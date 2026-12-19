import { describe, expect, it } from 'vitest'
import { sessionNavigationTarget } from '@/helpers/sessionNavigation'

const origin = 'http://localhost:8000'

function apiError(status: number, headers: Record<string, string> = { 'x-schooltool-login-required': '1' }, redirect?: string) {
    return { response: { status, headers, config: { url: '/api/admin/config' }, data: { redirect } } }
}

describe('session navigation', () => {
    it.each([
        ['/admin', '/admin/login'],
        ['/admin/teaching/settings', '/admin/login'],
        ['/student/overview', '/'],
        ['/students-timetables/overview', '/'],
        ['/admin/login', null],
        ['/admin/unknown_password', null],
        ['/homepage/students-timetables', null],
        ['/student', null],
        ['/', null],
    ])('selects the entry based on the visible page %s', (pathname, target) => {
        expect(sessionNavigationTarget(apiError(401), { origin, pathname })).toBe(target)
    })

    it('keeps credential errors, refusals and ordinary conflicts in place', () => {
        const location = { origin, pathname: '/student/overview' }
        expect(sessionNavigationTarget(apiError(401, {}), location)).toBeNull()
        expect(sessionNavigationTarget(apiError(403), location)).toBeNull()
        expect(sessionNavigationTarget(apiError(409, {}, '/admin'), location)).toBeNull()
    })

    it('leaves the public SEPP page for the original admin destination after server-side expiry', () => {
        const location = { origin, pathname: '/homepage/students-timetables' }
        const headers = { 'x-schooltool-impersonation-ended': '1' }
        const destination = '/admin/settings?panel=users#accounts'
        expect(sessionNavigationTarget(apiError(409, headers, destination), location)).toBe(destination)
        expect(sessionNavigationTarget(apiError(409, headers, '//example.test/admin'), location)).toBeNull()
    })
})
