import axios from 'axios'
import { flushPromises, mount } from '@vue/test-utils'
import { expect, it, vi } from 'vitest'
import { defineComponent } from 'vue'
import CourseStudentFiles from '@/pages/admin/teaching/overview/components/CourseStudentFiles.vue'

vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn() } }))

it('loads the selected student folder, posts the selected file and renders its authenticated download', async () => {
    const url = '/api/admin/teaching/courses/18/students/71/files'
    vi.mocked(axios.get).mockResolvedValueOnce({ data: {
        documents: [],
        notices: [{ name: 'Sokrates.pdf', folder: 'leistungsabfall', url: '/api/admin/download-fruehwarnung' }],
        submissions: [{ name: 'Arbeit.txt', title: 'Leistungsfeststellung', url: '/api/admin/download-arbeitsdatei' }],
    } })
    vi.mocked(axios.get).mockResolvedValueOnce({ data: [] })
    vi.mocked(axios.get).mockResolvedValueOnce({ data: [
        { name: 'Sokrates-Original-2026-12-09.pdf', date: '2026-12-09', url: '/api/admin/direct-ovh-original' },
    ] })
    vi.mocked(axios.post).mockResolvedValueOnce({ data: { id: 'notice', name: 'Original.pdf', folder: 'mahnungen', url: url + '/notice' } })
    const FileInput = defineComponent({ emits: ['update:modelValue'], template: '<input type="file">' })
    const wrapper = mount(CourseStudentFiles, {
        props: { courseId: 18, student: { course_student_id: 71, user_id: 17, first_name: 'Beispiel', last_name: 'Person' } },
        global: { stubs: {
            'v-dialog': { template: '<div><slot /></div>' },
            'v-btn': { template: '<button><slot /></button>' },
            'v-card-subtitle': { template: '<div><slot /></div>' },
            'v-file-input': FileInput,
            'v-list-item': { props: ['href', 'title'], template: '<a :href="href">{{ title }}</a>' },
        } },
    })
    await flushPromises()
    expect(axios.get).toHaveBeenCalledExactlyOnceWith(url)
    const selectFolder = async (label: string) => {
        const button = wrapper.findAll('nav button').find(item => item.text() === label)
        if (!button) throw new Error(`Ordner fehlt: ${label}`)
        await button.trigger('click')
    }

    await selectFolder('Abgaben')
    expect(wrapper.get('a[href="/api/admin/download-arbeitsdatei"]').text()).toBe('Arbeit.txt')
    expect(wrapper.find('form').exists()).toBe(false)
    await selectFolder('Leistungsabfall')
    expect(wrapper.get('a[href="/api/admin/download-fruehwarnung"]').text()).toBe('Sokrates.pdf')
    await selectFolder('Mahnungen')
    await flushPromises()
    expect(axios.get).toHaveBeenLastCalledWith('/api/admin/teaching/courses/18/students/71/warnings/mahnungen')
    expect(wrapper.get('a[href="/api/admin/direct-ovh-original"]').text()).toBe('Sokrates-Original-2026-12-09.pdf')
    expect(wrapper.find('a[href="/api/admin/download-fruehwarnung"]').exists()).toBe(false)

    const file = new File(['%PDF-1.4'], 'Original.pdf', { type: 'application/pdf' })
    wrapper.getComponent(FileInput).vm.$emit('update:modelValue', file)
    await wrapper.get('form').trigger('submit')
    await flushPromises()

    const [postUrl, body] = vi.mocked(axios.post).mock.calls[0]
    expect(postUrl).toBe(url)
    expect(body.get('folder')).toBe('mahnungen')
    expect(body.get('file')).toMatchObject({ name: file.name, size: file.size, type: file.type })
    expect(wrapper.get('a[href$="/notice"]').text()).toBe('Original.pdf')
    await selectFolder('Dokumente')
    expect(wrapper.find('a[href$="/notice"]').exists()).toBe(false)
    expect(wrapper.find('a[href="/api/admin/direct-ovh-original"]').exists()).toBe(false)
    wrapper.unmount()
})
