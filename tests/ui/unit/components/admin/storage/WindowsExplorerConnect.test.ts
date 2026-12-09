import { mount } from '@vue/test-utils'
import { expect, it } from 'vitest'
import WindowsExplorerConnect from '@/pages/admin/storage/WindowsExplorerConnect.vue'

it('offers the Windows protocol and a setup link when the app might be missing', async () => {
    const wrapper = mount(WindowsExplorerConnect, {
        global: {
            stubs: {
                'v-btn': { template: '<a @click.prevent><slot /></a>' },
                'v-dialog': { props: ['modelValue'], template: '<section v-if="modelValue" role="dialog"><slot /></section>' },
                'v-card': { template: '<div><slot /></div>' },
                'v-card-title': { template: '<h2><slot /></h2>' },
                'v-card-text': { template: '<div><slot /></div>' },
                'v-card-actions': { template: '<div><slot /></div>' },
                'v-spacer': true,
            },
        },
    })

    try {
        const connect = wrapper.get('a[href="schooltool-explorer:open"]')
        expect(connect.text()).toBe('Mit Windows-Explorer verbinden')
        expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
        await connect.trigger('click')
        expect(wrapper.get('[role="dialog"]').text()).toContain('Geräterichtlinien')
        expect(wrapper.get('[role="dialog"] a[href="/admin/speicher/windows-explorer"]').text()).toBe('Einrichtung und Zugriffe')
    } finally {
        wrapper.unmount()
    }
})
