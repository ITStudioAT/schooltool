import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useMaterialSettingsStore } from '@/stores/admin/materialsV2/MaterialSettingsStore'

vi.mock('@/stores/spa/NotificationStore', () => ({
    useNotificationStore: () => ({
        notify: vi.fn(),
    }),
}))

describe('Material card store snapshots', () => {
    beforeEach(() => {
        setActivePinia(createPinia())
        globalThis.axios = {
            get: vi.fn(),
        } as never
    })

    it('fetches both pages of cards for the shared settings', async () => {
        const store = useMaterialSettingsStore()
        vi.mocked(globalThis.axios.get).mockResolvedValueOnce({
            data: { data: [{ id: 1, title: 'Seite 1' }], meta: { current_page: 1, last_page: 2 } },
        } as never).mockResolvedValueOnce({
            data: {
                data: [
                    { id: 2, title: 'Seite 2' },
                ],
                meta: {
                    current_page: 2,
                    last_page: 2,
                },
            },
        } as never)

        const result = await store.fetchAllCardsPages({})

        expect(globalThis.axios.get).toHaveBeenCalledTimes(2)
        expect(globalThis.axios.get).toHaveBeenNthCalledWith(2, '/api/admin/materials-v2/settings/cards', {
            params: {
                page: 2,
            },
        })
        expect(result.cards.map((card) => card.id)).toEqual([1, 2])
        expect(result.meta).toEqual({
            current_page: 2,
            last_page: 2,
        })
    })

    it('uses the global loading counter for blocking snapshots by default', async () => {
        const store = useMaterialSettingsStore()
        const adminStore = useAdminStore()
        let resolveRequest: (value: unknown) => void = () => {}

        vi.mocked(globalThis.axios.get).mockReturnValueOnce(
            new Promise((resolve) => {
                resolveRequest = resolve
            }) as never,
        )

        const request = store.listAllCardsSnapshot({})

        expect(adminStore.is_loading).toBe(1)

        resolveRequest({
            data: {
                data: [],
                meta: {
                    current_page: 1,
                    last_page: 1,
                },
            },
        })

        await request

        expect(adminStore.is_loading).toBe(0)
    })

    it('can fetch background snapshots without showing the global loading overlay', async () => {
        const store = useMaterialSettingsStore()
        const adminStore = useAdminStore()
        let resolveRequest: (value: unknown) => void = () => {}

        vi.mocked(globalThis.axios.get).mockReturnValueOnce(
            new Promise((resolve) => {
                resolveRequest = resolve
            }) as never,
        )

        const request = store.listAllCardsSnapshot({}, { useGlobalLoading: false })

        expect(adminStore.is_loading).toBe(0)

        resolveRequest({
            data: {
                data: [],
                meta: {
                    current_page: 1,
                    last_page: 1,
                },
            },
        })

        await request

        expect(adminStore.is_loading).toBe(0)
    })
})
