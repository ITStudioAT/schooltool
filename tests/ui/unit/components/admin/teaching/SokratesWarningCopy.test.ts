import axios from 'axios'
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
    expect(order).toContain('private Vorlage „Frühwarnung – formell“ (A26-1982)')
    expect(order).toContain('beide Eltern als Adressaten für die verpflichtende Kenntnisnahme')
    expect(order).toContain('tatsächliche Vorschau')
    expect(order).toContain('warte auf meine ausdrückliche Versandfreigabe')
    expect(order).toContain('Erst nach separater ausdrücklicher Versandfreigabe und geprüftem Versand')
    expect(order).toContain('2026-12-09-<sha256>-eduflow-versandbestaetigung.pdf')
    expect(order).not.toContain('„Zugehörige Dateien“')
    wrapper.unmount()
})

const recipients = [
    { key: 'p1', recipient_type: 'parents', recipient_label: 'Mara Beispiel', email: 'mara@example.test' },
    { key: 'p2', recipient_type: 'parents', recipient_label: 'Max Beispiel', email: 'max@example.test' },
    { key: 's', recipient_type: 'student', recipient_label: 'Beispiel Person', email: 'kind@example.test' },
    { key: 'kv1', recipient_type: 'class_teacher', recipient_label: 'Alex Beispiel', email: 'alex@example.test' },
    { key: 'kv2', recipient_type: 'class_teacher', recipient_label: 'Sascha Beispiel', email: 'sascha@example.test' },
    { key: 'kv3', recipient_type: 'class_teacher', recipient_label: 'Robin Beispiel', available: false, email: null },
]

it.each([
    {
        component: SokratesWarningCopy,
        entry: { student: { first_name: 'Beispiel', last_name: 'Person' }, studentAccountId: 71, entryType: 'FW' },
    },
    {
        component: EduflowWarningDispatch,
        entry: { student: 'Beispiel Person', studentAccountId: 71, recipients, pdfUrl: '/original.pdf' },
    },
])('names both parents and all copy recipients in the preview and clipboard', async ({ component, entry }) => {
    const writeText = vi.fn().mockResolvedValue(undefined)
    vi.stubGlobal('navigator', { clipboard: { writeText } })
    const get = vi.spyOn(axios, 'get').mockResolvedValue({ data: { data: recipients } })
    const wrapper = mount(component, {
        props: {
            ...entry,
            warning: 'Frühwarnung: Mahnung',
            studentClass: '3Z',
            course: { title: 'DGB - 3Z - 1', classes: ['3Z'], school_id: 3, id: 18 },
            date: '2026-12-09',
        },
        global: { stubs: { 'v-btn': { template: '<button><slot /></button>' } } },
    })

    await flushPromises()
    try {
        if (component === SokratesWarningCopy) {
            const [url] = get.mock.calls[0]
            const query = new URL(url, window.location.origin).searchParams
            expect(Object.fromEntries(query)).toEqual({ course_id: '18', user_id: '71', type: 'FW', channel: 'eduflow' })
        }
        await wrapper.get('button').trigger('click')
        await flushPromises()
        const [order] = writeText.mock.lastCall!
        for (const recipient of recipients) {
            const contact = recipient.email
                ? `${recipient.recipient_label} <${recipient.email}>`
                : `${recipient.recipient_label} · Keine E-Mail-Adresse vorhanden`
            expect(wrapper.text()).toContain(contact)
            expect(order).toContain(contact)
        }
        expect(order).toContain('Beide Eltern · Kenntnisnahme')
        expect(order).toContain('Schüler:in · Kopie')
        expect(order).toContain('Alle Klassenvorstände der Klasse · Separate Schul-E-Mail')
        expect(order).toContain('über das zugeordnete Schulpostfach')
        expect(order).toContain('in genau einer Sammelmail')
        expect(order).not.toContain('separate edu.FLOW-Benachrichtigung zur Freigabe')
        expect(order).toContain('warte auf meine ausdrückliche Versandfreigabe')
        expect(order).toContain('Zielordner teaching/students/3/user-71/documents/mahnungen/kurs-18/')
    } finally {
        get.mockRestore()
        wrapper.unmount()
    }
})
