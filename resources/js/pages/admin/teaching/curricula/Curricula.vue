<template>
    <v-col cols="12">
        <Transition name="curricula-view" :mode="v4Layout ? 'out-in' : undefined" :css="v4Layout">
            <div v-if="isResolvingCurriculum" key="loading" class="curricula-loading text-center py-6">
                <v-progress-circular indeterminate color="primary" size="28" class="mb-2" />
                <div>Curriculum wird geladen...</div>
            </div>

            <CurriculaOverview
                v-else-if="!selectedCurriculum"
                key="overview"
                :v4-layout="v4Layout"
                @select="openCurriculum" />

            <CurriculumDetail
                v-else
                :key="selectedCurriculum.id"
                :curriculum="selectedCurriculum"
                :v4-layout="v4Layout"
                @back="closeCurriculum"
                @updated="updateCurriculum" />
        </Transition>

    </v-col>
</template>

<script>
import { defineAsyncComponent } from 'vue'
import CurriculaOverview from './CurriculaOverview.vue'
import { useCurriculumStore } from '@/stores/admin/teaching/CurriculumStore'

const loadCurriculumDetail = () => import('./CurriculumDetail.vue')
const CurriculumDetail = defineAsyncComponent(loadCurriculumDetail)

export default {
    name: 'TeachingCurricula',
    components: { CurriculaOverview, CurriculumDetail },
    props: { v4Layout: Boolean },
    data() {
        return {
            curriculumStore: useCurriculumStore(),
            selectedCurriculum: null,
            isResolvingCurriculum: false,
            routeSyncToken: 0,
        }
    },
    watch: {
        '$route.query.curriculum': {
            immediate: true,
            async handler(curriculumId) {
                await this.syncSelectedCurriculumFromRoute(curriculumId)
            },
        },
        '$route.query.view': {
            immediate: true,
            handler() {
                this.normalizeLegacyPrintView()
            },
        },
    },
    methods: {
        normalizeLegacyPrintView() {
            if (this.$route.query.view !== 'print') return

            const nextQuery = { ...this.$route.query }
            delete nextQuery.view

            this.$router.replace({ query: nextQuery }).catch(() => {})
        },
        openCurriculum(curriculum) {
            if (Array.isArray(curriculum?.topics)) {
                this.selectedCurriculum = curriculum
            }
            this.setCurriculumQuery(curriculum?.id ?? null)
        },
        updateCurriculum(curriculum) {
            if (!this.selectedCurriculum || this.selectedCurriculum.id !== curriculum.id) return
            this.selectedCurriculum = { ...this.selectedCurriculum, ...curriculum }
            this.setCurriculumQuery(curriculum?.id ?? null)
        },
        closeCurriculum() {
            this.selectedCurriculum = null
            this.setCurriculumQuery(null)
        },
        setCurriculumQuery(curriculumId) {
            const nextQuery = { ...this.$route.query }

            if (curriculumId) {
                nextQuery.curriculum = String(curriculumId)
            } else {
                delete nextQuery.curriculum
            }

            this.$router.replace({ query: nextQuery }).catch(() => {})
        },
        async syncSelectedCurriculumFromRoute(curriculumId) {
            const normalizedId = Number(curriculumId)
            const token = this.routeSyncToken + 1
            this.routeSyncToken = token

            if (!Number.isInteger(normalizedId) || normalizedId <= 0) {
                this.selectedCurriculum = null
                this.isResolvingCurriculum = false
                return
            }

            if (Number(this.selectedCurriculum?.id || 0) === normalizedId && this.selectedCurriculum.unit_files != null) {
                this.isResolvingCurriculum = false
                return
            }

            this.isResolvingCurriculum = true

            try {
                // Start loading the detail component while Laravel retrieves the curriculum.
                void loadCurriculumDetail().catch(() => {})
                const curriculum = await this.curriculumStore.show(normalizedId)

                if (this.routeSyncToken !== token) {
                    return
                }

                if (curriculum && Number(curriculum.id || 0) === normalizedId) {
                    this.selectedCurriculum = curriculum
                    return
                }

                this.selectedCurriculum = null
                this.setCurriculumQuery(null)
            } finally {
                if (this.routeSyncToken === token) {
                    this.isResolvingCurriculum = false
                }
            }
        },
    },
}
</script>

<style scoped>
.curricula-view-enter-active,
.curricula-view-leave-active { transition: opacity 220ms ease; }
.curricula-view-enter-from,
.curricula-view-leave-to { opacity: 0; }

@media (prefers-reduced-motion: reduce) {
    .curricula-view-enter-active,
    .curricula-view-leave-active { transition-duration: 150ms; }
}

.curricula-loading {
    color: #cbd5f5;
}
</style>
