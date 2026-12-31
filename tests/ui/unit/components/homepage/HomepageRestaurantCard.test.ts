import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { createTestingPinia } from '@pinia/testing'
import { flushPromises, shallowMount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import HomepageIndex from '@/pages/homepage/index/Index.vue'
import { useHomepageStore } from '@/stores/homepage/HomepageStore'

describe('homepage restaurant entry', () => {
    it('keeps the restaurant card inside the app', async () => {
        const school = { id: 1, short_name: 'TEST', long_name: 'Testschule' }
        const pinia = createTestingPinia({
            createSpy: vi.fn,
            initialState: {
                HomepageStore: {
                    config: {
                        schoolLicences: [{ tool_key: 'Restaurant' }],
                        tool_module_statuses: { restaurant: 'active' },
                    },
                },
            },
        })
        vi.mocked(useHomepageStore(pinia).loadLoginSchools).mockResolvedValue({ schools: [school] })
        const push = vi.fn()
        const wrapper = shallowMount(HomepageIndex, {
            global: {
                plugins: [pinia],
                mocks: {
                    $route: { path: '/', query: { school: school.short_name } },
                    $router: { push },
                },
                stubs: { 'v-checkbox': true, 'v-otp-input': true },
            },
        })

        try {
            await flushPromises()
            const card = wrapper.get('.tools-grid button')
            expect(card.text()).toContain('Zum Restaurant')

            await card.trigger('click')

            expect(push).toHaveBeenCalledExactlyOnceWith({ path: '/homepage/restaurant', query: { school: school.short_name } })
        } finally {
            wrapper.unmount()
        }
    })

    it('registers the restaurant page in the homepage router', () => {
        const routerPath = resolve(process.cwd(), 'resources/routes/homepage.js')
        const source = readFileSync(routerPath, 'utf8')

        expect(source).toContain("const Restaurant = () => import('@/pages/homepage/index/Restaurant.vue')")
        expect(source).toContain("{ path: '/homepage/restaurant', component: Restaurant }")
    })

    it('renders the restaurant info text from homepage config', () => {
        const componentPath = resolve(process.cwd(), 'resources/js/pages/homepage/index/Restaurant.vue')
        const source = readFileSync(componentPath, 'utf8')

        expect(source).toContain('SchoolTool Restaurant')
        expect(source).toContain('Aktuelle Speisepl')
        expect(source).toContain("await this.homepageStore.loadConfig(schoolFromUrl, this.$route?.query?.app ?? null)")
        expect(source).toContain("return this.config?.restaurant?.user_information_intro_html || ''")
        expect(source).toContain("return Number(this.config?.restaurant?.orderable_menu_plans_count || 0)")
        expect(source).toContain("return Number(this.config?.restaurant?.visible_menu_plans_count || 0)")
        expect(source).not.toContain('Diese Seite ist aktuell eine interne Vorschau.')
    })

    it('renders restaurant eating times without seconds on the homepage', () => {
        const componentPath = resolve(process.cwd(), 'resources/js/pages/homepage/index/Restaurant.vue')
        const source = readFileSync(componentPath, 'utf8')

        expect(source).toContain('{{ formatEatingTime(et.eating_time) }} Uhr')
        expect(source).toContain("return parts.slice(0, 2).join(':')")
    })
})
