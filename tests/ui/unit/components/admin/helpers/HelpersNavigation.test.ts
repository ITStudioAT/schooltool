import { createTestingPinia } from '@pinia/testing'
import { fireEvent, render, screen, waitFor, within } from '@testing-library/vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { afterEach, describe, expect, it, vi } from 'vitest'
import axios from 'axios'
import Helpers from '@/pages/admin/helpers/Helpers.vue'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { resolveAdminRouteAccess } from '../../../../../../resources/routes/admin.js'

const buttonStub = { props: { type: { type: String, default: 'button' } }, template: '<button :type="type"><slot /></button>' }
const choiceInputStub = {
    inheritAttrs: false,
    props: ['modelValue', 'label', 'disabled'],
    template: '<label><input type="checkbox" :role="$attrs.role" :checked="modelValue" :disabled="disabled" @change="$emit(\'update:modelValue\', $event.target.checked)">{{ label }}</label>',
}
const textInputStub = {
    props: ['label', 'modelValue', 'type', 'required', 'disabled'],
    template: '<label>{{ label }}<input :value="modelValue" :type="type" :required="required" :disabled="disabled" @input="$emit(\'update:modelValue\', $event.target.value)"></label>',
}
const matura = { id: 1, name: 'Deutsch', exam_date: '2030-10-04', status: 'draft', rooms_count: 2, students_count: 10, selected_classes: ['8A'], can_manage: true }
const maturaFeatures = { elections: true, matura: true }

afterEach(() => vi.restoreAllMocks())

async function renderPage(path = '/admin/helpers', features = maturaFeatures, useRealMaturaOverview = false) {
    const getClasses = vi.fn(async () => ({ data: { data: [
        { name: '1A', variants: ['1A'], student_count: 23, announced: false },
        { name: '2B', variants: ['2B'], student_count: 19, announced: false },
        { name: '8A', variants: ['8A-BU', '8A-DG'], student_count: 15, announced: true },
    ] } }))
    vi.stubGlobal('axios', { get: getClasses })

    const router = createRouter({
        history: createMemoryHistory(),
        routes: [{ path: '/admin/helpers', component: Helpers }],
    })
    await router.push(path)
    await router.isReady()

    const pinia = createTestingPinia({
        initialState: {
            AdminAdminStore: {
                selected_schoolyear: { id: 1, name: '2030/31' },
                config: { helpers_features: features, user: { id: 7, school_id: 8 } },
            },
        },
    })

    render({ template: '<router-view />' }, {
        global: {
            plugins: [
                pinia,
                router,
            ],
            stubs: {
                ...(useRealMaturaOverview ? {} : { MaturaOverview: { template: '<section>Koordination der Matura</section>' } }),
                VContainer: { template: '<div><slot /></div>' },
                VSheet: { template: '<div><slot /></div>' },
                VBtn: buttonStub,
                'v-btn': buttonStub,
                VSwitch: choiceInputStub,
                'v-switch': choiceInputStub,
                VCheckbox: choiceInputStub,
                'v-checkbox': choiceInputStub,
                VTextField: textInputStub,
                'v-text-field': textInputStub,
                VDialog: { template: '<div role="dialog"><slot /></div>' },
                'v-dialog': { template: '<div role="dialog"><slot /></div>' },
                VCard: { template: '<div><slot /></div>' },
                'v-card': { template: '<div><slot /></div>' },
                VCardTitle: { template: '<h2><slot /></h2>' },
                'v-card-title': { template: '<h2><slot /></h2>' },
                VCardText: { template: '<div><slot /></div>' },
                'v-card-text': { template: '<div><slot /></div>' },
                VCardActions: { template: '<div><slot /></div>' },
                'v-card-actions': { template: '<div><slot /></div>' },
                VSpacer: { template: '<span />' },
                'v-spacer': { template: '<span />' },
                AdminPageHeader: { props: ['location', 'section'], template: '<h1>{{ location }} · {{ section }}</h1>' },
            },
        },
    })

    return { router, store: useAdminStore(pinia), getClasses }
}

describe('Helpers navigation', () => {
    it('hides a disabled election panel and opens Matura without loading classes', async () => {
        const { getClasses } = await renderPage('/admin/helpers', { elections: false, matura: true })
        expect(screen.queryByRole('button', { name: /Klassensprecherwahl/ })).not.toBeInTheDocument()
        expect(screen.getByText('Koordination der Matura')).toBeInTheDocument()
        expect(getClasses).not.toHaveBeenCalled()
    })

    it('does not open a disabled Matura panel through a deep link', async () => {
        await renderPage('/admin/helpers?panel=matura', { elections: true, matura: false })
        expect(screen.queryByRole('button', { name: 'Matura' })).not.toBeInTheDocument()
        expect(screen.queryByText('Koordination der Matura')).not.toBeInTheDocument()
        expect(screen.getByRole('heading', { name: 'Helpers · Klassensprecherwahl' })).toBeInTheDocument()
    })

    it('does not load hidden areas when both Helpers switches are off', async () => {
        const { getClasses } = await renderPage('/admin/helpers?panel=matura', { elections: false, matura: false })
        expect(screen.getByText('Für dieses Konto ist kein Helpers-Bereich eingeblendet.')).toBeInTheDocument()
        expect(screen.queryByText('Koordination der Matura')).not.toBeInTheDocument()
        expect(getClasses).not.toHaveBeenCalled()
    })

    it('uses the existing admin shell capability', () => {
        expect(resolveAdminRouteAccess('/admin/helpers')).toEqual({ public: false, capability: 'helpers' })
    })

    it('opens Klassensprecherwahl by default and switches to Matura with a deep link', async () => {
        const { router, getClasses } = await renderPage()

        expect(screen.getByRole('heading', { name: 'Helpers · Klassensprecherwahl' })).toBeInTheDocument()
        expect(screen.getByRole('group', { name: 'Klassensprecherwahl-Auswahl' })).toBeInTheDocument()
        const panels = within(screen.getByRole('group', { name: 'Helpers-Bereiche' })).getAllByRole('button')
        expect(panels[0]).toHaveAccessibleName('Matura')
        expect(panels[1]).toHaveAccessibleName('Klassensprecherwahl 2030/31')
        expect(screen.getByRole('button', { name: 'Klassensprecherwahl 2030/31' })).toBeInTheDocument()
        expect(screen.getByRole('button', { name: 'Überblick' })).toBeInTheDocument()
        expect(screen.getByRole('button', { name: 'Auswahl 2' })).toBeInTheDocument()
        expect(screen.queryByText('Dieser Bereich ist in Vorbereitung.')).not.toBeInTheDocument()
        await waitFor(() => expect(screen.getByRole('table')).toBeInTheDocument())
        expect(screen.getByText('3 Klassen')).toBeInTheDocument()
        expect(screen.getByRole('cell', { name: '1A' })).toBeInTheDocument()
        expect(screen.getByRole('cell', { name: '2B' })).toBeInTheDocument()
        expect(screen.getByRole('cell', { name: '8A-BU/DG' })).toBeInTheDocument()
        expect(screen.getByRole('cell', { name: '23' })).toBeInTheDocument()
        expect(screen.getByRole('cell', { name: '19' })).toBeInTheDocument()
        expect(screen.getByRole('cell', { name: '15' })).toBeInTheDocument()
        expect(screen.getByRole('status', { name: '1A: nicht ausgeschrieben' })).toHaveTextContent('✕ Offen')
        expect(screen.getByRole('status', { name: '8A: ausgeschrieben' })).toHaveTextContent('✓ Ausgeschrieben')
        expect(getClasses).toHaveBeenCalledWith('/api/admin/helpers/classes', { params: { schoolyear_id: 1 } })

        await fireEvent.click(screen.getByRole('button', { name: 'Matura' }))
        await waitFor(() => expect(router.currentRoute.value.fullPath).toBe('/admin/helpers?panel=matura'))
        expect(screen.getByRole('heading', { name: 'Helpers · Matura' })).toBeInTheDocument()
        expect(screen.queryByRole('group', { name: 'Matura-Auswahl' })).not.toBeInTheDocument()
        expect(screen.queryByRole('table')).not.toBeInTheDocument()
    })

    it('selects individual classes and can select or deselect all classes', async () => {
        await renderPage()
        await waitFor(() => expect(screen.getByRole('table')).toBeInTheDocument())

        const firstClass = screen.getByRole('checkbox', { name: 'Klasse 1A auswählen' })
        const secondClass = screen.getByRole('checkbox', { name: 'Klasse 2B auswählen' })
        const announcedClass = screen.getByRole('checkbox', { name: 'Klasse 8A auswählen' })
        expect(announcedClass).toBeDisabled()
        await fireEvent.click(firstClass)
        expect(firstClass).toBeChecked()
        expect(secondClass).not.toBeChecked()

        await fireEvent.click(screen.getByRole('button', { name: 'Alle auswählen' }))
        expect(firstClass).toBeChecked()
        expect(secondClass).toBeChecked()
        expect(announcedClass).not.toBeChecked()

        await fireEvent.click(screen.getByRole('button', { name: 'Ausschreiben' }))
        expect(screen.getByRole('dialog')).toBeInTheDocument()
        expect(screen.getByText(/Schuljahr: 2030\/31/)).toBeInTheDocument()
        expect(screen.getByText(/Klassen: 1A, 2B/)).toBeInTheDocument()
        expect(screen.getByRole('button', { name: 'Per E-Mail versenden' })).toBeDisabled()
        await fireEvent.click(screen.getByRole('button', { name: 'Schließen' }))
        expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
        expect(screen.getByRole('status', { name: '1A: nicht ausgeschrieben' })).toBeInTheDocument()

        await fireEvent.click(screen.getByRole('button', { name: 'Alle abwählen' }))
        expect(firstClass).not.toBeChecked()
        expect(secondClass).not.toBeChecked()
    })

    it('uses the local date for each announcement draft and updates the earliest election date', async () => {
        await renderPage()
        await waitFor(() => expect(screen.getByRole('table')).toBeInTheDocument())

        await fireEvent.click(screen.getByRole('checkbox', { name: 'Klasse 1A auswählen' }))
        await fireEvent.click(screen.getByRole('button', { name: 'Ausschreiben' }))

        const today = new Date()
        const localDate = [
            today.getFullYear(),
            String(today.getMonth() + 1).padStart(2, '0'),
            String(today.getDate()).padStart(2, '0'),
        ].join('-')
        const announcementDate = screen.getByLabelText('Ausschreibungsdatum')
        const draft = screen.getByText(/Wahlausschreibung zur Wahl der Klassensprecherinnen/)

        expect(announcementDate).toHaveValue(localDate)
        expect(draft).toHaveTextContent('Wahltermin: wird vom Klassenvorstand bzw. von der Klassenvorständin festgelegt.')
        expect(draft).toHaveTextContent('Wahltag: [eintragen], Wahlzeit: [eintragen], Wahlort: [eintragen].')

        await fireEvent.update(announcementDate, '2030-01-28')

        expect(screen.getByText(/Frühester Wahltermin bei Ausschreibung an diesem Datum:/)).toHaveTextContent('11.02.2030')
        expect(draft).toHaveTextContent('Ausschreibungsdatum (geplant): 28.01.2030')
        expect(draft).toHaveTextContent('Frühester Wahltermin bei Ausschreibung am geplanten Datum: 11.02.2030')
        expect(draft).toHaveTextContent('Die tatsächliche Wahlausschreibung muss den vollständigen Wahltermin enthalten')

        await fireEvent.update(announcementDate, '')
        expect(screen.getByText('Bitte ein Ausschreibungsdatum wählen, um den frühesten Wahltermin zu berechnen.')).toBeInTheDocument()

        await fireEvent.click(screen.getByRole('button', { name: 'Schließen' }))
        await fireEvent.click(screen.getByRole('button', { name: 'Ausschreiben' }))
        expect(screen.getByLabelText('Ausschreibungsdatum')).toHaveValue(localDate)
    })

    it('opens Matura directly and preserves unrelated query parameters when switching back', async () => {
        const { router } = await renderPage('/admin/helpers?panel=matura&filter=active')

        expect(screen.getByRole('heading', { name: 'Helpers · Matura' })).toBeInTheDocument()

        await fireEvent.click(screen.getByRole('button', { name: 'Klassensprecherwahl 2030/31' }))
        await waitFor(() => expect(router.currentRoute.value.fullPath).toBe('/admin/helpers?filter=active'))
        expect(screen.getByRole('heading', { name: 'Helpers · Klassensprecherwahl' })).toBeInTheDocument()
    })

    it('opens the paginated overview and compact creation from the Matura panel', async () => {
        const sessions = Array.from({ length: 12 }, (_, index) => ({
            ...matura,
            id: index + 1,
            name: `Prüfung ${String(index + 1).padStart(2, '0')}`,
            selected_classes: index === 0 ? ['8A', '8B-DG'] : [],
        }))
        const getMatura = vi.spyOn(axios, 'get').mockResolvedValue({ data: { ready: true, sessions } })

        const { router } = await renderPage('/admin/helpers', maturaFeatures, true)
        await fireEvent.click(screen.getByRole('button', { name: 'Matura' }))

        const list = within(await screen.findByRole('list', { name: 'Maturen' }))
        const pagination = within(screen.getByRole('navigation', { name: 'Matura-Seiten' }))
        expect(router.currentRoute.value.fullPath).toBe('/admin/helpers?panel=matura')
        expect(screen.queryByRole('group', { name: 'Matura-Auswahl' })).not.toBeInTheDocument()
        expect(screen.queryByRole('heading', { name: /00-Manager/ })).not.toBeInTheDocument()
        expect(screen.queryByLabelText('Bezeichnung')).not.toBeInTheDocument()
        expect(list.getAllByRole('listitem')).toHaveLength(10)
        const [first, second] = list.getAllByRole('listitem')
        expect(first).toHaveTextContent(/Prüfung 01.*04\.10\.2030.*8A, 8B-DG/)
        expect(second).toHaveTextContent('Keine Klassen ausgewählt')
        expect(first).not.toHaveTextContent(/2 Räume|Schüler im Raum|Vorbereitung/)
        const [classesButton, studentsButton, roomsButton] = within(first).getAllByRole('button')
        expect(classesButton).toHaveAccessibleName('Klassen für Prüfung 01')
        expect(studentsButton).toHaveAccessibleName('Schüler für Prüfung 01')
        expect(roomsButton).toHaveAccessibleName('Räume für Prüfung 01')
        expect(list.queryByText('Prüfung 11')).not.toBeInTheDocument()
        expect(pagination.getByRole('button', { name: 'Zurück' })).toBeDisabled()

        await fireEvent.click(pagination.getByRole('button', { name: 'Weiter' }))
        expect(pagination.getByRole('status')).toHaveTextContent('Seite 2 von 2')
        expect(list.getAllByRole('listitem')).toHaveLength(2)
        expect(list.getByRole('button', { name: 'Klassen für Prüfung 11' })).toBeVisible()
        expect(list.getByRole('button', { name: 'Schüler für Prüfung 11' })).toBeVisible()
        expect(list.getByRole('button', { name: 'Räume für Prüfung 11' })).toBeVisible()
        expect(list.queryByText('Prüfung 01')).not.toBeInTheDocument()
        expect(pagination.getByRole('button', { name: 'Weiter' })).toBeDisabled()
        expect(getMatura).toHaveBeenCalledTimes(1)

        await fireEvent.click(pagination.getByRole('button', { name: 'Zurück' }))
        expect(list.getByText('Prüfung 01')).toBeVisible()

        await fireEvent.click(pagination.getByRole('button', { name: 'Weiter' }))
        await fireEvent.click(screen.getByRole('button', { name: 'Neu anlegen' }))
        const setupHeading = await screen.findByRole('heading', { name: 'Neue Matura einrichten' })
        expect(setupHeading).toBeVisible()
        await fireEvent.click(within(setupHeading.closest('section')!).getByRole('button', { name: 'Abbrechen' }))
        expect(await screen.findByText('Prüfung 11')).toBeVisible()
    })

    it('normalizes old direct links and browser history to the overview without requesting old details', async () => {
        const getMatura = vi.spyOn(axios, 'get').mockResolvedValue({ data: { ready: true, sessions: [matura] } })
        const { router } = await renderPage('/admin/helpers?panel=matura&matura=1&filter=active', maturaFeatures, true)

        await screen.findByRole('list', { name: 'Maturen' })
        await waitFor(() => expect(router.currentRoute.value.fullPath).toBe('/admin/helpers?panel=matura&filter=active'))
        await router.push('/admin/helpers?filter=active')
        expect(await screen.findByRole('heading', { name: 'Helpers · Klassensprecherwahl' })).toBeVisible()
        router.back()
        expect(await screen.findByRole('list', { name: 'Maturen' })).toBeVisible()
        router.forward()
        expect(await screen.findByRole('heading', { name: 'Helpers · Klassensprecherwahl' })).toBeVisible()

        await router.push('/admin/helpers?panel=matura&matura=1&matura_setup=new&filter=active')
        expect(await screen.findByRole('list', { name: 'Maturen' })).toBeVisible()
        await waitFor(() => expect(router.currentRoute.value.fullPath).toBe('/admin/helpers?panel=matura&filter=active'))
        expect(screen.queryByRole('button', { name: /Öffnen|Aufsichten & Start|Live-Übersicht|Protokoll & PDF/ })).not.toBeInTheDocument()
        expect(screen.queryByRole('heading', { name: 'Neue Matura einrichten' })).not.toBeInTheDocument()
        expect(getMatura.mock.calls.every(([url]) => url.endsWith('?schoolyear_id=1'))).toBe(true)
    })

    it('creates only basic matura data and returns to the list after saving', async () => {
        const list = vi.spyOn(axios, 'get').mockResolvedValueOnce({ data: { ready: true, sessions: [] } })
            .mockResolvedValue({ data: { ready: true, sessions: [matura] } })
        const save = vi.spyOn(axios, 'post').mockResolvedValue({ data: { id: 1 } })
        const { router } = await renderPage('/admin/helpers?panel=matura', maturaFeatures, true)
        await screen.findByText('Für dieses Schuljahr sind noch keine Maturen angelegt.')
        await fireEvent.click(screen.getByRole('button', { name: 'Neu anlegen' }))
        await fireEvent.update(await screen.findByLabelText('Bezeichnung'), 'Deutsch')
        await fireEvent.update(screen.getByLabelText('Prüfungsdatum'), '2030-10-04')
        await fireEvent.update(screen.getByLabelText('Von'), '08:00')
        await fireEvent.update(screen.getByLabelText('Bis'), '10:00')
        expect(screen.queryByText('Räume & Schüler')).not.toBeInTheDocument()

        await fireEvent.click(screen.getByRole('button', { name: 'Matura anlegen' }))

        expect(await screen.findByText('Deutsch')).toBeVisible()
        expect(save).toHaveBeenCalledWith('/admin/helpers/00-manager', {
            schoolyear_id: 1, name: 'Deutsch', exam_date: '2030-10-04', exam_start_time: '08:00', exam_end_time: '10:00',
        })
        expect(router.currentRoute.value.fullPath).toBe('/admin/helpers?panel=matura')
        expect(list).toHaveBeenCalledTimes(2)
    })

    it('opens class switches from their row, discards staged changes and saves only the final differences', async () => {
        vi.spyOn(axios, 'get').mockImplementation(async (url) => url.endsWith('/1/classes')
            ? { data: { classes: ['7A', '8A', '8B', '8C'], selected_classes: ['8A'], editable: true } }
            : { data: { ready: true, sessions: [matura] } })
        const save = vi.spyOn(axios, 'patch').mockResolvedValue({ data: { id: 1, students_count: 8, selected_classes: ['8C'] } })
        await renderPage('/admin/helpers?panel=matura', maturaFeatures, true)
        const open = await screen.findByRole('button', { name: 'Klassen für Deutsch' })
        await fireEvent.click(open)
        let dialog = within(await screen.findByRole('dialog', { name: 'Klassen · Deutsch' }))
        const seventhGrade = within(await dialog.findByRole('group', { name: 'Klassenstufe 7' }))
        const eighthGrade = within(dialog.getByRole('group', { name: 'Klassenstufe 8' }))
        expect(seventhGrade.getAllByRole('switch')).toHaveLength(1)
        expect(eighthGrade.getAllByRole('switch')).toHaveLength(3)
        await fireEvent.click(await dialog.findByRole('switch', { name: '8A' }))
        await fireEvent.click(dialog.getByRole('switch', { name: '8B' }))
        await fireEvent.click(dialog.getByRole('button', { name: 'Abbrechen' }))
        expect(save).not.toHaveBeenCalled()

        await fireEvent.click(open)
        dialog = within(await screen.findByRole('dialog', { name: 'Klassen · Deutsch' }))
        expect(await dialog.findByRole('switch', { name: '8A' })).toBeChecked()
        expect(dialog.getByRole('switch', { name: '8B' })).not.toBeChecked()
        await fireEvent.click(dialog.getByRole('switch', { name: '8A' }))
        await fireEvent.click(dialog.getByRole('switch', { name: '8C' }))
        await fireEvent.click(dialog.getByRole('button', { name: 'Speichern' }))

        expect(save).toHaveBeenCalledWith('/admin/helpers/00-manager/1/classes', { added_classes: ['8C'], removed_classes: ['8A'] })
        const overview = within(screen.getByRole('list', { name: 'Maturen' }))
        expect(await overview.findByText('8C')).toBeVisible()
        expect(overview.queryByText('8A')).not.toBeInTheDocument()
    })

    it('keeps individual and bulk student selection within each class and restores the saved selection', async () => {
        const groups = [
            { class_name: '8A', students: [{ id: 10, last_name: 'Auer', first_name: 'Mia' }, { id: 11, last_name: 'Brunner', first_name: 'Max' }] },
            { class_name: '8B', students: [{ id: 20, last_name: 'Cetin', first_name: 'Ada' }, { id: 21, last_name: 'Dorn', first_name: 'Lio' }] },
        ]
        let savedIds = [10, 20]
        vi.spyOn(axios, 'get').mockImplementation(async (url) => url.endsWith('/1/students')
            ? { data: { groups, selected_student_ids: savedIds, editable: true } }
            : { data: { ready: true, sessions: [matura] } })
        const save = vi.spyOn(axios, 'patch').mockImplementation(async (_, changes) => {
            const { added_student_ids, removed_student_ids } = changes as { added_student_ids: number[], removed_student_ids: number[] }
            savedIds = [...savedIds.filter((id) => !removed_student_ids.includes(id)), ...added_student_ids]
            return { data: { id: 1 } }
        })
        await renderPage('/admin/helpers?panel=matura', maturaFeatures, true)
        const open = await screen.findByRole('button', { name: 'Schüler für Deutsch' })
        await fireEvent.click(open)
        const dialog = within(await screen.findByRole('dialog', { name: 'Schüler · Deutsch' }))
        const firstClass = within(await dialog.findByRole('group', { name: '8A' }))
        const secondClass = within(dialog.getByRole('group', { name: '8B' }))
        const filters = within(dialog.getByRole('group', { name: 'Sichtbare Klassen' }))
        const firstClassFilter = filters.getByRole('button', { name: '8A', pressed: true })
        expect(filters.getByRole('button', { name: '8B', pressed: true })).toBeVisible()
        expect(filters.getAllByRole('button')).toHaveLength(2)
        expect(firstClass.queryByRole('checkbox', { name: 'Cetin Ada' })).not.toBeInTheDocument()

        await fireEvent.click(firstClassFilter)
        expect(firstClassFilter).toHaveAttribute('aria-pressed', 'false')
        expect(dialog.queryByRole('group', { name: '8A' })).not.toBeInTheDocument()
        expect(secondClass.getByRole('button', { name: 'Alle auswählen' })).toBeVisible()
        expect(dialog.getByRole('button', { name: 'Speichern' })).toBeDisabled()
        expect(secondClass.getByRole('checkbox', { name: 'Cetin Ada' })).toBeChecked()

        await fireEvent.click(firstClassFilter)
        expect(firstClassFilter).toHaveAttribute('aria-pressed', 'true')
        expect(firstClass.getByRole('checkbox', { name: 'Auer Mia' })).toBeChecked()
        expect(firstClass.getByRole('checkbox', { name: 'Brunner Max' })).not.toBeChecked()
        await fireEvent.click(firstClass.getByRole('button', { name: 'Alle auswählen' }))
        expect(firstClass.getByRole('checkbox', { name: 'Auer Mia' })).toBeChecked()
        expect(firstClass.getByRole('checkbox', { name: 'Brunner Max' })).toBeChecked()
        expect(secondClass.getByRole('checkbox', { name: 'Cetin Ada' })).toBeChecked()
        expect(secondClass.getByRole('checkbox', { name: 'Dorn Lio' })).not.toBeChecked()

        await fireEvent.click(firstClass.getByRole('button', { name: 'Alle abwählen' }))
        expect(firstClass.getByRole('checkbox', { name: 'Auer Mia' })).not.toBeChecked()
        expect(firstClass.getByRole('checkbox', { name: 'Brunner Max' })).not.toBeChecked()
        expect(secondClass.getByRole('checkbox', { name: 'Cetin Ada' })).toBeChecked()
        await fireEvent.click(firstClass.getByRole('checkbox', { name: 'Brunner Max' }))
        await fireEvent.click(firstClassFilter)
        await fireEvent.click(firstClassFilter)
        expect(firstClass.getByRole('checkbox', { name: 'Brunner Max' })).toBeChecked()
        expect(save).not.toHaveBeenCalled()
        await fireEvent.click(dialog.getByRole('button', { name: 'Speichern' }))

        expect(save).toHaveBeenCalledWith('/admin/helpers/00-manager/1/students', { added_student_ids: [11], removed_student_ids: [10] })
        await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Schüler · Deutsch' })).not.toBeInTheDocument())
        await fireEvent.click(open)
        const reopened = within(await screen.findByRole('dialog', { name: 'Schüler · Deutsch' }))
        expect(await reopened.findByRole('checkbox', { name: 'Brunner Max' })).toBeChecked()
        expect(reopened.getByRole('checkbox', { name: 'Auer Mia' })).not.toBeChecked()
        expect(reopened.getByRole('checkbox', { name: 'Cetin Ada' })).toBeChecked()
    })

    it('shows locked student selections without enabling individual or bulk edits', async () => {
        vi.spyOn(axios, 'get').mockImplementation(async (url) => url.endsWith('/1/students')
            ? { data: { groups: [{ class_name: '8A', students: [{ id: 10, last_name: 'Auer', first_name: 'Mia' }] }], selected_student_ids: [10], editable: false } }
            : { data: { ready: true, sessions: [matura] } })
        await renderPage('/admin/helpers?panel=matura', maturaFeatures, true)
        await fireEvent.click(await screen.findByRole('button', { name: 'Schüler für Deutsch' }))
        const dialog = within(await screen.findByRole('dialog', { name: 'Schüler · Deutsch' }))
        expect(await dialog.findByRole('checkbox', { name: 'Auer Mia' })).toBeDisabled()
        expect(dialog.queryByRole('button', { name: /Alle auswählen|Alle abwählen|Speichern/ })).not.toBeInTheDocument()
        await fireEvent.click(dialog.getByRole('button', { name: '8A', pressed: true }))
        expect(dialog.queryByRole('checkbox', { name: 'Auer Mia' })).not.toBeInTheDocument()
    })

    it('adds and renames rooms directly from the matura row while retaining the existing room count and assignments', async () => {
        const room = { id: 8, name: 'Raum A', students_count: 7 }
        vi.spyOn(axios, 'get').mockImplementation(async (url) => url.endsWith('/1/rooms')
            ? { data: { rooms: [room, { id: 9, name: 'Raum B', students_count: 3 }], editable: true } }
            : { data: { ready: true, sessions: [matura] } })
        const add = vi.spyOn(axios, 'post').mockResolvedValue({ data: { room: { id: 10, name: 'Raum C', students_count: 0 }, rooms_count: 3, students_count: 10 } })
        const rename = vi.spyOn(axios, 'patch').mockResolvedValue({ data: { room: { ...room, name: 'Prüfungsraum' }, rooms_count: 3, students_count: 10 } })
        await renderPage('/admin/helpers?panel=matura', maturaFeatures, true)
        await fireEvent.click(await screen.findByRole('button', { name: 'Räume für Deutsch' }))
        const dialog = within(await screen.findByRole('dialog', { name: 'Räume · Deutsch' }))
        const rooms = within(await dialog.findByRole('list', { name: 'Räume' }))
        expect(rooms.getAllByRole('listitem')[0]).toHaveTextContent('Raum A · 7 Schüler')

        await fireEvent.click(dialog.getByRole('button', { name: 'Raum anlegen' }))
        await fireEvent.update(dialog.getByLabelText('Raumname'), 'Raum C')
        await fireEvent.click(dialog.getByRole('button', { name: 'Speichern' }))
        expect(await rooms.findByText('Raum C')).toBeVisible()
        expect(add).toHaveBeenCalledWith('/admin/helpers/00-manager/1/rooms', { name: 'Raum C' })

        await fireEvent.click(dialog.getByRole('button', { name: 'Raum A umbenennen' }))
        await fireEvent.update(dialog.getByLabelText('Raumname'), 'Verworfen')
        await fireEvent.click(dialog.getByRole('button', { name: 'Abbrechen' }))
        expect(rename).not.toHaveBeenCalled()
        await fireEvent.click(dialog.getByRole('button', { name: 'Raum A umbenennen' }))
        expect(dialog.getByLabelText('Raumname')).toHaveValue('Raum A')
        await fireEvent.update(dialog.getByLabelText('Raumname'), 'Prüfungsraum')
        await fireEvent.click(dialog.getByRole('button', { name: 'Speichern' }))

        expect(await rooms.findByText('Prüfungsraum')).toBeVisible()
        expect(rooms.getAllByRole('listitem')[0]).toHaveTextContent('Prüfungsraum · 7 Schüler')
        expect(rename).toHaveBeenCalledWith('/admin/helpers/00-manager/1/rooms/8', { name: 'Prüfungsraum' })
        await fireEvent.click(dialog.getByRole('button', { name: 'Schließen' }))
        expect(screen.getByRole('button', { name: 'Räume für Deutsch' })).toHaveFocus()
    })

    it('assigns a saved manual student without renaming the room and updates its occupancy', async () => {
        const room = { id: 8, name: 'Raum A', students_count: 0 }
        vi.spyOn(axios, 'get').mockImplementation(async (url) => url.endsWith('/1/rooms')
            ? { data: { rooms: [room], unassigned_manual_students: [{ id: 50, name: 'Testperson' }], editable: true } }
            : { data: { ready: true, sessions: [{ ...matura, rooms_count: 1, students_count: 0 }] } })
        const assign = vi.spyOn(axios, 'patch').mockResolvedValue({ data: { room: { ...room, students_count: 1 }, rooms_count: 1, students_count: 1 } })
        await renderPage('/admin/helpers?panel=matura', maturaFeatures, true)
        await fireEvent.click(await screen.findByRole('button', { name: 'Räume für Deutsch' }))
        const dialog = within(await screen.findByRole('dialog', { name: 'Räume · Deutsch' }))
        const roomChoice = await dialog.findByRole('combobox', { name: 'Raum für Testperson' })
        const submit = dialog.getByRole('button', { name: 'Zuordnen' })
        expect(submit).toBeDisabled()

        await fireEvent.update(roomChoice, '8')
        await fireEvent.click(submit)

        expect(assign).toHaveBeenCalledWith('/admin/helpers/00-manager/1/rooms/8', { manual_student_id: 50 })
        expect(dialog.queryByText('Testperson')).not.toBeInTheDocument()
        expect(dialog.getByRole('listitem')).toHaveTextContent('Raum A · 1 Schüler')
    })

    it('switches between empty submenu choices and resets to the first choice on a panel change', async () => {
        const { router } = await renderPage()

        await fireEvent.click(screen.getByRole('button', { name: 'Auswahl 2' }))
        await waitFor(() => expect(router.currentRoute.value.fullPath).toBe('/admin/helpers?selection=2'))
        expect(screen.queryByRole('table')).not.toBeInTheDocument()

        await fireEvent.click(screen.getByRole('button', { name: 'Matura' }))
        await waitFor(() => expect(router.currentRoute.value.fullPath).toBe('/admin/helpers?panel=matura'))
        expect(screen.queryByRole('group', { name: 'Matura-Auswahl' })).not.toBeInTheDocument()
        expect(screen.getByText('Koordination der Matura')).toBeInTheDocument()
    })

    it('reloads the class overview when the personal schoolyear changes', async () => {
        const { store, getClasses } = await renderPage()
        await waitFor(() => expect(getClasses).toHaveBeenCalledTimes(1))

        store.selected_schoolyear = { id: 2, name: '2031/32' }

        await waitFor(() => expect(getClasses).toHaveBeenCalledTimes(2))
        expect(screen.getByRole('heading', { name: 'Klassen · 2031/32' })).toBeInTheDocument()
    })
})
