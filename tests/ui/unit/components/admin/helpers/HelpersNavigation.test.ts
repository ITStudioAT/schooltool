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
    template: '<label><input type="checkbox" :role="$attrs.role" :aria-label="$attrs[\'aria-label\']" :checked="modelValue" :disabled="disabled" @change="$emit(\'update:modelValue\', $event.target.checked)"><slot name="label">{{ label }}</slot></label>',
}
const textInputStub = {
    props: { label: String, modelValue: [String, Number], type: String, required: Boolean, disabled: Boolean, clearable: Boolean },
    template: `<label>{{ label }}<input :value="modelValue" :type="type" :required="required" :disabled="disabled"
        @input="$emit('update:modelValue', $event.target.value)">
        <slot v-if="clearable && modelValue" name="clear" :props="{ onClick: () => $emit('update:modelValue', null) }" />
    </label>`,
}
const matura = {
    id: 1, name: 'Deutsch', exam_date: '2030-10-04', status: 'draft', rooms_count: 2, students_count: 10,
    selected_students_count: 4, available_students_count: 18, selected_classes: ['8A'], can_manage: true,
}
const maturaFeatures = { elections: true, matura: true }
const electionPath = '/admin/helpers?panel=klassensprecherwahl'

afterEach(() => vi.restoreAllMocks())

async function renderPage(path = '/admin/helpers', features = maturaFeatures, useRealMaturaOverview = false, v4 = false) {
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
                config: { helpers_features: features, admin_tile_navigation_enabled: v4, roles: ['teaching_admin'], user: { id: 7, school_id: 8 } },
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
                VIcon: { template: '<i />' },
                'v-icon': { template: '<i />' },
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
        expect(screen.getByRole('button', { name: 'Klassensprecherwahl 2030/31', pressed: true })).toBeVisible()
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

    it.each(['/admin/helpers', '/admin/helpers?panel=matura'])('selects and opens Matura on %s', async (path) => {
        const { router, getClasses } = await renderPage(path)

        expect(screen.getByRole('heading', { name: 'Helpers · Matura' })).toBeVisible()
        expect(screen.getByText('Koordination der Matura')).toBeVisible()
        expect(screen.getByRole('button', { name: 'Matura', pressed: true })).toHaveClass('v-btn--active')
        expect(screen.getByRole('button', { name: 'Klassensprecherwahl 2030/31', pressed: false })).toBeVisible()
        expect(getClasses).not.toHaveBeenCalled()
        expect(router.currentRoute.value.fullPath).toBe(path)
    })

    it('opens an explicit election link and switches to Matura', async () => {
        const { router, getClasses } = await renderPage(electionPath)

        expect(screen.getByRole('heading', { name: 'Helpers · Klassensprecherwahl' })).toBeInTheDocument()
        expect(screen.getByRole('group', { name: 'Klassensprecherwahl-Auswahl' })).toBeInTheDocument()
        const panels = within(screen.getByRole('group', { name: 'Helpers-Bereiche' })).getAllByRole('button')
        expect(panels[0]).toHaveAccessibleName('Matura')
        expect(panels[1]).toHaveAccessibleName('Klassensprecherwahl 2030/31')
        expect(screen.getByRole('button', { name: 'Klassensprecherwahl 2030/31', pressed: true })).toHaveClass('v-btn--active')
        expect(screen.getByRole('button', { name: 'Matura', pressed: false })).toBeVisible()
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
        await renderPage(electionPath)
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
        await renderPage(electionPath)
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
        await waitFor(() => expect(router.currentRoute.value.query).toEqual({ panel: 'klassensprecherwahl', filter: 'active' }))
        expect(screen.getByRole('heading', { name: 'Helpers · Klassensprecherwahl' })).toBeInTheDocument()
    })

    it('shows both V4 Helpers sections without a second page header', async () => {
        await renderPage('/admin/helpers', maturaFeatures, false, true)
        expect(screen.queryByRole('heading', { name: /^Helpers/ })).not.toBeInTheDocument()
        expect(screen.getByText('Koordination der Matura')).toBeVisible()
        await fireEvent.click(screen.getByRole('button', { name: 'Klassensprecherwahl' }))
        expect(await screen.findByRole('heading', { name: 'Klassen · 2030/31' })).toBeVisible()
    })

    it('opens the school room catalog from the V4 Matura submenu and restores it through browser history', async () => {
        const getCatalog = vi.spyOn(axios, 'get').mockResolvedValue({
            data: { rooms: [{ id: 1, name: 'EDV 10', capacity: null }, { id: 2, name: 'EDV 2', capacity: 14 }] },
        })
        const { router } = await renderPage('/admin/helpers?filter=active', maturaFeatures, false, true)
        const submenu = within(screen.getByRole('group', { name: 'Matura-Untermenü' }))
        expect(submenu.getByRole('button', { name: '00-Verwaltung', pressed: true })).toBeVisible()
        await fireEvent.click(submenu.getByRole('button', { name: 'Räume' }))

        const table = within(await screen.findByRole('table'))
        expect(table.getAllByRole('rowheader').map((room) => room.textContent)).toEqual(['EDV 2', 'EDV 10'])
        expect(table.getByRole('cell', { name: '14' })).toBeVisible()
        expect(getCatalog).toHaveBeenCalledWith('/admin/helpers/00-manager/room-catalog', expect.objectContaining({ timeout: 12000 }))
        expect(router.currentRoute.value.query).toEqual({ filter: 'active', matura_section: 'rooms' })
        expect(screen.queryByText('Koordination der Matura')).not.toBeInTheDocument()

        await fireEvent.click(submenu.getByRole('button', { name: '00-Verwaltung' }))
        expect(await screen.findByText('Koordination der Matura')).toBeVisible()
        router.back()
        expect(await screen.findByRole('heading', { name: 'Räume' })).toBeVisible()
        expect(submenu.getByRole('button', { name: 'Räume', pressed: true })).toBeVisible()
    })

    it('saves an area with a free room and both reusable and new toilets from the Matura submenu', async () => {
        const catalog = {
            can_manage: true, max_toilets: 1000,
            rooms: [{ id: 1, name: 'EDV 1' }, { id: 2, name: 'EDV 2' }], toilets: [{ id: 3, name: 'WC zentral' }],
            areas: [{ id: 4, name: 'Nord', room_ids: [1], toilet_ids: [3] }],
        }
        vi.spyOn(axios, 'get').mockResolvedValue({ data: catalog })
        const create = vi.spyOn(axios, 'post').mockResolvedValue({ data: {
            ...catalog,
            areas: [...catalog.areas, { id: 5, name: 'Süd', room_ids: [2], toilet_ids: [3, 6] }],
            toilets: [...catalog.toilets, { id: 6, name: 'WC Süd' }],
        } })
        await renderPage('/admin/helpers', maturaFeatures, false, true)
        await fireEvent.click(screen.getByRole('button', { name: 'Bereiche' }))
        await fireEvent.click(await screen.findByRole('button', { name: 'Bereich anlegen' }))
        const form = within(screen.getByRole('dialog', { name: 'Bereich anlegen' }))
        expect(form.getByRole('checkbox', { name: /EDV 1.*Nord/ })).toBeDisabled()
        await fireEvent.click(form.getByRole('checkbox', { name: 'EDV 2' }))
        await fireEvent.update(form.getByLabelText('Bereichsname'), 'Süd')
        await fireEvent.update(form.getByRole('combobox', { name: 'Toilette auswählen' }), '3')
        await fireEvent.update(form.getByLabelText('Anzahl der Toiletten'), '3')
        expect(form.getByLabelText('Bezeichnung für Toilette 1')).toHaveValue('WC zentral')
        await fireEvent.update(form.getByLabelText('Bezeichnung für Toilette 2'), 'WC Süd')
        await fireEvent.update(form.getByLabelText('Bezeichnung für Toilette 3'), 'Zwischenentwurf')
        await fireEvent.update(form.getByLabelText('Anzahl der Toiletten'), '2')
        expect(form.queryByLabelText('Bezeichnung für Toilette 3')).not.toBeInTheDocument()
        expect(form.getByLabelText('Bezeichnung für Toilette 2')).toHaveValue('WC Süd')
        await fireEvent.click(form.getByRole('button', { name: 'Speichern' }))
        expect(create).toHaveBeenCalledWith('/admin/helpers/00-manager/areas', {
            name: 'Süd', room_ids: [2], toilets: [{ id: 3 }, { name: 'WC Süd' }],
        }, expect.any(Object))
        await fireEvent.click(await screen.findByRole('button', { name: 'Süd bearbeiten' }))
        const reopened = within(screen.getByRole('dialog', { name: 'Bereich bearbeiten' }))
        expect(reopened.getByLabelText('Bezeichnung für Toilette 1')).toHaveValue('WC zentral')
        expect(reopened.getByLabelText('Bezeichnung für Toilette 2')).toHaveValue('WC Süd')
    })

    it('edits hours together in ten initial rows, adds five more and keeps the draft on errors', async () => {
        let times = [
            { id: 1, number: 1, starts_at: '08:00', ends_at: '08:50' },
            { id: 21, number: 21, starts_at: '17:00', ends_at: '17:41' },
        ]
        const read = vi.spyOn(axios, 'get').mockImplementation(async () => ({ data: { times, can_manage: true } }))
        const post = vi.spyOn(axios, 'post')
            .mockRejectedValueOnce({ response: { data: { message: 'Speichern ist fehlgeschlagen.' } } })
            .mockImplementation(async (_, payload) => {
                const merged = new Map(times.map((time) => [time.number, time]))
                for (const time of payload.times) merged.set(time.number, { id: time.number, ...time })
                times = [...merged.values()].sort((first, second) => first.number - second.number)
                return { data: { times, can_manage: true } }
            })
        await renderPage('/admin/helpers?matura_section=times', maturaFeatures, false, true)
        const formElement = await screen.findByRole('form', { name: 'Stundenzeiten bearbeiten' })
        const form = within(formElement)
        const save = form.getByRole('button', { name: 'Zeiten speichern' })
        const input = (field: string, hour: number) => form.getByLabelText(field + ', ' + hour + '. Stunde')
        const status = (hour: number) => within(form.getByRole('rowheader', { name: new RegExp('^' + hour + '\\. Stunde') })
            .closest('tr')!).queryByRole('img', { name: 'Vollständig' })
        expect(form.getAllByRole('rowheader')).toHaveLength(11)
        expect(input('Beginn', 1)).toHaveValue('08:00')
        expect(input('Beginn', 2)).toHaveValue('08:50')
        expect(status(1)).toBeVisible()
        expect(status(2)).not.toBeInTheDocument()
        expect(save).toBeDisabled()
        expect(input('Ende', 21)).toHaveValue('17:41')
        await fireEvent.click(form.getByRole('button', { name: 'Weitere Stunden' }))
        expect(form.getAllByRole('rowheader')).toHaveLength(16)
        await waitFor(() => expect(input('Beginn', 11)).toHaveFocus())

        await fireEvent.update(input('Beginn', 1), '')
        await fireEvent.update(input('Ende', 1), '')
        expect(form.getByText('Diese Stunde ist gespeichert. Gib Beginn und Ende ein, um sie zu ändern.')).toBeVisible()
        expect(save).toBeDisabled()
        await fireEvent.update(input('Beginn', 1), '08:00')
        await fireEvent.update(input('Ende', 1), '0845')
        expect(input('Beginn', 2)).toHaveValue('08:45')
        await fireEvent.update(input('Beginn', 2), '0850')
        await fireEvent.update(input('Ende', 1), '0847')
        expect(input('Beginn', 2)).toHaveValue('0850')
        await fireEvent.update(input('Ende', 1), '0845')
        expect(form.getByText('Beginn und Ende sind erforderlich.')).toBeVisible()
        expect(status(2)).not.toBeInTheDocument()
        expect(save).toBeDisabled()
        await fireEvent.update(input('Ende', 2), '0923')
        expect(status(2)).toBeVisible()
        await fireEvent.update(input('Beginn', 3), '09:30')
        await fireEvent.update(input('Ende', 3), '09:29')
        expect(form.getByText('Das Ende muss nach dem Beginn liegen.')).toBeVisible()
        expect(status(3)).not.toBeInTheDocument()
        expect(save).toBeDisabled()
        await fireEvent.update(input('Ende', 3), '10:34')
        expect(input('Beginn', 4)).toHaveValue('10:34')
        await fireEvent.update(input('Ende', 4), '11:07')
        expect(input('Beginn', 5)).toHaveValue('11:07')
        expect(status(3)).toBeVisible()
        expect(status(4)).toBeVisible()
        expect(status(5)).not.toBeInTheDocument()

        await fireEvent.click(save)
        expect(await form.findByRole('alert')).toHaveTextContent('Speichern ist fehlgeschlagen.')
        expect(input('Ende', 1)).toHaveValue('0845')
        expect(input('Ende', 2)).toHaveValue('0923')
        expect(input('Ende', 3)).toHaveValue('10:34')
        await fireEvent.click(save)
        expect(post).toHaveBeenLastCalledWith('/admin/helpers/00-manager/lesson-times/batch', { times: [
            { number: 1, starts_at: '08:00', ends_at: '08:45' },
            { number: 2, starts_at: '08:50', ends_at: '09:23' },
            { number: 3, starts_at: '09:30', ends_at: '10:34' },
            { number: 4, starts_at: '10:34', ends_at: '11:07' },
        ] }, expect.any(Object))
        await waitFor(() => expect(form.getByRole('status')).toHaveTextContent('Zeiten gespeichert.'))

        await fireEvent.click(screen.getByRole('button', { name: '00-Verwaltung' }))
        expect(await screen.findByText('Koordination der Matura')).toBeVisible()
        await fireEvent.click(screen.getByRole('button', { name: 'Zeiten' }))
        expect(await screen.findByLabelText('Ende, 3. Stunde')).toHaveValue('10:34')
        expect(screen.getByLabelText('Beginn, 5. Stunde')).toHaveValue('11:07')
        expect(screen.getByLabelText('Ende, 5. Stunde')).toHaveValue('')
        expect(screen.getByLabelText('Ende, 21. Stunde')).toHaveValue('17:41')
        expect(screen.getAllByRole('img', { name: 'Vollständig' })).toHaveLength(5)
        expect(read).toHaveBeenCalledTimes(2)
    })

    it('creates, edits and deletes rooms from the V4 catalog', async () => {
        vi.spyOn(axios, 'get').mockResolvedValue({
            data: { rooms: [], can_manage: true, max_room_capacity: 700 },
        })
        const create = vi.spyOn(axios, 'post').mockResolvedValue({ data: { room: { id: 7, name: 'EDV 3', capacity: 14 } } })
        const edit = vi.spyOn(axios, 'patch').mockResolvedValue({ data: { room: { id: 7, name: 'EDV 4', capacity: 18 } } })
        const remove = vi.spyOn(axios, 'delete').mockResolvedValue({ status: 204 })
        await renderPage('/admin/helpers?matura_section=rooms', maturaFeatures, false, true)

        await fireEvent.click(await screen.findByRole('button', { name: 'Raum anlegen' }))
        let dialog = within(screen.getByRole('dialog', { name: 'Raum anlegen' }))
        await fireEvent.update(dialog.getByLabelText('Raumname'), 'EDV 3')
        await fireEvent.update(dialog.getByLabelText('Maximale Belegung'), '14')
        await fireEvent.click(dialog.getByRole('button', { name: 'Speichern' }))
        expect(create).toHaveBeenCalledWith('/admin/helpers/00-manager/room-catalog', { name: 'EDV 3', capacity: 14 })

        await fireEvent.click(await screen.findByRole('button', { name: 'EDV 3 bearbeiten' }))
        dialog = within(screen.getByRole('dialog', { name: 'Raum bearbeiten' }))
        expect(dialog.getByLabelText('Raumname')).toHaveValue('EDV 3')
        await fireEvent.update(dialog.getByLabelText('Raumname'), 'EDV 4')
        await fireEvent.update(dialog.getByLabelText('Maximale Belegung'), '18')
        await fireEvent.click(dialog.getByRole('button', { name: 'Speichern' }))
        expect(edit).toHaveBeenCalledWith('/admin/helpers/00-manager/room-catalog/7', { name: 'EDV 4', capacity: 18 })
        expect(screen.getByRole('cell', { name: '18' })).toBeVisible()

        await fireEvent.click(await screen.findByRole('button', { name: 'EDV 4 löschen' }))
        dialog = within(screen.getByRole('dialog', { name: 'Raum ganz löschen?' }))
        expect(remove).not.toHaveBeenCalled()
        await fireEvent.click(dialog.getByRole('button', { name: 'Raum ganz löschen' }))
        expect(remove).toHaveBeenCalledWith('/admin/helpers/00-manager/room-catalog/7')
        expect(await screen.findByText('Für diese Schule sind noch keine Räume gespeichert.')).toBeVisible()
    })

    it('places and rotates desks on the grid from the room editor', async () => {
        const layout = { columns: 10, rows: 8, desks: [] }
        const plan = { layout, revision: 'original', min_dimension: 4, max_dimension: 24 }
        vi.spyOn(axios, 'get').mockImplementation(async (url) => url.endsWith('/desk-layout')
            ? { data: plan }
            : { data: { rooms: [{ id: 7, name: 'EDV 3', capacity: 14 }], can_manage: true, max_room_capacity: 700 } })
        const update = vi.spyOn(axios, 'put').mockImplementation(async (_url, payload) => ({
            data: { ...plan, layout: payload.layout, revision: 'saved' },
        }))
        await renderPage('/admin/helpers?matura_section=rooms', maturaFeatures, false, true)
        await fireEvent.click(await screen.findByRole('button', { name: 'EDV 3 bearbeiten' }))
        await fireEvent.click(screen.getByRole('button', { name: 'Tischordnung' }))

        const dialog = within(await screen.findByRole('dialog', { name: 'Tischordnung · EDV 3' }))
        const raster = await dialog.findByRole('group', { name: 'Tischraster' })
        await fireEvent.click(dialog.getByRole('button', { name: 'Zweiertisch', exact: true }))
        await fireEvent.keyDown(raster, { key: 'Enter' })
        expect(dialog.getByRole('button', { name: 'Zweiertisch, Zeile 1, Spalte 1' })).toBeVisible()

        await fireEvent.click(dialog.getByRole('button', { name: 'Einertisch', exact: true }))
        await fireEvent.keyDown(raster, { key: 'Enter' })
        expect(dialog.getByRole('status')).toHaveTextContent('An dieser Stelle passt der Tisch nicht')
        expect(dialog.getByText('2 Sitzplätze · 1 Tisch')).toBeVisible()
        for (let column = 0; column < 3; column++) await fireEvent.keyDown(raster, { key: 'ArrowRight' })
        await fireEvent.keyDown(raster, { key: 'Enter' })

        await fireEvent.click(dialog.getByRole('button', { name: 'Einertisch', exact: true }))
        await fireEvent.click(dialog.getByRole('button', { name: 'Zweiertisch, Zeile 1, Spalte 1' }))
        await fireEvent.click(dialog.getByRole('button', { name: 'Drehen' }))
        await fireEvent.click(dialog.getByRole('button', { name: 'Tischordnung speichern' }))
        expect(update).toHaveBeenCalledWith('/admin/helpers/00-manager/room-catalog/7/desk-layout', {
            revision: 'original',
            layout: { columns: 10, rows: 8, desks: [
                { column: 0, row: 0, seats: 2, orientation: 'vertical' },
                { column: 3, row: 0, seats: 1, orientation: 'horizontal' },
            ] },
        })
        expect(await dialog.findByText('Tischordnung gespeichert.')).toBeVisible()
    })

    it('resizes from each grid edge with the keyboard while retaining numbered seats', async () => {
        const desks = [
            { column: 6, row: 2, seats: 2, orientation: 'vertical', usable_seats: [2] },
            { column: 1, row: 1, seats: 2, orientation: 'horizontal' },
        ]
        const plan = { layout: { columns: 8, rows: 6, desks }, revision: 'original', min_dimension: 4, max_dimension: 24 }
        vi.spyOn(axios, 'get').mockImplementation(async (url) => url.endsWith('/desk-layout')
            ? { data: plan }
            : { data: { rooms: [{ id: 7, name: 'EDV 3', capacity: null }], can_manage: true, max_room_capacity: 700 } })
        const update = vi.spyOn(axios, 'put').mockImplementation(async (_url, payload) => ({
            data: { ...plan, layout: payload.layout, revision: 'saved' },
        }))
        await renderPage('/admin/helpers?matura_section=rooms', maturaFeatures, false, true)
        await fireEvent.click(await screen.findByRole('button', { name: 'EDV 3 bearbeiten' }))
        await fireEvent.click(screen.getByRole('button', { name: 'Tischordnung' }))

        const dialog = within(await screen.findByRole('dialog', { name: 'Tischordnung · EDV 3' }))
        const top = await dialog.findByRole('separator', { name: 'Zeilen am oberen Rand' })
        await fireEvent.keyDown(top, { key: 'ArrowUp' })
        expect(dialog.getByRole('button', { name: 'Zweiertisch, Zeile 4, Spalte 7' })).toBeVisible()
        await fireEvent.keyDown(top, { key: 'Home' })
        expect(top).toHaveAttribute('aria-valuenow', '5')
        await fireEvent.keyDown(dialog.getByRole('separator', { name: 'Spalten am rechten Rand' }), { key: 'Home' })
        await fireEvent.keyDown(dialog.getByRole('separator', { name: 'Zeilen am unteren Rand' }), { key: 'Home' })
        expect(dialog.getByRole('status')).toHaveTextContent('7 Spalten, 4 Zeilen.')

        await fireEvent.click(dialog.getByRole('button', { name: 'Belegbare Sitzplätze' }))
        const seat = dialog.getByRole('button', { name: 'Sitzplatz 2, Zeile 3, Spalte 7' })
        expect(seat).toHaveAccessibleDescription('Sitznummer 704')
        expect(seat).toHaveAttribute('aria-pressed', 'true')
        await fireEvent.click(dialog.getByRole('button', { name: 'Tischordnung speichern' }))
        expect(update).toHaveBeenCalledWith('/admin/helpers/00-manager/room-catalog/7/desk-layout', {
            revision: 'original', layout: { columns: 7, rows: 4, desks: [{ ...desks[0], row: 1 }, { ...desks[1], row: 0 }] },
        })
    })

    it('marks individual seats as usable and respects the official capacity', async () => {
        const desk = { column: 0, row: 0, seats: 2, orientation: 'horizontal' }
        const plan = { layout: { columns: 10, rows: 8, desks: [desk] }, capacity: 1, revision: 'original', min_dimension: 4, max_dimension: 24 }
        vi.spyOn(axios, 'get').mockImplementation(async (url) => url.endsWith('/desk-layout')
            ? { data: plan }
            : { data: { rooms: [{ id: 7, name: 'EDV 3', capacity: 1 }], can_manage: true, max_room_capacity: 700 } })
        const update = vi.spyOn(axios, 'put').mockImplementation(async (_url, payload) => ({
            data: { ...plan, layout: payload.layout, revision: 'saved' },
        }))
        await renderPage('/admin/helpers?matura_section=rooms', maturaFeatures, false, true)
        await fireEvent.click(await screen.findByRole('button', { name: 'EDV 3 bearbeiten' }))
        await fireEvent.click(screen.getByRole('button', { name: 'Tischordnung' }))

        const dialog = within(await screen.findByRole('dialog', { name: 'Tischordnung · EDV 3' }))
        const mode = await dialog.findByRole('button', { name: 'Belegbare Sitzplätze' })
        await fireEvent.click(mode)
        const firstSeat = dialog.getByRole('button', { name: 'Sitzplatz 1, Zeile 1, Spalte 1' })
        const secondSeat = dialog.getByRole('button', { name: 'Sitzplatz 2, Zeile 1, Spalte 2' })
        expect(dialog.getByText('0 / 1 belegbar')).toBeVisible()
        await fireEvent.click(secondSeat)
        expect(secondSeat).toHaveAttribute('aria-pressed', 'true')
        expect(dialog.getByText('1 / 1 belegbar')).toBeVisible()
        await fireEvent.click(firstSeat)
        expect(firstSeat).toHaveAttribute('aria-pressed', 'false')
        expect(dialog.getByRole('status')).toHaveTextContent('Die maximale Belegung von 1 ist erreicht.')
        await fireEvent.click(secondSeat)
        await fireEvent.click(firstSeat)
        await fireEvent.click(mode)
        await fireEvent.click(dialog.getByRole('button', { name: 'Zweiertisch, Zeile 1, Spalte 1' }))
        await fireEvent.click(dialog.getByRole('button', { name: 'Drehen' }))
        await fireEvent.click(dialog.getByRole('button', { name: 'Tischordnung speichern' }))

        expect(update).toHaveBeenCalledWith('/admin/helpers/00-manager/room-catalog/7/desk-layout', {
            revision: 'original',
            layout: { columns: 10, rows: 8, desks: [{ column: 0, row: 0, seats: 2, orientation: 'vertical', usable_seats: [1] }] },
        })
        expect(await dialog.findByText('Tischordnung gespeichert.')).toBeVisible()
    })

    it('keeps the desk type active after one click and ends placement with Escape', async () => {
        const plan = { layout: { columns: 10, rows: 8, desks: [] }, revision: 'original', min_dimension: 4, max_dimension: 24 }
        vi.spyOn(axios, 'get').mockImplementation(async (url) => url.endsWith('/desk-layout')
            ? { data: plan }
            : { data: { rooms: [{ id: 7, name: 'EDV 3', capacity: 14 }], can_manage: true, max_room_capacity: 700 } })
        await renderPage('/admin/helpers?matura_section=rooms', maturaFeatures, false, true)
        await fireEvent.click(await screen.findByRole('button', { name: 'EDV 3 bearbeiten' }))
        await fireEvent.click(screen.getByRole('button', { name: 'Tischordnung' }))

        const dialog = within(await screen.findByRole('dialog', { name: 'Tischordnung · EDV 3' }))
        const raster = await dialog.findByRole('group', { name: 'Tischraster' })
        const two = dialog.getByRole('button', { name: 'Zweiertisch', exact: true })
        await fireEvent.click(two)
        await fireEvent.keyDown(raster, { key: 'Enter' })
        await fireEvent.click(dialog.getByRole('button', { name: 'Zweiertisch, Zeile 1, Spalte 1' }))
        expect(two).toHaveAttribute('aria-pressed', 'true')
        await fireEvent.keyDown(raster, { key: 'ArrowDown' })
        await fireEvent.keyDown(raster, { key: 'Enter' })
        expect(dialog.getByRole('button', { name: 'Zweiertisch, Zeile 1, Spalte 1' })).toBeVisible()
        expect(dialog.getByRole('button', { name: 'Zweiertisch, Zeile 2, Spalte 1' })).toBeVisible()
        expect(two).toHaveAttribute('aria-pressed', 'true')

        await fireEvent.keyDown(raster, { key: 'Escape' })
        expect(two).toHaveAttribute('aria-pressed', 'false')
        await fireEvent.keyDown(raster, { key: 'ArrowDown' })
        await fireEvent.keyDown(raster, { key: 'Enter' })
        expect(dialog.queryByRole('button', { name: 'Zweiertisch, Zeile 3, Spalte 1' })).not.toBeInTheDocument()
        expect(dialog.getByText('4 Sitzplätze · 2 Tische')).toBeVisible()
    })

    it('removes several desks with one mode activation and saves the remaining usable seats', async () => {
        const desks = [
            { column: 0, row: 0, seats: 2, orientation: 'horizontal', usable_seats: [2] },
            { column: 3, row: 0, seats: 1, orientation: 'horizontal' },
            { column: 4, row: 0, seats: 1, orientation: 'horizontal', usable_seats: [1] },
        ]
        const plan = { layout: { columns: 10, rows: 8, desks }, capacity: 2, revision: 'original', min_dimension: 4, max_dimension: 24 }
        vi.spyOn(axios, 'get').mockImplementation(async (url) => url.endsWith('/desk-layout')
            ? { data: plan }
            : { data: { rooms: [{ id: 7, name: 'EDV 3', capacity: 2 }], can_manage: true, max_room_capacity: 700 } })
        const update = vi.spyOn(axios, 'put').mockImplementation(async (_url, payload) => ({
            data: { ...plan, layout: payload.layout, revision: 'saved' },
        }))
        await renderPage('/admin/helpers?matura_section=rooms', maturaFeatures, false, true)
        await fireEvent.click(await screen.findByRole('button', { name: 'EDV 3 bearbeiten' }))
        await fireEvent.click(screen.getByRole('button', { name: 'Tischordnung' }))

        const dialog = within(await screen.findByRole('dialog', { name: 'Tischordnung · EDV 3' }))
        const place = await dialog.findByRole('button', { name: 'Zweiertisch', exact: true })
        const erase = dialog.getByRole('button', { name: 'Tische entfernen' })
        await fireEvent.click(place)
        await fireEvent.click(erase)
        expect(place).toHaveAttribute('aria-pressed', 'false')
        await fireEvent.click(dialog.getByRole('button', { name: 'Zweiertisch, Zeile 1, Spalte 1 entfernen' }))
        await fireEvent.click(dialog.getByRole('button', { name: 'Einertisch, Zeile 1, Spalte 4 entfernen' }))
        expect(erase).toHaveAttribute('aria-pressed', 'true')
        expect(dialog.getByText('1 / 2 belegbar')).toBeVisible()
        expect(update).not.toHaveBeenCalled()

        await fireEvent.click(erase)
        expect(erase).toHaveAttribute('aria-pressed', 'false')
        await fireEvent.click(dialog.getByRole('button', { name: 'Einertisch, Zeile 1, Spalte 5' }))
        const remaining = { column: 4, row: 0, seats: 1, orientation: 'horizontal', usable_seats: [1] }
        await fireEvent.click(dialog.getByRole('button', { name: 'Tischordnung speichern' }))
        expect(update).toHaveBeenCalledWith('/admin/helpers/00-manager/room-catalog/7/desk-layout', {
            revision: 'original', layout: { columns: 10, rows: 8, desks: [remaining] },
        })
    })

    it('only assigns existing catalog rooms from V4 00-Verwaltung', async () => {
        const preset = { id: 7, name: 'EDV 3', capacity: 14 }
        const termRooms = {
            rooms: [], room_catalog: [preset], editable: true, max_room_capacity: 700, can_delete_room_presets: true,
            unassigned_manual_students: [{ id: 1, name: 'Testperson' }],
        }
        let needsRooms = true
        vi.spyOn(axios, 'get').mockImplementation(async (url) => url.endsWith('/1/rooms')
            ? { data: termRooms } : { data: { ready: true, sessions: [{ ...matura, needs_rooms: needsRooms, room_names: needsRooms ? [] : ['EDV 3'] }] } })
        const save = vi.spyOn(axios, 'patch').mockImplementation(async () => {
            needsRooms = false
            return { data: { ...termRooms, rooms: [{ id: 17, name: 'EDV 3', capacity: 14, students_count: 0 }] } }
        })
        await renderPage('/admin/helpers', maturaFeatures, true, true)
        const assignRooms = await screen.findByRole('button', { name: 'Räume auswählen für Deutsch' })
        expect(assignRooms).toHaveTextContent('Räume auswählen')
        expect(assignRooms).toHaveAttribute('color', 'error')
        expect(assignRooms).toHaveAccessibleDescription('keine Räume zugeordnet')
        await fireEvent.click(assignRooms)
        const dialog = within(await screen.findByRole('dialog', { name: 'Räume auswählen · Deutsch' }))
        const room = await dialog.findByRole('checkbox', { name: 'EDV 3' })
        expect(dialog.getByText(/Max: 14/)).toBeVisible()
        expect(dialog.queryByRole('button', { name: 'Raum anlegen' })).not.toBeInTheDocument()
        expect(dialog.queryByRole('button', { name: 'EDV 3 löschen' })).not.toBeInTheDocument()
        expect(dialog.queryByText('Testperson')).not.toBeInTheDocument()
        await fireEvent.click(room)
        await fireEvent.click(dialog.getByRole('button', { name: 'Speichern' }))
        expect(save).toHaveBeenCalledWith('/admin/helpers/00-manager/1/rooms', { added_preset_ids: [7], removed_room_ids: [] })
        await waitFor(() => expect(dialog.getByRole('checkbox', { name: 'EDV 3' })).toBeChecked())
        await waitFor(() => expect(assignRooms).toHaveAttribute('color', 'primary'))
        expect(assignRooms).toHaveAccessibleDescription('EDV 3')
        expect(dialog.queryByRole('button', { name: 'EDV 3 bearbeiten' })).not.toBeInTheDocument()
    })

    it('edits only the basic exam data and updates its weekday in the overview', async () => {
        let current = { ...matura, exam_day: '2026-10-05', exam_start_time: '08:00', exam_end_time: '12:00' }
        const readonly = { ...matura, id: 2, name: 'Lesetermin', can_manage: false }
        vi.spyOn(axios, 'get').mockImplementation(async () => ({ data: { ready: true, sessions: [current, readonly] } }))
        const save = vi.spyOn(axios, 'patch').mockImplementation(async (_url, values) => {
            current = { ...current, ...values, exam_day: values.exam_date }
            return { status: 204 }
        })

        await renderPage('/admin/helpers', maturaFeatures, true, true)
        const edit = await screen.findByRole('button', { name: 'Deutsch bearbeiten' })
        expect(screen.getByText('Montag, 05.10.2026')).toBeVisible()
        expect(screen.queryByRole('button', { name: 'Lesetermin bearbeiten' })).not.toBeInTheDocument()
        await fireEvent.click(edit)
        let editor = within(await screen.findByRole('dialog', { name: 'Matura bearbeiten' }))
        expect(editor.getByLabelText('Bezeichnung')).toHaveValue('Deutsch')
        expect(editor.getByLabelText('Prüfungsdatum')).toHaveValue('2026-10-05')
        expect(editor.getByLabelText('Von')).toHaveValue('08:00')
        expect(editor.getByLabelText('Bis')).toHaveValue('12:00')
        await fireEvent.update(editor.getByLabelText('Bezeichnung'), 'Änderung verwerfen')
        await fireEvent.click(editor.getByRole('button', { name: 'Abbrechen' }))
        expect(save).not.toHaveBeenCalled()

        await fireEvent.click(edit)
        editor = within(await screen.findByRole('dialog', { name: 'Matura bearbeiten' }))
        expect(editor.getByLabelText('Bezeichnung')).toHaveValue('Deutsch')
        await fireEvent.update(editor.getByLabelText('Bis'), '07:00')
        const form = editor.getByRole('button', { name: 'Speichern' }).closest('form')!
        await fireEvent.submit(form)
        expect(editor.getByRole('alert')).toHaveTextContent('„Bis“ muss nach „Von“ liegen.')
        expect(save).not.toHaveBeenCalled()

        await fireEvent.update(editor.getByLabelText('Bezeichnung'), 'Prüfung neu')
        await fireEvent.update(editor.getByLabelText('Prüfungsdatum'), '2026-10-06')
        await fireEvent.update(editor.getByLabelText('Bis'), '11:45')
        await fireEvent.submit(form)
        expect(save).toHaveBeenCalledWith('/admin/helpers/00-manager/1/metadata', {
            name: 'Prüfung neu', exam_date: '2026-10-06', exam_start_time: '08:00', exam_end_time: '11:45',
        }, expect.any(Object))
        expect(await screen.findByText('Dienstag, 06.10.2026')).toBeVisible()
        expect(screen.getByText(/08:00–11:45/)).toBeVisible()
        await fireEvent.click(screen.getByRole('button', { name: 'Prüfung neu bearbeiten' }))
        expect(await screen.findByLabelText('Bis')).toHaveValue('11:45')
    })

    it('assigns two seats in order, switches rooms, corrects the draft and refreshes the overview', async () => {
        const roomOccupancy = [
            { name: 'EDV3', free_places: null }, { name: 'EDV4', free_places: 7 },
            { name: 'EDV2', free_places: 2 }, { name: 'EDV1', free_places: 0 },
        ]
        const layout = { columns: 4, rows: 4, desks: [
            { row: 0, column: 0, seats: 2, orientation: 'horizontal', usable_seats: [1] },
            { row: 1, column: 0, seats: 1, orientation: 'vertical', usable_seats: [1] },
        ] }
        let seats: { student_id: number, position: string }[] = []
        const rooms = () => [{ id: 1, name: 'EDV1', preset_id: 7, revision: 'v1', layout, seats, students: [
            { id: 11, name: 'Testperson Eins' }, { id: 12, name: 'Testperson Zwei' },
        ] }, { id: 2, name: 'EDV2', layout: null, seats: [], students: [{ id: 13, name: 'Testperson Drei' }] }]
        vi.spyOn(axios, 'get').mockImplementation(async (url) => url.endsWith('/1/seat-assignments')
            ? { data: { rooms: rooms() } }
            : { data: { ready: true, sessions: [{ ...matura, room_occupancy: roomOccupancy,
                seated_students_count: seats.length, unseated_students_count: 2 - seats.length }] } })
        const save = vi.spyOn(axios, 'patch').mockImplementation(async (_url, values) => {
            seats = values.changes[0].seats
            return { status: 204 }
        })

        await renderPage('/admin/helpers', maturaFeatures, true, true)
        const action = await screen.findByRole('button', { name: 'Sitzplätze zuordnen für Deutsch' })
        expect(action).toHaveAccessibleDescription('0 zugeordnet · 2 ohne Sitzplatz')
        expect(action).toHaveAttribute('color', 'error')
        expect(screen.getByRole('button', { name: 'Räume auswählen für Deutsch' })).toHaveAccessibleDescription(
            'EDV1 (voll), EDV2 (2 frei), EDV3 (Kapazität offen), EDV4 (7 frei)',
        )
        await fireEvent.click(action)
        let editor = within(await screen.findByRole('dialog', { name: 'Sitzplätze zuordnen · Deutsch' }))
        const first = await editor.findByRole('button', { name: /Testperson Eins/ })
        await fireEvent.click(first)
        expect(first).toHaveAttribute('aria-pressed', 'true')
        expect(editor.queryByRole('button', { name: /702/ })).not.toBeInTheDocument()
        await fireEvent.click(editor.getByRole('button', { name: 'Sitzplatz 701 · Frei' }))
        await fireEvent.click(editor.getByRole('button', { name: /Testperson Zwei/ }))
        const occupied = editor.getByRole('button', { name: 'Sitzplatz 701 · Belegt: Testperson Eins' })
        expect(occupied).toHaveAttribute('aria-disabled', 'true')
        expect(occupied).toHaveTextContent('Testperson Eins')
        await fireEvent.click(occupied)
        await fireEvent.click(editor.getByRole('button', { name: 'Sitzplatz 703 · Frei' }))
        await fireEvent.update(editor.getByLabelText('Raum'), '2')
        expect(editor.getByText('Für diesen Raum ist keine Tischordnung gespeichert.')).toBeVisible()
        expect(editor.queryByRole('button', { name: /Testperson Eins/ })).not.toBeInTheDocument()
        await fireEvent.update(editor.getByLabelText('Raum'), '1')
        await fireEvent.click(editor.getByRole('button', { name: /^Testperson Eins/ }))
        await fireEvent.click(editor.getByRole('button', { name: 'Sitzplatz freigeben' }))
        await fireEvent.click(editor.getByRole('button', { name: 'Sitzplatz 701 · Frei' }))
        await fireEvent.submit(editor.getByRole('button', { name: 'Speichern' }).closest('form')!)
        expect(save).toHaveBeenCalledWith('/admin/helpers/00-manager/1/seat-assignments', { changes: [{
            room_id: 1, revision: 'v1', seats: [{ student_id: 12, position: '1:0' }, { student_id: 11, position: '0:0' }],
        }] }, expect.any(Object))
        await waitFor(() => expect(action).toHaveAccessibleDescription('2 zugeordnet · 0 ohne Sitzplatz'))
        expect(action).toHaveAttribute('color', 'primary')
        await fireEvent.click(action)
        editor = within(await screen.findByRole('dialog', { name: 'Sitzplätze zuordnen · Deutsch' }))
        expect(await editor.findByRole('button', { name: 'Sitzplatz 703 · Belegt: Testperson Zwei' })).toBeVisible()
        const second = editor.getByRole('button', { name: /^Testperson Zwei/ })
        await fireEvent.click(second)
        await fireEvent.click(editor.getByRole('button', { name: 'Sitzplatz freigeben' }))
        expect(second).toHaveTextContent('Ohne Sitzplatz')
        expect(editor.getByRole('button', { name: 'Sitzplatz 703 · Frei' })).toBeVisible()
        expect(editor.getByRole('status')).toHaveTextContent('1 von 2 platziert')
        await fireEvent.click(editor.getByRole('button', { name: 'Abbrechen' }))
        expect(save).toHaveBeenCalledTimes(1)

        await fireEvent.click(action)
        editor = within(await screen.findByRole('dialog', { name: 'Sitzplätze zuordnen · Deutsch' }))
        await fireEvent.click(await editor.findByRole('button', { name: /^Testperson Zwei/ }))
        expect(editor.getByRole('button', { name: 'Sitzplatz 703 · Belegt: Testperson Zwei' })).toBeVisible()
        await fireEvent.click(editor.getByRole('button', { name: 'Sitzplatz freigeben' }))
        await fireEvent.submit(editor.getByRole('button', { name: 'Speichern' }).closest('form')!)
        expect(save).toHaveBeenLastCalledWith('/admin/helpers/00-manager/1/seat-assignments', { changes: [{
            room_id: 1, revision: 'v1', seats: [{ student_id: 11, position: '0:0' }],
        }] }, expect.any(Object))
        await waitFor(() => expect(action).toHaveAccessibleDescription('1 zugeordnet · 1 ohne Sitzplatz'))
        expect(action).toHaveAttribute('color', 'error')
        await fireEvent.click(action)
        editor = within(await screen.findByRole('dialog', { name: 'Sitzplätze zuordnen · Deutsch' }))
        expect(await editor.findByRole('button', { name: /Testperson Zwei Ohne Sitzplatz/ })).toBeVisible()
        expect(editor.getByRole('button', { name: 'Sitzplatz 703 · Frei' })).toBeVisible()
    })

    it('opens the paginated overview and compact creation from the Matura panel', async () => {
        const sessions = Array.from({ length: 12 }, (_, index) => ({
            ...matura,
            id: index + 1,
            name: `Prüfung ${String(index + 1).padStart(2, '0')}`,
            selected_classes: index === 0 ? ['8A', '8B-DG'] : [],
        }))
        const getMatura = vi.spyOn(axios, 'get').mockResolvedValue({ data: { ready: true, can_plan: true, sessions } })

        const { router } = await renderPage('/admin/helpers', maturaFeatures, true)

        const list = within(await screen.findByRole('list', { name: 'Maturen' }))
        const pagination = within(screen.getByRole('navigation', { name: 'Matura-Seiten' }))
        expect(router.currentRoute.value.fullPath).toBe('/admin/helpers')
        expect(screen.queryByRole('group', { name: 'Matura-Auswahl' })).not.toBeInTheDocument()
        expect(screen.queryByRole('heading', { name: /00-Manager/ })).not.toBeInTheDocument()
        expect(screen.queryByLabelText('Bezeichnung')).not.toBeInTheDocument()
        expect(list.getAllByRole('listitem')).toHaveLength(10)
        const [first, second] = list.getAllByRole('listitem')
        expect(first).toHaveTextContent(/Prüfung 01.*04\.10\.2030.*8A, 8B-DG/)
        expect(second).toHaveTextContent('keine Klasse ausgewählt')
        expect(first).not.toHaveTextContent(/2 Räume|Schüler im Raum|Vorbereitung/)
        const [classesButton, studentsButton, roomsButton] = within(first).getAllByRole('button').slice(1)
        expect(classesButton).toHaveAccessibleName('Klassen für Prüfung 01')
        expect(studentsButton).toHaveAccessibleName('Schüler für Prüfung 01')
        expect(studentsButton).toHaveAccessibleDescription('4 von 18 SchülerInnen nehmen teil')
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
        await router.push(`${electionPath}&filter=active`)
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
        const list = vi.spyOn(axios, 'get').mockResolvedValueOnce({ data: { ready: true, can_plan: true, sessions: [] } })
            .mockResolvedValue({ data: { ready: true, can_plan: true, sessions: [matura] } })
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
        let current = matura
        vi.spyOn(axios, 'get').mockImplementation(async (url) => url.endsWith('/1/classes')
            ? { data: { classes: ['7A', '8A', '8B', '8C'], selected_classes: current.selected_classes, editable: true } }
            : { data: { ready: true, sessions: [current] } })
        const save = vi.spyOn(axios, 'patch').mockImplementation(async (_, changes) => {
            const { added_classes, removed_classes } = changes as { added_classes: string[], removed_classes: string[] }
            const selectedClasses = [...current.selected_classes.filter((name) => !removed_classes.includes(name)), ...added_classes]
            current = { ...matura, selected_classes: selectedClasses, selected_students_count: 0, available_students_count: 12 }
            return { data: { id: 1, selected_classes: selectedClasses } }
        })
        await renderPage('/admin/helpers?panel=matura', maturaFeatures, true)
        const open = await screen.findByRole('button', { name: 'Klassen für Deutsch' })
        expect(open).toHaveAttribute('color', 'primary')
        expect(screen.getByRole('button', { name: 'Schüler für Deutsch' })).toHaveAttribute('color', 'primary')
        await fireEvent.click(open)
        let dialog = within(await screen.findByRole('dialog', { name: 'Klassen · Deutsch' }))
        const seventhGrade = within(await dialog.findByRole('group', { name: 'Klassenstufe 7' }))
        const eighthGrade = within(dialog.getByRole('group', { name: 'Klassenstufe 8' }))
        expect(seventhGrade.getAllByRole('switch')).toHaveLength(1)
        expect(eighthGrade.getAllByRole('switch')).toHaveLength(3)
        await fireEvent.click(await dialog.findByRole('switch', { name: '8A' }))
        await fireEvent.click(dialog.getByRole('switch', { name: '8B' }))
        await fireEvent.click(dialog.getByRole('button', { name: 'Schließen' }))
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
        expect(overview.getByRole('button', { name: 'Schüler für Deutsch' })).toHaveAccessibleDescription('0 von 12 SchülerInnen nehmen teil')
        expect(overview.getByRole('button', { name: 'Schüler für Deutsch' })).toHaveAttribute('color', 'error')
        expect(overview.queryByText('8A')).not.toBeInTheDocument()

        await fireEvent.click(open)
        dialog = within(await screen.findByRole('dialog', { name: 'Klassen · Deutsch' }))
        await fireEvent.click(await dialog.findByRole('switch', { name: '8C' }))
        await fireEvent.click(dialog.getByRole('button', { name: 'Speichern' }))
        await waitFor(() => expect(open).toHaveAttribute('color', 'error'))
        expect(open).toHaveAccessibleDescription('keine Klasse ausgewählt')
    })

    it('adds a class to the schoolyear without selecting it at the term', async () => {
        const before = { classes: ['8A', '8B'], selected_classes: ['8A'], editable: true }
        vi.spyOn(axios, 'get').mockImplementation(async (url) => url.endsWith('/1/classes')
            ? { data: before } : { data: { ready: true, sessions: [matura] } })
        const add = vi.spyOn(axios, 'post').mockResolvedValue({ data: { ...before, classes: ['8A', '8B', '8Z'] } })
        const save = vi.spyOn(axios, 'patch').mockResolvedValue({ data: { selected_classes: ['8A', '8B', '8Z'] } })
        await renderPage('/admin/helpers?panel=matura', maturaFeatures, true)
        await fireEvent.click(await screen.findByRole('button', { name: 'Klassen für Deutsch' }))
        const dialog = within(await screen.findByRole('dialog', { name: 'Klassen · Deutsch' }))
        await fireEvent.click(await dialog.findByRole('switch', { name: '8B' }))
        await fireEvent.click(dialog.getByRole('button', { name: 'Zusatzklasse anlegen' }))
        const addButton = dialog.getByRole('button', { name: 'Anlegen', exact: true })
        expect(addButton).toBeDisabled()
        await fireEvent.update(dialog.getByLabelText('Klassenbezeichnung'), ' 8Z ')
        await fireEvent.click(addButton)

        expect(add).toHaveBeenCalledWith('/admin/helpers/00-manager/1/classes/additional', { name: '8Z' })
        expect(await dialog.findByRole('switch', { name: '8Z' })).not.toBeChecked()
        expect(dialog.getByRole('switch', { name: '8A' })).toBeChecked()
        expect(dialog.getByRole('switch', { name: '8B' })).toBeChecked()
        expect(save).not.toHaveBeenCalled()
        await fireEvent.click(dialog.getByRole('switch', { name: '8Z' }))
        await fireEvent.click(dialog.getByRole('button', { name: 'Speichern' }))
        expect(save).toHaveBeenCalledWith('/admin/helpers/00-manager/1/classes', { added_classes: ['8B', '8Z'], removed_classes: [] })
    })

    it('opens the pencil independently, preserves staged switches on rename and confirms deletion by name', async () => {
        const classData = (name: string) => ({
            classes: ['8A', name], selected_classes: [name], additional_classes: [{ id: 20, name }], editable: true,
        })
        vi.spyOn(axios, 'get').mockImplementation(async (url) => url.endsWith('/1/classes')
            ? { data: classData('8Q') } : { data: { ready: true, sessions: [{ ...matura, selected_classes: ['8Q'] }] } })
        const patch = vi.spyOn(axios, 'patch').mockImplementation(async (url) => url.endsWith('/additional/20')
            ? { data: classData('8Z') } : { data: { selected_classes: ['8Z', '8A'] } })
        const remove = vi.spyOn(axios, 'delete').mockResolvedValue({ data: { classes: ['8A'], selected_classes: [], additional_classes: [], editable: true } })
        await renderPage('/admin/helpers?panel=matura', maturaFeatures, true)
        await fireEvent.click(await screen.findByRole('button', { name: 'Klassen für Deutsch' }))
        const dialog = within(await screen.findByRole('dialog', { name: 'Klassen · Deutsch' }))
        const extra = await dialog.findByRole('switch', { name: '8Q' })
        const regular = dialog.getByRole('switch', { name: '8A' })
        expect(dialog.queryByRole('button', { name: 'Zusatzklasse 8A bearbeiten' })).not.toBeInTheDocument()
        await fireEvent.click(regular)
        await fireEvent.click(dialog.getByRole('button', { name: 'Zusatzklasse 8Q bearbeiten' }))
        expect(extra).toBeChecked()
        expect(regular).toBeChecked()
        expect(patch).not.toHaveBeenCalled()
        await fireEvent.update(dialog.getByLabelText('Klassenbezeichnung'), '8Z')
        await fireEvent.click(dialog.getByRole('button', { name: 'Änderung speichern' }))
        expect(patch).toHaveBeenCalledWith('/admin/helpers/00-manager/1/classes/additional/20', { previous_name: '8Q', name: '8Z' })
        expect(await dialog.findByRole('switch', { name: '8Z' })).toBeChecked()
        expect(regular).toBeChecked()

        await fireEvent.click(dialog.getByRole('button', { name: 'Zusatzklasse 8Z bearbeiten' }))
        await fireEvent.click(dialog.getByRole('button', { name: 'Zusatzklasse löschen' }))
        expect(dialog.getByText(/aus der Klassenauswahl entfernen/)).toHaveTextContent('8Z')
        await fireEvent.click(dialog.getByRole('button', { name: 'Zurück' }))
        expect(remove).not.toHaveBeenCalled()
        await fireEvent.click(dialog.getByRole('button', { name: 'Zusatzklasse löschen' }))
        await fireEvent.click(dialog.getByRole('button', { name: '8Z löschen' }))
        expect(remove).toHaveBeenCalledWith('/admin/helpers/00-manager/1/classes/additional/20', { data: { previous_name: '8Z' } })
        await waitFor(() => expect(dialog.queryByRole('switch', { name: '8Z' })).not.toBeInTheDocument())
        expect(regular).toBeChecked()
        await fireEvent.click(dialog.getByRole('button', { name: 'Speichern', exact: true }))
        expect(patch).toHaveBeenLastCalledWith('/admin/helpers/00-manager/1/classes', { added_classes: ['8A'], removed_classes: [] })
    })

    it('shows the empty-list guidance and keeps roster edits independent of an unselected supplemental class', async () => {
        const extra = { id: 20, name: '8Q' }
        const member = { id: 1, member_id: 1, manual: true, first_name: 'Ada', last_name: 'Probe' }
        const data = (available: boolean, lastName?: string) => ({
            groups: available ? [{ class_name: extra.name, additional_class_id: extra.id, selected_for_term: false,
                selection_enabled: false, students: lastName ? [{ ...member, last_name: lastName }] : [] }] : [],
            additional_classes: available ? [extra] : [], selected_student_ids: [], selected_manual_student_ids: [], editable: true,
        })
        let current = data(false)
        vi.spyOn(axios, 'get').mockImplementation(async (url) => url.endsWith('/1/students')
            ? { data: current } : { data: { ready: true, sessions: [matura] } })
        const add = vi.spyOn(axios, 'post').mockImplementation(async () => ({ data: current = data(true, 'Probe') }))
        const patch = vi.spyOn(axios, 'patch').mockImplementation(async () => ({ data: current = data(true, 'Neu') }))
        const remove = vi.spyOn(axios, 'delete').mockImplementation(async () => ({ data: current = data(true) }))
        await renderPage('/admin/helpers?panel=matura', maturaFeatures, true)
        const open = await screen.findByRole('button', { name: 'Schüler für Deutsch' })
        await fireEvent.click(open)
        let dialog = within(await screen.findByRole('dialog', { name: 'Schüler · Deutsch' }))
        expect(await dialog.findByText('Zusatzklassen legst du im Dialog „Klassen“ an.')).toBeVisible()
        await fireEvent.click(dialog.getByRole('button', { name: 'Abbrechen' }))
        current = data(true)
        await fireEvent.click(open)
        dialog = within(await screen.findByRole('dialog', { name: 'Schüler · Deutsch' }))
        await fireEvent.click(await dialog.findByRole('button', { name: '8Q', pressed: false }))
        const group = within(await dialog.findByRole('group', { name: '8Q' }))
        expect(group.getByText('Keine Schüler verfügbar.')).toBeVisible()
        await fireEvent.click(group.getByRole('button', { name: 'Schüler anlegen' }))
        await fireEvent.update(group.getByLabelText('Vorname'), 'Ada')
        await fireEvent.update(group.getByLabelText('Nachname'), 'Probe')
        await fireEvent.click(group.getByRole('button', { name: 'Anlegen', exact: true }))
        expect(add).toHaveBeenCalledWith('/admin/helpers/00-manager/1/students/additional', { class_id: 20, first_name: 'Ada', last_name: 'Probe', sex: null })
        expect(await group.findByRole('checkbox', { name: 'Probe Ada' })).toBeDisabled()
        expect(dialog.getByRole('button', { name: 'Speichern', exact: true })).toBeDisabled()
        await fireEvent.click(group.getByRole('button', { name: 'Probe Ada bearbeiten' }))
        await fireEvent.update(group.getByLabelText('Nachname'), 'Neu')
        await fireEvent.click(group.getByRole('button', { name: 'Änderungen übernehmen' }))
        expect(await group.findByRole('checkbox', { name: 'Neu Ada' })).toBeDisabled()
        expect(patch).toHaveBeenCalledTimes(1)
        await fireEvent.click(group.getByRole('button', { name: 'Neu Ada bearbeiten' }))
        await fireEvent.click(group.getByRole('button', { name: 'Schüler löschen' }))
        expect(remove).not.toHaveBeenCalled()
        await fireEvent.click(group.getByRole('button', { name: 'Schüler löschen' }))
        expect(await group.findByText('Keine Schüler verfügbar.')).toBeVisible()
        expect(dialog.getByRole('button', { name: 'Speichern', exact: true })).toBeDisabled()
    })

    it('adds, moves, selects and confirms removal of a manual student in the additional roster', async () => {
        const extraClasses = [{ id: 20, name: '8Y' }, { id: 21, name: '8Z' }]
        const regular = { class_name: '8A', students: [{ id: 11, first_name: 'Eva', last_name: 'Import', sex: 'w' }] }
        const person = { id: 11, member_id: 11, manual: true, first_name: 'Ada', last_name: 'Probe', sex: null }
        const data = (classId = 0, lastName = 'Probe', selectedManual: number[] = [], sex: string | null = null) => ({
            groups: [regular, ...extraClasses.map((item) => ({ class_name: item.name, additional_class_id: item.id,
                students: item.id === classId ? [{ ...person, last_name: lastName, sex }] : [] }))],
            additional_classes: extraClasses, selected_manual_student_ids: selectedManual, selected_student_ids: [11], editable: true,
        })
        let current = data()
        vi.spyOn(axios, 'get').mockImplementation(async (url) => url.endsWith('/1/students')
            ? { data: current } : { data: { ready: true, sessions: [matura] } })
        const add = vi.spyOn(axios, 'post').mockImplementation(async (_url, values) => ({ data: current = data(20, 'Probe', [], values.sex) }))
        const patch = vi.spyOn(axios, 'patch').mockImplementation(async (url, values) => {
            current = url.endsWith('/additional/11') ? data(21, 'Korrektur', current.selected_manual_student_ids, values.sex)
                : data(21, 'Korrektur', [11], 'd')
            return { data: current }
        })
        const remove = vi.spyOn(axios, 'delete').mockImplementation(async () => ({ data: current = data() }))
        await renderPage('/admin/helpers?panel=matura', maturaFeatures, true)
        const open = await screen.findByRole('button', { name: 'Schüler für Deutsch' })
        await fireEvent.click(open)
        let dialog = within(await screen.findByRole('dialog', { name: 'Schüler · Deutsch' }))
        await fireEvent.click(await dialog.findByRole('button', { name: '8A', pressed: false }))
        expect(dialog.getByRole('checkbox', { name: 'Import Eva' })).toBeChecked()
        await fireEvent.click(dialog.getByRole('button', { name: '8Y', pressed: false }))
        const source = within(await dialog.findByRole('group', { name: '8Y' }))
        expect(source.getByText('Keine Schüler verfügbar.')).toBeVisible()
        await fireEvent.click(source.getByRole('button', { name: 'Schüler anlegen' }))
        const [lastName, firstName] = source.getAllByRole('textbox')
        expect(lastName).toHaveAccessibleName('Nachname')
        expect(firstName).toHaveAccessibleName('Vorname')
        await fireEvent.update(lastName, 'Probe')
        await fireEvent.update(firstName, 'Ada')
        await fireEvent.update(source.getByLabelText('Geschlecht'), 'w')
        await fireEvent.click(source.getByRole('button', { name: 'Anlegen', exact: true }))
        expect(add).toHaveBeenCalledWith('/admin/helpers/00-manager/1/students/additional', { class_id: 20, first_name: 'Ada', last_name: 'Probe', sex: 'w' })
        const manualChoice = await source.findByRole('checkbox', { name: 'Probe Ada' })
        expect(source.getByRole('img', { name: 'weiblich' })).toBeVisible()
        expect(manualChoice).not.toBeChecked()
        expect(dialog.queryByRole('checkbox', { name: 'Import Eva' })).not.toBeInTheDocument()
        await fireEvent.click(manualChoice)

        await fireEvent.click(source.getByRole('button', { name: 'Probe Ada bearbeiten' }))
        const [editLastName, editFirstName] = source.getAllByRole('textbox')
        expect(editLastName).toHaveAccessibleName('Nachname')
        expect(editFirstName).toHaveAccessibleName('Vorname')
        expect(editLastName).toHaveFocus()
        expect(editLastName).toHaveValue('Probe')
        expect(editFirstName).toHaveValue('Ada')
        expect(source.getByLabelText('Geschlecht')).toHaveValue('w')
        await fireEvent.update(source.getByLabelText('Geschlecht'), 'd')
        await fireEvent.update(editLastName, 'Korrektur')
        await fireEvent.update(source.getByLabelText('Zusatzklasse'), '21')
        await fireEvent.click(source.getByRole('button', { name: 'Änderungen übernehmen' }))
        expect(patch).toHaveBeenCalledWith('/admin/helpers/00-manager/1/students/additional/11', { class_id: 21, first_name: 'Ada', last_name: 'Korrektur', sex: 'd' })
        expect(await dialog.findByRole('checkbox', { name: 'Korrektur Ada' })).toBeChecked()
        await fireEvent.click(dialog.getByRole('button', { name: 'Speichern' }))
        expect(patch).toHaveBeenCalledWith('/admin/helpers/00-manager/1/students', { added_student_ids: [], removed_student_ids: [], added_manual_student_ids: [11] })

        await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Schüler · Deutsch' })).not.toBeInTheDocument())
        await fireEvent.click(open)
        dialog = within(await screen.findByRole('dialog', { name: 'Schüler · Deutsch' }))
        await fireEvent.click(await dialog.findByRole('button', { name: '8Z', pressed: false }))
        expect(await dialog.findByRole('checkbox', { name: 'Korrektur Ada' })).toBeChecked()
        await fireEvent.click(dialog.getByRole('button', { name: 'Korrektur Ada bearbeiten' }))
        expect(dialog.getByLabelText('Geschlecht')).toHaveValue('d')
        await fireEvent.update(dialog.getByLabelText('Geschlecht'), '')
        await fireEvent.click(dialog.getByRole('button', { name: 'Änderungen übernehmen' }))
        expect(patch).toHaveBeenLastCalledWith('/admin/helpers/00-manager/1/students/additional/11', { class_id: 21, first_name: 'Ada', last_name: 'Korrektur', sex: null })
        expect(await dialog.findByRole('img', { name: 'Geschlecht nicht angegeben' })).toBeVisible()
        await fireEvent.click(dialog.getByRole('button', { name: 'Korrektur Ada bearbeiten' }))
        await fireEvent.click(dialog.getByRole('button', { name: 'Schüler löschen' }))
        expect(remove).not.toHaveBeenCalled()
        await fireEvent.click(dialog.getByRole('button', { name: 'Schüler löschen' }))
        expect(remove).toHaveBeenCalledWith('/admin/helpers/00-manager/1/students/additional/11')
        await waitFor(() => expect(dialog.queryByRole('checkbox', { name: 'Korrektur Ada' })).not.toBeInTheDocument())
        await fireEvent.click(dialog.getByRole('button', { name: '8A', pressed: false }))
        expect(dialog.getByRole('checkbox', { name: 'Import Eva' })).toBeChecked()
    })

    it('labels the gender symbols from supplied values while keeping the pupil checkboxes usable', async () => {
        const rows = ['m', 'w', 'f', 'd', null, 'x'].map((sex, index) => ({ id: index + 10, last_name: `Test ${index}`, first_name: 'Alex', sex }))
        vi.spyOn(axios, 'get').mockImplementation(async (url) => url.endsWith('/1/students')
            ? { data: { groups: [{ class_name: '8A', students: rows }], selected_student_ids: [], editable: true } }
            : { data: { ready: true, sessions: [matura] } })
        await renderPage('/admin/helpers?panel=matura', maturaFeatures, true)
        await fireEvent.click(await screen.findByRole('button', { name: 'Schüler für Deutsch' }))
        await fireEvent.click(await screen.findByRole('button', { name: '8A', pressed: false }))
        const group = within(await screen.findByRole('group', { name: '8A' }))
        expect(group.getByRole('img', { name: 'männlich' })).toBeVisible()
        expect(group.getAllByRole('img', { name: 'weiblich' })).toHaveLength(2)
        expect(group.getByRole('img', { name: 'divers' })).toBeVisible()
        expect(group.getAllByRole('img', { name: 'Geschlecht nicht angegeben' })).toHaveLength(2)
        await fireEvent.click(group.getByRole('checkbox', { name: 'Test 3 Alex' }))
        expect(group.getByRole('checkbox', { name: 'Test 3 Alex' })).toBeChecked()
    })

    it('keeps individual and bulk student selection within each class and restores the saved selection', async () => {
        const groups = [
            { class_name: '8A', students: [{ id: 10, last_name: 'Auer', first_name: 'Mia' }, { id: 11, last_name: 'Brunner', first_name: 'Max' }] },
            { class_name: '8B', students: [{ id: 20, last_name: 'Cetin', first_name: 'Ada' }, { id: 21, last_name: 'Dorn', first_name: 'Lio' }] },
        ]
        let savedIds = [10, 20]
        vi.spyOn(axios, 'get').mockImplementation(async (url) => url.endsWith('/1/students')
            ? { data: { groups, selected_student_ids: savedIds, editable: true } }
            : { data: { ready: true, sessions: [{ ...matura, selected_students_count: savedIds.length }] } })
        const save = vi.spyOn(axios, 'patch').mockImplementation(async (_, changes) => {
            const { added_student_ids, removed_student_ids } = changes as { added_student_ids: number[], removed_student_ids: number[] }
            savedIds = [...savedIds.filter((id) => !removed_student_ids.includes(id)), ...added_student_ids]
            return { data: { id: 1 } }
        })
        await renderPage('/admin/helpers?panel=matura', maturaFeatures, true)
        const open = await screen.findByRole('button', { name: 'Schüler für Deutsch' })
        expect(open).toHaveAttribute('color', 'primary')
        await fireEvent.click(open)
        const dialog = within(await screen.findByRole('dialog', { name: 'Schüler · Deutsch' }))
        const filters = within(await dialog.findByRole('group', { name: 'Sichtbare Klassen' }))
        const firstClassFilter = filters.getByRole('button', { name: '8A', pressed: false })
        const secondClassFilter = filters.getByRole('button', { name: '8B', pressed: false })
        expect(filters.getAllByRole('button')).toHaveLength(2)
        expect(dialog.queryByRole('checkbox')).not.toBeInTheDocument()

        await fireEvent.click(secondClassFilter)
        expect(firstClassFilter).toHaveAttribute('aria-pressed', 'false')
        const secondClass = within(dialog.getByRole('group', { name: '8B' }))
        expect(secondClass.getByRole('button', { name: 'Alle auswählen' })).toBeVisible()
        expect(dialog.getByRole('button', { name: 'Speichern' })).toBeDisabled()
        expect(secondClass.getByRole('checkbox', { name: 'Cetin Ada' })).toBeChecked()

        await fireEvent.click(firstClassFilter)
        expect(firstClassFilter).toHaveAttribute('aria-pressed', 'true')
        expect(secondClassFilter).toHaveAttribute('aria-pressed', 'false')
        expect(dialog.queryByRole('group', { name: '8B' })).not.toBeInTheDocument()
        const firstClass = within(dialog.getByRole('group', { name: '8A' }))
        expect(firstClass.getByRole('checkbox', { name: 'Auer Mia' })).toBeChecked()
        expect(firstClass.getByRole('checkbox', { name: 'Brunner Max' })).not.toBeChecked()
        await fireEvent.click(firstClass.getByRole('button', { name: 'Alle auswählen' }))
        expect(firstClass.getByRole('checkbox', { name: 'Auer Mia' })).toBeChecked()
        expect(firstClass.getByRole('checkbox', { name: 'Brunner Max' })).toBeChecked()

        await fireEvent.click(firstClass.getByRole('button', { name: 'Alle abwählen' }))
        expect(firstClass.getByRole('checkbox', { name: 'Auer Mia' })).not.toBeChecked()
        expect(firstClass.getByRole('checkbox', { name: 'Brunner Max' })).not.toBeChecked()
        await fireEvent.click(firstClass.getByRole('checkbox', { name: 'Brunner Max' }))
        await fireEvent.click(firstClassFilter)
        expect(dialog.queryByRole('checkbox')).not.toBeInTheDocument()
        await fireEvent.click(firstClassFilter)
        expect(firstClass.getByRole('checkbox', { name: 'Brunner Max' })).toBeChecked()
        expect(save).not.toHaveBeenCalled()
        await fireEvent.click(dialog.getByRole('button', { name: 'Speichern' }))

        expect(save).toHaveBeenCalledWith('/admin/helpers/00-manager/1/students', { added_student_ids: [11], removed_student_ids: [10] })
        await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Schüler · Deutsch' })).not.toBeInTheDocument())
        await fireEvent.click(open)
        const reopened = within(await screen.findByRole('dialog', { name: 'Schüler · Deutsch' }))
        const reopenedFirst = await reopened.findByRole('button', { name: '8A', pressed: false })
        expect(reopened.getByRole('button', { name: '8B', pressed: false })).toBeVisible()
        expect(reopened.queryByRole('checkbox')).not.toBeInTheDocument()
        await fireEvent.click(reopenedFirst)
        expect(await reopened.findByRole('checkbox', { name: 'Brunner Max' })).toBeChecked()
        expect(reopened.getByRole('checkbox', { name: 'Auer Mia' })).not.toBeChecked()
        await fireEvent.click(reopened.getByRole('checkbox', { name: 'Brunner Max' }))
        await fireEvent.click(reopened.getByRole('button', { name: '8B', pressed: false }))
        expect(reopened.getByRole('checkbox', { name: 'Cetin Ada' })).toBeChecked()
        await fireEvent.click(reopened.getByRole('checkbox', { name: 'Cetin Ada' }))
        await fireEvent.click(reopened.getByRole('button', { name: 'Speichern' }))
        await waitFor(() => expect(open).toHaveAttribute('color', 'error'))
        expect(open).toHaveAccessibleDescription('0 von 18 SchülerInnen nehmen teil')
    })

    it('shows locked student selections without enabling individual or bulk edits', async () => {
        vi.spyOn(axios, 'get').mockImplementation(async (url) => url.endsWith('/1/students')
            ? { data: { groups: [{ class_name: '8A', students: [{ id: 10, last_name: 'Auer', first_name: 'Mia' }] }], selected_student_ids: [10], editable: false } }
            : { data: { ready: true, sessions: [matura] } })
        await renderPage('/admin/helpers?panel=matura', maturaFeatures, true)
        await fireEvent.click(await screen.findByRole('button', { name: 'Schüler für Deutsch' }))
        const dialog = within(await screen.findByRole('dialog', { name: 'Schüler · Deutsch' }))
        await fireEvent.click(await dialog.findByRole('button', { name: '8A', pressed: false }))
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
        expect(dialog.queryByLabelText('Maximale Belegung')).not.toBeInTheDocument()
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

    it('sorts the room list, stages changes until saving and confirms catalog deletion separately', async () => {
        const catalog = [
            { id: 22, name: 'Raum C', capacity: 14 },
            { id: 21, name: 'Raum B', capacity: 24 },
            { id: 20, name: 'Raum A', capacity: 14 },
        ]
        const occupied = { id: 8, name: 'Raum A', capacity: 14, students_count: 1 }
        let current = {
            rooms: [{ id: 10, name: 'Raum C', capacity: 14, students_count: 0 }, occupied],
            room_catalog: catalog, can_delete_room_presets: true, editable: true, max_room_capacity: 700,
        }
        vi.spyOn(axios, 'get').mockImplementation(async (url) => url.endsWith('/1/rooms')
            ? { data: current }
            : { data: { ready: true, sessions: [{ ...matura, room_names: current.rooms.map(({ name }) => name) }] } })
        const save = vi.spyOn(axios, 'patch').mockImplementation(async () => ({
            data: current = { ...current, rooms: [{ id: 9, name: 'Raum B', capacity: 24, students_count: 0 }, occupied] },
        }))
        const remove = vi.spyOn(axios, 'delete').mockImplementation(async () => ({
            data: current = { ...current, room_catalog: catalog.filter(({ id }) => id !== 22) },
        }))
        await renderPage('/admin/helpers?panel=matura', maturaFeatures, true)
        const overview = await screen.findByRole('button', { name: 'Räume für Deutsch' })
        expect(overview).toHaveAccessibleDescription('Raum A, Raum C')
        await fireEvent.click(overview)
        const dialog = within(await screen.findByRole('dialog', { name: 'Räume · Deutsch' }))
        const choices = await dialog.findAllByRole('checkbox')
        expect(choices.map((choice) => choice.getAttribute('aria-label'))).toEqual(['Raum A', 'Raum B', 'Raum C'])
        expect(choices[0]).toBeChecked()
        expect(choices[0]).toBeDisabled()
        expect(choices[1]).not.toBeChecked()
        expect(choices[2]).toBeChecked()
        await fireEvent.click(choices[1])
        await fireEvent.click(choices[2])
        expect(save).not.toHaveBeenCalled()
        expect(overview).toHaveAccessibleDescription('Raum A, Raum C')
        await fireEvent.click(dialog.getByRole('button', { name: 'Speichern' }))
        expect(save).toHaveBeenCalledWith('/admin/helpers/00-manager/1/rooms', { added_preset_ids: [21], removed_room_ids: [10] })
        await waitFor(() => expect(overview).toHaveAccessibleDescription('Raum A, Raum B'))
        expect(dialog.getByRole('checkbox', { name: 'Raum C' })).not.toBeChecked()

        await fireEvent.click(dialog.getByRole('button', { name: 'Raum C löschen' }))
        let confirm = within(screen.getByRole('dialog', { name: 'Raum ganz löschen?' }))
        expect(confirm.getByText(/aus dem Raumkatalog und den Maturaterminen/)).toBeVisible()
        await fireEvent.click(confirm.getByRole('button', { name: 'Abbrechen' }))
        expect(remove).not.toHaveBeenCalled()
        await fireEvent.click(dialog.getByRole('button', { name: 'Raum C löschen' }))
        confirm = within(screen.getByRole('dialog', { name: 'Raum ganz löschen?' }))
        await fireEvent.click(confirm.getByRole('button', { name: 'Raum ganz löschen', exact: true }))
        expect(remove).toHaveBeenCalledWith('/admin/helpers/00-manager/1/rooms/catalog/22')
        await waitFor(() => expect(dialog.queryByRole('checkbox', { name: 'Raum C' })).not.toBeInTheDocument())
    })

    it('uses the room chips to assign selected pupils and saves the draft explicitly', async () => {
        const assignments = {
            rooms: [{ id: 8, name: 'Raum A', capacity: 2 }, { id: 9, name: 'Raum B', capacity: 1 }],
            students: [
                { key: 'import:11', name: 'Muster Alex', class_name: '8A', room_id: null, assignable: true },
                { key: 'additional:12', name: 'Probe Kim', class_name: '8A', room_id: null, assignable: true },
                { key: 'manual:13', name: 'Test Robin', class_name: '8B', room_id: 8, assignable: true },
            ],
            editable: true,
        }
        let studentsCount = 1
        vi.spyOn(axios, 'get').mockImplementation(async (url) => url.endsWith('/1/room-assignments')
            ? { data: assignments } : { data: { ready: true, sessions: [{
                ...matura, students_count: studentsCount, unassigned_students_count: assignments.students.length - studentsCount,
            }] } })
        const save = vi.spyOn(axios, 'patch').mockImplementation(async () => {
            studentsCount = 3
            return { status: 204 }
        })
        await renderPage('/admin/helpers?panel=matura', maturaFeatures, true)
        const open = await screen.findByRole('button', { name: 'Schüler zuordnen für Deutsch' })
        expect(open).toHaveTextContent('Schüler zuordnen')
        expect(open).toHaveAttribute('color', 'error')
        expect(open).toHaveAccessibleDescription('1 zugeordnet, 2 ohne Raum')
        await fireEvent.click(open)
        const dialog = within(await screen.findByRole('dialog', { name: 'Schüler zuordnen · Deutsch' }))
        const filters = within(await dialog.findByRole('group', { name: 'Nach Raum filtern' }))
        expect(dialog.getByRole('status')).toHaveTextContent('2 ohne Raum')
        expect(dialog.queryByRole('combobox')).not.toBeInTheDocument()
        await fireEvent.click(filters.getByRole('button', { name: 'Ohne Raum 2', exact: true }))
        expect(dialog.queryByText('Test Robin')).not.toBeInTheDocument()
        await fireEvent.click(filters.getByRole('button', { name: /Raum A/ }))
        expect(dialog.queryByText('Muster Alex')).not.toBeInTheDocument()

        const search = dialog.getByRole('searchbox', { name: 'Name oder Klasse' })
        await fireEvent.update(search, '8A')
        expect(dialog.queryByText('Test Robin')).not.toBeInTheDocument()
        expect(filters.getByRole('button', { name: 'Ohne Raum 2', exact: true })).toBeVisible()
        await fireEvent.click(dialog.getByRole('button', { name: 'Suche leeren' }))
        expect(search).toHaveValue('')
        expect(dialog.getByText('Test Robin')).toBeVisible()
        expect(dialog.queryByText('Muster Alex')).not.toBeInTheDocument()

        await fireEvent.click(filters.getByRole('button', { name: 'Alle', exact: true }))
        const robin = within(dialog.getByText('Test Robin').closest('li')!)
        await fireEvent.click(robin.getByRole('checkbox', { name: 'Test Robin markieren' }))
        await fireEvent.click(dialog.getByRole('button', { name: 'Zuordnung der markierten Schüler aufheben · 2 ohne Raum' }))
        expect(robin.getByText('Ohne Raum')).toBeVisible()
        expect(filters.getByRole('button', { name: 'Ohne Raum 3', exact: true })).toBeVisible()
        await fireEvent.click(robin.getByRole('checkbox', { name: 'Test Robin markieren' }))
        await fireEvent.click(dialog.getByRole('button', { name: /Zuordnen zu Raum B/ }))
        expect(robin.getByText('Raum B')).toBeVisible()

        await fireEvent.update(search, '8A')
        await fireEvent.click(dialog.getByRole('checkbox', { name: 'Alle sichtbaren markieren' }))
        const targets = within(dialog.getByRole('group', { name: 'Zielraum für markierte Schüler wählen' }))
        await fireEvent.click(targets.getByRole('button', { name: /Zuordnen zu Raum B/ }))
        expect(dialog.getByRole('alert')).toHaveTextContent('nicht genug Plätze frei')
        expect(dialog.getByRole('status')).toHaveTextContent('1 von 3 zugeordnet')
        await fireEvent.click(targets.getByRole('button', { name: /Zuordnen zu Raum A/ }))
        expect(dialog.getByRole('status')).toHaveTextContent('3 von 3 zugeordnet')
        expect(filters.getByRole('button', { name: 'Ohne Raum 0', exact: true })).toBeVisible()
        expect(within(dialog.getByText('Muster Alex').closest('li')!).getByText('Raum A')).toBeVisible()
        expect(save).not.toHaveBeenCalled()
        await fireEvent.click(dialog.getByRole('button', { name: 'Speichern' }))

        expect(save).toHaveBeenCalledWith('/admin/helpers/00-manager/1/room-assignments', { changes: [
            { key: 'manual:13', previous_room_id: 8, room_id: 9 },
            { key: 'import:11', previous_room_id: null, room_id: 8 },
            { key: 'additional:12', previous_room_id: null, room_id: 8 },
        ] })
        await waitFor(() => expect(open).toHaveAccessibleDescription('3 zugeordnet · 0 ohne Raum'))
        expect(open).toHaveAttribute('color', 'primary')
        expect(open).toHaveFocus()

        await fireEvent.click(open)
        const reopened = within(await screen.findByRole('dialog', { name: 'Schüler zuordnen · Deutsch' }))
        await fireEvent.click(await reopened.findByRole('checkbox', { name: 'Muster Alex markieren' }))
        await fireEvent.click(reopened.getByRole('button', { name: /Zuordnen zu Raum B/ }))
        await fireEvent.click(reopened.getByRole('button', { name: 'Abbrechen' }))
        expect(save).toHaveBeenCalledTimes(1)
    })

    it('saves the V4 room capacity as a number and restores it when reopening the dialog', async () => {
        const rooms = [{ id: 8, name: 'Raum A', students_count: 7, capacity: null as number | null }]
        vi.spyOn(axios, 'get').mockImplementation(async (url) => url.endsWith('/1/rooms')
            ? { data: { rooms: [...rooms], editable: true, max_room_capacity: 700 } }
            : { data: { ready: true, sessions: [matura] } })
        const add = vi.spyOn(axios, 'post').mockImplementation(async (_url, data) => {
            const room = { id: 9, name: data.name, students_count: 0, capacity: data.capacity }
            rooms.push(room)
            return { data: { room, rooms_count: 2, students_count: 7 } }
        })
        await renderPage('/admin/helpers?panel=matura', maturaFeatures, true)
        const open = await screen.findByRole('button', { name: 'Räume für Deutsch' })
        await fireEvent.click(open)
        const dialog = within(await screen.findByRole('dialog', { name: 'Räume · Deutsch' }))
        expect(await dialog.findByText(/Maximale Belegung: nicht erfasst/)).toBeVisible()
        await fireEvent.click(dialog.getByRole('button', { name: 'Raum anlegen' }))
        await fireEvent.update(dialog.getByLabelText('Raumname'), 'Raum B')
        const capacity = dialog.getByLabelText('Maximale Belegung')
        const save = dialog.getByRole('button', { name: 'Speichern' })
        await fireEvent.update(capacity, '2.5')
        expect(save).toBeDisabled()
        await fireEvent.update(capacity, '701')
        expect(save).toBeDisabled()
        await fireEvent.update(capacity, '24')
        await fireEvent.click(save)
        expect(add).toHaveBeenCalledWith('/admin/helpers/00-manager/1/rooms', { name: 'Raum B', capacity: 24 })
        expect(await dialog.findByText(/Max: 24/)).toBeVisible()

        await fireEvent.click(dialog.getByRole('button', { name: 'Schließen' }))
        await fireEvent.click(open)
        const reopened = within(await screen.findByRole('dialog', { name: 'Räume · Deutsch' }))
        await fireEvent.click(await reopened.findByRole('button', { name: 'Raum B bearbeiten' }))
        expect(reopened.getByLabelText('Maximale Belegung')).toHaveValue(24)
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

    it('honors old election submenu links and resets the submenu on a panel change', async () => {
        const { router } = await renderPage('/admin/helpers?selection=2')

        expect(screen.getByRole('button', { name: 'Auswahl 2', pressed: true })).toBeVisible()
        expect(screen.queryByRole('table')).not.toBeInTheDocument()

        await fireEvent.click(screen.getByRole('button', { name: 'Überblick' }))
        await waitFor(() => expect(router.currentRoute.value.fullPath).toBe(electionPath))
        expect(await screen.findByRole('table')).toBeVisible()

        await fireEvent.click(screen.getByRole('button', { name: 'Auswahl 2' }))
        await waitFor(() => expect(router.currentRoute.value.fullPath).toBe(`${electionPath}&selection=2`))
        expect(screen.queryByRole('table')).not.toBeInTheDocument()

        await fireEvent.click(screen.getByRole('button', { name: 'Matura' }))
        await waitFor(() => expect(router.currentRoute.value.fullPath).toBe('/admin/helpers?panel=matura'))
        expect(screen.queryByRole('group', { name: 'Matura-Auswahl' })).not.toBeInTheDocument()
        expect(screen.getByText('Koordination der Matura')).toBeInTheDocument()
        await fireEvent.click(screen.getByRole('button', { name: 'Klassensprecherwahl 2030/31' }))
        expect(await screen.findByRole('button', { name: 'Überblick', pressed: true })).toBeVisible()
    })

    it('reloads the class overview when the personal schoolyear changes', async () => {
        const { store, getClasses } = await renderPage(electionPath)
        await waitFor(() => expect(getClasses).toHaveBeenCalledTimes(1))

        store.selected_schoolyear = { id: 2, name: '2031/32' }

        await waitFor(() => expect(getClasses).toHaveBeenCalledTimes(2))
        expect(screen.getByRole('heading', { name: 'Klassen · 2031/32' })).toBeInTheDocument()
    })
})
