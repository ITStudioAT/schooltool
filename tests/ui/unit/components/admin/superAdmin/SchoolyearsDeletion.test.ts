import { describe, expect, it, vi } from 'vitest'
import Schoolyears from '@/pages/admin/superAdmin/components/Schoolyears.vue'

describe('Schoolyear deletion in the school settings', () => {
    it('reviews the exact selection before applying it as a batch', async () => {
        const { methods } = Schoolyears as any
        const years = [{ id: 8, name: '2022/23', blocked: null }, { id: 12, name: '2024/25', blocked: null }]
        const previewDeletion = vi.fn().mockResolvedValue({ years, preview: 'signed-preview' })
        const deleteSelection = vi.fn().mockResolvedValue(true)
        const indexPaginate = vi.fn().mockResolvedValue(true)
        const context = {
            config: { selected_school: { id: 4 } },
            selected_schoolyears: [8, 12],
            schoolyearStore: { previewDeletion, deleteSelection, indexPaginate },
            canDeleteSelection: true,
            abort: vi.fn(),
        }

        await methods.deleteSchoolyear.call(context)
        expect(previewDeletion).toHaveBeenCalledWith({ school_id: 4, ids: [8, 12] })
        expect(deleteSelection).not.toHaveBeenCalled()
        await methods.openDeleteConfirmation.call(context)
        expect(context).toHaveProperty('delete_confirmation_open', true)

        context.selected_schoolyears = [28]
        await methods.doDeleteSchoolyears.call(context)
        expect(deleteSelection).toHaveBeenCalledExactlyOnceWith({ school_id: 4, ids: [8, 12], preview: 'signed-preview' })
        expect(indexPaginate).toHaveBeenCalledOnce()
    })

    it('keeps deletion unavailable while any selected year is still in use', () => {
        const { computed, methods } = Schoolyears as any
        const preview = { years: [{ id: 8, blocked: null }, { id: 12, blocked: 'Im Einsatz' }] }
        const canDeleteSelection = computed.canDeleteSelection.call({ deletion_preview: preview })
        const context = { canDeleteSelection, delete_confirmation_open: false }

        methods.openDeleteConfirmation.call(context)
        expect(context.delete_confirmation_open).toBe(false)
    })
})
