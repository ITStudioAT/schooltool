import axios from 'axios'
import { flushPromises, mount } from '@vue/test-utils'
import { expect, it, vi } from 'vitest'
import CourseStudentEarlyWarnings from '@/pages/admin/teaching/overview/components/CourseStudentEarlyWarnings.vue'

it('matches Sokrates and edu.FLOW evidence independently by warning type and date', async () => {
    const get = vi.spyOn(axios, 'get').mockImplementation(async (url) => {
        if (url.endsWith('leistungsabfall')) throw new Error('Nicht verfügbar')
        return { data: [
            { date: '2026-12-09', name: 'Sokrates-Original-2026-12-09.pdf' },
            { date: '2026-12-10', name: 'edu.FLOW-Versandbestätigung-2026-12-10.pdf' },
        ] }
    })
    const wrapper = mount(CourseStudentEarlyWarnings, {
        props: {
            courseId: 18,
            membershipId: 71,
            warnings: [
                { entry: { id: 1 }, date: '2026-12-09', label: 'Mahnung', folder: 'mahnungen' },
                { entry: { id: 2 }, date: '2026-12-10', label: 'Mahnung', folder: 'mahnungen' },
                { entry: { id: 3, has_sokrates_pdf: true }, date: '2026-12-09', label: 'Leistungsabfall', folder: 'leistungsabfall' },
            ],
        },
        global: { stubs: { 'v-icon': true } },
    })

    try {
        expect(wrapper.text()).toContain('Wird geprüft')
        await flushPromises()
        const [first, second, third] = wrapper.get('[aria-label="Frühwarnungen"]').element.children
        expect(first.textContent).toContain('Sokrates · Eingetragen')
        expect(first.textContent).toContain('edu.FLOW · Ohne Beleg')
        expect(second.textContent).toContain('Sokrates · Ohne Beleg')
        expect(second.textContent).toContain('edu.FLOW · Versand belegt')
        expect(third.textContent).toContain('Sokrates · Eingetragen')
        expect(third.textContent).toContain('edu.FLOW · Prüfung fehlgeschlagen')
        expect(get.mock.calls.map(([url]) => url)).toEqual([
            '/api/admin/teaching/courses/18/students/71/warnings/leistungsabfall',
            '/api/admin/teaching/courses/18/students/71/warnings/mahnungen',
        ])
    } finally {
        wrapper.unmount()
        get.mockRestore()
    }
})
