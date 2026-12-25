import { afterEach, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import TeachingExplanationGuest from '@/pages/components/TeachingExplanationGuest.vue'

const wrappers = []
const initialUrl = window.location.href
const guestHash = `#${'a'.repeat(48)}`
const numberSystems = { key: 'decimal-to-binary', title: 'Dezimal auf Dual', category: 'Zahlensysteme' }
const raspberryPi = { key: 'raspberry-pi', title: 'Erste Schritte', category: 'Raspberry Pi' }

afterEach(() => {
    wrappers.splice(0).forEach(wrapper => wrapper.unmount())
    window.history.replaceState(null, '', initialUrl)
    vi.unstubAllGlobals()
})

function renderGuest(explanations) {
    const fetchGuest = vi.fn().mockResolvedValue({
        ok: true,
        json: async () => ({ explanations, expires_in: 60 }),
    })
    vi.stubGlobal('fetch', fetchGuest)
    const wrapper = mount(TeachingExplanationGuest, { global: { stubs: { VApp: { template: '<div><slot /></div>' } } } })
    wrappers.push(wrapper)
    return { wrapper, fetchGuest }
}

it('keeps the selected Raspberry Pi subpage and guest fragment in a multi-explanation link', async () => {
    window.history.replaceState(null, '', `/explanations/guest?other=kept${guestHash}`)
    const { wrapper, fetchGuest } = renderGuest([numberSystems, raspberryPi])
    await vi.waitFor(() => expect(wrapper.get('select').element.value).toBe('decimal-to-binary'))
    await wrapper.get('select').setValue('raspberry-pi')
    await vi.waitFor(() => expect(wrapper.get('article h2').text()).toBe('Was ist ein Raspberry Pi Pico 2?'))
    await wrapper.findAll('button').find(button => button.text().includes('Thonny installieren'))!.trigger('click')
    await wrapper.get('[aria-label="Schritt 2: Installieren"]').trigger('click')

    const url = new URL(window.location.href)
    expect(url.searchParams.get('explanation')).toBe('raspberry-pi')
    expect(url.searchParams.get('page')).toBe('installieren')
    expect(url.searchParams.get('other')).toBe('kept')
    expect(url.hash).toBe(guestHash)

    window.history.back()
    await vi.waitFor(() => expect(wrapper.get('article h3').text()).toContain('Thonny herunterladen'))
    window.history.forward()
    await vi.waitFor(() => expect(wrapper.get('article h3').text()).toContain('Installieren und öffnen'))
    expect(fetchGuest).toHaveBeenCalledTimes(2)

    const restored = renderGuest([numberSystems, raspberryPi])
    await vi.waitFor(() => expect(restored.wrapper.get('article h3').text()).toContain('Installieren und öffnen'))
})

it('does not open Raspberry Pi through the URL if the guest link has not shared it', async () => {
    window.history.replaceState(null, '', `/explanations/guest?explanation=raspberry-pi&chapter=ausprobieren&step=eingebaute-led${guestHash}`)
    const { wrapper } = renderGuest([numberSystems])

    await vi.waitFor(() => expect(wrapper.findAll('h1').map(heading => heading.text())).toContain('Dezimal auf Dual'))
    expect(wrapper.find('[aria-labelledby="raspberry-pi-lab-title"]').exists()).toBe(false)
})
