import { flushPromises, mount, shallowMount } from '@vue/test-utils'
import { afterEach, expect, it, vi } from 'vitest'
import Storage from '@/pages/admin/storage/Storage.vue'
import WindowsExplorerConnect from '@/pages/admin/storage/WindowsExplorerConnect.vue'

const packageUrl = '/admin/speicher/windows-explorer/client'
const label = 'Windows-Explorer-Client herunterladen'
const action = '[aria-label="Windows-Explorer-Client herunterladen"]'

afterEach(() => vi.unstubAllGlobals())

function mountDownload(status: number, contentType: string) {
    const fetch = vi.fn().mockResolvedValue(new Response(null, {
        status,
        headers: { 'Content-Type': contentType },
    }))
    vi.stubGlobal('fetch', fetch)
    const wrapper = mount(WindowsExplorerConnect, {
        global: {
            stubs: {
                'v-tooltip': {
                    props: ['text'],
                    template: '<div :data-tooltip="text"><slot name="activator" :props="{}" /></div>',
                },
                'v-btn': {
                    props: ['href'],
                    template: '<component :is="href ? \'a\' : \'button\'" :href="href"><slot /></component>',
                },
                'v-icon': { props: ['icon'], template: '<span :data-icon="icon" />' },
            },
        },
    })

    return { wrapper, fetch }
}

it.each(['application/msix', 'application/zip'])('links directly to a server-approved %s', async (contentType) => {
    const { wrapper, fetch } = mountDownload(200, contentType)

    try {
        await flushPromises()
        expect(fetch).toHaveBeenCalledExactlyOnceWith(packageUrl, { method: 'head', cache: 'no-store' })
        expect(wrapper.get(action).attributes('href')).toBe(packageUrl)
        expect(wrapper.get(action).attributes('aria-disabled')).toBe('false')
        expect(wrapper.get(action).text()).toContain('Client herunterladen')
        expect(wrapper.get('img').attributes('src')).toBe('/documentation/img/schooltool.ico')
        expect(wrapper.get('[data-icon="mdi-arrow-down"]').exists()).toBe(true)
        expect(wrapper.findAll(`a[href="${packageUrl}"]`)).toHaveLength(1)
        expect(wrapper.get('[data-tooltip]').attributes('data-tooltip')).toBe(label)
        expect(wrapper.find('[role="status"]').exists()).toBe(false)
        expect(wrapper.find('a[href="schooltool-explorer:open"]').exists()).toBe(false)
    } finally {
        wrapper.unmount()
    }
})

it.each([200, 403, 404])('shows an unavailable status when HEAD returns %s with no package', async (status) => {
    const { wrapper } = mountDownload(status, 'text/html')

    try {
        await flushPromises()
        expect(wrapper.get(action).attributes('href')).toBeUndefined()
        expect(wrapper.get(action).attributes('aria-disabled')).toBe('true')
        expect(wrapper.get('[role="status"]').text()).toBe('Der Download ist noch nicht verfügbar.')
    } finally {
        wrapper.unmount()
    }
})

it('keeps pairing and access management reachable through the setup page', () => {
    const wrapper = shallowMount(Storage, {
        global: {
            stubs: {
                'v-container': { template: '<main><slot /></main>' },
                'v-btn': {
                    props: ['href', 'prependIcon'],
                    template: '<a :href="href" :data-icon="prependIcon"><slot /></a>',
                },
            },
        },
    })

    try {
        const settings = wrapper.get('a[href="/admin/speicher/windows-explorer"]')
        expect(settings.text()).toBe('Explorer-Einstellungen')
        expect(settings.attributes('data-icon')).toBe('mdi-cog-outline')
        expect(wrapper.find('a[href="schooltool-explorer:open"]').exists()).toBe(false)
    } finally {
        wrapper.unmount()
    }
})
