import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it, vi } from 'vitest'
import HomepageIndex from '@/pages/homepage/index/Index.vue'

describe('homepage index visibility', () => {
    describe.each([false, true])('restaurant selection with auth_check=%s', (authenticated) => {
        it.each([
            ['inactive', false, false, null],
            ['active', true, true, null],
            ['test_modus', true, true, 'Testmodus'],
            ['comming_soon', true, false, 'Demnächst verfügbar'],
        ])('applies %s to visibility and both restaurant entry actions', (status, visible, allowed, badge) => {
            const component = HomepageIndex as any
            const push = vi.fn()
            const notifyToolUnavailable = vi.fn()
            const context: Record<string, any> = {
                ...component.methods,
                config: { auth_check: authenticated, schoolLicences: [{ tool_key: 'Restaurant' }] },
                selected_login_school: { short_name: 'TEST' },
                toolStatuses: { Restaurant: 'active' },
                restaurantModuleStatus: status,
                $router: { push },
                notifyToolUnavailable,
            }
            context.licensedToolKeys = component.computed.licensedToolKeys.call(context)
            context.hasRestaurantHomepageAccess = component.computed.hasRestaurantHomepageAccess.call(context)
            context.canShowRestaurant = component.computed.canShowRestaurant.call(context)

            expect(context.canShowRestaurant).toBe(visible)
            expect(component.computed.isRestaurantDisabled.call(context)).toBe(!allowed)
            expect(component.computed.restaurantBadge.call(context)?.label ?? null).toBe(badge)

            component.methods.openToolForSchool.call(context, 'Restaurant')
            component.methods.openRestaurant.call(context)

            expect(push.mock.calls).toEqual(allowed ? [
                [{ path: '/homepage/restaurant', query: { school: 'TEST' } }],
                ['/homepage/restaurant'],
            ] : [])
            expect(notifyToolUnavailable).toHaveBeenCalledTimes(allowed ? 0 : 2)
        })
    })

    it.each([
        ['inactive', false, true, null],
        ['active', true, false, null],
        ['test_modus', true, false, 'Testmodus'],
        ['comming_soon', true, true, 'Demnächst verfügbar'],
    ])('applies the SEPP state %s to visibility, selection and labelling', (status, visible, disabled, badge) => {
        const component = HomepageIndex as any
        const context = {
            ...component.methods,
            licensedToolKeys: ['StudentsTimetables'],
            studentsTimetablesModuleStatus: status,
            studentsTimetablesStatus: 'active',
        }

        expect(component.computed.canShowStudentsTimetables.call(context)).toBe(visible)
        expect(component.computed.isStudentsTimetablesDisabled.call(context)).toBe(disabled)
        expect(component.computed.studentsTimetablesBadge.call(context)?.label ?? null).toBe(badge)
    })

    it('hides module cards when the user visibility flag is disabled', () => {
        const component = HomepageIndex as any

        function visibleCardKeys(status: string) {
            const context = {
                ...component.methods,
                licensedToolKeys: ['Anmeldetool', 'Lehrertool', 'Nachhilfetool', 'Restaurant'],
                registerModuleStatus: status,
                teachingModuleStatus: status,
                restaurantModuleStatus: status,
            }
            return component.computed.schoolToolCards.call({
                canShowRegister: component.computed.canShowRegister.call(context),
                canShowTeaching: component.computed.canShowTeaching.call(context),
                canShowRestaurant: component.computed.canShowRestaurant.call(context),
            }).map((card: { key: string }) => card.key)
        }

        expect(visibleCardKeys('inactive')).toEqual([])
        expect(visibleCardKeys('active')).toEqual(['Anmeldetool', 'Lehrertool', 'Restaurant'])
    })

    it('adds a contrast background for logos with bright details on transparent artwork', () => {
        const methods = (HomepageIndex as any).methods
        const darkPixels = new Uint8ClampedArray(40 * 4)
        for (let pixel = 0; pixel < 20; pixel++) {
            darkPixels[pixel * 4 + 3] = 255
        }
        const brightDetailPixels = darkPixels.slice()
        brightDetailPixels.set([255, 255, 255, 255], 0)
        let pixels = brightDetailPixels
        const context = { ...methods, homepageDesignEnabled: true, schoolLogos: {} }
        const event = { target: { naturalWidth: 8, naturalHeight: 5 } }
        const getContext = vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue({
            drawImage: vi.fn(),
            getImageData: () => ({ data: pixels }),
        } as unknown as CanvasRenderingContext2D)

        try {
            methods.analyzeSchoolLogo.call(context, event, 1)
            pixels = darkPixels
            methods.analyzeSchoolLogo.call(context, event, 2)

            expect(context.schoolLogos).toEqual({ 1: { wide: true, dark: true }, 2: { wide: true, dark: false } })
        } finally {
            getContext.mockRestore()
        }
    })

    it('resolves school logos from the shared logos directory', () => {
        const schoolLogoSrc = (HomepageIndex as any).methods.schoolLogoSrc
        const school = { short_name: 'CDGym', logo: 'logo_1.png' }

        expect(schoolLogoSrc.call({ homepageDesignEnabled: false }, school)).toBe('/storage/images/logos/logo_1.png')
        expect(schoolLogoSrc.call({ homepageDesignEnabled: true }, school)).toBe('/images/school-logo-cdgym-positive.png')
        expect(schoolLogoSrc.call({ homepageDesignEnabled: true }, { ...school, logo: 'school-logo.png' }))
            .toBe('/storage/images/logos/school-logo.png')
    })

    it('routes public apps to their app login pages so code login remains available', () => {
        const componentPath = resolve(process.cwd(), 'resources/js/pages/homepage/index/Index.vue')
        const source = readFileSync(componentPath, 'utf8')

        expect(source).toContain('const publicToolRoute = this.publicToolRoute(tool, school)')
        expect(source).toContain("Anmeldetool: '/homepage/register'")
        expect(source).not.toContain("Nachhilfetool: '/homepage/tutoring_overview'")
        expect(source).toContain("Lehrertool: '/homepage/student'")
        expect(source).toContain("Restaurant: '/homepage/restaurant'")
        expect(source).toContain('school: school.short_name')
    })
})
