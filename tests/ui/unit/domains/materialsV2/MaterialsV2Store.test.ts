import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import axios from 'axios'
import { useMaterialsV2Store } from '@/stores/admin/materialsV2/MaterialsV2Store'

vi.mock('axios', () => ({
    default: {
        get: vi.fn(),
    },
}))

function deferredResponse() {
    let resolve = (_value: unknown) => {}
    const promise = new Promise((promiseResolve) => {
        resolve = promiseResolve
    })

    return {
        promise,
        resolve,
    }
}

describe('MaterialsV2Store', () => {
    beforeEach(() => {
        setActivePinia(createPinia())
        vi.clearAllMocks()
    })

    it('loads paginated items into shared page state', async () => {
        vi.mocked(axios.get).mockResolvedValue({
            data: {
                data: [{ id: 17, title: 'Arbeitsblatt' }],
                meta: { total: 1, current_page: 2, last_page: 3 },
            },
        })
        const store = useMaterialsV2Store()

        await store.loadItems({
            search: ' Arbeit ',
            category: 'Biologie',
            page: 2,
        })

        expect(axios.get).toHaveBeenCalledWith('/api/admin/materials-v2/items', {
            params: {
                search: 'Arbeit',
                category: 'Biologie',
                page: 2,
                per_page: 18,
            },
        })
        expect(store.items).toEqual([{ id: 17, title: 'Arbeitsblatt' }])
        expect(store.meta.last_page).toBe(3)
        expect(store.loadError).toBe('')
    })

    it('loads cluster summaries and forwards a cluster filter', async () => {
        vi.mocked(axios.get)
            .mockResolvedValueOnce({
                data: {
                    categories: ['Notizen'],
                    category_details: [{ name: 'Notizen', items_count: 1 }],
                    cluster_details: [{ id: 9, name: 'Planung', items_count: 1 }],
                    max_file_upload_size_kb: 10240,
                },
            })
            .mockResolvedValueOnce({
                data: {
                    data: [{ id: 17, title: 'Notiz' }],
                    meta: { total: 1, current_page: 1, last_page: 1 },
                },
            })
        const store = useMaterialsV2Store()

        await store.loadConfig()
        await store.loadItems({ clusterId: 9 })

        expect(store.clusterDetails).toEqual([{ id: 9, name: 'Planung', items_count: 1 }])
        expect(store.maxUploadSizeKb).toBe(10240)
        expect(axios.get).toHaveBeenLastCalledWith('/api/admin/materials-v2/items', {
            params: {
                search: undefined,
                category: undefined,
                cluster_id: 9,
                page: 1,
                per_page: 18,
            },
        })
    })

    it('loads all calendar pages into one visible range', async () => {
        vi.mocked(axios.get)
            .mockResolvedValueOnce({
                data: {
                    data: [{ id: 1 }],
                    meta: { total: 2, current_page: 1, last_page: 2 },
                },
            })
            .mockResolvedValueOnce({
                data: {
                    data: [{ id: 2 }],
                    meta: { total: 2, current_page: 2, last_page: 2 },
                },
            })
        const store = useMaterialsV2Store()

        await store.loadItems({
            category: 'Termine',
            calendarRange: {
                start: '2026-09-01',
                end: '2026-09-30',
            },
            reminderCategory: 'Termine',
        })

        expect(store.items.map((item) => item.id)).toEqual([1, 2])
        expect(store.meta).toEqual({ total: 2, current_page: 1, last_page: 1 })
    })

    it('paginates appointments and to-dos independently under the same source scope', async () => {
        vi.mocked(axios.get)
            .mockResolvedValueOnce({ data: { data: [{ id: 21 }], meta: { current_page: 2, last_page: 3 } } })
            .mockResolvedValueOnce({ data: { data: [{ id: 32 }], meta: { current_page: 3, last_page: 4 } } })
        const store = useMaterialsV2Store()

        await store.loadItems({
            splitReminders: true, systemCategory: 'Termine', sourceSchoolId: 7, search: 'Probe', page: 2, todoPage: 3,
        })

        expect(axios.get).toHaveBeenNthCalledWith(1, '/api/admin/materials-v2/items', {
            params: expect.objectContaining({ reminder_kind: 'appointment', page: 2, search: 'Probe', source_school_id: 7 }),
        })
        expect(axios.get).toHaveBeenNthCalledWith(2, '/api/admin/materials-v2/items', {
            params: expect.objectContaining({ reminder_kind: 'todo', page: 3, search: 'Probe', source_school_id: 7 }),
        })
        expect(store.items).toEqual([{ id: 21 }])
        expect(store.meta.current_page).toBe(2)
        expect(store.todos).toEqual([{ id: 32 }])
        expect(store.todoMeta.current_page).toBe(3)
    })

    it('keeps the latest item response when concurrent requests resolve out of order', async () => {
        const olderResponse = deferredResponse()
        const newerResponse = deferredResponse()
        vi.mocked(axios.get)
            .mockReturnValueOnce(olderResponse.promise)
            .mockReturnValueOnce(newerResponse.promise)
        const store = useMaterialsV2Store()

        const olderRequest = store.loadItems({ search: 'alt' })
        const newerRequest = store.loadItems({ search: 'neu' })

        newerResponse.resolve({
            data: {
                data: [{ id: 2, title: 'Neues Ergebnis' }],
                meta: { total: 1, current_page: 1, last_page: 1 },
            },
        })
        await newerRequest

        olderResponse.resolve({
            data: {
                data: [{ id: 1, title: 'Altes Ergebnis' }],
                meta: { total: 1, current_page: 1, last_page: 1 },
            },
        })
        await olderRequest

        expect(store.items).toEqual([{ id: 2, title: 'Neues Ergebnis' }])
        expect(store.loading).toBe(false)
        expect(store.loadError).toBe('')
    })

    it('clears stale items and defines the error state when the current request fails', async () => {
        vi.mocked(axios.get)
            .mockResolvedValueOnce({
                data: {
                    data: [{ id: 1, title: 'Nicht mehr aktuell' }],
                    meta: { total: 1, current_page: 1, last_page: 1 },
                },
            })
            .mockRejectedValueOnce({
                response: {
                    data: {
                        message: 'Suche nicht verfügbar.',
                    },
                },
            })
        const store = useMaterialsV2Store()

        await store.loadItems()
        await store.loadItems({ search: 'neu' })

        expect(store.items).toEqual([])
        expect(store.meta).toEqual({ total: 0, current_page: 1, last_page: 1 })
        expect(store.loadError).toBe('Suche nicht verfügbar.')
        expect(store.loading).toBe(false)
    })

    it('invalidates pending requests and clears page-scoped state on reset', async () => {
        const pendingResponse = deferredResponse()
        vi.mocked(axios.get).mockReturnValueOnce(pendingResponse.promise)
        const store = useMaterialsV2Store()
        store.items = [{ id: 1, title: 'Vorheriges Ergebnis' }]
        store.maxUploadSizeKb = 10240

        const pendingRequest = store.loadItems()
        store.resetPage()
        pendingResponse.resolve({
            data: {
                data: [{ id: 2, title: 'Verspätetes Ergebnis' }],
                meta: { total: 1, current_page: 1, last_page: 1 },
            },
        })
        await pendingRequest

        expect(store.items).toEqual([])
        expect(store.categoryDetails).toEqual([])
        expect(store.clusterDetails).toEqual([])
        expect(store.maxUploadSizeKb).toBe(20480)
        expect(store.meta).toEqual({ total: 0, current_page: 1, last_page: 1 })
        expect(store.loading).toBe(false)
        expect(store.loadError).toBe('')
    })
})
