import axios from 'axios'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, expect, it, vi } from 'vitest'
import { defineComponent } from 'vue'
import CourseStudentFiles from '@/pages/admin/teaching/overview/components/CourseStudentFiles.vue'

vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn() } }))

afterEach(() => {
    vi.clearAllMocks()
    vi.unstubAllGlobals()
})

it('lists all early-warning types together and uploads to the explicitly selected type', async () => {
    const url = '/api/admin/teaching/courses/18/students/71/files'
    vi.mocked(axios.get).mockResolvedValueOnce({ data: {
        documents: [{ id: 'existing', name: 'Nichtbeurteilung.pdf', folder: 'nichtbeurteilung', url: url + '/existing' }],
        notices: [{ name: 'Sokrates.pdf', folder: 'leistungsabfall', url: '/api/admin/download-fruehwarnung' }],
        submissions: [{ name: 'Arbeit.txt', title: 'Leistungsfeststellung', url: '/api/admin/download-arbeitsdatei' }],
    } })
    vi.mocked(axios.get).mockResolvedValueOnce({ data: [
        { name: 'Sokrates-Original-2026-12-09.pdf', date: '2026-12-09', url: '/api/admin/direct-ovh-original' },
    ] })
    vi.mocked(axios.get).mockRejectedValueOnce(new Error('Nicht verfügbar'))
    vi.mocked(axios.get).mockResolvedValueOnce({ data: [] })
    vi.mocked(axios.post).mockResolvedValueOnce({ data: { id: 'notice', name: 'Original.pdf', folder: 'mahnungen', url: url + '/notice' } })
    const FileInput = defineComponent({ emits: ['update:modelValue'], template: '<input type="file">' })
    const WarningTypeSelect = defineComponent({ emits: ['update:modelValue'], template: '<select />' })
    const wrapper = mount(CourseStudentFiles, {
        props: { courseId: 18, student: { course_student_id: 71, user_id: 17, first_name: 'Beispiel', last_name: 'Person' } },
        global: { stubs: {
            'v-dialog': { template: '<div><slot /></div>' },
            'v-btn': { template: '<button><slot /></button>' },
            'v-card-subtitle': { template: '<div><slot /></div>' },
            'v-file-input': FileInput,
            'v-select': WarningTypeSelect,
            'v-list-item': { props: ['href', 'title', 'subtitle', 'tag'], template: '<div><component :is="tag || \'a\'" :href="href">{{ title }}</component><span>{{ subtitle }}</span></div>' },
        } },
    })
    await flushPromises()
    expect(axios.get).toHaveBeenCalledExactlyOnceWith(url)
    expect(wrapper.findAll('nav button').map(button => button.text())).toEqual(['Dokumente', 'Frühwarnungen', 'Abgaben'])
    const selectFolder = async (label: string) => {
        const button = wrapper.findAll('nav button').find(item => item.text() === label)
        if (!button) throw new Error(`Ordner fehlt: ${label}`)
        await button.trigger('click')
    }

    await selectFolder('Abgaben')
    expect(wrapper.get('a[href="/api/admin/download-arbeitsdatei"]').text()).toBe('Arbeit.txt')
    expect(wrapper.find('form').exists()).toBe(false)
    await selectFolder('Frühwarnungen')
    await flushPromises()
    expect(vi.mocked(axios.get).mock.calls.slice(1).map(([url]) => url)).toEqual(
        ['mahnungen', 'leistungsabfall', 'nichtbeurteilung'].map(folder => `/api/admin/teaching/courses/18/students/71/warnings/${folder}`),
    )
    const original = wrapper.findAll('button').find(button => button.text() === 'Sokrates-Original-2026-12-09.pdf')!
    expect(original.element.parentElement?.textContent).toContain('Mahnung · 2026-12-09')
    expect(original.attributes('href')).toBeUndefined()
    expect(wrapper.get('a[href="/api/admin/download-fruehwarnung"]').element.parentElement?.textContent).toContain('Leistungsabfall')
    expect(wrapper.get('a[href$="/existing"]').element.parentElement?.textContent).toContain('Nichtbeurteilung')
    expect(wrapper.get('[role="alert"]').text()).toContain('nicht geladen werden (Leistungsabfall)')

    const file = new File(['%PDF-1.4'], 'Original.pdf', { type: 'application/pdf' })
    wrapper.getComponent(FileInput).vm.$emit('update:modelValue', file)
    await wrapper.get('form').trigger('submit')
    expect(axios.post).not.toHaveBeenCalled()
    wrapper.getComponent(WarningTypeSelect).vm.$emit('update:modelValue', 'mahnungen')
    await wrapper.get('form').trigger('submit')
    await flushPromises()

    const [postUrl, body] = vi.mocked(axios.post).mock.calls[0]
    expect(postUrl).toBe(url)
    expect(body.get('folder')).toBe('mahnungen')
    expect(body.get('file')).toMatchObject({ name: file.name, size: file.size, type: file.type })
    expect(wrapper.get('a[href$="/notice"]').text()).toBe('Original.pdf')
    await selectFolder('Dokumente')
    expect(wrapper.find('a[href$="/notice"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('Sokrates-Original-2026-12-09.pdf')
    wrapper.unmount()
})

it.each([
    ['Sokrates-Original-2026-12-09.pdf', ''],
    ['edu.FLOW-Versandbestätigung-2026-12-09.pdf', '-eduflow-versandbestaetigung'],
])('opens %s with the course session and only offers a verified PDF for download', async (filename, suffix) => {
    const pdfUrl = `/api/admin/teaching/courses/18/students/71/warnings/mahnungen/2026-12-09-${'a'.repeat(64)}${suffix}`
    const { default: client } = await vi.importActual<typeof import('axios')>('axios')
    const api = client.create({ baseURL: window.location.origin, withCredentials: true })
    vi.mocked(axios.get).mockResolvedValueOnce({ data: { documents: [], notices: [], submissions: [] } })
        .mockResolvedValueOnce({ data: [{ name: filename, date: '2026-12-09', url: pdfUrl }] })
        .mockResolvedValueOnce({ data: [] })
        .mockResolvedValueOnce({ data: [] })
        .mockImplementation(api.get)

    const fetchPdf = vi.fn()
        .mockResolvedValueOnce(new Response(null, { status: 401 }))
        .mockResolvedValueOnce(new Response(null, { status: 419 }))
        .mockResolvedValueOnce(new Response(null, { status: 403 }))
        .mockResolvedValueOnce(Response.error())
        .mockResolvedValueOnce(new Response('<html>Login</html>', { headers: { 'Content-Type': 'text/html' } }))
        .mockResolvedValueOnce(new Response('Not a PDF', { headers: { 'Content-Type': 'application/pdf' } }))
        .mockResolvedValueOnce(new Response('%PDF-1.4\n%%EOF', { headers: { 'Content-Type': 'application/pdf' } }))
    vi.stubGlobal('fetch', fetchPdf)
    const revoke = vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {})
    const createUrl = vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:synthetic-pdf')
    const wrapper = mount(CourseStudentFiles, {
        props: { courseId: 18, student: { course_student_id: 71, user_id: 17 } },
        global: { stubs: {
            'v-dialog': { props: ['modelValue'], template: '<div v-if="modelValue"><slot /></div>' },
            'v-btn': { props: ['href'], template: '<button :href="href"><slot /></button>' },
            'v-list-item': { props: ['title'], template: '<button>{{ title }}</button>' },
            'v-card-subtitle': { template: '<div><slot /></div>' },
        } },
    })
    await flushPromises()
    const buttonNamed = (label: string) => wrapper.findAll('button').find(button => button.text() === label)!
    await buttonNamed('Frühwarnungen').trigger('click')
    await flushPromises()
    const invalidPdf = 'konnte nicht geöffnet werden'
    for (const message of ['Keine gültige Anmeldung', 'Keine gültige Anmeldung', 'keinen Zugriff', invalidPdf, invalidPdf, invalidPdf]) {
        await buttonNamed(filename).trigger('click')
        await flushPromises()
        expect(wrapper.get('[role="alert"]').text()).toContain(message)
        expect(createUrl).not.toHaveBeenCalled()
    }
    await buttonNamed(filename).trigger('click')
    await flushPromises()
    const [request] = fetchPdf.mock.lastCall!
    expect(request.url).toBe(window.location.origin + pdfUrl)
    expect(request.credentials).toBe('include')
    expect(request.mode).toBe('same-origin')
    expect(request.redirect).toBe('manual')
    expect(createUrl).toHaveBeenCalledOnce()
    expect(wrapper.get(`iframe[title="${filename}"]`).attributes('src')).toBe('blob:synthetic-pdf')
    expect(buttonNamed('Herunterladen').attributes('download')).toBe(filename)
    expect(wrapper.find('[role="alert"]').exists()).toBe(false)
    wrapper.unmount()
    expect(revoke).toHaveBeenCalledWith('blob:synthetic-pdf')
    createUrl.mockRestore()
    revoke.mockRestore()
})
