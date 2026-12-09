import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import WorkGroupOverviewPdf from '@/pages/admin/teaching/overview/components/WorkGroupOverviewPdf.vue'

const mountExport = (props: { work: { id?: number, is_group_work: boolean }, disabled?: boolean }) =>
    mount(WorkGroupOverviewPdf, {
        props,
        global: { stubs: { 'v-btn': { template: '<a><slot /></a>' } } },
    })

describe('Gruppenübersicht als PDF', () => {
    it('links to the saved group work PDF', async () => {
        const wrapper = mountExport({ work: { id: 42, is_group_work: true } })
        expect(wrapper.get('a').text()).toBe('Gruppenübersicht als PDF')
        expect(wrapper.get('a').attributes('href')).toBe('/api/admin/teaching/course_works/42/groups-pdf')

        await wrapper.setProps({ disabled: true })
        expect(wrapper.get('a').attributes('href')).toBeUndefined()
    })

    it.each([{ is_group_work: true }, { id: 42, is_group_work: false }])('hides the action for %j', work => {
        expect(mountExport({ work }).find('a').exists()).toBe(false)
    })
})
