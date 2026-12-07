import { flushPromises, mount } from '@vue/test-utils'
import axios from 'axios'
import { expect, it, vi } from 'vitest'
import MaterialCloudCopy from '@/pages/admin/materialsV2/components/MaterialCloudCopy.vue'

vi.mock('axios', () => ({ default: { post: vi.fn() } }))

it('selects and deselects the complete preview and creates the selected entries locally', async () => {
    const token = 'T'.repeat(64)
    vi.mocked(axios.post)
        .mockResolvedValueOnce({ data: { data: { token, max_bytes: 4096, materials: [
            { id: 11, title: 'Arbeitsblatt', attachments: 1, bytes: 42 },
            { id: 23, title: 'Merkblatt', attachments: 0, bytes: 0 },
        ] } } })
        .mockResolvedValueOnce({ data: { data: { materials: 1, attachments: 1 } } })
    const wrapper = mount(MaterialCloudCopy, {
        global: { stubs: { 'v-btn': { template: '<button><slot /></button>' } } },
    })
    const button = (label: string) => wrapper.findAll('button').find(entry => entry.text() === label)!
    const checked = () => wrapper.findAll<HTMLInputElement>('input[type="checkbox"]').map(entry => entry.element.checked)

    try {
        await button('Vorschau laden').trigger('click')
        await flushPromises()
        expect(button('Alle abwählen').element.disabled).toBe(true)
        expect(button('Lokal anlegen (0)').element.disabled).toBe(true)

        await button('Alle auswählen').trigger('click')
        expect(checked()).toEqual([true, true])
        expect(button('Alle auswählen').element.disabled).toBe(true)
        expect(button('Lokal anlegen (2)').element.disabled).toBe(false)

        await button('Alle abwählen').trigger('click')
        expect(checked()).toEqual([false, false])

        await wrapper.get('input[aria-label="Arbeitsblatt"]').setValue(true)
        await button('Lokal anlegen (1)').trigger('click')
        await flushPromises()
        expect(axios.post).toHaveBeenLastCalledWith('/api/admin/materials-v2/cloud-copy/apply', { token, item_ids: [11] })
        expect(wrapper.text()).toContain('Lokal angelegt')
    } finally {
        wrapper.unmount()
    }
})
