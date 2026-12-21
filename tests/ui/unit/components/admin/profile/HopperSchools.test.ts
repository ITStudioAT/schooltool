import { describe, expect, it, vi } from 'vitest'
import HopperSchools from '@/pages/admin/profile/components/HopperSchools.vue'

describe('HopperSchools', () => {
    it('starts linking with the account identity alone and leaves pending confirmation open', async () => {
        const storeHopperAccount = vi.fn()
            .mockImplementationOnce(async (_target, requireConfirmation) => {
                requireConfirmation()
                return false
            })
            .mockResolvedValueOnce(false)
        const cancelAddForm = vi.fn()
        const ctx = {
            schoolStore: { storeHopperAccount },
            cancelAddForm,
            targetSchoolId: 23,
            email: ' ziel@example.test ',
            saving: false,
            linkConfirmationOpen: false,
            submitLink: (HopperSchools as any).methods.submitLink,
        }

        await (HopperSchools as any).methods.saveAccount.call(ctx)

        expect(ctx.linkConfirmationOpen).toBe(true)
        await ctx.submitLink()
        expect(storeHopperAccount).toHaveBeenCalledTimes(2)
        for (const [payload] of storeHopperAccount.mock.calls) {
            expect(payload).toEqual({ school_id: 23, email: 'ziel@example.test' })
        }
        expect(cancelAddForm).not.toHaveBeenCalled()
        expect(ctx.saving).toBe(false)
    })

    it('opens the institutional directory without submitting any person search', async () => {
        const loadHopperEnrollmentSchools = vi.fn().mockResolvedValue([{ id: 2, long_name: 'Schule' }])
        const ctx = { schoolStore: { loadHopperEnrollmentSchools }, currentUserEmail: 'own@example.test' }

        await (HopperSchools as any).methods.openAddForm.call(ctx)

        expect(loadHopperEnrollmentSchools).toHaveBeenCalledExactlyOnceWith()
        expect(ctx).toMatchObject({ show_add_form: true, email: 'own@example.test', selected_school_id: null })
    })

    it('accepts a known school number outside the public directory', () => {
        const targetSchoolId = (HopperSchools as any).computed.targetSchoolId

        expect(targetSchoolId.call({ use_manual_school: true, manual_school_id: ' 23 ' })).toBe(23)
        expect(targetSchoolId.call({ use_manual_school: true, manual_school_id: '12a' })).toBeNull()
    })

    it('redirects to a full page reload after switching accounts', async () => {
        const switchHopperAccount = vi.fn().mockResolvedValue(true)
        const nextConfig = { capabilities: { teaching: true } }
        const loadConfig = vi.fn().mockResolvedValue(nextConfig)
        const nextTick = vi.fn().mockResolvedValue(undefined)
        const redirectToPostHopTarget = vi.fn()

        await (HopperSchools as any).methods.switchAccount.call(
            {
                schoolStore: { switchHopperAccount },
                adminStore: { loadConfig },
                $route: { fullPath: '/admin/teaching' },
                $nextTick: nextTick,
                redirectToPostHopTarget,
            },
            { id: 17 },
        )

        expect(switchHopperAccount).toHaveBeenCalledWith(17)
        expect(loadConfig).toHaveBeenCalledWith({ navigationOnly: true })
        expect(nextTick).not.toHaveBeenCalled()
        expect(redirectToPostHopTarget).toHaveBeenCalledWith('/admin/teaching', nextConfig)
    })

    it('falls back to the dashboard when the preserved route is no longer allowed', () => {
        const result = (HopperSchools as any).methods.resolvePostHopTarget.call(
            {
                $router: {
                    resolve: vi.fn().mockReturnValue({ path: '/admin/teaching' }),
                },
                adminStore: {
                    config: {
                        capabilities: {
                            teaching: false,
                        },
                    },
                },
            },
            '/admin/teaching',
        )

        expect(result).toBe('/admin')
    })
})
