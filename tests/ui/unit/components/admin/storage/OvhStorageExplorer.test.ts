import { flushPromises, mount } from '@vue/test-utils'
import axios from 'axios'
import { afterEach, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter, RouterView } from 'vue-router'
import OvhStorageExplorer from '@/pages/admin/storage/OvhStorageExplorer.vue'
import OvhStorageTest from '@/pages/admin/storage/OvhStorageTest.vue'
import * as statistics from '@/pages/admin/storage/ovhExplorerStatistics'
import { routes } from '../../../../../../resources/routes/admin.js'

vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn(), patch: vi.fn(), delete: vi.fn() } }))

const capturedAt = 1796566220
const totals = (wrapper: ReturnType<typeof mount>) => wrapper.findAll('dl dd').map(value => value.text())
const row = (wrapper: ReturnType<typeof mount>, name: string) => {
    const match = wrapper.findAll('tbody tr').find(entry => entry.get('td').text() === name)
    return match?.findAll('td').slice(0, 3).map(cell => cell.text())
}
const selectFolder = (wrapper: ReturnType<typeof mount>, name: string) => wrapper.get('nav[aria-label="Ordner"]')
    .findAll('button').find(button => button.text() === name)!.trigger('click')
const folderDialogStubs = {
    'v-dialog': { props: ['persistent'], template: '<div role="dialog" :data-persistent="persistent"><slot /></div>' },
    'v-text-field': {
        props: ['modelValue'],
        template: '<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)">',
    },
}

afterEach(() => {
    vi.mocked(axios.get).mockReset()
    vi.mocked(axios.post).mockReset()
    vi.mocked(axios.patch).mockReset()
    vi.mocked(axios.delete).mockReset()
    vi.restoreAllMocks()
    vi.useRealTimers()
})

async function openStorage(path: string) {
    const router = createRouter({ history: createMemoryHistory(), routes })
    await router.push(path)

    const wrapper = mount(RouterView, {
        global: {
            plugins: [router],
            stubs: {
                'v-container': { template: '<div><slot /></div>' },
                'v-btn-toggle': { template: '<div><slot /></div>' },
                'v-btn': { props: ['to'], template: '<router-link v-if="to" :to="to"><slot /></router-link><button v-else type="button"><slot /></button>' },
                OvhStorageExplorer: true,
                OvhStorageTest: true,
            },
        },
    })

    return { router, wrapper }
}

it.each([false, true])('offers downloads on file rows in either inventory (personal: %s)', async (personal) => {
    const snapshot = { captured_at: capturedAt, folders: ['Ablage'], files: [{ path: 'Übung + Original.pdf', bytes: 42, modified_at: null }] }
    vi.mocked(axios.get).mockResolvedValue({ data: { captured_at: capturedAt, [personal ? 'personal' : 'snapshot']: snapshot } })
    const wrapper = mount(OvhStorageExplorer, { props: { personal } })
    try {
        await flushPromises()
        const download = wrapper.get('[aria-label="Datei „Übung + Original.pdf“ herunterladen"]')
        const url = new URL(download.attributes('href'), 'https://fixture.invalid')
        expect(url.pathname).toBe('/api/admin/speicher/ovh-explorer/download')
        expect(url.searchParams.get('path')).toBe('Übung + Original.pdf')
        expect(url.searchParams.get('personal')).toBe(personal ? '1' : '0')
        expect(wrapper.find('[aria-label="Ordner „Ablage“ herunterladen"]').exists()).toBe(false)
    } finally {
        wrapper.unmount()
    }
})

it('opens Meine Daten from the admin menu and switches between the three storage tabs', async () => {
    const { router, wrapper } = await openStorage('/admin/speicher')
    try {
        expect(router.currentRoute.value.path).toBe('/admin/speicher/meine-daten')
        const nav = wrapper.get('nav')
        const links = nav.findAll('a')
        expect(links.map(link => link.text())).toEqual(['Meine Daten', 'OVH Explorer', 'OVH Tests'])
        const [personal, explorer, tests] = links
        expect(personal.attributes('aria-current')).toBe('page')
        expect(wrapper.getComponent(OvhStorageExplorer).props('personal')).toBe(true)

        await explorer.trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.path).toBe('/admin/speicher/ovh-explorer')
        expect(explorer.attributes('aria-current')).toBe('page')
        expect(wrapper.getComponent(OvhStorageExplorer).props('personal')).toBe(false)

        await tests.trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.path).toBe('/admin/speicher/ovh-cloud')
        expect(tests.attributes('aria-current')).toBe('page')
        expect(wrapper.findComponent(OvhStorageTest).exists()).toBe(true)

        await personal.trigger('click')
        await flushPromises()
        expect(personal.attributes('aria-current')).toBe('page')
        expect(wrapper.getComponent(OvhStorageExplorer).props('personal')).toBe(true)
    } finally {
        wrapper.unmount()
    }
})

it.each([
    ['/admin/speicher/meine-daten', OvhStorageExplorer],
    ['/admin/speicher/ovh-explorer', OvhStorageExplorer],
    ['/admin/speicher/ovh-cloud', OvhStorageTest],
])('opens the requested view directly at %s', async (path, view) => {
    const { router, wrapper } = await openStorage(path)
    try {
        expect(router.currentRoute.value.path).toBe(path)
        expect(wrapper.get('nav a[aria-current="page"]').attributes('href')).toBe(path)
        expect(wrapper.findComponent(view).exists()).toBe(true)
    } finally {
        wrapper.unmount()
    }
})

it('browses only personal files and folders from Hauptordner in Meine Daten', async () => {
    vi.mocked(axios.get).mockResolvedValueOnce({ data: {
        snapshot: { captured_at: capturedAt, folders: ['Gemeinsamer Bestand'], files: [] },
        personal: {
            folders: ['Notizen', 'Notizen/Entwürfe'],
            files: [
                { path: 'Info.pdf', bytes: 1024, modified_at: capturedAt },
                { path: 'Notizen/Entwürfe/Konzept.txt', bytes: 42, modified_at: null },
            ],
        },
        refreshing: false,
    } })

    const wrapper = mount(OvhStorageExplorer, { props: { personal: true } })
    try {
        await flushPromises()
        expect(wrapper.findAll('h2').map(heading => heading.text())).toEqual(['Meine Daten'])
        const tree = wrapper.get('nav[aria-label="Ordner"]')
        const breadcrumbs = wrapper.get('nav[aria-label="Ordnerpfad"]')
        expect(tree.get('[aria-current]').text()).toBe('Hauptordner')
        expect(tree.text()).not.toContain('Gemeinsamer Bestand')
        expect(wrapper.findAll('thead th').slice(0, 3).map(heading => heading.text())).toEqual(['Name', 'Größe', 'Geändert'])
        expect(wrapper.get('thead th:last-child').attributes('aria-label')).toBe('Aktionen')
        expect(row(wrapper, 'Info.pdf')?.slice(0, 2)).toEqual(['Info.pdf', '1 KiB'])
        expect(tree.text()).not.toContain('Entwürfe')

        await tree.get('[aria-label="Aufklappen Notizen"]').trigger('click')
        await selectFolder(wrapper, 'Entwürfe')
        expect(breadcrumbs.findAll('button').map(button => button.text())).toEqual(['Hauptordner', 'Notizen', 'Entwürfe'])
        expect(row(wrapper, 'Konzept.txt')).toEqual(['Konzept.txt', '42 Byte', '–'])

        await breadcrumbs.get('button').trigger('click')
        expect(tree.get('[aria-current]').text()).toBe('Hauptordner')
        expect(row(wrapper, 'Info.pdf')).toBeDefined()
        expect(axios.get).toHaveBeenCalledTimes(1)
    } finally {
        wrapper.unmount()
    }
})

it('blocks edits during another device’s operation and refreshes the folder after it completes', async () => {
    vi.useFakeTimers()
    const snapshot = { captured_at: capturedAt, folders: [], files: [] }
    const personal = { folders: [], files: [] }
    const complete = { busy: false, phase: 'done', revision: 'after' }
    vi.mocked(axios.get)
        .mockResolvedValueOnce({ data: {
            snapshot, personal, operation_status: { busy: true, phase: 'working', revision: 'before' },
        } })
        .mockResolvedValueOnce({ data: { snapshot, personal, operation_status: complete } })
        .mockResolvedValueOnce({ data: {
            snapshot, personal: { folders: ['Neuer Ordner'], files: [] }, operation_status: complete,
        } })

    const wrapper = mount(OvhStorageExplorer, { props: { personal: true } })
    try {
        await flushPromises()
        expect(wrapper.text()).toContain('Eine Speicheraktion läuft auf einem anderen Gerät')
        expect(wrapper.get('[aria-label="Ordner anlegen"]').attributes('disabled')).toBe('true')

        await vi.advanceTimersByTimeAsync(1800)
        await vi.advanceTimersByTimeAsync(1200)
        expect(wrapper.get('nav[aria-label="Ordner"]').text()).toContain('Neuer Ordner')
        expect(wrapper.get('[aria-label="Ordner anlegen"]').attributes('disabled')).toBe('false')
    } finally {
        wrapper.unmount()
    }
})

it('keeps an empty personal root usable and clears it when access is denied', async () => {
    vi.useFakeTimers()
    vi.mocked(axios.get)
        .mockResolvedValueOnce({ data: {
            snapshot: { captured_at: capturedAt, folders: ['Gemeinsamer Bestand'], files: [] },
            personal: { folders: [], files: [] },
            refreshing: false,
        } })
        .mockRejectedValueOnce({ response: { status: 403 } })

    const wrapper = mount(OvhStorageExplorer, { props: { personal: true } })
    try {
        await flushPromises()
        expect(wrapper.get('nav[aria-label="Ordner"]').get('[aria-current]').text()).toBe('Hauptordner')
        expect(wrapper.text()).toContain('Dieser Ordner ist leer.')
        expect(wrapper.find('thead th:first-child [aria-label="Ordner anlegen"]').exists()).toBe(true)
        expect(wrapper.find('button[aria-label="Dateien hinzufügen"]').exists()).toBe(true)

        await vi.advanceTimersByTimeAsync(30000)
        expect(wrapper.text()).toContain('der Zugriff fehlt')
        expect(wrapper.find('nav[aria-label="Ordner"]').exists()).toBe(false)
        expect(wrapper.text()).not.toContain('Gemeinsamer Bestand')
    } finally {
        wrapper.unmount()
    }
})

it('creates and renames a personal folder, opens the result and keeps the dialog usable after a conflict', async () => {
    vi.useFakeTimers()
    const inventory = { captured_at: capturedAt, folders: ['Allgemein'], files: [] }
    for (const folders of [[], ['Notizen'], ['Notizen'], ['Entwürfe']]) {
        vi.mocked(axios.get).mockResolvedValueOnce({ data: {
            snapshot: inventory,
            personal: { folders, files: [] },
            refreshing: false,
        } })
    }
    vi.mocked(axios.post).mockResolvedValueOnce({ data: { path: 'Notizen' } })
    vi.mocked(axios.patch)
        .mockRejectedValueOnce({ response: { status: 409, data: { message: 'Der Zielname ist bereits belegt.' } } })
        .mockResolvedValueOnce({ data: { path: 'Entwürfe' } })

    const wrapper = mount(OvhStorageExplorer, {
        props: { personal: true },
        global: { stubs: folderDialogStubs },
    })
    const selected = () => wrapper.get('nav[aria-label="Ordnerpfad"]').get('[aria-current]').text()

    try {
        await flushPromises()
        expect(wrapper.find('[icon="mdi-pencil-outline"]').exists()).toBe(false)
        await wrapper.get('[aria-label="Ordner anlegen"]').trigger('click')
        expect(wrapper.get('#ovh-folder-action-title').text()).toBe('Ordner anlegen in Hauptordner')
        await wrapper.get('[role="dialog"] input').setValue('Notizen')
        await wrapper.get('form').trigger('submit')
        await flushPromises()
        expect(axios.post).toHaveBeenCalledWith('/api/admin/speicher/meine-daten/ordner', { parent: '', name: 'Notizen' }, expect.any(Object))
        expect(selected()).toBe('Notizen')
        expect(wrapper.text()).toContain('Der Ordner wurde angelegt.')

        await selectFolder(wrapper, 'Hauptordner')
        const rename = wrapper.get('tbody [aria-label="Ordner „Notizen“ umbenennen"]')
        expect(rename.element.nextElementSibling?.getAttribute('aria-label')).toBe('Ordner „Notizen“ löschen')
        await rename.trigger('click')
        await wrapper.get('[role="dialog"] input').setValue('Belegt')
        await wrapper.get('form').trigger('submit')
        await flushPromises()
        expect(wrapper.get('[role="alert"]').text()).toBe('Der Zielname ist bereits belegt.')
        expect(selected()).toBe('Hauptordner')

        await wrapper.get('[role="dialog"] input').setValue('Entwürfe')
        await wrapper.get('form').trigger('submit')
        await flushPromises()
        expect(axios.patch).toHaveBeenLastCalledWith('/api/admin/speicher/meine-daten/ordner', { source: 'Notizen', name: 'Entwürfe' }, expect.any(Object))
        expect(selected()).toBe('Entwürfe')
        expect(wrapper.text()).toContain('Der Ordner wurde umbenannt.')
    } finally {
        wrapper.unmount()
    }
})

it('anchors creation to the displayed folder and retains that path if the browsing selection changes', async () => {
    const snapshot = { captured_at: capturedAt, folders: [], files: [] }
    const parent = 'Materialien/Arbeitsblätter'
    const folders = ['Materialien', parent, 'Notizen']
    vi.mocked(axios.get)
        .mockResolvedValueOnce({ data: { snapshot, personal: { folders, files: [] }, refreshing: false } })
        .mockResolvedValueOnce({ data: { snapshot, personal: { folders: [...folders, `${parent}/Neu`], files: [] }, refreshing: false } })
    vi.mocked(axios.post).mockResolvedValueOnce({ data: { path: `${parent}/Neu` } })

    const wrapper = mount(OvhStorageExplorer, { props: { personal: true }, global: { stubs: folderDialogStubs } })
    try {
        await flushPromises()
        await wrapper.findAll('tbody button').find(button => button.text() === 'Materialien')!.trigger('click')
        await wrapper.findAll('tbody button').find(button => button.text() === 'Arbeitsblätter')!.trigger('click')

        const breadcrumbs = wrapper.get('nav[aria-label="Ordnerpfad"]')
        const tree = wrapper.get('nav[aria-label="Ordner"]')
        expect(breadcrumbs.get('[aria-current]').text()).toBe('Arbeitsblätter')
        expect(tree.get('[aria-current]').text()).toBe('Arbeitsblätter')
        const create = wrapper.get('thead th:first-child [aria-label="Ordner anlegen"]')
        const upload = wrapper.get('button[aria-label="Dateien hinzufügen"]')
        expect(create.attributes('title')).toBe('Ordner anlegen in Hauptordner / Materialien / Arbeitsblätter')
        expect(wrapper.get('v-table').element.nextElementSibling).toBe(upload.element)
        await create.trigger('click')

        const title = wrapper.get('#ovh-folder-action-title')
        const openedTarget = 'Ordner anlegen in Hauptordner / Materialien / Arbeitsblätter'
        expect(title.text()).toBe(openedTarget)
        await selectFolder(wrapper, 'Notizen')
        expect(breadcrumbs.get('[aria-current]').text()).toBe('Notizen')
        expect(tree.get('[aria-current]').text()).toBe('Notizen')
        expect(title.text()).toBe(openedTarget)

        await wrapper.get('[role="dialog"] input').setValue('Neu')
        await wrapper.get('form').trigger('submit')
        await flushPromises()
        expect(axios.post).toHaveBeenCalledExactlyOnceWith(
            '/api/admin/speicher/meine-daten/ordner', { parent, name: 'Neu' }, expect.any(Object),
        )
        expect(breadcrumbs.get('[aria-current]').text()).toBe('Neu')
    } finally {
        wrapper.unmount()
    }
})

it('previews the selected subtree, leaves it intact on cancel and deletes only on confirmation', async () => {
    const snapshot = { captured_at: capturedAt, folders: [], files: [] }
    vi.mocked(axios.get)
        .mockResolvedValueOnce({ data: { snapshot, personal: { folders: ['Materialien', 'Materialien/Alt'], files: [] } } })
        .mockResolvedValueOnce({ data: { snapshot, personal: { folders: ['Materialien'], files: [] } } })
    vi.mocked(axios.post)
        .mockResolvedValueOnce({ data: { token: 'first-preview', source: 'Materialien/Alt', files: 2, folders: 1 } })
        .mockResolvedValueOnce({ data: { token: 'second-preview', source: 'Materialien/Alt', files: 2, folders: 1 } })
    vi.mocked(axios.delete).mockResolvedValueOnce({ data: { path: 'Materialien/Alt' } })

    const wrapper = mount(OvhStorageExplorer, { props: { personal: true }, global: { stubs: folderDialogStubs } })
    try {
        const deleteButton = () => wrapper.get('tbody [aria-label="Ordner „Alt“ löschen"]')
        await flushPromises()
        expect(wrapper.find('[aria-label="Ordner „Hauptordner“ löschen"]').exists()).toBe(false)
        await selectFolder(wrapper, 'Materialien')
        await deleteButton().trigger('click')
        await flushPromises()

        expect(wrapper.get('[role="dialog"]').text()).toContain('Hauptordner / Materialien / Alt')
        expect(wrapper.get('[role="dialog"]').text()).toContain('2 Dateien und 1 Unterordner gelöscht')
        expect(wrapper.get('[role="dialog"]').attributes('data-persistent')).toBe('true')
        expect(wrapper.get('nav[aria-label="Ordnerpfad"]').get('[aria-current]').text()).toBe('Materialien')
        expect(axios.delete).not.toHaveBeenCalled()
        await wrapper.findAll('v-btn').find(button => button.text() === 'Abbrechen')!.trigger('click')
        expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
        expect(axios.delete).not.toHaveBeenCalled()

        await deleteButton().trigger('click')
        await flushPromises()
        await wrapper.get('form').trigger('submit')
        await flushPromises()
        expect(axios.delete).toHaveBeenCalledExactlyOnceWith('/api/admin/speicher/meine-daten/ordner', expect.objectContaining({
            data: { source: 'Materialien/Alt', token: 'second-preview' },
        }))
        expect(wrapper.get('nav[aria-label="Ordnerpfad"]').get('[aria-current]').text()).toBe('Materialien')
        expect(wrapper.text()).toContain('Der Ordner wurde gelöscht.')
    } finally {
        wrapper.unmount()
    }
})

it('uploads to the folder opened in the picker and reports each processed file', async () => {
    const snapshot = { captured_at: capturedAt, folders: [], files: [] }
    const initialFolders = ['Materialien', 'Notizen']
    vi.mocked(axios.get).mockResolvedValue({ data: { snapshot, personal: { folders: initialFolders, files: [] } } })
    vi.mocked(axios.post)
        .mockResolvedValueOnce({ data: { path: 'Wurzel.txt' } })
        .mockResolvedValueOnce({ data: { path: 'Materialien/Neu.txt' } })
        .mockRejectedValueOnce({ response: { status: 409, data: { message: 'Der Zielname ist bereits belegt.' } } })
    const wrapper = mount(OvhStorageExplorer, { props: { personal: true } })
    try {
        await flushPromises()
        const upload = wrapper.get('button[aria-label="Dateien hinzufügen"]')
        const choose = async (names: string[]) => {
            const picker = wrapper.get('input[type="file"]')
            Object.defineProperty(picker.element, 'files', {
                configurable: true,
                value: names.map(name => new File(['abc'], name, { type: 'text/plain' })),
            })
            await picker.trigger('change')
            await flushPromises()
        }

        await upload.trigger('click')
        await choose(['Wurzel.txt'])
        await selectFolder(wrapper, 'Materialien')
        await upload.trigger('click')
        await selectFolder(wrapper, 'Notizen')
        await choose(['Neu.txt', 'Belegt.txt'])

        const uploaded = vi.mocked(axios.post).mock.calls.map(([url, data]) => {
            const form = data as FormData
            return [url, form.get('target'), (form.get('file') as File).name]
        })
        expect(uploaded).toEqual([
            ['/api/admin/speicher/meine-daten/dateien', '{"parent":""}', 'Wurzel.txt'],
            ['/api/admin/speicher/meine-daten/dateien', '{"parent":"Materialien"}', 'Neu.txt'],
            ['/api/admin/speicher/meine-daten/dateien', '{"parent":"Materialien"}', 'Belegt.txt'],
        ])
        expect(wrapper.get('nav[aria-label="Ordnerpfad"]').get('[aria-current]').text()).toBe('Materialien')
        expect(wrapper.text()).toContain('Neu.txt · Hochgeladen')
        expect(wrapper.text()).toContain('Belegt.txt · Der Zielname ist bereits belegt.')
    } finally {
        wrapper.unmount()
    }
})

it('preserves directory levels and empty folders on drop and skips children of a conflicting directory', async () => {
    const snapshot = { captured_at: capturedAt, folders: [], files: [] }
    vi.mocked(axios.get).mockResolvedValue({ data: { snapshot, personal: { folders: ['Materialien'], files: [] } } })
    vi.mocked(axios.post).mockImplementation(async (url, data) => {
        if (url.endsWith('/ordner')) {
            if (data.name === 'Belegt') throw { response: { status: 409, data: { message: 'Der Zielname ist bereits belegt.' } } }
            return { data: { path: `${data.parent}/${data.name}` } }
        }
        const { parent } = JSON.parse(data.get('target'))
        return { data: { path: `${parent}/${data.get('file').name}` } }
    })
    const file = (name: string) => ({ isFile: true, file: (accept: (file: File) => void) => accept(new File(['abc'], name)) })
    const directory = (name: string, ...batches: object[][]) => ({
        name, isDirectory: true,
        createReader: () => ({ readEntries: (accept: (entries: object[]) => void) => accept(batches.shift() ?? []) }),
    })
    const packageEntry = directory('Paket ', [file('Übersicht.txt')], [
        directory('Ebene 1', [directory('Ebene 2', [file('Aufgabe.txt')]), directory('Leer')]),
    ])
    const conflicting = directory('Belegt', [file('Nicht übertragen.txt')])
    const wrapper = mount(OvhStorageExplorer, { props: { personal: true } })
    try {
        await flushPromises()
        await selectFolder(wrapper, 'Materialien')
        await wrapper.get('button[aria-label="Dateien hinzufügen"]').trigger('drop', {
            dataTransfer: { items: [packageEntry, conflicting].map(entry => ({ kind: 'file', webkitGetAsEntry: () => entry })) },
        })
        await flushPromises()

        const sent = vi.mocked(axios.post).mock.calls.map(([url, data]) => url.endsWith('/ordner')
            ? [data.parent, data.name] : [JSON.parse(data.get('target')).parent, data.get('file').name])
        expect(sent).toEqual([
            ['Materialien', 'Paket '],
            ['Materialien/Paket ', 'Übersicht.txt'],
            ['Materialien/Paket ', 'Ebene 1'],
            ['Materialien/Paket /Ebene 1', 'Ebene 2'],
            ['Materialien/Paket /Ebene 1/Ebene 2', 'Aufgabe.txt'],
            ['Materialien/Paket /Ebene 1', 'Leer'],
            ['Materialien', 'Belegt'],
        ])
        expect(wrapper.text()).toContain('Ebene 1/Leer · Ordner angelegt')
        expect(wrapper.text()).toContain('Belegt · Der Zielname ist bereits belegt. Inhalt übersprungen.')
    } finally {
        wrapper.unmount()
    }
})

it('uploads dropped files at root and nested paths and rejects unidentifiable drops without flattening', async () => {
    const snapshot = { captured_at: capturedAt, folders: [], files: [] }
    vi.mocked(axios.get).mockResolvedValue({ data: { snapshot, personal: { folders: ['Materialien'], files: [] } } })
    vi.mocked(axios.post).mockImplementation(async (_, form) => {
        const { parent } = JSON.parse(form.get('target'))
        const file = form.get('file')
        return { data: { path: parent ? `${parent}/${file.name}` : file.name } }
    })
    const wrapper = mount(OvhStorageExplorer, { props: { personal: true } })
    try {
        await flushPromises()
        const area = wrapper.get('button[aria-label="Dateien hinzufügen"]')
        const transfer = (name: string) => ({
            items: [{ kind: 'file', getAsFileSystemHandle: async () => ({ kind: 'file', getFile: async () => new File(['abc'], name) }) }],
        })
        await area.trigger('drop', { dataTransfer: transfer('Wurzel.txt') })
        await flushPromises()
        await selectFolder(wrapper, 'Materialien')
        await area.trigger('drop', { dataTransfer: transfer('Unterordner.txt') })
        await flushPromises()

        await area.trigger('drop', { dataTransfer: { files: [new File(['abc'], 'Nicht lose speichern.txt')] } })
        await flushPromises()
        expect(wrapper.get('[role="alert"]').text()).toContain('nicht eindeutig erkennen')
        const uploaded = vi.mocked(axios.post).mock.calls.map(([url, data]) => [url, data.get('target'), data.get('file').name])
        expect(uploaded).toEqual([
            ['/api/admin/speicher/meine-daten/dateien', '{"parent":""}', 'Wurzel.txt'],
            ['/api/admin/speicher/meine-daten/dateien', '{"parent":"Materialien"}', 'Unterordner.txt'],
        ])
    } finally {
        wrapper.unmount()
    }
})

it('keeps the file extension read-only unless explicitly unlocked and confirms single-file deletion', async () => {
    const snapshot = { captured_at: capturedAt, folders: [], files: [] }
    const files = ['Archiv.tar.gz', '.env', 'Löschen.txt'].map(path => ({ path, bytes: 42, modified_at: null }))
    vi.mocked(axios.get).mockResolvedValue({ data: { snapshot, personal: { folders: [], files } } })
    vi.mocked(axios.patch).mockImplementation(async (_, input) => ({ data: { path: input.name } }))
    vi.mocked(axios.post).mockResolvedValue({ data: { source: 'Löschen.txt', token: 'file-proof', files: 1, folders: 0 } })
    vi.mocked(axios.delete).mockResolvedValue({ data: { path: 'Löschen.txt' } })
    const wrapper = mount(OvhStorageExplorer, { props: { personal: true }, global: { stubs: folderDialogStubs } })
    try {
        await flushPromises()
        const action = (label: string) => wrapper.get(`tbody [aria-label="${label}"]`)
        const rename = action('Datei „Archiv.tar.gz“ umbenennen')
        expect(rename.element.nextElementSibling?.getAttribute('aria-label')).toBe('Datei „Archiv.tar.gz“ löschen')
        await rename.trigger('click')
        const name = () => wrapper.get<HTMLInputElement>('input[label="Dateiname ohne Endung"]')
        const extension = () => wrapper.get<HTMLInputElement>('input[label="Dateiendung"]')
        expect(name().element.value).toBe('Archiv.tar')
        expect(extension().element.value).toBe('gz')
        expect(extension().attributes()).toHaveProperty('readonly')
        await name().setValue('Anderes Archiv')
        await wrapper.get('form').trigger('submit')
        await flushPromises()

        await action('Datei „.env“ umbenennen').trigger('click')
        expect(name().element.value).toBe('.env')
        expect(extension().element.value).toBe('')
        await wrapper.findAll('v-btn').find(button => button.text() === 'Dateiendung ändern')!.trigger('click')
        expect(extension().attributes()).not.toHaveProperty('readonly')
        expect(wrapper.text()).toContain('bleibt das Dateiformat gleich')
        await extension().setValue('local')
        await wrapper.get('form').trigger('submit')
        await flushPromises()
        expect(vi.mocked(axios.patch).mock.calls.map(([url, data]) => [url, data])).toEqual([
            ['/api/admin/speicher/meine-daten/dateien', { source: 'Archiv.tar.gz', name: 'Anderes Archiv.gz', change_extension: false }],
            ['/api/admin/speicher/meine-daten/dateien', { source: '.env', name: '.env.local', change_extension: true }],
        ])

        await action('Datei „Löschen.txt“ löschen').trigger('click')
        await flushPromises()
        expect(wrapper.get('[role="dialog"]').text()).toContain('Hauptordner / Löschen.txt')
        expect(wrapper.get('[role="dialog"]').attributes('data-persistent')).toBe('true')
        expect(axios.delete).not.toHaveBeenCalled()
        await wrapper.get('form').trigger('submit')
        await flushPromises()
        expect(axios.delete).toHaveBeenCalledExactlyOnceWith('/api/admin/speicher/meine-daten/dateien', expect.objectContaining({
            data: { source: 'Löschen.txt', token: 'file-proof' },
        }))
    } finally {
        wrapper.unmount()
    }
})

it('supports transfers between both panes and sends a request only for a valid drop followed by a choice', async () => {
    const snapshot = { captured_at: capturedAt, folders: [], files: [] }
    const folders = ['Archiv', 'Links', 'Rechts']
    const files = [{ path: 'Wurzel.txt', bytes: 42, modified_at: null }]
    vi.mocked(axios.get).mockImplementation(async () => ({ data: { snapshot, personal: { folders: [...folders], files: [...files] } } }))
    let confirmMove!: () => void
    vi.mocked(axios.post).mockImplementation(async (_, input) => {
        const path = `${input.parent}/${input.source}`
        if (input.action === 'move') {
            await new Promise<void>(resolve => { confirmMove = resolve })
            files.splice(0, 1, { path, bytes: 42, modified_at: null })
        } else {
            folders.push(path)
        }
        return { data: { path } }
    })
    const wrapper = mount(OvhStorageExplorer, { props: { personal: true }, global: { stubs: folderDialogStubs } })
    try {
        await flushPromises()
        const tree = (name: string) => wrapper.get('nav[aria-label="Ordner"]').findAll('button').find(button => button.text() === name)!
        const tableRow = (name: string) => wrapper.findAll('tbody tr').find(row => row.get('td').text() === name)!
        const transfer = async (source: ReturnType<typeof tree>, target: ReturnType<typeof tree>) => {
            const values = new Map<string, string>()
            const dataTransfer = {
                types: [] as string[],
                setData(type: string, value: string) { this.types.push(type); values.set(type, value) },
                getData(type: string) { return values.get(type) ?? '' },
            }
            await source.trigger('dragstart', { dataTransfer })
            await target.trigger('dragover', { dataTransfer })
            await target.trigger('drop', { dataTransfer })
        }
        const choose = async (action: string) => {
            await wrapper.get('[role="dialog"]').findAll('v-btn').find(button => button.text() === action)!.trigger('click')
            await flushPromises()
        }

        await transfer(tree('Links'), tree('Hauptordner'))
        expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
        expect(wrapper.text()).toContain('Der Eintrag liegt bereits in diesem Ordner.')
        await transfer(tree('Links'), tree('Rechts'))
        expect(wrapper.get('[role="dialog"]').text()).toContain('Hauptordner / Links')
        expect(wrapper.get('[role="dialog"]').text()).toContain('Hauptordner / Rechts')
        expect(axios.post).not.toHaveBeenCalled()
        await choose('Kopieren')

        await selectFolder(wrapper, 'Hauptordner')
        await transfer(tableRow('Wurzel.txt').get('span[draggable="true"]'), tree('Rechts'))
        await choose('Verschieben')
        const movingDialog = wrapper.get('[role="dialog"]')
        expect(movingDialog.attributes('data-persistent')).toBe('true')
        for (const button of movingDialog.findAll('v-btn')) {
            expect(button.attributes('disabled')).toBe('true')
            await button.trigger('click')
        }
        expect(axios.post).toHaveBeenCalledTimes(2)
        expect(wrapper.text()).toContain('wird verschoben nach Hauptordner / Rechts')
        expect(wrapper.text()).not.toContain('Die Datei wurde verschoben.')
        confirmMove()
        await flushPromises()
        expect(wrapper.text()).toContain('Die Datei wurde verschoben.')
        await selectFolder(wrapper, 'Hauptordner')
        await transfer(tree('Links'), tableRow('Rechts'))
        await choose('Abbrechen')
        await transfer(tableRow('Links').get('button'), tableRow('Archiv'))
        await choose('Kopieren')

        expect(vi.mocked(axios.post).mock.calls.map(([url, data]) => [url, data])).toEqual([
            ['/api/admin/speicher/meine-daten/uebertragen', { source: 'Links', parent: 'Rechts', file: false, action: 'copy' }],
            ['/api/admin/speicher/meine-daten/uebertragen', { source: 'Wurzel.txt', parent: 'Rechts', file: true, action: 'move' }],
            ['/api/admin/speicher/meine-daten/uebertragen', { source: 'Links', parent: 'Archiv', file: false, action: 'copy' }],
        ])
    } finally {
        wrapper.unmount()
    }
})

it('waits for the server and replaces a stale inventory after copying from the tree to a higher ancestor', async () => {
    vi.useFakeTimers()
    const snapshot = { captured_at: capturedAt, folders: [], files: [] }
    const personal = {
        folders: ['Zwischenordner', 'Zwischenordner/Beispielordner', 'Zwischenordner/Beispielordner/Archiv'],
        files: ['Eins', 'Zwei'].map(name => ({ path: `Zwischenordner/Beispielordner/${name}.txt`, bytes: 42, modified_at: null })),
    }
    const afterCopy = {
        folders: [...personal.folders, 'Beispielordner', 'Beispielordner/Archiv'],
        files: [...personal.files, ...personal.files.map(file => ({ ...file, path: file.path.replace('Zwischenordner/', '') }))],
    }
    vi.mocked(axios.get)
        .mockResolvedValueOnce({ data: { snapshot, personal } })
        .mockResolvedValueOnce({ data: { snapshot, personal, refreshing: true } })
        .mockResolvedValueOnce({ data: { snapshot, personal, refreshing: false } })
        .mockResolvedValueOnce({ data: { snapshot, personal: afterCopy, refreshing: false } })
    let confirmCopy!: (response: { data: { path: string } }) => void
    vi.mocked(axios.post).mockImplementationOnce(() => new Promise(resolve => { confirmCopy = resolve }))
    const wrapper = mount(OvhStorageExplorer, { props: { personal: true }, global: { stubs: folderDialogStubs } })
    try {
        await flushPromises()
        await selectFolder(wrapper, 'Zwischenordner')
        const tree = wrapper.get('nav[aria-label="Ordner"]')
        const source = tree.findAll('button').find(button => button.text() === 'Beispielordner')!
        const root = tree.findAll('button').find(button => button.text() === 'Hauptordner')!
        const values = new Map<string, string>()
        const dataTransfer = {
            types: [] as string[],
            setData(type: string, value: string) { this.types.push(type); values.set(type, value) },
            getData(type: string) { return values.get(type) ?? '' },
        }
        await source.trigger('dragstart', { dataTransfer })
        await root.trigger('dragover', { dataTransfer })
        await root.trigger('drop', { dataTransfer })
        await wrapper.get('[role="dialog"]').findAll('v-btn').find(button => button.text() === 'Kopieren')!.trigger('click')
        expect(axios.post).toHaveBeenCalledExactlyOnceWith('/api/admin/speicher/meine-daten/uebertragen', {
            source: 'Zwischenordner/Beispielordner', parent: '', file: false, action: 'copy',
        }, expect.any(Object))
        expect(wrapper.text()).toContain('wird kopiert nach Hauptordner')
        const copyingDialog = wrapper.get('[role="dialog"]')
        expect(copyingDialog.attributes('data-persistent')).toBe('true')
        expect(copyingDialog.findAll('v-btn').every(button => button.attributes('disabled') === 'true')).toBe(true)
        await vi.advanceTimersByTimeAsync(30000)
        expect(axios.get).toHaveBeenCalledTimes(1)
        expect(wrapper.text()).not.toContain('Der Ordner wurde kopiert.')

        confirmCopy({ data: { path: 'Beispielordner' } })
        await flushPromises()
        await vi.advanceTimersByTimeAsync(1800)
        expect(wrapper.text()).toContain('Ordnerinhalt wird aktualisiert')
        expect(wrapper.text()).not.toContain('Der Ordner wurde kopiert.')
        await vi.advanceTimersByTimeAsync(1200)
        expect(axios.get).toHaveBeenCalledTimes(4)
        expect(wrapper.text()).toContain('Der Ordner wurde kopiert.')
        expect(tree.get('[aria-current]').text()).toBe('Hauptordner')
        expect(row(wrapper, 'Beispielordner')).toBeDefined()
        await wrapper.findAll('tbody button').find(button => button.text() === 'Beispielordner')!.trigger('click')
        expect(row(wrapper, 'Eins.txt')).toBeDefined()
        expect(row(wrapper, 'Zwei.txt')).toBeDefined()
        expect(row(wrapper, 'Archiv')).toBeDefined()
    } finally {
        wrapper.unmount()
    }
})

it('opens an ancestor from the breadcrumb and updates the opened folder only after confirmed changes', async () => {
    const snapshot = { captured_at: capturedAt, folders: [], files: [] }
    const original = { folders: ['Oberordner', 'Oberordner/Beispielordner'], files: [] }
    const renamed = { folders: ['Oberordner', 'Oberordner/Neu'], files: [] }
    const deleted = { folders: ['Oberordner'], files: [] }
    let publishRename!: (response: object) => void
    vi.mocked(axios.get)
        .mockResolvedValueOnce({ data: { snapshot, personal: original } })
        .mockResolvedValueOnce({ data: { snapshot, personal: original } })
        .mockImplementationOnce(() => new Promise(resolve => { publishRename = resolve }))
        .mockResolvedValueOnce({ data: { snapshot, personal: deleted } })
    vi.mocked(axios.patch)
        .mockRejectedValueOnce({ response: { status: 409, data: { message: 'Der Zielname ist bereits belegt.' } } })
        .mockResolvedValueOnce({ data: { path: 'Oberordner/Neu' } })
    vi.mocked(axios.post).mockResolvedValueOnce({ data: { token: 'preview', source: 'Oberordner/Neu', files: 0, folders: 0 } })
    vi.mocked(axios.delete).mockResolvedValueOnce({ data: { path: 'Oberordner/Neu' } })
    const wrapper = mount(OvhStorageExplorer, { props: { personal: true }, global: { stubs: folderDialogStubs } })
    try {
        await flushPromises()
        const trail = wrapper.get('nav[aria-label="Ordnerpfad"]')
        const current = () => trail.get('[aria-current]').text()
        expect(trail.find('[icon="mdi-pencil-outline"]').exists()).toBe(false)
        expect(trail.find('[icon="mdi-trash-can-outline"]').exists()).toBe(false)
        await selectFolder(wrapper, 'Oberordner')
        await selectFolder(wrapper, 'Beispielordner')
        await trail.findAll('button').find(button => button.text() === 'Oberordner')!.trigger('click')
        expect(trail.find('[aria-label="Ordner „Oberordner“ umbenennen"]').exists()).toBe(true)
        await selectFolder(wrapper, 'Beispielordner')

        await trail.get('[aria-label="Ordner „Beispielordner“ umbenennen"]').trigger('click')
        await wrapper.get('[role="dialog"] input').setValue('Belegt')
        await wrapper.get('form').trigger('submit')
        await flushPromises()
        expect(current()).toBe('Beispielordner')
        expect(wrapper.get('[role="alert"]').text()).toBe('Der Zielname ist bereits belegt.')

        await wrapper.get('[role="dialog"] input').setValue('Neu')
        await wrapper.get('form').trigger('submit')
        await flushPromises()
        expect(current()).toBe('Beispielordner')
        expect(wrapper.text()).toContain('Ordnerinhalt wird aktualisiert')
        expect(trail.get('[aria-label="Ordner „Beispielordner“ löschen"]').attributes()).toHaveProperty('disabled')
        publishRename({ data: { snapshot, personal: renamed } })
        await flushPromises()
        expect(current()).toBe('Neu')

        await trail.get('[aria-label="Ordner „Neu“ löschen"]').trigger('click')
        await flushPromises()
        const dialog = wrapper.get('[role="dialog"]')
        expect(dialog.attributes('data-persistent')).toBe('true')
        expect(dialog.text()).toContain('Hauptordner / Oberordner / Neu')
        expect(dialog.text()).toContain('Der ausgewählte Ordner ist leer.')
        expect(current()).toBe('Neu')
        await wrapper.get('form').trigger('submit')
        await flushPromises()
        expect(current()).toBe('Oberordner')
        expect(wrapper.text()).toContain('Der Ordner wurde gelöscht.')
    } finally {
        wrapper.unmount()
    }
})

it('locks the personal browser through a delayed refresh and releases it after success or failure', async () => {
    vi.useFakeTimers()
    const snapshot = { captured_at: capturedAt, folders: [], files: [] }
    const personal = { folders: ['Oberordner', 'Oberordner/Alt'], files: [] }
    let finishRequest!: (response: object) => void
    let failRequest!: (error: object) => void
    const result = () => ({ data: { snapshot, personal, refreshing: false } })
    vi.mocked(axios.get)
        .mockResolvedValueOnce(result())
        .mockImplementationOnce(() => new Promise(resolve => { finishRequest = resolve }))
        .mockResolvedValueOnce(result())
        .mockImplementationOnce(() => new Promise((_, reject) => { failRequest = reject }))
    const wrapper = mount(OvhStorageExplorer, { props: { personal: true } })
    try {
        await flushPromises()
        await selectFolder(wrapper, 'Oberordner')
        const refresh = wrapper.findAll('v-btn').find(button => button.text() === 'Aktualisieren')!
        const browser = wrapper.get('.ovh-explorer__layout')
        await refresh.trigger('click')
        expect(wrapper.text()).toContain('Wird aktualisiert …')
        expect(browser.element.parentElement?.getAttribute('aria-busy')).toBe('true')
        expect(browser.attributes()).toHaveProperty('inert')
        const disabled = ['nav[aria-label="Ordner"] button', 'nav[aria-label="Ordnerpfad"] button',
            'tbody button', '[aria-label="Ordner „Oberordner“ löschen"]', '[aria-label="Ordner anlegen"]',
            'button[aria-label="Dateien hinzufügen"]']
        for (const selector of disabled) expect(browser.get(selector).attributes()).toHaveProperty('disabled')
        await refresh.trigger('click')
        await selectFolder(wrapper, 'Hauptordner')
        expect(axios.get).toHaveBeenCalledTimes(2)
        expect(browser.get('nav[aria-label="Ordner"]').get('[aria-current]').text()).toBe('Oberordner')

        finishRequest({ data: { snapshot, personal, refreshing: true } })
        await flushPromises()
        expect(browser.attributes()).toHaveProperty('inert')
        await vi.advanceTimersByTimeAsync(1800)
        expect(browser.attributes()).not.toHaveProperty('inert')
        expect(browser.element.parentElement?.getAttribute('aria-busy')).toBe('false')
        await selectFolder(wrapper, 'Hauptordner')
        expect(browser.get('nav[aria-label="Ordner"]').get('[aria-current]').text()).toBe('Hauptordner')

        await refresh.trigger('click')
        expect(browser.attributes()).toHaveProperty('inert')
        failRequest({ response: { status: 503 } })
        await flushPromises()
        expect(browser.attributes()).not.toHaveProperty('inert')
        expect(refresh.attributes('disabled')).not.toBe('true')
        expect(wrapper.text()).toContain('Aktualisierung fehlgeschlagen')
        await selectFolder(wrapper, 'Oberordner')
        expect(browser.get('nav[aria-label="Ordner"]').get('[aria-current]').text()).toBe('Oberordner')
    } finally {
        wrapper.unmount()
    }
})

it('retries a failed personal read and keeps the tree usable when a background request times out', async () => {
    vi.useFakeTimers()
    let rejectPoll!: (error: object) => void
    vi.mocked(axios.get)
        .mockRejectedValueOnce({ response: { status: 503 } })
        .mockResolvedValueOnce({ data: {
            captured_at: capturedAt,
            personal: { folders: ['Neu'], files: [] },
            operation_status: { busy: true, phase: 'working' },
        } })
        .mockImplementationOnce(() => new Promise((_, reject) => { rejectPoll = reject }))

    const wrapper = mount(OvhStorageExplorer, { props: { personal: true } })
    try {
        await flushPromises()
        expect(axios.get).toHaveBeenLastCalledWith('/api/admin/speicher/ovh-explorer?personal=1', expect.any(Object))
        expect(wrapper.text()).toContain('Der persönliche Ordner konnte nicht gelesen werden.')
        const refresh = wrapper.findAll('v-btn').find(button => button.text() === 'Aktualisieren')!
        expect(refresh.attributes('disabled')).not.toBe('true')
        await refresh.trigger('click')
        await flushPromises()
        expect(axios.get).toHaveBeenLastCalledWith('/api/admin/speicher/ovh-explorer?personal=1&refresh=1', expect.any(Object))
        const browser = wrapper.get('.ovh-explorer__layout')
        expect(browser.text()).toContain('Neu')

        await vi.advanceTimersByTimeAsync(1800)
        expect(browser.attributes()).not.toHaveProperty('inert')
        rejectPoll({ code: 'ECONNABORTED' })
        await flushPromises()
        expect(wrapper.text()).toContain('Der persönliche Speicher antwortet zu langsam.')
        expect(refresh.attributes('disabled')).not.toBe('true')
        await selectFolder(wrapper, 'Neu')
        expect(browser.get('nav[aria-label="Ordner"]').get('[aria-current]').text()).toBe('Neu')
    } finally {
        wrapper.unmount()
    }
})

it('keeps the expanded insertion gap stable and moves a child to the parent of the marked row', async () => {
    const snapshot = { captured_at: capturedAt, folders: [], files: [] }
    const initial = { folders: ['Oberordner', 'Oberordner/Excel'], files: [] }
    const moved = { folders: ['Oberordner', 'Excel'], files: [{ path: 'Excel/Tabelle.txt', bytes: 42, modified_at: null }] }
    vi.mocked(axios.get)
        .mockResolvedValueOnce({ data: { snapshot, personal: initial } })
        .mockResolvedValueOnce({ data: { snapshot, personal: moved } })
    vi.mocked(axios.post).mockResolvedValueOnce({ data: { path: 'Excel' } })
    const wrapper = mount(OvhStorageExplorer, { props: { personal: true }, global: { stubs: folderDialogStubs } })
    try {
        await flushPromises()
        await selectFolder(wrapper, 'Oberordner')
        const tree = wrapper.get('nav[aria-label="Ordner"]')
        const button = (name: string) => tree.findAll('button').find(folder => folder.text() === name)!
        const row = tree.findAll('li').find(entry => entry.findAll('button').some(folder => folder.text() === 'Oberordner'))!
        vi.spyOn(row.element, 'getBoundingClientRect').mockImplementation(() => new DOMRect(0, 100, 240,
            row.classes('ovh-explorer__tree-row--inserting') ? 58 : 36))
        const data = new Map<string, string>()
        const dataTransfer = {
            types: [] as string[],
            setData(type: string, value: string) { this.types.push(type); data.set(type, value) },
            getData(type: string) { return data.get(type) ?? '' },
        }

        await button('Excel').trigger('dragstart', { dataTransfer })
        await row.trigger('dragover', { dataTransfer, clientY: 125 })
        expect(wrapper.text()).toContain('Der Eintrag liegt bereits in diesem Ordner.')
        expect(row.find('.ovh-explorer__insert-gap').exists()).toBe(false)
        await row.trigger('dragover', { dataTransfer, clientY: 103 })
        const gap = row.get('.ovh-explorer__insert-gap')
        expect(gap.text()).toBe('In Hauptordner ablegen')
        vi.spyOn(gap.element, 'getBoundingClientRect').mockReturnValue(new DOMRect(0, 100, 240, 22))
        await row.trigger('dragover', { dataTransfer, clientY: 119 })
        expect(row.classes('ovh-explorer__tree-row--inserting')).toBe(true)
        await row.trigger('drop', { dataTransfer, clientY: 119 })
        expect(wrapper.get('[role="dialog"]').text()).toContain('Zielordner Hauptordner')
        expect(axios.post).not.toHaveBeenCalled()
        await wrapper.get('[role="dialog"]').findAll('v-btn').find(entry => entry.text() === 'Abbrechen')!.trigger('click')
        expect(axios.post).not.toHaveBeenCalled()

        await button('Excel').trigger('dragstart', { dataTransfer })
        await row.trigger('dragover', { dataTransfer, clientY: 103 })
        await row.trigger('drop', { dataTransfer, clientY: 103 })
        await wrapper.get('[role="dialog"]').findAll('v-btn').find(entry => entry.text() === 'Verschieben')!.trigger('click')
        await flushPromises()
        expect(axios.post).toHaveBeenCalledExactlyOnceWith('/api/admin/speicher/meine-daten/uebertragen', {
            source: 'Oberordner/Excel', parent: '', file: false, action: 'move',
        }, expect.any(Object))
        expect(tree.get('[aria-current]').text()).toBe('Hauptordner')
        expect(wrapper.findAll('tbody button').map(entry => entry.text())).toEqual(['Excel', 'Oberordner'])
    } finally {
        wrapper.unmount()
    }
})

it('keeps totals unknown until an empty production snapshot arrives', async () => {
    vi.useFakeTimers()
    vi.mocked(axios.get)
        .mockResolvedValueOnce({ data: { snapshot: null, refreshing: true, failed_at: null } })
        .mockResolvedValueOnce({ data: { snapshot: { captured_at: capturedAt, folders: [], files: [] }, refreshing: false } })
    const wrapper = mount(OvhStorageExplorer)
    try {
        await flushPromises()
        expect(wrapper.findAll('dl dt').map(value => value.text())).toEqual(['Ordner', 'Dateien', 'Belegter Speicher'])
        expect(totals(wrapper)).toEqual(['–', '–', '–'])
        expect(wrapper.get('[role="status"]').text()).toContain('OVH-Bestand wird geladen')
        expect(wrapper.find('time').exists()).toBe(false)
        expect(wrapper.text()).not.toContain('Dieser Ordner ist leer')
        expect(axios.get).toHaveBeenCalledExactlyOnceWith('/api/admin/speicher/ovh-explorer', expect.any(Object))

        await vi.advanceTimersByTimeAsync(1800)
        expect(wrapper.text()).toContain('Dieser Ordner ist leer')
        await vi.advanceTimersByTimeAsync(1)
        expect(totals(wrapper)).toEqual(['0', '0', '0 Byte'])
        expect(wrapper.get('[role="status"] time').attributes('datetime')).toBe(new Date(capturedAt * 1000).toISOString())
        expect(wrapper.text()).toContain('Dieser Ordner ist leer')
    } finally {
        wrapper.unmount()
    }
})

it('uses one cached snapshot for nested folder sizes, bucket totals and capture time through a refresh', async () => {
    vi.useFakeTimers()
    const snapshot = {
        captured_at: capturedAt,
        folders: ['Unterricht', 'Unterricht/Übungen', 'Unterricht/Übungen/Mathe', 'Unterricht/Leer', 'Unterricht-Archiv'],
        files: [
            { path: 'Info.pdf', bytes: 4096, modified_at: capturedAt },
            { path: 'Unterricht/Übersicht.pdf', bytes: 1024, modified_at: capturedAt },
            { path: 'Unterricht/Übungen/Mathe/Änderung.pdf', bytes: 2048, modified_at: capturedAt },
            { path: 'Unterricht-Archiv/Alt.pdf', bytes: 512, modified_at: null },
        ],
    }
    const updatedSnapshot = {
        captured_at: capturedAt + 60,
        folders: ['Unterricht', 'Unterricht/Leer', 'Unterricht-Archiv'],
        files: snapshot.files.filter(file => !file.path.includes('/Mathe/')),
    }
    vi.mocked(axios.get)
        .mockResolvedValueOnce({ data: { snapshot, refreshing: true, failed_at: null } })
        .mockResolvedValueOnce({ data: { snapshot, refreshing: false, failed_at: capturedAt + 30 } })
        .mockResolvedValueOnce({ data: { snapshot: updatedSnapshot, refreshing: false, failed_at: null } })
    const wrapper = mount(OvhStorageExplorer)
    try {
        await flushPromises()
        expect(wrapper.text()).toContain('Kennzahlen werden berechnet')
        expect(totals(wrapper)).toEqual(['–', '–', '–'])
        expect(row(wrapper, 'Info.pdf')?.slice(0, 2)).toEqual(['Info.pdf', '4 KiB'])
        await selectFolder(wrapper, 'Unterricht')
        expect(row(wrapper, 'Übungen')).toEqual(['Übungen', '–', '–'])

        await vi.advanceTimersByTimeAsync(1)
        expect(totals(wrapper)).toEqual(['5', '4', '7,5 KiB'])
        await selectFolder(wrapper, 'Hauptordner')
        expect(row(wrapper, 'Unterricht')).toEqual(['Unterricht', '3 KiB', '–'])
        expect(row(wrapper, 'Unterricht-Archiv')).toEqual(['Unterricht-Archiv', '512 Byte', '–'])
        await selectFolder(wrapper, 'Unterricht')
        expect(row(wrapper, 'Übungen')).toEqual(['Übungen', '2 KiB', '–'])
        expect(row(wrapper, 'Leer')).toEqual(['Leer', '0 Byte', '–'])
        await selectFolder(wrapper, 'Leer')
        expect(wrapper.text()).toContain('Dieser Ordner ist leer')
        await selectFolder(wrapper, 'Übungen')
        expect(row(wrapper, 'Mathe')).toEqual(['Mathe', '2 KiB', '–'])
        await selectFolder(wrapper, 'Mathe')
        expect(row(wrapper, 'Änderung.pdf')?.slice(0, 2)).toEqual(['Änderung.pdf', '2 KiB'])
        expect(wrapper.get('tbody time').attributes('datetime')).toBe(new Date(capturedAt * 1000).toISOString())

        await vi.advanceTimersByTimeAsync(1800)
        expect(wrapper.get('[role="status"]').text()).toContain('Aktualisierung fehlgeschlagen')
        expect(wrapper.get('[role="status"] time').attributes('datetime')).toBe(new Date(capturedAt * 1000).toISOString())
        expect(totals(wrapper)).toEqual(['5', '4', '7,5 KiB'])

        await vi.advanceTimersByTimeAsync(30001)
        expect(wrapper.get('nav[aria-label="Ordnerpfad"]').get('[aria-current]').text()).toBe('Unterricht')
        expect(wrapper.text()).not.toContain('Änderung.pdf')
        expect(wrapper.get('[role="status"] time').attributes('datetime')).toBe(new Date((capturedAt + 60) * 1000).toISOString())
        expect(totals(wrapper)).toEqual(['3', '3', '5,5 KiB'])
        await selectFolder(wrapper, 'Hauptordner')
        expect(row(wrapper, 'Unterricht')).toEqual(['Unterricht', '1 KiB', '–'])
    } finally {
        wrapper.unmount()
    }
})

it('keeps the cached tree usable during a slow calculation and recovers from a statistics error', async () => {
    vi.useFakeTimers()
    const snapshot = {
        captured_at: capturedAt,
        folders: ['Kurs'],
        files: [{ path: 'Kurs/Datei.txt', bytes: 42, modified_at: null }],
    }
    let rejectStatistics!: (error: Error) => void
    vi.spyOn(statistics, 'calculateInventoryStatistics').mockImplementationOnce(() => new Promise((_, reject) => {
        rejectStatistics = reject
    }))
    vi.mocked(axios.get).mockResolvedValue({ data: { snapshot, refreshing: false } })

    const wrapper = mount(OvhStorageExplorer)
    try {
        await flushPromises()
        await vi.advanceTimersByTimeAsync(3000)
        await selectFolder(wrapper, 'Kurs')
        expect(row(wrapper, 'Datei.txt')).toEqual(['Datei.txt', '42 Byte', '–'])
        expect(wrapper.get('dl').attributes('aria-busy')).toBe('true')

        rejectStatistics(new Error('statistics fixture'))
        await flushPromises()
        expect(wrapper.text()).toContain('Kennzahlen konnten nicht berechnet werden.')
        expect(wrapper.get('dl').attributes('aria-busy')).toBe('false')
        expect(row(wrapper, 'Datei.txt')).toEqual(['Datei.txt', '42 Byte', '–'])

        await vi.advanceTimersByTimeAsync(27001)
        expect(totals(wrapper)).toEqual(['1', '1', '42 Byte'])
        expect(wrapper.text()).not.toContain('Kennzahlen konnten nicht berechnet werden.')
    } finally {
        wrapper.unmount()
    }
})

it('updates the displayed time without rebuilding the same inventory or resetting the totals', async () => {
    vi.useFakeTimers()
    const snapshot = {
        captured_at: capturedAt,
        revision: 'initial',
        folders: ['Kurs'],
        files: [{ path: 'Kurs/Datei.txt', bytes: 42, modified_at: null }],
    }
    const refreshed = { ...structuredClone(snapshot), captured_at: capturedAt + 30, revision: 'next' }
    const calculate = vi.spyOn(statistics, 'calculateInventoryStatistics')
    vi.mocked(axios.get)
        .mockResolvedValueOnce({ data: { snapshot, refreshing: false } })
        .mockResolvedValueOnce({ data: { snapshot: refreshed, refreshing: false } })

    const wrapper = mount(OvhStorageExplorer)
    try {
        await flushPromises()
        await vi.advanceTimersByTimeAsync(1)
        await selectFolder(wrapper, 'Kurs')
        const fileRow = wrapper.get('tbody tr').element
        expect(totals(wrapper)).toEqual(['1', '1', '42 Byte'])

        await vi.advanceTimersByTimeAsync(30000)
        expect(calculate).toHaveBeenCalledTimes(1)
        expect(wrapper.get('[role="status"] time').attributes('datetime')).toBe(new Date((capturedAt + 30) * 1000).toISOString())
        expect(wrapper.get('tbody tr').element).toBe(fileRow)
        expect(totals(wrapper)).toEqual(['1', '1', '42 Byte'])
    } finally {
        wrapper.unmount()
    }
})

it('requests a fresh inventory on click and keeps the selected folder and last successful tree on failure', async () => {
    vi.useFakeTimers()
    const snapshot = {
        captured_at: capturedAt,
        revision: 'initial',
        folders: ['Kurs', 'Kurs/Alt'],
        files: [{ path: 'Kurs/Alt/Datei.txt', bytes: 42, modified_at: null }],
    }
    const refreshed = {
        ...snapshot,
        revision: 'fresh',
        folders: ['Kurs', 'Kurs/Neu'],
        files: [{ path: 'Kurs/Neu/Datei.txt', bytes: 2048, modified_at: null }],
    }
    vi.mocked(axios.get)
        .mockResolvedValueOnce({ data: { snapshot, refreshing: false } })
        .mockResolvedValueOnce({ data: { snapshot, refreshing: true } })
        .mockResolvedValueOnce({ data: { snapshot: refreshed, refreshing: false } })
        .mockResolvedValueOnce({ data: { snapshot: refreshed, refreshing: true } })
        .mockResolvedValueOnce({ data: { snapshot: refreshed, refreshing: false, failed_at: capturedAt } })

    const wrapper = mount(OvhStorageExplorer)
    try {
        await flushPromises()
        await vi.advanceTimersByTimeAsync(1)
        await selectFolder(wrapper, 'Kurs')
        const refresh = wrapper.findAll('v-btn').find(button => button.text() === 'Aktualisieren')!
        await refresh.trigger('click')
        await refresh.trigger('click')
        await flushPromises()

        expect(axios.get).toHaveBeenCalledTimes(2)
        expect(axios.get).toHaveBeenLastCalledWith('/api/admin/speicher/ovh-explorer?refresh=1', expect.any(Object))
        expect(wrapper.get('dl').attributes('aria-busy')).toBe('true')
        expect(row(wrapper, 'Alt')).toEqual(['Alt', '42 Byte', '–'])
        expect(row(wrapper, 'Neu')).toBeUndefined()

        await vi.advanceTimersByTimeAsync(1801)
        expect(axios.get).toHaveBeenLastCalledWith('/api/admin/speicher/ovh-explorer', expect.any(Object))
        expect(wrapper.get('nav[aria-label="Ordnerpfad"]').get('[aria-current]').text()).toBe('Kurs')
        expect(row(wrapper, 'Neu')).toEqual(['Neu', '2 KiB', '–'])
        expect(row(wrapper, 'Alt')).toBeUndefined()
        expect(totals(wrapper)).toEqual(['2', '1', '2 KiB'])

        await refresh.trigger('click')
        await flushPromises()
        await vi.advanceTimersByTimeAsync(1800)
        expect(wrapper.text()).toContain('Aktualisierung fehlgeschlagen')
        expect(wrapper.get('dl').attributes('aria-busy')).toBe('false')
        expect(row(wrapper, 'Neu')).toEqual(['Neu', '2 KiB', '–'])
        expect(wrapper.get('nav[aria-label="Ordnerpfad"]').get('[aria-current]').text()).toBe('Kurs')
    } finally {
        wrapper.unmount()
    }
})
