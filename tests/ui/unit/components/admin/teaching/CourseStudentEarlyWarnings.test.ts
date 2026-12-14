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

it('confirms nearby evidence in the same folder when the warning is unique', async () => {
    const get = vi.spyOn(axios, 'get').mockResolvedValue({ data: [
        { date: '2026-12-09', name: 'Sokrates-Original-2026-12-09.pdf' },
        { date: '2026-12-08', name: 'edu.FLOW-Versandbestätigung-2026-12-08.pdf' },
    ] })
    const wrapper = mount(CourseStudentEarlyWarnings, {
        props: {
            courseId: 18,
            membershipId: 71,
            warnings: [{ entry: { id: 1 }, date: '2026-12-11', label: 'Mahnung', folder: 'mahnungen' }],
        },
        global: { stubs: { 'v-icon': true } },
    })

    try {
        await flushPromises()
        const text = wrapper.text()
        expect(text).toContain('Sokrates · Eingetragen')
        expect(text).toContain('edu.FLOW · Versand belegt')
        expect(text).not.toContain('Ohne Beleg')
    } finally {
        wrapper.unmount()
        get.mockRestore()
    }
})

it('does not confirm evidence more than seven days away', async () => {
    const get = vi.spyOn(axios, 'get').mockResolvedValue({ data: [
        { date: '2026-12-04', name: 'Sokrates-Original-2026-12-04.pdf' },
        { date: '2026-12-03', name: 'edu.FLOW-Versandbestätigung-2026-12-03.pdf' },
    ] })
    const wrapper = mount(CourseStudentEarlyWarnings, {
        props: {
            courseId: 18,
            membershipId: 71,
            warnings: [{ entry: { id: 1 }, date: '2026-12-11', label: 'Mahnung', folder: 'mahnungen' }],
        },
        global: { stubs: { 'v-icon': true } },
    })

    try {
        await flushPromises()
        expect(wrapper.text()).toContain('Sokrates · Eingetragen')
        expect(wrapper.text()).toContain('edu.FLOW · Beleg vom 03.12.2026 · Zuordnung offen')
    } finally {
        wrapper.unmount()
        get.mockRestore()
    }
})

it('keeps earlier evidence unassigned when multiple warnings of the same type could match', async () => {
    const get = vi.spyOn(axios, 'get').mockResolvedValue({ data: [
        { date: '2026-12-09', name: 'Sokrates-Original-2026-12-09.pdf' },
        { date: '2026-12-08', name: 'edu.FLOW-Versandbestätigung-2026-12-08.pdf' },
    ] })
    const wrapper = mount(CourseStudentEarlyWarnings, {
        props: {
            courseId: 18,
            membershipId: 71,
            warnings: [
                { entry: { id: 1 }, date: '2026-12-11', label: 'Mahnung', folder: 'mahnungen' },
                { entry: { id: 2 }, date: '2026-12-12', label: 'Mahnung', folder: 'mahnungen' },
            ],
        },
        global: { stubs: { 'v-icon': true } },
    })

    try {
        await flushPromises()
        const text = wrapper.text()
        expect(text).toContain('Sokrates · Beleg vom 09.12.2026 · Zuordnung offen')
        expect(text).toContain('edu.FLOW · Beleg vom 08.12.2026 · Zuordnung offen')
        expect(text).not.toContain('Eingetragen')
        expect(text).not.toContain('Versand belegt')
    } finally {
        wrapper.unmount()
        get.mockRestore()
    }
})
