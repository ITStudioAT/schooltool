import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, expect, it, vi } from 'vitest'
import SokratesWarningCopy from '@/pages/admin/teaching/overview/components/SokratesWarningCopy.vue'

afterEach(() => vi.unstubAllGlobals())

it.each([
    ['Frühwarnung: Mahnung', 'mahnungen'],
    ['Frühwarnung: Leistungsabfall', 'leistungsabfall'],
    ['Frühwarnung: Nicht beurteilt', 'nichtbeurteilung'],
])('uses the Sokrates Bund chat and copies the correct direct OVH folder for %s', async (warning, folder) => {
    const writeText = vi.fn().mockResolvedValue(undefined)
    vi.stubGlobal('navigator', { clipboard: { writeText } })
    const wrapper = mount(SokratesWarningCopy, {
        props: {
            warning,
            student: { first_name: 'Beispiel', last_name: 'Person' },
            studentAccountId: 71,
            studentClass: '3Z',
            course: { title: 'DGB - 3Z - 1', classes: ['3Z'], school_id: 3, id: 18 },
            date: '2026-12-09',
        },
        global: { stubs: { 'v-btn': { template: '<button><slot /></button>' } } },
    })

    expect(wrapper.get('button').text()).toBe('KI-Auftrag kopieren')
    await wrapper.get('button').trigger('click')
    await flushPromises()

    expect(writeText).toHaveBeenCalledOnce()
    const [order] = writeText.mock.calls[0]
    expect(order).toContain('Verwende für diesen Auftrag den Chat „Sokrates Bund“')
    expect(order).toContain('Lege ihn nur an, wenn er noch fehlt')
    expect(order).toContain('Fach: DGB')
    expect(order).toContain('Schooltool-Kurs: DGB - 3Z - 1')
    expect(order).toContain('ovh-object-storage/SKILL.md')
    expect(order).toContain(`OVH-Zielordner: teaching/students/3/user-71/documents/${folder}/kurs-18/`)
    expect(order).toContain('Ablagedatum für put-pdf: 2026-12-09')
    expect(order).toMatch(/put-pdf aus dem OVH-Skill[\s\S]+Sobald der Sokrates-Eintrag bestätigt und die Ablage in OVH verifiziert ist/)
    expect(order).toContain('edu.FLOW/Mitteilungen erstellen/SKILL.md')
    expect(order).toContain('private Vorlage „Frühwarnung“')
    expect(order).toContain('tatsächliche Vorschau')
    expect(order).toContain('warte auf meine ausdrückliche Versandfreigabe')
    expect(order).not.toContain('„Zugehörige Dateien“')
    wrapper.unmount()
})
