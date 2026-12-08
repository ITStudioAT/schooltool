import { defineStore } from 'pinia'
import axios from 'axios'
import { materialsV2Api } from '@/domains/materialsV2/api'
import { isDefaultCategory } from '@/domains/materialsV2/presentation'

function emptyPage(total = 0) {
    return { total, current_page: 1, last_page: 1 }
}

export const useMaterialsV2Store = defineStore('AdminMaterialsV2Store', {
    state: () => ({
        items: [],
        todos: [],
        todoMeta: emptyPage(),
        categoryDetails: [],
        customCategoryDetails: [],
        ownCategoryDetails: [],
        clusterDetails: [],
        ownClusterDetails: [],
        sourceSchools: [],
        itemsCount: null,
        maxUploadSizeKb: 20480,
        loading: false,
        loadError: '',
        meta: {
            total: 0,
            current_page: 1,
            last_page: 1,
        },
        itemsRequestGeneration: 0,
        configRequestGeneration: 0,
    }),

    actions: {
        resetPage() {
            this.itemsRequestGeneration += 1
            this.configRequestGeneration += 1
            this.items = []
            this.todos = []
            this.todoMeta = emptyPage()
            this.categoryDetails = []
            this.customCategoryDetails = []
            this.ownCategoryDetails = []
            this.clusterDetails = []
            this.ownClusterDetails = []
            this.sourceSchools = []
            this.itemsCount = null
            this.maxUploadSizeKb = 20480
            this.loading = false
            this.loadError = ''
            this.meta = {
                total: 0,
                current_page: 1,
                last_page: 1,
            }
        },

        async loadItems({
            search = '',
            category,
            systemCategory,
            systemCategories,
            customCategory,
            clusterId,
            sourceSchoolId,
            page = 1,
            splitReminders = false,
            todoPage = 1,
            calendarRange = null,
            reminderCategory,
            errorMessage = 'Die Materialien konnten nicht geladen werden.',
        } = {}) {
            const requestGeneration = ++this.itemsRequestGeneration
            this.loading = true
            this.loadError = ''

            try {
                const isCalendarView = calendarRange !== null
                const requestPage = isCalendarView ? 1 : page
                const perPage = isCalendarView ? 48 : 18
                const rangeParams = isCalendarView
                    ? {
                        reminder_from: calendarRange.start,
                        reminder_to: calendarRange.end,
                    }
                    : {}
                const params = {
                    search: search.trim() || undefined,
                    category,
                    ...(systemCategory ? { system_category: systemCategory } : {}),
                    ...(systemCategories?.length ? { system_categories: systemCategories } : {}),
                    ...(customCategory ? { custom_category: customCategory } : {}),
                    ...(clusterId ? { cluster_id: clusterId } : {}),
                    ...(sourceSchoolId ? { source_school_id: sourceSchoolId } : {}),
                    ...rangeParams,
                    page: requestPage,
                    per_page: perPage,
                }
                const [response, todoResponse] = await Promise.all([
                    axios.get(materialsV2Api.items(), {
                        params: splitReminders ? { ...params, reminder_kind: 'appointment' } : params,
                    }),
                    splitReminders
                        ? axios.get(materialsV2Api.items(), {
                            params: { ...params, reminder_kind: 'todo', page: todoPage },
                        })
                        : null,
                ])
                const responseMeta = response.data?.meta || {}
                const loadedItems = [...(response.data?.data || [])]

                if (isCalendarView) {
                    for (let calendarPage = 2; calendarPage <= Number(responseMeta.last_page || 1); calendarPage += 1) {
                        if (requestGeneration !== this.itemsRequestGeneration) {
                            return false
                        }

                        const additionalResponse = await axios.get(materialsV2Api.items(), {
                            params: {
                                search: search.trim() || undefined,
                                ...(systemCategory ? { system_category: systemCategory } : { category: reminderCategory }),
                                ...(clusterId ? { cluster_id: clusterId } : {}),
                                ...(sourceSchoolId ? { source_school_id: sourceSchoolId } : {}),
                                ...rangeParams,
                                page: calendarPage,
                                per_page: perPage,
                            },
                        })

                        loadedItems.push(...(additionalResponse.data?.data || []))
                    }
                }

                if (requestGeneration !== this.itemsRequestGeneration) {
                    return false
                }

                this.items = loadedItems
                this.todos = todoResponse?.data?.data || []
                this.todoMeta = todoResponse?.data?.meta || emptyPage(this.todos.length)
                this.meta = isCalendarView
                    ? {
                        total: Number(responseMeta.total || loadedItems.length),
                        current_page: 1,
                        last_page: 1,
                    }
                    : response.data?.meta || {
                        total: loadedItems.length,
                        current_page: 1,
                        last_page: 1,
                    }

                return true
            } catch (error) {
                if (requestGeneration !== this.itemsRequestGeneration) {
                    return false
                }

                this.items = []
                this.todos = []
                this.todoMeta = emptyPage()
                this.loadError = error.response?.data?.message || errorMessage
                this.meta = {
                    total: 0,
                    current_page: 1,
                    last_page: 1,
                }

                return false
            } finally {
                if (requestGeneration === this.itemsRequestGeneration) {
                    this.loading = false
                }
            }
        },

        async loadConfig(sourceSchoolId = 0) {
            const requestGeneration = ++this.configRequestGeneration

            try {
                const response = sourceSchoolId
                    ? await axios.get(materialsV2Api.config(), { params: { source_school_id: sourceSchoolId } })
                    : await axios.get(materialsV2Api.config())
                if (requestGeneration !== this.configRequestGeneration) {
                    return false
                }

                const categories = Array.isArray(response.data?.categories) ? response.data.categories : []

                const details = Array.isArray(response.data?.category_details)
                    ? response.data.category_details
                    : categories.map((name) => ({ name, items_count: null }))
                this.categoryDetails = response.data?.system_category_details
                    ?? details.filter((category) => isDefaultCategory(category.name))
                this.customCategoryDetails = response.data?.custom_category_details
                    ?? details.filter((category) => !isDefaultCategory(category.name))
                this.ownCategoryDetails = response.data?.own_custom_category_details ?? this.customCategoryDetails
                this.sourceSchools = Array.isArray(response.data?.source_schools) ? response.data.source_schools : []
                this.itemsCount = response.data?.items_count ?? null
                this.clusterDetails = Array.isArray(response.data?.cluster_details)
                    ? response.data.cluster_details
                    : []
                this.ownClusterDetails = Array.isArray(response.data?.own_cluster_details)
                    ? response.data.own_cluster_details
                    : this.clusterDetails
                this.maxUploadSizeKb = Number(response.data?.max_file_upload_size_kb) > 0
                    ? Number(response.data.max_file_upload_size_kb)
                    : 20480

                return true
            } catch {
                if (requestGeneration !== this.configRequestGeneration) {
                    return false
                }

                this.categoryDetails = []
                this.customCategoryDetails = []
                this.ownCategoryDetails = []
                this.clusterDetails = []
                this.ownClusterDetails = []
                this.sourceSchools = []
                this.itemsCount = null
                this.maxUploadSizeKb = 20480

                return false
            }
        },

        clearItems() {
            this.itemsRequestGeneration += 1
            this.items = []
            this.todos = []
            this.todoMeta = emptyPage()
            this.loading = false
            this.loadError = ''
            this.meta = {
                total: 0,
                current_page: 1,
                last_page: 1,
            }
        },
    },
})
