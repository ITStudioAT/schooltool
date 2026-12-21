import { defineStore } from 'pinia'
import { useNotificationStore } from '@/stores/spa/NotificationStore'
import { useAdminStore } from '@/stores/admin/AdminStore'

export const useMaterialSettingsStore = defineStore('AdminMaterialSettingsStore', {
    state: () => ({
        config: null,
        snapshotCardsInFlightByKey: {},
    }),

    actions: {
        normalizeName(value) {
            return String(value ?? '').trim()
        },
        normalizeTypeColor(value) {
            const text = String(value ?? '').trim()
            if (!text) return null
            if (!/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/.test(text)) return null
            if (text.length === 4) {
                return `#${text[1]}${text[1]}${text[2]}${text[2]}${text[3]}${text[3]}`.toLowerCase()
            }
            return text.toLowerCase()
        },
        normalizeStatusColor(value) {
            return this.normalizeTypeColor(value)
        },
        normalizeMoveDirection(value) {
            const direction = String(value ?? '').trim().toLowerCase()
            if (direction === 'up' || direction === 'down') return direction
            return ''
        },

        ensureConfigObject() {
            if (!this.config || typeof this.config !== 'object') {
                this.config = {}
            }
        },

        normalizeClassificationRows(input) {
            const list = Array.isArray(input) ? input : []
            const result = []
            const seen = new Set()

            for (const row of list) {
                const classificationId = Number(row?.id ?? row?.classificationId ?? row?.classification_id ?? 0)
                const subjectId = Number(row?.subjectId ?? row?.subject_id ?? 0)
                let topicId = Number(row?.topicId ?? row?.topic_id ?? 0)
                let unitId = Number(row?.unitId ?? row?.unit_id ?? 0)
                const subject = this.normalizeName(row?.subject)
                const topic = this.normalizeName(row?.topic)
                let unit = this.normalizeName(row?.unit)
                if (!subject) continue
                if (!topic) {
                    topicId = 0
                    unitId = 0
                    unit = ''
                } else if (!unit) {
                    unitId = 0
                }
                const normalizedClassificationId = Number.isFinite(classificationId) && classificationId > 0 ? Math.round(classificationId) : null
                const normalizedSubjectId = Number.isFinite(subjectId) && subjectId > 0 ? Math.round(subjectId) : null
                const normalizedTopicId = Number.isFinite(topicId) && topicId > 0 ? Math.round(topicId) : null
                const normalizedUnitId = Number.isFinite(unitId) && unitId > 0 ? Math.round(unitId) : null
                const key = normalizedClassificationId !== null
                    ? `classification:${normalizedClassificationId}`
                    : normalizedSubjectId !== null || normalizedTopicId !== null || normalizedUnitId !== null
                      ? `ids:${normalizedSubjectId || 0}|${normalizedTopicId || 0}|${normalizedUnitId || 0}`
                      : `${subject.toLocaleLowerCase()}|${topic.toLocaleLowerCase()}|${unit.toLocaleLowerCase()}`
                if (seen.has(key)) continue
                seen.add(key)
                result.push({
                    id: normalizedClassificationId,
                    subject_id: normalizedSubjectId,
                    topic_id: normalizedTopicId,
                    unit_id: normalizedUnitId,
                    subject,
                    topic,
                    unit,
                })
            }

            return result
        },

        extractClassificationsFromCard(card) {
            return this.normalizeClassificationRows(card?.classifications)
        },

        ensureClassificationTreeRows(rows) {
            this.ensureConfigObject()
            const incomingRows = this.normalizeClassificationRows(rows)
            const tree = Array.isArray(this.config.classification_tree)
                ? JSON.parse(JSON.stringify(this.config.classification_tree))
                : []

            const findByName = (items, value) =>
                (items || []).find((item) => String(item?.name || '').toLocaleLowerCase() === value.toLocaleLowerCase())
            const findById = (items, value) => {
                const id = Number(value || 0)
                if (!Number.isFinite(id) || id <= 0) return null
                return (items || []).find((item) => Number(item?.id || 0) === id) || null
            }

            for (const row of incomingRows) {
                const rowSubjectId = Number(row?.subject_id || row?.subjectId || 0)
                const rowTopicId = Number(row?.topic_id || row?.topicId || 0)
                const rowUnitId = Number(row?.unit_id || row?.unitId || 0)

                let subjectNode = findById(tree, rowSubjectId) || findByName(tree, row.subject)
                if (!subjectNode) {
                    subjectNode = {
                        id: Number.isFinite(rowSubjectId) && rowSubjectId > 0 ? rowSubjectId : null,
                        name: row.subject,
                        can_delete: false,
                        topics: [],
                    }
                    tree.push(subjectNode)
                } else if (subjectNode && typeof subjectNode === 'object' && !Object.prototype.hasOwnProperty.call(subjectNode, 'can_delete')) {
                    subjectNode.can_delete = false
                }
                if (Number.isFinite(rowSubjectId) && rowSubjectId > 0 && Number(subjectNode?.id || 0) <= 0) {
                    subjectNode.id = rowSubjectId
                }

                if (!Array.isArray(subjectNode.topics)) {
                    subjectNode.topics = []
                }

                if (!row.topic) {
                    continue
                }

                let topicNode = findById(subjectNode.topics, rowTopicId) || findByName(subjectNode.topics, row.topic)
                if (!topicNode) {
                    topicNode = {
                        id: Number.isFinite(rowTopicId) && rowTopicId > 0 ? rowTopicId : null,
                        name: row.topic,
                        can_delete: false,
                        units: [],
                    }
                    subjectNode.topics.push(topicNode)
                } else if (topicNode && typeof topicNode === 'object' && !Object.prototype.hasOwnProperty.call(topicNode, 'can_delete')) {
                    topicNode.can_delete = false
                }
                if (Number.isFinite(rowTopicId) && rowTopicId > 0 && Number(topicNode?.id || 0) <= 0) {
                    topicNode.id = rowTopicId
                }

                if (!Array.isArray(topicNode.units)) {
                    topicNode.units = []
                }

                if (!row.unit) {
                    continue
                }

                let existingUnit = findById(topicNode.units, rowUnitId)
                if (!existingUnit) {
                    existingUnit = topicNode.units.find(
                        (unitNode) => String(unitNode?.name || '').toLocaleLowerCase() === row.unit.toLocaleLowerCase()
                            && (Number.isFinite(rowUnitId) && rowUnitId > 0 ? Number(unitNode?.id || 0) <= 0 : true)
                    ) || null
                }

                if (!existingUnit) {
                    topicNode.units.push({
                        id: Number.isFinite(rowUnitId) && rowUnitId > 0 ? rowUnitId : null,
                        name: row.unit,
                        can_delete: false,
                    })
                } else {
                    if (Number.isFinite(rowUnitId) && rowUnitId > 0 && Number(existingUnit?.id || 0) <= 0) {
                        existingUnit.id = rowUnitId
                    }
                    if (existingUnit && typeof existingUnit === 'object') {
                        if (!Object.prototype.hasOwnProperty.call(existingUnit, 'can_delete')) {
                            existingUnit.can_delete = false
                        }
                        if (!String(existingUnit?.name || '').trim()) {
                            existingUnit.name = row.unit
                        }
                    }
                }
            }

            for (const subjectNode of tree) {
                if (Array.isArray(subjectNode.topics)) {
                    for (const topicNode of subjectNode.topics) {
                        if (!Array.isArray(topicNode.units)) {
                            topicNode.units = []
                        }
                    }
                } else {
                    subjectNode.topics = []
                }
            }

            this.config.classification_tree = tree
        },

        syncClassificationTreeFromCard(card) {
            this.ensureClassificationTreeRows(this.extractClassificationsFromCard(card))
        },

        async loadConfig() {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            adminStore.is_loading++
            try {
                const response = await axios.get('/api/admin/materials-v2/settings/config')
                this.config = response.data
                this.ensureClassificationTreeRows([])
                return true
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Fehler beim Laden der Materialkarten-Konfiguration.',
                    type: 'error',
                    timeout: 3000,
                })
                return false
            } finally {
                adminStore.is_loading--
            }
        },

        buildFilterParams(sourceFilters) {
            const params = {}
            for (const [key, value] of Object.entries(sourceFilters || {})) {
                if (value !== null && value !== undefined && String(value).trim() !== '') {
                    params[key] = value
                }
            }
            return params
        },

        buildSnapshotRequestKey(sourceFilters = {}) {
            const params = this.buildFilterParams(sourceFilters)
            const entries = Object.entries(params)
                .map(([key, value]) => [String(key), String(value)])
                .sort((a, b) => a[0].localeCompare(b[0], undefined, { sensitivity: 'base' }))
            return JSON.stringify(entries)
        },

        async fetchAllCardsPages(baseParams = {}) {
            const allCards = []
            let page = 1
            let hasMorePages = true
            let lastMeta = null

            while (hasMorePages) {
                const response = await axios.get('/api/admin/materials-v2/settings/cards', {
                    params: {
                        ...baseParams,
                        page,
                    },
                })

                const pageCards = response.data?.data || []
                const pageMeta = response.data?.meta || null

                allCards.push(...pageCards)
                lastMeta = pageMeta

                const currentPage = Number(pageMeta?.current_page || page)
                const lastPage = Number(pageMeta?.last_page || currentPage)

                if (!pageMeta || !Number.isFinite(lastPage) || currentPage >= lastPage) {
                    hasMorePages = false
                } else {
                    page = currentPage + 1
                }
            }

            return {
                cards: allCards,
                meta: lastMeta,
            }
        },

        async listAllCardsSnapshot(filters = {}, options = {}) {
            const requestKey = this.buildSnapshotRequestKey(filters)
            const inFlight = this.snapshotCardsInFlightByKey?.[requestKey]
            if (inFlight) {
                return await inFlight
            }

            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            const useGlobalLoading = options?.useGlobalLoading !== false
            const requestPromise = (async () => {
                if (useGlobalLoading) {
                    adminStore.is_loading++
                }

                try {
                    const baseParams = this.buildFilterParams(filters)
                    const result = await this.fetchAllCardsPages(baseParams)
                    return result.cards
                } catch (error) {
                    notification.notify({
                        status: error.response?.status,
                        message: error.response?.data?.message || 'Fehler beim Laden der Materialkarten.',
                        type: 'error',
                        timeout: 3000,
                    })
                    return null
                } finally {
                    if (useGlobalLoading) {
                        adminStore.is_loading--
                    }

                    const next = { ...(this.snapshotCardsInFlightByKey || {}) }
                    delete next[requestKey]
                    this.snapshotCardsInFlightByKey = next
                }
            })()

            this.snapshotCardsInFlightByKey = {
                ...(this.snapshotCardsInFlightByKey || {}),
                [requestKey]: requestPromise,
            }

            return await requestPromise
        },

        async update(id, data) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            adminStore.is_loading++
            try {
                const response = await axios.put('/api/admin/materials-v2/settings/cards/' + id, { data })
                this.syncClassificationTreeFromCard(response.data)
                await this.loadConfig()
                notification.notify({
                    message: 'Materialkarte aktualisiert.',
                    type: 'success',
                    timeout: 2000,
                })
                return response.data
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Fehler beim Aktualisieren der Materialkarte.',
                    type: 'error',
                    timeout: 3000,
                })
                return null
            } finally {
                adminStore.is_loading--
            }
        },

        async importDefaultTypes(types) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            const incoming = Array.isArray(types) ? types : [types]
            const normalizedTypes = []
            const seen = new Set()

            for (const rawType of incoming) {
                const normalizedName = String(
                    typeof rawType === 'object' && rawType !== null ? rawType.name : rawType
                ).trim().slice(0, 255)
                const normalizedIcon = String(
                    typeof rawType === 'object' && rawType !== null ? (rawType.icon ?? '') : ''
                ).trim().slice(0, 100)
                const normalizedColor = this.normalizeTypeColor(
                    typeof rawType === 'object' && rawType !== null ? (rawType.color ?? '') : ''
                )
                if (!normalizedName) continue
                const key = normalizedName.toLocaleLowerCase()
                if (seen.has(key)) continue
                seen.add(key)
                normalizedTypes.push({
                    name: normalizedName,
                    icon: normalizedIcon || null,
                    color: normalizedColor,
                })
            }

            if (!normalizedTypes.length) {
                notification.notify({
                    message: 'Keine Standardtypen ausgewählt.',
                    type: 'warning',
                    timeout: 2500,
                })
                return false
            }

            adminStore.is_loading++
            try {
                for (const type of normalizedTypes) {
                    await axios.post('/api/admin/materials-v2/settings/types', {
                        data: {
                            name: type.name,
                            icon: type.icon,
                            color: type.color,
                        },
                    })
                }

                await this.loadConfig()

                notification.notify({
                    message: 'Standardtypen übernommen.',
                    type: 'success',
                    timeout: 2000,
                })

                return true
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Fehler beim Übernehmen der Standardtypen.',
                    type: 'error',
                    timeout: 3000,
                })
                return false
            } finally {
                adminStore.is_loading--
            }
        },

        async createType(name, icon = null, color = null) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            const normalizedName = String(name ?? '').trim().slice(0, 255)
            const normalizedIcon = String(icon ?? '').trim().slice(0, 100)
            const normalizedColor = this.normalizeTypeColor(color)

            if (!normalizedName) {
                notification.notify({
                    message: 'Bitte einen Typ-Namen eingeben.',
                    type: 'warning',
                    timeout: 2500,
                })
                return null
            }

            adminStore.is_loading++
            try {
                const response = await axios.post('/api/admin/materials-v2/settings/types', {
                    data: {
                        name: normalizedName,
                        icon: normalizedIcon || null,
                        color: normalizedColor,
                    },
                })

                await this.loadConfig()

                notification.notify({
                    message: 'Typ hinzugefügt.',
                    type: 'success',
                    timeout: 2000,
                })

                return response?.data?.data || null
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Fehler beim Anlegen des Typs.',
                    type: 'error',
                    timeout: 3000,
                })
                return null
            } finally {
                adminStore.is_loading--
            }
        },

        async updateType(typeId, name, icon = null, color = null) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            const normalizedName = String(name ?? '').trim().slice(0, 255)
            const normalizedIcon = String(icon ?? '').trim().slice(0, 100)
            const normalizedColor = this.normalizeTypeColor(color)
            const id = Number(typeId)

            if (!Number.isFinite(id) || id <= 0) {
                notification.notify({
                    message: 'Ungültiger Typ.',
                    type: 'warning',
                    timeout: 2500,
                })
                return null
            }

            if (!normalizedName) {
                notification.notify({
                    message: 'Bitte einen Typ-Namen eingeben.',
                    type: 'warning',
                    timeout: 2500,
                })
                return null
            }

            adminStore.is_loading++
            try {
                const response = await axios.put('/api/admin/materials-v2/settings/types/' + id, {
                    data: {
                        name: normalizedName,
                        icon: normalizedIcon || null,
                        color: normalizedColor,
                    },
                })

                await this.loadConfig()

                notification.notify({
                    message: 'Typ aktualisiert.',
                    type: 'success',
                    timeout: 2000,
                })

                return response?.data?.data || null
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Fehler beim Aktualisieren des Typs.',
                    type: 'error',
                    timeout: 3000,
                })
                return null
            } finally {
                adminStore.is_loading--
            }
        },

        async deleteType(typeId) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            const id = Number(typeId)

            if (!Number.isFinite(id) || id <= 0) {
                notification.notify({
                    message: 'Ungültiger Typ.',
                    type: 'warning',
                    timeout: 2500,
                })
                return false
            }

            adminStore.is_loading++
            try {
                await axios.delete('/api/admin/materials-v2/settings/types/' + id)
                await this.loadConfig()

                notification.notify({
                    message: 'Typ gelöscht.',
                    type: 'success',
                    timeout: 2000,
                })

                return true
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Fehler beim Löschen des Typs.',
                    type: 'error',
                    timeout: 3000,
                })
                return false
            } finally {
                adminStore.is_loading--
            }
        },

        async createStatus(label, color = null) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            const normalizedLabel = String(label ?? '').trim().slice(0, 255)
            const normalizedColor = this.normalizeStatusColor(color)

            if (!normalizedLabel) {
                notification.notify({
                    message: 'Bitte eine Statusbezeichnung eingeben.',
                    type: 'warning',
                    timeout: 2500,
                })
                return null
            }

            adminStore.is_loading++
            try {
                const response = await axios.post('/api/admin/materials-v2/settings/statuses', {
                    data: {
                        label: normalizedLabel,
                        color: normalizedColor,
                    },
                })

                await this.loadConfig()

                notification.notify({
                    message: 'Status hinzugefügt.',
                    type: 'success',
                    timeout: 2000,
                })

                return response?.data?.data || null
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Fehler beim Anlegen des Status.',
                    type: 'error',
                    timeout: 3000,
                })
                return null
            } finally {
                adminStore.is_loading--
            }
        },

        async updateStatus(statusId, label, color = null) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            const id = Number(statusId)
            const normalizedLabel = String(label ?? '').trim().slice(0, 255)
            const normalizedColor = this.normalizeStatusColor(color)

            if (!Number.isFinite(id) || id <= 0) {
                notification.notify({
                    message: 'Ungültiger Status.',
                    type: 'warning',
                    timeout: 2500,
                })
                return null
            }

            if (!normalizedLabel) {
                notification.notify({
                    message: 'Bitte eine Statusbezeichnung eingeben.',
                    type: 'warning',
                    timeout: 2500,
                })
                return null
            }

            adminStore.is_loading++
            try {
                const response = await axios.put('/api/admin/materials-v2/settings/statuses/' + id, {
                    data: {
                        label: normalizedLabel,
                        color: normalizedColor,
                    },
                })

                await this.loadConfig()

                notification.notify({
                    message: 'Status aktualisiert.',
                    type: 'success',
                    timeout: 2000,
                })

                return response?.data?.data || null
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Fehler beim Aktualisieren des Status.',
                    type: 'error',
                    timeout: 3000,
                })
                return null
            } finally {
                adminStore.is_loading--
            }
        },

        async deleteStatus(statusId) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            const id = Number(statusId)

            if (!Number.isFinite(id) || id <= 0) {
                notification.notify({
                    message: 'Ungültiger Status.',
                    type: 'warning',
                    timeout: 2500,
                })
                return false
            }

            adminStore.is_loading++
            try {
                await axios.delete('/api/admin/materials-v2/settings/statuses/' + id)
                await this.loadConfig()

                notification.notify({
                    message: 'Status gelöscht.',
                    type: 'success',
                    timeout: 2000,
                })

                return true
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Fehler beim Löschen des Status.',
                    type: 'error',
                    timeout: 3000,
                })
                return false
            } finally {
                adminStore.is_loading--
            }
        },

        async createSubject(name) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            const normalizedName = String(name ?? '').trim().slice(0, 255)

            if (!normalizedName) {
                notification.notify({
                    message: 'Bitte einen Fachnamen eingeben.',
                    type: 'warning',
                    timeout: 2500,
                })
                return null
            }

            adminStore.is_loading++
            try {
                const response = await axios.post('/api/admin/materials-v2/settings/subjects', {
                    data: {
                        name: normalizedName,
                    },
                })

                await this.loadConfig()

                notification.notify({
                    message: 'Fach hinzugefügt.',
                    type: 'success',
                    timeout: 2000,
                })

                return response?.data?.data || null
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Fehler beim Anlegen des Fachs.',
                    type: 'error',
                    timeout: 3000,
                })
                return null
            } finally {
                adminStore.is_loading--
            }
        },

        async updateSubject(subjectId, name) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            const id = Number(subjectId)
            const normalizedName = String(name ?? '').trim().slice(0, 255)

            if (!Number.isFinite(id) || id <= 0) {
                notification.notify({
                    message: 'Ungültiges Fach.',
                    type: 'warning',
                    timeout: 2500,
                })
                return null
            }

            if (!normalizedName) {
                notification.notify({
                    message: 'Bitte einen Fachnamen eingeben.',
                    type: 'warning',
                    timeout: 2500,
                })
                return null
            }

            adminStore.is_loading++
            try {
                const response = await axios.put('/api/admin/materials-v2/settings/subjects/' + id, {
                    data: {
                        name: normalizedName,
                    },
                })

                await this.loadConfig()

                notification.notify({
                    message: 'Fach umbenannt.',
                    type: 'success',
                    timeout: 2000,
                })

                return response?.data?.data || null
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Fehler beim Umbenennen des Fachs.',
                    type: 'error',
                    timeout: 3000,
                })
                return null
            } finally {
                adminStore.is_loading--
            }
        },

        async createTopic(subjectId, name) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            const id = Number(subjectId)
            const normalizedName = String(name ?? '').trim().slice(0, 255)

            if (!Number.isFinite(id) || id <= 0) {
                notification.notify({
                    message: 'Ungültiges Fach.',
                    type: 'warning',
                    timeout: 2500,
                })
                return null
            }

            if (!normalizedName) {
                notification.notify({
                    message: 'Bitte einen Themennamen eingeben.',
                    type: 'warning',
                    timeout: 2500,
                })
                return null
            }

            adminStore.is_loading++
            try {
                const response = await axios.post('/api/admin/materials-v2/settings/topics', {
                    data: {
                        subject_id: id,
                        name: normalizedName,
                    },
                })

                await this.loadConfig()

                notification.notify({
                    message: 'Thema hinzugefügt.',
                    type: 'success',
                    timeout: 2000,
                })

                return response?.data?.data || null
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Fehler beim Anlegen des Themas.',
                    type: 'error',
                    timeout: 3000,
                })
                return null
            } finally {
                adminStore.is_loading--
            }
        },

        async updateTopic(topicId, name) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            const id = Number(topicId)
            const normalizedName = String(name ?? '').trim().slice(0, 255)

            if (!Number.isFinite(id) || id <= 0) {
                notification.notify({
                    message: 'Ungültiges Thema.',
                    type: 'warning',
                    timeout: 2500,
                })
                return null
            }

            if (!normalizedName) {
                notification.notify({
                    message: 'Bitte einen Themennamen eingeben.',
                    type: 'warning',
                    timeout: 2500,
                })
                return null
            }

            adminStore.is_loading++
            try {
                const response = await axios.put('/api/admin/materials-v2/settings/topics/' + id, {
                    data: {
                        name: normalizedName,
                    },
                })

                await this.loadConfig()

                notification.notify({
                    message: 'Thema umbenannt.',
                    type: 'success',
                    timeout: 2000,
                })

                return response?.data?.data || null
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Fehler beim Umbenennen des Themas.',
                    type: 'error',
                    timeout: 3000,
                })
                return null
            } finally {
                adminStore.is_loading--
            }
        },

        async createUnit(topicId, name) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            const id = Number(topicId)
            const normalizedName = String(name ?? '').trim().slice(0, 255)

            if (!Number.isFinite(id) || id <= 0) {
                notification.notify({
                    message: 'Ungültiges Thema.',
                    type: 'warning',
                    timeout: 2500,
                })
                return null
            }

            if (!normalizedName) {
                notification.notify({
                    message: 'Bitte einen Bereichsnamen eingeben.',
                    type: 'warning',
                    timeout: 2500,
                })
                return null
            }

            adminStore.is_loading++
            try {
                const response = await axios.post('/api/admin/materials-v2/settings/units', {
                    data: {
                        topic_id: id,
                        name: normalizedName,
                    },
                })

                await this.loadConfig()

                notification.notify({
                    message: 'Bereich hinzugefügt.',
                    type: 'success',
                    timeout: 2000,
                })

                return response?.data?.data || null
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Fehler beim Anlegen des Bereichs.',
                    type: 'error',
                    timeout: 3000,
                })
                return null
            } finally {
                adminStore.is_loading--
            }
        },

        async updateUnit(unitId, name) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            const id = Number(unitId)
            const normalizedName = String(name ?? '').trim().slice(0, 255)

            if (!Number.isFinite(id) || id <= 0) {
                notification.notify({
                    message: 'Ungültiger Bereich.',
                    type: 'warning',
                    timeout: 2500,
                })
                return null
            }

            if (!normalizedName) {
                notification.notify({
                    message: 'Bitte einen Bereichsnamen eingeben.',
                    type: 'warning',
                    timeout: 2500,
                })
                return null
            }

            adminStore.is_loading++
            try {
                const response = await axios.put('/api/admin/materials-v2/settings/units/' + id, {
                    data: {
                        name: normalizedName,
                    },
                })

                await this.loadConfig()

                notification.notify({
                    message: 'Bereich umbenannt.',
                    type: 'success',
                    timeout: 2000,
                })

                return response?.data?.data || null
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Fehler beim Umbenennen des Bereichs.',
                    type: 'error',
                    timeout: 3000,
                })
                return null
            } finally {
                adminStore.is_loading--
            }
        },

        async deleteSubject(subjectId) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            const id = Number(subjectId)

            if (!Number.isFinite(id) || id <= 0) {
                notification.notify({
                    message: 'Ungültiges Fach.',
                    type: 'warning',
                    timeout: 2500,
                })
                return false
            }

            adminStore.is_loading++
            try {
                await axios.delete('/api/admin/materials-v2/settings/subjects/' + id)
                await this.loadConfig()

                notification.notify({
                    message: 'Fach gelöscht.',
                    type: 'success',
                    timeout: 2000,
                })

                return true
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Fehler beim Löschen des Fachs.',
                    type: 'error',
                    timeout: 3000,
                })
                return false
            } finally {
                adminStore.is_loading--
            }
        },

        async deleteTopic(topicId) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            const id = Number(topicId)

            if (!Number.isFinite(id) || id <= 0) {
                notification.notify({
                    message: 'Ungültiges Thema.',
                    type: 'warning',
                    timeout: 2500,
                })
                return false
            }

            adminStore.is_loading++
            try {
                await axios.delete('/api/admin/materials-v2/settings/topics/' + id)
                await this.loadConfig()

                notification.notify({
                    message: 'Thema gelöscht.',
                    type: 'success',
                    timeout: 2000,
                })

                return true
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Fehler beim Löschen des Themas.',
                    type: 'error',
                    timeout: 3000,
                })
                return false
            } finally {
                adminStore.is_loading--
            }
        },

        async deleteUnit(unitId) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            const id = Number(unitId)

            if (!Number.isFinite(id) || id <= 0) {
                notification.notify({
                    message: 'Ungültige Einheit.',
                    type: 'warning',
                    timeout: 2500,
                })
                return false
            }

            adminStore.is_loading++
            try {
                await axios.delete('/api/admin/materials-v2/settings/units/' + id)
                await this.loadConfig()

                notification.notify({
                    message: 'Einheit gelöscht.',
                    type: 'success',
                    timeout: 2000,
                })

                return true
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Fehler beim Löschen der Einheit.',
                    type: 'error',
                    timeout: 3000,
                })
                return false
            } finally {
                adminStore.is_loading--
            }
        },

        async moveSubject(subjectId, direction = 'up') {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            const id = Number(subjectId)
            const normalizedDirection = this.normalizeMoveDirection(direction)

            if (!Number.isFinite(id) || id <= 0) {
                notification.notify({
                    message: 'Ungültiges Fach.',
                    type: 'warning',
                    timeout: 2500,
                })
                return false
            }

            if (!normalizedDirection) {
                notification.notify({
                    message: 'Ungültige Sortierrichtung.',
                    type: 'warning',
                    timeout: 2500,
                })
                return false
            }

            adminStore.is_loading++
            try {
                await axios.post('/api/admin/materials-v2/settings/subjects/' + id + '/move', {
                    data: {
                        direction: normalizedDirection,
                    },
                })
                await this.loadConfig()

                notification.notify({
                    message: 'Fach sortiert.',
                    type: 'success',
                    timeout: 1800,
                })

                return true
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Fehler beim Sortieren des Fachs.',
                    type: 'error',
                    timeout: 3000,
                })
                return false
            } finally {
                adminStore.is_loading--
            }
        },

        async moveTopic(topicId, direction = 'up') {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            const id = Number(topicId)
            const normalizedDirection = this.normalizeMoveDirection(direction)

            if (!Number.isFinite(id) || id <= 0) {
                notification.notify({
                    message: 'Ungültiges Thema.',
                    type: 'warning',
                    timeout: 2500,
                })
                return false
            }

            if (!normalizedDirection) {
                notification.notify({
                    message: 'Ungültige Sortierrichtung.',
                    type: 'warning',
                    timeout: 2500,
                })
                return false
            }

            adminStore.is_loading++
            try {
                await axios.post('/api/admin/materials-v2/settings/topics/' + id + '/move', {
                    data: {
                        direction: normalizedDirection,
                    },
                })
                await this.loadConfig()

                notification.notify({
                    message: 'Thema sortiert.',
                    type: 'success',
                    timeout: 1800,
                })

                return true
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Fehler beim Sortieren des Themas.',
                    type: 'error',
                    timeout: 3000,
                })
                return false
            } finally {
                adminStore.is_loading--
            }
        },

        async moveUnit(unitId, direction = 'up') {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            const id = Number(unitId)
            const normalizedDirection = this.normalizeMoveDirection(direction)

            if (!Number.isFinite(id) || id <= 0) {
                notification.notify({
                    message: 'Ungültige Einheit.',
                    type: 'warning',
                    timeout: 2500,
                })
                return false
            }

            if (!normalizedDirection) {
                notification.notify({
                    message: 'Ungültige Sortierrichtung.',
                    type: 'warning',
                    timeout: 2500,
                })
                return false
            }

            adminStore.is_loading++
            try {
                await axios.post('/api/admin/materials-v2/settings/units/' + id + '/move', {
                    data: {
                        direction: normalizedDirection,
                    },
                })
                await this.loadConfig()

                notification.notify({
                    message: 'Einheit sortiert.',
                    type: 'success',
                    timeout: 1800,
                })

                return true
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Fehler beim Sortieren der Einheit.',
                    type: 'error',
                    timeout: 3000,
                })
                return false
            } finally {
                adminStore.is_loading--
            }
        },

        async convertSubjectToTopic(subjectId, targetSubjectId) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            const sourceId = Number(subjectId)
            const targetId = Number(targetSubjectId)

            if (!Number.isFinite(sourceId) || sourceId <= 0 || !Number.isFinite(targetId) || targetId <= 0) {
                notification.notify({
                    message: 'Ungültige Verschiebung.',
                    type: 'warning',
                    timeout: 2500,
                })
                return null
            }

            adminStore.is_loading++
            try {
                const response = await axios.post(`/api/admin/materials-v2/settings/subjects/${sourceId}/convert-to-topic`, {
                    data: {
                        target_subject_id: targetId,
                    },
                })

                await this.loadConfig()

                notification.notify({
                    message: 'Fach als Thema verschoben.',
                    type: 'success',
                    timeout: 2000,
                })

                return response?.data?.data || null
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Fehler beim Verschieben des Fachs.',
                    type: 'error',
                    timeout: 3000,
                })
                return null
            } finally {
                adminStore.is_loading--
            }
        },

        async moveTopicToSubject(topicId, targetSubjectId) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            const sourceId = Number(topicId)
            const targetId = Number(targetSubjectId)

            if (!Number.isFinite(sourceId) || sourceId <= 0 || !Number.isFinite(targetId) || targetId <= 0) {
                notification.notify({
                    message: 'Ungültige Verschiebung.',
                    type: 'warning',
                    timeout: 2500,
                })
                return null
            }

            adminStore.is_loading++
            try {
                const response = await axios.post(`/api/admin/materials-v2/settings/topics/${sourceId}/move-to-subject`, {
                    data: {
                        target_subject_id: targetId,
                    },
                })

                await this.loadConfig()

                notification.notify({
                    message: 'Thema verschoben.',
                    type: 'success',
                    timeout: 2000,
                })

                return response?.data?.data || null
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Fehler beim Verschieben des Themas.',
                    type: 'error',
                    timeout: 3000,
                })
                return null
            } finally {
                adminStore.is_loading--
            }
        },

        async convertTopicToUnit(topicId, targetTopicId) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            const sourceId = Number(topicId)
            const targetId = Number(targetTopicId)

            if (!Number.isFinite(sourceId) || sourceId <= 0 || !Number.isFinite(targetId) || targetId <= 0) {
                notification.notify({
                    message: 'Ungültige Verschiebung.',
                    type: 'warning',
                    timeout: 2500,
                })
                return null
            }

            adminStore.is_loading++
            try {
                const response = await axios.post(`/api/admin/materials-v2/settings/topics/${sourceId}/convert-to-unit`, {
                    data: {
                        target_topic_id: targetId,
                    },
                })

                await this.loadConfig()

                notification.notify({
                    message: 'Thema als Einheit verschoben.',
                    type: 'success',
                    timeout: 2000,
                })

                return response?.data?.data || null
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Fehler beim Verschieben des Themas als Einheit.',
                    type: 'error',
                    timeout: 3000,
                })
                return null
            } finally {
                adminStore.is_loading--
            }
        },

        async convertTopicToSubject(topicId, newSubjectName) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            const sourceId = Number(topicId)
            const normalizedName = String(newSubjectName ?? '').trim().slice(0, 255)

            if (!Number.isFinite(sourceId) || sourceId <= 0 || !normalizedName) {
                notification.notify({
                    message: 'Ungültige Verschiebung.',
                    type: 'warning',
                    timeout: 2500,
                })
                return null
            }

            adminStore.is_loading++
            try {
                const response = await axios.post(`/api/admin/materials-v2/settings/topics/${sourceId}/convert-to-subject`, {
                    data: {
                        new_subject_name: normalizedName,
                    },
                })

                await this.loadConfig()

                notification.notify({
                    message: 'Thema als neues Fach angelegt.',
                    type: 'success',
                    timeout: 2000,
                })

                return response?.data?.data || null
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Fehler beim Anlegen des neuen Fachs.',
                    type: 'error',
                    timeout: 3000,
                })
                return null
            } finally {
                adminStore.is_loading--
            }
        },

        async moveUnitToTopic(unitId, targetTopicId) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            const sourceId = Number(unitId)
            const targetId = Number(targetTopicId)

            if (!Number.isFinite(sourceId) || sourceId <= 0 || !Number.isFinite(targetId) || targetId <= 0) {
                notification.notify({
                    message: 'Ungültige Verschiebung.',
                    type: 'warning',
                    timeout: 2500,
                })
                return null
            }

            adminStore.is_loading++
            try {
                const response = await axios.post(`/api/admin/materials-v2/settings/units/${sourceId}/move-to-topic`, {
                    data: {
                        target_topic_id: targetId,
                    },
                })

                await this.loadConfig()

                notification.notify({
                    message: 'Einheit verschoben.',
                    type: 'success',
                    timeout: 2000,
                })

                return response?.data?.data || null
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Fehler beim Verschieben der Einheit.',
                    type: 'error',
                    timeout: 3000,
                })
                return null
            } finally {
                adminStore.is_loading--
            }
        },

        async convertUnitToTopic(unitId, targetSubjectId, newTopicName) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            const sourceId = Number(unitId)
            const subjectId = Number(targetSubjectId)
            const normalizedName = String(newTopicName ?? '').trim().slice(0, 255)

            if (!Number.isFinite(sourceId) || sourceId <= 0 || !Number.isFinite(subjectId) || subjectId <= 0 || !normalizedName) {
                notification.notify({
                    message: 'Ungültige Verschiebung.',
                    type: 'warning',
                    timeout: 2500,
                })
                return null
            }

            adminStore.is_loading++
            try {
                const response = await axios.post(`/api/admin/materials-v2/settings/units/${sourceId}/convert-to-topic`, {
                    data: {
                        target_subject_id: subjectId,
                        new_topic_name: normalizedName,
                    },
                })

                await this.loadConfig()

                notification.notify({
                    message: 'Einheit als neues Thema angelegt.',
                    type: 'success',
                    timeout: 2000,
                })

                return response?.data?.data || null
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Fehler beim Anlegen des neuen Themas.',
                    type: 'error',
                    timeout: 3000,
                })
                return null
            } finally {
                adminStore.is_loading--
            }
        },

        async updateFileSettings(maxUploadSizeKb) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            const value = Number(maxUploadSizeKb)

            if (!Number.isFinite(value) || value <= 0) {
                notification.notify({
                    message: 'Bitte eine gültige Uploadgröße eingeben.',
                    type: 'warning',
                    timeout: 2500,
                })
                return null
            }

            adminStore.is_loading++
            try {
                const response = await axios.put('/api/admin/materials-v2/settings/file-settings', {
                    data: {
                        max_upload_size_kb: Math.round(value),
                    },
                })

                await this.loadConfig()

                notification.notify({
                    message: 'Dateieinstellungen gespeichert.',
                    type: 'success',
                    timeout: 2000,
                })

                return response?.data?.data || null
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Fehler beim Speichern der Dateieinstellungen.',
                    type: 'error',
                    timeout: 3000,
                })
                return null
            } finally {
                adminStore.is_loading--
            }
        },

        async updateUserSettings(materialsPaginationNumber) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            const value = Number(materialsPaginationNumber)

            if (!Number.isFinite(value) || value <= 0) {
                notification.notify({
                    message: 'Bitte eine gültige Zahl für die Materialseiten eingeben.',
                    type: 'warning',
                    timeout: 2500,
                })
                return null
            }

            adminStore.is_loading++
            try {
                const response = await axios.put('/api/admin/materials-v2/settings/user-settings', {
                    data: {
                        materials_pagination_number: Math.max(1, Math.min(200, Math.round(value))),
                    },
                })

                await this.loadConfig()

                notification.notify({
                    message: 'Benutzereinstellungen gespeichert.',
                    type: 'success',
                    timeout: 2000,
                })

                return response?.data?.data || null
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Fehler beim Speichern der Benutzereinstellungen.',
                    type: 'error',
                    timeout: 3000,
                })
                return null
            } finally {
                adminStore.is_loading--
            }
        },
    },
})
