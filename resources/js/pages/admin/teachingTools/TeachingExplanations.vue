<template>
    <section class="explanations" :class="{ 'explanations--v4': v4 }">
        <div class="explanation-tools">
            <button v-if="inLabView || currentExplanation?.inline" type="button" class="explanation-action" @click="previewOpened = true">
                <v-icon icon="mdi-eye-outline" size="20" aria-hidden="true" />Vorschau
            </button>
            <TeachingExplanationAccess v-if="currentExplanation || currentCategory || inDatabaseWorkshop"
                :key="currentExplanation?.key ?? category" :explanation="inDatabaseWorkshop ? 'database-workshop' : currentExplanation?.key"
                :category="currentCategory?.title" />
        </div>
        <template v-if="currentExplanation">
            <div class="explanation-detail">
                <RouterLink :to="categoryDestination(explanationCategory)" class="explanations__back">← Zur Kategorie {{ explanationCategory.title }}</RouterLink>
                <header class="explanation-detail__heading">
                    <h1>{{ currentExplanation.title }}</h1>
                    <p v-if="!isInlineProject" class="explanation-detail__summary">{{ currentExplanation.description }}<template v-if="currentExplanation.category === 'number-systems'"> Mit eigener Zahl, Weiter, Zurück und Neustart.</template></p>
                </header>
                <template v-if="currentExplanation.inline">
                    <component :is="teachingExplanationComponent(currentExplanation.key)" v-if="!previewOpened"
                        embedded :location-query="projectLocationQuery" @navigate="navigateProject" />
                </template>
                <section v-else class="explanation-preview" :class="{ 'explanation-preview--book-queries': isBookQueries }"
                    aria-labelledby="explanation-preview-title">
                    <div v-if="currentExplanation.category === 'number-systems'" class="explanation-preview__example" role="img" :aria-label="`Beispielumrechnung: ${currentExplanation.example} ${currentExplanation.sourceSystem} entspricht ${currentExplanation.result} ${currentExplanation.system}`">
                        <div class="explanation-preview__decimal" :class="{ 'explanation-preview__decimal--long': String(currentExplanation.example).length > 4 }"><span>{{ currentExplanation.sourceSystem }}</span><strong>{{ currentExplanation.sourceNotation.prefix }}{{ currentExplanation.example }}<sub v-if="currentExplanation.sourceNotation.subscript">{{ currentExplanation.sourceNotation.subscript }}</sub></strong></div>
                        <span class="explanation-preview__connector" aria-hidden="true"><v-icon icon="mdi-arrow-down" size="22" /></span>
                        <div class="explanation-preview__binary"><span>{{ currentExplanation.system }}</span><div><span v-if="currentExplanation.prefix" class="explanation-preview__prefix">{{ currentExplanation.prefix }}</span><b v-for="(digit, index) in currentExplanation.result" :key="index">{{ digit }}</b><sub v-if="currentExplanation.subscript">{{ currentExplanation.subscript }}</sub></div></div>
                    </div>
                    <div v-else class="explanation-preview__icon" aria-hidden="true"><v-icon :icon="explanationCategory?.previewIcon" :size="isBookQueries ? 36 : 96" /></div>
                    <div class="explanation-preview__copy">
                        <h2 id="explanation-preview-title">{{ currentExplanation.category === 'networks' ? 'Schüleransicht ansehen' : 'Erst selbst ausprobieren' }}</h2>
                        <p>Teste die Erklärung so, wie deine Schüler:innen sie sehen.</p>
                        <button type="button" class="explanation-action explanation-preview__button" @click="previewOpened = true">
                            <v-icon icon="mdi-eye-outline" size="20" aria-hidden="true" />Vorschau
                        </button>
                    </div>
                </section>
            </div>
        </template>
        <template v-else-if="inLabView">
            <RouterLink v-if="inDatabaseView" :to="databaseOverviewLocation" class="explanations__back">
                ← Zur Auswahl Datenbanken
            </RouterLink>
            <RouterLink v-else :to="categoryDestination(currentCategory)" class="explanations__back">
                ← Zur Kategorie {{ currentCategory.title }}
            </RouterLink>
            <KeepAlive>
                <component :is="raspberryPiLab" v-if="inRaspberryPiLab && !previewOpened"
                    :location-query="labLocationQuery" @navigate="navigateLab" />
                <DatabaseLearningLab v-else-if="inDatabaseLab && !previewOpened"
                    :v4="v4"
                    :animate-page-changes="v4 && admin.config?.user?.admin_tile_animations_enabled !== false"
                    :pilot-available="admin.config?.database_lab_pilot_available === true"
                    :location-query="labLocationQuery" @navigate="navigateLab" />
            </KeepAlive>
            <template v-if="inDatabaseWorkshop">
                <KeepAlive :max="1">
                    <component :is="teachingExplanationComponent('database-workshop')" v-if="!previewOpened && admin.config?.user?.id"
                        :key="admin.config.user.id" :account-id="admin.config.user.id" faker-enabled />
                </KeepAlive>
                <p v-if="!previewOpened && !admin.config?.user?.id" role="status">Die SQL-Werkstatt wird geöffnet …</p>
            </template>
        </template>
        <v-dialog v-if="previewKey" v-model="previewOpened" fullscreen aria-label="Schüleransicht">
            <v-card class="explanation-student-preview">
                <header class="explanation-preview-toolbar"><span>Schüleransicht</span><button type="button" class="explanation-action" aria-label="Erklärung schließen" title="Erklärung schließen" @click="previewOpened = false"><v-icon icon="mdi-close" size="22" aria-hidden="true" />Vorschau beenden</button></header>
                <div class="explanation-preview-content">
                    <component :is="teachingExplanationComponent(previewKey)" v-if="previewOpened" :key="previewKey"
                        v-bind="previewProps" @navigate="navigateLabPreview" />
                </div>
            </v-card>
        </v-dialog>
        <template v-else-if="inDatabaseSkillCheck">
            <RouterLink :to="databaseOverviewLocation" class="explanations__back">
                ← Zur Auswahl Datenbanken
            </RouterLink>
            <DatabaseSkillCheck :title="databaseSkillCheckTitle" />
        </template>
        <template v-else-if="currentCategory">
            <RouterLink to="/admin/teaching-tools/explanations" class="explanations__back">← Zu den Kategorien</RouterLink>
            <header><h1>{{ currentCategory.title }}</h1></header>
            <ul class="explanations__grid" aria-label="Verfügbare Erklärungen">
                <li v-for="item in categoryOptions" :key="item.key" class="explanation-card"
                    :class="{ 'explanation-card--skill-check': item.key === databaseSkillCheckKey }">
                    <RouterLink :to="optionDestination(item)" class="explanation-tile" :aria-label="`${item.title.replace('\n', ' ')} öffnen`">
                        <div v-if="item.key === databaseSkillCheckKey" class="skill-check-preview" aria-hidden="true">
                            <v-icon :icon="item.icon" size="28" />
                            <strong class="skill-check-type">Test</strong>
                        </div>
                        <div v-else-if="item.category === 'number-systems'" class="explanation-tile__preview" aria-hidden="true"><span>{{ item.sourceNotation.prefix }}{{ item.example }}<sub v-if="item.sourceNotation.subscript">{{ item.sourceNotation.subscript }}</sub></span><span class="explanation-tile__arrow">→</span><span>{{ item.prefix }}{{ item.result }}<sub v-if="item.subscript">{{ item.subscript }}</sub></span></div>
                        <div v-else class="explanation-tile__preview" aria-hidden="true"><v-icon :icon="item.icon ?? currentCategory.previewIcon ?? currentCategory.icon" size="36" /></div>
                        <div class="explanation-tile__copy">
                            <div>
                                <v-icon v-if="item.key !== databaseSkillCheckKey" :icon="item.icon ?? currentCategory.icon"
                                    size="20" aria-hidden="true" />
                                <h2 :class="{ 'explanation-tile__title--multiline': item.title.includes('\n') }">{{ item.title }}</h2>
                            </div>
                            <p v-if="currentCategory.overviewRoute && item.description">{{ item.description }}</p>
                            <span class="explanation-tile__open">
                                {{ item.path ? 'Öffnen' : 'Erklärung öffnen' }}
                                <v-icon v-if="item.key === databaseSkillCheckKey" icon="mdi-arrow-right" size="18" aria-hidden="true" />
                                <span v-else aria-hidden="true">↗</span>
                            </span>
                        </div>
                    </RouterLink>
                </li>
            </ul>
        </template>
        <template v-else>
            <header><h1>Erklärungen</h1><p>Schritt für Schritt verstehen. Mit eigenen Zahlen ausprobieren.</p></header>
            <ul class="explanations__grid explanations__grid--categories" aria-label="Verfügbare Kategorien">
                <li v-for="item in teachingExplanationCategories" :key="item.key"
                    :class="{ 'explanation-category--database': item.key === 'databases' }">
                    <RouterLink :to="categoryDestination(item)" class="explanation-tile"
                        :aria-label="`${item.title} öffnen`">
                        <div class="explanation-tile__copy"><v-icon :icon="item.icon" size="24" aria-hidden="true" /><h2>{{ item.title }}</h2>
                            <p>{{ categoryCountLabel(item.key) }}</p>
                            <span class="explanation-tile__open">Öffnen <span aria-hidden="true">→</span></span>
                        </div>
                    </RouterLink>
                </li>
            </ul>
        </template>
    </section>
</template>

<script setup>
import { computed } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { teachingExplanations, teachingExplanationCategories, teachingExplanationComponent } from '@/helpers/teachingExplanations'
import { useAdminStore } from '@/stores/admin/AdminStore'
import DatabaseLearningLab from './DatabaseLearningLab.vue'
import DatabaseSkillCheck from './DatabaseSkillCheck.vue'
import TeachingExplanationAccess from './TeachingExplanationAccess.vue'

const props = defineProps({ category: { type: String, default: null }, explanation: { type: String, default: null }, v4: Boolean })
const admin = useAdminStore()
const router = useRouter()
const route = useRoute()
const labPath = '/admin/teaching-tools/explanations/databases'
const databaseSkillCheckKey = 'database-skill-check'
const databaseSkillCheckTitle = 'BASIC /\nSkill Check'
const databaseOptions = [
    {
        key: 'database-fundamentals', title: 'BASIC', path: labPath, icon: 'mdi-database-outline',
        description: 'Lerne Schritt für Schritt, wie Tabellen und SQL-Abfragen funktionieren.',
    },
    {
        key: databaseSkillCheckKey, title: databaseSkillCheckTitle, path: `${labPath}/skill-check`, icon: 'mdi-clipboard-check-outline',
    },
    {
        key: 'database-workshop', title: 'SQL-Werkstätte', path: `${labPath}/workshop`, icon: 'mdi-console',
        description: 'Lege eigene Tabellen an und probiere SQL-Abfragen aus.',
    },
]
const databaseCategory = teachingExplanationCategories.find(item => item.key === 'databases')
const raspberryPiLabKey = 'raspberry-pi'
const raspberryPiLab = teachingExplanationComponent(raspberryPiLabKey)
const currentExplanation = computed(() => teachingExplanations.find(item => item.key === props.explanation))
const inDatabaseWorkshop = computed(() => props.category === 'database-workshop')
const inDatabaseSkillCheck = computed(() => props.category === databaseSkillCheckKey)
const inDatabaseLab = computed(() => props.category === databaseCategory.key && !route.meta.explanationOverview)
const inDatabaseView = computed(() => inDatabaseLab.value || inDatabaseWorkshop.value)
const inRaspberryPiLab = computed(() => props.category === raspberryPiLabKey && !route.meta.explanationOverview)
const inLabView = computed(() => inDatabaseView.value || inRaspberryPiLab.value)
const isInlineProject = computed(() => currentExplanation.value?.inline === true)
const isBookQueries = computed(() => props.explanation === 'book-queries')
const explanationCategory = computed(() => teachingExplanationCategories.find(item => item.key === currentExplanation.value?.category))
const currentCategory = computed(() => teachingExplanationCategories.find(item => item.key === props.category))
const categoryOptions = computed(() => props.category === databaseCategory.key
    ? databaseOptions
    : teachingExplanations.filter(item => item.category === props.category))
const previewKey = computed(() => {
    if (currentExplanation.value) return currentExplanation.value.key
    if (inDatabaseWorkshop.value) return 'database-workshop'
    if (inRaspberryPiLab.value) return raspberryPiLabKey
    return inDatabaseLab.value ? 'database-fundamentals' : null
})
const labLocationQuery = computed(() => ({
    chapter: route.query.chapter,
    section: route.query.section,
    step: route.query.step,
    page: route.query.page,
}))
const projectLocationQuery = computed(() => ({ page: route.query.seite, step: route.query.aufbau }))
const previewLocationQuery = computed(() => ({
    chapter: route.query.previewChapter,
    section: route.query.previewSection,
    step: route.query.previewStep,
    page: route.query.previewPage,
}))
const databaseOverviewLocation = computed(() => labDestination(categoryDestination(databaseCategory)))
const previewProps = computed(() => {
    if (previewKey.value === 'database-fundamentals') {
        return { standalone: true, locationQuery: previewLocationQuery.value }
    }
    if (previewKey.value === raspberryPiLabKey) {
        return { locationQuery: previewLocationQuery.value }
    }
    if (isInlineProject.value) {
        return { locationQuery: { page: route.query.previewPage, step: route.query.previewStep } }
    }

    return currentExplanation.value?.previewProps ?? {}
})
const previewOpened = computed({
    get: () => Boolean(previewKey.value) && route.query.preview === '1',
    set(opened) {
        if (inLabView.value) {
            if (opened) {
                pushQuery({ ...labDestination({ path: route.path }).query, preview: '1' })
                return
            }

            const query = { ...route.query, preview: undefined }
            for (const key of ['previewChapter', 'previewSection', 'previewStep', 'previewPage']) {
                delete query[key]
            }
            pushQuery(query)
            return
        }

        const query = { ...route.query }
        query.preview = opened ? '1' : undefined
        pushQuery(query)
    },
})

function categoryDestination(category) {
    return category.overviewRoute ? { name: category.overviewRoute } : { path: `/admin/teaching-tools/explanations/${category.key}` }
}

function optionDestination(option) {
    return option.path ? labDestination({ path: option.path }) : { path: `/admin/teaching-tools/explanations/${option.key}` }
}

function categoryCountLabel(categoryKey) {
    if (categoryKey === databaseCategory.key) return `${databaseOptions.length} Bereiche`

    const count = teachingExplanations.filter(item => item.category === categoryKey).length
    return `${count} ${count === 1 ? 'Erklärung' : 'Erklärungen'}`
}

function labDestination(destination) {
    const query = { ...route.query }
    for (const key of ['preview', 'previewChapter', 'previewSection', 'previewStep', 'previewPage']) {
        delete query[key]
    }

    return { ...destination, query, hash: route.hash }
}

function pushQuery(query) {
    void router.push({ query, hash: route.hash })
}

function navigateLab(location) {
    pushQuery({ ...route.query, ...location })
}

function navigateProject({ page, step }) {
    pushQuery({ ...route.query, seite: page, aufbau: step })
}

function navigateLabPreview({ chapter, section, step, page }) {
    if (isInlineProject.value) {
        pushQuery({ ...route.query, previewPage: page, previewStep: step })
        return
    }
    if (previewKey.value === 'database-fundamentals') {
        pushQuery({ ...route.query, previewChapter: chapter, previewSection: section, previewStep: step })
        return
    }
    if (previewKey.value !== raspberryPiLabKey) return

    pushQuery({ ...route.query, previewChapter: chapter, previewStep: step, previewPage: page })
}
</script>

<style scoped>
.explanations {
    --skill-check-home-accent: var(--v4-home-accent, #1b704b);
    --skill-check-band: color-mix(in srgb, var(--skill-check-home-accent) 24%, white);
    --skill-check-accent: color-mix(in srgb, var(--skill-check-home-accent) 82%, #172033);
    padding: 20px 8px 36px;
    color: #173458;
}
.explanation-tools { display: flex; justify-content: flex-end; align-items: center; flex-wrap: wrap; gap: 8px; }
.explanations h1 { font-size: 1.7rem; line-height: 1.25; }
.explanations header p { color: #50647c; margin-top: 8px; }
.explanations__grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 245px), 260px)); gap: 16px; padding: 0; margin-top: 20px; list-style: none; }
.explanations__grid--categories { grid-template-columns: repeat(auto-fill, minmax(min(100%, 230px), 260px)); }
.explanations__grid--categories .explanation-tile__copy { padding: 14px 16px; }
.explanations__grid--categories .explanation-tile h2 { font-size: 1rem; margin-left: 6px; }
.explanations__grid--categories .explanation-tile p { margin-top: 6px; font-size: .8rem; }
.explanations__grid--categories .explanation-tile__open { margin-top: 12px; font-size: .8rem; }
.explanation-category--database { max-inline-size: 230px; }
.explanation-tile { display: block; overflow: hidden; color: inherit; background: #fff; border: 1px solid #c8d5e5; border-radius: 12px; text-decoration: none; transition: border-color .15s, box-shadow .15s; }
.explanation-tile:hover { border-color: #1b62c5; box-shadow: 0 5px 16px #17345812; }
.explanation-tile:focus-visible, .explanations__back:focus-visible { outline: 3px solid #1b62c5; outline-offset: 4px; }
.explanation-tile__preview, .skill-check-preview { display: flex; align-items: center; gap: 10px; min-height: 64px; }
.explanation-tile__preview { justify-content: center; background: #eaf1fb; font-size: 1.35rem; font-weight: 750; font-variant-numeric: tabular-nums; }
.explanation-tile__preview sub { font-size: .8rem; margin-left: 2px; }
.explanation-tile__preview > span:last-child { color: #137865; }
.explanation-tile__arrow { color: #7c91aa; font-weight: 400; }
.explanation-tile__copy { padding: 12px 14px; }
.explanation-tile h2 { display: inline; vertical-align: middle; margin-left: 6px; font-size: 1rem; }
.explanation-tile .explanation-tile__title--multiline { display: inline-block; white-space: pre-line; }
.explanation-tile p { margin-top: 8px; color: #50647c; font-size: .875rem; line-height: 1.45; }
.explanation-tile__open { display: flex; justify-content: space-between; font-size: .875rem; font-weight: 650; color: #1b62c5; }
.explanation-card { display: flex; flex-direction: column; overflow: hidden; border: 1px solid #c8d5e5; border-radius: 12px; background: #fff; }
.explanation-card > .explanation-tile { display: flex; flex: 1; flex-direction: column; border: 0; border-radius: 0; }
.explanation-card .explanation-tile__copy { display: flex; flex: 1; flex-direction: column; gap: 8px; }
.explanation-card .explanation-tile__open { margin-top: auto; }
.explanation-card > .explanation-tile:focus-visible { outline-offset: -3px; }
.explanations__back { display: inline-flex; align-items: center; min-height: 44px; margin-bottom: 16px; color: #1b62c5; font-weight: 600; text-decoration: none; }
.explanation-detail { width: 100%; max-width: 1180px; margin: 0 auto; }
.explanation-detail .explanations__back { min-height: 32px; font-size: .85rem; font-weight: 600; color: #526780; margin-bottom: 14px; }
.explanation-detail__heading { margin-bottom: 28px; }
.explanation-detail__heading h1 { font-size: clamp(1.9rem, 3vw, 2.5rem); font-weight: 750; letter-spacing: -.035em; line-height: 1.15; }
.explanations .explanation-detail__summary { max-width: 66ch; margin-top: 14px; color: #526780; font-size: 1rem; line-height: 1.65; }
.explanation-preview { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 24px; align-items: center; max-width: 720px; padding: 26px; border: 1px solid #d6e0eb; border-radius: 18px; background: #edf3f9; }
.explanation-preview__example { display: grid; justify-items: center; gap: 8px; }
.explanation-preview__icon { display: grid; place-items: center; min-height: 112px; color: #237353; }
.explanation-preview__decimal, .explanation-preview__binary { display: grid; justify-items: center; gap: 8px; }
.explanation-preview__decimal > span, .explanation-preview__binary > span { color: #61758b; font-size: .8rem; font-weight: 600; }
.explanation-preview__decimal strong { position: relative; color: #173458; font-size: 4.5rem; font-weight: 650; line-height: 1.1; letter-spacing: -.07em; font-variant-numeric: tabular-nums; }
.explanation-preview__decimal--long strong { font-size: 2.6rem; letter-spacing: 0; }
.explanation-preview__binary:has(b:nth-of-type(8)) b { width: 22px; height: 42px; font-size: 1.2rem; }
.explanation-preview__binary:has(b:nth-of-type(8)) > div { gap: 4px; }
.explanation-preview__decimal sub { position: absolute; right: -20px; bottom: 7px; font-size: .8rem; letter-spacing: 0; }
.explanation-preview__connector { display: grid; place-items: center; width: 32px; height: 36px; color: #7f96ae; }
.explanation-preview__binary > div { display: flex; position: relative; gap: 7px; }
.explanation-preview__prefix { align-self: center; color: #14765e; font-size: 1.8rem; font-weight: 650; }
.explanation-preview__binary b { display: grid; place-items: center; width: 44px; height: 52px; border: 1px solid #b6d6cd; border-radius: 9px; background: #e0f0e9; color: #14765e; font-size: 1.8rem; font-weight: 650; }
.explanation-preview__binary sub { position: absolute; right: -12px; bottom: 4px; color: #14765e; font-size: .75rem; }
.explanation-preview__copy h2 { color: #173458; font-size: 1.1rem; font-weight: 700; line-height: 1.35; }
.explanation-preview__copy p { margin: 10px 0 22px; color: #526780; font-size: .9rem; line-height: 1.65; }
.explanation-action { display: inline-flex; align-items: center; justify-content: center; gap: 9px; min-height: 46px; max-width: 100%; padding: 11px 18px; border: 1px solid #cfdae6; border-radius: 10px; background: #fff; color: #173458; font-size: .9rem; line-height: 1.4; font-weight: 650; cursor: pointer; transition: background .15s, border-color .15s; }
.explanation-action:hover { background: #f0f5fa; border-color: #9ab0c9; }
.explanation-action.explanation-preview__button { width: 100%; color: #fff; background: #173458; border-color: #173458; }
.explanation-action.explanation-preview__button:hover { background: #254a73; border-color: #254a73; }
.explanations .explanation-sharing-heading p { max-width: 34ch; margin-top: 8px; color: #63758a; font-size: .9rem; line-height: 1.6; }
.explanation-action:focus-visible { outline: 3px solid #1b62c5; outline-offset: 3px; }
.explanation-student-preview { background: #f7f8fa; color: #173458; }
.explanation-preview-toolbar { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px; }
.explanation-preview-toolbar { position: sticky; top: 0; z-index: 5; padding: 16px 24px; background: #fff; border-bottom: 1px solid #c8d5e5; }
.explanation-preview-content { padding: clamp(16px, 3vw, 32px); }
@media (prefers-reduced-motion: reduce) { .explanation-tile { transition: none; } }
@media (max-width: 560px) {
    .explanations { padding: 12px 4px 28px; }
    .explanation-detail__heading { margin-bottom: 22px; }
    .explanation-preview { grid-template-columns: 1fr; gap: 18px; padding: 20px; }
    .explanation-preview__binary b { width: 30px; height: 39px; font-size: 1.2rem; }
}
.explanation-preview--book-queries { max-inline-size: 230px; }
.explanation-preview--book-queries { grid-template-columns: minmax(0, 1fr); gap: 0; padding: 0; border-color: #c8d5e5; border-radius: 12px; background: #fff; }
.explanation-preview--book-queries .explanation-preview__icon { min-height: 52px; }
.explanation-preview--book-queries .explanation-preview__icon { border-radius: 11px 11px 0 0; background: #eaf1fb; color: inherit; }
.explanation-preview--book-queries .explanation-preview__copy { display: grid; gap: 8px; padding: 12px 14px; }
.explanation-preview--book-queries .explanation-preview__copy h2 { font-size: 1rem; }
.explanation-preview--book-queries .explanation-preview__copy p { margin: 0; font-size: .875rem; line-height: 1.45; }
.explanation-preview--book-queries .explanation-action { min-height: 44px; padding: 8px 12px; font-size: .875rem; }

.explanations--v4 {
    padding-inline: 0;
    color: var(--v4-ink);
}

.explanations--v4 :is(.explanation-tile, .explanation-card, .explanation-preview) {
    background: var(--v4-card);
    border-color: var(--v4-line);
    color: var(--v4-ink);
}

.explanations--v4 :is(.explanation-tile__preview, .explanation-preview--book-queries .explanation-preview__icon) {
    background: var(--v4-teaching-tint);
}

.explanations--v4 :is(.explanations__back, .explanation-tile__open) {
    color: var(--v4-teaching-ink);
}

.explanation-card.explanation-card--skill-check {
    --skill-check-paper: color-mix(in srgb, var(--skill-check-home-accent) 10%, white);
    --skill-check-ink: color-mix(in srgb, var(--skill-check-home-accent) 22%, #172033);
    --skill-check-border: color-mix(in srgb, var(--skill-check-home-accent) 67%, white);
    background: var(--skill-check-paper);
    border-color: var(--skill-check-border);
}
.explanation-card--skill-check > .explanation-tile {
    background: var(--skill-check-paper);
    color: var(--skill-check-ink);
}
.skill-check-preview {
    justify-content: space-between;
    padding-inline: 16px;
    background: var(--skill-check-home-accent);
    color: white;
}
.skill-check-type {
    padding: 3px 8px;
    border: 1px solid currentColor;
    border-radius: 4px;
    font-size: .75rem;
    line-height: 1.25;
    letter-spacing: .05em;
    text-transform: uppercase;
}
.explanation-card--skill-check .explanation-tile__copy { padding: 14px 16px 12px; }
.explanation-card--skill-check .explanation-tile__title--multiline {
    display: block;
    margin: 0;
    font-size: 1.25rem;
    line-height: 1.25;
}
.explanation-card--skill-check .explanation-tile__title--multiline::first-line {
    color: var(--skill-check-accent);
    font-size: .875rem;
}
.explanation-card--skill-check .explanation-tile__open {
    align-items: center;
    color: var(--skill-check-accent);
}
.explanation-card--skill-check:hover { border-color: var(--skill-check-accent); }
.explanation-card--skill-check > .explanation-tile:focus-visible { outline-color: var(--skill-check-accent); }
@media (prefers-reduced-motion: reduce) { .explanation-action { transition: none; } }
</style>
