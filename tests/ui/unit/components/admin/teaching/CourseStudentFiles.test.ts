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
        notices: [],
        submissions: [{ name: 'Arbeit.txt', title: 'Leistungsfeststellung', url: '/api/admin/download-arbeitsdatei' }],
    } })
    vi.mocked(axios.post).mockResolvedValueOnce({ data: { id: 'notice', name: 'Original.pdf', url: url + '/notice' } })
    const FileInput = defineComponent({ emits: ['update:modelValue'], template: '<input type="file">' })
    const wrapper = mount(CourseStudentFiles, {
        props: { courseId: 18, student: { course_student_id: 71, first_name: 'Beispiel', last_name: 'Person' } },
        global: { stubs: {
            'v-dialog': { template: '<div><slot /></div>' },
            'v-card-subtitle': { template: '<div><slot /></div>' },
            'v-file-input': FileInput,
            'v-list-item': { props: ['href', 'title'], template: '<a :href="href">{{ title }}</a>' },
        } },
    })
    await flushPromises()
    expect(axios.get).toHaveBeenCalledExactlyOnceWith(url)
    expect(wrapper.get('a[href="/api/admin/download-arbeitsdatei"]').text()).toBe('Arbeit.txt')

    const file = new File(['%PDF-1.4'], 'Original.pdf', { type: 'application/pdf' })
    wrapper.getComponent(FileInput).vm.$emit('update:modelValue', file)
    await wrapper.get('form').trigger('submit')
    await flushPromises()

    const [postUrl, body] = vi.mocked(axios.post).mock.calls[0]
    expect(postUrl).toBe(url)
    expect(body.get('file')).toMatchObject({ name: file.name, size: file.size, type: file.type })
    expect(wrapper.get('a[href$="/notice"]').text()).toBe('Original.pdf')
    wrapper.unmount()
})
