import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, expect, it, vi } from 'vitest'
import EduflowWarningDispatch from '@/pages/admin/teaching/overview/components/EduflowWarningDispatch.vue'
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
    expect(order).toContain('bei jeder Frühwarnung die betroffene Schülerin oder den betroffenen Schüler')
    expect(order).toContain('tatsächliche Vorschau')
    expect(order).toContain('warte auf meine ausdrückliche Versandfreigabe')
    expect(order).toContain('Erst nach separater ausdrücklicher Versandfreigabe und geprüftem Versand')
    expect(order).toContain('2026-12-09-<sha256>-eduflow-versandbestaetigung.pdf')
    expect(order).not.toContain('„Zugehörige Dateien“')
    wrapper.unmount()
})

it.each([
    {
        component: SokratesWarningCopy,
        entry: { student: { first_name: 'Beispiel', last_name: 'Person' }, studentAccountId: 71 },
    },
    {
        component: EduflowWarningDispatch,
        entry: { student: 'Beispiel Person', studentAccountId: 71, recipients: [], pdfUrl: '/original.pdf' },
    },
])('requires the three CDGym information recipients in the copied preview workflow', async ({ component, entry }) => {
    const writeText = vi.fn().mockResolvedValue(undefined)
    vi.stubGlobal('navigator', { clipboard: { writeText } })
    const wrapper = mount(component, {
        props: {
            ...entry,
            warning: 'Frühwarnung: Mahnung',
            studentClass: '3Z',
            course: { title: 'DGB - 3Z - 1', classes: ['3Z'], school_id: 3, id: 18 },
            school: { id: 3, long_name: 'Christian-Doppler-Gymnasium Salzburg' },
            date: '2026-12-09',
        },
        global: { stubs: { 'v-btn': { template: '<button><slot /></button>' } } },
    })

    await wrapper.get('button').trigger('click')
    await flushPromises()

    expect(writeText).toHaveBeenLastCalledWith(expect.stringContaining(
        'bei jeder Frühwarnung die betroffene Schülerin oder den betroffenen Schüler',
    ))
    expect(writeText).toHaveBeenLastCalledWith(expect.stringContaining(
        'Informiere Gerhild Ungeringer und Günther Kron bei jeder Frühwarnung.',
    ))
    expect(writeText).toHaveBeenLastCalledWith(expect.stringContaining('zeige die ausgewählten Personen im Dialog'))
    expect(writeText).toHaveBeenLastCalledWith(expect.stringContaining('separate edu.FLOW-Benachrichtigung'))
    expect(writeText).toHaveBeenLastCalledWith(expect.stringContaining('warte auf meine ausdrückliche Versandfreigabe'))
    expect(writeText).toHaveBeenLastCalledWith(expect.stringContaining(
        'Zielordner teaching/students/3/user-71/documents/mahnungen/kurs-18/',
    ))
    expect(writeText).toHaveBeenLastCalledWith(expect.stringContaining('put-receipt aus dem OVH-Skill'))

    await wrapper.setProps({ school: { id: 4, long_name: 'Christian-Doppler-Gymnasium Salzburg' } })
    await wrapper.get('button').trigger('click')
    await flushPromises()

    expect(writeText).toHaveBeenLastCalledWith(expect.stringContaining('bestätigten Klassenvorstände'))
    expect(writeText).toHaveBeenLastCalledWith(expect.not.stringContaining('Gerhild Ungeringer'))
    wrapper.unmount()
})
